<?php
/** Horizontal meter in SVG (no inline styles). @var float $value 0..100+ @var string $tone ok|warning|danger|ink */
$pct = max(0.0, min(100.0, (float) $value));
$class = match ($tone ?? 'ok') {
    'warning' => 'fill fill-warning',
    'danger' => 'fill fill-danger',
    'ink' => 'fill fill-ink',
    default => 'fill',
};
?><svg class="meter" viewBox="0 0 100 8" preserveAspectRatio="none" aria-hidden="true"><rect class="track" width="100" height="8" rx="4"/><rect class="<?= $class ?>" width="<?= round($pct, 2) ?>" height="8" rx="4"/></svg>
