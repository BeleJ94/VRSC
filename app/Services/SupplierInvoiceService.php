<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Domain\InvoiceCalculator;
use App\Repositories\FinanceRepository;
use App\Repositories\VatRepository;
use App\Security\Auth;

/**
 * Factures fournisseurs en lignes, avec TVA et devise, et leurs notes de crédit / débit
 * (cahier des charges complémentaire § 1.2).
 *
 * - Une facture (fournisseur + numéro) ne s'enregistre qu'une fois, toujours contre une commande ; le total HT facturé
 *   ne dépasse pas la commande (les prix de commande sont hors taxes).
 * - Le total TTC imprimé sur la facture est saisi et comparé aux lignes : un écart empêche l'enregistrement.
 * - Une facture se corrige avec un motif ; dès qu'elle est payée, en cours de paiement ou assortie d'une note, son total est figé.
 * - Une période de TVA arrêtée n'accepte plus aucune pièce ni modification : l'écart se régularise par une note.
 */
final class SupplierInvoiceService
{
    public const ENTITY = 'supplier_invoice';
    public const NOTE_TYPES = ['credit_note', 'debit_note'];
    private const MAX_LINES = 100;

    public function __construct(
        private readonly Database $db,
        private readonly FinanceRepository $finance,
        private readonly VatRepository $vat,
        private readonly AttachmentService $attachments,
        private readonly ActivityLogger $logger,
        private readonly Auth $auth,
    ) {
    }

    /** @param array|null $file scan de la facture (entrée de $_FILES) */
    public function record(array $input, ?array $file = null): int
    {
        $orderId = Validator::validate($input, ['order_id' => 'required|int'])['order_id'];

        return $this->db->transaction(function () use ($orderId, $input, $file): int {
            $order = $this->lockOrder($orderId);
            if ($order === null || $order['status'] === 'cancelled') {
                throw Validator::fail('order_id', 'exists');
            }
            $this->assertCan((int) $order['site_id']);
            [$header, $result] = $this->prepare($input, (int) $order['supplier_id']);
            $this->assertNumberFree((int) $order['supplier_id'], $header['invoice_number']);
            $this->assertWithinOrder($order, $result['net_amount'], count($result['lines']));

            return $this->store($header, $result, [
                'doc_type' => 'invoice', 'parent_id' => null, 'order_id' => (int) $order['id'], 'supplier_id' => (int) $order['supplier_id'],
                'site_id' => (int) $order['site_id'], 'reason' => null,
            ], $file, $order['reference']);
        });
    }

    /** Note de crédit (réduit la dette) ou de débit (l'augmente), dans la devise et au taux de la facture d'origine. */
    public function recordNote(int $invoiceId, array $input, ?array $file = null): int
    {
        $data = Validator::validate($input, ['doc_type' => 'required|in:' . implode(',', self::NOTE_TYPES), 'reason' => 'required|string|max:255']);

        return $this->db->transaction(function () use ($invoiceId, $input, $data, $file): int {
            $invoice = $this->finance->findInvoice($invoiceId, true) ?? throw HttpException::notFound();
            $this->assertCan((int) $invoice['site_id']);
            if ($invoice['doc_type'] !== 'invoice' || $invoice['status'] !== 'recorded') {
                throw Validator::fail('doc_type', 'note_needs_invoice');
            }
            $input['currency_code'] = $invoice['currency_code'];
            $input['exchange_rate'] = $invoice['exchange_rate'];
            [$header, $result] = $this->prepare($input, (int) $invoice['supplier_id']);
            $this->assertNumberFree((int) $invoice['supplier_id'], $header['invoice_number']);
            if ($header['invoice_date'] < $invoice['invoice_date']) {
                throw Validator::fail('invoice_date', 'note_before_invoice');
            }
            if ($data['doc_type'] === 'credit_note') {
                $this->assertCreditAllowed($invoice, $result['amount']);
                $result = InvoiceCalculator::negate($result);
            }

            return $this->store($header, $result, [
                'doc_type' => $data['doc_type'], 'parent_id' => (int) $invoice['id'], 'order_id' => (int) $invoice['order_id'],
                'supplier_id' => (int) $invoice['supplier_id'], 'site_id' => (int) $invoice['site_id'], 'reason' => $data['reason'],
            ], $file, $invoice['invoice_number']);
        });
    }

