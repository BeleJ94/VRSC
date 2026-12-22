-- Coûts et stocks (cahier des charges complémentaire § 3.2 et 8.1) : bon de sortie des pièces d'OT, EDB rattaché à un OT,
-- centre de coûts des engins, validation mensuelle des coûts par le site avant la clôture centrale.
ALTER TABLE work_order_parts
    ADD COLUMN IF NOT EXISTS document_ref VARCHAR(20) NULL AFTER unit_cost,
    ADD COLUMN IF NOT EXISTS request_id INT UNSIGNED NULL AFTER document_ref,
    ADD CONSTRAINT fk_wop_request FOREIGN KEY IF NOT EXISTS (request_id) REFERENCES purchase_requests (id) ON DELETE SET NULL;

ALTER TABLE purchase_requests
    ADD COLUMN IF NOT EXISTS work_order_id INT UNSIGNED NULL AFTER equipment_id,
    ADD KEY IF NOT EXISTS idx_pr_work_order (work_order_id),
    ADD CONSTRAINT fk_pr_work_order FOREIGN KEY IF NOT EXISTS (work_order_id) REFERENCES work_orders (id) ON DELETE SET NULL;

ALTER TABLE equipment
    ADD COLUMN IF NOT EXISTS cost_center_id INT UNSIGNED NULL AFTER project_id,
    ADD CONSTRAINT fk_equipment_cost_center FOREIGN KEY IF NOT EXISTS (cost_center_id) REFERENCES cost_centers (id) ON DELETE SET NULL;

CREATE TABLE IF NOT EXISTS equipment_cost_validations (
    site_id       INT UNSIGNED NOT NULL,
    period        CHAR(7)      NOT NULL,
    note          VARCHAR(500) NULL,
    validated_by  INT UNSIGNED NULL,
    validated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (site_id, period),
    CONSTRAINT fk_ecv_site FOREIGN KEY (site_id) REFERENCES sites (id),
    CONSTRAINT fk_ecv_user FOREIGN KEY (validated_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Périodes déjà clôturées : validées de fait par la clôture.
INSERT IGNORE INTO equipment_cost_validations (site_id, period, note, validated_by, validated_at)
SELECT site_id, period, 'Clôture antérieure à la validation par site', closed_by, closed_at FROM equipment_cost_periods;
