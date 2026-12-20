#!/usr/bin/env python3
"""D4 自测用假后端：静态页面 + 栏目 / 表单 / AI 会话 / 搭建接口，全在内存里。用法：mock_server.py dist 端口 route-names.txt sample-run.json
/__d4/set 改状态：block、lease、resume、points、ticket_fail、next_code、drawing、enabled …；/__d4/calls 看每个接口被调几次。"""
import copy, json, re, sys, time
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import urlparse, parse_qs
WEB, PORT, ROUTES, SAMPLE = sys.argv[1], int(sys.argv[2]), sys.argv[3], json.load(open(sys.argv[4], encoding="utf-8"))
import os
NOW = time.strftime("%Y-%m-%dT%H:%M:%S+08:00")
S = {}
def reset():
    S.clear(); S.update(enabled=True, can_use=True, access="edit", deny=False, owner=True, next=None, replan=None, paused=None, block=None, lease=None, resume=None, points={}, ticket_fail=None, ticket_status=403, renew_fail=None,
        drawing=0, forms=3, start_fail=None, events=[], cursor=0, run="none", columns=[], defs={}, calls={}, seq=100, stage="intent", phase="drafting", msgs=[], turn=None,
        answered=False, lat=0.06, readonly=False, summary={}, runs=[], epoch=0, bodies=[], systems=[{"id":1,"name":"设备报修系统","icon":None,"code":"repair","created_by_user_id":1,"created_at":NOW,"updated_at":NOW}])
reset()
USER = {"user_id":1,"company_id":1,"username":"demo","display_name":"演示用户","mobile":"","company_name":"试验企业","identity":"owner","is_owner":True,"must_change_password":False,"wechat_bound":False,"wechat_bound_at":None,"avatar_file_id":None}
SUB = {"company_id":1,"plan_id":1,"plan_code":"U","plan_name":"试验","status":"active","expires_at":"2126-12-31 23:59:59","grace_ends_at":None,"remaining_days":36500,"readonly":False,"is_platform":False}
def menus():
    names = [n.strip() for n in open(ROUTES, encoding="utf-8") if n.strip()]
    names = [n for n in names if n not in {"403","404","500","login","login_wechat-callback","share","share_form","iframe-page"}]
    out = []
    for top in [n for n in names if "_" not in n]:
        it = {"routeKey": top, "title": top}; kids = [n for n in names if n.startswith(top + "_")]
        if kids: it["children"] = [{"routeKey": k, "title": k.split("_",1)[1]} for k in kids]
        out.append(it)
    return out
MENUS = menus()
def nid(): S["seq"] += 1; return S["seq"]
def tree(p=None): return [{**c, "children": tree(c["id"])} for c in S["columns"] if c["parent_id"] == p]
def err(st, code, msg, **k): return st, {"code": code, "message": msg, **k}

MODULES = [{"key":"equipment","name":"设备台账","description":"","recommended":True,"selected":True,"forms":[]},{"key":"repair","name":"维修管理","description":"","recommended":True,"selected":True,"forms":[]},{"key":"check","name":"点检保养","description":"","recommended":False,"selected":False,"forms":[]}]
QUESTIONS = [
 {"key":"q1","title":"维修费用多少钱以上，要部门主管也批？","why":"超过这个数会多走一道审批。","type":"single","required":False,"recommended":["a"],"options":[{"key":"a","label":"500 元以上","recommended":True},{"key":"b","label":"1000 元以上"},{"key":"c","label":"都要主管批"}]},
 {"key":"q2","title":"报修以后，谁来安排人去修？","why":"决定单子先到谁手里。","type":"single","required":False,"recommended":["b"],"options":[{"key":"a","label":"报修人自己选"},{"key":"b","label":"设备主管派单","recommended":True}]}]
def clarify():
    on = S["stage"] != "intent"
    return {"domain":"equipment","app":{"name":"设备报修系统"},"summary":"设备坏了能报修，按费用审批，定期巡检。","modules":MODULES if on else [],"questions":QUESTIONS if on else [],"answers":{},"selected_module_keys":["equipment","repair"] if on else [],"follow_up_keys":[]}
