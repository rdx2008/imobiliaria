<?php

namespace App\Actions;

use App\Enums\PropertyStatus;
use App\Models\CommissionRule;
use App\Models\CommissionSplit;
use App\Models\Deal;
use App\Models\Lead;
use App\Models\Property;
use App\Models\Proposal;
use App\Models\SecurityEvent;
use App\Models\TenantUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Negócios e divisão de comissão.
 *
 * - Todo valor em reais é calculado aqui, a partir de percentuais. O cliente
 *   nunca envia o valor de uma parte.
 * - As partes somam exatamente 100% e exatamente o total da comissão (o
 *   arredondamento fica na última parte).
 * - Negócio pago ou cancelado não muda mais. Toda alteração fica registrada.
 */
class DealWorkflow
{
    public const MAX_SPLITS = 8;

    /** Chamado dentro da transação que aceita a proposta. */
    public function openFromProposal(Lead $lead, Proposal $proposal): Deal
    {
        $property = Property::find($proposal->property_id);

        $deal = new Deal;
        $deal->lead_id = $lead->id;
        $deal->property_id = $proposal->property_id;
        $deal->proposal_id = $proposal->id;
        $deal->kind = $proposal->kind;
        $deal->amount_cents = $proposal->amount_cents;
        $deal->commission_percent = $property?->commission_percent;
        $deal->commission_total_cents = $this->commission($deal->amount_cents, $property?->commission_percent);
        $deal->closed_at = now();
        $deal->save();

        $this->writeSplits($deal, $this->defaultSplits($lead, $property));

        return $deal;
    }

    /**
     * @param  list<array{role: string, member: ?string, label: ?string, percent: string}>  $rows  já validados no formato
     */
    public function update(Deal $deal, int $amountCents, ?string $commissionPercent, array $rows): Deal
    {
        return DB::transaction(function () use ($deal, $amountCents, $commissionPercent, $rows) {
            $deal = Deal::whereKey($deal->id)->lockForUpdate()->firstOrFail();
            $this->assertEditable($deal);

            $splits = [];
            $sum = 0; // em centésimos de ponto percentual

            foreach ($rows as $i => $row) {
                $userId = null;

                if (in_array($row['role'], CommissionSplit::NEEDS_USER, true)) {
                    // Só gente desta imobiliária (o escopo do tenant garante) pode receber parte.
                    $userId = TenantUser::where('uuid', (string) $row['member'])->value('user_id');

                    if (! $userId) {
                        throw ValidationException::withMessages(["splits.$i.member" => 'Escolha uma pessoa da equipe para esta parte.']);
                    }
                }

                $hundredths = (int) round(((float) str_replace(',', '.', $row['percent'])) * 100);
                $sum += $hundredths;
                $splits[] = [
                    'role' => $row['role'], 'user_id' => $userId,
                    'label' => $row['role'] === 'parceiro' ? ($row['label'] ?: null) : null,
                    'percent' => number_format($hundredths / 100, 2, '.', ''),
                ];
            }

            if ($sum !== 10000) {
                throw ValidationException::withMessages(['splits' => 'As partes precisam somar 100%. Hoje somam '.number_format($sum / 100, 2, ',', '.').'%.']);
            }

            $before = ['amount' => $deal->amount_cents, 'commission' => $deal->commission_total_cents];

            $deal->amount_cents = $amountCents;
            $deal->commission_percent = $commissionPercent;
            $deal->commission_total_cents = $this->commission($amountCents, $commissionPercent);
            $deal->save();

            $deal->splits()->delete();
            $this->writeSplits($deal, $splits);

            SecurityEvent::record('deal.updated', null, [
                'deal' => $deal->uuid, 'before' => $before,
                'after' => ['amount' => $deal->amount_cents, 'commission' => $deal->commission_total_cents],
                'splits' => array_map(fn ($s) => [$s['role'], $s['user_id'], $s['percent']], $splits),
            ]);

            return $deal->load('splits');
        });
    }

