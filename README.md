# ERP

Aplicação web modular para a operação de uma empresa de software que desenvolve e vende os próprios sistemas e SaaS: CRM, propostas, pedidos e faturamento, catálogo e estoque, controle de custos, RH básico e agenda compartilhada.

PHP 8.1+ puro (sem framework e sem dependências do Composer), PDO com MySQL ou PostgreSQL e interface no design system Demairan.

## Módulos

| Chave | Módulo | O que faz |
| --- | --- | --- |
| `dashboard` | Início (essencial) | Login, painel com recebido x custos do mês, faturas em atraso, propostas abertas, aprovações pendentes, agenda e estoque baixo. |
| `crm` | CRM e contatos | Clientes, leads, fornecedores (nuvem, APIs, licenças, serviços, equipamentos) e parceiros. Histórico de interações e funil comercial. |
| `sales` | Vendas e faturamento | Propostas com itens (licença, assinatura, implantação, horas, suporte) → pedido → faturas (parceladas) → pagamentos. Status da fatura: pendente, parcial, pago, atrasado, cancelado. Depende de `crm`. |
| `catalog` | Catálogo e estoque | Softwares, planos SaaS, módulos, serviços e itens. Entradas, saídas, ajustes de inventário e saldo (ex.: licenças disponíveis, notebooks). |
| `finance` | Custos e financeiro | Custos diretos e indiretos por projeto, produto, cliente e fornecedor; lançamento da folha do mês; margem recebido x custos, por projeto e por cliente. |
| `hr` | RH e equipe | Férias e ausências com aprovação (entram na agenda), disponibilidade da equipe e reembolsos com comprovantes (aprovados viram custo). |
| `calendar` | Agenda compartilhada | Reuniões, entregas, janelas de deploy, marcos, ausências aprovadas e vencimentos de faturas. |
| `mcp` | Conexões com IA | Conecta o Claude (Desktop, claude.ai, Claude Code) via MCP + OAuth 2.1. Ele age como o usuário que autorizou, com as mesmas permissões, sem alterar senha nem dados pessoais. |
| `admin` | Administração (essencial) | Usuários, papéis e liga/desliga de módulos. |
| `integration` | Integração com o CRM | Troca dados com o CRM Demairan por API assinada (veja abaixo). Depende de `crm`, `sales` e `catalog`. |

### Ligar e desligar módulos

Cada instância (um banco de dados) é um tenant. Na tela **Administração → Módulos** o administrador liga ou desliga módulos; dependências são respeitadas (não dá para desligar o CRM com Vendas ligado). Para travar um módulo desligado no servidor, use `MODULES_DISABLED=finance,hr` no `.env`. Desligar um módulo esconde menu e rotas, mas não apaga dados.

### Papéis

- **Administrador**: tudo, incluindo usuários e módulos.
- **Gestor**: aprova férias e reembolsos (nunca os próprios), vê custos e financeiro, edita o catálogo, estorna pagamentos.
- **Colaborador**: CRM, vendas, agenda e as próprias solicitações de RH.

## Como rodar

### MySQL ou PostgreSQL

1. Crie o banco (`CREATE DATABASE erp CHARACTER SET utf8mb4;` no MySQL ou `createdb erp` no PostgreSQL).
2. Copie `.env.example` para `.env` e preencha `DB_DRIVER` (`mysql` ou `pgsql`), host, porta, usuário e senha.
3. Rode as migrations e os dados de exemplo:

```powershell
php erp migrate:fresh --seed
```

4. Suba o servidor de desenvolvimento:

```powershell
php -S 127.0.0.1:8000 -t public public/index.php
```

Em produção, aponte o servidor web (Nginx/Apache) para `public/`, com todas as rotas indo para `public/index.php`, e defina `APP_ENV=production`, `APP_DEBUG=0` e `SESSION_SECURE=1` (HTTPS). No Apache, `public/.htaccess` já faz isso, força HTTPS e repassa o cabeçalho `Authorization` (necessário para o `/mcp`). Não coloque `.htaccess` com `Require all denied` acima de `public/`: o Apache herda as regras das pastas de cima e bloqueia o site inteiro.