def session():
    return {"id":501,"title":"设备报修系统","intent_text":"","domain":None,"stage":S["stage"],"stage_label":"","stage_index":1,"stage_total":7,"status":"active","is_busy":False,"awaiting_confirmation":False,"last_error":None,"token_usage":{"total":0,"prompt":0,"completion":0},"confirmed_stage_at":None,"created_at":NOW,"updated_at":NOW,
      "mode":"studio","phase":S["phase"],"phase_label":"","system_name":"设备报修系统","target_system_app_id":1,"published_blueprint_id":None,"can_modify":S["phase"] not in ("drafting",),"has_unpublished_changes":False,"publish_gap":None,
      "expert":{"id":3,"name":"设备管理专家","code":"eq","icon":None,"routing":{"reason":"需求里提到设备、报修"}},"clarify":{"rounds":1,"max_rounds":3,"can_ask_again":True},"completeness":None,"progress":None,"turn":S["turn"],"is_blank":not S["msgs"],"name_locked":True}
def studio():
    cols = [{"key":f["key"],"name":f["name"],"node_type":f["node_type"],"parent_key":None} for f in SAMPLE["checklist"]["forms"]] if S["phase"] != "drafting" else []
    return {"session":session(),"app":{"name":"设备报修系统"},"clarify":clarify(),"columns":cols,"forms":{},"field_failures":{},"later":[],"estimate":None,"relations":[],"approval_flows":[],"print_templates":[],"data_flows":[],"pages":[],
      "precheck":{"ran":False,"passed":False,"issues":[],"summary":{"errors":0,"warnings":0,"by_category":{}},"stats":{}},"report_suggestions":[],"notes":{"outline":[],"relation":[],"artifact":[]},"counts":{"columns":len(cols),"forms":len(cols),"flow_forms":1 if cols else 0,"approval_flows":0,"print_templates":0,"data_flows":0,"pages":0}}
def msg(role, text, **k):
    S["msgs"].append({"id":nid(),"stage":S["stage"],"role":role,"kind":"say","payload":None,"content":text,"repair_round":0,"created_at":time.strftime("%Y-%m-%dT%H:%M:%S+08:00"),"blueprint_id":None,"selection":None,"ops":None,"proposal_id":None,"attachments":[],"turn_id":None,**k})
def begin(kind, then):
    S["turn"] = {"id":f"t{nid()}","kind":kind,"status":"running","stage":S["stage"],"label":"正在看你的需求","message":None,"started_at":NOW,"finished_at":None,"first_event_id":1,"last_event_id":1,"alive":True}
    S["then"] = then
    return 202, {"data":{"session":session(),"turn":S["turn"],"started":True,"clarify":clarify(),"version":1,"message":None}}
def end_turn():
    if not S["turn"] or S["turn"]["status"] != "running": return
    t = S.pop("then", ""); S["turn"] = {**S["turn"], "status":"done","finished_at":NOW,"alive":False}; tid = S["turn"]["id"]
    if t == "clarify": S["stage"] = "clarify"; msg("assistant", "听明白了：设备、报修、巡检三件事。先问两件小事，问完就能开工。", turn_id=tid)
    if t == "outline": S["stage"], S["phase"] = "outline", "clarified"; msg("assistant", "好，按你说的排好了。", turn_id=tid, blueprint_id=nid())
    if t == "change": msg("assistant", "好，维修申请里加一个「故障照片」，必填。", turn_id=tid, blueprint_id=nid())

BATCHES = SAMPLE["batches"]
def run(status=None):
    r = copy.deepcopy(SAMPLE["run"]); r.update(id=77, system_app_id=1, status=status or S["run"])
    done = S["cursor"]; r["progress"].update(forms_done=min(3, max(0, done - 2)) if done else 0)
    if S["paused"]: r.update(pause_reason="failed", pause_text=S["paused"])
    return r
def checklist():
    c = copy.deepcopy(SAMPLE["checklist"]); c["points"].update(S["points"])
    if S["forms"] == 0: c["forms"] = []
    while len(c["forms"]) < S["forms"]: i = len(c["forms"]) + 1; c["forms"].append({"key":f"f{i}","name":f"业务单据 {i}","node_type":"form","fields":8})
    return c
