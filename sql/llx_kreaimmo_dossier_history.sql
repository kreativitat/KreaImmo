-- Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
-- SPDX-License-Identifier: GPL-3.0-or-later

CREATE TABLE IF NOT EXISTS llx_kreaimmo_dossier_history (
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	fk_dossier integer NOT NULL,
	revision integer NOT NULL,
	previous_data text NOT NULL,
	date_creation datetime NOT NULL,
	fk_user_creat integer NOT NULL
) ENGINE=innodb;
