"""Paired nutrition review with real cookies, diary, signature checks and Cloud storage."""
from secrets import token_hex

from playwright.sync_api import expect
from qa_members import browser, settled, check_widths


def exercise_nutrition(client, account, request, choose, db):
    path = "/fitness-specialist.php"
    base = f"http://127.0.0.1:{client.port}/"
    day = "2025-08-21"
    meal = dict(account, day=day, id=token_hex(16), version=0, time="12:34", zone="UTC", meal="lunch",
                title="Private favorite", notes="Private notes", schema=29,
                ingredients=[dict(name="Private ingredient", grams=150, kcal=200, protein=8),
                             dict(name="Private second", grams=25, kcal=60)])
    client.api("food-save", meal)
    target = dict(account, day=day, zone="UTC")
    assert client.api("reports-nutrition-status", target)["state"] == "consent"
    choose("nutrition-allow")
    assert client.api("reports-nutrition-status", target)["delivery"] == "off"
    assert not db.execute("SELECT 1 FROM vp3_fit_days_v29").fetchone()
    with browser() as (ctx, errors):
        name, value = client.cookie.split("=", 1)
        ctx.add_cookies([dict(name=name, value=value, url=base)])
        page = ctx.new_page()
        calls = []
        page.on("request", lambda sent: calls.append(sent.url))
        page.goto(base + "#food")
        settled(page)
        page.locator("#fdDay").fill(day)
        page.locator("#fdDay").dispatch_event("change")
        page.get_by_text("Private favorite", exact=True).first.wait_for()
        page.locator(".report29 summary").click()
        assert not any("reports-nutrition-" in url for url in calls)
        click = lambda op: page.locator(f'[data-share29="{op}"]').click()
        click("status")
        click("preview")
        report = page.locator(".report29")
        expect(report).to_contain_text("315 kcal")
        expect(report).to_contain_text("1/2 known")
        assert "Private ingredient" not in report.inner_text()
        check_widths(page, "nutrition preview")
        click("cancel")
        assert not db.execute("SELECT 1 FROM vp3_fit_days_v29").fetchone()
        click("status")
        click("preview")
        click("send")
        expect(report).to_contain_text("VP3 received")
        assert not errors, errors
    stored = db.execute("SELECT summary FROM vp3_fit_days_v29 WHERE owner_id=7").fetchone()[0]
    assert all(label not in stored for label in ("Private", "12:34", "notes", "ingredients", "photo"))
    assert "315 kcal" in request(path)
    meal["ingredients"][0]["grams"] = 125
    client.api("food-save", dict(meal, version=1))
    assert "265 kcal" in request(path) and "315 kcal" not in request(path)
    choose("nutrition-pause")
    assert "265 kcal" not in request(path)
    assert client.api("reports-status", account)["state"] == "ready"
    choose("nutrition-allow")
    assert "265 kcal" not in request(path)
    preview = client.api("reports-nutrition-preview", target)
    client.api("reports-nutrition-send", dict(target, confirm=True, preview=preview["preview"]))
    assert "265 kcal" in request(path)
    client.api("food-delete", dict(account, id=meal["id"], version=2, schema=29))
    assert "265 kcal" not in request(path)
    assert not db.execute("SELECT 1 FROM vp3_fit_days_v29 WHERE summary IS NOT NULL").fetchone()
    assert client.api("reports-status", account)["state"] == "ready"
    print("PASS R29 paired diary, private preview, cancellation, correction, independent pause, fresh approval and retraction")
