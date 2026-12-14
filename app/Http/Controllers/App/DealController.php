<?php

namespace App\Http\Controllers\App;

use App\Actions\DealWorkflow;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\CommissionSplit;
use App\Models\Deal;
use App\Models\TenantUser;
use App\Support\Money;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Negócios e comissões.
 *
 * - Lista, detalhe e alterações: dono, gestor e financeiro (papel exigido na rota).
 *   Editar valores e cancelar: só dono e gestor. Marcar assinado/pago: também o financeiro.
 * - "Minhas comissões": qualquer pessoa, e sempre só as próprias partes. Não há
 *   parâmetro de usuário: o alvo é quem está logado.
 */
class DealController extends Controller
{
    public function __construct(private CurrentTenant $context, private DealWorkflow $workflow) {}

    public function index(Request $request): View
    {
        $status = array_key_exists($request->query('situacao'), Deal::STATUSES) ? $request->query('situacao') : null;

        $deals = Deal::with(['property:id,uuid,code,title', 'lead:id,uuid,person_id,assigned_user_id', 'lead.person:id,name', 'lead.assignee:id,name'])
            ->when($status, fn ($q) => $q->where('status', $status))
            ->orderByDesc('closed_at')->paginate(30)->withQueryString();

        $totals = Deal::where('status', '!=', 'cancelled')
            ->selectRaw('count(*) as deals, coalesce(sum(amount_cents), 0) as amount, coalesce(sum(commission_total_cents), 0) as commission')
            ->first();

        return view('app.deals.index', compact('deals', 'status', 'totals'));
    }

    public function show(Deal $deal): View
    {
        $deal->load(['property', 'lead.person:id,name', 'lead.assignee:id,name', 'splits.user:id,name']);

        return view('app.deals.show', [
            'deal' => $deal,
            'members' => TenantUser::with('user:id,name')->where('is_active', true)->get()->sortBy('user.name'),
            'memberByUser' => TenantUser::pluck('uuid', 'user_id'),
            'canEdit' => $this->isManager() && $deal->isEditable(),
            'isManager' => $this->isManager(),
            'currentTenantName' => $this->context->get()->name,
        ]);
    }

    public function update(Request $request, Deal $deal): RedirectResponse
    {
        $v = $request->validate([
            'amount' => ['required', 'string', 'max:20', 'regex:'.Money::INPUT_REGEX],
            'commission_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'splits' => ['required', 'array', 'max:20'],
            'splits.*.role' => ['nullable', Rule::in(array_keys(CommissionSplit::ROLES))],
            'splits.*.member' => ['nullable', 'uuid'],
            'splits.*.label' => ['nullable', 'string', 'max:80'],
            'splits.*.percent' => ['nullable', 'string', 'regex:/^\d{1,3}([.,]\d{1,2})?$/'],
        ]);

        // Linhas em branco do formulário são ignoradas.
        $rows = array_values(array_filter($v['splits'], fn ($row) => filled($row['role'] ?? null) && filled($row['percent'] ?? null)));

        if ($rows === [] || count($rows) > DealWorkflow::MAX_SPLITS) {
            throw ValidationException::withMessages(['splits' => 'Informe de 1 a '.DealWorkflow::MAX_SPLITS.' partes.']);
        }

        $amount = Money::toCents($v['amount']);

        if (! $amount) {
            throw ValidationException::withMessages(['amount' => 'Informe o valor do negócio.']);
        }

        $this->workflow->update($deal, $amount, isset($v['commission_percent']) ? (string) $v['commission_percent'] : null, array_map(fn ($row) => [
            'role' => $row['role'], 'member' => $row['member'] ?? null, 'label' => $row['label'] ?? null, 'percent' => $row['percent'],
        ], $rows));

        return redirect()->route('app.deals.show', $deal)->with('status', 'Negócio atualizado.');
    }

    public function transition(Request $request, Deal $deal): RedirectResponse
    {
        $v = $request->validate([
            'action' => ['required', Rule::in(array_keys(Deal::ACTIONS))],
            'reason' => ['nullable', 'required_if:action,cancel', 'string', 'max:300'],
        ], ['reason.required_if' => 'Diga o motivo do cancelamento.']);

        // Cancelar mexe em dinheiro e no imóvel: só dono e gestor.
        abort_if($v['action'] === 'cancel' && ! $this->isManager(), 403);

        $this->workflow->transition($deal, $v['action'], $v['reason'] ?? null);

        return redirect()->route('app.deals.show', $deal)->with('status', 'Situação atualizada.');
    }

    /** Partes do próprio usuário. */
    public function mine(Request $request): View
    {
        $splits = CommissionSplit::with(['deal.property:id,code,title'])
            ->where('user_id', $request->user()->id)
            ->whereHas('deal')
            ->latest('id')->paginate(30);

        $sum = fn (array $statuses) => (int) CommissionSplit::where('user_id', $request->user()->id)
            ->whereHas('deal', fn ($q) => $q->whereIn('status', $statuses))->sum('amount_cents');

        return view('app.deals.mine', ['splits' => $splits, 'pending' => $sum(['open', 'signed']), 'paid' => $sum(['paid'])]);
    }

    private function isManager(): bool
    {
        return (bool) $this->context->membership()?->hasRole(Role::Owner, Role::Manager);
    }
}
