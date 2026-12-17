<?php
/** TVA sur achats consolidée par fournisseur, site, projet ou mois. @var string $group  @var string $from  @var string $to  @var array $sites  @var int|null $siteId */
use App\Repositories\VatRepository;
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="layers"></i></span>
        <div><h1><?= e(t('vat.summary')) ?></h1><div class="page-title__meta"><span><?= e(t('vat.summary_hint')) ?></span></div></div>
    </div>
    <div class="page-header__actions"><?= $view->partial('partials/export_buttons', ['table' => 'vat_summary', 'exportTitle' => t('vat.summary')]) ?></div>
</div>
<?= $view->partial('finance/vat/_nav', ['active' => 'summary']) ?>
<section class="card">
    <form class="filters" data-filters-for="vat_summary">
        <div class="field">
            <label for="filter-group"><?= e(t('finance.group_by')) ?></label>
            <select id="filter-group" name="group" class="input" data-filter>
                <?php foreach (VatRepository::GROUPS as $g): ?><option value="<?= e($g) ?>"<?= $g === $group ? ' selected' : '' ?>><?= e(t('vat_group.' . $g)) ?></option><?php endforeach; ?>
            </select>
        </div>
        <?= $view->partial('finance/vat/_filters', ['from' => $from, 'to' => $to, 'sites' => $sites, 'siteId' => $siteId]) ?>
    </form>
    <div class="table-wrap"><table class="display" style="width:100%" data-table="vat_summary" data-export-statement data-source="<?= e(url('/finance/vat/summary/data')) ?>"></table></div>
</section>
