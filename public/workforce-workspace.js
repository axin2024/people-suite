import { button, facts, field, money, node, panel, reference, table, today } from "./workspace-ui.js";

const has = (company, ...roles) => roles.some((role) => company.roles.includes(role));
const number = (label,name,value,min=1,max) => field(label,name,{type:"number",value,min,max});
const states = {submitted:"等待人力复核",reviewed:"等待财务审批",adjustment:"待调整",approved:"预算已锁定"};
const fte = (bp) => (Number(bp)/10000).toLocaleString("zh-CN",{maximumFractionDigits:4});
const note = () => field("办理意见","reason",{wide:true,multiline:true,maxLength:400});
const month = (value) => field("起始月份","start_month",{type:"month",value:value?.slice(0,7)});
const asDate = (body) => ({...body,start_month:body.start_month+"-01"});
const terms = (r={}) => [month(r.start_month),number("连续月数","months",r.months??6,1,12),
    number("全职当量（万分比）","fte_bp",r.fte_bp??10000,1,10000),
    number("每月成本（货币最小单位）","monthly_minor",r.monthly_minor,0),field("职级","grade",{value:r.grade})];

export const workforcePages = [
    {id:"planning",label:"年度编制情景",allow:(c)=>has(c,"hr","payroll_reviewer"),load:planning},
    {id:"position-budget",label:"部门岗位预算",allow:(c)=>has(c,"hr","manager","payroll_reviewer"),load:budgets},
    {id:"monthly-mobility",label:"月度岗位流动",allow:(c)=>has(c,"hr","payroll_reviewer"),load:movementReport},
];

async function movementReport(ctx,route={}) {
    const period=route?.period??today(ctx.company).slice(0,7);
    const result=await ctx.request(ctx.base+"/workforce/movements?period="+encodeURIComponent(period+"-01"));
    const currentDepartments=result.departments.filter(row=>!route.department||row.department_id===route.department);
    const vacancies=result.vacancies.filter(row=>!route.department||row.department_id===route.department);
    const positions=result.positions.filter(row=>!route.department||row.department_id===route.department);
    const select=ctx.form([field("报告月份","period",{type:"month",value:period})],[["view","查看月份"]],async (_,b)=>b.period,p=>ctx.go({...route,period:p}));
    const context=panel("报告月份",select,facts([["部门",route.department?currentDepartments[0]?.department??"#"+route.department:"全部"],
        ["数据截至",result.as_of]]));
    if (route.scenario) context.append(button("返回编制情景",()=>ctx.navigate("planning",{...route.scenario,period})));
    return [context,
        panel("实际任职变动",table(["部门","内部到岗","外部入职","原任职结束","内部填补率","内部岗位空缺天数"],currentDepartments.map(r=>
            [r.department,r.internal_fills,r.external_fills,r.assignments_ended,r.internal_fill_rate==null?"—":(r.internal_fill_rate*100).toFixed(2)+"%",r.vacant_days]))),
        panel("岗位变动来源",node("p","按生效日期统计。调任在原岗位结束一条任职，在新岗位开始另一条任职。"),
            table(["岗位","岗位编号","外部入职","内部到岗","调出或任职更换","离职","其他任职结束"],positions.map(r=>
                [r.title,r.position_id,r.external_fills,r.internal_fills,r.transfer_out,r.separations,r.other_ended]))),
        panel("空缺天数明细",table(["岗位","空缺起日","截止日（不含）","本月天数"],vacancies.map(r=>[r.title,r.from,r.ends_before,r.vacant_days])))];
}

