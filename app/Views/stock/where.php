<?php
/** Recherche d'un article dans tous les magasins. @var string $q  @var array $rows */
$report = ['title' => t('stock.where'), 'subtitle' => $q, 'headers' => [t('fields.reference'), t('fields.name'), t('fields.site_id'), t('stock.w_qty'), t('stock.w_reserved'), t('stock.w_available'), t('stock.in_transit')],
    'types' => ['text', 'text', 'text', 'number', 'number', 'number', 'number'],
    'rows' => array_map(static fn (array $r): array => [$r['reference'], $r['name'], $r['site'], (float) $r['quantity'], (float) $r['reserved'], (float) $r['available'], (float) $r['in_transit']], $rows)];
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="search"></i></span>
        <div><h1><?= e(t('stock.where')) ?></h1><div class="page-title__meta"><span><?= e(t('stock.where_subtitle')) ?></span></div></div>
    </div>
    <?php if ($rows !== []): ?><div class="page-header__actions"><?= $view->partial('finance/vat/_export', ['id' => 'stock-where-export', 'report' => $report]) ?></div><?php endif; ?>
</div>
<?= $view->partial('stock/_tabs', ['active' => 'where']) ?>
<section class="card">
    <form method="get" action="<?= e(url('/stock/where')) ?>" class="filters">
        <div class="field"><label for="where-q"><?= e(t('stock.where_search')) ?></label><input id="where-q" class="input" type="search" name="q" value="<?= e($q) ?>" minlength="2" autofocus></div>
        <div class="field"><button type="submit" class="btn btn--primary"><i data-lucide="search"></i><?= e(t('common.search')) ?></button></div>
    </form>
    <?php if ($q !== '' && $rows === []): ?><p class="empty"><?= e(t('common.none')) ?></p><?php endif; ?>
    <?php if ($rows !== []): ?>
    <div class="table-wrap">
        <table class="table table--compact">
            <thead><tr><th><?= e(t('fields.reference')) ?></th><th><?= e(t('fields.site_id')) ?></th><th class="dt-right"><?= e(t('stock.w_qty')) ?></th><th class="dt-right"><?= e(t('stock.w_reserved')) ?></th><th class="dt-right"><?= e(t('stock.w_available')) ?></th><th class="dt-right"><?= e(t('stock.in_transit')) ?></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): ?>
                <tr>
                    <td><a href="<?= e(url('/parts/' . $r['part_id'])) ?>"><strong><?= e($r['reference']) ?></strong></a><br><span class="muted small"><?= e($r['name']) ?></span></td>
                    <td><?= e($r['site']) ?><?php if ($r['location']): ?><br><span class="muted small"><?= e($r['location']) ?></span><?php endif; ?></td>
                    <td class="dt-right"><?= e(format_number($r['quantity'])) ?> <?= e($r['unit']) ?></td>
                    <td class="dt-right"><?= e(format_number($r['reserved'])) ?></td>
                    <td class="dt-right"><strong><?= e(format_number($r['available'])) ?></strong><?php if ((float) $r['quantity'] <= (float) $r['min_quantity']): ?><br><span class="badge badge--waiting_part"><?= e(t('stock.w_low')) ?></span><?php endif; ?></td>
                    <td class="dt-right"><?= (float) $r['in_transit'] > 0 ? e(format_number($r['in_transit'])) : '—' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>