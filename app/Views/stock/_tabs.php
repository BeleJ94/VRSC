<?php
/** Onglets du module Stocks. @var string $active */
$tabs = [
    'statement' => ['/stock', 'stock.tab_statement'],
    'journal' => ['/stock/journal', 'stock.tab_journal'],
    'where' => ['/stock/where', 'stock.tab_where'],
    'consumption' => ['/stock/consumption', 'stock.tab_consumption'],
    'transfers' => ['/stock/transfers', 'stock.tab_transfers'],
    'inventories' => ['/stock/inventories', 'stock.tab_inventories'],
    'periods' => ['/stock/periods', 'stock.tab_periods'],
];
?>
<nav class="chips" aria-label="<?= e(t('nav.stock')) ?>">
    <?php foreach ($tabs as $key => [$path, $label]): ?>
        <a class="chip-btn" aria-pressed="<?= $key === $active ? 'true' : 'false' ?>" href="<?= e(url($path)) ?>"><?= e(t($label)) ?></a>
    <?php endforeach; ?>
</nav>
