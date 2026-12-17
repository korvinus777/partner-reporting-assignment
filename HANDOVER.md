# Handover to Operations: Northbank ZA in Partners Summary

Northbank ZA's Affiliate Report can be loaded into Partners Summary. After the two sample deliveries
the dashboard totals equal the partner portal on both days. The dashboard reads this partner as
`partner=northbank-za`.

## Load a report

First time only, from a clean copy of the source:

```sh
composer install
cp .env.example .env && php artisan key:generate
touch database/database.sqlite
php artisan migrate
```

Then one file per run, **in the order the partner sent them**:

```sh
php artisan partners:import-northbank fixtures/initial.csv
php artisan partners:import-northbank fixtures/replacement.csv
```

| Option | What it does |
|---|---|
| none | Checks the file, then replaces every day it contains. Other days stay as they are. |
| `--dry-run` | Checks the file, shows its daily totals and how many rows are stored for those days now. Writes nothing. |
| `--force` | Applies a file that was already imported. |

| You see | Exit code | What to do |
|---|---|---|
| `Imported ...` | 0 | Compare with the portal (below). |
| `Skipped ... already imported` | 0 | Nothing. Repeating a file is safe: an old file cannot bring back corrected numbers. |
| `Decision needed: the dashboard shows other numbers ...` after a skip | 3 | Nothing was changed; you have to decide. Check which file the partner sent last. If it is the skipped one (wrong loading order, or the partner withdrew a correction), run it again with `--force`. If not, do nothing. |
| `Import failed. Nothing was changed.` with line numbers | 1 | The dashboard still shows the previous report. Send the list to the partner and load the corrected file. |
| `another import ... is running` | 1 | Wait for it to finish. If it was interrupted, try again in 10 minutes. |
| `Tracking codes in this file without a campaign` | 0 | The numbers are counted as unassigned. Ask who owns these codes (see "Assign a campaign"). |

## Compare with the portal

Start the app with `php artisan serve` and use the address it prints. In a second terminal (Python 3.8+,
nothing to install):

```sh
curl -s 'http://127.0.0.1:8000/reports/partners-summary?partner=northbank-za&day=2026-06-02'
python3 scripts/reconcile_portal.py fixtures/portal.csv --base-url http://127.0.0.1:8000
```

Exit code 0: every day matches. 1: at least one day differs. 2: the check could not run.

Result after `initial.csv` and then `replacement.csv`:

| Day | Registrations portal / dashboard | First deposits portal / dashboard | Commission ZAR portal / dashboard | Result |
|---|---|---|---|---|
| 2026-06-02 | 18 / 18 | 3 / 3 | 169.70 / 169.70 | match |
| 2026-06-03 | 4 / 4 | 0 / 0 | 0.00 / 0.00 | match |

How 2 June adds up:

| Campaign | Tracking code | Registrations | First deposits | Commission ZAR |
|---|---|---|---|---|
| unassigned (`null`) | NB-X | 2 | 0 | -0.75 |
| 101 | NB-A | 11 | 2 | 120.45 |
| 202 | NB-B | 5 | 1 | 50.00 |
| **Total** | | **18** | **3** | **169.70** |

- NB-OLD was only in the first file. The correction replaced the whole day, so it is gone.
- 3 June was not in the correction, so it keeps the numbers of the first file.
- Registrations are 18 before and after the correction. Only first deposits (4, then 3) and commission
  (193.45, then 169.70) show that it was applied. Always compare all three.

## Assign a campaign to a code

Add the code to `config/partners.php`. New imports use it at once (after `php artisan config:cache`, if
the configuration is cached). Days that are already stored need one update, here for NB-X and campaign 303:

```sh
php artisan tinker --execute='dump(DB::table("partner_reports")->where("partner", "northbank-za")->where("code", "NB-X")->update(["campaign" => 303]));'
```

Do not re-import old files with `--force` for this: that brings back superseded numbers.

## Before enabling the year-long backfill

1. **List the files** with the date each one was sent. Later files replace days of earlier ones, so the
   order matters, and the files themselves do not contain it.
2. **Dry-run every file.** All must pass before anything is loaded. The dry run lists every unassigned
   code; agree on their campaigns.
3. **Rehearse on a copy of the database.** Load everything, oldest first. Stop at any exit code other
   than 0: 1 is a rejected file, 3 is a file that needs your decision (see the table above).
4. **Check that the year is complete**: the first day, the last day and the number of days are as expected.
   A swapped day and month shows up here.
   ```sh
   php artisan tinker --execute='dump(DB::table("partner_reports")->where("partner", "northbank-za")->selectRaw("min(day) as first_day, max(day) as last_day, count(distinct day) as days, count(*) as report_rows")->first());'
   ```
5. **Reconcile the full year** against a portal export with `scripts/reconcile_portal.py`. It must exit 0.
   It also reports days that are on the dashboard but missing inside the portal's date range.
6. **Repeat the whole load** on the copy. Every file must be skipped, with exit code 0, or 3 for files
   with days that were corrected later (the days are listed). Do not use `--force` here. Step 5 must still exit 0.
7. **Check the size of the largest file.** 73,000 rows in one file took under a second and 52 MB here.
   PHP's default limit of 128 MB is enough for about 290,000 rows. Above that PHP stops before writing
   anything; run `php -d memory_limit=1G artisan partners:import-northbank <file>` instead.
8. **Confirm with the dashboard owner** that `campaign: null` is shown as "Unassigned" and that this
   partner's amounts are labelled as ZAR (open questions in `SPEC.md`).
9. **Back up the production database**, load, reconcile, and enable only when step 5 exits 0 there too.
   Keep reconciling daily for the first weeks. To undo, restore the backup, or delete the `northbank-za`
   rows from both `partner_reports` and `partner_report_imports`.

## Known limits, and how I would verify a fix

| Limit | Risk | Verification |
|---|---|---|
| A file cut exactly between two lines looks valid. | Its missing codes are removed from that day. Today only the portal comparison finds this. | Ask for a row count or control total, reject on a difference; test with a shortened file. |
| A file applied for the first time, but out of order, overwrites newer days. The same applies to an old file that was re-saved, because its content is no longer identical. | Superseded numbers come back. `--dry-run` shows that rows are already stored for those days. | Needs a delivery time from the partner. Test: an older delivery after a newer one is refused. |
| Tested on SQLite only, as in the exercise. | Another database may sort the `null` row last or return sums as text in the JSON. | Run the test suite on the production engine. |
| Files are validated in memory. | Very large files need a higher memory limit. | Validate and write in two streamed passes; load 730,000 rows with 128 MB. |
| No automatic pickup, no alert on failures or unassigned codes. | Someone has to run the command and read the output. | Schedule it; alert on a non-zero exit code (3 needs a decision) and on unassigned codes. |
