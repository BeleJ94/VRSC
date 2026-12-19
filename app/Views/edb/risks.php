<?php
/**
 * Délais d'approvisionnement et indicateurs de risque (KRI).
 * @var int|null $siteId  @var array $sites  @var array $kpis  @var array $lateOrders  @var array $stockouts  @var array $suppliers  @var array $partDelays  @var array $controls
 */
$days = static fn (mixed $v): string => $v === null ? '—' : t('risk.days', ['n' => format_number((float) $v, fmod((float) $v, 1.0) == 0.0 ? 0 : 1)]);
$pct = static fn (mixed $v): string => $v === null ? '—' : format_number((float) $v, 1) . ' %';
$levelLabels = ['critical' => t('risk.level_critical'), 'high' => t('risk.level_high')];
$report = ['title' => t('risk.stockouts'), 'subtitle' => t('risk.subtitle'),
    'headers' => [t('stock.article'), t('fields.site_id'), t('risk.available'), t('risk.daily'), t('risk.cover'), t('risk.lead'), t('risk.incoming'), t('risk.shortage')],
    'types' => ['text', 'text', 'num', 'num', 'num', 'num', 'num', 'num'],
    'rows' => array_map(static fn (array $r): array => [$r['reference'] . ' – ' . $r['name'], $r['site'], (float) $r['available'], round((float) $r['daily'], 2),
        $r['cover_days'], (float) $r['lead_days'], (float) $r['incoming'], (float) $r['shortage']], $stockouts)];
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="shield-alert"></i></span>
        <div><h1><?= e(t('risk.title')) ?></h1><div class="page-title__meta"><span><?= e(t('risk.subtitle')) ?></span></div></div>
    </div>
    <div class="page-header__actions">
        <form method="get" action="<?= e(url('/purchases/risks')) ?>" class="filters">
            <div class="field"><label for="r-site"><?= e(t('fields.site_id')) ?></label>
                <select id="r-site" name="site_id" class="input" data-autosubmit>
                    <option value=""><?= e(t('common.all')) ?></option>
                    <?php foreach ($sites as $s): ?><option value="<?= e($s['id']) ?>"<?= (int) $siteId === (int) $s['id'] ? ' selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?>
                </select></div>
            <div class="field"><button type="submit" class="btn"><i data-lucide="filter"></i><?= e(t('stock.w_filter')) ?></button></div>
        </form>
    </div>
</div>

<div class="kpis kpis--compact">
    <div class="kpi<?= $kpis['late_orders'] > 0 ? ' kpi--warn' : '' ?>"><div class="kpi__label"><?= e(t('risk.kpi_late')) ?></div><div class="kpi__value"><?= e((string) $kpis['late_orders']) ?></div>
        <div class="kpi__hint"><?= e(t('risk.kpi_late_hint', ['amount' => format_money($kpis['late_amount'])])) ?></div></div>
    <div class="kpi<?= $kpis['stockouts'] > 0 ? ' kpi--warn' : '' ?>"><div class="kpi__label"><?= e(t('risk.kpi_stockouts')) ?></div><div class="kpi__value"><?= e((string) $kpis['stockouts']) ?></div></div>
    <div class="kpi"><div class="kpi__label"><?= e(t('risk.kpi_lead')) ?></div><div class="kpi__value"><?= e($days($kpis['avg_lead_days'])) ?></div></div>
    <div class="kpi"><div class="kpi__label"><?= e(t('risk.kpi_on_time')) ?></div><div class="kpi__value"><?= e($pct($kpis['on_time_rate'])) ?></div></div>
    <div class="kpi<?= $kpis['stale_edb'] > 0 ? ' kpi--warn' : '' ?>"><div class="kpi__label"><?= e(t('risk.kpi_stale')) ?></div><div class="kpi__value"><a href="<?= e(url('/edb', ['status' => 'approved'])) ?>"><?= e((string) $kpis['stale_edb']) ?></a></div></div>
</div>

