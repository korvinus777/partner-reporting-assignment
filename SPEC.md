# SPEC: Northbank ZA in Partners Summary

Goal: Operations can load a Northbank ZA report, the existing dashboard endpoint shows it, and the daily
totals equal the partner portal.

## Data flow

```
Northbank CSV
  -> php artisan partners:import-northbank <file> [--dry-run] [--force]
       1. check the whole file                     any error: exit 1, nothing written
       2. skip it if it was already imported       exit 0, or 3 if other numbers are stored
                                                   for its days now; nothing written
       3. in one transaction: replace the days in the file, log the delivery
  -> partner_reports                               existing table, not changed
  -> GET /reports/partners-summary                 existing route, not changed
  -> dashboard
```

New: the command, a config file that maps tracking codes to campaigns, and a log of imported files.
Reading the partner's format is kept separate from writing to the database, so another partner needs only
a new parser, a config entry and a small command.

## Rules

- **A file replaces whole days.** A code missing from the newer file disappears (NB-OLD). Days that are
  not in the file stay as they are (3 June).
- **Unknown codes are kept** without a campaign and shown as `campaign: null`, because the portal counts
  them. NB-A is 101, NB-B is 202.
- **A malformed file is rejected as a whole**, with line numbers where possible: wrong header, impossible or
  future date, bad number, invisible characters in a code, unclosed quote, duplicate row, no data.
- **Repeating a file is safe.** The same file is skipped, so an old one cannot bring back corrected
  numbers. If its days now hold other numbers, the skip exits 3, because a person has to decide
  which ones are newer. `--force` applies the file anyway.
- **One import per partner at a time.**
- **Money** is stored in ZAR cents and never goes through floats. **Dates** are the partner's calendar
  days, with no timezone conversion, because that is what the portal shows.

## Acceptance checks

Numbers are registrations / first deposits / commission.

1. After `initial.csv`, the endpoint shows 2 June as 18 / 4 / 193.45 and 3 June as 4 / 0 / 0.00.
2. After `replacement.csv`, 2 June is 18 / 3 / 169.70, NB-OLD is gone, NB-X is unassigned, and 3 June has
   not changed.
3. Both days equal `fixtures/portal.csv` in all three numbers. Registrations alone prove nothing: they are
   18 before and after the correction.
4. Importing either file again, or using `--dry-run`, changes nothing. After both deliveries, repeating
   `replacement.csv` exits 0 and repeating `initial.csv` exits 3.
5. A malformed file or a database error exits non-zero and leaves the previous report intact.
6. A second import is refused while one is running.
7. Other partners' data, the route and the existing test are unchanged.

## Open business questions

| Question | Provisional recommendation |
|---|---|
| Files carry no delivery number or time. Which one is newer? | Load them in the order received. Ask the partner to put the delivery time in the file name. |
| The partner sends A, then correction B, then exactly A again. Is the second A a repeat, or does it withdraw B? | The file cannot tell us. Keep B, exit 3 and let Operations ask the partner; `--force` applies A. |
| Which currency does the dashboard expect? The response does not say. | Keep ZAR, as on the portal, and label this partner as ZAR. Confirm before enabling. |
| Who assigns campaigns to unknown codes, and can the dashboard show `null`? | Show them as "Unassigned". When Operations assigns a campaign, update the config and the stored days. |
| How will the last year arrive: one file or many, with corrections? | Dry-run every file, load oldest first on a copy, and compare the whole year with the portal before enabling. |