Primeiro acesso em produção (sem dados de demonstração, que ficam bloqueados com `APP_ENV=production`):

```powershell
php erp migrate
```

```powershell
php erp user:invite voce@empresa.com.br "Seu Nome" admin
```

O segundo comando imprime um link de uso único (48 h) em que a pessoa escolhe a própria senha.

### Publicação atual

`https://erp.demairan.com.br`, na HostGator (cPanel `sh-pro46`, conta sem SSH), em `~/erp.demairan.com.br` com raiz web em `public/` e PHP 8.4. Sem SSH, os comandos `php erp …` rodam por um cron temporário do cPanel (`/opt/cpanel/ea-php84/root/usr/bin/php erp migrate`), removido depois. Depois de extrair um pacote, confira as permissões: arquivos `0644`, pastas `0755`, `.env` `0600`.

### Demonstração local com SQLite

Para testar sem instalar banco, use `DB_DRIVER=sqlite` (o `.env` local já vem assim) e ative a extensão na linha de comando:

```powershell
php -d extension=pdo_sqlite erp migrate:fresh --seed
```

```powershell
php -d extension=pdo_sqlite -S 127.0.0.1:8000 -t public public/index.php
```

O SQLite serve só para demonstração. Os bancos de destino são MySQL 8+ e PostgreSQL 13+.

### Acesso de demonstração

Todos os usuários do seed usam a senha definida em `DemoSeeder::DEMO_PASSWORD` (`database/seeds/DemoSeeder.php`). Troque as senhas antes de usar com dados reais.

| E-mail | Papel |
| --- | --- |
| marina@erp.local | Administradora (CEO) |
| rafael@erp.local | Gestor (Engenharia) |
| juliana@erp.local | Gestora (Comercial) |
| thiago@erp.local, camila@erp.local, bruno@erp.local | Colaboradores |

## Conectar o Claude (MCP + OAuth)

O ERP é um servidor MCP remoto em `<APP_URL>/mcp`, com servidor de autorização OAuth 2.1 próprio.

1. Defina `APP_URL` no `.env` com o endereço público **https://** do ERP. O Claude Desktop e o claude.ai conectam a partir da nuvem da Anthropic, então `localhost` não serve para eles (serve para clientes locais, como o Claude Code). Para testar da sua máquina, use um túnel (Cloudflare Tunnel, ngrok…) e coloque a URL dele em `APP_URL`.
2. No Claude: **Configurações → Conectores → Adicionar conector personalizado**, com a URL `https://seu-erp/mcp`.
3. O Claude registra o cliente sozinho, abre o login do ERP e mostra a tela de autorização. Ao autorizar, ele passa a agir como você.

O que o Claude pode fazer: as mesmas ações que o seu usuário faz nas telas, nos módulos ligados. As escritas passam pelas mesmas rotas e controllers das telas (`ToolKit::bridge`), então papel, dono do registro, validação e regras de negócio são exatamente os mesmos. Uma ferramenta só aparece se o módulo estiver ligado e o seu papel permitir; mudanças de papel, desativação do usuário ou módulo desligado valem na próxima chamada.

O que ele **não** pode: alterar senha, dados pessoais ou usuários (nenhuma ferramenta escreve na tabela `users`; a lista de usuários é só leitura e sem dados sensíveis), anexar comprovantes de reembolso (só pela tela) nem desligar a própria conexão.

Cada pessoa vê e revoga as suas conexões em **Conexões com IA** (`/connections`). O administrador desliga tudo desligando o módulo `mcp`.

Detalhes do protocolo:

