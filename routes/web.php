<?php

use App\Http\Controllers\App\AgendaController;
use App\Http\Controllers\App\AiSettingsController;
use App\Http\Controllers\App\AlertController;
use App\Http\Controllers\App\InboxController;
use App\Http\Controllers\App\WhatsAppSettingsController;
use App\Http\Controllers\App\DashboardController;
use App\Http\Controllers\App\CommissionRuleController;
use App\Http\Controllers\App\DealController;
use App\Http\Controllers\App\DistributionRuleController;
use App\Http\Controllers\App\LeadController;
use App\Http\Controllers\App\LeadDealController;
use App\Http\Controllers\App\ManagementController;
use App\Http\Controllers\App\PersonConsentController;
use App\Http\Controllers\App\PersonController;
use App\Http\Controllers\App\PersonMergeController;
use App\Http\Controllers\App\PipelineController;
use App\Http\Controllers\App\PropertyController;
use App\Http\Controllers\App\PropertyDocumentController;
use App\Http\Controllers\App\PropertyPhotoController;
use App\Http\Controllers\App\ProfileController;
use App\Http\Controllers\App\TeamController;
use App\Http\Controllers\App\TenantSwitchController;
use App\Http\Controllers\App\TwoFactorController;
use App\Http\Controllers\Auth\ConfirmPasswordController;
use App\Http\Controllers\Auth\InvitationAcceptController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\RegisterTenantController;
use App\Http\Controllers\Auth\TwoFactorChallengeController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Regras de segurança das rotas (verificadas por tests/Feature/Security/RouteSecurityTest)
|--------------------------------------------------------------------------
| 1. Toda rota fora da lista pública exige auth + tenant.
| 2. Ações que mudam estado nunca usam GET (CSRF do grupo web protege POST/PATCH/DELETE).
| 3. Nenhuma rota recebe ID de usuário: o alvo de perfil e senha é sempre o usuário logado.
| 4. Membros e convites são resolvidos por UUID dentro do tenant: UUID alheio = 404.
| 5. Troca de papel e desativação exigem reconfirmação de senha e têm limite de frequência.
| 6. Recursos filhos (fotos, consentimentos) usam scopeBindings: precisam pertencer ao pai da URL.
| 7. Exclusões só para dono e gestor já na rota, além da policy.
| 8. Todo o painel passa por 'mfa': dono e gestor sem verificação em duas etapas só chegam à tela de ativação.
*/

Route::redirect('/', '/app');

// ---------------------------------------------------------------- Públicas (visitante)
Route::middleware('guest')->group(function () {
    Route::get('/entrar', [LoginController::class, 'create'])->name('login');
    Route::post('/entrar', [LoginController::class, 'store'])->middleware('throttle:login')->name('login.store');

    // Segunda etapa do login: a senha já foi conferida, mas a sessão ainda não foi aberta.
    Route::get('/entrar/verificacao', [TwoFactorChallengeController::class, 'create'])->name('two-factor.challenge');
    Route::post('/entrar/verificacao', [TwoFactorChallengeController::class, 'store'])->middleware('throttle:login')->name('two-factor.verify');

    Route::get('/comecar', [RegisterTenantController::class, 'create'])->name('register');
    Route::post('/comecar', [RegisterTenantController::class, 'store'])->middleware('throttle:signup')->name('register.store');

    Route::get('/esqueci-senha', [PasswordResetController::class, 'requestForm'])->name('password.request');
    Route::post('/esqueci-senha', [PasswordResetController::class, 'sendLink'])->middleware('throttle:password-reset')->name('password.email');
    Route::get('/redefinir-senha/{token}', [PasswordResetController::class, 'resetForm'])->name('password.reset');
    Route::post('/redefinir-senha', [PasswordResetController::class, 'reset'])->middleware('throttle:password-reset')->name('password.update');
});

// Convite: acessível logado ou não (quem já tem conta aceita logado).
Route::get('/convite/{token}', [InvitationAcceptController::class, 'show'])->middleware('throttle:invitation')->name('invitations.show');
Route::post('/convite/{token}', [InvitationAcceptController::class, 'store'])->middleware('throttle:invitation')->name('invitations.accept');

