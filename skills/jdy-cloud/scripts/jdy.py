#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
jdy.py —— 津点云低代码平台命令行（供 WorkBuddy / AI 代理调用）。

只依赖 Python 3.8+ 标准库。所有输出都是一行 JSON：
  成功  {"ok": true,  "status": 200, "data": ...}
  失败  {"ok": false, "status": 403, "code": "SUBSCRIPTION_EXPIRED", "message": "...", "detail": ...}
退出码：0 成功；1 参数错误；2 登录/鉴权失败；3 接口返回 4xx；4 网络或 5xx；5 当前环境不支持该功能。

环境变量：
  JDY_BASE_URL    网关站点，默认 https://jdy-cloud.jdyclouds.com（5174 测试环境）；现网 https://mp.jdyclouds.com
  JDY_MOBILE      登录手机号（接口字段叫 username，但必须是手机号）
  JDY_PASSWORD    登录密码
  JDY_COMPANY_ID  企业 id；不填且账号只属于一家企业时自动选中
  JDY_TOKEN_FILE  token 缓存文件，默认 <用户缓存目录>/jdy-cloud/tokens.json
                  （Linux/macOS：$XDG_CACHE_HOME 或 ~/.cache；Windows：%LOCALAPPDATA%）
  JDY_TIMEOUT     普通请求超时秒数，默认 60

用法示例：
  python jdy.py auth me
  python jdy.py system create --name 设备点检
  python jdy.py column add 12 --type form --name 点检记录
  python jdy.py form quick 12 34 --title 点检记录 --fields "设备名称:input_text:required,数量:number,等级:select=高|中|低"
  python jdy.py column publish 12 34 --definition-id 56
  python jdy.py data create 12 34 --definition-id 56 --values '{"f1":"锅炉","f2":3}'
  python jdy.py ai auto "做一个设备点检系统" --name 设备点检
