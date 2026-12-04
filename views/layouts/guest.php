<!doctype html>
<html lang="pt-BR">
<head>
<?= $this->partial('partials/head', ['title' => $title ?? '']) ?>
</head>
<body>
<div class="guest">
    <div class="guest-art" aria-hidden="true">
        <svg class="art" viewBox="0 0 480 640" preserveAspectRatio="xMaxYMin slice">
            <rect x="200" y="-16" width="208" height="380" rx="16" fill="#22385A"/>
            <path d="M304 120 A64 64 0 1 1 240 184" fill="none" stroke="#22C39A" stroke-width="16" stroke-linecap="round"/>
            <circle cx="304" cy="184" r="24" fill="#F3F5F8"/>
            <circle cx="256" cy="136" r="12" fill="#F5A524"/>
            <rect x="424" y="-16" width="96" height="220" rx="16" fill="#172840"/>
            <rect x="424" y="220" width="96" height="300" rx="16" fill="#22C39A"/>
            <path d="M448 504 A48 48 0 0 1 496 456" fill="none" stroke="#0F1B2D" stroke-width="4" stroke-linecap="round"/>
            <path d="M448 504 A72 72 0 0 1 520 432" fill="none" stroke="#0F1B2D" stroke-width="4" stroke-linecap="round"/>
        </svg>
        <div class="tagline">
            <h1>ERP</h1>
            <p>No ritmo certo do seu negócio. Comercial, faturamento, custos, equipe e agenda em um só lugar.</p>
        </div>
    </div>
    <div class="guest-panel">
        <main class="guest-box">
            <?= $this->partial('partials/flash') ?>
            <?= $content ?>
        </main>
    </div>
</div>
<script src="<?= e(asset('js/app.js')) ?>"></script>
</body>
</html>
