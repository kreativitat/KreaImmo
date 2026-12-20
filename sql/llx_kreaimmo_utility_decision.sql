-- Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
-- SPDX-License-Identifier: GPL-3.0-or-later

CREATE TABLE IF NOT EXISTS llx_kreaimmo_utility_decision (
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer NOT NULL,
	fk_invoice integer NOT NULL,
	outcome varchar(16) NOT NULL,
	reason varchar(24) NOT NULL,
	fk_category integer,
	fk_user integer NOT NULL,
	date_creation datetime NOT NULL,
	fk_reviewer integer,
	date_review datetime,
	UNIQUE KEY uk_kreaimmo_utility_invoice (entity, fk_invoice),
	KEY idx_kreaimmo_utility_queue (entity, outcome, date_review, rowid)
) ENGINE=InnoDB;
