#!/usr/bin/env python3
"""Independent reconciliation: Partners Summary (dashboard JSON) vs partner portal CSV.

For every day in the portal export this asks the running Laravel app for
GET /reports/partners-summary?partner=...&day=..., adds up all campaign rows
(including the unassigned one, campaign = null) and compares the three daily
totals with the portal. A day that is missing from the portal export, between its
first and last day, must have no rows on the dashboard either.

It shares no code with the Laravel import on purpose, so a bug there cannot
hide here. Standard library only, Python 3.8+.

Exit codes:
  0  every day matches
  1  at least one total differs
  2  the check could not be completed (bad CSV, app not reachable, bad JSON)

Usage:
  python3 scripts/reconcile_portal.py fixtures/portal.csv
  python3 scripts/reconcile_portal.py portal_2026.csv --partner northbank-za --base-url http://127.0.0.1:8000
"""
import argparse
import csv
import datetime
import http.client
import json
import re
import sys
import urllib.error
import urllib.parse
import urllib.request
from decimal import Decimal

PORTAL_HEADER = ["day", "registrations", "first_deposits", "commission_zar"]
METRICS = ["registrations", "first_deposits", "commission_minor"]


class CheckError(Exception):
    """The reconciliation itself could not be carried out."""


def zar_to_minor(text, where):
    """'169.70' -> 16970, exactly. int(float('0.29') * 100) is 28, so no floats here."""
    if not re.fullmatch(r"-?\d+(\.\d{1,2})?", text):
        raise CheckError("%s: commission_zar %r is not an amount with at most two decimals" % (where, text))
    return int(Decimal(text) * 100)


def is_day(text):
    if not re.fullmatch(r"\d{4}-\d{2}-\d{2}", text):
        return False
    try:
        datetime.date.fromisoformat(text)
    except ValueError:
        return False
    return True


def days_missing_from(portal):
    """Days between the first and the last portal day that the export does not list."""
    day, last = (datetime.date.fromisoformat(edge) for edge in (min(portal), max(portal)))
    missing = []
    while day < last:
        day += datetime.timedelta(days=1)
        if day.isoformat() not in portal:
            missing.append(day.isoformat())
    return missing


