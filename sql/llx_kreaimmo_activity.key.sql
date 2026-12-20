-- Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
-- SPDX-License-Identifier: GPL-3.0-or-later

ALTER TABLE llx_kreaimmo_activity ADD UNIQUE INDEX uk_ki_activity_request (entity, request_key);
ALTER TABLE llx_kreaimmo_activity ADD CONSTRAINT fk_ki_activity_owner FOREIGN KEY (fk_owner) REFERENCES llx_kreaimmo_immoowner(rowid);
ALTER TABLE llx_kreaimmo_activity ADD CONSTRAINT fk_ki_activity_building FOREIGN KEY (fk_building) REFERENCES llx_kreaimmo_building(rowid);
ALTER TABLE llx_kreaimmo_activity ADD CONSTRAINT fk_ki_activity_property FOREIGN KEY (fk_property) REFERENCES llx_kreaimmo_immoproperty(rowid);
ALTER TABLE llx_kreaimmo_activity ADD CONSTRAINT fk_ki_activity_renter FOREIGN KEY (fk_renter) REFERENCES llx_kreaimmo_immorenter(rowid);
ALTER TABLE llx_kreaimmo_activity ADD CONSTRAINT fk_ki_activity_rent FOREIGN KEY (fk_rent) REFERENCES llx_kreaimmo_immorent(rowid);
ALTER TABLE llx_kreaimmo_activity ADD CONSTRAINT fk_ki_activity_receipt FOREIGN KEY (fk_receipt) REFERENCES llx_kreaimmo_immoreceipt(rowid);
ALTER TABLE llx_kreaimmo_activity ADD CONSTRAINT fk_ki_activity_payment FOREIGN KEY (fk_payment) REFERENCES llx_kreaimmo_immopayment(rowid);
ALTER TABLE llx_kreaimmo_activity ADD CONSTRAINT fk_ki_activity_cost FOREIGN KEY (fk_cost) REFERENCES llx_kreaimmo_immocost(rowid);
ALTER TABLE llx_kreaimmo_activity ADD CONSTRAINT fk_ki_activity_meter FOREIGN KEY (fk_immocompteur) REFERENCES llx_kreaimmo_immocompteur(rowid);
ALTER TABLE llx_kreaimmo_activity ADD CONSTRAINT fk_ki_activity_dossier FOREIGN KEY (fk_dossier) REFERENCES llx_kreaimmo_dossier(rowid);
ALTER TABLE llx_kreaimmo_activity ADD CONSTRAINT fk_ki_activity_communication FOREIGN KEY (fk_communication) REFERENCES llx_kreaimmo_activity(rowid);