- Descoberta: `/.well-known/oauth-protected-resource[/mcp]` (RFC 9728) e `/.well-known/oauth-authorization-server` (RFC 8414); `401` em `/mcp` com `WWW-Authenticate: Bearer resource_metadata=…`.
- Registro dinâmico de cliente (RFC 7591) em `/oauth/register`; `redirect_uri` só `https://` ou `http://localhost`, comparado exatamente.
- Authorization code com PKCE S256 obrigatório; código de uso único, 5 min; parâmetro `resource` (RFC 8707) amarra o token ao `/mcp`.
- Access token de 1 h e refresh token de 30 dias com rotação (o anterior deixa de valer); revogação em `/oauth/revoke` (RFC 7009). Tokens e códigos ficam só como hash SHA-256.
- Transporte Streamable HTTP com respostas JSON (versões 2025-11-25, 2025-06-18 e 2025-03-26); sem sessão nem cookie nos endpoints de máquina.

## Integração com o CRM Demairan

O ERP e o CRM conversam só por HTTP assinado; nenhum acessa o banco do outro. O contrato completo está em [docs/integracao-crm.md](docs/integracao-crm.md).

| Sentido | O quê |
| --- | --- |
| CRM → ERP | Contas viram clientes (gerenciados no CRM, com campos só de leitura aqui), leads (opcional), negócio ganho vira proposta aprovada e pedido, negócio reaberto cancela o pedido ou o marca para revisão. Conta excluída no CRM é arquivada aqui, nunca apagada. |
| ERP → CRM | Catálogo (preço, saldo, ativo), pedidos, faturas e pagamentos dos clientes vinculados, e o retorno de cada negócio ganho (`deal.accepted` / `deal.rejected`). Custos, margens e folha nunca saem do ERP. |

Com a integração ligada, leads e clientes são cadastrados no CRM; fornecedores e parceiros continuam no ERP.

### Conectar

1. Gere o `APP_KEY` (cifra os segredos guardados no banco) e cole no `.env`: `php erp key:generate`. Rode `php erp migrate`.
2. No ERP, **Integração com o CRM** (menu do módulo, só administradores):
   - em **Chaves → CRM → ERP**, clique em **Gerar chave**. O segredo aparece uma vez só: copie `key_id` e segredo para a tela de integração do CRM;
   - no CRM, gere a chave ERP → CRM e cole `key_id` e segredo em **Chaves → ERP → CRM**;
   - em **Configuração**, informe a URL do CRM (só `https://`), marque **Integração ligada** e, se quiser, **Receber leads do CRM**. Salve.
3. Clique em **Testar conexão**: confere credencial, moeda (BRL), relógio (diferença máxima de 300 s) e versão do contrato.
4. Configure o cron (abaixo). Em seguida, **Sincronizar catálogo agora** e **Sincronizar clientes agora** fazem a carga inicial.

Se o CRM estiver na HostGator e as chamadas voltarem HTTP 409 (proteção anti-bot), cole o cookie dela (`nome=valor`) em **Cookie anti-bot da hospedagem**. Ele fica cifrado e não é exibido de novo.

Trocar chave sem parar: gere a nova (cabem duas ativas por sentido), cadastre do outro lado e revogue a antiga.

### Cron (cPanel)

Os eventos para o CRM ficam numa fila no banco, gravada na mesma transação da mudança, e saem pelo comando `php erp integration:work`. No cPanel, **Cron Jobs**, a cada minuto:

```text
* * * * * cd ~/erp.demairan.com.br && /opt/cpanel/ea-php84/root/usr/bin/php erp integration:work > /dev/null 2>&1
```

Cada execução: marca faturas vencidas, reaplica eventos recebidos que falharam, envia a fila (novas tentativas em 1 min, 5 min, 15 min, 1 h, 3 h, 6 h, 12 h e 24 h; depois disso o evento fica em **Falhas** com o botão **Reenviar**; respostas 400/401/403/404/422 vão direto para Falhas), reconcilia as contas do CRM a cada hora e por completo uma vez por noite, e limpa nonces vencidos e registros com mais de 30 dias. Um `flock` em `storage/integration.lock` impede duas execuções ao mesmo tempo. A tela mostra a última execução e avisa quando o cron parece parado.