async function planning(ctx, route={}) {
    const url=ctx.base+"/workforce/scenarios";
    if (route?.id) {
        const plan=await ctx.request(url+"/"+route.id);
        const varianceUrl=url+"/"+route.id+"/variance";
        const actual=await ctx.request(varianceUrl+(route.compare?"?compare="+encodeURIComponent(route.compare):""));
        const other=actual.comparison;
        const period=route.period??"all";
        const inMonth=row=>period==="all"||row.period_start.slice(0,7)===period;
        const months=Array.from({length:12},(_,index)=>plan.plan_year+"-"+String(index+1).padStart(2,"0"));
        const selectMonth=ctx.form([field("查看月份","period",{choices:[["all","全年"],...months.map(p=>[p,p])],value:period})],
            [["show","应用月份"]],async (_,b)=>b.period,p=>ctx.go({...route,period:p}));
        const compare=ctx.form([number("同年度对比情景编号","id",route.compare)],[["compare","比较"]],
            async (_,body)=>{const b=await ctx.request(url+"/"+body.id);if (b.plan_year!==plan.plan_year) throw new Error("请选择同年度情景。");return b;},
            (b)=>ctx.go({...route,compare:b.scenario_id}));
        const visible=actual.months.filter(inMonth);
        const maxVariance=visible.reduce((largest,r)=>Math.max(largest,Math.abs(r.variance_fte_bp)),1);
        const signedFte=(bp)=>(bp>0?"+":"")+fte(bp);
        const rows=visible.map(r=>{
            const rowPeriod=r.period_start.slice(0,7);
            const variance=button(signedFte(r.variance_fte_bp)+" FTE",()=>
                ctx.navigate("monthly-mobility",{period:rowPeriod,department:r.department_id,scenario:route}),"subtle variance-button");
            variance.setAttribute("aria-label",`${r.department} ${rowPeriod} 人数偏差 ${signedFte(r.variance_fte_bp)} FTE，查看岗位变动`);
            const track=node("span",null,"variance-track");
            const bar=node("span",null,"variance-bar");
            bar.style.width=(Math.abs(r.variance_fte_bp)/maxVariance*100)+"%";
            if (r.variance_fte_bp<0) bar.classList.add("variance-negative");
            track.setAttribute("aria-hidden","true");
            track.append(bar);
            variance.append(track);
            return [r.department,rowPeriod,fte(r.planned_fte_bp),
                ...(other?[fte(r.compare_fte_bp),signedFte(r.planned_fte_bp-r.compare_fte_bp)]:[]),
                fte(r.occupied_bp),fte(r.vacant_bp),money(actual,r.closed_cost_minor),variance,fte(r.capacity_bp),
                money(plan,r.planned_cost_minor),...(other?[money(other,r.compare_cost_minor),
                    plan.currency===other.currency?money(plan,r.planned_cost_minor-r.compare_cost_minor):"—"]:[]),
                money(actual,r.variance_cost_minor),r.payroll_run_id];
        });
        const matrix=table(["部门","月份",`本方案 R${plan.revision} FTE`,
            ...(other?[`对比方案 R${other.revision} FTE`,"两方案差（FTE）"]:[]),
            "已任职 FTE","空缺 FTE","已封账成本","实际减计划（FTE）","预算岗位 FTE","本方案计划成本",
            ...(other?["对比方案计划成本","两方案成本差"]:[]),"成本偏差","工资批次"],rows);
        if (matrix.classList.contains("table")) {
            if (other) matrix.classList.add("planning-comparison");
            matrix.tabIndex=0;
            matrix.setAttribute("role","region");
            matrix.setAttribute("aria-label","部门月度编制与成本明细");
        }
        return [panel(plan.name,facts([["情景编号",plan.scenario_id],["年度",plan.plan_year],["修订",plan.revision],
            ["对比情景",other&&`${other.name} #${other.scenario_id} · R${other.revision}`]]),
            compare,selectMonth,button("返回情景目录",()=>ctx.go({}))),
            panel("月末编制与月度成本",
                node("p","人数取月末全职当量。空缺为预算岗位减已任职，最低为零。点人数偏差可查询该月岗位变动。"),
                node("p","金额按所列月份统计。成本偏差为实际已封账薪资成本减本方案计划成本。未封账显示 —。两方案差为本方案减对比方案。"),matrix)];
    }
    const result=[await ctx.list("已发布情景",url,"scenarios",["编号","名称","年度","修订",""],r=>
        [r.id,r.name,r.plan_year,r.revision,button("查看与比较",()=>ctx.go({id:r.id}))],"尚未发布年度情景。")];
    if (has(ctx.company,"hr")) {
        const data=ctx.form([reference("情景代码","code"),field("情景名称","name"),number("年度","year",today(ctx.company).slice(0,4),2000,2199),
            number("上一修订（首次为 0）","previous_revision",0,0),
            field("成本基线 CSV（含表头）","csv",{wide:true,multiline:true,hint:"reference,department_id,effective_from,ends_before,fte_bp,monthly_cost_minor"})],
            [["save","发布成本快照"]],(_,body,key)=>ctx.request(url,body,key),r=>ctx.go({id:r.scenario_id},"已保存本次成本与编制。"));
        result.push(panel("导入年度成本基线",data));
    }
    return result;
}

