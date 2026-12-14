<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\AiSession;
use App\Models\AiSetting;
use App\Models\SecurityEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Configuração da IA de atendimento (só dono e gestor, garantido na rota). */
class AiSettingsController extends Controller
{
    public function edit(): View
    {
        $settings = AiSetting::current();

        return view('app.settings.ai', [
            'settings' => $settings,
            'used' => $settings->usedThisMonth(),
            'hasKey' => filled(config('services.anthropic.key')),
            'sessions' => AiSession::with('conversation.person:id,uuid,name')->latest('id')->limit(15)->get(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['boolean'],
            'persona_name' => ['required', 'string', 'max:40', 'regex:/^[\pL\s\'-]+$/u'],
            'tone' => ['required', Rule::in(array_keys(AiSetting::TONES))],
            'may_schedule_visits' => ['boolean'],
            'may_quote_prices' => ['boolean'],
            'max_turns' => ['required', 'integer', 'min:2', 'max:40'],
            'greeting' => ['nullable', 'string', 'max:300'],
            'forbidden_topics' => ['nullable', 'string', 'max:500'],
            'handoff_keywords' => ['nullable', 'string', 'max:500'],
        ]);

        $settings = AiSetting::current();
        $settings->enabled = $request->boolean('enabled');
        $settings->persona_name = trim($data['persona_name']);
        $settings->tone = $data['tone'];
        $settings->may_schedule_visits = $request->boolean('may_schedule_visits');
        $settings->may_quote_prices = $request->boolean('may_quote_prices');
        $settings->max_turns = (int) $data['max_turns'];
        $settings->greeting = $data['greeting'] ? trim($data['greeting']) : null;
        $settings->forbidden_topics = $this->list($data['forbidden_topics'] ?? '');
        $settings->handoff_keywords = $this->list($data['handoff_keywords'] ?? '') ?: AiSetting::DEFAULT_HANDOFF_KEYWORDS;
        // A cota mensal vem do plano: não é editável aqui.
        $settings->save();

        SecurityEvent::record('ai.settings_updated', null, ['enabled' => $settings->enabled]);

        return back()->with('status', 'Configuração da IA salva.');
    }

    /** @return list<string> */
    private function list(string $value): array
    {
        return collect(preg_split('/[,\n]/', $value))
            ->map(fn ($v) => Str::limit(trim((string) $v), 40, ''))
            ->filter()->unique()->take(20)->values()->all();
    }
}
