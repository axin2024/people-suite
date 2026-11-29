"""Exercise synthetic employee mobility and payroll through Chromium."""

import argparse
import json
import os
import re
import subprocess
import sys
from pathlib import Path

from playwright.sync_api import expect, sync_playwright


WIDTHS = (1366, 390)


def button(page, label):
    return page.get_by_role("button", name=label, exact=True)


def tab_to(page, control):
    control.wait_for()
    for _ in range(120):
        if control.evaluate("element => element === document.activeElement"):
            return
        page.keyboard.press("Tab")
    raise AssertionError(f"Control cannot be reached by Tab: {control}")


def activate(page, control, keyboard):
    if keyboard:
        tab_to(page, control)
        page.keyboard.press("Enter")
    else:
        control.click()


def login(page, record, email, keyboard=False):
    for label, value in [("集团代码", record["group"]), ("邮箱", email), ("密码", "Synthetic-assertions-44")]:
        field = page.get_by_label(label, exact=True)
        if keyboard:
            tab_to(page, field)
            page.keyboard.type(value)
        else:
            field.fill(value)
    activate(page, button(page, "登录"), keyboard)
    expect(button(page, "退出")).to_be_visible()
    expect(page.get_by_label("当前法人")).to_have_value(str(record["company_id"]))


def snapshot(page, directory, label):
    if directory:
        page.screenshot(path=directory / f"{label}-{page.viewport_size['width']}.png", full_page=True)


def check_planning(origin, credentials, company_id, paired, position, directory):
    payroll_run = next(row["payroll_run_id"] for row in paired["months"]
                       if row["department_id"] == position["department_id"] and row["period_start"] == "2026-04-01")
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=os.getenv("HCM_MOVE_CHROME"))
        for width in WIDTHS:
            page = browser.new_page(viewport={"width": width, "height": 920})
            try:
                page.goto(origin)
                for label, key in (("集团代码", "group"), ("邮箱", "email"), ("密码", "password")):
                    page.get_by_label(label, exact=True).fill(credentials[key])
                activate(page, button(page, "登录"), keyboard=True)
                expect(page.get_by_label("当前法人")).to_have_value(str(company_id))
                activate(page, button(page, "年度编制情景"), keyboard=True)
                source = page.get_by_role("row").filter(has=page.get_by_role("cell", name=str(paired["scenario_id"]), exact=True))
                activate(page, source.get_by_role("button", name="查看与比较"), keyboard=True)
                page.get_by_label("查看月份", exact=True).select_option("2026-04")
                activate(page, button(page, "应用月份"), keyboard=True)
                page.get_by_label("同年度对比情景编号", exact=True).fill(str(paired["comparison"]["scenario_id"]))
                activate(page, button(page, "比较"), keyboard=True)
                matrix = page.get_by_role("region", name="部门月度编制与成本明细")
                expect(matrix.get_by_role("columnheader", name="对比方案 R2 FTE", exact=True)).to_be_visible()
                operations = matrix.get_by_role("row").filter(has=page.get_by_role("cell", name="Operations", exact=True))
                expect(operations.get_by_role("cell")).to_have_text([
                    "Operations", "2026-04", "1", "0.5", "+0.5", "0", "1", "¥4,500.00", "-1 FTE", "1",
                    "¥4,000.00", "¥2,000.00", "¥2,000.00", "¥500.00", str(payroll_run),
                ])
                variance = operations.get_by_role("button", name="Operations 2026-04 人数偏差 -1 FTE，查看岗位变动", exact=True)
                assert variance.locator(".variance-bar").evaluate("bar => bar.getBoundingClientRect().width > 0")
                assert page.evaluate("document.documentElement.scrollWidth <= innerWidth")
                edge = matrix.bounding_box()
                difference = matrix.get_by_role("columnheader", name="两方案差（FTE）", exact=True).bounding_box()
                assert difference["x"] + difference["width"] <= edge["x"] + edge["width"] + 1
                snapshot(page, directory, "planning-comparison")
                activate(page, variance, keyboard=True)
                expect(page.get_by_label("报告月份", exact=True)).to_have_value("2026-04")
                sources = page.get_by_role("heading", name="岗位变动来源", exact=True).locator("..")
                expect(sources.get_by_role("row").nth(1).get_by_role("cell")).to_have_text([
                    position["title"], str(position["position_id"]), "1", "0", "1", "0", "0",
                ])
                expect(sources.get_by_role("row")).to_have_count(2)
                snapshot(page, directory, "planning-source")
                activate(page, button(page, "返回编制情景"), keyboard=True)
                expect(page.get_by_label("查看月份", exact=True)).to_have_value("2026-04")
                expect(matrix.get_by_role("columnheader", name="对比方案 R2 FTE", exact=True)).to_be_visible()
            finally:
                page.context.close()
        browser.close()
    print(json.dumps({"stage": "planning", "verified_widths": WIDTHS}))