def cube(method, p, b):
    if p == "/status": return 200, {"enabled":S["enabled"],"can_use":S["can_use"],"reason":None,"limits":{"max_forms":40,"lease_seconds":30,"renew_seconds":3,"poll_ms":1000}}
    if not S["enabled"]: return err(404, "CUBE_DISABLED", "AI 搭建还没有开放。")
    # 在「权限设置」里收回 AI 权限：网关后面的 AI 权限关口把所有接口拦下（码是 AI_FORBIDDEN，不是 CUBE_FORBIDDEN）
    if S.get("acl_off"): return err(403, "AI_FORBIDDEN", "当前账号没有 AI 工作台权限，请联系企业管理员在「AI 系统设置 → 权限设置」中授权。" if method == "GET" else "当前账号只有查看权限，不能新建、修改或发布 AI 系统。")
    if S["deny"]: return err(403, "CUBE_FORBIDDEN", "您没有搭建这个系统的权限，请联系企业超级管理员。")
    m = re.match(r"^/systems/(\d+)(/.*)?$", p)
    if m:
        app, t = int(m[1]), m[2] or ""; sys_ = next((x for x in S["systems"] if x["id"] == app), S["systems"][0])
        if t == "": return 200, {"system":{"id":app,"name":sys_["name"]},"eligible":not S["block"],"block":S["block"],"forms_total":len(S["columns"]),"binding":{"session_id":501} if S["msgs"] else None,"lease":S["lease"],"resume":{**run("paused"),"checklist":checklist()} if S["resume"] else None}
        if t == "/open": return 200, {"session_id":501,"binding":{"session_id":501}}
        if t == "/lease":
            if S["lease"] and not b.get("takeover"): return err(409, "CUBE_LEASE_HELD", S["lease"]["holder_name"] + "正在用 AI 搭这个系统。", holder=S["lease"])
            S["lease"] = None; S["renew_fail"] = None; S["epoch"] += 1; return 200, {"token":"t","epoch":S["epoch"],"expires_at":NOW,"renew_seconds":3}
        if t == "/lease/renew": return err(409, S["renew_fail"], "AI 搭建已经转到别的页面。") if S["renew_fail"] else (200, {"expires_at":NOW})
        if t == "/preview": return 200, checklist()
        return 200, {}
    if p == "/runs" and method == "POST":
        if S["start_fail"]: return err(409, S["start_fail"], "点数刚刚不够了，一张都没有搭。")
        S["cursor"], S["run"] = 0, "running"; return 200, {"run":run()}
    if p == "/runs": return 200, S["runs"]
    t = re.sub(r"^/runs/\d+", "", p)
    if t == "/claim":
        if S["drawing"] > 0: S["drawing"] -= 1; return 200, {"batch":None,"wait":{"reason":"drawing","retry_ms":600,"say":"这张表单的图纸还在画，好了马上接着搭"}}
        if S["cursor"] >= len(BATCHES): return 200, {"batch":None,"wait":{"reason":"done"}}
        S["cursor"] += 1; return 200, {"batch":BATCHES[S["cursor"]-1],"wait":None}
    if t.endswith("/ticket"):
        if S["ticket_fail"]: return err(S["ticket_status"], S["ticket_fail"], "x")
        return 200, {"ticket":"x","expires_in":120,"allow":[]}
    if t == "/receipts": return 200, {"results":[{"id":r["id"],"result":"accepted"} for r in b.get("receipts",[])],"next":S["next"] or {"action":"continue"},"run":run()}
    if t == "/events":
        ev, S["events"] = S["events"], []; return 200, {"events":ev,"next_after":9,"run":run()}
    if t == "/stop": S["run"] = "stopped"; S["resume"] = None; return 200, {"run":run()}
    if t in ("/pause","/resume","/speed"): return 200, {"run":run(),"changes":[]}
    if t == "/summary":  # 形状照 ai-service Summary.php
        return 200, {"run":run(),"built":[{"batch_id":"r1b1","kind":"structure","name":"设备管理","column_id":200,"status":"done"}]+[{"batch_id":f"r1b{i}","kind":"form","name":n,"column_id":c,"status":"done"} for i,n,c in ((2,"设备档案",201),(3,"维修申请",202),(4,"巡检记录",203))]+[{"batch_id":"r1b5","kind":"approval","name":"维修申请 · 审批流","column_id":202,"status":"done"}],
          "todo":[],"checks":[{"text":"「维修申请」的审批流还是草稿，看过没问题后请您点「启用」","go":"approval","column_id":202}]+[{"text":f"「{n}」还没有发布，选好谁能用之后请您点「发布」","go":"publish","column_id":c} for n,c in (("设备档案",201),("维修申请",202),("巡检记录",203))],"notes":[],**S["summary"]}
    return 200, {}

