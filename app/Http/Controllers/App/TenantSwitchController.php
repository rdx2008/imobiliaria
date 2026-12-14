<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\SecurityEvent;
use App\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class TenantSwitchController extends Controller
{
    public function __invoke(Request $request, Tenant $tenant): RedirectResponse
    {
        $user = $request->user();

        // Sem vínculo ativo: 404, para não confirmar que a imobiliária existe.
        abort_unless($user->activeMembershipIn($tenant->id), 404);

        $request->session()->migrate(true);
        $request->session()->put('current_tenant_id', $tenant->id);
        $user->forceFill(['last_tenant_id' => $tenant->id])->save();

        SecurityEvent::record('tenant.switched', $user, [], $tenant->id);

        return redirect()->route('app.dashboard');
    }
}
