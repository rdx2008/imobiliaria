# Escopo — Sistema de Gestão Imobiliária (SaaS)

> Versão 0.1 · 29/11/2026
> Projeto novo e independente. Nenhuma dependência de outros sistemas.
> Status: **escopo inicial para validação.** Stack fechada em Laravel. Nome do produto e preços são propostas, não decisões.
> Documentos complementares: `ESCOPO-FASE-1-MVP-LARAVEL.md` (técnico da Fase 0 e 1) e `ESCOPO-SEGURANCA.md` (modelo de ameaças, controles, LGPD e resposta a incidentes; prevalece em caso de divergência).

---

## 0. Resumo

Um SaaS para imobiliárias e corretores que reúne, num único produto, o que o mercado hoje vende em pedaços: CRM de vendas, site, gestão de locação, financeiro, integração com portais, atendimento por WhatsApp com IA e portais do proprietário e do inquilino.

A referência de mercado é a Kenlo (ex-inGaia), líder em escala no Brasil. Os concorrentes diretos são Loft/CRM (ex-Vista), Jetimob, Superlógica Imobi, Imobzi, Imoview e Tecimob. Todos cobrem bem o básico. Nenhum resolve bem cinco coisas que o cliente reclama repetidamente: **preço opaco, lock-in, suporte, instabilidade e lead sem resposta fora do horário.** É nesses buracos que este produto se diferencia.

---

## 1. Objetivo e princípios

**Objetivo:** construir uma plataforma imobiliária completa para imobiliárias pequenas e médias (1 a 50 usuários, até 1.000 contratos de locação), com paridade funcional ao que Kenlo e Loft/CRM oferecem e diferenciais claros nos pontos em que o mercado é deficiente.

**Princípios:**
1. **Tudo incluso.** Um plano traz CRM, site, locação, portais e IA. Sem add-on surpresa.
2. **Preço público e sem fidelidade.** Quem quiser sair, exporta tudo e sai.
3. **Nenhum lead sem resposta.** Lead que chega às 23h é atendido às 23h.
4. **Dados abertos.** API, webhooks e exportação completa desde o primeiro dia.
5. **Transparência operacional.** Status público do sistema, SLA de suporte escrito no contrato.
6. **Dinheiro é dado imutável.** Toda movimentação financeira vira lançamento em ledger. Saldo é derivado, nunca editado direto.
7. **Isolamento por padrão.** Uma consulta sem escopo de tenant é bug, garantido por testes.

---

## 2. Mercado: as melhores ferramentas hoje

### 2.1 Comparativo geral

| Sistema | Posicionamento | Preço público | Forças | Fraquezas apontadas |
|---|---|---|---|---|
| **Kenlo** (ex-inGaia) | Suíte completa, líder em escala (8.500+ imobiliárias declaradas) | R$ 247/mês (2 usuários) a R$ 1.197/mês (15), anual; implantação sob consulta | 100+ portais, Kenlo Sites incluso, Locação com DIMOB/NFS-e, IA LYA, serviços financeiros embutidos | IA cobrada em créditos (Koins), add-ons à parte, suporte nota 6,6/10 no Reclame Aqui, queda de dias em jun/2025, interface com excesso de informação |
| **Loft/CRM** (ex-Vista) | CRM + administração de aluguel, braço de tecnologia da Loft | R$ 129,90/usuário (1); R$ 65/usuário (2 a 30) | Preço por usuário previsível, ecossistema de financiamento, fiança e seguros | Páginas de preço inconsistentes entre si, CRM é porta de entrada para vender serviços financeiros da Loft |
| **Jetimob** | CRM + site + financeiro + aluguel | Sob consulta (fontes citam R$ 199 a 229/mês) | 100+ portais, integração RD Station, forte em locação | Onboarding fraco (imóveis sem foto por dias, abr/2026), suporte só por chat, cobrança após cancelamento, dados perdidos em migração |
| **Superlógica Imobi** | ERP de locação com CRM via Arbo | Sob consulta (referência R$ 229/mês) | Financeiro, repasses, DIMOB, conciliação bancária, IA no WhatsApp | CRM não é nativo, foco quase só em administradoras |
| **Imobzi** | CRM + ERP, locação digital | Divergente: R$ 129 a R$ 379/mês | Boleto ao inquilino, repasse automático, NF da taxa de administração, assinatura eletrônica | Preço confuso entre fontes, site próprio não é destaque |
| **Imoview** (Universal) | ERP de processos internos | A partir de R$ 430/mês | Robusto para 100 a 500 contratos | Sem site, fidelidade de 12 meses com multa |
| **Tecimob** | Site + CRM + app para corretor autônomo | R$ 129,90/mês, teste grátis | Simples, plano único | Poucas integrações externas, sem locação |
| **ImobiBrasil / Website Imobiliário** | Site + CRM + IA, foco em SEO | A partir de R$ 74,99/mês, sem fidelidade | Barato, sem fidelidade | Pouca profundidade em locação e financeiro |

