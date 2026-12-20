<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Session;
use App\Repositories\SupplyRiskRepository;
use Tests\DatabaseTestCase;

/** Lot C — délais d'approvisionnement et indicateurs de risque. */
final class SupplyRiskTest extends DatabaseTestCase
{
    private int $kolwezi;
    private int $likasi;
    private int $buyer;
    private int $keeperL;
    private int $supplier;
    private int $part;
    private int $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->kolwezi = $this->createSite('KOLWEZI');
        $this->likasi = $this->createSite('LIKASI');
        $this->buyer = $this->createUser('logistics', [], true);
        $this->keeperL = $this->createUser('storekeeper', [$this->likasi]);
        $this->user = $this->buyer;
        $this->supplier = $this->db->insert("INSERT INTO suppliers (code, name) VALUES ('FRN-A', 'Katanga Diesel')");
        $this->part = $this->createPart('FLT-100');
    }

    /** EDB + ligne + commande ; $receivedAfter jours après la commande (null : pas reçue). */
    private function order(int $siteId, int $orderedDaysAgo, ?int $expectedInDays, ?int $receivedAfter, float $qty = 10): int
    {
        static $n = 0;
        $n++;
        $request = $this->db->insert(
            "INSERT INTO purchase_requests (reference, site_id, category, urgency, subject, reason, status, requested_by, requested_at, approved_at)
             VALUES (:r, :s, 'parts', 'normal', 'Filtres', 'Révision', 'approved', :u, DATE_SUB(NOW(), INTERVAL :d DAY), DATE_SUB(NOW(), INTERVAL :d2 DAY))",
            ['r' => "EDB-T-$n", 's' => $siteId, 'u' => $this->user, 'd' => $orderedDaysAgo + 2, 'd2' => $orderedDaysAgo + 1]
        );
        $line = $this->db->insert("INSERT INTO purchase_request_lines (request_id, part_id, description, qty_requested) VALUES (:r, :p, 'FLT-100', :q)",
            ['r' => $request, 'p' => $this->part, 'q' => $qty]);
        $order = $this->db->insert(
            "INSERT INTO purchase_orders (reference, request_id, site_id, supplier_id, status, total_amount, expected_on, ordered_at)
             VALUES (:r, :req, :s, :sup, :st, 200, IF(:e IS NULL, NULL, DATE_ADD(DATE_SUB(CURDATE(), INTERVAL :d DAY), INTERVAL :e2 DAY)), DATE_SUB(NOW(), INTERVAL :d2 DAY))",
            ['r' => "BC-T-$n", 'req' => $request, 's' => $siteId, 'sup' => $this->supplier, 'st' => $receivedAfter === null ? 'issued' : 'received',
                'e' => $expectedInDays, 'e2' => $expectedInDays ?? 0, 'd' => $orderedDaysAgo, 'd2' => $orderedDaysAgo]
        );
        $orderLine = $this->db->insert('INSERT INTO purchase_order_lines (order_id, request_line_id, qty_ordered, unit_price, qty_received) VALUES (:o, :l, :q, 20, :r)',
            ['o' => $order, 'l' => $line, 'q' => $qty, 'r' => $receivedAfter === null ? 0 : $qty]);
        if ($receivedAfter !== null) {
            $receipt = $this->db->insert(
                "INSERT INTO goods_receipts (reference, order_id, site_id, delivery_note, received_at) VALUES (:r, :o, :s, 'BL', DATE_SUB(NOW(), INTERVAL :d DAY))",
                ['r' => "BR-T-$n", 'o' => $order, 's' => $siteId, 'd' => $orderedDaysAgo - $receivedAfter]
            );
            $this->db->execute('INSERT INTO goods_receipt_lines (receipt_id, order_line_id, qty_accepted) VALUES (:r, :l, :q)', ['r' => $receipt, 'l' => $orderLine, 'q' => $qty]);
            $this->db->execute("INSERT INTO purchase_fulfilments (request_line_id, kind, quantity, done_at) VALUES (:l, 'purchase', :q, DATE_SUB(NOW(), INTERVAL :d DAY))",
                ['l' => $line, 'q' => $qty, 'd' => $orderedDaysAgo - $receivedAfter]);
        }

        return $order;
    }

    private function consume(int $siteId, float $qty): void
    {
        $this->db->execute("INSERT INTO stock_movements (part_id, site_id, type, quantity, delta, stock_after, moved_on) VALUES (:p, :s, 'out', :q, -:q2, 0, DATE_SUB(CURDATE(), INTERVAL 10 DAY))",
            ['p' => $this->part, 's' => $siteId, 'q' => $qty, 'q2' => $qty]);
    }

    public function testLeadTimesOnTimeRateAndLateOrders(): void
    {
        $this->order($this->kolwezi, 60, 15, 10);   // 10 j, à l'heure
        $this->order($this->kolwezi, 50, 10, 20);   // 20 j, en retard
        $late = $this->order($this->kolwezi, 30, 10, null); // prévue il y a 20 j, pas reçue
        $this->order($this->likasi, 40, 5, 30);     // 30 j, en retard, autre site

        $repo = $this->service($this->buyer, SupplyRiskRepository::class);
        $kpis = $repo->kpis();
        self::assertSame([1, 20.0, 33.3], [$kpis['late_orders'], $kpis['avg_lead_days'], $kpis['on_time_rate']]);
        self::assertSame(4, $kpis['stale_edb'], 'EDB approuvés depuis plus de 30 jours');

        $supplier = $repo->suppliers()[0];
        self::assertSame([4, 3, '20.0', 30, '33.3', 1], [(int) $supplier['orders'], (int) $supplier['received'], $supplier['avg_days'], (int) $supplier['max_days'], $supplier['on_time_rate'], (int) $supplier['late_open']]);
        $lateRows = $repo->lateOrders();
        self::assertSame([$late, 20], [(int) $lateRows[0]['id'], (int) $lateRows[0]['days_late']]);
        self::assertSame('22.0', $repo->parts()[0]['purchase_days'], 'Demande 2 jours avant la commande');

        // Filtre de site, et périmètre : le magasinier de Likasi ne voit que Likasi.
        self::assertSame(30.0, $repo->kpis($this->likasi)['avg_lead_days']);
        $scoped = $this->service($this->keeperL, SupplyRiskRepository::class)->kpis();
        self::assertSame([0, 30.0], [$scoped['late_orders'], $scoped['avg_lead_days']]);
    }

    public function testProbableStockoutsAccountForLeadTimeAndIncomingQuantities(): void
    {
        $this->order($this->likasi, 60, 30, 20, 50); // délai d'achat de l'article : 20 j
        // Kolwezi : 90 sorties en 90 j = 1/j ; 10 disponibles → 10 j de couverture < 20 j de délai.
        $this->setStock($this->part, $this->kolwezi, 10);
        $this->consume($this->kolwezi, 90);
        // Likasi : 100 disponibles, couverture 100 j : pas de risque.
        $this->setStock($this->part, $this->likasi, 100);
        $this->consume($this->likasi, 90);

        $repo = $this->service($this->buyer, SupplyRiskRepository::class);
        $risks = $repo->stockouts();
        self::assertCount(1, $risks);
        self::assertSame([$this->kolwezi, 10.0, 20.0, 10.0, 'high'], [(int) $risks[0]['site_id'], $risks[0]['cover_days'], (float) $risks[0]['lead_days'], $risks[0]['shortage'], $risks[0]['level']]);

        // Une commande en cours qui couvre le manque lève le risque.
        $this->order($this->kolwezi, 1, 10, null, 15);
        self::assertSame([], $repo->stockouts());
        self::assertSame(0, $repo->kpis()['stockouts']);
    }

    public function testPageIsReachableWithEdbRightOnly(): void
    {
        $this->order($this->kolwezi, 30, 10, null);
        $ok = $this->http(Session::memory(['auth_user_id' => $this->buyer]), 'GET', '/purchases/risks');
        self::assertSame(200, $ok->status);
        self::assertStringContainsString('BC-T-', $ok->body);
        // Chaque chiffre ouvre son détail en fenêtre à partir des lignes jointes à la page.
        self::assertStringContainsString('data-report="risk-rep-late"', $ok->body);
        self::assertMatchesRegularExpression('/<script type="application\/json" id="risk-rep-late">\{"title"/', $ok->body);
        self::assertStringNotContainsString('data-report="risk-rep-duplicates"', $ok->body);
        // Une seule carte à onglets : quatre pastilles et leurs quatre listes, sans rechargement.
        self::assertStringContainsString('data-panes', $ok->body);
        foreach (['stockouts', 'late-orders', 'suppliers', 'parts'] as $pane) {
            self::assertStringContainsString('data-value="' . $pane . '"', $ok->body);
            self::assertStringContainsString('id="' . $pane . '" data-pane="' . $pane . '"', $ok->body);
        }
        $encoder = $this->createUser('encoder', [$this->kolwezi]);
        self::assertSame(403, $this->http(Session::memory(['auth_user_id' => $encoder]), 'GET', '/purchases/risks')->status);
    }

    /** KRI de contrôle : accès refusés comptés sur 30 jours, visibles du seul profil qui peut ouvrir le journal ; indicateurs fiscaux réservés à la TVA. */
    public function testControlKrisFollowRights(): void
    {
        $this->db->execute("INSERT INTO activity_log (entity_type, action, created_at) VALUES
            ('access', 'access_denied', NOW()), ('access', 'access_denied', NOW()), ('auth', 'login_failed', NOW()),
            ('access', 'access_denied', DATE_SUB(NOW(), INTERVAL 40 DAY))");
        self::assertSame(['access_denied' => 2, 'login_failed' => 1], $this->service($this->buyer, SupplyRiskRepository::class)->accessIncidents());

        $admin = $this->http(Session::memory(['auth_user_id' => $this->createUser('admin', [], true)]), 'GET', '/purchases/risks');
        self::assertSame(200, $admin->status);
        foreach (['risk.kri_documents', 'risk.kri_duplicates', 'risk.kri_fiscal', 'risk.kri_denied', 'risk.kri_sync'] as $key) {
            self::assertStringContainsString(e(t($key)), $admin->body, $key);
        }
        self::assertStringContainsString(e(t('risk.kri_failed', ['count' => 1])), $admin->body);

        $logistics = $this->http(Session::memory(['auth_user_id' => $this->buyer]), 'GET', '/purchases/risks')->body;
        self::assertStringContainsString(e(t('risk.kri_documents')), $logistics);
        self::assertStringNotContainsString(e(t('risk.kri_fiscal')), $logistics);
        self::assertStringNotContainsString(e(t('risk.kri_denied')), $logistics);
    }
}
