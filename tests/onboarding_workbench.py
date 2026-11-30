"""Verify the V4 onboarding workbench in Chromium with synthetic accounts."""

import argparse
import json
from pathlib import Path

from playwright.sync_api import expect, sync_playwright

from mobility_workbench import button, login, snapshot


def verify(origin, record, chrome, directory):
    record = {**record, "company_id": record["company"]}
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=chrome)
        admin = browser.new_page(viewport={"width": 1366, "height": 900})
        failures = []
        admin.on("pageerror", lambda error: failures.append(str(error)))
        admin.goto(origin)
        login(admin, record, "admin@example.test")
        button(admin, "待入职工作区").click()
        approvals = admin.get_by_role("heading", name="批准招聘编制", exact=True).locator("..")
        engineer = approvals.get_by_role("row").filter(has_text="ENG-DEC")
        engineer.get_by_role("button", name="查看编制账", exact=True).click()
        expect(admin.get_by_role("heading", name=f"招聘编制 #{record['approval_id']}", exact=True)).to_be_visible()
        occupied = admin.get_by_role("row").filter(has_text="实占")
        expect(occupied.get_by_role("cell").nth(0)).to_have_text(str(record["slot_id"]))
        expect(occupied.get_by_role("cell").nth(5)).to_have_text(str(record["assignment_id"]))
        snapshot(admin, directory, "onboarding-ledger")
        button(admin, "进入招聘单").click()
        expect(admin.get_by_text(f"#{record['approval_id']} · 版本 3", exact=True)).to_be_visible()
        button(admin, "待入职工作区").click()
        plan_rows = admin.get_by_role("heading", name="入职计划", exact=True).locator("..")
        plan_rows.get_by_role("row").filter(has_text="已生效").get_by_role("button", name="查看入职计划", exact=True).click()
        expect(admin.get_by_role("heading", name=f"入职计划 #{record['plan_id']}", exact=True)).to_be_visible()
        expect(admin.get_by_text("2025-12-01 → 2025-12-02", exact=True)).to_be_visible()
        expect(admin.get_by_text("DEC-VERIFIED-BADGE", exact=True)).to_be_visible()
        snapshot(admin, directory, "onboarding-effective")
        assert not failures, failures
        admin.close()

        reports = []
        for role, title in (("employee", "领取工牌"), ("manager", "完成岗位介绍")):
            page = browser.new_page(viewport={"width": 390, "height": 844}, is_mobile=True, has_touch=True)
            page.goto(origin)
            login(page, record, record[role])
            button(page, "入职待办").click()
            expect(page.get_by_role("heading", name=title, exact=True)).to_be_visible()
            for hidden in ("员工编号", "月薪", "合同编号", "资料核对凭据", "开放工程工作台"):
                expect(page.locator("#view").get_by_text(hidden, exact=True)).to_have_count(0)
            assert page.evaluate("document.documentElement.scrollWidth <= innerWidth")
            if role == "manager":
                page.locator("input[name=evidence_ref]").fill("MANAGER-INTRO-DONE")
                button(page, "完成任务").click()
                expect(page.get_by_text("已完成", exact=True)).to_be_visible()
                expect(page.get_by_text("MANAGER-INTRO-DONE", exact=True)).to_be_visible()
            snapshot(page, directory, f"onboarding-{role}")
            reports.append({"role": role, "task": title, "viewport": 390})
            page.close()
        browser.close()
    print(json.dumps({"hr_desktop": True, "verified_assignment": record["assignment_id"], "mobile_tasks": reports}, ensure_ascii=False))


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("origin")
    parser.add_argument("fixture", type=Path)
    parser.add_argument("--chrome")
    parser.add_argument("--evidence-dir", type=Path)
    args = parser.parse_args()
    verify(args.origin, json.loads(args.fixture.read_text(encoding="utf-8")), args.chrome, args.evidence_dir)
