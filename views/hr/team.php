<?php
/** @var array $users @var array $days @var array $grid @var int $awayToday @var string $prev @var string $next */
$today = today();
$weekdays = ['', 'S', 'T', 'Q', 'Q', 'S', 'S', 'D'];
?>
<div class="page-header">
    <div>
        <h1>Disponibilidade da equipe</h1>
        <p>Próximas 3 semanas. <?= $awayToday ?> pessoa(s) ausente(s) hoje.</p>
    </div>
    <div class="page-actions">
        <a class="btn btn-secondary" href="/hr/team?from=<?= e($prev) ?>" aria-label="Semanas anteriores"><?= icon('chevron-left') ?></a>
        <a class="btn btn-secondary" href="/hr/team">Hoje</a>
        <a class="btn btn-secondary" href="/hr/team?from=<?= e($next) ?>" aria-label="Próximas semanas"><?= icon('chevron-right') ?></a>
    </div>
</div>

<section class="card">
    <div class="table-wrap">
        <table class="avail">
            <thead>
            <tr>
                <th class="person"><span class="sr-only">Pessoa</span></th>
                <?php foreach ($days as $d):
                    $weekend = (int) $d->format('N') >= 6; ?>
                    <th class="day-head<?= $weekend ? ' weekend' : '' ?><?= $d->format('Y-m-d') === $today ? ' today' : '' ?>" scope="col">
                        <?= $weekdays[(int) $d->format('N')] ?><br><?= $d->format('d') ?>
                    </th>
                <?php endforeach; ?>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($users as $u): ?>
                <tr>
                    <th class="person" scope="row"><?= e($u['name']) ?><span class="cell-sub"><?= e($u['department'] ?? '') ?></span></th>
                    <?php foreach ($days as $d):
                        $key = $d->format('Y-m-d');
                        $cell = $grid[$u['id']][$key] ?? null;
                        $weekend = (int) $d->format('N') >= 6;
                        $class = $cell ? $cell['status'] : ($weekend ? 'weekend' : '');
                        $tip = $cell ? label('leave_type', $cell['type']) . ($cell['status'] === 'pending' ? ' (aguardando aprovação)' : '') : 'Disponível'; ?>
                        <td><div class="cell <?= e($class) ?>" title="<?= e($u['name'] . ' · ' . date_br($key) . ' · ' . $tip) ?>"><span class="sr-only"><?= e($tip) ?></span></div></td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="legend mt-4">
        <span><i class="swatch" data-legend="approved"></i> Ausência aprovada</span>
        <span><i class="swatch" data-legend="pending"></i> Aguardando aprovação</span>
        <span><i class="swatch" data-legend="free"></i> Disponível</span>
    </div>
</section>
