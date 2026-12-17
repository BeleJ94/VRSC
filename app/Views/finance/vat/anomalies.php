<?php
/** Factures à vérifier avant la déclaration. @var array $rows  @var string $from  @var string $to  @var array $sites  @var int|null $siteId */
$serious = ['duplicate', 'supplier_credit', 'over_order', 'no_tax_id'];
$export = [
    'title' => t('vat.anomalies'), 'subtitle' => $from . ' – ' . $to,
    'headers' => [t('vat.anomaly'), t('fields.invoice_number'), t('fields.supplier_id'), t('fields.site_id'), t('vat.total'), t('vat.detail')],
    'types' => ['text', 'text', 'text', 'text', 'money', 'text'],
    'rows' => array_map(static fn (array $r): array => [t('vat_anomaly.' . $r['code']), $r['invoice_number'], $r['supplier'], $r['site'], $r['amount'], $r['detail']], $rows),
];
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="shield-alert"></i></span>
        <div><h1><?= e(t('vat.anomalies')) ?></h1><div class="page-title__meta"><span><?= e(t('vat.anomalies_hint')) ?></span></div></div>
    </div>
    <?php if ($rows !== []): ?><div class="page-header__actions"><?= $view->partial('finance/vat/_export', ['id' => 'vat-anomalies', 'report' => $export]) ?></div><?php endif; ?>
</div>
<?= $view->partial('finance/vat/_nav', ['active' => 'anomalies']) ?>
<section class="card">
    <form class="filters" method="get" action="<?= e(url('/finance/vat/anomalies')) ?>"><?= $view->partial('finance/vat/_filters', ['from' => $from, 'to' => $to, 'sites' => $sites, 'siteId' => $siteId]) ?></form>
    <?php if ($rows === []): ?>
        <div class="empty-state empty-state--ok"><i data-lucide="check-circle-2"></i><p><?= e(t('vat.no_anomaly')) ?></p></div>
    <?php else: ?>
        <div class="table-wrap"><table class="table">
            <thead><tr><?php foreach ($export['headers'] as $n => $h): ?><th<?= $n === 4 ? ' class="num"' : '' ?>><?= e($h) ?></th><?php endforeach; ?></tr></thead>
            <tbody>
                <?php foreach ($rows as $r): ?>
                    <tr>
                        <td><span class="badge badge--<?= in_array($r['code'], $serious, true) ? 'breakdown' : 'waiting_part' ?>"><?= e(t('vat_anomaly.' . $r['code'])) ?></span></td>
                        <td><a href="<?= e(url('/finance/invoices/' . $r['id'])) ?>"><strong><?= e($r['invoice_number']) ?></strong></a></td>
                        <td><?= e($r['supplier']) ?></td>
                        <td><?= e($r['site']) ?></td>
                        <td class="num"><?= e(format_money($r['amount'])) ?></td>
                        <td><?= e($r['detail']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
</section>
