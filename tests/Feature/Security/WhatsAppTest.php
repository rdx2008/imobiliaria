<?php

namespace Tests\Feature\Security;

use App\Enums\LeadStatus;
use App\Enums\Role;
use App\Jobs\CheckLeadSla;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Models\Person;
use App\Models\PersonConsent;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\WhatsappNumber;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/**
 * Webhook do WhatsApp (S-35, S-36, isolamento) e caixa de entrada (carteira
 * fechada, janela de 24 h, templates). A IA fica desligada aqui; ver AiAttendantTest.
 */
class WhatsAppTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private const SECRET = 'segredo-do-app-de-teste';

    private Tenant $tenant;

    private Tenant $other;

    private TenantUser $owner;

    private TenantUser $ana;

    private TenantUser $bruno;

    private TenantUser $finance;

    private WhatsappNumber $number;

    private WhatsappNumber $otherNumber;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.whatsapp.app_secret' => self::SECRET, 'services.whatsapp.driver' => 'log', 'services.anthropic.key' => null]);

        $this->tenant = $this->makeTenant();
        $this->other = $this->makeTenant();
        $this->owner = $this->addMember($this->tenant, Role::Owner);
        $this->owner->forceFill(['receives_leads' => false])->save();
        $this->ana = $this->addMember($this->tenant, Role::Agent);
        $this->bruno = $this->addMember($this->tenant, Role::Agent);
        $this->finance = $this->addMember($this->tenant, Role::Finance);
        $this->addMember($this->other, Role::Agent);

        $this->number = $this->number($this->tenant, '111111111111111');
        $this->otherNumber = $this->number($this->other, '222222222222222');
    }

    private function in(Tenant $tenant, callable $callback): mixed
    {
        return app(CurrentTenant::class)->runAs($tenant, $callback);
    }

    private function number(Tenant $tenant, string $id): WhatsappNumber
    {
        return $this->in($tenant, function () use ($id) {
            $n = new WhatsappNumber;
            $n->display_phone = '+551140000000';
            $n->phone_number_id = $id;
            $n->access_token = 'token-secreto-'.$id;
            $n->save();

            return $n;
        });
    }

    private function payload(string $phoneNumberId, string $from = '5511988887777', string $text = 'Oi, quero alugar', ?string $wamid = null): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [['changes' => [['field' => 'messages', 'value' => [
                'metadata' => ['phone_number_id' => $phoneNumberId],
                'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Joana Teste']]],
                'messages' => [['id' => $wamid ?? 'wamid.'.fake()->uuid(), 'from' => $from, 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => $text]]],
            ]]]]],
        ];
    }

    private function hook(Tenant $tenant, array $payload, ?string $signature = null)
    {
        $raw = json_encode($payload);
        $signature ??= 'sha256='.hash_hmac('sha256', $raw, self::SECRET);

        return $this->call('POST', '/webhooks/whatsapp/'.$tenant->uuid, [], [], [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => $signature], $raw);
    }

    private function rows(string $table): int
    {
        return DB::table($table)->count();
    }

    // ---------------------------------------------------------------- webhook

    public function test_webhook_rejects_missing_or_invalid_signature(): void
    {
        $payload = $this->payload($this->number->phone_number_id);

        $this->hook($this->tenant, $payload, '')->assertStatus(401);
        $this->hook($this->tenant, $payload, 'sha256='.hash_hmac('sha256', json_encode($payload), 'outro-segredo'))->assertStatus(401);
        $this->hook($this->tenant, $payload, hash_hmac('sha256', json_encode($payload), self::SECRET))->assertStatus(401); // sem prefixo

        $this->assertSame(0, $this->rows('messages'));
        $this->assertSame(0, $this->rows('people'));
    }

    public function test_webhook_is_refused_when_secret_is_not_configured(): void
    {
        config(['services.whatsapp.app_secret' => '']);
        $payload = $this->payload($this->number->phone_number_id);

        $this->hook($this->tenant, $payload, 'sha256='.hash_hmac('sha256', json_encode($payload), ''))->assertStatus(401);
        $this->assertSame(0, $this->rows('messages'));
    }

    public function test_webhook_does_not_open_a_session_or_set_cookies(): void
    {
        $response = $this->hook($this->tenant, $this->payload($this->number->phone_number_id));

        $response->assertOk();
        $this->assertEmpty($response->headers->getCookies());
    }

    public function test_inbound_message_creates_contact_lead_conversation_and_consent(): void
    {
        $this->hook($this->tenant, $this->payload($this->number->phone_number_id))->assertOk();

        $this->in($this->tenant, function () {
            $person = Person::where('phone', '+5511988887777')->firstOrFail();
            $this->assertSame('Joana Teste', $person->name);

            $lead = Lead::where('person_id', $person->id)->firstOrFail();
            $this->assertSame('whatsapp', $lead->source->kind);
            $this->assertContains($lead->assigned_user_id, [$this->ana->user_id, $this->bruno->user_id]);
            $this->assertSame(LeadStatus::Assigned, $lead->status);

            $conversation = Conversation::firstOrFail();
            $this->assertSame('waiting_agent', $conversation->status);
            $this->assertTrue($conversation->isWindowOpen());
            $this->assertSame(1, $conversation->unread_count);
            $this->assertSame('Oi, quero alugar', Message::firstOrFail()->body);

            $this->assertTrue(PersonConsent::where('person_id', $person->id)->where('channel', 'whatsapp')->exists());
        });
    }

    public function test_same_wamid_is_processed_only_once(): void
    {
        $payload = $this->payload($this->number->phone_number_id, wamid: 'wamid.repetido');

        $this->hook($this->tenant, $payload)->assertOk();
        $this->hook($this->tenant, $payload)->assertOk();

        $this->assertSame(1, $this->rows('messages'));
        $this->assertSame(1, $this->rows('leads'));
    }

    public function test_valid_signature_cannot_inject_into_another_tenant(): void
    {
        // O app da Meta é um só: a assinatura é válida, mas o número é da outra imobiliária.
        $this->hook($this->tenant, $this->payload($this->otherNumber->phone_number_id))->assertOk();

        $this->assertSame(0, $this->rows('messages'));
        $this->assertSame(0, $this->rows('conversations'));
        $this->assertSame(0, $this->rows('people'));
    }

    public function test_unknown_or_suspended_tenant_gets_404(): void
    {
        $this->call('POST', '/webhooks/whatsapp/00000000-0000-0000-0000-000000000000', [], [], [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', '{}', self::SECRET)], '{}')
            ->assertNotFound();
    }

    public function test_verification_handshake_requires_this_tenants_token(): void
    {
        $url = '/webhooks/whatsapp/'.$this->tenant->uuid;
        $own = $this->number->webhook_verify_token;
        $foreign = $this->otherNumber->webhook_verify_token;

        $this->get($url.'?hub.mode=subscribe&hub.verify_token='.$own.'&hub.challenge=12345')->assertOk()->assertSeeText('12345');
        $this->get($url.'?hub.mode=subscribe&hub.verify_token='.$foreign.'&hub.challenge=12345')->assertForbidden();
        $this->get($url.'?hub.mode=subscribe&hub.verify_token=errado&hub.challenge=12345')->assertForbidden();
        $this->get($url.'?hub.mode=subscribe&hub.verify_token='.$own.'&hub.challenge=<script>')->assertForbidden();
    }

    public function test_delivery_status_never_goes_backwards(): void
    {
        $this->hook($this->tenant, $this->payload($this->number->phone_number_id))->assertOk();
        $conversation = $this->in($this->tenant, fn () => Conversation::firstOrFail());

        $this->actingInTenant($this->owner->user, $this->tenant)
            ->post(route('app.inbox.reply', $conversation), ['body' => 'Olá!'])->assertRedirect();
        $wamid = $this->in($this->tenant, fn () => Message::where('direction', 'out')->value('external_id'));

        $status = fn (string $s) => ['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => [
            'metadata' => ['phone_number_id' => $this->number->phone_number_id],
            'statuses' => [['id' => $wamid, 'status' => $s]],
        ]]]]]];

        $this->hook($this->tenant, $status('read'))->assertOk();
        $this->hook($this->tenant, $status('delivered'))->assertOk();

        $this->assertSame('read', $this->in($this->tenant, fn () => Message::where('external_id', $wamid)->value('status')));
    }

    // ---------------------------------------------------------------- caixa de entrada

    private function conversationFor(TenantUser $agent): Conversation
    {
        $this->hook($this->tenant, $this->payload($this->number->phone_number_id, '55119'.fake()->unique()->numerify('########')))->assertOk();

        return $this->in($this->tenant, function () use ($agent) {
            $conversation = Conversation::with('lead')->latest('id')->firstOrFail();
            $conversation->lead->forceFill(['assigned_user_id' => $agent->user_id])->save();
            $conversation->forceFill(['assigned_user_id' => $agent->user_id])->save();

            return $conversation->fresh();
        });
    }

    public function test_agent_sees_only_own_conversations(): void
    {
        $mine = $this->conversationFor($this->ana);
        $theirs = $this->conversationFor($this->bruno);

        $this->actingInTenant($this->ana->user, $this->tenant)->get(route('app.inbox.show', $mine))->assertOk();
        $this->actingInTenant($this->ana->user, $this->tenant)->get(route('app.inbox.show', $theirs))->assertNotFound();
        $this->actingInTenant($this->ana->user, $this->tenant)->post(route('app.inbox.reply', $theirs), ['body' => 'oi'])->assertNotFound();
        $this->actingInTenant($this->ana->user, $this->tenant)->patch(route('app.inbox.take', $theirs))->assertNotFound();

        $this->actingInTenant($this->ana->user, $this->tenant)->get(route('app.inbox.index', ['filtro' => 'todas']))
            ->assertOk()->assertSee(route('app.inbox.show', $mine))->assertDontSee(route('app.inbox.show', $theirs));
    }

    public function test_finance_and_other_tenants_cannot_reach_conversations(): void
    {
        $conversation = $this->conversationFor($this->ana);
        $outsider = $this->addMember($this->other, Role::Owner);

        $this->actingInTenant($this->finance->user, $this->tenant)->get(route('app.inbox.index'))->assertForbidden();
        $this->actingInTenant($this->finance->user, $this->tenant)->get(route('app.inbox.show', $conversation))->assertNotFound();
        $this->actingInTenant($outsider->user, $this->other)->get(route('app.inbox.show', $conversation))->assertNotFound();
    }

    public function test_reply_by_assignee_counts_as_first_response(): void
    {
        $conversation = $this->conversationFor($this->ana);

        $this->actingInTenant($this->ana->user, $this->tenant)
            ->post(route('app.inbox.reply', $conversation), ['body' => 'Olá, Joana! Sou a Ana.'])->assertRedirect();

        $this->in($this->tenant, function () use ($conversation) {
            $lead = Lead::findOrFail($conversation->lead_id);
            $this->assertNotNull($lead->first_responded_at);
            $this->assertSame(LeadStatus::InContact, $lead->status);

            $out = Message::where('direction', 'out')->firstOrFail();
            $this->assertSame('sent', $out->status);
            $this->assertSame($this->ana->user_id, $out->sender_user_id);
            $this->assertSame('with_agent', Conversation::findOrFail($conversation->id)->status);
        });
    }

    public function test_free_text_is_blocked_outside_the_24h_window_but_approved_template_works(): void
    {
        $conversation = $this->conversationFor($this->ana);
        $this->in($this->tenant, fn () => $conversation->forceFill(['window_expires_at' => now()->subMinute()])->save());

        [$approved, $pending] = $this->in($this->tenant, function () {
            $make = function (string $name, string $status) {
                $t = new MessageTemplate;
                $t->name = $name;
                $t->body = 'Olá {{1}}, podemos continuar?';
                $t->variables = 1;
                $t->approval_status = $status;
                $t->save();

                return $t;
            };

            return [$make('retomar', 'approved'), $make('rascunho', 'pending')];
        });

        $as = fn () => $this->actingInTenant($this->ana->user, $this->tenant);

        $as()->post(route('app.inbox.reply', $conversation), ['body' => 'oi'])->assertSessionHasErrors('body');
        $as()->post(route('app.inbox.template', $conversation), ['template' => $pending->uuid, 'values' => ['Joana']])->assertSessionHasErrors('template');
        $as()->post(route('app.inbox.template', $conversation), ['template' => $approved->uuid, 'values' => []])->assertSessionHasErrors('values');
        $this->assertSame(0, $this->in($this->tenant, fn () => Message::where('direction', 'out')->count()));

        $as()->post(route('app.inbox.template', $conversation), ['template' => $approved->uuid, 'values' => ['Joana']])->assertRedirect();
        $this->assertSame('Olá Joana, podemos continuar?', $this->in($this->tenant, fn () => Message::where('direction', 'out')->value('body')));
    }

    public function test_template_from_another_tenant_is_not_found(): void
    {
        $conversation = $this->conversationFor($this->ana);
        $foreign = $this->in($this->other, function () {
            $t = new MessageTemplate;
            $t->name = 'alheio';
            $t->body = 'oi';
            $t->approval_status = 'approved';
            $t->save();

            return $t;
        });

        $this->actingInTenant($this->ana->user, $this->tenant)
            ->post(route('app.inbox.template', $conversation), ['template' => $foreign->uuid])->assertNotFound();
    }

    // ---------------------------------------------------------------- configuração

    public function test_only_owner_connects_numbers_and_token_is_encrypted_and_hidden(): void
    {
        $manager = $this->addMember($this->tenant, Role::Manager);
        $data = ['display_phone' => '11 4000-1234', 'phone_number_id' => '333333333333333', 'access_token' => 'EAAG-token-muito-secreto-123456'];

        $this->actingInTenant($manager->user, $this->tenant, passwordConfirmed: true)
            ->post(route('app.settings.whatsapp.numbers.store'), $data)->assertForbidden();
        $this->actingInTenant($this->ana->user, $this->tenant, passwordConfirmed: true)
            ->get(route('app.settings.whatsapp'))->assertForbidden();

        $this->actingInTenant($this->owner->user, $this->tenant, passwordConfirmed: true)
            ->post(route('app.settings.whatsapp.numbers.store'), $data)->assertRedirect();

        $raw = DB::table('whatsapp_numbers')->where('phone_number_id', '333333333333333')->value('access_token');
        $this->assertNotNull($raw);
        $this->assertStringNotContainsString('muito-secreto', $raw);

        $this->actingInTenant($this->owner->user, $this->tenant)->get(route('app.settings.whatsapp'))
            ->assertOk()->assertDontSee('muito-secreto');
    }

    public function test_number_already_used_by_another_tenant_cannot_be_connected(): void
    {
        $this->actingInTenant($this->owner->user, $this->tenant, passwordConfirmed: true)
            ->post(route('app.settings.whatsapp.numbers.store'), [
                'display_phone' => '11 4000-1234', 'phone_number_id' => $this->otherNumber->phone_number_id, 'access_token' => str_repeat('x', 30),
            ])->assertSessionHasErrors('phone_number_id');
    }

    public function test_connecting_a_number_requires_recent_password(): void
    {
        $this->actingInTenant($this->owner->user, $this->tenant)
            ->post(route('app.settings.whatsapp.numbers.store'), ['display_phone' => '1', 'phone_number_id' => '444444444', 'access_token' => str_repeat('x', 30)])
            ->assertRedirect(route('password.confirm'));
    }

    public function test_sla_does_not_breach_while_lead_is_with_the_ai_only_after_handoff(): void
    {
        $lead = $this->in($this->tenant, function () {
            $person = new Person(['name' => 'Teste', 'phone' => '+5511900001111', 'kind' => ['prospect']]);
            $person->save();

            return app(\App\Actions\LeadWorkflow::class)->createFromChannel($person, \App\Models\Pipeline::orderBy('id')->first(), null, true);
        });

        $this->assertSame(LeadStatus::AiHandling, $lead->status);
        $this->assertNotNull($lead->assigned_user_id);
        $this->assertNull($lead->first_response_due_at);

        $this->travel(2)->hours();
        CheckLeadSla::dispatchSync();
        $this->assertSame($lead->assigned_user_id, $this->in($this->tenant, fn () => Lead::findOrFail($lead->id)->assigned_user_id));

        $this->in($this->tenant, fn () => app(\App\Actions\LeadWorkflow::class)->handoffFromAi($lead, 'Resumo', 'requested'));
        $fresh = $this->in($this->tenant, fn () => Lead::findOrFail($lead->id));
        $this->assertSame(LeadStatus::Assigned, $fresh->status);
        $this->assertTrue($fresh->first_response_due_at->isFuture());
        $this->assertSame('Resumo', $fresh->ai_summary);
    }
}
