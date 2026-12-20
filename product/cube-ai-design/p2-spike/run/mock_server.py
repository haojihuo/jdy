#!/usr/bin/env python3
"""试验用假后端：静态托管 vueweb 构建产物 + 有状态的栏目 / 表单定义 / 发布接口（只在内存里）。
用法：python3 mock_server.py <dist 目录> <端口> <prototype/route-names.txt>
"""
import json, os, re, sys, time
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import urlparse, parse_qs

WEB, PORT, ROUTES_FILE = sys.argv[1], int(sys.argv[2]), sys.argv[3]
LAT = float(os.environ.get("P2_LATENCY_MS", "60")) / 1000
NOW = time.strftime("%Y-%m-%d %H:%M:%S")
DB = {"columns": [], "defs": {}, "publish": {}, "seq": 100, "calls": []}
USER = {"user_id": 1, "company_id": 1, "username": "demo", "display_name": "演示用户", "mobile": "", "company_name": "试验企业",
        "identity": "owner", "is_owner": True, "must_change_password": False, "wechat_bound": False, "wechat_bound_at": None, "avatar_file_id": None}
SYSTEMS = [{"id": 1, "name": "设备报修（试验）", "icon": None, "code": "repair", "created_by_user_id": 1, "created_at": NOW, "updated_at": NOW}]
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

def api(method, path, q, b):
    if path == "/__p2/reset":
        DB.update(columns=[], defs={}, publish={}, calls=[]); return 200, {}
    if path == "/__p2/dump": return 200, DB
    m = re.match(r"^/api/v1/system-apps/(\d+)/columns(?:/(\d+))?(/.*)?$", path)
    if m:
        cid, tail = m.group(2) and int(m.group(2)), m.group(3) or ""
        if path.endswith(("/tree", "/visible-tree")): return 200, tree()
        if cid is None and method == "POST":
            c = {"id": nid(), "system_app_id": 1, "parent_id": b.get("parent_id"), "node_type": b["node_type"], "name": b.get("name") or "未命名",
                 "sort_no": len(DB["columns"]), "code": None, "status": "draft", "version": 1}
            DB["columns"].append(c); return 201, c
        c = next((x for x in DB["columns"] if x["id"] == cid), None)
        if tail == "/publish":
            if method == "PUT": DB["publish"][cid] = b
            return 200, {"system_app_id": 1, "column_id": cid, "status": 1, "version": 1, "scopes": [], **DB["publish"].get(cid, {})}
        if c and tail == "/name": c["name"] = b["name"]; c["version"] += 1; return 200, c
        if c and tail == "/move": c["version"] += 1; return 200, c
        if c and method == "DELETE": DB["columns"].remove(c); return 200, c
    if path == "/api/v1/forms/designer/definitions":
        if method == "POST":
            i = nid(); DB["defs"][int(b["column_id"])] = {"id": i, "body": b}
            return 200, {"id": i, "mongo_object_id": "0" * 24, "version": 1, "tenant_mysql": "", "tenant_mongodb": ""}
        d = DB["defs"].get(int((q.get("column_id") or ["0"])[0]))
        if not d: return 404, {"message": "not found"}
        b = d["body"]
        return 200, {"definition": {"id": d["id"], "mongo_object_id": "0" * 24, "form_key": b.get("form_key"), "title": "", "version": 1, "status": "draft",
                                    "system_id": 1, "column_id": b["column_id"]}, "schema": b["schema"]}
    if path == "/api/v1/forms/rules": return 404, {"code": "FORM_RULES_DISABLED", "message": "disabled"}
    if path.endswith("/access-members"):
        return 200, {"items": MEMBERS, "data": MEMBERS} if os.environ.get("P2_WRAP") else MEMBERS
    fixed = {
        "/api/v1/auth/me": USER, "/api/v1/users/menu": {"menus": MENUS}, "/api/v1/companies/me/subscription": SUB,
        "/api/v1/form-designer/maintain-access": {"access": "edit"}, "/api/v1/weixin/access": {"access": "edit"},
        "/api/v1/system-apps": SYSTEMS, "/api/v1/system-apps/1": SYSTEMS[0], "/api/v1/system-apps/accessible": SYSTEMS, "/api/v1/system-apps/designable": SYSTEMS,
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
        if not u.path.startswith("/__p2"): time.sleep(LAT)
        st, obj = api(method, u.path, parse_qs(u.query), b)
        raw = json.dumps(obj, ensure_ascii=False).encode()
        self.send_response(st); self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Content-Length", str(len(raw))); self.send_header("Cache-Control", "no-store"); self.end_headers(); self.wfile.write(raw)
    def do_GET(self):
        p = urlparse(self.path).path
        if p.startswith(("/api/", "/crontab/", "/qr/", "/bridge-api/", "/__p2/")): return self.handle_api("GET")
        if p != "/" and not os.path.exists(os.path.join(WEB, p.lstrip("/"))): self.path = "/index.html"
        return super().do_GET()
    def do_POST(self): self.handle_api("POST")
    def do_PUT(self): self.handle_api("PUT")
    def do_DELETE(self): self.handle_api("DELETE")
    def do_PATCH(self): self.handle_api("PATCH")

ThreadingHTTPServer(("127.0.0.1", PORT), H).serve_forever()
