#!/usr/bin/env python3
"""Diagnose the PoW widget on /verifikasi: does it ever finish and submit?"""
import json
import os
from playwright.sync_api import sync_playwright

BASE = "https://supports-timeline-riverside-hired.trycloudflare.com"
OUT = "/home/hansa/Documents/projekt/dharma-masagi-web/audit/screens/round9"
res = {"console": [], "requests": []}

with sync_playwright() as p:
    b = p.chromium.launch(args=["--no-sandbox"])
    pg = b.new_page(viewport={"width": 1440, "height": 900})
    pg.on("console", lambda m: res["console"].append([m.type, m.text[:200]]))
    pg.on("pageerror", lambda e: res["console"].append(["pageerror", str(e)[:300]]))
    pg.on("requestfailed", lambda r: res["requests"].append(["FAILED", r.url[:160], str(r.failure)[:120]]))
    pg.on("response", lambda r: res["requests"].append([r.status, r.url[:160]]) if r.status >= 400 else None)

    pg.goto(BASE + "/verifikasi?cert=DMI-BNSP-2026-BI-0042-7QX9K2MA", wait_until="networkidle")
    for i in range(1, 7):
        pg.wait_for_timeout(2000)
        status = pg.eval_on_selector("[data-pow-status]", "el => el.innerText") if pg.query_selector("[data-pow-status]") else None
        ans = pg.eval_on_selector("[data-pow-answer]", "el => el.value") if pg.query_selector("[data-pow-answer]") else None
        res[f"t{i*2}s"] = {"status": status, "answer_len": len(ans or "")}
        if ans:
            break
    pg.screenshot(path=os.path.join(OUT, "20-pow-after-wait.png"))

    # submit lewat tombol di panel challenge
    btn = pg.query_selector("button[data-pow-submit], .verify-challenge-box button[type=submit], form[role=search] button[type=submit]")
    if btn:
        btn.click()
        pg.wait_for_load_state("networkidle")
        pg.wait_for_timeout(1500)
        pg.screenshot(path=os.path.join(OUT, "21-pow-submitted.png"))
        body = pg.inner_text("body")
        res["after_submit"] = {
            "has_notfound": "tidak terdaftar" in body.lower(),
            "has_challenge_error": "belum valid" in body.lower(),
            "has_cert": "SERTIFIKAT KOMPETENSI" in body,
            "holder_visible": "Hans" in body,
        }
    else:
        res["after_submit"] = "no submit button found"
    b.close()

json.dump(res, open(os.path.join(OUT, "pow-diag.json"), "w"), indent=2)
print(json.dumps({k: v for k, v in res.items() if k != "requests"}, indent=2))
print("HTTP>=400:", [r for r in res["requests"] if r[0] != "FAILED"][:8])
