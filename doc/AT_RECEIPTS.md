# AT rent receipts

The register at `receipt/at.php` shows original Portuguese electronic rent
receipts and opens each PDF in Google Drive. It is also available from the
receipt list, lease tabs and linked receipt cards. It follows the Dolibarr
UI guide at `/admin/tools/ui/index.php` and the invoice list controls at
`compta/facture/list.php`. Company-wide review requires an internal user with
unrestricted third-party visibility and receipt, lease, property and renter
read access. Creating drafts also requires receipt write permission.

## Setup

Back up the module and affected company tables. Install
`sql/llx_kreaimmo_at_receipt.sql` and its key file before updating the native
deletion guards. Use the Dolibarr installer on new installations. Verify both
unique keys and the receipt foreign key. This integration uses MariaDB/MySQL
and the native prepared statement interface. Keep the table, document
protection and Drive evidence together on rollback. To pause imports, remove
the company setting and retain the evidence table. Never remove payment or
bank records to roll back an import.

Configure the **company-local** Dolibarr constant `KREAIMMO_AT_SOURCE` with
JSON containing the integer `entity`, exact Drive folder ID in `folder`, and
an `owners` object mapping verified landlord NIF strings to that company's
integer owner IDs. Use the authorized administrative configuration channel.
Keep this private. Do not copy the setting to other companies. Verify the
landlord independently against portfolio records before enabling a source.

## Refresh and review

Use the trusted, signed-in Google Drive for desktop mount on macOS, Python
3.10+, PyMuPDF (tested with 1.25.3) and Poppler's `pdftotext`. The scanner
uses the Drive file ID attribute, reads direct PDF children of four-digit
20xx year folders and excludes shortcuts represented by filesystem symlinks.
File names do not establish identity. The supported AT templates have an
Original page, a single landlord who is also the issuer, a single Portuguese
tenant NIF, an urban article and a marked rent checkbox. Other documents
are counted separately. Unknown receipt formats, ambiguous parties, conflicting
copies or changes to previously indexed files require investigation before
the sync can complete. Never pipe a partial or manually edited manifest.

Run from the module checkout with the private paths and installation
administrator supplied by the operator. Both commands run on demand.
No scheduler is installed.

```sh
set -o pipefail
python3 scripts/at_drive.py "$DRIVE_RECEIPTS" |
  ssh "$ERP_HOST" "php '$ERP_MODULE/scripts/at_receipts.php' --login='$ERP_ADMIN' --entity='$ENTITY' --sync"
```

The CLI verifies the configured folder, entity, landlord mapping and financial
arithmetic. It stores the fiscal facts, original file IDs and checksums, and
returns counts, eligible totals in EUR and a preview hash. The input is private.
Keep the pipe and any diagnostic copies outside the web root and Git. The
scanner does not save PDF copies or modify Drive. Drive access still controls
opening an original. This flow cannot verify the current cancellation status
in the AT portal. Check any disputed or superseded document before confirming.

- One contract/receipt number is one fiscal identity. Equivalent re-downloads
  retain all Drive links. Distinct overlapping periods are held for review.
- Match only a unique non-cancelled contract with the same tenant NIF, urban
  article, owner and covered dates. Unknown leases remain in the register.
  Correct verified portfolio data at the source and reload the preview.
- Open a ready row to review the gross amount, then confirm that draft.
  The CLI without `--sync` refreshes the preview. Only after explicit review
  of the complete ready set, run the same CLI with `--confirm=PREVIEW_HASH`
  instead of `--sync` and without the pipe. It recomputes the plan under locks.
- Each draft uses the document's gross rent, with the full amount outstanding.
  Withholding, net, receipt and issue dates remain source evidence. The PDF
  does not specify the contractual due date, so no due date is inferred.
  There is no validation, tax submission, delivery, payment or bank posting.

## Validation

Use the [disposable fixture](../test/integration/README.md) with
`KREAIMMO_TEST_ALLOW_WRITES=1 php test/integration/at_receipts.php`.
Run `python3 -B -m unittest discover -s test -p at_drive_test.py` for the
synthetic PDF field and checkbox checks. Verify an unchanged rescan adds
zero receipts, an already confirmed preview cannot replay, and annotated
bank statements remain independent of rent balances.

Check list navigation with 51 records in one filtered state. At the default
page size the three pages should display 25, 25 and 1 receipt. Change the
limit to 50 and check that the second page still has one record and the
state filter survives navigation. The native toolbar needs an extra record
to detect the next page, even when the total is known.
