# Insurance and condominium

Open **KreaImmo → Insurance and condominium** for the portfolio or the matching tab on a property to work on that unit only. In Portuguese the label is **Seguros e condomínio**. The register follows the owner's share of a property. A collective policy may cover several units. Record only the premium paid separately for each unit to avoid counting the same expense twice.

## Day-to-day work

- **Insurance** — record the insurer, policy number, cover period, sum insured, annual review date, premium, due date and confirmed fire cover for the unit and common parts. Attach the policy, amendments and proof of payment. Keep each renewal period as a separate record and archive the previous one.
- **Condominium expenses** — create one entry per obligation and due date. Use the approved share from the budget or minutes. If a €110 charge includes €10 for the reserve, enter €110 total and €10 included. If charged separately, enter the separate contribution once under **Common reserve fund** and leave the included reserve blank. The full contribution counts towards the reserve.
- **Payments** — update the cumulative amount paid and last payment date. For a €110 obligation, entering €40 paid leaves €70 outstanding. After a further €20 payment, enter €60 paid. Attach each receipt. The previous amounts remain in version history. The register uses EUR cents and makes no ledger, bank, tax, rent or existing cost entries.
- **Condominium matters** — group meeting notices, approved minutes, votes, decisions, accounts, budgets, regulations, works, claims, correspondence or transfer documents by subject. Record the event or document date and optional follow-up date. Keep the signed originals and evidence of dispatch where applicable.
- **Review** — filter by kind, category, start year, missing documents, outstanding amounts, deadlines or archive. Search includes the original file name. Totals cover the entire selection. The earliest pending payment, renewal, review or follow-up date determines the next deadline. Today and the next 30 days use Lisbon calendar dates. The register sends no messages and runs no automatic jobs.
- **Archive** — archiving removes a record from active totals and reminders, including any unpaid balance. Reopen to change it. Property and record kind are fixed. A property with any register entries, including archived ones, cannot be deleted. New attachments preserve older ones. Identical bytes on the same entry are rejected.

## Portuguese reference points

The [Civil Code](https://diariodarepublica.pt/dr/legislacao-consolidada/decreto-lei/1966-34509075) addresses allocation of common expenses (art. 1424), the statement of charges and debts on transfer and exceptions (art. 1424-A), fire insurance for units and common parts in horizontal property (art. 1429) and the administrator's duties (art. 1436). Track the request date and the administrator's ten-day issue period for the statement.

[Decree-Law 268/94](https://diariodarepublica.pt/dr/legislacao-consolidada/decreto-lei/1994-144575382), arts. 1–6, covers minutes, documents, transfer notification, reserve contributions, annual fire insurance updates and payment evidence. The minimum reserve contribution is 10% of the owner's share of the other condominium expenses. Check the approved budget before recording contributions. For a transfer, track the transferor's registered letter to the administrator within 15 days, including the buyer's full name and tax number in the required communication. Keep the posting receipt.

Check the current law, documents and any applicable exceptions before relying on a date or figure. Users supply the dates, payment evidence and coverage confirmations. The register does not certify coverage or compliance, calculate statutory allocations, issue official statements or notify third parties.

## Installation, access and recovery

1. Back up the ERP database and complete Dolibarr document tree. Install the matching module files and run native module activation again in each intended company. The installer adds `kreaimmo_dossier`, `kreaimmo_dossier_history` and `kreaimmo_dossier_file` with the installation's table prefix. Existing costs and dictionaries remain unchanged.
2. Assign **property read** (or module read) and **dossier read** to authorized internal users. Add **dossier write** for changes and uploads. The dedicated grants are separate from general module grants. The [REST and MCP contracts](API.md#insurance-and-condominium) enforce the same access checks. Upload and download files in the register. Tenant portal and generic ECM access remain unavailable.
3. Enable Dolibarr uploads and PHP Fileinfo. The lower Dolibarr/PHP limit applies to PDF, JPEG and PNG. Keep the data root outside public web access. Include the `kreaimmo-private/<entity>/<entry-id>/` sibling of the current company's `kreaimmo/` output folder in backups. Random storage names remain stable across property reference changes. Downloads verify the stored SHA-256 digest.
4. Limit personal data to what the task requires. Manage access and retention under the organization's policy. Archiving retains evidence and history. There is no automatic erasure or universal retention period. On an uncertain upload result check the attachments and reconcile the file metadata with storage before retrying.
5. For rollback, disable the module and preserve the tables and private directory together. Earlier versions lack the register and parent deletion guards. Keep property deletion blocked until a compatible version is restored. Restore database and files from a consistent backup if required.

## UI and verification

The UI follows Dolibarr's UI guide at `/admin/tools/ui/index.php`, the native contract list and KreaImmo property card. It uses Eldy controls, property tabs, status badges and scoped responsive styles. See [disposable checks](../test/integration/README.md). For HTTP acceptance, sign in with synthetic internal users, create all three kinds, record a partial then full payment, archive and reopen, upload and download a sample PDF, and verify duplicate, mismatched type, stale form, missing CSRF and permission denials. Verify the same files remain available after reactivation.