def check_budget(page, origin, record, directory, approve):
    login(page, record, record["finance"], keyboard=True)
    activate(page, button(page, "部门岗位预算"), keyboard=True)
    row = page.get_by_role("row").filter(has=page.get_by_role("cell", name=str(record["budget_id"]), exact=True))
    activate(page, row.get_by_role("button", name="办理", exact=True), keyboard=True)
    summary = page.get_by_role("heading", name="审批额度与年度影响", exact=True).locator("..")
    expect(summary).to_contain_text("¥9,000.00")
    january = summary.get_by_role("row").filter(has_text="2027-01")
    expect(january.get_by_role("cell", name="1 FTE · ¥1,800.00", exact=True)).to_have_count(2)
    expect(january.get_by_role("cell", name="1 FTE · ¥1,500.00", exact=True)).to_be_visible()
    expect(january.get_by_role("cell", name="0 FTE · ¥300.00", exact=True)).to_be_visible()
    history = page.get_by_role("heading", name="历次测算与决定", exact=True).locator("..")
    expect(history).to_contain_text("¥10,800.00")
    expect(history).to_contain_text("¥9,000.00")
    expect(history).to_contain_text("待调整")
    assert page.evaluate("document.documentElement.scrollWidth <= innerWidth")
    snapshot(page, directory, "finance-budget-preview")
    if approve:
        page.get_by_label("办理意见", exact=True).fill("批准上半年额度")
        activate(page, button(page, "按月锁定额度"), keyboard=True)
        expect(button(page, "按月锁定额度")).to_have_count(0)
        response = page.request.get(f"{origin}/api/companies/{record['company_id']}/workforce/budgets/{record['budget_id']}")
        assert response.status == 200
        preview = response.json()["approval_preview"]
        assert (preview["budget_rev"], preview["reserved_minor"], preview["additional_minor"]) == (6, 900000, 0)
        assert all(month["projected_remaining_minor"] == 30000 for month in preview["months"])
        expect(summary).to_contain_text("¥0.00")
        snapshot(page, directory, "finance-budget-approved")


