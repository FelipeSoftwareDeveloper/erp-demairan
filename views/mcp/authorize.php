<?php
/**
 * @var array<string, mixed> $client
 * @var array<string, mixed> $user
 * @var list<string> $modules
 * @var string $redirectHost
 * @var string $requestId
 */
?>
<a class="brand" href="/" aria-label="ERP">
    <?= $this->partial('partials/logo') ?>
    <span class="brand-name">ERP</span>
</a>
<h2>Conectar <?= e($client['name']) ?></h2>
<p class="muted small"><strong><?= e($client['name']) ?></strong> quer acessar o ERP em seu nome.</p>

<div class="user-chip consent-user">
    <span class="avatar"><?= e(initials((string) $user['name'])) ?></span>
    <span class="user-chip-text">
        <span class="user-chip-name"><?= e($user['name']) ?></span>
        <span class="user-chip-role"><?= e($user['email']) ?> · <?= e(label('role', (string) $user['role'])) ?></span>
    </span>
</div>

<ul class="consent-list">
    <li>
        <span class="consent-ok"><?= icon('check') ?></span>
        <span>Ver e alterar o que você vê e altera hoje, com as mesmas permissões do seu papel<?= $modules ? ': ' . e(implode(', ', $modules)) : '' ?>.</span>
    </li>
    <li>
        <span class="consent-no"><?= icon('x') ?></span>
        <span>Não pode alterar sua senha, seus dados pessoais nem gerenciar usuários.</span>
    </li>
    <li>
        <span class="consent-info"><?= icon('shield') ?></span>
        <span>Você desconecta quando quiser em <strong>Conexões com IA</strong>. O acesso volta para <?= e($redirectHost) ?>.</span>
    </li>
</ul>

<form method="post" action="/oauth/authorize" class="consent-actions">
    <?= csrf_field() ?>
    <input type="hidden" name="request_id" value="<?= e($requestId) ?>">
    <button type="submit" name="decision" value="approve" class="btn btn-primary btn-block">Autorizar</button>
    <button type="submit" name="decision" value="deny" class="btn btn-secondary btn-block">Cancelar</button>
</form>
