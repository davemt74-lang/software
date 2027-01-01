"""Build a read-only, source-pinned R7 rehearsal record. Never a deployment token.

Run from the reviewed Cloud tree after both cross-version matrices and both
performance trials. See docs/HomeServer-R7-qualification.md for inputs.
"""
import argparse
from datetime import datetime, timezone
from hashlib import sha256
from itertools import product
import json
import re
from pathlib import Path
import subprocess
import sys

PREVIOUS = ("6fae1c4aff702b2b620ed6eae8f49fc246fb9f3d", "e8f6d3d2bb9512bd6566ff8a5d866ba884d681c9")
NATIVE_R7 = "22beb998882bab110912e6913cf81c79b108ba29"
CLOUD = Path(__file__).resolve().parents[1]
CLOUD_FILES = (
    "upgrade.php", "includes/homeserver-health-r7.php", "includes/homeserver-executor-r7.php",
    "api/phone-location-v1.php", "chat-home-r7.js", "includes/private-alert-policy-r7.php",
    "tests/homeserver-matrix-r7.py", "tests/homeserver-matrix-r7.php", "tests/homeserver-matrix-r7.mjs",
    "includes/homeserver-readiness-r7.php", "includes/homeserver-worker-r7.php",
    "includes/homeserver-https-relay-v1300.php", "includes/homeserver-model-inventory-v1.php",
    "includes/homeserver-model-rollback-r7.php",
    "tools/homeserver-model-rollback-r7.php",
    "contracts/connected-devices", "phone-service-worker-v1.js", "phone-app.webmanifest",
    "assets/mediapipe", "modules/ddd-gnm-r7.js", "modules/ddd-face-r7.js", "chat.js",
)
NATIVE_FILES = (
    "database/migrations", "contracts/connected-devices", "sdk", "hardware",
    "requirements.txt", "HomeServer.spec", "installer", "scripts/prepare_recovery_python.py",
    "contracts/vision/desktop-r7.json", "contracts/vision/windows-cpu.lock.json",
    "contracts/vision/gnm_worker.py", "app/services/vp3_reader_r7.py",
    "app/services/music_recovery_r7.py", "app/services/backup_protection.py",
    "app/services/backups.py", "app/services/restore_runtime.py", "app/services/remote_bridge.py",
)
MODES = (("not_offered","legacy_model_observed"),
         ("held_without_rerouting","verified_receipt"))


def check(value, why):
    if not value:
        raise ValueError(why)


def git(repo, *args):
    return subprocess.check_output(["git", "-C", str(repo), *args]).decode().strip()


def unique(items):
    result = {}
    for k, v in items:
        check(k not in result, "duplicate JSON field")
        result[k] = v
    return result


def parse(raw):
    def invalid(_):
        raise ValueError("invalid number")
    return json.loads(raw, object_pairs_hook=unique, parse_constant=invalid)


def digest(raw):
    return sha256(raw).hexdigest()


def pin(repo, old, paths):
    check(not git(repo, "status", "--porcelain"), "working tree must be clean")
    sha = git(repo, "rev-parse", "HEAD")
    check(old != sha, "missing candidate")
    # #1364 was carried into the Cloud branch without a merge commit. The two
    # independent Git trees, not main ancestry, identify the tested snapshots.
    check(git(repo,"rev-parse","--verify",old+"^{commit}")==old,"missing released source")
    if paths == NATIVE_FILES:
        check(sha==NATIVE_R7 and git(repo,"rev-parse","HEAD^1")==old,"unexpected HomeServer pair")
    else:
        check(git(repo,"rev-parse",sha+":includes/phone-meal-v1.php")==
              git(repo,"rev-parse",old+":includes/phone-meal-v1.php"),"released phone integration differs")
    return dict(previous=old, candidate=sha, tree=git(repo, "rev-parse", sha+"^{tree}"),
                objects={p:git(repo, "rev-parse", "--verify", sha+":"+p) for p in paths})


