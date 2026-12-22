-- Factures fournisseurs en lignes avec TVA, devises, notes de crédit / débit, TVA collectée et périodes de TVA
-- (cahier des charges complémentaire du 09/12/2026, § 1.2).
-- Rejouable (comme 0035 à 0039) : chaque instruction ne fait rien si son objet existe déjà, pour une base
-- dont une partie du schéma était en place sans que la migration soit enregistrée.

CREATE TABLE IF NOT EXISTS currencies (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    code       CHAR(3)      NOT NULL,
    name       VARCHAR(60)  NOT NULL,
    is_active  TINYINT(1)   NOT NULL DEFAULT 1,
    PRIMARY KEY (id),
    UNIQUE KEY uq_currencies_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO currencies (code, name) VALUES ('USD', 'Dollar américain'), ('CDF', 'Franc congolais'), ('EUR', 'Euro');

-- Taux daté : nombre d'unités de la devise pour 1 unité de la devise de l'application (ex. 1 USD = n CDF).
CREATE TABLE IF NOT EXISTS exchange_rates (
    id            INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    currency_code CHAR(3)       NOT NULL,
    valid_from    DATE          NOT NULL,
    rate          DECIMAL(18,6) NOT NULL,
    created_by    INT UNSIGNED  NULL,
    created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_exchange_rates (currency_code, valid_from),
    CONSTRAINT fk_xr_currency FOREIGN KEY (currency_code) REFERENCES currencies (code),
    CONSTRAINT fk_xr_user FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT chk_xr_rate CHECK (rate > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Taux paramétrés. Le taux est recopié sur chaque ligne de facture : le modifier ne change pas les factures passées.
CREATE TABLE IF NOT EXISTS vat_rates (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    code       VARCHAR(20)  NOT NULL,
    name       VARCHAR(100) NOT NULL,
    regime     ENUM('taxable','exempt','out_of_scope') NOT NULL,
    rate       DECIMAL(5,2) NOT NULL DEFAULT 0,
    is_active  TINYINT(1)   NOT NULL DEFAULT 1,
    PRIMARY KEY (id),
    UNIQUE KEY uq_vat_rates_code (code),
    CONSTRAINT chk_vat_rate CHECK (rate >= 0 AND rate <= 100 AND (regime = 'taxable' OR rate = 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO vat_rates (code, name, regime, rate) VALUES
    ('TVA16', 'TVA 16 %', 'taxable', 16.00),
    ('EXO', 'Exonéré', 'exempt', 0),
    ('NS', 'Non soumis', 'out_of_scope', 0);

-- amount reste le montant TTC à payer, en devise de l'application ; il est négatif pour une note de crédit.
ALTER TABLE supplier_invoices DROP CONSTRAINT IF EXISTS chk_sinv_amount;
ALTER TABLE supplier_invoices
    ADD COLUMN IF NOT EXISTS doc_type         ENUM('invoice','credit_note','debit_note') NOT NULL DEFAULT 'invoice' AFTER id,
    ADD COLUMN IF NOT EXISTS parent_id        INT UNSIGNED  NULL AFTER doc_type,
    ADD COLUMN IF NOT EXISTS supplier_tax_id  VARCHAR(40)   NULL AFTER supplier_id,
    ADD COLUMN IF NOT EXISTS vat_period       CHAR(7)       NOT NULL DEFAULT '' AFTER due_date,
    ADD COLUMN IF NOT EXISTS currency_code    CHAR(3)       NOT NULL DEFAULT 'USD' AFTER vat_period,
    ADD COLUMN IF NOT EXISTS exchange_rate    DECIMAL(18,6) NOT NULL DEFAULT 1 AFTER currency_code,
    ADD COLUMN IF NOT EXISTS total_currency   DECIMAL(18,2) NOT NULL DEFAULT 0 AFTER exchange_rate,
    ADD COLUMN IF NOT EXISTS net_amount       DECIMAL(16,2) NOT NULL DEFAULT 0 AFTER amount,
    ADD COLUMN IF NOT EXISTS vat_amount       DECIMAL(16,2) NOT NULL DEFAULT 0 AFTER net_amount,
    ADD COLUMN IF NOT EXISTS vat_deductible   DECIMAL(16,2) NOT NULL DEFAULT 0 AFTER vat_amount,
    ADD COLUMN IF NOT EXISTS reason           VARCHAR(255)  NULL AFTER note,
    ADD KEY IF NOT EXISTS idx_sinv_parent (parent_id),
    ADD KEY IF NOT EXISTS idx_sinv_period (vat_period, status),
    ADD CONSTRAINT fk_sinv_parent FOREIGN KEY IF NOT EXISTS (parent_id) REFERENCES supplier_invoices (id),
    ADD CONSTRAINT IF NOT EXISTS chk_sinv_sign CHECK ((doc_type = 'credit_note' AND amount < 0) OR (doc_type <> 'credit_note' AND amount > 0));

-- Factures antérieures : ventilation inconnue. Le montant est repris tel quel, sans TVA, et signalé en anomalie.
UPDATE supplier_invoices i JOIN suppliers s ON s.id = i.supplier_id
   SET i.net_amount = i.amount, i.total_currency = i.amount, i.supplier_tax_id = s.tax_id, i.vat_period = DATE_FORMAT(i.invoice_date, '%Y-%m')
 WHERE i.vat_period = '';

-- Montants *_currency : devise de la facture. net_amount et vat_amount : devise de l'application.
CREATE TABLE IF NOT EXISTS supplier_invoice_lines (
    id            INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    invoice_id    INT UNSIGNED  NOT NULL,
    position      SMALLINT UNSIGNED NOT NULL,
    label         VARCHAR(190)  NOT NULL,
    quantity      DECIMAL(14,3) NOT NULL,
    unit_price    DECIMAL(18,4) NOT NULL,
    vat_rate_id   INT UNSIGNED  NOT NULL,
    regime        ENUM('taxable','exempt','out_of_scope') NOT NULL,
    vat_rate      DECIMAL(5,2)  NOT NULL DEFAULT 0,
    is_deductible TINYINT(1)    NOT NULL DEFAULT 0,
    net_currency  DECIMAL(18,2) NOT NULL,
    vat_currency  DECIMAL(18,2) NOT NULL DEFAULT 0,
    net_amount    DECIMAL(16,2) NOT NULL,
    vat_amount    DECIMAL(16,2) NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_sil_invoice (invoice_id, position),
    CONSTRAINT fk_sil_invoice FOREIGN KEY (invoice_id) REFERENCES supplier_invoices (id) ON DELETE CASCADE,
    CONSTRAINT fk_sil_rate FOREIGN KEY (vat_rate_id) REFERENCES vat_rates (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- TVA collectée, reportée depuis l'outil de facturation : le logiciel n'émet pas de facture client.
CREATE TABLE IF NOT EXISTS vat_collected (
    id            INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    period        CHAR(7)       NOT NULL,
    site_id       INT UNSIGNED  NOT NULL,
    reference     VARCHAR(80)   NOT NULL,
    base_amount   DECIMAL(16,2) NOT NULL,
    vat_amount    DECIMAL(16,2) NOT NULL,
    note          VARCHAR(255)  NULL,
    status        ENUM('recorded','cancelled') NOT NULL DEFAULT 'recorded',
    cancel_reason VARCHAR(255)  NULL,
    created_by    INT UNSIGNED  NULL,
    created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_vcol_period (period, status),
    CONSTRAINT fk_vcol_site FOREIGN KEY (site_id) REFERENCES sites (id),
    CONSTRAINT fk_vcol_user FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Période arrêtée : chiffres figés, plus aucune pièce n'y entre ni n'en sort.
CREATE TABLE IF NOT EXISTS vat_closings (
    period             CHAR(7)       NOT NULL,
    collected          DECIMAL(16,2) NOT NULL,
    deductible         DECIMAL(16,2) NOT NULL,
    non_deductible     DECIMAL(16,2) NOT NULL,
    balance            DECIMAL(16,2) NOT NULL,
    note               VARCHAR(255)  NULL,
    closed_by          INT UNSIGNED  NULL,
    closed_at          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (period),
    CONSTRAINT fk_vclo_user FOREIGN KEY (closed_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
