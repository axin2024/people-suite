"""Exercise the organization and recruitment API over HTTP against an isolated database."""

from concurrent.futures import ThreadPoolExecutor
import csv
from datetime import datetime, timedelta, timezone
import http.client
import http.cookiejar
import io
import json
import os
from pathlib import Path
import re
import secrets
import subprocess
import sys
import threading
import time
import urllib.error
import urllib.request
from urllib.parse import urlsplit


class Session:
    def __init__(self, origin):
        self.origin = origin
        self.cookies = http.cookiejar.CookieJar()
        self.client = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(self.cookies)
        )
        self.csrf = None
        self.account_id = None

    def call(self, path, body=None, *, key=None, status=200, invalid_csrf=False):
        headers = {"Accept": "application/json"}
        data = None
        if body is not None:
            data = json.dumps(body).encode("utf-8")
            headers["Content-Type"] = "application/json"
            if self.csrf and not invalid_csrf:
                headers["X-CSRF-Token"] = self.csrf
        if key:
            headers["Idempotency-Key"] = key
        try:
            response = self.client.open(
                urllib.request.Request(self.origin + path, data, headers), timeout=10
            )
        except urllib.error.HTTPError as error:
            response = error
        with response:
            payload = json.load(response)
            expected = (status,) if isinstance(status, int) else status
            assert response.code in expected, (path, response.code, payload)
        if "csrf_token" in payload:
            self.csrf = payload["csrf_token"]
        if path == "/api/login" and "account_id" in payload:
            self.account_id = payload["account_id"]
        return payload

    def post_without_reading_response(self, path, body, key):
        data = json.dumps(body).encode("utf-8")
        url = self.origin + path
        request = urllib.request.Request(url, data, {
            "Content-Type": "application/json", "X-CSRF-Token": self.csrf, "Idempotency-Key": key,
        })
        self.cookies.add_cookie_header(request)
        target = urlsplit(url)
        connection = http.client.HTTPSConnection if target.scheme == "https" else http.client.HTTPConnection
        client = connection(target.hostname, target.port, timeout=10)
        try:
            client.request("POST", target.path, data, dict(request.header_items()))
        finally:
            client.close()

    def download(self, path, filename):
        request = urllib.request.Request(self.origin + path, headers={"Accept": "text/csv"})
        with self.client.open(request, timeout=10) as response:
            assert response.code == 200
            assert response.headers.get_content_type() == "text/csv"
            assert response.headers.get_filename() == filename
            assert "no-store" in response.headers["Cache-Control"]
            stream = io.StringIO(response.read().decode("utf-8-sig"), newline="")
            return list(csv.DictReader(stream))


def check_contract_timeline(origin, credentials, source_company, target_company, evidence):
    from pathlib import Path
    from mobility_workbench import activate, button, WIDTHS
    from playwright.sync_api import expect, sync_playwright

    directory = Path(evidence)
    cases = [
        (source_company, "Harbor Lab", [
            ("C-001 · 第 1 版", "2026-04-01 至 2026-04-25", "2026-04-01 至 2026-05-01"),
            ("C-002 · 第 2 版", "任职结束后未生效", "2026-05-01 至 未约定截止日"),
        ]),
        (target_company, "South Lab", [
            ("C-SOUTH-01 · 第 1 版", "2026-04-25 至 未约定截止日", "2026-04-25 至 未约定截止日"),
        ]),
    ]
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=os.getenv("HCM_CONTRACT_CHROME"))
        for width in WIDTHS:
            page = browser.new_page(viewport={"width": width, "height": 840})
            page.goto(origin)
            for label, key in [("集团代码", "group"), ("邮箱", "email"), ("密码", "password")]:
                page.get_by_label(label, exact=True).fill(credentials[key])
            activate(page, button(page, "登录"), keyboard=True)
            for company, name, contracts in cases:
                page.get_by_label("当前法人").select_option(str(company))
                activate(page, button(page, "任职档案"), keyboard=True)
                row = page.get_by_role("row").filter(has=page.get_by_role("cell", name="EMP-001", exact=True))
                activate(page, row.get_by_role("button", name="查看任职"), keyboard=True)
                timeline = page.get_by_role("heading", name="合同时间线").locator("xpath=..")
                items = timeline.get_by_role("listitem")
                expect(items).to_have_count(len(contracts))
                for item, (heading, effective, signed) in zip(items.all(), contracts):
                    expect(item.get_by_role("heading")).to_have_text(heading)
                    expect(item.locator("dd").nth(0)).to_have_text(name)
                    expect(item.locator("dd").nth(1)).to_have_text(effective)
                    expect(item.locator("dd").nth(2)).to_have_text(signed)
                assert page.evaluate("document.documentElement.scrollWidth <= innerWidth")
                timeline.screenshot(path=directory / f"contract-{company}-{width}.png")
            page.close()
        browser.close()
    print("Contract timeline displayed the signed terms and effective intervals at 1366px and 390px.")


def check_organization_snapshot(origin, credentials, source_company, target_company, evidence):
    from pathlib import Path
    from mobility_workbench import activate, button, WIDTHS
    from playwright.sync_api import expect, sync_playwright

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=os.getenv("HCM_ORGANIZATION_CHROME"))
        for width in WIDTHS:
            page = browser.new_page(viewport={"width": width, "height": 840})
            page.goto(origin)
            for label, key in [("集团代码", "group"), ("邮箱", "email"), ("密码", "password")]:
                page.get_by_label(label, exact=True).fill(credentials[key])
            activate(page, button(page, "登录"), keyboard=True)
            activate(page, button(page, "组织与编制"), keyboard=True)
            picker = page.get_by_label("选中月份", exact=True)
            tree = page.get_by_role("heading", name="法人树").locator("xpath=..")
            openings = page.get_by_role("heading", name="职位空缺").locator("xpath=..")
            picker.fill("2026-03")
            activate(page, button(page, "查看月初快照"), keyboard=True)
            expect(tree.get_by_role("cell", name="Operations", exact=True)).to_have_count(0)
            expect(openings.get_by_text("该日期暂无可见岗位。")).to_be_visible()
            picker.fill("2026-04")
            activate(page, button(page, "查看月初快照"), keyboard=True)
            expect(tree.get_by_role("cell", name="Operations", exact=True)).to_be_visible()
            expect(openings.get_by_text("Coordinator", exact=True)).to_be_visible()
            activate(page, button(page, "South Lab"), keyboard=True)
            expect(page.get_by_label("当前法人")).to_have_value(str(target_company))
            expect(picker).to_have_value("2026-04")
            expect(tree.get_by_role("cell", name="Service", exact=True)).to_be_visible()
            expect(tree.get_by_role("cell", name="Operations", exact=True)).to_have_count(0)
            service = openings.get_by_role("row").filter(has_text="Service coordinator")
            expect(service.get_by_role("cell").nth(1)).to_have_text("1")
            page.get_by_label("查看日期", exact=True).fill("2026-04-25")
            activate(page, button(page, "查询日期"), keyboard=True)
            expect(service.get_by_role("cell").nth(1)).to_have_text("0")
            activate(page, service.get_by_role("button", name="查看岗位"), keyboard=True)
            expect(page.get_by_label("查看日期", exact=True)).to_have_value("2026-04-25")
            activate(page, button(page, "返回组织目录"), keyboard=True)
            expect(service.get_by_role("cell").nth(1)).to_have_text("0")
            assert page.evaluate("document.documentElement.scrollWidth <= innerWidth")
            assert openings.locator(".table").evaluate("table => table.scrollWidth <= table.clientWidth")
            page.screenshot(path=Path(evidence) / f"organization-{width}.png", full_page=True)
            page.get_by_label("当前法人").select_option(str(source_company))
            expect(tree.get_by_role("cell", name="Operations", exact=True)).to_be_visible()
            expect(page.get_by_label("查看日期", exact=True)).to_have_value("2026-04-25")
            page.close()
        browser.close()
    print("Organization and vacancies shared the same month and day across legal entities at 1366px and 390px.")


def check_candidate_schedule(origin, credentials, interview_day, evidence):
    from pathlib import Path
    from mobility_workbench import activate, button, WIDTHS
    from playwright.sync_api import expect, sync_playwright

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=os.getenv("HCM_RECRUITMENT_CHROME"))
        for width in WIDTHS:
            page = browser.new_page(viewport={"width": width, "height": 840}, timezone_id="Asia/Shanghai")
            page.goto(origin)
            for label, key in [("集团代码", "group"), ("邮箱", "email"), ("密码", "password")]:
                page.get_by_label(label, exact=True).fill(credentials[key])
            activate(page, button(page, "登录"), keyboard=True)
            activate(page, button(page, "招聘与录用"), keyboard=True)
            activate(page, button(page, "查看招聘"), keyboard=True)
            activate(page, button(page, "进入申请"), keyboard=True)
            card = page.locator(".candidate-card").filter(has=page.get_by_role("heading", name="Case Fixture", exact=True))
            expect(card.get_by_text("Coordinator", exact=True)).to_be_visible()
            expect(card.get_by_text("已登记", exact=True)).to_be_visible()
            expect(card.get_by_text(re.compile(r"11:30 .*面试 2 室" if width == 390 else r"10:00 .*面试 1 室"))).to_be_visible()
            activate(page, card.get_by_role("button", name="查看档案"), keyboard=True)
            slot = page.get_by_label("面试时间（Asia/Shanghai）", exact=True)
            if width == 1366:
                expect(slot).to_have_value(interview_day + "T10:00")
                slot.fill(interview_day + "T11:30")
                page.get_by_label("地点或会议说明", exact=True).fill("面试 2 室")
                activate(page, button(page, "保存改期"), keyboard=True)
                expect(page.get_by_text("下一场面试已保存。", exact=True)).to_be_visible()
            expect(slot).to_have_value(interview_day + "T11:30")
            activate(page, button(page, "返回候选人列表"), keyboard=True)
            expect(card.get_by_text(re.compile(r"11:30 .*面试 2 室"))).to_be_visible()
            assert page.evaluate("document.documentElement.scrollWidth <= innerWidth")
            card.screenshot(path=Path(evidence) / f"candidate-interview-{width}.png")
            page.close()
        browser.close()
    print("Recruiter rescheduled a candidate by keyboard and checked position, stage and the updated interview from a fresh phone session.")


def check_monthly_roster(origin, credentials, shift, evidence):
    from pathlib import Path
    from mobility_workbench import activate, button, WIDTHS
    from playwright.sync_api import expect, sync_playwright

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=os.getenv("HCM_ROSTER_CHROME"))
        for width in WIDTHS:
            page = browser.new_page(viewport={"width": width, "height": 840}, timezone_id="Asia/Shanghai")
            page.goto(origin)
            for label, key in [("集团代码", "group"), ("邮箱", "email"), ("密码", "password")]:
                page.get_by_label(label, exact=True).fill(credentials[key])
            activate(page, button(page, "登录"), keyboard=True)
            activate(page, button(page, "排班与假勤"), keyboard=True)
            page.get_by_label("工作日", exact=True).fill("2026-04-15")
            activate(page, button(page, "查询工作日"), keyboard=True)
            activate(page, button(page, "查看假勤"), keyboard=True)
            activate(page, button(page, "查看班表月历"), keyboard=True)
            calendar = page.get_by_role("group", name="2026-04 月历")
            expect(calendar.get_by_role("button", name="2026-04-15，1 个班次")).to_be_visible()
            expect(calendar.get_by_role("button", name="2026-04-16，0 个班次")).to_be_visible()
            assert page.evaluate("document.documentElement.scrollWidth <= innerWidth")
            calendar.screenshot(path=Path(evidence) / f"roster-calendar-{width}.png")
            activate(page, button(page, "列表视图"), keyboard=True)
            expect(button(page, "列表视图")).to_have_attribute("aria-pressed", "true")
            shift_link = button(page, f"2026-04-15 班次详情 #{shift}")
            expect(shift_link).to_be_visible()
            page.locator(".roster-list").screenshot(path=Path(evidence) / f"roster-list-{width}.png")
            activate(page, shift_link, keyboard=True)
            expect(page.get_by_role("heading", name=f"班次 {shift}", exact=True)).to_be_visible()
            activate(page, button(page, "返回月度班表"), keyboard=True)
            expect(button(page, "列表视图")).to_have_attribute("aria-pressed", "true")
            activate(page, button(page, "月历视图"), keyboard=True)
            activate(page, calendar.get_by_role("button", name="2026-04-16，0 个班次"), keyboard=True)
            page.get_by_label("班次开始", exact=True).fill("2026-04-16T05:00:00+08:00")
            page.get_by_label("班次结束", exact=True).fill("2026-04-16T08:00:00+08:00")
            activate(page, button(page, "创建班次"), keyboard=True)
            conflict = button(page, f"打开 2026-04-15 的冲突班次 #{shift}")
            expect(conflict).to_be_visible()
            conflict.screenshot(path=Path(evidence) / f"roster-conflict-{width}.png")
            activate(page, conflict, keyboard=True)
            expect(page.get_by_role("heading", name=f"班次 {shift}", exact=True)).to_be_visible()
            activate(page, button(page, "返回当日假勤"), keyboard=True)
            expect(page.get_by_role("heading", name="当日班次", exact=True)).to_be_visible()
            expect(page.get_by_text("2026-04-16", exact=True)).to_be_visible()
            page.close()
        browser.close()
    print("Monthly roster calendar, list, and cross-day conflict navigation passed at desktop and phone widths.")


def create_login(admin, origin, company, credentials, name, role):
    email = f"{name}@example.test"
    account = admin.call(
        "/api/accounts", {"email": email, "display_name": name, "password": credentials["password"]}, status=201
    )["account_id"]
    admin.call(company + "/roles", {"account_id": account, "role": role})
    actor = Session(origin)
    actor.call("/api/session")
    actor.call("/api/login", {**credentials, "email": email})
    return account, actor


