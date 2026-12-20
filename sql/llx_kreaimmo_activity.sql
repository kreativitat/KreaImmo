-- Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
-- SPDX-License-Identifier: GPL-3.0-or-later

-- Only the parent key selected by resource is written. Its FK preserves the original record.
CREATE TABLE IF NOT EXISTS llx_kreaimmo_activity (
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer NOT NULL,
	resource varchar(20) NOT NULL,
	fk_owner integer,
	fk_building integer,
	fk_property integer,
	fk_renter integer,
	fk_rent integer,
	fk_receipt integer,
	fk_payment integer,
	fk_cost integer,
	fk_immocompteur integer,
	fk_dossier integer,
	kind varchar(12) NOT NULL,
	title varchar(180) NOT NULL,
	body text,
	occurred_on date,
	url varchar(512),
	fk_communication integer,
	request_key varchar(64) NOT NULL,
	date_creation datetime NOT NULL,
	fk_user_creat integer NOT NULL
) ENGINE=innodb;