def check_performance_cost(origin, reader, hr, directory):
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=os.getenv("HCM_MOVE_CHROME"))
        for width, credentials in [(1366, reader), (390, reader), (390, hr)]:
            page = browser.new_page(viewport={"width": width, "height": 900})
            try:
                page.goto(origin)
                for label, key in (("集团代码", "group"), ("邮箱", "email"), ("密码", "password")):
                    page.get_by_label(label, exact=True).fill(credentials[key])
                activate(page, button(page, "登录"), keyboard=True)
                activate(page, button(page, "绩效周期"), keyboard=True)
                cycle = page.get_by_role("row").filter(has_text="APRIL-REVIEW")
                activate(page, cycle.get_by_role("button", name="查看周期"), keyboard=True)
                activate(page, button(page, "查看绩效记录"), keyboard=True)
                goals = page.get_by_role("heading", name="绩效目标", exact=True).locator("..")
                actual = page.get_by_role("heading", name="绩效实绩", exact=True).locator("..")
                for panel in (goals, actual):
                    expect(panel.get_by_text("绩效期间 2026-04-01 至 2026-05-01（截止日不含）", exact=True)).to_be_visible()
                expect(goals).to_contain_text("Service quality")
                expect(actual).to_contain_text("Completed both training sessions")
                expect(actual.get_by_role("cell", name="89", exact=True)).to_be_visible()
                costs = page.get_by_role("heading", name="部门薪资成本", exact=True).locator("..")
                if credentials is reader:
                    activate(page, button(page, "查看部门成本"), keyboard=True)
                    expect(costs).to_contain_text("¥4,500.00")
                    expect(costs).to_contain_text("Finance")
                    expect(costs).to_contain_text("2026-04-01 至 2026-05-01（截止日不含）")
                    assert page.evaluate("document.documentElement.scrollWidth <= innerWidth")
                    snapshot(page, directory, "performance-cost")
                else:
                    expect(costs).to_have_count(0)
            finally:
                page.context.close()
        browser.close()
    print(json.dumps({"stage": "performance-cost", "verified_widths": WIDTHS, "hr_only_hidden": True}))


def apply_for_opening(page, record, directory):
    login(page, record, record["employee"], keyboard=True)
    activate(page, button(page, "内部人才市场"), keyboard=True)
    row = page.get_by_role("row").filter(has=page.get_by_role("cell", name="发展专员", exact=True))
    activate(page, row.get_by_role("button", name="查看匹配依据"), keyboard=True)
    expect(page.get_by_role("heading", name="发展专员", exact=True)).to_be_visible()
    expect(page.get_by_role("cell", name="OPS", exact=True)).to_be_visible()
    tab_to(page, page.get_by_label("申请说明"))
    page.keyboard.insert_text("申请发展岗位")
    with page.expect_response(re.compile(r"/talent/market/" + str(record["opening_id"]) + r"/apply$")) as submission:
        activate(page, button(page, "投递申请"), keyboard=True)
    response = submission.value
    assert response.ok, response.text()
    receipt = response.json()
    expect(button(page, "撤回本次竞聘").locator("xpath=ancestor::tr").get_by_role(
        "cell", name=str(receipt["application_id"]), exact=True)).to_be_visible()
    snapshot(page, directory, "application-keyboard")
    return receipt


def open_move(page, move, keyboard=False):
    activate(page, button(page, "内部调任"), keyboard)
    row = page.get_by_role("row").filter(has=page.get_by_role("cell", name=str(move), exact=True)).filter(has_text="发展专员")
    activate(page, row.get_by_role("button", name="查看调任"), keyboard)
    expect(page.get_by_role("heading", name=f"调任单 #{move}", exact=True)).to_be_visible()
    expect(page.locator(".move-stages h3")).to_have_text(["调出部门签核", "调入部门签核", "调出部门交接", "调任生效"])


