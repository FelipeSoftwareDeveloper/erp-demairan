<a class="brand" href="/login" aria-label="ERP">
    <?= $this->partial('partials/logo') ?>
    <span class="brand-name">ERP</span>
</a>
<h2>Entrar</h2>
<p class="muted small">Use o e-mail e a senha da sua conta.</p>
<form method="post" action="/login" class="stack-sm" novalidate>
    <?= csrf_field() ?>
    <div class="field">
        <label for="email">E-mail</label>
        <input class="input" type="email" id="email" name="email" value="<?= e(old('email')) ?>" autocomplete="username" required autofocus>
    </div>
    <div class="field">
        <label for="password">Senha</label>
        <input class="input" type="password" id="password" name="password" autocomplete="current-password" required>
    </div>
    <button type="submit" class="btn btn-primary btn-block">Entrar</button>
</form>
