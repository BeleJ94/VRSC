<?php
/**
 * Vue Opérations : disponibilité, engins arrêtés, OT, préventif, EDB et stocks ; comparaison des sites, alertes, engins arrêtés et coûteux.
 * @var array $dash  @var array $period  @var int|null $siteId
 */
$k = $dash['kpis'];
$q = $siteId !== null ? ['site_id' => $siteId] : [];
$kpi = static fn (array $args): string => $view->partial('dashboard/_kpi', $args);
$asAttr = static fn (array $spec): string => ' data-drill="' . e(json_encode($spec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '"';
$equipment = static fn (array $p, string $title, array $chips = []): array => drill_spec('equipment', '/equipment/data', $title, $p + $q, '/equipment', '/equipment/{id}', $chips);
$wo = static fn (array $p, string $title): array => drill_spec('work_orders', '/work-orders/data', $title, $p + $q, '/work-orders', '/work-orders/{id}');
$costLines = static fn (array $p, string $title): array => drill_spec('drill_cost_lines', '/dashboard/drill/cost-lines', $title, $p + $q, '/costs', '{!link}', [], false);
$avail = $k['availability'];
$tone = static fn (?float $v): ?string => $v === null ? null : ($v >= 85 ? 'good' : ($v >= 70 ? 'warn' : 'bad'));
$downChips = array_map(static fn (string $st): array => ['label' => t('status.' . $st), 'params' => ['status' => $st]], ['breakdown', 'maintenance', 'waiting_part', 'immobilized', 'pending_release']);
$alertLabels = ['documents' => 'dashboard.alert_documents', 'fuel_alerts' => 'dashboard.alert_fuel', 'cost_missing' => 'dashboard.alert_cost_missing',
    'out_of_service' => 'dashboard.alert_out_of_service', 'in_transit' => 'dashboard.alert_in_transit'];
?>
<div class="xkpis">
    <?= $kpi(['label' => t('dashboard.availability'), 'value' => e(format_number($avail['value'], 1)) . '<small>%</small>', 'kpi' => $avail, 'url' => '/equipment',
        'hint' => t('dashboard.available_of', ['available' => $avail['available'], 'total' => $avail['total']]), 'tone' => $avail['total'] > 0 ? $tone($avail['value']) : null,
        'drill' => $equipment([], t('dashboard.availability'))]) ?>
    <?= $kpi(['label' => t('dashboard.kpi_down'), 'value' => e((string) (int) $k['down']['value']), 'kpi' => $k['down'], 'url' => '/equipment',
        'hint' => t('dashboard.hint_down', ['breakdown' => $k['down']['breakdown'], 'release' => $k['down']['pending_release']]), 'tone' => $k['down']['breakdown'] > 0 ? 'bad' : null,
        'drill' => $equipment(['status' => 'breakdown'], t('dashboard.kpi_down'), $downChips)]) ?>
    <?= $kpi(['label' => t('dashboard.open_work_orders'), 'value' => e((string) (int) $k['open']['value']), 'kpi' => $k['open'], 'url' => '/work-orders',
        'hint' => t('dashboard.hint_open_wo', ['critical' => $k['open']['critical'], 'overdue' => $k['open']['overdue']]), 'tone' => $k['open']['overdue'] > 0 ? 'bad' : null,
        'drill' => $wo(['status' => 'active'], t('dashboard.open_work_orders'))]) ?>
    <?= $kpi(['label' => t('dashboard.preventive_due'), 'value' => e((string) (int) $k['preventive']['value']), 'kpi' => $k['preventive'], 'url' => '/preventive',
        'hint' => t('dashboard.preventive_due_hint'), 'tone' => $k['preventive']['value'] > 0 ? 'warn' : null,
        'drill' => drill_spec('preventive', '/preventive/data', t('dashboard.preventive_due'), ['due' => '1'] + $q, '/preventive', '/preventive')]) ?>
    <?= $kpi(['label' => t('dashboard.kpi_edb_rate'), 'value' => $k['edb_rate']['empty'] ? '—' : e(format_number($k['edb_rate']['value'], 0)) . '<small>%</small>', 'kpi' => $k['edb_rate'], 'url' => '/edb/reports',
        'hint' => t('dashboard.hint_edb_rate', ['executed' => $k['edb_rate']['executed'], 'issued' => $k['edb_rate']['issued']]),
        'drill' => drill_spec('purchase_requests', '/edb/data', t('dashboard.kpi_edb_rate'), $q, '/edb', '/edb/{id}')]) ?>
    <?= $kpi(['label' => t('dashboard.ops_levels'), 'value' => e((string) (int) $k['levels']['value']), 'kpi' => $k['levels'], 'url' => '/stock',
        'hint' => t('dashboard.ops_levels_hint', ['out' => $k['levels']['out'], 'low' => $k['levels']['low']]), 'tone' => $k['levels']['out'] > 0 ? 'bad' : ($k['levels']['low'] > 0 ? 'warn' : null)]) ?>
</div>

<div class="xgrid">
    <section class="card xcard xgrid__wide">
        <div class="xcard__head"><h2><?= e(t('dashboard.sites_title')) ?></h2><a class="small" href="<?= e(url('/reports')) ?>"><?= e(t('common.see_all')) ?></a></div>
        <div class="table-wrap"><table class="table table--compact xtable">
            <thead><tr>
                <th><?= e(t('fields.site_id')) ?></th><th class="num"><?= e(t('dashboard.col_availability')) ?></th><th class="num"><?= e(t('dashboard.ops_down')) ?></th><th class="num"><?= e(t('dashboard.ops_wo')) ?></th>
                <th class="num"><?= e(t('dashboard.ops_overdue')) ?></th><th class="num"><?= e(t('dashboard.col_open_edb')) ?></th><th class="num"><?= e(t('dashboard.ops_low')) ?></th><th class="num"><?= e(t('dashboard.col_fleet_cost')) ?></th>
            </tr></thead>
            <tbody>
                <?php foreach ($dash['sites'] as $s): ?>
                    <tr>
                        <td><a href="<?= e(url('/sites/' . $s['id'])) ?>"><strong><?= e($s['name']) ?></strong></a><br><span class="muted small"><?= e(t('dashboard.equipment_count', ['count' => $s['equipment']])) ?></span></td>
                        <td class="num"><?= $s['availability'] !== null ? '<span class="xpill xpill--' . e((string) $tone($s['availability'])) . '">' . e(format_number($s['availability'], 0)) . ' %</span>' : '<span class="muted">—</span>' ?></td>
                        <?php foreach (['down', 'open_wo', 'overdue_wo', 'open_edb', 'low_stock'] as $col): ?><td class="num<?= (int) $s[$col] === 0 ? ' muted' : '' ?>"><?= e($s[$col]) ?></td><?php endforeach; ?>
                        <td class="num<?= $s['cost'] < 0.005 ? ' muted' : '' ?>"><?= e(format_money($s['cost'])) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>
    </section>

    <section class="card xcard xgrid__tall">
        <div class="xcard__head"><h2><?= e(t('dashboard.alerts_title')) ?></h2></div>
        <?php if ($dash['alerts'] === []): ?><p class="xempty"><i data-lucide="check-circle-2"></i><?= e(t('dashboard.no_alert')) ?></p><?php else: ?>
        <ul class="xalerts">
            <?php foreach ($dash['alerts'] as $a): ?>
                <li><a class="xalert xalert--<?= e($a['level']) ?>" href="<?= e(url($a['url'])) ?>"><i data-lucide="<?= e($a['icon']) ?>"></i><span><?= e(t($alertLabels[$a['key']], ['count' => $a['count'], 'period' => $a['period'] ?? ''])) ?></span><i data-lucide="chevron-right" class="xalert__go"></i></a></li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
        <div class="xcard__head"><h2><?= e(t('dashboard.down_title')) ?></h2></div>
        <?php if ($dash['down_list'] === []): ?><p class="xempty"><i data-lucide="check-circle-2"></i><?= e(t('dashboard.no_down')) ?></p><?php else: ?>
        <ul class="xlist">
            <?php foreach ($dash['down_list'] as $e): ?>
                <li class="xrow" role="button" tabindex="0"<?= peek($e['code'], $e['name'] . ' · ' . $e['site'], 'truck', [[t('fields.status'), t('status.' . $e['status']), 'warn'], [t('dashboard.since'), format_date($e['status_changed_at'], true)]], '/equipment/' . $e['id'], t('dashboard.open_equipment')) ?>>
                    <span class="xlist__main"><strong><?= e($e['code']) ?></strong><span class="muted small"><?= e($e['name']) ?> · <?= e($e['site']) ?></span></span><span class="xlist__side"><?= status_badge($e['status']) ?></span>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </section>

    <section class="card xcard xgrid__wide">
        <div class="xcard__head"><h2><?= e(t('dashboard.top_equipment')) ?></h2>
            <button type="button" class="link-btn small"<?= $asAttr($costLines(['from' => $period['from'], 'to' => $period['to']], t('dashboard.kpi_fleet_cost'))) ?>><?= e(t('common.see_all')) ?></button></div>
        <?php if ($dash['top_equipment'] === []): ?><p class="xempty"><?= e(t('costs.no_line')) ?></p><?php else: ?>
        <ul class="xlist">
            <?php foreach ($dash['top_equipment'] as $r): ?>
                <li><span class="xlist__main"><strong><?= e($r['code']) ?></strong><span class="muted small"><?= e($r['name']) ?> · <?= e($r['site']) ?></span></span><span class="xlist__side"><strong><?= e(format_money($r['total'])) ?></strong></span></li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </section>
</div>
