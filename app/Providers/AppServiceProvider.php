<?php

namespace App\Providers;

use App\Models\Tenant;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\View;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(\App\Support\WhatsApp\WhatsAppGateway::class, fn () => config('services.whatsapp.driver') === 'cloud'
            ? new \App\Support\WhatsApp\CloudApiGateway
            : new \App\Support\WhatsApp\LogGateway);

        $this->app->bind(\App\Support\Ai\AiClient::class, \App\Support\Ai\OpenAiClient::class);

        // Um contexto de tenant por requisição ou job (reiniciado entre eles).
        $this->app->scoped(CurrentTenant::class);
    }

    public function boot(): void
    {
        $production = $this->app->isProduction();

        // Em desenvolvimento, erros de mass assignment e lazy loading quebram na hora.
        Model::shouldBeStrict(! $production);

        if ($production) {
            URL::forceHttps();
        }

        Password::defaults(function () use ($production) {
            $rule = Password::min(12)->max(128)->letters()->mixedCase()->numbers();

            // Consulta a base de senhas vazadas (k-anonimidade) só em produção.
            return $production ? $rule->uncompromised() : $rule;
        });

        $this->configureRateLimiting();

        View::composer(['partials.header', 'partials.sidebar'], function ($view): void {
            $context = app(CurrentTenant::class);
            $user = auth()->user();

            $view->with([
                'currentTenant' => $context->get(),
                'currentMembership' => $context->membership(),
                'alerts' => \App\Models\AgentAlert::with('lead:id,uuid')->where('user_id', $user->id)->latest('id')->limit(8)->get(),
                'unreadAlerts' => \App\Models\AgentAlert::where('user_id', $user->id)->whereNull('read_at')->count(),
                'otherTenants' => $user->memberships()
                    ->with('tenant')
                    ->where('is_active', true)
                    ->where('tenant_id', '!=', $context->id())
                    ->whereHas('tenant', fn ($q) => $q->whereIn('status', Tenant::USABLE_STATUSES))
                    ->get(),
            ]);
        });
    }

    private function configureRateLimiting(): void
    {
        // Limite por IP. O LoginController aplica também o limite por e-mail + IP.
        RateLimiter::for('login', fn (Request $r) => Limit::perMinute(20)->by('ip:'.$r->ip()));

        RateLimiter::for('signup', fn (Request $r) => Limit::perHour(5)->by('ip:'.$r->ip()));

        RateLimiter::for('password-reset', fn (Request $r) => [
            Limit::perMinute(5)->by('ip:'.$r->ip()),
            Limit::perHour(10)->by('email:'.strtolower((string) $r->input('email'))),
        ]);

        RateLimiter::for('invitation', fn (Request $r) => Limit::perMinute(10)->by('ip:'.$r->ip()));

        // Ações sensíveis do usuário logado: troca de senha, de papel, convites, reconfirmação.
        // Upload de fotos: por usuário, para conter abuso de disco e CPU.
        // Download de documentos: freia a extração em massa.
        RateLimiter::for('downloads', fn (Request $r) => Limit::perMinute(20)->by('user:'.($r->user()?->id ?? $r->ip())));

        RateLimiter::for('uploads', fn (Request $r) => Limit::perMinute(15)->by('user:'.($r->user()?->id ?? $r->ip())));

        // Criação de leads: freia enumeração de contatos por telefone.
        RateLimiter::for('leads', fn (Request $r) => Limit::perMinute(30)->by('user:'.($r->user()?->id ?? $r->ip())));

        // Texto gerado por IA: gasta créditos; limite por usuário e por imobiliária no dia.
        RateLimiter::for('ai-text', fn (Request $r) => [
            Limit::perMinute(5)->by('ai-user:'.($r->user()?->id ?? $r->ip())),
            Limit::perDay(150)->by('ai-tenant:'.(app(\App\Support\Tenancy\CurrentTenant::class)->has() ? app(\App\Support\Tenancy\CurrentTenant::class)->id() : 'none')),
        ]);

        RateLimiter::for('sensitive', fn (Request $r) => Limit::perMinute(10)->by('user:'.($r->user()?->id ?? $r->ip())));

        // Webhook da Meta: volume alto e legítimo, mas limitado por imobiliária na URL.
        RateLimiter::for('webhooks', fn (Request $r) => Limit::perMinute(600)->by('hook:'.$r->path()));

        // Mensagens enviadas pela caixa de entrada.
        RateLimiter::for('messages', fn (Request $r) => Limit::perMinute(40)->by('user:'.($r->user()?->id ?? $r->ip())));
    }
}
