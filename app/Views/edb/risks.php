<?php
/**
 * Délais d'approvisionnement et indicateurs de risque (KRI) : deux bandes de chiffres, puis un seul bloc
 * dont les quatre listes s'affichent tour à tour sans rechargement (voir [data-panes] dans app.js).
 * @var int|null $siteId  @var array $sites  @var array $kpis  @var array $lateOrders  @var array $stockouts  @var array $suppliers  @var array $partDelays  @var array $controls  @var array $staleRequests
 */
$days = static fn (mixed $v): string => $v === null ? '—' : t('risk.days', ['n' => format_number((float) $v, fmod((float) $v, 1.0) == 0.0 ? 0 : 1)]);
$pct = static fn (mixed $v): string => $v === null ? '—' : format_number((float) $v, 1) . ' %';
$count = static fn (int $n): string => $n > 0 ? (string) $n : '—';
$tone = static fn (int $n): string => $n > 0 ? ' edb-stat--bad' : ' edb-stat--off';
$levelLabels = ['critical' => t('risk.level_critical'), 'high' => t('risk.level_high')];
$siteName = '';
foreach ($sites as $s) {
    if ((int) $s['id'] === (int) $siteId) {
        $siteName = (string) $s['name'];
    }
}
$report = ['title' => t('risk.stockouts'), 'subtitle' => t('risk.subtitle') . ($siteName !== '' ? ' · ' . $siteName : ''),
    'headers' => [t('stock.article'), t('fields.site_id'), t('risk.available'), t('risk.daily'), t('risk.cover'), t('risk.lead'), t('risk.incoming'), t('risk.shortage')],
    'types' => ['text', 'text', 'num', 'num', 'num', 'num', 'num', 'num'],
    'rows' => array_map(static fn (array $r): array => [$r['reference'] . ' – ' . $r['name'], $r['site'], (float) $r['available'], round((float) $r['daily'], 2),
        $r['cover_days'], (float) $r['lead_days'], (float) $r['incoming'], (float) $r['shortage']], $stockouts)];
$sizes = ['stockouts' => count($stockouts), 'late-orders' => count($lateOrders), 'suppliers' => count($suppliers), 'parts' => count($partDelays)];
$shown = 'stockouts';
foreach ($sizes as $key => $size) {
    if ($size > 0) {
        $shown = $key;
        break;
    }
}
$vatLink = $controls['duplicates'] !== null ? url('/finance/vat/anomalies', ['from' => $controls['from'], 'to' => $controls['to']]) : '';

