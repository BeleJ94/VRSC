-- Renvoi d'un EDB pour correction (cahier des charges complémentaire) : l'approbateur renvoie le besoin au demandeur
-- avec un motif ; le demandeur le corrige puis le soumet de nouveau (nouveau circuit d'approbation).
ALTER TABLE approval_requests
    MODIFY status ENUM('pending','approved','rejected','cancelled','returned') NOT NULL DEFAULT 'pending';

ALTER TABLE approval_actions
    MODIFY decision ENUM('favorable','unfavorable','returned') NOT NULL;

ALTER TABLE purchase_requests
    MODIFY status ENUM('pending','returned','approved','executed','cancelled') NOT NULL DEFAULT 'pending',
    ADD COLUMN IF NOT EXISTS return_reason VARCHAR(500) NULL AFTER cancel_reason,
    ADD COLUMN IF NOT EXISTS returned_at DATETIME NULL AFTER return_reason,
    ADD COLUMN IF NOT EXISTS return_count SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER returned_at;
