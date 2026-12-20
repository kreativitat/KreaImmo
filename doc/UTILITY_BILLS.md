# Automatic utility bill classification

This optional integration was tested on Dolibarr 24 with MariaDB. It uses
the [native supplier invoice categories](API.md#supplier-bills-by-utility)
and the existing Dolibarr scheduler. Installation alone schedules nothing.

## Matching policy

The job checks up to 100 validated or paid standard supplier bills every
five minutes per company, subject to the host scheduler cadence. It reads
committed data. Dolibarr's supplier form can replace categories after
`BILL_SUPPLIER_VALIDATE`, so a validation trigger alone could lose a link.

- Exactly one service must be supported by approved, purchasable product
  IDs with unchanged references and labels visible to the selected company.
  Repeated lines for that service and explicitly approved rounding adjustments
  are allowed. An adjustment alone can never select a service.
- Supplier and text hints can send a bill to review. They cannot authorize a
  link. Mixed services, other lines on a utility bill, catalogue drift or
  conflicting tags require review. Unrelated bills receive no tag.
- Each company and invoice has one decision. The worker locks the native
  evidence, adds only the verified category with `Categorie::add_type`,
  verifies membership and commits it with the decision. Failed transactions
  remain eligible. The worker never changes financial fields or generates
  charges, payments or readings.
- Previously validated bills are excluded. Dolibarr stores only the validation
  date, so activation records a baseline for bills already validated that day.
  Drafts validated later qualify regardless of creation date or invoice ID.
  The native return-to-draft trigger reopens a prior utility decision for
  review once revalidated. Imports that suppress that trigger cannot signal a
  reset. A removed automatic tag is surfaced for review and never restored
  automatically.

## Review

Select the company, then open **Meters → Utility bill review**
(`/custom/kreaimmo/compteur/utility_bills.php`). Open the reference to
inspect the supplier bill. Correct the native category on the bill, or
use the confirmed KreaMCP `link_bills` workflow to add an approved service.
**Mark reviewed** closes the review only. The queue respects meter,
category, supplier invoice and commercial visibility permissions.

## Company setup and recovery

1. Back up the module files and company settings. Install the replayable
   `sql/llx_kreaimmo_utility_decision.sql` through the native SQL loader.
   The table stores decisions and review metadata, with no copied invoice
   contents. Keep it when disabling the feature.
2. Verify active meter types `WATER`, `ELECTRICITY` and `GAS` and their
   company-local root supplier invoice category references. Confirm the
   catalogue and supplier sharing boundaries with Dolibarr.
3. In an authenticated Dolibarr CLI administration context for that company,
   load `class/kreaimmoutilityautomation.class.php`. Call
   `(new KreaImmoUtilityAutomation($db))->enable($products, $suppliers, $categories)`.
   Use reviewed company data in place of these synthetic examples.

```php
$products = array(
    71 => array('service' => 'WATER', 'ref' => 'TEST-W', 'label' => 'Water supply'),
    72 => array('service' => 'ELECTRICITY', 'ref' => 'TEST-E', 'label' => 'Electricity'),
    73 => array('service' => 'GAS', 'ref' => 'TEST-G', 'label' => 'Natural gas'),
    74 => array('service' => 'ADJUSTMENT', 'ref' => 'TEST-R', 'label' => 'Rounding'),
);
$suppliers = array(121 => array('GAS', 'ELECTRICITY'));
$categories = array('WATER' => 81, 'ELECTRICITY' => 82, 'GAS' => 83);
```

4. Verify the company-specific `KREAIMMO_UTILITY_AUTOMATION` setting and
   the single **KreaImmo supplier utility bills** job. Repeating identical
   setup preserves the original boundary. Configuration drift requires
   administrator review. The scheduler actor must be internal and active
   with all-customer visibility, meter, category and supplier invoice read
   and write grants. The job reloads permissions under the job company.
5. Check native last-run status and counters. `process(true)` previews
   the next batch without saving decisions or links. A failed job requires
   investigation of the worker permissions, company mappings or database.
   Disable the affected native job before restoring files or changing rules.
   Preserve decisions, configuration and existing links during rollback.
   Removing a service category from an individual bill is a separate
   reviewed correction.
