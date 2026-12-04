<?php
use App\Core\Session;

$message = Session::flashed('message');
$errors = Session::flashed('errors', []);
if ($message): ?>
<div class="alert alert-<?= e($message['type'] === 'danger' ? 'danger' : ($message['type'] === 'warning' ? 'warning' : 'success')) ?>" role="<?= $message['type'] === 'danger' ? 'alert' : 'status' ?>">
    <?= icon($message['type'] === 'danger' ? 'alert' : 'check') ?>
    <div>
        <?= e($message['text']) ?>
        <?php
        // Errors that are not tied to a visible field (e.g. line items) are listed here.
        $loose = array_filter($errors, static fn ($k) => str_contains((string) $k, '.') || $k === 'items' || $k === 'item', ARRAY_FILTER_USE_KEY);
        if ($loose && count($loose) > 1): ?>
            <ul class="alert-list">
                <?php foreach ($loose as $err): ?><li><?= e($err) ?></li><?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
    <button type="button" class="alert-close" data-dismiss aria-label="Fechar"><?= icon('x') ?></button>
</div>
<?php endif;
