<?php
/**
 * @var bool $enabled @var string $crmBaseUrl @var bool $syncLeads @var bool $hasCookie
 * @var ?string $workerLastRun @var ?string $reconcileSince @var ?string $lastInbound
 * @var list<array> $keys @var ?array $newKey @var array<string, int> $counts
 * @var list<array> $outboxFailures @var list<array> $inboxFailures @var list<array> $review @var list<array> $log
 */
$base = '/admin/integration';
$active = static fn (string $dir) => array_values(array_filter($keys, static fn ($k) => $k['direction'] === $dir && $k['status'] === 'active'));
$workerLate = $workerLastRun === null || strtotime($workerLastRun) < time() - 600;
?>
<div class="page-header">
    <div>
        <h1>Integração com o CRM</h1>
        <p>Clientes, leads e negócios ganhos vêm do CRM; catálogo, pedidos, faturas e pagamentos vão para ele.</p>
    </div>
    <div class="page-actions">
        <form method="post" action="<?= $base ?>/test" class="inline-form">
            <?= csrf_field() ?>
            <button class="btn btn-secondary" type="submit"><?= icon('plug') ?> Testar conexão</button>
        </form>
    </div>
</div>

<?php if ($newKey): ?>
    <div class="alert alert-warning" role="alert">
        <?= icon('alert') ?>
        <div>
            <strong>Copie agora: o segredo não aparece de novo.</strong>
            <p class="mb-0">Cadastre no CRM, em Integração com o ERP, como chave CRM → ERP.</p>
            <dl class="dl mt-2">
                <dt>key_id</dt><dd><code class="select-all"><?= e($newKey['key_id']) ?></code></dd>
                <dt>Segredo</dt><dd><code class="select-all"><?= e($newKey['secret']) ?></code></dd>
            </dl>
        </div>
    </div>
<?php endif; ?>

