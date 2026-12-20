#!/usr/bin/env python3
"""D3 自测用假后端：静态托管构建产物 + 有状态的栏目 / 表单 / 审批流接口，照 product/37 第 6.8 节核对凭证。只在内存里，只绑本机。
用法：python3 mock.py <dist 目录> <端口> <route-names.txt>
"""
import json, os, re, sys, threading, time
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import urlparse, parse_qs

WEB, PORT, ROUTES_FILE = sys.argv[1], int(sys.argv[2]), sys.argv[3]
LAT = float(os.environ.get("D3_LATENCY_MS", "60")) / 1000
NOW = time.strftime("%Y-%m-%d %H:%M:%S")
DB = {"columns": [], "defs": {}, "publish": {}, "seq": 100, "calls": [], "writes": [], "tickets": {}, "flows": [], "forced": {}, "bad": []}
LOCK = threading.RLock()
SYS = 101
USER = {"user_id": 1, "company_id": 1, "username": "demo", "display_name": "演示用户", "mobile": "", "company_name": "试验企业",
        "identity": "owner", "is_owner": True, "must_change_password": False, "wechat_bound": False, "wechat_bound_at": None, "avatar_file_id": None}
SYSTEMS = [{"id": 101, "name": "设备报修（试验）", "icon": None, "code": "repair", "created_by_user_id": 1, "created_at": NOW, "updated_at": NOW}]
SUB = {"company_id": 1, "plan_id": 1, "plan_code": "U", "plan_name": "试验", "status": "active", "expires_at": "2126-12-31 23:59:59",
       "grace_ends_at": None, "remaining_days": 36500, "readonly": False, "is_platform": False}

def menus():
    names = [n.strip() for n in open(ROUTES_FILE, encoding="utf-8") if n.strip()]
    names = [n for n in names if n not in {"403", "404", "500", "login", "login_wechat-callback", "share", "share_form", "iframe-page"}]
    out = []
    for top in [n for n in names if "_" not in n]:
        it = {"routeKey": top, "title": top}
        kids = [n for n in names if n.startswith(top + "_")]
        if kids: it["children"] = [{"routeKey": k, "title": k.split("_", 1)[1]} for k in kids]
        out.append(it)
    return out
MENUS = menus()

def nid():
    DB["seq"] += 1
    return DB["seq"]

def tree(parent=None):
    return [{**c, "children": tree(c["id"])} for c in DB["columns"] if c["parent_id"] == parent]

def fields_of(cid):
    d = DB["defs"].get(cid)
    return (d["body"]["schema"].get("fieldSchema") or []) if d else []

def display_fields(cid):
    d = DB["defs"].get(cid); fs = fields_of(cid); by = {f["id"]: f for f in fs}; items = []
    for n, f in enumerate(fs):
        p = by.get(f.get("parentId"))
        items.append({"field_id": f["id"], "code": f.get("code") or f["id"], "label": f["label"], "type": f["type"], "type_label": f.get("typeLabel"),
                      "parent_field_id": p and p["id"], "subform_field_id": p["id"] if p and p["type"] == "subform" else None, "depth": 1 if p else 0,
                      "display_path": f'{p["label"]} / {f["label"]}' if p else f["label"], "selectable": f["type"] != "subform",
                      "is_subform_container": f["type"] == "subform", "order": n, "specialSettings": f.get("specialSettings") or {}})
    return {"definition_id": d and d["id"], "column_id": cid, "system_id": SYS, "form_title": "", "items": items}

def count(ns):
    return sum(1 if n["type"] == "approval" else 1 + sum(count(x["children"]) for x in n["branches"]) for n in ns)

WRITES = [("POST", r"/system-apps/\d+/columns$", "column.create"), ("PUT", r"/columns/\d+/name$", "column.rename"),
          ("POST", r"/forms/designer/definitions$", "form.save"), ("POST", r"/approval-flows$", "flow.save")]
EXPECT = {"tree.addGroup": "column.create", "tree.newForm": "column.create", "form.rename": "column.rename", "form.save": "form.save", "approval.save_draft": "flow.save"}

