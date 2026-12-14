<?php

namespace Database\Seeders;

use App\Actions\ChangePropertyStatus;
use App\Actions\LeadWorkflow;
use App\Actions\SaveProperty;
use App\Actions\StorePropertyPhotos;
use App\Enums\LeadEventType;
use App\Enums\PropertyPurpose;
use App\Enums\Role;
use App\Models\AiSession;
use App\Models\AiSetting;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\LeadDistributionRule;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Models\WhatsappNumber;
use App\Models\LeadSource;
use App\Models\Person;
use App\Models\Pipeline;
use App\Models\Property;
use App\Models\PropertyType;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use RuntimeException;

/**
 * Dados de demonstração para desenvolvimento local.
 * Contas (senha de todas: DemoLocal2026):
 *   dono@demo.test      Dono
 *   gestor@demo.test    Gestor
 *   corretor@demo.test  Corretor
 *   outra@demo.test     Dono de outra imobiliária (para testar isolamento)
 */
class DatabaseSeeder extends Seeder
{
    private const PASSWORD = 'DemoLocal2026';

    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('O seeder de demonstração não roda em produção.');
        }

        $context = app(CurrentTenant::class);

        $demo = $this->tenant('Imobiliária Demo', 'demo');
        $other = $this->tenant('Outra Imobiliária', 'outra');

        $owner = $this->member($context, $demo, 'Dona Demo', 'dono@demo.test', Role::Owner);
        $this->member($context, $demo, 'Gestor Demo', 'gestor@demo.test', Role::Manager);
        $agent = $this->member($context, $demo, 'Corretora Demo', 'corretor@demo.test', Role::Agent);
        $otherOwner = $this->member($context, $other, 'Dono Outra', 'outra@demo.test', Role::Owner);

        $context->runAs($demo, fn () => $this->portfolio($owner, $agent));
        $context->runAs($demo, fn () => $this->crm($owner, $agent));
        $context->runAs($demo, fn () => $this->messaging());
        $context->runAs($other, fn () => $this->otherPortfolio($otherOwner));
    }

    /** Carteira de exemplo: um imóvel captado pela dona e dois pela corretora. */
    private function portfolio(TenantUser $owner, TenantUser $agent): void
    {
        $save = app(SaveProperty::class);
        $photos = app(StorePropertyPhotos::class);
        $type = fn (string $code) => PropertyType::where('code', $code)->value('id');

        $marta = $this->person('Marta Oliveira', '+5511987650001', $owner);
        $joao = $this->person('João Pereira', '+5511987650002', $agent);
        $this->person('Carla Souza', '+5511987650003', $owner, ['prospect']);

        $items = [
            [$owner, $marta, 'Apartamento 3 quartos com varanda gourmet', 'apartamento', PropertyPurpose::Sale,
                ['sale_price_cents' => 89000000, 'condo_fee_cents' => 95000, 'area_useful' => 98, 'bedrooms' => 3, 'suites' => 1, 'bathrooms' => 2, 'parking' => 2],
                'Vila Mariana', ['1.jpg', '2.jpg'], 'publish'],
            [$agent, $joao, 'Casa térrea com quintal e churrasqueira', 'casa', PropertyPurpose::SaleRent,
                ['sale_price_cents' => 120000000, 'rent_price_cents' => 650000, 'area_useful' => 180, 'bedrooms' => 4, 'suites' => 2, 'bathrooms' => 3, 'parking' => 3],
                'Butantã', ['3.jpg'], 'publish'],
            [$agent, null, 'Studio mobiliado perto do metrô', 'kitnet', PropertyPurpose::Rent,
                ['rent_price_cents' => 280000, 'condo_fee_cents' => 45000, 'area_useful' => 32, 'bedrooms' => 1, 'bathrooms' => 1],
                'Pinheiros', ['4.jpg'], null],
        ];

        foreach ($items as [$captor, $ownerPerson, $title, $typeCode, $purpose, $values, $neighborhood, $files, $action]) {
            $property = $save->create(array_merge([
                'title' => $title,
                'purpose' => $purpose,
                'type_id' => $type($typeCode),
                'address' => ['neighborhood' => $neighborhood, 'city' => 'São Paulo', 'state' => 'SP'],
                'show_address_level' => 'neighborhood',
                'features' => ['churrasqueira', 'aceita_pet'],
                'description' => "Imóvel de demonstração.\nBem localizado e pronto para visita.",
                'published_on_site' => true,
            ], $values), ['commission_percent' => 6], $ownerPerson?->id, $captor);

            $uploads = array_map(
                fn ($file) => new UploadedFile(public_path('omah/images/property/'.$file), $file, 'image/jpeg', null, true),
                $files,
            );
            $photos->handle($property, $uploads, $captor->user_id);

            if ($action) {
                app(ChangePropertyStatus::class)->handle($property, $action);
            }
        }
    }

    /** Leads de exemplo: um em atendimento com visita, um aguardando contato e um sem responsável. */
    private function crm(TenantUser $owner, TenantUser $agent): void
    {
        $flow = app(LeadWorkflow::class);
        $sale = Pipeline::where('purpose', 'sale')->firstOrFail();
        $rent = Pipeline::where('purpose', 'rent')->firstOrFail();
        $source = fn (string $code) => LeadSource::where('code', $code)->value('id');
        $apartment = Property::where('code', 'AP0001')->firstOrFail();
        $house = Property::where('code', 'CA0002')->firstOrFail();
        $studio = Property::where('code', 'KI0003')->firstOrFail();

        $carla = Person::where('name', 'Carla Souza')->firstOrFail();
        $lead = $flow->create($owner, $carla, [], $sale, $source('zap'), $apartment, 'hot', $agent, 'Procura 3 quartos na Vila Mariana, aprovada no banco.');
        $flow->interact($lead, LeadEventType::Call, 'Conversamos 10 minutos. Quer visitar ainda esta semana.', $agent);
        $flow->moveToStage($lead, $sale->stages()->where('name', 'Qualificado')->firstOrFail(), $agent);
        $flow->scheduleVisit($lead, $apartment, now()->addDay()->setTime(10, 0), 60, $agent);

        $flow->create($agent, null, ['name' => 'Rafael Lima', 'phone' => '+5511976540001', 'email' => null], $sale, $source('instagram'), $house, 'warm', null, 'Viu o anúncio da casa no Instagram.');

        $flow->create($owner, null, ['name' => 'Beatriz Nunes', 'phone' => '+5511976540002', 'email' => null], $rent, $source('site'), $studio, 'warm', null, 'Pediu informações pelo site sobre o studio.');

        $rule = new LeadDistributionRule;
        $rule->name = 'Portais: resposta rápida';
        $rule->priority = 10;
        $rule->strategy = 'round_robin';
        $rule->sla_minutes = 10;
        $rule->conditions = ['source_kinds' => ['portal']];
        $rule->save();

        $task = new Task(['title' => 'Enviar simulação de financiamento', 'type' => 'followup', 'due_at' => now()->addHours(3)]);
        $task->lead_id = $lead->id;
        $task->user_id = $agent->user_id;
        $task->created_by_user_id = $agent->user_id;
        $task->save();
    }

    /** WhatsApp e IA: um número de teste, templates e duas conversas de exemplo. */
    private function messaging(): void
    {
        $number = new WhatsappNumber;
        $number->display_phone = '+551140000000';
        $number->phone_number_id = '100200300400500';
        $number->is_default = true;
        $number->save();

        $settings = AiSetting::current();
        $settings->enabled = true;
        $settings->save();

        foreach ([
            ['retomar_contato', 'Olá {{1}}, aqui é da Imobiliária Demo. Podemos continuar a conversa sobre o imóvel {{2}}?', 2, 'approved'],
            ['confirmar_visita', 'Olá {{1}}, sua visita está marcada para {{2}}. Responda SIM para confirmar.', 2, 'approved'],
            [\App\Actions\AgentAlerts::TEMPLATE, 'Olá {{1}}. {{2}}. Abra o lead: {{3}}', 3, 'approved'],
        ] as [$name, $body, $vars, $status]) {
            $template = new MessageTemplate;
            $template->name = $name;
            $template->body = $body;
            $template->variables = $vars;
            $template->approval_status = $status;
            $template->save();
        }

        // 1) Contato novo atendido pela IA, que passou para a corretora com resumo.
        $marcos = new Person(['name' => 'Marcos Pereira', 'phone' => '+5511955550001', 'kind' => ['prospect'], 'source' => 'whatsapp']);
        $marcos->save();
        $flow = app(LeadWorkflow::class);
        $lead = $flow->createFromChannel($marcos, Pipeline::where('purpose', 'sale')->firstOrFail(), LeadSource::where('kind', 'whatsapp')->value('id'), true);

        $conversation = $this->conversation($number, $marcos, $lead, now()->subMinutes(12));
        $lines = [
            ['in', 'contact', 'Oi, vi um apartamento de vocês. Procuro 3 quartos para comprar.'],
            ['out', 'ai', 'Olá! Sou Lia, assistente virtual da Imobiliária Demo. Que bom ter você aqui! Em qual região você procura e até quanto pretende investir?'],
            ['in', 'contact', 'Vila Mariana, até uns 900 mil. Vou financiar.'],
            ['out', 'ai', "Encontrei esta opção:\n- AP0001: apartamento de 3 quartos na Vila Mariana, 2 vagas, R$ 890.000,00.\nQuer agendar uma visita?"],
            ['in', 'contact', 'Quero sim, sábado de manhã. Pode me passar para um corretor?'],
            ['out', 'ai', 'Vou passar sua conversa para um dos nossos corretores. Ele continua o atendimento por aqui em instantes.'],
        ];
        foreach ($lines as $i => [$dir, $sender, $body]) {
            $this->message($conversation, $dir, $sender, $body, now()->subMinutes(12 - $i * 2));
        }
        $conversation->unread_count = 1;
        $conversation->save();

        $session = new AiSession;
        $session->conversation_id = $conversation->id;
        $session->lead_id = $lead->id;
        $session->started_at = now()->subMinutes(12);
        $session->turns = 3;
        $session->shown_codes = ['AP0001'];
        $session->qualification = ['purpose' => 'sale', 'budget_max' => 900000, 'neighborhoods' => ['Vila Mariana'], 'bedrooms' => 3, 'financing' => true];
        $session->status = 'handed_off';
        $session->handoff_reason = 'requested';
        $session->summary = "Procura apartamento de 3 quartos para comprar na Vila Mariana, até R$ 900 mil, com financiamento.\nViu o AP0001 e quer visitar no sábado de manhã.\nPróximo passo: confirmar a visita e a pré-aprovação do crédito.";
        $session->ended_at = now()->subMinutes(2);
        $session->save();

        $lead->qualification = $session->qualification;
        $lead->save();
        $flow->handoffFromAi($lead, $session->summary, 'requested');

        // 2) Conversa antiga com a janela de 24 h fechada: só template.
        $beatriz = Person::where('name', 'Beatriz Nunes')->firstOrFail();
        $old = $this->conversation($number, $beatriz, Lead::where('person_id', $beatriz->id)->first(), now()->subDays(3));
        $old->status = 'waiting_agent';
        $old->save();
        $this->message($old, 'in', 'contact', 'O studio ainda está disponível?', now()->subDays(3));
    }

    private function conversation(WhatsappNumber $number, Person $person, ?Lead $lead, \Carbon\CarbonInterface $lastInbound): Conversation
    {
        $conversation = new Conversation;
        $conversation->whatsapp_number_id = $number->id;
        $conversation->person_id = $person->id;
        $conversation->lead_id = $lead?->id;
        $conversation->contact_phone = $person->phone;
        $conversation->status = 'waiting_agent';
        $conversation->assigned_user_id = $lead?->assigned_user_id;
        $conversation->last_inbound_at = $lastInbound;
        $conversation->last_message_at = now();
        $conversation->window_expires_at = $lastInbound->copy()->addDay();
        $conversation->save();

        return $conversation;
    }

    private function message(Conversation $conversation, string $direction, string $sender, string $body, \Carbon\CarbonInterface $at): void
    {
        $message = new Message;
        $message->conversation_id = $conversation->id;
        $message->direction = $direction;
        $message->sender_type = $sender;
        $message->body = $body;
        $message->status = $direction === 'in' ? 'received' : 'read';
        $message->external_id = 'wamid.demo.'.\Illuminate\Support\Str::random(16);
        $message->sent_at = $at;
        $message->save();
    }

    private function otherPortfolio(TenantUser $owner): void
    {
        $person = $this->person('Proprietário da Outra', '+5521987650009', $owner);

        app(SaveProperty::class)->create([
            'title' => 'Cobertura da outra imobiliária',
            'purpose' => PropertyPurpose::Sale,
            'type_id' => PropertyType::where('code', 'cobertura')->value('id'),
            'sale_price_cents' => 250000000,
            'address' => ['neighborhood' => 'Leblon', 'city' => 'Rio de Janeiro', 'state' => 'RJ'],
            'show_address_level' => 'neighborhood',
        ], [], $person->id, $owner);
    }

    private function person(string $name, string $phone, TenantUser $creator, array $kind = ['owner']): Person
    {
        $person = new Person(['name' => $name, 'phone' => $phone, 'kind' => $kind]);
        $person->created_by_user_id = $creator->user_id;
        $person->save();

        return $person;
    }

    private function tenant(string $name, string $slug): Tenant
    {
        $tenant = new Tenant(['name' => $name, 'slug' => $slug]);
        $tenant->status = 'trial';
        $tenant->trial_ends_at = now()->addDays(14);
        $tenant->save();

        return $tenant;
    }

    private function member(CurrentTenant $context, Tenant $tenant, string $name, string $email, Role $role): TenantUser
    {
        $user = User::create(['name' => $name, 'email' => $email, 'password' => self::PASSWORD]);
        $user->forceFill(['email_verified_at' => now(), 'last_tenant_id' => $tenant->id])->save();

        return $context->runAs($tenant, function () use ($user, $role): TenantUser {
            $membership = new TenantUser;
            $membership->user_id = $user->id;
            $membership->role = $role;
            $membership->save();

            return $membership;
        });
    }
}
