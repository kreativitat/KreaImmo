# KreaImmo validation

## Building list

With full list counts enabled, open `building/immobuilding_list.php` as a
property reader. Use two buildings linked to a local property, one linked to
another company's property and one without a parent in a disposable fixture.
Expect two rows and a total of two. With `limit=1`, both pages must keep that
total. Filter by a unique local label and then by the foreign label. Expect
one match and then none. With `MAIN_DISABLE_FULL_SCANLIST` enabled, the same
rows must remain visible without running the count query.

## Annual charge allocation list

The existing menu opens `cost/immopreadcharges_card.php?action=create`. This
alias redirects to a read-only GET form. **Listar** submits `selectyearcost`
and uses the charge start year. A new company with configured types but no
charges can query the current year. Configure active types in the receipt
settings under **Ajuste de custos**. Listing is read-only. Eligible charges
link to the manual allocation form or their confirmed details.

The native integration runner covers inactive, malformed and foreign type
selections, empty data, cross-year periods, property isolation, gross amounts
and deterministic paging. With synthetic data, also check the menu as a cost
reader, a reader without property permission and a user without cost access.
Select two years, follow the page links and verify the selected year persists.
Compare the filter, table and navigation with Dolibarr's
`/admin/tools/ui/index.php` and `/compta/bank/list.php`. At narrow widths,
check that each charge remains readable without horizontal page scrolling.

## Tenant allocations

Open **Repartição de Encargos**, select a year and use **Listar** and
**Repartir**. The cost card also opens this form for configured charges.
Existing property distributions remain separate. Internal users need cost,
property, lease and renter read access, including commercial visibility.
Cost write access is required to preview, confirm or cancel.

An active charge must have a positive gross amount in whole cents. Only
validated tenants with a validated lease overlapping the period on that
exact property qualify. Dates are inclusive and an open end is allowed.
Multiple leases for one tenant produce a single amount field. Enter positive
amounts using a decimal comma or point. Blanks and zero exclude a tenant.
At least one amount must be positive. The owner on the charge, or the
property owner if omitted, carries the remainder shown in the preview.
The total cannot exceed the charge. Confirmation creates no billing,
accounting or banking records.

The saved record includes the source period, currency, author, owner,
positive tenant shares and supporting lease references and dates. The
monthly tenant report sums active shares by start month and renter ID with
its own optional cost type filter. To correct a split, use **Ver repartição**
and **Anular repartição** before editing or reallocating. Cancelled versions
retain their lines and protect referenced records against deletion.

Install the schema before exposing the new PHP files. In the native module
installer or an incremental deployment with Dolibarr's `run_sql`, apply
`sql/llx_kreaimmo_tenant_allocation.sql` and `sql/llx_kreaimmo_tenant_share.sql`
then both matching `.key.sql` files. Verify the two unique indexes, the
company/year index and all six foreign keys. Existing installations require
no backfill, new permissions or jobs. Keep both tables on rollback. Restore
the previous files only if there are no saved splits. Otherwise retain
the history guards and reconcile the records before switching versions.

Run `php test/integration/tenant_allocation.php` in the same disposable
environment as [the native suite](../test/integration/README.md).
Check entry, preview, revision, confirmation and cancellation in the native
theme on desktop and mobile. Verify two simultaneous confirmations save
one version. A failed second line must roll back the header, first line
and dispatch flag. Never inject test failures on a live installation.

## Insurance and condominium register — unreleased

The [owner register](DOSSIER.md) was tested with Dolibarr 24.0.2, PHP 8.4.5
and MariaDB 11.4.13. An isolated installation with 39 existing tables upgraded
to 42. A separate clean installation created 42 tables. Native installer replay
preserved synthetic records. The existing suite passed 163 checks and the
standalone register suite passed 32. All 182 PHP files passed syntax checks.

Authenticated loopback HTTP checks covered all three record types, selected
and global property entry, partial and full payment, reserve validation, versions,
archive and reopen, stale submissions, CSRF, duplicate creation, file type denial,
byte-identical PDF download, duplicate attachment denial, filtering, all four
languages and read-only or missing grants. The original PDF remained available
after reactivation. Browser checks used locally rendered synthetic HTML with
Eldy and module styles at 390 and 1280 pixels. Mobile rows expand for multiline
content. The preview wrapper reported a MutationObserver error that did not
recur on the direct list page. Authenticated interactions were checked via HTTP.
Separate PHP workers using independent connections raced a repeated creation
and then a same-revision update. Each pair produced one success and one conflict.
Older version combinations, a configured antivirus engine and live deployment
remain unverified.

## Earlier releases

Validation date: 2026-11-21. Module version: 1.1.1, module ID 156571.

## API and MCP management acceptance — 2026-11-21

The unreleased API extension passed **159/159 standalone native checks** on
Dolibarr 24.0.2, PHP 8.2.35 and MariaDB 11.4.13, plus PHP syntax checks for
177 files. Coverage includes nine-resource reads and native CRUD, hash-bound
previews, monetary/date/default parity, tenant/company permissions, receipt
summaries, native bank posting, generated references, tenant reopening and
document preservation in the selected company.