def minor_to_zar(minor):
    return "%s%d.%02d" % ("-" if minor < 0 else "", abs(minor) // 100, abs(minor) % 100)


def read_portal(path):
    try:
        with open(path, newline="", encoding="utf-8-sig") as handle:
            reader = csv.reader(handle)
            rows = [(reader.line_num, row) for row in reader if row]
    except (OSError, UnicodeDecodeError, csv.Error) as error:
        raise CheckError("cannot read portal file %s: %s" % (path, error))

    if not rows or [cell.strip() for cell in rows[0][1]] != PORTAL_HEADER:
        raise CheckError("%s: expected header %s" % (path, ",".join(PORTAL_HEADER)))
    if len(rows) == 1:
        raise CheckError("%s: no days to compare" % path)

    portal = {}
    for number, row in rows[1:]:
        where = "%s line %d" % (path, number)
        if len(row) != len(PORTAL_HEADER):
            raise CheckError("%s: expected %d columns, got %d" % (where, len(PORTAL_HEADER), len(row)))
        day, registrations, first_deposits, commission = [cell.strip() for cell in row]
        if not is_day(day):
            raise CheckError("%s: day %r is not a valid YYYY-MM-DD date" % (where, day))
        if day in portal:
            raise CheckError("%s: day %s appears twice" % (where, day))
        if not re.fullmatch(r"[0-9]+", registrations) or not re.fullmatch(r"[0-9]+", first_deposits):
            raise CheckError("%s: counts must be non-negative whole numbers" % where)
        portal[day] = {
            "registrations": int(registrations),
            "first_deposits": int(first_deposits),
            "commission_minor": zar_to_minor(commission, where),
        }
    return portal


def fetch_dashboard_totals(base_url, partner, day, timeout):
    query = urllib.parse.urlencode({"partner": partner, "day": day})
    url = "%s/reports/partners-summary?%s" % (base_url.rstrip("/"), query)
    try:
        # Without this header Laravel answers a validation error with a 302 redirect.
        request = urllib.request.Request(url, headers={"Accept": "application/json"})
        with urllib.request.urlopen(request, timeout=timeout) as response:
            body = response.read().decode("utf-8")
    except urllib.error.HTTPError as error:
        raise CheckError("%s answered HTTP %d" % (url, error.code))
    except (OSError, ValueError, http.client.HTTPException) as error:
        raise CheckError("cannot reach %s (%s). Is `php artisan serve` running?" % (url, error))

    try:
        rows = json.loads(body)["data"]
    except (ValueError, KeyError, TypeError):
        raise CheckError("%s did not return the expected {\"data\": [...]} JSON" % url)
    if not isinstance(rows, list):
        raise CheckError("%s: \"data\" is not a list" % url)

    totals = dict.fromkeys(METRICS, 0)
    for row in rows:
        for metric in METRICS:
            value = row.get(metric) if isinstance(row, dict) else None
            # bool is a subclass of int in Python; the contract is plain integers.
            if not isinstance(value, int) or isinstance(value, bool):
                raise CheckError("%s: %s is not an integer: %r" % (url, metric, value))
            totals[metric] += value
    return totals, len(rows)


def main(argv=None):
    parser = argparse.ArgumentParser(description="Compare Partners Summary daily totals with a partner portal CSV.")
    parser.add_argument("portal_csv", help="portal export with columns: " + ",".join(PORTAL_HEADER))
    parser.add_argument("--partner", default="northbank-za", help="partner key sent to the endpoint (default: %(default)s)")
    parser.add_argument("--base-url", default="http://127.0.0.1:8000", help="where the Laravel app is served (default: %(default)s)")
    parser.add_argument("--timeout", type=float, default=10.0, help="seconds per request (default: %(default)s)")
    args = parser.parse_args(argv)

    try:
        portal = read_portal(args.portal_csv)
        print("Reconciling partner=%s against %s via %s" % (args.partner, args.portal_csv, args.base_url))
        print("%-10s  %-21s  %-21s  %-25s  %s" % ("day", "registrations", "first_deposits", "commission_zar", "result"))
        print("%-10s  %-21s  %-21s  %-25s" % ("", "portal / dashboard", "portal / dashboard", "portal / dashboard"))

        mismatched_days = 0
        for day in sorted(portal):
            expected = portal[day]
            actual, row_count = fetch_dashboard_totals(args.base_url, args.partner, day, args.timeout)
            differing = [metric for metric in METRICS if expected[metric] != actual[metric]]
            if differing:
                mismatched_days += 1
                result = "MISMATCH: " + ", ".join(differing)
            else:
                result = "ok"
            if row_count == 0:
                result += " (dashboard has no rows for this day)"
            print("%-10s  %-21s  %-21s  %-25s  %s" % (
                day,
                "%d / %d" % (expected["registrations"], actual["registrations"]),
                "%d / %d" % (expected["first_deposits"], actual["first_deposits"]),
                "%s / %s" % (minor_to_zar(expected["commission_minor"]), minor_to_zar(actual["commission_minor"])),
                result,
            ))

        for day in days_missing_from(portal):
            _, row_count = fetch_dashboard_totals(args.base_url, args.partner, day, args.timeout)
            if row_count:
                mismatched_days += 1
                print("%-10s  MISMATCH: on the dashboard, but not in the portal export" % day)
    except CheckError as error:
        print("ERROR: %s" % error, file=sys.stderr)
        return 2

    if mismatched_days:
        print("RESULT: MISMATCH on %d day(s)" % mismatched_days)
        return 1
    print("RESULT: MATCH on all %d day(s)" % len(portal))
    return 0


if __name__ == "__main__":
    sys.exit(main())
