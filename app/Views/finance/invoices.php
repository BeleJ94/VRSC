<?php
/**
 * Factures fournisseurs et suivi des impayés ; les notes de crédit et de débit sont déduites du reste à payer.
 * @var array $invoices  @var bool $unpaidOnly  @var bool $canRecord  @var bool $canRequest  @var string|null $due  @var array $dueCounts
 */
$dueLabels = ['overdue' => t('finance.due_overdue'), 'soon' => t('finance.due_soon', ['days' => \App\Repositories\FinanceRepository::DUE_SOON_DAYS])];
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="file-text"></i></span>
        <div>
            <h1><?= e(t('finance.invoices')) ?></h1>
            <div class="page-title__meta"><span><?= e(t('finance.invoices_subtitle')) ?></span></div>
        </div>
    </div>
    <?php if ($canRecord): ?><div class="page-header__actions"><a class="btn btn--primary" href="<?= e(url('/finance/invoices/create')) ?>"><i data-lucide="plus"></i><?= e(t('finance.invoice_new')) ?></a></div><?php endif; ?>
</div>
<?= $view->partial('finance/_tabs', ['active' => 'invoices']) ?>

<nav class="chips" aria-label="<?= e(t('fields.status')) ?>">
    <a class="chip-btn" aria-pressed="<?= $unpaidOnly || $due !== null ? 'false' : 'true' ?>" href="<?= e(url('/finance/invoices')) ?>"><?= e(t('common.all')) ?></a>
    <?php foreach ($dueLabels as $key => $label): ?>
        <a class="chip-btn" aria-pressed="<?= $due === $key ? 'true' : 'false' ?>" href="<?= e(url('/finance/invoices', ['due' => $key])) ?>"><?= e($label) ?><?php if ($dueCounts[$key] > 0): ?> <span class="badge badge--<?= $key === 'overdue' ? 'critical' : 'high' ?>"><?= e((string) $dueCounts[$key]) ?></span><?php endif; ?></a>
    <?php endforeach; ?>
    <a class="chip-btn" aria-pressed="<?= $unpaidOnly && $due === null ? 'true' : 'false' ?>" href="<?= e(url('/finance/invoices', ['unpaid' => 1])) ?>"><?= e(t('finance.unpaid_only')) ?></a>
</nav>

<section class="card">
    <?php if ($invoices === []): ?>
        <div class="empty-state"><i data-lucide="file-text"></i><p><?= e(t('finance.invoices_none')) ?></p></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th><?= e(t('fields.invoice_number')) ?></th>
                        <th><?= e(t('fields.supplier_id')) ?></th>
                        <th><?= e(t('purchases.order')) ?></th>
                        <th><?= e(t('fields.due_date')) ?></th>
                        <th class="num"><?= e(t('vat.net')) ?></th>
                        <th class="num"><?= e(t('vat.vat')) ?></th>
                        <th class="num"><?= e(t('vat.total')) ?></th>
                        <th class="num"><?= e(t('finance.paid')) ?></th>
                        <th class="num"><?= e(t('finance.unpaid')) ?></th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($invoices as $i): ?>
                        <?php $cancelled = $i['status'] === 'cancelled'; ?>
                        <tr>
                            <td><a href="<?= e(url('/finance/invoices/' . $i['id'])) ?>"><strong><?= e($i['invoice_number']) ?></strong></a><br><span class="muted small"><?= e(format_date($i['invoice_date'])) ?> · <?= e($i['site']) ?></span>
                                <?php if ($cancelled): ?><br><span class="badge badge--neutral"><?= e(t('order_status.cancelled')) ?></span> <span class="muted small"><?= e($i['cancel_reason']) ?></span><?php endif; ?>
                            </td>
                            <td><?= e($i['supplier']) ?></td>
                            <td><a href="<?= e(url('/purchases/' . $i['order_id'])) ?>"><?= e($i['order_reference']) ?></a><br><a class="muted small" href="<?= e(url('/edb/' . $i['request_id'])) ?>"><?= e($i['request_reference']) ?></a></td>
                            <td class="nowrap<?= !$cancelled && (float) $i['unpaid'] > 0 && $i['due_date'] !== null && (int) $i['overdue_days'] > 0 ? ' overdue' : '' ?>"><?= e($i['due_date'] ? format_date($i['due_date']) : '—') ?>
                                <?= $cancelled ? '' : $view->partial('finance/_due', ['invoice' => $i]) ?></td>
                            <td class="num"><?= e(format_money($i['net_amount'])) ?></td>
                            <td class="num"><?= e(format_money($i['vat_amount'])) ?></td>
                            <td class="num"><?= e(format_money($i['amount'])) ?>
                                <?php if ($i['currency_code'] !== currency_code()): ?><br><span class="muted small"><?= e(format_number($i['total_currency'], 2) . ' ' . $i['currency_code']) ?></span><?php endif; ?>
                                <?php if ((int) $i['notes_count'] > 0): ?><br><span class="muted small"><?= e(t('vat.notes_included', ['amount' => format_money($i['notes'])])) ?></span><?php endif; ?></td>
                            <td class="num"><?= e(format_money($i['paid'])) ?><?php if ((float) $i['in_progress'] > 0): ?><br><span class="muted small"><?= e(t('finance.in_progress', ['amount' => format_money($i['in_progress'])])) ?></span><?php endif; ?></td>
                            <td class="num"><strong><?= $cancelled ? '—' : e(format_money($i['unpaid'])) ?></strong></td>
                            <td class="num">
                                <?php if (!$cancelled && $canRequest && (float) $i['payable'] > 0): ?>
                                    <a class="btn btn--sm btn--primary" href="<?= e(url('/finance/payments/create', ['invoice_id' => $i['id']])) ?>"><i data-lucide="banknote"></i><?= e(t('finance.request_payment')) ?></a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