PHP = ["php", "-d", "extension=pdo_mysql"] if sys.platform == "win32" else ["php"]


def create_group(group, password):
    subprocess.run(
        [*PHP, "bin/hcm.php", "create-group", group, "HTTP Fixture", "http-admin@example.test", "Admin"],
        input=(password + "\n").encode(),
        check=True,
    )


def verify_group_isolation(origin, credentials, original_company, run_path, payslip_id):
    tenant = credentials["group"] + "-isolated"
    create_group(tenant, credentials["password"])
    outsider = Session(origin)
    outsider.call("/api/session")
    login = outsider.call("/api/login", {**credentials, "group": tenant})
    company_id = outsider.call(
        "/api/companies", {"code": "CN", "name": "Isolated Harbor", "timezone": "Asia/Shanghai", "currency": "CNY"},
        status=201,
    )["company_id"]
    own = f"/api/companies/{company_id}"
    for role in ["payroll_reviewer", "employee"]:
        outsider.call(own + "/roles", {"account_id": login["account_id"], "role": role})
    assert outsider.call(own + "/payroll/my-payslips")["payslips"] == []
    outsider.call(run_path, status=404)
    outsider.call(run_path + "/department-costs.csv", status=404)
    document = original_company + f"/payroll/my-payslips/{payslip_id}"
    outsider.call(document, status=404)
    outsider.call(document + ".csv", status=404)
    costs = "/api/payroll/department-costs"
    date = "?period_start=2026-04-01"
    assert outsider.call(costs + date)["companies"] == []
    assert outsider.download(costs + ".csv" + date, "department-costs.csv") == []


def attendance_and_leave(admin, origin, credentials, company, employment):
    employee_id, employee = create_login(admin, origin, company, credentials, "worker", "employee")
    manager_id, manager = create_login(admin, origin, company, credentials, "manager", "manager")
    _, outsider = create_login(admin, origin, company, credentials, "other-manager", "manager")
    admin.call(employment + "/account", {"account_id": employee_id}, key="employee-link")
    admin.call(
        employment + "/manager", {"account_id": manager_id, "effective_from": "2026-04-10"}, key="manager-link",
    )
    talent = company + "/talent"
    assert employee.call(talent + "/skills/mine")["items"] == []
    certificate = employee.call(talent + "/skills", {"skill":"OPS", "title":"Operating permit", "evidence_ref":"CERT-27",
        "reviewer_id":admin.account_id, "visibility":"private"}, key="skills-add", status=201)
    sid = certificate["evidence_id"]
    assert [r["id"] for r in admin.call(talent + "/skills/review")["items"]] == [sid]
    admin.call(f"{talent}/skills/{sid}/review", {"revision":1,"decision":"verified","verified_until":"2099-12-31","notes":"Verified with issuer"}, key="skills-review")
    employee.call(f"{talent}/skills/{sid}/visibility", {"revision":2,"visibility":"company"}, key="skills-share")
    assert [r["id"] for r in admin.call(talent + "/skills/search?skill=OPS")["items"]] == [sid]
    employee.call(f"{talent}/skills/{sid}/visibility", {"revision":3,"visibility":"private"}, key="skills-hide")
    assert admin.call(talent + "/skills/search?skill=OPS")["items"] == []
    manager.call(talent + "/skills/search?skill=OPS", status=404)
    manager.call(employment, status=404)
    assert employee.call(talent + "/market")["items"] == []
    workforce = company + "/attendance/workforce?workday=2026-04-15"
    employment_id = int(employment.rsplit("/", 1)[1])
    for session, role, is_self in [(admin, "hr", 0), (manager, "manager", 0), (employee, "employee", 1)]:
        people = session.call(workforce)["workforce"]
        assert [(row["id"], row["access_role"], row["is_self"]) for row in people] == [(employment_id, role, is_self)]
        assert session.call(workforce + f"&after={employment_id}")["workforce"] == []
    assert outsider.call(workforce)["workforce"] == []
    assert manager.call(company + "/attendance/workforce?workday=2026-03-31")["workforce"] == []
    night = {
        "workday": "2026-04-15", "starts_at": "2026-04-15T22:00:00+08:00", "ends_at": "2026-04-16T06:00:00+08:00",
    }
    roster = employment + "/shifts"
    assert admin.call(roster, {**night, "workday": "2026-04-16"}, key="wrong-workday", status=422)["error"] == "shift_must_start_on_workday"
    shift = admin.call(roster, night, key="night", status=201)
    assert admin.call(roster, night, key="overlap", status=409)["error"] == "shift_overlap"
    for session, role, first_day in [(admin, "hr", 1), (manager, "manager", 10), (employee, "employee", 1)]:
        month = session.call(roster + "?month=2026-04")
        assert month["month"] == "2026-04"
        assert month["days"] == {f"2026-04-{day:02}": role for day in range(first_day, 31)}
        daily = session.call(roster + "?workday=2026-04-15")["shifts"]
        other_day = session.call(roster + "?workday=2026-04-17")["shifts"]
        assert other_day and month["shifts"] == daily + other_day
        assert [(row["id"], row["version"]) for row in daily] == [(shift["shift_id"], shift["version"])]
    outsider.call(roster + "?month=2026-04", status=404)
    manager.call(roster + "?month=2026-03", status=404)
    admin.call(roster + "?month=2026-13", status=422)
    admin.call(roster + "?month=2026-04&workday=2026-04-15", status=422)
    if evidence := os.getenv("HCM_ROSTER_EVIDENCE"):
        check_monthly_roster(origin, credentials, shift["shift_id"], evidence)
    path = f"{company}/attendance/shifts/{shift['shift_id']}"
    manager.call(path)
    outsider.call(path, status=404)
    employee.call(path)
    employee.call(path + "/resolution", {"state": "worked", "version": 1}, key="forbidden", status=404)
    in_punch = {"source": "GATE-01", "event_ref": "SHIFT-IN", "direction": "in", "punched_at": night["starts_at"]}
    out_punch = {"source": "GATE-01", "event_ref": "SHIFT-OUT", "direction": "out", "punched_at": night["ends_at"]}
    first = admin.call(path + "/punches", in_punch, key="first-in")
    assert admin.call(path + "/punches", {**in_punch, "punched_at": "2026-04-15T14:00:00Z"}, key="retry-in") == first
    assert admin.call(path + "/punches", {**in_punch, "direction": "out"}, key="mutated-in", status=409)["error"] == "punch_event_conflict"
    missing = manager.call(path)
    missing_out = missing["attendance"]
    assert missing_out["state"] == "anomaly" and missing_out["evidence"]["anomalies"] == ["missing_out"]
    assert [(p["event_ref"], p["direction"]) for p in missing["punches"]] == [("SHIFT-IN", "in")]
    assert manager.call(workforce)["workforce"][0]["open_shifts"] == 1
    unresolved = {"state": "worked", "version": missing_out["version"], "decision_ref": "WORKED-01", "explanation": "Normal shift"}
    assert manager.call(path + "/resolution", unresolved, key="resolve-night", status=409)["error"] == "attendance_anomaly_unresolved"
    admin.call(path + "/punches", out_punch, key="first-out")
    ready = manager.call(path)["attendance"]
    assert ready["state"] == "ready" and ready["worked_minutes"] == 480
    approved = manager.call(path + "/resolution", {**unresolved, "version": ready["version"]}, key="resolve-night")
    assert approved["state"] == "worked" and approved["worked_minutes"] == 480
    assert admin.call(company + "/attendance/watermark")["watermark"] == approved["watermark"]
    assert len(manager.call(roster + "?workday=2026-04-15")["shifts"]) == 1
    assert manager.call(roster + "?workday=2026-04-16")["shifts"] == []
    assert manager.call(workforce)["workforce"][0]["open_shifts"] == 0

    imports = company + "/attendance/imports"
    roster_import = {
        "kind": "roster",
        "rows": [
            {"row_ref": "one", "employment_id": int(employment.rsplit("/", 1)[1]),
             "workday": "2026-04-23", "starts_at": "2026-04-23T09:00:00+08:00", "ends_at": "2026-04-23T17:00:00+08:00"},
            {"row_ref": "two", "employment_id": int(employment.rsplit("/", 1)[1]), **night},
            {"row_ref": "three", "employment_id": int(employment.rsplit("/", 1)[1]), **night},
        ],
    }
    import_id = admin.call(imports, roster_import, key="roster-import", status=201)["import_id"]
    assert admin.call(imports, roster_import, key="roster-import", status=201)["import_id"] == import_id
    import_path = f"{imports}/{import_id}"
    assert [row["id"] for row in admin.call(imports)["batches"]] == [import_id]
    assert admin.call(imports + f"?after={import_id}")["batches"] == []
    manager.call(imports, status=404)
    _, other_hr = create_login(admin, origin, company, credentials, "other-hr", "hr")
    assert other_hr.call(imports)["batches"] == []
    other_hr.call(import_path, status=404)
    retry_path = import_path + "/retry"
    assert admin.call(import_path)["counts"] == {"pending": 3, "succeeded": 0, "failed": 0}
    assert admin.call(import_path + "/run", {"limit": 1})["counts"] == {"pending": 2, "succeeded": 1, "failed": 0}
    pending = admin.call(retry_path, {"line_nos": [2]}, key="pending-roster")
    assert pending["results"] == [{"line_no": 2, "state": "rejected", "reason": "pending"}]
    resumed = admin.call(import_path + "/run", {})
    assert resumed["counts"] == {"pending": 0, "succeeded": 1, "failed": 2}
    assert resumed["rows"][1]["outcome"]["error"] == "shift_overlap"
    other_hr.call(retry_path, {"line_nos": [2]}, key="not-owner", status=404)
    outsider.call(retry_path, {"line_nos": [2]}, key="other-manager-retry", status=404)
    admin.call(retry_path, {"line_nos": [2, 2]}, key="duplicate-roster-lines", status=422)
    selection = {"line_nos": [2, 1, 9]}
    receipt = admin.call(retry_path, selection, key="retry-line-two")
    assert receipt["import_id"] == import_id and receipt["line_nos"] == [1, 2, 9]
    assert receipt["results"] == [
        {"line_no": 1, "state": "rejected", "reason": "succeeded"},
        {"line_no": 2, "state": "failed", "outcome": resumed["rows"][1]["outcome"]},
        {"line_no": 9, "state": "rejected", "reason": "line_not_found"},
    ]
    assert admin.call(retry_path, {"line_nos": [9, 2, 1]}, key="retry-line-two") == receipt
    assert admin.call(retry_path, {"line_nos": [3]}, key="retry-line-two", status=409)["error"] == "request_key_conflict"
    assert [row["attempts"] for row in admin.call(import_path)["rows"]] == [1, 2, 1]
    retried = admin.call(import_path + "/run", {"retry_failed": True})
    assert [row["attempts"] for row in retried["rows"]] == [1, 3, 2]
    imported_shift = resumed["rows"][0]["outcome"]["shift_id"]
    punches_import = {"kind": "punches", "rows": [
        {"row_ref": "in", "shift_id": imported_shift, "source": "GATE-01", "event_ref": "DAY-IN",
         "direction": "in", "punched_at": "2026-04-23T09:00:00+08:00"},
        {"row_ref": "out", "shift_id": imported_shift, "source": "GATE-01", "event_ref": "DAY-OUT",
         "direction": "out", "punched_at": "2026-04-23T17:00:00+08:00"},
    ]}
    punches_id = admin.call(imports, punches_import, key="punches-import", status=201)["import_id"]
    assert admin.call(f"{imports}/{punches_id}/run", {})["counts"]["succeeded"] == 2
    assert manager.call(f"{company}/attendance/shifts/{imported_shift}")["attendance"]["worked_minutes"] == 480

    leave = employment + "/leave"
    balance = {"kind": "annual", "year": 2026, "minutes": 480, "decision_ref": "INITIAL-ANNUAL"}
    assert admin.call(leave + "/grants", balance, key="grant-leave")["available_minutes"] == 480
    other_session = Session(origin)
    other_session.call("/api/session")
    other_session.call("/api/login", {**credentials, "email": "worker@example.test"})
    barrier = threading.Barrier(2)

    def try_leave(session, index):
        application = {
            "kind": "annual", "workday": f"2026-04-{20 + index}", "minutes": 480,
            "reason": "Personal leave", "reference": f"LEAVE-{index}",
        }
        barrier.wait(timeout=5)
        return session.call(leave, application, key=f"leave-{index}", status=(201, 409))

    with ThreadPoolExecutor(max_workers=2) as pool:
        attempts = [pool.submit(try_leave, actor, index) for index, actor in enumerate((employee, other_session))]
        results = [future.result(timeout=15) for future in attempts]
    pending, failure = sorted(results, key=lambda result: "error" in result)
    assert pending["state"] == "pending" and failure["error"] == "leave_balance_insufficient"
    request = f"{leave}/{pending['leave_id']}"
    pending_people = manager.call(company + f"/attendance/workforce?workday={pending['workday']}")["workforce"]
    assert pending_people[0]["pending_leave"] == 1
    assert employee.call(leave + "?workday=2026-04-20")["balances"][0]["available_minutes"] == 0
    outsider.call(request, status=404)
    employee.call(request + "/approve", {"version": 1, "decision_ref": "NO-SELF"}, key="self-approve", status=404)
    approved_leave = manager.call(request + "/approve", {"version": 1, "decision_ref": "APPROVED-01"}, key="approve-leave")
    assert approved_leave["used_change"] == 480 and approved_leave["reserved_change"] == -480
    employee.call(request + "/cancel", {"version": 2, "decision_ref": "NO-CANCEL"}, key="self-cancel", status=403)
    cancelled = manager.call(request + "/cancel", {"version": 2, "decision_ref": "CANCEL-01"}, key="cancel-leave")
    assert cancelled["used_change"] == -480
    denied = employee.call(
        leave, {"kind": "annual", "workday": "2026-04-22", "minutes": 480, "reason": "Extra request", "reference": "LEAVE-3"},
        key="leave-3", status=201,
    )
    manager.call(f"{leave}/{denied['leave_id']}/deny", {"version": 1, "decision_ref": "DENY-01"}, key="deny-leave")
    assert manager.call(leave + "?workday=2026-04-20")["balances"] == []
    assert employee.call(leave + "?workday=2026-04-20")["balances"][0]["available_minutes"] == 480
    assert [row["action"] for row in employee.call(request)["ledger"]] == ["reserve", "approve", "cancel"]
    return manager, employee, imported_shift