<section class="card" id="controls">
    <div class="card__title"><h2><?= e(t('risk.controls')) ?></h2></div>
    <p class="muted small"><?= e(t('risk.controls_hint')) ?></p>
    <div class="kpis kpis--compact">
        <div class="kpi<?= $controls['documents'] > 0 ? ' kpi--warn' : '' ?>"><div class="kpi__label"><?= e(t('risk.kri_documents')) ?></div>
            <div class="kpi__value"><a href="<?= e(url('/documents', ['state' => 'expired'])) ?>"><?= e((string) $controls['documents']) ?></a></div></div>
        <?php if ($controls['duplicates'] !== null): ?>
            <?php $vatLink = url('/finance/vat/anomalies', ['from' => $controls['from'], 'to' => $controls['to']]); ?>
            <div class="kpi<?= $controls['duplicates'] > 0 ? ' kpi--warn' : '' ?>"><div class="kpi__label"><?= e(t('risk.kri_duplicates')) ?></div>
                <div class="kpi__value"><a href="<?= e($vatLink) ?>"><?= e((string) $controls['duplicates']) ?></a></div><div class="kpi__hint"><?= e(t('risk.kri_twelve_months')) ?></div></div>
            <div class="kpi<?= $controls['fiscal'] > 0 ? ' kpi--warn' : '' ?>"><div class="kpi__label"><?= e(t('risk.kri_fiscal')) ?></div>
                <div class="kpi__value"><a href="<?= e($vatLink) ?>"><?= e((string) $controls['fiscal']) ?></a></div><div class="kpi__hint"><?= e(t('risk.kri_twelve_months')) ?></div></div>
        <?php endif; ?>
        <?php if ($controls['denied'] !== null): ?>
            <div class="kpi<?= $controls['denied'] > 0 ? ' kpi--warn' : '' ?>"><div class="kpi__label"><?= e(t('risk.kri_denied')) ?></div>
                <div class="kpi__value"><a href="<?= e(url('/activity', ['action' => 'access_denied'])) ?>"><?= e((string) $controls['denied']) ?></a></div>
                <div class="kpi__hint"><?= e(t('risk.kri_failed', ['count' => $controls['failed']])) ?></div></div>
        <?php endif; ?>
        <div class="kpi"><div class="kpi__label"><?= e(t('risk.kri_sync')) ?></div><div class="kpi__value">—</div><div class="kpi__hint"><?= e(t('risk.kri_sync_hint')) ?></div></div>
    </div>
</section>