def compare_opening(page, record, directory):
    login(page, record, record["target_manager"], keyboard=True)
    activate(page, button(page, "内部人才市场"), keyboard=True)
    row = page.get_by_role("row").filter(has=page.get_by_role("cell", name="发展专员", exact=True))
    with page.expect_response(re.compile(r"/talent/panel/" + str(record["opening_id"]) + r"$")) as opened:
        activate(page, row.get_by_role("button", name="查看已投递人员"), keyboard=True)
    report = opened.value.json()
    assert report["opening"]["id"] == record["opening_id"]
    assert report["opening"]["requirements"] == [{"skill": "SAFE", "required": True}, {"skill": "OPS", "required": False}]
    assert len(report["items"]) == 2
    assert report["items"][0]["match_reasons"][1]["evidence"] is None
    assert report["items"][1]["match_reasons"][1]["evidence"]["evidence_ref"] == "OPS-SHARED"
    summary = page.get_by_role("heading", name="发展专员", exact=True).locator("xpath=..")
    for label, value in [("职位编号", str(record["opening_id"])), ("用人法人", record["hiring_company"]),
                         ("用人部门", "人才发展部"), ("必需技能", "SAFE"), ("加分技能", "OPS")]:
        expect(summary.locator("dl div").filter(has=page.get_by_text(label, exact=True)).locator("dd")).to_have_text(value)
    expect(summary.get_by_text(re.compile(r"至 2027-06-30（截止"))).to_be_visible()
    comparison = page.get_by_role("region", name="已投递候选人证据对比")
    expect(comparison.get_by_role("columnheader", name="必需技能证据")).to_be_visible()
    expect(comparison.get_by_role("columnheader", name="加分技能证据")).to_be_visible()
    first = comparison.get_by_role("row").filter(has_text="SAFE-DESK")
    second = comparison.get_by_role("row").filter(has_text="SAFE-MOBILE")
    expect(first.get_by_text("暂无有效授权凭据", exact=True)).to_be_visible()
    expect(second.get_by_text(re.compile(r"OPS-SHARED.*2027-07-31"))).to_be_visible()
    expect(page.locator("#view")).not_to_contain_text("OPS-PRIVATE")
    assert page.evaluate("document.documentElement.scrollWidth <= innerWidth")
    tab_to(page, comparison)
    if page.viewport_size["width"] == 390:
        assert comparison.evaluate("(node) => node.scrollWidth > node.clientWidth")
        optional_header = comparison.get_by_role("columnheader", name="加分技能证据").bounding_box()
        region_box = comparison.bounding_box()
        assert optional_header["x"] + optional_header["width"] <= region_box["x"] + region_box["width"] + 1, (optional_header, region_box)
        page.keyboard.press("ArrowRight")
        page.wait_for_function("node => node.scrollLeft > 0", arg=comparison.element_handle())
        comparison.evaluate("node => node.scrollLeft = 0")
    page.evaluate("window.scrollTo(0, 0)")
    snapshot(page, directory, "opening-evidence-comparison")


