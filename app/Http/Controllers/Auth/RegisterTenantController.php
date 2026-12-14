<?php

namespace App\Http\Controllers\Auth;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\SecurityEvent;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\View\View;

/**
 * Cadastro de nova imobiliária com teste grátis.
 * Cria usuário, tenant e vínculo de dono. Nenhum campo de papel,
 * status ou plano vem do formulário.
 */
class RegisterTenantController extends Controller
{
    public function create(): View
    {
        return view('auth.register');
    }

    public function store(Request $request, CurrentTenant $context): RedirectResponse
    {
        $data = $request->validate([
            'company' => ['required', 'string', 'min:2', 'max:120'],
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'confirmed', PasswordRule::defaults()],
            'terms' => ['accepted'],
        ]);

        $user = DB::transaction(function () use ($data, $context) {
            $user = User::create([
                'name' => $data['name'],
                'email' => Str::lower($data['email']),
                'password' => $data['password'],
            ]);

            $tenant = new Tenant(['name' => $data['company'], 'slug' => $this->uniqueSlug($data['company'])]);
            $tenant->status = 'trial';
            $tenant->trial_ends_at = now()->addDays(14);
            $tenant->save();

            $context->runAs($tenant, function () use ($user): void {
                $membership = new TenantUser;
                $membership->user_id = $user->id;
                $membership->role = Role::Owner;
                $membership->save();
            });

            $user->forceFill(['last_tenant_id' => $tenant->id])->save();

            SecurityEvent::record('tenant.created', $user, ['tenant' => $tenant->uuid], $tenant->id);

            return $user;
        });

        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put('current_tenant_id', $user->last_tenant_id);

        return redirect()->route('app.dashboard');
    }

    private function uniqueSlug(string $company): string
    {
        $base = Str::slug($company) ?: 'imobiliaria';
        $slug = $base;

        while (Tenant::withTrashed()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.Str::lower(Str::random(5));
        }

        return $slug;
    }
}