// Détail de chaque chiffre, ouvert en fenêtre : tableau avec export s'il y a plusieurs lignes, fiche courte s'il n'y en a qu'une.
$scope = t('risk.subtitle') . ($siteName !== '' ? ' · ' . $siteName : '');
$anomalyRows = static function (bool $duplicates) use ($controls): array {
    return array_values(array_filter($controls['anomalies'], static fn (array $a): bool => ($a['code'] === 'duplicate') === $duplicates));
};
$anomalyReport = static function (string $title, array $rows) use ($scope, $vatLink): array {
    return ['title' => $title, 'subtitle' => $scope, 'icon' => 'file-warning',
        'headers' => [t('fields.invoice_number'), t('fields.supplier_id'), t('fields.site_id'), t('fields.amount'), t('risk.anomaly')],
        'types' => ['text', 'text', 'text', 'money', 'text'],
        'rows' => array_map(static fn (array $a): array => [$a['invoice_number'], $a['supplier'], $a['site'], (float) $a['amount'], $a['detail']], $rows),
        'links' => array_map(static fn (array $a): string => url('/finance/invoices/' . $a['id']), $rows), 'page' => $vatLink];
};
$reports = [
    'risk-rep-late' => ['title' => t('risk.late_orders'), 'subtitle' => $scope, 'icon' => 'alarm-clock',
        'headers' => [t('purchases.order'), t('fields.supplier_id'), t('fields.site_id'), 'EDB', t('risk.expected_on'), t('risk.days_late_n'), t('fields.amount')],
        'types' => ['text', 'text', 'text', 'text', 'text', 'num', 'money'],
        'rows' => array_map(static fn (array $o): array => [$o['reference'], $o['supplier'], $o['site'], $o['request_reference'], format_date($o['expected_on']), (int) $o['days_late'], (float) $o['total_amount']], $lateOrders),
        'links' => array_map(static fn (array $o): string => url('/purchases/' . $o['id']), $lateOrders)],
    'risk-rep-stockouts' => $report + ['icon' => 'package-x', 'links' => array_map(static fn (array $r): string => url('/parts/' . $r['part_id']), $stockouts)],
    'risk-rep-stale' => ['title' => t('risk.kpi_stale'), 'subtitle' => $scope, 'icon' => 'hourglass',
        'headers' => ['EDB', t('fields.subject'), t('fields.site_id'), t('risk.approved_on'), t('risk.waiting_days')],
        'types' => ['text', 'text', 'text', 'text', 'num'],
        'rows' => array_map(static fn (array $r): array => [$r['reference'], $r['subject'], $r['site'], format_date($r['approved_at']), (int) $r['days']], $staleRequests),
        'links' => array_map(static fn (array $r): string => url('/edb/' . $r['id']), $staleRequests), 'page' => url('/edb', ['status' => 'approved'])],
    'risk-rep-suppliers' => ['title' => t('risk.suppliers_delays'), 'subtitle' => $scope, 'icon' => 'truck',
        'headers' => [t('fields.supplier_id'), t('risk.orders'), t('risk.received'), t('risk.avg_days_n'), t('risk.max_days_n'), t('risk.on_time_pct'), t('risk.late_open')],
        'types' => ['text', 'num', 'num', 'num', 'num', 'num', 'num'],
        'rows' => array_map(static fn (array $s): array => [$s['code'] . ' – ' . $s['name'], (int) $s['orders'], (int) $s['received'],
            $s['avg_days'] === null ? null : round((float) $s['avg_days'], 1), $s['max_days'] === null ? null : (float) $s['max_days'],
            $s['on_time_rate'] === null ? null : round((float) $s['on_time_rate'], 1), (int) $s['late_open']], $suppliers)],
    'risk-rep-duplicates' => $anomalyReport(t('risk.kri_duplicates'), $anomalyRows(true)),
    'risk-rep-fiscal' => $anomalyReport(t('risk.kri_fiscal'), $anomalyRows(false)),
];
$open = static fn (string $id): string => $reports[$id]['rows'] !== [] ? ' role="button" tabindex="0" data-report="' . e($id) . '"' : '';
$drillAttr = static fn (array $spec): string => ' role="button" tabindex="0" data-drill="' . e(json_encode($spec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '"';
$siteParam = $siteId !== null ? ['site_id' => (string) $siteId] : [];
$documentsDrill = $controls['can_documents'] && $controls['documents'] > 0 ? $drillAttr(['table' => 'documents', 'source' => url('/documents/data'), 'title' => t('risk.kri_documents'),
    'params' => ['state' => 'expired'] + $siteParam, 'page' => url('/documents', ['state' => 'expired'] + $siteParam), 'row' => url('/equipment/{equipment_id}'), 'chips' => []]) : '';
$deniedDrill = ($controls['denied'] ?? 0) > 0 ? $drillAttr(['table' => 'activity', 'source' => url('/activity/data'), 'title' => t('risk.kri_denied'),
    'params' => ['action' => 'access_denied', 'from' => date('Y-m-d', (int) strtotime('-30 days'))], 'page' => url('/activity', ['action' => 'access_denied']), 'row' => '', 'chips' => []]) : '';
?>
<?php foreach ($reports as $id => $rep): ?><?php if ($rep['rows'] !== []): ?><script type="application/json" id="<?= e($id) ?>"><?= json_for_html($rep) ?></script><?php endif; ?><?php endforeach; ?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="shield-alert"></i></span>
        <div><h1><?= e(t('risk.title')) ?></h1></div>
    </div>
    <?php if (count($sites) > 1): ?>
    <div class="page-header__actions">
        <form method="get" action="<?= e(url('/purchases/risks')) ?>">
            <select name="site_id" class="input" data-autosubmit aria-label="<?= e(t('fields.site_id')) ?>">
                <option value=""><?= e(t('common.all_sites')) ?></option>
                <?php foreach ($sites as $s): ?><option value="<?= e($s['id']) ?>"<?= (int) $siteId === (int) $s['id'] ? ' selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?>
            </select>
        </form>
    </div>
    <?php endif; ?>
</div>

<div class="risk-strip" title="<?= e(t('risk.subtitle')) ?>">
    <div class="edb-stat<?= $tone((int) $kpis['late_orders']) ?>"<?= $open('risk-rep-late') ?>><span><?= e(t('risk.kpi_late')) ?></span><strong><?= e($count((int) $kpis['late_orders'])) ?></strong>
        <?php if ($kpis['late_orders'] > 0): ?><em><?= e(t('risk.kpi_late_hint', ['amount' => format_money($kpis['late_amount'])])) ?></em><?php endif; ?></div>
    <div class="edb-stat<?= $tone((int) $kpis['stockouts']) ?>"<?= $open('risk-rep-stockouts') ?>><span><?= e(t('risk.kpi_stockouts')) ?></span><strong><?= e($count((int) $kpis['stockouts'])) ?></strong></div>
    <a class="edb-stat<?= $tone((int) $kpis['stale_edb']) ?>" href="<?= e(url('/edb', ['status' => 'approved'])) ?>"<?= $open('risk-rep-stale') ?>><span><?= e(t('risk.kpi_stale')) ?></span><strong><?= e($count((int) $kpis['stale_edb'])) ?></strong></a>
    <div class="edb-stat<?= $kpis['avg_lead_days'] === null ? ' edb-stat--off' : '' ?>"<?= $open('risk-rep-suppliers') ?>><span><?= e(t('risk.kpi_lead')) ?></span><strong><?= e($days($kpis['avg_lead_days'])) ?></strong></div>
    <div class="edb-stat<?= $kpis['on_time_rate'] === null ? ' edb-stat--off' : '' ?>"<?= $open('risk-rep-suppliers') ?>><span><?= e(t('risk.kpi_on_time')) ?></span><strong><?= e($pct($kpis['on_time_rate'])) ?></strong></div>
</div>

<h2 class="risk-kicker" id="controls"><?= e(t('risk.controls')) ?></h2>
<div class="risk-strip risk-strip--kri">
    <a class="edb-stat<?= $tone((int) $controls['documents']) ?>" href="<?= e(url('/documents', ['state' => 'expired'])) ?>"<?= $documentsDrill ?>><span><?= e(t('risk.kri_documents')) ?></span><strong><?= e($count((int) $controls['documents'])) ?></strong></a>
    <?php if ($controls['duplicates'] !== null): ?>
        <a class="edb-stat<?= $tone((int) $controls['duplicates']) ?>" href="<?= e($vatLink) ?>" title="<?= e(t('risk.kri_twelve_months')) ?>"<?= $open('risk-rep-duplicates') ?>><span><?= e(t('risk.kri_duplicates')) ?></span><strong><?= e($count((int) $controls['duplicates'])) ?></strong></a>
        <a class="edb-stat<?= $tone((int) $controls['fiscal']) ?>" href="<?= e($vatLink) ?>" title="<?= e(t('risk.kri_twelve_months')) ?>"<?= $open('risk-rep-fiscal') ?>><span><?= e(t('risk.kri_fiscal')) ?></span><strong><?= e($count((int) $controls['fiscal'])) ?></strong></a>
    <?php endif; ?>
    <?php if ($controls['denied'] !== null): ?>
        <a class="edb-stat<?= $tone((int) $controls['denied']) ?>" href="<?= e(url('/activity', ['action' => 'access_denied'])) ?>" title="<?= e(t('risk.kri_failed', ['count' => $controls['failed']])) ?>"<?= $deniedDrill ?>><span><?= e(t('risk.kri_denied')) ?></span><strong><?= e($count((int) $controls['denied'])) ?></strong></a>
    <?php endif; ?>
    <div class="edb-stat edb-stat--off" title="<?= e(t('risk.kri_sync_hint')) ?>"><span><?= e(t('risk.kri_sync')) ?></span><strong>—</strong></div>
</div>

<section class="card po-card" data-panes>
    <div class="card__title">
        <nav class="chips po-chips" aria-label="<?= e(t('risk.title')) ?>">
            <a class="chip-btn" data-value="stockouts" href="#stockouts" aria-pressed="<?= $shown === 'stockouts' ? 'true' : 'false' ?>"><?= e(t('risk.stockouts')) ?> <b><?= e($sizes['stockouts']) ?></b></a>
            <a class="chip-btn" data-value="late-orders" href="#late-orders" aria-pressed="<?= $shown === 'late-orders' ? 'true' : 'false' ?>"><?= e(t('risk.late_orders')) ?> <b><?= e($sizes['late-orders']) ?></b></a>
            <a class="chip-btn" data-value="suppliers" href="#suppliers" aria-pressed="<?= $shown === 'suppliers' ? 'true' : 'false' ?>"><?= e(t('risk.suppliers')) ?> <b><?= e($sizes['suppliers']) ?></b></a>
            <a class="chip-btn" data-value="parts" href="#parts" aria-pressed="<?= $shown === 'parts' ? 'true' : 'false' ?>"><?= e(t('risk.parts')) ?> <b><?= e($sizes['parts']) ?></b></a>
        </nav>
        <div class="risk-tools">
            <span data-pane="stockouts"<?= $shown === 'stockouts' ? '' : ' hidden' ?>>
                <?php if ($stockouts !== []): ?><?= $view->partial('finance/vat/_export', ['id' => 'risk-stockouts-export', 'report' => $report]) ?><?php endif; ?>
                <span class="edb-help" tabindex="0" title="<?= e(t('risk.stockouts_hint')) ?>" aria-label="<?= e(t('risk.stockouts_hint')) ?>"><i data-lucide="info"></i></span>
            </span>
            <span data-pane="suppliers"<?= $shown === 'suppliers' ? '' : ' hidden' ?>><span class="edb-help" tabindex="0" title="<?= e(t('risk.suppliers_hint')) ?>" aria-label="<?= e(t('risk.suppliers_hint')) ?>"><i data-lucide="info"></i></span></span>
            <span data-pane="parts"<?= $shown === 'parts' ? '' : ' hidden' ?>><span class="edb-help" tabindex="0" title="<?= e(t('risk.parts_hint')) ?>" aria-label="<?= e(t('risk.parts_hint')) ?>"><i data-lucide="info"></i></span></span>
        </div>
    </div>

    <div id="stockouts" data-pane="stockouts"<?= $shown === 'stockouts' ? '' : ' hidden' ?>>
        <?php if ($stockouts === []): ?><p class="empty"><?= e(t('common.none')) ?></p><?php else: ?>
        <div class="table-wrap"><table class="table table--compact">
            <thead><tr><th><?= e(t('stock.article')) ?></th><th class="num"><?= e(t('risk.available')) ?></th><th class="num"><?= e(t('risk.cover')) ?></th>
                <th class="num"><?= e(t('risk.lead')) ?></th><th class="num"><?= e(t('risk.incoming')) ?></th><th class="num"><?= e(t('risk.shortage')) ?></th></tr></thead>
            <tbody>
            <?php foreach ($stockouts as $r): ?>
                <tr>
                    <td><span class="badge badge--<?= $r['level'] === 'critical' ? 'critical' : 'high' ?>"><?= e($levelLabels[$r['level']]) ?></span> <strong><?= e($r['reference']) ?></strong> – <?= e($r['name']) ?><br><span class="muted small"><?= e($r['site']) ?></span></td>
                    <td class="num nowrap" data-order="<?= e((float) $r['available']) ?>"><?= e(format_qty($r['available'])) ?> <?= e($r['unit']) ?><?php if ((float) $r['min_quantity'] > 0): ?><br><span class="muted small">min <?= e(format_qty($r['min_quantity'])) ?></span><?php endif; ?></td>
                    <td class="num nowrap" data-order="<?= e($r['cover_days'] ?? 99999) ?>"><?= e($days($r['cover_days'])) ?></td>
                    <td class="num nowrap" data-order="<?= e((float) $r['lead_days']) ?>"<?= (int) $r['lead_default'] === 1 ? ' title="' . e(t('risk.lead_default')) . '"' : '' ?>><?= e($days($r['lead_days'])) ?><?= (int) $r['lead_default'] === 1 ? '<span class="muted"> *</span>' : '' ?></td>
                    <td class="num nowrap" data-order="<?= e((float) $r['incoming']) ?>"><?= (float) $r['incoming'] > 0 ? e(format_qty($r['incoming'])) : '—' ?></td>
                    <td class="num nowrap" data-order="<?= e((float) $r['shortage']) ?>"><strong><?= e(format_qty($r['shortage'])) ?></strong></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php endif; ?>
    </div>

    <div id="late-orders" data-pane="late-orders"<?= $shown === 'late-orders' ? '' : ' hidden' ?>>
        <?php if ($lateOrders === []): ?><p class="empty"><?= e(t('common.none')) ?></p><?php else: ?>
        <div class="table-wrap"><table class="table table--compact">
            <thead><tr><th><?= e(t('purchases.order')) ?></th><th><?= e(t('fields.supplier_id')) ?></th><th><?= e(t('risk.expected_on')) ?></th>
                <th class="num"><?= e(t('risk.days_late')) ?></th><th class="num"><?= e(t('fields.amount')) ?></th></tr></thead>
            <tbody>
            <?php foreach ($lateOrders as $o): ?>
                <tr>
                    <td><a href="<?= e(url('/purchases/' . $o['id'])) ?>"><strong><?= e($o['reference']) ?></strong></a><?php if ($o['urgency'] !== 'normal'): ?> <span class="chip chip--bad"><?= e(t('urgency.' . $o['urgency'])) ?></span><?php endif; ?>
                        <br><a class="muted small" href="<?= e(url('/edb/' . $o['request_id'])) ?>"><?= e($o['request_reference']) ?></a></td>
                    <td><?= e($o['supplier']) ?><br><span class="muted small"><?= e($o['site']) ?></span></td>
                    <td class="nowrap" data-order="<?= e($o['expected_on']) ?>"><?= e(format_date($o['expected_on'])) ?></td>
                    <td class="num" data-order="<?= e((int) $o['days_late']) ?>"><span class="badge badge--<?= (int) $o['days_late'] > 14 ? 'critical' : 'high' ?>"><?= e($days($o['days_late'])) ?></span></td>
                    <td class="num nowrap" data-order="<?= e((float) $o['total_amount']) ?>"><?= e(format_money($o['total_amount'])) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php endif; ?>
    </div>

    <div id="suppliers" data-pane="suppliers"<?= $shown === 'suppliers' ? '' : ' hidden' ?>>
        <?php if ($suppliers === []): ?><p class="empty"><?= e(t('common.none')) ?></p><?php else: ?>
        <div class="table-wrap"><table class="table table--compact">
            <thead><tr><th><?= e(t('fields.supplier_id')) ?></th><th class="num"><?= e(t('risk.received')) ?></th><th class="num"><?= e(t('risk.avg_days')) ?></th>
                <th class="num"><?= e(t('risk.max_days')) ?></th><th class="num"><?= e(t('risk.on_time')) ?></th><th class="num"><?= e(t('risk.late_open')) ?></th></tr></thead>
            <tbody>
            <?php foreach ($suppliers as $s): ?>
                <tr>
                    <td><strong><?= e($s['code']) ?></strong> – <?= e($s['name']) ?></td>
                    <td class="num nowrap" data-order="<?= e((int) $s['received']) ?>"><?= e((int) $s['received']) ?> <span class="muted">/ <?= e((int) $s['orders']) ?></span></td>
                    <td class="num nowrap" data-order="<?= e($s['avg_days'] ?? -1) ?>"><strong><?= e($days($s['avg_days'])) ?></strong></td>
                    <td class="num nowrap" data-order="<?= e($s['max_days'] ?? -1) ?>"><?= e($days($s['max_days'])) ?></td>
                    <td class="num" data-order="<?= e($s['on_time_rate'] ?? -1) ?>"><?php if ($s['on_time_rate'] === null): ?>—<?php else: ?><span class="badge badge--<?= (float) $s['on_time_rate'] >= 80 ? 'available' : ((float) $s['on_time_rate'] >= 50 ? 'high' : 'critical') ?>"><?= e($pct($s['on_time_rate'])) ?></span><?php endif; ?></td>
                    <td class="num" data-order="<?= e((int) $s['late_open']) ?>"><?php if ((int) $s['late_open'] > 0): ?><span class="chip chip--bad"><?= e((int) $s['late_open']) ?></span><?php else: ?>—<?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php endif; ?>
    </div>

    <div id="parts" data-pane="parts"<?= $shown === 'parts' ? '' : ' hidden' ?>>
        <?php if ($partDelays === []): ?><p class="empty"><?= e(t('common.none')) ?></p><?php else: ?>
        <div class="table-wrap"><table class="table table--compact">
            <thead><tr><th><?= e(t('stock.article')) ?></th><th class="num"><?= e(t('risk.lines')) ?></th><th class="num"><?= e(t('risk.avg_days')) ?></th>
                <th class="num"><?= e(t('risk.from_stock')) ?></th><th class="num"><?= e(t('risk.from_transfer')) ?></th><th class="num"><?= e(t('risk.from_purchase')) ?></th><th class="num"><?= e(t('risk.max_days')) ?></th></tr></thead>
            <tbody>
            <?php foreach ($partDelays as $p): ?>
                <tr>
                    <td><strong><?= e($p['reference']) ?></strong> – <?= e($p['name']) ?></td>
                    <td class="num"><?= e((int) $p['line_count']) ?></td>
                    <td class="num nowrap" data-order="<?= e($p['avg_days'] ?? -1) ?>"><strong><?= e($days($p['avg_days'])) ?></strong></td>
                    <td class="num nowrap" data-order="<?= e($p['stock_days'] ?? -1) ?>"><?= e($days($p['stock_days'])) ?></td>
                    <td class="num nowrap" data-order="<?= e($p['transfer_days'] ?? -1) ?>"><?= e($days($p['transfer_days'])) ?></td>
                    <td class="num nowrap" data-order="<?= e($p['purchase_days'] ?? -1) ?>"><?= e($days($p['purchase_days'])) ?></td>
                    <td class="num nowrap" data-order="<?= e($p['max_days'] ?? -1) ?>"><?= e($days($p['max_days'])) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php endif; ?>
    </div>
</section>
