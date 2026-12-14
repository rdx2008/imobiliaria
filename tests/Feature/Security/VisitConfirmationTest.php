<?php

namespace Tests\Feature\Security;

use App\Actions\LeadWorkflow;
use App\Actions\Messaging;
use App\Actions\VisitConfirmations;
use App\Enums\PropertyStatus;
use App\Enums\Role;
use App\Models\AgentAlert;
use App\Models\Lead;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Models\Pipeline;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Visit;
use App\Models\WhatsappNumber;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Confirmação de visita pelo WhatsApp: só com template aprovado, só a visita de quem respondeu. */
class VisitConfirmationTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private Tenant $tenant;

    private TenantUser $manager;

    private TenantUser $ana;

    private int $slot = 0; // cada visita num horário, para não conflitar na agenda

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.whatsapp.driver' => 'log', 'services.openai.key' => null]);

        $this->tenant = $this->makeTenant();
        $this->manager = $this->addMember($this->tenant, Role::Manager);
        $this->ana = $this->addMember($this->tenant, Role::Agent);
    }

    private function in(callable $callback, ?Tenant $tenant = null): mixed
    {
        return app(CurrentTenant::class)->runAs($tenant ?? $this->tenant, $callback);
    }

    private function whatsapp(string $status = 'approved', ?Tenant $tenant = null): WhatsappNumber
    {
        return $this->in(function () use ($status) {
            $number = new WhatsappNumber;
            $number->phone_number_id = (string) random_int(100000000, 999999999);
            $number->display_phone = '+551140000000';
            $number->access_token = 'token';
            $number->webhook_verify_token = 'v';
            $number->is_default = true;
            $number->status = 'active';
            $number->save();

            $template = new MessageTemplate;
            $template->name = VisitConfirmations::TEMPLATE;
            $template->body = 'Olá {{1}}, sua visita está marcada para {{2}}. Responda SIM para confirmar.';
            $template->variables = 2;
            $template->approval_status = $status;
            $template->save();

            return $number;
        }, $tenant);
    }

    private function visit(string $phone = '+5511977776666', ?Tenant $tenant = null, ?TenantUser $manager = null, ?TenantUser $agent = null): Visit
    {
        $manager ??= $this->manager;
        $agent ??= $this->ana;

        return $this->in(function () use ($phone, $manager, $agent) {
            $property = Property::factory()->create(['status' => PropertyStatus::Available]);
            $workflow = app(LeadWorkflow::class);
            $lead = $workflow->create($manager, null, ['name' => 'Carla Mendes Rocha', 'phone' => $phone],
                Pipeline::where('purpose', 'sale')->firstOrFail(), null, $property, 'warm', $agent, null, distribute: false);

            return $workflow->scheduleVisit($lead, $property, now()->addDays(2)->setTime(8 + $this->slot++, 0), 60, $agent);
        }, $tenant);
    }

    private function reply(WhatsappNumber $number, string $phone, string $text, ?Tenant $tenant = null): void
    {
        $this->in(fn () => app(Messaging::class)->receive($number, [
            'id' => 'wamid.'.Str::random(16), 'from' => ltrim($phone, '+'), 'type' => 'text',
            'timestamp' => (string) now()->timestamp, 'text' => ['body' => $text],
        ], 'Carla'), $tenant);
    }

    public function test_scheduling_sends_the_template_with_first_name_date_and_code_only(): void
    {
        $this->whatsapp();
        $visit = $this->visit();

        $message = $this->in(fn () => Message::where('direction', 'out')->sole());
        $property = $this->in(fn () => Property::findOrFail($visit->property_id));

        $this->assertSame(['template', VisitConfirmations::TEMPLATE, 'system', 'sent'], [$message->type, $message->template_name, $message->sender_type, $message->status]);
        $this->assertStringContainsString('Olá Carla,', $message->body);
        $this->assertStringContainsString($property->code, $message->body);
        $this->assertStringNotContainsString('Mendes', $message->body);
        $this->assertNotNull($this->in(fn () => $visit->fresh()->confirmation_sent_at));
    }

    public function test_nothing_is_sent_without_an_approved_template_or_number(): void
    {
        $visit = $this->visit('+5511911112222');
        $this->assertSame(0, $this->in(fn () => Message::count()));

        $this->whatsapp('pending');
        $lead = $this->in(fn () => Lead::findOrFail($visit->lead_id));

        $this->actingInTenant($this->ana->user, $this->tenant)->post(route('app.leads.visits.confirmation', [$lead, $visit]))->assertSessionHasErrors('visit');
        $this->assertSame(0, $this->in(fn () => Message::count()));
        $this->assertNull($this->in(fn () => $visit->fresh()->confirmation_sent_at));
    }

    public function test_yes_confirms_only_the_repliers_own_pending_visit(): void
    {
        $number = $this->whatsapp();
        $carla = $this->visit('+5511977776666');
        $other = $this->visit('+5511955554444');

        $this->reply($number, '+5511977776666', ' Sim! ');

        $this->assertSame(['confirmed', 'whatsapp'], $this->in(fn () => [$carla->fresh()->status, $carla->fresh()->confirmed_via]));
        $this->assertSame('scheduled', $this->in(fn () => $other->fresh()->status));
        $this->assertSame(1, $this->in(fn () => AgentAlert::where('user_id', $this->ana->user_id)->where('kind', 'visit')->where('title', 'like', 'Carla confirmou%')->count()));
        $this->assertTrue($this->in(fn () => Message::where('direction', 'out')->where('body', 'like', 'Visita confirmada%')->exists()));

        // Um segundo "sim" não confirma mais nada (não há pedido pendente dessa pessoa).
        $this->reply($number, '+5511977776666', 'sim');
        $this->assertSame('scheduled', $this->in(fn () => $other->fresh()->status));
    }

    public function test_no_only_warns_the_agent_and_long_or_unrelated_text_is_ignored(): void
    {
        $number = $this->whatsapp();
        $visit = $this->visit();

        $this->reply($number, '+5511977776666', 'Sim, mas antes queria saber se aceita financiamento e qual o valor do condomínio');
        $this->reply($number, '+5511977776666', 'Qual o endereço?');
        $this->assertSame('scheduled', $this->in(fn () => $visit->fresh()->status));

        $this->reply($number, '+5511977776666', 'Não posso');
        $this->assertSame('scheduled', $this->in(fn () => $visit->fresh()->status)); // quem cancela é o corretor
        $this->assertSame(1, $this->in(fn () => AgentAlert::where('kind', 'visit')->where('title', 'like', '%não pode ir%')->count()));
    }

    public function test_a_yes_without_a_request_or_from_a_stranger_changes_nothing(): void
    {
        $number = $this->whatsapp('pending'); // template não aprovado: nenhum pedido saiu
        $visit = $this->visit();

        $this->reply($number, '+5511977776666', 'sim');
        $this->reply($number, '+5511900001111', 'sim');

        $this->assertSame('scheduled', $this->in(fn () => $visit->fresh()->status));
        $this->assertSame(0, $this->in(fn () => AgentAlert::where('kind', 'visit')->count()));
    }

    public function test_reply_in_another_tenant_never_confirms_this_tenants_visit(): void
    {
        $this->whatsapp();
        $visit = $this->visit('+5511977776666');

        $other = $this->makeTenant();
        $this->addMember($other, Role::Agent);
        $otherNumber = $this->whatsapp('approved', $other);

        // Mesmo telefone escrevendo "sim" para a OUTRA imobiliária.
        $this->reply($otherNumber, '+5511977776666', 'sim', $other);

        $this->assertSame('scheduled', $this->in(fn () => $visit->fresh()->status));
    }

    public function test_resend_respects_the_wallet_the_interval_and_the_url_scope(): void
    {
        $this->whatsapp();
        $visit = $this->visit();
        $lead = $this->in(fn () => Lead::findOrFail($visit->lead_id));
        $bruno = $this->addMember($this->tenant, Role::Agent);
        $foreignVisit = $this->visit('+5511933332222');

        // Outro corretor não alcança o lead; visita de outro lead pela URL deste = 404.
        $this->actingInTenant($bruno->user, $this->tenant)->post(route('app.leads.visits.confirmation', [$lead, $visit]))->assertNotFound();
        $this->actingInTenant($this->ana->user, $this->tenant)->post(route('app.leads.visits.confirmation', [$lead, $foreignVisit]))->assertNotFound();

        // Acabou de sair um pedido: não manda outro em seguida.
        $this->actingInTenant($this->ana->user, $this->tenant)->post(route('app.leads.visits.confirmation', [$lead, $visit]))->assertSessionHasErrors('visit');

        $this->travel(VisitConfirmations::RESEND_MINUTES + 1)->minutes();
        $this->actingInTenant($this->ana->user, $this->tenant)->post(route('app.leads.visits.confirmation', [$lead, $visit]))->assertSessionHasNoErrors();
        $this->assertSame(2, $this->in(fn () => Message::where('template_name', VisitConfirmations::TEMPLATE)->whereHas('conversation', fn ($q) => $q->where('contact_phone', '+5511977776666'))->count()));
    }
}
