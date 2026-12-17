"""Run from the project root: python3 -m unittest discover -s scripts/tests

Runs the script as Operations do, against a small fake of the dashboard endpoint.
"""
import json
import pathlib
import subprocess
import sys
import tempfile
import threading
import unittest
import urllib.parse
from http.server import BaseHTTPRequestHandler, HTTPServer

ROOT = pathlib.Path(__file__).resolve().parents[2]
SCRIPT = ROOT / "scripts" / "reconcile_portal.py"
HEADER = "day,registrations,first_deposits,commission_zar\n"


def row(campaign, registrations, first_deposits, commission_minor):
    return {
        "campaign": campaign,
        "registrations": registrations,
        "first_deposits": first_deposits,
        "commission_minor": commission_minor,
    }


CORRECT = {
    "2026-06-02": [row(None, 2, 0, -75), row(101, 11, 2, 12045), row(202, 5, 1, 5000)],
    "2026-06-03": [row(101, 4, 0, 0)],
}


class Dashboard(BaseHTTPRequestHandler):
    days = {}

    def do_GET(self):
        query = urllib.parse.parse_qs(urllib.parse.urlparse(self.path).query)
        rows = self.days.get(query["day"][0], []) if query["partner"] == ["northbank-za"] else []
        body = json.dumps({"data": rows}).encode()
        self.send_response(200)
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def log_message(self, *args):
        pass


class ReconcilePortalTest(unittest.TestCase):
    def setUp(self):
        self.server = HTTPServer(("127.0.0.1", 0), Dashboard)
        threading.Thread(target=self.server.serve_forever, daemon=True).start()
        self.addCleanup(self.server.server_close)
        self.addCleanup(self.server.shutdown)
        Dashboard.days = CORRECT

    def reconcile(self, portal):
        """portal: path to a CSV, or its text or bytes."""
        if isinstance(portal, str):
            portal = portal.encode("utf-8")
        if isinstance(portal, bytes):
            with tempfile.NamedTemporaryFile(suffix=".csv", delete=False) as handle:
                handle.write(portal)
            portal = pathlib.Path(handle.name)
            self.addCleanup(portal.unlink)
        url = "http://127.0.0.1:%d" % self.server.server_port
        return subprocess.run(
            [sys.executable, str(SCRIPT), str(portal), "--base-url", url],
            stdout=subprocess.PIPE, stderr=subprocess.PIPE, universal_newlines=True,
        )

    def test_matching_totals_exit_0(self):
        run = self.reconcile(ROOT / "fixtures" / "portal.csv")
        self.assertEqual(run.returncode, 0, run.stdout + run.stderr)
        self.assertIn("MATCH on all 2 day(s)", run.stdout)

    def test_uncorrected_report_exits_1_although_registrations_match(self):
        Dashboard.days = dict(CORRECT, **{
            "2026-06-02": [row(None, 3, 1, 2000), row(101, 10, 2, 12345), row(202, 5, 1, 5000)],
        })
        run = self.reconcile(ROOT / "fixtures" / "portal.csv")
        self.assertEqual(run.returncode, 1)
        self.assertIn("MISMATCH: first_deposits, commission_minor", run.stdout)

    def test_one_cent_is_a_mismatch(self):
        run = self.reconcile(HEADER + "2026-06-02,18,3,169.71\n")
        self.assertEqual(run.returncode, 1)

    def test_day_without_dashboard_rows_is_a_mismatch(self):
        run = self.reconcile(HEADER + "2026-06-04,1,0,0.00\n")
        self.assertEqual(run.returncode, 1)
        self.assertIn("dashboard has no rows", run.stdout)

    def test_dashboard_day_missing_from_the_portal_is_a_mismatch(self):
        Dashboard.days = dict(CORRECT, **{"2026-06-05": [row(101, 1, 0, 0)]})
        run = self.reconcile(HEADER + "2026-06-03,4,0,0.00\n2026-06-05,1,0,0.00\n")
        self.assertEqual(run.returncode, 0, run.stdout)

        run = self.reconcile(HEADER + "2026-06-02,18,3,169.70\n2026-06-05,1,0,0.00\n")
        self.assertEqual(run.returncode, 1)
        self.assertIn("2026-06-03  MISMATCH: on the dashboard, but not in the portal", run.stdout)

    def test_unusable_input_exits_2(self):
        for name, portal in {
            "missing file": ROOT / "fixtures" / "nope.csv",
            "wrong header": "date,a,b,c\n2026-06-02,18,3,169.70\n",
            "no days": HEADER,
            "impossible day": HEADER + "2026-02-31,18,3,169.70\n",
            "repeated day": HEADER + "2026-06-02,18,3,169.70\n2026-06-02,18,3,169.70\n",
            "not UTF-8": (HEADER + "2026-06-02,18,3,169.70\n").encode("utf-16"),
            "odd digit": HEADER + "2026-06-02,18\u00b2,3,169.70\n",
            "bad amount": HEADER + "2026-06-02,18,3,169.701\n",
        }.items():
            with self.subTest(name):
                run = self.reconcile(portal)
                self.assertEqual(run.returncode, 2, run.stderr)
                self.assertIn("ERROR:", run.stderr)

    def test_errors_name_the_line_in_the_file(self):
        run = self.reconcile(HEADER + "\n2026-06-02,18,3,oops\n")
        self.assertIn("line 3", run.stderr)

    def test_non_integer_json_exits_2(self):
        Dashboard.days = {"2026-06-02": [row(101, "18", 3, 16970)]}
        self.assertEqual(self.reconcile(HEADER + "2026-06-02,18,3,169.70\n").returncode, 2)

    def test_unreachable_dashboard_exits_2(self):
        for url in ("http://127.0.0.1:1", "localhost", "http://127.0.0.1:80a"):
            with self.subTest(url):
                run = subprocess.run(
                    [sys.executable, str(SCRIPT), str(ROOT / "fixtures" / "portal.csv"), "--base-url", url],
                    stdout=subprocess.PIPE, stderr=subprocess.PIPE, universal_newlines=True,
                )
                self.assertEqual(run.returncode, 2, run.stderr)
                self.assertIn("cannot reach", run.stderr)


if __name__ == "__main__":
    unittest.main()
