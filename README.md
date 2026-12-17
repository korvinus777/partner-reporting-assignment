# Partners Summary: Northbank ZA import

Adds Northbank ZA's Affiliate Report to the existing Partners Summary flow (Laravel 12, SQLite).

| Read | For |
|---|---|
| [SPEC.md](SPEC.md) | Data flow, rules, acceptance checks, open business questions. Drafted before the code, shortened afterwards. |
| [HANDOVER.md](HANDOVER.md) | For Operations: commands, totals against the portal, checks before the backfill, known limits. |
| [BOTTLENECK.md](BOTTLENECK.md) | Optional part: where reporting gets slow, and whether ClickHouse or a Rust worker would help. |

## Run it

PHP 8.2+ with PDO SQLite, and Composer 2. Python 3.8+ only for the scripts. Node is not needed.

```sh
composer install
cp .env.example .env && php artisan key:generate
touch database/database.sqlite
php artisan migrate
composer test
python3 -m unittest discover -s scripts/tests

php artisan partners:import-northbank fixtures/initial.csv
php artisan partners:import-northbank fixtures/replacement.csv

php artisan serve    # use the address it prints; then, in a second terminal:
curl -s 'http://127.0.0.1:8000/reports/partners-summary?partner=northbank-za&day=2026-06-02'
python3 scripts/reconcile_portal.py fixtures/portal.csv --base-url http://127.0.0.1:8000
```

## Where things are

| Path | What |
|---|---|
| `app/Console/Commands/ImportNorthbankReport.php` | `partners:import-northbank {file} {--dry-run} {--force}`, input and output only |
| `app/Partners/Contracts/ReportParser.php` | The contract between a partner's file format and the import |
| `app/Partners/Northbank/NorthbankReportParser.php` | The Northbank format: header, dates, counts, money |
| `app/Partners/DeliveryImporter.php` | The order of the steps, the lock, the replay check |
| `app/Partners/PartnerReportStore.php` | The only writer: replaces days and logs the delivery in one transaction |
| `config/partners.php` | Tracking code to campaign |
| `scripts/reconcile_portal.py` | Optional part: compares the dashboard JSON with a portal CSV, independent of the PHP code |

The route, the `partner_reports` migration, the existing partner test and the fixtures are unchanged.
The lockfile is resolved for PHP 8.2, so it installs on 8.2 and newer.
