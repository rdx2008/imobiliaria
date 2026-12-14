<?php

namespace App\Enums;

/**
 * Situação do lead (escopo 5.2). A etapa do funil (pipeline_stages) dá o detalhe;
 * a situação diz em que ponto do atendimento ele está.
 * `ai_handling`: a IA está atendendo pelo WhatsApp; o prazo do corretor só
 * começa a contar na passagem (handoff).
 */
enum LeadStatus: string
{
    case New = 'new';
    case AiHandling = 'ai_handling';
    case Assigned = 'assigned';
    case InContact = 'in_contact';
    case Won = 'won';
    case Lost = 'lost';

    public function label(): string
    {
        return match ($this) {
            self::New => 'Sem responsável',
            self::AiHandling => 'Com a IA',
            self::Assigned => 'Aguardando contato',
            self::InContact => 'Em atendimento',
            self::Won => 'Ganho',
            self::Lost => 'Perdido',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::New => 'danger',
            self::AiHandling => 'info',
            self::Assigned => 'warning',
            self::InContact => 'primary',
            self::Won => 'success',
            self::Lost => 'dark',
        };
    }

    public function isOpen(): bool
    {
        return ! in_array($this, [self::Won, self::Lost], true);
    }

    /** @return list<string> */
    public static function openValues(): array
    {
        return [self::New->value, self::AiHandling->value, self::Assigned->value, self::InContact->value];
    }
}
