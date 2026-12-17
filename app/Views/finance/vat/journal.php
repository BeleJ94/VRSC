<?php /** Journal des achats : une ligne par facture ou note. @var string $from  @var string $to  @var array $sites  @var int|null $siteId */ ?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="book-open"></i></span>
        <div><h1><?= e(t('vat.journal')) ?></h1><div class="page-title__meta"><span><?= e(t('vat.journal_hint')) ?></span></div></div>
    </div>
    <div class="page-header__actions"><?= $view->partial('partials/export_buttons', ['table' => 'vat_journal', 'exportTitle' => t('vat.journal')]) ?></div>
</div>
<?= $view->partial('finance/vat/_nav', ['active' => 'journal']) ?>
<section class="card">
    <form class="filters" data-filters-for="vat_journal"><?= $view->partial('finance/vat/_filters', ['from' => $from, 'to' => $to, 'sites' => $sites, 'siteId' => $siteId]) ?></form>
    <div class="table-wrap"><table class="display" style="width:100%" data-table="vat_journal" data-export-statement data-source="<?= e(url('/finance/vat/journal/data')) ?>" data-row-link="{!link}"></table></div>
</section>
