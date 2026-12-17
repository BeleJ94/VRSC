<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\DataTableRequest;

/**
 * TVA : taux et devises paramétrés, journal des achats, consolidations, état préparatoire et anomalies.
 * Les montants sont en devise de l'application ; les notes de crédit sont négatives et se déduisent d'elles-mêmes.
 */
final class VatRepository extends Repository
{
    public const SORTABLE = [
        'invoice_date' => 'x.invoice_date',
        'invoice_number' => 'x.invoice_number',
        'supplier' => 'x.supplier',
        'site' => 'x.site',
        'order_reference' => 'x.order_reference',
        'label' => 'x.label',
        'documents' => 'x.documents',
        'taxable' => 'x.taxable',
        'exempt' => 'x.exempt',
        'out_of_scope' => 'x.out_of_scope',
        'unspecified' => 'x.unspecified',
        'deductible' => 'x.deductible',
        'non_deductible' => 'x.non_deductible',
        'total' => 'x.total',
    ];

    public const GROUPS = ['supplier', 'site', 'project', 'period'];
    public const REGIMES = ['taxable', 'exempt', 'out_of_scope'];

    // --- Paramètres -------------------------------------------------------------------

    public function rates(bool $activeOnly = true): array
    {
        return $this->db->fetchAll('SELECT id, code, name, regime, rate, is_active FROM vat_rates ' . ($activeOnly ? 'WHERE is_active = 1 ' : '') . 'ORDER BY is_active DESC, regime, rate DESC, code');
    }

    public function findRate(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM vat_rates WHERE id = :id', ['id' => $id]);
    }

    public function rateCodeExists(string $code, ?int $exceptId): bool
    {
        return (bool) $this->db->fetchValue('SELECT 1 FROM vat_rates WHERE code = :c AND id <> :id', ['c' => $code, 'id' => $exceptId ?? 0]);
    }

    public function saveRate(?int $id, array $data): int
    {
        if ($id === null) {
            return $this->db->insert('INSERT INTO vat_rates (code, name, regime, rate, is_active) VALUES (:code, :name, :regime, :rate, :is_active)', $data);
        }
        $this->db->execute('UPDATE vat_rates SET code = :code, name = :name, regime = :regime, rate = :rate, is_active = :is_active WHERE id = :id', $data + ['id' => $id]);

        return $id;
    }

    /** Devises actives, avec leur dernier taux connu. */
    public function currencies(): array
    {
        return $this->db->fetchAll(
            'SELECT c.code, c.name, (SELECT r.rate FROM exchange_rates r WHERE r.currency_code = c.code ORDER BY r.valid_from DESC LIMIT 1) AS rate,
                    (SELECT MAX(r.valid_from) FROM exchange_rates r WHERE r.currency_code = c.code) AS valid_from
               FROM currencies c WHERE c.is_active = 1 ORDER BY c.code'
        );
    }

    public function currencyExists(string $code): bool
    {
        return (bool) $this->db->fetchValue('SELECT 1 FROM currencies WHERE code = :c AND is_active = 1', ['c' => $code]);
    }

    /** Dernier taux en vigueur à la date donnée. */
    public function rateAt(string $code, string $date): ?float
    {
        $row = $this->db->fetchOne('SELECT rate FROM exchange_rates WHERE currency_code = :c AND valid_from <= :d ORDER BY valid_from DESC LIMIT 1', ['c' => $code, 'd' => $date]);

        return $row === null ? null : (float) $row['rate'];
    }

    public function exchangeRates(int $limit = 60): array
    {
        return $this->db->fetchAll(
            "SELECT r.*, CONCAT(u.first_name, ' ', u.last_name) AS author FROM exchange_rates r LEFT JOIN users u ON u.id = r.created_by
              ORDER BY r.valid_from DESC, r.currency_code LIMIT " . max(1, $limit)
        );
    }

    public function exchangeRateExists(string $code, string $date): bool
    {
        return (bool) $this->db->fetchValue('SELECT 1 FROM exchange_rates WHERE currency_code = :c AND valid_from = :d', ['c' => $code, 'd' => $date]);
    }

    public function addExchangeRate(string $code, string $date, float $rate, ?int $userId): int
    {
        return $this->db->insert('INSERT INTO exchange_rates (currency_code, valid_from, rate, created_by) VALUES (:c, :d, :r, :u)', ['c' => $code, 'd' => $date, 'r' => $rate, 'u' => $userId]);
    }

