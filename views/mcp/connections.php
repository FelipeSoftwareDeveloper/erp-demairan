<?php
/**
 * @var list<array<string, mixed>> $connections
 * @var string $mcpUrl
 * @var bool $isPublic
 * @var int $toolCount
 */
?>
<div class="page-header">
    <div>
        <h1>Conexões com IA</h1>
        <p>Conecte o Claude ao ERP. Ele age em seu nome, com as mesmas permissões que você tem aqui, e nunca altera sua senha nem seus dados pessoais.</p>
    </div>
</div>

<div class="grid grid-2">
    <section class="card">
        <div class="card-header"><h2>Como conectar</h2></div>
        <ol class="steps">
            <li>No Claude (Desktop ou claude.ai), abra <strong>Configurações → Conectores → Adicionar conector personalizado</strong>.</li>
            <li>Dê um nome (por exemplo, <em>ERP</em>) e cole o endereço:
                <div class="token-url mt-2"><?= e($mcpUrl) ?></div>
            </li>
            <li>Clique em <strong>Conectar</strong>. O Claude abre esta tela de login e pede a sua autorização.</li>
        </ol>
        <?php if (!$isPublic): ?>
            <div class="alert alert-warning mt-4">
                <?= icon('alert') ?>
                <div>O Claude conecta a partir da nuvem e precisa de um endereço <strong>https://</strong> público. Publique o ERP (ou use um túnel) e ajuste <code>APP_URL</code> no <code>.env</code>. Endereços <code>localhost</code> só funcionam com clientes locais, como o Claude Code.</div>
            </div>
        <?php endif; ?>
        <p class="caption mt-4">Com o seu papel atual, o Claude tem <?= e((string) $toolCount) ?> ferramentas disponíveis. Se um módulo for desligado ou o seu papel mudar, isso vale na próxima ação dele.</p>
    </section>

    <section class="card">
        <div class="card-header"><h2>Conexões ativas</h2></div>
        <?php if (!$connections): ?>
            <p class="empty">Nenhum aplicativo conectado.</p>
        <?php else: ?>
            <ul class="list">
                <?php foreach ($connections as $c): ?>
                    <li>
                        <div class="list-main">
                            <div class="list-title"><?= e($c['client_name']) ?></div>
                            <div class="caption">
                                Conectado em <?= e(datetime_br($c['created_at'])) ?> ·
                                <?= $c['last_used_at'] ? 'último uso ' . e(datetime_br($c['last_used_at'])) : 'ainda não usado' ?>
                            </div>
                        </div>
                        <form method="post" action="/connections/<?= (int) $c['id'] ?>/revoke" data-confirm="Desconectar <?= e($c['client_name']) ?>? Ele perde o acesso na hora.">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-secondary btn-sm">Desconectar</button>
                        </form>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
</div>
