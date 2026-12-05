# Contrato de integração CRM Demairan ↔ ERP Demairan

Versão 1 · dezembro de 2026 · revisão 1.1 (4 dez. 2026)

Revisão 1.1 (aditiva, `contract_version` continua 1): envelope das listas paginadas e contas excluídas em `/accounts` (§6.4); `tax_rate`, `tax` e `shipping` no orçamento do `deal.won` (§7.4); `lead.converted` com `account_id` nulo (§7.2); item sem `erp_product_id` (§7.4).

Este documento é a fonte única da verdade da integração. Os dois projetos implementam exatamente o que está aqui. Se um lado precisar mudar algo, muda este documento primeiro e depois os dois códigos.

---

## 1. Princípios

1. **Nenhum sistema acessa o banco do outro.** Toda troca acontece por HTTPS, com APIs (consulta sob demanda) e webhooks (eventos empurrados).
2. **Cada dado tem um dono.** Só o dono altera. O outro lado guarda uma cópia somente leitura.
3. **Toda requisição é autenticada e assinada** (HMAC-SHA256 sobre método, caminho, query, horário, nonce e hash do corpo). Sem assinatura válida, a resposta é 401 e nada é processado.
4. **Credenciais exclusivas da integração.** Nunca reaproveitar sessão de usuário, tokens MCP/OAuth, tokens pessoais (`api_tokens`) nem o token do Mail Gateway.
5. **Entrega confiável:** outbox transacional no emissor, inbox idempotente no receptor, novas tentativas com backoff e reconciliação periódica por API.

## 2. Quem é dono de quê

| Dado | Dono | Cópia no outro lado |
|---|---|---|
| Produtos, planos, serviços, preços, disponibilidade de estoque | **ERP** (`products`) | CRM: tabela espelho `erp_products`, somente leitura |
| Custo unitário, margem, folha, custos | **ERP** | **Nunca sai do ERP** |
| Contas (empresas), contatos, leads, oportunidades, orçamentos (quotes) | **CRM** | ERP: módulo `crm` (`contacts`) vira espelho dos clientes e leads do CRM |
| Pedidos, faturas, pagamentos, status financeiro | **ERP** (`orders`, `invoices`, `payments`) | CRM: tabelas espelho `erp_orders`, `erp_invoices`, exibidas num painel "ERP" na conta e na oportunidade |
| Fornecedores e parceiros (`contacts.type` = supplier/partner) | **ERP** | Não sincronizados |

Consequências na interface:
- No CRM, o item de orçamento escolhe um produto do catálogo do ERP. O preço unitário vem do ERP. O vendedor ajusta quantidade e desconto (%); alterar o preço unitário manualmente é desligado por padrão (configuração por organização).
- No ERP, contatos do tipo `lead` e `client` vindos do CRM ficam somente leitura nos campos sincronizados, com o aviso "Gerenciado no CRM". Com a integração ativa, criar lead/cliente direto no ERP fica bloqueado. Fornecedores e parceiros continuam livres.

## 3. Topologia e mapeamento de tenants

- O CRM é multi-tenant (`organization_id`). O ERP é uma instância por banco (um tenant).
- **Uma organização do CRM se conecta a uma instância do ERP.** A organização é identificada pelo `key_id` da credencial, nunca por um campo do corpo.
- Cada lado guarda os IDs do outro numa tabela de vínculos (ver §8), nunca em colunas soltas espalhadas.

## 4. Credenciais

Existem **duas credenciais independentes**, uma por direção:

| Direção | Quem gera | Quem guarda o segredo para assinar | Quem guarda para verificar |
|---|---|---|---|
| CRM → ERP | ERP (tela Administração → Integrações) | CRM (configuração da organização) | ERP |
| ERP → CRM | CRM (tela Admin → Integração ERP, por organização) | ERP | CRM |

Formato:
- `key_id`: `dmr_crm_<16 hex>` (gerada no CRM) ou `dmr_erp_<16 hex>` (gerada no ERP). Não é segredo.
- `secret`: `dmr_sk_<64 hex>` (32 bytes de `random_bytes`). É mostrado **uma única vez** na geração.
- O segredo é guardado **cifrado em repouso** (AES-256-GCM). No CRM, usar `App\Core\Crypto`. No ERP, criar o equivalente com uma chave `APP_KEY` no `.env`.
- **Rotação:** cada direção aceita até 2 chaves ativas ao mesmo tempo (atual e anterior). Gerar uma nova, configurar no outro lado, testar, revogar a anterior.
- **Escopos** por credencial:
  - Credencial CRM → ERP: `catalog:read`, `sales:read`, `events:write`.
  - Credencial ERP → CRM: `accounts:read`, `events:write`.
  Requisição fora do escopo → 403.

