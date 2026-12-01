"""Run the store staffing and settlement handoff against a disposable People Suite service."""

import argparse
import json
import re
from pathlib import Path

from playwright.sync_api import expect, sync_playwright


def run(origin, fixture, stage, chrome, evidence):
    errors = []
    week = "2027-04-05"
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=chrome)

        def enter(account, width, page_name):
            page = browser.new_page(viewport={"width": width, "height": 900}, timezone_id="Asia/Shanghai")
            page.on("pageerror", lambda error: errors.append(str(error)))
            page.goto(origin)
            for name, value in (("group", fixture["group"]), ("email", account+"@example.test"), ("password", fixture["password"])):
                page.locator("#login [name="+name+"]").fill(value)
            click(page, "登录")
            click(page, page_name)
            if page_name != "门店工时成本":
                page.get_by_label("排班周", exact=True).fill(week)
                click(page, "查看该周")
                expect(page.locator("input[name=week]")).to_have_value(week)
                page.wait_for_load_state("networkidle")
            return page

        def capture(page, label):
            assert page.evaluate("document.documentElement.scrollWidth <= innerWidth"), label
            if evidence:
                evidence.mkdir(exist_ok=True, parents=True)
                page.screenshot(path=evidence/(label+".png"), full_page=True)

        def click(page, name):
            page.get_by_role("button", name=name, exact=True).click()

        def panel(page, title):
            return page.get_by_role("heading", name=title, exact=True).locator("..")

        def fill(form, **inputs):
            for name, value in inputs.items():
                control = form.locator("[name="+name+"]")
                if control.evaluate("e => e.tagName") == "SELECT":
                    control.select_option(str(value))
                else:
                    control.fill(str(value))

        if stage == "arrange":
            east = enter("east", 1440, "门店排班")
            loan = panel(east, "发起跨店借调")
            fill(loan, employment_id=fixture["replacement"], home_store=fixture["east"], receiving_store=fixture["west"],
                 position_id=fixture["position"], starts_on="2027-04-06", ends_on="2027-04-07")
            click(loan, "提交借调")
            expect(panel(east, "本周借调")).to_contain_text("待借入店确认")
            west = enter("west", 1440, "门店排班")
            click(west, "确认借入")
            expect(panel(west, "本周借调")).to_contain_text("借调中")
            click(west, "建立草案")
            demand = panel(west, "调整需求")
            fill(demand, starts_at="2027-04-06T22:00", ends_at="2027-04-07T06:00")
            click(demand, "保存需求")
            expect(panel(west, "半小时用工需求").get_by_role("row")).to_have_count(17)
            slot = panel(west, "手工添加班次")
            fill(slot, employment_id=fixture["native"], starts_at="2027-04-06T22:00", ends_at="2027-04-07T06:00", break_minutes=30)
            click(slot, "保存班次")
            click(west, "发布班表")
            expect(west.get_by_role("button", name="查看工时", exact=True)).to_be_visible()
            capture(west, "published-desktop")
            native = enter("west-local", 390, "我的班次与替补")
            native.get_by_role("button", name=re.compile("工时与换班 #")).click()
            leave = panel(native, "本班请假")
            fill(leave, reference="APRIL-LEAVE", reason="换班请假")
            click(leave, "提交请假")
            expect(native.locator("input[name=leave_id]")).to_have_value(re.compile(r"[1-9]\d*"))
            release = panel(native, "交出班次")
            fill(release, reason="交接给借入收银员")
            click(release, "交出班次供认领")
            expect(panel(native, "我的已发布班次")).to_contain_text("本周尚无已发布班次")
            visiting = enter("cashier-one", 390, "我的班次与替补")
            available = panel(visiting, "可工作时段")
            fill(available, starts_at="2027-04-06T20:00", ends_at="2027-04-07T08:00")
            click(available, "保存可用时段")
            visiting.get_by_role("button", name=re.compile("认领班次 #")).click()
            expect(panel(visiting, "我的已发布班次").get_by_role("button")).to_have_count(1)
            capture(visiting, "replacement-mobile")
        else:
            visiting = enter("cashier-one", 390, "我的班次与替补")
            visiting.get_by_role("button", name=re.compile("工时与换班 #")).click()
            correction = panel(visiting, "补正工时")
            fill(correction, actual_in="2027-04-06T22:00", actual_out="2027-04-07T06:00", reason="和接班经理核对漏卡")
            click(correction, "提交工时补正")
            expect(visiting.get_by_role("heading", name=re.compile("待核工时补正"))).to_be_visible()
            west = enter("west", 1440, "门店排班")
            west.get_by_role("button", name=re.compile("打开班表 #")).first.click()
            click(west, "查看工时")
            confirm = panel(west, "经理核准")
            fill(confirm, reason="夜班交接核对完成")
            click(confirm, "核准工时")
            expect(west.get_by_text("450", exact=True)).to_be_visible()
            admin = enter("pay-maker", 1440, "门店工时成本")
            admin.get_by_label("成本月份").fill("2027-04")
            click(admin, "查看月份")
            admin.get_by_role("button", name=re.compile("结算 #")).click()
            ledger = panel(admin, "两店分摊明细")
            row = ledger.get_by_role("row").filter(has_text="450 分钟")
            expect(row).to_contain_text("180.00")
            expect(row).to_contain_text("120.00")
            capture(admin, "cost-desktop")
            finance = enter("pay-review", 390, "门店工时成本")
            finance.get_by_label("成本月份").fill("2027-04")
            click(finance, "查看月份")
            expect(panel(finance, "两店分摊明细")).to_contain_text("180.00")
            expect(finance.get_by_role("button", name=re.compile("结算 #"))).to_have_count(0)
            capture(finance, "finance-mobile")
        assert not errors, errors
        browser.close()
        print("Chromium store workbench", stage, "passed at 1440px and 390px", flush=True)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("origin")
    parser.add_argument("fixture", type=Path)
    parser.add_argument("stage", choices=("arrange","settle"))
    parser.add_argument("--chrome")
    parser.add_argument("--evidence", type=Path)
    args = parser.parse_args()
    run(args.origin, json.loads(args.fixture.read_text(encoding="utf-8")), args.stage, args.chrome, args.evidence)
