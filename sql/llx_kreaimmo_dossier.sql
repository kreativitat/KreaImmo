-- Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
-- SPDX-License-Identifier: GPL-3.0-or-later

CREATE TABLE IF NOT EXISTS llx_kreaimmo_dossier (
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer NOT NULL,
	fk_property integer NOT NULL,
	request_key varchar(32) NOT NULL,
	kind varchar(12) NOT NULL,
	category varchar(24) NOT NULL,
	title varchar(180) NOT NULL,
	reference_no varchar(128),
	party varchar(180),
	start_on date NOT NULL,
	end_on date,
	due_on date,
	review_on date,
	next_on date,
	amount_cents bigint DEFAULT 0 NOT NULL,
	paid_cents bigint DEFAULT 0 NOT NULL,
	paid_on date,
	reserve_cents bigint DEFAULT 0 NOT NULL,
	capital_cents bigint,
	fire_unit varchar(8),
	fire_common varchar(8),
	notes text,
	archived smallint DEFAULT 0 NOT NULL,
	revision integer DEFAULT 1 NOT NULL,
	date_creation datetime NOT NULL,
	fk_user_creat integer NOT NULL,
	tms timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	fk_user_modif integer
) ENGINE=innodb;
