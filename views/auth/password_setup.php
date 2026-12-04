<?php /** @var array<string, mixed> $user @var string $token */ ?>
<a class="brand" href="/login" aria-label="ERP">
    <?= $this->partial('partials/logo') ?>
    <span class="brand-name">ERP</span>
</a>
<h2>Definir senha</h2>
<p class="muted small">Olá, <?= e(explode(' ', (string) $user['name'])[0]) ?>. Escolha a senha da conta <strong><?= e($user['email']) ?></strong>.</p>
<form method="post" action="/password/setup" class="stack-sm" novalidate>
    <?= csrf_field() ?>
    <input type="hidden" name="token" value="<?= e($token) ?>">
    <input type="text" name="username" value="<?= e($user['email']) ?>" autocomplete="username" hidden>
    <div class="field<?= field_error('password') ? ' has-error' : '' ?>">
        <label for="password">Nova senha</label>
        <input class="input" type="password" id="password" name="password" autocomplete="new-password" minlength="10" required autofocus>
        <?php if ($err = field_error('password')): ?><span class="error"><?= e($err) ?></span><?php else: ?><span class="help">Pelo menos 10 caracteres.</span><?php endif; ?>
    </div>
    <div class="field<?= field_error('password_confirmation') ? ' has-error' : '' ?>">
        <label for="password_confirmation">Repita a senha</label>
        <input class="input" type="password" id="password_confirmation" name="password_confirmation" autocomplete="new-password" required>
        <?php if ($err = field_error('password_confirmation')): ?><span class="error"><?= e($err) ?></span><?php endif; ?>
    </div>
    <button type="submit" class="btn btn-primary btn-block">Salvar senha</button>
</form>
