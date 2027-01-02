"""Run PHP_BINARY=php python3 tests/fitness-connect-http.py ../fitness with a vfit checkout.

Append --meals to also exercise a paired phone with the Food & Diet build,
Playwright and Chromium (set CHROMIUM_PATH to use a system executable).
Add --meal-camera alongside --meals for the companion build with the direct camera.
Append --nutrition to exercise the opt-in summary and corrections across both sites.
Optional VP3_TEST_FITNESS_SITE points to a locally assembled full site for this run.
Requires PHP 8.2+ with curl, mbstring, openssl and pdo_sqlite.
Two disposable PHP servers use only 127.0.0.1. Cloud bootstrap provides a signed-in
fixture and a SQLite dialect adapter. Fitness keeps its real session, journal, client,
callback and report code. Its outbound requests are routed to the local Cloud server.
"""
from contextlib import closing
from html.parser import HTMLParser
from http.client import HTTPConnection
from pathlib import Path
from urllib.parse import parse_qs, urlencode, urlsplit
import json
import os
import secrets
import shutil
import sqlite3
import subprocess
import sys
import tempfile
import time

if not __debug__:
    raise SystemExit("Enable Python assertions.")
modules = subprocess.check_output([os.environ.get("PHP_BINARY") or "php", "-m"], text=True)
missing = {"curl", "mbstring", "openssl", "pdo_sqlite"} - set(modules.splitlines())
if missing:
    raise SystemExit("Missing PHP extensions: " + ", ".join(sorted(missing)))
CLOUD = Path(__file__).resolve().parents[1]
VFIT = Path(sys.argv[1]).resolve() if len(sys.argv) > 1 else CLOUD.parent / "fitness"
if not (VFIT / "tests/check_gates.py").is_file():
    raise SystemExit("Pass the path of the vfit repository as the first argument.")
sys.dont_write_bytecode = True
sys.path.insert(0, str(VFIT / "tests"))
from check_gates import Client, fixture


class Inputs(HTMLParser):
    def __init__(self, page):
        super().__init__()
        self.hidden = {}
        self.checkboxes = {}
        self.feed(page)

    def handle_starttag(self, tag, attrs):
        fields = dict(attrs)
        if tag == "input" and fields.get("name"):
            if fields.get("type") == "hidden":
                self.hidden[fields["name"]] = fields.get("value", "")
            if fields.get("type") == "checkbox":
                self.checkboxes[fields["name"]] = "checked" in fields


def stage(root):
    cloud, fit = root / "cloud", root / "fitness"
    (cloud / "api").mkdir(parents=True)
    shutil.copytree(CLOUD / "includes", cloud / "includes")
    for name in ("connected-sites.php", "connections.php", "connected-site-authorize.php", "fitness-specialist.php", "api/fitness-report-v1.php",
                 "connections-v1.css", "connections-settings-v1.js", "gmail-inbox-initial-v1.js", "chat-email-v1.css",
                 "api/fitness-chat-card-v1.php", "api/connected-site-token.php", "api/connected-site-me.php", "api/connected-site-revoke.php"):
        shutil.copyfile(CLOUD / name, cloud / name)
    shutil.copyfile(CLOUD / "tests/fitness-connect-bootstrap.php", cloud / "includes/bootstrap.php")
    (cloud / "includes/vp3-public.php").write_text("<?php function vp3_public_header(...$args){} function vp3_public_footer(){}")
    # The report itself is real. Global navigation and notifications are outside this fixture.
    for name in ("workspace-sidebar-v82.php", "member-header.php"):
        (cloud / "includes" / name).write_text("")
    if "--meals" in sys.argv[2:] or "--nutrition" in sys.argv[2:]:
        shutil.copyfile(CLOUD / "api/phone-location-v1.php", cloud / "api/phone-location-v1.php")
        shutil.copytree(Path(os.getenv("VP3_TEST_FITNESS_SITE") or VFIT / "app"), fit)
        return cloud, fit
    fit.mkdir()
    for file in (VFIT / "app").glob("*.php"):
        shutil.copyfile(file, fit / file.name)
    return cloud, fit


