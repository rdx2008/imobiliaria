# Sistema de Gestão Imobiliária (SaaS)

Laravel 13 multi-imobiliária com o painel no template Omah. Entregue: **Fase 0** (autenticação, imobiliárias, equipe com papéis, base de segurança), **Sprint 1.1** (imóveis com estados, fotos e histórico de preço; pessoas com consentimento LGPD) **Sprint 1.2** (CRM: funis, kanban, lead com linha do tempo, visitas, propostas, tarefas e agenda) **Sprint 1.3** (roleta de leads com regras e SLA, painel do gestor e relatórios) e **Sprint 1.4** (WhatsApp pela Cloud API da Meta, caixa de entrada, templates e janela de 24 h; atendimento com IA que qualifica, mostra imóveis e passa para o corretor com resumo).

Escopos em [`docs/`](docs/):
- [ESCOPO-SISTEMA-IMOBILIARIO.md](docs/ESCOPO-SISTEMA-IMOBILIARIO.md): mercado, diferenciais, módulos e fases.
- [ESCOPO-FASE-1-MVP-LARAVEL.md](docs/ESCOPO-FASE-1-MVP-LARAVEL.md): modelo de dados, telas e fluxos.
- [ESCOPO-SEGURANCA.md](docs/ESCOPO-SEGURANCA.md): ameaças, controles e LGPD. Prevalece sobre os outros.

## Rodar localmente

Requisitos: PHP 8.4 com `pdo_sqlite`, Composer.

```powershell
composer install
copy .env.example .env
php artisan key:generate
php artisan migrate --seed
php artisan serve --port=8010
```

Abra `http://127.0.0.1:8010`. As contas de demonstração e a senha estão no cabeçalho de `database/seeders/DatabaseSeeder.php`. O seeder se recusa a rodar em produção.

A redistribuição de leads com prazo vencido roda pelo agendador, a cada minuto. Em desenvolvimento, deixe rodando em outro terminal (ou rode `php artisan leads:check-sla` quando quiser):

```powershell
php artisan schedule:work
```

WhatsApp e IA no desenvolvimento:
- Sem `WHATSAPP_DRIVER=cloud`, as mensagens ficam registradas como enviadas, sem chamar a Meta.
- Para simular uma mensagem recebida (mesmo caminho do webhook):

```powershell
php artisan whatsapp:simulate demo 11966665555 "Oi, tem casa para alugar?" --name="Paula"
```

- A IA usa a OpenAI e só responde com `OPENAI_API_KEY` no `.env`. Sem chave, toda conversa vai direto para o corretor. Modelo e esforço: `AI_MODEL` (padrão `gpt-5-mini`) e `AI_EFFORT` (deixe vazio em modelo sem raciocínio). Bateria de conversas com a IA real: `php artisan ai:avaliar`.
- Em produção: `WHATSAPP_APP_SECRET` (segredo do app da Meta) é obrigatório; sem ele o webhook recusa tudo. A URL do webhook de cada imobiliária aparece em IA e WhatsApp.

Testes:

```powershell
php artisan test
```

## Segurança das rotas

Cada ação sensível passa por três camadas: middleware da rota, policy e action com transação.