"""
from __future__ import annotations

import argparse
import json
import os
import random
import re
import sys
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
from typing import Any, Dict, List, Optional, Tuple

VERSION = "1.0.0"
DEFAULT_BASE = "https://jdy-cloud.jdyclouds.com"
API = "/api/v1"

# ---------------------------------------------------------------------------
# 输出与退出
# ---------------------------------------------------------------------------

EXIT_OK, EXIT_USAGE, EXIT_AUTH, EXIT_API, EXIT_NET, EXIT_UNSUPPORTED = 0, 1, 2, 3, 4, 5


def _stdout_utf8() -> None:
    for stream in (sys.stdout, sys.stderr):
        try:
            stream.reconfigure(encoding="utf-8")  # type: ignore[attr-defined]
        except Exception:
            pass


def emit(payload: Dict[str, Any], code: int = EXIT_OK) -> None:
    print(json.dumps(payload, ensure_ascii=False, default=str))
    sys.exit(code)


def ok(data: Any, status: int = 200, **extra: Any) -> None:
    out: Dict[str, Any] = {"ok": True, "status": status, "data": data}
    out.update(extra)
    emit(out, EXIT_OK)


def fail(code: str, message: str, status: int = 0, detail: Any = None, exit_code: int = EXIT_API) -> None:
    out: Dict[str, Any] = {"ok": False, "status": status, "code": code, "message": message}
    if detail is not None:
        if isinstance(detail, dict):
            # Laravel debug 模式会带整段堆栈，对 AI 没用，只留业务字段
            detail = {k: v for k, v in detail.items() if k not in ("trace", "file", "line", "exception")}
        out["detail"] = detail
    emit(out, exit_code)


class ApiError(Exception):
    def __init__(self, status: int, body: Any, url: str):
        super().__init__(f"HTTP {status} {url}")
        self.status = status
        self.body = body
        self.url = url

    def code(self) -> str:
        if isinstance(self.body, dict):
            for key in ("code", "error_code", "error"):
                value = self.body.get(key)
                if isinstance(value, str) and value:
                    return value
        return f"HTTP_{self.status}"

    def message(self) -> str:
        if isinstance(self.body, dict):
            msg = self.body.get("message")
            if isinstance(msg, str) and msg:
                errors = self.body.get("errors")
                if isinstance(errors, dict) and errors:
                    first = next(iter(errors.values()))
                    if isinstance(first, list) and first:
                        return f"{msg}（{first[0]}）"
                return msg
        if isinstance(self.body, str) and self.body.strip():
            text = self.body.strip()
            if text.lstrip().startswith("<"):
                # nginx / 网关的 HTML 错误页：取 <title> 即可，504 多半是后端慢，操作可能已经生效
                m = re.search(r"<title>(.*?)</title>", text, re.I | re.S)
                title = (m.group(1).strip() if m else f"HTTP {self.status}")
                if self.status in (502, 504):
                    title += "（网关超时：后端仍可能已处理，先用查询命令核对再决定是否重试）"
                return title
            return text[:300]
        return f"HTTP {self.status}"


# ---------------------------------------------------------------------------
# HTTP 客户端 + token 缓存
# ---------------------------------------------------------------------------


def default_token_file() -> str:
    """token 缓存的默认位置：当前用户自己的缓存目录。

    原来放在系统临时目录下的固定文件名（/tmp/jdy-cloud-tokens.json），多用户机器上别人可以
    预先建同名文件或符号链接、或在写入瞬间读到约 30 天有效的 token（审计 Z-166）。
    """
    if os.name == "nt":
        root = os.environ.get("LOCALAPPDATA") or os.path.join(os.path.expanduser("~"), "AppData", "Local")
    else:
        root = os.environ.get("XDG_CACHE_HOME") or os.path.join(os.path.expanduser("~"), ".cache")
    return os.path.join(root, "jdy-cloud", "tokens.json")


class Client:
    def __init__(self, base: str, mobile: str, password: str, company_id: Optional[int], token_file: str, timeout: int):
        self.base = base.rstrip("/")
        self.mobile = mobile
        self.password = password
        self.company_id = company_id
        self.token_file = token_file
        self.timeout = timeout
        self._token: Optional[str] = None
        self.user_id: Optional[int] = None

    # ---- token 缓存 ----
    def _cache_key(self) -> str:
        return f"{self.base}|{self.mobile}|{self.company_id or 0}"

    def _load_cache(self) -> Dict[str, Any]:
        try:
            with open(self.token_file, "r", encoding="utf-8") as fh:
                data = json.load(fh)
                return data if isinstance(data, dict) else {}
        except Exception:
            return {}

    def _save_cache(self, cache: Dict[str, Any]) -> None:
        # 审计 Z-166：临时文件用 mkstemp 创建（O_CREAT|O_EXCL，权限从一开始就是 0600、文件名随机），
        # 再 os.replace 到目标位置；目标若是别人预置的符号链接，replace 换掉的是链接本身，不会写到链接指向处。
        # 缓存目录不存在时按 0700 创建。写缓存失败不影响本次调用（下次重新登录即可）。
        tmp = None
        try:
            folder = os.path.dirname(os.path.abspath(self.token_file))
            os.makedirs(folder, mode=0o700, exist_ok=True)
            fd, tmp = tempfile.mkstemp(prefix=".jdy-tokens-", suffix=".tmp", dir=folder)
            with os.fdopen(fd, "w", encoding="utf-8") as fh:
                json.dump(cache, fh)
            os.replace(tmp, self.token_file)
            tmp = None
        except Exception:
            pass
        finally:
            if tmp is not None:
                try:
                    os.unlink(tmp)
                except OSError:
                    pass

    def cached_token(self) -> Optional[str]:
        entry = self._load_cache().get(self._cache_key())
        if isinstance(entry, dict) and isinstance(entry.get("token"), str):
            self.user_id = entry.get("user_id")
            return entry["token"]
        return None

    def remember(self, token: str, user_id: Any) -> None:
        cache = self._load_cache()
        cache[self._cache_key()] = {"token": token, "user_id": user_id, "saved_at": int(time.time())}
        self._save_cache(cache)

    def forget(self) -> None:
        cache = self._load_cache()
        cache.pop(self._cache_key(), None)
        self._save_cache(cache)
        self._token = None

    # ---- 原始请求 ----
    def raw(
        self,
        method: str,
        path: str,
        body: Any = None,
        query: Optional[Dict[str, Any]] = None,
        headers: Optional[Dict[str, str]] = None,
        timeout: Optional[int] = None,
        auth: bool = True,
    ) -> Tuple[int, Any]:
        url = self.base + (path if path.startswith("/api/") else API + path)
        if query:
            clean = {k: v for k, v in query.items() if v is not None}
            if clean:
                url += ("&" if "?" in url else "?") + urllib.parse.urlencode(clean, doseq=True)
        data = None
        hdrs = {"Accept": "application/json", "User-Agent": f"jdy-cloud-skill/{VERSION}"}
        if body is not None:
            data = json.dumps(body, ensure_ascii=False).encode("utf-8")
            hdrs["Content-Type"] = "application/json"
        if auth:
            token = self.token()
            hdrs["Authorization"] = f"Bearer {token}"
        if headers:
            hdrs.update(headers)
        req = urllib.request.Request(url, data=data, method=method.upper(), headers=hdrs)
        status, text = 0, ""
        # 连接层失败（DNS / TLS 握手 / 连接超时）请求根本没发出去，重试一次是安全的；
        # 服务端已收到请求后的读超时不重试，避免写操作重复。
        for attempt in range(2):
            try:
                with urllib.request.urlopen(req, timeout=timeout or self.timeout) as resp:
                    status = resp.status
                    text = resp.read().decode("utf-8", "replace")
                break
            except urllib.error.HTTPError as e:
                status = e.code
                text = e.read().decode("utf-8", "replace")
                break
            except urllib.error.URLError as e:
                if attempt == 0:
                    time.sleep(2)
                    continue
                fail("NETWORK_ERROR", f"无法连接 {self.base}：{e.reason}", 0, exit_code=EXIT_NET)
            except TimeoutError:
                fail("TIMEOUT", f"请求超时：{method} {url}", 0, exit_code=EXIT_NET)
        parsed: Any
        try:
            parsed = json.loads(text) if text.strip() else None
        except ValueError:
            parsed = text
        return status, parsed

    def call(self, method: str, path: str, body: Any = None, query: Optional[Dict[str, Any]] = None,
             headers: Optional[Dict[str, str]] = None, timeout: Optional[int] = None, auth: bool = True,
             allow: Tuple[int, ...] = ()) -> Tuple[int, Any]:
        status, parsed = self.raw(method, path, body, query, headers, timeout, auth)
        if status == 401 and auth:
            # token 过期：清缓存重登一次
            self.forget()
            status, parsed = self.raw(method, path, body, query, headers, timeout, auth)
        if status >= 400 and status not in allow:
            raise ApiError(status, parsed, path)
        return status, parsed

    # ---- 登录 ----
    def token(self) -> str:
        if self._token:
            return self._token
        cached = self.cached_token()
        if cached:
            self._token = cached
            return cached
        return self.login()

    def login(self) -> str:
        if not self.mobile or not self.password:
            fail("MISSING_CREDENTIALS", "请设置环境变量 JDY_MOBILE 与 JDY_PASSWORD", exit_code=EXIT_AUTH)
        if not self.company_id:
            status, data = self.raw("POST", "/auth/companies", {"username": self.mobile, "password": self.password}, auth=False)
            if status >= 400:
                fail("LOGIN_FAILED", ApiError(status, data, "/auth/companies").message(), status, data, EXIT_AUTH)
            companies = (data or {}).get("companies") or []
            if len(companies) == 1:
                self.company_id = int(companies[0].get("id") or companies[0].get("company_id"))
            else:
                fail("COMPANY_REQUIRED", "该账号属于多家企业，请用 --company 或 JDY_COMPANY_ID 指定", 0,
                     {"companies": companies}, EXIT_AUTH)
        status, data = self.raw("POST", "/auth/login", {
            "username": self.mobile, "password": self.password, "company_id": self.company_id, "client": "pc",
        }, auth=False)
        if status >= 400 or not isinstance(data, dict) or not data.get("token"):
            fail("LOGIN_FAILED", ApiError(status, data, "/auth/login").message(), status, data, EXIT_AUTH)
        self._token = data["token"]
        self.user_id = data.get("user_id")
        self.remember(self._token, self.user_id)
        return self._token


# ---------------------------------------------------------------------------
# 参数辅助
# ---------------------------------------------------------------------------


def parse_json_arg(text: Optional[str], what: str) -> Any:
    if text is None:
        return None
    try:
        return json.loads(text)
    except ValueError as e:
        fail("BAD_JSON", f"{what} 不是合法 JSON：{e}", exit_code=EXIT_USAGE)


def load_json_file(path: Optional[str], what: str = "--file") -> Any:
    if not path:
        return None
    try:
        with open(path, "r", encoding="utf-8-sig") as fh:
            return json.load(fh)
    except FileNotFoundError:
        fail("FILE_NOT_FOUND", f"{what} 文件不存在：{path}", exit_code=EXIT_USAGE)
    except ValueError as e:
        fail("BAD_JSON", f"{what} 文件不是合法 JSON：{e}", exit_code=EXIT_USAGE)


def body_from(args: argparse.Namespace, base: Optional[Dict[str, Any]] = None) -> Dict[str, Any]:
    """合并 --file（JSON 文件）、--json（内联 JSON）、--set k=v（简单键值）。"""
    body: Dict[str, Any] = dict(base or {})
    file_data = load_json_file(getattr(args, "file", None))
    if isinstance(file_data, dict):
        body.update(file_data)
    inline = parse_json_arg(getattr(args, "json", None), "--json")
    if isinstance(inline, dict):
        body.update(inline)
    for pair in getattr(args, "set", None) or []:
        if "=" not in pair:
            fail("BAD_SET", f"--set 需要 key=value 形式：{pair}", exit_code=EXIT_USAGE)
        k, v = pair.split("=", 1)
        body[k] = coerce(v)
    return body


def coerce(value: str) -> Any:
    low = value.lower()
    if low in ("true", "false"):
        return low == "true"
    if low in ("null", "none"):
        return None
    if re.fullmatch(r"-?\d+", value):
        return int(value)
    if re.fullmatch(r"-?\d+\.\d+", value):
        return float(value)
    if value[:1] in "[{":
        try:
            return json.loads(value)
        except ValueError:
            pass
    return value


def int_list(text: Optional[str]) -> List[int]:
    if not text:
        return []
    return [int(x) for x in re.split(r"[,\s]+", text.strip()) if x]


def str_list(text: Optional[str]) -> List[str]:
    if not text:
        return []
    return [x for x in re.split(r"[,\s]+", text.strip()) if x]


# ---------------------------------------------------------------------------
# 表单字段：22 种类型与默认 specialSettings（对齐设计器 schema-state.ts / ai-service FieldDefaults）
# ---------------------------------------------------------------------------

FIELD_TYPES: Dict[str, Tuple[str, str]] = {
    # type: (中文名, 默认布局宽度)
    "input_text": ("单行文本", "1/3"),
    "textarea": ("多行文本", "full"),
    "number": ("数字", "1/3"),
    "date_time": ("日期时间", "1/3"),
    "date_range": ("日期范围", "1/2"),
    "radio": ("单选按钮组", "1/3"),
    "checkbox": ("复选框组", "1/3"),
    "select": ("下拉框", "1/3"),
    "multi_select": ("下拉复选框", "1/3"),
    "member_picker": ("成员单选", "1/3"),
    "member_multi": ("成员多选", "1/3"),
    "department_picker": ("部门单选", "1/3"),
    "department_multi": ("部门多选", "1/3"),
    "subform": ("子表单", "full"),
    "select_data": ("选择数据", "1/3"),
    "query": ("查询", "full"),
    "attachment": ("附件", "1/3"),
    "image_upload": ("图片", "1/3"),
    "rich_text": ("富文本", "full"),
    "divider": ("分割线", "full"),
    "serial_number": ("流水号", "1/3"),
    "tabs": ("多标签页", "full"),
}

FIELD_ALIASES = {
    "text": "input_text", "string": "input_text", "单行文本": "input_text", "文本": "input_text",
    "多行文本": "textarea", "long_text": "textarea",
    "数字": "number", "int": "number", "float": "number", "金额": "number",
    "date": "date_time", "datetime": "date_time", "日期": "date_time", "日期时间": "date_time",
    "日期范围": "date_range",
    "单选": "radio", "单选按钮组": "radio",
    "多选": "checkbox", "复选框": "checkbox", "复选框组": "checkbox",
    "下拉": "select", "下拉框": "select", "dropdown": "select",
    "下拉复选框": "multi_select", "下拉多选": "multi_select",
    "成员": "member_picker", "成员单选": "member_picker", "member": "member_picker",
    "成员多选": "member_multi",
    "部门": "department_picker", "部门单选": "department_picker", "dept": "department_picker",
    "部门多选": "department_multi",
    "子表": "subform", "子表单": "subform",
    "选择数据": "select_data", "关联": "select_data",
    "查询": "query",
    "附件": "attachment", "file": "attachment",
    "图片": "image_upload", "image": "image_upload",
    "富文本": "rich_text",
    "分割线": "divider",
    "流水号": "serial_number", "编号": "serial_number",
    "标签页": "tabs", "多标签页": "tabs",
}

OPTION_PALETTE = ["#ef4444", "#f59e0b", "#22c55e", "#2080f0", "#8b5cf6", "#ec4899", "#14b8a6"]


def default_options(labels: Optional[List[str]] = None) -> List[Dict[str, str]]:
    labels = labels or ["选项1", "选项2", "选项3"]
    return [{"label": lab, "color": OPTION_PALETTE[i % len(OPTION_PALETTE)]} for i, lab in enumerate(labels)]


def field_defaults(ftype: str, options: Optional[List[str]] = None) -> Dict[str, Any]:
    common_default = {"defaultMode": "custom", "defaultValue": "", "defaultLinkage": None, "defaultFormulaText": ""}
    formula = {"formulaText": "", "formulaMode": "auto"}
    if ftype == "input_text":
        return {"placeholder": "请输入", "maxLength": 50, **formula, **common_default}
    if ftype == "textarea":
        return {"placeholder": "请输入", "rows": 4, **common_default}
    if ftype == "number":
        return {"placeholder": "请输入数字", "precision": 0, "numberFormat": "number", "keepDecimalDigits": False,
                "showThousandsSeparator": False, **formula, **common_default}
    if ftype == "date_time":
        return {"format": "YYYY-MM-DD", "placeholder": "请选择日期", "allowWeekdaysOnly": False, "enableMinTime": False,
                "enableMaxTime": False, "defaultCurrentTime": False, **formula, **common_default}
    if ftype == "date_range":
        return {"format": "YYYY-MM-DD", "startPlaceholder": "开始日期", "endPlaceholder": "结束日期"}
    if ftype == "select":
        return {"placeholder": "请选择", "sourceMode": "custom", "enableOptionColor": True,
                "options": default_options(options), **common_default}
    if ftype == "multi_select":
        return {"placeholder": "请选择", "sourceMode": "custom", "enableOptionColor": True,
                "options": default_options(options), **{**common_default, "defaultValue": []}}
    if ftype == "radio":
        return {"direction": "vertical", "enableOptionColor": False, "options": default_options(options), **common_default}
    if ftype == "checkbox":
        return {"direction": "vertical", "enableOptionColor": False, "options": default_options(options),
                **{**common_default, "defaultValue": []}}
    if ftype == "attachment":
        return {"placeholder": "上传附件", "maxCount": 9, "maxSizeMB": 20,
                "allowedTypes": ".pdf,.doc,.docx,.xls,.xlsx,.zip", "buttonText": "上传附件"}
    if ftype == "image_upload":
        return {"placeholder": "上传图片", "maxCount": 9, "maxSizeMB": 10, "allowedTypes": ".jpg,.jpeg,.png,.gif,.webp",
                "buttonText": "上传图片", "displayMode": "card", "enableImageRecognition": False}
    if ftype == "rich_text":
        return {"minHeight": 240}
    if ftype == "divider":
        return {"styleType": "jd-line-01", "lineColor": "#2080f0", "titleColor": "#5b7cf2", "align": "left",
                "marginTop": 8, "marginBottom": 8}
    if ftype == "subform":
        return {"addable": True, "deletable": True, "addButtonText": "新增一行", "emptyText": "拖拽左侧控件到这里，新增子表字段"}
    if ftype == "select_data":
        return {"sourceFormName": "请选择数据源表单", "buttonText": "选择数据", "placeholder": "请选择关联数据",
                "displayFieldsText": "名称\n编码", "selectedDisplayFields": ["名称", "编码"], "formDisplayFields": [],
                "formDisplayFieldIds": [], "formDisplayConfigured": False, "filterMatchMode": "all", "filters": [],
                "mappingRules": [], "sortField": "", "sortOrder": "asc", "processConfigured": False,
                "allowCreateSourceData": False, "quickFilter": False}
    if ftype == "query":
        return {"showTitle": True, "sourceFormName": "请选择数据源表单", "placeholder": "", "allowMultiple": False,
                "displayFieldsText": "", "selectedDisplayFields": [], "formDisplayFields": [], "formDisplayFieldIds": [],
                "formDisplayConfigured": False, "filterMatchMode": "all", "filters": [], "mappingRules": [],
                "sortField": "", "processConfigured": False, "allowCreateSourceData": False, "quickFilter": False}
    if ftype == "tabs":
        return {"tabs": [{"id": "tab_1", "label": "标签页1"}, {"id": "tab_2", "label": "标签页2"}], "activeTabId": "tab_1",
                "enableCustomColor": False, "customColor": "#5F6FFF"}
    if ftype == "member_picker":
        return {"buttonText": "选择成员", "scope": "all_members", "allowSelf": True, "relatedDepartmentFieldId": "",
                "customScopeMembers": [], "defaultCurrentAccount": False}
    if ftype == "member_multi":
        return {"buttonText": "选择成员", "scope": "all_members", "allowSelf": True, "relatedDepartmentFieldId": "",
                "customScopeMembers": []}
    if ftype == "department_picker":
        return {"buttonText": "选择部门", "scope": "all", "allowSelectParent": True, "defaultCurrentDepartment": False}
    if ftype == "department_multi":
        return {"buttonText": "选择部门", "scope": "all", "maxCount": 50, "allowSelectParent": True}
    if ftype == "serial_number":
        return {"rules": [{"id": "counter_" + "%08x" % random.getrandbits(32), "type": "counter", "digits": 5,
                           "fixedDigits": True, "resetCycle": "none", "initialValue": 1}]}
    return {}


def normalize_type(raw: str) -> str:
    key = raw.strip()
    if key in FIELD_TYPES:
        return key
    if key.lower() in FIELD_TYPES:
        return key.lower()
    if key in FIELD_ALIASES:
        return FIELD_ALIASES[key]
    if key.lower() in FIELD_ALIASES:
        return FIELD_ALIASES[key.lower()]
    fail("BAD_FIELD_TYPE", f"不支持的字段类型「{raw}」，可用：{', '.join(FIELD_TYPES)}", exit_code=EXIT_USAGE)
    return ""


def parse_fields_dsl(text: str) -> List[Dict[str, Any]]:
    """
    字段 DSL：用英文逗号分隔多个字段，每个字段 `标签:类型[:required][:code=xxx][=选项1|选项2]`。
    例：`设备名称:input_text:required,数量:number,等级:select=高|中|低,检查人:member_picker`
    """
    fields: List[Dict[str, Any]] = []
    for idx, chunk in enumerate([c for c in re.split(r",(?![^=]*\|)|，", text) if c.strip()], start=1):
        options: Optional[List[str]] = None
        if "=" in chunk and not re.search(r":code=", chunk):
            chunk, opts = chunk.split("=", 1)
            options = [o.strip() for o in opts.split("|") if o.strip()]
        parts = [p.strip() for p in chunk.split(":")]
        label = parts[0]
        ftype = normalize_type(parts[1]) if len(parts) > 1 and parts[1] else "input_text"
        required = False
        code = None
        for flag in parts[2:]:
            if flag in ("required", "必填", "req", "*"):
                required = True
            elif flag.startswith("code="):
                code = flag[5:]
        fields.append(make_field(idx, label, ftype, required=required, options=options, code=code))
    return fields


def make_field(order: int, label: str, ftype: str, required: bool = False, options: Optional[List[str]] = None,
               code: Optional[str] = None, description: str = "", parent_id: Optional[str] = None) -> Dict[str, Any]:
    name, span = FIELD_TYPES[ftype]
    fid = f"field_{int(time.time() * 1000)}_{order}_{'%05x' % random.getrandbits(20)}"
    return {
        "id": fid,
        "parentId": parent_id,
        "order": order,
        "code": code or f"f{order}",
        "label": label,
        "type": ftype,
        "typeLabel": name,
        "layoutSpan": span,
        "effectiveSpan": span,
        "layoutSpanCustomized": False,
        "required": required,
        "readonly": False,
        "visible": True,
        "description": description,
        "subformWidth": "standard",
        "tabId": None,
        "specialSettings": field_defaults(ftype, options),
    }


def build_form_schema(title: str, fields: List[Dict[str, Any]], layout: str = "triple") -> Dict[str, Any]:
    return {
        "formSchema": {
            "title": title,
            "layoutMode": layout,
            "hiddenFieldPolicy": "recompute_on_hidden",
            "frontendCache": False,
            "buttonConfig": {"submit": True, "draft": True},
            "externalStyle": "default",
            "frontendEvents": "default",
            "fieldCodeSeq": len(fields),
        },
        "fieldSchema": fields,
        "runtimeState": {"selectedFieldId": None, "visibleFieldCount": len([f for f in fields if f.get("visible", True)])},
    }


# ---------------------------------------------------------------------------
# 子命令实现
# ---------------------------------------------------------------------------


def sys_headers(system_id: Optional[int]) -> Dict[str, str]:
    return {"X-System-Id": str(system_id)} if system_id else {}


# ---- auth ----

def cmd_auth(c: Client, a: argparse.Namespace) -> None:
    if a.action == "login":
        c.forget()
        c.login()
        _, me = c.call("GET", "/auth/me")
        ok({"company_id": c.company_id, "user_id": c.user_id, "me": me}, 200)
    if a.action == "companies":
        if not c.mobile or not c.password:
            fail("MISSING_CREDENTIALS", "请设置 JDY_MOBILE / JDY_PASSWORD", exit_code=EXIT_AUTH)
        _, data = c.call("POST", "/auth/companies", {"username": c.mobile, "password": c.password}, auth=False)
        ok(data)
    if a.action == "me":
        _, data = c.call("GET", "/auth/me")
        ok({"base_url": c.base, "company_id": c.company_id, "me": data})
    if a.action == "switch":
        c.company_id = a.company_id
        c.forget()
        c.login()
        _, me = c.call("GET", "/auth/me")
        ok({"company_id": c.company_id, "me": me, "hint": "后续命令请同样带 --company 或设置 JDY_COMPANY_ID"})
    if a.action == "logout":
        status, data = c.call("POST", "/auth/logout", {}, allow=(401,))
        c.forget()
        ok(data or {"logged_out": True}, status)
    if a.action == "subscription":
        _, data = c.call("GET", "/companies/me/subscription")
        ok(data)


# ---- org ----

def cmd_org(c: Client, a: argparse.Namespace) -> None:
    act = a.action
    if act == "create-enterprise":
        # 建企前会话（company_id=null 的 token），再创建企业，返回新企业与新 token
        if not c.mobile or not c.password:
            fail("MISSING_CREDENTIALS", "请设置 JDY_MOBILE / JDY_PASSWORD", exit_code=EXIT_AUTH)
        status, pre = c.call("POST", "/auth/prelogin-session", {"username": c.mobile, "password": c.password}, auth=False)
        pre_token = (pre or {}).get("token")
        if not pre_token:
            fail("PRELOGIN_FAILED", "没有拿到建企前会话 token", status, pre, EXIT_AUTH)
        body = body_from(a, {"name": a.name, "code": a.code})
        for key in ("contact", "address", "identity_type"):
            val = getattr(a, key.replace("-", "_"), None)
            if val:
                body[key] = val
        if a.plan_id:
            body["plan_id"] = a.plan_id
        # 建企业会同步初始化租户库，可能超过 nginx 60s；即使返回 504，企业通常也已创建，用 auth companies 核对
        status, data = c.call("POST", "/auth/create-enterprise", body, headers={"Authorization": f"Bearer {pre_token}"},
                              auth=False, timeout=max(c.timeout, 300))
        ok(data, status, hint="新企业 id 在返回体中；用 auth switch <company_id> 切换过去。租户库可能还在后台初始化（org 命令报「数据库尚未就绪」时等 1～2 分钟再试）")
    if act == "members":
        _, data = c.call("GET", "/org/members", query={"page": a.page, "page_size": a.page_size, "per_page": a.page_size,
                                                        "keyword": a.keyword, "dept_id": a.dept_id})
        ok(data)
    if act == "member":
        _, data = c.call("GET", f"/org/members/{a.iam_user_id}")
        ok(data)
    if act == "member-add":
        body = body_from(a, {"mobile": a.mobile, "display_name": a.name, "permission_level": a.level})
        if a.dept_id:
            body["dept_id"] = a.dept_id
        if a.email:
            body["email"] = a.email
        if a.employee_no:
            body["employee_no"] = a.employee_no
        if a.head:
            body["is_dept_head"] = True
        if "dept_id" not in body and "departments" not in body:
            fail("DEPT_REQUIRED", "新增成员必须指定 --dept-id（或 --json 里给 departments）", exit_code=EXIT_USAGE)
        status, data = c.call("POST", "/org/members", body)
        ok(data, status)
    if act == "member-update":
        body = body_from(a)
        if a.name:
            body["display_name"] = a.name
        if a.level:
            body["permission_level"] = a.level
        if a.status:
            body["member_status"] = a.status
        if a.dept_id:
            body["departments"] = [{"dept_id": a.dept_id, "is_dept_head": bool(a.head)}]
            body["primary_dept_id"] = a.dept_id
        if not body:
            fail("EMPTY_BODY", "没有要更新的字段", exit_code=EXIT_USAGE)
        status, data = c.call("PATCH", f"/org/members/{a.iam_user_id}", body)
        ok(data, status)
    if act == "member-remove":
        status, data = c.call("DELETE", f"/org/members/{a.iam_user_id}")
        ok(data or {"deleted": a.iam_user_id}, status)
    if act == "member-stats":
        _, data = c.call("GET", "/org/members/stats")
        ok(data)
    if act == "depts":
        _, data = c.call("GET", "/org/depts/tree")
        ok(data)
    if act == "dept-add":
        body = body_from(a, {"name": a.name})
        if a.parent_id:
            body["parent_id"] = a.parent_id
        else:
            # 企业只允许一个根部门；没给上级时默认挂到根部门下
            _, tree = c.call("GET", "/org/depts/tree")
            roots = (tree or {}).get("items") if isinstance(tree, dict) else tree
            if isinstance(roots, list) and roots:
                body["parent_id"] = roots[0].get("id")
        status, data = c.call("POST", "/org/depts", body)
        ok(data, status)
    if act == "dept-update":
        body = body_from(a)
        if a.name:
            body["name"] = a.name
        status, data = c.call("PATCH", f"/org/depts/{a.dept_id}", body)
        ok(data, status)
    if act == "dept-move":
        status, data = c.call("PATCH", f"/org/depts/{a.dept_id}/move", {"parent_id": a.parent_id})
        ok(data, status)
    if act == "dept-remove":
        status, data = c.call("DELETE", f"/org/depts/{a.dept_id}")
        ok(data or {"deleted": a.dept_id}, status)
    if act in ("roles", "role-add", "role-remove"):
        # 复核 R3-16：网关已把遗留的 /role 接口按平台内部接口拦掉（一律 404），企业侧不能再调。
        # 子命令保留（避免旧脚本因参数解析报错），直接给出明确原因，不再发请求。
        fail("UNSUPPORTED", "平台角色接口（/role）已不对企业开放，角色子命令停用；审批流按成员 / 部门主管选人即可",
             exit_code=EXIT_UNSUPPORTED)
    if act == "perm-catalog":
        _, domains = c.call("GET", "/admin-perm/domains")
        catalog: Dict[str, Any] = {}
        for d in ([a.domain] if a.domain else ["cloud", "basic"]):
            _, catalog[d] = c.call("GET", "/admin-perm/catalog", query={"domain": d})
        ok({"domains": domains, "catalog": catalog}, hint="perm-group-items 的 perm_key 取自 catalog[domain].items[].perm_key")
    if act == "perm-groups":
        groups: Dict[str, Any] = {}
        for d in ([a.domain] if a.domain else ["cloud", "basic"]):
            _, groups[d] = c.call("GET", "/admin-perm/groups", query={"domain": d})
        ok(groups)
    if act == "perm-group-add":
        status, data = c.call("POST", "/admin-perm/groups", body_from(a, {"domain": a.domain, "name": a.name}))
        ok(data, status)
    if act == "perm-group-members":
        status, data = c.call("PUT", f"/admin-perm/groups/{a.group_id}/members", {"iam_user_ids": int_list(a.users)})
        ok(data, status)
    if act == "perm-group-items":
        items = load_json_file(a.file) if a.file else parse_json_arg(a.json, "--json")
        if not isinstance(items, list):
            fail("BAD_ITEMS", "需要 --file 或 --json 给出 [{perm_key, access_level}] 列表", exit_code=EXIT_USAGE)
        status, data = c.call("PUT", f"/admin-perm/groups/{a.group_id}/items", {"items": items})
        ok(data, status)
    if act == "perm-group-scope":
        body: Dict[str, Any] = {"scope_mode": a.mode}
        if a.mode == "custom":
            scopes = load_json_file(a.file) if a.file else parse_json_arg(a.json, "--json")
            body["scopes"] = scopes or []
        status, data = c.call("PUT", f"/admin-perm/groups/{a.group_id}/build-scope", body)
        ok(data, status)
    if act == "perm-group-remove":
        status, data = c.call("DELETE", f"/admin-perm/groups/{a.group_id}")
        ok(data or {"deleted": a.group_id}, status)
    if act == "menu-catalog":
        _, data = c.call("GET", "/member-menu-grants/catalog")
        ok(data)
    if act == "menu-grant":
        _, data = c.call("GET", f"/member-menu-grants/{a.iam_user_id}")
        ok(data)
    if act == "menu-grant-set":
        status, data = c.call("PUT", f"/member-menu-grants/{a.iam_user_id}", {"route_keys": str_list(a.routes)})
        ok(data, status)
    if act == "companies":
        _, data = c.call("GET", "/companies")
        ok(data)


# ---- system ----

def cmd_system(c: Client, a: argparse.Namespace) -> None:
    act = a.action
    if act == "list":
        path = "/system-apps/accessible" if a.accessible else "/system-apps/designable" if a.designable else "/system-apps"
        _, data = c.call("GET", path)
        ok(data)
    if act == "get":
        _, data = c.call("GET", f"/system-apps/{a.system_id}")
        ok(data)
    if act == "create":
        body = body_from(a, {"name": a.name})
        if a.icon:
            body["icon"] = a.icon
        status, data = c.call("POST", "/system-apps", body)
        ok(data, status)
    if act == "update":
        body = body_from(a)
        if a.name:
            body["name"] = a.name
        if a.icon:
            body["icon"] = a.icon
        status, data = c.call("PUT", f"/system-apps/{a.system_id}", body)
        ok(data, status)
    if act == "delete":
        status, data = c.call("DELETE", f"/system-apps/{a.system_id}")
        ok(data or {"deleted": a.system_id}, status)
    if act == "members":
        _, data = c.call("GET", f"/system-apps/{a.system_id}/access-members")
        ok(data)
    if act == "set-members":
        status, data = c.call("PUT", f"/system-apps/{a.system_id}/access-members", {"iam_user_ids": int_list(a.users)})
        ok(data, status)


# ---- column ----

def cmd_column(c: Client, a: argparse.Namespace) -> None:
    act = a.action
    sid = a.system_id
    if act == "tree":
        _, data = c.call("GET", f"/system-apps/{sid}/columns/visible-tree" if a.visible else f"/system-apps/{sid}/columns/tree")
        ok(data)
    if act == "list":
        _, data = c.call("GET", f"/system-apps/{sid}/columns")
        ok(data)
    if act == "add":
        body = body_from(a, {"node_type": a.type})
        if a.name:
            body["name"] = a.name
        if a.parent_id:
            body["parent_id"] = a.parent_id
        status, data = c.call("POST", f"/system-apps/{sid}/columns", body)
        ok(data, status)
    if act == "rename":
        status, data = c.call("PUT", f"/system-apps/{sid}/columns/{a.column_id}/name", {"name": a.name})
        ok(data, status)
    if act == "move":
        body: Dict[str, Any] = {}
        if a.parent_id is not None:
            body["parent_id"] = a.parent_id or None
        if a.prev_id:
            body["prev_id"] = a.prev_id
        if a.next_id:
            body["next_id"] = a.next_id
        status, data = c.call("PUT", f"/system-apps/{sid}/columns/{a.column_id}/move", body)
        ok(data, status)
    if act == "delete":
        status, data = c.call("DELETE", f"/system-apps/{sid}/columns/{a.column_id}")
        ok(data or {"deleted": a.column_id}, status)
    if act == "restore":
        status, data = c.call("POST", f"/system-apps/{sid}/columns/{a.column_id}/restore", {})
        ok(data, status)
    if act == "publish-get":
        _, data = c.call("GET", f"/system-apps/{sid}/columns/{a.column_id}/publish")
        ok(data)
    if act == "access":
        _, data = c.call("GET", f"/system-apps/{sid}/columns/{a.column_id}/publish/effective-access")
        ok(data)
    if act == "publish":
        body = body_from(a)
        if "scopes" not in body:
            scope: Dict[str, Any] = {"data_scope": a.data_scope, "member_scope": a.member_scope, "sort_order": 0}
            if a.member_scope == "custom":
                scope["iam_user_ids"] = int_list(a.users)
            body["scopes"] = [scope]
        if a.definition_id:
            body["definition_id"] = a.definition_id
        if a.form_key:
            body["form_key"] = a.form_key
        status, data = c.call("PUT", f"/system-apps/{sid}/columns/{a.column_id}/publish", body)
        ok(data, status)
    if act == "publish-all":
        ok(publish_all_forms(c, sid, a.data_scope, force=a.force),
           hint="已发布的栏目会跳过（--force 可按最新定义重发）；没有表单定义的栏目列在 skipped")


def publish_all_forms(c: Client, system_id: int, data_scope: str = "manage_all", force: bool = False) -> Dict[str, Any]:
    """把系统里所有 form / flow_form 栏目按最新表单定义发布出去（AI 导入只建定义不发布，录数据前必须做这一步）。"""
    _, cols = c.call("GET", f"/system-apps/{system_id}/columns")
    published: List[Dict[str, Any]] = []
    skipped: List[Dict[str, Any]] = []
    failed: List[Dict[str, Any]] = []
    for col in (cols if isinstance(cols, list) else (cols or {}).get("items", [])):
        if col.get("node_type") not in ("form", "flow_form"):
            continue
        cid = col["id"]
        try:
            _, cur = c.call("GET", f"/system-apps/{system_id}/columns/{cid}/publish")
            if not force and isinstance(cur, dict) and cur.get("definition_id"):
                skipped.append({"column_id": cid, "name": col.get("name"), "reason": "already_published",
                                "definition_id": cur.get("definition_id")})
                continue
            _, defn = c.call("GET", "/forms/designer/definitions",
                             query={"system_id": system_id, "column_id": cid}, headers=sys_headers(system_id),
                             allow=(404,))
            def_id = ((defn or {}).get("definition") or {}).get("id") if isinstance(defn, dict) else None
            if not def_id:
                skipped.append({"column_id": cid, "name": col.get("name"), "reason": "no_definition"})
                continue
            scopes = cur.get("scopes") if isinstance(cur, dict) and cur.get("scopes") else None
            body = {"definition_id": def_id,
                    "scopes": [{k: s[k] for k in ("data_scope", "member_scope", "sort_order", "iam_user_ids") if k in s}
                               for s in scopes] if scopes else [{"data_scope": data_scope, "member_scope": "all", "sort_order": 0}]}
            _, pub = c.call("PUT", f"/system-apps/{system_id}/columns/{cid}/publish", body)
            published.append({"column_id": cid, "name": col.get("name"), "definition_id": def_id,
                              "publish_id": (pub or {}).get("id") if isinstance(pub, dict) else None})
        except ApiError as e:
            failed.append({"column_id": cid, "name": col.get("name"), "status": e.status, "message": e.message()})
    return {"system_id": system_id, "published": published, "skipped": skipped, "failed": failed}


# ---- form ----

def cmd_form(c: Client, a: argparse.Namespace) -> None:
    act = a.action
    if act == "types":
        ok([{"type": t, "label": v[0], "default_span": v[1]} for t, v in FIELD_TYPES.items()],
           hint="字段 DSL：标签:类型[:required][:code=xxx][=选项1|选项2]，多个字段用英文逗号分隔")
    if act == "get":
        query: Dict[str, Any] = {}
        if a.definition_id:
            query["definition_id"] = a.definition_id
        else:
            query.update({"system_id": a.system_id, "column_id": a.column_id})
        _, data = c.call("GET", "/forms/designer/definitions", query=query, headers=sys_headers(a.system_id))
        ok(data)
    if act == "define":
        schema = load_json_file(a.file) if a.file else parse_json_arg(a.json, "--json")
        if not isinstance(schema, dict):
            fail("SCHEMA_REQUIRED", "需要 --file 或 --json 给出 {formSchema, fieldSchema, runtimeState?}", exit_code=EXIT_USAGE)
        if "formSchema" not in schema and "fieldSchema" in schema:
            schema = build_form_schema(a.title or "未命名表单", schema["fieldSchema"])
        body = {"system_id": a.system_id, "column_id": a.column_id, "schema": schema}
        if a.form_key:
            body["form_key"] = a.form_key
        status, data = c.call("POST", "/forms/designer/definitions", body, headers=sys_headers(a.system_id))
        ok(data, status, hint="返回的 id 即 definition_id；接着 column publish --definition-id <id> 才能录入数据")
    if act == "quick":
        fields = parse_fields_dsl(a.fields)
        schema = build_form_schema(a.title or "未命名表单", fields, a.layout)
        body = {"system_id": a.system_id, "column_id": a.column_id, "schema": schema}
        status, data = c.call("POST", "/forms/designer/definitions", body, headers=sys_headers(a.system_id))
        if a.publish:
            scope = {"data_scope": a.data_scope, "member_scope": "all", "sort_order": 0}
            pub_status, pub = c.call("PUT", f"/system-apps/{a.system_id}/columns/{a.column_id}/publish",
                                     {"definition_id": (data or {}).get("id"), "scopes": [scope]})
            ok({"definition": data, "publish": pub,
                "fields": [{"code": f["code"], "label": f["label"], "type": f["type"]} for f in fields]}, status)
        ok({"definition": data, "fields": [{"code": f["code"], "label": f["label"], "type": f["type"]} for f in fields]},
           status, hint="录入数据时 root_values 的键用 fields[].code")
    if act == "data-sources":
        _, data = c.call("GET", "/forms/designer/data-sources", query={"system_id": a.system_id}, headers=sys_headers(a.system_id))
        ok(data)


# ---- approval ----

def cmd_approval(c: Client, a: argparse.Namespace) -> None:
    act = a.action
    if act == "list":
        _, data = c.call("GET", "/approval-flows", query={"system_id": a.system_id, "column_id": a.column_id})
        ok(data)
    if act == "current":
        _, data = c.call("GET", "/approval-flows/current", query={"system_id": a.system_id, "column_id": a.column_id})
        ok(data)
    if act == "get":
        _, data = c.call("GET", f"/approval-flows/{a.flow_id}", query={"system_id": a.system_id})
        ok(data)
    if act == "save":
        flow = load_json_file(a.file) if a.file else parse_json_arg(a.json, "--json")
        if not isinstance(flow, dict):
            fail("FLOW_REQUIRED", "需要 --file 或 --json 给出 {nodes:[...], settings:{...}}", exit_code=EXIT_USAGE)
        if "flow" in flow and "nodes" not in flow:
            flow = flow["flow"]
        status, data = c.call("POST", "/approval-flows", {"system_id": a.system_id, "column_id": a.column_id, "flow": flow})
        if a.enable and isinstance(data, dict) and data.get("id"):
            en_status, en = c.call("POST", f"/approval-flows/{data['id']}/enable", {"system_id": a.system_id})
            ok({"flow": data, "enabled": en}, status)
        ok(data, status)
    if act == "simple":
        node = simple_approval_node(a.name, a.approver, a.members, a.strategy, a.member_field, a.level)
        flow = {"nodes": [node], "settings": {"revokeRule": "before_approve"}}
        status, data = c.call("POST", "/approval-flows", {"system_id": a.system_id, "column_id": a.column_id, "flow": flow})
        result: Dict[str, Any] = {"flow": data}
        if a.enable and isinstance(data, dict) and data.get("id"):
            _, en = c.call("POST", f"/approval-flows/{data['id']}/enable", {"system_id": a.system_id})
            result["enabled"] = en
        ok(result, status)
    if act == "enable":
        status, data = c.call("POST", f"/approval-flows/{a.flow_id}/enable", {"system_id": a.system_id})
        ok(data, status)
    if act == "version":
        body = {"system_id": a.system_id, "column_id": a.column_id}
        if a.copy_from:
            body["copy_from_id"] = a.copy_from
        status, data = c.call("POST", "/approval-flows/versions", body)
        ok(data, status)
    if act == "delete":
        status, data = c.call("DELETE", f"/approval-flows/{a.flow_id}", query={"system_id": a.system_id})
        ok(data or {"deleted": a.flow_id}, status)
    if act in ("todo", "mine"):
        query: Dict[str, Any] = {"page": a.page}
        if a.status:
            query["status"] = a.status
        if a.system_id:
            query["system_id"] = a.system_id
        else:
            # 网关要求 system_id 或 system_ids；没指定就查当前用户能进的所有系统
            _, apps = c.call("GET", "/system-apps/accessible")
            ids = [x["id"] for x in (apps if isinstance(apps, list) else (apps or {}).get("items", [])) if isinstance(x, dict)]
            if not ids:
                ok({"items": [], "note": "当前用户没有可访问的系统"})
            query["system_ids"] = ",".join(str(i) for i in ids)
        path = "/approval-runtime/tasks/mine" if act == "todo" else "/approval-runtime/instances/mine"
        if act == "todo" and a.task_type:
            query["task_type"] = a.task_type
        _, data = c.call("GET", path, query=query)
        ok(data)
    if act == "instance":
        _, data = c.call("GET", f"/approval-runtime/instances/{a.instance_id}", query={"system_id": a.system_id})
        ok(data)
    if act == "act":
        body = body_from(a, {"system_id": a.system_id, "action": a.do})
        if a.comment:
            body["comment"] = a.comment
        if a.assignee:
            body["assignee_id"] = a.assignee
        if a.assignees:
            body["assignee_ids"] = int_list(a.assignees)
        if a.target_node:
            body["target_node_id"] = a.target_node
        status, data = c.call("POST", f"/approval-runtime/tasks/{a.task_id}/actions", body)
        ok(data, status)
    if act == "revoke":
        body = {"system_id": a.system_id}
        if a.comment:
            body["comment"] = a.comment
        status, data = c.call("POST", f"/approval-runtime/instances/{a.instance_id}/revoke", body)
        ok(data, status)


def simple_approval_node(name: str, approver: str, members: Optional[str], strategy: str,
                         member_field: Optional[str] = None, level: int = 1) -> Dict[str, Any]:
    """审批人来源只认 workflow-service 实现的四种：member / memberField / initiator / deptLeader。"""
    approver_cfg: Dict[str, Any] = {"mode": "deptLeader", "deptLeaderLevel": level, "members": [], "roles": [],
                                    "memberFieldId": "", "memberFieldLabel": "", "memberFieldMulti": False,
                                    "strategy": strategy}
    if approver == "members":
        ids = int_list(members)
        if not ids:
            fail("MEMBERS_REQUIRED", "--approver members 需要 --members 1,2（iam_user_id）", exit_code=EXIT_USAGE)
        approver_cfg.update({"mode": "member", "members": [{"id": str(i), "name": ""} for i in ids]})
    elif approver == "initiator":
        approver_cfg.update({"mode": "initiator"})
    elif approver == "member-field":
        if not member_field:
            fail("FIELD_REQUIRED", "--approver member-field 需要 --member-field <字段 id>", exit_code=EXIT_USAGE)
        approver_cfg.update({"mode": "memberField", "memberFieldId": member_field})
    return {
        "id": f"appr_{'%06x' % random.getrandbits(24)}",
        "type": "approval",
        "name": name,
        "approver": approver_cfg,
        "cc": {"mode": "member", "members": [], "roles": [], "memberFieldId": "", "memberFieldLabel": "", "memberFieldMulti": False},
        "fields": [],
        "buttons": {},
        "advanced": {"emptyPolicy": "skip"},
        "signature": {},
    }


# ---- print ----

PRINT_SKIP_TYPES = {"divider", "section_title", "group_title", "subform", "sub_form", "table", "rich_text_block"}


def parse_label_code_list(text: str) -> List[Tuple[str, str]]:
    """"标签:code,标签:code" → [(标签, code)]。"""
    out: List[Tuple[str, str]] = []
    for part in (text or "").split(","):
        part = part.strip()
        if not part:
            continue
        if ":" in part:
            label, code = part.split(":", 1)
        else:
            label, code = part, part
        out.append((label.strip(), code.strip()))
    return out


def fields_from_definition(defn: Any) -> List[Tuple[str, str]]:
    """从 designer/definitions 返回里取主表字段 [(label, code)]，跳过布局类字段。"""
    doc = defn.get("data", defn) if isinstance(defn, dict) else defn
    if isinstance(doc, list):
        doc = doc[0] if doc else {}
    schema = (doc or {}).get("schema") or doc or {}
    fields = schema.get("fieldSchema") or schema.get("fields") or []
    out: List[Tuple[str, str]] = []
    for f in fields:
        if not isinstance(f, dict):
            continue
        ftype = str(f.get("type") or "")
        code = str(f.get("code") or "")
        if not code or ftype in PRINT_SKIP_TYPES:
            continue
        out.append((str(f.get("label") or code), code))
    return out


def build_print_sheet(title: str, pairs: List[Tuple[str, str]], cols: int = 6) -> Dict[str, Any]:
    """生成打印设计器能打开的最小模板：第一行标题跨列合并，之后两列一组 标签|值。"""
    rows_needed = 2 + (len(pairs) + 1) // 2 + 1
    rows = max(50, rows_needed)
    cols = max(cols, 20)

    def cell() -> Dict[str, Any]:
        return {"value": "", "style": {}, "merge": None, "binding": None}

    cells = [[cell() for _ in range(cols)] for _ in range(rows)]
    merges: List[Dict[str, Any]] = []
    # 标题：A1 合并到 F1
    span = 6
    cells[0][0].update({"value": title, "style": {"bold": True, "fontSize": 18, "align": "center"},
                        "merge": {"rows": 1, "cols": span}})
    for ci in range(1, span):
        cells[0][ci]["merge"] = {"parent": "0:0"}
    merges.append({"r1": 0, "c1": 0, "r2": 0, "c2": span - 1})
    # 字段：从第 3 行开始，每行两组（标签在 A/D，值在 B-C / E-F）
    r = 2
    for i, (label, code) in enumerate(pairs):
        c0 = 0 if i % 2 == 0 else 3
        cells[r][c0].update({"value": label + "：", "style": {"bold": True, "align": "right"}})
        cells[r][c0 + 1].update({"value": "", "binding": {"type": "field", "fieldCode": code, "fieldLabel": label},
                                 "merge": {"rows": 1, "cols": 2}})
        cells[r][c0 + 2]["merge"] = {"parent": f"{r}:{c0 + 1}"}
        merges.append({"r1": r, "c1": c0 + 1, "r2": r, "c2": c0 + 2})
        if i % 2 == 1:
            r += 1
    return {
        "cells": cells,
        "rowHeights": [28] * rows,
        "colWidths": [108] * cols,
        "merges": merges,
        "printOptions": {"backgroundEnabled": False, "watermarkEnabled": False, "watermarkText": "内部资料",
                         "watermarkOpacity": 20, "watermarkAngle": -30, "heightMode": "fixed",
                         "repeatHeader": False, "printPurpose": "document"},
        "paper": {"type": "A4", "orientation": "portrait",
                  "margins": {"top": 19.1, "bottom": 19.1, "left": 17.8, "right": 17.8}, "zoom": 1},
        "repeatRows": [],
        "subformRegions": [],
    }


def cmd_print(c: Client, a: argparse.Namespace) -> None:
    act = a.action
    hdr = sys_headers(a.system_id)
    if act == "list":
        _, data = c.call("GET", "/print-templates", query={"system_id": a.system_id, "column_id": a.column_id}, headers=hdr)
        ok(data)
    if act == "get":
        _, data = c.call("GET", f"/print-templates/{a.template_id}", headers=hdr)
        ok(data)
    if act == "presets":
        _, data = c.call("GET", "/print-template-presets", headers=hdr)
        ok(data)
    if act == "quick":
        pairs = parse_label_code_list(a.fields) if a.fields else None
        if pairs is None:
            _, defn = c.call("GET", "/forms/designer/definitions",
                             query={"system_id": a.system_id, "column_id": a.column_id}, headers=hdr)
            pairs = fields_from_definition(defn)
        if not pairs:
            fail("FIELDS_REQUIRED", "表单还没有字段；用 --fields \"标签:code,...\" 指定", exit_code=EXIT_USAGE)
        data_obj = build_print_sheet(a.title or a.name or "打印单", pairs)
        status, data = c.call("POST", "/print-templates",
                              {"system_id": a.system_id, "column_id": a.column_id, "name": a.name or "默认模板", "data": data_obj},
                              headers=hdr)
        result = {"template": data, "fields": [{"label": l, "code": cd} for l, cd in pairs]}
        if a.default and isinstance(data, dict) and data.get("id"):
            _, d = c.call("PATCH", f"/print-templates/{data['id']}/default", {}, headers=hdr)
            result["default"] = d
        ok(result, status)
    if act == "create":
        tpl = load_json_file(a.file) if a.file else parse_json_arg(a.json, "--json")
        if not isinstance(tpl, dict):
            fail("DATA_REQUIRED", "需要 --file 或 --json 给出模板 data（结构见 references/approval-print.md），或改用 print quick", exit_code=EXIT_USAGE)
        if "data" in tpl and "name" in tpl:
            body = {"system_id": a.system_id, "column_id": a.column_id, **tpl}
        else:
            body = {"system_id": a.system_id, "column_id": a.column_id, "name": a.name or "打印模板", "data": tpl}
        status, data = c.call("POST", "/print-templates", body, headers=hdr)
        ok(data, status)
    if act == "update":
        tpl = load_json_file(a.file) if a.file else parse_json_arg(a.json, "--json")
        body = {"name": a.name, "data": tpl.get("data", tpl) if isinstance(tpl, dict) else tpl}
        status, data = c.call("PUT", f"/print-templates/{a.template_id}", body, headers=hdr)
        ok(data, status)
    if act == "default":
        status, data = c.call("PATCH", f"/print-templates/{a.template_id}/default", {}, headers=hdr)
        ok(data, status)
    if act == "delete":
        status, data = c.call("DELETE", f"/print-templates/{a.template_id}", headers=hdr)
        ok(data or {"deleted": a.template_id}, status)


# ---- page (dashboard / aggregate) ----

def cmd_page(c: Client, a: argparse.Namespace) -> None:
    kind = a.kind
    base = f"/system-apps/{a.system_id}/columns/{a.column_id}/{kind}"
    if a.action == "get":
        _, data = c.call("GET", f"{base}/definition")
        ok(data)
    if a.action == "published":
        _, data = c.call("GET", f"{base}/published")
        ok(data)
    if a.action == "save":
        schema = load_json_file(a.file) if a.file else parse_json_arg(a.json, "--json")
        if not isinstance(schema, dict):
            fail("SCHEMA_REQUIRED", "需要 --file 或 --json 给出页面 schema 对象", exit_code=EXIT_USAGE)
        status, data = c.call("POST", f"{base}/definition", {"schema": schema.get("schema", schema)})
        ok(data, status)
    if a.action == "query":
        body = load_json_file(a.file) if a.file else parse_json_arg(a.json, "--json") or {}
        status, data = c.call("POST", f"{base}/runtime-query", body)
        ok(data, status)
    if a.action == "flows":
        _, data = c.call("GET", f"/system-apps/{a.system_id}/dashboard/data-factory/flows")
        ok(data)


# ---- data (表单实例) ----

def cmd_data(c: Client, a: argparse.Namespace) -> None:
    act = a.action
    hdr = sys_headers(a.system_id)
    ctx = {"definition_id": a.definition_id, "system_id": a.system_id, "column_id": a.column_id}
    if act == "create":
        values = load_json_file(a.file) if a.file else parse_json_arg(a.values, "--values")
        if not isinstance(values, dict):
            fail("VALUES_REQUIRED", "需要 --values '{\"code\":值}' 或 --file", exit_code=EXIT_USAGE)
        body = {**ctx, "submit_mode": "draft" if a.draft else "submit",
                "root_values": values.get("root_values", values) if "root_values" in values else values}
        if isinstance(values.get("subform_values"), dict):
            body["subform_values"] = values["subform_values"]
        status, data = c.call("POST", "/forms/instances", body, headers=hdr)
        ok(data, status)
    if act == "list":
        _, data = c.call("GET", "/forms/instances", query={**ctx, "page": a.page, "per_page": a.per_page}, headers=hdr)
        ok(data)
    if act == "query":
        body = load_json_file(a.file) if a.file else parse_json_arg(a.json, "--json") or {}
        body = {**ctx, "page": a.page, "per_page": a.per_page, **body}
        if a.keyword:
            body["keyword"] = a.keyword
        status, data = c.call("POST", "/forms/instances/query", body, headers=hdr)
        ok(data, status)
    if act == "detail":
        _, data = c.call("GET", "/forms/instances/detail", query={**ctx, "mongo_instance_id": a.instance_id}, headers=hdr)
        ok(data)
    if act == "update":
        values = load_json_file(a.file) if a.file else parse_json_arg(a.values, "--values")
        if not isinstance(values, dict):
            fail("VALUES_REQUIRED", "需要 --values 或 --file", exit_code=EXIT_USAGE)
        body = {**ctx, "mongo_instance_id": a.instance_id, "root_values": values.get("root_values", values)}
        if isinstance(values.get("subform_values"), dict):
            body["subform_values"] = values["subform_values"]
        if a.submit:
            body["submit_mode"] = "submit"
        status, data = c.call("PATCH", "/forms/instances", body, headers=hdr)
        ok(data, status)
    if act == "delete":
        status, data = c.call("DELETE", "/forms/instances", {**ctx, "mongo_instance_id": a.instance_id}, headers=hdr)
        ok(data or {"deleted": a.instance_id}, status)
    if act == "subform-list":
        _, data = c.call("GET", "/forms/instances/subform-lines",
                         query={**ctx, "mongo_instance_id": a.instance_id, "subform_field_id": a.field_id,
                                "page": a.page, "per_page": a.per_page}, headers=hdr)
        ok(data)
    if act == "subform-add":
        values = load_json_file(a.file) if a.file else parse_json_arg(a.values, "--values")
        status, data = c.call("POST", "/forms/instances/subform-lines",
                              {**ctx, "mongo_instance_id": a.instance_id, "subform_field_id": a.field_id, "values": values}, headers=hdr)
        ok(data, status)
    if act == "subform-update":
        values = load_json_file(a.file) if a.file else parse_json_arg(a.values, "--values")
        status, data = c.call("PATCH", "/forms/instances/subform-lines",
                              {**ctx, "mongo_instance_id": a.instance_id, "mongo_line_id": a.line_id, "values": values}, headers=hdr)
        ok(data, status)
    if act == "subform-delete":
        status, data = c.call("DELETE", "/forms/instances/subform-lines",
                              {**ctx, "mongo_instance_id": a.instance_id, "mongo_line_id": a.line_id}, headers=hdr)
        ok(data or {"deleted": a.line_id}, status)


# ---- flow (数据工厂) ----

def cmd_flow(c: Client, a: argparse.Namespace) -> None:
    act = a.action
    app = {"app_id": a.system_id}
    if act == "list":
        _, data = c.call("GET", "/data-factory/flows", query={**app, "keyword": a.keyword, "per_page": a.per_page})
        ok(data)
    if act == "quota":
        _, data = c.call("GET", "/data-factory/flows/quota", query=app)
        ok(data)
    if act == "get":
        _, data = c.call("GET", f"/data-factory/flows/{a.flow_id}", query=app)
        ok(data)
    if act == "save":
        flow = load_json_file(a.file) if a.file else parse_json_arg(a.json, "--json")
        if not isinstance(flow, dict):
            fail("FLOW_REQUIRED", "需要 --file 或 --json 给出 {flow_name, nodes[], edges[]}", exit_code=EXIT_USAGE)
        body = {**app, **flow}
        if a.flow_id:
            body["flow_id"] = a.flow_id
        if a.name:
            body["flow_name"] = a.name
        status, data = c.call("POST", "/data-factory/flows/save", body, timeout=max(c.timeout, 120))
        ok(data, status)
    if act == "publish":
        status, data = c.call("POST", f"/data-factory/flows/{a.flow_id}/publish", app, timeout=max(c.timeout, 300))
        ok(data, status)
    if act == "run":
        status, data = c.call("POST", f"/data-factory/flows/{a.flow_id}/run", app, timeout=max(c.timeout, 300))
        ok(data, status)
    if act == "logs":
        _, data = c.call("GET", f"/data-factory/flows/{a.flow_id}/run-logs", query=app)
        ok(data)
    if act == "output":
        _, data = c.call("GET", f"/data-factory/flows/{a.flow_id}/output-data", query={**app, "page": a.page, "per_page": a.per_page})
        ok(data)
    if act == "schedule-get":
        _, data = c.call("GET", f"/data-factory/flows/{a.flow_id}/schedule", query=app)
        ok(data)
    if act == "schedule":
        body: Dict[str, Any] = {**app, "is_enabled": not a.disable}
        if a.cron:
            body["cron_expression"] = a.cron
        if a.preset:
            body["preset_key"] = a.preset
        body.update(body_from(a))
        status, data = c.call("POST", f"/data-factory/flows/{a.flow_id}/schedule", body)
        ok(data, status)
    if act == "delete":
        # DELETE 经网关代理时请求体不一定透传，参数放 query
        status, data = c.call("DELETE", f"/data-factory/flows/{a.flow_id}", query={**app, "drop_physical_tables": 1})
        ok(data or {"deleted": a.flow_id}, status)
    if act == "sources":
        _, data = c.call("GET", "/data-factory/data-sources", query=app)
        ok(data)
    if act == "cube-apps":
        _, data = c.call("GET", "/data-factory/cube/apps", query=app)
        ok(data)
    if act == "cube-menus":
        _, data = c.call("GET", f"/data-factory/cube/apps/{a.system_id}/menus", query=app)
        ok(data)
    if act == "cube-fields":
        _, data = c.call("GET", f"/data-factory/cube/menus/{a.menu_id}/fields", query={**app, "system_id": a.system_id})
        ok(data)
    if act == "dataset-cube":
        extra = (load_json_file(a.file) if a.file else parse_json_arg(a.json, "--json")) or {}
        body = {**app, "system_id": a.system_id, "column_id": a.column_id, **extra}
        if a.name:
            body["dataset_name"] = a.name
        status, data = c.call("POST", "/data-factory/datasets/cube-menu", body)
        ok(data, status, hint="返回的 source_code / dataset code 用于 flow save 的 input 节点 config.dataset_code")


# ---- ai（仅 5174 测试环境）----

AI = "/ai-generator"
LONG = 900  # AI 生成类 POST 的超时（秒）


def ai_available(c: Client) -> Dict[str, Any]:
    status, data = c.call("GET", f"{AI}/meta", allow=(404, 501, 502, 503))
    if status == 404 or (status == 200 and not isinstance(data, dict)):
        fail("AI_NOT_AVAILABLE", f"当前环境 {c.base} 没有 AI 一键生成能力（仅 5174 测试环境 https://jdy-cloud.jdyclouds.com 有）",
             status, exit_code=EXIT_UNSUPPORTED)
    if status >= 500:
        fail("AI_SERVICE_DOWN", "AI 服务暂不可用", status, data, EXIT_NET)
    return data if isinstance(data, dict) else {}


def unwrap(data: Any) -> Any:
    return data.get("data") if isinstance(data, dict) and "data" in data and len(data) <= 2 else data


def ai_session(c: Client, sid: int) -> Dict[str, Any]:
    _, data = c.call("GET", f"{AI}/sessions/{sid}")
    sess = unwrap(data)
    return sess if isinstance(sess, dict) else {}


def wait_idle(c: Client, sid: int, deadline: float, label: str, log: List[str]) -> Dict[str, Any]:
    """等后台回合跑完：is_busy 为假且 turn 不在 running。"""
    last: Dict[str, Any] = {}
    while time.time() < deadline:
        time.sleep(2)
        last = ai_session(c, sid)
        turn = last.get("turn") or {}
        running = bool(last.get("is_busy")) or turn.get("status") == "running"
        if not running:
            if turn.get("status") == "failed" or last.get("status") == "failed":
                fail("AI_STEP_FAILED", f"{label} 失败：{turn.get('message') or last.get('last_error') or '未知错误'}",
                     200, {"session": last, "log": log}, EXIT_API)
            return last
    fail("AI_TIMEOUT", f"{label} 超时", 0, {"session": last, "log": log}, EXIT_NET)
    return last


def cmd_ai(c: Client, a: argparse.Namespace) -> None:
    act = a.action
    meta = ai_available(c)
    sid = getattr(a, "session_id", None)
    if act == "meta":
        ok(meta)
    if act == "sessions":
        _, data = c.call("GET", f"{AI}/sessions", query={"mode": a.mode, "per_page": a.per_page})
        ok(data)
    if act == "new":
        body: Dict[str, Any] = {"intent_text": a.text, "mode": "studio" if a.studio else "wizard"}
        if a.name:
            body["system_name"] = a.name
        if a.expert_id:
            body["expert_id"] = a.expert_id
        status, data = c.call("POST", f"{AI}/sessions", body)
        ok(data, status, hint="向导模式下一步：ai clarify <id>；工作台模式：ai auto 会自动串起全部步骤")
    if act == "get":
        ok(ai_session(c, sid))
    if act == "delete":
        status, data = c.call("DELETE", f"{AI}/sessions/{sid}")
        ok(data, status)
    if act == "clarify":
        body = {"supplement": a.supplement} if a.supplement else {}
        status, data = c.call("POST", f"{AI}/sessions/{sid}/clarify", body, timeout=LONG)
        ok(data, status)
    if act == "clarify-get":
        _, data = c.call("GET", f"{AI}/sessions/{sid}/clarify")
        ok(data)
    if act == "answer":
        body = {"selected_module_keys": str_list(a.modules), "confirm": not a.no_confirm}
        answers = load_json_file(a.file) if a.file else parse_json_arg(a.json, "--json")
        if isinstance(answers, dict):
            body["answers"] = answers
        status, data = c.call("POST", f"{AI}/sessions/{sid}/clarify/answers", body, timeout=LONG)
        ok(data, status)
    if act == "adopt":
        status, data = c.call("POST", f"{AI}/sessions/{sid}/clarify/adopt-recommended", {"confirm": not a.no_confirm}, timeout=LONG)
        ok(data, status)
    if act == "outline":
        status, data = c.call("POST", f"{AI}/sessions/{sid}/outline", {}, timeout=LONG)
        ok(data, status)
    if act == "outline-get":
        _, data = c.call("GET", f"{AI}/sessions/{sid}/outline")
        ok(data)
    if act == "outline-set":
        body = load_json_file(a.file) if a.file else parse_json_arg(a.json, "--json")
        if not isinstance(body, dict):
            fail("OUTLINE_REQUIRED", "需要 --file/--json 给出 {app_name?, columns:[{key,name,node_type,parent_key}], confirm?}", exit_code=EXIT_USAGE)
        body.setdefault("confirm", True)
        status, data = c.call("PUT", f"{AI}/sessions/{sid}/outline", body, timeout=LONG)
        ok(data, status)
    if act == "fields":
        body = {"column_keys": str_list(a.columns)} if a.columns else {}
        status, data = c.call("POST", f"{AI}/sessions/{sid}/fields", body, timeout=LONG)
        ok(data, status)
    if act == "fields-get":
        path = f"{AI}/sessions/{sid}/fields/{a.column_key}" if a.column_key else f"{AI}/sessions/{sid}/fields"
        _, data = c.call("GET", path)
        ok(data)
    if act == "fields-set":
        body = load_json_file(a.file) if a.file else parse_json_arg(a.json, "--json")
        if not isinstance(body, dict):
            fail("FIELDS_REQUIRED", "需要 --file/--json 给出 {fields:[...], title?, confirm?}", exit_code=EXIT_USAGE)
        status, data = c.call("PUT", f"{AI}/sessions/{sid}/fields/{a.column_key}", body, timeout=LONG)
        ok(data, status)
    if act == "fields-confirm":
        status, data = c.call("POST", f"{AI}/sessions/{sid}/fields/confirm", {})
        ok(data, status)
    if act == "relations":
        status, data = c.call("POST", f"{AI}/sessions/{sid}/relations", {}, timeout=LONG)
        ok(data, status)
    if act == "artifacts":
        status, data = c.call("POST", f"{AI}/sessions/{sid}/artifacts", {}, timeout=LONG)
        ok(data, status)
    if act == "artifacts-get":
        _, data = c.call("GET", f"{AI}/sessions/{sid}/artifacts")
        ok(data)
    if act == "artifacts-confirm":
        status, data = c.call("POST", f"{AI}/sessions/{sid}/artifacts/confirm", {})
        ok(data, status)
    if act == "precheck":
        status, data = c.call("POST", f"{AI}/sessions/{sid}/precheck", {}, timeout=LONG)
        ok(data, status)
    if act == "precheck-confirm":
        status, data = c.call("POST", f"{AI}/sessions/{sid}/precheck/confirm", {})
        ok(data, status)
    if act == "confirm":
        status, data = c.call("POST", f"{AI}/sessions/{sid}/confirm", {})
        ok(data, status)
    if act == "import":
        body = {}
        if a.skip_flows:
            body["skip_flows"] = True
        if a.skip_data_flows:
            body["skip_data_flows"] = True
        status, data = c.call("POST", f"{AI}/sessions/{sid}/import", body, timeout=a.max_wait)
        ok(data, status)
    if act == "status":
        _, data = c.call("GET", f"{AI}/sessions/{sid}/import", query={"kind": a.kind})
        ok(data)
    if act == "abandon":
        status, data = c.call("POST", f"{AI}/sessions/{sid}/import/abandon", {}, timeout=LONG)
        ok(data, status)
    if act == "pipeline-start":
        status, data = c.call("POST", f"{AI}/sessions/{sid}/pipeline/start", {})
        ok(data, status)
    if act == "pipeline-status":
        _, data = c.call("GET", f"{AI}/sessions/{sid}/pipeline/status")
        ok(data)
    if act == "publish":
        status, data = c.call("POST", f"{AI}/sessions/{sid}/publish", {"demo_data": bool(a.demo_data)})
        ok(data, status, hint="202 表示后台发布中，用 ai status <id> --kind import 轮询到 run.finished")
    if act == "auto":
        ai_auto(c, a)


def ai_auto(c: Client, a: argparse.Namespace) -> None:
    """工作台模式一键：建会话 → 理解需求 → 采用推荐答案 → 规划目录 → 确认 → 流水线 → 发布。"""
    deadline = time.time() + a.max_wait
    log: List[str] = []

    def step(msg: str) -> None:
        log.append(f"{time.strftime('%H:%M:%S')} {msg}")
        if a.verbose:
            print(msg, file=sys.stderr, flush=True)

    body: Dict[str, Any] = {"intent_text": a.text, "mode": "studio"}
    if a.name:
        body["system_name"] = a.name
    if a.expert_id:
        body["expert_id"] = a.expert_id
    _, created = c.call("POST", f"{AI}/sessions", body)
    sess = unwrap(created) or {}
    sid = int(sess.get("id") or 0)
    if sid <= 0:
        fail("AI_SESSION_FAILED", "创建会话失败", 0, created)
    step(f"会话 #{sid} 已创建")

    # 1) 理解需求
    c.call("POST", f"{AI}/sessions/{sid}/clarify", {}, timeout=LONG)
    sess = wait_idle(c, sid, deadline, "理解需求", log)
    step(f"需求拆解完成 phase={sess.get('phase')} stage={sess.get('stage')}")

    # 2) 采用推荐答案并确认（可能触发复核 / 追问；追问再采纳一次）
    for _ in range(3):
        if sess.get("phase") not in ("drafting",):
            break
        c.call("POST", f"{AI}/sessions/{sid}/clarify/adopt-recommended", {"confirm": True}, timeout=LONG)
        sess = wait_idle(c, sid, deadline, "确认需求", log)
        step(f"采用推荐答案 phase={sess.get('phase')} stage={sess.get('stage')}")

    # 3) 目录
    if sess.get("phase") == "clarified":
        _, outline = c.call("GET", f"{AI}/sessions/{sid}/outline", allow=(404,))
        has_outline = isinstance(unwrap(outline), dict) and (unwrap(outline) or {}).get("outline")
        if not has_outline:
            c.call("POST", f"{AI}/sessions/{sid}/outline", {}, timeout=LONG)
            sess = wait_idle(c, sid, deadline, "规划目录", log)
            step("目录规划完成")
            _, outline = c.call("GET", f"{AI}/sessions/{sid}/outline", allow=(404,))
        if a.name:
            # 用户指定了系统名就以用户为准；AI 的目录里 app.name 是自己起的
            ol = ((unwrap(outline) or {}).get("outline") or {}) if isinstance(unwrap(outline), dict) else {}
            cols = ol.get("columns") or []
            if cols and ol.get("app", {}).get("name") != a.name:
                c.call("PUT", f"{AI}/sessions/{sid}/outline",
                       {"app_name": a.name, "columns": cols, "confirm": False}, timeout=LONG)
                step(f"系统名改为「{a.name}」")
        c.call("POST", f"{AI}/sessions/{sid}/confirm", {})
        sess = wait_idle(c, sid, deadline, "确认目录", log)
        step(f"目录已确认 phase={sess.get('phase')}")

    if a.no_generate:
        ok({"session_id": sid, "session": sess, "log": log}, 200, hint="已停在目录确认后；继续：ai pipeline-start <id>")

    # 4) 流水线（字段 → 关联 → 产物 → 自检），失败自动修 2 轮
    for attempt in range(3):
        c.call("POST", f"{AI}/sessions/{sid}/pipeline/start", {})
        while time.time() < deadline:
            time.sleep(3)
            _, st = c.call("GET", f"{AI}/sessions/{sid}/pipeline/status")
            st = unwrap(st) or {}
            progress = st.get("progress") or {}
            if progress.get("status") == "failed":
                fail("AI_PIPELINE_FAILED", progress.get("message") or "生成失败", 200, {"session_id": sid, "status": st, "log": log})
            if st.get("done"):
                break
        else:
            fail("AI_TIMEOUT", "流水线超时", 0, {"session_id": sid, "log": log}, EXIT_NET)
        sess = ai_session(c, sid)
        step(f"流水线第 {attempt + 1} 轮结束 phase={sess.get('phase')} stage={sess.get('stage')}")
        if sess.get("phase") != "needs_fix" or attempt == 2:
            break
        c.call("POST", f"{AI}/sessions/{sid}/pipeline/autofix", {}, timeout=LONG)
        step("自检未过，自动修复一轮")

    if sess.get("phase") == "needs_fix":
        fail("AI_NEEDS_FIX", "两轮自动修复后仍未通过自检，请到工作台查看", 200, {"session_id": sid, "session": sess, "log": log})

    if a.no_publish:
        ok({"session_id": sid, "session": sess, "log": log}, 200, hint="已生成未发布；发布：ai publish <id>")

    # 5) 发布
    status, pub = c.call("POST", f"{AI}/sessions/{sid}/publish", {"demo_data": bool(a.demo_data)})
    run = (unwrap(pub) or {}).get("run") or {}
    run_id = run.get("id")
    step(f"发布已受理 run={run_id} status={status}")
    while time.time() < deadline and not run.get("finished"):
        time.sleep(2)
        _, st = c.call("GET", f"{AI}/sessions/{sid}/import", query={"kind": "import"})
        run = (unwrap(st) or {}).get("run") or run
    if not run.get("finished"):
        fail("AI_TIMEOUT", "发布超时", 0, {"session_id": sid, "run": run, "log": log}, EXIT_NET)
    if run.get("status") == "failed":
        fail("AI_PUBLISH_FAILED", "发布失败", 200, {"session_id": sid, "run": run, "log": log})
    app_id = run.get("system_app_id")
    forms: Any = None
    if app_id and not a.no_publish_forms:
        # AI 导入只写表单定义不做「发布」，不补这一步用户进系统看到的是空栏目、也录不了数据
        forms = publish_all_forms(c, int(app_id))
        step(f"表单发布 {len(forms['published'])} 个，跳过 {len(forms['skipped'])}，失败 {len(forms['failed'])}")
    ok({"session_id": sid, "system_app_id": app_id, "run_status": run.get("status"),
        "errors": run.get("errors") or [], "forms": forms, "log": log}, 200,
       hint="system list 里可见新系统；column tree <system_app_id> 看栏目；form get <sys> <col> 看字段 code 后即可 data create")


# ---- raw ----

def cmd_raw(c: Client, a: argparse.Namespace) -> None:
    body = load_json_file(a.file) if a.file else parse_json_arg(a.json, "--json")
    query = parse_json_arg(a.query, "--query") if a.query else None
    headers = parse_json_arg(a.headers, "--headers") if a.headers else None
    status, data = c.call(a.method, a.path, body, query=query, headers=headers, timeout=a.timeout, allow=tuple(range(400, 600)))
    if status >= 400:
        err = ApiError(status, data, a.path)
        fail(err.code(), err.message(), status, data, EXIT_API if status < 500 else EXIT_NET)
    ok(data, status)


# ---------------------------------------------------------------------------
# argparse
# ---------------------------------------------------------------------------


def add_body_opts(p: argparse.ArgumentParser) -> None:
    p.add_argument("--file", help="JSON 文件作为请求体（或与其它参数合并）")
    p.add_argument("--json", help="内联 JSON 请求体")
    p.add_argument("--set", action="append", help="追加简单键值 key=value，可多次")


def build_parser() -> argparse.ArgumentParser:
    p = argparse.ArgumentParser(prog="jdy", description="津点云低代码平台 CLI（输出 JSON）")
    p.add_argument("--base", help="网关地址，默认 $JDY_BASE_URL 或 " + DEFAULT_BASE)
    p.add_argument("--company", type=int, help="企业 id，默认 $JDY_COMPANY_ID")
    p.add_argument("--timeout", type=int, help="请求超时秒，默认 $JDY_TIMEOUT 或 60")
    p.add_argument("--version", action="version", version=VERSION)
    top = p.add_subparsers(dest="group", required=True)

    # auth
    g = top.add_parser("auth", help="登录 / 当前用户 / 切换企业").add_subparsers(dest="action", required=True)
    g.add_parser("login", help="强制重新登录并缓存 token")
    g.add_parser("companies", help="列出账号可登录的企业")
    g.add_parser("me", help="当前用户与企业")
    s = g.add_parser("switch", help="切换到另一家企业"); s.add_argument("company_id", type=int)
    g.add_parser("logout")
    g.add_parser("subscription", help="当前企业套餐 / 只读状态")

    # org
    g = top.add_parser("org", help="企业 / 成员 / 部门 / 角色 / 权限").add_subparsers(dest="action", required=True)
    s = g.add_parser("create-enterprise", help="用当前账号新建一家企业")
    s.add_argument("--name", required=True); s.add_argument("--code", required=True, help="企业编码（唯一）")
    s.add_argument("--contact"); s.add_argument("--address"); s.add_argument("--identity-type"); s.add_argument("--plan-id", type=int)
    add_body_opts(s)
    g.add_parser("companies", help="控制面企业列表（平台企业可用）")
    s = g.add_parser("members", help="成员列表"); s.add_argument("--page", type=int, default=1); s.add_argument("--page-size", type=int, default=50)
    s.add_argument("--keyword"); s.add_argument("--dept-id", type=int)
    s = g.add_parser("member", help="成员详情"); s.add_argument("iam_user_id", type=int)
    s = g.add_parser("member-add", help="新增成员"); s.add_argument("--mobile", required=True); s.add_argument("--name", required=True)
    s.add_argument("--dept-id", type=int); s.add_argument("--level", default="employee", choices=["super_admin", "admin", "employee"])
    s.add_argument("--email"); s.add_argument("--employee-no"); s.add_argument("--head", action="store_true", help="设为部门负责人"); add_body_opts(s)
    s = g.add_parser("member-update", help="修改成员"); s.add_argument("iam_user_id", type=int); s.add_argument("--name"); s.add_argument("--level", choices=["super_admin", "admin", "employee"])
    s.add_argument("--status", choices=["active", "frozen"]); s.add_argument("--dept-id", type=int); s.add_argument("--head", action="store_true"); add_body_opts(s)
    s = g.add_parser("member-remove", help="移除成员"); s.add_argument("iam_user_id", type=int)
    g.add_parser("member-stats", help="成员统计")
    g.add_parser("depts", help="部门树")
    s = g.add_parser("dept-add"); s.add_argument("--name", required=True); s.add_argument("--parent-id", type=int); add_body_opts(s)
    s = g.add_parser("dept-update"); s.add_argument("dept_id", type=int); s.add_argument("--name"); add_body_opts(s)
    s = g.add_parser("dept-move"); s.add_argument("dept_id", type=int); s.add_argument("--parent-id", type=int, required=True)
    s = g.add_parser("dept-remove"); s.add_argument("dept_id", type=int)
    g.add_parser("roles", help="（已停用）角色列表：平台 /role 接口不再对企业开放")
    s = g.add_parser("role-add"); s.add_argument("--name", required=True); s.add_argument("--code"); add_body_opts(s)
    s = g.add_parser("role-remove"); s.add_argument("role_id", type=int)
    s = g.add_parser("perm-catalog", help="管理员权限域与权限目录"); s.add_argument("--domain", choices=["cloud", "basic"])
    s = g.add_parser("perm-groups", help="管理员权限组列表"); s.add_argument("--domain", choices=["cloud", "basic"])
    s = g.add_parser("perm-group-add"); s.add_argument("--domain", required=True, choices=["cloud", "basic"]); s.add_argument("--name", required=True); add_body_opts(s)
    s = g.add_parser("perm-group-members", help="设置权限组成员"); s.add_argument("group_id", type=int); s.add_argument("--users", required=True, help="iam_user_id 逗号分隔")
    s = g.add_parser("perm-group-items", help="设置权限组权限项 [{perm_key, access_level: none|view|edit}]"); s.add_argument("group_id", type=int); s.add_argument("--file"); s.add_argument("--json")
    s = g.add_parser("perm-group-scope", help="设置可搭建范围"); s.add_argument("group_id", type=int); s.add_argument("--mode", required=True, choices=["all", "custom"]); s.add_argument("--file"); s.add_argument("--json")
    s = g.add_parser("perm-group-remove"); s.add_argument("group_id", type=int)
    g.add_parser("menu-catalog", help="员工侧栏菜单目录")
    s = g.add_parser("menu-grant", help="查看员工菜单授权"); s.add_argument("iam_user_id", type=int)
    s = g.add_parser("menu-grant-set", help="设置员工菜单授权"); s.add_argument("iam_user_id", type=int); s.add_argument("--routes", required=True, help="route_key 逗号分隔")

    # system
    g = top.add_parser("system", help="业务系统（CUBE 系统应用）").add_subparsers(dest="action", required=True)
    s = g.add_parser("list"); s.add_argument("--accessible", action="store_true"); s.add_argument("--designable", action="store_true")
    s = g.add_parser("get"); s.add_argument("system_id", type=int)
    s = g.add_parser("create"); s.add_argument("--name", required=True); s.add_argument("--icon"); add_body_opts(s)
    s = g.add_parser("update"); s.add_argument("system_id", type=int); s.add_argument("--name"); s.add_argument("--icon"); add_body_opts(s)
    s = g.add_parser("delete"); s.add_argument("system_id", type=int)
    s = g.add_parser("members", help="系统访问成员"); s.add_argument("system_id", type=int)
    s = g.add_parser("set-members"); s.add_argument("system_id", type=int); s.add_argument("--users", required=True, help="iam_user_id 逗号分隔，空字符串=清空")

    # column
    g = top.add_parser("column", help="栏目（分组 / 表单 / 流程表单 / 仪表盘 / 聚合）").add_subparsers(dest="action", required=True)
    s = g.add_parser("tree"); s.add_argument("system_id", type=int); s.add_argument("--visible", action="store_true", help="按当前用户发布授权裁剪")
    s = g.add_parser("list"); s.add_argument("system_id", type=int)
    s = g.add_parser("add"); s.add_argument("system_id", type=int); s.add_argument("--type", required=True, choices=["group", "form", "flow_form", "dashboard", "aggregate"])
    s.add_argument("--name"); s.add_argument("--parent-id", type=int); add_body_opts(s)
    s = g.add_parser("rename"); s.add_argument("system_id", type=int); s.add_argument("column_id", type=int); s.add_argument("--name", required=True)
    s = g.add_parser("move"); s.add_argument("system_id", type=int); s.add_argument("column_id", type=int); s.add_argument("--parent-id", type=int); s.add_argument("--prev-id", type=int); s.add_argument("--next-id", type=int)
    s = g.add_parser("delete"); s.add_argument("system_id", type=int); s.add_argument("column_id", type=int)
    s = g.add_parser("restore"); s.add_argument("system_id", type=int); s.add_argument("column_id", type=int)
    s = g.add_parser("publish-get", help="查看发布配置"); s.add_argument("system_id", type=int); s.add_argument("column_id", type=int)
    s = g.add_parser("access", help="当前用户对该栏目的有效数据权限"); s.add_argument("system_id", type=int); s.add_argument("column_id", type=int)
    s = g.add_parser("publish", help="发布表单栏目（绑定 definition + 数据范围）"); s.add_argument("system_id", type=int); s.add_argument("column_id", type=int)
    s.add_argument("--definition-id", type=int); s.add_argument("--form-key")
    s.add_argument("--data-scope", default="manage_all", choices=["add_only", "manage_own", "manage_dept", "manage_all"])
    s.add_argument("--member-scope", default="all", choices=["all", "custom"]); s.add_argument("--users", help="member-scope=custom 时的 iam_user_id 列表"); add_body_opts(s)
    s = g.add_parser("publish-all", help="把系统内所有有定义但未发布的表单栏目一次发布（AI 生成后必做）"); s.add_argument("system_id", type=int)
    s.add_argument("--data-scope", default="manage_all", choices=["add_only", "manage_own", "manage_dept", "manage_all"]); s.add_argument("--force", action="store_true", help="已发布的也按最新定义重发")

    # form
    g = top.add_parser("form", help="表单定义（字段）").add_subparsers(dest="action", required=True)
    g.add_parser("types", help="22 种字段类型与 DSL 说明")
    s = g.add_parser("get"); s.add_argument("system_id", type=int, nargs="?"); s.add_argument("column_id", type=int, nargs="?"); s.add_argument("--definition-id", type=int)
    s = g.add_parser("define", help="用完整 schema JSON 保存表单定义"); s.add_argument("system_id", type=int); s.add_argument("column_id", type=int)
    s.add_argument("--file"); s.add_argument("--json"); s.add_argument("--title"); s.add_argument("--form-key")
    s = g.add_parser("quick", help="用字段 DSL 一步生成并保存表单定义"); s.add_argument("system_id", type=int); s.add_argument("column_id", type=int)
    s.add_argument("--fields", required=True, help='如 "设备名称:input_text:required,数量:number,等级:select=高|中|低"')
    s.add_argument("--title"); s.add_argument("--layout", default="triple", choices=["single", "double", "triple", "quad"])
    s.add_argument("--publish", action="store_true", help="保存后立即按 data-scope 对全员发布"); s.add_argument("--data-scope", default="manage_all", choices=["add_only", "manage_own", "manage_dept", "manage_all"])
    s = g.add_parser("data-sources", help="当前系统可作为「选择数据」源的表单"); s.add_argument("system_id", type=int)

    # approval
    g = top.add_parser("approval", help="审批流").add_subparsers(dest="action", required=True)
    for name in ("list", "current"):
        s = g.add_parser(name); s.add_argument("system_id", type=int); s.add_argument("column_id", type=int)
    s = g.add_parser("get"); s.add_argument("flow_id", type=int); s.add_argument("--system-id", type=int, dest="system_id")
    s = g.add_parser("save", help="保存审批流 JSON {nodes, settings}"); s.add_argument("system_id", type=int); s.add_argument("column_id", type=int); s.add_argument("--file"); s.add_argument("--json"); s.add_argument("--enable", action="store_true")
    s = g.add_parser("simple", help="一个审批节点的简单审批流"); s.add_argument("system_id", type=int); s.add_argument("column_id", type=int)
    s.add_argument("--name", default="审批"); s.add_argument("--approver", default="dept-leader", choices=["dept-leader", "members", "initiator", "member-field"])
    s.add_argument("--members", help="approver=members 时的 iam_user_id 列表"); s.add_argument("--member-field", dest="member_field", help="approver=member-field 时的成员字段 id")
    s.add_argument("--level", type=int, default=1, help="approver=dept-leader 时的负责人层级，默认 1")
    s.add_argument("--strategy", default="all", choices=["all", "any", "sequence"]); s.add_argument("--enable", action="store_true")
    s = g.add_parser("enable"); s.add_argument("flow_id", type=int); s.add_argument("--system-id", type=int, dest="system_id", required=True)
    s = g.add_parser("version", help="新建一个版本"); s.add_argument("system_id", type=int); s.add_argument("column_id", type=int); s.add_argument("--copy-from", type=int)
    s = g.add_parser("delete"); s.add_argument("flow_id", type=int); s.add_argument("--system-id", type=int, dest="system_id")
    s = g.add_parser("todo", help="我的待办"); s.add_argument("--page", type=int, default=1); s.add_argument("--system-id", type=int, dest="system_id", help="不给则查所有可访问系统")
    s.add_argument("--status", choices=["pending", "done", "cancelled", "all"]); s.add_argument("--task-type", dest="task_type", choices=["approve", "cc", "resubmit"])
    s = g.add_parser("mine", help="我发起的"); s.add_argument("--page", type=int, default=1); s.add_argument("--system-id", type=int, dest="system_id"); s.add_argument("--status"); s.set_defaults(task_type=None)
    s = g.add_parser("instance", help="审批实例详情（轨迹）"); s.add_argument("instance_id", type=int); s.add_argument("--system-id", type=int, dest="system_id", required=True)
    s = g.add_parser("act", help="处理待办"); s.add_argument("task_id", type=int); s.add_argument("--system-id", type=int, dest="system_id", required=True)
    s.add_argument("--do", required=True, choices=["approve", "reject", "rollback", "transfer", "addsign"]); s.add_argument("--comment")
    s.add_argument("--assignee", type=int, help="transfer 的目标 iam_user_id"); s.add_argument("--assignees", help="addsign 的 iam_user_id 列表"); s.add_argument("--target-node", dest="target_node", help="rollback 的目标节点 id"); add_body_opts(s)
    s = g.add_parser("revoke", help="发起人撤回"); s.add_argument("instance_id", type=int); s.add_argument("--system-id", type=int, dest="system_id", required=True); s.add_argument("--comment")

    # print
    g = top.add_parser("print", help="打印模板").add_subparsers(dest="action", required=True)
    s = g.add_parser("list"); s.add_argument("system_id", type=int); s.add_argument("column_id", type=int)
    s = g.add_parser("get"); s.add_argument("template_id", type=int); s.add_argument("--system-id", type=int, dest="system_id", required=True)
    s = g.add_parser("presets"); s.add_argument("--system-id", type=int, dest="system_id")
    s = g.add_parser("quick", help="按表单字段自动生成标签/值版式的打印模板"); s.add_argument("system_id", type=int); s.add_argument("column_id", type=int)
    s.add_argument("--name", default="默认模板"); s.add_argument("--title", help="纸面标题，默认同 --name")
    s.add_argument("--fields", help="\"标签:code,...\"；不给则读取该栏目最新表单定义的主表字段"); s.add_argument("--default", action="store_true", help="创建后设为默认模板")
    s = g.add_parser("create", help="用完整模板 JSON 新建"); s.add_argument("system_id", type=int); s.add_argument("column_id", type=int); s.add_argument("--name"); s.add_argument("--file"); s.add_argument("--json")
    s = g.add_parser("update"); s.add_argument("template_id", type=int); s.add_argument("--system-id", type=int, dest="system_id", required=True); s.add_argument("--name", required=True); s.add_argument("--file"); s.add_argument("--json")
    s = g.add_parser("default"); s.add_argument("template_id", type=int); s.add_argument("--system-id", type=int, dest="system_id", required=True)
    s = g.add_parser("delete"); s.add_argument("template_id", type=int); s.add_argument("--system-id", type=int, dest="system_id", required=True)

    # page
    g = top.add_parser("page", help="仪表盘 / 聚合页定义").add_subparsers(dest="action", required=True)
    for name, h in (("get", "读草稿定义"), ("published", "读已发布定义"), ("save", "保存定义 schema"), ("query", "运行时查询"), ("flows", "可用数据工厂流程")):
        s = g.add_parser(name, help=h); s.add_argument("system_id", type=int); s.add_argument("column_id", type=int, nargs="?" if name == "flows" else None)
        s.add_argument("--kind", default="dashboard", choices=["dashboard", "aggregate"]); s.add_argument("--file"); s.add_argument("--json")

    # data
    g = top.add_parser("data", help="表单数据（实例）").add_subparsers(dest="action", required=True)

    def data_ctx(sp: argparse.ArgumentParser) -> None:
        sp.add_argument("system_id", type=int); sp.add_argument("column_id", type=int); sp.add_argument("--definition-id", type=int, required=True)

    s = g.add_parser("create"); data_ctx(s); s.add_argument("--values", help='{"code":值,...}'); s.add_argument("--file"); s.add_argument("--draft", action="store_true")
    s = g.add_parser("list"); data_ctx(s); s.add_argument("--page", type=int, default=1); s.add_argument("--per-page", type=int, default=20)
    s = g.add_parser("query"); data_ctx(s); s.add_argument("--page", type=int, default=1); s.add_argument("--per-page", type=int, default=20); s.add_argument("--keyword"); s.add_argument("--file"); s.add_argument("--json", help="{filters:[{fieldId,operator,value}], sort_field, sort_order, ...}")
    s = g.add_parser("detail"); data_ctx(s); s.add_argument("instance_id", help="mongo_instance_id（24 位）")
    s = g.add_parser("update"); data_ctx(s); s.add_argument("instance_id"); s.add_argument("--values"); s.add_argument("--file"); s.add_argument("--submit", action="store_true")
    s = g.add_parser("delete"); data_ctx(s); s.add_argument("instance_id")
    s = g.add_parser("subform-list"); data_ctx(s); s.add_argument("instance_id"); s.add_argument("--field-id", required=True, help="子表单字段的 code（如 parts），不是 field id"); s.add_argument("--page", type=int, default=1); s.add_argument("--per-page", type=int, default=50)
    s = g.add_parser("subform-add"); data_ctx(s); s.add_argument("instance_id"); s.add_argument("--field-id", required=True, help="子表单字段的 code"); s.add_argument("--values"); s.add_argument("--file")
    s = g.add_parser("subform-update"); data_ctx(s); s.add_argument("instance_id"); s.add_argument("line_id"); s.add_argument("--values"); s.add_argument("--file")
    s = g.add_parser("subform-delete"); data_ctx(s); s.add_argument("instance_id"); s.add_argument("line_id")

    # flow
    g = top.add_parser("flow", help="数据工厂流程").add_subparsers(dest="action", required=True)
    s = g.add_parser("list"); s.add_argument("system_id", type=int); s.add_argument("--keyword"); s.add_argument("--per-page", type=int, default=50)
    s = g.add_parser("quota"); s.add_argument("system_id", type=int)
    s = g.add_parser("get"); s.add_argument("system_id", type=int); s.add_argument("flow_id", type=int)
    s = g.add_parser("save"); s.add_argument("system_id", type=int); s.add_argument("--flow-id", type=int); s.add_argument("--name"); s.add_argument("--file"); s.add_argument("--json")
    for name in ("publish", "run", "logs", "schedule-get", "delete"):
        s = g.add_parser(name); s.add_argument("system_id", type=int); s.add_argument("flow_id", type=int)
    s = g.add_parser("output"); s.add_argument("system_id", type=int); s.add_argument("flow_id", type=int); s.add_argument("--page", type=int, default=1); s.add_argument("--per-page", type=int, default=20)
    s = g.add_parser("schedule", help="设置自动运行"); s.add_argument("system_id", type=int); s.add_argument("flow_id", type=int)
    s.add_argument("--preset", choices=["every_5m", "every_10m", "every_30m", "hourly", "daily_1", "daily_2", "weekly_mon_1", "custom"], help="daily_1=每天 1 点；custom 配合 --cron")
    s.add_argument("--cron", help="preset=custom 时的 cron 表达式"); s.add_argument("--disable", action="store_true"); add_body_opts(s)
    s = g.add_parser("sources"); s.add_argument("system_id", type=int)
    s = g.add_parser("cube-apps"); s.add_argument("system_id", type=int)
    s = g.add_parser("cube-menus"); s.add_argument("system_id", type=int)
    s = g.add_parser("cube-fields"); s.add_argument("system_id", type=int); s.add_argument("menu_id", type=int)
    s = g.add_parser("dataset-cube", help="把表单栏目登记为数据集（数据流 input 节点的数据源）"); s.add_argument("system_id", type=int); s.add_argument("column_id", type=int)
    s.add_argument("--name", help="数据集名，默认取栏目名"); s.add_argument("--file"); s.add_argument("--json", help="可选 {fields:[{field_code,field_name,field_type}]} 只登记部分字段")

    # ai
    g = top.add_parser("ai", help="AI 一键生成系统（仅 5174 测试环境）").add_subparsers(dest="action", required=True)
    g.add_parser("meta")
    s = g.add_parser("sessions"); s.add_argument("--mode", choices=["wizard", "studio"]); s.add_argument("--per-page", type=int, default=20)
    s = g.add_parser("new", help="新建生成会话"); s.add_argument("text"); s.add_argument("--name"); s.add_argument("--expert-id", type=int); s.add_argument("--studio", action="store_true")
    for name in ("get", "delete", "clarify-get", "outline", "outline-get", "relations", "artifacts", "artifacts-get", "artifacts-confirm",
                 "precheck", "precheck-confirm", "confirm", "fields-confirm", "abandon", "pipeline-start", "pipeline-status"):
        s = g.add_parser(name); s.add_argument("session_id", type=int)
    s = g.add_parser("clarify"); s.add_argument("session_id", type=int); s.add_argument("--supplement")
    s = g.add_parser("answer"); s.add_argument("session_id", type=int); s.add_argument("--modules", required=True, help="module key 逗号分隔"); s.add_argument("--file"); s.add_argument("--json"); s.add_argument("--no-confirm", action="store_true")
    s = g.add_parser("adopt", help="采用专家推荐答案"); s.add_argument("session_id", type=int); s.add_argument("--no-confirm", action="store_true")
    s = g.add_parser("outline-set"); s.add_argument("session_id", type=int); s.add_argument("--file"); s.add_argument("--json")
    s = g.add_parser("fields"); s.add_argument("session_id", type=int); s.add_argument("--columns", help="column key 列表，不填全部")
    s = g.add_parser("fields-get"); s.add_argument("session_id", type=int); s.add_argument("column_key", nargs="?")
    s = g.add_parser("fields-set"); s.add_argument("session_id", type=int); s.add_argument("column_key"); s.add_argument("--file"); s.add_argument("--json")
    s = g.add_parser("import", help="向导模式：同步导入到企业"); s.add_argument("session_id", type=int); s.add_argument("--skip-flows", action="store_true"); s.add_argument("--skip-data-flows", action="store_true"); s.add_argument("--max-wait", type=int, default=900, dest="max_wait", help="同步导入最长等待秒数")
    s = g.add_parser("status", help="导入 / 发布进度"); s.add_argument("session_id", type=int); s.add_argument("--kind", choices=["import", "sync", "demo"])
    s = g.add_parser("publish", help="工作台模式：后台发布"); s.add_argument("session_id", type=int); s.add_argument("--demo-data", action="store_true")
    s = g.add_parser("auto", help="一句话需求 → 生成并发布整套系统"); s.add_argument("text"); s.add_argument("--name", help="系统名，默认由 AI 取"); s.add_argument("--expert-id", type=int)
    s.add_argument("--max-wait", type=int, default=1800, dest="max_wait", help="整个流程最长等待秒数，默认 1800"); s.add_argument("--no-publish", action="store_true"); s.add_argument("--no-generate", action="store_true", help="只到目录确认")
    s.add_argument("--demo-data", action="store_true"); s.add_argument("--verbose", action="store_true", help="把过程打到 stderr")
    s.add_argument("--no-publish-forms", action="store_true", dest="no_publish_forms", help="发布后不自动把表单栏目发布出去")

    # raw
    s = top.add_parser("raw", help="直接调任意网关接口（兜底）")
    s.add_argument("method", choices=["GET", "POST", "PUT", "PATCH", "DELETE", "get", "post", "put", "patch", "delete"])
    s.add_argument("path", help="如 /system-apps 或 /api/v1/system-apps")
    s.add_argument("--file"); s.add_argument("--json"); s.add_argument("--query", help="JSON 对象作为 query"); s.add_argument("--headers", help="JSON 对象作为额外请求头"); s.add_argument("--timeout", type=int)
    return p


HANDLERS = {
    "auth": cmd_auth, "org": cmd_org, "system": cmd_system, "column": cmd_column, "form": cmd_form,
    "approval": cmd_approval, "print": cmd_print, "page": cmd_page, "data": cmd_data, "flow": cmd_flow,
    "ai": cmd_ai, "raw": cmd_raw,
}


def main(argv: Optional[List[str]] = None) -> None:
    _stdout_utf8()
    parser = build_parser()
    try:
        args = parser.parse_args(argv)
    except SystemExit as e:
        raise e
    base = args.base or os.environ.get("JDY_BASE_URL") or DEFAULT_BASE
    company = args.company or (int(os.environ["JDY_COMPANY_ID"]) if os.environ.get("JDY_COMPANY_ID", "").strip().isdigit() else None)
    timeout = args.timeout or int(os.environ.get("JDY_TIMEOUT") or 60)
    token_file = os.environ.get("JDY_TOKEN_FILE") or default_token_file()
    client = Client(base, os.environ.get("JDY_MOBILE", "").strip(), os.environ.get("JDY_PASSWORD", ""), company, token_file, timeout)
    try:
        HANDLERS[args.group](client, args)
        fail("UNKNOWN_ACTION", f"未实现的子命令 {args.group} {getattr(args, 'action', '')}", exit_code=EXIT_USAGE)
    except ApiError as e:
        exit_code = EXIT_AUTH if e.status in (401, 403) and e.code() in ("HTTP_401", "UNAUTHENTICATED") else EXIT_API if e.status < 500 else EXIT_NET
        detail = None if isinstance(e.body, str) and e.body.lstrip().startswith("<") else e.body
        fail(e.code(), e.message(), e.status, detail, exit_code)


if __name__ == "__main__":
    main()