    public function transition(Deal $deal, string $action, ?string $reason = null): Deal
    {
        $definition = Deal::ACTIONS[$action] ?? null;
        abort_unless($definition, 422);

        return DB::transaction(function () use ($deal, $action, $definition, $reason) {
            $deal = Deal::whereKey($deal->id)->lockForUpdate()->firstOrFail();

            if (! in_array($deal->status, $definition[0], true)) {
                throw ValidationException::withMessages(['action' => 'Um negócio "'.mb_strtolower($deal->statusLabel()).'" não aceita esta ação.']);
            }

            $from = $deal->status;
            $deal->status = $definition[1];

            $property = Property::whereKey($deal->property_id)->lockForUpdate()->first();

            if ($action === 'sign') {
                $deal->signed_at = now();
                $this->moveProperty($property, [PropertyStatus::Reserved, PropertyStatus::Available], $deal->kind === 'rent' ? PropertyStatus::Rented : PropertyStatus::Sold);
            } elseif ($action === 'pay') {
                $deal->paid_at = now();
            } else {
                $deal->cancelled_at = now();
                $deal->cancel_reason = $reason;
                // Só devolve ao mercado o imóvel que este fluxo tirou.
                $this->moveProperty($property, [PropertyStatus::Reserved, PropertyStatus::Sold, PropertyStatus::Rented], PropertyStatus::Available);
            }

            $deal->save();
            SecurityEvent::record('deal.status_changed', null, ['deal' => $deal->uuid, 'from' => $from, 'to' => $deal->status]);

            return $deal;
        });
    }

    /**
     * Partes iniciais pela regra da imobiliária. A parte de quem não está ativo na
     * equipe (ou de papel sem pessoa) vai para a imobiliária; ela fica sempre por último.
     *
     * @return list<array{role: string, user_id: ?int, label: ?string, percent: string}>
     */
    private function defaultSplits(Lead $lead, ?Property $property): array
    {
        $rule = CommissionRule::current();
        $splits = [];
        $agency = 10000;

        foreach ([
            'vendedor' => [$rule->seller_percent, $lead->assigned_user_id],
            'captador' => [$rule->captor_percent, $property?->captured_by_user_id],
        ] as $role => [$percent, $userId]) {
            $hundredths = CommissionRule::hundredths($percent);

            if ($hundredths <= 0 || ! $userId || ! TenantUser::where('user_id', $userId)->where('is_active', true)->exists()) {
                continue;
            }

            $agency -= $hundredths;
            $splits[] = ['role' => $role, 'user_id' => (int) $userId, 'label' => null, 'percent' => number_format($hundredths / 100, 2, '.', '')];
        }

        if ($agency > 0 || $splits === []) {
            $splits[] = ['role' => 'imobiliaria', 'user_id' => null, 'label' => null, 'percent' => number_format(max($agency, 0) / 100, 2, '.', '')];
        }

        return $splits;
    }

    private function assertEditable(Deal $deal): void
    {
        if (! $deal->isEditable()) {
            throw ValidationException::withMessages(['deal' => 'Negócio '.mb_strtolower($deal->statusLabel()).' não pode mais ser alterado.']);
        }
    }

    /** Comissão em centavos, com aritmética inteira (percentual em centésimos). */
    private function commission(int $amountCents, null|string|float $percent): int
    {
        return $percent === null ? 0 : intdiv($amountCents * (int) round(((float) $percent) * 100) + 5000, 10000);
    }

    /** @param  list<array{role: string, user_id: ?int, label: ?string, percent: string}>  $splits */
    private function writeSplits(Deal $deal, array $splits): void
    {
        $left = $deal->commission_total_cents;
        $last = count($splits) - 1;

        foreach ($splits as $i => $data) {
            $amount = $i === $last ? $left : intdiv($deal->commission_total_cents * (int) round(((float) $data['percent']) * 100), 10000);
            $left -= $amount;

            $split = new CommissionSplit;
            $split->deal_id = $deal->id;
            $split->user_id = $data['user_id'];
            $split->role = $data['role'];
            $split->label = $data['label'];
            $split->percent = $data['percent'];
            $split->amount_cents = $amount;
            $split->save();
        }
    }

    /** @param  list<PropertyStatus>  $from */
    private function moveProperty(?Property $property, array $from, PropertyStatus $to): void
    {
        if ($property && in_array($property->status, $from, true)) {
            $property->status = $to;
            $property->status_changed_at = now();
            $property->save();
        }
    }
}