def phone(repo, sha):
    paths = sorted(f for f in git(repo, "ls-tree", "--name-only", sha).splitlines()
                   if f=="phone-app.webmanifest" or
                   (f.startswith("phone-") and f.endswith((".js",".css",".html"))))
    check("phone-service-worker-v1.js" in paths, "missing phone service worker")
    return digest(git(repo, "ls-tree", "-r", sha, "--", *paths).encode())


def same(left, right):
    # Python equality alone would accept False for 0 or 1.0 for 1.
    return json.dumps(left, sort_keys=True, allow_nan=False)==json.dumps(right, sort_keys=True, allow_nan=False)


def matrix(data, revisions, engine):
    db = data["database"]
    check(engine in ("mysql","mariadb") and db["engine"] == engine and
          re.fullmatch(r"[0-9]+[.][0-9]+[.][0-9]+", db["version"]), "database mismatch")
    check(len(set(revisions["phone_assets"]))==2, "duplicate phone revision")
    check(data["revisions"] == revisions, "version mismatch")
    check(data["physical"] is False and data["release_authorized"] is False, "unexpected authority")
    seen = {}
    for row in data["rows"]:
        key = c, w, p = tuple(row[k] for k in ("cloud","windows_source","phone"))
        check(all(type(v) is int and v in (0,1) for v in key) and key not in seen, "combination")
        seen[key] = row
        check(row["selected_model"] == MODES[c][w] and row["default_model"]=="stock:a", "fallback")
        check(same([row["receipt_replays"],row["provider_calls"]],[2+w,1+w]), "replayed action")
        check(row["home_record"]=="preserved" and row["ddd"]=="connected_with_and_without_inventory",
              "history or display")
        expected=dict(cache_entries=3, private_cached=0, synthetic_notifications=1, preview_receipts=1,
                      private_projection="scoped" if c else "unavailable",
                      projected_once=1+w if c else None, after_revocation=0 if c else None,
                      read_attempts=2, send_attempts=1,
                      diagnostics=("available" if c else "refused") if p else "unavailable")
        check(same(row["phone_checks"],expected), "phone isolation, compatibility or duplicate effect")
    check(set(seen)==set(product(range(2),repeat=3)), "missing combinations")
    check(same(data["rollback"],seen[0,0,0]), "unverified return to baseline")
    status = data["retained_selection_on_dual_rollback"]
    check(status=="refused","a legacy pair must not execute selected models")
    guard=data["rollback_guard"]
    check(guard["installed"] is True and same(guard["backfilled"],2),"missing queue guard or backfill")
    check(guard["cross_version_proofs_refused"]==2,"stale inventory proof")
    for case in ("pending","resubmitted"):
        observed=guard[case]
        check(observed==dict(chat=422,inference=400,provider_calls=0,replayed=4 if case=="pending" else 2)
              and all(type(n) is int for n in observed.values()),"unverified model refusal")
    return dict(verified=len(seen), engine=engine, version=db["version"], ordinary_rollback=True, retained_selection=status,
                guarded_model_rollback_tested=True, dual_rollback_allowed=False)