// ---------------------------------------------------------------- Autenticadas sem tenant resolvido
Route::middleware('auth')->group(function () {
    Route::post('/sair', [LoginController::class, 'destroy'])->name('logout');
    Route::get('/confirmar-senha', [ConfirmPasswordController::class, 'show'])->name('password.confirm');
    Route::post('/confirmar-senha', [ConfirmPasswordController::class, 'store'])->middleware('throttle:sensitive')->name('password.confirm.store');
});

// ---------------------------------------------------------------- Painel da imobiliária
Route::prefix('app')->name('app.')->middleware(['auth', 'tenant', 'mfa'])->group(function () {
    Route::get('/', DashboardController::class)->name('dashboard');

    // Verificação em duas etapas do próprio usuário. Fica fora do 'mfa' para que
    // quem é obrigado a ativar consiga chegar aqui.
    Route::withoutMiddleware('mfa')->prefix('seguranca/duas-etapas')->name('two-factor.')->group(function () {
        Route::get('/', [TwoFactorController::class, 'show'])->name('show');
        Route::post('/cancelar', [TwoFactorController::class, 'cancel'])->name('cancel');
        Route::post('/confirmar', [TwoFactorController::class, 'confirm'])->middleware('throttle:sensitive')->name('confirm');

        Route::middleware(['password.confirm', 'throttle:sensitive'])->group(function () {
            Route::post('/iniciar', [TwoFactorController::class, 'start'])->name('start');
            Route::post('/codigos', [TwoFactorController::class, 'regenerate'])->name('codes');
            Route::delete('/', [TwoFactorController::class, 'destroy'])->name('destroy');
        });
    });

    Route::post('/imobiliarias/{tenant}/entrar', TenantSwitchController::class)->middleware('throttle:sensitive')->name('tenants.switch');

    // Perfil: sempre o próprio usuário.
    Route::get('/perfil', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/perfil', [ProfileController::class, 'update'])->name('profile.update');
    Route::patch('/perfil/avisos', [AlertController::class, 'preferences'])->name('profile.alerts');
    Route::post('/avisos/lidos', [AlertController::class, 'readAll'])->name('alerts.read');
    Route::put('/perfil/senha', [ProfileController::class, 'updatePassword'])->middleware('throttle:sensitive')->name('profile.password');
    Route::delete('/perfil/sessoes/{sessionId}', [ProfileController::class, 'destroySession'])
        ->where('sessionId', '[A-Za-z0-9]{40}')->name('profile.sessions.destroy');

    // Imóveis: todos os membros consultam; a PropertyPolicy decide quem altera.
    Route::get('/imoveis', [PropertyController::class, 'index'])->name('properties.index');
    Route::get('/imoveis/novo', [PropertyController::class, 'create'])->name('properties.create');
    Route::post('/imoveis', [PropertyController::class, 'store'])->name('properties.store');
    Route::get('/imoveis/{property}', [PropertyController::class, 'show'])->name('properties.show');
    Route::get('/imoveis/{property}/editar', [PropertyController::class, 'edit'])->name('properties.edit');
    Route::patch('/imoveis/{property}', [PropertyController::class, 'update'])->name('properties.update');
    // PATCH porque o botão envia o próprio formulário de edição (que já é PATCH).
    Route::patch('/imoveis/{property}/descricao-ia', [PropertyController::class, 'describe'])->middleware('throttle:ai-text')->name('properties.describe');
    Route::post('/imoveis/{property}/situacao', [PropertyController::class, 'changeStatus'])->name('properties.status');
    Route::delete('/imoveis/{property}', [PropertyController::class, 'destroy'])
        ->middleware(['role:owner,manager', 'throttle:sensitive'])->name('properties.destroy');

    Route::scopeBindings()->group(function () {
        Route::post('/imoveis/{property}/fotos', [PropertyPhotoController::class, 'store'])->middleware('throttle:uploads')->name('properties.photos.store');
        Route::get('/imoveis/{property}/fotos/{photo}/{size}', [PropertyPhotoController::class, 'show'])
            ->whereIn('size', ['large', 'thumb'])->name('properties.photos.show');
        Route::patch('/imoveis/{property}/fotos/{photo}/mover', [PropertyPhotoController::class, 'move'])->name('properties.photos.move');
        Route::patch('/imoveis/{property}/fotos/{photo}/capa', [PropertyPhotoController::class, 'cover'])->name('properties.photos.cover');
        Route::delete('/imoveis/{property}/fotos/{photo}', [PropertyPhotoController::class, 'destroy'])->name('properties.photos.destroy');

        // Documentos do imóvel: cifrados em disco, sempre baixados por aqui e auditados.
        Route::post('/imoveis/{property}/documentos', [PropertyDocumentController::class, 'store'])->middleware('throttle:uploads')->name('properties.documents.store');
        Route::get('/imoveis/{property}/documentos/{document}', [PropertyDocumentController::class, 'show'])->middleware('throttle:downloads')->name('properties.documents.show');
        Route::delete('/imoveis/{property}/documentos/{document}', [PropertyDocumentController::class, 'destroy'])->middleware('throttle:sensitive')->name('properties.documents.destroy');
    });

    // Pessoas: a lista já sai filtrada pela carteira do corretor (Person::visibleTo).
    Route::get('/pessoas', [PersonController::class, 'index'])->name('people.index');

    // Duplicadas e fusão (S-26): só dono e gestor; reversível por 7 dias.
    Route::middleware('role:owner,manager')->group(function () {
        Route::get('/pessoas/duplicadas', [PersonMergeController::class, 'index'])->name('people.duplicates');
        Route::get('/pessoas/{person}/juntar', [PersonMergeController::class, 'preview'])->name('people.merge.preview');
        Route::post('/pessoas/{person}/juntar', [PersonMergeController::class, 'store'])->middleware('throttle:sensitive')->name('people.merge');
        Route::post('/pessoas/fusoes/{merge}/desfazer', [PersonMergeController::class, 'undo'])->middleware('throttle:sensitive')->name('people.merge.undo');
    });
    Route::get('/pessoas/nova', [PersonController::class, 'create'])->name('people.create');
    Route::post('/pessoas', [PersonController::class, 'store'])->name('people.store');
    Route::get('/pessoas/{person}', [PersonController::class, 'show'])->name('people.show');
    Route::get('/pessoas/{person}/editar', [PersonController::class, 'edit'])->name('people.edit');
    Route::patch('/pessoas/{person}', [PersonController::class, 'update'])->name('people.update');
    Route::delete('/pessoas/{person}', [PersonController::class, 'destroy'])
        ->middleware(['role:owner,manager', 'throttle:sensitive'])->name('people.destroy');

    Route::scopeBindings()->group(function () {
        Route::post('/pessoas/{person}/consentimentos', [PersonConsentController::class, 'store'])->name('people.consents.store');
        Route::patch('/pessoas/{person}/consentimentos/{consent}/revogar', [PersonConsentController::class, 'revoke'])->name('people.consents.revoke');
    });

    // CRM: carteira fechada. A LeadPolicy devolve 404 para lead de outro corretor.
    Route::get('/leads', [LeadController::class, 'index'])->name('leads.index');
    Route::get('/leads/novo', [LeadController::class, 'create'])->name('leads.create');
    Route::post('/leads', [LeadController::class, 'store'])->middleware('throttle:leads')->name('leads.store');
    Route::get('/leads/{lead}', [LeadController::class, 'show'])->name('leads.show');
    Route::patch('/leads/{lead}', [LeadController::class, 'update'])->name('leads.update');
    Route::post('/leads/{lead}/etapa', [LeadController::class, 'moveStage'])->name('leads.stage');
    Route::post('/leads/{lead}/perder', [LeadController::class, 'lose'])->name('leads.lose');
    Route::post('/leads/{lead}/reabrir', [LeadController::class, 'reopen'])->name('leads.reopen');
    Route::post('/leads/{lead}/registros', [LeadController::class, 'interact'])->name('leads.interact');
    Route::post('/leads/{lead}/transferir', [LeadController::class, 'assign'])
        ->middleware(['role:owner,manager', 'throttle:sensitive'])->name('leads.assign');
    Route::delete('/leads/{lead}', [LeadController::class, 'destroy'])
        ->middleware(['role:owner,manager', 'throttle:sensitive'])->name('leads.destroy');

    Route::post('/leads/{lead}/visitas', [LeadDealController::class, 'storeVisit'])->name('leads.visits.store');
    Route::post('/leads/{lead}/propostas', [LeadDealController::class, 'storeProposal'])->name('leads.proposals.store');

    Route::scopeBindings()->group(function () {
        Route::patch('/leads/{lead}/visitas/{visit}', [LeadDealController::class, 'updateVisit'])->name('leads.visits.update');
        Route::post('/leads/{lead}/visitas/{visit}/confirmacao', [LeadDealController::class, 'requestVisitConfirmation'])->middleware('throttle:messages')->name('leads.visits.confirmation');
        Route::patch('/leads/{lead}/propostas/{proposal}', [LeadDealController::class, 'updateProposal'])->name('leads.proposals.update');
    });

    // Comissões do próprio usuário (qualquer papel; nunca as de outra pessoa).
    Route::get('/comissoes', [DealController::class, 'mine'])->name('commissions.mine');

    // Negócios: gestão e financeiro veem; só dono e gestor alteram valores e divisão.
    Route::middleware('role:owner,manager,finance')->group(function () {
        Route::get('/negocios', [DealController::class, 'index'])->name('deals.index');
        Route::get('/negocios/{deal}', [DealController::class, 'show'])->name('deals.show');
        Route::patch('/negocios/{deal}/situacao', [DealController::class, 'transition'])->middleware('throttle:sensitive')->name('deals.transition');
    });
    Route::put('/negocios/{deal}', [DealController::class, 'update'])
        ->middleware(['role:owner,manager', 'throttle:sensitive'])->name('deals.update');

    // Agenda e tarefas: a TaskPolicy devolve 404 para tarefa de outro corretor.
    Route::get('/agenda', [AgendaController::class, 'index'])->name('agenda.index');
    Route::post('/tarefas', [AgendaController::class, 'storeTask'])->name('tasks.store');
    Route::patch('/tarefas/{task}/concluir', [AgendaController::class, 'completeTask'])->name('tasks.complete');
    Route::delete('/tarefas/{task}', [AgendaController::class, 'destroyTask'])->name('tasks.destroy');

    // Gestão: roleta, painel em tempo real e relatórios. Só dono e gestor.
    Route::middleware('role:owner,manager')->group(function () {
        Route::post('/leads/{lead}/roleta', [LeadController::class, 'distribute'])->middleware('throttle:sensitive')->name('leads.distribute');

        Route::get('/gestao', [ManagementController::class, 'dashboard'])->name('management.dashboard');
        Route::get('/relatorios', [ManagementController::class, 'reports'])->name('reports.index');
        Route::get('/relatorios/exportar', [ManagementController::class, 'export'])->middleware('throttle:sensitive')->name('reports.export');

        Route::get('/configuracoes/comissao', [CommissionRuleController::class, 'edit'])->name('commission.edit');
        Route::patch('/configuracoes/comissao', [CommissionRuleController::class, 'update'])->middleware('throttle:sensitive')->name('commission.update');

        // Funis e etapas. Etapas resolvidas dentro do funil da URL: etapa de outro funil = 404.
        Route::get('/configuracoes/funis', [PipelineController::class, 'index'])->name('pipelines.index');
        Route::post('/configuracoes/funis', [PipelineController::class, 'store'])->middleware('throttle:sensitive')->name('pipelines.store');
        Route::patch('/configuracoes/funis/{pipeline}', [PipelineController::class, 'update'])->name('pipelines.update');
        Route::delete('/configuracoes/funis/{pipeline}', [PipelineController::class, 'destroy'])->middleware('throttle:sensitive')->name('pipelines.destroy');
        Route::scopeBindings()->group(function () {
            Route::post('/configuracoes/funis/{pipeline}/etapas', [PipelineController::class, 'storeStage'])->name('pipelines.stages.store');
            Route::patch('/configuracoes/funis/{pipeline}/etapas/{stage}', [PipelineController::class, 'updateStage'])->name('pipelines.stages.update');
            Route::patch('/configuracoes/funis/{pipeline}/etapas/{stage}/mover', [PipelineController::class, 'moveStage'])->name('pipelines.stages.move');
            Route::delete('/configuracoes/funis/{pipeline}/etapas/{stage}', [PipelineController::class, 'destroyStage'])->middleware('throttle:sensitive')->name('pipelines.stages.destroy');
        });

        Route::get('/configuracoes/distribuicao', [DistributionRuleController::class, 'index'])->name('distribution.index');
        Route::post('/configuracoes/distribuicao', [DistributionRuleController::class, 'store'])->name('distribution.store');
        Route::patch('/configuracoes/distribuicao/{rule}', [DistributionRuleController::class, 'update'])->name('distribution.update');
        Route::patch('/configuracoes/distribuicao/{rule}/alternar', [DistributionRuleController::class, 'toggle'])->name('distribution.toggle');
        Route::delete('/configuracoes/distribuicao/{rule}', [DistributionRuleController::class, 'destroy'])->name('distribution.destroy');

        Route::patch('/equipe/{member}/distribuicao', [TeamController::class, 'updateDistribution'])->name('team.distribution');

        // IA de atendimento e templates do WhatsApp.
        Route::get('/configuracoes/ia', [AiSettingsController::class, 'edit'])->name('settings.ai');
        Route::patch('/configuracoes/ia', [AiSettingsController::class, 'update'])->middleware('throttle:sensitive')->name('settings.ai.update');

        Route::get('/configuracoes/whatsapp', [WhatsAppSettingsController::class, 'index'])->name('settings.whatsapp');
        Route::post('/configuracoes/whatsapp/templates', [WhatsAppSettingsController::class, 'storeTemplate'])->name('settings.whatsapp.templates.store');
        Route::patch('/configuracoes/whatsapp/templates/{template}', [WhatsAppSettingsController::class, 'updateTemplate'])->name('settings.whatsapp.templates.update');
        Route::delete('/configuracoes/whatsapp/templates/{template}', [WhatsAppSettingsController::class, 'destroyTemplate'])->name('settings.whatsapp.templates.destroy');
    });

    // Números de WhatsApp: só o dono, com senha reconfirmada (S-37, S-40).
    Route::middleware(['role:owner', 'password.confirm', 'throttle:sensitive'])->group(function () {
        Route::post('/configuracoes/whatsapp/numeros', [WhatsAppSettingsController::class, 'storeNumber'])->name('settings.whatsapp.numbers.store');
        Route::delete('/configuracoes/whatsapp/numeros/{number}', [WhatsAppSettingsController::class, 'destroyNumber'])->name('settings.whatsapp.numbers.destroy');
    });

    // Caixa de entrada do WhatsApp. A policy aplica a carteira fechada.
    Route::get('/conversas', [InboxController::class, 'index'])->name('inbox.index');
    Route::get('/conversas/{conversation}', [InboxController::class, 'show'])->name('inbox.show');
    Route::post('/conversas/{conversation}/mensagens', [InboxController::class, 'reply'])->middleware('throttle:messages')->name('inbox.reply');
    Route::post('/conversas/{conversation}/template', [InboxController::class, 'template'])->middleware('throttle:messages')->name('inbox.template');
    Route::patch('/conversas/{conversation}/assumir', [InboxController::class, 'takeOver'])->name('inbox.take');
    Route::patch('/conversas/{conversation}/encerrar', [InboxController::class, 'close'])->name('inbox.close');

    // Equipe: dono e gestor. A policy decide o que cada um pode.
    Route::middleware('role:owner,manager')->group(function () {
        Route::get('/equipe', [TeamController::class, 'index'])->name('team.index');
        Route::post('/equipe/convites', [TeamController::class, 'invite'])->middleware('throttle:sensitive')->name('team.invite');
        Route::delete('/equipe/convites/{invitation}', [TeamController::class, 'revokeInvitation'])->name('team.invitations.destroy');

        Route::middleware(['password.confirm', 'throttle:sensitive'])->group(function () {
            Route::patch('/equipe/{member}/papel', [TeamController::class, 'updateRole'])->name('team.role');
            Route::patch('/equipe/{member}/desativar', [TeamController::class, 'deactivate'])->name('team.deactivate');
            Route::patch('/equipe/{member}/reativar', [TeamController::class, 'reactivate'])->name('team.reactivate');
        });
    });
});
