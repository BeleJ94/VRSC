<?php
/**
 * Fiche d'un EDB : besoin, avancement ligne par ligne (stock local, autres magasins, commandes), approbation,
 * devis comparés, commandes et preuves d'exécution.
 * Les envois se font en AJAX (voir [data-ajax-page] dans app.js) : confirmation, puis seul le contenu est rafraîchi.
 * @var array $edb  @var array $lines  @var array $stores  @var array $fulfilments  @var array $quotes  @var array $orders
 * @var array|null $approval  @var array $suppliers  @var bool $canIssue  @var bool $canTransfer  @var bool $canBuy  @var bool $canCancel  @var bool $canCorrect
 */
$totalRequested = array_sum(array_map(static fn (array $l) => (float) $l['qty_requested'], $lines));
$totalSatisfied = array_sum(array_map(static fn (array $l) => (float) $l['qty_satisfied'], $lines));
$display = $edb['status'] === 'approved' && $totalSatisfied > 0 ? 'partial' : $edb['status'];
$badge = ['returned' => 'high', 'pending' => 'waiting_part', 'approved' => 'maintenance', 'partial' => 'high', 'executed' => 'available', 'cancelled' => 'neutral'];
$orderBadge = ['issued' => 'maintenance', 'partially_received' => 'high', 'received' => 'available', 'cancelled' => 'neutral'];
$received = array_sum(array_map(static fn (array $l) => (float) $l['value_satisfied'], $lines));
$engaged = array_sum(array_map(static fn (array $o) => $o['status'] !== 'cancelled' ? (float) $o['total_amount'] : 0.0, $orders));
$selected = null;
foreach ($quotes as $quote) {
    if ((int) $quote['is_selected'] === 1) {
        $selected = $quote;
    }
}
$toSource = array_values(array_filter($lines, static fn (array $l): bool => (float) $l['qty_to_source'] > 0));
$kindLabel = ['stock' => 'edb.kind_stock', 'transfer' => 'edb.kind_transfer', 'purchase' => 'edb.kind_purchase'];
$percent = $totalRequested > 0 ? (int) min(100, floor($totalSatisfied / $totalRequested * 100)) : 0;
$status = $edb['status'];
$tone = $edb['urgency'] === 'critical' ? 'critical' : ($edb['urgency'] !== 'normal' ? 'high' : 'normal');

// Parcours : demande → approbation → approvisionnement → exécuté. État de chaque étape : done, current, warn ou todo.
$reached = ['returned' => 0, 'pending' => 1, 'approved' => 2, 'executed' => 4, 'cancelled' => -1][$status] ?? 0;
$steps = [
    ['icon' => 'file-pen-line', 'label' => t('edb.step_request'), 'sub' => format_date($edb['requested_at'])],
    ['icon' => 'stamp', 'label' => t('edb.step_approval'), 'sub' => $status === 'pending' ? (string) ($approval['step_name'] ?? '') : ''],
    ['icon' => 'truck', 'label' => t('edb.step_supply'), 'sub' => $reached >= 2 ? format_qty($totalSatisfied) . ' / ' . format_qty($totalRequested) : ''],
    ['icon' => 'circle-check-big', 'label' => t('edb.step_done'), 'sub' => ''],
];
$details = array_filter([
    'fields.reason' => $edb['reason'],
    'fields.category' => t('edb_category.' . $edb['category']),
    'fields.department_id' => $edb['department'] ?? null,
    'fields.project_id' => $edb['project'] ?? null,
    'fields.cost_center_id' => $edb['cost_center'] ?? null,
    'fields.equipment_id' => $edb['equipment'] ?? null,
], static fn ($v): bool => $v !== null && $v !== '');
$base = '/edb/' . $edb['id'];
$anyInProgress = array_sum(array_map(static fn (array $l) => (float) $l['qty_on_order'] + (float) $l['qty_in_transfer'], $lines)) > 0;
$approvalBadge = ['pending' => 'waiting_part', 'approved' => 'available', 'rejected' => 'breakdown', 'cancelled' => 'neutral', 'returned' => 'high'];
?>
<div data-ajax-page hidden></div>
<div class="wo-hero edb-hero wo-hero--<?= e($tone) ?>">
    <div class="wo-hero__main">
        <div class="wo-hero__ref"><?= e($edb['reference']) ?> · <?= e($edb['site']) ?></div>
        <h1><?= e($edb['subject']) ?></h1>
        <div class="eq-hero__tags">
            <span class="badge badge--<?= e($badge[$display]) ?>"><?= e(t('edb_status.' . $display)) ?></span>
            <?php if ($edb['urgency'] !== 'normal'): ?><span class="badge badge--<?= $edb['urgency'] === 'critical' ? 'critical' : 'high' ?>"><?= e(t('urgency.' . $edb['urgency'])) ?></span><?php endif; ?>
            <span class="edb-hero__by"><i data-lucide="user-round"></i><?= e($edb['requester']) ?> · <?= e(format_date($edb['requested_at'], true)) ?></span>
        </div>
    </div>
    <div class="eq-hero__actions">
        <button type="button" class="btn edb-hero__print" data-edb-preview><i data-lucide="printer"></i><?= e(t('stock.print')) ?></button>
        <?php if ($canCorrect): ?>
            <a class="btn btn--primary" href="<?= e(url($base . '/edit')) ?>"><i data-lucide="pencil"></i><?= e(t('edb.correct')) ?></a>
        <?php endif; ?>
        <?php if ($canCancel): ?>
            <button type="button" class="btn btn--ghost edb-hero__cancel" data-open="#edb-cancel-dialog"><i data-lucide="ban"></i><?= e(t('common.cancel')) ?></button>
        <?php endif; ?>
    </div>
