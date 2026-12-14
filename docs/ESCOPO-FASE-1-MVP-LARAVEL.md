# Fase 1 — MVP em Laravel: modelo de dados, telas e fluxos

> Versão 0.1 · 29/11/2026
> Complementa `ESCOPO-SISTEMA-IMOBILIARIO.md` (seções 6, 7 e 10). Cobre a **Fase 0 (fundação)** e a **Fase 1 (MVP comercial)**.
> Meta da Fase 1: uma imobiliária de vendas opera 100% no sistema, com leads atendidos por IA 24/7, roleta com SLA, site próprio, cinco portais integrados e painel do gestor em tempo real.

---

## 1. Stack fechada

| Camada | Escolha | Pacotes |
|---|---|---|
| Framework | Laravel 13, PHP 8.4 | `laravel/framework`, `laravel/horizon`, `laravel/reverb`, `laravel/scout`, `laravel/sanctum`, `laravel/pennant` (feature flags) |
| Banco | PostgreSQL 16 + PostGIS | `clickbar/laravel-magellan` (tipos geográficos) |
| Filas, cache, locks | Redis | Horizon para painel de filas |
| Painel da imobiliária | Blade + template Omah (Bootstrap 5 + jQuery), sem scripts inline | Assets do template em `public/omah`, só os plugins usados |
| Painel super admin | Filament 4 | `filament/filament` |
| Site da imobiliária | Blade + Livewire 3 | `livewire/livewire`, `spatie/laravel-sitemap`, `artesaos/seotools` |
| Permissões | Papéis por tenant | `spatie/laravel-permission` com `team_id` = `tenant_id` |
| Auditoria | Trilha por tenant | `spatie/laravel-activitylog` |
| Mídia | Fotos e documentos | `spatie/laravel-medialibrary` + `intervention/image` em fila |
| Busca | Meilisearch | `meilisearch/meilisearch-php` via Scout |
| Estados | Máquinas de estado | `spatie/laravel-model-states` |
| Dinheiro | Inteiros em centavos | `brick/money` |
| Documentos | Exportação e PDF | `maatwebsite/excel`, `barryvdh/laravel-dompdf` |
| IA | API de modelo de linguagem com chamadas de ferramenta | cliente HTTP próprio em `App\Support\Ai` |
| WhatsApp | Meta Cloud API | cliente HTTP próprio em `App\Domains\Messaging\WhatsApp` |
| Testes | Pest 3, Larastan nível 8, Dusk nos fluxos críticos | `pestphp/pest`, `larastan/larastan`, `laravel/dusk` |
| Deploy | Containers (Docker) com Caddy na frente | Caddy On-Demand TLS para domínios próprios |

Decisões herdadas do escopo principal: banco único com `tenant_id`, dinheiro em ledger imutável, idempotência em tudo que vem de fora, isolamento por padrão testado.

---

## 2. Organização do código

Monólito modular. Cada domínio tem models, actions, jobs, events, policies, requests e rotas.

```
app/
  Domains/
    Tenancy/        Tenant, TenantDomain, resolução por host, trait BelongsToTenant
    Identity/       User, TenantUser, papéis, convites, autenticação
    Billing/        Plan, Subscription, cotas de IA, trial (Fase 1: só trial e cota)
    Properties/     Property, fotos, documentos, histórico de preço, condomínios
    People/         Person, consentimentos LGPD, documentos
    Crm/            Lead, LeadEvent, Pipeline, Stage, Task, roleta, SLA
    Deals/          Visit, Proposal, Deal, CommissionSplit
    Messaging/      Conversation, Message, WhatsApp Cloud API, templates
    Ai/             Sessões de IA, ferramentas, cota, resumo de conversa
    Portals/        PortalIntegration, PortalListing, feeds XML, sync, issues, ingestão de leads
    Site/           SiteSettings, SitePage, temas, SEO, domínio próprio
    Insights/       KPIs em tempo real, alertas do gestor
    DataPortability/ Exports, Imports, mapeamento de concorrentes
    Platform/       Painel Filament, status público, logs
  Support/
    Tenancy/        CurrentTenant, middleware, escopo global
    Money/          Casts e helpers de centavos
    Idempotency/    IdempotencyKey, middleware para webhooks
    Audit/          Helpers de activitylog
  Http/
    Middleware/     ResolveTenant, EnsureTenantActive, EnsureRole
routes/
  platform.php     Landing, cadastro, status público
  admin.php        Filament
  web.php          Painel Blade (/app), autenticação e convites
  site.php         Site público da imobiliária
  api.php          API pública v1 (Sanctum) + webhooks
```

Regra: domínios se comunicam por **eventos**. `Crm` não chama `Messaging` diretamente; emite `LeadCreated` e um listener de `Messaging` decide o que fazer.

---

## 3. Multi-tenancy e roteamento

### 3.1 Hosts

| Host | Contexto | Rotas |
|---|---|---|
| `app.produto.com.br` | Painel de todas as imobiliárias | `/login`, `/app/*` (Blade + Omah). O tenant vem do usuário logado; quem pertence a mais de um escolhe no login. |
| `admin.produto.com.br` | Super admin | Filament |
| `produto.com.br` | Plataforma | Landing, `/comecar` (trial), `/status`, `/precos` |
| `{slug}.imob.produto.com.br` | Site da imobiliária | Site público |
| `www.imobiliariacliente.com.br` | Site da imobiliária com domínio próprio | Igual ao subdomínio |

Separar painel e site em hosts distintos simplifica cookies e cache: o site é público e cacheável, o painel é autenticado.

### 3.2 Resolução do tenant

- `ResolveTenant` middleware: no site, pelo host (`tenant_domains.host`); no painel, pela sessão (`current_tenant_id`); na API, pela chave (`api_keys.tenant_id`).
- `CurrentTenant` singleton com `id()`, `get()`, `runAs(Tenant, fn)`.
- Trait `BelongsToTenant`: global scope `where tenant_id = CurrentTenant::id()`, preenche `tenant_id` no `creating`, lança exceção se não houver tenant no contexto.
- Jobs: trait `TenantAware` serializa `tenant_id` e restaura no `handle`.
- Teste `TenantIsolationTest`: percorre `app/Domains/**/Models`, falha se um model marcado `#[TenantScoped]` não usar o trait, e verifica que consulta de um tenant não retorna linhas de outro.