    public function correct(int $id, array $input, ?array $file = null): void
    {
        $why = Validator::validate($input, ['correction_reason' => 'required|string|max:255'])['correction_reason'];
        $this->db->transaction(function () use ($id, $input, $why, $file): void {
            $doc = $this->finance->findInvoice($id, true) ?? throw HttpException::notFound();
            $this->assertCan((int) $doc['site_id']);
            if ($doc['status'] !== 'recorded') {
                throw Validator::fail('correction_reason', 'invoice_cancelled');
            }
            $this->assertOpen((string) $doc['vat_period'], 'correction_reason');
            $parent = $doc['parent_id'] !== null ? $this->finance->findInvoice((int) $doc['parent_id'], true) : null;
            if ($parent !== null) {
                $input['currency_code'] = $doc['currency_code'];
                $input['exchange_rate'] = $doc['exchange_rate'];
            }
            [$header, $result] = $this->prepare($input, (int) $doc['supplier_id'], (string) $doc['vat_period']);
            $this->assertNumberFree((int) $doc['supplier_id'], $header['invoice_number'], $id);
            if ($parent !== null) {
                if ($header['invoice_date'] < $parent['invoice_date']) {
                    throw Validator::fail('invoice_date', 'note_before_invoice');
                }
                // La note en cours de correction ne compte pas dans ce qui reste dû.
                $without = ['notes' => (float) $parent['notes'] - (float) $doc['amount'], 'payable' => (float) $parent['payable'] - (float) $doc['amount']] + $parent;
                if ($doc['doc_type'] === 'credit_note') {
                    $this->assertCreditAllowed($without, $result['amount']);
                    $result = InvoiceCalculator::negate($result);
                } elseif ($without['payable'] + $result['amount'] < -0.005) {
                    throw Validator::fail('amount', 'invoice_total_locked', ['total' => format_money($doc['amount'])]);
                }
            } else {
                $locked = (float) $doc['paid'] > 0 || (float) $doc['in_progress'] > 0 || (int) $doc['notes_count'] > 0;
                if ($locked && abs($result['amount'] - (float) $doc['amount']) > 0.005) {
                    throw Validator::fail('amount', 'invoice_total_locked', ['total' => format_money($doc['amount'])]);
                }
                $order = $this->lockOrder((int) $doc['order_id']) ?? throw HttpException::notFound();
                $this->assertWithinOrder($order, $result['net_amount'] - (float) $doc['net_amount'], count($result['lines']));
            }
            $before = $this->snapshot($doc, $this->finance->invoiceLines($id));
            $this->finance->updateInvoice($id, $header + self::totals($result));
            $this->finance->replaceInvoiceLines($id, $result['lines']);
            $this->attach($id, (int) $doc['site_id'], $file, true);
            $this->logger->log('update', self::ENTITY, $id, (int) $doc['site_id'], $before,
                ['correction_reason' => $why] + array_filter($this->snapshot($header + self::totals($result), $result['lines']), static fn (mixed $v, string $k): bool => $v !== $before[$k], ARRAY_FILTER_USE_BOTH),
                $header['invoice_number']);
        });
    }

