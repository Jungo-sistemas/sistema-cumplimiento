<?php

namespace App\Cascadeo\Http\Controllers;

use App\Cascadeo\Models\KpiPeriodClosure;
use App\Cascadeo\Models\KpiResult;
use App\Cascadeo\Models\KpiResultSubmission;
use App\Cascadeo\Models\KpiTarget;
use App\Cascadeo\Services\CaptureRights;
use App\Cascadeo\Services\KpiValueWriter;
use App\Cascadeo\Services\Period;
use App\Cascadeo\Services\Scorecard;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/**
 * Captura con validación (25 nov 2026): "Mis capturas" para quien captura reales sin ser admin
 * (gerentes de zona, RH, proyectos) y "Por validar" para quien valida (dirección, admin). Ver
 * CaptureRights. Lo capturado aquí no cuenta en la boleta hasta que se valida, salvo lo que
 * captura quien puede validarlo (dirección en su rama): eso se valida al guardar.
 */
class CascadeoSubmissionController extends Controller
{
    public function __construct(private CaptureRights $rights) {}

    public function index(Request $request)
    {
        $user       = $request->user();
        $capturable = $this->rights->capturable($user);
        abort_if($capturable->isEmpty(), 403);

        $period  = Period::fromRequest($request);
        $nodeIds = $capturable->keys();

        $where   = fn ($q) => $q->whereIn('org_node_id', $nodeIds)->where('year', $period->year)->where('month', $period->month);
        $targets = KpiTarget::where($where)->get()->keyBy(fn ($t) => "{$t->org_node_id}-{$t->kpi_definition_id}");
        $results = KpiResult::where($where)->where('week', KpiResult::WEEK_MONTHLY)->get()->keyBy(fn ($r) => "{$r->org_node_id}-{$r->kpi_definition_id}");
        // La última captura de cada nodo y KPI en el mes
        $submissions = KpiResultSubmission::with('reviewedBy:id,name')->where($where)->orderBy('id')->get()
            ->keyBy(fn ($s) => "{$s->org_node_id}-{$s->kpi_definition_id}");

        $company = $capturable->first()['node']->company_id;

        return view('cascadeo.submissions', [
            'capturable'  => $capturable,
            'targets'     => $targets,
            'results'     => $results,
            'submissions' => $submissions,
            'isClosed'    => KpiPeriodClosure::isMonthClosed($company, $period->year, $period->month),
            // Dirección valida lo de su rama: lo que captura se guarda directo
            'direct'      => $this->rights->isValidator($user),
            'periods'     => $period->options(),
            'period'      => $period->key(),
            'periodLabel' => $period->label(),
        ]);
    }

