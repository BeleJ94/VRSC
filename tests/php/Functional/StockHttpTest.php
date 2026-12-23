<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Core\Session;
use Tests\DatabaseTestCase;

/** Lot 2 vu par HTTP : écrans de stock, transfert et inventaire de bout en bout, « Mes validations », droits. */
final class StockHttpTest extends DatabaseTestCase
{
    private const TOKEN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const CSRF = ['_csrf' => self::TOKEN];
    private const AJAX = ['x-requested-with' => 'XMLHttpRequest'];

    private int $kolwezi;
    private int $likasi;
    private int $admin;
    private int $keeperK;
    private int $keeperL;
    private int $logistics;
    private int $part;

    protected function setUp(): void
    {
        parent::setUp();
        $this->kolwezi = $this->createSite('KOLWEZI');
        $this->likasi = $this->createSite('LIKASI');
        $this->admin = $this->createUser('admin');
        $this->keeperK = $this->createUser('storekeeper', [$this->kolwezi]);
        $this->keeperL = $this->createUser('storekeeper', [$this->likasi]);
        $this->logistics = $this->createUser('logistics', [], true);
        $this->part = $this->createPart('FLT-100', 12.0);
    }

    private function session(int $userId): Session
    {
        return Session::memory(['auth_user_id' => $userId, '_csrf_token' => self::TOKEN]);
    }

    private function json(Session $session, string $path): array
    {
        $response = $this->http($session, 'GET', $path, [], self::AJAX);
        self::assertSame(200, $response->status, $path . ' ' . substr($response->body, 0, 300));

        return json_decode($response->body, true);
    }

