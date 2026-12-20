# -*- coding: utf-8 -*-
"""在别的系统里找指定类型的字段，把定义原样打出来，用来对照字段设置该怎么写。

    python peek_fields.py <系统 id> member_picker image_upload divider
"""
import json
import sys

from common import call, client, say


def main():
    c = client()
    sid = int(sys.argv[1])
    want = set(sys.argv[2:])
    _, cols = call(c, "GET", f"/system-apps/{sid}/columns")
    cols = cols if isinstance(cols, list) else (cols or {}).get("items", [])
    for col in cols:
        if col.get("node_type") not in ("form", "flow_form") or not want:
            continue
        _, d = call(c, "GET", "/forms/designer/definitions", query={"system_id": sid, "column_id": col["id"]},
                    system_id=sid, allow=(404,))
        schema = ((d or {}).get("definition") or {}).get("schema") or (d or {}).get("schema") or {}
        if isinstance(schema, str):
            schema = json.loads(schema)
        for f in schema.get("fieldSchema", []):
            if f.get("type") in want:
                want.discard(f["type"])
                say("=== 栏目", col["id"], col.get("name"), "·", f["type"])
                say(json.dumps(f, ensure_ascii=False, indent=1))
    if want:
        say("没找到：", ", ".join(sorted(want)))


if __name__ == "__main__":
    main()
