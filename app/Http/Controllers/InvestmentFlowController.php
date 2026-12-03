<?php

namespace App\Http\Controllers;

use App\Models\InvestmentApprovalStep;
use App\Models\InvestmentEntity;
use App\Models\User;
use App\Services\InvestmentApprovalService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Flujos de aprobación" de Anexos 8: un admin que aprueba en el flujo de una razón social puede
 * agregar, quitar, cambiar y reordenar a las personas de ese flujo. Los cambios aplican a las
 * solicitudes que se capturen después; las que ya están en flujo siguen con el suyo.
 */
class InvestmentFlowController extends Controller
{
    public function index()
    {
        $user = auth()->user();

        $entities = InvestmentEntity::query()
            ->flowEditableBy($user)
            ->with(['steps.user:id,name,status', 'flowEditor:id,name', 'company:id,name'])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        abort_if($entities->isEmpty(), 403, 'Solo los administradores que aprueban en un flujo de Anexos 8 pueden editarlo.');

        return view('investment-requests.flows', [
            'entities'  => $entities,
            'positions' => InvestmentApprovalService::POSITIONS,
            'people'    => $this->pickableUsers($user)
                ->map(fn (User $u) => [
                    'id'      => $u->id,
                    'name'    => $u->name,
                    'email'   => $u->email,
                    'invited' => $u->status !== 'active',
                ])->values(),
        ]);
    }

    public function update(Request $request, InvestmentEntity $investmentEntity)
    {
        $user = auth()->user();
        abort_unless($investmentEntity->canEditFlowBy($user), 403, 'Solo puedes cambiar los flujos donde apruebas.');

        $data = $request->validate([
            'steps'                 => ['required', 'array', 'min:1', 'max:15'],
            'steps.*.position'      => ['required', 'string', 'max:50'],
            'steps.*.user_id'       => ['nullable', 'integer'],
            'steps.*.approver_name' => ['nullable', 'string', 'max:255'],
        ], [
            'steps.required'            => 'El flujo debe tener al menos una persona.',
            'steps.min'                 => 'El flujo debe tener al menos una persona.',
            'steps.*.position.required' => 'Cada paso necesita un puesto.',
        ]);

        $people = $this->pickableUsers($user)->keyBy('id');
        $steps  = [];

        foreach (array_values($data['steps']) as $i => $row) {
            $userId = isset($row['user_id']) ? (int) $row['user_id'] : null;
            $name   = trim((string) ($row['approver_name'] ?? ''));

            if ($userId !== null && ! $people->has($userId)) {
                throw ValidationException::withMessages(['steps' => 'Una de las personas elegidas no es del grupo o está inactiva.']);
            }

            // Un lugar sin usuario solo se conserva si ya venía con el nombre de alguien que falta dar de alta.
            if ($userId === null && $name === '') {
                throw ValidationException::withMessages(['steps' => 'Elige a una persona en el paso ' . ($i + 1) . ' o quítalo.']);
            }

            $steps[] = [
                'sequence_order' => $i + 1,
                'position'       => trim($row['position']),
                'approver_name'  => $userId !== null ? $people[$userId]->name : $name,
                'user_id'        => $userId,
            ];
        }

        $ids = array_filter(array_column($steps, 'user_id'));
        if (count($ids) !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['steps' => 'Una persona no puede estar dos veces en el mismo flujo.']);
        }

        DB::transaction(function () use ($investmentEntity, $steps, $user) {
            InvestmentApprovalStep::where('investment_entity_id', $investmentEntity->id)->delete();

            foreach ($steps as $step) {
                InvestmentApprovalStep::create($step + ['investment_entity_id' => $investmentEntity->id]);
            }

            $investmentEntity->update(['flow_edited_by' => $user->id, 'flow_edited_at' => now()]);
        });

        $message = "Se guardó el flujo de {$investmentEntity->name}. Aplica a las solicitudes nuevas; las que ya están en flujo siguen con el suyo.";

        // Si se quitó a sí mismo ya no puede volver a editar este flujo.
        if (! in_array($user->id, $ids, true)) {
            $message .= ' Ya no apareces en este flujo, así que dejarás de poder editarlo.';
        }

        return InvestmentEntity::query()->flowEditableBy($user)->exists()
            ? redirect()->to(route('investment-requests.flows') . '#flujo-' . $investmentEntity->id)->with('success', $message)
            : redirect()->route('investment-requests.my-approvals')->with('success', $message);
    }

    /** Personas que se pueden poner en un flujo: las del grupo que no están inactivas. */
    private function pickableUsers(User $user)
    {
        return User::query()
            ->where('group_id', $user->group_id)
            ->where('status', '!=', 'inactive')
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'status']);
    }
}
