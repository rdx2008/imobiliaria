<?php

namespace App\Enums;

enum LeadEventType: string
{
    case Created = 'created';
    case Assigned = 'assigned';
    case Reassigned = 'reassigned';
    case StageChanged = 'stage_changed';
    case Note = 'note';
    case Call = 'call';
    case Whatsapp = 'whatsapp';
    case Email = 'email';
    case VisitScheduled = 'visit_scheduled';
    case VisitUpdated = 'visit_updated';
    case Proposal = 'proposal';
    case ProposalUpdated = 'proposal_updated';
    case Won = 'won';
    case Lost = 'lost';
    case Reopened = 'reopened';
    case Updated = 'updated';
    case SlaBreached = 'sla_breached';
    case Unassigned = 'unassigned';
    case AiHandoff = 'ai_handoff';

    public function label(): string
    {
        return match ($this) {
            self::Created => 'Lead criado',
            self::Assigned => 'Atribuído',
            self::Reassigned => 'Transferido',
            self::StageChanged => 'Mudou de etapa',
            self::Note => 'Anotação',
            self::Call => 'Ligação',
            self::Whatsapp => 'WhatsApp',
            self::Email => 'E-mail',
            self::VisitScheduled => 'Visita agendada',
            self::VisitUpdated => 'Visita atualizada',
            self::Proposal => 'Proposta registrada',
            self::ProposalUpdated => 'Proposta atualizada',
            self::Won => 'Negócio ganho',
            self::Lost => 'Lead perdido',
            self::Reopened => 'Lead reaberto',
            self::Updated => 'Dados atualizados',
            self::SlaBreached => 'Prazo de primeiro contato estourado',
            self::Unassigned => 'Ficou sem responsável',
            self::AiHandoff => 'IA passou para o corretor',
        };
    }

    /** Interações que contam como primeira resposta ao lead. */
    public function isContact(): bool
    {
        return in_array($this, [self::Call, self::Whatsapp, self::Email], true);
    }

    /** Tipos que o usuário registra manualmente na linha do tempo. */
    public static function manual(): array
    {
        return [self::Note, self::Call, self::Whatsapp, self::Email];
    }
}