async function budgets(ctx, route={}) {
    const url=ctx.base+"/workforce/budgets";
    if (route?.id) {
        const {request:r,history,reservations,approval_preview:preview}=await ctx.request(url+"/"+route.id);
        const amount = value => money(ctx.company, value);
        const panels=[panel("预算单 #"+r.id,facts([["当前状态",states[r.state]],["部门 / 岗位",r.department_id+" / "+r.position_id],
            ["职级",r.grade],["申请全职当量",fte(r.fte_bp)],["月度成本",amount(r.monthly_minor)],["起始月份",r.start_month.slice(0,7)],
            ["预算修订",r.revision]]),button("返回列表",()=>ctx.go({})))];
        if (r.state==="approved" && Number(r.fte_bp)===10000 && has(ctx.company,"hr")) {
            panels[0].append(button("查看招聘编制",()=>ctx.navigate("onboarding",{approval:r.id})));
        }
        if (preview) {
            const allowance = (units, minor) => units === null ? "未设置额度" : `${fte(units)} FTE · ${amount(minor)}`;
            panels.push(panel("审批额度与年度影响",facts([["预算年度",preview.year],["年度申请成本",amount(preview.annual_impact_minor)],
                ["待新增预留",amount(preview.additional_minor)],["本单已预留",amount(preview.reserved_minor)]]),
                table(["月份","现有余量","本次新增","批准后余量","原额度上限","额度修订"],preview.months.map(row=>[
                    row.period_start.slice(0,7),allowance(row.remaining_bp,row.remaining_minor),allowance(row.additional_bp,row.additional_minor),
                    allowance(row.projected_remaining_bp,row.projected_remaining_minor),allowance(row.capacity_bp,row.cost_cap_minor),row.limit_rev]))));
        }
        const operation=(label,fields,actions,make)=>panels.push(panel(label,ctx.form(fields,actions,(action,body,key)=>
            ctx.request(url+"/"+r.id+"/"+action,{...make(body),budget_rev:r.revision},key),()=>ctx.go({id:r.id},"办理结果已保存。"))));
        if (r.state==="submitted"&&has(ctx.company,"hr")) operation("人力复核",[field("核定职级","grade",{value:r.grade}),note()],[["review","确认职级"]],b=>b);
        if (r.state==="reviewed"&&has(ctx.company,"payroll_reviewer")) operation("财务办理",[note()],[["approve","按月锁定额度"],["return","退回调整",true]],b=>b);
        if (r.state==="adjustment"&&has(ctx.company,"manager")) operation("调整测算",[...terms(r),note()],[["revise","提交新测算"]],asDate);
        panels.push(panel("历次测算与决定",table(["修订","年度申请成本","状态","职级","月度成本","已预留成本","月份","办理人","意见","额度不足月份"],
            history.map(({actor_id,snapshot:s})=>[s.budget_rev,amount(s.monthly_minor*s.months),states[s.state],s.grade,amount(s.monthly_minor),
                amount(s.reserved_minor),s.start_month+" 起 "+s.months+" 个月",actor_id,s.reason,s.shortfall_month]))),
            panel("已预留额度",table(["月份","全职当量","金额"],reservations.map(v=>[v.period_start,fte(v.fte_bp),amount(v.amount_minor)]))));
        return panels;
    }
    const data=await ctx.request(url);
    const options=data.departments.map(d=>[d.id,d.name]);
    const department=()=>field("部门","department_id",{choices:options});
    const result=[await ctx.list("岗位预算申请",url,"requests",["编号","部门","职级","起始月","状态",""],r=>
        [r.id,r.department,r.grade,r.start_month,states[r.state],button("办理",()=>ctx.go({id:r.id}))],"暂无可见申请。",{first:data})];
    if (!options.length) return result;
    if (has(ctx.company,"manager")) result.push(panel("申报岗位",ctx.form([department(),number("目标岗位编号","position_id"),...terms()],
        [["submit","提交申请"]],(_,b,key)=>ctx.request(url,asDate(b),key),r=>ctx.go({id:r.request_id}))));
    if (has(ctx.company,"hr")) result.push(panel("部门预算与调任签核权限",ctx.form([department(),number("经理账号编号","manager_id")],
        [["grant","授权"],["revoke","收回",true]],(a,b,key)=>ctx.request(ctx.base+"/workforce/budget-managers",{...b,granted:a==="grant"},key),()=>ctx.go({},"已更新部门权限。"))));
    if (has(ctx.company,"payroll_reviewer")) result.push(panel("月度预算上限",ctx.form([department(),month(),number("连续月数","months",12,1,12),
        number("每月全职当量上限（万分比）","capacity_bp",10000,0),number("每月成本上限（货币最小单位）","cost_cap_minor",undefined,0),
        number("各月上一修订","previous_revision",0,0)],[["set","设置额度"]],(_,b,key)=>ctx.request(ctx.base+"/workforce/budget-limits",asDate(b),key),()=>ctx.go({},"月度额度已保存。"))));
    return result;
}
