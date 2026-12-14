<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Configuração da IA de atendimento (uma linha por imobiliária). */
class AiSetting extends Model
{
    use BelongsToTenant;

    protected $fillable = [];

    public const TONES = ['friendly' => 'Simpático', 'formal' => 'Formal', 'direct' => 'Direto'];

    public const DEFAULT_HANDOFF_KEYWORDS = ['atendente', 'corretor', 'humano', 'pessoa de verdade', 'falar com alguém'];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'may_schedule_visits' => 'boolean',
            'may_quote_prices' => 'boolean',
            'forbidden_topics' => 'array',
            'handoff_keywords' => 'array',
        ];
    }

    /** Configuração da imobiliária atual; cria a padrão (desligada) se não existir. */
    public static function current(): self
    {
        $settings = self::first();

        if (! $settings) {
            $settings = new self;
            $settings->handoff_keywords = self::DEFAULT_HANDOFF_KEYWORDS;
            $settings->forbidden_topics = ['desconto', 'financiamento aprovado', 'política'];
            $settings->save();
            $settings->refresh();
        }

        return $settings;
    }

    public function usedThisMonth(): int
    {
        return AiSession::where('started_at', '>=', now()->startOfMonth())->count();
    }
}
