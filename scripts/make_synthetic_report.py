#!/usr/bin/env python3
"""Write a synthetic Northbank report to stdout, for volume tests and backfill rehearsals.

Usage: python3 scripts/make_synthetic_report.py DAYS CODES > year.csv
Example: python3 scripts/make_synthetic_report.py 365 200 > /tmp/year.csv   (73,000 rows)

The output is deterministic. The first two codes are NB-A and NB-B, the rest are
unknown codes. Days start at 01/06/2025. Never load this into a real database.
"""
import datetime
import random
import sys


def main():
    if len(sys.argv) != 3:
        sys.exit(__doc__)
    days, codes = int(sys.argv[1]), int(sys.argv[2])
    random.seed(42)
    names = (["NB-A", "NB-B"] + ["NB-%04d" % i for i in range(codes)])[:codes]
    start = datetime.date(2025, 6, 1)

    print("Report Date,Tracking ID,Sign Ups,First Depositors,Net Commission (ZAR)")
    for offset in range(days):
        day = (start + datetime.timedelta(days=offset)).strftime("%d/%m/%Y")
        for code in names:
            registrations = random.randint(0, 50)
            cents = random.randint(-5000, 50000)
            print("%s,%s,%d,%d,%s%d.%02d" % (
                day, code, registrations, random.randint(0, registrations),
                "-" if cents < 0 else "", abs(cents) // 100, abs(cents) % 100,
            ))


if __name__ == "__main__":
    main()