def gate(method, path, head):
    """照第 6.8 节：带 AI 标记的写请求只放行四种，且必须有没用过、对得上的凭证。没有标记的完全不管"""
    kind = next((k for m, r, k in WRITES if m == method and re.search(r, path)), None)
    if method == "GET": return None, kind
    ai = head.get("X-Jdy2-Cube-Actor") == "ai"
    DB["writes"].append({"kind": kind or f"{method} {path}", "ai": ai, "at": time.time()})
    if not ai: return None, kind
    if not kind: DB["bad"].append(f"禁止的写入 {method} {path}"); return (403, {"code": "CUBE_WRITE_FORBIDDEN", "message": "AI 不能做这个操作"}), kind
    t = DB["tickets"].get(head.get("X-Jdy2-Cube-Ticket") or "")
    if not t: DB["bad"].append(f"没带凭证 {kind}"); return (403, {"code": "CUBE_TICKET_REQUIRED", "message": "没有凭证"}), kind
    if t["used"] or EXPECT.get(t["action"]) != kind: DB["bad"].append(f"凭证不对 {kind}"); return (403, {"code": "CUBE_TICKET_INVALID", "message": "凭证用过或不匹配"}), kind
    t["used"] = True; t["kind"] = kind
    DB["writes"][-1]["step"] = t["step"]
    return None, kind

def api(method, path, q, b, head=None):
    head = head or {}
    if path == "/__d3/reset":
        DB.update(columns=[], defs={}, publish={}, calls=[], writes=[], tickets={}, flows=[], forced={}, bad=[]); return 200, {}
    if path == "/__d3/dump": return 200, DB
    if path == "/__d3/force":  # {"kind": "form.save", "mode": "status|drop|lost", "status": 409, "times": 1}
        DB["forced"][b["kind"]] = b; return 200, {}
    if path == "/__d3/touch":  # 假装别人先保存了一版
        d = DB["defs"][int(b["column_id"])]; d["id"] = nid()
        if b.get("label"): d["body"]["schema"]["fieldSchema"][0]["label"] = b["label"]
        return 200, {"id": d["id"]}
    if path == "/__d3/ticket":
        t = f"t{nid()}"; DB["tickets"][t] = {"step": b["step"], "action": b["action"], "base": b.get("base"), "used": False, "at": time.time()}
        return 200, {"ticket": t, "expires_in": 120, "allow": []}
    if path == "/__d3/verify":
        t = next((x for x in reversed(list(DB["tickets"].values())) if x["step"] == b["step"] and x["used"]), None)
        if not t or not t.get("result"): return 200, {"state": "not_done"}
        return 200, {"state": "done", **t["result"]}
    bad, kind = gate(method, path, head)
    if bad: return bad
    f = DB["forced"].get(kind)
    if f and f.get("times", 1) > 0 and f["mode"] != "lost":
        f["times"] = f.get("times", 1) - 1
        if f["mode"] == "drop": return 0, None
        return f["status"], f.get("body") or {"message": "模拟失败"}
    st, obj = serve(method, path, q, b)
    if kind and st < 300:
        t = DB["tickets"].get(head.get("X-Jdy2-Cube-Ticket") or "")
        if t: t["result"] = {"flow.save": {"flow_id": obj["id"]}, "form.save": {"definition_id": obj["id"], "column_id": int(b.get("column_id") or 0)}}.get(kind, {"column_id": obj["id"]})
    if f and f.get("times", 1) > 0 and f["mode"] == "lost":  # 存上了，但回应丢了
        f["times"] = f.get("times", 1) - 1
        return 0, None
    return st, obj

