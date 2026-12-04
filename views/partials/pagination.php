<?php
/** @var array $page result of Database::paginate */
if ($page['total'] === 0) {
    return;
}
$query = $_GET;
$from = ($page['page'] - 1) * $page['per'] + 1;
$to = min($page['total'], $page['page'] * $page['per']);
$link = static function (int $n) use ($query): string {
    $query['page'] = $n;
    return '?' . http_build_query($query);
};
?>
<div class="pagination">
    <span><?= num($from) ?>–<?= num($to) ?> de <?= num($page['total']) ?></span>
    <?php if ($page['pages'] > 1): ?>
        <div class="row">
            <?php if ($page['page'] > 1): ?>
                <a class="btn btn-secondary btn-sm" href="<?= e($link($page['page'] - 1)) ?>" aria-label="Página anterior"><?= icon('chevron-left') ?></a>
            <?php endif; ?>
            <span>Página <?= $page['page'] ?> de <?= $page['pages'] ?></span>
            <?php if ($page['page'] < $page['pages']): ?>
                <a class="btn btn-secondary btn-sm" href="<?= e($link($page['page'] + 1)) ?>" aria-label="Próxima página"><?= icon('chevron-right') ?></a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>
