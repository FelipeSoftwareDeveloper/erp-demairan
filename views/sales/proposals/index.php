<?php
use App\Support\Labels;

/** @var array $page @var string $q @var string $status @var array $totals */
?>
<div class="page-header">
    <div>
        <h1>Propostas</h1>
        <p>Escopo de software, licenças e assinaturas, implantação, horas de desenvolvimento e suporte.</p>
    </div>
    <div class="page-actions">
        <a class="btn btn-primary" href="/sales/proposals/create"><?= icon('plus') ?> Nova proposta</a>
    </div>
</div>

<div class="grid grid-3 mb-4">
    <div class="kpi"><div class="kpi-label">Rascunhos</div><div class="kpi-value"><?= e(money($totals['draft'] ?? 0)) ?></div></div>
    <div class="kpi"><div class="kpi-label">Enviadas, aguardando cliente</div><div class="kpi-value"><?= e(money($totals['sent'] ?? 0)) ?></div></div>
    <div class="kpi kpi-accent"><div class="kpi-label">Aprovadas, prontas para virar pedido</div><div class="kpi-value"><?= e(money($totals['approved'] ?? 0)) ?></div></div>
</div>

<form class="filters" method="get" role="search">
    <div class="search">
        <?= icon('search') ?>
        <label class="sr-only" for="q">Buscar</label>
        <input class="input" type="search" id="q" name="q" value="<?= e($q) ?>" placeholder="Número, título ou cliente">
    </div>
    <label class="sr-only" for="status">Status</label>
    <select class="select" id="status" name="status" data-autosubmit>
        <option value="">Status: todos</option>
        <?php foreach (Labels::options('proposal_status') as $k => $l): ?>
            <option value="<?= e($k) ?>"<?= selected($k, $status) ?>><?= e($l) ?></option>
        <?php endforeach; ?>
    </select>
    <button class="btn btn-secondary" type="submit">Filtrar</button>
</form>

<section class="card card-flush">
    <?php if (!$page['rows']): ?>
        <div class="empty"><strong>Nenhuma proposta</strong>Crie a primeira a partir de um lead ou cliente.</div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table table-stack">
                <thead><tr><th>Proposta</th><th>Cliente</th><th>Status</th><th>Validade</th><th>Responsável</th><th class="right">Total</th></tr></thead>
                <tbody>
                <?php foreach ($page['rows'] as $p):
                    $expired = in_array($p['status'], ['draft', 'sent'], true) && $p['valid_until'] && $p['valid_until'] < today(); ?>
                    <tr>
                        <td><a class="table-link" href="/sales/proposals/<?= (int) $p['id'] ?>"><?= e($p['title']) ?></a><span class="cell-sub"><?= e($p['number']) ?></span></td>
                        <td><?= e($p['contact_name']) ?></td>
                        <td><?= badge('proposal_status', $p['status']) ?></td>
                        <td class="nowrap"><?= e(date_br($p['valid_until'])) ?><?php if ($expired): ?> <span class="badge badge-warning">Vencida</span><?php endif; ?></td>
                        <td><?= e($p['owner_name'] ?? '—') ?></td>
                        <td class="right num"><?= e(money($p['total'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= $this->partial('partials/pagination', ['page' => $page]) ?>
    <?php endif; ?>
</section>