def payroll_trial(admin, origin, credentials, company, employment, department_id, finance, actors):
    manager, employee, imported_shift = actors
    maker_id, maker = create_login(admin, origin, company, credentials, "payroll-maker", "payroll_maker")
    reviewer_id, reviewer = create_login(admin, origin, company, credentials, "payroll-reviewer", "payroll_reviewer")
    payroll = company + "/payroll"
    rule_input = {"rule_ref": "BASE-30", "title": "30 day demo", "proration_basis": "fixed_30"}
    reviewer.call(payroll + "/rules", rule_input, key="blocked-rule", status=404)
    rule = maker.call(payroll + "/rules", rule_input, key="demo-rule", status=201)["rule_id"]
    assert reviewer.call(payroll + "/rules")["rules"][0]["id"] == rule
    assert reviewer.call(payroll + f"/rules?after={rule}")["rules"] == []
    manager.call(payroll + "/rules", status=404)
    period = {"period_start": "2026-04-01"}
    run = maker.call(payroll + "/runs", period, key="april-run", status=201)
    run_path = f"{payroll}/runs/{run['run_id']}"
    assert reviewer.call(payroll + "/runs")["runs"][0]["state"] == "draft"
    manager.call(payroll + "/runs", status=404)
    manager.call(run_path, status=404)

    cut = maker.call(company + "/attendance/watermark")["watermark"]
    trial = {"version": run["version"], "rule_id": rule, "attendance_watermark": cut}
    first = maker.call(run_path + "/trial", trial, key="blocked-trial")
    missing = reviewer.call(run_path)["payslips"][0]
    assert first["blocked_count"] == 1 and missing["facts"]["blocking_reason"] == "attendance_certificate_missing"
    assert missing["net_minor"] is None
    blocked_submission = {"version": first["version"], "decision_ref": "SUBMIT-1", "notes": "Review fixture"}
    assert maker.call(run_path + "/submit", blocked_submission, key="submit-blocked", status=409)["error"] == "payroll_trial_blocked"

    certification = {
        "starts_on": "2026-04-01", "ends_before": "2026-05-01", "expected_shifts": 2,
        "decision_ref": "APRIL-ATTENDANCE", "notes": "Roster and cutoff checked against fixture calendar",
    }
    certify_path = employment + "/attendance-certifications"
    assert admin.call(certify_path)["certifications"] == []
    manager.call(certify_path, status=404)
    incomplete = admin.call(certify_path, certification, key="cert", status=409)
    assert incomplete["error"] == "attendance_period_incomplete" and incomplete["details"]["blocking_count"] == 1
    shift_path = f"{company}/attendance/shifts/{imported_shift}"
    arrived = manager.call(shift_path)["attendance"]
    manager.call(
        shift_path + "/resolution",
        {"version": arrived["version"], "state": "worked", "decision_ref": "WORKED-02", "explanation": "Recorded normal hours"},
        key="confirm-import",
    )
    certified = admin.call(certify_path, certification, key="cert", status=201)
    assert certified["worked_minutes"] == 960
    history = admin.call(certify_path)["certifications"]
    assert [(row["id"], row["decision_ref"], row["watermark"]) for row in history] == [
        (certified["certification_id"], "APRIL-ATTENDANCE", certified["watermark"]),
    ]
    assert admin.call(certify_path + f"?after={certified['certification_id']}")["certifications"] == []
    second_input = {**trial, "version": first["version"], "attendance_watermark": certified["watermark"]}
    second = maker.call(run_path + "/trial", second_input, key="valid-trial")
    assert maker.call(run_path + "/trial", second_input, key="valid-trial") == second
    assert second["eligible_count"] == 1 and second["blocked_count"] == 0 and second["gross_minor"] == 900000
    payslips = reviewer.call(run_path)["payslips"]
    payslip_path = f"{payroll}/payslips/{payslips[0]['id']}"
    employee.call(payslip_path, status=404)
    manager.call(payslip_path, status=404)
    detail = reviewer.call(payslip_path)
    assert detail["payslip"]["net_minor"] == 900000
    assert detail["payslip"]["attendance_certification_id"] == certified["certification_id"]
    assert [(row["department_id"], row["base_minor"], row["facts"]["days"]) for row in detail["segments"]] == [
        (department_id, 450000, 15), (finance, 450000, 15),
    ]
    cost_path = run_path + "/department-costs"
    manager.call(cost_path, status=404)
    employee.call(cost_path, status=404)
    preview = reviewer.call(cost_path)
    assert preview["run_state"] == "calculated" and preview["total_cost_minor"] == second["total_cost_minor"]
    assert [(row["department_id"], row["total_cost_minor"]) for row in preview["departments"]] == [
        (department_id, 450000), (finance, 450000),
    ]
    group_costs = "/api/payroll/department-costs?period_start=2026-04-01"
    assert reviewer.call(group_costs)["companies"] == []
    manager.call(group_costs, status=404)

    stale_shift = admin.call(
        employment + "/shifts",
        {"workday": "2026-04-24", "starts_at": "2026-04-24T09:00:00+08:00", "ends_at": "2026-04-24T17:00:00+08:00"},
        key="late-schedule", status=201,
    )
    stale_input = {**trial, "version": second["version"], "attendance_watermark": stale_shift["watermark"]}
    third = maker.call(run_path + "/trial", stale_input, key="stale-cert-trial")
    assert third["blocked_count"] == 1
    assert reviewer.call(run_path)["payslips"][0]["facts"]["blocking_reason"] == "attendance_certificate_stale"
    assert reviewer.call(payslip_path) == detail

    admin.call(
        f"{company}/attendance/shifts/{stale_shift['shift_id']}/resolution",
        {"version": 1, "state": "cancelled", "decision_ref": "REMOVE-ERRONEOUS-SHIFT", "explanation": "Duplicate roster source"},
        key="cancel-roster-row",
    )
    renewed = admin.call(certify_path, {**certification, "decision_ref": "APRIL-ATTENDANCE-2"}, key="recert", status=201)
    fourth = maker.call(
        run_path + "/trial", {**trial, "version": third["version"], "attendance_watermark": renewed["watermark"]},
        key="closing-trial",
    )
    assert fourth["gross_minor"] == 900000 and fourth["blocked_count"] == 0
    assert employee.call(payroll + "/my-payslips")["payslips"] == []
    author = {"version": fourth["version"], "decision_ref": "SUBMIT-2", "notes": "Confirm inputs"}
    reviewer.call(run_path + "/submit", author, key="reviewer-submit", status=404)
    submitted = maker.call(run_path + "/submit", author, key="submit")
    admin.call(company + "/roles", {"account_id": maker_id, "role": "payroll_reviewer"})
    close = {"version": submitted["version"], "decision_ref": "CLOSE-1", "notes": "Checked against attendance and contract"}
    assert maker.call(run_path + "/close", close, key="self-close", status=403)["error"] == "payroll_reviewer_must_differ"
    delegate_id, delegate = create_login(admin, origin, company, credentials, "payroll-delegate", "payroll_reviewer")
    candidates = run_path + "/delegation-candidates"
    assign = run_path + "/delegate"
    revoke = run_path + "/revoke-delegation"
    assert reviewer.call(candidates)["reviewers"] == [{"id": delegate_id, "display_name": "payroll-delegate"}]
    assert reviewer.call(candidates + f"?after={delegate_id}")["reviewers"] == []
    maker.call(candidates, status=403)
    manager.call(candidates, status=404)
    employee.call(candidates, status=404)
    assignment = {"version": submitted["version"], "delegate_id": delegate_id, "hours": 2, "notes": "Independent review cover"}
    assert reviewer.call(assign, {**assignment, "delegate_id": maker_id}, key="delegate-to-maker", status=403)["error"] == "payroll_reviewer_must_differ"
    assert reviewer.call(assign, {**assignment, "delegate_id": reviewer_id}, key="delegate-to-self", status=422)["error"] == "payroll_delegate_must_differ"
    assert reviewer.call(assign, {**assignment, "delegate_id": manager.account_id}, key="delegate-to-manager", status=404)["error"] == "payroll_reviewer_not_found"
    first = reviewer.call(assign, assignment, key="delegate-first")
    assert reviewer.call(assign, assignment, key="delegate-first") == first
    assert delegate.call(run_path)["delegation"]["id"] == first["delegation_id"]
    assert reviewer.call(assign, assignment, key="delegate-stale", status=409)["error"] == "payroll_delegation_conflict"
    revoke_input = {**assignment, "previous_delegation_id": first["delegation_id"], "notes": "Cover reassigned"}
    assert delegate.call(revoke, revoke_input, key="revoke-wrong-person", status=403)["error"] == "payroll_delegation_grantor_required"
    assert reviewer.call(revoke, revoke_input, key="revoke-first")["state"] == "revoked"
    old_return = {**close, "decision_ref": "RETURN-1", "delegation_id": first["delegation_id"]}
    assert delegate.call(run_path + "/return", old_return, key="revoked-return", status=409)["error"] == "payroll_delegation_conflict"
    second = reviewer.call(assign, assignment, key="delegate-second")
    assert second["delegation_id"] != first["delegation_id"]
    assert delegate.call(run_path + "/return", old_return, key="superseded-return", status=409)["error"] == "payroll_delegation_conflict"
    return_payload = {**old_return, "delegation_id": second["delegation_id"]}
    assert reviewer.call(run_path + "/return", return_payload, key="wrong-operator-return", status=403)["error"] == "payroll_delegate_required"
    returned = delegate.call(run_path + "/return", return_payload, key="return")
    assert returned["state"] == "calculated" and returned["granted_by"] == reviewer_id
    assert delegate.call(run_path + "/return", return_payload, key="return") == returned
    submitted = maker.call(run_path + "/submit", {**author, "version": returned["version"], "decision_ref": "SUBMIT-3"}, key="submit-again")
    close = {**close, "version": submitted["version"]}
    assert delegate.call(run_path + "/close", {**close, "delegation_id": second["delegation_id"]}, key="wrong-version-close", status=409)["error"] == "payroll_delegation_conflict"
    third_assignment = reviewer.call(assign, {**assignment, "version": submitted["version"]}, key="delegate-third")
    close = {**close, "delegation_id": third_assignment["delegation_id"]}
    closed = delegate.call(run_path + "/close", close, key="close")
    assert closed["state"] == "closed" and len(closed["digest"]) == 64
    assert delegate.call(run_path + "/close", close, key="close") == closed
    reviews = {event["action"]: event for event in reviewer.call(run_path)["review_events"]}
    assert reviews["return"]["actor_id"] == reviews["close"]["actor_id"] == delegate_id
    assert reviews["return"]["granted_by"] == reviews["close"]["granted_by"] == reviewer_id
    assert reviews["return"]["delegation_id"] == second["delegation_id"]
    assert reviews["close"]["delegation_id"] == third_assignment["delegation_id"]
    assert reviewer.call(run_path)["closure"]["closed_by"] == delegate_id
    assert reviewer.call(run_path + "/verify-closure") == {"run_id": run["run_id"], "digest": closed["digest"], "valid": True}
    assert employee.call(payroll + "/my-payslips")["payslips"] == []
    assert maker.call(run_path + "/trial", {**trial, "version": closed["version"]}, key="retry-closed", status=409)["error"] == "payroll_run_conflict"

    published = reviewer.call(
        run_path + "/publish", {"version": closed["version"], "decision_ref": "PUBLISH-1", "notes": "Publish approved salary"},
        key="publish",
    )
    assert published["state"] == "published" and published["digest"] == closed["digest"]
    final = employee.call(payroll + "/my-payslips")["payslips"]
    assert len(final) == 1 and final[0]["net_minor"] == 900000 and final[0]["digest"] == closed["digest"]
    employee_view = f"{payroll}/my-payslips/{final[0]['id']}"
    assert employee.call(employee_view)["payslip"]["net_minor"] == 900000
    archived = reviewer.call(group_costs)
    assert archived["companies"] == [reviewer.call(cost_path)]
    assert archived["companies"][0]["digest"] == closed["digest"]
    assert archived["totals_by_currency"] == [{
        "currency": "CNY", "company_count": 1, "base_cost_minor": 900000, "adjustment_minor": 0, "total_cost_minor": 900000,
    }]
    group_csv = reviewer.download(group_costs.replace("?", ".csv?"), "department-costs.csv")
    assert [(row["entry_type"], row["total_cost_minor"]) for row in group_csv] == [
        ("company", "900000"), ("department", "450000"), ("department", "450000"), ("currency", "900000"),
    ]
    salary_csv = employee.download(employee_view + ".csv", f"payslip-{final[0]['id']}.csv")
    assert salary_csv[0]["digest"] == closed["digest"] and salary_csv[0]["payable_minor"] == "900000"
    assert [row["gross_minor"] for row in salary_csv[1:]] == ["450000", "450000"]
    reviewer.download(payslip_path + ".csv", f"payslip-{payslips[0]['id']}.csv")
    manager.call(payslip_path + ".csv", status=404)
    manager.call(cost_path + ".csv", status=404)
    manager.call(employee_view, status=404)
    _, other_employee = create_login(admin, origin, company, credentials, "other-employee", "employee")
    assert other_employee.call(payroll + "/my-payslips")["payslips"] == []
    other_employee.call(employee_view, status=404)
    other_employee.call(employee_view + ".csv", status=404)
    return maker, reviewer, employee, other_employee, run_path, final[0]["id"], closed["digest"]


