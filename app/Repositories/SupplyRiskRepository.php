<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Délais d'approvisionnement et indicateurs de risque (KRI) des achats, sur les 12 derniers mois et dans le périmètre de sites :
 * délai commande → réception par fournisseur, délai demande → satisfaction par article, commandes en retard,
 * ruptures probables (stock disponible qui ne couvre pas le délai d'approvisionnement, sans commande en cours).
 */
final class SupplyRiskRepository extends Repository
{
    /** Délai retenu quand un article n'a encore jamais été approvisionné par achat. */
    public const DEFAULT_LEAD_DAYS = 30;
    /** Fenêtre de consommation utilisée pour la couverture du stock. */
    public const CONSUMPTION_DAYS = 90;
    /** Un EDB approuvé non exécuté depuis plus longtemps est signalé. */
    public const STALE_EDB_DAYS = 30;

    /** Clause de site (périmètre + filtre éventuel) sur la colonne donnée. */
    private function sites(string $column, ?int $siteId, string $prefix): array
    {
        [$sql, $params] = $this->scope->clause($column);
        if ($siteId !== null) {
            $sql .= " AND $column = :{$prefix}_site";
            $params[$prefix . '_site'] = $siteId;
        }

        return [$sql, $params];
    }

    /** Accès refusés et connexions échouées des 30 derniers jours (journal d'activité, tous sites). */
    public function accessIncidents(int $days = 30): array
    {
        $row = $this->db->fetchOne(
            "SELECT COALESCE(SUM(action = 'access_denied'), 0) AS access_denied, COALESCE(SUM(action = 'login_failed'), 0) AS login_failed
               FROM activity_log WHERE action IN ('access_denied', 'login_failed') AND created_at >= DATE_SUB(NOW(), INTERVAL " . $days . ' DAY)'
        ) ?? [];

        return ['access_denied' => (int) ($row['access_denied'] ?? 0), 'login_failed' => (int) ($row['login_failed'] ?? 0)];
    }

    /** Commandes des 12 derniers mois avec leur première et dernière réception. */
    private function ordersSql(string $scopeSql): string
    {
        return "SELECT o.id, o.supplier_id, o.site_id, o.status, o.ordered_at, o.expected_on,
                       MIN(g.received_at) AS first_receipt, MAX(g.received_at) AS last_receipt
                  FROM purchase_orders o
                  LEFT JOIN goods_receipts g ON g.order_id = o.id
                 WHERE o.status <> 'cancelled' AND o.ordered_at >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH) AND $scopeSql
                 GROUP BY o.id";
    }

    /** @return array{late_orders: int, late_amount: float, avg_lead_days: float|null, on_time_rate: float|null, stale_edb: int, stockouts: int} */
    public function kpis(?int $siteId = null): array
    {
        [$scopeSql, $params] = $this->sites('o.site_id', $siteId, 'k');
        $row = $this->db->fetchOne(
            "SELECT AVG(CASE WHEN x.status = 'received' THEN DATEDIFF(x.last_receipt, x.ordered_at) END) AS avg_lead,
                    SUM(x.status = 'received' AND x.expected_on IS NOT NULL) AS dated,
                    SUM(x.status = 'received' AND x.expected_on IS NOT NULL AND DATE(x.last_receipt) <= x.expected_on) AS on_time
               FROM (" . $this->ordersSql($scopeSql) . ") x",
            $params
        ) ?? [];
        [$s2, $p2] = $this->sites('o.site_id', $siteId, 'l');
        $late = $this->db->fetchOne(
            "SELECT COUNT(*) AS n, COALESCE(SUM(o.total_amount), 0) AS amount FROM purchase_orders o
              WHERE o.status IN ('issued', 'partially_received') AND o.expected_on < CURDATE() AND $s2",
            $p2
        ) ?? [];
        [$s3, $p3] = $this->sites('r.site_id', $siteId, 'e');
        $stale = (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM purchase_requests r WHERE r.status = 'approved' AND r.approved_at < DATE_SUB(NOW(), INTERVAL " . self::STALE_EDB_DAYS . " DAY) AND $s3",
            $p3
        );
        $dated = (int) ($row['dated'] ?? 0);

        return [
            'late_orders' => (int) ($late['n'] ?? 0),
            'late_amount' => (float) ($late['amount'] ?? 0),
            'avg_lead_days' => isset($row['avg_lead']) ? round((float) $row['avg_lead'], 1) : null,
            'on_time_rate' => $dated > 0 ? round((int) $row['on_time'] / $dated * 100, 1) : null,
            'stale_edb' => $stale,
            'stockouts' => count($this->stockouts($siteId)),
        ];
    }

    /** Par fournisseur : commandes, délai moyen et maximal commande → réception complète, taux de livraison à l'heure, retards en cours. */
    public function suppliers(?int $siteId = null): array
    {
        [$scopeSql, $params] = $this->sites('o.site_id', $siteId, 's');

        return $this->db->fetchAll(
            "SELECT su.id, su.code, su.name, COUNT(*) AS orders,
                    SUM(x.status = 'received') AS received,
                    ROUND(AVG(CASE WHEN x.status = 'received' THEN DATEDIFF(x.last_receipt, x.ordered_at) END), 1) AS avg_days,
                    MAX(CASE WHEN x.status = 'received' THEN DATEDIFF(x.last_receipt, x.ordered_at) END) AS max_days,
                    ROUND(100 * SUM(x.status = 'received' AND x.expected_on IS NOT NULL AND DATE(x.last_receipt) <= x.expected_on)
                          / NULLIF(SUM(x.status = 'received' AND x.expected_on IS NOT NULL), 0), 1) AS on_time_rate,
                    SUM(x.status IN ('issued', 'partially_received') AND x.expected_on < CURDATE()) AS late_open
               FROM (" . $this->ordersSql($scopeSql) . ") x
               JOIN suppliers su ON su.id = x.supplier_id
              GROUP BY su.id, su.code, su.name
              ORDER BY late_open DESC, avg_days DESC, su.name",
            $params
        );
    }

    /** Par article : délai moyen entre la demande (EDB) et chaque satisfaction, ventilé selon l'origine (stock, transfert, achat). */
    public function parts(?int $siteId = null, int $limit = 100): array
    {
        [$scopeSql, $params] = $this->sites('r.site_id', $siteId, 'p');

        return $this->db->fetchAll(
            "SELECT p.id, p.reference, p.name, COUNT(DISTINCT l.id) AS line_count,
                    ROUND(AVG(DATEDIFF(f.done_at, r.requested_at)), 1) AS avg_days,
                    ROUND(AVG(CASE WHEN f.kind = 'stock' THEN DATEDIFF(f.done_at, r.requested_at) END), 1) AS stock_days,
                    ROUND(AVG(CASE WHEN f.kind = 'transfer' THEN DATEDIFF(f.done_at, r.requested_at) END), 1) AS transfer_days,
                    ROUND(AVG(CASE WHEN f.kind = 'purchase' THEN DATEDIFF(f.done_at, r.requested_at) END), 1) AS purchase_days,
                    MAX(DATEDIFF(f.done_at, r.requested_at)) AS max_days
               FROM purchase_fulfilments f
               JOIN purchase_request_lines l ON l.id = f.request_line_id
               JOIN purchase_requests r ON r.id = l.request_id
               JOIN parts p ON p.id = l.part_id
              WHERE f.done_at >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH) AND $scopeSql
              GROUP BY p.id, p.reference, p.name
              ORDER BY avg_days DESC, p.reference
              LIMIT " . max(1, $limit),
            $params
        );
    }

    /** EDB approuvés depuis plus de STALE_EDB_DAYS jours et toujours pas exécutés, les plus anciens d'abord. */
    public function staleRequests(?int $siteId = null): array
    {
        [$scopeSql, $params] = $this->sites('r.site_id', $siteId, 'sr');

        return $this->db->fetchAll(
            "SELECT r.id, r.reference, r.subject, r.urgency, r.approved_at, DATEDIFF(CURDATE(), r.approved_at) AS days, s.name AS site
               FROM purchase_requests r JOIN sites s ON s.id = r.site_id
              WHERE r.status = 'approved' AND r.approved_at < DATE_SUB(NOW(), INTERVAL " . self::STALE_EDB_DAYS . " DAY) AND $scopeSql
              ORDER BY r.approved_at, r.id",
            $params
        );
    }

    /** Commandes ouvertes dont la date de livraison prévue est dépassée. */
    public function lateOrders(?int $siteId = null): array
    {
        [$scopeSql, $params] = $this->sites('o.site_id', $siteId, 'o');

        return $this->db->fetchAll(
            "SELECT o.id, o.reference, o.status, o.expected_on, o.ordered_at, o.total_amount, DATEDIFF(CURDATE(), o.expected_on) AS days_late,
                    su.name AS supplier, s.name AS site, r.id AS request_id, r.reference AS request_reference, r.urgency
               FROM purchase_orders o
               JOIN suppliers su ON su.id = o.supplier_id
               JOIN sites s ON s.id = o.site_id
               JOIN purchase_requests r ON r.id = o.request_id
              WHERE o.status IN ('issued', 'partially_received') AND o.expected_on < CURDATE() AND $scopeSql
              ORDER BY days_late DESC, o.reference",
            $params
        );
    }

    /**
     * Ruptures probables par magasin : stock disponible sous le seuil minimum, ou dont la couverture
     * (disponible ÷ consommation journalière des 90 derniers jours) est plus courte que le délai d'approvisionnement de l'article,
     * sans commande ni transfert en cours vers ce magasin qui suffise à couvrir le délai.
     */
    public function stockouts(?int $siteId = null): array
    {
        [$scopeSql, $params] = $this->sites('ps.site_id', $siteId, 'r');
        $rows = $this->db->fetchAll(
            "SELECT p.id AS part_id, p.reference, p.name, p.unit, s.id AS site_id, s.name AS site,
                    GREATEST(ps.quantity - ps.reserved, 0) AS available, ps.min_quantity,
                    COALESCE(c.consumed, 0) / " . self::CONSUMPTION_DAYS . " AS daily,
                    COALESCE(lt.lead_days, " . self::DEFAULT_LEAD_DAYS . ") AS lead_days, lt.lead_days IS NULL AS lead_default,
                    COALESCE(oo.on_order, 0) + COALESCE(tr.in_transfer, 0) AS incoming
               FROM part_stocks ps
               JOIN parts p ON p.id = ps.part_id AND p.is_active = 1
               JOIN sites s ON s.id = ps.site_id AND s.is_active = 1
               LEFT JOIN (SELECT part_id, site_id, SUM(quantity) AS consumed FROM stock_movements
                           WHERE type = 'out' AND moved_on >= DATE_SUB(CURDATE(), INTERVAL " . self::CONSUMPTION_DAYS . " DAY)
                           GROUP BY part_id, site_id) c ON c.part_id = ps.part_id AND c.site_id = ps.site_id
               LEFT JOIN (SELECT l.part_id, AVG(DATEDIFF(g.received_at, o.ordered_at)) AS lead_days
                            FROM goods_receipts g
                            JOIN purchase_orders o ON o.id = g.order_id
                            JOIN purchase_order_lines ol ON ol.order_id = o.id
                            JOIN purchase_request_lines l ON l.id = ol.request_line_id
                           WHERE l.part_id IS NOT NULL AND g.received_at >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH)
                           GROUP BY l.part_id) lt ON lt.part_id = ps.part_id
               LEFT JOIN (SELECT l.part_id, o.site_id, SUM(ol.qty_ordered - ol.qty_received) AS on_order
                            FROM purchase_order_lines ol
                            JOIN purchase_orders o ON o.id = ol.order_id AND o.status IN ('issued', 'partially_received')
                            JOIN purchase_request_lines l ON l.id = ol.request_line_id
                           GROUP BY l.part_id, o.site_id) oo ON oo.part_id = ps.part_id AND oo.site_id = ps.site_id
               LEFT JOIN (SELECT tl.part_id, t.to_site_id, SUM(COALESCE(tl.qty_shipped, tl.qty_requested)) AS in_transfer
                            FROM stock_transfer_lines tl
                            JOIN stock_transfers t ON t.id = tl.transfer_id AND t.status IN ('requested', 'authorized', 'shipped')
                           GROUP BY tl.part_id, t.to_site_id) tr ON tr.part_id = ps.part_id AND tr.to_site_id = ps.site_id
              WHERE $scopeSql AND (COALESCE(c.consumed, 0) > 0 OR ps.min_quantity > 0)",
            $params
        );
        $risks = [];
        foreach ($rows as $row) {
            $available = (float) $row['available'];
            $daily = (float) $row['daily'];
            $lead = (float) $row['lead_days'];
            $incoming = (float) $row['incoming'];
            $cover = $daily > 0 ? $available / $daily : null;
            $needed = $daily * $lead;
            $belowMin = $available < (float) $row['min_quantity'];
            $shortCover = $cover !== null && $cover < $lead;
            if (!$belowMin && !$shortCover) {
                continue;
            }
            // Couvert par ce qui arrive : plus de risque.
            if ($available + $incoming >= max($needed, (float) $row['min_quantity'])) {
                continue;
            }
            $risks[] = $row + [
                'cover_days' => $cover !== null ? round($cover, 1) : null,
                'needed' => round($needed, 2),
                'shortage' => round(max($needed, (float) $row['min_quantity']) - $available - $incoming, 2),
                'level' => $available <= 0 || ($cover !== null && $cover < $lead / 2) ? 'critical' : 'high',
            ];
        }
        usort($risks, static fn (array $a, array $b): int => [$a['level'] === 'critical' ? 0 : 1, $a['cover_days'] ?? INF] <=> [$b['level'] === 'critical' ? 0 : 1, $b['cover_days'] ?? INF]);

        return $risks;
    }
}
