-- Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
-- SPDX-License-Identifier: GPL-3.0-or-later

CREATE TABLE IF NOT EXISTS llx_kreaimmo_tenant_share (
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	fk_allocation integer NOT NULL,
	fk_renter integer NOT NULL,
	amount_cents bigint NOT NULL,
	lease_evidence text NOT NULL
) ENGINE=innodb;
