import { button, empty, facts, field, node, panel, reference, table } from "./workspace-ui.js";

const roles = { employee: "新员工", manager: "直属经理", onboarding_support: "入职支持" };
const states = {
    awaiting_documents: "待资料", ready: "待生效", effective: "已生效", cancelled: "已取消",
    held: "预占", filled: "实占", released: "已释放", assigned: "待完成", failed: "分派失败", completed: "已完成",
};
const historyLabels = {
    created: "创建计划", documents: "核对资料", reschedule: "改期", cancel: "取消", effective: "入职生效",
    cancelled: "释放编制并取消", identity: "更正人员对应关系", support: "指定支持人员",
    task_assigned: "分派待办", task_failed: "待办分派失败", task_completed: "完成待办",
};
const apiRoot = (ctx) => `${ctx.base}/onboarding`;
const number = (title, name, options = {}) => field(title, name, { type: "number", min: 1, ...options });
const start = (title, name, value, options = {}) => field(title, name, { type: "date", value, ...options });
const hr = (company) => company.roles.includes("hr");
const taskOwner = (company) => company.roles.some((role) => Object.hasOwn(roles, role));
export const onboardingPages = [
    { id: "onboarding", label: "待入职工作区", allow: hr, load: board },
    { id: "onboarding-tasks", label: "入职待办", allow: taskOwner, load: myTasks },
];

async function board(ctx, route = {}) {
    const root = apiRoot(ctx);
    if (route.approval) return approval(ctx, route.approval);
    if (route.plan) return plan(ctx, route.plan);
    if (route.offer) return createPlan(ctx, route.offer);
    if (route.templates) return templates(ctx);
    if (ctx.current()) ctx.tools(button("任务模板", () => ctx.go({ templates: true })));
    const due = ctx.form([], [["run", "处理到期入职"]], (_, data, key) => ctx.request(`${root}/due`, data, key), (result) => ctx.go({
        batch: result,
    }));
    const batch = route.batch;
    return [
        panel("按法人业务日期生效", due, ...(batch ? [
            facts([["业务日期", batch.business_date], ["本批处理", batch.results.length]]),
            table(["计划", "处理结果", "已分派", "待重试"], batch.results.map((item) => [
                item.plan_id, states[item.state] ?? item.error, item.tasks?.assigned, item.tasks?.failed,
            ])),
            ...(batch.next_after ? [ctx.form([], [["run", "处理下一批"]],
                (_, data, key) => ctx.request(`${root}/due`, { after: batch.next_after }, key),
                (result) => ctx.go({ batch: result }))] : []),
        ] : [])),
        ...await Promise.all([
            ctx.list("批准招聘编制", `${root}/approvals`, "approvals", ["岗位", "成本中心", "审批版本", "批准期间", ""], (item) => [
                item.position_code, item.department_id, item.revision, `${item.starts_on} 至 ${item.ends_before}（不含）`,
                button("查看编制账", () => ctx.go({ approval: item.id })),
            ], "暂无已批准的全职编制。"),
            ctx.list("已接受录用", `${root}/offers`, "offers", ["候选人", "入职日", "编制编号", "预占凭据", ""], (item) => [
                item.display_name, item.effective_on, item.approval_id, item.slot_id, button("创建入职计划", () => ctx.go({ offer: item })),
            ], "暂无待建计划的已接受录用。"),
            ctx.list("入职计划", `${root}/plans`, "plans", ["候选人", "入职日", "地点 / 模板版本", "状态", "分派失败", ""], (item) => [
                item.display_name, item.starts_on, `${item.site} / ${item.template_revision}`, states[item.state], item.failed_tasks,
                button("查看入职计划", () => ctx.go({ plan: item.id })),
            ], "暂无入职计划。"),
        ]),
    ];
}

