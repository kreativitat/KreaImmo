-- Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
-- SPDX-License-Identifier: GPL-3.0-or-later

ALTER TABLE llx_kreaimmo_dossier ADD UNIQUE INDEX uk_ki_dossier_request (entity, request_key);
ALTER TABLE llx_kreaimmo_dossier ADD INDEX idx_ki_dossier_due (entity, archived, next_on);
ALTER TABLE llx_kreaimmo_dossier ADD INDEX idx_ki_dossier_property (fk_property, kind);
ALTER TABLE llx_kreaimmo_dossier ADD CONSTRAINT fk_ki_dossier_property FOREIGN KEY (fk_property) REFERENCES llx_kreaimmo_immoproperty(rowid);