### 3.3 Domínio próprio

- Cliente cadastra o domínio no painel, sistema gera um token de verificação.
- Verificação por registro TXT ou por CNAME apontando para `sites.produto.com.br`.
- Caddy com `on_demand_tls` consulta `GET /internal/tls/allow?domain=` que responde 200 só para domínios verificados. Certificado emitido na primeira visita.
- Job diário `RecheckDomainsJob` marca domínios cujo DNS deixou de apontar.

---

## 4. Modelo de dados da Fase 1

Convenções: `id` bigint autoincremento, `uuid` público para URLs e API, `timestamps`, `soft deletes` onde indicado 🗑. Dinheiro em centavos (`bigint`). 🔒 = tabela com `tenant_id` e trait `BelongsToTenant`.

### 4.1 Plataforma (globais)

**tenants**
| coluna | tipo | obs |
|---|---|---|
| id, uuid | | |
| name | string | nome fantasia |
| legal_name, document | string | CNPJ ou CPF |
| slug | string único | subdomínio |
| status | enum | `trial`, `active`, `past_due`, `suspended`, `cancelled`, `exporting` |
| trial_ends_at | timestamp | 14 dias |
| plan_id | fk plans | |
| settings | jsonb | fuso, moeda, horário comercial, logo, cores |
| onboarding | jsonb | checklist D6: `{domain, portals, team, import, whatsapp}` |
| timestamps, deleted_at 🗑 | | |

**tenant_domains**: `tenant_id`, `host` único, `type` (`subdomain`, `custom`), `verification_token`, `verified_at`, `ssl_ready_at`, `last_checked_at`.

**plans**: `code` (`inicio`, `equipe`, `escala`), `name`, `price_monthly_cents`, `price_yearly_cents`, `max_users`, `max_rental_contracts`, `ai_conversations_included`, `ai_overage_cents`, `features` jsonb, `is_public`.

**subscriptions**: `tenant_id`, `plan_id`, `cycle` (`monthly`, `yearly`), `status`, `current_period_start`, `current_period_end`, `cancelled_at`. Na Fase 1 só registra trial e plano escolhido; cobrança entra na Fase 2.

**ai_quota_ledger**: `tenant_id`, `period` (YYYY-MM), `type` (`included`, `consumed`, `overage`, `bonus`), `conversations` int, `reference_type`, `reference_id`, `created_at`. Saldo é soma, nunca editado. Índice `(tenant_id, period)`.

**users**: `uuid`, `name`, `email` único, `phone`, `password`, `avatar_path`, `locale`, `last_tenant_id`, `two_factor_*`, timestamps.

**tenant_users**: `tenant_id`, `user_id`, `role` (`owner`, `manager`, `agent`, `finance`), `team_id` null, `creci`, `is_active`, `receives_leads` bool, `lead_weight` int (peso na roleta), `invited_at`, `joined_at`. Único `(tenant_id, user_id)`.

**portal_catalog**: `code` (`zap`, `vivareal`, `olx`, `imovelweb`, `chavesnamao`), `name`, `feed_format` (`zap_xml`, `olx_xml`, `imovelweb_xml`), `lead_ingestion` (`email`, `webhook`, `api`), `docs_url`, `is_active`.

**platform_incidents**: `title`, `component` (`app`, `site`, `whatsapp`, `portals`, `ai`), `status` (`investigating`, `identified`, `monitoring`, `resolved`), `started_at`, `resolved_at`, `postmortem` text. Alimenta `/status`.

### 4.2 Imobiliária 🔒

#### Equipe
**teams**: `name`, `manager_user_id`, `branch_id`.
**branches**: `name`, `address` jsonb, `phone`, `whatsapp_number_id`.

#### Imóveis
**properties** 🗑
| coluna | tipo | obs |
|---|---|---|
| id, uuid, tenant_id | | |
| code | string | referência interna, única por tenant (ex.: `AP0123`) |
| title, slug | string | slug único por tenant para o site |
| purpose | enum | `sale`, `rent`, `sale_rent` |
| type_id | fk property_types | apartamento, casa, terreno, sala, galpão |
| status | estado | ver seção 5.1 |
| sale_price_cents, rent_price_cents | bigint null | |
| condo_fee_cents, iptu_cents | bigint null | |
| area_total, area_useful | decimal | m² |
| bedrooms, suites, bathrooms, parking | smallint | |
| floor, units_per_floor | smallint null | |
| features | jsonb | lista de códigos (`piscina`, `churrasqueira`, `portaria_24h`) |
| description | text | |
| ai_description_variants | jsonb | tons gerados pela IA |
| address | jsonb | `{street, number, complement, neighborhood, city, state, zip}` |
| location | geography(Point) | PostGIS |
| show_address_level | enum | `full`, `street`, `neighborhood` |
| condominium_id | fk null | |
| owner_person_id | fk people | proprietário |
| captured_by_user_id | fk users | captador |
| exclusivity_until | date null | |
| keys_location | string null | |
| commission_percent | decimal null | |
| published_on_site | bool | |
| highlight | bool | destaque no site |
| meta | jsonb | campos livres por tenant |
| timestamps, deleted_at | | |

Índices: `(tenant_id, status)`, `(tenant_id, purpose, type_id)`, GiST em `location`, único `(tenant_id, code)`, único `(tenant_id, slug)`.

**property_types**: `code`, `name`, `group` (`residential`, `commercial`, `land`, `rural`). Global com override por tenant opcional.

**property_photos**: `property_id`, `path`, `thumb_path`, `position`, `caption`, `is_cover`, `watermarked`, `width`, `height`, `processed_at`.

**property_documents**: `property_id`, `type` (`matricula`, `iptu`, `planta`, `laudo`, `outro`), `path`, `expires_at`, `uploaded_by`.