def check_skills(page, origin, record, directory):
    width = page.viewport_size["width"]
    code = f"QA{width}"
    name = f"证书核验 {width}"
    proof = f"SKILL-PROOF-{width}"
    root = f"{origin}/api/companies/{record['company_id']}/talent/skills"

    def open_skills(email):
        login(page, record, email, keyboard=True)
        activate(page, button(page, "技能与证据"), keyboard=True)

    def card_in(group):
        panel = page.get_by_role("heading", name=group, exact=True).locator("xpath=..")
        return panel.get_by_role("article").filter(has=page.get_by_role("heading", name=name, exact=True))

    def edit(control, value):
        tab_to(page, control)
        control.fill(value)

    open_skills(record["employee"])
    for label, value in [("技能代码", code), ("作品或证书名称", name), ("作品地址或证据编号", proof),
                         ("独立评审人账号编号", str(record["reviewer_id"]))]:
        edit(page.get_by_label(label, exact=True), value)
    with page.expect_response(lambda response: response.url == root and response.request.method == "POST") as added:
        activate(page, button(page, "提交验证"), keyboard=True)
    entry = added.value.json()
    assert added.value.ok and entry["state"] == "submitted" and entry["visibility"] == "private", entry
    pending = card_in("待核验的证据")
    expect(pending.get_by_text(proof, exact=True)).not_to_be_visible()
    activate(page, pending.locator("summary"), keyboard=True)
    expect(pending.get_by_text(proof, exact=True)).to_be_visible()
    expect(card_in("已验证的证据")).to_have_count(0)
    assert (page.request.get(root + "/mine?state=unknown")).status == 422
    activate(page, button(page, "退出"), keyboard=True)

    open_skills(record["other_reviewer"])
    expect(page.get_by_text("暂无分配给你的核验", exact=True)).to_be_visible()
    assert (page.request.get(root + "/review")).json()["items"] == []
    activate(page, button(page, "退出"), keyboard=True)

    open_skills("admin@example.test")
    inbox = card_in("分配给我的验证")
    expect(inbox.get_by_text(proof, exact=True)).not_to_be_visible()
    activate(page, inbox.locator("summary"), keyboard=True)
    expect(inbox.get_by_text(proof, exact=True)).to_be_visible()
    edit(inbox.get_by_label("有效至（通过时必填）"), record["expires"])
    edit(inbox.get_by_label("核验说明", exact=True), "已核对合成证书和编号")
    with page.expect_response(f"{root}/{entry['evidence_id']}/review") as reviewed:
        activate(page, inbox.get_by_role("button", name="通过", exact=True), keyboard=True)
    review = reviewed.value.json()
    assert reviewed.value.ok and review["evidence_id"] == entry["evidence_id"] and review["verified_until"] == record["expires"], review
    assert not page.request.get(root + f"/search?skill={code}").json()["items"]
    activate(page, button(page, "退出"), keyboard=True)

    open_skills(record["employee"])
    verified = card_in("已验证的证据")
    expect(verified.get_by_text("今日到期", exact=True)).to_be_visible()
    expect(pending).to_have_count(0)
    activate(page, verified.locator("summary"), keyboard=True)
    expect(verified.get_by_text(proof, exact=True)).to_be_visible()
    expect(verified.get_by_text(str(entry["evidence_id"]), exact=True)).to_be_visible()
    visibility = verified.get_by_label("可见范围", exact=True)
    tab_to(page, visibility)
    visibility.select_option("group")
    with page.expect_response(f"{root}/{entry['evidence_id']}/visibility") as shared:
        activate(page, verified.get_by_role("button", name="保存可见范围"), keyboard=True)
    recorded = shared.value.json()
    assert shared.value.ok and recorded["evidence_id"] == entry["evidence_id"] and recorded["visibility"] == "group", recorded
    expect(verified.get_by_text(f"{code} · 集团内部", exact=True)).to_be_visible()
    activate(page, verified.locator("summary"), keyboard=True)
    assert page.evaluate("document.documentElement.scrollWidth <= innerWidth")
    if directory:
        verified.screenshot(path=directory / f"skill-evidence-{width}.png")
    activate(page, button(page, "退出"), keyboard=True)

    open_skills("admin@example.test")
    other_company = f"{origin}/api/companies/{record['other_company_id']}/talent/skills"
    results = page.request.get(other_company + f"/search?skill={code}").json()["items"]
    assert len(results) == 1 and results[0]["id"] == entry["evidence_id"] and results[0]["verified_until"] == record["expires"]


def check_pending(page, record, actor, signed, directory):
    login(page, record, record[actor], keyboard=True)
    open_move(page, record["move"], keyboard=True)
    expect(page.locator(".move-stages li").nth(0).locator(".badge")).to_have_text("已签核" if signed else "待签核")
    expect(page.locator(".move-stages li").nth(1).locator(".badge")).to_have_text("待签核")
    expect(button(page, "签核并分配交接")).to_have_count(int(actor == "source_manager" and not signed))
    expect(button(page, "接收部门签核")).to_have_count(int(actor == "target_manager"))
    expect(button(page, "撤回调任")).to_have_count(int(actor == "employee"))
    snapshot(page, directory, f"{actor}-{'after-source' if signed else 'before-signing'}")


