<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Repositories\ActivityLogRepository;
use App\Repositories\FinanceRepository;
use App\Repositories\VatRepository;
use App\Services\AttachmentService;
use App\Services\SupplierInvoiceService;

/** Facture fournisseur : saisie en lignes, fiche, correction, notes de crédit et de débit, annulation. */
final class SupplierInvoiceController extends Controller
{
    public function __construct(
        ControllerContext $ctx,
        private readonly FinanceRepository $finance,
        private readonly VatRepository $vat,
        private readonly SupplierInvoiceService $service,
        private readonly AttachmentService $attachments,
        private readonly ActivityLogRepository $activity,
        private readonly Database $db,
    ) {
        parent::__construct($ctx);
    }

    public function create(Request $request): Response
    {
        $scope = $this->user()->scopeFor('finance.invoice');
        $orders = array_values(array_filter($this->db->fetchAll(
            "SELECT o.id, o.reference, o.site_id, o.total_amount, sup.name AS supplier, sup.tax_id,
                    o.total_amount - (SELECT COALESCE(SUM(i.net_amount), 0) FROM supplier_invoices i WHERE i.order_id = o.id AND i.status = 'recorded') AS billable
               FROM purchase_orders o JOIN suppliers sup ON sup.id = o.supplier_id
              WHERE o.status <> 'cancelled' HAVING billable > 0.005 ORDER BY o.id DESC LIMIT 500"
        ), static fn (array $o): bool => $scope->allows((int) $o['site_id'])));
        $orderId = $request->int('order_id') ?? (($old = (int) old('order_id', 0)) > 0 ? $old : null);
        $order = $orderId !== null ? (array_column($orders, null, 'id')[$orderId] ?? null) : null;

        return $this->form('record', [
            'title' => t('finance.invoice_new'),
            'action' => '/finance/invoices',
            'orders' => $orders,
            'order' => $order,
            'item' => ['invoice_date' => date('Y-m-d'), 'currency_code' => currency_code(), 'supplier_tax_id' => $order['tax_id'] ?? null],
            'lines' => $order !== null ? $this->orderLines((int) $order['id']) : [],
        ]);
    }

    public function store(Request $request): Response
    {
        $id = $this->service->record($request->body, $request->file('invoice_file'));

        return $this->redirect("/finance/invoices/$id", t('flash.created'));
    }

    public function show(Request $request, array $params): Response
    {
        $invoice = $this->find($params);
        $id = (int) $invoice['id'];
        $user = $this->user();
        $siteId = (int) $invoice['site_id'];
        $open = $invoice['status'] === 'recorded' && !$this->vat->isClosed((string) $invoice['vat_period']);
        $free = (float) $invoice['paid'] == 0.0 && (float) $invoice['in_progress'] == 0.0 && (int) $invoice['notes_count'] === 0;
        $can = $user->canAt('finance.invoice', $siteId);

        return $this->render('finance/invoice_show', [
            'title' => $invoice['invoice_number'],
            'invoice' => $invoice,
            'lines' => $this->finance->invoiceLines($id),
            'notes' => $this->finance->invoiceNotes($id),
            'payments' => $this->db->fetchAll('SELECT id, reference, status, amount, requested_at, paid_at FROM payment_requests WHERE invoice_id = :i ORDER BY id', ['i' => $id]),
            'receipts' => $this->db->fetchAll('SELECT id, reference, delivery_note, received_at FROM goods_receipts WHERE order_id = :o ORDER BY id', ['o' => $invoice['order_id']]),
            'attachments' => $this->attachments->list(SupplierInvoiceService::ENTITY, $id, null, true),
            'activity' => $can ? $this->activity->forEntity(SupplierInvoiceService::ENTITY, $id) : [],
            'closed' => $invoice['status'] === 'recorded' && !$open,
            'canCorrect' => $can && $open,
            'canCancel' => $can && $open && $free,
            'canNote' => $can && $invoice['status'] === 'recorded' && $invoice['doc_type'] === 'invoice',
            'canRequest' => $user->canAt('finance.request', $siteId) && $invoice['doc_type'] === 'invoice' && $invoice['status'] === 'recorded' && (float) $invoice['payable'] > 0.005,
        ]);
    }