</div>

<?php if ($status === 'cancelled'): ?>
    <div class="alert alert--neutral"><i data-lucide="ban"></i><div><strong><?= e(t($edb['is_rejected'] ? 'edb.rejected' : 'edb_status.cancelled')) ?></strong> · <?= e($edb['cancel_reason']) ?> <span class="muted small">· <?= e(format_date($edb['cancelled_at'], true)) ?></span></div></div>
<?php else: ?>
    <ol class="flow" aria-label="<?= e(t('edb.flow')) ?>">
        <?php foreach ($steps as $i => $step): ?>
            <?php $state = $i < $reached ? 'done' : ($i === $reached ? ($status === 'returned' ? 'warn' : 'current') : 'todo'); ?>
            <li class="flow__step flow__step--<?= e($state) ?>"<?= $state === 'current' || $state === 'warn' ? ' aria-current="step"' : '' ?><?= $i === 1 && $status === 'pending' ? ' title="' . e(t('edb.pending_note')) . '"' : '' ?>>
                <span class="flow__dot"><i data-lucide="<?= e($state === 'done' ? 'check' : $step['icon']) ?>"></i></span>
                <span class="flow__text"><strong><?= e($step['label']) ?></strong><?php if ($step['sub'] !== ''): ?><small><?= e($step['sub']) ?></small><?php endif; ?></span>
            </li>
        <?php endforeach; ?>
    </ol>
<?php endif; ?>

<?php if ($status === 'returned'): ?>
    <div class="alert alert--warning"><i data-lucide="corner-up-left"></i><div>
        <strong><?= e(t('edb.returned_title')) ?></strong> <?= e($edb['return_reason']) ?> <span class="small">· <?= e(format_date($edb['returned_at'], true)) ?></span>
        <?php if (!$canCorrect): ?><br><span class="small"><?= e(t('edb.returned_note')) ?></span><?php endif; ?>
    </div></div>
<?php elseif ($status === 'pending' && (int) $edb['return_count'] > 0): ?>
    <p class="muted small"><?= e(t('edb.resubmitted', ['count' => (int) $edb['return_count']])) ?></p>
<?php endif; ?>

<?php /* Chiffres clés sur une seule bande ; un montant nul s'efface (« — ») pour ne laisser ressortir que l'utile. */ ?>
<div class="edb-stats" data-kpis-report=".edb-lines">
    <div class="edb-stat"><span><?= e(t('edb.estimated')) ?></span><strong><?= $edb['estimated_amount'] !== null ? e(format_money($edb['estimated_amount'])) : e(t('edb.missing')) ?></strong></div>
    <div class="edb-stat<?= $engaged > 0 ? '' : ' edb-stat--off' ?>"><span><?= e(t('edb.engaged')) ?></span><strong><?= $engaged > 0 ? e(format_money($engaged)) : '—' ?></strong></div>
    <div class="edb-stat<?= $received > 0 ? '' : ' edb-stat--off' ?>"><span><?= e(t('edb.received_value')) ?></span><strong><?= $received > 0 ? e(format_money($received)) : '—' ?></strong></div>
    <div class="edb-stat edb-stat--progress">
        <span><?= e(t('edb.progress')) ?></span>
        <strong><?= e($percent) ?> %</strong>
        <div class="meter meter--good"><span style="width: <?= e($percent) ?>%"></span></div>
    </div>
</div>