def check_final(page, origin, record, directory, screenshot):
    width = page.viewport_size["width"]
    login(page, record, record["source_manager"])
    open_move(page, record["effective"]["move_id"])
    expect(page.get_by_role("heading", name="原任职", exact=True)).to_be_visible()
    expect(page.get_by_role("heading", name="生效任职", exact=True)).to_be_visible()
    expect(page.locator("time.move-date")).to_have_text(record["effective"]["effective_date"])
    expect(page.locator(".move-stages .badge")).to_have_text(["已签核", "已签核", "已完成", "已生效"])
    expect(page.get_by_text(record["handover"]["checklist"], exact=True)).to_be_visible()
    expect(page.get_by_text("确认重新录用", exact=True)).to_be_visible()
    expect(page.get_by_text("原部门已确认交接", exact=True)).to_be_visible()
    assignment = record["effective"]["assignment_id"]
    expect(page.locator("dl div").filter(has=page.get_by_text("生效任职记录", exact=True)).locator("dd")).to_have_text(str(assignment))
    snapshot(page, directory, "effective-move")
    if screenshot and width == WIDTHS[0]:
        page.screenshot(path=screenshot, full_page=True)
    if width == WIDTHS[1]:
        page.set_viewport_size({"width": 320, "height": 820})
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth")
        assert page.locator(".move-stages").evaluate("el => getComputedStyle(el).gridTemplateColumns.split(' ').length") == 1
        page.set_viewport_size({"width": width, "height": 820})
    tab_to(page, page.get_by_role("link", name="跳至正文"))
    page.keyboard.press("Enter")
    expect(page.locator("main#content")).to_be_focused()
    button(page, "返回调任列表").click()
    expect(page.get_by_role("cell", name="已撤回", exact=True)).to_be_visible()

    button(page, "退出").click()
    login(page, record, "finance@example.test")
    button(page, "薪资账期").click()
    for month, (closure, segments) in [("2027-06", record["june"]), ("2027-07", record["july"])]:
        page.get_by_role("row").filter(has_text=month).get_by_role("button", name="查看账期").click()
        expect(page.get_by_text(month + " 薪资账期", exact=True)).to_be_visible()
        expect(page.get_by_text(closure["digest"], exact=True)).to_be_visible()
        expect(page.get_by_role("cell", name=record["other_employee_name"], exact=True)).to_be_visible()
        employee = page.get_by_role("row").filter(has=page.get_by_role("cell", name=record["employee_name"], exact=True))
        employee.get_by_role("button", name="查看试算单").click()
        segment = segments[0]
        dates = [month + "-01", "2027-07-01" if month == "2027-06" else "2027-08-01"]
        panel = page.get_by_role("heading", name="出勤与合同计算分段").locator("xpath=..")
        expect(panel.get_by_role("row")).to_have_count(2)
        for index, expected in [(0, segment["line_no"]), (1, dates[0]), (2, dates[1]), (4, segment["department_id"]), (5, segment["assignment_id"])]:
            expect(panel.get_by_role("cell").nth(index)).to_have_text(str(expected))
        expect(panel.get_by_role("cell").nth(10)).to_have_text(re.compile(r"9,000\.00"))
        snapshot(page, directory, f"finance-{month}")
        button(page, "薪资账期").click()

    page.get_by_role("row").filter(has_text="2027-07").get_by_role("button", name="查看账期").click()
    expect(page.get_by_role("cell", name=record["other_employee_name"], exact=True)).to_be_visible()
    picker = page.get_by_label("当前法人")
    picker.select_option(str(record["other_company_id"]))
    expect(page.get_by_role("heading", name="账期与最新试算")).to_be_visible()
    for text in (record["employee_name"], record["other_employee_name"], "2027-07", record["july"][0]["digest"]):
        expect(page.locator("#view")).not_to_contain_text(text)
    expect(page.locator("datalist option")).to_have_count(0)
    snapshot(page, directory, "finance-south-company")
    picker.select_option(str(record["company_id"]))
    page.get_by_role("row").filter(has_text="2027-07").get_by_role("button", name="查看账期").click()
    expect(page.get_by_role("cell", name=record["other_employee_name"], exact=True)).to_be_visible()

    button(page, "退出").click()
    login(page, record, record["employee"])
    expect(button(page, "薪资账期")).to_have_count(0)
    expect(page.get_by_label("当前法人").locator("option")).to_have_count(1)
    button(page, "我的工资单").click()
    expect(page.get_by_role("heading", name="已发布工资单")).to_be_visible()
    expect(page.locator("#view")).not_to_contain_text(record["other_employee_name"])
    expect(page.locator("datalist option")).to_have_count(0)
    page.get_by_role("row").filter(has_text="2027-07").get_by_role("button", name="查看工资单").click()
    expect(page.get_by_role("heading", name="2027-07 工资单")).to_be_visible()
    expect(page.get_by_text(record["july"][0]["digest"], exact=True)).to_be_visible()
    expect(page.locator("#view")).not_to_contain_text(record["other_employee_name"])
    salary = page.request.get(f"{origin}/api/companies/{record['company_id']}/payroll/payslips/{record['july'][1][0]['payslip_id']}")
    assert salary.status in (403, 404), salary.status
    snapshot(page, directory, "employee-only-payroll")
    payroll_tab = {"control": '#sections [data-page="payslips"]', "heading": "已发布工资单"}
    visual = os.getenv("V3_TEST_VISUAL")
    if visual and directory and width == WIDTHS[0]:
        options = {"project": "people-suite", "target": page.url, "content": "#view > .panel > h2",
                   "control": payroll_tab["control"], "navigation": payroll_tab, "output": str(directory / "visual"),
                   "storageState": page.context.storage_state()}
        subprocess.run(["node", visual], input=json.dumps(options), text=True, encoding="utf-8", check=True, stdout=subprocess.DEVNULL)
    cold_load = os.getenv("V3_TEST_COLD_LOAD")
    if cold_load and directory and width == WIDTHS[0]:
        options = {"project": "people-suite", "target": page.url, "selector": "#view > .panel > h2",
                   "expectedText": payroll_tab["heading"], "navigation": payroll_tab,
                   "output": str(directory / "cold-load.json"), "storageState": page.context.storage_state()}
        subprocess.run(["node", cold_load], input=json.dumps(options), text=True, encoding="utf-8", check=True)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("origin")
    parser.add_argument("evidence", type=Path, nargs="?")
    parser.add_argument("--stage", choices=("apply", "compare", "skills", "budget", "before-signing", "after-source", "final"), default="final")
    parser.add_argument("--evidence-dir", type=Path)
    parser.add_argument("--chrome")
    parser.add_argument("--screenshot")
    args = parser.parse_args()
    record = json.loads(args.evidence.read_text(encoding="utf-8") if args.evidence else sys.stdin.buffer.read())
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=args.chrome)
        try:
            def open_page(width):
                page = browser.new_page(viewport={"width": width, "height": 900 if width > 400 else 820})
                page.goto(args.origin)
                return page

            if args.stage == "apply":
                page = open_page(record["width"])
                result = apply_for_opening(page, record, args.evidence_dir)
            else:
                for width in WIDTHS:
                    if args.stage == "final":
                        page = open_page(width)
                        check_final(page, args.origin, record, args.evidence_dir, args.screenshot)
                        page.context.close()
                    elif args.stage == "compare":
                        page = open_page(width)
                        compare_opening(page, record, args.evidence_dir)
                        page.context.close()
                    elif args.stage == "skills":
                        page = open_page(width)
                        check_skills(page, args.origin, record, args.evidence_dir)
                        page.context.close()
                    elif args.stage == "budget":
                        page = open_page(width)
                        check_budget(page, args.origin, record, args.evidence_dir, width == WIDTHS[-1])
                        page.context.close()
                    else:
                        signed = args.stage == "after-source"
                        for actor in (("target_manager",) if signed else ("employee", "source_manager", "target_manager")):
                            page = open_page(width)
                            check_pending(page, record, actor, signed, args.evidence_dir)
                            page.context.close()
                result = {"stage": args.stage, "verified_widths": WIDTHS}
            print(json.dumps(result))
        finally:
            browser.close()
