# CHANGELOG MODULE KREAIMMO FOR [DOLIBARR ERP CRM](https://www.dolibarr.org)

## Unreleased

- Fix receipt document access in Multicompany. Check the receipt and its
  company before file actions, respect write permissions and show the draft
  label even when the receipt has no linked third party.

- Add the [Portuguese AT receipt register](doc/AT_RECEIPTS.md), a read-only
  Drive scanner and confirmed native drafts. Preserve gross, withheld and
  net amounts separately. Display leases without a third party in receipt
  lists. Limit the third-party filter to parties on visible receipts and
  stabilize pagination when due dates match. Install the AT table and keys
  before the receipt deletion guards.

- Fix the buildings list HTTP 500 by keeping the parent property’s company
  filter and all search criteria intact when counting rows for pagination.

## [1.2.0] - 2026-12-20

- Extend portfolio reads and reviewed writes with Portuguese property identifiers, exact VPT, renter NIF and AT contract number. Accept explicit lease references and preserve automatic numbering.
- Log communications and attach Google Drive links under the parent record. Protect the history from parent deletion. Count external evidence in the dossier API's missing-document filter.
- Install the activity table, keys and nullable portfolio columns before enabling the [companion tools](doc/API.md#activity-history-and-drive-links).

- Allocate charges manually to tenants of the directly linked property.
  Show the owner's balance before confirmation and preserve cancelled splits.
  The monthly tenant report uses confirmed amounts. No billing is generated.
  Install both [allocation tables and keys](doc/VALIDATION.md#tenant-allocations)
  before switching the cost and document guards.

- Add opt-in, company-scoped utility classification after supplier invoice
  validation. Store repeat-safe decisions in `kreaimmo_utility_decision`.
  Uncertain cases appear in the meter list's bill review queue. Install the
  decision table and verify the product and category mappings before enabling.

- Expose insurance, condominium expenses and matters to KreaMCP through
  permission-checked dossier reads, document metadata and reviewed writes.

- Implement the read-only annual charge allocation list. Scope the year selector
  and results to active adjustment types in the current company, keep the year
  across pages and show each charge's allocation flag. No reactivation required.

- Associate utility types with existing validated supplier invoices through
  previewed, additive native category links. No invoice or ledger edits.

- Add a property register for insurance, condominium expenses and matters with
  deadlines, partial payments, reserve shares, version history and private attachments.
  Reactivate the module per company to install three tables, the menu and dedicated rights.

- Add authenticated `GET /kreaimmoapi/lookups/{field}` for seven management
  dictionaries. Apply native read permissions, active flags and company sharing
  before pagination. KreaMCP can now show valid IDs when preparing writes.

## [1.1.1] - 2026-11-21

- Use native Restler-compatible public parameter and return annotations while retaining detailed static-analysis types. Omitted optional filters still default to null; strict handler validation is unchanged.
- Exercise the installed Restler parameter validator and Swagger serialization in the disposable regression suite.

## [1.1.0] - 2026-11-21

- Add authenticated, exact-company read APIs for owners, buildings, properties,
  renters, leases, receipts, payments, costs and meters, with matching KreaMCP
  contracts, fixed public projections, native permissions and bounded pagination.
- Add confirmed preview-first management for all nine resources, with native
  CRUD/status lifecycles, state/request/plan hashes, transactional receipt payment
  summaries, explicit bank posting and safe native payment deletion.
- Preserve monetary strings, native zero-to-NULL behavior, parent ownership and
  renter commercial visibility. Protect canonical company documents and ECM
  attachments during deletion/reference changes. Retain existing renter routes.
- Restore the native receipt-validation trigger call before exposing validation.
- Keep native receipt/renter validation document renames in the verified current
  company output directory, preserving other-company directories and files.

## 1.0

Initial version