<div class="grid grid--main-side edb-layout">
<div>
<section class="card">
    <div class="card__title">
        <h2><?= e(t('edb.lines')) ?> <span class="chip"><?= e(count($lines)) ?></span></h2>
        <span class="edb-help" tabindex="0" title="<?= e(t('edb.rule')) ?>" aria-label="<?= e(t('edb.rule')) ?>"><i data-lucide="info"></i></span>
    </div>
    <?php foreach (['quantity', 'line_id', 'status'] as $errorField): ?>
        <?php if (field_error($errorField)): ?><p class="error"><?= e(field_error($errorField)) ?></p><?php endif; ?>
    <?php endforeach; ?>
    <div class="table-wrap">
        <table class="table table--compact edb-lines">
            <thead>
                <tr>
                    <th><?= e(t('edb.need')) ?></th>
                    <th class="num"><?= e(t('stock.qty_requested')) ?></th>
                    <th><?= e(t('edb.satisfied')) ?></th>
                    <?php if ($anyInProgress): ?><th class="num"><?= e(t('edb.in_progress')) ?></th><?php endif; ?>
                    <th class="num"><?= e(t('edb.remaining')) ?></th>
                    <th><?= e(t('edb.sourcing')) ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($lines as $line): ?>
                    <?php
                    $toSourceQty = (float) $line['qty_to_source'];
                    $linePct = (float) $line['qty_requested'] > 0 ? (int) min(100, floor((float) $line['qty_satisfied'] / (float) $line['qty_requested'] * 100)) : 0;
                    ?>
                    <tr>
                        <td><strong><?= e($line['description']) ?></strong>
                            <?php if ($line['est_unit_cost'] !== null): ?><br><span class="muted small" title="<?= e(t('edb.est_unit_cost')) ?>"><?= e(format_money($line['est_unit_cost'])) ?> / <?= e($line['unit']) ?></span><?php endif; ?>
                        </td>
                        <td class="num nowrap"><?= e(format_qty($line['qty_requested'])) ?> <?= e($line['unit']) ?></td>
                        <td class="edb-lines__done"<?php if ((float) $line['qty_satisfied'] > 0): ?> title="<?= e(t('edb.split', ['stock' => format_qty($line['qty_from_stock']), 'transfer' => format_qty($line['qty_transferred']), 'purchase' => format_qty($line['qty_purchased'])])) ?>"<?php endif; ?>>
                            <span><?= e(format_qty($line['qty_satisfied'])) ?></span>
                            <div class="meter meter--good"><span style="width: <?= e($linePct) ?>%"></span></div>
                        </td>
                        <?php if ($anyInProgress): ?><td class="num"><?= e(format_qty((float) $line['qty_on_order'] + (float) $line['qty_in_transfer'])) ?></td><?php endif; ?>
                        <td class="num<?= (float) $line['qty_remaining'] > 0 ? ' overdue' : '' ?>"><?= e(format_qty($line['qty_remaining'])) ?></td>
                        <td>
                            <?php if ($line['part_id'] === null): ?>
                                <span class="muted small"><?= e(t('edb.not_stocked')) ?></span>
                            <?php else: ?>
                                <?php
                                $lineKey = (int) $line['id'];
                                $mayIssue = $toSourceQty > 0 && $canIssue && (float) $line['local_available'] > 0;
                                $mayTransfer = $toSourceQty > 0 && $canTransfer && isset($stores[$lineKey]);
                                ?>
                                <div class="edb-src<?= (float) $line['local_available'] > 0 ? '' : ' edb-src--off' ?>">
                                    <span class="edb-src__label"><i data-lucide="warehouse"></i><?= e(t('edb.local_short')) ?></span>
                                    <strong><?= e(format_qty($line['local_available'])) ?></strong>
                                    <?php if ($mayIssue): ?><button type="button" class="btn btn--sm btn--primary" data-open="#edb-issue-<?= e($lineKey) ?>"><?= e(t('edb.issue_short')) ?></button><?php endif; ?>
                                </div>
                                <div class="edb-src<?= (float) $line['other_available'] > 0 ? '' : ' edb-src--off' ?>">
                                    <span class="edb-src__label"><i data-lucide="arrow-left-right"></i><?= e(t('edb.other_short')) ?></span>
                                    <strong><?= e(format_qty($line['other_available'])) ?></strong>
                                    <?php if ($mayTransfer): ?><button type="button" class="btn btn--sm" data-open="#edb-transfer-<?= e($lineKey) ?>"><?= e(t('edb.transfer_short')) ?></button><?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<?php if ($status === 'pending' || $status === 'returned'): ?>
    <?= $view->partial('partials/approval', ['approval' => $approval]) ?>
