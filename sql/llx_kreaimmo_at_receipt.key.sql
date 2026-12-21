-- Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
-- SPDX-License-Identifier: GPL-3.0-or-later
ALTER TABLE llx_kreaimmo_at_receipt ADD UNIQUE INDEX uk_ki_at_ref (entity, at_ref);
ALTER TABLE llx_kreaimmo_at_receipt ADD UNIQUE INDEX uk_ki_at_native (fk_receipt);
ALTER TABLE llx_kreaimmo_at_receipt ADD CONSTRAINT fk_ki_at_native FOREIGN KEY (fk_receipt) REFERENCES llx_kreaimmo_immoreceipt(rowid);
