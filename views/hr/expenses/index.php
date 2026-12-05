<?php
use App\Support\Labels;

/** @var array $page @var string $status @var string $scope @var bool $seesAll */
?>
<div class="page-header">
    <div>
        <h1>Reembolsos</h1>
        <p>Relatórios de despesas com comprovantes. Aprovados viram custo no projeto escolhido.</p>
    </div>
    <div class="page-actions">
        <a class="btn btn-primary" href="/hr/expenses/create"><?= icon('plus') ?> Novo relatório</a>
    </div>
</div>

<form class="filters" method="get">
    <?php if ($seesAll): ?>
        <label class="sr-only" for="scope">Mostrar</label>
        <select class="select" id="scope" name="scope" data-autosubmit>
            <option value="">Toda a equipe</option>
            <option value="mine"<?= selected('mine', $scope) ?>>Só os meus</option>
        </select>
    <?php endif; ?>
    <label class="sr-only" for="status">Status</label>
    <select class="select" id="status" name="status" data-autosubmit>
        <option value="">Status: todos</option>
        <?php foreach (Labels::options('expense_status') as $k => $l): ?>
            <option value="<?= e($k) ?>"<?= selected($k, $status) ?>><?= e($l) ?></option>
        <?php endforeach; ?>
    </select>
    <noscript><button class="btn btn-secondary" type="submit">Filtrar</button></noscript>
</form>

<section class="card card-flush">
    <?php if (!$page['rows']): ?>
        <div class="empty"><strong>Nenhum relatório</strong>Junte as despesas de uma viagem ou compra e envie para aprovação.</div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table table-stack">
                <thead><tr><th>Relatório</th><th>Colaborador</th><th>Projeto</th><th>Status</th><th class="right">Total</th></tr></thead>
                <tbody>
                <?php foreach ($page['rows'] as $r): ?>
                    <tr>
                        <td><a class="table-link" href="/hr/expenses/<?= (int) $r['id'] ?>"><?= e($r['title']) ?></a><span class="cell-sub"><?= (int) $r['items_count'] ?> despesa(s)<?= $r['submitted_at'] ? ' · enviado em ' . e(date_br($r['submitted_at'])) : '' ?></span></td>
                        <td><?= e($r['user_name']) ?></td>
                        <td><?= e($r['project_code'] ?? '—') ?></td>
                        <td><?= badge('expense_status', $r['status']) ?></td>
                        <td class="right num"><?= e(money($r['total'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= $this->partial('partials/pagination', ['page' => $page]) ?>
    <?php endif; ?>
</section>