**property_price_history**: `property_id`, `field` (`sale`, `rent`), `old_cents`, `new_cents`, `changed_by`, `reason`, `created_at`.

**condominiums**: `name`, `address` jsonb, `location`, `features` jsonb, `developer`, `year_built`.

#### Pessoas
**people** 🗑: `uuid`, `kind` jsonb array (`owner`, `prospect`, `tenant`, `guarantor`), `name`, `email`, `phone` (E.164, índice), `document`, `birth_date`, `address` jsonb, `notes`, `source`, `tags` jsonb, `meta` jsonb. Índice único parcial `(tenant_id, phone)` onde phone não nulo.

**person_consents**: `person_id`, `purpose` (`contact`, `marketing`, `data_processing`), `granted_at`, `revoked_at`, `channel`, `evidence` jsonb (IP, texto exibido).

#### CRM
**pipelines**: `name`, `purpose` (`sale`, `rent`), `is_default`.
**pipeline_stages**: `pipeline_id`, `name`, `position`, `probability`, `is_won`, `is_lost`, `sla_hours` null (tempo máximo nesse estágio antes de alertar).

**lead_sources**: `code`, `name`, `kind` (`portal`, `site`, `whatsapp`, `social`, `referral`, `manual`, `import`), `portal_code` null, `cost_cents_month` null (para custo por lead).

**leads** 🗑
| coluna | tipo | obs |
|---|---|---|
| id, uuid, tenant_id | | |
| person_id | fk people | |
| pipeline_id, stage_id | fk | |
| status | estado | ver 5.2 |
| source_id | fk lead_sources | |
| property_id | fk null | imóvel de interesse inicial |
| assigned_user_id | fk null | corretor atual |
| assigned_at | timestamp | |
| first_response_due_at | timestamp | prazo do SLA |
| first_responded_at | timestamp null | |
| ai_handled | bool | passou pela IA |
| ai_summary | text null | resumo entregue ao corretor (D7) |
| qualification | jsonb | `{purpose, budget_min, budget_max, regions[], bedrooms, urgency, financing, score}` |
| temperature | enum | `cold`, `warm`, `hot` |
| lost_reason_id | fk null | |
| external_ref | string null | id no portal |
| utm | jsonb | |
| last_activity_at | timestamp | |
| timestamps, deleted_at | | |

Índices: `(tenant_id, assigned_user_id, status)`, `(tenant_id, stage_id)`, `(tenant_id, first_response_due_at)` para o job de SLA.

**lead_events**: `lead_id`, `type` (`created`, `assigned`, `reassigned`, `stage_changed`, `note`, `call`, `whatsapp`, `email`, `visit_scheduled`, `visit_done`, `proposal`, `won`, `lost`, `ai_message`, `sla_breached`), `actor_type` (`user`, `ai`, `system`, `contact`), `actor_id`, `payload` jsonb, `created_at`. Particionar por mês quando crescer.

**lead_assignments**: `lead_id`, `user_id`, `assigned_at`, `released_at`, `release_reason` (`sla_breach`, `manual`, `transfer`, `won`, `lost`), `responded_at`. Histórico completo da roleta.

**lead_distribution_rules**: `name`, `priority`, `conditions` jsonb (`{purpose, regions[], price_min, price_max, source_kinds[], property_type_ids[]}`), `strategy` (`round_robin`, `weighted`, `performance`, `fixed_user`, `team`), `target` jsonb (`{user_ids[], team_id}`), `sla_minutes`, `fallback_rule_id`, `is_active`, `schedule` jsonb (dias e horários em que a regra vale).

**lost_reasons**: `name`, `position`.

**tasks**: `lead_id` null, `property_id` null, `user_id`, `title`, `due_at`, `done_at`, `type` (`call`, `followup`, `visit`, `document`, `other`).

#### Negócios
**visits**: `lead_id`, `property_id`, `user_id`, `scheduled_at`, `duration_min`, `status` (`scheduled`, `confirmed`, `done`, `no_show`, `cancelled`), `feedback` text, `feedback_rating` smallint, `feedback_sent_to_owner_at`, `google_event_id`, `created_by_type` (`user`, `ai`).

**proposals**: `lead_id`, `property_id`, `amount_cents`, `conditions` text, `status` (`draft`, `sent`, `countered`, `accepted`, `rejected`, `expired`), `parent_proposal_id` (contraproposta), `valid_until`, `created_by`.

**deals**: `lead_id`, `property_id`, `proposal_id`, `kind` (`sale`, `rent`), `amount_cents`, `commission_total_cents`, `closed_at`, `status` (`open`, `signed`, `paid`, `cancelled`).

**commission_splits**: `deal_id`, `user_id` null, `partner_tenant_id` null (Fase 4), `role` (`captador`, `vendedor`, `gestor`, `parceiro`, `imobiliaria`), `percent`, `amount_cents`.

#### Mensageria e IA
**whatsapp_numbers**: `phone_number_id`, `waba_id`, `display_phone`, `access_token` (criptografado), `webhook_verify_token`, `owner_user_id` null (número de corretor), `is_default`, `quality_rating`, `status`.

**conversations**: `uuid`, `person_id`, `lead_id` null, `channel` (`whatsapp`, `site_chat`, `email`), `whatsapp_number_id`, `status` (`ai`, `waiting_agent`, `with_agent`, `closed`), `assigned_user_id`, `ai_session_id`, `last_message_at`, `unread_count`, `window_expires_at` (janela de 24h da Meta). Índice `(tenant_id, status, last_message_at)`.

**messages**: `conversation_id`, `direction` (`in`, `out`), `sender_type` (`contact`, `user`, `ai`, `system`), `sender_id`, `type` (`text`, `image`, `audio`, `document`, `template`, `location`, `interactive`), `body` text, `media_path`, `external_id` (wamid, único), `status` (`queued`, `sent`, `delivered`, `read`, `failed`), `error` jsonb, `sent_at`, `created_at`.

**message_templates**: `name`, `category`, `language`, `body`, `variables` jsonb, `meta_template_id`, `approval_status`.