    // --- Périodes ---------------------------------------------------------------------

    /** $lock : empêche un arrêté concurrent pendant l'enregistrement d'une pièce. */
    public function isClosed(string $period, bool $lock = false): bool
    {
        return (bool) $this->db->fetchValue('SELECT 1 FROM vat_closings WHERE period = :p' . ($lock ? ' LOCK IN SHARE MODE' : ''), ['p' => $period]);
    }

    public function firstOpenPeriod(string $month): string
    {
        while ($this->isClosed($month, true)) {
            $month = date('Y-m', (int) strtotime($month . '-01 +1 month'));
        }

        return $month;
    }

    public function closing(string $period): ?array
    {
        return $this->db->fetchOne(
            "SELECT c.*, CONCAT(u.first_name, ' ', u.last_name) AS closer FROM vat_closings c LEFT JOIN users u ON u.id = c.closed_by WHERE c.period = :p",
            ['p' => $period]
        );
    }

    public function addClosing(array $data): void
    {
        $this->db->execute(
            'INSERT INTO vat_closings (period, collected, deductible, non_deductible, balance, note, closed_by)
             VALUES (:period, :collected, :deductible, :non_deductible, :balance, :note, :closed_by)',
            $data
        );
    }

    // --- TVA collectée ----------------------------------------------------------------

    public function collected(string $from, string $to, ?int $siteId = null): array
    {
        [$scope, $params] = $this->scope->clause('v.site_id');

        return $this->db->fetchAll(
            "SELECT v.*, s.name AS site, CONCAT(u.first_name, ' ', u.last_name) AS author
               FROM vat_collected v JOIN sites s ON s.id = v.site_id LEFT JOIN users u ON u.id = v.created_by
              WHERE v.period BETWEEN :f AND :t AND $scope" . self::site('v', $siteId) . ' ORDER BY v.status, v.period, v.id',
            ['f' => $from, 't' => $to] + $params
        );
    }

    public function findCollected(int $id): ?array
    {
        [$scope, $params] = $this->scope->clause('v.site_id');

        return $this->db->fetchOne("SELECT v.* FROM vat_collected v WHERE v.id = :id AND $scope FOR UPDATE", ['id' => $id] + $params);
    }

    public function collectedExists(int $siteId, string $reference): bool
    {
        return (bool) $this->db->fetchValue("SELECT 1 FROM vat_collected WHERE site_id = :s AND reference = :r AND status = 'recorded'", ['s' => $siteId, 'r' => $reference]);
    }

    public function addCollected(array $data): int
    {
        $this->scope->assertAllows((int) $data['site_id']);

        return $this->db->insert(
            'INSERT INTO vat_collected (period, site_id, reference, base_amount, vat_amount, note, created_by) VALUES (:period, :site_id, :reference, :base_amount, :vat_amount, :note, :created_by)',
            $data
        );
    }

    public function cancelCollected(int $id, string $reason): void
    {
        $this->db->execute("UPDATE vat_collected SET status = 'cancelled', cancel_reason = :why WHERE id = :id", ['why' => $reason, 'id' => $id]);
    }

    // --- États ------------------------------------------------------------------------

