<?php
/**
 * Generic list screen.
 * @var string $title @var string $singular @var string $basePath @var array $columns @var array $filters
 * @var array $activeFilters @var string $search @var array $page @var bool $canWrite @var callable $rowUrl
 */
?>
<div class="page-header">
    <div>
        <h1><?= e($title) ?></h1>
        <?php if ($description): ?><p><?= e($description) ?></p><?php endif; ?>
    </div>
    <?php if ($canWrite): ?>
        <div class="page-actions">
            <a class="btn btn-primary" href="<?= e($basePath) ?>/create"><?= icon('plus') ?> Novo <?= e(mb_strtolower($singular)) ?></a>
        </div>
    <?php endif; ?>
</div>

<form class="filters" method="get" role="search">
    <div class="search">
        <?= icon('search') ?>
        <label class="sr-only" for="q">Buscar</label>
        <input class="input" type="search" id="q" name="q" value="<?= e($search) ?>" placeholder="Buscar…">
    </div>
    <?php foreach ($filters as $key => $filter): ?>
        <label class="sr-only" for="filter_<?= e($key) ?>"><?= e($filter['label']) ?></label>
        <select class="select" id="filter_<?= e($key) ?>" name="<?= e($key) ?>" data-autosubmit>
            <option value=""><?= e($filter['label']) ?>: todos</option>
            <?php foreach ($filter['options'] as $value => $label): ?>
                <option value="<?= e($value) ?>"<?= selected($value, $activeFilters[$key] ?? '') ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    <?php endforeach; ?>
    <?php foreach ($toggles ?? [] as $key => [$label, $on]): ?>
        <label class="check">
            <input type="checkbox" name="<?= e($key) ?>" value="1"<?= checked($on) ?> data-autosubmit>
            <span><?= e($label) ?></span>
        </label>
    <?php endforeach; ?>
    <button class="btn btn-secondary" type="submit">Filtrar</button>
    <?php if ($search !== '' || $activeFilters || array_filter(array_column($toggles ?? [], 1))): ?>
        <a class="btn btn-ghost" href="<?= e($basePath) ?>">Limpar</a>
    <?php endif; ?>
</form>

<div class="card card-flush">
    <?php if (!$page['rows']): ?>
        <div class="empty">
            <strong>Nada por aqui ainda</strong>
            <?= $search !== '' || $activeFilters ? 'Nenhum resultado para os filtros escolhidos.' : 'Quando você cadastrar, os registros aparecem aqui.' ?>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table table-stack">
                <thead>
                <tr>
                    <?php foreach ($columns as $name => $col):
                        $fmt = $col[1] ?? 'text';
                        $isSorted = ($sort ?? '') === $name;
                        $ariaSort = $isSorted ? ($sortDir === 'desc' ? 'descending' : 'ascending') : null;
                        $nextDir = $isSorted && $sortDir === 'asc' ? 'desc' : 'asc'; ?>
                        <th class="<?= in_array($fmt, ['money', 'stock'], true) ? 'right' : '' ?>"<?= $ariaSort ? ' aria-sort="' . $ariaSort . '"' : '' ?>>
                            <?php if ($fmt !== 'stock'): ?>
                                <a class="sort" href="?<?= e(http_build_query(array_merge($_GET, ['sort' => $name, 'dir' => $nextDir, 'page' => null]))) ?>"><?= e($col[0]) ?><?php if ($isSorted): ?><span class="sort-mark" aria-hidden="true"><?= $sortDir === 'desc' ? '▼' : '▲' ?></span><?php endif; ?></a>
                            <?php else: ?>
                                <?= e($col[0]) ?>
                            <?php endif; ?>
                        </th>
                    <?php endforeach; ?>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($page['rows'] as $row): ?>
                    <tr>
                        <?php foreach ($columns as $name => $col):
                            $fmt = $col[1] ?? 'text';
                            $value = $row[$name] ?? null; ?>
                            <td class="<?= in_array($fmt, ['money', 'stock'], true) ? 'right num' : '' ?>">
                                <?php if ($fmt === 'link'): ?>
                                    <a class="table-link" href="<?= e($rowUrl($row)) ?>"><?= e($value) ?></a>
                                <?php elseif ($fmt === 'money'): ?>
                                    <?= e(money($value)) ?>
                                <?php elseif ($fmt === 'date'): ?>
                                    <span class="nowrap"><?= e(date_br($value)) ?></span>
                                <?php elseif ($fmt === 'bool'): ?>
                                    <?= (int) $value ? '<span class="badge badge-success">Sim</span>' : '<span class="badge badge-muted">Não</span>' ?>
                                <?php elseif ($fmt === 'stock'): ?>
                                    <?php if ((int) $row['track_stock']): ?>
                                        <?php if ((float) $row['stock_qty'] <= (float) $row['min_stock']): ?><span class="dot dot-dawn" title="Abaixo do mínimo"></span><?php endif; ?>
                                        <?= e(num($row['stock_qty'], 0)) ?>
                                    <?php else: ?><span class="muted">—</span><?php endif; ?>
                                <?php elseif (str_starts_with($fmt, 'badge:')): ?>
                                    <?= badge(substr($fmt, 6), $value) ?>
                                <?php elseif (str_starts_with($fmt, 'label:')): ?>
                                    <?= e(label(substr($fmt, 6), $value)) ?>
                                <?php else: ?>
                                    <?= $value === null || $value === '' ? '<span class="muted">—</span>' : e($value) ?>
                                <?php endif; ?>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= $this->partial('partials/pagination', ['page' => $page]) ?>
    <?php endif; ?>
</div>
