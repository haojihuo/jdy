# -*- coding: utf-8 -*-
"""隐患随手拍安全管理系统 · 搭建脚本的公共部分。

凭据只从环境变量读（JDY_MOBILE / JDY_PASSWORD / JDY_COMPANY_ID），和 skills/jdy-cloud 的约定一样。
每一步建出来的 id 记在同目录的 state.json 里：重复执行时已建好的跳过，不会建出第二份。
"""
import json
import os
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.path.normpath(os.path.join(HERE, "..", "..", "skills", "jdy-cloud", "scripts")))

import jdy  # noqa: E402  (skills/jdy-cloud/scripts/jdy.py)

STATE_FILE = os.path.join(HERE, "state.json")
SYSTEM_NAME = "隐患随手拍安全管理系统"


def _bind_source(ip):
    """让请求从指定的本机地址发出去（本机开着全局代理、想直连时用：设环境变量 JDY_BIND_IP）。"""
    import http.client
    import urllib.request

    class Conn(http.client.HTTPSConnection):
        def __init__(self, *args, **kwargs):
            kwargs["source_address"] = (ip, 0)
            super().__init__(*args, **kwargs)

    class Handler(urllib.request.HTTPSHandler):
        def https_open(self, req):
            return self.do_open(Conn, req)

    urllib.request.install_opener(urllib.request.build_opener(urllib.request.ProxyHandler({}), Handler()))


def client():
    jdy._stdout_utf8()
    if os.environ.get("JDY_BIND_IP"):
        _bind_source(os.environ["JDY_BIND_IP"])
    base = os.environ.get("JDY_BASE_URL") or jdy.DEFAULT_BASE
    company = os.environ.get("JDY_COMPANY_ID", "").strip()
    # 审计 Z-166：默认缓存位置与 jdy.py 一致（用户自己的缓存目录），不再放系统临时目录
    token_file = os.environ.get("JDY_TOKEN_FILE") or jdy.default_token_file()
    return jdy.Client(base, os.environ.get("JDY_MOBILE", "").strip(), os.environ.get("JDY_PASSWORD", ""),
                      int(company) if company.isdigit() else None, token_file,
                      int(os.environ.get("JDY_TIMEOUT") or 90))


def load_state():
    try:
        with open(STATE_FILE, "r", encoding="utf-8") as fh:
            return json.load(fh)
    except FileNotFoundError:
        return {}


def save_state(state):
    tmp = STATE_FILE + ".tmp"
    with open(tmp, "w", encoding="utf-8") as fh:
        json.dump(state, fh, ensure_ascii=False, indent=2)
    os.replace(tmp, STATE_FILE)


def say(*parts):
    print(*parts, flush=True)


def call(c, method, path, body=None, query=None, system_id=None, timeout=None, allow=()):
    """发一个请求，出错时把状态码和消息打出来再抛。返回 (status, data)。"""
    headers = jdy.sys_headers(system_id)
    try:
        return c.call(method, path, body, query=query, headers=headers, timeout=timeout, allow=allow)
    except jdy.ApiError as e:
        say("API ERROR", e.status, method, path, "→", e.message())
        raise


def write_json(name, obj):
    """把发出去的载荷留一份在 out/ 下，方便事后对照。"""
    out = os.path.join(HERE, "out")
    os.makedirs(out, exist_ok=True)
    path = os.path.join(out, name)
    with open(path, "w", encoding="utf-8") as fh:
        json.dump(obj, fh, ensure_ascii=False, indent=2)
    return path