**ai_sessions**: `conversation_id`, `lead_id`, `status` (`active`, `handed_off`, `completed`, `aborted`), `goal` (`qualify`, `schedule`, `answer`), `turns`, `tokens_in`, `tokens_out`, `tool_calls` jsonb, `summary` text, `qualification` jsonb, `handoff_reason`, `started_at`, `ended_at`. Cada sessão consome 1 conversa da cota.

**ai_settings** (uma linha por tenant): `enabled`, `persona_name`, `tone`, `business_hours_only` bool (se false, IA atende 24/7), `outside_hours_mode` (`ai`, `ai_then_queue`, `autoreply`), `may_schedule_visits`, `may_quote_prices`, `forbidden_topics` jsonb, `handoff_keywords` jsonb, `max_turns_before_handoff`, `greeting`.

#### Portais
**portal_integrations**: `portal_code`, `status` (`inactive`, `pending`, `active`, `error`), `credentials` jsonb criptografado, `feed_token` (segredo da URL do XML), `lead_inbox_address` (e-mail único por tenant e portal), `publish_all` bool, `last_sync_at`, `last_lead_at`, `settings` jsonb (plano contratado, limite de anúncios, destaque).

**portal_listings**: `property_id`, `portal_code`, `status` (ver 5.3), `external_id`, `external_url`, `published_at`, `last_seen_active_at`, `position_rank` null, `issues_count`, `meta` jsonb. Único `(property_id, portal_code)`.

**portal_sync_runs**: `portal_code`, `type` (`feed_build`, `status_check`, `lead_pull`), `started_at`, `finished_at`, `status`, `listings_total`, `listings_changed`, `errors` jsonb.

**portal_listing_issues**: `portal_listing_id`, `kind` (`rejected`, `no_photos`, `duplicate`, `offline`, `low_rank`, `missing_field`, `price_mismatch`), `severity`, `detail` jsonb, `detected_at`, `resolved_at`. Único parcial por `(portal_listing_id, kind)` enquanto não resolvido.

**portal_inbound_leads**: `portal_code`, `raw` jsonb ou text (e-mail bruto), `parsed` jsonb, `lead_id` null, `status` (`received`, `parsed`, `matched`, `failed`), `hash` único (idempotência).

#### Site
**site_settings** (uma linha por tenant): `theme` (`clean`, `bold`, `classic`), `primary_color`, `logo_path`, `favicon_path`, `hero_title`, `hero_subtitle`, `about` text, `contact` jsonb, `social` jsonb, `seo` jsonb (title, description, GA4, Meta Pixel), `show_prices`, `whatsapp_cta_number`, `privacy_policy` text, `custom_css`.

**site_pages**: `slug`, `title`, `body` (markdown), `is_published`, `position`, `seo` jsonb.

**site_inquiries**: `property_id` null, `name`, `email`, `phone`, `message`, `consent` bool, `ip`, `user_agent`, `lead_id`, `created_at`. Formulário do site.

#### Dados e integração
**imports**: `source` (`csv`, `kenlo`, `loft`, `jetimob`, `imobzi`, `superlogica`), `status` (`uploaded`, `mapping`, `validating`, `validated`, `applying`, `applied`, `failed`, `rolled_back`), `file_path`, `mapping` jsonb, `summary` jsonb (`{rows, valid, invalid, duplicates, created, updated}`), `created_by`, `applied_at`.
**import_rows**: `import_id`, `row_number`, `entity` (`property`, `person`, `lead`), `raw` jsonb, `normalized` jsonb, `status` (`valid`, `invalid`, `duplicate`, `applied`), `errors` jsonb, `target_id` null.

**exports**: `requested_by`, `scope` (`full`, `properties`, `people`, `leads`, `conversations`), `status` (`queued`, `building`, `ready`, `expired`, `failed`), `file_path`, `size_bytes`, `expires_at`, `download_count`.

**api_keys**: `name`, `key_hash`, `prefix` (8 chars visíveis), `scopes` jsonb, `last_used_at`, `expires_at`, `created_by`, `revoked_at`.
**webhooks**: `url`, `secret`, `events` jsonb, `is_active`, `failures_count`, `disabled_at`.
**webhook_deliveries**: `webhook_id`, `event`, `payload` jsonb, `attempt`, `response_status`, `response_body` (truncado), `delivered_at`, `next_retry_at`.

**activity_log** (spatie) com `tenant_id` adicionado. **notifications** (Laravel) com `tenant_id`.

---

## 5. Máquinas de estado

### 5.1 Imóvel (`properties.status`)
```
draft ──publish──▶ available ──reserve──▶ reserved ──close──▶ sold | rented
  ▲                   │  ▲                   │
  │                   │  └──release──────────┘
  └──unpublish────────┘
available | reserved ──suspend──▶ suspended ──reactivate──▶ available
qualquer ──archive──▶ archived
```
Regras: só `available` entra no feed dos portais e no site. `sold`/`rented` saem dos portais no próximo feed e disparam `PropertyClosed`.

### 5.2 Lead (`leads.status`)
```
new ──(roleta)──▶ assigned ──(primeira resposta)──▶ in_contact ──▶ qualified ──▶ visiting ──▶ negotiating ──▶ won
 │                   │                                                                              └──▶ lost
 │                   └──(SLA estourado)──▶ reassigning ──(roleta)──▶ assigned
 └──(IA ativa)──▶ ai_handling ──(handoff)──▶ assigned
qualquer ──▶ lost  ·  lost ──reopen──▶ in_contact
```
`first_response_due_at` é recalculado a cada `assigned`. `first_responded_at` é gravado na primeira mensagem de saída de um usuário humano ou em `lead_events.type = call`.

### 5.3 Anúncio no portal (`portal_listings.status`)
```
pending ──(feed publicado)──▶ published ──(confirmado no portal)──▶ active
active ──(não visto em 2 checagens)──▶ offline
active | published ──(portal rejeitou)──▶ rejected
qualquer ──(imóvel saiu do feed)──▶ removed
```
Cada transição para `rejected`, `offline` ou detecção de `no_photos` cria uma `portal_listing_issue`.

