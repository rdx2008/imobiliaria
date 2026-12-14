<?php

namespace App\Http\Controllers\App;

use App\Enums\LeadStatus;
use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\Pipeline;
use App\Models\Property;
use App\Models\Visit;
use App\Support\LeadMetrics;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Painel do gestor (atualiza sozinho a cada 30 s) e relatórios com exportação CSV.
 * Só dono e gestor, garantido na rota.
 */
class ManagementController extends Controller
{
    public function dashboard(Request $request, LeadMetrics $metrics): View
    {
        $today = today();

        $data = [
            'leadsToday' => Lead::with('source:id,name')->whereDate('created_at', $today)->get(['id', 'source_id'])
                ->groupBy(fn ($l) => $l->source?->name ?? 'Não informada')->map->count()->sortDesc(),
            'breaching' => Lead::with(['person:id,uuid,name', 'assignee:id,name'])
                ->where('status', LeadStatus::Assigned->value)->whereNull('first_responded_at')
                ->where('first_response_due_at', '<', now())->orderBy('first_response_due_at')->limit(20)->get(),
            'unassigned' => Lead::with('person:id,uuid,name')->where('status', LeadStatus::New->value)
                ->latest('id')->limit(20)->get(),
            'pipelines' => Pipeline::with('stages')->orderByDesc('is_default')->get(),
            'stageCounts' => Lead::whereIn('status', LeadStatus::openValues())
                ->selectRaw('stage_id, count(*) as total')->groupBy('stage_id')->pluck('total', 'stage_id'),
            'members' => $metrics->byMember(now()->subDays(30), now()),
            'staleProperties' => Property::where('status', 'available')
                ->whereNotIn('id', Visit::where('scheduled_at', '>=', now()->subDays(30))->whereIn('status', ['done', 'scheduled', 'confirmed'])->select('property_id'))
                ->where('created_at', '<', now()->subDays(30))
                ->orderBy('code')->limit(10)->get(['id', 'uuid', 'code', 'title']),
            'updatedAt' => now(),
        ];

        // Atualização automática: o JS pede só o miolo da página.
        if ($request->boolean('parcial')) {
            return view('app.management.dashboard-body', $data);
        }

        return view('app.management.dashboard', $data);
    }

    public function reports(Request $request, LeadMetrics $metrics): View
    {
        [$from, $to, $period] = $this->period($request);

        return view('app.management.reports', [
            'members' => $metrics->byMember($from, $to),
            'sources' => $metrics->bySource($from, $to),
            'from' => $from,
            'to' => $to,
            'period' => $period,
        ]);
    }

    public function export(Request $request, LeadMetrics $metrics): StreamedResponse
    {
        [$from, $to] = $this->period($request);
        $type = $request->validate(['tipo' => ['required', Rule::in(['corretores', 'origens'])]])['tipo'];

        $rows = $type === 'corretores'
            ? $metrics->byMember($from, $to)->map(fn ($r) => [
                $r['member']->user->name, $r['received'], $r['open'], $r['avg_response_min'] ?? '', $r['breaches'],
                $r['visits'], $r['proposals'], $r['won'], $r['lost'],
            ])
            : $metrics->bySource($from, $to)->map(fn ($r) => [$r['source'], $r['leads'], $r['won'], $r['lost'], $r['conversion']]);

        $header = $type === 'corretores'
            ? ['Corretor', 'Leads recebidos', 'Em aberto', 'Tempo médio 1ª resposta (min)', 'SLA estourado', 'Visitas', 'Propostas', 'Ganhos', 'Perdidos']
            : ['Origem', 'Leads', 'Ganhos', 'Perdidos', 'Conversão (%)'];

        $filename = 'relatorio-'.$type.'-'.$from->format('Ymd').'-'.$to->format('Ymd').'.csv';

        return response()->streamDownload(function () use ($header, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // BOM: o Excel abre os acentos corretamente.
            fputcsv($out, $header, ';');

            foreach ($rows as $row) {
                fputcsv($out, array_map([self::class, 'csvSafe'], $row), ';');
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Neutraliza injeção de fórmula em planilhas (S-57): =, +, -, @, tab e CR no início. */
    public static function csvSafe(mixed $value): string
    {
        $value = (string) $value;

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) && ! is_numeric($value)
            ? "'".$value
            : $value;
    }

    /** @return array{0: Carbon, 1: Carbon, 2: array} */
    private function period(Request $request): array
    {
        $v = $request->validate([
            'de' => ['nullable', 'date_format:Y-m-d'],
            'ate' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:de'],
        ]);

        $from = isset($v['de']) ? Carbon::parse($v['de'])->startOfDay() : now()->subDays(29)->startOfDay();
        $to = isset($v['ate']) ? Carbon::parse($v['ate'])->endOfDay() : now()->endOfDay();

        // Período máximo de um ano: protege o banco de consultas gigantes.
        if ($from->diffInDays($to) > 366) {
            $from = $to->copy()->subDays(366)->startOfDay();
        }

        return [$from, $to, ['de' => $from->toDateString(), 'ate' => $to->toDateString()]];
    }
}
