-- Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
-- SPDX-License-Identifier: GPL-3.0-or-later

ALTER TABLE llx_kreaimmo_dossier_history ADD UNIQUE INDEX uk_ki_dossier_revision (fk_dossier, revision);
ALTER TABLE llx_kreaimmo_dossier_history ADD CONSTRAINT fk_ki_history_dossier FOREIGN KEY (fk_dossier) REFERENCES llx_kreaimmo_dossier(rowid);
