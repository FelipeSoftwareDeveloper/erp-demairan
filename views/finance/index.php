<?php
/**
 * @var string $period @var string $periodLabel @var string $from @var string $to @var array $summary @var array $monthly
 * @var array $byCategory @var array $byProject @var array $byClient @var int $payrollBooked @var string $currentMonth
 */
$s = $summary;
$periods = ['month' => 'Este mês', 'last_month' => 'Mês passado', 'quarter' => 'Últimos 3 meses', 'year' => 'Este ano', 'custom' => 'Período…'];
$catTotal = array_sum($byCategory) ?: 1;
?>
<div class="page-header">
    <div>
        <h1>Visão financeira</h1>
        <p>Receita recebida contra custos registrados, com margem por projeto e por cliente. <?= e($periodLabel) ?>.</p>
    </div>
    <div class="page-actions">
        <a class="btn btn-secondary" href="/finance/costs"><?= icon('chart') ?> Custos</a>
        <a class="btn btn-primary" href="/finance/costs/create"><?= icon('plus') ?> Lançar custo</a>
    </div>
</div>

<form class="filters" method="get">
    <label class="sr-only" for="period">Período</label>
    <select class="select" id="period" name="period">
        <?php foreach ($periods as $k => $l): ?>
            <option value="<?= e($k) ?>"<?= selected($k, $period) ?>><?= e($l) ?></option>
        <?php endforeach; ?>
    </select>
    <input class="input" type="date" name="from" value="<?= e($period === 'custom' ? $from : '') ?>" aria-label="De">
    <input class="input" type="date" name="to" value="<?= e($period === 'custom' ? $to : '') ?>" aria-label="Até">
    <button class="btn btn-secondary" type="submit">Aplicar</button>
</form>

<?php if ($payrollBooked === 0): ?>
    <div class="alert alert-warning">
        <?= icon('clock') ?>
        <div>A folha de <?= e(MONTHS_PT[(int) date('n')]) ?> ainda não foi lançada nos custos.</div>
        <form method="post" action="/finance/payroll" class="inline-form" data-confirm="Lançar a folha do mês com o custo mensal de cada colaborador ativo?">
            <?= csrf_field() ?>
            <input type="hidden" name="month" value="<?= e($currentMonth) ?>">
            <button class="btn btn-dark btn-sm" type="submit">Lançar folha do mês</button>
        </form>
    </div>
<?php endif; ?>

<div class="grid grid-4">
    <div class="kpi kpi-accent">
        <div class="kpi-label">Receita recebida</div>
        <div class="kpi-value"><?= e(money($s['received'])) ?></div>
        <div class="kpi-note">Faturado no período: <?= e(money($s['invoiced'])) ?></div>
    </div>
    <div class="kpi">
        <div class="kpi-label">Custos</div>
        <div class="kpi-value"><?= e(money($s['costs'])) ?></div>
        <div class="kpi-note">Diretos <?= e(money($s['direct'])) ?> · indiretos <?= e(money($s['indirect'])) ?></div>
    </div>
    <div class="kpi">
        <div class="kpi-label">Margem</div>
        <div class="kpi-value <?= $s['margin'] < 0 ? 'danger-text' : 'success-text' ?>"><?= e(money($s['margin'])) ?></div>
        <div class="kpi-note"><?= $s['margin_pct'] === null ? 'Sem receita no período' : e(pct($s['margin_pct'])) . ' sobre o recebido' ?></div>
    </div>
    <div class="kpi">
        <div class="kpi-label">A receber (hoje)</div>
        <div class="kpi-value"><?= e(money($s['receivable'])) ?></div>
        <div class="kpi-note">Faturas pendentes, parciais e atrasadas</div>
    </div>
</div>

<div class="grid grid-main mt-6">
    <section class="card">
        <div class="card-header"><h3>Últimos 12 meses</h3></div>
        <?= $this->partial('partials/chart_bars', ['series' => $monthly]) ?>
    </section>

    <section class="card">
        <div class="card-header"><h3>Custos por categoria</h3></div>
        <?php if (!$byCategory): ?>
            <p class="muted small mb-0">Nenhum custo no período.</p>
        <?php else: ?>
            <ul class="list">
                <?php foreach ($byCategory as $cat => $total): ?>
                    <li>
                        <div class="list-main w-full">
                            <div class="spread small"><span><?= e(label('cost_category', $cat)) ?></span><span class="num"><?= e(money($total)) ?></span></div>
                            <?= $this->partial('partials/meter', ['value' => $total / $catTotal * 100, 'tone' => 'ink']) ?>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
</div>

<section class="card card-flush mt-6">
    <div class="card-header">
        <h3>Margem por projeto / centro de custo</h3>
        <a class="btn btn-ghost btn-sm" href="/finance/projects">Gerenciar projetos</a>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Projeto</th><th>Status</th><th class="right">Recebido</th><th class="right">Custos</th><th class="right">Margem</th><th>Orçamento consumido (total)</th></tr></thead>
            <tbody>
            <?php foreach ($byProject as $p): ?>
                <tr>
                    <td><a class="table-link" href="/finance/costs?project_id=<?= (int) $p['id'] ?>"><?= e($p['name']) ?></a><span class="cell-sub"><?= e($p['code'] . ($p['client_name'] ? ' · ' . $p['client_name'] : ' · produto próprio')) ?></span></td>
                    <td><?= badge('project_status', $p['status']) ?></td>
                    <td class="right num"><?= e(money($p['revenue'])) ?></td>
                    <td class="right num"><?= e(money($p['costs'])) ?></td>
                    <td class="right num <?= $p['margin'] < 0 ? 'danger-text' : '' ?>"><?= e(money($p['margin'])) ?></td>
                    <td>
                        <?php if ($p['budget_used'] === null): ?>
                            <span class="muted caption">Sem orçamento</span>
                        <?php else: ?>
                            <span class="caption muted num"><?= e(pct($p['budget_used'])) ?> de <?= e(money($p['budget'])) ?></span>
                            <?= $this->partial('partials/meter', ['value' => $p['budget_used'], 'tone' => $p['budget_used'] > 100 ? 'danger' : ($p['budget_used'] > 80 ? 'warning' : 'ok')]) ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="card card-flush mt-6">
    <div class="card-header"><h3>Receita e custos diretos por cliente</h3></div>
    <?php if (!$byClient): ?>
        <div class="empty">Sem movimento no período.</div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Cliente</th><th class="right">Recebido</th><th class="right">Custos diretos</th><th class="right">Margem</th></tr></thead>
                <tbody>
                <?php foreach ($byClient as $c): ?>
                    <tr>
                        <td><a class="table-link" href="/crm/contacts/<?= (int) $c['id'] ?>"><?= e($c['name']) ?></a></td>
                        <td class="right num"><?= e(money($c['revenue'])) ?></td>
                        <td class="right num"><?= e(money($c['costs'])) ?></td>
                        <td class="right num <?= $c['margin'] < 0 ? 'danger-text' : '' ?>"><?= e(money($c['margin'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
