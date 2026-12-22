-- Imputation d'un décaissement à un engin : repris de l'EDB pour une facture ou une avance (traçabilité),
-- saisi pour une dépense directe (qui devient alors un coût de l'engin une fois payée).
ALTER TABLE payment_requests
    ADD COLUMN IF NOT EXISTS equipment_id INT UNSIGNED NULL AFTER department_id,
    ADD KEY IF NOT EXISTS idx_payment_equipment (equipment_id),
    ADD CONSTRAINT fk_payment_equipment FOREIGN KEY IF NOT EXISTS (equipment_id) REFERENCES equipment (id) ON DELETE SET NULL;

UPDATE payment_requests p JOIN purchase_requests r ON r.id = p.request_id
   SET p.equipment_id = r.equipment_id
 WHERE p.equipment_id IS NULL AND r.equipment_id IS NOT NULL;
