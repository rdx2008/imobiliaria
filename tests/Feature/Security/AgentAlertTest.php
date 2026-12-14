<?php

namespace Tests\Feature\Security;

use App\Actions\AgentAlerts;
use App\Actions\LeadWorkflow;
use App\Enums\Role;
use App\Models\AgentAlert;
use App\Models\Lead;
use App\Models\MessageTemplate;
use App\Models\Pipeline;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\WhatsappNumber;
use App\Notifications\LeadAssignedNotification;
use App\Support\Tenancy\CurrentTenant;
use App\Support\WhatsApp\WhatsAppGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Aviso ao corretor que recebe um lead: só para ele, sem dados do contato, só na imobiliária dele. */
class AgentAlertTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private const CONTACT_PHONE = '+5511977776666';

    private Tenant $tenant;

    private TenantUser $manager;

    private TenantUser $ana;

    /** @var list<array{to: string, values: list<string>}> */
    public array $whatsapp = [];

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        $this->tenant = $this->makeTenant();
        $this->manager = $this->addMember($this->tenant, Role::Manager);
        $this->manager->forceFill(['receives_leads' => false])->save();
        $this->ana = $this->addMember($this->tenant, Role::Agent);
        $this->ana->user->forceFill(['phone' => '(11) 98888-7777'])->save();

        $test = $this;
        $this->app->instance(WhatsAppGateway::class, new class($test) implements WhatsAppGateway
        {
            public function __construct(private AgentAlertTest $test) {}

            public function sendText(WhatsappNumber $from, string $toE164, string $body): string
            {
                throw new \LogicException('Aviso fora da janela nunca vai como texto livre.');
            }

            public function sendTemplate(WhatsappNumber $from, string $toE164, MessageTemplate $template, array $values): string
            {
                $this->test->whatsapp[] = ['to' => $toE164, 'values' => $values];

                return 'wamid.test';
            }
        });
    }

    private function in(callable $callback, ?Tenant $tenant = null): mixed
    {
        return app(CurrentTenant::class)->runAs($tenant ?? $this->tenant, $callback);
    }

    private function whatsappReady(string $status = 'approved'): void
    {
        $this->in(function () use ($status) {
            $number = new WhatsappNumber;
            $number->phone_number_id = '900100200';
            $number->display_phone = '+551140000000';
            $number->access_token = 'token';
            $number->webhook_verify_token = 'v';
            $number->is_default = true;
            $number->status = 'active';
            $number->save();

            $template = new MessageTemplate;
            $template->name = AgentAlerts::TEMPLATE;
            $template->body = 'Olá {{1}}. {{2}}. Abra o lead: {{3}}';
            $template->variables = 3;
            $template->approval_status = $status;
            $template->save();
        });
    }

    private function lead(?TenantUser $creator = null, ?TenantUser $assignee = null): Lead
    {
        return $this->in(fn () => app(LeadWorkflow::class)->create(
            $creator ?? $this->manager, null, ['name' => 'Roberto Almeida Souza', 'phone' => self::CONTACT_PHONE, 'email' => 'roberto@example.com'],
            Pipeline::where('purpose', 'sale')->firstOrFail(), null, null, 'warm', $assignee, null, distribute: $assignee === null,
        ));
    }

    public function test_agent_gets_panel_alert_email_and_whatsapp_without_contact_data(): void
    {
        $this->whatsappReady();
        $lead = $this->lead();

        $this->assertSame($this->ana->user_id, $lead->assigned_user_id);

        $alert = $this->in(fn () => AgentAlert::sole());
        $this->assertSame([$this->ana->user_id, 'Novo lead: Roberto', ['email', 'whatsapp']], [$alert->user_id, $alert->title, $alert->channels]);

        Notification::assertSentTo($this->ana->user, LeadAssignedNotification::class, function ($n) {
            $mail = json_encode($n->toMail($this->ana->user)->toArray(), JSON_UNESCAPED_UNICODE);

            return ! str_contains($mail, '97777') && ! str_contains($mail, 'roberto@') && ! str_contains($mail, 'Almeida');
        });
        Notification::assertNotSentTo($this->manager->user, LeadAssignedNotification::class);

        $this->assertCount(1, $this->whatsapp);
        $this->assertSame('+5511988887777', $this->whatsapp[0]['to']);
        $sent = json_encode($this->whatsapp[0]['values'], JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('97777', $sent);
        $this->assertStringNotContainsString('Almeida', $sent);
        $this->assertStringContainsString($lead->uuid, $sent);
    }

    public function test_preferences_and_missing_template_limit_the_channels(): void
    {
        $this->whatsappReady('pending'); // template ainda não aprovado pela Meta
        $this->lead();
        $this->assertSame(['email'], $this->in(fn () => AgentAlert::sole()->channels));
        $this->assertSame([], $this->whatsapp);

        $this->actingInTenant($this->ana->user, $this->tenant)->patch(route('app.profile.alerts'), ['alert_whatsapp' => '1', 'alert_email' => '0', 'is_super_admin' => '1'])
            ->assertRedirect();
        $this->assertFalse($this->ana->user->fresh()->alert_email);
        $this->assertFalse((bool) $this->ana->user->fresh()->is_super_admin);

        Notification::fake();
        $this->in(fn () => app(LeadWorkflow::class)->create(
            $this->manager, null, ['name' => 'Outro', 'phone' => '+5511966665555'],
            Pipeline::where('purpose', 'sale')->firstOrFail(), null, null, 'warm', null, null, distribute: true,
        ));
        Notification::assertNothingSent();
        $this->assertSame(2, $this->in(fn () => AgentAlert::count())); // o sino continua
    }

    public function test_no_alert_when_the_agent_creates_their_own_lead(): void
    {
        $this->lead(creator: $this->ana, assignee: $this->ana);

        $this->assertSame(0, $this->in(fn () => AgentAlert::count()));
        Notification::assertNothingSent();
    }

    public function test_alerts_are_private_per_user_and_per_tenant(): void
    {
        $lead = $this->lead();
        $bruno = $this->addMember($this->tenant, Role::Agent);
        $other = $this->makeTenant();
        $foreign = $this->addMember($other, Role::Owner);

        $this->actingInTenant($this->ana->user, $this->tenant)->get(route('app.dashboard'))->assertOk()->assertSee('Novo lead: Roberto');
        $this->actingInTenant($bruno->user, $this->tenant)->get(route('app.dashboard'))->assertOk()->assertDontSee('Novo lead: Roberto');
        $this->actingInTenant($foreign->user, $other)->get(route('app.dashboard'))->assertOk()->assertDontSee('Novo lead: Roberto');

        // "Marcar todos" de outra pessoa não mexe no aviso da Ana.
        $this->actingInTenant($bruno->user, $this->tenant)->post(route('app.alerts.read'))->assertRedirect();
        $this->actingInTenant($foreign->user, $other)->post(route('app.alerts.read'))->assertRedirect();
        $this->assertNull($this->in(fn () => AgentAlert::sole()->read_at));

        // Abrir o lead marca como lido.
        $this->actingInTenant($this->ana->user, $this->tenant)->get(route('app.leads.show', $lead))->assertOk();
        $this->assertNotNull($this->in(fn () => AgentAlert::sole()->read_at));
    }

    public function test_reassigned_lead_alerts_the_new_agent_and_skips_delivery_to_the_old_one(): void
    {
        $lead = $this->lead();
        $bruno = $this->addMember($this->tenant, Role::Agent);

        Notification::fake();
        $this->in(fn () => app(LeadWorkflow::class)->assign($lead, $bruno, $this->manager));

        Notification::assertSentTo($bruno->user, LeadAssignedNotification::class);
        Notification::assertNotSentTo($this->ana->user, LeadAssignedNotification::class);

        // Reentrega do aviso antigo (fila atrasada): o lead já é de outro, nada sai.
        $old = $this->in(fn () => AgentAlert::where('user_id', $this->ana->user_id)->sole());
        $old->forceFill(['channels' => null])->save();
        Notification::fake();
        \App\Jobs\SendAgentAlert::dispatchSync($this->tenant->id, $old->id);
        Notification::assertNothingSent();
    }
}
