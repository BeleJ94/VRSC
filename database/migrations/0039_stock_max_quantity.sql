-- Seuil maximum par article et par magasin : au-delà, le stock est signalé en excédent (0 = pas de seuil défini).
ALTER TABLE part_stocks
    ADD COLUMN IF NOT EXISTS max_quantity DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER min_quantity;
