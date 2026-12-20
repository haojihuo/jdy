#!/usr/bin/env python3
"""津点云前端原型：本地静态托管 + 假后端。

- 静态：web/ 下的 vueweb 构建产物，history 路由回落到 index.html
- 接口：/api/** 全部在本地 mock，登录不校验账号密码
- 没覆盖到的接口记录到 logs/unhandled.log，返回通用的空成功响应

用法：python3 mock_server.py  [端口，默认 5174]
"""
import json
import os
import re
import sys
import time
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import urlparse, parse_qs

ROOT = os.path.dirname(os.path.abspath(__file__))
WEB = os.path.join(ROOT, "web")
LOG_DIR = os.path.join(ROOT, "logs")
PORT = int(sys.argv[1]) if len(sys.argv) > 1 else 5174

os.makedirs(LOG_DIR, exist_ok=True)

NOW = time.strftime("%Y-%m-%d %H:%M:%S")
TOKEN = "prototype-token"
COMPANY = {"company_id": 1, "company_name": "演示企业（原型）"}
USER = {
    "user_id": 1,
    "company_id": 1,
    "username": "demo",
    "display_name": "演示用户",
    "mobile": "13800000000",
    "company_name": COMPANY["company_name"],
    "identity": "owner",
    "is_owner": True,
    "must_change_password": False,
    "wechat_bound": False,
    "wechat_bound_at": None,
    "avatar_file_id": None,
}

# ---------- 菜单：全部路由放开 ----------
SKIP_ROUTES = {"403", "404", "500", "login", "login_wechat-callback", "share", "share_form", "iframe-page"}


# overlay 新加的页面在前端语言包里没有标题，这里直接给中文名
TITLES = {
    "ai-tools": "AI 工具", "ai-insight": "AI 洞察", "ai-studio": "AI 工作室", "ai-system": "AI 系统",
    "plan-center": "套餐中心", "survey": "问卷管理", "survey_list": "问卷列表", "survey_stats": "问卷统计",
    "survey_template": "问卷模板", "survey-editor": "问卷编辑", "hardsys": "写死系统", "hardsys_preview": "系统预览",
    "hardsys_view": "系统查看", "hardsys-studio": "写死系统工作台", "basic-settings_hardsys-settings": "写死系统设置",
    "weboffice": "在线文档", "report-view": "报表查看", "form-print_editor": "打印模板编辑",
}


def menu_item(name):
    if name in TITLES:
        return {"routeKey": name, "title": TITLES[name]}
    return {"routeKey": name, "i18nKey": f"route.{name}"}


def build_menus():
    with open(os.path.join(ROOT, "route-names.txt"), encoding="utf-8") as f:
        names = [n.strip() for n in f if n.strip() and n.strip() not in SKIP_ROUTES]
    tops = [n for n in names if "_" not in n]
    menus = []
    order = ["home"] + [n for n in tops if n != "home"]
    for top in order:
        item = menu_item(top)
        kids = [n for n in names if n.startswith(top + "_")]
        if kids:
            item["children"] = [menu_item(k) for k in kids]
        menus.append(item)
    return menus


MENUS = build_menus()

SYSTEMS = [
    {"id": i + 1, "name": n, "icon": None, "code": c, "created_by_user_id": 1, "created_at": NOW, "updated_at": NOW}
    for i, (n, c) in enumerate([("隐患随手拍", "yinhuan"), ("设备巡检", "inspect"), ("合同管理", "contract")])
]