def timing(lines, revisions, kind):
    plan = lines[0]["plan"]
    check(plan["prior"]==revisions["cloud"][0] and
          plan["candidateTree"]==git(CLOUD,"rev-parse", revisions["cloud"][1]+"^{tree}") and plan["scenario"]==kind,
          "performance revision or scenario mismatch")
    check(plan["repetitions"]==3 and plan["widths"]==[1280,390] and plan["caches"]==["cold","warm"]
          and plan["chatLimit"]==3000 and plan["pageLimit"]==5000, "changed baseline")
    check([d["build"] for d in lines[1:3]]==[0,1], "missing asset groups")
    check(lines[1]["assets"].keys()==lines[2]["assets"].keys(),"different startup assets")
    for asset_set, sha in zip(lines[1:3], revisions["cloud"]):
        files = asset_set["assets"]
        check({"/chat.js","/chat-voice.js"}.issubset(files), "missing browser client")
        for path, expected in files.items():
            check(path.startswith("/") and ".." not in path, "invalid asset")
            blob = subprocess.check_output(["git","-C",str(CLOUD),"show",sha+":"+path[1:]])
            check(digest(blob)==expected,"client differs")
    seen, worst, misses = set(), {}, []
    for row in lines[3:-1]:
        key = tuple(row[k] for k in ("build","width","cache","index"))
        check(type(key[0]) is int and type(key[3]) is int and key not in seen, "duplicate or invalid measurement")
        seen.add(key)
        check(same(row["sends"],1) and row["errors"]==[] and type(row["phpRequests"]) is int and row["phpRequests"]>0, "missing Send or PHP")
        check(all(type(row[k]) is int and row[k]>0 for k in ("sendMs","pageMs","requests","responseBytes")),
              "missing measurement")
        check(type(row["phpWallMs"]) in (int,float) and 0 < row["phpWallMs"] < 60000, "invalid PHP measurement")
        miss = row["sendMs"]>=3000 or row["pageMs"]>=5000
        check(row["miss"] is miss, "misreported timing")
        if miss:
            misses.append(key)
        if row["build"]==1:
            for k in ("sendMs","pageMs"):
                worst[k] = max(row[k],worst.get(k,0))
    check(seen==set(product(range(2),[1280,390],["cold","warm"],range(3))), "incomplete timing run")
    check(same(lines[-1],dict(count=24, misses=len(misses), hostQualified=False)), "inconsistent totals")
    return dict(samples=len(seen), worst_candidate=worst, misses=misses, production_host=False)


def report(native, inputs):
    cloud = pin(CLOUD, PREVIOUS[0], CLOUD_FILES)
    windows = pin(native, PREVIOUS[1], NATIVE_FILES)
    cs = [cloud["previous"],cloud["candidate"]]
    versions = dict(cloud=cs, windows_source=[windows["previous"],windows["candidate"]],
                    phone_assets=[phone(CLOUD, sha) for sha in cs])
    evidence = {}
    for name, path in inputs.items():
        raw = path.read_bytes()
        check(0 < len(raw) < 2_000_000, "invalid evidence size")
        if name in ("mariadb","mysql"):
            result = matrix(parse(raw),versions,name)
        else:
            result = timing([parse(line) for line in raw.splitlines()], versions, name)
        evidence[name] = dict(result, sha256=digest(raw))
    check(evidence["mysql"]["retained_selection"]==evidence["mariadb"]["retained_selection"],
          "rollback disagreement")
    holds = ["physical recovery and power trials", "release artifacts and downgrade protection",
             "production workload and queue age", "independent reader and both store suites",
             "clean offline installation and real hardware", "separate owner approval"]
    holds.append("verify retained queue guard and drain receipts on the target before dual rollback")
    if any(evidence[k]["misses"] for k in ("baseline","combined")):
        holds.append("controlled timing miss")
    return dict(format="vp3.r7.source-qualification.v1", created=datetime.now(timezone.utc).isoformat(),
                cloud=cloud, windows_source=windows, phone=versions["phone_assets"],
                evidence=evidence, native_merge=399, firmware_installed=False,
                migration_authorized=False, release_authorized=False, holds=holds)


if __name__ == "__main__":
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument("native",type=Path)
    for key in ("mariadb","mysql","baseline","combined"):
        cli.add_argument("--"+key,required=True,type=Path)
    arguments = vars(cli.parse_args())
    try:
        summary = report(arguments.pop("native"),arguments)
    except (ValueError, TypeError, OSError, KeyError, IndexError, subprocess.CalledProcessError) as error:
        sys.exit("Qualification refused: "+type(error).__name__)
    print(json.dumps(summary,indent=2,sort_keys=True))
    if any(summary["evidence"][k]["misses"] for k in ("baseline","combined")):
        sys.exit(1)