### 2.2 Matriz de funcionalidades

Legenda: ● tem · ◐ parcial ou pago à parte · ○ não tem ou não divulga

| Funcionalidade | Kenlo | Loft/CRM | Jetimob | Superlógica | Imobzi | Imoview | Tecimob | **Este produto** |
|---|---|---|---|---|---|---|---|---|
| CRM de vendas com funil | ● | ● | ● | ◐ (Arbo) | ● | ● | ● | ● |
| Site imobiliário incluso | ● | ◐ | ● | ○ | ◐ | ○ | ● | ● |
| Gestão de locação (contratos, repasses) | ● | ● | ● | ● | ● | ● | ○ | ● |
| DIMOB, IRRF, NFS-e | ● | ◐ | ◐ | ● | ● | ● | ○ | ● |
| Integração com portais (ZAP, Viva Real, OLX) | ● 100+ | ● | ● 100+ | ◐ | ● | ◐ | ● | ● com monitoramento |
| App do corretor | ● | ● | ● | ◐ | ● | ◐ | ● | ● offline-first |
| WhatsApp integrado ao CRM | ◐ (LYA, créditos) | ◐ | ◐ | ● | ◐ | ○ | ○ | ● incluso |
| IA para atendimento de leads | ◐ (créditos) | ○ | ○ | ● | ○ | ○ | ○ | ● 24/7 incluso |
| Boleto e Pix embutidos | ◐ add-on | ● | ◐ | ● | ● | ◐ | ◐ | ● |
| Assinatura digital | ◐ add-on | ◐ | ◐ | ◐ | ● | ◐ | ○ | ● inclusa |
| Garantia locatícia / seguros | ● | ● | ○ | ◐ | ◐ | ○ | ○ | ◐ marketplace |
| Portal do proprietário | ◐ feedback | ◐ | ◐ | ◐ | ◐ | ◐ | ○ | ● completo |
| Portal do inquilino com vistoria digital | ◐ | ◐ | ○ | ◐ | ◐ | ○ | ○ | ● |
| BI / painel do gestor em tempo real | ◐ add-on | ◐ | ◐ | ◐ | ◐ | ◐ | ○ | ● |
| Preço público no site | ● | ● | ○ | ○ | ◐ | ○ | ● | ● |
| Sem fidelidade | ◐ | ◐ | ◐ | ◐ | ◐ | ○ 12 meses | ● | ● |
| API aberta e webhooks | ◐ | ◐ | ◐ | ◐ | ◐ | ○ | ○ | ● |
| Exportação total dos dados | ○ | ○ | ○ | ○ | ○ | ○ | ○ | ● 1 clique |
| Importador de concorrentes | ○ | ○ | ◐ manual | ○ | ○ | ○ | ○ | ● |
| Página pública de status / SLA | ○ | ○ | ○ | ○ | ○ | ○ | ○ | ● |
| Rede de parceria entre imobiliárias | ○ | ○ | ○ | ○ | ○ | ○ | ○ | ● |

---

## 3. Deficiências do mercado (fundamentadas)

Cada item abaixo vem de reclamações públicas, páginas dos fornecedores ou comparativos de 2026. As fontes estão na seção 12.