## 5. Assinatura das requisições (DMR1-HMAC-SHA256)

Toda requisição, em qualquer direção, API ou webhook, leva estes cabeçalhos:

```
X-Dmr-Key-Id:     dmr_erp_a1b2c3d4e5f60718
X-Dmr-Timestamp:  1764876060            (Unix, segundos, UTC)
X-Dmr-Nonce:      n_<32 hex aleatórios> (único por requisição)
X-Dmr-Signature:  v1=<64 hex>
Content-Type:     application/json      (quando houver corpo)
```

Cabeçalhos próprios, e não `Authorization`, porque a hospedagem (HostGator/Apache) às vezes remove o `Authorization`.

### 5.1 String canônica

Sete linhas unidas por `\n` (LF), sem `\n` no final:

```
DMR1-HMAC-SHA256
{timestamp}
{nonce}
{MÉTODO em maiúsculas}
{caminho da URL, sem query, exatamente como enviado (ex.: /api/integration/v1/events)}
{query canônica}
{sha256 hexadecimal minúsculo do corpo bruto, em bytes; para corpo vazio, o sha256 de ""}
```

Query canônica: parâmetros ordenados por nome (e por valor, em empate), cada nome e valor codificado com `rawurlencode` (RFC 3986), unidos com `&`. Sem query, linha vazia.

Assinatura: `hex(hmac_sha256(chave = bytes do secret como string, mensagem = string canônica))`, enviada como `v1=<hex>`.

### 5.2 Verificação no receptor (nesta ordem)

1. Só HTTPS (em `APP_ENV=local`, aceitar http apenas para `localhost`, `127.0.0.1` e `host.docker.internal`). A mesma regra vale para a URL de saída.
2. Corpo até 1 MB. `Content-Type: application/json` em requisições com corpo.
3. Cabeçalhos presentes e bem formados. `key_id` existe, está ativa e não revogada.
4. `|agora − timestamp| ≤ 300 s`.
5. Recalcular a assinatura sobre o **corpo bruto** (`php://input`) e comparar com `hash_equals`. Nunca recalcular a partir do JSON decodificado.
6. Nonce não usado antes por essa `key_id` (tabela `integration_nonces` com índice único `(key_id, nonce)`, expira em 10 min; limpeza no cron). Gravar o nonce só depois da assinatura válida.
7. Escopo da credencial permite a rota.
8. Limite de taxa: 600 requisições/min por `key_id` (429 com `Retry-After`).

Qualquer falha → 401 (ou 403 para escopo, 429 para taxa) com corpo genérico `{"error":{"code":"unauthorized"}}`. O motivo detalhado vai só para o log interno.

### 5.3 Vetores de teste (os dois lados devem reproduzir)

```
secret     = dmr_sk_test_9f8e7d6c5b4a39281706f5e4d3c2b1a0
timestamp  = 1764876060
nonce      = n_5d41402abc4b2a76b9719d911017c592

Caso A — POST /api/integration/v1/events
corpo (bytes exatos) = {"id":"evt_3f1c2a9e-1b7d-4c55-9a51-0d2b6e7f8a90","type":"deal.won","version":1}
sha256(corpo)        = f81219022d8d729c51aaa2ecd2cfb1c9ec9511597f62493cd118cf031ad709fb
assinatura           = v1=dda7c319c3764d3ceaa803b166e3ffb34b804ac2c2c07620dbf00cfd6fec826b

Caso B — GET /api/integration/v1/products?updated_since=2026-12-01T00:00:00Z&limit=100
query canônica       = limit=100&updated_since=2026-12-01T00%3A00%3A00Z
corpo vazio
assinatura           = v1=b248c71722148fac85baf22a9cf8606cc50a1e047bf421c8db276dd81dc991d0
```

### 5.4 Cliente HTTP de saída

- Só para a URL base configurada pelo administrador (proteção contra SSRF). `https://` obrigatório em produção.
- `CURLOPT_FOLLOWLOCATION = false`, verificação TLS ligada (`CURLSSLOPT_NATIVE_CA` como já faz o `GatewayClient` do CRM), timeout de conexão 10 s, total 30 s.
- `User-Agent: demairan-crm/1.0` ou `demairan-erp/1.0`.
- Suporte opcional ao cookie anti-bot da HostGator (o mesmo problema do HTTP 409 com `document.cookie` já tratado no `GatewayClient` do CRM), configurável pelo administrador.

