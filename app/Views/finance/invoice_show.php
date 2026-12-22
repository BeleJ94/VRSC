<?php
/**
 * Fiche d'une facture fournisseur ou d'une note : montants HT / TVA / TTC, lignes, notes, réceptions, paiements, pièces, historique.
 * @var array $invoice  @var array $lines  @var array $notes  @var array $payments  @var array $receipts  @var array $attachments  @var array $activity
 * @var bool $closed  @var bool $canCorrect  @var bool $canCancel  @var bool $canNote  @var bool $canRequest
 */
$i = $invoice;
$isInvoice = $i['doc_type'] === 'invoice';
$cancelled = $i['status'] === 'cancelled';
$foreign = $i['currency_code'] !== currency_code();
$inCurrency = static fn (mixed $v): string => format_number($v, 2) . ' ' . $i['currency_code'];
$base = '/finance/invoices/' . $i['id'];
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="file-text"></i></span>
        <div>
            <h1><?= e(t('invoice_type.' . $i['doc_type'])) ?> <?= e($i['invoice_number']) ?></h1>
            <div class="page-title__meta">
                <span><?= e($i['supplier']) ?> · <?= e(format_date($i['invoice_date'])) ?> · <?= e($i['site']) ?></span>
                <?php if ($cancelled): ?><span class="badge badge--neutral"><?= e(t('order_status.cancelled')) ?></span><?php endif; ?>
                <?php if ($closed): ?><span class="badge badge--maintenance"><?= e(t('vat.period_closed', ['period' => $i['vat_period']])) ?></span><?php endif; ?>
            </div>
        </div>
    </div>
    <div class="page-header__actions">
        <a class="btn" href="<?= e(url('/finance/invoices')) ?>"><i data-lucide="arrow-left"></i><?= e(t('common.back')) ?></a>
        <?php if ($canCorrect): ?><a class="btn" href="<?= e(url($base . '/edit')) ?>"><i data-lucide="pencil"></i><?= e(t('vat.correct')) ?></a><?php endif; ?>
        <?php if ($canNote): ?>
            <a class="btn" href="<?= e(url($base . '/notes/create', ['type' => 'credit_note'])) ?>"><i data-lucide="file-minus"></i><?= e(t('invoice_type.credit_note')) ?></a>
            <a class="btn" href="<?= e(url($base . '/notes/create', ['type' => 'debit_note'])) ?>"><i data-lucide="file-plus"></i><?= e(t('invoice_type.debit_note')) ?></a>
        <?php endif; ?>
        <?php if ($canRequest): ?><a class="btn btn--primary" href="<?= e(url('/finance/payments/create', ['invoice_id' => $i['id']])) ?>"><i data-lucide="banknote"></i><?= e(t('finance.request_payment')) ?></a><?php endif; ?>
    </div>
</div>

<?php if ($cancelled): ?><div class="alert alert--warning"><i data-lucide="ban"></i><span><?= e($i['cancel_reason']) ?></span></div><?php endif; ?>
<?php if ($lines === []): ?><div class="alert alert--warning"><i data-lucide="alert-triangle"></i><span><?= e(t('vat.no_breakdown')) ?></span></div><?php endif; ?>

<div class="kpis kpis--compact" data-kpis-report="#inv-doc-lines">
    <div class="kpi"><div class="kpi__label"><?= e(t('vat.net')) ?></div><div class="kpi__value"><?= e(format_money($i['net_amount'])) ?></div></div>
    <div class="kpi"><div class="kpi__label"><?= e(t('vat.vat')) ?></div><div class="kpi__value"><?= e(format_money($i['vat_amount'])) ?></div>
        <div class="kpi__hint"><?= e(t('vat.of_which_deductible', ['amount' => format_money($i['vat_deductible'])])) ?></div></div>
    <div class="kpi"><div class="kpi__label"><?= e(t('vat.total')) ?></div><div class="kpi__value"><?= e(format_money($i['amount'])) ?></div>
        <?php if ($foreign): ?><div class="kpi__hint"><?= e($inCurrency($i['total_currency'])) ?></div><?php endif; ?></div>
    <?php if ($isInvoice): ?>
        <div class="kpi"><div class="kpi__label"><?= e(t('finance.paid')) ?></div><div class="kpi__value"><?= e(format_money($i['paid'])) ?></div>
            <?php if ((float) $i['in_progress'] > 0): ?><div class="kpi__hint"><?= e(t('finance.in_progress', ['amount' => format_money($i['in_progress'])])) ?></div><?php endif; ?></div>
        <div class="kpi kpi--hero"><div class="kpi__label"><?= e(t('finance.unpaid')) ?></div><div class="kpi__value"><?= $cancelled ? '—' : e(format_money($i['unpaid'])) ?></div>
            <?php if ((int) $i['notes_count'] > 0): ?><div class="kpi__hint"><?= e(t('vat.notes_included', ['amount' => format_money($i['notes'])])) ?></div><?php endif; ?></div>
    <?php endif; ?>
