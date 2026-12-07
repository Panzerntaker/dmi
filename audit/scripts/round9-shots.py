#!/usr/bin/env python3
"""Screenshot sweep for round-9 re-audit.

Captures desktop + mobile shots of every public page, drives the verify modal
and the sample-ID flow (including the PoW challenge path), and records console
errors / failed requests to console.json.
"""
import json
import os
import sys
from playwright.sync_api import sync_playwright

BASE = os.environ.get("DMI_BASE", "https://supports-timeline-riverside-hired.trycloudflare.com")
OUT = os.environ.get("DMI_SHOTS", "/home/hansa/Documents/projekt/dharma-masagi-web/audit/screens/round9")
os.makedirs(OUT, exist_ok=True)

LOG = {"console": [], "failed": [], "shots": []}


def shot(page, name):
    path = os.path.join(OUT, name + ".png")
    page.screenshot(path=path, full_page=False)
    LOG["shots"].append(name)
    print("shot:", name, flush=True)


def attach(page, label):
    page.on("console", lambda m: LOG["console"].append(
        {"page": label, "type": m.type, "text": m.text[:300]}))
    page.on("pageerror", lambda e: LOG["console"].append(
        {"page": label, "type": "pageerror", "text": str(e)[:300]}))
    page.on("requestfailed", lambda r: LOG["failed"].append(
        {"page": label, "url": r.url[:200], "err": str(r.failure)[:120]}))


def settle(page, ms=1200):
    page.wait_for_load_state("networkidle")
    page.wait_for_timeout(ms)


with sync_playwright() as p:
    # Pakai chromium bawaan Playwright (build 1248 di-symlink ke 1234). Snap
    # chromium tidak bisa launch di bawah sandbox (snap-confine tanpa cap).
    browser = p.chromium.launch(args=["--no-sandbox", "--disable-dev-shm-usage"])

    # ---------- desktop ----------
    ctx = browser.new_context(viewport={"width": 1440, "height": 900}, device_scale_factor=1)
    page = ctx.new_page()
    attach(page, "desktop")

    page.goto(BASE + "/", wait_until="networkidle")
    settle(page)
    shot(page, "01-home-desktop")

    # verify modal di beranda
    try:
        page.click("[data-open-verify]", timeout=4000)
        page.wait_for_timeout(900)
        shot(page, "02-home-verify-modal")
        chips = page.locator("[data-open-verify]")
        LOG["modal_chips"] = [chips.nth(i).inner_text() for i in range(chips.count())]
    except Exception as exc:  # noqa: BLE001
        LOG["modal_error"] = str(exc)[:200]

    page.goto(BASE + "/verifikasi", wait_until="networkidle")
    settle(page)
    shot(page, "03-verifikasi-empty")

    # chip contoh di halaman verifikasi
    try:
        page.click("a.sample-id >> nth=0", timeout=4000)
        page.wait_for_load_state("networkidle")
        settle(page, 1500)
        shot(page, "04-verifikasi-sample-bi")
        body = page.inner_text("body")
        if "Verifikasi Keamanan Diperlukan" in body or "bukti kerja" in body.lower():
            try:
                page.click("button[type=submit]", timeout=3000)
                settle(page, 2500)
                shot(page, "05-verifikasi-sample-bi-after-pow")
            except Exception as exc:  # noqa: BLE001
                LOG.setdefault("pow_submit_error", str(exc)[:200])
        LOG["bi_body_has_notfound"] = "tidak terdaftar" in page.inner_text("body").lower()
    except Exception as exc:  # noqa: BLE001
        LOG["sample_error"] = str(exc)[:200]

    page.goto(BASE + "/verifikasi?cert=DMI-BNSP-2026-DS-0108-3NPM8TVW", wait_until="networkidle")
    settle(page, 1500)
    shot(page, "06-verifikasi-sample-ds")

    page.goto(BASE + "/verifikasi?cert=DMI-BNSP-2026-ZZ-9999-ABCDEFGH", wait_until="networkidle")
    settle(page, 1000)
    shot(page, "07-verifikasi-notfound")

    for path, name in [("/katalog", "08-katalog"), ("/daftar", "09-daftar"),
                       ("/masuk", "10-masuk"), ("/admin", "11-admin-login"),
                       ("/kontak", "12-kontak"), ("/akun", "13-akun-redirect")]:
        page.goto(BASE + path, wait_until="networkidle")
        settle(page, 700)
        shot(page, name)
        LOG.setdefault("status", {})[path] = page.evaluate("() => document.title || ''")

    ctx.close()

    # ---------- mobile ----------
    m = browser.new_context(viewport={"width": 390, "height": 844}, device_scale_factor=1,
                            is_mobile=True, has_touch=True)
    mp = m.new_page()
    attach(mp, "mobile")
    for path, name in [("/", "14-home-mobile"), ("/verifikasi", "15-verifikasi-mobile"),
                       ("/verifikasi?cert=DMI-BNSP-2026-BI-0042-7QX9K2MA", "16-cert-mobile"),
                       ("/daftar", "17-daftar-mobile")]:
        mp.goto(BASE + path, wait_until="networkidle")
        settle(mp, 900)
        shot(mp, name)
        LOG.setdefault("overflow", {})[path] = mp.evaluate(
            "() => ({sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth})")
    m.close()
    browser.close()

json.dump(LOG, open(os.path.join(OUT, "console.json"), "w"), indent=2)
print("SHOTS:", len(LOG["shots"]))
print("CONSOLE ERRORS:", sum(1 for c in LOG["console"] if c["type"] in ("error", "pageerror")))
print("FAILED REQ:", len(LOG["failed"]))
sys.exit(0)