def ai(method, p, b):
    if p == "": return 200, {"data":[]}
    if p == "/studio": return 200, {"data":studio()}
    if p == "/messages": return 200, {"data":S["msgs"]}
    if p == "/studio-caps": return 200, {"data":{"models":[{"key":"auto","label":"自动","deep_think":True}],"prefs":{"model":"auto","deep_think":True},"ai_tools":{"available":False,"can_create":False,"reason":None},"data":{"available":False,"reason":None},"rules":{"can_manage":True},"memory":{"can_manage":True},"attachments":{"enabled":True,"reason":None,"max_file_mb":20,"max_per_message":5,"ext":["pdf","docx","xlsx","png","jpg"]}}}
    if p == "/context": return 200, {"data":{"attachments":[],"research":[]}}
    if p == "/experts":
        e = {"id":3,"name":"设备管理专家","description":"懂设备台账、报修、点检","icon":None,"domain":"设备"}
        return 200, {"data":{"team":{"lead":{**e,"role":"lead","source":"ai"},"members":[]},"locked":False,"available":[e,{**e,"id":4,"name":"安全生产专家","description":"懂隐患排查和作业票"}]}}
    if p == "/chat":
        msg("user", b.get("text") or "", client_id=b.get("client_id")); return begin("clarify" if S["stage"] == "intent" else "chat", "clarify" if S["stage"] == "intent" else "change")
    if p in ("/clarify/answers", "/clarify/adopt-recommended"): return begin("outline", "outline")
    if p == "/events": end_turn(); return 200, {"data":{"turn":S["turn"],"events":[],"session":session()}}
    if p.startswith("/proposals"): return 200, {"data":None}
    return 200, {"data":[]}

def api(method, path, q, b, head=None):
    if path == "/__d4/reset": reset(); return 200, {}
    if path == "/__d4/set": S.update(b); return 200, {}
    if path == "/__d4/calls": return 200, {"calls":S["calls"],"bodies":S["bodies"]}
    key = f"{method} {re.sub(r'/[0-9]+(?=/|$)', '/N', re.sub(r'/steps/[^/]+', '/steps/N', path))}"; S["calls"][key] = S["calls"].get(key, 0) + 1
    if path.startswith("/api/v1/ai-generator/cube-build"):
        sub = path[len("/api/v1/ai-generator/cube-build"):]
        if sub == "/runs" or sub.endswith("/lease"): S["bodies"].append([sub, b])
        st, o = cube(method, sub, b); return (st, o) if st >= 400 else (st, {"data":o})
    m = re.match(r"^/api/v1/ai-generator/sessions/\d+(/.*)?$", path)
    if m: return ai(method, m[1] or "/studio", b)
    if path == "/api/v1/ai-generator/rules": return 200, {"data":{"platform_count":6,"can_manage":True,"company":[],"types":{},"stages":[],"limit":100}}
    m = re.match(r"^/api/v1/system-apps/(\d+)/columns(?:/(\d+))?(/.*)?$", path)
    if m:
        cid, tail = m[2] and int(m[2]), m[3] or ""
        if path.endswith(("/tree","/visible-tree")): return 200, tree()
        if cid is None and method == "POST":
            c = {"id":nid(),"system_app_id":1,"parent_id":b.get("parent_id"),"node_type":b["node_type"],"name":b.get("name") or "未命名","sort_no":len(S["columns"]),"code":None,"status":"draft","version":1}
            S["columns"].append(c); return 201, c
        if tail == "/publish": return 200, {"system_app_id":1,"column_id":cid,"status":1,"version":1,"scopes":[]}
        c = next((x for x in S["columns"] if x["id"] == cid), None)
        return 200, c or {}
    if path == "/api/v1/system-apps" and method == "POST":
        s = {**S["systems"][0], "id":nid(), "name":b.get("name") or "新系统"}; S["systems"].append(s); return 201, s
    m = re.match(r"^/api/v1/system-apps/(\d+)$", path)
    if m: return 200, next((x for x in S["systems"] if x["id"] == int(m[1])), S["systems"][0])
    if path == "/api/v1/forms/designer/definitions": return 404, {"message":"not found"}
    if path == "/api/v1/forms/rules": return 404, {"code":"FORM_RULES_DISABLED","message":"disabled"}
    fixed = {"/api/v1/auth/me":{**USER,"is_owner":S["owner"],"identity":"owner" if S["owner"] else "member"},"/api/v1/users/menu":{"menus":MENUS},"/api/v1/companies/me/subscription":SUB,"/api/v1/form-designer/maintain-access":{"access":S["access"]},"/api/v1/weixin/access":{"access":"edit"},
      "/api/v1/system-apps":S["systems"],"/api/v1/system-apps/accessible":S["systems"],"/api/v1/system-apps/designable":S["systems"],"/api/v1/approval-runtime/tasks/mine/count":{"count":0},"/api/v1/org/depts/tree":{"items":[]}}
    if path in fixed: return 200, fixed[path]
    return 200, {"code":"0000","success":True,"data":[],"items":[],"list":[],"total":0,"count":0}