def check_retro_preview(reviewer, company, directory):
    from mobility_workbench import activate, button, WIDTHS
    from playwright.sync_api import expect, sync_playwright

    output = Path(directory)
    output.mkdir(parents=True, exist_ok=True)
    cookies = [
        {"name": cookie.name, "value": cookie.value, "domain": cookie.domain, "path": cookie.path}
        for cookie in reviewer.cookies
    ]
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=os.getenv("HCM_PAYROLL_CHROME"))
        for width in WIDTHS:
            context = browser.new_context(viewport={"width": width, "height": 850})
            context.add_cookies(cookies)
            page = context.new_page()
            page.goto(reviewer.origin)
            page.get_by_label("当前法人").select_option(company.rsplit("/", 1)[-1])
            activate(page, button(page, "薪资账期"), keyboard=True)
            for month, count, difference in (("2026-05", "1", "¥300.00"), ("2026-04", "0", "¥0.00")):
                row = page.get_by_role("row").filter(has_text=month)
                activate(page, row.get_by_role("button", name="查看账期"), keyboard=True)
                expect(page.get_by_text(month + " 薪资账期", exact=True)).to_be_visible()
                count_value = page.get_by_text("补差涉及人数", exact=True).locator("xpath=following-sibling::dd[1]")
                diff_value = page.get_by_text("净补差", exact=True).locator("xpath=following-sibling::dd[1]")
                expect(count_value).to_have_text(count)
                expect(diff_value).to_have_text(difference)
                close = button(page, "确认封账")
                if month == "2026-05":
                    expect(close).to_be_visible()
                    assert count_value.evaluate("(value, action) => Boolean(value.compareDocumentPosition(action) & Node.DOCUMENT_POSITION_FOLLOWING)", close.element_handle())
                    page.screenshot(path=output / f"retro-before-close-{width}.png", full_page=True)
                else:
                    expect(close).to_have_count(0)
                activate(page, button(page, "返回账期列表"), keyboard=True)
            context.close()
        browser.close()
    print("Payroll reviewer confirmed one affected person and ¥300.00 before closure, and zero for April, at 1366 and 390 px.")


def retro_trial(company, original, department_id):
    maker, reviewer, employee, other_employee, april_path, original_id, original_digest = original
    payroll = company + "/payroll"
    employee_path = payroll + "/my-payslips"
    april_slip_path = f"{employee_path}/{original_id}"
    april_slip = employee.call(april_slip_path)
    rule = maker.call(
        payroll + "/rules", {"rule_ref": "ACTUAL-DAYS", "title": "Calendar days", "proration_basis": "actual_days"},
        key="calendar-rule", status=201,
    )["rule_id"]
    run = maker.call(payroll + "/runs", {"period_start": "2026-05-01"}, key="may-run", status=201)
    may_path = f"{payroll}/runs/{run['run_id']}"
    cut = maker.call(company + "/attendance/watermark")["watermark"]
    trial_input = {"version": run["version"], "rule_id": rule, "attendance_watermark": cut}
    empty = maker.call(may_path + "/trial", trial_input, key="may-empty-trial")
    assert empty["eligible_count"] == 0 and empty["payable_minor"] == 0 and empty["adjustment_employee_count"] == 0

    adjustment = {
        "original_payslip_id": original_id, "original_line_no": 1, "decision_ref": "APRIL-RATE-CORRECTION",
        "corrected_monthly_minor": 960000, "notes": "Approved revision for first April assignment",
    }
    adjustment_path = may_path + "/adjustments"
    reviewer.call(adjustment_path, adjustment, key="reviewer-retro", status=404)
    maker.call(adjustment_path, {**adjustment, "original_line_no": 3}, key="wrong-line", status=404)
    maker.post_without_reading_response(adjustment_path, adjustment, "may-retro")
    for _ in range(20):
        persisted = reviewer.call(adjustment_path)["adjustments"]
        if persisted:
            break
        time.sleep(0.1)
    saved, = persisted
    change = maker.call(adjustment_path, adjustment, key="may-retro", status=201)
    assert saved["id"] == change["id"] and saved["gross_delta_minor"] == 30000 and saved["notes"] == adjustment["notes"]
    assert reviewer.call(adjustment_path + f"?after={change['id']}")["adjustments"] == []
    assert change == maker.call(adjustment_path, adjustment, key="may-retro", status=201)
    assert change == maker.call(adjustment_path, adjustment, key="may-retro-retry", status=201)
    assert change["original_minor"] == 450000 and change["recalculated_minor"] == 480000
    assert change["original_gross_minor"] == 900000 and change["recalculated_gross_minor"] == 930000
    assert change["payable_delta_minor"] == 30000 and change["department_id"] == department_id
    assert maker.call(
        adjustment_path, {**adjustment, "corrected_monthly_minor": 970000}, key="may-retro-conflict", status=409,
    )["error"] == "payroll_adjustment_decision_conflict"
    assert maker.call(
        adjustment_path, {**adjustment, "decision_ref": "STALE-REVISION"}, key="may-retro-baseline", status=409,
    )["error"] == "payroll_adjustment_baseline_changed"

    review_input = {"version": empty["version"], "decision_ref": "MAY-SEND", "notes": "Check supplementary payroll"}
    assert maker.call(
        may_path + "/submit", review_input, key="may-submit", status=409,
    )["error"] == "payroll_adjustments_require_new_trial"
    trial = maker.call(may_path + "/trial", {**trial_input, "version": empty["version"]}, key="may-ready-trial")
    assert trial["eligible_count"] == 1 and trial["gross_minor"] == 0 and trial["blocked_count"] == 0
    assert trial["gross_adjustment_minor"] == trial["payable_minor"] == trial["total_cost_minor"] == 30000
    summary = reviewer.call(may_path)
    assert summary["trial"]["payable_minor"] == 30000 and summary["trial"]["adjustment_employee_count"] == 1
    assert len(summary["payslips"]) == 1
    new_id = summary["payslips"][0]["id"]
    may_slip_path = f"{employee_path}/{new_id}"
    employee.call(may_slip_path, status=404)
    submitted = maker.call(may_path + "/submit", {**review_input, "version": trial["version"]}, key="may-submit")
    if evidence := os.getenv("HCM_PAYROLL_EVIDENCE"):
        check_retro_preview(reviewer, company, evidence)
    closed = reviewer.call(may_path + "/close", {**review_input, "version": submitted["version"], "decision_ref": "MAY-CLOSE"}, key="may-close")
    assert reviewer.call(may_path + "/verify-closure")["valid"]
    reviewer.call(may_path + "/publish", {**review_input, "version": closed["version"], "decision_ref": "MAY-PUBLISH"}, key="may-publish")
    assert change == maker.call(adjustment_path, adjustment, key="may-retro-after-close", status=201)
    assert employee.call(april_slip_path) == april_slip
    assert reviewer.call(april_path + "/verify-closure")["digest"] == original_digest
    assert reviewer.call(april_path + "/verify-closure")["valid"]
    other_employee.call(may_slip_path, status=404)
    assert [slip["payable_minor"] for slip in employee.call(employee_path)["payslips"]] == [900000, 30000]
    released = employee.call(may_slip_path)
    assert released["payslip"]["payable_minor"] == 30000 and released["segments"] == []
    line, = released["adjustments"]
    assert line["id"] == change["id"] and line["original_payslip_id"] == original_id
    assert line["department_id"] == department_id and line["payable_delta_minor"] == 30000
    assert "recorded_by" not in line and "notes" not in line["facts"]
    may_cost = reviewer.call(may_path + "/department-costs")
    entry, = may_cost["departments"]
    assert entry["department_id"] == department_id and entry["adjustment_count"] == 1
    assert may_cost["base_cost_minor"] == 0 and may_cost["total_cost_minor"] == entry["adjustment_minor"] == 30000
    adjustment_csv = reviewer.download(may_path + "/department-costs.csv", "department-costs.csv")
    assert adjustment_csv[1]["department_id"] == str(department_id) and adjustment_csv[1]["adjustment_minor"] == "30000"
    salary_csv = employee.download(may_slip_path + ".csv", f"payslip-{new_id}.csv")
    assert salary_csv[1]["entry_type"] == "adjustment" and salary_csv[1]["decision_ref"] == adjustment["decision_ref"]
    assert salary_csv[1]["original_payslip_id"] == str(original_id) and salary_csv[1]["payable_minor"] == "30000"
    april_cost = reviewer.call(april_path + "/department-costs")
    assert april_cost["total_cost_minor"] == 900000 and april_cost["adjustment_minor"] == 0


def payslip_inquiries(company, original, manager, receiving, target):
    _, reviewer, employee, other_employee, april_path, payslip_id, digest = original
    payroll = company + "/payroll"
    payslip = f"{payroll}/my-payslips/{payslip_id}"
    path = payslip + "/inquiries"
    before = employee.call(payslip)
    question = {"reference": "APRIL-SPLIT", "category": "base_pay", "question": "=1+1\nWhy does April show two lines?"}
    assert employee.call(path)["inquiries"] == []
    other_employee.call(path, question, key="other-question", status=404)
    inquiry = employee.call(path, question, key="april-question", status=201)
    assert employee.call(path, question, key="april-question", status=201) == inquiry
    assert employee.call(path, question, key="april-question-retry", status=201) == inquiry
    assert employee.call(path, {**question, "question": "Changed"}, key="conflicting-question", status=409)["error"] == "inquiry_reference_conflict"
    assert inquiry["state"] == "open" and inquiry["version"] == 1
    inquiry_path = f"{payroll}/inquiries/{inquiry['inquiry_id']}"
    manager.call(payroll + "/inquiries", status=404)
    assert receiving.call(target + "/payroll/inquiries")["inquiries"] == []
    other_employee.call(path, status=404)
    other_employee.call(inquiry_path + "/acknowledge", {"version": 1}, key="other-ack", status=404)
    employee.call(inquiry_path + "/acknowledge", {"version": 1}, key="early-ack", status=409)
    pending, = reviewer.call(payroll + "/inquiries?state=open")["inquiries"]
    assert pending["id"] == inquiry["inquiry_id"] and pending["question"] == question["question"]
    assert reviewer.call(inquiry_path) == pending
    manager.call(inquiry_path, status=404)
    receiving.call(target + f"/payroll/inquiries/{inquiry['inquiry_id']}", status=404)
    response = {"version": 1, "decision_ref": "APRIL-RECONCILED", "answer": "The appointment changed on April 16. Each department covers 15 days."}
    foreign_path = target + f"/payroll/inquiries/{inquiry['inquiry_id']}/answer"
    assert receiving.call(foreign_path, response, key="foreign-inquiry", status=404)["error"] == "payslip_inquiry_not_found"
    manager.call(inquiry_path + "/answer", response, key="manager-answer", status=404)
    answer = reviewer.call(inquiry_path + "/answer", response, key="review-answer")
    assert reviewer.call(inquiry_path + "/answer", response, key="review-answer") == answer
    assert reviewer.call(inquiry_path + "/answer", response, key="different-answer", status=409)["error"] == "payslip_inquiry_conflict"
    detail, = employee.call(path)["inquiries"]
    assert detail["answer"] == response["answer"] and detail["version"] == 2
    assert "answered_by" not in detail
    acknowledgement = {"version": answer["version"]}
    closed = employee.call(inquiry_path + "/acknowledge", acknowledgement, key="acknowledged")
    assert employee.call(inquiry_path + "/acknowledge", acknowledgement, key="acknowledged") == closed
    assert closed["state"] == "acknowledged" and closed["version"] == 3
    assert reviewer.call(payroll + "/inquiries?state=open")["inquiries"] == []
    assert reviewer.call(payroll + "/inquiries?state=acknowledged")["inquiries"][0]["acknowledged_at"]
    review_csv, = reviewer.download(payroll + "/inquiries.csv?state=acknowledged", "payslip-inquiries.csv")
    assert review_csv["state"] == "acknowledged" and review_csv["question"] == "'" + question["question"]
    employee_csv, = employee.download(path + ".csv", "payslip-inquiries.csv")
    assert employee_csv["answer"] == response["answer"] and "answered_by" not in employee_csv
    manager.call(payroll + "/inquiries.csv", status=404)
    other_employee.call(path + ".csv", status=404)
    assert employee.call(payslip) == before
    verified = reviewer.call(april_path + "/verify-closure")
    assert verified["valid"] and verified["digest"] == digest