<?php endif; ?>

<?php if ($status !== 'pending' && ($quotes !== [] || $canBuy)): ?>
<section class="card<?= $quotes === [] ? ' card--bare' : '' ?>" id="quotes">
    <div class="card__title">
        <h2><?= e(t('edb.quotes')) ?> <span class="chip"><?= e(count($quotes)) ?></span></h2>
        <?php if ($canBuy): ?><button type="button" class="btn btn--sm<?= $quotes === [] ? ' btn--primary' : '' ?>" data-open="#edb-quote-dialog"><i data-lucide="plus"></i><?= e(t('edb.add_quote')) ?></button><?php endif; ?>
    </div>
    <?php foreach (['selection_reason', 'quote_id', 'supplier_id', 'amount'] as $errorField): ?>
        <?php if (field_error($errorField)): ?><p class="error"><?= e(field_error($errorField)) ?></p><?php endif; ?>
    <?php endforeach; ?>
    <?php if ($quotes !== []): ?>
        <div class="table-wrap">
            <table class="table table--compact">
                <thead><tr><th><?= e(t('fields.supplier_id')) ?></th><th><?= e(t('fields.reference')) ?></th><th class="num"><?= e(t('fields.amount')) ?></th><th class="num"><?= e(t('edb.delivery_days')) ?></th><th><?= e(t('fields.note')) ?></th><th></th></tr></thead>
                <tbody>
                    <?php foreach ($quotes as $i => $quote): ?>
                        <tr<?= (int) $quote['is_selected'] === 1 ? ' class="is-selected"' : '' ?>>
                            <td><strong><?= e($quote['supplier']) ?></strong><?php if ($i === 0 && count($quotes) > 1): ?> <span class="badge badge--available"><?= e(t('edb.cheapest')) ?></span><?php endif; ?></td>
                            <td><?= e($quote['reference']) ?></td>
                            <td class="num nowrap"><?= e(format_money($quote['amount'])) ?></td>
                            <td class="num"><?= $quote['delivery_days'] !== null ? e($quote['delivery_days']) : '—' ?></td>
                            <td><?= e($quote['note']) ?><?php if ($quote['selection_reason']): ?><br><span class="muted small"><?= e(t('edb.selection_reason')) ?> : <?= e($quote['selection_reason']) ?></span><?php endif; ?></td>
                            <td class="num">
                                <?php if ((int) $quote['is_selected'] === 1): ?>
                                    <span class="badge badge--maintenance"><?= e(t('edb.selected')) ?></span>
                                <?php elseif ($canBuy): ?>
                                    <form method="post" action="<?= e(url($base . '/quotes/select')) ?>" class="edb-act edb-act--end" data-confirm-title="<?= e(t('edb.select')) ?> · <?= e($quote['supplier']) ?>" data-confirm-kind="save">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="quote_id" value="<?= e($quote['id']) ?>">
                                        <?php if ($i > 0): ?><input type="text" name="selection_reason" class="input input--sm" maxlength="255" placeholder="<?= e(t('edb.selection_reason')) ?>" aria-label="<?= e(t('edb.selection_reason')) ?>"><?php endif; ?>
                                        <button type="submit" class="btn btn--sm"><i data-lucide="check"></i><?= e(t('edb.select')) ?></button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($canBuy && $toSource !== [] && $selected === null): ?><p class="hint small"><?= e(t('validation.order_needs_quote')) ?></p><?php endif; ?>
    <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($canBuy && $toSource !== [] && $selected !== null): ?>