# 组织架构示例数据
DEPTS = [
    {"id": 1, "company_id": 1, "parent_id": None, "name": COMPANY["company_name"], "sort_order": 0, "status": 1,
     "path": "/1/", "depth": 0, "member_count": 8, "children": [
         {"id": 2, "company_id": 1, "parent_id": 1, "name": "安全环保部", "sort_order": 1, "status": 1, "path": "/1/2/", "depth": 1, "member_count": 3, "children": []},
         {"id": 3, "company_id": 1, "parent_id": 1, "name": "设备部", "sort_order": 2, "status": 1, "path": "/1/3/", "depth": 1, "member_count": 3, "children": []},
         {"id": 4, "company_id": 1, "parent_id": 1, "name": "综合办公室", "sort_order": 3, "status": 1, "path": "/1/4/", "depth": 1, "member_count": 2, "children": []},
     ]},
]
_DEPT_NAME = {2: "安全环保部", 3: "设备部", 4: "综合办公室"}
MEMBERS = [
    {"id": i + 1, "user_id": i + 1, "display_name": name, "employee_no": f"E{1001 + i}", "email": None,
     "permission_level": lvl, "primary_dept_id": dept, "primary_department_name": _DEPT_NAME[dept],
     "mobile": f"1380000{1000 + i}", "wechat_bound": i % 3 == 0, "weixin_oa_bound": False,
     "member_status": "active", "has_transfer_history": False, "is_creator": i == 0,
     "departments": [{"dept_id": dept, "dept_name": _DEPT_NAME[dept], "is_primary": True, "is_dept_head": i in (0, 3, 6)}]}
    for i, (name, lvl, dept) in enumerate([
        ("演示用户", "super_admin", 2), ("张伟", "admin", 2), ("王芳", "employee", 2),
        ("李强", "admin", 3), ("刘洋", "employee", 3), ("陈静", "employee", 3),
        ("杨磊", "admin", 4), ("赵敏", "employee", 4)])
]

SUBSCRIPTION = {
    "company_id": 1, "plan_id": 100, "plan_code": "UNLIMITED", "plan_name": "无限套餐（原型）",
    "status": "active", "expires_at": "2126-12-31 23:59:59", "grace_ends_at": None,
    "remaining_days": 36500, "readonly": False, "is_platform": True,
}


def ok(data):
    """flat request 风格：{code:'0000', data}"""
    return {"code": "0000", "msg": "ok", "message": "ok", "success": True, "data": data}


def page(items):
    return ok({"list": items, "items": items, "records": items, "rows": items, "data": items,
               "total": len(items), "page": 1, "per_page": 20, "current_page": 1, "last_page": 1})


# 精确/正则路由：(方法, 正则) -> 返回体（可为函数）
ROUTES = [
    # --- 认证（裸 axios，返回体即业务数据）---
    ("POST", r"^/api/v1/auth/companies$", lambda q, b: {"user_id": 1, "companies": [COMPANY], "suspended_companies": []}),
    ("POST", r"^/api/v1/auth/login$", lambda q, b: {"user_id": 1, "company_id": 1, "token": TOKEN, "token_type": "Bearer", "must_change_password": False}),
    ("POST", r"^/api/v1/auth/prelogin-session$", lambda q, b: {"user_id": 1, "token": TOKEN, "token_type": "Bearer"}),
    ("POST", r"^/api/v1/auth/(refresh|refresh-token)$", lambda q, b: {"token": TOKEN, "token_type": "Bearer", "refreshToken": TOKEN}),
    ("POST", r"^/api/v1/auth/logout$", lambda q, b: {"message": "ok"}),
    ("GET", r"^/api/v1/auth/me$", lambda q, b: USER),
    ("POST", r"^/api/v1/auth/sms/send$", lambda q, b: {"message": "原型环境：验证码随便填", "expires_in": 300}),
    ("POST", r"^/api/v1/auth/register$", lambda q, b: {"user_id": 1, "username": "demo", "mobile": "13800000000"}),
    # --- 菜单 ---
    ("GET", r"^/api/v1/users/menu$", lambda q, b: {"menus": MENUS}),
    # --- 企业 / 套餐 / 权限 ---
    ("GET", r"^/api/v1/companies/me/subscription$", lambda q, b: SUBSCRIPTION),
    ("GET", r"^/api/v1/plan-center/overview$", lambda q, b: {
        "is_platform": True, "subscription": SUBSCRIPTION, "current_plan": None, "catalog": [],
        "usage": {}, "contact": "原型环境", "bridge": None}),
    ("GET", r"^/api/v1/company-cert/me$", lambda q, b: {
        "company_id": 1, "company_name": COMPANY["company_name"], "certification_status": "certified",
        "access": "edit", "profile": None, "pending_application": None, "latest_application": None}),
    ("GET", r"^/api/v1/weixin/access$", lambda q, b: {"access": "edit"}),
    ("GET", r"^/api/v1/system-apps/(accessible|designable)$", lambda q, b: SYSTEMS),
    ("GET", r"^/api/v1/system-apps$", lambda q, b: SYSTEMS),
    ("GET", r"^/api/v1/form-designer/maintain-access$", lambda q, b: {"access": "edit"}),
    ("GET", r"^/api/v1/org/depts/tree$", lambda q, b: {"items": DEPTS}),
    ("GET", r"^/api/v1/org/members/stats$", lambda q, b: {
        "total": len(MEMBERS), "active_count": len(MEMBERS), "frozen_count": 0,
        "wechat_bound_count": sum(m["wechat_bound"] for m in MEMBERS)}),
    ("GET", r"^/api/v1/org/members$", lambda q, b: {
        "items": [m for m in MEMBERS if "dept_id" not in q or int(q["dept_id"][0]) in (1, m["primary_dept_id"])],
        "total": len(MEMBERS), "page": 1, "page_size": 20}),
    ("GET", r"^/api/v1/approval-runtime/tasks/mine/count$", lambda q, b: {"count": 3}),
    ("GET", r"^/api/v1/ai-generator/quota$", lambda q, b: {"data": {
        "company_id": 1, "period": "2026-12", "limit": -1, "used": 0, "remaining": -1, "percent": 0,
        "unlimited": True, "in_plan": True, "enforced": False, "warn": False, "exhausted": False,
        "resets_at": "2027-01-01 00:00:00", "resets_at_label": "1 月 1 日"}}),
]