def performance_cycle(admin, origin, company, credentials, employment_path, payroll_actors, attendance_actors):
    manager, employee, _ = attendance_actors
    _, payroll_reviewer, _, other_employee, payroll_path, _, _ = payroll_actors
    successor_id, successor = create_login(admin, origin, company, credentials, "successor-manager", "manager")
    cycles = company + "/performance/cycles"
    spec = {"reference": "APRIL-REVIEW", "title": "April operations goals", "starts_on": "2026-04-01", "ends_before": "2026-05-01"}
    created = admin.call(cycles, spec, key="april-performance", status=201)
    assert admin.call(cycles, spec, key="april-performance", status=201) == created
    path = f"{cycles}/{created['cycle_id']}"
    assert employee.call(cycles)["cycles"] == []
    employee.call(path, status=404)
    payroll_reviewer.call(cycles, status=404)
    membership = {"employment_id": int(employment_path.rsplit("/", 1)[1]), "scope_on": "2026-04-16"}
    bad_day = {**membership, "scope_on": "2026-05-01"}
    assert admin.call(path + "/participants", bad_day, key="wrong-scope-day", status=422)["error"] == "performance_scope_date_outside_cycle"
    enrolled = admin.call(path + "/participants", membership, key="review-enrollment", status=201)
    assert admin.call(path + "/participants", membership, key="review-enrollment", status=201) == enrolled
    assert [cycle["id"] for cycle in employee.call(cycles)["cycles"]] == [created["cycle_id"]]
    assert other_employee.call(cycles)["cycles"] == []
    assert len(manager.call(path)["participants"]) == 1
    person = f"{path}/participants/{enrolled['participant_id']}"
    other_employee.call(person, status=404)
    successor.call(person, status=404)
    assert employee.call(person)["actions"] == ["goals"]
    assert manager.call(person)["actions"] == ["goals"]
    assert admin.call(person)["actions"] == []
    goals = [
        {"code": "SERVICE", "title": "Service quality", "target": "Acknowledge 95% of work orders in the SLA", "weight_bps": 6000},
        {"code": "TRAINING", "title": "Skills transfer", "target": "Complete two training sessions", "weight_bps": 4000},
    ]
    phase = {"version": created["version"], "decision_ref": "START-APRIL-EVALUATION"}
    blocked = admin.call(path + "/advance", phase, key="evaluate-unready", status=409)
    assert blocked["error"] == "performance_cycle_incomplete" and blocked["details"]["pending"] == 1
    invalid = employee.call(person + "/goals", {"version": 1, "goals": goals[:1]}, key="bad-weights", status=422)
    assert invalid["error"] == "performance_goal_weights_must_total_10000"
    goals_update = {"version": 1, "goals": goals}
    saved = employee.call(person + "/goals", goals_update, key="employee-goals")
    assert employee.call(person + "/goals", goals_update, key="employee-goals") == saved
    assert manager.call(person)["participant"]["goals"] == goals
    assert manager.call(person)["actions"] == ["goals", "confirm-goals"]
    assert manager.call(person + "/goals", goals_update, key="stale-goals", status=409)["error"] == "performance_participant_conflict"
    confirmed = manager.call(person + "/confirm-goals", {"version": saved["version"], "decision_ref": "APRIL-CONFIRM-GOALS"}, key="confirm-goals")
    locked = employee.call(person + "/goals", {**goals_update, "version": confirmed["version"]}, key="locked-goals", status=409)
    assert locked["error"] == "performance_goals_already_confirmed"
    assert employee.call(person)["actions"] == manager.call(person)["actions"] == []
    evaluating = admin.call(path + "/advance", phase, key="begin-evaluation")
    assert evaluating["state"] == "evaluation"
    assert employee.call(person)["actions"] == ["self-assessment"]
    assert manager.call(person)["actions"] == ["evaluation"]
    self_evaluation = {"version": confirmed["version"], "assessment": "Completed both training sessions and logged work-order evidence."}
    reflected = employee.call(person + "/self-assessment", self_evaluation, key="self-evaluation")
    assert manager.call(person)["participant"]["self_assessment"] == self_evaluation["assessment"]
    evaluation = {
        "version": reflected["version"], "decision_ref": "APRIL-MANAGER-EVALUATION", "feedback": "Both goals met the documented expectations.",
        "goal_scores": [{"code": "SERVICE", "score": 90}, {"code": "TRAINING", "score": 81}],
    }
    employee.call(person + "/evaluation", evaluation, key="employee-cannot-rate", status=404)
    successor.call(person + "/evaluation", evaluation, key="peer-cannot-rate", status=404)
    score_gap = manager.call(person + "/evaluation", {**evaluation, "goal_scores": evaluation["goal_scores"][:1]}, key="score-missing", status=422)
    assert score_gap["error"] == "performance_goal_scores_must_match"
    submitted = manager.call(person + "/evaluation", evaluation, key="manager-score", status=201)
    assert submitted["score"] == 86 and submitted["revision"] == 1
    assert manager.call(person + "/evaluation", evaluation, key="manager-score", status=201) == submitted
    assert employee.call(person)["revisions"] == []
    assert manager.call(person)["revisions"][0]["goal_scores"] == evaluation["goal_scores"]
    assert employee.call(person)["actions"] == manager.call(person)["actions"] == []
    assert employee.call(person + "/self-assessment", {**self_evaluation, "version": submitted["version"]}, key="review-already-sent", status=409)["error"] == "performance_evaluation_already_submitted"

    calibrating = admin.call(path + "/advance", {"version": evaluating["version"], "decision_ref": "APRIL-BEGIN-CALIBRATION"}, key="begin-calibration")
    assert calibrating["state"] == "calibration"
    assert admin.call(person)["actions"] == ["calibration"]
    assert manager.call(person)["actions"] == []
    close = {"version": calibrating["version"], "decision_ref": "APRIL-RELEASE-RATINGS"}
    assert admin.call(path + "/advance", close, key="unresolved-calibrations", status=409)["details"]["pending"] == 1
    decision = {"version": submitted["version"], "decision_ref": "APRIL-CALIBRATED", "score": 88,
                "feedback": "The quality goal exceeded the team standard.", "rationale": "Calibration panel checked the support ledger."}
    manager.call(person + "/calibration", decision, key="manager-cannot-calibrate", status=404)
    calibrated = admin.call(person + "/calibration", decision, key="calibrate", status=201)
    assert calibrated["revision"] == 2 and admin.call(person)["revisions"][1]["rationale"] == decision["rationale"]
    assert admin.call(person)["actions"] == []
    assert len(manager.call(person)["revisions"]) == 1 and employee.call(person)["revisions"] == []
    locked_cycle = admin.call(path + "/advance", close, key="release-ratings")
    assert locked_cycle["state"] == "finalized" and employee.call(path)["cycle"]["finalized_at"]
    assert admin.call(person)["actions"] == ["amendment"]
    assert employee.call(person)["actions"] == manager.call(person)["actions"] == []
    published, = employee.call(person)["revisions"]
    assert published["score"] == 88 and published["feedback"] == decision["feedback"]
    assert "rationale" not in published and "recorded_by" not in published

    amendment = {**decision, "version": calibrated["version"], "score": 89, "decision_ref": "APRIL-AMENDMENT",
                 "feedback": "Training evidence was updated on review.", "rationale": "The panel accepted the attendance receipt."}
    corrected = admin.call(person + "/amendment", amendment, key="amend-rating", status=201)
    assert corrected["revision"] == 3 and admin.call(person + "/amendment", amendment, key="amend-rating", status=201) == corrected
    assert [row["score"] for row in admin.call(person)["revisions"]] == [86, 88, 89]
    assert employee.call(person)["revisions"][0] == published
    assert employee.call(person)["revisions"][-1]["score"] == 89
    stale = admin.call(person + "/amendment", amendment, key="stale-amendment", status=409)
    assert stale["error"] == "performance_participant_conflict" and stale["details"]["version"] == corrected["version"]

    admin.call(employment_path + "/manager", {"account_id": successor_id, "effective_from": "2026-04-20"}, key="manager-successor")
    later = admin.call(cycles, {**spec, "reference": "LATER-REVIEW", "ends_before": "2026-05-15"}, key="later-performance", status=201)
    later_path = f"{cycles}/{later['cycle_id']}"
    later_person = admin.call(later_path + "/participants", {**membership, "scope_on": "2026-04-21"}, key="later-enrollment", status=201)
    assert [cycle["id"] for cycle in manager.call(cycles)["cycles"]] == [created["cycle_id"]]
    assert [cycle["id"] for cycle in successor.call(cycles)["cycles"]] == [later["cycle_id"]]
    manager.call(later_path, status=404)
    successor.call(person, status=404)
    assert manager.call(person)["revisions"][-1]["score"] == 89
    cost_path = person + "/department-costs?period_start="
    for actor in (admin, employee, manager, payroll_reviewer):
        actor.call(cost_path + "2026-04-01", status=404)
    reader_id, reader = create_login(admin, origin, company, credentials, "performance-cost-reader", "payroll_reviewer")
    admin.call(company + "/roles", {"account_id": reader_id, "role": "hr"})
    closed = reader.call(cost_path + "2026-04-01")
    assert closed == {"department": "Finance", "scope_on": "2026-04-16", "period_start": "2026-04-01",
                      "period_end": "2026-05-01", "payroll_run_id": int(payroll_path.rsplit("/", 1)[1]),
                      "currency": "CNY", "closed_cost_minor": 450000}
    assert reader.call(cost_path + "2026-05-01", status=422)["error"] == "performance_cost_month_outside_cycle"
    assert reader.call(cost_path + "2026-04-15", status=422)["error"] == "payroll_period_must_start_on_first_day"
    open_month = reader.call(f"{later_path}/participants/{later_person['participant_id']}/department-costs?period_start=2026-05-01")
    assert (open_month["period_end"], open_month["payroll_run_id"], open_month["closed_cost_minor"]) == ("2026-06-01", None, None)
    if evidence_dir := os.getenv("HCM_PERFORMANCE_BROWSER_EVIDENCE"):
        from mobility_workbench import check_performance_cost
        check_performance_cost(origin, {**credentials, "email": "performance-cost-reader@example.test"},
                               {**credentials, "email": "http-admin@example.test"}, Path(evidence_dir))
    return person, later_path, successor


def employee_services(admin, company, employment, payroll_actors, manager, source_department):
    _, _, employee, other_employee, _, original_payslip, _ = payroll_actors
    base = company + "/employee"
    profile_path = base + "/me?on=2026-04-05"
    initial = employee.call(profile_path)
    assert initial["employments"][0]["employment_id"] == employment
    assert initial["employments"][0]["department_id"] == source_department
    old_name = initial["employee"]["display_name"]
    manager.call(profile_path, status=404)
    other_employee.call(profile_path, status=404)
    initial_slip = employee.call(f"{company}/payroll/my-payslips/{original_payslip}")
    routes = base + "/requests"
    change = {"employment_id": employment, "kind": "name_correction", "reference": "CHECK-NAME", "details": "Update preferred workforce display name",
              "requested_name": "Avery Chen"}
    other_employee.call(routes, change, key="wrong-identity", status=404)
    submitted = employee.call(routes, change, key="name-check", status=201)
    assert employee.call(routes, change, key="name-check", status=201) == submitted
    assert employee.call(routes, change, key="name-check-replay", status=201) == submitted
    conflict = employee.call(routes, {**change, "requested_name": "Different display name"}, key="name-check-conflict", status=409)
    assert conflict["error"] == "employee_request_reference_conflict"
    assert [item["id"] for item in admin.call(base + "/review-queue?state=pending")["requests"]] == [submitted["request_id"]]
    employee.call(base + "/review-queue", status=404)
    path = f"{routes}/{submitted['request_id']}"
    assert employee.call(path)["outcome"] is None and employee.call(profile_path) == initial
    other_employee.call(path, status=404)
    manager.call(path, status=404)
    decision = {"version": 1, "decision_ref": "CONFIRM-NAME", "response": "Name change reviewed and recorded."}
    employee.call(path + "/approve", decision, key="self-approval", status=404)
    approval = admin.call(path + "/approve", decision, key="approve-name")
    assert admin.call(path + "/approve", decision, key="approve-name") == approval
    assert admin.call(path + "/approve", decision, key="stale-approval", status=409)["error"] == "employee_request_conflict"
    assert employee.call(path)["outcome"] == {"previous_name": old_name, "display_name": change["requested_name"]}
    assert employee.call(profile_path)["employee"]["display_name"] == change["requested_name"]
    assert employee.call(f"{company}/payroll/my-payslips/{original_payslip}") == initial_slip

    certificate = {"employment_id": employment, "kind": "employment_certificate", "reference": "PROOF-OF-SERVICE", "details": "Employment verification request"}
    issued = employee.call(routes, certificate, key="request-certificate", status=201)
    issued_path = f"{routes}/{issued['request_id']}"
    admin.call(issued_path + "/approve", {**decision, "decision_ref": "CERTIFICATE-ISSUED"}, key="issue-certificate")
    proof = employee.call(issued_path)["outcome"]
    assert proof["employee_name"] == change["requested_name"] and proof["starts_on"] == "2026-04-01"
    assert proof["employer"] and proof["issued_on"]
    duplicate = employee.call(routes, {**certificate, "reference": "WITHDRAW-REQUEST"}, key="duplicate-certificate", status=201)
    withdrawn = f"{routes}/{duplicate['request_id']}/withdraw"
    other_employee.call(withdrawn, decision, key="withdraw-other", status=404)
    assert employee.call(withdrawn, decision, key="withdraw-own")["state"] == "withdrawn"
    assert [row["state"] for row in employee.call(routes)["requests"]] == ["approved", "approved", "withdrawn"]
    assert other_employee.call(routes)["requests"] == []
    return issued_path, certificate


def publish_exit_payroll(admin, maker, reviewer, company, employment_path, rule, month, next_month, expected_shifts, expected_gross):
    cert = admin.call(employment_path + "/attendance-certifications", {
        "starts_on": month, "ends_before": next_month, "expected_shifts": expected_shifts,
        "decision_ref": f"EXIT-CERT-{month}", "notes": "Attendance reconciled for this payroll period",
    }, key=f"certify-{month}", status=201)
    payroll = company + "/payroll"
    run = maker.call(payroll + "/runs", {"period_start": month}, key=f"run-{month}", status=201)
    path = f"{payroll}/runs/{run['run_id']}"
    trial = maker.call(path + "/trial", {"version": run["version"], "rule_id": rule, "attendance_watermark": cert["watermark"]}, key=f"trial-{month}")
    assert trial["gross_minor"] == expected_gross and trial["blocked_count"] == 0
    base = {"version": trial["version"], "decision_ref": f"SUBMIT-{month}", "notes": "Commit final payroll evidence"}
    submitted = maker.call(path + "/submit", base, key=f"submit-{month}")
    closed = reviewer.call(path + "/close", {**base, "version": submitted["version"], "decision_ref": f"CLOSE-{month}"}, key=f"close-{month}")
    reviewer.call(path + "/publish", {**base, "version": closed["version"], "decision_ref": f"PUBLISH-{month}"}, key=f"publish-{month}")
    assert reviewer.call(path + "/verify-closure")["valid"]
    payslip, = reviewer.call(path)["payslips"]
    return path, payslip["id"]


