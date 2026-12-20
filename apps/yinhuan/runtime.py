# -*- coding: utf-8 -*-
"""走流程用的几个动作：上传图片、新建隐患、查待办、改字段、办理。给 e2e.py 和 demo_data.py 用。"""
import json
import mimetypes
import os
import time
import urllib.error
import urllib.request
import uuid

from common import call, load_state, say


class Hazard:
    def __init__(self, c):
        self.c = c
        st = load_state()
        self.sid = st["system_id"]
        self.cid = st["col_hazard"]
        self.def_id = st["definition_id"]
        self.me = st["admin_member"]
        self.ctx = {"definition_id": self.def_id, "system_id": self.sid, "column_id": self.cid}

    # ---- 文件 ----
    def upload(self, path, kind="image"):
        """照前端的做法传到文件服务，返回表单图片字段里的一项。"""
        name = os.path.basename(path)
        mime = mimetypes.guess_type(name)[0] or "application/octet-stream"
        with open(path, "rb") as fh:
            blob = fh.read()
        boundary = "----jdy" + uuid.uuid4().hex
        parts = []
        for key, value in (("enterprise_id", self.c.company_id), ("biz_domain", "cube-form"),
                           ("visibility", "private"), ("biz_id", f"{self.sid}-{self.cid}-{kind}"),
                           ("operator_id", self.c.user_id or self.me["id"])):
            parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n'.encode())
        parts.append((f'--{boundary}\r\nContent-Disposition: form-data; name="file"; filename="{name}"\r\n'
                      f'Content-Type: {mime}\r\n\r\n').encode("utf-8") + blob + b"\r\n")
        parts.append(f"--{boundary}--\r\n".encode())
        req = urllib.request.Request(
            self.c.base + "/api/v1/oss/files", data=b"".join(parts), method="POST",
            headers={"Authorization": "Bearer " + self.c.token(), "Accept": "application/json",
                     "Content-Type": "multipart/form-data; boundary=" + boundary})
        try:
            with urllib.request.urlopen(req, timeout=120) as resp:
                data = json.loads(resp.read().decode("utf-8"))
        except urllib.error.HTTPError as e:
            say("UPLOAD ERROR", e.code, e.read().decode("utf-8", "replace")[:400])
            raise
        data = data.get("data", data) if isinstance(data, dict) else data
        _, info = call(self.c, "GET", f"/oss/files/{data['id']}")
        info = info.get("data", info) if isinstance(info, dict) else info
        return {"name": name, "size": len(blob), "type": mime,
                "uid": f"u_{int(time.time() * 1000)}_{uuid.uuid4().hex[:8]}",
                "id": data["id"], "url": info.get("access_url") or info.get("url")}

    # ---- 表单 ----
    def create(self, values):
        _, data = call(self.c, "POST", "/forms/instances",
                       {**self.ctx, "submit_mode": "submit", "root_values": values}, system_id=self.sid)
        return data

    def patch(self, mongo_id, values):
        _, data = call(self.c, "PATCH", "/forms/instances",
                       {**self.ctx, "mongo_instance_id": mongo_id, "root_values": values}, system_id=self.sid)
        return data

    def detail(self, mongo_id):
        _, data = call(self.c, "GET", "/forms/instances/detail",
                       query={**self.ctx, "mongo_instance_id": mongo_id}, system_id=self.sid)
        return data

    # ---- 审批 ----
    def todos(self):
        _, data = call(self.c, "GET", "/approval-runtime/tasks/mine",
                       query={"system_id": self.sid, "status": "pending", "page": 1})
        return data

    def instance(self, instance_id):
        _, data = call(self.c, "GET", f"/approval-runtime/instances/{instance_id}", query={"system_id": self.sid})
        return data

    def act(self, task_id, action, comment="", target=None):
        body = {"system_id": self.sid, "action": action}
        if comment:
            body["comment"] = comment
        if target:
            body["target_node_id"] = target
        _, data = call(self.c, "POST", f"/approval-runtime/tasks/{task_id}/actions", body)
        return data