## 6. Endpoints

Prefixo nos dois sistemas: `/api/integration/v1`. Essas rotas não usam sessão, CSRF nem tenant da sessão; passam só pelo middleware de integração (§5.2). Respostas sempre JSON.

### 6.1 Comuns aos dois

| Método e rota | Uso |
|---|---|
| `GET /ping` | Testa credencial e relógio. Responde `{"ok":true,"system":"erp"|"crm","instance":"<nome>","currency":"BRL","server_time":"<ISO-8601 UTC>","contract_version":1}` |
| `POST /events` | Recebe um evento (§7). Responde `202 {"received":true,"id":"evt_…"}`; se o evento já foi recebido antes, `200 {"duplicate":true}` |

### 6.2 No ERP (chamadas pelo CRM)

| Método e rota | Escopo | Uso |
|---|---|---|
| `GET /products?updated_since=&cursor=&limit=` | `catalog:read` | Catálogo paginado por cursor (máx. 200). Inclui inativos quando `updated_since` é informado, para a cópia desativar |
| `GET /products/{id}` | `catalog:read` | Um produto |
| `GET /customers/{crm_account_id}/orders` | `sales:read` | Pedidos do cliente vinculado à conta do CRM |
| `GET /customers/{crm_account_id}/invoices` | `sales:read` | Faturas e situação financeira do cliente |

Representação de produto (nunca incluir `unit_cost`):

```json
{
  "id": 42, "sku": "SAAS-PRO-M", "name": "Plano Pro (mensal)",
  "type": "saas_plan", "description": "…", "unit": "unit",
  "billing_cycle": "monthly", "price": "490.00", "currency": "BRL",
  "track_stock": false, "stock_qty": null, "active": true,
  "updated_at": "2026-12-04T18:00:00Z"
}
```

Valores monetários sempre como **string decimal** com 2 casas, nunca float.

### 6.3 No CRM (chamadas pelo ERP)

| Método e rota | Escopo | Uso |
|---|---|---|
| `GET /accounts?updated_since=&cursor=&limit=` | `accounts:read` | Contas da organização dona da credencial, para reconciliação |
| `GET /accounts/{id}` | `accounts:read` | Uma conta com contato principal |
| `GET /leads?updated_since=&cursor=&limit=` | `accounts:read` | Leads, se a sincronização de leads estiver ligada |

### 6.4 Listas paginadas (comum a `/products`, `/accounts` e `/leads`)

- Resposta: `200 {"data":[ … ], "next_cursor":"<opaco>"|null}`. `next_cursor` nulo = última página.
- `limit`: padrão 100, máximo 200 (valor maior é reduzido para 200). `cursor` é opaco: o cliente só devolve o que recebeu.
- `updated_since`: ISO-8601 UTC, inclusivo. Ordem estável por `updated_at` e `id`.
- Com `updated_since`, as listas incluem também o que foi desativado ou excluído, para a cópia corrigir: produtos com `"active": false`; contas e leads excluídos com `"deleted": true` (só `{id, deleted, updated_at}`). Sem `updated_since`, só os ativos.
- `{id}` inexistente ou de outra organização → `404 {"error":{"code":"not_found"}}`. Parâmetro inválido → `422 {"error":{"code":"invalid_parameter"}}`.
- `/leads` com a sincronização de leads desligada → `403 {"error":{"code":"leads_sync_disabled"}}`.

## 7. Eventos (webhooks)

### 7.1 Envelope

```json
{
  "id": "evt_<uuid v4>",
  "type": "deal.won",
  "version": 1,
  "source": "crm",
  "occurred_at": "2026-12-04T19:21:00.123456Z",
  "entity": { "type": "opportunity", "id": "981" },
  "data": { }
}
```

- Um evento por requisição. `data` traz o **retrato completo** da entidade (não só o que mudou), para o receptor não precisar consultar de volta.
- Ordenação: o receptor guarda o `occurred_at` do último evento aplicado por entidade e **ignora eventos mais antigos** (responde 200, sem aplicar).
- Idempotência: o receptor grava `id` numa tabela `integration_inbox` com índice único. Evento repetido → 200 `{"duplicate":true}` sem reprocessar.

### 7.2 CRM → ERP