| # | Deficiência | Evidência |
|---|---|---|
| M1 | **Preço opaco.** Metade dos líderes só vende "sob consulta". Quem publica tem páginas inconsistentes. | Jetimob, Superlógica e Imoview sem preço público. Loft com dois valores de entrada em páginas diferentes. Imobzi variando de R$ 129 a R$ 379 conforme a fonte. |
| M2 | **Custo escondido em add-ons e créditos.** O plano base não entrega o que a propaganda mostra. | Kenlo cobra IA em Koins e vende Leads, BI, boleto, seguros e assinatura como add-ons. Blog de locação critica "custos escondidos de módulos adicionais". |
| M3 | **Fidelidade e multa.** | Imoview exige 12 meses com multa. Jetimob tem reclamação de cobrança após cancelamento. |
| M4 | **Suporte ruim.** | Kenlo com 94 reclamações e nota 6,6/10 no Reclame Aqui; cliente diz "sistema maravilhoso, área técnica horrível". Jetimob com "único canal é o chatbox que não funciona". |
| M5 | **Instabilidade sem transparência.** | Kenlo Imob fora do ar por dias em junho de 2025, reconhecido pela empresa. Nenhum concorrente tem página pública de status. |
| M6 | **Onboarding e migração destrutivos.** | Jetimob: imóveis sem foto por dias após implantação (abr/2026); condomínios excluídos durante migração vinda da Kenlo. Troca de sistema é traumática, então o cliente fica preso. |
| M7 | **Lead fora do horário sem resposta.** | Comparativos de 2026 apontam que "a maioria não resolve o que acontece antes: o lead chegando fora do horário comercial sem resposta". |
| M8 | **Corretor recebe lead sem contexto.** | O corretor "recebe o contato sem saber o que o cliente já perguntou". |
| M9 | **Gestor sem visibilidade em tempo real.** | "Relatórios semanais chegam tarde demais para decisões operacionais." BI é add-on pago na Kenlo. |
| M10 | **Integração com portais frágil.** | "Se a integração exige configuração manual ou ferramenta de terceiro, é um ponto de falha." Anúncio rejeitado ou sem foto passa dias sem ninguém perceber. |
| M11 | **Locação com prejuízo silencioso.** | "Contratos desatualizados e reajustes esquecidos" como grandes causas de prejuízo. |
| M12 | **Excesso de informação e usabilidade ruim.** | Avaliação da Kenlo: "não funciona bem como CRM por ter muita informação desnecessária e pouca usabilidade". |
| M13 | **Lock-in de dados.** | Nenhum líder oferece exportação completa e estruturada. Sair é caro porque os dados ficam presos. |
| M14 | **Imobiliárias não cooperam entre si.** | Parcerias de carteira e split de comissão acontecem no WhatsApp, sem sistema. Nenhum concorrente tem rede de parceria nativa. |

---

## 4. Diferenciais do produto

Os diferenciais respondem às deficiências da seção 3. Cada um tem o código da deficiência que ataca.

### 4.1 Comercial e confiança

**D1. Preço público, tudo incluso, sem fidelidade** `[M1, M2, M3]`
Três planos publicados no site, por faixa de usuários e contratos. CRM, site, locação, portais, WhatsApp, IA, assinatura digital, boleto e Pix e BI estão em todos. O cliente cancela quando quiser, sem multa, e os dados ficam acessíveis por 90 dias.

**D2. IA incluída com cota mensal, não com créditos** `[M2]`
Cada plano tem uma cota generosa de conversas de IA. Acima da cota, o preço excedente é público e previsível. Nada de moeda própria.

**D3. Página pública de status e SLA no contrato** `[M4, M5]`
Status em tempo real de cada módulo e das integrações com portais, histórico de incidentes e post-mortem público. SLA de 99,9% de uptime com crédito automático em fatura quando não cumprido. Suporte humano por WhatsApp e telefone com tempo de primeira resposta garantido por plano.

**D4. Exportação total em um clique** `[M13]`
A qualquer momento, o cliente baixa um pacote com imóveis, fotos, clientes, histórico de conversas, contratos, lançamentos financeiros e documentos, em CSV, JSON e PDF. Isso é argumento de venda: quem não prende o cliente é quem confia no produto.

### 4.2 Implantação e migração

**D5. Importador universal com modo paralelo** `[M6]`
Importadores prontos para Kenlo, Loft/CRM, Jetimob, Imobzi, Superlógica e planilhas. A importação roda em ambiente de validação: o cliente vê um relatório do que entrou, do que faltou e do que está duplicado antes de qualquer dado ir para produção. Nada é apagado automaticamente. Durante 30 dias, os dois sistemas convivem com sincronização de leads, para o cliente desligar o antigo quando quiser.