if len(sys.argv) > 5: exec(compile(open(os.path.join(os.path.dirname(__file__), "real.py"), encoding="utf-8").read(), "real.py", "exec"))

class H(SimpleHTTPRequestHandler):
    def __init__(self, *a, **k): super().__init__(*a, directory=WEB, **k)
    def log_message(self, *a): pass
    def handle_api(self, method):
        u = urlparse(self.path); n = int(self.headers.get("Content-Length") or 0)
        try: b = json.loads(self.rfile.read(n) or b"{}")
        except Exception: b = {}
        if u.path.endswith("/events/stream"): return self.sse()
        if not u.path.startswith("/__d4"): time.sleep(S["lat"])
        st, o = api(method, u.path, parse_qs(u.query), b, self.headers)
        if st == 0: self.close_connection = True; self.connection.close(); return
        raw = json.dumps(o, ensure_ascii=False).encode()
        self.send_response(st); self.send_header("Content-Type","application/json; charset=utf-8"); self.send_header("Content-Length", str(len(raw))); self.send_header("Cache-Control","no-store"); self.end_headers(); self.wfile.write(raw)
    def sse(self):
        self.send_response(200); self.send_header("Content-Type","text/event-stream"); self.end_headers()
        def w(e, d): self.wfile.write(f"event: {e}\ndata: {json.dumps(d, ensure_ascii=False)}\n\n".encode()); self.wfile.flush()
        w("turn", {"turn":S["turn"],"session":session()}); tid = (S["turn"] or {}).get("id")
        w("status", {"id":2,"turn_id":tid,"seq":1,"event":"status","payload":{"key":"a","text":"正在看你的需求","state":"running"},"at":NOW}); time.sleep(1.5)
        end_turn(); w("end", {"turn":S["turn"],"session":session()}); self.close_connection = True
    def do_GET(self):
        p = urlparse(self.path).path
        if p.startswith(("/api/","/crontab/","/qr/","/bridge-api/","/__d4/")): return self.handle_api("GET")
        if p != "/" and not os.path.exists(os.path.join(WEB, p.lstrip("/"))): self.path = "/index.html"
        return super().do_GET()
    def do_POST(self): self.handle_api("POST")
    def do_PUT(self): self.handle_api("PUT")
    def do_DELETE(self): self.handle_api("DELETE")
    def do_PATCH(self): self.handle_api("PATCH")
ThreadingHTTPServer(("127.0.0.1", PORT), H).serve_forever()
