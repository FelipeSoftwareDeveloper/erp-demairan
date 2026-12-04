<?php
use App\Support\Labels;

/** @var DateTimeImmutable $month @var array $weeks @var array $byDay @var string $kind @var array $upcoming @var string $prev @var string $next */
$today = today();
$monthKey = $month->format('Y-m');
$weekdayNames = ['Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb', 'Dom'];
$maxPerDay = 3;
?>
<div class="page-header">
    <div>
        <span class="eyebrow">Agenda compartilhada</span>
        <h1><?= e(ucfirst(MONTHS_PT[(int) $month->format('n')]) . ' de ' . $month->format('Y')) ?></h1>
    </div>
    <div class="page-actions">
        <a class="btn btn-secondary" href="<?= e(url('/calendar', ['month' => $prev, 'kind' => $kind])) ?>" aria-label="Mês anterior"><?= icon('chevron-left') ?></a>
        <a class="btn btn-secondary" href="<?= e(url('/calendar', ['kind' => $kind])) ?>">Hoje</a>
        <a class="btn btn-secondary" href="<?= e(url('/calendar', ['month' => $next, 'kind' => $kind])) ?>" aria-label="Próximo mês"><?= icon('chevron-right') ?></a>
        <a class="btn btn-primary" href="/calendar/events/create"><?= icon('plus') ?> Novo evento</a>
    </div>
</div>

<form class="filters" method="get">
    <input type="hidden" name="month" value="<?= e($monthKey) ?>">
    <label class="sr-only" for="kind">Tipo</label>
    <select class="select" id="kind" name="kind" data-autosubmit>
        <option value="">Todos os tipos</option>
        <?php foreach (Labels::options('event_kind') as $k => $l): ?>
            <option value="<?= e($k) ?>"<?= selected($k, $kind) ?>><?= e($l) ?></option>
        <?php endforeach; ?>
        <?php if (module_on('sales')): ?><option value="due"<?= selected('due', $kind) ?>>Vencimentos de faturas</option><?php endif; ?>
    </select>
    <noscript><button class="btn btn-secondary" type="submit">Filtrar</button></noscript>
    <div class="legend">
        <span><i class="swatch cal-swatch ev-meeting"></i> Reunião</span>
        <span><i class="swatch cal-swatch ev-delivery"></i> Entrega / marco</span>
        <span><i class="swatch cal-swatch ev-deploy"></i> Deploy</span>
        <span><i class="swatch cal-swatch ev-absence"></i> Ausência</span>
        <?php if (module_on('sales')): ?><span><i class="swatch cal-swatch ev-due"></i> Vencimento</span><?php endif; ?>
    </div>
</form>

<div class="grid grid-main">
    <section class="card card-flush">
        <div class="table-wrap">
            <table class="cal">
                <thead><tr><?php foreach ($weekdayNames as $w): ?><th scope="col"><?= $w ?></th><?php endforeach; ?></tr></thead>
                <tbody>
                <?php foreach ($weeks as $week): ?>
                    <tr>
                        <?php foreach ($week as $day):
                            $key = $day->format('Y-m-d');
                            $events = $byDay[$key] ?? [];
                            $classes = trim(($day->format('Y-m') !== $monthKey ? 'out ' : '') . ($key === $today ? 'today' : '')); ?>
                            <td class="<?= $classes ?>">
                                <div class="cal-day">
                                    <span class="cal-day-num"><?= (int) $day->format('j') ?></span>
                                    <a href="/calendar/events/create?date=<?= $key ?>" aria-label="Novo evento em <?= e(date_br($key)) ?>"><?= icon('plus', ) ?></a>
                                </div>
                                <?php foreach (array_slice($events, 0, $maxPerDay) as $ev):
                                    $href = $ev['url'] ?? ($ev['id'] && empty($ev['leave_request_id']) ? '/calendar/events/' . $ev['id'] . '/edit' : '/hr/leaves');
                                    $time = (int) $ev['all_day'] ? '' : substr((string) $ev['starts_at'], 11, 5) . ' '; ?>
                                    <a class="cal-event ev-<?= e($ev['kind']) ?>" href="<?= e($href) ?>" title="<?= e($time . $ev['title']) ?>"><?= e($time . $ev['title']) ?></a>
                                <?php endforeach; ?>
                                <?php if (count($events) > $maxPerDay): ?>
                                    <span class="cal-more">+<?= count($events) - $maxPerDay ?> mais</span>
                                <?php endif; ?>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="card">
        <div class="card-header"><h3>Próximos eventos</h3></div>
        <?php if (!$upcoming): ?>
            <p class="muted small mb-0">Nada agendado.</p>
        <?php else: ?>
            <ul class="list">
                <?php foreach ($upcoming as $ev): ?>
                    <li>
                        <div class="list-main">
                            <div class="list-title"><?= e($ev['title']) ?></div>
                            <div class="caption muted"><?= e((int) $ev['all_day']
                                ? date_br($ev['starts_at']) . (substr($ev['starts_at'], 0, 10) !== substr($ev['ends_at'], 0, 10) ? ' a ' . date_br($ev['ends_at']) : '') . ' · dia todo'
                                : datetime_br($ev['starts_at']) . ' – ' . substr((string) $ev['ends_at'], 11, 5)) ?><?= $ev['location'] ? ' · ' . e($ev['location']) : '' ?></div>
                        </div>
                        <?= badge('event_kind', $ev['kind']) ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
</div>