**D6. Onboarding guiado em 48 horas** `[M6]`
Checklist de implantação com acompanhamento humano: domínio, portais, equipe, modelos de contrato e importação. O cliente só paga a primeira mensalidade quando o checklist está completo.

### 4.3 Atendimento e vendas

**D7. Atendimento de IA 24/7 que entrega contexto** `[M7, M8]`
Lead que chega por portal, site ou WhatsApp fora do horário recebe resposta em segundos: a IA qualifica (perfil, faixa de preço, região, urgência, financiamento), sugere imóveis da carteira, agenda visita direto na agenda do corretor e envia um **resumo da conversa com os critérios do cliente** antes do corretor abrir o chat. O corretor nunca começa do zero.

**D8. Roleta de leads com SLA e redistribuição automática** `[M7, M9]`
Distribuição por regra (região, tipo, rodízio, performance). Se o corretor não responder no tempo definido pela imobiliária, o lead vai para o próximo e o gestor é avisado. Tempo de resposta por corretor vira indicador visível para a equipe inteira.

**D9. Painel do gestor em tempo real, incluso** `[M9]`
Leads de hoje, funil ao vivo, tempo médio de resposta por corretor, imóveis sem visita há mais de 30 dias, contratos vencendo, inadimplência. Alertas por WhatsApp para o gestor quando um indicador sai da faixa.

**D10. Interface por papel, não por catálogo de recursos** `[M12]`
Corretor vê funil, agenda e carteira. Gestor vê indicadores e equipe. Financeiro vê contratos e repasses. Cada perfil tem uma tela inicial própria e menus curtos. Recursos avançados ficam a um clique, não na cara.

### 4.4 Portais e marketing

**D11. Integração com portais com monitoramento ativo** `[M10]`
Além de publicar em ZAP, Viva Real, OLX, ImovelWeb e demais, o sistema confere diariamente o estado de cada anúncio: rejeitado, sem foto, duplicado, fora do ar, posição baixa. Problemas aparecem num painel e por alerta. Relatório de leads por portal com custo por lead quando a imobiliária informa o investimento.

**D12. Estúdio de marketing com IA** `[sem equivalente completo]`
A partir das fotos do imóvel: descrição em três tons, legendas e carrossel para Instagram e Facebook, vídeo curto com trilha, melhoria e ambientação de fotos, tour virtual simples. Publicação direta nas redes da imobiliária com agendamento. Tudo dentro da cota de IA do plano.

**D13. Precificação assistida** `[sem equivalente]`
Sugestão de preço de venda e aluguel com base na carteira própria, nos anúncios ativos dos portais na região e no histórico de negociações. Mostra os comparáveis usados. Ajuda a captar com preço realista e a justificar redução ao proprietário.

### 4.5 Locação

**D14. Contratos que avisam antes do prejuízo** `[M11]`
Reajuste anual calculado automaticamente por IGP-M ou IPCA com aviso 45 dias antes. Alertas de vencimento de contrato, de garantia, de seguro incêndio e de documentos. Renovação com aditivo gerado e enviado para assinatura digital em um fluxo.

**D15. Portal do proprietário completo** `[M8, parcial no mercado]`
O proprietário acompanha, sem ligar para a imobiliária: visitas realizadas e feedback de cada uma, desempenho do anúncio por portal, propostas recebidas, repasses e extratos, informe de rendimentos, documentos. Resumo semanal automático por WhatsApp. Reduz a carga do atendimento e aumenta a retenção da carteira.

**D16. Portal do inquilino com vistoria digital** `[parcial no mercado]`
Boleto e Pix, segunda via, comprovantes, chamados de manutenção com fotos e acompanhamento, e **vistoria de entrada e saída pelo celular**, com fotos por ambiente, comparação lado a lado e laudo em PDF assinado digitalmente. Reduz disputa na devolução.

**D17. Marketplace de garantias e seguros** `[M2]`
Em vez de garantia própria, o sistema conecta com várias seguradoras e fintechs de fiança via API e mostra as opções ao inquilino. A imobiliária recebe a comissão combinada com cada parceiro. Neutralidade é o argumento: a Kenlo e a Loft empurram os próprios produtos.

### 4.6 Rede e dados

