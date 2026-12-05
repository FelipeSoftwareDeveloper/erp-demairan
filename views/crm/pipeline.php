<?php
use App\Support\Labels;

/** @var array $columns stage => [items, total] */
?>
<div class="page-header">
    <div>
        <h1>Funil comercial</h1>
        <p>Leads e clientes em negociação, por etapa. Mova um card quando a conversa avançar.</p>
    </div>
    <div class="page-actions">
        <a class="btn btn-primary" href="/crm/contacts/create?type=lead"><?= icon('plus') ?> Novo lead</a>
    </div>
</div>

<div class="board">
    <?php foreach ($columns as $stage => $col): ?>
        <section class="board-col" aria-label="<?= e(label('funnel_stage', $stage)) ?>">
            <div class="board-col-head">
                <h3><?= e(label('funnel_stage', $stage)) ?> <span class="muted">· <?= count($col['items']) ?></span></h3>
                <span class="caption muted num"><?= e(money($col['total'])) ?></span>
            </div>
            <?php if (!$col['items']): ?>
                <p class="caption muted">Vazio</p>
            <?php endif; ?>
            <?php foreach ($col['items'] as $item): ?>
                <article class="board-card">
                    <a class="table-link" href="/crm/contacts/<?= (int) $item['id'] ?>"><?= e($item['trade_name'] ?: $item['name']) ?></a>
                    <div class="spread caption muted mt-2">
                        <span><?= e($item['owner_name'] ?: 'Sem responsável') ?></span>
                        <?php if ($item['expected_value']): ?><span class="num"><?= e(money($item['expected_value'])) ?></span><?php endif; ?>
                    </div>
                    <?php if (($item['source'] ?? null) === 'crm'): ?>
                        <div class="mt-2"><?= badge('contact_source', 'crm') ?></div>
                    <?php else: ?>
                    <form method="post" action="/crm/contacts/<?= (int) $item['id'] ?>/stage">
                        <?= csrf_field() ?>
                        <label class="sr-only" for="stage_<?= (int) $item['id'] ?>">Mover para</label>
                        <select class="select" id="stage_<?= (int) $item['id'] ?>" name="stage" data-autosubmit>
                            <?php foreach (Labels::options('funnel_stage') as $k => $l): ?>
                                <option value="<?= e($k) ?>"<?= selected($k, $stage) ?>><?= $k === $stage ? e($l) : 'Mover para ' . e(mb_strtolower($l)) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <noscript><button class="btn btn-secondary btn-sm mt-2" type="submit">Mover</button></noscript>
                    </form>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        </section>
    <?php endforeach; ?>
</div>
