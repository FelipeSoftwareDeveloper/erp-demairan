<?php
/**
 * Ring indicator: the Demairan arc as a gauge. Pure SVG, no inline styles (works with the CSP).
 * The arc spans 270 degrees clockwise from the top; the Dawn dot marks an optional target.
 *
 * @var float $value 0..100, share of the full scale
 * @var string $label accessible name, e.g. "Margem de 38% do recebido, meta de 45%"
 * @var float|null $target 0..100, same scale as $value (omit for no dot)
 * @var string $size 'lg' (hero) or 'sm' (inline, next to a number)
 */
$value = max(0.0, min(100.0, (float) $value));
$size = $size ?? 'lg';
$stroke = $size === 'sm' ? 22 : 14;
$fill = round($value * 0.75, 2);
$dot = null;
if (isset($target) && $target !== null) {
    $t = max(0.0, min(100.0, (float) $target));
    $angle = deg2rad($t * 0.75 * 3.6);
    $dot = [round(100 + 80 * sin($angle), 1), round(100 - 80 * cos($angle), 1)];
}
?><svg class="ring ring-<?= e($size) ?>" viewBox="0 0 200 200" role="img" aria-label="<?= e($label) ?>">
    <circle class="ring-track" cx="100" cy="100" r="80" fill="none" stroke-width="<?= $stroke ?>" stroke-linecap="round" stroke-dasharray="75 25" pathLength="100" transform="rotate(-90 100 100)"/>
    <?php if ($fill > 0): ?>
        <circle class="ring-arc" cx="100" cy="100" r="80" fill="none" stroke-width="<?= $stroke ?>" stroke-linecap="round" stroke-dasharray="<?= $fill ?> 100" pathLength="100" transform="rotate(-90 100 100)"/>
    <?php endif; ?>
    <?php if ($dot): ?>
        <circle class="ring-goal" cx="<?= $dot[0] ?>" cy="<?= $dot[1] ?>" r="<?= $size === 'sm' ? 16 : 9 ?>"/>
    <?php endif; ?>
</svg>