**D18. Rede de parceria entre imobiliárias** `[M14]`
Uma imobiliária pode expor parte da carteira para parceiras, com regra de split de comissão. A parceira vê o imóvel no seu próprio CRM e site, agenda visita e registra proposta. O sistema controla quem trouxe o cliente e divide a comissão no fechamento. Efeito de rede: quanto mais imobiliárias no sistema, mais vale estar nele.

**D19. API pública e webhooks** `[M13]`
Documentação pública, chaves por tenant, eventos de lead, imóvel, proposta, contrato e pagamento. Integra com RD Station, Meta Ads, Google Ads, Zapier, Make e n8n sem depender do fornecedor.

**D20. App do corretor offline-first**
Visitas acontecem em lugares sem sinal. O app guarda carteira, agenda, fichas e fotos localmente e sincroniza quando volta a conexão. Registro de visita com foto e assinatura do cliente no celular.

---

## 5. Atores e papéis

| Ator | Onde atua | Pode |
|---|---|---|
| **Super admin (operadora do SaaS)** | Painel administrativo | Tenants, planos, cotas, status, integrações globais, logs, suporte |
| **Dono da imobiliária** | Painel da imobiliária | Tudo no tenant: equipe, financeiro, configurações, assinatura |
| **Gestor** | Painel da imobiliária | Equipe, indicadores, regras de distribuição, carteira completa |
| **Corretor** | Painel e app | Seus leads, visitas, propostas, imóveis que capta |
| **Financeiro / locação** | Painel da imobiliária | Contratos, repasses, cobranças, DIMOB, sem acesso ao funil comercial |
| **Proprietário** | Portal do proprietário | Acompanha seus imóveis, repasses e documentos |
| **Inquilino** | Portal do inquilino | Boletos, chamados, vistoria, contrato |
| **Comprador / interessado** | Site, WhatsApp, portais | Busca, conversa com a IA, agenda visita, envia proposta |
| **Imobiliária parceira** | Seu próprio tenant | Vê imóveis compartilhados na rede e registra atendimentos |

---

## 6. Módulos funcionais

### 6.1 Core
- **Imóveis**: cadastro completo (venda, aluguel, lançamento), fotos com ordenação e marca d'água, vídeos, plantas, documentos, chaves, histórico de preço, captador, exclusividade, status.
- **Pessoas**: proprietários, interessados, inquilinos, fiadores, com LGPD (consentimento, origem, exclusão).
- **Agenda**: visitas, vistorias, compromissos, integração com Google Calendar.
- **Equipe e permissões**: papéis da seção 5, equipes por filial, metas.

### 6.2 CRM de vendas e locação
- Funil configurável, leads de todas as origens, distribuição (D8), tarefas, propostas e contrapropostas, histórico unificado (WhatsApp, e-mail, ligação, visita), motivo de perda.
- Match automático imóvel x interessado com envio sugerido.
- Comissões por negócio com split entre captador, vendedor e parceiro (D18).

### 6.3 Atendimento omnichannel e IA
- WhatsApp oficial (API Cloud) com número da imobiliária e opção de número por corretor.
- Caixa de entrada compartilhada, transferência, etiquetas, respostas rápidas.
- IA de atendimento (D7), com limites definidos pela imobiliária: horário, tom, o que pode prometer, quando passar para humano.
- Chat no site e formulário dos portais caindo na mesma caixa.

### 6.4 Site e divulgação
- Site da imobiliária com temas, domínio próprio e SSL automático, busca com filtros e mapa, páginas de imóvel otimizadas para SEO, página de corretor, blog, LGPD.
- Integração com portais (D11) via XML padrão de cada portal e APIs quando disponíveis.
- Estúdio de marketing (D12).

### 6.5 Locação e financeiro
- Contratos com modelos, cláusulas, garantias, reajuste (D14), aditivos, rescisão com cálculo de multa.
- Cobrança: boleto e Pix via gateway, segunda via, juros e multa, baixa automática, conciliação.
- Repasse ao proprietário com retenção de taxa, descontos e extrato; lote de repasses por transferência.
- Fiscal: DIMOB, IRRF do proprietário, informe de rendimentos, NFS-e da taxa de administração.
- Manutenção: chamados, orçamentos, fornecedores, rateio.
- Vistoria digital (D16).

### 6.6 Portais externos
- Portal do proprietário (D15).
- Portal do inquilino (D16).