    public function edit(Request $request, array $params): Response
    {
        $invoice = $this->find($params);
        if ($invoice['status'] !== 'recorded' || $this->vat->isClosed((string) $invoice['vat_period'])) {
            return $this->redirect('/finance/invoices/' . $invoice['id']);
        }
        // Une note de crédit est stockée en négatif et se saisit en positif, comme sur le papier.
        $lines = array_map(static fn (array $l): array => ['quantity' => abs((float) $l['quantity'])] + $l, $this->finance->invoiceLines((int) $invoice['id']));

        return $this->form('correct', [
            'title' => t('finance.invoice_correct') . ' ' . $invoice['invoice_number'],
            'action' => '/finance/invoices/' . $invoice['id'],
            'invoice' => $invoice,
            'item' => ['amount' => abs((float) $invoice['total_currency'])] + $invoice,
            'lines' => $lines !== [] ? $lines : $this->orderLines((int) $invoice['order_id']),
        ]);
    }

    public function update(Request $request, array $params): Response
    {
        $id = $this->id($params);
        $this->service->correct($id, $request->body, $request->file('invoice_file'));

        return $this->redirect("/finance/invoices/$id", t('flash.updated'));
    }

    public function createNote(Request $request, array $params): Response
    {
        $invoice = $this->find($params);
        if ($invoice['status'] !== 'recorded' || $invoice['doc_type'] !== 'invoice') {
            return $this->redirect('/finance/invoices/' . $invoice['id']);
        }
        $type = $request->string('type') === 'debit_note' ? 'debit_note' : 'credit_note';

        return $this->form('note', [
            'title' => t('invoice_type.' . $type) . ' — ' . $invoice['invoice_number'],
            'action' => '/finance/invoices/' . $invoice['id'] . '/notes',
            'invoice' => $invoice,
            'item' => ['doc_type' => $type, 'invoice_date' => date('Y-m-d'), 'currency_code' => $invoice['currency_code'], 'exchange_rate' => $invoice['exchange_rate'],
                'supplier_tax_id' => $invoice['supplier_tax_id']],
            'lines' => $type === 'credit_note' ? $this->finance->invoiceLines((int) $invoice['id']) : [],
        ]);
    }

    public function storeNote(Request $request, array $params): Response
    {
        $this->service->recordNote($this->id($params), $request->body, $request->file('invoice_file'));

        return $this->redirect('/finance/invoices/' . $this->id($params), t('flash.created'));
    }

    public function cancel(Request $request, array $params): Response
    {
        $id = $this->id($params);
        $this->service->cancel($id, (string) $request->string('cancel_reason'));

        return $this->redirect("/finance/invoices/$id", t('flash.updated'));
    }

    private function find(array $params): array
    {
        return $this->finance->findInvoice($this->id($params)) ?? throw HttpException::notFound();
    }

    /** Lignes proposées : celles de la commande, au prix hors taxes convenu. */
    private function orderLines(int $orderId): array
    {
        return $this->db->fetchAll(
            "SELECT COALESCE(CONCAT(p.reference, ' – ', p.name), rl.description) AS label, ol.qty_ordered AS quantity, ol.unit_price
               FROM purchase_order_lines ol JOIN purchase_request_lines rl ON rl.id = ol.request_line_id LEFT JOIN parts p ON p.id = rl.part_id
              WHERE ol.order_id = :o ORDER BY ol.id",
            ['o' => $orderId]
        );
    }

    private function form(string $mode, array $data): Response
    {
        return $this->render('finance/invoice_form', $data + [
            'mode' => $mode, 'orders' => [], 'order' => null, 'invoice' => null,
            'rates' => $this->vat->rates(),
            'currencies' => $this->vat->currencies(),
        ]);
    }
}