</div>

<div class="grid grid--main-side">
    <div>
        <section class="card">
            <div class="card__title"><h2><?= e(t('vat.lines')) ?></h2></div>
            <?php if ($lines === []): ?>
                <p class="empty"><?= e(t('common.none')) ?></p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table table--compact" id="inv-doc-lines">
                        <thead><tr>
                            <th><?= e(t('vat.line_label')) ?></th><th class="num"><?= e(t('fields.quantity')) ?></th><th class="num"><?= e(t('vat.unit_price')) ?></th>
                            <th><?= e(t('vat.rate')) ?></th><th class="num"><?= e(t('vat.net')) ?></th><th class="num"><?= e(t('vat.vat')) ?></th>
                        </tr></thead>
                        <tbody>
                            <?php foreach ($lines as $l): ?>
                                <tr>
                                    <td><?= e($l['label']) ?></td>
                                    <td class="num"><?= e(format_qty($l['quantity'])) ?></td>
                                    <td class="num"><?= e($inCurrency($l['unit_price'])) ?></td>
                                    <td><?= e(t('vat_regime.' . $l['regime'])) ?><?php if ($l['regime'] === 'taxable'): ?> <?= e(format_number($l['vat_rate'], 2)) ?> %<br><span class="muted small"><?= e(t((int) $l['is_deductible'] ? 'vat.deductible' : 'vat.non_deductible')) ?></span><?php endif; ?></td>
                                    <td class="num"><?= e($inCurrency($l['net_currency'])) ?></td>
                                    <td class="num"><?= e($inCurrency($l['vat_currency'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <?php if ($notes !== []): ?>
        <section class="card">
            <div class="card__title"><h2><?= e(t('vat.notes')) ?></h2></div>
            <div class="table-wrap"><table class="table table--compact">
                <thead><tr><th><?= e(t('fields.reference')) ?></th><th><?= e(t('fields.type')) ?></th><th><?= e(t('fields.reason')) ?></th><th class="num"><?= e(t('vat.total')) ?></th></tr></thead>
                <tbody>
                    <?php foreach ($notes as $n): ?>
                        <tr>
                            <td><a href="<?= e(url('/finance/invoices/' . $n['id'])) ?>"><strong><?= e($n['invoice_number']) ?></strong></a><br><span class="muted small"><?= e(format_date($n['invoice_date'])) ?></span></td>
                            <td><?= e(t('invoice_type.' . $n['doc_type'])) ?><?php if ($n['status'] === 'cancelled'): ?> <span class="badge badge--neutral"><?= e(t('order_status.cancelled')) ?></span><?php endif; ?></td>
                            <td><?= e($n['reason']) ?></td>
                            <td class="num"><?= e(format_money($n['amount'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table></div>
        </section>
        <?php endif; ?>

        <?php if ($canCancel): ?>
        <section class="card">
            <div class="card__title"><h2><?= e(t('vat.cancel_title')) ?></h2></div>
            <form method="post" action="<?= e(url($base . '/cancel')) ?>" class="filters" data-confirm-kind="danger" data-confirm-ok="<?= e(t('vat.cancel_title')) ?>">
                <?= csrf_field() ?>
                <input type="text" name="cancel_reason" class="input" maxlength="255" placeholder="<?= e(t('stock.cancel_reason')) ?>" aria-label="<?= e(t('stock.cancel_reason')) ?>" required>
                <button type="submit" class="btn"><i data-lucide="ban"></i><?= e(t('vat.cancel_title')) ?></button>
            </form>
            <?php if (field_error('cancel_reason')): ?><p class="error"><?= e(field_error('cancel_reason')) ?></p><?php endif; ?>
        </section>
        <?php endif; ?>

        <?= $view->partial('partials/activity', ['activity' => $activity, 'subject' => $i['invoice_number'], 'entity' => 'supplier_invoice']) ?>
    </div>

    <div>
        <section class="card">
            <div class="card__title"><h2><?= e(t('vat.details')) ?></h2></div>
            <dl class="dl">
                <dt><?= e(t('fields.supplier_tax_id')) ?></dt><dd><?= $i['supplier_tax_id'] ? e($i['supplier_tax_id']) : '<span class="badge badge--waiting_part">' . e(t('equipment.info_missing')) . '</span>' ?></dd>
                <?php if (!$isInvoice): ?>
                    <dt><?= e(t('vat.parent')) ?></dt><dd><a href="<?= e(url('/finance/invoices/' . $i['parent_id'])) ?>"><?= e($i['parent_number']) ?></a></dd>
                    <dt><?= e(t('fields.reason')) ?></dt><dd><?= e($i['reason']) ?></dd>
                <?php endif; ?>
                <dt><?= e(t('purchases.order')) ?></dt><dd><a href="<?= e(url('/purchases/' . $i['order_id'])) ?>"><?= e($i['order_reference']) ?></a></dd>
                <dt><?= e(t('nav.edb')) ?></dt><dd><a href="<?= e(url('/edb/' . $i['request_id'])) ?>"><?= e($i['request_reference']) ?></a></dd>
                <dt><?= e(t('fields.due_date')) ?></dt><dd><?= e($i['due_date'] ? format_date($i['due_date']) : '—') ?></dd>
                <dt><?= e(t('fields.vat_period')) ?></dt><dd><?= e($i['vat_period']) ?></dd>
                <?php if ($foreign): ?><dt><?= e(t('fields.exchange_rate')) ?></dt><dd>1 <?= e(currency_code()) ?> = <?= e(format_number($i['exchange_rate'], 2)) ?> <?= e($i['currency_code']) ?></dd><?php endif; ?>
                <?php if ($i['note']): ?><dt><?= e(t('fields.note')) ?></dt><dd><?= e($i['note']) ?></dd><?php endif; ?>
            </dl>
        </section>

        <section class="card">
            <div class="card__title"><h2><?= e(t('vat.files')) ?></h2></div>
            <?php if ($attachments === []): ?><p class="empty"><?= e(t('common.none')) ?></p><?php endif; ?>
            <?php foreach ($attachments as $file): ?>
                <p><a href="<?= e(url('/attachments/' . $file['id'])) ?>" target="_blank" rel="noopener"><i data-lucide="paperclip" class="i-inline"></i><?= e($file['original_name']) ?></a>
                    <span class="muted small">v<?= e($file['version']) ?> · <?= e(format_date($file['uploaded_at'], true)) ?><?= (int) $file['is_current'] ? '' : ' · ' . e(t('vat.replaced')) ?></span></p>
            <?php endforeach; ?>
        </section>

        <section class="card">
            <div class="card__title"><h2><?= e(t('vat.receipts')) ?></h2></div>
            <?php if ($receipts === []): ?><p class="empty"><?= e(t('vat.no_receipt')) ?></p><?php endif; ?>
            <?php foreach ($receipts as $r): ?><p><strong><?= e($r['reference']) ?></strong> · <?= e($r['delivery_note']) ?> <span class="muted small"><?= e(format_date($r['received_at'])) ?></span></p><?php endforeach; ?>
        </section>

        <?php if ($isInvoice): ?>
        <section class="card">
            <div class="card__title"><h2><?= e(t('finance.payments')) ?></h2></div>
            <?php if ($payments === []): ?><p class="empty"><?= e(t('common.none')) ?></p><?php endif; ?>
            <?php foreach ($payments as $p): ?>
                <p><a href="<?= e(url('/finance/payments/' . $p['id'])) ?>"><strong><?= e($p['reference']) ?></strong></a> · <?= e(format_money($p['amount'])) ?> <span class="muted small"><?= e(t('payment_status.' . $p['status'])) ?></span></p>
            <?php endforeach; ?>
        </section>
        <?php endif; ?>
    </div>
</div>