<div class="grid grid-main">
    <div class="stack">
        <section class="card">
            <div class="card-header"><h3>Situação</h3><?= $enabled ? '<span class="badge badge-success">Ligada</span>' : '<span class="badge badge-neutral">Desligada</span>' ?></div>
            <dl class="dl">
                <dt>Eventos na fila</dt><dd class="num"><?= (int) $counts['pending'] ?></dd>
                <dt>Envios com falha</dt><dd class="num"><?= $counts['failed'] ? '<a href="#falhas">' . (int) $counts['failed'] . '</a>' : '0' ?></dd>
                <dt>Recebidos com falha</dt><dd class="num"><?= $counts['inboxFailed'] ? '<a href="#falhas">' . (int) $counts['inboxFailed'] . '</a>' : '0' ?></dd>
                <dt>Aguardando revisão</dt><dd class="num"><?= $counts['review'] ? '<a href="#revisao">' . (int) $counts['review'] . '</a>' : '0' ?></dd>
                <dt>Última execução do cron</dt>
                <dd><?= $workerLastRun ? e(datetime_br($workerLastRun)) : 'nunca' ?><?php if ($enabled && $workerLate): ?> <span class="badge badge-warning">Confira o cron</span><?php endif; ?></dd>
                <dt>Última reconciliação de contas</dt><dd><?= $reconcileSince ? e(datetime_br($reconcileSince)) : 'nunca' ?></dd>
                <dt>Última chamada do CRM aceita</dt><dd><?= $lastInbound ? e(datetime_br($lastInbound)) : 'nenhuma' ?></dd>
            </dl>
            <div class="row mt-4">
                <form method="post" action="<?= $base ?>/sync/catalog" class="inline-form" data-confirm="Enfileirar todos os produtos ativos para o CRM?">
                    <?= csrf_field() ?>
                    <button class="btn btn-secondary btn-sm" type="submit">Sincronizar catálogo agora</button>
                </form>
                <form method="post" action="<?= $base ?>/sync/accounts" class="inline-form">
                    <?= csrf_field() ?>
                    <button class="btn btn-secondary btn-sm" type="submit">Sincronizar clientes agora</button>
                </form>
            </div>
        </section>

        <section class="card card-flush" id="revisao">
            <div class="card-header"><h3>Revisão de vínculos</h3></div>
            <?php if (!$review): ?>
                <div class="empty">Nada para revisar. Contas do CRM que batem com mais de um contato do ERP aparecem aqui.</div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Do CRM</th><th>Evento</th><th>Vincular a</th></tr></thead>
                        <tbody>
                        <?php foreach ($review as $item): ?>
                            <tr>
                                <td>
                                    <strong><?= e($item['subject']['name']) ?></strong>
                                    <span class="cell-sub"><?= e(implode(' · ', array_filter([$item['subject']['document'], $item['subject']['email']]))) ?></span>
                                </td>
                                <td><?= e($item['type']) ?><span class="cell-sub"><?= e(datetime_br($item['received_at'])) ?></span></td>
                                <td>
                                    <form method="post" action="<?= $base ?>/inbox/<?= (int) $item['id'] ?>/resolve" class="row">
                                        <?= csrf_field() ?>
                                        <label class="sr-only" for="contact-<?= (int) $item['id'] ?>">Contato</label>
                                        <select class="select" id="contact-<?= (int) $item['id'] ?>" name="contact">
                                            <?php foreach ($item['candidates'] as $c): ?>
                                                <option value="<?= (int) $c['id'] ?>">#<?= (int) $c['id'] ?> <?= e($c['name']) ?><?= $c['document'] ? ' · ' . e($c['document']) : '' ?></option>
                                            <?php endforeach; ?>
                                            <option value="new">Criar novo contato</option>
                                        </select>
                                        <button class="btn btn-primary btn-sm" type="submit">Aplicar</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <section class="card card-flush" id="falhas">
            <div class="card-header">
                <h3>Falhas</h3>
                <?php if ($outboxFailures): ?>
                    <form method="post" action="<?= $base ?>/outbox/resend" class="inline-form">
                        <?= csrf_field() ?>
                        <button class="btn btn-secondary btn-sm" type="submit">Reenviar todos</button>
                    </form>
                <?php endif; ?>
            </div>
            <?php if (!$outboxFailures && !$inboxFailures): ?>
                <div class="empty">Nenhuma falha.</div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Sentido</th><th>Evento</th><th>Situação</th><th>Erro</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($outboxFailures as $f): ?>
                            <tr>
                                <td>ERP → CRM</td>
                                <td><?= e($f['type']) ?><span class="cell-sub"><?= e($f['entity_type'] . ' #' . $f['entity_id']) ?> · <?= e(datetime_br($f['created_at'])) ?></span></td>
                                <td><span class="badge badge-danger"><?= $f['status'] === 'dead' ? 'Desistiu' : 'Recusado' ?></span><span class="cell-sub"><?= (int) $f['attempts'] ?> tentativa(s)</span></td>
                                <td class="caption"><?= e((string) $f['last_error']) ?></td>
                                <td class="right">
                                    <form method="post" action="<?= $base ?>/outbox/<?= (int) $f['id'] ?>/resend" class="inline-form">
                                        <?= csrf_field() ?>
                                        <button class="btn btn-secondary btn-sm" type="submit">Reenviar</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php foreach ($inboxFailures as $f): ?>
                            <tr>
                                <td>CRM → ERP</td>
                                <td><?= e($f['type']) ?><span class="cell-sub">#<?= e($f['entity_id']) ?> · <?= e(datetime_br($f['received_at'])) ?></span></td>
                                <td><span class="badge badge-danger"><?= $f['status'] === 'invalid' ? 'Inválido' : 'Falhou' ?></span><span class="cell-sub"><?= (int) $f['attempts'] ?> tentativa(s)</span></td>
                                <td class="caption"><?= e((string) $f['error']) ?></td>
                                <td class="right">
                                    <?php if ($f['status'] === 'failed'): ?>
                                        <form method="post" action="<?= $base ?>/inbox/<?= (int) $f['id'] ?>/retry" class="inline-form">
                                            <?= csrf_field() ?>
                                            <button class="btn btn-secondary btn-sm" type="submit">Reprocessar</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <section class="card card-flush">
            <div class="card-header"><h3>Últimas requisições</h3><span class="caption muted">sem segredos nem corpos</span></div>
            <?php if (!$log): ?>
                <div class="empty">Nenhuma requisição ainda.</div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Quando</th><th>Sentido</th><th>Rota</th><th class="right">HTTP</th><th class="right">ms</th><th>Erro</th></tr></thead>
                        <tbody>
                        <?php foreach ($log as $l): ?>
                            <tr>
                                <td class="nowrap"><?= e(datetime_br($l['created_at'])) ?></td>
                                <td><?= $l['direction'] === 'in' ? 'CRM → ERP' : 'ERP → CRM' ?></td>
                                <td><?= e($l['route']) ?><?php if ($l['event_type']): ?><span class="cell-sub"><?= e($l['event_type']) ?></span><?php endif; ?></td>
                                <td class="right num"><?= $l['http_status'] === null ? '—' : (int) $l['http_status'] ?></td>
                                <td class="right num"><?= $l['latency_ms'] === null ? '—' : (int) $l['latency_ms'] ?></td>
                                <td class="caption"><?= e((string) $l['error']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </div>

    <div class="stack">
        <section class="card">
            <div class="card-header"><h3>Configuração</h3></div>
            <form method="post" action="<?= $base ?>/settings" class="stack" novalidate>
                <?= csrf_field() ?>
                <label class="check">
                    <input type="checkbox" name="enabled" value="1"<?= checked($enabled) ?>>
                    <span>Integração ligada</span>
                </label>
                <div class="field">
                    <label for="crm_base_url">URL do CRM</label>
                    <input class="input" id="crm_base_url" name="crm_base_url" value="<?= e($crmBaseUrl) ?>" placeholder="https://crm.suaempresa.com.br" inputmode="url">
                    <span class="help">Só https. As chamadas vão apenas para este endereço.</span>
                </div>
                <label class="check">
                    <input type="checkbox" name="sync_leads" value="1"<?= checked($syncLeads) ?>>
                    <span>Receber leads do CRM</span>
                </label>
                <div class="field">
                    <label for="antibot_cookie">Cookie anti-bot da hospedagem</label>
                    <input class="input" id="antibot_cookie" name="antibot_cookie" autocomplete="off" placeholder="<?= $hasCookie ? 'configurado; deixe vazio para manter' : 'nome=valor' ?>">
                    <span class="help">Só se o CRM estiver atrás da proteção que responde HTTP 409.</span>
                </div>
                <?php if ($hasCookie): ?>
                    <label class="check"><input type="checkbox" name="clear_cookie" value="1"><span>Remover o cookie</span></label>
                <?php endif; ?>
                <button class="btn btn-primary" type="submit">Salvar</button>
            </form>
        </section>

        <section class="card">
            <div class="card-header"><h3>Chaves</h3></div>
            <h4 class="mb-0">CRM → ERP</h4>
            <p class="caption">Geradas aqui e cadastradas no CRM. Até duas ativas, para trocar sem parar.</p>
            <?php foreach ($active('inbound') as $k): ?>
                <div class="row">
                    <code><?= e($k['key_id']) ?></code>
                    <span class="caption muted"><?= $k['last_used_at'] ? 'usada ' . e(datetime_br($k['last_used_at'])) : 'nunca usada' ?></span>
                    <form method="post" action="<?= $base ?>/keys/<?= (int) $k['id'] ?>/revoke" class="inline-form" data-confirm="Revogar <?= e($k['key_id']) ?>? O CRM deixa de conseguir chamar o ERP com ela.">
                        <?= csrf_field() ?>
                        <button class="btn btn-danger btn-sm" type="submit">Revogar</button>
                    </form>
                </div>
            <?php endforeach; ?>
            <form method="post" action="<?= $base ?>/keys/inbound" class="mt-2">
                <?= csrf_field() ?>
                <button class="btn btn-secondary btn-sm" type="submit">Gerar chave</button>
            </form>

            <h4 class="mb-0 mt-4">ERP → CRM</h4>
            <p class="caption">Geradas no CRM e coladas aqui. O segredo não é exibido depois de salvo.</p>
            <?php foreach ($active('outbound') as $k): ?>
                <div class="row">
                    <code><?= e($k['key_id']) ?></code>
                    <form method="post" action="<?= $base ?>/keys/<?= (int) $k['id'] ?>/revoke" class="inline-form" data-confirm="Revogar <?= e($k['key_id']) ?>?">
                        <?= csrf_field() ?>
                        <button class="btn btn-danger btn-sm" type="submit">Revogar</button>
                    </form>
                </div>
            <?php endforeach; ?>
            <form method="post" action="<?= $base ?>/keys/outbound" class="stack mt-2" novalidate>
                <?= csrf_field() ?>
                <div class="field">
                    <label for="key_id">key_id</label>
                    <input class="input" id="key_id" name="key_id" placeholder="dmr_crm_…" autocomplete="off" spellcheck="false">
                </div>
                <div class="field">
                    <label for="secret">Segredo</label>
                    <input class="input" type="password" id="secret" name="secret" placeholder="dmr_sk_…" autocomplete="new-password" spellcheck="false">
                </div>
                <button class="btn btn-secondary btn-sm" type="submit">Salvar chave</button>
            </form>
        </section>
    </div>
</div>
