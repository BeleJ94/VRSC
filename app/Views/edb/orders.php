<?php
/**
 * Commandes fournisseurs : ce qui reste à recevoir d'abord (matériaux commandés encore chez le fournisseur, § 5.1),
 * puis toutes les commandes, filtrées par statut sans rechargement (voir [data-status-filter] dans app.js).
 * @var array $orders toutes les commandes du périmètre  @var array $outstanding  @var string|null $status statut affiché
 */
$badge = ['issued' => 'maintenance', 'partially_received' => 'high', 'received' => 'available', 'cancelled' => 'neutral'];
$counts = array_count_values(array_column($orders, 'status'));
$open = array_filter($orders, static fn (array $o): bool => in_array($o['status'], ['issued', 'partially_received'], true));
$openValue = array_sum(array_map(static fn (array $o) => (float) $o['total_amount'], $open));
$outstandingValue = array_sum(array_map(static fn (array $o) => (float) $o['value_outstanding'], $outstanding));
$isLate = static fn (array $row): bool => $row['expected_on'] !== null && (int) $row['late_days'] > 0;
$lateOrders = count(array_unique(array_column(array_filter($outstanding, $isLate), 'order_id')));
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="receipt-text"></i></span>
        <div><h1><?= e(t('nav.purchases')) ?></h1></div>
    </div>
</div>

<div class="edb-stats">
    <div class="edb-stat<?= $open !== [] ? '' : ' edb-stat--off' ?>" data-report-table="#po-table" data-report-rows="status=issued|partially_received" data-report-icon="receipt-text" role="button" tabindex="0"><span><?= e(t('purchases.open')) ?></span><strong><?= e(count($open)) ?></strong></div>
    <div class="edb-stat<?= $openValue > 0 ? '' : ' edb-stat--off' ?>" data-report-table="#po-table" data-report-rows="status=issued|partially_received" data-report-icon="receipt-text" role="button" tabindex="0"><span><?= e(t('purchases.open_value')) ?></span><strong><?= $openValue > 0 ? e(format_money($openValue)) : '—' ?></strong></div>
    <div class="edb-stat<?= $outstandingValue > 0 ? '' : ' edb-stat--off' ?>" data-report-table="#po-outstanding" data-report-icon="package-check" role="button" tabindex="0"><span><?= e(t('purchases.to_receive')) ?></span><strong><?= $outstandingValue > 0 ? e(format_money($outstandingValue)) : '—' ?></strong></div>
    <div class="edb-stat<?= $lateOrders > 0 ? ' edb-stat--bad' : ' edb-stat--off' ?>" data-report-table="#po-outstanding" data-report-rows="late=1" data-report-icon="alarm-clock" role="button" tabindex="0"><span><?= e(t('purchases.late')) ?></span><strong><?= $lateOrders > 0 ? e($lateOrders) : '—' ?></strong></div>
</div>