def serve(method, path, q, b):
    m = re.match(r"^/api/v1/system-apps/(\d+)/columns(?:/(\d+))?(/.*)?$", path)
    if m:
        cid, tail = m.group(2) and int(m.group(2)), m.group(3) or ""
        if path.endswith(("/tree", "/visible-tree")): return 200, tree()
        if cid is None and method == "POST":
            c = {"id": nid(), "system_app_id": SYS, "parent_id": b.get("parent_id"), "node_type": b["node_type"], "name": b.get("name") or "未命名",
                 "sort_no": len(DB["columns"]), "code": None, "status": "draft", "version": 1}
            DB["columns"].append(c); return 201, c
        c = next((x for x in DB["columns"] if x["id"] == cid), None)
        if tail == "/publish":
            if method == "PUT": DB["publish"][cid] = b
            return 200, {"system_app_id": SYS, "column_id": cid, "status": 1, "version": 1, "scopes": [], **DB["publish"].get(cid, {})}
        if c and tail == "/name": c["name"] = b["name"]; c["version"] += 1; return 200, c
        if c and tail == "/move": c["version"] += 1; return 200, c
        if c and method == "DELETE": DB["columns"].remove(c); return 200, c
    if path == "/api/v1/forms/designer/definitions":
        if method == "POST":
            old = DB["defs"].get(int(b["column_id"])); base = b.get("base_definition_id")
            if old and base and int(base) != old["id"]: return 409, {"code": "DEFINITION_STALE", "message": "这张表单刚被别人改过，请重新打开后再改"}
            if old and not base: DB["bad"].append("保存没带版本号")
            i = nid(); DB["defs"][int(b["column_id"])] = {"id": i, "body": b}
            return 200, {"id": i, "mongo_object_id": "0" * 24, "version": 1, "tenant_mysql": "", "tenant_mongodb": ""}
        d = DB["defs"].get(int((q.get("column_id") or ["0"])[0]))
        if not d: return 404, {"message": "not found"}
        b = d["body"]
        return 200, {"definition": {"id": d["id"], "mongo_object_id": "0" * 24, "form_key": b.get("form_key"), "title": "", "version": 1, "status": "draft",
                                    "system_id": 1, "column_id": b["column_id"]}, "schema": b["schema"]}
    if path == "/api/v1/forms/designer/data-sources":
        ex = int((q.get("exclude_column_id") or ["0"])[0])
        return 200, {"system_id": SYS, "category": "form", "items": [
            {"column_id": c["id"], "system_id": SYS, "parent_id": c["parent_id"], "name": c["name"], "code": None, "node_type": c["node_type"], "status": "draft",
             "definition_id": DB["defs"][c["id"]]["id"], "definition_title": c["name"], "form_key": None, "mongo_object_id": "0" * 24, "has_definition": True}
            for c in DB["columns"] if c["id"] in DB["defs"] and c["id"] != ex]}
    if path == "/api/v1/forms/designer/data-sources/display-fields": return 200, display_fields(int((q.get("column_id") or ["0"])[0]))
    m = re.match(r"^/api/v1/approval-flows(?:/(current|\d+))?(/enable)?$", path)
    if m:
        cid = int((q.get("column_id") or [b.get("column_id") or 0])[0] if q.get("column_id") else (b.get("column_id") or 0))
        if method == "POST" and m.group(2): DB["bad"].append("启用了审批流"); return 200, {}
        if method == "POST":
            d = next((x for x in DB["flows"] if x["id"] == b.get("id")), None)
            if d and b.get("expected_updated_at") and b["expected_updated_at"] != d["updated_at"]: return 409, {"message": "该流程已被他人修改，请刷新后再试"}
            if not d:
                d = {"id": nid(), "system_id": SYS, "column_id": cid, "version": 1, "status": "draft", "created_by": 1, "published_by": None, "published_at": None, "created_at": NOW, "running_instance_count": 0}
                DB["flows"].append(d)
            DB["seq"] += 1
            d["flow"] = b["flow"]; d["node_count"] = count(b["flow"]["nodes"]); d["updated_at"] = "2026-12-16 10:%02d:%02d" % (DB["seq"] // 60 % 60, DB["seq"] % 60)
            return 200, d
        if m.group(1) and m.group(1) != "current": return 200, next((x for x in DB["flows"] if x["id"] == int(m.group(1))), {})
        mine = [x for x in DB["flows"] if not cid or x["column_id"] == cid]
        if m.group(1): return 200, mine[-1] if mine else {"id": None, "flow": {"nodes": []}}
        return 200, {"items": [{k: v for k, v in x.items() if k != "flow"} for x in reversed(mine)]}
    if path == "/api/v1/ai-generator/cube-build/status": return 404, {"code": "CUBE_DISABLED", "message": "没有开启"}
    if path == "/api/v1/forms/rules": return 404, {"code": "FORM_RULES_DISABLED", "message": "disabled"}
    if path.endswith("/access-members"):
        return 200, {"items": MEMBERS, "data": MEMBERS} if os.environ.get("D3_WRAP") else MEMBERS
    fixed = {
        "/api/v1/auth/me": USER, "/api/v1/users/menu": {"menus": MENUS}, "/api/v1/companies/me/subscription": SUB,
        "/api/v1/form-designer/maintain-access": {"access": "edit"}, "/api/v1/weixin/access": {"access": "edit"},
        "/api/v1/system-apps": SYSTEMS, "/api/v1/system-apps/101": SYSTEMS[0], "/api/v1/system-apps/accessible": SYSTEMS, "/api/v1/system-apps/designable": SYSTEMS,
        "/api/v1/approval-runtime/tasks/mine/count": {"count": 0}, "/api/v1/auth/logout": {"message": "ok"},
        "/api/v1/org/depts/tree": {"items": []},
        "/api/v1/company-cert/me": {"company_id": 1, "company_name": "试验企业", "certification_status": "certified", "access": "edit", "profile": None,
                                    "pending_application": None, "latest_application": None},
    }
    if path in fixed: return 200, fixed[path]
    DB["calls"].append(f"未覆盖 {method} {path}")
    return 200, {"code": "0000", "success": True, "data": [], "items": [], "list": [], "total": 0, "count": 0}

MEMBERS = [{"iam_user_id": i, "display_name": n, "employee_no": f"E{i}", "primary_department_name": "设备部", "permission_level": "employee",
            "member_status": "active", "mobile": "", "email": None} for i, n in enumerate(["甲", "乙", "丙"], 1)]

class H(SimpleHTTPRequestHandler):
    def __init__(self, *a, **k): super().__init__(*a, directory=WEB, **k)
    def log_message(self, *a): pass
    def handle_api(self, method):
        u = urlparse(self.path); n = int(self.headers.get("Content-Length") or 0)
        try: b = json.loads(self.rfile.read(n) or b"{}")
        except Exception: b = {}
        if not u.path.startswith("/__d3"): time.sleep(LAT)
        with LOCK: st, obj = api(method, u.path, parse_qs(u.query), b, self.headers)
        if st == 0:  # 断线：不给任何回应
            self.close_connection = True; self.connection.close(); return
        raw = json.dumps(obj, ensure_ascii=False).encode()
        self.send_response(st); self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Content-Length", str(len(raw))); self.send_header("Cache-Control", "no-store"); self.cors(); self.end_headers(); self.wfile.write(raw)
    def do_GET(self):
        p = urlparse(self.path).path
        if p.startswith(("/api/", "/crontab/", "/qr/", "/bridge-api/", "/__d3/")): return self.handle_api("GET")
        if p != "/" and not os.path.exists(os.path.join(WEB, p.lstrip("/"))): self.path = "/index.html"
        return super().do_GET()
    def cors(self):
        o = self.headers.get("Origin") or ""
        if o.startswith("http://127.0.0.1:"):
            for k, v in (("Origin", o), ("Headers", "*, Authorization, Content-Type, " + (self.headers.get("Access-Control-Request-Headers") or "")), ("Methods", "GET,POST,PUT,PATCH,DELETE")): self.send_header("Access-Control-Allow-" + k, v)
    def do_OPTIONS(self): self.send_response(204); self.cors(); self.end_headers()
    def do_POST(self): self.handle_api("POST")
    def do_PUT(self): self.handle_api("PUT")
    def do_DELETE(self): self.handle_api("DELETE")
    def do_PATCH(self): self.handle_api("PATCH")

ThreadingHTTPServer(("127.0.0.1", PORT), H).serve_forever()