    public function store(Request $request)
    {
        $user       = $request->user();
        $capturable = $this->rights->capturable($user);
        abort_if($capturable->isEmpty(), 403);

        $period = Period::fromRequest($request);
        $back   = route('cascadeo.submissions.index', ['periodo' => $period->key()]);

        $company = $capturable->first()['node']->company_id;
        if (KpiPeriodClosure::isMonthClosed($company, $period->year, $period->month)) {
            return redirect($back)->with('error', "{$period->label()} está cerrado: ya no se captura.");
        }

        $errors = [];
        $saved  = 0;
        $direct = [];
        foreach ((array) $request->input('values', []) as $nodeId => $kpis) {
            $entry = $capturable->get((int) $nodeId);
            foreach ((array) $kpis as $definitionId => $raw) {
                $raw = trim((string) $raw);
                $row = $entry ? $entry['kpis']->firstWhere('kpi_definition_id', (int) $definitionId) : null;
                if ($raw === '' || ! $row) {
                    continue;   // vacío no cambia nada; un KPI que no le toca se ignora
                }

                $value = KpiValueWriter::parseNumber($raw);
                if ($value === null) {
                    $errors[] = sprintf('%s · %s: "%s" no es un número.', Scorecard::responsibleName($entry['node']), $row->display_name, $raw);
                    continue;
                }

                $keys = ['org_node_id' => (int) $nodeId, 'kpi_definition_id' => (int) $definitionId, 'year' => $period->year, 'month' => $period->month];

                // Sin cambio contra lo pendiente o lo ya validado: no se vuelve a mandar
                $pending = KpiResultSubmission::where($keys)->where('status', KpiResultSubmission::PENDING)->first();
                $current = $pending?->value ?? KpiResult::where($keys)->where('week', KpiResult::WEEK_MONTHLY)->value('value');
                if ($current !== null && abs((float) $current - $value) < 0.00001) {
                    continue;
                }

                $note = trim((string) $request->input("notes.{$nodeId}.{$definitionId}")) ?: null;
                $submission = KpiResultSubmission::updateOrCreate(
                    $keys + ['status' => KpiResultSubmission::PENDING],
                    ['value' => $value, 'note' => $note, 'submitted_by' => $user->id]
                );
                // Quien puede validarla (dirección en su rama) no se la manda a sí mismo: se guarda directo
                if ($this->rights->canValidate($user, $submission)) {
                    $direct[] = $submission;
                }
                $saved++;
            }
        }

        if ($errors) {
            return redirect($back)->withInput()->with('capture_errors', $errors);
        }

        $direct = collect($direct);
        if ($direct->isNotEmpty()) {
            $result = $this->rights->approve($direct->each->load('node', 'submittedBy'), $user);
            if ($result['errors']) {
                return redirect($back)->with('capture_errors', $result['errors']);
            }
        }
        $pending = $saved - $direct->count();

        return redirect($back)->with('success', match (true) {
            $saved === 0       => 'No hubo cambios que mandar.',
            $pending === 0     => "Se guardaron {$saved} valores: ya cuentan en la boleta.",
            $direct->isEmpty() => "Se mandaron {$saved} valores a validar. Cuentan en la boleta cuando se validen.",
            default            => "Se guardaron {$direct->count()} valores (ya cuentan) y {$pending} quedaron por validar.",
        });
    }

    public function validations(Request $request)
    {
        $user = $request->user();
        abort_unless($this->rights->isValidator($user), 403);

        return view('cascadeo.validations', [
            'pending' => $this->rights->pendingFor($user),
            'recent'  => KpiResultSubmission::with(['node', 'definition', 'submittedBy:id,name', 'reviewedBy:id,name'])
                ->where('status', '!=', KpiResultSubmission::PENDING)
                ->where('reviewed_by', $user->id)
                ->latest('reviewed_at')->limit(15)->get(),
        ]);
    }

    public function decide(Request $request)
    {
        $user = $request->user();
        abort_unless($this->rights->isValidator($user), 403);
        $back = route('cascadeo.validations.index');

        // Rechazar una, con motivo
        if ($rejectId = $request->input('rechazar')) {
            $submission = KpiResultSubmission::where('status', KpiResultSubmission::PENDING)->findOrFail((int) $rejectId);
            abort_unless($this->rights->canValidate($user, $submission), 403);

            $note = trim((string) $request->input("motivo.{$submission->id}"));
            if ($note === '') {
                return redirect($back)->with('capture_errors', ['Para rechazar escribe el motivo: le llega a quien capturó.']);
            }
            $this->rights->reject($submission, $user, $note);

            return redirect($back)->with('success', 'Captura rechazada. Quien la capturó ve el motivo y puede corregirla.');
        }

        // Validar las marcadas
        $ids = array_map('intval', (array) $request->input('validar', []));
        $submissions = KpiResultSubmission::with('node', 'submittedBy')
            ->where('status', KpiResultSubmission::PENDING)
            ->whereIn('id', $ids)
            ->get()
            ->filter(fn ($s) => $this->rights->canValidate($user, $s));

        if ($submissions->isEmpty()) {
            return redirect($back)->with('capture_errors', ['Marca al menos una captura para validar.']);
        }

        $result = $this->rights->approve($submissions, $user);

        return redirect($back)
            ->with('success', "{$result['validated']} capturas validadas: ya cuentan en la boleta.")
            ->with('capture_errors', $result['errors'] ?: null);
    }
}
