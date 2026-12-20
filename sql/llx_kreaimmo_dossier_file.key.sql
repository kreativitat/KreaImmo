-- Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
-- SPDX-License-Identifier: GPL-3.0-or-later

ALTER TABLE llx_kreaimmo_dossier_file ADD UNIQUE INDEX uk_ki_dossier_file (fk_dossier, digest);
ALTER TABLE llx_kreaimmo_dossier_file ADD CONSTRAINT fk_ki_file_dossier FOREIGN KEY (fk_dossier) REFERENCES llx_kreaimmo_dossier(rowid);
