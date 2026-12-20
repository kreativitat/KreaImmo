-- Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
-- SPDX-License-Identifier: GPL-3.0-or-later

CREATE TABLE IF NOT EXISTS llx_kreaimmo_tenant_allocation (
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer NOT NULL,
	fk_cost integer NOT NULL,
	fk_property integer NOT NULL,
	fk_owner integer NOT NULL,
	fk_cost_type integer NOT NULL,
	date_start date NOT NULL,
	date_end date NOT NULL,
	currency char(3) NOT NULL,
	amount_cents bigint NOT NULL,
	owner_cents bigint NOT NULL,
	active smallint DEFAULT 1,
	date_creation datetime NOT NULL,
	fk_user_creat integer NOT NULL,
	date_cancel datetime,
	fk_user_cancel integer
) ENGINE=innodb;
