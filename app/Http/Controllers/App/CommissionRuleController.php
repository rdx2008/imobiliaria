<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\CommissionRule;
use App\Models\SecurityEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Regra padrão de divisão de comissão (só dono e gestor, pela rota).
 * Vale para os negócios abertos depois da alteração; os já abertos não mudam.
 */
class CommissionRuleController extends Controller
{
    public function edit(): View
    {
        return view('app.settings.commission', ['rule' => CommissionRule::current()]);
    }

    public function update(Request $request): RedirectResponse
    {
        $percent = ['required', 'string', 'max:6', 'regex:/^\d{1,3}([.,]\d{1,2})?$/'];
        $data = $request->validate(['seller_percent' => $percent, 'captor_percent' => $percent], [
            '*.regex' => 'Use um percentual como 30 ou 12,5.',
        ]);

        $seller = CommissionRule::hundredths(str_replace(',', '.', $data['seller_percent']));
        $captor = CommissionRule::hundredths(str_replace(',', '.', $data['captor_percent']));

        if ($seller > 10000 || $captor > 10000 || $seller + $captor > 10000) {
            throw ValidationException::withMessages(['seller_percent' => 'Vendedor e captador juntos não podem passar de 100%.']);
        }

        $rule = CommissionRule::first() ?? new CommissionRule;
        $before = $rule->exists ? [(string) $rule->seller_percent, (string) $rule->captor_percent] : null;

        $rule->seller_percent = number_format($seller / 100, 2, '.', '');
        $rule->captor_percent = number_format($captor / 100, 2, '.', '');
        $rule->updated_by_user_id = $request->user()->id;
        $rule->save();

        SecurityEvent::record('commission.rule_updated', null, [
            'before' => $before, 'after' => [$rule->seller_percent, $rule->captor_percent],
        ]);

        return back()->with('status', 'Regra salva. Vale para os próximos negócios; os já abertos não mudam.');
    }
}