| Tipo | Quando | `data` |
|---|---|---|
| `account.upserted` | Conta criada/alterada | `{id, name, document (CNPJ/CPF), email, phone, website, billing_street, billing_city, billing_state, billing_postal_code, billing_country, primary_contact:{name,email,phone}, owner_email, funnel_stage, is_customer}` |
| `account.deleted` | Conta excluída no CRM | `{id}` → o ERP **arquiva**, nunca apaga (pode ter pedidos e faturas) |
| `lead.upserted` | Lead criado/alterado (se ligado) | `{id, name, company, email, phone, lead_source, status, owner_email}` |
| `lead.converted` | Lead convertido | `{lead_id, account_id}` → o ERP funde no contato da conta. `account_id` pode ser `null` (conversão sem conta): o ERP só muda o contato do lead para o tipo `client` |
| `deal.won` | Oportunidade passa para `closed_won` | ver §7.4 |
| `deal.reopened` | Oportunidade sai de `closed_won` | `{opportunity_id, reason}` |

### 7.3 ERP → CRM

| Tipo | Quando | `data` |
|---|---|---|
| `product.upserted` | Produto criado/alterado, ou saldo de estoque alterado | representação de produto (§6.2) |
| `product.deactivated` | Produto desativado ou excluído | `{id, sku}` |
| `deal.accepted` | `deal.won` processado com sucesso | `{opportunity_id, erp_contact_id, order:{id, number, status, total, review_required, review_notes}}` |
| `deal.rejected` | `deal.won` não pôde virar pedido | `{opportunity_id, errors:[{code, message, item_index?}]}` |
| `order.updated` | Pedido muda de status ou total | `{id, number, crm_opportunity_id, crm_account_id, status, total, order_date}` |
| `invoice.upserted` | Fatura criada, paga, parcial, atrasada ou cancelada | `{id, number, order_id, crm_account_id, issue_date, due_date, amount, paid_amount, status}` |
| `payment.received` | Pagamento registrado ou estornado | `{id, invoice_id, amount, paid_at, method, reversed}` |

### 7.4 `deal.won` (o cliente fechou)

```json
{
  "opportunity": { "id": 981, "name": "Implantação ACME", "amount": "18900.00",
                   "currency": "BRL", "date_closed": "2026-12-04", "owner_email": "ana@empresa.com" },
  "account":     { "...mesmo formato de account.upserted..." },
  "quote": {
    "id": 77, "number": 1042, "valid_until": "2026-12-31", "terms": "…",
    "subtotal": "19900.00", "discount": "1000.00",
    "tax_rate": "0.00", "tax": "0.00", "shipping": "0.00", "total": "18900.00",
    "items": [
      { "erp_product_id": 42, "sku": "SAAS-PRO-M", "description": "Plano Pro (mensal)",
        "quantity": "12.00", "catalog_price": "490.00", "unit_price": "490.00",
        "discount_pct": "0.00", "total": "5880.00" }
    ]
  }
}
```

Totais do orçamento: `subtotal` = soma de `items[].total`; `discount` é um valor absoluto; `tax` = (`subtotal` − `discount`) × `tax_rate` / 100; `total` = `subtotal` − `discount` + `tax` + `shipping`. O pedido no ERP usa esses valores.

Item sem produto do catálogo (linha livre no CRM) vai com `"erp_product_id": null` e `"sku": null`; o ERP trata como produto desconhecido (regra 3) e rejeita com `{code:"unknown_product", item_index}`. O CRM avisa o vendedor antes de ganhar a oportunidade.

Regras no ERP ao receber:
1. Faz upsert do contato (tipo `client`) a partir de `account`.
2. Sem `quote` ou sem itens: só atualiza o cliente, registra uma interação "Negócio ganho no CRM" e emite `deal.accepted` com `order: null`.
3. Com itens: valida cada `erp_product_id` (existe e está ativo). Produto desconhecido ou inativo → nada é criado e o ERP emite `deal.rejected`.
4. Preço: o valor fechado com o cliente vale. Se `unit_price` ou `catalog_price` divergir do preço atual do catálogo, o pedido é criado com `review_required = true` e a divergência anotada.
5. Cria a proposta já aceita e converte em pedido usando o fluxo existente (`SalesService::convertProposal`), tudo numa transação. Itens com estoque controlado geram a saída de estoque pelo fluxo que o ERP já usa.
6. Idempotente por `opportunity.id`: um segundo `deal.won` da mesma oportunidade, com pedido já existente, não cria outro pedido.
7. Emite `deal.accepted` com o número do pedido.

`deal.reopened`: se o pedido não tem fatura, o ERP cancela o pedido; se já tem, marca para revisão manual e **nunca apaga dados financeiros**.

