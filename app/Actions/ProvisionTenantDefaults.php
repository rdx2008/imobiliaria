<?php

namespace App\Actions;

use App\Models\LeadSource;
use App\Models\LostReason;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\Tenant;
use App\Support\Tenancy\CurrentTenant;

/** Cria funis, origens de lead e motivos de perda padrão de uma imobiliária nova. */
class ProvisionTenantDefaults
{
    private const PIPELINES = [
        'sale' => ['Venda', [
            ['Novo', 0, 2], ['Em contato', 10, 48], ['Qualificado', 25, null], ['Visita', 40, null],
            ['Proposta', 60, null], ['Ganho', 100, null, 'won'], ['Perdido', 0, null, 'lost'],
        ]],
        'rent' => ['Locação', [
            ['Novo', 0, 2], ['Em contato', 10, 48], ['Visita', 35, null], ['Proposta', 55, null],
            ['Análise de cadastro', 75, null], ['Ganho', 100, null, 'won'], ['Perdido', 0, null, 'lost'],
        ]],
    ];

    private const SOURCES = [
        ['manual', 'Cadastro manual', 'manual'], ['site', 'Site da imobiliária', 'site'],
        ['whatsapp', 'WhatsApp', 'whatsapp'], ['indicacao', 'Indicação', 'referral'],
        ['placa', 'Placa no imóvel', 'manual'], ['instagram', 'Instagram', 'social'],
        ['zap', 'ZAP Imóveis', 'portal'], ['vivareal', 'Viva Real', 'portal'], ['olx', 'OLX', 'portal'],
    ];

    private const LOST_REASONS = [
        'Comprou ou alugou com outra imobiliária', 'Desistiu da mudança', 'Fora do orçamento',
        'Não respondeu', 'Crédito ou cadastro reprovado', 'Contato inválido', 'Outro',
    ];

    public function __construct(private CurrentTenant $context) {}

    public function handle(Tenant $tenant): void
    {
        $this->context->runAs($tenant, function () {
            foreach (self::PIPELINES as $purpose => [$name, $stages]) {
                $pipeline = new Pipeline;
                $pipeline->name = $name;
                $pipeline->purpose = $purpose;
                $pipeline->is_default = $purpose === 'sale';
                $pipeline->save();

                foreach ($stages as $i => $stage) {
                    $row = new PipelineStage;
                    $row->pipeline_id = $pipeline->id;
                    $row->name = $stage[0];
                    $row->position = $i + 1;
                    $row->probability = $stage[1];
                    $row->sla_hours = $stage[2];
                    $row->is_won = ($stage[3] ?? null) === 'won';
                    $row->is_lost = ($stage[3] ?? null) === 'lost';
                    $row->save();
                }
            }

            foreach (self::SOURCES as [$code, $name, $kind]) {
                $source = new LeadSource;
                $source->code = $code;
                $source->name = $name;
                $source->kind = $kind;
                $source->save();
            }

            foreach (self::LOST_REASONS as $i => $name) {
                $reason = new LostReason;
                $reason->name = $name;
                $reason->position = $i + 1;
                $reason->save();
            }
        });
    }
}