### 5.4 Conversa (`conversations.status`)
```
ai ──(handoff ou palavra-chave ou fora do escopo)──▶ waiting_agent ──(corretor abre)──▶ with_agent ──▶ closed
ai ──(objetivo cumprido, visita agendada)──▶ with_agent  (corretor já com resumo)
closed ──(nova mensagem do contato)──▶ ai | with_agent (conforme ai_settings)
```

### 5.5 Importação (`imports.status`)
`uploaded → mapping → validating → validated → applying → applied`, com `failed` em qualquer ponto e `rolled_back` a partir de `applied` nas primeiras 72 horas. Nada é apagado no tenant: aplicar cria registros marcados com `import_id`; rollback remove só esses.

---

## 6. Telas por papel

Todas as telas do painel vivem em `/app`, em Blade com o template Omah. Interações sem scripts inline: o JavaScript vem de arquivos (`public/js/app-ui.js`). Componentes compartilhados: `DataTable` com filtros salvos, `Drawer` lateral para detalhe rápido, `CommandPalette` (Ctrl+K) para buscar imóvel, pessoa ou lead.

### 6.1 Corretor (`agent`)

| Tela | Rota | Conteúdo e ações |
|---|---|---|
| **Hoje** | `/app` | Leads novos aguardando primeira resposta com cronômetro do SLA, visitas do dia, tarefas vencidas, conversas não lidas. Ação em um clique: abrir WhatsApp, ligar, marcar visita. |
| **Funil** | `/app/leads` | Kanban por estágio com cards (nome, imóvel, temperatura, tempo no estágio, origem). Arrastar muda estágio. Filtro por origem, período, temperatura. Alternância para lista. |
| **Lead** | `/app/leads/{uuid}` | Cabeçalho com pessoa, origem, corretor, SLA. Aba *Resumo da IA* em destaque (critérios, orçamento, regiões, urgência, imóveis sugeridos). Linha do tempo unificada de `lead_events` e mensagens. Painel direito com *Imóveis compatíveis* (match automático) e botão *Enviar seleção pelo WhatsApp*. Ações: agendar visita, registrar ligação, criar proposta, marcar perdido com motivo, transferir. |
| **Caixa de entrada** | `/app/inbox` | Lista de conversas (filtro: minhas, aguardando, com IA, todas), painel de chat com mídia, respostas rápidas, templates aprovados, indicador da janela de 24h, botão *Assumir conversa* quando está com a IA. Tempo real via Reverb. |
| **Imóveis** | `/app/properties` | Lista e mapa (PostGIS), filtros completos, status, portais onde está ativo, dias sem visita. |
| **Imóvel** | `/app/properties/{uuid}` | Abas: Ficha, Fotos (arrastar para ordenar, capa, marca d'água), Documentos, Portais (status por portal e issues), Histórico de preço, Leads interessados, Visitas. Botão *Gerar descrição com IA* (3 tons). Botão *Compartilhar* gera link público e mensagem pronta. |
| **Novo imóvel** | `/app/properties/new` | Formulário em etapas: tipo e finalidade, endereço com mapa e CEP, características, valores, fotos, proprietário, publicação (site e portais). Salva como `draft` a cada etapa. |
| **Agenda** | `/app/calendar` | Semana e dia com visitas e tarefas. Sincronização Google Calendar. Confirmar visita envia template pelo WhatsApp ao interessado. |
| **Visita** | drawer | Registrar realizada ou no-show, feedback e nota. Enviar feedback ao proprietário (D15, versão simples). |
| **Pessoas** | `/app/people` | Proprietários e interessados, fusão de duplicados, consentimentos LGPD. |
| **Minha performance** | `/app/me/stats` | Tempo médio de primeira resposta, leads por estágio, visitas, conversão, comparado à média da equipe. |

### 6.2 Gestor (`manager`) · tudo do corretor mais

| Tela | Rota | Conteúdo e ações |
|---|---|---|
| **Painel em tempo real** | `/app/dashboard` | Leads hoje por origem, funil ao vivo, tempo de resposta por corretor (semáforo), leads estourando SLA agora, imóveis sem visita há 30+ dias, anúncios com problema nos portais, custo por lead por canal. Atualiza via Reverb. Alertas configuráveis por WhatsApp. |
| **Equipe** | `/app/team` | Membros, papéis, equipes, peso na roleta, recebe leads sim/não, convites. |
| **Regras de distribuição** | `/app/settings/distribution` | Lista ordenada de regras com condições, estratégia, SLA em minutos, fallback e horários. Simulador: "um lead assim cairia para quem?". |
| **Portais** | `/app/portals` | Cards por portal: status, anúncios ativos, leads no mês, problemas abertos. Página do portal com URL do feed, caixa de e-mail de leads, lista de issues com ação (abrir imóvel). |
| **Relatórios** | `/app/reports` | Período, por corretor, origem, tipo de imóvel. Exportar CSV. |
| **Pipelines** | `/app/settings/pipelines` | Estágios, probabilidades, SLA por estágio, motivos de perda. |
| **IA** | `/app/settings/ai` | Ligar/desligar, persona e tom, horário, o que pode prometer, palavras de handoff, cota do mês com consumo e projeção. Modo de teste: conversar com a IA no painel como se fosse um lead. |

### 6.3 Dono (`owner`) · tudo do gestor mais

| Tela | Rota | Conteúdo |
|---|---|---|
| **Site** | `/app/site` | Tema, cores, logo, textos, páginas, SEO, política de privacidade, domínio próprio com passo a passo de DNS e status de verificação. Pré-visualização ao vivo. |
| **WhatsApp** | `/app/settings/whatsapp` | Conectar número via Embedded Signup da Meta, números por corretor, templates e status de aprovação. |
| **Integrações** | `/app/settings/integrations` | Chaves de API, webhooks com log de entregas, Google Calendar. |
| **Importar dados** | `/app/settings/import` | Assistente: origem, upload, mapeamento de colunas com sugestão automática, relatório de validação (válidos, inválidos, duplicados) com download, aplicar, desfazer em até 72h. |
| **Exportar tudo** | `/app/settings/export` | Um botão. Gera pacote ZIP com CSV, JSON e fotos; link válido por 7 dias. Histórico. |
| **Assinatura** | `/app/settings/billing` | Plano, trial, limites e consumo. Mudança de plano entra na Fase 2. |
| **Onboarding** | `/app/onboarding` | Checklist D6 com progresso. Aparece até concluir. |

### 6.4 Super admin (Filament, `admin.`)

Recursos: Tenants (status, plano, trial, cotas, impersonar com registro em auditoria), Planos, Catálogo de portais, Incidentes (alimenta `/status`), Filas (Horizon), Consumo de IA por tenant, Importações com erro, Logs de webhook da Meta, Domínios pendentes.

### 6.5 Site público da imobiliária (Blade + Livewire)

| Página | Rota | Conteúdo |
|---|---|---|
| Home | `/` | Busca com finalidade, tipo, cidade/bairro, faixa de preço, quartos. Destaques. CTA de WhatsApp. |
| Resultados | `/imoveis/{finalidade}/{tipo?}/{cidade?}/{bairro?}` | Lista e mapa, filtros, ordenação, paginação, URLs amigáveis. |
| Imóvel | `/imovel/{slug}-{code}` | Galeria, ficha, mapa com nível de endereço configurado, imóveis semelhantes, formulário e botão de WhatsApp com mensagem pré-preenchida (cai no CRM com `property_id`). Schema.org `RealEstateListing`. |
| Corretor | `/equipe/{slug}` | Perfil e imóveis. |
| Páginas | `/{slug}` | Sobre, contato, política de privacidade. |
| Técnicas | `/sitemap.xml`, `/robots.txt`, `/feed/{portal}/{token}.xml` | Sitemap automático e feeds dos portais. |

### 6.6 Interessado (sem tela, pelo WhatsApp)

Fluxo da IA (D7): saudação da persona, pergunta o que procura, confirma finalidade, faixa, região, quartos, prazo e financiamento, sugere até 3 imóveis com foto e link, oferece horários de visita conforme agenda do corretor, confirma e avisa que o corretor assume. O interessado pode a qualquer momento pedir "falar com atendente".

---

## 7. Fluxos técnicos críticos

### 7.1 Entrada de lead e roleta com SLA (D8)

1. Origem cria o lead: `SiteInquiryController`, `PortalInboundLeadJob`, `WhatsAppWebhookController` (novo número desconhecido) ou cadastro manual.
2. `CreateLeadAction` normaliza telefone, procura `people` pelo telefone, cria ou vincula, cria `leads` em `new`, emite `LeadCreated`.
3. Listener `DistributeLead`: avalia `lead_distribution_rules` por prioridade; a primeira cuja condição e horário batem define a estratégia.
   - `round_robin`: próximo em `tenant_users` elegíveis, usando lock Redis por tenant.
   - `weighted`: sorteio por `lead_weight`.
   - `performance`: menor tempo médio de resposta nos últimos 30 dias.
4. Cria `lead_assignments`, grava `assigned_user_id`, `first_response_due_at = now + sla_minutes`, status `assigned`. Emite `LeadAssigned` → notificação push e WhatsApp ao corretor com o resumo.
5. Se `ai_settings.enabled` e fora do horário (ou `business_hours_only = false`), o lead vai antes para `ai_handling`; a roleta roda em paralelo para já ter dono quando a IA fizer o handoff.
6. Scheduler a cada minuto: `CheckLeadSlaJob` busca `assigned` com `first_response_due_at < now` e `first_responded_at null`; libera com `release_reason = sla_breach`, registra `lead_events.sla_breached`, emite `LeadSlaBreached` (alerta ao gestor) e redistribui excluindo o corretor anterior.
7. `first_responded_at` é gravado por listener em `MessageSent` (sender humano) e em `lead_events.call`.

### 7.2 Atendimento de IA no WhatsApp (D7)

1. Meta envia webhook em `POST /webhooks/whatsapp/{tenant_uuid}`; middleware valida assinatura `X-Hub-Signature-256`; `IdempotencyKey` por `wamid` descarta duplicados; responde 200 imediatamente e despacha `ProcessInboundWhatsAppJob`.
2. O job grava `messages`, acha ou cria `conversations` e `people` pelo telefone; se não há lead aberto, cria via `CreateLeadAction` com origem `whatsapp`.
3. Se `conversations.status = ai`: despacha `AiTurnJob` na fila `ai` (concorrência limitada por tenant).
4. `AiTurnJob` monta o contexto: persona e limites de `ai_settings`, últimas 30 mensagens, `qualification` atual, ferramentas disponíveis:
   - `search_properties(filters)` → consulta Scout limitada ao tenant e a `status = available`.
   - `get_property(code)`.
   - `get_available_slots(user_id, date_range)` → agenda do corretor.
   - `schedule_visit(property_code, datetime)` → cria `visits` com `created_by_type = ai`.
   - `update_qualification(fields)`.
   - `handoff(reason)`.
5. A resposta sai por `SendWhatsAppMessageJob` (fila `whatsapp`, rate limit por número). Mídia de imóvel vai como imagem com legenda e link do site.
6. Handoff: por pedido do contato, palavra-chave, `max_turns`, tema proibido ou objetivo cumprido. O job gera `ai_sessions.summary` (critérios, imóveis mostrados, objeções, próximo passo), copia para `leads.ai_summary`, muda `conversations.status` para `waiting_agent`, emite `ConversationHandedOff` → notificação ao corretor.
7. Cota: ao abrir `ai_sessions`, grava `ai_quota_ledger.consumed = 1`; se o saldo do período for zero e o plano não permitir excedente, a IA responde a mensagem padrão e encaminha direto ao corretor.
8. Guardrails: nunca inventar imóvel (só o que as ferramentas retornaram), nunca prometer desconto, preço só se `may_quote_prices`, sempre se identificar como assistente virtual na primeira mensagem.

### 7.3 Portais (D11)

1. **Feed**: `BuildPortalFeedJob` por tenant e portal, agendado a cada 2 horas e sob demanda ao publicar imóvel. Gera XML no formato do portal (ZAP e Viva Real compartilham o formato do Grupo OLX; OLX e ImovelWeb têm os próprios) e grava em S3; a URL `/feed/{portal}/{token}.xml` serve o arquivo com cache. Cada imóvel no feed vira ou atualiza `portal_listings` (`pending → published`).
2. **Leads**: cada integração tem um `lead_inbox_address` (`leads+{tenant}-{portal}@in.produto.com.br`). E-mails chegam por webhook do provedor de e-mail de entrada, viram `portal_inbound_leads`, `ParsePortalLeadJob` extrai nome, telefone, e-mail, mensagem e código do imóvel com parser por portal e fallback por IA; cria o lead com `external_ref`. Hash do e-mail garante idempotência.
3. **Checagem de estado**: `CheckPortalListingsJob` diário. Onde há API, consulta o status. Onde não há, verifica a URL do anúncio (`external_url`) e o espelho do feed. Regras: imóvel sem foto processada → `no_photos`; dois imóveis com mesmo endereço e área → `duplicate`; anúncio não visto em duas checagens → `offline`; campo obrigatório do portal ausente → `missing_field`. Cria ou resolve `portal_listing_issues` e emite `PortalIssueDetected` para o painel do gestor.

### 7.4 Importação (D5)

1. Upload do arquivo → `imports.uploaded`. Para exportações conhecidas de concorrentes, o `source` define um mapeamento padrão em `config/imports/{source}.php`.
2. Tela de mapeamento mostra colunas detectadas e sugestão por nome e amostra. Salva `mapping`.
3. `ValidateImportJob` processa em lotes de 500: normaliza, valida regras (CEP, telefone, preço), detecta duplicado por `code`, `phone` ou endereço + área, grava `import_rows`. Resumo na tela, com download dos inválidos.
4. `ApplyImportJob` cria registros com `import_id` em `meta`; fotos por URL baixam em fila separada. Nenhum registro existente é apagado; duplicados viram atualização só se o usuário marcar.
5. `RollbackImportJob` disponível por 72 horas.

### 7.5 Exportação total (D4)

`BuildExportJob` gera CSV e JSON por entidade (imóveis, fotos com URLs assinadas e cópia dos arquivos, pessoas, leads, eventos, conversas, mensagens, visitas, propostas) e um `README.md` com o dicionário de dados, compacta em ZIP em S3, link assinado por 7 dias. Disponível também via `GET /api/v1/exports`. Em tenant `cancelled`, a exportação continua funcionando por 90 dias.

---

## 8. Rotas

### 8.1 Web (painel, `tenant.php`, prefixo `/app`, middleware `auth`, `ResolveTenant`, `EnsureTenantActive`)

```
GET  /app                                 Hoje
GET  /app/dashboard                       Painel do gestor
GET  /app/leads · POST /app/leads · GET /app/leads/{lead} · PATCH /app/leads/{lead}
POST /app/leads/{lead}/stage · /assign · /lose · /reopen · /notes · /calls
GET  /app/inbox · GET /app/inbox/{conversation} · POST /app/inbox/{conversation}/messages · POST .../take-over · POST .../close
GET  /app/properties · POST · GET /app/properties/{property} · PATCH · DELETE
POST /app/properties/{property}/photos · PATCH .../photos/order · DELETE .../photos/{photo}
POST /app/properties/{property}/publish · /unpublish · /status · /ai-description
GET  /app/calendar · POST /app/visits · PATCH /app/visits/{visit}
POST /app/proposals · PATCH /app/proposals/{proposal}
GET  /app/people · POST · GET /app/people/{person} · PATCH · POST /app/people/merge
GET  /app/team · POST /app/team/invite · PATCH /app/team/{member}
GET  /app/portals · GET /app/portals/{portal} · POST /app/portals/{portal}/activate · /sync
GET  /app/reports
GET  /app/settings/{distribution|pipelines|ai|site|whatsapp|integrations|import|export|billing}
POST /app/settings/distribution/rules · /simulate
POST /app/settings/ai/test
POST /app/settings/site/domains · POST .../verify
POST /app/settings/import · POST .../{import}/mapping · /validate · /apply · /rollback
POST /app/settings/export
GET  /app/onboarding · POST /app/onboarding/{step}/complete
```

### 8.2 Site (`site.php`, middleware `ResolveTenantByHost`, cache)

```
GET /                                   home
GET /imoveis/{purpose}/{type?}/{city?}/{neighborhood?}
GET /imovel/{slug}-{code}
GET /equipe/{slug}
GET /{page}
POST /contato                           site_inquiries → lead
GET /sitemap.xml · /robots.txt
GET /feed/{portal}/{token}.xml
```

### 8.3 API pública v1 (`api.php`, Sanctum por `api_keys`, rate limit por chave)

```
GET/POST        /api/v1/properties · GET/PATCH/DELETE /api/v1/properties/{uuid}
POST            /api/v1/properties/{uuid}/photos
GET/POST        /api/v1/leads · GET/PATCH /api/v1/leads/{uuid}
GET/POST        /api/v1/people
GET             /api/v1/visits · /api/v1/proposals · /api/v1/conversations/{uuid}/messages
POST            /api/v1/exports · GET /api/v1/exports/{uuid}
GET/POST/DELETE /api/v1/webhooks
```
Eventos de webhook: `lead.created`, `lead.assigned`, `lead.stage_changed`, `lead.won`, `lead.lost`, `property.created`, `property.updated`, `property.status_changed`, `visit.scheduled`, `visit.done`, `proposal.created`, `conversation.handed_off`. Assinatura HMAC-SHA256 no header, retentativas 1m, 5m, 30m, 2h, 12h; desativa após 20 falhas seguidas.

### 8.4 Webhooks de entrada

```
GET/POST /webhooks/whatsapp/{tenant_uuid}     Meta (verificação e mensagens)
POST     /webhooks/inbound-email               provedor de e-mail (leads de portais)
POST     /webhooks/google-calendar             alterações na agenda
GET      /internal/tls/allow?domain=           Caddy On-Demand TLS (rede interna)
```

---

## 9. Filas, jobs e rotinas

| Fila | Jobs | Observação |
|---|---|---|
| `default` | eventos, notificações, activitylog | |
| `media` | `ProcessPropertyPhotoJob` (redimensiona, marca d'água, WebP), `DownloadImportPhotoJob` | CPU |
| `whatsapp` | `SendWhatsAppMessageJob` | rate limit por `whatsapp_number_id` (80/s na Meta, usar 20/s) |
| `ai` | `AiTurnJob`, `GenerateAiDescriptionJob`, `SummarizeConversationJob` | concorrência máxima por tenant = 3 |
| `portals` | `BuildPortalFeedJob`, `CheckPortalListingsJob`, `ParsePortalLeadJob` | |
| `exports` | `BuildExportJob`, `ValidateImportJob`, `ApplyImportJob`, `RollbackImportJob` | long running, timeout 30 min |
| `search` | indexação Scout | |

**Scheduler**
| Frequência | Job |
|---|---|
| a cada minuto | `CheckLeadSlaJob`, `CheckStageSlaJob` |
| a cada 5 min | `CloseExpiredWhatsAppWindowsJob` (marca `window_expires_at`) |
| a cada 2 h | `BuildPortalFeedJob` para integrações ativas |
| diário 06:00 | `CheckPortalListingsJob`, `DetectStalePropertiesJob` (30+ dias sem visita), `RecheckDomainsJob` |
| diário 08:00 | `SendManagerDailyDigestJob` (WhatsApp ao gestor) |
| diário 02:00 | `ExpireExportsJob`, `PurgeOldImportRowsJob` |
| mensal dia 1 | `ResetAiQuotaJob` (grava `included` do novo período) |
| diário | `EndTrialsJob` (trial vencido → `suspended` com aviso 3 dias antes) |

---

## 10. Eventos de domínio

`TenantCreated`, `TenantSuspended`, `TenantCancelled`
`PropertyCreated`, `PropertyPublished`, `PropertyStatusChanged`, `PropertyPriceChanged`, `PropertyClosed`
`LeadCreated`, `LeadAssigned`, `LeadReassigned`, `LeadFirstResponse`, `LeadStageChanged`, `LeadSlaBreached`, `LeadWon`, `LeadLost`
`VisitScheduled`, `VisitCompleted`, `VisitNoShow`
`ProposalCreated`, `ProposalAccepted`
`MessageReceived`, `MessageSent`, `ConversationHandedOff`, `ConversationClosed`
`AiSessionStarted`, `AiSessionEnded`, `AiQuotaExhausted`
`PortalFeedBuilt`, `PortalLeadReceived`, `PortalIssueDetected`, `PortalIssueResolved`
`ImportValidated`, `ImportApplied`, `ExportReady`
`DomainVerified`, `DomainBroken`

Todo evento com `tenant_id` dispara, por listener genérico, a entrega aos `webhooks` do tenant que assinam o evento correspondente.

---

## 11. Segurança, LGPD e qualidade

Resumo. O estudo completo, com modelo de ameaças por módulo, controles numerados `S-xx`, LGPD e checklist de pronto, está em `ESCOPO-SEGURANCA.md`. Os itens da Fase 0 e 1 daquele documento (seção 6) são obrigatórios nos sprints 0.1 a 1.6.

- Políticas (`Policy`) em todo model de tenant; corretor só vê leads e tarefas próprios, salvo configuração do gestor para carteira aberta.
- Segredos de tenant (tokens da Meta, credenciais de portal) em colunas criptografadas com `encrypted` cast; chave da aplicação rotacionável.
- Consentimento: formulário do site e primeira mensagem da IA registram `person_consents`. Pedido de exclusão anonimiza `people` e mantém `lead_events` sem dados pessoais.
- Auditoria de impersonação do super admin.
- Webhooks de entrada validados por assinatura e idempotentes.
- Backups diários do Postgres com restauração testada mensalmente; esse teste alimenta a página de status.
- Definição de pronto por funcionalidade: testes Pest de ação e de política, Larastan nível 8 sem erros, migration reversível, evento documentado, tela com estado vazio e estado de erro.

---

## 12. Sprints da Fase 0 e Fase 1 (16 semanas)

| Sprint | Entrega |
|---|---|
| **0.1** (sem. 1–2) | Projeto Laravel, Docker, CI, Postgres + PostGIS, Redis, Horizon, multi-tenancy com testes de isolamento, autenticação, papéis, Filament básico, página de status |
| **0.2** (sem. 3–4) | Cadastro de imobiliária com trial, convite de equipe, onboarding checklist, deploy em staging com Caddy e domínio de teste |
| **1.1** (sem. 5–6) | Imóveis: CRUD completo, fotos em fila, mapa, histórico de preço, pessoas e consentimento, busca Meilisearch |
| **1.2** (sem. 7–8) | CRM: pipelines, kanban, lead, linha do tempo, tarefas, visitas, propostas, Google Calendar |
| **1.3** (sem. 9–10) | Roleta com regras, SLA e redistribuição; painel do gestor em tempo real com Reverb; relatórios básicos |
| **1.4** (sem. 11–12) | WhatsApp Cloud API: conexão, caixa de entrada, templates, janela de 24h; IA de atendimento com ferramentas, handoff e resumo; cota |
| **1.5** (sem. 13–14) | Site da imobiliária: temas, busca, página de imóvel, SEO, formulário, domínio próprio; feeds e ingestão de leads de ZAP, Viva Real, OLX, ImovelWeb e Chaves na Mão; checagem de anúncios |
| **1.6** (sem. 15–16) | Importador (CSV, Kenlo, Loft/CRM), exportação total, API v1 e webhooks, PWA do corretor, testes Dusk dos fluxos críticos, piloto com uma imobiliária real |

**Critério de saída da Fase 1:** a imobiliária piloto opera só no sistema por 30 dias, com 100% dos leads de portais e site caindo no CRM, tempo médio de primeira resposta abaixo de 10 minutos em horário comercial e abaixo de 1 minuto pela IA fora dele, zero incidentes de isolamento de dados.