def exercise(port, db, private, client, fit_db):
    def request(path, form=None, status=200, token=None):
        headers = {}
        body = None
        if form is not None:
            headers["Content-Type"] = "application/x-www-form-urlencoded"
            body = urlencode(form)
        if token:
            headers["Authorization"] = "Bearer " + token
        with closing(HTTPConnection("127.0.0.1", port, timeout=10)) as http:
            http.request("GET" if form is None else "POST", path, body, headers)
            response = http.getresponse()
            page = response.read().decode()
            assert "Fatal error" not in page and "Warning:" not in page, page[-500:]
            assert response.status == status, (path.split("?")[0], response.status, status, page[:500])
            return response.getheader("Location") if response.status in (302, 303) else page

    def start(intent="login"):
        url = urlsplit(client.api("vp3-start", {"intent": intent})["url"])
        query = parse_qs(url.query)
        assert url.scheme == "https" and url.netloc == "vp3.me" and url.path == "/connected-site-authorize.php"
        assert query["scope"] == ["account.identity.read"] and query["fitness_flow"] == ["2"]
        assert query["redirect_uri"] == ["https://fitness.vp3.me/fitness-vp3.php"]
        path = url.path + "?" + url.query
        return path, Inputs(request(path))

    def decision(path, form, activate=False, approve=True):
        values = dict(form.hidden, decision="approve" if approve else "deny")
        if activate:
            assert form.checkboxes["fitness_activate"] is False
            values["fitness_activate"] = "1"
        url = urlsplit(request(path, values, 302))
        assert url.scheme == "https" and url.netloc == "fitness.vp3.me" and url.path == "/fitness-vp3.php"
        return url.path.lstrip("/") + "?" + url.query

    def complete(callback, expected):
        reply, _ = client.request(callback, code=303)
        assert reply.getheader("Location") == "/?vp3=" + expected, (expected, reply.getheader("Location"))
        return client.api("session")["user"]

    def grant():
        row = db.execute("SELECT status, metadata_json FROM user_connected_sites WHERE user_id=7").fetchone()
        return (row[0], json.loads(row[1] or "{}").get("fitness_status")) if row else None

    card_path = "/api/fitness-chat-card-v1.php"
    sync = dict(action="sync", csrf_token="fixture", owner_id=7, agent_id=0, conversation_id=70)

    def card():
        data = json.loads(request(card_path, sync))
        assert data["ok"] and data["owner_id"] == 7 and data["conversation_id"] == 70
        for private_value in ("fitness_proof", "metadata_json", "approval", "email", "session_ref", "signature", "member@example.test"):
            assert private_value not in json.dumps(data)
        return data

    def announcements():
        return db.execute("SELECT id, message FROM chat_messages WHERE conversation_id=70 ORDER BY id").fetchall()

    def specialist():
        row = db.execute("SELECT preferences_json FROM agent_specialist_management_v1 WHERE owner_user_id=7").fetchone()
        return json.loads(row[0])["fitness"] if row else {"enabled": False}

    def choose(choice):
        path = "/fitness-specialist.php"
        form = Inputs(request(path))
        request(path, dict(form.hidden, choice=choice), 303)
        assert 'role="status"' in request(path)

    manager = "/connections.php?app=fitness&view=specialist-settings&owner_user_id=7"

    def directory():
        html = request("/connected-sites.php")
        assert "Stoneward" in html and "Annotated" in html
        return html.split('<article id="fitness">')[1].split("</article>")[0]

    path = "/connected-site-authorize.php?client_id=fitness&redirect_uri=https://fitness.vp3.me/fitness-vp3.php"
    request(path, status=503)
    key = secrets.token_hex(32)
    (private / "vp3-client-secret").write_text(key)
    (Path(fit_db.execute("PRAGMA database_list").fetchone()[2]).parent / "vp3-client-secret").write_text(key)
    fit_db.execute("INSERT INTO fit_vp3 VALUES(1,'fitness','',1)")
    fit_db.commit()
    request(manager.replace("owner_user_id=7", "owner_user_id=8"), status=403)
    assert "https://fitness.vp3.me/#connect-vp3" in request(manager)
    path, form = start()
    request(path.replace("fitness.vp3.me", "other.example.test"), status=400)
    request(path, dict(form.hidden, csrf_token="", decision="approve"))
    assert complete(decision(path, form, approve=False), "denied") is None
    assert grant() is None
    print("PASS unconfigured client, registered callback, identity scope, declined authorization")

    # Even older links without a version parameter must await a successful Fitness callback.
    path, _ = start()
    path = path.replace("fitness_flow=2&", "")
    assert "fitness_flow" not in path
    form = Inputs(request(path))
    assert form.hidden["fitness_owner"] == "7"
    form.hidden.pop("fitness_flow", None)
    callback = decision(path, form)
    assert grant() == ("active", "pending")
    request(card_path, status=405)
    request(card_path, dict(sync, owner_id=8), 403)
    request(card_path, dict(sync, csrf_token="invalid"), 419)
    request(card_path, dict(sync, conversation_id=71), 403)
    request(card_path, dict(sync, conversation_id=72), 403)
    assert card()["state"] == "pending" and not announcements()
    assert "Pending" in directory() and "Finish linking" in request(manager)
    assert complete(callback + "&state=expired", "expired") is None
    assert grant() == ("active", "pending")
    member = complete(callback, "signed-in")
    assert member["email"] == "member@example.test" and member["vp3"]
    assert grant() == ("active", "confirmed") and not specialist()["enabled"]
    # No Chat poll after confirmation. The incoming signed callback delivers the marker itself.
    posted = announcements()
    assert len(posted) == 1 and posted[0][1] == "VP3 Fitness connected."
    first = card()
    assert first["linked"] and first["can_enable"] and not first["active"]
    assert first["feed"]["message_id"] == posted[0][0] and not first["feed"]["created"]
    assert not first["workouts_allowed"] and not first["nutrition_allowed"] and not first["activity"]
    print("PASS first link with Chat closed, neutral private post and current owner only")
    if "--meals" in sys.argv[2:]:
        from fitness_phone_meal import exercise_meal
        def approve_meal_login(path):
            return decision(path, Inputs(request(path)))
        exercise_meal(CLOUD, VFIT, port, db, client, fit_db, member, approve_meal_login, quick="--meal-camera" in sys.argv[2:])
    assert "Reports &amp; consent" in directory() and "Activate Fitness Specialist" in request(manager)
    assert complete(callback, "expired")["id"] == member["id"]
    code = parse_qs(urlsplit(callback).query)["code"][0]
    request("/api/connected-site-token.php", dict(client_id="fitness", client_secret=key, code=code,
            redirect_uri="https://fitness.vp3.me/fitness-vp3.php"), 400)
    account = {"account": member["id"]}
    assert client.api("reports-status", account)["state"] == "locked"
    print("PASS real token and identity endpoints, pending until confirmed even without a flow hint, single-use code")

    path, form = start("reconnect")
    request(path, dict(form.hidden, decision="approve", fitness_owner="8", fitness_activate="1"))
    assert not specialist()["enabled"]
    # Losing a slot between authorization and the callback must not undo identity linking.
    callback = decision(path, form, activate=True)
    with db:
        db.execute("UPDATE package_entitlements SET limit_value=0 WHERE capability_key='specialists.extra_slots'")
    assert complete(callback, "linked-review")["id"] == member["id"]
    assert not specialist()["enabled"] and "fitness_activate" not in start("reconnect")[1].checkboxes
    with db:
        db.execute("UPDATE package_entitlements SET limit_value=1 WHERE capability_key='specialists.extra_slots'")
    print("PASS wrong owner and changed slot allowance block activation while preserving identity")

    path, form = start("reconnect")
    callback = decision(path, form, activate=True)
    assert not specialist()["enabled"]
    assert complete(callback, "activated")["id"] == member["id"]
    assert specialist()["enabled"] and specialist()["activity_mode"] == "on_request"
    assert client.api("reports-status", account)["state"] == "consent"
    current = card()
    assert current["active"] and not current["workouts_allowed"] and not current["nutrition_allowed"]
    assert announcements() == posted and current["feed"] == first["feed"]
    consent_page = "/fitness-specialist.php"
    old_form = Inputs(request(consent_page)).hidden
    request(consent_page, dict(old_form, choice="allow", fitness_owner="8"), 403)
    choose("allow")
    request(consent_page, dict(old_form, choice="allow-detail"), 303)
    assert 'role="alert"' in request(consent_page)
    status = client.api("reports-status", account)
    assert status["state"] == "ready" and not status["automatic"] and not status["detailed"]
    print("PASS opt-in specialist, separate sharing consent, automatic sharing off")
    if "--nutrition" in sys.argv[2:]:
        from fitness_nutrition import exercise_nutrition
        exercise_nutrition(client, account, request, choose, db)
        password = secrets.token_hex(20)
        client.api("password", {"password": password})
        detached = client.api("vp3-detach", {"password": password})
        assert not detached["user"]["vp3"] and not detached.get("nutritionWarning")
        assert not db.execute("SELECT 1 FROM vp3_fit_nutrition_v29").fetchone()
        assert not db.execute("SELECT 1 FROM vp3_fit_days_v29").fetchone()
        assert complete(decision(*start("attach")), "linked")["id"] == member["id"]
        assert client.api("reports-status", account)["state"] == "ready"
        choose("nutrition-allow")
        print("PASS local unlink clears nutrition before re-link, independent workout permission preserved")

    selection = dict(account, id="workout-1", start=(int(time.time()) - 90) * 1000)
    workout = dict(id=selection["id"], start=selection["start"], workspace="workout", kind=1, total=60,
                   snapshot=False, plan="test-local-only", goals=[], moves=[["Bicycle", 60]],
                   active=[0] * 24, sustained=[0] * 24, longest=[0] * 24)
    client.api("journal-save", dict(account, key="vp3.fitness.r4.sessions", version=0, rows=[workout]))
    preview = client.api("reports-preview", selection)
    client.api("reports-preview", dict(selection, detail=True), 409)
    for _ in range(2):
        assert client.api("reports-send", dict(selection, confirm=True, preview=preview["preview"]))["state"] == "sent"
    saved = db.execute("SELECT summary FROM vp3_fit_reports_v1 WHERE owner_id=7").fetchall()
    assert len(saved) == 1 and "test-local-only" not in saved[0][0]
    summary = json.loads(saved[0][0])
    del summary["ref"]
    assert summary == preview["summary"] and "Bicycle" in request("/fitness-specialist.php")
    result = card()
    assert result["workouts_allowed"] and result["workouts"]["count"] == 1
    assert result["workouts"]["latest"] == {"move": "Bicycle", "seconds": 60, "started": summary["started"]}
    assert result["workouts"]["reps"] is None and not result["activity"] and announcements() == posted
    print("PASS encrypted Fitness journal, signed report, exact preview, deduplication and Cloud rendering")

    choose("allow-detail")
    client.api("reports-send", dict(selection, confirm=True, preview=preview["preview"]), 409)
    detail = client.api("reports-preview", dict(selection, detail=True))
    assert len(detail["summary"]["details"]["muscles"]) == 24
    assert client.api("reports-send", dict(selection, detail=True, confirm=True, preview=detail["preview"]))["state"] == "sent"
    assert "Estimated muscle engagement" in request("/fitness-specialist.php")
    choose("allow")
    assert "Estimated muscle engagement" not in request("/fitness-specialist.php")
    choose("pause")
    assert client.api("reports-status", account)["state"] == "consent"
    assert "Bicycle" not in request("/fitness-specialist.php")
    choose("allow")
    assert card()["workouts"]["latest"]["move"] == "Bicycle"
    print("PASS changed consent blocks stale preview, details honor downgrade, pause hides history")

    if status.get("workoutRevisions"):
        original_form = Inputs(request(consent_page)).hidden
        revised = dict(selection, start=selection["start"] - 3600000)
        updated = dict(workout, start=revised["start"], originalStart30=selection["start"])
        client.api("journal-save", dict(account, key="vp3.fitness.r4.sessions", version=1, rows=[updated]))
        revised_preview = client.api("reports-preview", revised)
        send = dict(revised, confirm=True, preview=revised_preview["preview"])
        assert client.api("reports-send", send)["state"] == "sent"
        assert db.execute("SELECT started FROM vp3_fit_reports_v1 WHERE owner_id=7").fetchall() == [(revised["start"] // 1000,)]
        request(consent_page, dict(original_form, choice="withdraw"), 303)
        assert 'role="alert"' in request(consent_page)
        choose("withdraw")
        assert "Bicycle" not in request(consent_page)
        client.api("reports-send", send, 409)
        fresh = client.api("reports-preview", revised)
        assert client.api("reports-send", dict(send, preview=fresh["preview"]))["state"] == "sent"
        client.api("journal-save", dict(account, key="vp3.fitness.r4.sessions", version=2, rows=[dict(updated, excluded28=True)]))
        client.api("reports-preview", revised, 409)
        assert client.api("reports-withdraw", dict(revised, confirm=True))["state"] == "removed"
        assert not db.execute("SELECT 1 FROM vp3_fit_reports_v1 WHERE owner_id=7").fetchone()
        assert card()["workouts"] is None
        print("PASS R30 signed correction, stale form, both owner withdrawals and replay denial")

    path, form = start("reconnect")
    callback = decision(path, form)
    code = parse_qs(urlsplit(callback).query)["code"][0]
    payload = dict(client_id="fitness", client_secret=key, code=code, grant_type="authorization_code",
                   redirect_uri="https://fitness.vp3.me/fitness-vp3.php")
    bearer = json.loads(request("/api/connected-site-token.php", payload))["access_token"]
    assert json.loads(request("/api/connected-site-me.php", token=bearer))["data"]["id"] == "7"
    assert json.loads(request("/api/connected-site-revoke.php", {}, token=bearer))["ok"]
    request("/api/connected-site-me.php", status=401, token=bearer)
    assert grant()[0] == "revoked" and not specialist()["enabled"]
    revoked = card()
    assert revoked["state"] == "off" and not revoked["feed"] and not revoked["workouts"] and not revoked["nutrition"]
    assert "Revoked" in directory() and "Reports &amp; consent" not in directory()
    assert not db.execute("SELECT 1 FROM vp3_fit_consent_v1").fetchone()
    if "--nutrition" in sys.argv[2:]:
        assert not db.execute("SELECT 1 FROM vp3_fit_nutrition_v29").fetchone()
        assert not db.execute("SELECT 1 FROM vp3_fit_days_v29").fetchone()
    assert client.api("reports-status", account)["state"] == "disconnected"
    assert "Bicycle" not in request("/fitness-specialist.php")
    client.api("logout")
    assert complete(decision(*start()), "signed-in")["id"] == member["id"]
    assert not specialist()["enabled"] and fit_db.execute("SELECT count(*) FROM fit_users").fetchone()[0] == 1
    assert len(announcements()) == 2 and card()["feed"]["message_id"] != first["feed"]["message_id"]
    print("PASS revoke invalidates token, consent, slot and access; relogin keeps the same member")

    form = Inputs(request(manager)).hidden
    assert "fitness_result=saved" in request(manager, dict(form, choice="enable"), 303)
    assert specialist()["enabled"] and "Specialist active" in request(manager)
    assert "fitness_result=failed" in request(manager, dict(form, choice="disable"), 303)
    assert specialist()["enabled"]
    form = Inputs(request(manager)).hidden
    assert "fitness_result=saved" in request(manager, dict(form, choice="disable"), 303)
    assert not specialist()["enabled"] and grant() == ("active", "confirmed")
    print("PASS Connected Sites status, embedded Connections enable, stale form rejected, disable keeps login")

    # A matching email alone must never sign in a password-based Fitness member.
    client.api("logout")
    credentials = dict(email="other@example.test", password=secrets.token_hex(16))
    other = client.api("register", dict(credentials, name="Other", mode="workout"))["user"]
    client.api("logout")
    with db:
        db.execute("INSERT INTO users VALUES (8,'member',1,'other@example.test','Other')")
    assert complete(decision(*start()), "existing") is None
    assert not client.api("login", credentials)["user"]["vp3"]
    linked = complete(decision(*start("attach")), "linked")
    assert linked["id"] == other["id"] and linked["vp3"] and linked["hasPassword"]
    assert "Bicycle" not in request("/fitness-specialist.php")
    print("PASS matching email requires local sign-in and explicit attachment, no cross-owner data")


with tempfile.TemporaryDirectory(prefix="fitness-connect-") as tmp:
    root = Path(tmp)
    cloud_root, fit_root = stage(root)
    private = root / "private"
    private.mkdir(mode=0o700)
    cloud_file = root / "cloud.sqlite"
    os.environ.update(VP3_TEST_CLOUD_FILE=str(cloud_file), VP3_TEST_CLIENT_DIR=str(private),
                      VP3_FITNESS_CLIENT_SECRET="", NO_PROXY="127.0.0.1", no_proxy="127.0.0.1")
    with fixture(cloud_root) as (_, cloud_port), closing(sqlite3.connect(cloud_file)) as db:
        # Change only the outbound transport in a temporary copy; never contact production.
        source = fit_root / "fitness-vp3.php"
        content = source.read_text()
        assert content.count("curl_init(FIT_VP3_ORIGIN.$path)") == 1
        source.write_text(content.replace("curl_init(FIT_VP3_ORIGIN.$path)", f"curl_init('http://127.0.0.1:{cloud_port}'.$path)")
                          .replace("CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS", "CURLOPT_PROTOCOLS=>CURLPROTO_HTTP"))
        with fixture(fit_root) as (fit_db, fit_port):
            exercise(cloud_port, db, private, Client(fit_port), fit_db)