| Proteção | Onde |
|---|---|
| Toda rota fora da lista pública exige login e imobiliária resolvida | `routes/web.php`, verificado por `RouteSecurityTest` |
| Vínculo e papel relidos do banco a cada requisição: desativação e rebaixamento valem na hora | `ResolveTenant` |
| Membros e convites buscados por UUID dentro da imobiliária: UUID alheio responde 404 | `BelongsToTenant` e prioridade do middleware em `bootstrap/app.php` |
| Só o dono troca papéis; ninguém altera o próprio papel; a imobiliária nunca fica sem dono | `TenantUserPolicy`, `ChangeMemberRole` com lock |
| Gestor só convida e desativa corretor e financeiro | `TenantUserPolicy` |
| Troca de papel e desativação pedem a senha de novo (vale 15 minutos) | middleware `password.confirm` |
| Papel, `is_super_admin`, status e `tenant_id` nunca são preenchíveis por formulário | `$fillable` dos models, `Model::shouldBeStrict` |
| Nenhuma rota recebe ID de usuário; perfil e senha agem só sobre quem está logado | `RouteSecurityTest` |
| Troca de senha exige a senha atual, encerra as outras sessões e invalida o "lembrar de mim" | `UpdateUserPassword` |
| Redefinição por e-mail com resposta idêntica para conta inexistente, token de uso único de 15 minutos | `PasswordResetController` |
| Login com tempo de resposta constante, mensagem genérica e bloqueio após 5 erros | `LoginController` |
| Limites de frequência em login, cadastro, redefinição, convites e ações sensíveis | `AppServiceProvider` |
| CSRF em toda ação que muda estado; subdomínios irmãos continuam exigindo token | grupo `web`, `CsrfProtectionTest` |
| CSP sem scripts inline, `X-Frame-Options: DENY`, HSTS em HTTPS, páginas logadas sem cache | `SecurityHeaders` |
| Trilha de auditoria append-only | `SecurityEvent` |
| Corretor edita, muda situação e envia fotos só dos imóveis que captou; arquivar e excluir só dono e gestor | `PropertyPolicy`, `role:owner,manager` na rota de exclusão |
| Captador, comissão e destaque ignorados quando enviados por quem não é dono ou gestor | `PropertyController::validated`, `SaveProperty` |
| Código do imóvel sequencial por imobiliária, gerado com lock | `SaveProperty` |
| Máquina de estados do imóvel com lock; publicar exige preço, bairro e cidade | `ChangePropertyStatus` |
| Toda mudança de preço vai para um histórico que não pode ser alterado nem apagado | `PropertyPriceHistory` |
| Fotos em disco privado, com nome aleatório na pasta do tenant, servidas só pela rota autenticada | `PropertyPhotoController` |
| Foto conferida pelo conteúdo, limite de megapixels e reencodada: sem EXIF, sem GPS, sem payload anexado | `ProcessPropertyPhoto` (fila, com contexto do tenant) |
| Foto e consentimento precisam pertencer ao imóvel ou à pessoa da URL | `scopeBindings`, verificado por `RouteSecurityTest` |
| Corretor só vê pessoas que cadastrou e proprietários dos imóveis que captou; fora disso, 404 | `Person::visibleTo`, `PersonPolicy` |
| Proprietário e local das chaves ocultos de quem não é captador nem gestão | `PropertyPolicy::viewOwner` |
| CPF/CNPJ criptografado no banco, exibido mascarado e só de escrita na tela | cast `encrypted`, `Person::setDocument` |
| Consentimento LGPD com prova (quem, canal, IP, texto); revogado, nunca apagado | `PersonConsent` |
| Carteira fechada: corretor só vê leads atribuídos a ele, no quadro, na lista, na busca e na URL (404) | `Lead::visibleTo`, `LeadPolicy` |
| Financeiro não acessa o CRM nem a agenda | `LeadPolicy::viewAny` |
| Corretor sempre fica com o lead que cria; transferir e excluir só pela gestão, para membros ativos da própria equipe | `LeadController`, `role:owner,manager` na rota |
| Corretor não abre lead para contato que já está em atendimento com outro corretor | `LeadWorkflow::create` |
| Funil, etapa, origem, motivo de perda, imóvel e pessoa resolvidos dentro do tenant; a etapa precisa ser do funil do lead | `LeadController`, `LeadWorkflow::moveToStage` |
| Primeira resposta só conta contato (ligação, WhatsApp, e-mail) feito pelo responsável | `LeadWorkflow::interact` |
| Linha do tempo do lead só de inserção | `LeadEvent` |
| Visita sem sobreposição para o mesmo corretor; transições de visita e proposta com lock | `LeadWorkflow` |
| Visita e proposta precisam pertencer ao lead da URL | `scopeBindings` |
| Tarefa visível e editável só pelo responsável e pela gestão (404 para os demais) | `TaskPolicy` |
| Arrastar no kanban usa POST com token CSRF a partir de JS externo (CSP sem script inline) | `public/js/app-ui.js` |
| Roleta só entrega a membros ativos, com usuário ativo e "recebe leads" ligado; regra sem lista vai só para corretores | `LeadDistributor` |
| Roleta serializada por imobiliária (lock na linha do tenant); rodízio pelo id da atribuição, sem empate no mesmo segundo | `LeadWorkflow::distributeLocked` |
| SLA roda por imobiliária no contexto dela, revalida dentro do lock e nunca redistribui para fora do tenant | `CheckLeadSla`, `LeadWorkflow::handleSlaBreach` |
| Regras, painel do gestor, relatórios, exportação e configuração da roleta só para dono e gestor, já na rota | `role:owner,manager`, verificado por `RouteSecurityTest` |
| Membros-alvo de regra informados por UUID e convertidos dentro da imobiliária; regra de outro tenant responde 404 | `DistributionRuleController` |
| Simulador da roleta só lê, não grava nada | `DistributionRuleController::simulate` |
| CSV com fórmulas neutralizadas (`=`, `+`, `-`, `@`) e período máximo de um ano | `ManagementController::csvSafe` |
| Webhook do WhatsApp fora do grupo web (sem sessão, cookie ou CSRF), só com assinatura `X-Hub-Signature-256` válida; sem segredo configurado, recusa tudo | `VerifyMetaSignature`, `routes/webhooks.php`, `RouteSecurityTest` |
| Assinatura válida não basta: o número da mensagem precisa ser da imobiliária da URL (o app da Meta é um só) | `ProcessWhatsAppWebhook` |
| Mesmo `wamid` nunca entra duas vezes; status de entrega nunca volta (lida não vira entregue) | índice único em `messages`, `Messaging::updateStatus` |
| Token da Meta criptografado, só de escrita, nunca no log; conectar e desconectar número só pelo dono, com senha reconfirmada | cast `encrypted`, `role:owner` + `password.confirm` |
| Conversas seguem a carteira dos leads: corretor só vê as suas (404), financeiro não acessa | `Conversation::visibleTo`, `ConversationPolicy` |
| Texto livre só dentro da janela de 24 h; fora dela, só template aprovado | `Messaging::sendText`, `Messaging::sendTemplate` |
| IA: texto do contato só como mensagem de usuário, nunca no prompt do sistema; telefone, e-mail e documento nunca vão ao modelo | `AiAgent` |
| Ferramentas da IA só leem imóveis disponíveis da própria imobiliária, sem proprietário, chaves ou comissão; pedido de visita só para imóvel que ela mostrou | `AiTools` |
| Filtro de saída: código de imóvel inventado, valor (quando proibido) ou tema proibido bloqueiam a resposta e passam para o corretor | `Guards::checkOutput` |
| Pedido de atendente, limite de respostas, cota do mês ou falha da IA passam para o corretor; o contato nunca fica sem resposta | `AiAgent::handoff` |
| Prazo do corretor (SLA) só começa quando a IA passa a conversa | `LeadStatus::AiHandling`, `LeadWorkflow::handoffFromAi` |
| Notas e registros da IA mascaram sequências de números (telefone, CPF) | `AiTools::mask` |

