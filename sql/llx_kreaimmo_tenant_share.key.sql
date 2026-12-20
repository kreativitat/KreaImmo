-- Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
-- SPDX-License-Identifier: GPL-3.0-or-later

ALTER TABLE llx_kreaimmo_tenant_share ADD UNIQUE INDEX uk_ki_tenant_share (fk_allocation, fk_renter);
ALTER TABLE llx_kreaimmo_tenant_share ADD CONSTRAINT fk_ki_share_allocation FOREIGN KEY (fk_allocation) REFERENCES llx_kreaimmo_tenant_allocation(rowid);
ALTER TABLE llx_kreaimmo_tenant_share ADD CONSTRAINT fk_ki_share_renter FOREIGN KEY (fk_renter) REFERENCES llx_kreaimmo_immorenter(rowid);