<?php if ($outstanding !== []): ?>
<section class="card po-card" id="outstanding">
    <div class="card__title"><h2><?= e(t('purchases.to_receive')) ?> <span class="chip"><?= e(count($outstanding)) ?></span></h2></div>
    <div class="table-wrap">
        <table class="table table--compact" id="po-outstanding" data-no-dt>
            <thead><tr><th><?= e(t('purchases.order')) ?></th><th><?= e(t('fields.supplier_id')) ?></th><th><?= e(t('edb.need')) ?></th><th class="num"><?= e(t('edb.remaining')) ?></th><th class="num"><?= e(t('js.stock.value')) ?></th><th><?= e(t('purchases.late')) ?></th><th></th></tr></thead>
            <tbody>
                <?php foreach ($outstanding as $row): ?>
                    <tr data-late="<?= $isLate($row) ? '1' : '0' ?>">
                        <td><a href="<?= e(url('/purchases/' . $row['order_id'])) ?>"><strong><?= e($row['reference']) ?></strong></a><br><span class="muted small"><?= e($row['request_reference']) ?></span></td>
                        <td><?= e($row['supplier']) ?><br><span class="muted small"><?= e($row['site']) ?></span></td>
                        <td><?= e($row['description']) ?></td>
                        <td class="num nowrap"><strong><?= e(format_qty($row['qty_outstanding'])) ?></strong> <span class="muted">/ <?= e(format_qty($row['qty_ordered'])) ?> <?= e($row['unit']) ?></span></td>
                        <td class="num nowrap"><?= e(format_money($row['value_outstanding'])) ?></td>
                        <td><?php if ($isLate($row)): ?><span class="chip chip--bad"><?= e(t('stock.days', ['n' => (int) $row['late_days']])) ?></span><?php endif; ?></td>
                        <td class="num"><a class="btn btn--sm" href="<?= e(url('/purchases/' . $row['order_id'])) ?>"><i data-lucide="package-check"></i><?= e(t('purchases.receive')) ?></a></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<section class="card po-card">
    <div class="card__title">
        <h2><?= e(t('purchases.list')) ?> <span class="chip"><?= e(count($orders)) ?></span></h2>
        <?php if ($orders !== []): ?>
        <nav class="chips po-chips" aria-label="<?= e(t('fields.status')) ?>" data-status-filter="#po-table" data-current="<?= e($status ?? '') ?>">
            <a class="chip-btn" data-value="" aria-pressed="<?= $status === null ? 'true' : 'false' ?>" href="<?= e(url('/purchases')) ?>"><?= e(t('common.all')) ?></a>
            <?php foreach (array_keys($badge) as $s): ?>
                <?php if (($counts[$s] ?? 0) > 0 || $status === $s): ?>
                    <a class="chip-btn" data-value="<?= e($s) ?>" aria-pressed="<?= $status === $s ? 'true' : 'false' ?>" href="<?= e(url('/purchases', ['status' => $s])) ?>"><?= e(t('order_status.' . $s)) ?> <b><?= e($counts[$s] ?? 0) ?></b></a>
                <?php endif; ?>
            <?php endforeach; ?>
        </nav>
        <?php endif; ?>
    </div>
    <?php if ($orders === []): ?>
        <div class="empty-state"><i data-lucide="receipt-text"></i><p><?= e(t('purchases.none')) ?></p></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table table--compact" id="po-table">
                <thead><tr><th><?= e(t('purchases.order')) ?></th><th><?= e(t('fields.supplier_id')) ?></th><th><?= e(t('fields.date')) ?></th><th class="num"><?= e(t('fields.amount')) ?></th><th><?= e(t('edb.received_ordered')) ?></th><th><?= e(t('fields.status')) ?></th></tr></thead>
                <tbody>
                    <?php foreach ($orders as $order): ?>
                        <?php $pct = (float) $order['qty_ordered'] > 0 ? (int) min(100, floor((float) $order['qty_received'] / (float) $order['qty_ordered'] * 100)) : 0; ?>
                        <tr data-status="<?= e($order['status']) ?>"<?= $status !== null && $status !== $order['status'] ? ' hidden' : '' ?>>
                            <td><a href="<?= e(url('/purchases/' . $order['id'])) ?>"><strong><?= e($order['reference']) ?></strong></a><br><a class="muted small" href="<?= e(url('/edb/' . $order['request_id'])) ?>"><?= e($order['request_reference']) ?></a></td>
                            <td><?= e($order['supplier']) ?><br><span class="muted small"><?= e($order['site']) ?></span></td>
                            <td class="nowrap" data-order="<?= e($order['ordered_at']) ?>"><?= e(format_date($order['ordered_at'])) ?></td>
                            <td class="num nowrap" data-order="<?= e((float) $order['total_amount']) ?>"><?= e(format_money($order['total_amount'])) ?></td>
                            <td class="po-progress" data-order="<?= e($pct) ?>">
                                <span><?= e(format_qty($order['qty_received'])) ?> / <?= e(format_qty($order['qty_ordered'])) ?></span>
                                <div class="meter meter--good"><span style="width: <?= e($pct) ?>%"></span></div>
                            </td>
                            <td><span class="badge badge--<?= e($badge[$order['status']]) ?>"><?= e(t('order_status.' . $order['status'])) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
