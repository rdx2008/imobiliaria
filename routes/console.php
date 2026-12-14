<?php

use App\Jobs\CheckLeadSla;
use App\Jobs\ProcessWhatsAppWebhook;
use App\Models\Tenant;
use App\Models\WhatsappNumber;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// Roleta: leads sem primeiro contato dentro do prazo são redistribuídos.
Schedule::job(new CheckLeadSla)->everyMinute()->withoutOverlapping()->name('leads:check-sla');

Artisan::command('leads:check-sla', function () {
    CheckLeadSla::dispatchSync();
    $this->info('Verificação de SLA concluída.');
})->purpose('Redistribui leads com prazo de primeiro contato vencido');

// Desenvolvimento: simula uma mensagem recebida no WhatsApp, pelo mesmo caminho do webhook
// (sem a assinatura, que só existe em requisição real). Recusa em produção.
Artisan::command('whatsapp:simulate {tenant : slug da imobiliária} {phone} {text*} {--name=}', function (string $tenant, string $phone) {
    if (app()->isProduction()) {
        $this->error('Comando de desenvolvimento.');

        return 1;
    }

    $model = Tenant::where('slug', $tenant)->firstOrFail();
    $number = app(CurrentTenant::class)->runAs($model, fn () => WhatsappNumber::where('status', 'active')->orderByDesc('is_default')->first());

    if (! $number) {
        $this->error('A imobiliária não tem número de WhatsApp conectado.');

        return 1;
    }

    $digits = preg_replace('/\D/', '', $phone);
    ProcessWhatsAppWebhook::dispatchSync($model->id, [
        'object' => 'whatsapp_business_account',
        'entry' => [[
            'changes' => [[
                'field' => 'messages',
                'value' => [
                    'metadata' => ['phone_number_id' => $number->phone_number_id],
                    'contacts' => [['wa_id' => $digits, 'profile' => ['name' => $this->option('name') ?? 'Contato']]],
                    'messages' => [[
                        'id' => 'wamid.sim.'.Str::random(20),
                        'from' => $digits,
                        'timestamp' => (string) now()->timestamp,
                        'type' => 'text',
                        'text' => ['body' => implode(' ', $this->argument('text'))],
                    ]],
                ],
            ]],
        ]],
    ]);

    $this->info('Mensagem recebida. Veja em /app/conversas.');
})->purpose('Simula uma mensagem de WhatsApp recebida (desenvolvimento)');

// Suporte: zera a verificação em duas etapas de quem perdeu o celular e os
// códigos de recuperação. Só pelo terminal do servidor; fica registrado.
Artisan::command('mfa:reset {email}', function (string $email) {
    $user = \App\Models\User::where('email', \Illuminate\Support\Str::lower($email))->first();

    if (! $user || ! $user->hasTwoFactor()) {
        $this->error('Usuário não encontrado ou sem verificação em duas etapas.');

        return 1;
    }

    if (! $this->confirm("Zerar a verificação em duas etapas de {$user->email}? Confirme a identidade da pessoa antes.")) {
        return 1;
    }

    app(\App\Support\Security\TwoFactor::class)->disable($user);
    \Illuminate\Support\Facades\DB::table('sessions')->where('user_id', $user->id)->delete();
    \App\Models\SecurityEvent::record('mfa.reset_by_support', $user);
    $this->info('Zerada. As sessões abertas foram encerradas; no próximo login a pessoa ativa de novo.');

    return 0;
})->purpose('Zera a verificação em duas etapas de um usuário (suporte)');
