#!/usr/bin/env python3
"""Drive the home verify modal: chip -> Verifikasi -> challenge -> result."""
import json
import os
from playwright.sync_api import sync_playwright

BASE = "https://supports-timeline-riverside-hired.trycloudflare.com"
OUT = "/home/hansa/Documents/projekt/dharma-masagi-web/audit/screens/round9"
res = {"steps": []}

with sync_playwright() as p:
    b = p.chromium.launch(args=["--no-sandbox"])
    pg = b.new_page(viewport={"width": 1440, "height": 900})
    errs = []
    pg.on("pageerror", lambda e: errs.append(str(e)[:200]))
    pg.on("console", lambda m: errs.append("console:" + m.text[:160]) if m.type == "error" else None)

    pg.goto(BASE + "/", wait_until="networkidle")
    pg.click("button[data-open-verify]:has-text('DMI-BNSP-2026-BI-0042-7QX9K2MA')")
    pg.wait_for_timeout(500)
    res["steps"].append(["chip_filled", pg.eval_on_selector("#verifyModal [data-verify-modal-input]", "el=>el.value")])

    pg.click("#verifyModal [data-verify-modal-submit]")
    for _ in range(20):
        pg.wait_for_timeout(500)
        txt = pg.inner_text("[data-verify-modal-result]")
        if "Bukti kerja selesai" in txt or "Terverifikasi" in txt or "tidak terdaftar" in txt.lower():
            break
    res["steps"].append(["after_submit", pg.inner_text("[data-verify-modal-result]")[:400]])
    pg.screenshot(path=os.path.join(OUT, "24-modal-chip-result.png"))

    # kalau muncul challenge, klik submit sekali lagi
    if "Bukti kerja selesai" in pg.inner_text("[data-verify-modal-result]"):
        pg.click("#verifyModal [data-verify-modal-submit]")
        for _ in range(20):
            pg.wait_for_timeout(500)
            txt = pg.inner_text("[data-verify-modal-result]")
            if "Terverifikasi" in txt or "tidak terdaftar" in txt.lower():
                break
        res["steps"].append(["after_pow", pg.inner_text("[data-verify-modal-result]")[:400]])
        pg.screenshot(path=os.path.join(OUT, "25-modal-after-pow.png"))

    res["errors"] = errs
    b.close()

json.dump(res, open(os.path.join(OUT, "modal-flow.json"), "w"), indent=2)
print(json.dumps(res, indent=2)[:2500])
