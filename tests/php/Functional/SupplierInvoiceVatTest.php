<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Core\Session;
use App\Core\ValidationException;
use App\Repositories\FinanceRepository;
use App\Repositories\VatRepository;
use App\Services\PaymentService;
use App\Services\SupplierInvoiceService;
use App\Services\VatService;
use Tests\DatabaseTestCase;

/**
 * Recette complémentaire « Facture fournisseur et TVA : calcul exact, consolidation et justificatif »
 * (cahier des charges complémentaire § 1.2 et 3.1).
 */
final class SupplierInvoiceVatTest extends DatabaseTestCase
{
    private const TOKEN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const CSRF = ['_csrf' => self::TOKEN];
    private const AJAX = ['x-requested-with' => 'XMLHttpRequest'];

    private int $site;
    private int $finance;
    private int $supplier;
    private int $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->site = $this->createSite('KOLWEZI');
        $this->finance = $this->createUser('finance', [], true);
        $this->supplier = $this->db->insert("INSERT INTO suppliers (code, name, tax_id) VALUES ('FRN-A', 'Katanga <i>Diesel</i>', 'A1234567B')");
        $this->order = $this->order($this->site, 1000.0);
    }

    private function order(int $site, float $total): int
    {
        static $n = 0;
        $n++;
        $request = $this->db->insert("INSERT INTO purchase_requests (reference, site_id, category, urgency, subject, reason, status, requested_by) VALUES (:r, :s, 'parts', 'normal', 'Filtres', 'x', 'approved', :u)",
            ['r' => "EDB-$n", 's' => $site, 'u' => $this->finance]);
        $line = $this->db->insert("INSERT INTO purchase_request_lines (request_id, description, qty_requested, unit) VALUES (:r, 'Filtre à huile', 10, 'u')", ['r' => $request]);
        $order = $this->db->insert("INSERT INTO purchase_orders (reference, request_id, site_id, supplier_id, total_amount, ordered_by) VALUES (:r, :q, :s, :f, :t, :u)",
            ['r' => "BC-$n", 'q' => $request, 's' => $site, 'f' => $this->supplier, 't' => $total, 'u' => $this->finance]);
        $this->db->insert('INSERT INTO purchase_order_lines (order_id, request_line_id, qty_ordered, unit_price) VALUES (:o, :l, 10, :p)', ['o' => $order, 'l' => $line, 'p' => $total / 10]);

        return $order;
    }

    private function rate(string $code): int
    {
        return (int) $this->value('SELECT id FROM vat_rates WHERE code = :c', ['c' => $code]);
    }

    /** @param list<array{0: float, 1: string, 2?: bool}> $lines [HT, code du taux, déductible] */
    private function input(string $number, string $total, array $lines, array $extra = []): array
    {
        return $extra + ['order_id' => (string) $this->order, 'invoice_number' => $number, 'invoice_date' => date('Y-m-d'), 'amount' => $total,
            'lines' => array_map(fn (array $l): array => ['label' => 'Article', 'quantity' => '1', 'unit_price' => (string) $l[0], 'vat_rate_id' => (string) $this->rate($l[1])]
                + (($l[2] ?? true) ? ['is_deductible' => '1'] : []), $lines)];
    }

    private function invoices(): SupplierInvoiceService
    {
        return $this->service($this->finance, SupplierInvoiceService::class);
    }

    private function refused(string $field, callable $action): string
    {
        try {
            $action();
        } catch (ValidationException $e) {
            self::assertArrayHasKey($field, $e->errors, implode(' ', $e->errors));

            return (string) $e->errors[$field];
        }
        self::fail("Refus attendu sur $field");
    }

    private function position(string $period, ?int $site = null): array
    {
        return $this->service($this->finance, VatRepository::class)->position($period, $period, $site);
    }

    public function testDueDateAlertsListOverdueAndSoonUnpaidInvoices(): void
    {
        $day = static fn (int $d): string => date('Y-m-d', strtotime("$d days"));
        $late = $this->invoices()->record($this->input('F-LATE', '116', [[100.0, 'TVA16']], ['invoice_date' => $day(-40), 'due_date' => $day(-10)]));
        $soon = $this->invoices()->record($this->input('F-SOON', '58', [[50.0, 'TVA16']], ['invoice_date' => $day(-5), 'due_date' => $day(3)]));
        $this->invoices()->record($this->input('F-LATER', '58', [[50.0, 'TVA16']], ['invoice_date' => $day(-5), 'due_date' => $day(30)]));
        $paid = $this->invoices()->record($this->input('F-PAID', '58', [[50.0, 'TVA16']], ['invoice_date' => $day(-40), 'due_date' => $day(-20)]));
        $this->db->execute("INSERT INTO payment_requests (reference, kind, site_id, invoice_id, order_id, beneficiary, amount, reason, status, requested_by)
                            VALUES ('PAY-T', 'invoice', :s, :i, :o, 'Katanga Diesel', 58, 'Règlement', 'paid', :u)", ['s' => $this->site, 'i' => $paid, 'o' => $this->order, 'u' => $this->finance]);

        $alerts = $this->service($this->finance, FinanceRepository::class)->dueAlerts();
        self::assertEquals([1, 116.0, 1, 58.0], [$alerts['overdue_count'], $alerts['overdue_amount'], $alerts['soon_count'], $alerts['soon_amount']]);
        self::assertSame([$late, $soon], array_map('intval', array_column($alerts['items'], 'id')), 'Le retard le plus ancien d\'abord ; payée et lointaine exclues');

        // Liste filtrée, encart du tableau de bord financier et cloche.
        $session = Session::memory(['auth_user_id' => $this->finance, '_csrf_token' => self::TOKEN]);
        $list = $this->http($session, 'GET', '/finance/invoices?due=overdue')->body;
        self::assertStringContainsString('F-LATE', $list);
        self::assertStringNotContainsString('F-SOON', $list);
        self::assertStringContainsString('En retard de 10 j', $list);
        $home = $this->http($session, 'GET', '/finance')->body;
        self::assertStringContainsString('Échéances fournisseurs', $home);
        self::assertStringContainsString('Dans 3 j', $home);
        // Les chiffres d'échéance ouvrent leur détail en fenêtre à partir des lignes jointes à la page.
        self::assertStringContainsString('data-report="fin-rep-overdue"', $home);
        self::assertStringContainsString('<script type="application/json" id="fin-rep-overdue">', $home);
        $bell = json_decode($this->http($session, 'GET', '/notifications', [], self::AJAX)->body, true);
        self::assertContains('invoices_overdue', array_column($bell['items'] ?? $bell, 'key'));
        // La notification porte ses lignes : elles s'ouvrent en fenêtre (fiche courte s'il n'y en a qu'une), sans quitter la page.
        $overdue = array_column($bell['items'], null, 'key')['invoices_overdue'];
        self::assertSame('notif-invoices_overdue', $overdue['report']['id']);
        self::assertCount($overdue['count'], $overdue['report']['rows']);
        self::assertCount(count($overdue['report']['headers']), $overdue['report']['rows'][0]);
        self::assertSame(10, $overdue['report']['rows'][0][4]);
        self::assertStringContainsString('/finance/invoices/', $overdue['report']['links'][0]);
    }

    public function testVatIsComputedPerLineAndTheOrderIsComparedNet(): void
    {
        $this->refused('amount', fn () => $this->invoices()->record($this->input('F1', '700', [[600.0, 'TVA16']])));
        $this->refused('lines', fn () => $this->invoices()->record($this->input('F1', '700', [])));
        $this->refused('invoice_date', fn () => $this->invoices()->record($this->input('F1', '696', [[600.0, 'TVA16']], ['invoice_date' => date('Y-m-d', strtotime('+1 day'))])));
        $id = $this->invoices()->record($this->input('f 1', '896', [[500.0, 'TVA16'], [100.0, 'TVA16', false], [200.0, 'EXO']]));
        $i = $this->row('SELECT * FROM supplier_invoices WHERE id = :id', ['id' => $id]);
        self::assertEquals(['F1', 'A1234567B', 896.0, 800.0, 96.0, 80.0, date('Y-m')],
            [$i['invoice_number'], $i['supplier_tax_id'], (float) $i['amount'], (float) $i['net_amount'], (float) $i['vat_amount'], (float) $i['vat_deductible'], $i['vat_period']]);

        // 1 000 HT commandés : 232 TTC (200 HT) passent, un centime de plus en HT non.
        self::assertStringContainsString('200,00', $this->refused('amount', fn () => $this->invoices()->record($this->input('F2', '233.16', [[201.0, 'TVA16']]))));
        $this->invoices()->record($this->input('F2', '232', [[200.0, 'TVA16']]));
        $this->refused('invoice_number', fn () => $this->invoices()->record($this->input('F2', '1', [[1.0, 'EXO']])));

        $p = $this->position(date('Y-m'));
        self::assertEquals([1000.0, 112.0, 16.0, -112.0], [$p['net'], $p['deductible'], $p['non_deductible'], $p['balance']]);
        $row = $this->service($this->finance, FinanceRepository::class)->reconciliation()[0];
        self::assertEquals([1000.0, 1128.0], [(float) $row['invoiced'], (float) $row['invoiced_total']], 'HT et TTC distincts');

        // Un taux modifié ne change pas les factures passées.
        $this->db->execute("UPDATE vat_rates SET rate = 18 WHERE code = 'TVA16'");
        try {
            self::assertEquals(112.0, $this->position(date('Y-m'))['deductible']);
        } finally {
            $this->db->execute("UPDATE vat_rates SET rate = 16 WHERE code = 'TVA16'");
        }
    }

    public function testForeignCurrencyNeedsARateAndKeepsBothAmounts(): void
    {
        $input = $this->input('CDF1', '324800', [[280000.0, 'TVA16']], ['currency_code' => 'CDF']);
        $this->refused('exchange_rate', fn () => $this->invoices()->record($input));
        $vat = $this->service($this->finance, VatService::class);
        $vat->addExchangeRate(['currency_code' => 'CDF', 'valid_from' => date('Y-m-d', strtotime('-10 days')), 'exchange_rate' => '2800']);
        $this->refused('valid_from', fn () => $vat->addExchangeRate(['currency_code' => 'CDF', 'valid_from' => date('Y-m-d', strtotime('-10 days')), 'exchange_rate' => '2900']));
        $i = $this->row('SELECT * FROM supplier_invoices WHERE id = :id', ['id' => $this->invoices()->record($input)]);
        self::assertEquals(['CDF', 2800.0, 324800.0, 116.0, 16.0], [$i['currency_code'], (float) $i['exchange_rate'], (float) $i['total_currency'], (float) $i['amount'], (float) $i['vat_amount']]);
    }

    public function testNotesChangeWhatIsDueAndCorrectionsKeepTheHistory(): void
    {
        $id = $this->invoices()->record($this->input('F1', '696', [[600.0, 'TVA16']]));
        $note = fn (string $n, string $type, string $total, float $net): array => $this->input($n, $total, [[$net, 'TVA16']], ['doc_type' => $type, 'reason' => 'Retour de marchandise']);
        $this->refused('reason', fn () => $this->invoices()->recordNote($id, ['reason' => ''] + $note('NC0', 'credit_note', '116', 100.0)));
        $this->refused('amount', fn () => $this->invoices()->recordNote($id, $note('NC0', 'credit_note', '812', 700.0)));
        $credit = $this->invoices()->recordNote($id, $note('NC1', 'credit_note', '116', 100.0));
        $this->invoices()->recordNote($id, $note('ND1', 'debit_note', '58', 50.0));

        $repo = $this->service($this->finance, FinanceRepository::class);
        self::assertEquals([-58.0, 638.0], [(float) $repo->findInvoice($id)['notes'], (float) $repo->findInvoice($id)['payable']]);
        self::assertEquals(88.0, $this->position(date('Y-m'))['deductible'], '96 − 16 + 8');
        self::assertCount(1, $repo->invoices(), 'Les notes ne sont pas des factures à payer');
        $this->refused('amount', fn () => $this->service($this->finance, PaymentService::class)->request(['kind' => 'invoice', 'invoice_id' => $id, 'amount' => '638.10', 'reason' => 'x']));
        $this->refused('invoice_id', fn () => $this->service($this->finance, PaymentService::class)->request(['kind' => 'invoice', 'invoice_id' => $credit, 'amount' => '10', 'reason' => 'x']));
        $this->refused('cancel_reason', fn () => $this->invoices()->cancel($id, 'Erreur'));

        // Correction : total figé (des notes existent), ventilation libre, motif obligatoire, ancienne version conservée.
        $this->refused('amount', fn () => $this->invoices()->correct($id, $this->input('F1', '580', [[500.0, 'TVA16']], ['correction_reason' => 'x'])));
        $this->refused('correction_reason', fn () => $this->invoices()->correct($id, $this->input('F1', '696', [[696.0, 'EXO']])));
        $this->invoices()->correct($id, $this->input('F1', '696', [[696.0, 'EXO']], ['correction_reason' => 'Opération exonérée']));
        self::assertEquals(-8.0, $this->position(date('Y-m'))['deductible']);
        $log = $this->row("SELECT before_data, after_data FROM activity_log WHERE entity_type = 'supplier_invoice' AND action = 'update'");
        self::assertStringContainsString('TVA 16 %', json_decode($log['before_data'], true)['lines']);
        self::assertSame('Opération exonérée', json_decode($log['after_data'], true)['correction_reason']);

        // Avec une demande de paiement en cours, une note de crédit ne peut pas la dépasser.
        $this->service($this->finance, PaymentService::class)->request(['kind' => 'invoice', 'invoice_id' => $id, 'amount' => '638', 'reason' => 'Solde']);
        $this->refused('amount', fn () => $this->invoices()->recordNote($id, $note('NC2', 'credit_note', '11.6', 10.0)));
    }

    public function testClosedMonthIsFrozenAndLateInvoicesGoToTheNextOpenMonth(): void
    {
        $last = date('Y-m', strtotime(date('Y-m-01') . ' -1 month'));
        $id = $this->invoices()->record($this->input('F1', '116', [[100.0, 'TVA16']], ['invoice_date' => "$last-05"]));
        $vat = $this->service($this->finance, VatService::class);
        $vat->addCollected(['period' => $last, 'site_id' => $this->site, 'reference' => 'SFE-11', 'base_amount' => '500', 'vat_amount' => '80']);
        $this->refused('reference', fn () => $vat->addCollected(['period' => $last, 'site_id' => $this->site, 'reference' => 'SFE-11', 'base_amount' => '500', 'vat_amount' => '80']));
        self::assertEquals(64.0, $this->position($last)['balance']);
        $this->refused('period', fn () => $vat->close(date('Y-m'), null));
        $vat->close($last, 'Déclaré');
        self::assertEquals(64.0, (float) $this->value('SELECT balance FROM vat_closings WHERE period = :p', ['p' => $last]));

        $this->refused('period', fn () => $vat->close($last, null));
        $this->refused('cancel_reason', fn () => $this->invoices()->cancel($id, 'Erreur'));
        $this->refused('correction_reason', fn () => $this->invoices()->correct($id, $this->input('F1', '116', [[116.0, 'EXO']], ['correction_reason' => 'x'])));
        $this->refused('vat_period', fn () => $this->invoices()->record($this->input('F2', '116', [[100.0, 'TVA16']], ['invoice_date' => "$last-20", 'vat_period' => $last])));
        $late = $this->invoices()->record($this->input('F2', '116', [[100.0, 'TVA16']], ['invoice_date' => "$last-20"]));
        self::assertSame(date('Y-m'), $this->value('SELECT vat_period FROM supplier_invoices WHERE id = :id', ['id' => $late]));
        self::assertEquals(64.0, $this->position($last)['balance'], 'Le mois arrêté ne bouge plus');
    }

    public function testAnomaliesConsolidationScopeAndRightsOverHttp(): void
    {
        $other = $this->createSite('LIKASI');
        $this->invoices()->record($this->input('F1', '116', [[100.0, 'TVA16']], ['supplier_tax_id' => 'X-999']));
        $this->invoices()->record($this->input('F1BIS', '116', [[100.0, 'TVA16']]));
        $first = $this->order;
        $this->order = $this->order($other, 500.0);
        $lik = $this->invoices()->record($this->input('F3', '232', [[200.0, 'TVA16']]));
        $this->db->execute("UPDATE supplier_invoices SET supplier_tax_id = NULL WHERE invoice_number = 'F1BIS'");
        $codes = array_count_values(array_column($this->service($this->finance, VatRepository::class)->anomalies(date('Y-m'), date('Y-m'), null), 'code'));
        self::assertSame(['duplicate' => 2, 'no_file' => 3, 'no_tax_id' => 1, 'tax_id_mismatch' => 1], (function (array $c): array { ksort($c); return $c; })($codes));

        $session = Session::memory(['auth_user_id' => $this->finance, '_csrf_token' => self::TOKEN]);
        $data = fn (string $path): array => json_decode($this->http($session, 'GET', $path, [], self::AJAX)->body, true)['data'];
        $bySite = array_map(static fn (array $r): array => [str_replace('Site ', '', $r['label']), (float) $r['deductible']], $data('/finance/vat/summary/data?draw=1&group=site'));
        sort($bySite); // montants égaux : l'ordre entre les deux sites n'est pas garanti
        self::assertEquals([['KOLWEZI', 32.0], ['LIKASI', 32.0]], $bySite);
        self::assertCount(1, $data('/finance/vat/summary/data?draw=1&group=supplier'));
        self::assertCount(3, $data('/finance/vat/journal/data?draw=1'));
        self::assertCount(0, $data('/finance/vat/journal/data?draw=1&from=2020-01&to=2020-02'));

        // Une finance limitée à Kolwezi ne voit que son site, et n'arrête pas la TVA de la société.
        $local = Session::memory(['auth_user_id' => $this->createUser('finance', [$this->site]), '_csrf_token' => self::TOKEN]);
        self::assertSame(2, json_decode($this->http($local, 'GET', '/finance/vat/journal/data?draw=1', [], self::AJAX)->body, true)['recordsTotal']);
        self::assertSame(404, $this->http($local, 'GET', "/finance/invoices/$lik")->status);
        self::assertSame(404, $this->http($local, 'GET', "/finance/invoices/$lik/edit")->status);
        $last = date('Y-m', strtotime(date('Y-m-01') . ' -1 month'));
        self::assertSame(403, $this->http($local, 'POST', '/finance/vat/close', self::CSRF + ['period' => $last])->status);

        foreach (['/finance/invoices', "/finance/invoices/create?order_id=$first", "/finance/invoices/$lik", "/finance/invoices/$lik/edit", "/finance/invoices/$lik/notes/create?type=credit_note",
            '/finance/vat', "/finance/vat?period=$last", '/finance/vat/journal', '/finance/vat/summary?group=project', '/finance/vat/anomalies', '/finance/vat/settings', '/finance/reconciliation'] as $path) {
            $page = $this->http($session, 'GET', $path);
            self::assertSame(200, $page->status, $path);
            self::assertStringContainsString('</html>', $page->body, $path);
            self::assertStringNotContainsString('<i>Diesel</i>', $page->body, $path);
        }
        self::assertStringContainsString('Filtre à huile', $this->http($session, 'GET', "/finance/invoices/create?order_id=$first")->body, 'Lignes de la commande proposées');

        // Droits : l'acheteur enregistre une facture mais n'accède pas à la TVA ; la Direction consulte sans modifier.
        $buyer = Session::memory(['auth_user_id' => $this->createUser('buyer', [], true), '_csrf_token' => self::TOKEN]);
        self::assertSame(200, $this->http($buyer, 'GET', '/finance/invoices/create')->status);
        self::assertSame(403, $this->http($buyer, 'GET', '/finance/vat')->status);
        $director = Session::memory(['auth_user_id' => $this->createUser('director', [], true), '_csrf_token' => self::TOKEN]);
        self::assertSame(200, $this->http($director, 'GET', '/finance/vat')->status);
        self::assertSame(403, $this->http($director, 'POST', '/finance/vat/rates', self::CSRF + ['code' => 'X', 'name' => 'X', 'regime' => 'taxable', 'rate' => '5'])->status);

        // Saisie par formulaire : l'erreur revient avec les lignes saisies, puis l'enregistrement mène à la fiche.
        $this->order = $first;
        $res = $this->http($session, 'POST', '/finance/invoices', self::CSRF + $this->input('F9', '100', [[123.0, 'TVA16']]));
        self::assertSame(302, $res->status);
        self::assertStringContainsString('value="123"', $this->http($session, 'GET', "/finance/invoices/create?order_id=$first")->body);
        $res = $this->http($session, 'POST', '/finance/invoices', self::CSRF + $this->input('F9', '142.68', [[123.0, 'TVA16']]));
        self::assertMatchesRegularExpression('#/finance/invoices/\d+$#', $res->headers['Location']);
    }
}
