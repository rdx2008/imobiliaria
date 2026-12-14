<?php

namespace App\Http\Controllers\App;

use App\Actions\AgentAlerts;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Avisos do próprio usuário. Não há parâmetro de usuário nem de aviso nas
 * rotas: o alvo é sempre quem está logado, dentro da imobiliária atual.
 */
class AlertController extends Controller
{
    public function readAll(Request $request, AgentAlerts $alerts): RedirectResponse
    {
        $alerts->markRead($request->user()->id);

        return back();
    }

    public function preferences(Request $request): RedirectResponse
    {
        $user = $request->user();
        $user->alert_email = $request->boolean('alert_email');
        $user->alert_whatsapp = $request->boolean('alert_whatsapp');
        $user->save();

        return back()->with('status', 'Preferências de aviso salvas.');
    }
}