### Revisão e falhas

- **Revisão de vínculos**: quando uma conta do CRM bate com mais de um contato do ERP (mesmo CNPJ/CPF ou e-mail), nada é fundido sozinho. Escolha o contato certo ou **Criar novo contato**.
- **Pedidos para revisar**: negócios ganhos com preço diferente do catálogo, total que não confere ou estoque insuficiente viram pedido com o selo **Revisar** (filtro **Só para revisar** em Pedidos). O mesmo vale para negócio reaberto com fatura emitida. Depois de conferir, **Marcar como revisado**.
- **Falhas**: eventos que o CRM recusou ou que esgotaram as tentativas, com **Reenviar**, e eventos recebidos que falharam, com **Reprocessar**.
- **Últimas requisições**: rota, status HTTP e tempo de cada chamada, sem segredos, assinaturas nem corpos.
- Contatos arquivados (excluídos no CRM) saem das listas, do funil e dos seletores; em Contatos, marque **Ver arquivados**.

Desligar a integração (desmarcar **Integração ligada**) para a fila e o envio, e a API `/api/integration/v1` passa a responder 503.

### Teste local com o CRM em Docker

Com o CRM em `http://localhost:8080` num contêiner, o contêiner não alcança `127.0.0.1` da sua máquina. Suba o ERP ouvindo em todas as interfaces e use `APP_ENV=local` (só assim `http://` é aceito, e apenas para `localhost`, `127.0.0.1` e `host.docker.internal`):

```powershell
php -d extension=pdo_sqlite -S 0.0.0.0:8000 -t public public/index.php
```

No CRM, a URL do ERP é `http://host.docker.internal:8000`; no ERP, a URL do CRM é `http://localhost:8080`. Rode o cron à mão:

```powershell
php -d extension=pdo_sqlite erp integration:work
```

## Testes

```powershell
php erp test
```

Roda a suíte em `tests/` num banco SQLite temporário (criado e migrado a cada execução; não toca no `.env`). `php erp test Worker` roda só as classes cujo nome contém `Worker`. Cobre os vetores de assinatura do contrato, as rejeições do verificador, idempotência, ordem dos eventos, catálogo sem `unit_cost`, contas e leads, negócio ganho, eventos de vendas, fila e reconciliação.

## Comandos

```powershell
php erp migrate
```

| Comando | O que faz |
| --- | --- |
| `php erp migrate` | Roda as migrations pendentes. |
| `php erp migrate:fresh [--seed]` | Apaga as tabelas, recria e (opcional) carrega os dados de exemplo. |
| `php erp seed` | Carrega os dados de exemplo num banco vazio. |
| `php erp schema:dump [mysql\|pgsql]` | Gera `database/sql/<driver>/schema.sql` a partir das migrations. |
| `php erp payroll [AAAA-MM]` | Lança a folha do mês nos custos (também há um botão na Visão financeira). |
| `php erp user:invite <email> "<nome>" [papel]` | Cria (ou reabre) um usuário e imprime um link de uso único para definir a senha. |
| `php erp key:generate` | Imprime um novo `APP_KEY` para colar no `.env` (não grava nada). |
| `php erp integration:work` | Fila, reconciliação e limpeza da integração com o CRM (cron a cada minuto). |
| `php erp test [filtro]` | Roda os testes num SQLite temporário. |

## Estrutura