### 6.7 Gestão e inteligência
- Painel em tempo real (D9), relatórios por período, metas, ranking, custo por lead por canal.
- Precificação assistida (D13).

### 6.8 Rede de parceria (D18)
- Compartilhamento de imóveis com regras, descoberta de parceiras por região, split e trilha de auditoria.

### 6.9 Plataforma SaaS
- Cadastro e teste grátis de 14 dias sem cartão, planos, cobrança recorrente, cotas de IA, cupons.
- Importador universal (D5), onboarding (D6), exportação total (D4).
- Status público (D3), API e webhooks (D19), auditoria e logs por tenant.

---

## 7. Arquitetura

**Decisão fechada: Laravel.** O detalhamento técnico da Fase 1 está em `ESCOPO-FASE-1-MVP-LARAVEL.md`.

| Camada | Escolha | Motivo |
|---|---|---|
| Backend | Laravel 13 (PHP 8.4) | Ecossistema completo para SaaS multi-tenant: filas, scheduler, broadcasting, políticas, testes |
| Banco | PostgreSQL 16 + PostGIS | JSONB para fichas de imóvel, busca por mapa, constraints fortes |
| Filas e cache | Redis + Laravel Horizon | Sincronização de portais, IA, envio de WhatsApp em fila, com painel de filas |
| Painel da imobiliária | Blade + template Omah (Bootstrap 5) | Template de dashboard imobiliário já pronto; renderização no servidor simplifica CSRF, autorização e CSP |
| Painel super admin | Filament 4 | CRUD rápido de tenants, planos, cotas e status |
| App do corretor nativo | Fase 3, offline-first (D20) | A PWA cobre a Fase 1 e 2 |
| Site da imobiliária | Blade + Livewire, cache por tenant | SEO e renderização no servidor |
| Tempo real | Laravel Reverb | Painel do gestor ao vivo, caixa de entrada do WhatsApp |
| Arquivos | S3 compatível com CDN, imagens processadas em fila | Fotos são o maior volume |
| Busca | Laravel Scout + Meilisearch; PostGIS para mapa | Busca do site e do CRM |
| IA | Modelo de linguagem via API com RAG sobre a carteira do tenant; visão para fotos | Atendimento (D7), marketing (D12), vistoria (D16) |
| WhatsApp | API oficial da Meta (Cloud API) | Estabilidade e conformidade; evitar soluções não oficiais em produção |
| Pagamentos | Gateway com boleto, Pix e split (Asaas, Pagar.me ou similar) | Cobrança do inquilino e repasse ao proprietário |
| Assinatura digital | Provedor com assinatura eletrônica e ICP-Brasil | Contratos e laudos |
| Observabilidade | Sentry, métricas, logs estruturados, página de status pública | D3 |
| Deploy | Containers em nuvem com ambientes separados e backup diário testado | Evitar o incidente de dias fora do ar |

**Multi-tenancy:** banco único com `tenant_id` em toda tabela de dados da imobiliária, escopo global automático e teste que falha se algum modelo escapar. Dados sensíveis (documentos, contratos) em armazenamento privado com URL assinada.

---

## 8. Modelo de dados (visão macro)

Entidades principais e relações. O detalhamento coluna a coluna está em `ESCOPO-FASE-1-MVP-LARAVEL.md`, seção 4.

- `tenants` → `users`, `teams`, `branches`, `subscriptions`, `ai_quota_ledger`
- `properties` → `property_photos`, `property_documents`, `property_price_history`, `property_portal_listings`
- `people` (proprietário, interessado, inquilino, fiador) → `consents`, `documents`
- `leads` → `lead_events`, `conversations` → `messages` (WhatsApp, e-mail, chat, IA)
- `visits`, `proposals`, `deals` → `commission_splits`
- `rental_contracts` → `contract_parties`, `contract_adjustments`, `contract_addenda`, `inspections` → `inspection_items`
- `invoices` (cobranças) → `payments`, `payouts` (repasses), `ledger_entries` (imutável)
- `maintenance_tickets` → `quotes`, `vendors`
- `partnerships` → `shared_properties`, `partner_deals`
- `portal_integrations` → `portal_sync_runs`, `portal_listing_issues`
- `api_keys`, `webhooks`, `webhook_deliveries`, `audit_logs`, `exports`

---

## 9. Integrações externas