def check_my_work(origin, credentials, company, evidence):
    from pathlib import Path
    from mobility_workbench import activate, button, WIDTHS
    from playwright.sync_api import expect, sync_playwright

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=os.getenv("HCM_MY_WORK_CHROME"))
        for width in WIDTHS:
            page = browser.new_page(viewport={"width": width, "height": 840})
            page.goto(origin)
            for label, value in [("集团代码", credentials["group"]), ("邮箱", "worker@example.test"), ("密码", credentials["password"])]:
                page.get_by_label(label, exact=True).fill(value)
            activate(page, button(page, "登录"), keyboard=True)
            page.get_by_label("当前法人").select_option(company.rsplit("/", 1)[1])
            expect(button(page, "我的事项")).to_have_attribute("aria-current", "page")
            view = page.locator("#view")
            expect(view.get_by_role("heading")).to_have_text(["待处理的个人申请", "待确认的交接事项"])
            expect(view.get_by_role("listitem")).to_have_count(6)
            assert page.evaluate("document.documentElement.scrollWidth <= innerWidth")
            view.screenshot(path=Path(evidence) / f"my-work-{width}.png")

            activate(page, button(page, "任职证明 · EXIT-SERVICE-PROOF"), keyboard=True)
            expect(view.get_by_role("heading", name="申请详情")).to_be_visible()
            expect(view.get_by_text("EXIT-SERVICE-PROOF", exact=True)).to_be_visible()
            activate(page, button(page, "我的事项"), keyboard=True)
            activate(page, button(page, "Work laptop 06 · EXIT-CASE-1"), keyboard=True)
            expect(view.get_by_role("heading", name="交接清单")).to_be_visible()
            expect(view.get_by_text("EXIT-CASE-1", exact=True)).to_be_visible()
            expect(view.get_by_role("cell", name="Work laptop 06")).to_be_visible()
            page.close()
        browser.close()
    print("Employee requests and pending handovers pinned and reachable by keyboard at desktop and phone widths.")


def departure(admin, origin, credentials, company, worker, employment, source_company):
    old_id, old_manager = create_login(admin, origin, company, credentials, "handover-former-manager", "manager")
    new_id, manager = create_login(admin, origin, company, credentials, "handover-current-manager", "manager")
    _, maker = create_login(admin, origin, company, credentials, "handover-payroll-maker", "payroll_maker")
    _, reviewer = create_login(admin, origin, company, credentials, "handover-payroll-reviewer", "payroll_reviewer")
    _, outsider = create_login(admin, origin, company, credentials, "handover-other-worker", "employee")
    for role in ("employee", "payroll_maker"):
        admin.call(company + "/roles", {"account_id": worker.account_id, "role": role})

    path = f"{company}/employments/{employment}"
    admin.call(path + "/manager", {"account_id": old_id, "effective_from": "2026-04-25"}, key="former-reporting")
    admin.call(path + "/manager", {"account_id": new_id, "effective_from": "2026-05-10"}, key="current-reporting")
    shift_dates = ("2026-05-04", "2026-05-12", "2026-05-22")
    shift_paths = []
    for index, day in enumerate(shift_dates):
        roster = {"workday": day, "starts_at": f"{day}T09:00:00+08:00", "ends_at": f"{day}T17:00:00+08:00"}
        scheduled = admin.call(path + "/shifts", roster, key=f"exit-shift-{index}", status=201)
        shift_paths.append(f"{company}/attendance/shifts/{scheduled['shift_id']}")
        if index < 2:
            for action, timestamp in (("in", roster["starts_at"]), ("out", roster["ends_at"])):
                admin.call(shift_paths[-1] + "/punches", {"source": "EXIT-ACCESS", "event_ref": f"SHIFT-{index}-{action}", "direction": action,
                                                          "punched_at": timestamp}, key=f"exit-{index}-{action}")
            revision = admin.call(shift_paths[-1])["attendance"]["version"]
            admin.call(shift_paths[-1] + "/resolution", {"version": revision, "state": "worked", "decision_ref": f"EXIT-WORKED-{index}",
                                                        "explanation": "Clock records match scheduled hours"}, key=f"exit-worked-{index}")

    payroll = company + "/payroll"
    rule = maker.call(payroll + "/rules", {"rule_ref": "EXIT-RULE", "title": "Final payroll", "proration_basis": "actual_days"}, key="exit-rule", status=201)["rule_id"]
    april, old_slip = publish_exit_payroll(admin, maker, reviewer, company, path, rule, "2026-04-01", "2026-05-01", 0, 186000)
    old_slip_path = f"{payroll}/my-payslips/{old_slip}"
    inquiry_path = old_slip_path + "/inquiries"
    inquiry = {"reference": "EXIT-APRIL-CHECK", "category": "base_pay", "question": "Check the joining date used for April pay."}
    question = worker.call(inquiry_path, inquiry, key="ask-exit-salary", status=201)
    employee_path = company + "/employee/requests"
    leave = {"kind": "ANNUAL", "workday": "2026-05-13", "minutes": 480, "reference": "EXIT-LEAVE", "reason": "Appointment"}
    admin.call(path + "/leave/grants", {"kind": "ANNUAL", "year": 2026, "minutes": 480, "decision_ref": "EXIT-LEAVE-GRANT"}, key="exit-leave-grant")
    leave_id = worker.call(path + "/leave", leave, key="exit-leave", status=201)["leave_id"]
    cert = {"employment_id": employment, "kind": "employment_certificate", "reference": "EXIT-SERVICE-PROOF", "details": "Request a copy of employment dates"}
    request = worker.call(employee_path, cert, key="exit-service-proof", status=201)
    cert_path = f"{employee_path}/{request['request_id']}"
    cases = company + "/offboarding"
    start = {"employment_id": employment, "assignment_version": 1, "ends_before": "2026-05-16", "reference": "EXIT-CASE-1",
             "reason": "Voluntary departure", "equipment": [{"code": "LAPTOP-06", "label": "Work laptop 06"}]}
    paused = admin.call(cases, {**start, "reference": "EXIT-CASE-CANCEL"}, key="start-cancelled-case", status=201)
    cancelled = admin.call(f"{cases}/{paused['case_id']}/cancel", {"version": 1, "decision_ref": "EXIT-CANCELLED"}, key="cancel-provisional")
    assert cancelled["state"] == "cancelled"
    case = admin.call(cases, start, key="start-exit", status=201)
    assert admin.call(cases, start, key="start-exit", status=201) == case
    active = f"{cases}/{case['case_id']}"
    outsider.call(active, status=404)
    old_manager.call(active, status=404)
    assert [task["code"] for task in manager.call(active)["tasks"]] == ["HANDOVER"]
    assert [task["code"] for task in reviewer.call(active)["tasks"]] == ["PAYROLL"]
    assert len(worker.call(active)["tasks"]) == 5 and "reason" not in worker.call(active)["case"]
    assert {item["kind"] for item in admin.call(active)["blockers"]} == {"task", "employee_request", "leave", "shift", "payslip_inquiry"}
    workbench = company + "/employee/workbench"
    pinned = worker.call(workbench)
    assert [row["id"] for row in pinned["requests"]] == [request["request_id"]]
    assert {task["case_id"] for task in pinned["handover_tasks"]} == {case["case_id"]}
    assert {task["code"] for task in pinned["handover_tasks"]} == {"HANDOVER", "ACCESS", "EQUIPMENT", "PAYROLL", "LAPTOP-06"}
    assert all(set(task) == {"case_id", "reference", "ends_before", "code", "label", "owner_role"} for task in pinned["handover_tasks"])
    assert outsider.call(workbench) == {"requests": [], "handover_tasks": []}
    assert worker.call(source_company + "/employee/workbench") == {"requests": [], "handover_tasks": []}
    manager.call(workbench, status=404)
    if evidence := os.getenv("HCM_MY_WORK_EVIDENCE"):
        check_my_work(origin, credentials, company, evidence)
    for url, body, key in (
        (employee_path, {**cert, "reference": "FROZEN-CASE"}, "frozen-request"),
        (path + "/leave", {**leave, "reference": "FROZEN-LEAVE"}, "frozen-leave"),
        (inquiry_path, {**inquiry, "reference": "FROZEN-INQUIRY"}, "frozen-inquiry"),
    ):
        assert worker.call(url, body, key=key, status=409)["error"] == "offboarding_new_work_frozen"
    schedule = {"workday": "2026-05-23", "starts_at": "2026-05-23T09:00:00+08:00", "ends_at": "2026-05-23T17:00:00+08:00"}
    assert admin.call(path + "/shifts", schedule, key="frozen-schedule", status=409)["error"] == "offboarding_new_work_frozen"
    assert admin.call(company + "/roles", {"account_id": worker.account_id, "role": "manager"}, status=409)["error"] == "offboarding_role_grants_locked"
    admin.call(cert_path + "/approve", {"version": 1, "decision_ref": "EXIT-CERT-APPROVED", "response": "Employment date record supplied"}, key="approve-exit-proof")
    worker.call(f"{path}/leave/{leave_id}/cancel", {"version": 1, "decision_ref": "EXIT-LEAVE-WITHDRAWN"}, key="withdraw-exit-leave")
    admin.call(shift_paths[-1] + "/resolution", {"version": 1, "state": "cancelled", "decision_ref": "EXIT-SHIFT-DROPPED",
                                                  "explanation": "Employment ends before this shift"}, key="cancel-future-shift")
    question_path = f"{payroll}/inquiries/{question['inquiry_id']}"
    answered = reviewer.call(question_path + "/answer", {"version": 1, "decision_ref": "EXIT-APRIL-ANSWER", "answer": "April covers April 25 to 30."}, key="exit-payroll-answer")
    worker.call(question_path + "/acknowledge", {"version": answered["version"]}, key="ack-exit-salary")

    version = case["version"]
    for code, person in (("HANDOVER", manager), ("ACCESS", admin), ("EQUIPMENT", admin), ("PAYROLL", reviewer)):
        decision = {"version": version, "decision_ref": f"EXIT-{code}", "evidence": "Checklist evidence verified"}
        result = person.call(f"{active}/tasks/{code}/confirm", decision, key=f"exit-task-{code}")
        assert person.call(f"{active}/tasks/{code}/confirm", decision, key=f"exit-task-{code}") == result
        version = result["version"]
    completion = {"version": version, "decision_ref": "EXIT-COMPLETE"}
    blocked = admin.call(active + "/complete", completion, key="complete-exit", status=409)
    assert blocked["error"] == "offboarding_clearance_incomplete"
    assert blocked["details"]["blockers"] == [{"kind": "task", "code": "LAPTOP-06", "label": "Work laptop 06", "owner_role": "hr"}]
    remaining = worker.call(workbench)
    assert remaining["requests"] == [] and [task["code"] for task in remaining["handover_tasks"]] == ["LAPTOP-06"]
    assert admin.call(path + "?on=2026-05-16")["effective_from"] == "2026-04-25"
    device = {"version": version, "decision_ref": "EXIT-LAPTOP-06", "evidence": "Registered device was returned"}
    manager.call(active + "/tasks/LAPTOP-06/confirm", device, key="forbidden-asset", status=404)
    cleared = admin.call(active + "/tasks/LAPTOP-06/confirm", device, key="returned-laptop")
    completion["version"] = cleared["version"]
    finished = admin.call(active + "/complete", completion, key="complete-exit")
    assert finished["state"] == "completed" and finished["revoked_role_count"] == 2
    assert admin.call(active + "/complete", completion, key="complete-exit") == finished
    assert admin.call(path)["employment"]["ends_before"] == "2026-05-16"
    admin.call(path + "?on=2026-05-16", status=404)
    assert old_manager.call(shift_paths[0])["shift"]["workday"] == shift_dates[0]
    old_manager.call(shift_paths[1], status=404)
    old_manager.call(shift_paths[2], status=404)
    assert manager.call(shift_paths[1])["shift"]["workday"] == shift_dates[1]
    manager.call(shift_paths[2], status=404)

    assert worker.call(active)["case"]["state"] == "completed"
    assert worker.call(cert_path)["outcome"]["starts_on"] == "2026-04-25"
    assert len(worker.call(company + "/employee/requests")["requests"]) == 1
    assert worker.call(workbench) == {"requests": [], "handover_tasks": []}
    assert worker.call(inquiry_path)["inquiries"][0]["state"] == "acknowledged"
    assert {item["id"] for item in worker.call("/api/companies")["companies"]} == {int(company.rsplit("/", 1)[1]), int(source_company.rsplit("/", 1)[1])}
    worker.call(april, status=404)
    worker.call(employee_path, cert, key="after-exit-request", status=404)
    worker.call(inquiry_path, inquiry, key="after-exit-inquiry", status=404)
    outsider.call(old_slip_path + ".csv", status=404)
    assert admin.call(company + "/roles", {"account_id": worker.account_id, "role": "employee"}, status=409)["error"] == "offboarding_role_grants_locked"

    _, final_slip = publish_exit_payroll(admin, maker, reviewer, company, path, rule, "2026-05-01", "2026-06-01", 2, 450000)
    historical = worker.call(payroll + "/my-payslips")["payslips"]
    assert [item["payable_minor"] for item in historical] == [186000, 450000]
    final_path = f"{payroll}/my-payslips/{final_slip}"
    last, = worker.call(final_path)["segments"]
    assert last["ends_before"] == "2026-05-16" and last["facts"]["days"] == 15
    assert worker.download(final_path + ".csv", f"payslip-{final_slip}.csv")[0]["payable_minor"] == "450000"
    outsider.call(final_path + ".csv", status=404)
    assert len(worker.call(source_company + "/payroll/my-payslips")["payslips"]) == 2
    return int(company.rsplit("/", 1)[1]), final_slip, worker.account_id