    public function cancel(int $id, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw Validator::fail('cancel_reason', 'required');
        }
        $this->db->transaction(function () use ($id, $reason): void {
            $doc = $this->finance->findInvoice($id, true) ?? throw HttpException::notFound();
            $this->assertCan((int) $doc['site_id']);
            if ($doc['status'] !== 'recorded' || (float) $doc['paid'] > 0 || (float) $doc['in_progress'] > 0) {
                throw Validator::fail('cancel_reason', 'invoice_not_cancellable');
            }
            if ((int) $doc['notes_count'] > 0) {
                throw Validator::fail('cancel_reason', 'invoice_has_notes');
            }
            $this->assertOpen((string) $doc['vat_period'], 'cancel_reason');
            if ($doc['doc_type'] === 'debit_note') {
                $parent = $this->finance->findInvoice((int) $doc['parent_id'], true);
                if ((float) $parent['payable'] - (float) $doc['amount'] < -0.005) {
                    throw Validator::fail('cancel_reason', 'invoice_not_cancellable');
                }
            }
            $this->finance->cancelInvoice($id, mb_substr($reason, 0, 255));
            $this->logger->log('transition', self::ENTITY, $id, (int) $doc['site_id'], ['status' => 'recorded'], ['status' => 'cancelled', 'reason' => $reason], $doc['invoice_number']);
        });
    }

    // --- Préparation ------------------------------------------------------------------

    /**
     * En-tête validé et montants calculés.
     *
     * @param string|null $currentPeriod période déjà retenue (correction)
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function prepare(array $input, int $supplierId, ?string $currentPeriod = null): array
    {
        $data = Validator::validate($input, [
            'invoice_number' => 'required|string|max:60',
            'invoice_date' => 'required|date',
            'due_date' => 'date',
            'vat_period' => 'string|max:7',
            'supplier_tax_id' => 'string|max:40',
            'currency_code' => 'string|max:3',
            'exchange_rate' => 'numeric|min:0.000001|max:100000000',
            'amount' => 'required|numeric|min:0.01|max:100000000000',
            'note' => 'string|max:255',
        ]);
        $data['invoice_number'] = mb_strtoupper(preg_replace('/\s+/', '', $data['invoice_number']) ?? '');
        if ($data['invoice_date'] > date('Y-m-d')) {
            throw Validator::fail('invoice_date', 'date_in_future');
        }
        if ($data['due_date'] !== null && $data['due_date'] < $data['invoice_date']) {
            throw Validator::fail('due_date', 'period_order');
        }
        $data['supplier_tax_id'] ??= $this->db->fetchValue('SELECT tax_id FROM suppliers WHERE id = :id', ['id' => $supplierId]) ?: null;
        [$data['currency_code'], $data['exchange_rate']] = $this->currency($data['currency_code'], $data['exchange_rate'], $data['invoice_date']);
        $data['vat_period'] = $this->period($data['vat_period'] ?? $currentPeriod, $data['invoice_date']);

        $result = InvoiceCalculator::compute($this->lines($input['lines'] ?? []), $data['exchange_rate'], $data['amount']);
        if ($result['gap'] != 0.0) {
            throw Validator::fail('amount', 'invoice_total_mismatch', [
                'computed' => format_number($result['total_currency'], 2) . ' ' . $data['currency_code'], 'gap' => format_number($result['gap'], 2),
            ]);
        }
        if ($result['amount'] <= 0) {
            throw Validator::fail('amount', 'min_value', ['arg' => '0,01']);
        }
        unset($data['amount']);

        return [$data, $result];
    }

    /** @return list<array> lignes validées, avec le régime et le taux du paramétrage */
    private function lines(mixed $raw): array
    {
        $rates = array_column($this->vat->rates(), null, 'id');
        $lines = [];
        foreach (is_array($raw) ? array_values($raw) : [] as $i => $row) {
            if (!is_array($row) || (trim((string) ($row['label'] ?? '')) === '' && trim((string) ($row['unit_price'] ?? '')) === '')) {
                continue; // ligne laissée vide
            }
            try {
                $line = Validator::validate($row, [
                    'label' => 'required|string|max:190', 'quantity' => 'required|numeric|min:0.001|max:100000000',
                    'unit_price' => 'required|numeric|min:0.0001|max:100000000000', 'vat_rate_id' => 'required|int', 'is_deductible' => 'bool',
                ]);
            } catch (ValidationException $e) {
                throw Validator::fail('lines', 'invoice_line', ['n' => $i + 1, 'error' => (string) array_values($e->errors)[0]]);
            }
            $rate = $rates[$line['vat_rate_id']] ?? throw Validator::fail('lines', 'invoice_line_rate', ['n' => $i + 1]);
            $lines[] = $line + ['regime' => (string) $rate['regime'], 'vat_rate' => (float) $rate['rate']];
        }
        if ($lines === [] || count($lines) > self::MAX_LINES) {
            throw Validator::fail('lines', 'invoice_lines_required', ['max' => self::MAX_LINES]);
        }

        return $lines;
    }

    /** @return array{0: string, 1: float} devise et nombre d'unités pour 1 unité de la devise de l'application */
    private function currency(?string $code, ?float $rate, string $date): array
    {
        $code = strtoupper($code ?? currency_code());
        if ($code === currency_code()) {
            return [$code, 1.0];
        }
        if (!$this->vat->currencyExists($code)) {
            throw Validator::fail('currency_code', 'exists');
        }
        $rate ??= $this->vat->rateAt($code, $date);
        if ($rate === null) {
            throw Validator::fail('exchange_rate', 'exchange_rate_missing', ['currency' => $code]);
        }

        return [$code, $rate];
    }

    /** Mois de déclaration : celui demandé, sinon celui de la facture, ou le premier mois encore ouvert ensuite. */
    private function period(?string $requested, string $invoiceDate): string
    {
        $month = substr($invoiceDate, 0, 7);
        if ($requested === null) {
            return $this->vat->firstOpenPeriod($month);
        }
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $requested) || $requested < $month) {
            throw Validator::fail('vat_period', 'vat_period_before_invoice');
        }
        $this->assertOpen($requested, 'vat_period');

        return $requested;
    }

    // --- Contrôles --------------------------------------------------------------------

    private function assertCan(int $siteId): void
    {
        if (!($this->auth->user()?->canAt('finance.invoice', $siteId) ?? false)) {
            throw HttpException::forbidden();
        }
    }

    private function assertOpen(string $period, string $field): void
    {
        if ($this->vat->isClosed($period, true)) {
            throw Validator::fail($field, 'vat_period_closed', ['period' => $period]);
        }
    }

    private function lockOrder(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM purchase_orders WHERE id = :id FOR UPDATE', ['id' => $id]);
    }

    /** Contrôle d'identifiant : même fournisseur, même numéro = même facture. */
    private function assertNumberFree(int $supplierId, string $number, ?int $exceptId = null): void
    {
        if ($this->finance->invoiceNumberExists($supplierId, $number, $exceptId)) {
            throw Validator::fail('invoice_number', 'invoice_duplicate');
        }
    }

    /** Hors taxes contre hors taxes ; un centime d'arrondi toléré par ligne supplémentaire. */
    private function assertWithinOrder(array $order, float $addedNet, int $lines): void
    {
        $figures = $this->finance->orderFigures((int) $order['id']);
        $left = (float) $figures['ordered'] - (float) $figures['invoiced'];
        if ($addedNet > 0 && $addedNet > $left + 0.01 * ($lines - 1) + 0.005) {
            throw Validator::fail('amount', 'invoice_over_order', ['max' => format_money(max(0, $left))]);
        }
    }

    private function assertCreditAllowed(array $invoice, float $credit): void
    {
        $total = (float) $invoice['amount'] + (float) $invoice['notes'];
        if ($credit > $total + 0.005) {
            throw Validator::fail('amount', 'credit_over_invoice', ['max' => format_money(max(0, $total))]);
        }
        // Une demande de paiement en cours porterait sur un montant qui n'est plus dû.
        if ((float) $invoice['in_progress'] > 0 && $credit > (float) $invoice['payable'] + 0.005) {
            throw Validator::fail('amount', 'credit_payment_in_progress', ['amount' => format_money($invoice['in_progress'])]);
        }
    }

    // --- Écriture ---------------------------------------------------------------------

    private function store(array $header, array $result, array $links, ?array $file, string $context): int
    {
        $id = $this->finance->createInvoice($header + self::totals($result) + $links + ['created_by' => $this->auth->user()?->id]);
        $this->finance->replaceInvoiceLines($id, $result['lines']);
        $this->attach($id, $links['site_id'], $file, false);
        $this->logger->log('create', self::ENTITY, $id, $links['site_id'], null,
            ['doc_type' => $links['doc_type']] + array_filter(['reason' => $links['reason']]) + $this->snapshot($header + self::totals($result), $result['lines']),
            $header['invoice_number'] . ' – ' . $context);

        return $id;
    }

    private function attach(int $id, int $siteId, ?array $file, bool $replace): void
    {
        if ($file !== null && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $this->attachments->add(self::ENTITY, $id, $siteId, $file, 'invoice', null, $replace);
        }
    }

    private static function totals(array $result): array
    {
        return ['total_currency' => $result['total_currency'], 'amount' => $result['amount'], 'net_amount' => $result['net_amount'],
            'vat_amount' => $result['vat_amount'], 'vat_deductible' => $result['vat_deductible']];
    }

    /** État complet pour le journal : l'historique permet de relire chaque version. */
    private function snapshot(array $doc, array $lines): array
    {
        $numbers = ['exchange_rate', 'total_currency', 'amount', 'net_amount', 'vat_amount', 'vat_deductible'];
        $out = [];
        foreach (['invoice_number', 'invoice_date', 'due_date', 'vat_period', 'supplier_tax_id', 'currency_code', ...$numbers, 'note'] as $key) {
            $value = $doc[$key] ?? null;
            $out[$key] = $value !== null && in_array($key, $numbers, true) ? (float) $value : $value;
        }
        $out['lines'] = implode(' ; ', array_map(static fn (array $l): string => sprintf('%s × %s à %s, TVA %s %%%s', $l['label'], (float) $l['quantity'],
            (float) $l['unit_price'], (float) $l['vat_rate'], (int) $l['is_deductible'] || (float) $l['vat_rate'] == 0.0 ? '' : ' (non déductible)'), $lines));

        return $out;
    }
}