    /**
     * Une ligne par pièce, bases ventilées par régime. « unspecified » : facture antérieure, sans lignes.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function documents(string $from, string $to, ?int $siteId): array
    {
        [$scope, $params] = $this->scope->clause('i.site_id');
        $pdo = $this->db->pdo();
        $base = $pdo->quote(url('/finance/invoices/'));
        $sql = "(SELECT i.id, i.doc_type, i.invoice_number, i.invoice_date, i.vat_period, i.supplier_id, sup.name AS supplier, i.supplier_tax_id, i.site_id, s.name AS site,
                        COALESCE(pj.code, '—') AS project, o.reference AS order_reference, r.reference AS request_reference, i.currency_code, i.exchange_rate, i.total_currency,
                        COALESCE(l.taxable, 0) AS taxable, COALESCE(l.exempt, 0) AS exempt, COALESCE(l.out_of_scope, 0) AS out_of_scope,
                        IF(l.invoice_id IS NULL, i.net_amount, 0) AS unspecified,
                        i.vat_deductible AS deductible, i.vat_amount - i.vat_deductible AS non_deductible, i.amount AS total, CONCAT($base, i.id) AS link
                   FROM supplier_invoices i
                   JOIN suppliers sup ON sup.id = i.supplier_id
                   JOIN sites s ON s.id = i.site_id
                   JOIN purchase_orders o ON o.id = i.order_id
                   JOIN purchase_requests r ON r.id = o.request_id
                   LEFT JOIN projects pj ON pj.id = r.project_id
                   LEFT JOIN (SELECT invoice_id, SUM(IF(regime = 'taxable', net_amount, 0)) AS taxable, SUM(IF(regime = 'exempt', net_amount, 0)) AS exempt,
                                     SUM(IF(regime = 'out_of_scope', net_amount, 0)) AS out_of_scope FROM supplier_invoice_lines GROUP BY invoice_id) l ON l.invoice_id = i.id
                  WHERE i.status = 'recorded' AND i.vat_period BETWEEN {$pdo->quote($from)} AND {$pdo->quote($to)} AND $scope" . self::site('i', $siteId) . ')';

        return [$sql, $params];
    }

    public function journal(DataTableRequest $dt, string $from, string $to, ?int $siteId): array
    {
        [$source, $params] = $this->documents($from, $to, $siteId);

        return $this->paginate($dt, 'x.*', "$source x", [], $params, [], [], ['x.invoice_number', 'x.supplier', 'x.supplier_tax_id', 'x.order_reference', 'x.request_reference']);
    }

    public function summary(DataTableRequest $dt, string $group, string $from, string $to, ?int $siteId): array
    {
        [$source, $params] = $this->documents($from, $to, $siteId);
        [$key, $label, $detail] = [
            'supplier' => ['d.supplier_id', 'MAX(d.supplier)', "COALESCE(MAX(d.supplier_tax_id), '')"],
            'site' => ['d.site_id', 'MAX(d.site)', "''"],
            'project' => ['d.project', 'd.project', "''"],
            'period' => ['d.vat_period', 'd.vat_period', "''"],
        ][$group];
        $grouped = "(SELECT $label AS label, $detail AS detail, COUNT(*) AS documents, SUM(d.taxable) AS taxable, SUM(d.exempt) AS exempt, SUM(d.out_of_scope) AS out_of_scope,
                            SUM(d.unspecified) AS unspecified, SUM(d.deductible) AS deductible, SUM(d.non_deductible) AS non_deductible, SUM(d.total) AS total
                       FROM $source d GROUP BY $key) x";

        return $this->paginate($dt, 'x.*', $grouped, [], $params, [], [], ['x.label', 'x.detail']);
    }

    /** Achats par régime, taux et déductibilité : corps de l'état préparatoire. */
    public function purchasesByRate(string $from, string $to, ?int $siteId): array
    {
        [$scope, $params] = $this->scope->clause('i.site_id');

        return $this->db->fetchAll(
            "SELECT l.regime, l.vat_rate, l.is_deductible, SUM(l.net_amount) AS net, SUM(l.vat_amount) AS vat
               FROM supplier_invoice_lines l JOIN supplier_invoices i ON i.id = l.invoice_id
              WHERE i.status = 'recorded' AND i.vat_period BETWEEN :f AND :t AND $scope" . self::site('i', $siteId) . '
              GROUP BY l.regime, l.vat_rate, l.is_deductible ORDER BY l.regime, l.vat_rate DESC, l.is_deductible DESC',
            ['f' => $from, 't' => $to] + $params
        );
    }

    /** Position de TVA : collectée − déductible. Positif = à reverser, négatif = crédit. */
    public function position(string $from, string $to, ?int $siteId): array
    {
        [$scope, $params] = $this->scope->clause('i.site_id');
        $purchases = array_map('floatval', $this->db->fetchOne(
            "SELECT COALESCE(SUM(i.net_amount), 0) AS net, COALESCE(SUM(i.vat_deductible), 0) AS deductible, COALESCE(SUM(i.vat_amount - i.vat_deductible), 0) AS non_deductible,
                    COALESCE(SUM(IF(NOT EXISTS (SELECT 1 FROM supplier_invoice_lines l WHERE l.invoice_id = i.id), i.net_amount, 0)), 0) AS unspecified, COUNT(*) AS documents
               FROM supplier_invoices i WHERE i.status = 'recorded' AND i.vat_period BETWEEN :f AND :t AND $scope" . self::site('i', $siteId),
            ['f' => $from, 't' => $to] + $params
        ) ?? []);
        $active = array_filter($this->collected($from, $to, $siteId), static fn (array $c): bool => $c['status'] === 'recorded');
        $sum = static fn (string $key): float => round(array_sum(array_map(static fn (array $c): float => (float) $c[$key], $active)), 2);

        return $purchases + ['collected' => $sum('vat_amount'), 'collected_base' => $sum('base_amount'), 'balance' => round($sum('vat_amount') - $purchases['deductible'], 2)];
    }