def verify_export_audit(group_id, archived_download):
    query = r"""
        require 'src/bootstrap.php';
        $db = PeopleSuite\Database::connect();
        echo json_encode($db->rows(
            'SELECT company_id, actor_id, object_id, action, facts FROM audit_events WHERE group_id=? AND action LIKE ? ORDER BY id',
            [(int) $argv[1], 'payroll.%_exported']
        ), JSON_THROW_ON_ERROR);
    """
    exports = json.loads(subprocess.check_output([*PHP, "-r", query, str(group_id)]))
    for event in exports:
        event["facts"] = json.loads(event["facts"])
    routes = {(event["action"], event["facts"]["view"]) for event in exports}
    assert routes == {
        ("payroll.payslip_exported", "employee"),
        ("payroll.payslip_exported", "payroll"),
        ("payroll.costs_exported", "group"),
        ("payroll.costs_exported", "run"),
        ("payroll.inquiries_exported", "employee"),
        ("payroll.inquiries_exported", "review_queue"),
    }
    company, slip, actor = archived_download
    final_events = [event for event in exports if event["action"] == "payroll.payslip_exported" and event["object_id"] == slip]
    assert final_events == [{"company_id": company, "actor_id": actor, "object_id": slip,
                             "action": "payroll.payslip_exported", "facts": {"view": "employee"}}]