<section class="card card--accent" id="order">
    <div class="card__title">
        <h2><?= e(t('edb.new_order')) ?></h2>
        <span class="muted small"><strong><?= e($selected['supplier']) ?></strong> · <?= e(format_money($selected['amount'])) ?></span>
    </div>
    <?php if (field_error('lines')): ?><p class="error"><?= e(field_error('lines')) ?></p><?php endif; ?>
    <form method="post" action="<?= e(url($base . '/orders')) ?>" data-confirm-title="<?= e(t('edb.create_order')) ?>" data-confirm-kind="create">
        <?= csrf_field() ?>
        <div class="table-wrap">
            <table class="table table--compact">
                <thead><tr><th><?= e(t('edb.need')) ?></th><th class="num"><?= e(t('edb.to_source')) ?></th><th class="num"><?= e(t('edb.qty_to_order')) ?></th><th class="num"><?= e(t('edb.unit_price')) ?></th></tr></thead>
                <tbody>
                    <?php foreach ($toSource as $line): ?>
                        <tr>
                            <td><?= e($line['description']) ?></td>
                            <td class="num nowrap"><?= e(format_qty($line['qty_to_source'])) ?> <?= e($line['unit']) ?></td>
                            <td class="num"><input type="number" class="input input--sm edb-num" name="lines[<?= e($line['id']) ?>][quantity]" min="0" max="<?= e((float) $line['qty_to_source']) ?>" step="0.01" value="<?= e((float) $line['qty_to_source']) ?>" aria-label="<?= e(t('edb.qty_to_order')) ?> — <?= e($line['description']) ?>"></td>
                            <td class="num"><input type="number" class="input input--sm edb-num" name="lines[<?= e($line['id']) ?>][unit_price]" min="0" step="0.0001" value="<?= e($line['est_unit_cost'] !== null ? (float) $line['est_unit_cost'] : '') ?>" aria-label="<?= e(t('edb.unit_price')) ?> — <?= e($line['description']) ?>"></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="edb-order-foot">
            <?= $view->partial('partials/field', ['name' => 'expected_on', 'labelKey' => 'fields.expected_on', 'type' => 'date', 'value' => null]) ?>
            <?= $view->partial('partials/field', ['name' => 'note', 'labelKey' => 'fields.note', 'type' => 'text', 'value' => null, 'attrs' => ['maxlength' => 255]]) ?>
            <button type="submit" class="btn btn--primary"><i data-lucide="receipt-text"></i><?= e(t('edb.create_order')) ?></button>
        </div>
    </form>
</section>
<?php endif; ?>

<?php if ($orders !== []): ?>
<section class="card">
    <div class="card__title"><h2><?= e(t('nav.purchases')) ?> <span class="chip"><?= e(count($orders)) ?></span></h2></div>
    <div class="table-wrap">
        <table class="table table--compact">
            <thead><tr><th><?= e(t('fields.reference')) ?></th><th><?= e(t('fields.supplier_id')) ?></th><th><?= e(t('fields.date')) ?></th><th class="num"><?= e(t('fields.amount')) ?></th><th class="num"><?= e(t('edb.received_ordered')) ?></th><th><?= e(t('fields.status')) ?></th></tr></thead>
            <tbody>
                <?php foreach ($orders as $order): ?>
                    <tr>
                        <td><a href="<?= e(url('/purchases/' . $order['id'])) ?>"><strong><?= e($order['reference']) ?></strong></a></td>
                        <td><?= e($order['supplier']) ?></td>
                        <td class="nowrap"><?= e(format_date($order['ordered_at'])) ?></td>
                        <td class="num"><?= e(format_money($order['total_amount'])) ?></td>
                        <td class="num"><?= e(format_qty($order['qty_received'])) ?> / <?= e(format_qty($order['qty_ordered'])) ?></td>
                        <td><span class="badge badge--<?= e($orderBadge[$order['status']]) ?>"><?= e(t('order_status.' . $order['status'])) ?></span></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<?php if ($fulfilments !== []): ?>
