<?php

namespace App\Services;

use Anthropic\Client;
use Anthropic\Messages\JSONOutputFormat;
use Anthropic\Messages\OutputConfig;
use App\Models\ChecklistSelection;
use App\Models\RegulationVersion;
use GuzzleHttp\Client as HttpClient;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Recorta el checklist de los procedimientos con más de MAX criterios (los REG- largos llegan a 136):
 * los marcados NCM entran siempre y la IA elige el resto por importancia. La elección se guarda por
 * versión (checklist_selections), así que la IA se llama una sola vez por versión.
 *
 * Si la IA falla, quedan los NCM y los primeros del documento hasta completar MAX; eso no se guarda,
 * para que la siguiente visita vuelva a intentar con la IA.
 */
class ChecklistCriteriaSelector
{
    /** Criterios que puede llevar el checklist (decisión del usuario, 2026-12-16). */
    public const MAX = 50;

    /** Lo que la IA debe tomar en cuenta al elegir (prioridad acordada con el usuario). */
    private const INSTRUCTIONS = <<<'TXT'
        Eres auditor interno de cumplimiento. Recibes los criterios de un procedimiento, uno por renglón:
        número | tema | texto. El checklist de la auditoría solo puede llevar algunos: elige los más
        importantes con esta prioridad:
        1. Obligaciones legales o ante una autoridad (leyes, NOM, permisos, licencias, reportes o trámites ante dependencias).
        2. La seguridad y la integridad de las personas.
        3. El bienestar de los animales.
        Después, los que más riesgo o daño causen si no se cumplen. Los criterios marcados NCM ya están
        incluidos y no vienen en la lista. Responde solo con los números de los criterios elegidos,
        escritos igual que en la lista.
        TXT;

    /**
     * Los pasos que lleva el checklist: todos si son MAX o menos; si son más, los elegidos, en el
     * orden del documento.
     *
     * @param  array<int, array>  $steps  los pasos del lector (ProcedureActivityReader / LegacyProcedureReader)
     */
    public function select(RegulationVersion $version, array $steps): array
    {
        if (count($steps) <= self::MAX) {
            return $steps;
        }

        $hash = self::hash($steps);
        $saved = ChecklistSelection::where('regulation_version_id', $version->id)->first();
        if ($saved && $saved->steps_hash === $hash) {
            return self::keep($steps, $saved->numeros);
        }

        $ncm = self::numeros(array_filter($steps, fn ($step) => ! empty($step['ncm'])));
        $rest = array_values(array_filter($steps, fn ($step) => empty($step['ncm'])));
        $missing = self::MAX - count($ncm);

        try {
            $picked = $missing > 0 ? self::valid($this->ask($version, $rest, $missing), $rest, $missing) : [];
        } catch (\Throwable $e) {
            Log::warning('ChecklistCriteriaSelector: la IA no eligió los criterios', ['version' => $version->id, 'error' => $e->getMessage()]);

            return self::keep($steps, self::complete($ncm, [], self::numeros($rest)));
        }

        $numeros = self::complete($ncm, $picked, self::numeros($rest));
        ChecklistSelection::updateOrCreate(
            ['regulation_version_id' => $version->id],
            ['steps_hash' => $hash, 'numeros' => $numeros, 'model' => config('services.anthropic.model')],
        );

        return self::keep($steps, $numeros);
    }

    /** Huella de la lista completa (con el tope y las marcas NCM): si cambia, la elección guardada ya no sirve. */
    public static function hash(array $steps): string
    {
        return hash('sha256', json_encode([self::MAX, array_map(fn ($step) => [(string) $step['numero'], $step['titulo'], ! empty($step['ncm'])], $steps)]));
    }

    /**
     * Le pide a la IA los $count criterios más importantes de $steps (sin los NCM). Regresa lo que
     * contestó, sin revisar: eso lo hace valid().
     *
     * @return array<int, mixed>
     */
    protected function ask(RegulationVersion $version, array $steps, int $count): array
    {
        set_time_limit(180); // la primera vez puede tardar; después se lee de checklist_selections

        $regulation = $version->regulation;
        $lines = array_map(fn ($step) => "{$step['numero']} | " . ($step['parte_de'] ?? '') . " | {$step['titulo']}", $steps);

        // El SDK no pone tiempo límite: sin el de Guzzle, una API colgada agota el de PHP y la página
        // truena sin respaldo. Sin reintentos (un 429 o 529 se reintenta y pasaría de los 180 s).
        $client = new Client(
            apiKey: (string) config('services.anthropic.key'),
            requestOptions: ['transporter' => new HttpClient(['timeout' => 120]), 'maxRetries' => 0],
        );
        $message = $client->messages->create(
            model: config('services.anthropic.model'),
            maxTokens: 4000,
            system: self::INSTRUCTIONS,
            messages: [[
                'role'    => 'user',
                'content' => "Procedimiento: {$regulation?->code} {$regulation?->name}\n"
                    . "Elige exactamente {$count} criterios de esta lista:\n\n" . implode("\n", $lines),
            ]],
            outputConfig: OutputConfig::with(format: JSONOutputFormat::with(schema: [
                'type'                 => 'object',
                'properties'           => ['numeros' => ['type' => 'array', 'items' => ['type' => 'string']]],
                'required'             => ['numeros'],
                'additionalProperties' => false,
            ])),
        );

        $text = null;
        foreach ($message->content as $block) {
            if (($block->type ?? null) === 'text') {
                $text = $block->text;
                break;
            }
        }
        $answer = json_decode((string) $text, true)['numeros'] ?? null;
        if (! is_array($answer)) {
            throw new RuntimeException('Respuesta sin lista de números (stop_reason: ' . ($message->stopReason ?? 'desconocido') . ').');
        }

        return $answer;
    }

    /**
     * Solo los números de la respuesta que están en la lista, sin repetir. Si sirven menos de la mitad
     * de los $count pedidos, la respuesta no sirve y se trata como falla de la IA (no se guarda).
     *
     * @return string[]
     */
    private static function valid(array $answer, array $steps, int $count): array
    {
        $valid = array_values(array_unique(array_intersect(array_map('strval', array_filter($answer, 'is_scalar')), self::numeros($steps))));
        if (count($valid) * 2 < $count) {
            throw new RuntimeException('Solo ' . count($valid) . " de los {$count} números de la respuesta están en la lista.");
        }

        return $valid;
    }

    /** Los NCM, luego los que eligió la IA y, si faltan, los siguientes del documento, hasta MAX. */
    private static function complete(array $ncm, array $picked, array $rest): array
    {
        return array_slice(array_values(array_unique(array_merge($ncm, $picked, $rest))), 0, self::MAX);
    }

    /** Solo los pasos con esos números, en el orden del documento. */
    private static function keep(array $steps, array $numeros): array
    {
        return array_values(array_filter($steps, fn ($step) => in_array((string) $step['numero'], $numeros, true)));
    }

    /** @return string[] */
    private static function numeros(array $steps): array
    {
        return array_values(array_map(fn ($step) => (string) $step['numero'], $steps));
    }
}
