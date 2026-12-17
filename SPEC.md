# SPEC: Northbank ZA Affiliate Report in Partners Summary

Goal: Operations can load a Northbank ZA report file, the existing dashboard endpoint shows it, and
the daily totals equal the partner portal. This document is agreed before the code is written.

## Affected data flow

```
Northbank CSV (one delivery = full snapshot of every day it contains)
   |  php artisan partners:import-northbank <file> [--dry-run] [--force]
   v
1. read the file once; its SHA-256 and its rows come from the same bytes
2. parse and validate the whole file, no database access     -> any error: exit 1, nothing written
3. take the per-partner lock                                 -> already held: exit 1, nothing written
4. look the SHA-256 up in the delivery log                   -> already applied: exit 0, nothing written
5. one transaction: delete the partner's rows for the days in the file,
   insert the file's rows with their campaign, log the delivery
   v
partner_reports                      existing table, schema not changed
   v
GET /reports/partners-summary?partner=northbank-za&day=YYYY-MM-DD      existing route, not changed
```

New: the command, `config/partners.php` (tracking code to campaign), table `partner_report_imports`
(delivery log). Not changed: `routes/web.php`, the `partner_reports` schema, the JSON shape, rows of
other partners.

## Rules

| Partner file | Stored |
|---|---|
| `Report Date`, `DD/MM/YYYY`, partner's local calendar | `day` as plain `YYYY-MM-DD`, no timezone conversion |
| `Tracking ID` | `code` as delivered; `campaign` 101 for NB-A, 202 for NB-B, otherwise `NULL` |
| `Sign Ups`, `First Depositors` | non-negative whole numbers |
| `Net Commission (ZAR)`, e.g. `-0.75` | `commission_minor`, e.g. `-75`: signed ZAR cents, parsed as text, never as float |

- **Replace days, do not upsert.** A code missing from the newer snapshot must disappear (NB-OLD).
  Days that are not in the file stay as they are (3 June).
- **Unknown codes are kept** with `campaign = NULL`. The endpoint returns them as one
  `"campaign": null` row per day, so the total still equals the portal. The command lists them.
- **A malformed file is rejected as a whole**: missing or empty file, any difference in the header
  (it carries the currency), wrong column count, a date that does not exist, an empty tracking code,
  a bad count or amount, the same day and code twice, no data rows. Problems are listed with line
  numbers. A UTF-8 BOM, CRLF and blank lines are accepted.
- **Repeating a delivery is safe.** A file that was already applied is a no-op, so an old file cannot
  bring back numbers that a correction replaced. `--force` applies it anyway.
- **Missing configuration is an error.** Without a campaign map every code would silently become
  unassigned.

## Contracts

```
command  ->  DeliveryImporter  ->  ReportParser (interface)  <-  NorthbankReportParser
                               ->  CampaignMap               <-  config/partners.php
                               ->  PartnerReportStore        ->  database
```

- `ReportParser::parse(string $contents): ParsedReport`, or throws `MalformedReport`. It is the one
  boundary that differs per partner, so it is the one interface. It sees neither files nor the database.
- `ParsedReport`, `ReportRow`, `DailyTotal` are read-only typed objects. An instance means "valid".
- `PartnerReportStore` is the only class that writes. It owns the transaction.
- `DeliveryImporter` owns the order of the steps and the lock. The command only does input and output.

A second partner needs a parser, a config entry and a thin command. A wider import framework is not
justified by one feed. The command is synchronous: the operator needs the exit code and the errors
at once, and deliveries must be applied in order.

## Acceptance checks

Checked through `GET /reports/partners-summary` by feature tests
(registrations / first deposits / commission_minor).

1. After `initial.csv`: 2 June has `null` = 3 / 1 / 2000, 101 = 10 / 2 / 12345, 202 = 5 / 1 / 5000.
   3 June has 101 = 4 / 0 / 0.
2. After `replacement.csv`: 2 June has `null` = 2 / 0 / -75, 101 = 11 / 2 / 12045, 202 = 5 / 1 / 5000.
   NB-OLD is gone, 3 June is unchanged.
3. Daily totals equal `fixtures/portal.csv`: 18 / 3 / 169.70 and 4 / 0 / 0.00. All three numbers are
   compared, because registrations are 18 both before and after the correction.
4. Replaying either file exits 0 and changes nothing. `--dry-run` writes nothing.
5. Every kind of malformed file exits non-zero; the dashboard, the table and the log are unchanged.
6. A database error in the middle of the write leaves the previous report intact.
7. While another import of the partner runs, a second one exits non-zero and writes nothing. The lock
   is released after a failure.
8. Other partners' rows are not touched; the existing test passes and `routes/web.php` has no diff.
9. A year in one file (73,000 rows) loads within PHP's default 128 MB memory limit.

## Open business questions

| # | Question | Why it matters | Provisional recommendation |
|---|---|---|---|
| 1 | Files carry no delivery number or time. Which one is later, and can an old file be re-sent on purpose? | A file applied out of order overwrites newer numbers. | Operators load in the order received. An identical file is a no-op, `--force` is the deliberate override. Ask the partner for a delivery time in the file name. |
| 2 | How do we notice a truncated file? Cut exactly between two lines it looks valid, and its missing codes would be removed. | Silent loss of volume. | Ask the partner for a row count or control total. Until then, compare with the portal after every load. |
| 3 | Which currency does the dashboard assume? The response has no currency field. | ZAR cents next to another currency mislead. | Store ZAR as delivered, as the portal shows it. No conversion. Label the partner as ZAR. Confirm before enabling. |
| 4 | Who assigns campaigns to unknown codes, does history follow, and does the dashboard render `campaign: null`? | Unassigned volume is money nobody owns. | Keep unassigned. Once Operations assigns a code, add it to the config and update its history. Show `null` as "Unassigned". |
| 5 | Is the partner's local day (UTC+2) the same "day" the dashboard uses for other partners? | Days shifted by hours cannot be compared across partners. | Keep the partner's day: it is the only way to match the portal. |
| 6 | How will the last year arrive: one file or many, with corrections inside? | Overlapping files depend on order. | Dry-run all, load oldest first, reconcile the full range before enabling. |

## Out of scope

Automatic file pickup, a UI for code mapping, currency conversion, changes to the endpoint.
