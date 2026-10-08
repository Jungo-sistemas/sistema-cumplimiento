<?php

namespace App\Application\Cascadeo;

use Carbon\Carbon;
use Illuminate\Http\Request;

/** Mes evaluado del Cascadeo (?periodo=AAAA-MM) y opciones del selector. */
final class Period
{
    public function __construct(public readonly int $year, public readonly int $month) {}

    public static function fromRequest(Request $request): self
    {
        $value = (string) $request->input('periodo', '');

        if (preg_match('/^(\d{4})-(\d{2})$/', $value, $m) && (int) $m[2] >= 1 && (int) $m[2] <= 12) {
            return new self((int) $m[1], (int) $m[2]);
        }

        return new self(now()->year, now()->month);
    }

    /** "2026-10" */
    public function key(): string
    {
        return sprintf('%04d-%02d', $this->year, $this->month);
    }

    /** "Octubre 2026" */
    public function label(): string
    {
        return ucfirst(Carbon::create($this->year, $this->month, 1)->locale('es')->translatedFormat('F Y'));
    }

    /** "Octubre" */
    public function monthLabel(): string
    {
        return ucfirst(Carbon::create($this->year, $this->month, 1)->locale('es')->translatedFormat('F'));
    }

    /**
     * Todos los meses del año. Provisional: después se limita a los meses que tengan datos.
     *
     * @return array<string, string> "2026-10" => "Octubre 2026"
     */
    public function options(): array
    {
        $options = [];

        foreach (range(1, 12) as $month) {
            $period                   = new self($this->year, $month);
            $options[$period->key()] = $period->label();
        }

        return $options;
    }
}
