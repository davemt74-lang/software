"""Refuse stale, repeated and incomplete release evidence, even on otherwise green runs."""
import copy
from pathlib import Path
import runpy
from itertools import product
import unittest

check = runpy.run_path(str(Path(__file__).resolve().parents[1]/"tools/homeserver-qualification-r7.py"))
versions = {"cloud":["one","two"],"windows_source":["old","new"],"phone_assets":["a","a"]}


def fixture():
    rows = []
    for c,w,p in product(range(2),repeat=3):
        rows.append(dict(cloud=c, windows_source=w, phone=p, receipt_replays=2+w,
                         home_record="preserved", ddd="connected_with_and_without_inventory",
                         default_model="stock:a", selected_model=check["MODES"][c][w], provider_calls=1+w,
                         phone_checks=dict(cache_entries=3,private_cached=0,synthetic_notifications=1,
                                           projected_once=1+w,after_revocation=0,send_attempts=1)))
    return dict(rows=rows, rollback=copy.deepcopy(rows[0]), physical=False,
                release_authorized=False, revisions=copy.deepcopy(versions),
                retained_selection_on_dual_rollback="blocked_wrong_model")


class Evidence(unittest.TestCase):
    def test_dual_downgrade_blocked(self):
        result = check["matrix"](fixture(), versions)
        self.assertEqual(result["verified"],8)
        self.assertFalse(result["dual_rollback_allowed"])

    def test_reject_bad_inputs(self):
        for key, change in (
            ("missing",lambda d:d["rows"].pop()),
            ("repeated",lambda d:d["rows"].append(d["rows"][1])),
            ("stale",lambda d:d["revisions"]["cloud"].reverse()),
            ("stale phone",lambda d:d["revisions"]["phone_assets"].pop()),
            ("cached",lambda d:d["rows"][-1]["phone_checks"].update(private_cached=1)),
            ("revoked",lambda d:d["rows"][4]["phone_checks"].update(after_revocation=1)),
            ("fallback",lambda d:d["rows"][7].update(selected_model="not_offered")),
            ("duplicate",lambda d:d["rows"][3].update(provider_calls=3)),
            ("second send",lambda d:d["rows"][5]["phone_checks"].update(send_attempts=2)),
            ("missing history",lambda d:d["rows"][2].update(home_record="missing")),
            ("not restored",lambda d:d["rollback"].update(home_record="missing")),
            ("authority",lambda d:d.update(release_authorized=True)),
            ("mislabel",lambda d:d.update(physical=True)),
        ):
            with self.subTest(key=key):
                data = fixture()
                change(data)
                self.assertRaises(ValueError,check["matrix"],data,versions)

    def test_ambiguous_json(self):
        for raw in ('{"x":0,"x":1}', '{"trial":NaN}', '{"result":Infinity}'):
            self.assertRaises(ValueError, check["parse"],raw)


if __name__=="__main__":
    unittest.main()