<details class="card fold">
    <summary><h2><?= e(t('edb.proofs')) ?> <span class="chip"><?= e(count($fulfilments)) ?></span></h2><i data-lucide="chevron-down"></i></summary>
    <div class="table-wrap">
        <table class="table table--compact">
            <thead><tr><th><?= e(t('fields.date')) ?></th><th><?= e(t('edb.need')) ?></th><th><?= e(t('edb.source')) ?></th><th class="num"><?= e(t('fields.quantity')) ?></th><th class="num"><?= e(t('js.stock.value')) ?></th><th><?= e(t('js.stock.document')) ?></th><th><?= e(t('approvals.actor')) ?></th></tr></thead>
            <tbody>
                <?php foreach ($fulfilments as $f): ?>
                    <tr>
                        <td class="nowrap"><?= e(format_date($f['done_at'], true)) ?></td>
                        <td><?= e($f['description']) ?></td>
                        <td><?= e(t($kindLabel[$f['kind']])) ?></td>
                        <td class="num nowrap"><?= e(format_qty($f['quantity'])) ?> <?= e($f['unit']) ?></td>
                        <td class="num"><?= $f['value'] !== null ? e(format_money($f['value'])) : e(t('edb.missing')) ?></td>
                        <td class="mono"><?= e($f['document_ref']) ?></td>
                        <td><?= e($f['user']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</details>
<?php endif; ?>

<?php /* Circuit terminé : simple historique, replié par défaut. */ ?>
<?php if ($status !== 'pending' && $status !== 'returned' && $approval !== null): ?>
<details class="card fold fold--approval">
    <summary><h2><?= e(t('approvals.circuit')) ?> <span class="chip"><?= e(count($approval['actions'])) ?></span></h2><span class="badge badge--<?= e($approvalBadge[$approval['status']] ?? 'neutral') ?>"><?= e(t('approval_status.' . $approval['status'])) ?></span><i data-lucide="chevron-down"></i></summary>
    <?= $view->partial('partials/approval', ['approval' => $approval]) ?>
</details>
<?php endif; ?>
</div>

<aside>
    <section class="card edb-side">
        <div class="card__title"><h2><?= e(t('edb.details')) ?></h2></div>
        <dl class="edb-facts">
            <?php foreach ($details as $labelKey => $value): ?>
                <div><dt><?= e(t($labelKey)) ?></dt><dd><?= e($value) ?></dd></div>
            <?php endforeach; ?>
            <?php if ($edb['work_order_id'] !== null): ?>
                <div><dt><?= e(t('fields.work_order_id')) ?></dt><dd><a href="<?= e(url('/work-orders/' . $edb['work_order_id'])) ?>"><?= e($edb['work_order_reference']) ?></a></dd></div>
            <?php endif; ?>
        </dl>
    </section>
</aside>
</div>

<?php /* Dialogues de service : une quantité à confirmer, et le magasin d'origine pour un transfert. */ ?>
<?php foreach ($lines as $line): ?>
    <?php
    $toSourceQty = (float) $line['qty_to_source'];
    $lineKey = (int) $line['id'];
    if ($toSourceQty <= 0 || $line['part_id'] === null) {
        continue;
    }
    $issueMax = min($toSourceQty, (float) $line['local_available']);
    ?>
    <?php if ($canIssue && (float) $line['local_available'] > 0): ?>
    <template id="edb-issue-<?= e($lineKey) ?>">
        <form method="post" action="<?= e(url($base . '/issue')) ?>" class="grid" style="text-align:left" data-confirm-kind="apply" data-confirm-ok="<?= e(t('edb.issue')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="line_id" value="<?= e($lineKey) ?>">
            <h3 class="dialog-title"><i data-lucide="package-minus"></i><?= e(t('edb.issue')) ?></h3>
            <p class="edb-dialog-line"><strong><?= e($line['description']) ?></strong><span><?= e(t('edb.to_source')) ?> : <?= e(format_qty($toSourceQty)) ?> <?= e($line['unit']) ?> · <?= e(t('edb.local_short')) ?> : <?= e(format_qty($line['local_available'])) ?></span></p>
            <div class="field">
                <label for="issue-qty-<?= e($lineKey) ?>" class="required"><?= e(t('fields.quantity')) ?> (<?= e($line['unit']) ?>)</label>
                <input id="issue-qty-<?= e($lineKey) ?>" type="number" name="quantity" class="input" min="0.01" step="0.01" max="<?= e($issueMax) ?>" value="<?= e($issueMax) ?>" required>
            </div>
        </form>
    </template>
    <?php endif; ?>
    <?php if ($canTransfer && isset($stores[$lineKey])): ?>
    <template id="edb-transfer-<?= e($lineKey) ?>">
        <form method="post" action="<?= e(url($base . '/transfer')) ?>" class="grid" style="text-align:left" data-confirm-kind="create" data-confirm-ok="<?= e(t('edb.transfer')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="line_id" value="<?= e($lineKey) ?>">
            <h3 class="dialog-title"><i data-lucide="arrow-left-right"></i><?= e(t('edb.transfer')) ?></h3>
            <p class="edb-dialog-line"><strong><?= e($line['description']) ?></strong><span><?= e(t('edb.to_source')) ?> : <?= e(format_qty($toSourceQty)) ?> <?= e($line['unit']) ?></span></p>
            <div class="field">
                <label for="transfer-from-<?= e($lineKey) ?>" class="required"><?= e(t('fields.from_site_id')) ?></label>
                <select id="transfer-from-<?= e($lineKey) ?>" name="from_site_id" class="input" required>
                    <?php foreach ($stores[$lineKey] as $store): ?>
                        <option value="<?= e($store['site_id']) ?>"><?= e($store['site']) ?> — <?= e(format_qty($store['available'])) ?> <?= e($line['unit']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="transfer-qty-<?= e($lineKey) ?>" class="required"><?= e(t('fields.quantity')) ?> (<?= e($line['unit']) ?>)</label>
                <input id="transfer-qty-<?= e($lineKey) ?>" type="number" name="quantity" class="input" min="0.01" step="0.01" max="<?= e($toSourceQty) ?>" value="<?= e(min($toSourceQty, (float) $stores[$lineKey][0]['available'])) ?>" required>
            </div>
        </form>
    </template>
    <?php endif; ?>
<?php endforeach; ?>

<?php if ($canCancel): ?>
<template id="edb-cancel-dialog">
    <form method="post" action="<?= e(url($base . '/cancel')) ?>" class="grid" style="text-align:left" data-confirm-kind="danger" data-confirm-ok="<?= e(t('edb.cancel')) ?>">
        <?= csrf_field() ?>
        <h3 class="dialog-title"><i data-lucide="ban"></i><?= e(t('edb.cancel')) ?></h3>
        <?php if (field_error('cancel_reason')): ?><p class="error"><?= e(field_error('cancel_reason')) ?></p><?php endif; ?>
        <div class="field">
            <label for="cancel-reason" class="required"><?= e(t('stock.cancel_reason')) ?></label>
            <input id="cancel-reason" name="cancel_reason" class="input" maxlength="500" required>
        </div>
    </form>
</template>
<?php endif; ?>

<?php if ($canBuy): ?>
<template id="edb-quote-dialog">
    <form method="post" action="<?= e(url($base . '/quotes')) ?>" class="grid" style="text-align:left" data-confirm-kind="create">
        <?= csrf_field() ?>
        <h3 class="dialog-title"><i data-lucide="plus"></i><?= e(t('edb.add_quote')) ?></h3>
        <?= $view->partial('partials/field', ['name' => 'supplier_id', 'labelKey' => 'fields.supplier_id', 'type' => 'select', 'required' => true, 'value' => null, 'options' => ['' => '—'] + $suppliers]) ?>
        <div class="form-grid">
            <?= $view->partial('partials/field', ['name' => 'amount', 'labelKey' => 'fields.amount', 'type' => 'number', 'required' => true, 'value' => null, 'attrs' => ['min' => '0.01', 'step' => '0.01']]) ?>
            <?= $view->partial('partials/field', ['name' => 'delivery_days', 'labelKey' => 'fields.delivery_days', 'type' => 'number', 'value' => null, 'attrs' => ['min' => '0', 'step' => '1']]) ?>
        </div>
        <?= $view->partial('partials/field', ['name' => 'reference', 'labelKey' => 'fields.reference', 'type' => 'text', 'value' => null, 'attrs' => ['maxlength' => 60]]) ?>
        <?= $view->partial('partials/field', ['name' => 'note', 'labelKey' => 'fields.note', 'type' => 'text', 'value' => null, 'attrs' => ['maxlength' => 255]]) ?>
    </form>
</template>
<?php endif; ?>

<?php
// Fiche PDF (aperçu en fenêtre) : mêmes valeurs qu'à l'écran, déjà formatées.
$tones = ['returned' => 'warn', 'pending' => 'warn', 'approved' => 'info', 'partial' => 'warn', 'executed' => 'good', 'cancelled' => 'neutral'];
$decisionTone = ['favorable' => 'good', 'unfavorable' => 'bad', 'returned' => 'warn'];
$orderTone = ['issued' => 'info', 'partially_received' => 'warn', 'received' => 'good', 'cancelled' => 'neutral'];
$pdfSteps = [];
if ($status !== 'cancelled') {
    foreach ($steps as $i => $step) {
        $pdfSteps[] = ['label' => $step['label'], 'sub' => $step['sub'], 'state' => $i < $reached ? 'done' : ($i === $reached ? ($status === 'returned' ? 'warn' : 'current') : 'todo')];
    }
}
$pdfNote = null;
if ($status === 'cancelled') {
    $pdfNote = ['label' => t($edb['is_rejected'] ? 'edb.rejected' : 'edb_status.cancelled'), 'text' => $edb['cancel_reason'] . ' · ' . format_date($edb['cancelled_at'], true), 'tone' => 'neutral'];
} elseif ($status === 'returned') {
    $pdfNote = ['label' => t('edb.returned_title'), 'text' => $edb['return_reason'] . ' · ' . format_date($edb['returned_at'], true), 'tone' => 'warn'];
}
$pdfDetails = [[t('approvals.actor'), $edb['requester']], [t('fields.date'), format_date($edb['requested_at'], true)]];
foreach ($details as $labelKey => $value) {
    $pdfDetails[] = [t($labelKey), $value];
}
if ($edb['work_order_id'] !== null) {
    $pdfDetails[] = [t('fields.work_order_id'), $edb['work_order_reference']];
}
$pdf = [
    'reference' => $edb['reference'],
    'subject' => $edb['subject'],
    'kicker' => t('edb.sheet'),
    'status' => t('edb_status.' . $display),
    'tone' => $tones[$display],
    'urgency' => $edb['urgency'] !== 'normal' ? t('urgency.' . $edb['urgency']) : '',
    'meta' => $edb['site'],
    'steps' => $pdfSteps,
    'note' => $pdfNote,
    'stats' => [
        ['label' => t('edb.estimated'), 'value' => $edb['estimated_amount'] !== null ? format_money($edb['estimated_amount']) : t('edb.missing')],
        ['label' => t('edb.engaged'), 'value' => $engaged > 0 ? format_money($engaged) : '—', 'off' => $engaged <= 0],
        ['label' => t('edb.received_value'), 'value' => $received > 0 ? format_money($received) : '—', 'off' => $received <= 0],
    ],
    'progress' => ['label' => t('edb.progress'), 'percent' => $percent, 'detail' => ''],
    'details' => $pdfDetails,
    'sections' => [
        [
            'title' => t('edb.lines'), 'right' => [1, 2, 3, 4, 5],
            'headers' => [t('edb.need'), t('stock.qty_requested'), t('edb.satisfied'), t('edb.in_progress'), t('edb.remaining'), t('edb.est_unit_cost')],
            'rows' => array_map(static fn (array $l): array => [
                $l['description'],
                format_qty($l['qty_requested']) . ' ' . $l['unit'],
                format_qty($l['qty_satisfied']),
                format_qty((float) $l['qty_on_order'] + (float) $l['qty_in_transfer']),
                (float) $l['qty_remaining'] > 0 ? ['text' => format_qty($l['qty_remaining']), 'tone' => 'bad'] : format_qty($l['qty_remaining']),
                $l['est_unit_cost'] !== null ? format_money($l['est_unit_cost']) : '',
            ], $lines),
        ],
        [
            'title' => t('edb.quotes'), 'right' => [2, 3],
            'headers' => [t('fields.supplier_id'), t('fields.reference'), t('fields.amount'), t('edb.delivery_days'), t('fields.decision'), t('fields.note')],
            'rows' => array_map(static fn (array $q): array => [
                $q['supplier'], $q['reference'], format_money($q['amount']), $q['delivery_days'] !== null ? (string) $q['delivery_days'] : '',
                (int) $q['is_selected'] === 1 ? ['text' => t('edb.selected'), 'tone' => 'good'] : '',
                trim(($q['note'] ?? '') . ' ' . ($q['selection_reason'] ?? '')),
            ], $quotes),
        ],
        [
            'title' => t('nav.purchases'), 'right' => [3, 4], 'wide' => 1,
            'headers' => [t('fields.reference'), t('fields.supplier_id'), t('fields.date'), t('fields.amount'), t('edb.received_ordered'), t('fields.status')],
            'rows' => array_map(static fn (array $o): array => [
                $o['reference'], $o['supplier'], format_date($o['ordered_at']), format_money($o['total_amount']),
                format_qty($o['qty_received']) . ' / ' . format_qty($o['qty_ordered']),
                ['text' => t('order_status.' . $o['status']), 'tone' => $orderTone[$o['status']] ?? 'neutral'],
            ], $orders),
        ],
        [
            'title' => t('edb.proofs'), 'right' => [3, 4], 'wide' => 1,
            'headers' => [t('fields.date'), t('edb.need'), t('edb.source'), t('fields.quantity'), t('js.stock.value'), t('js.stock.document'), t('approvals.actor')],
            'rows' => array_map(static fn (array $f): array => [
                format_date($f['done_at'], true), $f['description'], t($kindLabel[$f['kind']]), format_qty($f['quantity']) . ' ' . $f['unit'],
                $f['value'] !== null ? format_money($f['value']) : '', $f['document_ref'], $f['user'],
            ], $fulfilments),
        ],
        [
            'title' => t('approvals.circuit'), 'wide' => 4,
            'headers' => [t('approvals.step'), t('fields.decision'), t('approvals.actor'), t('fields.date'), t('fields.comment')],
            'rows' => array_map(static fn (array $a): array => [
                $a['step_name'],
                ['text' => t('approval_decision.' . $a['decision']), 'tone' => $decisionTone[$a['decision']] ?? 'neutral'],
                $a['actor_name'] . ' — ' . t('role.' . $a['acted_role']),
                format_date($a['acted_at'], true),
                trim(($a['comment'] ?? '') . ((int) $a['is_override'] === 1 ? ' [' . t('approvals.override') . '] ' . $a['override_reason'] : '')),
            ], $approval['actions'] ?? []),
        ],
    ],
];
?>
<script type="application/json" id="edb-data"><?= json_for_html($pdf) ?></script>
