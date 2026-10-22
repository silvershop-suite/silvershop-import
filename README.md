# SilverShop Import

Channel-agnostic **import engine** for SilverShop (CMS 6). A two-phase **stage → apply** pipeline that
thin per-system **connectors** plug into without the core knowing any system specifics — the same
core + satellite seam as `silvershop-suite/address-lookup` (→ myparcel/pro6pp) and
`silvershop-suite/product-feed` (→ product-feed-google, the mirror-image direction).

The core ships **no connector**: a fresh install imports nothing until a connector module registers a
source. The MVP connector is [`silvershop-suite/import-excel`](https://github.com/silvershop-suite/silvershop-import-excel)
(spreadsheet in/out, including the export→correct→re-apply roundtrip); the ERP driver is
`silvershop-suite/connector-k3` (K3 kassa cloud SOAP).

## What it does

- **Two phases.** *Stage* — a connector's `ImportSource::fetch()` yields `SourceRecord`s that are
  written to `ImportStagingRecord` rows (keyed, hashed, cursored). *Apply* — staged rows upsert
  `Product` / `Variation` / stock / price through the profile's field map. Separating them buys
  **dry-run** (stage without apply), **delta** (only changed rows apply), **idempotency** (re-applying
  an unchanged row is a no-op via `PayloadHash`) and **retry** (a failed apply leaves the row to retry).
- **Upsert by a stable key** — SKU (`InternalItemID`) → GTIN/EAN (via `silvershop-suite/product-identity`,
  guarded) → source-native code, configurable per profile.
- **Scheduled + delta sync** on `symbiote/silverstripe-queuedjobs` — `ImportSyncJob` re-queues itself;
  per-source `ImportCursor` fetches only what changed since the last run.
- **Dry-run / validation** — a preview run resolves and diffs every record, writing no product, and
  produces an `ImportRun` report (would-create / would-update / would-skip / would-fail + per-field
  validation errors). This is Magento's "Check Data" gate / Matrixify's preview.
- **Immutable audit** — append-only `ImportRun` (header) + optional `ImportRunLine` (per-record),
  mirroring the suite's `SentNotification` / ledger posture, surfaced in `ImportAdmin`.
- **Safety invariants** (learned from a production catalogue-blanking incident): never destructively
  zero/delete before a validated, non-empty source response; fail-fast connect; soft-fail on
  source-unreachable; batch with memory discipline.

## Configuration

An **`ImportProfile`** (in `ImportAdmin`) is the unit of configuration — it bundles a source, the
domain(s) to sync, the field map (`FieldMapping` rows with per-field transform, validation rules and
ownership), the `Behavior`, the schedule interval and the key strategy. Multiple profiles per source
are supported (two suppliers' Excel layouts; K3 stock-every-15-min vs catalogue-nightly).

### Source of truth (field-level ownership)

Who wins on a field — the ERP or the CMS — **differs per project**, so it resolves in layers
(most-specific wins): **per-`FieldMapping` (CMS) → `ImportProfile` preset → project YAML default →
shipped fallback**. Presets: `pos-price` (ERP owns price + stock), `stock-only` (ERP owns stock only),
`full-erp` (ERP owns all). Shipped fallback is do-no-harm — stock is ERP-authoritative, **every other
field is `import-once`** (seeded on create, never overwritten). Set a project default in YAML:

```yaml
SilverShop\Import\Service\OwnershipResolver:
  default_ownership:
    BasePrice: erp-authoritative
    Title: erp-authoritative
```

## Running

```
# one run of a profile
sake tasks:SilverShop-Import-Run --profile=<id-or-key>

# preview only (stage + simulate apply, writes nothing)
sake tasks:SilverShop-Import-Run --profile=<id-or-key> --dry-run

# arm the recurring background sync
sake tasks:SilverShop-Import-Run --profile=<id-or-key> --schedule
```

The recurring job needs the queue processed by an OS cron (the standard queuedjobs setup):

```
*/1 * * * * php /path/to/site/vendor/bin/sake tasks:ProcessJobQueue
```

## Requirements

- PHP ^8.3 · `silverstripe/framework` ^6 · `silverstripe/cms` ^6 · `silverstripe/admin` ^3
- `silvershop/core` ^6.2
- `symbiote/silverstripe-queuedjobs` ^6

Optional (guarded): `silvershop-suite/stock` (warehouse-stock write target),
`silvershop-suite/product-identity` (GTIN keying), `silvershop-suite/catalog-data`,
`silvershop-suite/ledger`.

## Credits

Authored by Remy Vaartjes and the SilverShop-Suite Contributors. Generalised from the production
`viva-import` two-phase framework. Licensed BSD-3-Clause.
