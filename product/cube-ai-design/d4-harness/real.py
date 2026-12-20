"""接真引擎时用：栏目 / 表单 / 审批流走 D3 的有状态假后端（含凭证核对），搭建接口照 ai-service RunService 的规矩记状态。
由 mock_server.py 的第 5 个参数引入，覆盖里面的 cube 和 api。"""
D3 = {"__name__": "d3"}
_src = open(sys.argv[5], encoding="utf-8").read().split("class H(")[0]
exec(compile(_src, "d3-mock", "exec"), D3)
DB, d3_api, APP = D3["DB"], D3["api"], D3["SYS"]
OVER = ("done", "skipped", "taken_over", "undone", "void")
R = {}
def fresh_state():
    R.clear(); R.update(run=None, n=76, batches=[], known={}, built={}, lease=None, epoch=0, requests=[])
    S["systems"][0]["id"] = APP; S["systems"][0]["name"] = "设备报修系统"
    DB.update(columns=[], defs={}, publish={}, calls=[], writes=[], tickets={}, flows=[], forced={}, bad=[])
fresh_state()
def ref(v):
    if isinstance(v, list): return [ref(x) for x in v]
    if isinstance(v, dict):
        if "$ref" in v: return R["known"].get(re.sub(r"^(column|field):", "", v["$ref"]))
        return {k: ref(x) for k, x in v.items()}
    return v
def column(b): return R["known"].get(b["target"].get("form") or b["target"]["key"])
def present(b, rec=False):
    o = copy.deepcopy(b); o["steps"] = [{**s, "params": ref(s["params"])} for s in b["steps"] if s["status"] != "void"]
    c = column(b); o["target"]["column_id"] = c; o["recovered"] = rec
    d = DB["defs"].get(c) if c else None
    if b["kind"] == "form": o["base"] = {"definition_id": d and d["id"]}
    o["refs"] = {**(o.get("refs") or {}), **{g: R["known"][g] for g in {s["params"].get("group") for s in b["steps"] if isinstance(s["params"], dict)} if g and g in R["known"]}}
    o.pop("failures", None); return o
def view():
    r = R["run"]; B = R["batches"]; n = lambda k, st=None: sum(1 for b in B if (k is None or b["kind"] == k) and (st is None or b["status"] == st))
    steps = [s for b in B for s in b["steps"] if s["status"] != "void"]
    return {**r, "progress": {"batches_total": len(B), "batches_done": n(None, "done"), "forms_total": n("form"), "forms_done": n("form", "done"), "flows_total": n("approval"), "flows_done": n("approval", "done"),
            "steps_total": len(steps), "steps_done": sum(s["status"] in ("done", "skipped", "taken_over") for s in steps)}}
def left():
    c = copy.deepcopy(SAMPLE["checklist"]); c["forms"] = [f for f in c["forms"] if R["built"].get(f["key"]) != "done"]
    c["flows"] = [f for f in c["flows"] if R["built"].get("flow_" + f["form"]) != "done"]; c["points"].update(S["points"]); return c
def settle(b, s, st):
    s["status"] = st
    if all(x["status"] in OVER for x in b["steps"]): b["status"] = "done"; R["built"][b["target"]["key"]] = "done"
def landed(b, s):
    t = next((x for x in reversed(list(DB["tickets"].values())) if x["step"] == s["id"] and x["used"] and x.get("result")), None)
    if t and s["action"] in ("tree.newForm", "tree.addGroup"): R["known"][b["target"]["key"]] = t["result"]["column_id"]
    return t and t["result"]
def park(b, why): b["status"] = "parked"; b["error"] = why; R["built"][b["target"]["key"]] = "parked"
def rename(was, now):  # 人改了名字：后面没做的步骤跟着叫新名字
    def fix(v): return now if v == was else [fix(x) for x in v] if isinstance(v, list) else {k: fix(x) for k, x in v.items()} if isinstance(v, dict) else v
    for x in R["batches"]:
        for s in x["steps"]:
            if s["status"] in ("pending", "issued"): s["params"] = fix(s["params"])
