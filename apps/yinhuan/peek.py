# -*- coding: utf-8 -*-
"""只读：发一个 GET，把回包存到 out/ 下再打印开头一段。

    python peek.py <路径> <存成的文件名> [X-System-Id]

PowerShell 的 > 会把输出存成 UTF-16，所以不用重定向，用这个。
"""
import json
import sys

from common import call, client, say, write_json


def main():
    path, name = sys.argv[1], sys.argv[2]
    sid = int(sys.argv[3]) if len(sys.argv) > 3 else None
    _, data = call(client(), "GET", path, system_id=sid)
    out = write_json(name, data)
    text = json.dumps(data, ensure_ascii=False)
    say(out, len(text), "字")
    say(text[:1500])


if __name__ == "__main__":
    main()