<section class="card" id="stockouts">
    <div class="card__title"><h2><?= e(t('risk.stockouts')) ?></h2><div><?= $view->partial('finance/vat/_export', ['id' => 'risk-stockouts-export', 'report' => $report]) ?></div></div>
    <?php if ($stockouts === []): ?><p class="empty"><?= e(t('common.none')) ?></p><?php else: ?>
    <div class="table-wrap"><table class="table table--compact">
        <thead><tr><th><?= e(t('stock.article')) ?></th><th><?= e(t('fields.site_id')) ?></th><th class="dt-right"><?= e(t('risk.available')) ?></th><th class="dt-right"><?= e(t('risk.daily')) ?></th>
            <th class="dt-right"><?= e(t('risk.cover')) ?></th><th class="dt-right"><?= e(t('risk.lead')) ?></th><th class="dt-right"><?= e(t('risk.incoming')) ?></th><th class="dt-right"><?= e(t('risk.shortage')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($stockouts as $r): ?>
            <tr>
                <td><span class="badge badge--<?= $r['level'] === 'critical' ? 'critical' : 'high' ?>"><?= e($levelLabels[$r['level']]) ?></span> <strong><?= e($r['reference']) ?></strong> – <?= e($r['name']) ?></td>
                <td><?= e($r['site']) ?></td>
                <td class="dt-right"><?= e(format_qty($r['available'])) ?> <?= e($r['unit']) ?><?php if ((float) $r['min_quantity'] > 0): ?><br><span class="muted small">min <?= e(format_qty($r['min_quantity'])) ?></span><?php endif; ?></td>
                <td class="dt-right"><?= e(format_number((float) $r['daily'], 2)) ?></td>
                <td class="dt-right"><?= e($days($r['cover_days'])) ?></td>
                <td class="dt-right"><?= e($days($r['lead_days'])) ?><?php if ((int) $r['lead_default'] === 1): ?><br><span class="muted small"><?= e(t('risk.lead_default')) ?></span><?php endif; ?></td>
                <td class="dt-right"><?= (float) $r['incoming'] > 0 ? e(format_qty($r['incoming'])) : '—' ?></td>
                <td class="dt-right"><strong><?= e(format_qty($r['shortage'])) ?></strong></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
    <p class="hint small"><?= e(t('risk.stockouts_hint')) ?></p>
</section>

<section class="card" id="late-orders">
    <div class="card__title"><h2><?= e(t('risk.late_orders')) ?></h2></div>
    <?php if ($lateOrders === []): ?><p class="empty"><?= e(t('common.none')) ?></p><?php else: ?>
    <div class="table-wrap"><table class="table table--compact">
        <thead><tr><th><?= e(t('fields.reference')) ?></th><th><?= e(t('fields.supplier_id')) ?></th><th><?= e(t('fields.site_id')) ?></th><th>EDB</th>
            <th><?= e(t('risk.expected_on')) ?></th><th class="dt-right"><?= e(t('risk.days_late')) ?></th><th class="dt-right"><?= e(t('fields.amount')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($lateOrders as $o): ?>
            <tr>
                <td><a href="<?= e(url('/purchases/' . $o['id'])) ?>"><?= e($o['reference']) ?></a><br><span class="muted small"><?= e(t('order_status.' . $o['status'])) ?></span></td>
                <td><?= e($o['supplier']) ?></td>
                <td><?= e($o['site']) ?></td>
                <td><a href="<?= e(url('/edb/' . $o['request_id'])) ?>"><?= e($o['request_reference']) ?></a><?php if ($o['urgency'] !== 'normal'): ?> <span class="badge badge--high"><?= e(t('urgency.' . $o['urgency'])) ?></span><?php endif; ?></td>
                <td><?= e(format_date($o['expected_on'])) ?></td>
                <td class="dt-right"><span class="badge badge--<?= (int) $o['days_late'] > 14 ? 'critical' : 'high' ?>"><?= e($days($o['days_late'])) ?></span></td>
                <td class="dt-right"><?= e(format_money($o['total_amount'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>

<section class="card" id="suppliers">
    <div class="card__title"><h2><?= e(t('risk.suppliers')) ?></h2></div>
    <?php if ($suppliers === []): ?><p class="empty"><?= e(t('common.none')) ?></p><?php else: ?>
    <div class="table-wrap"><table class="table table--compact">
        <thead><tr><th><?= e(t('fields.supplier_id')) ?></th><th class="dt-right"><?= e(t('risk.orders')) ?></th><th class="dt-right"><?= e(t('risk.received')) ?></th>
            <th class="dt-right"><?= e(t('risk.avg_days')) ?></th><th class="dt-right"><?= e(t('risk.max_days')) ?></th><th class="dt-right"><?= e(t('risk.on_time')) ?></th><th class="dt-right"><?= e(t('risk.late_open')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($suppliers as $s): ?>
            <tr>
                <td><strong><?= e($s['code']) ?></strong> – <?= e($s['name']) ?></td>
                <td class="dt-right"><?= e((string) (int) $s['orders']) ?></td>
                <td class="dt-right"><?= e((string) (int) $s['received']) ?></td>
                <td class="dt-right"><?= e($days($s['avg_days'])) ?></td>
                <td class="dt-right"><?= e($days($s['max_days'])) ?></td>
                <td class="dt-right"><?php if ($s['on_time_rate'] === null): ?>—<?php else: ?><span class="badge badge--<?= (float) $s['on_time_rate'] >= 80 ? 'available' : ((float) $s['on_time_rate'] >= 50 ? 'high' : 'critical') ?>"><?= e($pct($s['on_time_rate'])) ?></span><?php endif; ?></td>
                <td class="dt-right"><?= (int) $s['late_open'] > 0 ? '<span class="badge badge--critical">' . e((string) (int) $s['late_open']) . '</span>' : '—' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
    <p class="hint small"><?= e(t('risk.suppliers_hint')) ?></p>
</section>

<section class="card" id="parts">
    <div class="card__title"><h2><?= e(t('risk.parts')) ?></h2></div>
    <?php if ($partDelays === []): ?><p class="empty"><?= e(t('common.none')) ?></p><?php else: ?>
    <div class="table-wrap"><table class="table table--compact">
        <thead><tr><th><?= e(t('stock.article')) ?></th><th class="dt-right"><?= e(t('risk.lines')) ?></th><th class="dt-right"><?= e(t('risk.avg_days')) ?></th>
            <th class="dt-right"><?= e(t('risk.from_stock')) ?></th><th class="dt-right"><?= e(t('risk.from_transfer')) ?></th><th class="dt-right"><?= e(t('risk.from_purchase')) ?></th><th class="dt-right"><?= e(t('risk.max_days')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($partDelays as $p): ?>
            <tr>
                <td><strong><?= e($p['reference']) ?></strong> – <?= e($p['name']) ?></td>
                <td class="dt-right"><?= e((string) (int) $p['line_count']) ?></td>
                <td class="dt-right"><strong><?= e($days($p['avg_days'])) ?></strong></td>
                <td class="dt-right"><?= e($days($p['stock_days'])) ?></td>
                <td class="dt-right"><?= e($days($p['transfer_days'])) ?></td>
                <td class="dt-right"><?= e($days($p['purchase_days'])) ?></td>
                <td class="dt-right"><?= e($days($p['max_days'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
    <p class="hint small"><?= e(t('risk.parts_hint')) ?></p>
</section>