    /**
     * Pièces à vérifier : doublon probable, trop-payé au fournisseur, facturé au-delà de la commande, NIF absent ou
     * différent de la fiche fournisseur, TVA non ventilée, justificatif absent.
     *
     * @return list<array{code: string, id: int, invoice_number: string, supplier: string, site: string, amount: float, detail: string}>
     */
    public function anomalies(string $from, string $to, ?int $siteId): array
    {
        [$scope, $params] = $this->scope->clause('i.site_id');
        $rows = $this->db->fetchAll(
            "SELECT i.id, i.doc_type, i.invoice_number, i.amount, i.vat_deductible, i.supplier_tax_id, sup.tax_id, sup.name AS supplier, s.name AS site,
                    EXISTS (SELECT 1 FROM supplier_invoice_lines l WHERE l.invoice_id = i.id) AS has_lines,
                    EXISTS (SELECT 1 FROM attachments a WHERE a.entity_type = 'supplier_invoice' AND a.entity_id = i.id) AS has_file,
                    (SELECT GROUP_CONCAT(d.invoice_number ORDER BY d.id SEPARATOR ', ') FROM supplier_invoices d
                      WHERE d.supplier_id = i.supplier_id AND d.id <> i.id AND d.status = 'recorded' AND d.doc_type = i.doc_type AND d.amount = i.amount
                        AND ABS(DATEDIFF(d.invoice_date, i.invoice_date)) <= 31) AS twins,
                    IF(i.doc_type = 'invoice', i.amount + COALESCE((SELECT SUM(n.amount) FROM supplier_invoices n WHERE n.parent_id = i.id AND n.status = 'recorded'), 0)
                       - COALESCE((SELECT SUM(p.amount) FROM payment_requests p WHERE p.invoice_id = i.id AND p.status = 'paid'), 0), 0) AS unpaid,
                    (SELECT SUM(z.net_amount) FROM supplier_invoices z WHERE z.order_id = i.order_id AND z.status = 'recorded') - o.total_amount AS over_order
               FROM supplier_invoices i JOIN suppliers sup ON sup.id = i.supplier_id JOIN sites s ON s.id = i.site_id JOIN purchase_orders o ON o.id = i.order_id
              WHERE i.status = 'recorded' AND i.vat_period BETWEEN :f AND :t AND $scope" . self::site('i', $siteId) . ' ORDER BY i.invoice_date DESC, i.id DESC LIMIT 2000',
            ['f' => $from, 't' => $to] + $params
        );
        $normal = static fn (?string $v): string => strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $v));
        $out = [];
        foreach ($rows as $r) {
            $found = [];
            if ($r['twins'] !== null) {
                $found['duplicate'] = (string) $r['twins'];
            }
            if ((float) $r['unpaid'] < -0.005) {
                $found['supplier_credit'] = format_money(-(float) $r['unpaid']);
            }
            if ($r['doc_type'] === 'debit_note' && (float) $r['over_order'] > 0.05) {
                $found['over_order'] = format_money($r['over_order']);
            }
            if ($normal($r['supplier_tax_id']) === '') {
                if ((float) $r['vat_deductible'] != 0.0) {
                    $found['no_tax_id'] = '';
                }
            } elseif ($normal($r['tax_id']) !== '' && $normal($r['tax_id']) !== $normal($r['supplier_tax_id'])) {
                $found['tax_id_mismatch'] = $r['supplier_tax_id'] . ' ≠ ' . $r['tax_id'];
            }
            if (!(int) $r['has_lines']) {
                $found['no_breakdown'] = '';
            }
            if (!(int) $r['has_file']) {
                $found['no_file'] = '';
            }
            foreach ($found as $code => $detail) {
                $out[] = ['code' => $code, 'id' => (int) $r['id'], 'invoice_number' => (string) $r['invoice_number'], 'supplier' => (string) $r['supplier'],
                    'site' => (string) $r['site'], 'amount' => (float) $r['amount'], 'detail' => $detail];
            }
        }

        return $out;
    }

    private static function site(string $alias, ?int $siteId): string
    {
        return $siteId !== null ? " AND $alias.site_id = " . (int) $siteId : '';
    }
}
