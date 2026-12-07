#!/usr/bin/env python3
"""Force the PoW challenge, then prove the browser can solve + submit it."""
import json
import os
import urllib.request
from playwright.sync_api import sync_playwright

BASE = "https://supports-timeline-riverside-hired.trycloudflare.com"
OUT = "/home/hansa/Documents/projekt/dharma-masagi-web/audit/screens/round9"
CERT = "DMI-BNSP-2026-DS-0108-3NPM8TVW"
res = {}

# 1) Habiskan kuota lookup per-IP supaya tantangan aktif.
for i in range(7):
    with urllib.request.urlopen(BASE + "/verifikasi?cert=DMI-BNSP-2026-ZZ-00%02d-ABCDEFGH" % i) as r:
        body = r.read().decode("utf-8", "ignore")
    res.setdefault("probe", []).append("challenge" if "data-pow-box" in body else "plain")

with sync_playwright() as p:
    b = p.chromium.launch(args=["--no-sandbox"])
    pg = b.new_page(viewport={"width": 1440, "height": 900})
    errs = []
    pg.on("pageerror", lambda e: errs.append(str(e)[:200]))
    pg.goto(BASE + "/verifikasi?cert=" + CERT, wait_until="networkidle")

    res["has_box"] = pg.query_selector("[data-pow-box]") is not None
    if res["has_box"]:
        statuses = []
        for _ in range(10):
            pg.wait_for_timeout(500)
            s = pg.eval_on_selector("[data-pow-status]", "el => el.innerText")
            statuses.append(s)
            if "selesai" in s.lower():
                break
        res["statuses"] = statuses
        res["answer_len"] = len(pg.eval_on_selector("[data-pow-answer]", "el => el.value") or "")
        pg.screenshot(path=os.path.join(OUT, "22-pow-solved.png"))

        pg.click("form.verify-form-wrap button[type=submit]")
        pg.wait_for_load_state("networkidle")
        pg.wait_for_timeout(1200)
        body = pg.inner_text("body")
        res["after_submit"] = {
            "cert_card": "SERTIFIKAT KOMPETENSI" in body,
            "valid_banner": "Terverifikasi" in body,
            "notfound": "tidak terdaftar" in body.lower(),
            "challenge_error": "belum valid" in body.lower(),
            "challenge_still": "Verifikasi Keamanan Diperlukan" in body,
        }
        pg.screenshot(path=os.path.join(OUT, "23-pow-submit-result.png"))
    res["pageerrors"] = errs
    b.close()

json.dump(res, open(os.path.join(OUT, "pow-verify.json"), "w"), indent=2)
print(json.dumps(res, indent=2)[:1600])
