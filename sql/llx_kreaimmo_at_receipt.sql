-- Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
-- SPDX-License-Identifier: GPL-3.0-or-later
CREATE TABLE IF NOT EXISTS llx_kreaimmo_at_receipt (
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer NOT NULL,
	at_ref varchar(48) NOT NULL,
	source_data text NOT NULL,
	date_creation datetime NOT NULL,
	fk_user_creat integer NOT NULL,
	fk_receipt integer,
	fk_user_confirm integer,
	date_confirm datetime
) ENGINE=innodb;