### 7.5 Respostas e novas tentativas

- `2xx`: entregue. `400/401/403/404/422`: erro permanente, vai para a fila de falhas sem nova tentativa automática. `408/409/425/429/5xx` e erro de rede: nova tentativa.
- Backoff: 1 min, 5 min, 15 min, 1 h, 3 h, 6 h, 12 h, 24 h. Depois disso, status `dead`, visível na tela de integração com botão "Reenviar".
- O receptor responde rápido (< 5 s): valida, grava na inbox e processa. Se o processamento for pesado, processa no cron e responde 202.

## 8. Tabelas novas (cada lado no seu banco)

Nomes sugeridos; ajustar ao padrão de migrations de cada projeto.

| Tabela | CRM | ERP | Para quê |
|---|---|---|---|
| `integration_credentials` | ✔ (com `organization_id`) | ✔ | `key_id`, segredo cifrado, direção (`inbound`/`outbound`), escopos, `status`, `last_used_at`, `revoked_at` |
| `integration_settings` | via `settings` da organização | ✔ | URL base do outro lado, ligado/desligado, opções (sincronizar leads, permitir editar preço), cookie anti-bot |
| `integration_outbox` | ✔ | ✔ | Eventos a enviar, gravados **na mesma transação** da mudança: `event_id`, `type`, `payload`, `status`, `attempts`, `next_attempt_at`, `last_error` |
| `integration_inbox` | ✔ | ✔ | `event_id` único, `type`, `received_at`, `processed_at`, `status`, `error` |
| `integration_nonces` | ✔ | ✔ | `(key_id, nonce)` único, `expires_at` |
| `integration_links` | ✔ (`erp_links`) | ✔ (`crm_links`) | Vínculo `local_type/local_id ↔ remote_type/remote_id`, `remote_occurred_at`, `synced_at` |
| `integration_log` | ✔ | ✔ | Direção, rota/tipo, status HTTP, latência, erro. **Sem segredos e sem corpo completo** |
| espelhos | `erp_products`, `erp_orders`, `erp_invoices` | colunas `source` e `archived_at` em `contacts` | Cópias somente leitura |

No CRM, `quote_items` ganha `erp_product_id` e `sku` (anuláveis), e as contas precisam de um campo de documento (CNPJ/CPF) para o faturamento no ERP.

## 9. Sincronização inicial e reconciliação

- **Conectar:** o administrador cadastra URL e credenciais dos dois lados e clica em "Testar conexão" (`/ping` nas duas direções, conferindo moeda e relógio).
- **Carga inicial:** o CRM puxa o catálogo inteiro (`GET /products`) e envia `account.upserted` de todas as contas (e leads, se ligado), em lotes pelo outbox. Contatos que já existiam no ERP são casados por CNPJ/CPF e, na falta, por e-mail; sem correspondência, criam novo. Casos ambíguos vão para uma lista de revisão, nunca para fusão automática.
- **Reconciliação:** cron a cada hora com `updated_since` (catálogo no CRM, contas no ERP) e uma varredura completa por noite, corrigindo o que algum webhook tenha perdido.

## 10. Operação

- Cron: CRM no `bin/cron.php` existente; ERP com um novo comando `php erp integration:work` no cron do cPanel a cada minuto (ou 5). Os dois usam trava (`flock`) para não rodar em paralelo.
- Tela de integração nos dois sistemas: status, última sincronização, teste de conexão, geração e revogação de chaves (segredo mostrado uma vez), fila de eventos com falha e botão de reenviar, log das últimas requisições, "Sincronizar catálogo agora".
- Desligar a integração para de enfileirar e de enviar eventos, e as rotas `/api/integration/*` passam a responder 503.
- Mensagens de interface nos idiomas que cada sistema já suporta.

## 11. Testes obrigatórios (nos dois lados)

1. Vetores da §5.3 reproduzidos exatamente.
2. Rejeição: assinatura errada, corpo alterado, query alterada, `key_id` revogada, horário fora de 300 s, nonce repetido, escopo errado, http em produção.
3. Idempotência: o mesmo evento duas vezes aplica uma vez só.
4. Ordem: evento mais antigo depois de um mais novo não sobrescreve.
5. Isolamento de tenant (CRM): credencial da organização A nunca lê nem grava dados da organização B.
6. `unit_cost` nunca aparece em nenhuma resposta do ERP.
7. Fluxo completo: produto criado no ERP aparece no CRM → orçamento com ele → oportunidade ganha → pedido no ERP → fatura paga → status aparece no CRM.
