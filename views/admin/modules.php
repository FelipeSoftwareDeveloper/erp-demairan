<?php /** @var array<string, \App\Core\Module> $modules @var \App\Core\ModuleRegistry $registry */ ?>
<div class="page-header">
    <div>
        <h1>Módulos</h1>
        <p>Ligue só o que esta instância usa. Os dados ficam guardados quando um módulo é desligado e voltam ao ligar de novo.</p>
    </div>
</div>

<section class="card">
    <?php foreach ($modules as $key => $module):
        $on = $registry->enabled($key);
        $forced = $registry->isForcedOff($key);
        $deps = array_map(fn ($d) => $registry->get($d)?->name() ?? $d, $module->dependsOn()); ?>
        <div class="module-row<?= $on ? ' on' : '' ?>">
            <div class="module-icon"><?= icon($module->icon()) ?></div>
            <div class="module-body">
                <div class="row">
                    <h3><?= e($module->name()) ?></h3>
                    <?php if ($module->isCore()): ?>
                        <span class="badge badge-info">Essencial</span>
                    <?php elseif ($forced): ?>
                        <span class="badge badge-muted">Desligado no servidor</span>
                    <?php else: ?>
                        <?= $on ? '<span class="badge badge-success">Ligado</span>' : '<span class="badge badge-neutral">Desligado</span>' ?>
                    <?php endif; ?>
                </div>
                <p><?= e($module->description()) ?></p>
                <?php if ($deps): ?><p class="caption">Depende de: <?= e(implode(', ', $deps)) ?></p><?php endif; ?>
            </div>
            <?php if (!$module->isCore() && !$forced): ?>
                <form method="post" action="/admin/modules/<?= e($key) ?>"<?= $on ? ' data-confirm="Desligar ' . e($module->name()) . '? O menu e as telas somem para todos até ligar de novo."' : '' ?>>
                    <?= csrf_field() ?>
                    <input type="hidden" name="enabled" value="<?= $on ? '0' : '1' ?>">
                    <button class="btn <?= $on ? 'btn-secondary' : 'btn-primary' ?> btn-sm" type="submit"><?= $on ? 'Desligar' : 'Ligar' ?></button>
                </form>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</section>