## Pendências conhecidas

Sprint 1.4, ficou para depois:
- **Embedded Signup** da Meta (hoje o dono cola o Phone number ID e o token) e sincronização automática dos templates aprovados (hoje o status é marcado à mão).
- **Mídia recebida** (foto, áudio, documento) aparece só como `[imagem]`, `[áudio]`: o download com checagem de conteúdo e antivírus (S-38) não foi feito. Envio de fotos de imóvel pela IA também não.
- Aviso ao corretor por push ou WhatsApp quando a IA passa a conversa (hoje aparece na caixa de entrada e no painel).
- **Modo de teste** da IA no painel, número por corretor e retenção de 90 dias dos registros da IA (job de limpeza).
- Atualização em tempo real da caixa de entrada (Reverb).
- A IA ainda não foi testada contra o modelo real (os testes usam respostas roteirizadas). Antes de ligar para clientes, rodar uma bateria de conversas reais com a chave.

Sprint 1.3, ficou para depois:
- **Reverb** (WebSocket): o painel do gestor atualiza por consulta a cada 30 s, sem servidor de WebSocket.
- Aviso ao corretor quando recebe um lead: feito no sino do painel, por e-mail e por WhatsApp (este exige o template `novo_lead_corretor` aprovado na Meta). Falta o push no navegador/celular, alertas configuráveis ao gestor e a estratégia "por desempenho".

Sprint 1.2, ficou para depois:
- **Google Calendar** (precisa de credenciais OAuth do Google) (a confirmação de visita por WhatsApp já é automática, com o template `confirmar_visita` aprovado).
- Negócios e comissões feitos. Regra padrão de divisão feita (vendedor e captador em %, resto com a imobiliária; vale para negócios novos). Falta: negócio sem proposta e repasse financeiro (Fase 2).

Sprint 1.1, ficou para depois:
- Busca com **Meilisearch** (hoje a busca é SQL com bindings) e **mapa** com PostGIS (hoje latitude e longitude decimais).
- Documentos do imóvel feitos (cifrados em disco; trocar `APP_KEY` sem recifrar os torna ilegíveis). Fusão de pessoas duplicadas feita (reversível por 7 dias). Descrição sugerida por IA feita (só características, bairro e cidade vão ao modelo; nada é salvo sem revisão). Falta antivírus (ClamAV) nos documentos.
- A fila roda em modo `sync` no desenvolvimento (`.env`); em produção use Redis com Horizon.

Fase 0:

- Verificação em duas etapas (S-13) feita: obrigatória para dono e gestor, opcional para corretor. Falta a política por imobiliária (`mfa_required_roles` por tenant) e passkeys (Fase 2).
- Desenvolvimento usa **SQLite**; produção deve usar PostgreSQL 16 conforme o escopo.
- Painel do **super admin** (Filament) não instalado.
- Checagem de senhas vazadas só roda em produção, porque consulta um serviço externo.
- Fontes do template removidas por privacidade; falta hospedá-las localmente.