async function approval(ctx, id) {
    const url = `${apiRoot(ctx)}/approvals/${id}`;
    const data = await ctx.request(url);
    const item = data.approval;
    if (ctx.current()) ctx.tools(button("返回待入职", () => ctx.go()));
    const publish = ctx.form([
        start("计划到岗日", "proposed_start", item.starts_on, { min: item.starts_on }),
        field("招聘原因", "justification", { multiline: true, wide: true, maxLength: 600 }),
    ], [["publish", "发布招聘单"]], (_, body, key) => ctx.request(`${url}/requisitions`, { ...body, approval_revision: item.revision }, key),
    (result) => ctx.go({ approval: id }, `招聘单 #${result.requisition_id} 已发布。`));
    return [
        panel(`招聘编制 #${id}`, facts([
            ["岗位编号", item.position_id], ["成本中心", item.department_id], ["审批版本", item.revision],
            ["批准起日", item.starts_on], ["批准截止（不含）", item.ends_before], ["审批人", item.approved_by],
            ["批准", data.approved], ["空缺", data.vacant], ["预占", data.held], ["实占", data.filled],
        ])),
        panel("招聘单", table(["编号", "到岗日", "原因", ""], data.requisitions.map((req) => [
            req.id, req.proposed_start, req.justification, button("进入招聘单", () => ctx.navigate("recruitment", {
                position: req.position_id, requisition: req.id, on: req.proposed_start, title: `岗位 #${req.position_id}`,
            })),
        ])), publish),
        panel("占用与释放凭据", table(["槽位", "到岗日", "状态", "录用决定", "内部异动", "任职记录", ""], data.occupancy.map((row) => [
            row.slot_id, row.starts_on, states[row.status], row.decision_ref, row.move_id, row.assignment_id,
            row.onboarding_id ? button("入职回执", () => ctx.go({ plan: row.onboarding_id })) : null,
        ]))),
    ];
}

async function templates(ctx) {
    const root = apiRoot(ctx);
    if (ctx.current()) ctx.tools(button("返回待入职", () => ctx.go()));
    const inputs = node("fieldset", null, "wide form-grid");
    inputs.append(node("legend", "第一天的任务步骤"));
    const form = ctx.form([
        number("岗位编号", "position_id"), reference("入职地点代码", "site"), number("上一版本", "previous_revision", { min: 0, value: 0 }), inputs,
    ], [["save", "发布任务模板"]], (_, body, key) => {
        const steps = [...inputs.querySelectorAll("[data-step]")].map(({ dataset }) => ({
            code: body[`code_${dataset.step}`], title: body[`title_${dataset.step}`],
            owner_role: body[`role_${dataset.step}`], due_offset: body[`offset_${dataset.step}`],
        }));
        return ctx.request(`${root}/templates`, {
            position_id: body.position_id, site: body.site, previous_revision: body.previous_revision, steps,
        }, key);
    }, (result) => ctx.go({ templates: true }, `模板 ${result.site} 第 ${result.revision} 版已发布。`));
    let sequence = 0;
    const add = (role = "employee") => {
        const id = ++sequence;
        const entry = node("div", null, "wide form-grid");
        entry.dataset.step = id;
        entry.append(reference("步骤代码", `code_${id}`), field("任务标题", `title_${id}`, { maxLength: 160 }),
            field("任务角色", `role_${id}`, { choices: Object.entries(roles), value: role }),
            number("入职后截止天数", `offset_${id}`, { min: 0, max: 90, value: 0 }),
            button("移除此步骤", () => entry.remove()));
        inputs.insertBefore(entry, more);
    };
    const more = button("增加步骤", () => add());
    inputs.append(more);
    add();
    return [
        await ctx.list("已发布模板", `${root}/templates`, "templates", ["编号", "岗位", "地点", "版本", "任务步骤"], (row) => [
            row.id, row.position_id, row.site, row.revision, row.steps.map((item) => `${roles[item.owner_role]} · ${item.title}`).join("、"),
        ], "暂无模板。"),
        panel("发布任务模板", form),
    ];
}

async function createPlan(ctx, offer) {
    const root = apiRoot(ctx);
    const result = await ctx.request(`${root}/templates`);
    const options = result.templates.filter((row) => row.position_id === offer.position_id).map((row) => [row.id, `${row.site} · 版本 ${row.revision}`]);
    if (ctx.current()) ctx.tools(button("返回待入职", () => ctx.go()));
    const template = options.length && result.templates.length < 100
        ? field("地点与模板版本", "template_id", { choices: options })
        : number("任务模板编号", "template_id");
    return [
        panel(offer.display_name, facts([["录用编号", offer.id], ["录用版本", offer.version], ["入职日", offer.effective_on], ["预占凭据", offer.slot_id]])),
        panel("创建入职计划", ctx.form([
            template, reference("员工编号", "employee_code"), reference("合同编号", "contract_ref"),
            number("新员工账号", "employee_account"), number("直属经理账号", "manager_account"),
            number("支持人员账号（可空）", "support_account", { required: false }),
        ], [["create", "保存入职计划"]], (_, body, key) => ctx.request(`${root}/plans`, {
            ...body, position_id: offer.position_id, offer_id: offer.id, offer_version: offer.version,
            support_account: body.support_account || undefined,
        }, key), (record) => ctx.go({ plan: record.plan_id }, "已建立待资料计划。"))),
    ];
}

