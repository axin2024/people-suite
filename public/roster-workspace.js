import { button, empty, facts, field, money, panel, table, today } from "./workspace-ui.js";

const has = (...roles) => (company) => company?.roles.some((role) => roles.includes(role));
export const rosterPages = [
    { id: "stores", label: "门店排班", allow: has("manager", "hr"), load: management },
    { id: "my-roster", label: "我的班次与替补", allow: has("employee"), load: employee },
    { id: "store-costs", label: "门店工时成本", allow: has("payroll_maker", "payroll_reviewer"), load: costs },
];
const label = {
    offered: "待借入店确认", active: "借调中", revoked: "已撤回", draft: "草案", published: "已发布",
    missing_out: "漏下班卡", no_punches: "没有打卡", cross_midnight: "跨午夜", over_plan: "超过计划时数",
    outside_schedule: "超出排班时间", repeated_in: "连续上班卡", out_without_in: "缺上班卡",
    insufficient_rest_or_shift_overlap: "班次重叠或休息不足", outside_worker_availability: "超出可工作时段",
    worker_not_qualified_for_store: "岗位或借调不匹配", worker_on_leave: "员工已请假",
};
const date = (title, name, value) => field(title, name, { type: "date", value });
const num = (title, name, min, value) => field(title, name, { type: "number", min, value });
const select = (title, name, choices, value) => field(title, name, { choices, value });
const optional = (title, name) => field(title, name, { type: "number", min: 1, required: false });
const monday = (value) => {
    const day = new Date(value + "T00:00:00Z");
    day.setUTCDate(day.getUTCDate() - (day.getUTCDay() + 6) % 7);
    return day.toISOString().slice(0, 10);
};
const root = (ctx) => ctx.base + "/rosters";
const localZone = Intl.DateTimeFormat().resolvedOptions().timeZone;
const localStamp = (epoch) => {
    if (!epoch) return "";
    const instant = new Date(epoch * 1000);
    return new Date(instant.getTime() - instant.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
};
const instant = (title, name, epoch) => field(title + "（" + localZone + "）", name, { type: "datetime-local", value: localStamp(epoch) });
const when = (ctx, epoch) => new Date(epoch * 1000).toLocaleString("zh-CN", { timeZone: ctx.company.timezone, hour12: false });
const span = (ctx, item) => when(ctx, item.starts_at) + " – " + when(ctx, item.ends_at);
const choices = (rows, title) => rows.map((row) => [row.id, title(row)]);
const nameOf = (rows, id) => rows.find((row) => row.id === id)?.name ?? "#" + id;
const requestForm = (ctx, fields, caption, path, extra, done) => ctx.form(fields, [["save", caption]], (_, raw, key) => {
    const data = { ...extra };
    for (const [name, value] of Object.entries(raw)) {
        if (value === "") continue;
        data[name] = ["starts_at", "ends_at", "actual_in", "actual_out"].includes(name)
            ? new Date(value).toISOString().replace(/\.\d{3}Z$/, "Z") : value;
    }
    return ctx.request(root(ctx) + path, data, key);
}, done);
const weekOf = (ctx, route) => route.week ?? monday(today(ctx.company));
const directory = (ctx, week) => ctx.request(root(ctx) + "/directory?week_start=" + week);
const weekPicker = (ctx, week) => ctx.form([date("排班周", "week", week)], [["load", "查看该周"]], (_, data) => monday(data.week),
    (value) => ctx.go({ week: value }));

async function management(ctx, route = {}) {
    const week = weekOf(ctx, route);
    if (route.shift) return shiftHours(ctx, route, false);
    const data = await directory(ctx, week);
    if (route.roster) return board(ctx, route, data);
    const managed = data.stores.filter((s) => s.managed);
    const stores = choices(managed, (s) => s.name);
    const refresh = () => ctx.go({ week });
    const store = (id) => nameOf(data.stores, id);
    const rows = [panel("排班周", weekPicker(ctx, week)), panel("门店班表", table(["门店", "周一起始", "状态", "版本", ""], data.rosters.map((r) => [
        store(r.store_id), r.week_start, label[r.state], r.version, button("打开班表 #" + r.id, () => ctx.go({ week: r.week_start, roster: r.id })),
    ]), "所选周及上一周暂无班表。"))];
    if (managed.length) {
        rows.push(panel("建立周班表", requestForm(ctx, [
            select("门店", "store_id", stores), num("最少连续休息分钟", "rest_minutes", 0, 600),
            field("复制需求模板", "copy_roster_id", { choices: [["", "空白班表"], ...choices(data.rosters, (r) => store(r.store_id) + " · " + r.week_start)], required: false }),
        ], "建立草案", "", { week_start: week }, (r) => ctx.go({ week, roster: r.id }))));
    }
    if (data.employees.length && data.stores.length > 1) {
        rows.push(panel("发起跨店借调", requestForm(ctx, [
            select("原任职员工", "employment_id", choices(data.employees, (e) => store(e.store_id) + " · " + e.display_name)),
            select("借出店", "home_store", stores), select("借入店", "receiving_store", choices(data.stores, (s) => s.name)),
            select("接收岗位", "position_id", choices(data.positions, (p) => store(p.store_id) + " · " + p.title)),
            date("借调首日", "starts_on", week), date("借调末日（含）", "ends_on", week),
            num("借出店承担比例（万分比）", "home_share_bps", 0, 6000),
        ], "提交借调", "/loans", {}, refresh)));
    }
    rows.push(panel("本周借调", table(["员工", "借出 → 借入", "有效期", "状态", "操作"], data.loans.map((l) => {
        const approve = l.state === "offered" && managed.some((s) => s.id === l.receiving_store);
        const revoke = l.state !== "revoked" && managed.some((s) => s.id === l.home_store);
        const actions = document.createElement("div");
        if (approve) actions.append(requestForm(ctx, [], "确认借入", "/loans/" + l.id + "/approve", {}, refresh));
        if (revoke) actions.append(requestForm(ctx, [], "撤回借调", "/loans/" + l.id + "/revoke", {}, refresh));
        return [l.display_name, store(l.home_store) + " → " + store(l.receiving_store), l.starts_on + " 至 " + l.ends_on, label[l.state], actions];
    }), "本周没有借调记录。")));
    if (ctx.company.roles.includes("hr") && data.managers.length && stores.length) {
        rows.push(panel("门店经理授权", requestForm(ctx, [select("授权门店", "store_id", stores),
            select("经理账号", "account_id", choices(data.managers, (a) => a.display_name)), select("权限", "allowed", [[1, "授予"], [0, "收回"]])],
        "保存授权", "/managers", {}, refresh)));
    }
    return rows;
}

async function board(ctx, route, data) {
    const id = route.roster;
    const card = await ctx.request(root(ctx) + "/" + id);
    const draft = card.state === "draft";
    const positions = choices(data.positions.filter((p) => p.store_id === card.store_id), (p) => p.title + " · " + p.code);
    const workers = new Map(data.employees.filter((e) => e.store_id === card.store_id).map((e) => [e.id, e.display_name]));
    for (const loan of data.loans.filter((l) => l.receiving_store === card.store_id && l.state === "active")) workers.set(loan.employment_id, loan.display_name);
    const positionName = (id) => positions.find(([key]) => key === id)?.[1] ?? "#" + id;
    const routeBase = { week: card.week_start, roster: id };
    const refresh = () => ctx.go(routeBase);
    const command = (fields, title, suffix, extra = {}, done = refresh) => requestForm(ctx, fields, title, "/" + id + "/" + suffix, { version: card.version, ...extra }, done);
    ctx.tools(button("返回门店", () => ctx.go({ week: card.week_start })));
    const rows = [panel(nameOf(data.stores, card.store_id) + " · " + card.week_start, facts([
        ["班表", "#" + id], ["版本", card.version], ["状态", label[card.state]], ["最少休息", card.rest_minutes + " 分钟"], ["门店时区", card.timezone],
    ])), panel("半小时用工需求", table(["开始", "岗位", "需要", "已排", "缺口"], card.intervals.map((x) => [
        when(ctx, x.starts_at), positionName(x.position_id), x.required_count, x.assigned_count, x.gap,
    ]), "尚未填写用工需求。"))];
    if (draft && positions.length) {
        rows.push(panel("调整需求", command([select("需求岗位", "position_id", positions), instant("需求开始", "starts_at"),
            instant("需求结束", "ends_at"), num("所需人数", "required_count", 0, 1)], "保存需求", "demand")));
        rows.push(panel("生成候选班表", command([], "生成候选班次", "generate", {}, (result) => ctx.go({ ...routeBase, generated: result }))));
        if (route.generated) rows.push(panel("生成结果", facts([["已安排", route.generated.assigned]]),
            table(["空班", "候选冲突"], route.generated.vacancies.map((v) => [v.slot_id, v.conflicts.map((c) => label[c.reason] ?? c.reason).join("、") || "无合资格员工"]), "本次生成无空缺。")));
        const chosen = card.slots.find((s) => s.id === route.slot);
        rows.push(panel(chosen ? "修改班次 #" + chosen.id : "手工添加班次", command([
            select("班次岗位", "position_id", positions, chosen?.position_id), field("安排员工", "employment_id", {
                choices: [["", "留作空班"], ...workers], required: false, value: chosen?.employment_id ?? "" }),
            instant("上班", "starts_at", chosen?.starts_at), instant("下班", "ends_at", chosen?.ends_at), num("休息分钟", "break_minutes", 0, chosen?.break_minutes ?? 0),
        ], "保存班次", "slot", chosen ? { slot_id: chosen.id } : {})));
    }
    rows.push(panel("班次明细", table(["班次", "岗位", "班段", "员工", "操作"], card.slots.map((s) => [
        s.id, positionName(s.position_id), span(ctx, s), s.employment_id ? workers.get(s.employment_id) ?? "#" + s.employment_id : "空缺",
        draft ? button("修改班次", () => ctx.go({ ...routeBase, slot: s.id })) : s.shift_id
            ? button("查看工时", () => ctx.go({ ...routeBase, shift: s.shift_id })) : "待认领",
    ]), "尚无班次。")));
    if (draft && card.slots.length) rows.push(panel("发布给员工", command([], "发布班表", "publish")));
    return rows;
}

async function employee(ctx, route = {}) {
    const week = weekOf(ctx, route);
    if (route.shift) return shiftHours(ctx, route, true);
    const data = await directory(ctx, week);
    const own = data.own.find((e) => e.id === Number(route.person)) ?? data.own[0];
    const cards = [panel("排班周", weekPicker(ctx, week))];
    if (!own) return [...cards, panel("我的任职", empty("本周没有关联的任职。"))];
    const refresh = () => ctx.go({ week, person: own.id });
    if (data.own.length > 1) cards.push(panel("我的任职", ctx.form([select("任职", "person", choices(data.own, (e) => e.display_name + " #" + e.id), own.id)],
        [["select", "切换任职"]], (_, value) => value.person, (person) => ctx.go({ week, person }))));
    const [mine, open] = await Promise.all([
        ctx.request(root(ctx) + "/mine?week_start=" + week), ctx.request(root(ctx) + "/vacancies?week_start=" + week + "&employment_id=" + own.id),
    ]);
    cards.push(panel("我的已发布班次", table(["班次", "班段（" + ctx.company.timezone + "）", "版本", "操作"], mine.slots.filter((s) => s.employment_id === own.id).map((s) => [
        s.shift_id, span(ctx, s), s.version, button("工时与换班 #" + s.shift_id, () => ctx.go({ week, person: own.id, shift: s.shift_id, slot: s.slot_id })),
    ]), "本周尚无已发布班次。")));
    cards.push(panel("可认领空班", table(["门店", "班段", "休息", ""], open.slots.map((s) => [
        s.store_name, span(ctx, s), s.break_minutes + " 分钟", requestForm(ctx, [], "认领班次 #" + s.id, "/slots/" + s.id + "/claim", { employment_id: own.id }, refresh),
    ]), "当前没有符合可用时段、岗位和休息要求的空班。")));
    cards.push(panel("可工作时段", requestForm(ctx, [instant("可工作开始", "starts_at"), instant("可工作结束", "ends_at"),
        select("时段操作", "available", [[1, "登记"], [0, "撤销同一时段"]])], "保存可用时段", "/availability", { employment_id: own.id }, refresh)));
    return cards;
}

async function shiftHours(ctx, route, own) {
    const path = "/shifts/" + route.shift;
    const item = await ctx.request(root(ctx) + path + "/hours");
    const refresh = () => ctx.go(route);
    const back = () => ctx.go({ week: route.week, roster: route.roster, person: route.person });
    ctx.tools(button("返回班表", back));
    const cards = [panel("班次 #" + item.shift_id, facts([
        ["工作日", item.workday], ["任职", "#" + item.employment_id], ["计划净工时", item.planned_minutes + " 分钟"],
        ["休息", item.break_minutes + " 分钟"], ["打卡净工时", item.clock_minutes + " 分钟"],
        ["提示", item.flags.map((x) => label[x] ?? x).join("、") || "打卡完整"], ["核准分钟", item.review?.worked_minutes], ["核准版次", item.review?.revision],
    ])), panel("打卡记录", table(["编号", "方向", "门店时间"], item.punches.map((p) => [p.id, p.direction === "in" ? "上班" : "下班", when(ctx, p.punched_at)]), "尚无打卡记录。"))];
    if (item.correction) cards.push(panel("待核工时补正 #" + item.correction.id, facts([["实际上班", when(ctx, item.correction.actual_in)],
        ["实际下班", when(ctx, item.correction.actual_out)], ["原因", item.correction.reason]])));
    if (own) {
        cards.push(panel("补正工时", requestForm(ctx, [instant("实际上班", "actual_in", item.correction?.actual_in),
            instant("实际下班", "actual_out", item.correction?.actual_out), field("补正原因", "reason")], "提交工时补正", path + "/correct",
        { attendance_version: item.attendance_version }, refresh)));
        if (route.slot && item.starts_at > item.observed_at) {
            const leave = ctx.form([field("假别代码", "kind", { value: "annual" }), num("请假分钟", "minutes", 1, item.planned_minutes),
                field("申请编号", "reference"), field("请假原因", "reason")], [["leave", "提交请假"]],
            (_, raw, key) => ctx.request(ctx.base + "/employments/" + item.employment_id + "/leave", { ...raw, workday: item.workday }, key),
            (r) => ctx.go({ ...route, leave: r.leave_id }, "已提交请假 #" + r.leave_id));
            cards.push(panel("本班请假", leave), panel("交出班次", requestForm(ctx, [
                field("关联请假单（选填）", "leave_id", { type: "number", min: 1, required: false, value: route.leave }),
                optional("指定替班任职编号（留空公开）", "target_employment_id"), field("换班原因", "reason"),
            ], "交出班次供认领", "/slots/" + route.slot + "/release", { employment_id: item.employment_id, shift_id: item.shift_id }, back)));
        }
    } else {
        cards.push(panel("经理核准", requestForm(ctx, [field("核准依据", "reason")], "核准工时", path + "/approve-hours",
            { attendance_version: item.attendance_version, ...(item.correction ? { correction_id: item.correction.id } : {}) }, refresh)));
    }
    return cards;
}

async function costs(ctx, route = {}) {
    const month = route.month ?? today(ctx.company).slice(0, 7) + "-01";
    const [data, report] = await Promise.all([directory(ctx, monday(month)), ctx.request(root(ctx) + "/costs?period_start=" + month)]);
    const maker = has("payroll_maker")(ctx.company);
    const period = ctx.form([field("成本月份", "month", { type: "month", value: month.slice(0, 7) })], [["select", "查看月份"]],
        (_, raw) => raw.month + "-01", (selected) => ctx.go({ month: selected }));
    const store = (id) => nameOf(data.stores, id);
    const refresh = () => ctx.go({ month });
    const rows = [panel("成本期间", period),
        panel("已批准待结算", table(["工时核定", "班次 / 任职", "工作日", "分钟", "操作"], report.pending.map((p) => [
            p.review_id, p.shift_id + " / " + p.employment_id, p.workday, p.worked_minutes,
            maker ? requestForm(ctx, [], "结算 #" + p.review_id, "/reviews/" + p.review_id + "/post", {}, refresh) : "待制单",
        ]), "本月没有待结算工时。")),
        panel("两店分摊明细", table(["记录 / 原记录", "班次 / 原任职", "来源月", "入账月", "核定工时", "岗位时薪", "借出店", "接收店"], report.entries.map((r) => [
            "#" + r.id + (r.original_entry_id ? " / #" + r.original_entry_id : ""), r.shift_id + " / " + r.employment_id, r.source_period, r.posting_period,
            r.worked_minutes + " 分钟 · v" + r.revision, money(ctx.company, r.hourly_minor),
            store(r.home_store) + " " + money(ctx.company, r.home_minor), store(r.receiving_store) + " " + money(ctx.company, r.receiving_minor),
        ]), "本月尚无分摊。"))];
    if (maker && data.positions.length) rows.push(panel("登记岗位时薪", requestForm(ctx, [
        select("岗位", "position_id", choices(data.positions, (p) => store(p.store_id) + " · " + p.title + " · " + p.code)),
        date("费率生效日", "starts_on", month), num("每小时费率（最小货币单位）", "hourly_minor", 0, 4000),
    ], "登记费率", "/rates", {}, (r) => ctx.go({ month }, "已登记费率 #" + r.rate_id))));
    return rows;
}
