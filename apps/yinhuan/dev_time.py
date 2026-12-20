"""只读：量几个常用接口各要多久（换服务器、调配置以后看快慢用）。

用法：python dev_time.py [轮数]      环境变量同其它脚本（JDY_BASE_URL 指到要量的那台）
"""
import sys
import time

from common import call, client

PATHS = [
    ("GET", "/auth/me", None),
    ("GET", "/system-apps", None),
    ("GET", "/approval-runtime/todos", {"page": 1, "page_size": 5}),
    ("GET", "/docgen/rules", {"system_id": 4, "column_id": 188}),
]


def main() -> None:
    rounds = int(sys.argv[1]) if len(sys.argv) > 1 else 3
    c = client()
    print("base", c.base)
    for i in range(rounds):
        row = []
        for method, path, query in PATHS:
            t = time.time()
            try:
                status, _ = call(c, method, path, query=query, allow=(400, 401, 403, 404, 422, 500, 502, 504))
            except Exception as e:  # 超时之类：照样记下来接着量
                status = type(e).__name__
            row.append(f"{path} {status} {time.time() - t:.2f}s")
        print(f"round {i + 1}: " + " | ".join(row))


if __name__ == "__main__":
    main()
