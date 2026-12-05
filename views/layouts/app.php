<?php
use App\Core\App;
use App\Support\Labels;

$app = App::get();
$user = $app->auth->user();
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

// Longest nav URL that prefixes the current path wins the "active" state.
$activeUrl = '/';
foreach ($app->modules->enabledModules() as $m) {
    foreach ($m->nav() as $item) {
        $u = $item['url'];
        if (($u === $path || ($u !== '/' && str_starts_with($path, $u . '/')) || $u === $path) && strlen($u) > strlen($activeUrl)) {
            $activeUrl = $u;
        }
    }
}
?><!doctype html>
<html lang="pt-BR">
<head>
<?= $this->partial('partials/head', ['title' => $title ?? '']) ?>
</head>
<body>
<a class="skip-link" href="#content">Pular para o conteúdo</a>
<div class="shell">
    <aside class="sidebar" id="sidebar" aria-label="Menu principal">
        <a class="brand" href="/" aria-label="ERP, página inicial">
            <?= $this->partial('partials/logo', ['negative' => true]) ?>
            <span class="brand-name">ERP</span>
        </a>
        <nav class="nav">
            <?php foreach ($app->modules->enabledModules() as $module):
                $items = array_filter($module->nav(), static fn ($i) => !isset($i['can']) || $app->auth->can($i['can']));
                if (!$items) {
                    continue;
                } ?>
                <div class="nav-group">
                    <div class="nav-group-title"><?= icon($module->icon()) ?><span><?= e($module->name()) ?></span></div>
                    <?php foreach ($items as $item): ?>
                        <a class="nav-link<?= $item['url'] === $activeUrl ? ' active' : '' ?>" href="<?= e($item['url']) ?>"<?= $item['url'] === $activeUrl ? ' aria-current="page"' : '' ?>><?= e($item['label']) ?></a>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
        </nav>
        <div class="sidebar-footer">
            <div class="user-chip">
                <span class="avatar" aria-hidden="true"><?= e(initials($user['name'] ?? '')) ?></span>
                <div class="user-chip-text">
                    <div class="user-chip-name"><?= e($user['name'] ?? '') ?></div>
                    <div class="user-chip-role"><?= e(Labels::label('role', $user['role'] ?? null)) ?></div>
                </div>
                <div class="sidebar-actions">
                    <button type="button" class="icon-btn" data-theme-toggle aria-pressed="false" aria-label="Tema escuro" title="Tema escuro"><span class="i-moon"><?= icon('moon') ?></span><span class="i-sun"><?= icon('sun') ?></span></button>
                    <form method="post" action="/logout" class="inline-form">
                        <?= csrf_field() ?>
                        <button type="submit" class="icon-btn" aria-label="Sair" title="Sair"><?= icon('logout') ?></button>
                    </form>
                </div>
            </div>
        </div>
    </aside>
    <div class="scrim" aria-hidden="true"></div>

    <div class="main">
        <header class="topbar">
            <button type="button" class="icon-btn" data-nav-toggle aria-controls="sidebar" aria-expanded="false" aria-label="Abrir menu"><?= icon('menu') ?></button>
            <a class="brand brand-compact" href="/"><?= $this->partial('partials/logo', ['negative' => true]) ?><span class="brand-name">ERP</span></a>
            <button type="button" class="icon-btn" data-theme-toggle aria-pressed="false" aria-label="Tema escuro" title="Tema escuro"><span class="i-moon"><?= icon('moon') ?></span><span class="i-sun"><?= icon('sun') ?></span></button>
        </header>
        <main class="content" id="content" tabindex="-1">
            <?= $this->partial('partials/flash') ?>
            <?= $content ?>
        </main>
    </div>
</div>
<script src="<?= e(asset('js/app.js')) ?>"></script>
</body>
</html>