def generic(method):
    """尽量兼容各种取法：res.data.data / .items / .list / .count；Array.isArray(res.data) 为 false 时页面按空处理"""
    if method == "GET":
        return {"code": "0000", "msg": "ok", "message": "ok", "success": True, "data": [],
                "items": [], "list": [], "records": [], "rows": [], "total": 0, "count": 0,
                "meta": {"total": 0, "current_page": 1, "last_page": 1, "per_page": 20}}
    return ok({"id": 1, "success": True})


class Handler(SimpleHTTPRequestHandler):
    def __init__(self, *a, **kw):
        super().__init__(*a, directory=WEB, **kw)

    def log_message(self, fmt, *args):
        pass

    def end_headers(self):
        self.send_header("Access-Control-Allow-Origin", "*")
        self.send_header("Access-Control-Allow-Headers", "*")
        self.send_header("Access-Control-Allow-Methods", "GET,POST,PUT,PATCH,DELETE,OPTIONS")
        super().end_headers()

    def do_OPTIONS(self):
        self.send_response(204)
        self.end_headers()

    def _json(self, obj, status=200):
        body = json.dumps(obj, ensure_ascii=False).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Content-Length", str(len(body)))
        self.send_header("Cache-Control", "no-store")
        self.end_headers()
        self.wfile.write(body)

    def _api(self, method):
        u = urlparse(self.path)
        length = int(self.headers.get("Content-Length") or 0)
        raw = self.rfile.read(length) if length else b""
        try:
            body = json.loads(raw or b"{}")
        except Exception:
            body = {}
        q = parse_qs(u.query)
        for m, pat, fn in ROUTES:
            if m == method and re.match(pat, u.path):
                return self._json(fn(q, body))
        with open(os.path.join(LOG_DIR, "unhandled.log"), "a", encoding="utf-8") as f:
            f.write(f"{method} {u.path}?{u.query}\n")
        return self._json(generic(method))

    def _is_api(self):
        p = urlparse(self.path).path
        return p.startswith(("/api/", "/crontab/", "/qr/", "/bridge-api/", "/storage/", "/up/"))

    def do_GET(self):
        if self._is_api():
            return self._api("GET")
        path = urlparse(self.path).path
        full = os.path.join(WEB, path.lstrip("/"))
        if path != "/" and not os.path.exists(full):
            self.path = "/index.html"  # SPA history 回落
        return super().do_GET()

    def do_POST(self):
        return self._api("POST")

    def do_PUT(self):
        return self._api("PUT")

    def do_PATCH(self):
        return self._api("PATCH")

    def do_DELETE(self):
        return self._api("DELETE")


if __name__ == "__main__":
    print(f"原型已启动： http://localhost:{PORT}  （任意账号密码登录）")
    ThreadingHTTPServer(("127.0.0.1", PORT), Handler).serve_forever()