The companion KreaMCP bridge passed **54/54 cross-language checks**, using an
actual MCP session and loopback HTTP to this module's PHP API classes. Synthetic
business/bank fixtures were rolled back and their original row counts verified.
Installed Restler route parsing also verified the new read/management routes,
protected access metadata and JSON-body binding, while preserving the legacy
renter route. The full Dolibarr HTTP authentication middleware, concurrent native
requests and production deployment remain **UNVERIFIED** by these checks.

Installer packaging includes the new API service and API guide. This source
acceptance does not create a release, deploy the module, grant production
permissions or authorize live business writes.

## Production API acceptance — 2026-11-21

KreaImmo **1.1.1** was deployed from `471e616` with all **301** packaged files
verified on Dolibarr **24.0.3 / PHP 8.1.34**. Source and a complete database backup
were retained and verified before the atomic source switch. No schema migration
was needed. All **177** PHP files passed PHP 8.1 syntax checks; the native suite
passed **161 checks**, including omitted/typed REST query validation and native
Swagger return serialization.

Authenticated production REST reads passed for all nine resources and available
record details. Native API documentation refresh and default management previews
passed. The preview reference remained absent, and confirmation/field/company
denials passed. All **29** business-table snapshots, existing activation and
permission grants remained unchanged. A missing current-company native API cache
directory was created through Dolibarr's helper.

The companion KreaMCP **5.3.0** reports 87 approved tools on one discovery page;
its resource reads and management previews passed. Native business writes,
concurrent native requests and offline external-client reconnection remain
**UNVERIFIED**. Production acceptance created no business or bank records.

99 standalone checks pass from a clean installation, including installation/replay of all 39 tables, company-scoped hook registration, and per-company cost defaults with replay preservation.

## Runtime and isolation

**96/96 standalone integration checks passed**, including a clean installation, schema replay, retained sentinel records and all 39 expected module tables.

**96/96 standalone integration checks pass**, including clean installation, repeat activation, all 39 declared module tables and preservation of an existing sentinel record.

Tests use Dolibarr 24.0.2, PHP 8.2.35 and MariaDB 11.4.13 in disposable containers. The application and database share an internal network, with a localhost proxy solely for browser/API acceptance. No real ERP database, credentials, business records, email, external service or automatic job is used. Synthetic company fixtures use entities 2 and 3; HTTP fixtures use entity 1 in the same disposable database.

## Acceptance evidence

- Native module installation, repeated schema loading and preservation of a sentinel business record.
- Standalone integration checks cover owner, property, renter, lease, receipt, cost, meter and payment CRUD; auxiliary parent-owned records and dictionaries; reference/list helpers; monetary decimal readback; transactional cleanup; company read/write/FK/clone/setter denial.
- Renter API class checks cover missing/read-only grants, CRUD, pagination/filter boundaries, protected fields and external users' third-party boundaries.
- Actual HTTP renter API checks pass: authentication denial, create, fetch, update, list, delete, deleted-record absence and entity mass-assignment denial.
- Actual session/CSRF owner page create, update and delete pass. Direct-page missing grants, read-only create/delete, another domain's access and missing CSRF are denied. A granular owner read grant is accepted without a module-wide read grant.
- Actual receipt PDF generation produces a valid PDF; foreign-company document generation is denied. Full lease PDF generation and visual PDF layout remain unverified.
- Synthetic bank posting checks cover foreign accounts/lines, duplicate retries, reconciled-line deletion denial and native bank-line/URL cleanup.
- Rendered dashboard and property create forms fit at widths 320, 390, 768 and 1280 pixels, without document horizontal scrolling. Owner creation and native page scoping are also inspected. The module layout class is absent on core pages.
- PHP syntax checks, installer archive coverage, original-name residue checks, Git diff checks and a redacted Gitleaks source scan are part of publication validation.

## Boundaries

The declared Dolibarr 19/PHP 7.4 minimums are not a separately executed compatibility matrix. Browser inspection samples the dashboard and creation forms; it does not automate every possible field combination or third-party theme. The optional external tenant portal is not exercised end to end; its inherited meter submission expects configured meter type ID 1. External services and real bank operations are not exercised. Concurrent bank requests, visual PDF layout and full lease PDF generation remain unverified. Source publication does not deploy or activate the module in any ERP company.

Module-specific paths, tables, classes, helpers, constants, object identities, document models, menus and assets use KreaImmo identifiers. Existing contributor copyright and license notices are retained. Disabling the module retains its tables and business records; rollback must preserve database and documents. Keep automatic jobs disabled in test installations.

Production acceptance also covers native company activation, installed source hashes, shared reference availability, read-only renter API access, and rich-text/dropdown form sizing. No production business record was created as a test.

Internal PHP and JavaScript identifiers use English. Persisted database fields and inherited Dolibarr properties retain their native names. Integration checks also verify computed property, renter and receipt labels after alias renaming.

The English variable cleanup passes all 114 standalone integration checks, including payment/receipt label readback and foreign-company denial. Database fields, request keys, native PDF layout properties and documented renter API fields retain their existing names.

Native mailing-selector discovery and recipient selection are covered by 13 regression checks: scoped recipients, permissions, current-company mailing ownership, status/filter validation, retry deduplication and rollback. These checks select synthetic recipients and never send mail.
