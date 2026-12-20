-- Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
-- SPDX-License-Identifier: GPL-3.0-or-later
-- Native run_sql tolerates existing columns on activation replay.
ALTER TABLE llx_kreaimmo_immoproperty ADD COLUMN matricial_article varchar(64);
ALTER TABLE llx_kreaimmo_immoproperty ADD COLUMN vpt decimal(14,2);
ALTER TABLE llx_kreaimmo_immoproperty ADD COLUMN fraction varchar(32);
ALTER TABLE llx_kreaimmo_immoproperty ADD COLUMN property_nature varchar(8);
ALTER TABLE llx_kreaimmo_immorent ADD COLUMN at_contract_number varchar(64);
ALTER TABLE llx_kreaimmo_immorenter ADD COLUMN nif varchar(9);