    public function testStockScreensRenderAndReceiptIsEnteredFromThePartPage(): void
    {
        $session = $this->session($this->keeperK);
        $res = $this->http($session, 'POST', "/parts/{$this->part}/movements", self::CSRF + ['site_id' => $this->kolwezi, 'type' => 'receipt', 'quantity' => '10', 'unit_cost' => '20']);
        self::assertSame(302, $res->status);
        // Ajustement direct refusé à l'écran, et pas d'écriture sur le magasin d'un autre site.
        $this->http($session, 'POST', "/parts/{$this->part}/movements", self::CSRF + ['site_id' => $this->kolwezi, 'type' => 'adjust', 'quantity' => '3']);
        self::assertSame(403, $this->http($session, 'POST', "/parts/{$this->part}/movements", self::CSRF + ['site_id' => $this->likasi, 'type' => 'receipt', 'quantity' => '5'])->status);
        self::assertSame(1, (int) $this->value('SELECT COUNT(*) FROM stock_movements'));

        foreach (['/stock', '/stock?consolidated=1', '/stock/journal', '/stock/transfers', '/stock/transfers/create', "/stock/transfers/create?part_id={$this->part}",
            '/stock/inventories', '/stock/periods', '/approvals', "/parts/{$this->part}"] as $path) {
            $page = $this->http($session, 'GET', $path);
            self::assertSame(200, $page->status, $path);
            self::assertStringContainsString('</html>', $page->body, $path);
        }
        // Journal : chiffres du périmètre, recalculés par /stock/journal/summary selon les filtres (sens, type, dates).
        $journal = $this->http($session, 'GET', '/stock/journal')->body;
        foreach (['data-journal-summary', 'data-journal-tile="entries"', 'data-set-filter="direction"', 'data-table-detail', 'data-search-input="#jr-search"'] as $needle) {
            self::assertStringContainsString($needle, $journal, $needle);
        }
        $tiles = array_column($this->json($session, '/stock/journal/summary')['tiles'], null, 'key');
        self::assertSame(['1', ''], [$tiles['entries']['value'], $tiles['entries']['tone']]);
        self::assertStringContainsString('200', $tiles['in']['value'], 'réception de 10 à 20');
        self::assertSame('off', $tiles['out']['tone']);
        self::assertSame('off', $this->json($session, '/stock/journal/summary?direction=out')['tiles'][0]['tone']);
        self::assertSame(0, $this->json($session, '/stock/journal/data?draw=1&direction=out')['recordsFiltered']);
        self::assertSame(1, $this->json($session, '/stock/journal/data?draw=1&direction=in')['recordsFiltered']);
        self::assertSame(1, $this->json($session, '/stock/journal/data?draw=1&direction=nimporte')['recordsFiltered'], 'sens inconnu ignoré');
        // Transferts : sans aucun transfert, ni flux ni tableau.        self::assertStringNotContainsString('tr-flow', $this->http($session, 'GET', '/stock/transfers')->body);
        // Fiche article : bande de chiffres ouvrant les tableaux de la page, onglets, enregistrement sans rechargement.
        $sheet = $this->http($session, 'GET', "/parts/{$this->part}")->body;
        foreach (['data-ajax-page', 'data-report-table="#part-stocks"', 'data-report-table="#part-moves"', 'id="part-moves"', 'data-pane="replacements"', 'data-pane="compat"', 'stk-qty--in'] as $needle) {
            self::assertStringContainsString($needle, $sheet, $needle);
        }
        // Export de la fiche : boutons et description (identité, chiffres, cinq sections) dans la page.
        self::assertStringContainsString('data-sheet-export="pdf"', $sheet);
        self::assertStringContainsString('data-sheet-export="excel"', $sheet);
        self::assertSame(1, preg_match('#<script type="application/json" id="part-sheet">(.*?)</script>#s', $sheet, $found));
        $export = json_decode($found[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertStringStartsWith('fiche-article-', $export['filename']);
        self::assertCount(5, $export['sections']);
        self::assertCount(5, $export['kpis']);
        foreach ($export['sections'] as $section) {
            self::assertSame(count($section['headers']), count($section['formats']), $section['title']);
            foreach ($section['rows'] as $row) {
                self::assertCount(count($section['headers']), $row, $section['title']);
            }
        }
        self::assertNotEmpty($export['sections'][1]['rows'], 'le mouvement saisi figure dans la fiche');
        $statement = $this->json($session, '/stock/data?draw=1&period=' . date('Y-m'));
        self::assertSame([['FLT-100', 'Site KOLWEZI', 10.0, 200.0]], array_map(static fn (array $r) => [$r['reference'], $r['site'], (float) $r['qty_close'], (float) $r['value_close']], $statement['data']));
        self::assertSame(1, $this->json($session, '/stock/data?draw=1&consolidated=1')['recordsTotal']);
        self::assertSame(0, $this->json($session, '/stock/data?draw=1&level=out')['recordsFiltered']);
        // Bande de chiffres : rendue dans la page et resservie en JSON quand la période ou le magasin change.
        $page = $this->http($session, 'GET', '/stock?level=low')->body;
        self::assertStringContainsString('data-stock-tile="low" data-set-filter="level" data-value="low" aria-pressed="true" disabled', $page);
        $summary = $this->json($session, '/stock/summary?period=' . date('Y-m'));
        self::assertSame(['value', 'out', 'low', 'surplus', 'transit'], array_column($summary['tiles'], 'key'));
        self::assertSame([format_money(200), '—', 'off', false], [$summary['tiles'][0]['value'], $summary['tiles'][1]['value'], $summary['tiles'][1]['tone'], $summary['closed']]);
        self::assertSame([[], '/stock/transfers?status=shipped'], [$summary['transit']['rows'], substr($summary['transit']['page'], -31)]);
        self::assertStringContainsString('<script type="application/json" id="stk-transit">', $page);
        self::assertStringContainsString('data-drill-live="stock_statement"', $page);
        self::assertSame(403, $this->http($this->session($this->createUser('technician', [$this->kolwezi])), 'GET', '/stock/summary')->status);
        $journal = $this->json($session, '/stock/journal/data?draw=1&type=receipt');
        self::assertSame(['receipt', 10.0], [$journal['data'][0]['type'], (float) $journal['data'][0]['delta']]);
        self::assertSame(0, $this->json($session, '/stock/journal/data?draw=1&type=out')['recordsFiltered']);

        // Où trouver : invite sans recherche, chiffres et tableau filtrable dès qu'un article répond, message si rien.
        $where = $this->http($session, 'GET', '/stock/where')->body;
        self::assertStringContainsString(t('stock.where_hint'), $where);
        self::assertStringNotContainsString('id="where-table"', $where);
        $where = $this->http($session, 'GET', '/stock/where?q=FLT-1')->body;
        foreach (['id="where-table"', 'data-report-table="#where-table"', 'data-report-rows="served=1"', 'data-status-filter="#where-table"', 'data-status="ok" data-served="1" data-transit="0"', 'Site KOLWEZI', '100 %'] as $needle) {
            self::assertStringContainsString($needle, $where, $needle);
        }
        self::assertStringContainsString(e(t('stock.where_none', ['q' => 'ZZZ'])), $this->http($session, 'GET', '/stock/where?q=ZZZ')->body);
        $locate = $this->http($session, 'GET', '/stock/locate', ['q' => 'FLT 1']);
        self::assertSame([302, true], [$locate->status, str_ends_with($locate->headers['Location'] ?? '', '/stock/where?q=FLT%201')]);

        // Consommation : page vide sans sortie ; avec deux sorties, chiffres, barres mensuelles et hausse signalée.
        $empty = $this->http($session, 'GET', '/stock/consumption')->body;
        self::assertStringContainsString('data-report-table="#cons-table"', $empty);
        self::assertStringNotContainsString('id="cons-table"', $empty);
        foreach ([[2, -10.0], [1, -40.0]] as [$ago, $value]) {
            $this->db->execute(
                "INSERT INTO stock_movements (part_id, site_id, type, quantity, delta, stock_after, moved_on, unit_cost, value, user_id, created_at)
                 VALUES (:p, :s, 'out', 1, -1, 9, :d, 20, :v, :u, NOW())",
                ['p' => $this->part, 's' => $this->kolwezi, 'd' => date('Y-m-15', (int) strtotime("first day of -$ago months")), 'v' => $value, 'u' => $this->keeperK]
            );
        }
        $cons = $this->http($session, 'GET', '/stock/consumption?group=site')->body;
        foreach (['id="cons-table"', 'class="cons-bars"', 'class="row-peek" tabindex="0" data-report="cons-row-0" data-top="1" data-spike="1"', 'id="cons-row-0"', '"FLT-100"', 'data-report="cons-month-' . date('Y-m', (int) strtotime('first day of -1 month')) . '"', 'cons-trend--up is-strong">▲ 300 %', 'data-sheet-export="pdf" data-sheet-source="cons-sheet"', '"trend"', '"footer":[', e(format_money(50)), 'Site KOLWEZI', 'data-report-rows="spike=1"', 'group=equipment'] as $needle) {
            self::assertStringContainsString($needle, $cons, $needle);
        }
        self::assertStringNotContainsString('▼ 100 %', $cons, 'mois en cours non comparé');
        self::assertStringContainsString(e(t('stock.unassigned')), $this->http($session, 'GET', '/stock/consumption?group=equipment')->body);

        // Un technicien n'a pas accès au module ; un lecteur consulte mais n'écrit pas.
        self::assertSame(403, $this->http($this->session($this->createUser('technician', [$this->kolwezi])), 'GET', '/stock')->status);
        $viewer = $this->session($this->createUser('viewer', [$this->kolwezi]));
        self::assertSame(200, $this->http($viewer, 'GET', '/stock')->status);
        self::assertSame(403, $this->http($viewer, 'GET', '/stock/transfers/create')->status);
        self::assertSame(403, $this->http($viewer, 'POST', '/stock/inventories', self::CSRF + ['site_id' => $this->kolwezi])->status);
        self::assertSame(419, $this->http($session, 'POST', '/stock/transfers', ['from_site_id' => $this->kolwezi])->status);
    }

    public function testTransferEndToEndOverHttp(): void
    {
        $this->http($this->session($this->keeperK), 'POST', "/parts/{$this->part}/movements", self::CSRF + ['site_id' => $this->kolwezi, 'type' => 'receipt', 'quantity' => '10']);

        // Demande par le magasin bénéficiaire.
        $likasi = $this->session($this->keeperL);
        $res = $this->http($likasi, 'POST', '/stock/transfers', self::CSRF + ['from_site_id' => $this->kolwezi, 'to_site_id' => $this->likasi, 'reason' => 'Rupture',
            'lines' => [['part_id' => $this->part, 'quantity' => '4'], ['part_id' => '', 'quantity' => '']]]);
        self::assertSame(302, $res->status);
        $id = (int) $this->value('SELECT id FROM stock_transfers');
        self::assertStringEndsWith("/stock/transfers/$id", $res->headers['Location']);
        $page = $this->http($likasi, 'GET', "/stock/transfers/$id")->body;
        self::assertStringContainsString('BT-', $page);
        self::assertStringNotContainsString('/act"', $page, 'Le demandeur ne valide pas sa demande');
        // Fiche du bon : parcours daté, chiffres ouvrant les lignes, annulation en fenêtre, description pour l'aperçu PDF / Excel.
        foreach (['tr-flow--log', 'data-kpis-report="#tr-lines"', 'data-sheet-export="pdf"', 'data-sheet-export="excel"', 'data-open="#transfer-cancel"'] as $needle) {
            self::assertStringContainsString($needle, $page, $needle);
        }
        self::assertSame(1, preg_match('#<script type="application/json" id="transfer-sheet">(.*?)</script>#s', $page, $found));
        $voucher = json_decode($found[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertStringStartsWith('bon-transfert-BT-', $voucher['filename']);
        self::assertCount(3, $voucher['signatures']);
        self::assertSame(4.0, (float) $voucher['sections'][1]['rows'][0][3], 'quantité demandée');
        self::assertCount(count($voucher['sections'][1]['headers']), $voucher['sections'][1]['rows'][0]);

        // Autorisation par la Direction Logistique depuis « Mes validations ».
        $logistics = $this->session($this->logistics);
        $inbox = $this->http($logistics, 'GET', '/approvals')->body;
        self::assertStringContainsString("/stock/transfers/$id#approval", $inbox);
        $request = (int) $this->value('SELECT id FROM approval_requests');
        self::assertStringContainsString("/approvals/$request/act", $this->http($logistics, 'GET', "/stock/transfers/$id")->body);
        // Le magasinier d'origine n'autorise pas : refusé (403) ou demande invisible hors de son périmètre (404).
        self::assertContains($this->http($this->session($this->keeperK), 'POST', "/approvals/$request/act", self::CSRF + ['decision' => 'favorable'])->status, [403, 404]);
        self::assertSame('requested', $this->value('SELECT status FROM stock_transfers'));
        $res = $this->http($logistics, 'POST', "/approvals/$request/act", self::CSRF + ['decision' => 'favorable']);
        self::assertStringEndsWith("/stock/transfers/$id", $res->headers['Location']);
        self::assertSame('authorized', $this->value('SELECT status FROM stock_transfers'));
        self::assertStringNotContainsString("/stock/transfers/$id", $this->http($logistics, 'GET', '/approvals')->body);

        // Expédition par Kolwezi, réception par Likasi.
        $kolwezi = $this->session($this->keeperK);
        self::assertStringContainsString("/stock/transfers/$id/ship", $this->http($kolwezi, 'GET', "/stock/transfers/$id")->body);
        self::assertSame(403, $this->http($likasi, 'POST', "/stock/transfers/$id/ship", self::CSRF)->status);
        $this->http($kolwezi, 'POST', "/stock/transfers/$id/ship", self::CSRF + ['shipped' => [$this->part => '4']]);
        self::assertSame('shipped', $this->value('SELECT status FROM stock_transfers'));
        // Vue de pilotage : flux, chiffre « en transit » ouvrant son détail, ligne avec avancement, liste complète quel que soit le statut demandé.
        $board = $this->http($logistics, 'GET', '/stock/transfers')->body;
        foreach (['tr-flow', 'data-report-rows="status=shipped"', 'data-status="shipped"', 'data-status-filter="#tr-table"', 'id="tr-rep"', 'data-static-export="pdf"', 'tr-progress'] as $needle) {
            self::assertStringContainsString($needle, $board, $needle);
        }
        self::assertStringNotContainsString('data-report-rows="status=requested"', $board, 'étape vide : rien à ouvrir');
        $other = $this->http($logistics, 'GET', '/stock/transfers?status=received')->body;
        self::assertStringContainsString('data-current="received"', $other);
        self::assertStringContainsString('data-status="shipped"', $other);
        self::assertSame(4.0, (float) $this->json($this->session($this->admin), '/stock/data?draw=1&consolidated=1')['data'][0]['in_transit']);

        self::assertStringContainsString("/stock/transfers/$id/receive", $this->http($likasi, 'GET', "/stock/transfers/$id")->body);
        $this->http($likasi, 'POST', "/stock/transfers/$id/receive", self::CSRF + ['received' => [$this->part => '4']]);
        self::assertSame(['received', 0], [$this->value('SELECT status FROM stock_transfers'), (int) $this->value('SELECT has_discrepancy FROM stock_transfers')]);
        $rows = array_column($this->json($this->session($this->admin), '/stock/data?draw=1')['data'], 'qty_close', 'site');
        self::assertSame(['Site KOLWEZI' => 6.0, 'Site LIKASI' => 4.0], array_map('floatval', $rows));
    }

    public function testInventoryAndPeriodClosingOverHttp(): void
    {
        $kolwezi = $this->session($this->keeperK);
        $this->http($kolwezi, 'POST', "/parts/{$this->part}/movements", self::CSRF + ['site_id' => $this->kolwezi, 'type' => 'receipt', 'quantity' => '10',
            'moved_on' => date('Y-m-d', strtotime(date('Y-m-01') . ' -10 days'))]);

        $this->http($kolwezi, 'POST', '/stock/inventories', self::CSRF + ['site_id' => $this->kolwezi]);
        $id = (int) $this->value('SELECT id FROM stock_inventories');
        $draft = $this->http($kolwezi, 'GET', "/stock/inventories/$id")->body;
        self::assertStringContainsString("counted[{$this->part}]", $draft);
        self::assertStringContainsString('data-inv-count="10"', $draft, 'théorique porté par le champ pour le calcul de l\'écart');
        self::assertStringContainsString('id="inv-lines" data-no-dt', $draft, 'saisie : toutes les lignes restent dans le formulaire');
        $this->http($kolwezi, 'POST', "/stock/inventories/$id/counts", self::CSRF + ['counted' => [$this->part => '9'], 'justification' => [$this->part => 'Casse'], 'submit' => '1']);
        self::assertSame(['submitted', 10.0], [$this->value('SELECT status FROM stock_inventories'), (float) $this->value('SELECT quantity FROM part_stocks')]);
        $page = $this->http($kolwezi, 'GET', "/stock/inventories/$id")->body;
        self::assertStringNotContainsString("counted[{$this->part}]", $page, 'Comptage verrouillé après soumission');
        // Fiche d'inventaire : parcours daté, chiffres ouvrant les lignes en écart, description pour l'aperçu PDF / Excel.
        foreach (['tr-flow--log', 'data-kpis-report="#inv-lines"', 'data-report-rows="gap=1"', 'data-status="gap"', 'data-sheet-export="pdf"', 'data-sheet-export="excel"'] as $needle) {
            self::assertStringContainsString($needle, $page, $needle);
        }
        self::assertSame(1, preg_match('#<script type="application/json" id="inventory-sheet">(.*?)</script>#s', $page, $found));
        $count = json_decode($found[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertStringStartsWith('inventaire-INV-', $count['filename']);
        self::assertSame('1 / 1', $count['kpis'][0]['value']);
        self::assertCount(1, $count['sections'][0]['rows'], 'une ligne en écart');
        self::assertSame([10.0, 9.0, -1.0], array_map('floatval', array_slice($count['sections'][0]['rows'][0], 4, 3)), 'théorique, compté, écart');
        self::assertSame('Casse', $count['sections'][0]['rows'][0][8]);
        self::assertCount(3, $count['signatures']);
        // Vue de pilotage des inventaires : parcours, ouverture en fenêtre, liste, synthèse pour l'aperçu PDF / Excel.
        $board = $this->http($kolwezi, 'GET', '/stock/inventories')->body;
        foreach (['tr-flow', 'data-report-rows="status=submitted"', 'data-status="submitted"', 'data-gap="1"', 'data-open="#inventory-new"', 'data-sheet-export="pdf"', 'data-sheet-export="excel"', 'id="inv-rep"'] as $needle) {
            self::assertStringContainsString($needle, $board, $needle);
        }
        self::assertStringNotContainsString('data-report-rows="status=approved"', $board, 'rien d\'approuvé : rien à ouvrir');
        self::assertSame(1, preg_match('#<script type="application/json" id="inv-sheet">(.*?)</script>#s', $board, $found));
        $synthesis = json_decode($found[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('1', $synthesis['kpis'][0]['value']);
        self::assertSame([], $synthesis['sections'][0]['rows'], 'par magasin : inventaires approuvés seulement');
        self::assertSame([1, 1, 1], array_slice($synthesis['sections'][1]['rows'][0], 4, 3), 'lignes, comptés, écarts');
        self::assertEqualsWithDelta(-12.0, (float) $synthesis['sections'][1]['rows'][0][7], 0.01, 'écart valorisé : 1 unité manquante au coût de l\'article (12)');
        $viewerBoard = $this->http($this->session($this->admin), 'GET', '/stock/inventories')->body;
        self::assertStringContainsString('id="inv-table"', $viewerBoard);

        // Clôture impossible tant qu'un inventaire est en attente sur la période.
        $logistics = $this->session($this->logistics);
        $lastMonth = date('Y-m', strtotime(date('Y-m-01') . ' -1 month'));
        $this->db->execute('UPDATE stock_inventories SET counted_on = :d', ['d' => $lastMonth . '-28']);
        $this->http($logistics, 'POST', '/stock/periods', self::CSRF + ['site_id' => $this->kolwezi, 'period' => $lastMonth], ['referer' => 'http://localhost/stock/periods']);
        self::assertSame(0, (int) $this->value('SELECT COUNT(*) FROM stock_periods'));

        $request = (int) $this->value('SELECT id FROM approval_requests');
        $this->http($logistics, 'POST', "/approvals/$request/act", self::CSRF + ['decision' => 'favorable']);
        self::assertSame(['approved', 9.0], [$this->value('SELECT status FROM stock_inventories'), (float) $this->value('SELECT quantity FROM part_stocks')]);

        self::assertSame(403, $this->http($kolwezi, 'POST', '/stock/periods', self::CSRF + ['site_id' => $this->kolwezi, 'period' => $lastMonth])->status);
        $this->http($logistics, 'POST', '/stock/periods', self::CSRF + ['site_id' => $this->kolwezi, 'period' => $lastMonth]);
        self::assertSame($lastMonth, $this->value('SELECT period FROM stock_periods'));
        $periods = $this->http($logistics, 'GET', '/stock/periods')->body;
        self::assertStringContainsString('Clôturée', $periods);
        // Vue de pilotage : grille magasins × mois, chiffres ouvrant leur détail, stock figé à la clôture, export.
        foreach (['per-grid', 'per-cell--closed', 'data-report="per-rep-closed"', 'data-report="per-rep-open"', 'data-static-export="excel"', 'name="period"'] as $needle) {
            self::assertStringContainsString($needle, $periods, $needle);
        }
        self::assertSame(1, preg_match('#<script type="application/json" id="per-rep-closed">(.*?)</script>#s', $periods, $found));
        $closedRep = json_decode($found[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(1, $closedRep['rows']);
        self::assertEqualsWithDelta(120.0, (float) $closedRep['rows'][0][5], 0.01, 'stock figé en fin de période : 10 unités à 12');
        // Le magasinier voit la grille mais aucun bouton de clôture.
        self::assertStringNotContainsString('name="period"', $this->http($kolwezi, 'GET', '/stock/periods')->body);
        self::assertSame(200, $this->http($logistics, 'GET', "/stock?site_id={$this->kolwezi}&period=$lastMonth")->status);
    }
}