async function plan(ctx, id) {
    const root = `${apiRoot(ctx)}/plans/${id}`;
    const data = await ctx.request(root);
    const item = data.plan;
    if (ctx.current()) ctx.tools(button("返回待入职", () => ctx.go()));
    const actions = [];
    const edit = (name, label, fields, notice, warning = false) => ctx.form(fields, [[name, label, warning]], (_, body, key) =>
        ctx.request(`${root}/${name}`, { ...body, revision: item.revision }, key), () => ctx.go({ plan: id }, notice));
    if (["awaiting_documents", "ready"].includes(item.state)) {
        actions.push(edit("documents", "核对资料", [reference("资料核对凭据", "document_ref")], "资料已齐备。"),
            edit("reschedule", "改期", [start("新入职日", "starts_on", item.starts_on)], "入职日期与预占已更新。"),
            edit("identity", "更正人员对应", [
                reference("员工编号", "employee_code"), number("员工账号", "employee_account", { value: item.employee_account }),
                number("直属经理账号", "manager_account", { value: item.manager_account }),
            ], "人员对应已更新。"),
            edit("cancel", "取消并释放编制", [reference("取消决定编号")], "计划已取消，预占编制已释放。", true));
    }
    if (item.state !== "cancelled") {
        actions.push(edit("support", "保存支持人员", [number("支持人员账号", "support_account", { value: item.support_account })], "支持人员已保存。"));
    }
    if (item.state === "ready" || item.state === "effective") {
        actions.push(edit("activate", item.state === "ready" ? "办理入职生效" : "重试未分派任务", [], "已回读任职和待办。"));
    }
    return [
        panel(`入职计划 #${id}`, facts([
            ["状态", states[item.state]], ["入职日", item.starts_on], ["录用版本", item.offer_version],
            ["模板编号", item.template_id], ["资料核对凭据", item.document_ref], ["任职编号", item.employment_id],
        ])),
        ...(actions.length ? [panel("办理计划", ...actions)] : []),
        panel("入职任务", table(["步骤", "任务", "负责人", "截止日", "状态", "凭据"], data.tasks.map((row) => [
            row.step_code, row.title, row.owner_id ? `${roles[row.owner_role]} #${row.owner_id}` : roles[row.owner_role],
            row.due_on, states[row.state], row.evidence_ref ?? (row.failure ? "未配置可用账号" : null),
        ]))),
        panel("办理历史", table(["事项", "操作人", "时间", "凭据"], data.history.map((row) => {
            const info = JSON.parse(row.facts);
            const receipt = info.assignment_id ? `任职 #${info.assignment_id} · 编制版本 ${info.approval_revision}`
                : info.prior_starts_on ? `${info.prior_starts_on} → ${info.starts_on}` : info.step_code ?? info.decision_ref;
            return [historyLabels[row.action] ?? row.action, row.actor_id, row.occurred_at, receipt];
        }))),
    ];
}

function myTasks(ctx) {
    const root = `${apiRoot(ctx)}/tasks`;
    const render = (rows) => {
        if (!rows.length) return empty("当前没有分派给你的入职待办。");
        const cards = node("div", null, "candidate-cards");
        for (const item of rows) {
            const card = node("article", null, "candidate-card");
            card.append(node("h3", item.title), facts([
                ["地点", item.site], ["截止日", item.due_on], ["状态", states[item.state]], ["办结凭据", item.evidence_ref],
            ]));
            if (item.state === "assigned") card.append(ctx.form([reference("办结凭据", "evidence_ref")], [["complete", "完成任务"]],
                (_, body, key) => ctx.request(`${root}/${item.id}/complete`, body, key), () => ctx.go(undefined, "入职任务已完成。")));
            cards.append(card);
        }
        return cards;
    };
    return ctx.list("分派给我的任务", root, "tasks", null, null, null, { render }).then((value) => [value]);
}
