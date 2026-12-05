<?php
/**
 * Grouped bar chart: received revenue vs costs per month. Pure SVG, no script, works with the CSP.
 * @var list<array{label: string, revenue: float, costs: float}> $series
 */
$width = 640;
$height = 240;
$padLeft = 56;
$padBottom = 28;
$padTop = 8;
$plotH = $height - $padBottom - $padTop;
$plotW = $width - $padLeft - 8;
$max = 0.0;
foreach ($series as $s) {
    $max = max($max, $s['revenue'], $s['costs']);
}
// Round the scale to a friendly number.
$step = $max > 0 ? 10 ** floor(log10($max)) : 1;
$top = $max > 0 ? ceil($max / $step) * $step : 1;
if ($top / $step < 3) {
    $step /= 2;
}
$n = max(1, count($series));
$groupW = $plotW / $n;
$barW = min(22, $groupW * 0.32);
$short = static fn (float $v) => $v >= 1000000 ? num($v / 1000000, 1) . ' mi' : ($v >= 1000 ? num($v / 1000, 0) . ' mil' : num($v, 0));
?>
<svg class="chart" viewBox="0 0 <?= $width ?> <?= $height ?>" role="img" aria-label="Receita recebida e custos por mês">
    <?php for ($v = 0; $v <= $top + 0.001; $v += $step):
        $y = $padTop + $plotH - ($v / $top) * $plotH; ?>
        <line class="grid-line" x1="<?= $padLeft ?>" x2="<?= $width - 8 ?>" y1="<?= round($y, 1) ?>" y2="<?= round($y, 1) ?>"/>
        <text x="<?= $padLeft - 8 ?>" y="<?= round($y + 4, 1) ?>" text-anchor="end"><?= e($short($v)) ?></text>
    <?php endfor; ?>
    <line class="axis" x1="<?= $padLeft ?>" x2="<?= $width - 8 ?>" y1="<?= $padTop + $plotH ?>" y2="<?= $padTop + $plotH ?>"/>
    <?php foreach ($series as $i => $s):
        $cx = $padLeft + $groupW * $i + $groupW / 2;
        $hr = $top > 0 ? ($s['revenue'] / $top) * $plotH : 0;
        $hc = $top > 0 ? ($s['costs'] / $top) * $plotH : 0; ?>
        <g>
            <title><?= e($s['label'] . ': receita ' . money($s['revenue']) . ' · custos ' . money($s['costs'])) ?></title>
            <rect class="bar-revenue" x="<?= round($cx - $barW - 1, 1) ?>" y="<?= round($padTop + $plotH - $hr, 1) ?>" width="<?= round($barW, 1) ?>" height="<?= round($hr, 1) ?>" rx="3"/>
            <rect class="bar-cost" x="<?= round($cx + 1, 1) ?>" y="<?= round($padTop + $plotH - $hc, 1) ?>" width="<?= round($barW, 1) ?>" height="<?= round($hc, 1) ?>" rx="3"/>
            <text x="<?= round($cx, 1) ?>" y="<?= $height - 8 ?>" text-anchor="middle"><?= e($s['label']) ?></text>
        </g>
    <?php endforeach; ?>
</svg>
<table class="sr-only">
    <caption>Receita recebida e custos por mês</caption>
    <thead><tr><th scope="col">Mês</th><th scope="col">Receita recebida</th><th scope="col">Custos</th></tr></thead>
    <tbody>
        <?php foreach ($series as $s): ?>
            <tr><th scope="row"><?= e($s['label']) ?></th><td><?= e(money($s['revenue'])) ?></td><td><?= e(money($s['costs'])) ?></td></tr>
        <?php endforeach; ?>
    </tbody>
</table>
<div class="legend mt-2">
    <span><i class="swatch swatch-revenue"></i> Receita recebida</span>
    <span><i class="swatch swatch-cost"></i> Custos</span>
</div>
