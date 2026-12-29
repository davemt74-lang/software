"""Transfer practice files between both saved readers, in both directions, with no network."""
import os
import re
import runpy
import sys
import tempfile
from pathlib import Path

from playwright.sync_api import expect, sync_playwright

HERE = Path(__file__).resolve().parent
PEER = Path(sys.argv[1]).resolve()
reader = runpy.run_path(str(HERE / "music-edition-reader.py"))


def saved(browser, source, folder, errors, requests):
    page = reader["disconnected"](browser, source, errors, requests)
    try:
        return reader["save"](page.locator("#reader"), folder, ".html")
    finally:
        page.context.close()


def transfer(browser, writer, player, directory):
    errors, requests = [], []
    first, second = directory / "writer", directory / "player"
    first.mkdir()
    second.mkdir()
    source = saved(browser, writer, first, errors, requests)
    target = saved(browser, player, second, errors, requests)
    tracks = [reader["silent_track"](first / f"silence-{n}.wav", 22050 + n * 4410) for n in range(3)]
    page = reader["disconnected"](browser, source, errors, requests)
    expect(page.locator("#listener-id")).to_have_text(re.compile("[0-9a-f]{32}"))
    initial_id = page.locator("#listener-id").text_content()
    single = reader["make"](page, first, tracks[:1])
    triple = reader["make"](page, first, tracks)
    page.context.close()
    page = reader["disconnected"](browser, target, errors, requests)
    expect(page.locator("#listener-id")).to_have_text(re.compile("[0-9a-f]{32}"))
    assert page.locator("#listener-id").text_content() != initial_id
    reader["playback"](page, *single, triple[1], tracks[:1])
    reader["playback"](page, *triple, single[1], tracks)
    reader["verify"](page, triple[0], second)
    page.context.close()
    assert not errors and not requests, (errors, requests)


with sync_playwright() as pw:
    vp3 = HERE.parent / "vp3-edition.html"
    stoneward = PEER / "vp3-edition.html"
    for engine in ("chromium", "webkit"):
        executable = os.environ.get("CHROMIUM_EXECUTABLE") if engine == "chromium" else None
        browser = getattr(pw, engine).launch(executable_path=executable)
        try:
            for source, target in [(vp3, stoneward), (stoneward, vp3)]:
                with tempfile.TemporaryDirectory() as tmp:
                    transfer(browser, source, target, Path(tmp))
                print("PASS", engine, source.parent.name, "to", target.parent.name, "offline VP3P")
        finally:
            browser.close()