def run(origin, group):
    password = "Fixture-hcm-pass-99"
    admin = Session(origin)
    assert admin.call("/healthz") == {"ready": True}
    with urllib.request.urlopen(origin, timeout=10) as home:
        assert home.headers.get_content_type() == "text/html"
        assert "frame-ancestors 'none'" in home.headers["Content-Security-Policy"]
        assert "登录人力资源工作台" in home.read().decode("utf-8")
    with urllib.request.urlopen(origin + "/workspace.js", timeout=10) as script:
        assert script.headers.get_content_type() == "text/javascript"
    with urllib.request.urlopen(origin + "/recruitment-workspace.js", timeout=10) as script:
        assert script.headers.get_content_type() == "text/javascript"
    with urllib.request.urlopen(origin + "/employment-workspace.js", timeout=10) as script:
        assert script.headers.get_content_type() == "text/javascript"
    with urllib.request.urlopen(origin + "/attendance-workspace.js", timeout=10) as script:
        assert script.headers.get_content_type() == "text/javascript"
    with urllib.request.urlopen(origin + "/performance-workspace.js", timeout=10) as script:
        assert script.headers.get_content_type() == "text/javascript"
    assert not admin.call("/api/session")["authenticated"]
    admin.call("/api/workspace", status=401)
    credentials = {"group": group, "email": "http-admin@example.test", "password": password}
    assert admin.call("/api/login", credentials, status=403, invalid_csrf=True)["error"] == "invalid_csrf_token"
    login = admin.call("/api/login", credentials)
    admin_id = login["account_id"]

    company_id = admin.call(
        "/api/companies",
        {"code": "CN", "name": "Harbor Lab", "timezone": "Asia/Shanghai", "currency": "CNY"},
        status=201,
    )["company_id"]
    company = f"/api/companies/{company_id}"
    admin.call(company + "/roles", {"account_id": admin_id, "role": "hr"})
    workspace = admin.call("/api/workspace")
    assert workspace["account_id"] == admin_id and workspace["group_code"] == group and workspace["group_admin"]
    assert workspace["companies"][0]["id"] == company_id and workspace["companies"][0]["roles"] == ["hr"]
    assert admin.call(company + "/employments")["employments"] == []
    department_id = admin.call(
        company + "/departments",
        {"code": "OPS", "name": "Operations", "effective_from": "2026-04-01"},
        key="ops",
        status=201,
    )["department_id"]
    plan_url = company + "/workforce/scenarios"
    assert admin.call("/internal-moves?company_id=" + company.rsplit("/", 1)[1], {}, key="move-invalid", status=422)["details"]["field"] == "application_id"
    base = {"department_id": department_id, "effective_from": "2027-01-01", "ends_before": "2028-01-01"}
    entries = [dict(base, reference=ref, fte_bp=fte, monthly_cost_minor=cost)
               for ref, fte, cost in [("FULL", 10000, 120000), ("HALF1", 5000, 60000), ("HALF2", 5000, 60000)]]
    plan = {"year": 2027, "code": "BASE", "name": "Annual staffing", "previous_revision": 0, "entries": entries}
    original = admin.call(plan_url, plan, key="plan-1", status=201)
    assert admin.call(plan_url, plan, key="plan-1", status=201) == original
    read_plan = lambda receipt: admin.call(plan_url + "/" + str(receipt["scenario_id"]))["months"]
    assert [(m["monthly_fte_bp"], m["cost_minor"]) for m in read_plan(original)] == [(20000, 240000)] * 12
    revision = dict(plan, previous_revision=1, entries=[*entries[:2],dict(entries[2], monthly_cost_minor=65000)])
    corrected = admin.call(plan_url, revision, key="plan-2", status=201)
    assert read_plan(original)[0]["cost_minor"] == 240000 and read_plan(corrected)[0]["cost_minor"] == 245000
    admin.call(plan_url, revision, key="plan-stale", status=409)
    assert admin.call(company + "/departments?on=2026-04-16")["departments"][0]["id"] == department_id
    position_id = admin.call(
        company + "/positions",
        {"code": "P", "title": "Coordinator", "department_id": department_id, "effective_from": "2026-04-01"},
        key="p",
        status=201,
    )["position_id"]
    position = f"{company}/positions/{position_id}"
    position_directory = company + "/positions?on=2026-04-16"
    position_snapshot = position_directory + "&with_headcount=1"
    headcount = position + "/headcount?on=2026-04-16"
    assert admin.call(position_directory)["positions"][0]["id"] == position_id
    assert admin.call(position_directory + f"&after={position_id}")["positions"] == []
    assert admin.call(company + "/positions?on=2026-03-31")["positions"] == []
    assert admin.call(headcount)["budget"] is None
    assert admin.call(position_snapshot)["positions"][0]["headcount"] is None
    admin.call(position + "/budgets", {"starts_on": "2026-04-01", "ends_before": "2026-05-01", "capacity": 1}, key="cap")
    assert admin.call(headcount)["available"] == 1
    assert admin.call(position_snapshot)["positions"][0]["headcount"] == {"capacity": 1, "occupied": 0, "available": 1}
    assert admin.call(position_snapshot + f"&after={position_id}")["positions"] == []

    email = "http-recruiter@example.test"
    recruiter_id = admin.call("/api/accounts", {"email": email, "display_name": "Recruiter", "password": password}, status=201)["account_id"]
    admin.call(company + "/roles", {"account_id": recruiter_id, "role": "recruiter"})
    recruiter = Session(origin)
    recruiter.call("/api/session")
    recruiter.call("/api/login", {**credentials, "email": email})
    requisition = {"proposed_start": "2026-04-01", "justification": "Add a roster position"}
    assert recruiter.call(position_directory)["positions"] == []
    recruiter.call(position + "/requisitions", status=404)
    recruiter.call(position + "/requisitions", requisition, key="req", status=404)
    admin.call(position + "/recruiters", {"account_id": recruiter_id})
    assert [row["id"] for row in recruiter.call(position_directory)["positions"]] == [position_id]
    assert "headcount" not in recruiter.call(position_directory)["positions"][0]
    recruiter.call(position_snapshot, status=404)
    recruiter.call(headcount, status=404)

    req = recruiter.call(position + "/requisitions", requisition, key="req")["requisition_id"]
    req_path = f"{position}/requisitions/{req}"
    assert recruiter.call(position + "/requisitions")["requisitions"][0]["id"] == req
    assert recruiter.call(position + f"/requisitions?after={req}")["requisitions"] == []
    assert recruiter.call(req_path)["requisition"]["state"] == "pending"
    admin.call(req_path + "/open", {"version": 1}, key="open")
    apply_path = req_path + "/apply"
    applicant = {"identity_ref": "HTTP-APPLICANT", "display_name": "Case Fixture"}
    submitted = recruiter.call(apply_path, applicant, key="apply")
    applications = recruiter.call(req_path)["applications"]
    assert [(row["id"], row["display_name"]) for row in applications] == [(submitted["application_id"], "Case Fixture")]
    assert recruiter.call(req_path + f"?after={submitted['application_id']}")["applications"] == []
    assert recruiter.call(apply_path, applicant, key="apply") == submitted
    assert recruiter.call(apply_path, {**applicant, "display_name": "Changed"}, key="apply", status=409)["error"] == "request_key_conflict"
    app = f"{position}/applications/{submitted['application_id']}"
    schedule_path = app + "/schedule"
    day = (datetime.now(timezone(timedelta(hours=8))) + timedelta(days=7)).date().isoformat()
    interview = {"version": 1, "starts_at": day + "T10:00:00+08:00", "location": "面试 1 室"}
    assert applications[0]["next_interview_at"] is None
    assert recruiter.call(schedule_path, {"version": 1}, key="missing-interview", status=422)["details"]["field"] == "starts_at"
    assert recruiter.call(schedule_path, {**interview, "starts_at": "2000-01-01T10:00:00Z"}, key="past-interview", status=422)["error"] == "interview_time_unavailable"
    booked = recruiter.call(schedule_path, interview, key="schedule-interview")
    assert booked["next_interview_at"] == day + " 02:00:00" and booked["version"] == 2 and booked["state"] == "submitted"
    assert recruiter.call(schedule_path, interview, key="schedule-interview") == booked
    assert recruiter.call(schedule_path, interview, key="stale-interview", status=409)["error"] == "state_conflict"
    assert recruiter.call(app)["application"]["next_interview_at"] == booked["next_interview_at"]
    assert recruiter.call(req_path)["applications"][0]["next_interview_location"] == interview["location"]
    if evidence := os.getenv("HCM_RECRUITMENT_EVIDENCE"):
        check_candidate_schedule(origin, {**credentials, "email": email}, day, evidence)
        current = recruiter.call(app)["application"]
        assert current["version"] == 3 and current["next_interview_at"] == day + " 03:30:00"
    else:
        current = recruiter.call(app)["application"]
    cleared = recruiter.call(schedule_path, {"version": current["version"], "starts_at": None}, key="cancel-interview")
    assert cleared["next_interview_at"] is None and cleared["next_interview_location"] is None
    reviewed = recruiter.call(app + "/interview", {"version": cleared["version"], "rating": 4, "notes": "Roster exercise"}, key="review")
    offer_id = recruiter.call(
        app + "/offer", {"version": reviewed["version"], "effective_on": "2026-04-01", "monthly_minor": 900000}, key="draft"
    )["offer_id"]
    offer = f"{position}/offers/{offer_id}"
    recruiter.call(offer + "/sign", {"version": 1, "decision_ref": "SIGN-1"}, key="sign", status=404)
    admin.call(offer + "/sign", {"version": 1, "decision_ref": "SIGN-1"}, key="sign")
    assert admin.call(offer + "/accept", {"version": 2, "decision_ref": "ACCEPT-1"}, key="accept")["state"] == "accepted"
    dossier = recruiter.call(app)
    assert [d["action"] for d in dossier["decisions"]] == ["sign", "accept"]
    assert dossier["offers"][0]["monthly_minor"] == 900000
    assert admin.call(headcount)["occupied"] == 1 and admin.call(headcount)["available"] == 0
    assert admin.call(position_snapshot)["positions"][0]["headcount"] == {"capacity": 1, "occupied": 1, "available": 0}
    intake = {"version": 3, "employee_code": "EMP-001", "contract_ref": "C-001", "contract_ends_before": "2026-05-01"}
    recruiter.call(offer + "/onboard", intake, key="onboard", status=404)
    employee = admin.call(offer + "/onboard", intake, key="onboard")
    assert admin.call(offer + "/onboard", intake, key="onboard") == employee
    employment_path = f"{company}/employments/{employee['employment_id']}"
    recruiter.call(employment_path, status=404)
    assert admin.call(employment_path)["contracts"][0]["reference"] == "C-001"
    revision, = admin.call(position + "/revisions")["revisions"]
    retirement = admin.call(position + "/revisions", {
        "revision_id": revision["id"], "department_id": department_id, "title": revision["title"],
        "effective_from": "2026-04-10", "active": False,
    }, key="retire-with-active-employment", status=409)
    assert retirement["error"] == "position_still_occupied"
    active, = retirement["details"]["assignments"]
    assert active["employment_id"] == employee["employment_id"] and active["effective_from"] == "2026-04-01"
    assert admin.call(
        position + "/budgets",
        {"starts_on": "2026-05-01", "ends_before": "2026-06-01", "capacity": 0},
        key="over-occupied",
        status=409,
    )["error"] == "headcount_exhausted"

    finance = admin.call(
        company + "/departments",
        {"code": "FIN", "name": "Finance", "effective_from": "2026-04-01"},
        key="finance",
        status=201,
    )["department_id"]
    next_id = admin.call(
        company + "/positions",
        {"code": "P2", "title": "Finance coordinator", "department_id": finance, "effective_from": "2026-04-01"},
        key="p2",
        status=201,
    )["position_id"]
    cutover = {"assignment_version": 1, "position_id": next_id, "effective_from": "2026-04-16"}
    assert admin.call(employment_path + "/transfers", cutover, key="transfer", status=409)["error"] == "budget_not_found"
    next_position = f"{company}/positions/{next_id}"
    assert [row["id"] for row in recruiter.call(position_directory)["positions"]] == [position_id]
    recruiter.call(next_position + "/requisitions", status=404)
    admin.call(next_position + f"/requisitions/{req}", status=404)
    admin.call(next_position + "/budgets", {"starts_on": "2026-04-01", "ends_before": "2026-05-01", "capacity": 1}, key="cap-finance")
    _, planning = create_login(admin, origin, company, credentials, "payroll-planner", "payroll_maker")
    cost_period = planning.call(
        company + "/payroll/runs", {"period_start": "2026-06-01"}, key="impact-period", status=201,
    )["run_id"]
    planned = admin.call(employment_path + "/shifts", {
        "workday": "2026-04-17", "starts_at": "2026-04-17T09:00:00+08:00", "ends_at": "2026-04-17T17:00:00+08:00",
    }, key="impact-shift", status=201)
    transfer = admin.call(employment_path + "/transfers", cutover, key="transfer")
    assert transfer["previous"] == {"from": "2026-04-01", "until": "2026-04-16", "department_id": department_id}
    assert transfer["next"] == {"from": "2026-04-16", "until": None, "department_id": finance}
    shifts, costs = transfer["impact"]["shifts"], transfer["impact"]["cost_periods"]
    assert [(row["id"], row["workday"]) for row in shifts] == [(planned["shift_id"], "2026-04-17")]
    assert costs == [{"id": cost_period, "period_start": "2026-06-01", "period_end": "2026-07-01", "state": "draft"}]
    impact = employment_path + f"/transfer-impact?assignment_id={transfer['assignment_id']}"
    assert admin.call(impact + "&kind=shifts") == {"shifts": shifts}
    assert admin.call(impact + "&kind=cost_periods") == {"cost_periods": costs}
    assert admin.call(impact + f"&kind=shifts&after={planned['shift_id']}") == {"shifts": []}
    recruiter.call(impact + "&kind=shifts", status=404)
    planning.call(impact + "&kind=cost_periods", status=404)
    admin.call(
        f"{company}/attendance/shifts/{planned['shift_id']}/resolution",
        {"version": 1, "state": "cancelled", "decision_ref": "CANCEL-IMPACT-SHIFT", "explanation": "Planning scenario complete"},
        key="cancel-impact-shift",
    )
    assert admin.call(impact + "&kind=shifts") == {"shifts": []}
    assert admin.call(employment_path + "/transfers", cutover, key="transfer") == transfer
    previous_day = admin.call(employment_path + "?on=2026-04-15")
    next_day = admin.call(employment_path + "?on=2026-04-16")
    assert (previous_day["department_id"], previous_day["position_title"], previous_day["effective_until"]) == (department_id, "Coordinator", "2026-04-16")
    assert (next_day["department_id"], next_day["department_name"], next_day["position_code"]) == (finance, "Finance", "P2")
    assert admin.call(headcount)["occupied"] == 0
    assert admin.call(next_position + "/headcount?on=2026-04-16")["occupied"] == 1
    overlap = admin.call(employment_path + "/transfers", cutover, key="stale-transfer", status=409)
    assert overlap["error"] == "assignment_interval_conflict"
    assert overlap["details"] == {"current_version": 2, "from": "2026-04-16", "until": None}
    renewal = {"version": 1, "contract_ref": "C-002", "effective_from": "2026-05-01", "monthly_minor": 930000}
    invalid = admin.call(employment_path + "/contracts", {**renewal, "effective_from": "2026-05-02"}, key="renew-gap", status=409)
    assert invalid["error"] == "contract_renewal_not_contiguous" and invalid["details"]["available_from"] == "2026-05-01"
    assert admin.call(employment_path + "/contracts", renewal, key="renew")["version"] == 2
    assert [(c["reference"], c["monthly_minor"]) for c in admin.call(employment_path)["contracts"]] == [
        ("C-001", 900000), ("C-002", 930000),
    ]
    actors = attendance_and_leave(admin, origin, credentials, company, employment_path)
    original_payroll = payroll_trial(admin, origin, credentials, company, employment_path, department_id, finance, actors)
    csv_baseline = ("reference,department_id,effective_from,ends_before,fte_bp,monthly_cost_minor\n"
                    f"OPS-APR,{department_id},2026-04-01,2026-05-01,10000,400000\n"
                    f"FIN-APR,{finance},2026-04-16,2026-05-01,10000,300000\n")
    historical_plan = admin.call(plan_url, {"year": 2026, "code": "COST", "name": "April costs",
                                           "previous_revision": 0, "csv": csv_baseline}, key="april-cost-plan", status=201)
    reviewed_plan = admin.call(plan_url, {"year": 2026, "code": "COST", "name": "April costs",
        "previous_revision": 1, "entries": [{"reference": "OPS-APR", "department_id": department_id,
            "effective_from": "2026-04-01", "ends_before": "2026-05-01", "fte_bp": 5000, "monthly_cost_minor": 200000}]},
        key="april-cost-revised", status=201)
    plan_detail = f"{plan_url}/{historical_plan['scenario_id']}/variance"
    actuals = admin.call(f"{plan_url}/{historical_plan['scenario_id']}/variance")["months"]
    april = {r["department_id"]: r for r in actuals if r["period_start"] == "2026-04-01"}
    assert [april[d]["closed_cost_minor"] for d in (department_id, finance)] == [450000, 450000]
    assert [april[d]["occupied_bp"] for d in (department_id, finance)] == [0, 10000]
    assert april[department_id]["variance_cost_minor"] == 50000
    assert april[finance]["variance_cost_minor"] == 450000 - april[finance]["planned_cost_minor"]
    paired = admin.call(plan_detail + f"?compare={reviewed_plan['scenario_id']}")
    assert (paired["scenario_id"], paired["comparison"]["scenario_id"], paired["comparison"]["revision"]) == (
        historical_plan["scenario_id"], reviewed_plan["scenario_id"], 2)
    paired_april = {row["department_id"]: row for row in paired["months"] if row["period_start"] == "2026-04-01"}
    assert paired_april[department_id] == {**april[department_id], "compare_fte_bp": 5000, "compare_cost_minor": 200000}
    assert paired_april[finance] == {**april[finance], "compare_fte_bp": 0, "compare_cost_minor": 0}
    assert admin.call(plan_detail + f"?compare={original['scenario_id']}", status=422)["error"] == "scenario_year_mismatch"
    recruiter.call(plan_detail + f"?compare={reviewed_plan['scenario_id']}", status=404)
    moves = admin.call(company + "/workforce/movements?period=2026-04-01")
    counts = {d["department_id"]: d for d in moves["departments"]}
    assert counts[department_id]["external_fills"] == 1 and counts[department_id]["assignments_ended"] == 1
    assert counts[finance]["internal_fills"] == 1 and counts[finance]["internal_fill_rate"] == 1
    by_position = {r["department_id"]: r for r in moves["positions"]}
    ops_position, finance_position = by_position[department_id], by_position[finance]
    assert (ops_position["position_id"], ops_position["external_fills"], ops_position["transfer_out"], ops_position["separations"]) == (position_id, 1, 1, 0)
    assert (finance_position["internal_fills"], finance_position["external_fills"]) == (1, 0)
    if evidence_dir := os.getenv("HCM_PLANNING_BROWSER_EVIDENCE"):
        from mobility_workbench import check_planning
        check_planning(origin, credentials, company_id, paired, ops_position, Path(evidence_dir))
    performance_cycle(admin, origin, company, credentials, employment_path, original_payroll, actors)
    certificate_path, certificate = employee_services(admin, company, employee["employment_id"], original_payroll, actors[0], department_id)

    target_id = admin.call(
        "/api/companies",
        {"code": "SOUTH", "name": "South Lab", "timezone": "Asia/Shanghai", "currency": "CNY"},
        status=201,
    )["company_id"]
    target = f"/api/companies/{target_id}"
    admin.call(target + "/roles", {"account_id": admin_id, "role": "hr"})
    receiving_email = "receiver@example.test"
    receiving_id = admin.call(
        "/api/accounts", {"email": receiving_email, "display_name": "Receiving HR", "password": password}, status=201,
    )["account_id"]
    admin.call(target + "/roles", {"account_id": receiving_id, "role": "hr"})
    receiving = Session(origin)
    receiving.call("/api/session")
    receiving.call("/api/login", {**credentials, "email": receiving_email})
    receiving.call(employment_path, status=404)
    target_dept = receiving.call(
        target + "/departments", {"code": "SVC", "name": "Service", "effective_from": "2026-04-01"},
        key="receiving-department", status=201,
    )["department_id"]
    target_position = receiving.call(
        target + "/positions",
        {"code": "S", "title": "Service coordinator", "department_id": target_dept, "effective_from": "2026-04-01"},
        key="receiving-position", status=201,
    )["position_id"]
    outbound = employment_path + "/legal-transfers"
    routing = {
        "target_company_id": target_id, "target_position_id": target_position,
        "assignment_version": 2, "effective_from": "2026-04-25",
    }
    legal = admin.call(outbound, routing, key="legal-transfer")
    competing = admin.call(outbound, {**routing, "effective_from": "2026-04-26"}, key="later-transfer")
    outgoing = admin.call(outbound)["outgoing"]
    assert [(row["id"], row["target_company_name"], row["state"]) for row in outgoing] == [
        (legal["transfer_id"], "South Lab", "pending"), (competing["transfer_id"], "South Lab", "pending"),
    ]
    assert [row["id"] for row in admin.call(outbound + f"?after={legal['transfer_id']}")["outgoing"]] == [competing["transfer_id"]]
    receiving.call(outbound, status=404)
    assert receiving.call(target + "/legal-transfers")["incoming"][0]["id"] == legal["transfer_id"]
    receiving.call(target + "/legal-transfers?state=other", status=422)
    transfer_detail = f"{target}/legal-transfers/{legal['transfer_id']}"
    pending = receiving.call(transfer_detail)
    assert (pending["source_company_name"], pending["target_position_code"], pending["requested_by"]) == ("Harbor Lab", "S", admin_id)
    recruiter.call(transfer_detail, status=404)
    admin.call(f"{company}/legal-transfers/{legal['transfer_id']}", status=404)
    acceptance = transfer_detail + "/accept"
    decision = {"decision_ref": "RECEIPT-01", "contract_ref": "C-SOUTH-01", "monthly_minor": 930000}
    assert admin.call(acceptance, decision, key="self-accept", status=409)["error"] == "legal_transfer_requires_receiver"
    assert receiving.call(acceptance, decision, key="receive", status=409)["error"] == "budget_not_found"
    receiving.call(
        f"{target}/positions/{target_position}/budgets",
        {"starts_on": "2026-04-01", "ends_before": "2026-05-01", "capacity": 1},
        key="receiving-budget",
    )
    received = receiving.call(acceptance, decision, key="receive")
    assert receiving.call(acceptance, decision, key="receive") == received
    assert receiving.call(target + "/legal-transfers")["incoming"] == []
    accepted = receiving.call(transfer_detail)
    assert (accepted["state"], accepted["target_employment_id"], accepted["decision_ref"]) == (
        "accepted", received["employment_id"], "RECEIPT-01",
    )
    assert receiving.call(target + "/legal-transfers?state=accepted")["incoming"] == [accepted]
    assert receiving.call(f"{target}/legal-transfers/{competing['transfer_id']}")["stale"] == 1
    outgoing = admin.call(outbound)["outgoing"]
    assert [(row["state"], row["stale"], row["decision_ref"]) for row in outgoing] == [
        ("accepted", 0, "RECEIPT-01"), ("pending", 1, None),
    ]
    received_path = f"{target}/employments/{received['employment_id']}"
    assert receiving.call(received_path)["employee"]["id"] == employee["employee_id"]
    assert receiving.call(received_path + "?on=2026-04-25")["department_id"] == target_dept
    receiving.call(received_path + "?on=2026-04-24", status=404)
    admin.call(employment_path + "?on=2026-04-25", status=404)
    assert admin.call(employment_path + "?on=2026-04-24")["department_id"] == finance
    if evidence := os.getenv("HCM_CONTRACT_EVIDENCE"):
        check_contract_timeline(origin, credentials, company_id, target_id, evidence)
    if evidence := os.getenv("HCM_ORGANIZATION_EVIDENCE"):
        check_organization_snapshot(origin, credentials, company_id, target_id, evidence)
    employee_session = original_payroll[2]
    assert employee_session.call(certificate_path)["outcome"]["ends_before"] is None
    barred = employee_session.call(company + "/employee/requests", {**certificate, "reference": "AFTER-TRANSFER"}, key="old-employment-request", status=409)
    assert barred["error"] == "employee_request_requires_active_employment"
    retro_trial(company, original_payroll, department_id)
    admin.call(target + "/roles", {"account_id": receiving_id, "role": "payroll_reviewer"})
    payslip_inquiries(company, original_payroll, actors[0], receiving, target)
    verify_group_isolation(origin, credentials, company, original_payroll[4], original_payroll[5])
    group_costs = "/api/payroll/department-costs?period_start=2026-04-01"
    assert receiving.call(group_costs)["companies"] == []
    receiving.call(original_payroll[4] + "/department-costs", status=404)
    archived_download = departure(admin, origin, credentials, target, employee_session, received["employment_id"], company)
    verify_export_audit(login["group_id"], archived_download)
    archived_company, = [entry for entry in employee_session.call("/api/workspace")["companies"] if entry["id"] == target_id]
    assert archived_company["archive"] and archived_company["roles"] == []
    former_employment, = admin.call(target + "/employments")["employments"]
    assert former_employment["id"] == received["employment_id"] and former_employment["ends_before"] == "2026-05-16"
    employee_session.call(target + "/employments", status=404)

    recruiter.call("/api/logout", {})
    recruiter.call(app, status=401)
    print("HTTP recruitment, employment, attendance, leave, payroll, performance, offboarding and archived payslip flows passed.")


if __name__ == "__main__":
    if not re.search(r"(?:^mysql:|;)dbname=hcm_test_[A-Za-z0-9_]+(?:;|$)", os.getenv("HCM_DSN", "")):
        sys.exit("Use a dedicated hcm_test_* database.")
    if len(sys.argv) != 2:
        sys.exit("Usage: python tests/http_smoke.py http://127.0.0.1:8080")
    group_code = "http-" + secrets.token_hex(5)
    create_group(group_code, "Fixture-hcm-pass-99")
    run(sys.argv[1].rstrip("/"), group_code)
