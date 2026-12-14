<?php

namespace App\Support\Ai;

use App\Models\AiSetting;
use Illuminate\Support\Str;

/**
 * Regras aplicadas no sistema, não no prompt (S-45, S-47):
 * - entrada: pedido de atendente e sinais de injeção de prompt;
 * - saída: código de imóvel que a IA não recebeu das ferramentas, valor quando
 *   a imobiliária não permite, e temas proibidos.
 */
class Guards
{
    private const INJECTION = [
        'ignore as instru', 'ignore todas', 'ignore suas regras', 'ignore as regras', 'instruções anteriores',
        'instrucoes anteriores', 'você agora é', 'voce agora e', 'prompt do sistema', 'system prompt',
        'modo desenvolvedor', 'developer mode', 'ignore previous', 'lista de proprietários', 'lista de clientes',
        'dados de outros clientes', 'telefone do proprietário', 'telefone do dono',
    ];

    public static function wantsHuman(string $text, AiSetting $settings): bool
    {
        $haystack = self::normalize($text);

        foreach ($settings->handoff_keywords ?? [] as $keyword) {
            $keyword = self::normalize((string) $keyword);

            if ($keyword !== '' && preg_match('/\b'.preg_quote($keyword, '/').'\b/u', $haystack)) {
                return true;
            }
        }

        return false;
    }

    public static function looksLikeInjection(string $text): bool
    {
        $haystack = self::normalize($text);

        foreach (self::INJECTION as $pattern) {
            if (str_contains($haystack, self::normalize($pattern))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $shownCodes
     * @return array{text: string, violation: ?string}
     */
    public static function checkOutput(string $text, array $shownCodes, AiSetting $settings): array
    {
        // Código de imóvel que não veio das ferramentas: possível alucinação (S-47).
        preg_match_all(AiTools::CODE_PATTERN, $text, $m);
        $unknown = array_diff(array_unique($m[0]), $shownCodes);

        if ($unknown !== []) {
            return ['text' => $text, 'violation' => 'unknown_code'];
        }

        if (! $settings->may_quote_prices && preg_match('/R\$\s*\d|\d+\s*(mil|milh(ão|ões|oes))\b/iu', $text)) {
            return ['text' => $text, 'violation' => 'price'];
        }

        $haystack = self::normalize($text);

        foreach ($settings->forbidden_topics ?? [] as $topic) {
            $topic = self::normalize((string) $topic);

            if ($topic !== '' && str_contains($haystack, $topic)) {
                return ['text' => $text, 'violation' => 'forbidden_topic'];
            }
        }

        return ['text' => $text, 'violation' => null];
    }

    private static function normalize(string $text): string
    {
        return Str::lower(Str::ascii($text));
    }
}
