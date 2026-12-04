<?php
/** @var string $title @var string $plural @var string $basePath @var array $fields @var array $values @var array|null $row */
$action = $row ? $basePath . '/' . $row['id'] : $basePath;
?>
<div class="page-header">
    <div>
        <a class="backlink" href="<?= e($basePath) ?>"><?= icon('arrow-left', ) ?> <?= e($plural) ?></a>
        <h1><?= e($title) ?></h1>
    </div>
</div>

<?php if (!empty($notice)): ?>
    <div class="alert alert-info" role="note"><?= icon('info') ?> <span><?= e($notice) ?></span></div>
<?php endif; ?>

<form method="post" action="<?= e($action) ?>" class="card" novalidate>
    <?= csrf_field() ?>
    <div class="form-grid">
        <?php foreach ($fields as $field): ?>
            <?= $this->partial('partials/field', ['field' => $field, 'value' => $values[$field['name']] ?? null]) ?>
        <?php endforeach; ?>
    </div>
    <div class="form-actions">
        <a class="btn btn-secondary" href="<?= e($basePath) ?>">Cancelar</a>
        <button class="btn btn-primary" type="submit"><?= icon('check') ?> Salvar</button>
    </div>
</form>

<?php if ($row): ?>
    <form method="post" action="<?= e($basePath . '/' . $row['id'] . '/delete') ?>" class="mt-4" data-confirm="Excluir este registro? Esta ação não pode ser desfeita.">
        <?= csrf_field() ?>
        <button class="btn btn-danger" type="submit"><?= icon('trash') ?> Excluir</button>
    </form>
<?php endif; ?>
