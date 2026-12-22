-- Gouvernance des accès (cahier des charges complémentaire § 2) : administrateur technique sans accès métier,
-- Direction des opérations, et droit d'export accordé compte par compte.
ALTER TABLE users
    MODIFY role ENUM('admin','manager','technician','viewer','encoder',
                     'requester','supervisor','logistics','storekeeper','buyer','cashier','finance','director','operations','sysadmin') NOT NULL DEFAULT 'viewer',
    ADD COLUMN IF NOT EXISTS can_export TINYINT(1) NOT NULL DEFAULT 1 AFTER all_sites;
