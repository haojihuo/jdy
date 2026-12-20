# -*- coding: utf-8 -*-
"""看服务器上存的打印模板某一格开头是什么字符：python peek_print.py <模板 id> <行> [列]

用来核对保存时有没有被服务端改动（去空白之类）。
"""
import sys

import common


def main():
    tid, row = int(sys.argv[1]), int(sys.argv[2])
    col = int(sys.argv[3]) if len(sys.argv) > 3 else 0
    c = common.client()
    sid = common.load_state()["system_id"]
    _, data = common.call(c, "GET", "/print-templates/%d" % tid, system_id=sid)
    tpl = data.get("data", data)
    td = tpl.get("template_data") or tpl.get("templateData") or tpl
    value = td["cells"][row][col]["value"] or ""       # 空串存回来是 null
    print("len", len(value), "head", ["U+%04X" % ord(ch) for ch in value[:5]])
    print("style", td["cells"][row][col].get("style"), "merge", td["cells"][row][col].get("merge"))
    print("options", td.get("printOptions", {}).get("heightMode"), td.get("paper", {}).get("margins"))


if __name__ == "__main__":
    main()