def need(b):
    l = b.get("lease") or {}
    if not R["lease"] or l.get("epoch") != R["lease"]["epoch"]: return err(409, "CUBE_LEASE_LOST", "AI 搭建已经转到别的页面。")
def cube(method, p, b):
    if p == "/status": return 200, {"enabled": S["enabled"], "can_use": S["can_use"], "reason": None, "limits": {"max_forms": 40, "lease_seconds": 30, "renew_seconds": 3, "poll_ms": 1000}}
    r = R["run"]; on = r and r["status"] in ("planning", "running", "paused")
    if R["lease"] and time.time() > R["lease"]["until"]: R["lease"] = None
    m = re.match(r"^/systems/(\d+)(/.*)?$", p)
    if m:
        t = m[2] or ""
        if t == "": return 200, {"system": {"id": APP, "name": S["systems"][0]["name"]}, "eligible": True, "block": None, "forms_total": sum(c["node_type"] != "group" for c in DB["columns"]), "binding": {"session_id": 501} if S["msgs"] else None,
            "lease": R["lease"] and {"holder_name": "演示用户", "is_me": True, "expires_in": 20, "can_takeover": True}, "resume": {**view(), "checklist": r["list"]} if on else None}
        if t == "/open": return 200, {"session_id": 501}
        if t == "/lease":
            l = R["lease"]
            if l and l["tab"] != b["tab"] and not b.get("takeover"): return err(409, "CUBE_LEASE_HELD", "演示用户正在用 AI 搭这个系统。", holder={"holder_name": "演示用户", "is_me": True, "expires_in": 20, "can_takeover": True})
            R["epoch"] += 1; R["lease"] = {"tab": b["tab"], "epoch": R["epoch"], "until": time.time() + 30}
            if on: r["status"] = "paused"
            return 200, {"token": "t", "epoch": R["epoch"], "expires_at": NOW, "renew_seconds": 3}
        if t == "/lease/release": R["lease"] = None if R["lease"] and (b.get("lease") or {}).get("epoch") == R["lease"]["epoch"] else R["lease"]; return 200, {}
        if t == "/lease/renew":
            bad = need(b)
            if bad: return bad
            R["lease"]["until"] = time.time() + 30; return 200, {"expires_at": NOW}
        if t == "/preview": return 200, left()
        return 200, {}
    if p == "/runs" and method == "GET": return 200, [view()] if r else []
    if p == "/runs":
        if on: return err(409, "CUBE_RUN_ACTIVE", "上一次搭建还没结束，请先接着搭，或者停掉它再开始新的。")
        R["n"] += 1; keys = {f["key"] for f in left()["forms"]} | {"flow_" + f["form"] for f in left()["flows"]}
        R["batches"] = [{**copy.deepcopy(x), "status": "pending", "failures": 0} for x in SAMPLE["batches"] if x["target"]["key"] in keys or (x["kind"] == "structure" and x["target"]["key"] not in R["known"])]
        for x in R["batches"]:
            x["id"] = x["id"].replace("r1b", f"r{R['n']}b")
            # 上次放进待处理的那张已经建过：打开它接着搭，不再新建（真规划器也是这样）
            if x["kind"] == "form" and R["known"].get(x["target"]["key"]):
                x["steps"] = [{"id": x["id"] + "o0", "seq": 0, "action": "tree.openForm", "params": {"column_id": R["known"][x["target"]["key"]]}, "writes": False, "risk": "normal", "say": f"打开上次没搭完的「{x['target']['name']}」"}] + [s for s in x["steps"] if s["action"] not in ("tree.newForm", "form.rename")]
            for s in x["steps"]: s["id"] = s["id"].replace("r1b", f"r{R['n']}b"); s["status"] = "pending"
        R["run"] = {**SAMPLE["run"], "id": R["n"], "system_app_id": APP, "status": "running", "list": left(), "finished_at": None}; return 201, {"run": view()}
    t = re.sub(r"^/runs/\d+", "", p); cur = next((x for x in R["batches"] if x["status"] == "claimed"), None)
    if t == "/events": ev, S["events"] = S["events"], []; return 200, {"events": ev, "next_after": 9, "run": view()}
    if t == "/summary":
        name = lambda x: x["title"]; mk = lambda x: {"batch_id": x["id"], "kind": x["kind"], "name": name(x), "column_id": column(x), "status": x["status"]}
        built = [mk(x) for x in R["batches"] if x["status"] == "done"]
        return 200, {"run": view(), "built": built, "todo": [{**mk(x), "reason": x.get("error") or ""} for x in R["batches"] if x["status"] != "done"],
            "checks": [{"text": f"「{x['target']['name']}」的审批流还是草稿，看过没问题后请您点「启用」", "go": "approval", "column_id": column(x)} for x in R["batches"] if x["kind"] == "approval" and x["status"] == "done"] + [{"text": f"「{x['target']['name']}」还没有发布，选好谁能用之后请您点「发布」", "go": "publish", "column_id": column(x)} for x in R["batches"] if x["kind"] == "form" and x["status"] == "done"], "notes": []}
    if t == "/stop":
        r["status"] = "stopped"; r["finished_at"] = NOW
        for x in R["batches"]:
            if x["status"] in ("pending", "claimed"): x["status"] = "void"; x["error"] = "已停止，没有做"
        return 200, {"run": view()}
    if t == "/speed": return 200, {"run": view()}
    bad = need(b)
    if bad: return bad
    if t == "/pause": r["status"] = "paused" if on else r["status"]; return 200, {"run": view()}
    if t == "/resume":
        if not on: return err(409, "CUBE_RUN_STATE", "这次搭建已经结束了，请重新开始。")
        r["status"] = "running"; return 200, {"run": view(), "changes": []}
    if t == "/claim":
        if r["status"] == "paused": return 200, {"batch": None, "wait": {"reason": "paused", "say": "已暂停"}}
        rec = False
        if cur and (b.get("fresh") or cur.get("epoch") != R["epoch"]):
            rec = True
            for s in cur["steps"]:
                if s["writes"] and s["status"] not in OVER and landed(cur, s): settle(cur, s, "done")
            if cur["status"] == "claimed":
                for s in cur["steps"]:
                    if not s["writes"] and s["status"] != "void": s["status"] = "issued"
                cur["steps"] = [s for s in cur["steps"] if "o1" not in s["id"]]
                for f in cur["fields"].values(): f["id"] = None
                if cur["kind"] == "form" and column(cur): cur["steps"].insert(0, {"id": cur["id"] + "o1", "seq": 0, "action": "tree.openForm", "params": {"column_id": column(cur)}, "writes": False, "risk": "normal", "status": "issued", "say": f"打开刚才没搭完的「{cur['target']['name']}」"})
            else: cur = None
        if not cur:
            for x in R["batches"]:  # 表单没做成或撤回了，它的审批流跟着放下（同 RunService）
                dep = next((y for y in R["batches"] if y["kind"] == "form" and y["target"]["key"] == x["target"].get("form")), None) if x["kind"] == "approval" else None
                if x["status"] == "pending" and dep and dep["status"] in ("parked", "retracted", "blocked", "void"): x["status"] = "blocked"; x["error"] = f"它要用到的「{dep['title']}」没有做成，先放着"
            cur = next((x for x in R["batches"] if x["status"] == "pending"), None)
            if not cur: r["status"] = "done"; r["finished_at"] = time.strftime("%Y-%m-%dT%H:%M:%S+08:00"); return 200, {"batch": None, "wait": {"reason": "done"}}
            cur["status"] = "claimed"
            for s in cur["steps"]: s["status"] = "issued"
        cur["epoch"] = R["epoch"]; return 200, {"batch": present(cur, rec), "wait": None}
    m = re.match(r"^/steps/([^/]+)/(ticket|verify)$", t)
    if m:
        s = next(s for x in R["batches"] for s in x["steps"] if s["id"] == m[1]); x = next(x for x in R["batches"] if s in x["steps"])
        if m[2] == "ticket":
            if S["ticket_fail"]: return err(S["ticket_status"], S["ticket_fail"], "x")
            return d3_api("POST", "/__d3/ticket", {}, {"step": s["id"], "action": s["action"], "base": b.get("base")})
        got = landed(x, s)
        if got: settle(x, s, "done")
        return 200, {"state": "done" if got else "not_done", **(got or {})}
    if t == "/receipts":
        out, nxt = [], {"action": "continue"}
        for q in b["receipts"]:
            x = next((x for x in R["batches"] if any(s["id"] == q["id"] for s in x["steps"])), None)
            s = x and next(s for s in x["steps"] if s["id"] == q["id"])
            if not s or x["status"] != "claimed": out.append({"id": q["id"], "result": "late"}); continue
            if q["status"] == "failed":
                R["requests"].append(q); code = q["error"]["code"]; x["failures"] += 1
                if code == "SKIPPED_BY_USER": park(x, "您选择了先放着"); nxt = {"action": "next_batch"}
                elif x["failures"] < 3: nxt = {"action": "retry", "wait_ms": 300}
                else: park(x, "试了几次都没做成，先放进待处理"); nxt = {"action": "next_batch"}
                out.append({"id": q["id"], "result": "accepted"}); continue
            if s["writes"] and not landed(x, s): out.append({"id": q["id"], "result": "unverified"}); nxt = {"action": "verify"}; continue
            for k, v in (q.get("refs") or {}).items():
                if k in x["fields"]: x["fields"][k]["id"] = v; R["known"][f"{x['target']['key']}.{k}"] = v
            settle(x, s, q["status"]); out.append({"id": q["id"], "result": "accepted"})
        if r["status"] == "paused" and nxt["action"] == "continue": nxt = {"action": "continue"}
        return 200, {"results": out, "next": nxt, "run": view()}
    if t == "/replan":
        ch, cur_f = [], {f["id"]: f for f in ((b.get("current") or {}).get("fields") or [])}
        for f in (cur or {"fields": {}})["fields"].values():
            now = cur_f.get(f.get("id"))
            if now and now.get("label") and now["label"] != f["label"] and now["label"] != R["known"].get("said:" + f["id"]) and any(s["action"] == "field.setLabel" and s["status"] == "done" and s["params"].get("value") == f["label"] for s in cur["steps"]):
                R["known"]["said:" + f["id"]] = now["label"]; rename(f["label"], now["label"]); ch.append(f"您把「{f['label']}」改成了「{now['label']}」，后面都按这个叫")
        return 200, {"batch": None, "changes": ch, "next": {"action": "continue"}}
    m = re.match(r"^/batches/([^/]+)/retract$", t)
    if m:
        x = next(x for x in R["batches"] if x["id"] == m[1]); x["status"] = "retracted"; x["error"] = "已撤回"
        return 200, {"cleanup": "user_delete" if column(x) else "canvas", "column_id": column(x)}
    return 200, {}

_api = api
def api(method, path, q, b, head=None):
    if path == "/__d4/reset": r = _api(method, path, q, b); fresh_state(); return r
    if path == "/__d4/db": return 200, {"columns": DB["columns"], "defs": DB["defs"], "flows": DB["flows"], "bad": DB["bad"], "writes": DB["writes"], "batches": R["batches"], "run": R["run"], "failed": R["requests"]}
    if re.search(r"/system-apps/\d+/columns|/forms/designer/|/approval-flows|/access-members$", path): return d3_api(method, path, q, b, head)
    return _api(method, path, q, b)
