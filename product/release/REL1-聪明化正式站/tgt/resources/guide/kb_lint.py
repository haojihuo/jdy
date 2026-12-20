#!/usr/bin/env python3
"""资料库检查（规范见 product/guide/00-资料库规范.md）。用法：python3 kb_lint.py [文件 ...]；有错误退出码 1。"""
import json, re, sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
REPO = HERE.parents[2]
SUPPORT = {"yes", "partial", "no"}
ROLES = {"super_admin", "admin", "member", "partner", "platform_admin"}
PLANS = {"free", "basic", "pro", "flagship"}
KNOWN = {"id", "title", "support", "summary", "can", "cannot", "steps", "nav", "alternatives", "audience", "roles", "plans",
         "plan_note", "switches", "questions", "keywords", "related", "shot", "images", "sources", "confidence"}
SECRET = [(r"\b1[3-9]\d{9}\b", "手机号"), (r"\b\d{1,3}(?:\.\d{1,3}){3}\b", "IP 地址"), (r"sk-[A-Za-z0-9]{8,}", "密钥"),
          (r"(?i)(password|口令|密码)\s*[:=：]\s*[A-Za-z0-9!@#$%^&*_-]{6,}", "口令")]
LEAK = re.compile(r"\.(php|vue|ts|mjs|sh)\b|/api/v1|\bjdy2_[a-z]|-service\b|Controller\b")


def main(argv):
    files = [Path(a) for a in argv] or sorted((HERE / "kb").glob("*.json"))
    seen, related, errors, warns = {}, [], [], []
    total = {"yes": 0, "partial": 0, "no": 0}
    for f in sorted((HERE / "kb").glob("*.json")):
        mine = any(f.resolve() == x.resolve() for x in files)
        err = (lambda m: errors.append(f"{f.name}: {m}")) if mine else (lambda m: None)
        warn = (lambda m: warns.append(f"{f.name}: {m}")) if mine else (lambda m: None)
        try:
            doc = json.loads(f.read_text("utf-8"))
        except Exception as e:
            err(f"JSON 解析失败 {e}")
            continue
        if not doc.get("module") or not doc.get("module_label") or not isinstance(doc.get("entries"), list):
            err("缺 module / module_label / entries")
            continue
        cnt = {"yes": 0, "partial": 0, "no": 0}
        for e in doc["entries"]:
            i = e.get("id", "?")
            if not re.fullmatch(r"[a-z0-9-]+\.[a-z0-9-]+", str(i)):
                err(f"{i}: id 格式不对")
            if i in seen:
                err(f"{i}: 与 {seen[i]} 重复")
            seen[i] = f.name
            for k in set(e) - KNOWN:
                err(f"{i}: 未知字段 {k}")
            for k in ("title", "summary"):
                if not str(e.get(k, "")).strip():
                    err(f"{i}: 缺 {k}")
            if len(e.get("title", "")) > 40: warn(f"{i}: title 过长")
            if len(e.get("summary", "")) > 180: warn(f"{i}: summary 过长")
            s = e.get("support")
            if s not in SUPPORT:
                err(f"{i}: support 不对"); continue
            cnt[s] += 1
            if mine: total[s] += 1
            for k in ("can", "cannot", "steps", "alternatives", "questions", "keywords", "related", "switches"):
                if k in e and not (isinstance(e[k], list) and all(isinstance(x, str) and x.strip() for x in e[k])):
                    err(f"{i}: {k} 必须是非空字符串数组")
            if s == "partial" and not (e.get("can") and e.get("cannot")): err(f"{i}: partial 要同时有 can、cannot")
            if s == "no" and not e.get("cannot"): err(f"{i}: no 要有 cannot")
            if s != "no" and not e.get("steps"): err(f"{i}: 缺 steps")
            if s != "yes" and not e.get("alternatives"): err(f"{i}: 缺 alternatives")
            if len(e.get("steps") or []) > 12: warn(f"{i}: 步骤超过 12")
            if e.get("audience") not in ("tenant", "platform"): err(f"{i}: audience 不对")
            if not e.get("roles") or set(e["roles"]) - ROLES: err(f"{i}: roles 不对")
            if not isinstance(e.get("plans"), list) or set(e["plans"]) - PLANS: err(f"{i}: plans 不对")
            if len(e.get("questions") or []) < 4: err(f"{i}: questions 少于 4")
            if len(e.get("keywords") or []) < 4: err(f"{i}: keywords 少于 4")
            if e.get("confidence") not in ("high", "medium", "low"): err(f"{i}: confidence 不对")
            for n in e.get("nav") or []:
                p = n.get("path", "")
                if not n.get("label") or not p.startswith("/") or ":" in p or p.startswith("//"): err(f"{i}: nav 不对 {n}")
            src = e.get("sources") or []
            if not src: err(f"{i}: 缺 sources")
            for x in src:
                p = re.sub(r":\d+(-\d+)?$", "", x.get("path", ""))
                if not p or not (REPO / p).exists(): err(f"{i}: 来源不存在 {x.get('path')}")
            body = json.dumps({k: e.get(k) for k in ("title", "summary", "can", "cannot", "steps", "alternatives", "plan_note", "questions")}, ensure_ascii=False)
            for pat, name in SECRET:
                if re.search(pat, json.dumps(e, ensure_ascii=False)): err(f"{i}: 含{name}")
            if e.get("audience") == "tenant" and LEAK.search(body): err(f"{i}: 企业可见正文里出现代码 / 接口名：{LEAK.search(body).group(0)}")
            related += [(f.name, i, r, mine) for r in e.get("related") or []]
        n = sum(cnt.values())
        if mine:
            print(f"{f.name}: {n} 条（支持 {cnt['yes']} / 部分 {cnt['partial']} / 不支持 {cnt['no']}）")
            if n and (cnt["partial"] + cnt["no"]) / n < 0.25: warn("partial + no 不到四分之一")
    for fn, i, r, mine in related:
        if mine and r not in seen: warns.append(f"{fn}: {i}: related 指向不存在的 {r}")
    for w in warns: print("警告", w)
    for e in errors: print("错误", e)
    print(f"合计 {sum(total.values())} 条 {total}；错误 {len(errors)}，警告 {len(warns)}")
    return 1 if errors else 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