| Integração | Uso | Fase |
|---|---|---|
| Portais: ZAP, Viva Real, OLX, ImovelWeb, Chaves na Mão, 123i e demais via XML | Publicação e recebimento de leads | 1 |
| WhatsApp Cloud API (Meta) | Atendimento e notificações | 1 |
| Gateway de pagamento com split | Boleto, Pix, repasses | 2 |
| Assinatura digital | Contratos, aditivos, laudos | 2 |
| Modelos de IA (texto e visão) | D7, D12, D13, D16 | 1 (texto), 3 (visão) |
| Google Calendar | Agenda do corretor | 1 |
| Meta e Google Ads | Leads de campanha e custo por lead | 2 |
| RD Station, Zapier, Make, n8n | Via API e webhooks | 2 |
| Índices IGP-M e IPCA | Reajuste automático | 2 |
| Receita Federal (layout DIMOB) e prefeituras (NFS-e) | Fiscal | 3 |
| Seguradoras e fintechs de fiança | Marketplace de garantias | 3 |
| Mapas (Google Maps ou Mapbox) | Busca por região e ficha do imóvel | 1 |

---

## 10. Fases de entrega

### Fase 0 · Fundação (4 semanas) — sprints 0.1 e 0.2 em `ESCOPO-FASE-1-MVP-LARAVEL.md`
Decisão de stack, multi-tenancy, autenticação, papéis, cadastro de imobiliária com teste grátis, pipeline de deploy, página de status, base de testes.

### Fase 1 · MVP comercial (12 semanas) — sprints 1.1 a 1.6 em `ESCOPO-FASE-1-MVP-LARAVEL.md`
Imóveis, pessoas, CRM com funil e roleta com SLA (D8), WhatsApp com IA 24/7 (D7), site da imobiliária, integração com os cinco maiores portais com monitoramento (D11), painel do gestor (D9), app do corretor em versão web PWA, exportação total (D4), importador de planilha e de dois concorrentes (D5).
**Meta:** uma imobiliária de vendas opera 100% no sistema.

### Fase 2 · Locação e financeiro (10 a 12 semanas)
Contratos com reajuste e alertas (D14), cobrança com boleto e Pix, repasses, conciliação, portal do proprietário (D15), portal do inquilino sem vistoria, assinatura digital, API pública e webhooks (D19), importadores restantes.
**Meta:** uma administradora com 200 contratos opera no sistema.

### Fase 3 · Diferenciais avançados (8 a 10 semanas)
Vistoria digital com comparação por IA (D16), estúdio de marketing (D12), precificação assistida (D13), app nativo offline-first (D20), fiscal completo (DIMOB, NFS-e), marketplace de garantias (D17).

### Fase 4 · Rede (6 a 8 semanas)
Rede de parceria entre imobiliárias com split (D18), descoberta de parceiras, auditoria.

---

## 11. Modelo de preços proposto

Público no site, cobrança mensal ou anual com 20% de desconto, sem fidelidade, teste grátis de 14 dias sem cartão. Valores de referência para discussão, posicionados abaixo da Kenlo com mais coisas inclusas.

| Plano | Usuários | Contratos de locação | IA (conversas/mês) | Referência mensal |
|---|---|---|---|---|
| **Início** | até 3 | até 50 | 300 | R$ 197 |
| **Equipe** | até 10 | até 250 | 1.500 | R$ 447 |
| **Escala** | até 25 | até 1.000 | 5.000 | R$ 997 |
| **Rede** | acima de 25 | acima de 1.000 | sob medida | sob consulta, com preço base publicado |

- Usuário adicional e bloco de contratos adicionais com preço público.
- Excedente de IA por conversa com preço público, sem moeda própria.
- Receita adicional: comissão do marketplace de garantias (D17), taxa sobre split da rede de parceria (D18), transações de pagamento.

---

## 12. Riscos e premissas

| Risco | Mitigação |
|---|---|
| Portais mudam layout de XML ou bloqueiam integradores | Camada de adaptadores por portal, monitoramento diário (D11), relação formal com os portais |
| Custo de IA acima do previsto | Cotas por plano, modelo mais barato para qualificação e mais caro só para casos complexos, cache de respostas |
| WhatsApp: bloqueio por uso não oficial | Usar somente API oficial da Meta, templates aprovados, opt-in registrado |
| Regulação fiscal (DIMOB, NFS-e por município) | Começar por capitais, parceria com contabilidade especializada, layout versionado |
| Clientes grandes exigem funções de ERP profundo | Foco declarado em pequenas e médias; Escala e Rede crescem com demanda real |
| Concorrentes copiam os diferenciais de preço | Vantagem duradoura está em D3, D4, D5 e D18, que exigem cultura e rede, não só código |