```
public/            index.php (front controller) e assets (css, js, favicon)
config/            app.php (lê o .env) e modules.php (módulos registrados)
src/Core/          App, Router, Request/Response, Database (PDO), Schema (DDL portátil),
                   Migrator, Auth, Session/CSRF, Validator, View, CrudController, Module, ModuleRegistry
src/Modules/<M>/   Module.php (rotas e menu), controllers e serviços de regra de negócio
src/Support/       helpers de view e Labels (todos os status e categorias, em pt-BR)
views/             templates PHP (layouts, partials, uma pasta por módulo)
database/
  migrations/      migrations em PHP, compiladas para o dialeto do banco
  seeds/           DemoSeeder (empresa de software de exemplo)
  sql/             schema.sql gerado para MySQL e PostgreSQL
storage/           banco SQLite de demonstração, uploads privados (comprovantes) e trava do cron da integração
tests/             suíte de testes sem dependências (php erp test)
docs/              contrato da integração com o CRM
erp                linha de comando
```

### Banco de dados portátil

As migrations usam um construtor de schema (`src/Core/Schema`) que gera DDL para MySQL, PostgreSQL ou SQLite. Para manter o mesmo comportamento nos dois bancos:

- booleanos são `SMALLINT` 0/1 e dinheiro é `DECIMAL(14,2)`;
- `INSERT` no PostgreSQL usa `RETURNING id`;
- buscas sem diferenciar maiúsculas usam `LOWER(col) LIKE ?`;
- contas com datas ficam no PHP e o SQL só compara intervalos;
- concatenação de texto é feita no PHP (`||` e `CONCAT` variam entre bancos);
- `LIMIT/OFFSET` recebem inteiros convertidos, nunca texto.

## Segurança

- **SQL injection**: toda consulta usa prepared statements do PDO; nomes de tabela e coluna vêm só do código e passam por uma whitelist; ordenação e filtros são escolhidos de listas fixas.
- **XSS**: toda saída passa por `e()` (`htmlspecialchars`); CSP sem `unsafe-inline` (nenhum script ou estilo inline); links de site aceitam só `http(s)://`.
- **CSRF**: token por sessão, conferido em todo POST.
- **Sessão e login**: cookie `HttpOnly` e `SameSite=Lax`, ID regenerado no login, `password_hash`, bloqueio de 60 s após 5 tentativas e tempo de resposta igual para e-mail inexistente.
- **Autorização**: papéis por rota e verificação de dono em cada registro (reembolsos, ausências, eventos); ninguém aprova o próprio pedido.
- **Uploads**: tipo verificado pelo conteúdo (`finfo`), não pela extensão; limite de 5 MB; nome aleatório; arquivos fora de `public/`, servidos só para quem tem acesso.
- **Erros**: mensagens amigáveis para o usuário; detalhes só com `APP_DEBUG=1` e sempre no log do servidor.
- Cabeçalhos: `X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy`.
- **Integração com o CRM**: toda chamada é assinada com HMAC-SHA256 (chave, horário, nonce de uso único, método, caminho, query e corpo), só por HTTPS, com limite de 1 MB e de 600 requisições por minuto por chave; qualquer falha responde o mesmo erro genérico. Segredos e o cookie anti-bot ficam cifrados (AES-256-GCM com `APP_KEY`); o segredo gerado aparece uma vez só. As chamadas de saída vão apenas para a URL configurada, sem seguir redirecionamentos e com TLS verificado. O registro guarda rota, status e tempo, nunca segredos, assinaturas ou corpos.

## Design system

A interface segue o manual Demairan v1: Manrope (títulos 500, texto 400), tokens `midnight`, `mimosa`, `mimosa-text`, `dawn`, `surface`, `mist`, `ink`, `ink-muted`, `line` e `on-mimosa`, espaçamentos de 4 a 48 px e raios de 4, 8 e 16 px, com tema claro e escuro. Botões principais em `mimosa` com texto `on-mimosa` (nunca branco), links em `mimosa-text` e `dawn` só em pontos de aviso. O símbolo do ciclo de Mairan aparece ao lado do nome **ERP**.

Para componentes que o manual não define, foram criados dois tokens no mesmo padrão: `--danger` (erros e recusas) e `--chart-cost` (barras de custo). Os tokens ficam no topo de `public/assets/css/app.css`.
