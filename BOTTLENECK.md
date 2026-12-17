# Would ClickHouse or a Rust worker help this reporting flow?

**Not at this size.** The dashboard query takes about 0.1 ms, and a year of reports loads in under a
second. The first limit is PHP memory when one file has more than about 290,000 rows, and streaming the
file fixes that without a new technology.

## What I measured

A synthetic year for one partner in one file. Apple M3 Pro, PHP 8.3, SQLite. Median of three import runs
and of 41 HTTP requests. These are laptop numbers: use the proportions, not the absolute values.

| | 7,300 rows (20 codes) | 73,000 rows (200 codes) | 730,000 rows (2,000 codes) |
|---|---|---|---|
| Import, total | 0.08 s | 0.70 s | 5.1 s |
| of which database | 0.02 s | 0.21 s | 1.5 s |
| Import, peak memory | 30 MB | 52 MB | 259 MB, needs a raised limit |
| Dashboard query, one day | not measured | 0.12 ms | 1.0 ms |
| Dashboard request, whole | 3.4 ms | 3.3 ms | 3.6 ms |
| Request without a query (`/up`) | 2.2 ms | 2.1 ms | 2.1 ms |
| Whole year by campaign (no such endpoint today) | not measured | 21 ms | 226 ms |

- **Import:** 70 to 80% of the time is PHP, the rest is the database. Memory grows by about
  0.3 KB per row because a file is validated completely before anything is written. With the default
  128 MB limit, 292,000 rows passed and 328,500 did not.
- **Dashboard:** the query is an index search on the existing unique key `(partner, day, code)`. Most of
  the request is framework start-up.
- **Table size:** `partner_reports` holds daily totals, not events. 100 partners with 200 codes are
  7.3 million rows a year, which an ordinary database handles.

## How to repeat it

Use a scratch database, never the real one:

```sh
export DB_DATABASE=/tmp/bench.sqlite
php artisan config:clear    # a cached configuration ignores DB_DATABASE
touch $DB_DATABASE
php artisan tinker --execute='dump(DB::getDatabaseName());'    # must print /tmp/bench.sqlite
php artisan migrate --force
python3 scripts/make_synthetic_report.py 365 200 > /tmp/year.csv

# import: total time, database time, peak memory
php artisan partners:import-northbank /tmp/year.csv -v

# dashboard query: plan, then the average of 20 runs in ms
php artisan tinker --execute='dump(DB::select("EXPLAIN QUERY PLAN select campaign, SUM(commission_minor) from partner_reports where partner = ? and day = ? group by campaign", ["northbank-za", "2026-01-15"]));'
php artisan tinker --execute='dump(Illuminate\Support\Benchmark::measure(fn () => DB::select("select campaign, SUM(commission_minor) from partner_reports where partner = ? and day = ? group by campaign", ["northbank-za", "2026-01-15"]), 20));'

# whole request; --no-reload makes the server use DB_DATABASE from this shell
php artisan serve --no-reload
```

Then time `/reports/partners-summary?partner=northbank-za&day=2026-01-15` and `/up` with `curl` from a
second terminal: the difference is what the report itself costs. In production I would take the same split
from the slow query log and request tracing, at p95, before changing anything.

## How I would decide

| What the measurement shows | Cheap fix first | When the bigger tool is worth it |
|---|---|---|
| The import runs out of memory or misses its delivery window | Ask for one file per month; stream the file in two passes; bulk-load through a staging table | **Rust worker:** only if parsing is still limited by CPU after that, which I would expect at tens of millions of rows per file. Cost: a second toolchain, and the money and date rules exist in two languages. |
| Queries over long ranges are slow, and the time is in the database | An index that fits the filter, then a monthly summary table | **ClickHouse:** when users slice hundreds of millions of rows or raw events freely, so summaries cannot be prepared. Cost: a second store to keep in sync, and replacing a day must be redesigned, because ClickHouse is not built around small transactional deletes. |
| Requests are slow, but the query is fast | OPcache, cached configuration and routes, a long-running server such as Octane | Neither. The time is not spent on data. |

The row counts in the last column are estimates, not measurements.

**When to measure again:** one file passes 250,000 rows, the dashboard starts to query ranges longer than a
month, or raw events have to be stored instead of daily totals.