**Segurança:** o estudo completo está em `ESCOPO-SEGURANCA.md`, com requisitos obrigatórios por fase (seção 6 daquele documento) que entram no critério de pronto de cada fase acima.

**Premissas:** produto novo, sem base legada a importar; mercado inicial é o Brasil; stack fechada em Laravel (seção 7); equipe mínima de 2 desenvolvedores full stack, 1 designer e 1 pessoa de produto e suporte.

---

## 13. Fontes da pesquisa de mercado

- Kenlo: site oficial (produtos, planos) · [B2B Stack](https://www.b2bstack.com.br/product/kenlo-imob) · [Reclame Aqui](https://www.reclameaqui.com.br/empresa/ingaia-i-value/lista-reclamacoes/) · [NeoFeed](https://neofeed.com.br/brand-stories/apresentado-por-kenlo/kenlo-reforca-imobiliarias-locais-e-derruba-teoria-dos-grandes-players-digitais) · [Startups](https://startups.com.br/noticias/kenlo-investe-r-50-mi-para-levar-digitalizacao-as-imobiliarias)
- Loft/CRM: [O Vista é Loft](https://loft.com.br/para-imobiliarias/?p=8188) · [CRM Loft](https://loft.com.br/gestao-imobiliaria/crm) · [comparativo da Loft](https://loft.com.br/para-imobiliarias/melhor-crm-imobiliario/)
- Jetimob: [comparativo de sistemas](https://www.jetimob.com/blog/comparativo-sistemas-imobiliarios/) · [Reclame Aqui](https://www.reclameaqui.com.br/empresa/jetimob/) · [B2B Stack](https://www.b2bstack.com.br/compare/jetimob-vs-kenlo)
- Superlógica: [vs Kenlo](https://www.b2bstack.com.br/compare/superlogica-imobiliarias-vs-kenlo) · [SoftwareOne](https://platform.softwareone.com/product/superlogica-imobi/PCP-7911-0625)
- Imobzi: [Capterra](https://www.capterra.com/p/217051/Imobzi/) · [Softwarefinder](https://softwarefinder.com/crm/imobzi)
- Imoview: [Capterra](https://www.capterra.com/p/248761/Universal-Software/)
- Tecimob: [App Store](https://apps.apple.com/us/app/tecimob/id1486403299?uo=4) · [Capterra](https://www.capterra.com/p/216780/Tecimob/)
- Comparativos 2026: [melhorescrm.com](https://melhorescrm.com/melhores/crm-para-imobiliaria-de-locacao/) · [Website Imobiliário](https://www.websiteimobiliario.com.br/blog/melhor-crm-para-imobiliaria-em-2026-comparativo-definitivo-dos-top-6.html) · [be2up](https://be2up.com.br/blog/melhores-crms-imobiliarias-2026-comparativo) · [Nação Digital](https://nacao.digital/blog/crm-imobiliario/) · [Portas](https://portas.com.br/para-corretores/melhor-crm-imobiliario-loft/) · [ImobiBrasil](https://www.imobibrasil.com.br/blog/os-5-melhores-crms-imobiliarios-para-impulsionar-as-suas-vendas/)
- Dores do mercado: [Plaza, sistemas 2026](https://useplaza.com.br/blog/melhores-sistemas-para-imobiliarias-em-2026-guia-para-gestores) · [Plaza, atendimento 2026](https://useplaza.com.br/blog/melhor-software-de-atendimento-para-imobiliarias-em-2026) · [Pilota Imóveis, locação](https://blog.pilotaimoveis.com.br/post/sistema-para-imobiliaria-de-locacao-brasil-crm-imobiliario-gestao-de-locacao-2025-2026)

Ressalva: a maioria dos comparativos é publicada por fornecedores concorrentes. Preços e reclamações foram conferidos em mais de uma fonte quando possível, mas devem ser revalidados antes de qualquer decisão comercial.
