-- Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
-- SPDX-License-Identifier: GPL-3.0-or-later

-- Cancelled versions have a NULL active flag. Only one version can be active per cost.
ALTER TABLE llx_kreaimmo_tenant_allocation ADD UNIQUE INDEX uk_ki_tenant_cost (fk_cost, active);
ALTER TABLE llx_kreaimmo_tenant_allocation ADD INDEX idx_ki_tenant_year (entity, active, date_start);
ALTER TABLE llx_kreaimmo_tenant_allocation ADD CONSTRAINT fk_ki_tenant_cost FOREIGN KEY (fk_cost) REFERENCES llx_kreaimmo_immocost(rowid);
ALTER TABLE llx_kreaimmo_tenant_allocation ADD CONSTRAINT fk_ki_tenant_property FOREIGN KEY (fk_property) REFERENCES llx_kreaimmo_immoproperty(rowid);
ALTER TABLE llx_kreaimmo_tenant_allocation ADD CONSTRAINT fk_ki_tenant_owner FOREIGN KEY (fk_owner) REFERENCES llx_kreaimmo_immoowner(rowid);
ALTER TABLE llx_kreaimmo_tenant_allocation ADD CONSTRAINT fk_ki_tenant_type FOREIGN KEY (fk_cost_type) REFERENCES llx_kreaimmo_immocost_type(rowid);
