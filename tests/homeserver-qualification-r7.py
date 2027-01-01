"""Refuse stale, repeated and incomplete release evidence, even on otherwise green runs."""
import copy
from pathlib import Path
import runpy
from itertools import product
import unittest

check = runpy.run_path(str(Path(__file__).resolve().parents[1]/"tools/homeserver-qualification-r7.py"))
versions = {"cloud":["one","two"],"windows_source":["old","new"],"phone_assets":["a","b"]}


def fixture():
    rows = []
    for c,w,p in product(range(2),repeat=3):
        rows.append(dict(cloud=c, windows_source=w, phone=p, receipt_replays=2+w,
                         home_record="preserved", ddd="connected_with_and_without_inventory",
                         default_model="stock:a", selected_model=check["MODES"][c][w], provider_calls=1+w,
                         phone_checks=dict(cache_entries=3,private_cached=0,synthetic_notifications=1,
                                           projected_once=1+w if c else None, after_revocation=0 if c else None,
                                           private_projection="scoped" if c else "unavailable",
                                           preview_receipts=1, read_attempts=2, send_attempts=1,
                                           diagnostics=("available" if c else "refused") if p else "unavailable")))
    return dict(database=dict(engine="mysql",version="8.4.0"),rows=rows, rollback=copy.deepcopy(rows[0]), physical=False,
                release_authorized=False, revisions=copy.deepcopy(versions),
                retained_selection_on_dual_rollback="refused",rollback_guard=dict(installed=True,backfilled=2,cross_version_proofs_refused=2,
                    pending=dict(chat=422,inference=400,provider_calls=0,replayed=4),
                    resubmitted=dict(chat=422,inference=400,provider_calls=0,replayed=2)))


class Evidence(unittest.TestCase):
    def test_guarded_source_rehearsal_cannot_authorize_production_downgrade(self):
        result = check["matrix"](fixture(), versions, "mysql")
        self.assertEqual(result["verified"],8)
        self.assertTrue(result["guarded_model_rollback_tested"])
        self.assertFalse(result["dual_rollback_allowed"])

    def test_reject_bad_inputs(self):
        for key, change in (
            ("wrong engine",lambda d:d["database"].update(engine="mariadb")),
            ("missing version",lambda d:d["database"].update(version="unknown")),
            ("backfill",lambda d:d["rollback_guard"].update(backfilled=0)),
            ("unsupported projection",lambda d:d["rows"][1]["phone_checks"].update(projected_once=1)),
            ("missing diagnostic",lambda d:d["rows"][-1]["phone_checks"].update(diagnostics="unavailable")),
            ("false counter",lambda d:d["rows"][-1]["phone_checks"].update(private_cached=False)),
            ("duplicate receipt",lambda d:d["rows"][-1]["phone_checks"].update(preview_receipts=2)),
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
            ("legacy fallback",lambda d:d.update(retained_selection_on_dual_rollback="blocked_wrong_model")),
            ("guard missing",lambda d:d["rollback_guard"].update(installed=False)),
            ("cross-version proof",lambda d:d["rollback_guard"].update(cross_version_proofs_refused=1)),
            ("pending choice",lambda d:d["rollback_guard"]["pending"].update(provider_calls=1)),
            ("legacy retry",lambda d:d["rollback_guard"]["resubmitted"].update(chat=200)),
            ("inference fallback",lambda d:d["rollback_guard"]["pending"].update(inference=200)),
            ("replay missing",lambda d:d["rollback_guard"]["resubmitted"].update(replayed=0)),
        ):
            with self.subTest(key=key):
                data = fixture()
                change(data)
                self.assertRaises(ValueError,check["matrix"],data,versions,"mysql")

    def test_same_database_cannot_fill_both_slots(self):
        self.assertRaises(ValueError,check["matrix"],fixture(),versions,"mariadb")
        data = fixture()
        data["database"] = dict(engine="mariadb", version="11.8.9")
        self.assertEqual(check["matrix"](data,versions,"mariadb")["verified"],8)

    def test_duplicate_phone_snapshots(self):
        data=fixture()
        data["revisions"]["phone_assets"]=["a","a"]
        self.assertRaises(ValueError,check["matrix"],data,data["revisions"],"mysql")

    def test_ambiguous_json(self):
        for raw in ('{"x":0,"x":1}', '{"trial":NaN}', '{"result":Infinity}'):
            self.assertRaises(ValueError, check["parse"],raw)


if __name__=="__main__":
    unittest.main()
