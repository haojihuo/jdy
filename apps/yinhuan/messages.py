# -*- coding: utf-8 -*-
"""消息推送：在消息中心（crontab）里给隐患表单建几条企业消息任务。

审批流本身不发任何消息（分派、整改、验证、复核各环节只在审批中心多一条待办），
所以推送只能挂在表单上，能用的就两种：
  · 新数据提交时提醒（types=data）：只在首次提交时发一次；
  · 表单日期提醒（types=form）：按单据里某个日期字段的时间，提前 / 当时 / 之后发一次。

请求体照着前端「消息推送设置」对话框存盘的写法拼（vueweb message-service/api/company-message-task.ts 的
companyFormToAddRequest、push-message/company-message-meta.ts 的 buildEnterpriseSendtype）。
forms-service 发送前要在任务上认出系统和栏目，也会检查正文、条件、收件人里引用的字段在表单里还在不在。

  python messages.py build [key …] [--force]   # 建任务并启用（也可以 python build.py messages）
  python messages.py list            # 本企业现有的消息任务（只读）
  python messages.py show <任务 id>   # 一条任务的完整存盘内容（只读）
  python messages.py inbox [n]       # 当前账号收件箱里最近 n 条（只读）

2026-12-03 在 5174 上实测的结果（测试单据用 msg_test.py 建，测完删了）：

验到的
  · 「新隐患上报」「重大隐患上报」：提交后几秒内进收件箱；{{字段}} 都换成了值，成员字段显示的是姓名；
    重大隐患的条件两头都对（重大的两条都收到、带「待确认」，一般的只收到第一条）。
  · 日期提醒的排期：单据存盘时**日期字段的值变了**（首次提交，或者之后在能改这个字段的审批环节里改了它），
    forms-service 就调消息中心排一次（Api.acceptfieldeditor），消息中心在企业库 taskmessagejob 里记一条作业、
    在 timingtask 里记一行、写进 cron。正文和收件人都是**排期那一刻**定死的。
  · 发送这一段：把 cron 里那一行命令照原样用 jdy2cron 手工执行，消息进了收件箱，作业变成 sent。

后来改掉的两处（同一天）
  · 到点不按北京时间发：消息中心往 cron 里写的是北京时间的月日时分，5174 这台机器的时区是 America/New_York，
    jdy2cron 的 crontab 里原先没有 CRON_TZ，cron 按美东时间到点（实测北京时间到点时没有任何动静）。
    现在 crontab-sync.sh 装 crontab 时在最前面补一行 CRON_TZ=Asia/Shanghai（jdy2\\server\\14-crontab.sh 第 7 节）。
  · 发送时刻原先是那一天的 0 点：日期字段只有日期时，forms-service 传给消息中心的是「日期 00:00:00」，
    任务上的时分（REMIND_AT）用不上。现在三条日期提醒的偏移按小时写（AT_9_*），都落在北京时间早上 9 点。
    「验证期限当天提醒」如果期限就是分派当天、分派时已经过了 9 点，算出来的时刻已经过了，不排。

没验到 / 有问题的（都是平台现在的行为，这里没法绕）
  · **日期没变就不重排**：上报时整改期限已经有值（接口上报时带了值就是这样；界面上报时缺省公式会不会把值
    带上没验过）、分派时只填了整改人没改日期的，上报那一刻排的作业里收件人是空的，到点谁也收不到。
  · 单据办结、删除都不会取消已经排好的作业（所以正文里写「已提交的请忽略」）；删任务会把它名下的作业一起停掉。
  · 审批环节以外改不了的字段，PATCH 回 200 但值不变，也就不会重排。
  · 微信服务号推送在 5174 上没验过，任务只配了站内信。
"""
import json
import sys
import urllib.error
import urllib.parse
import urllib.request
from datetime import datetime, timedelta, timezone

from common import SYSTEM_NAME, client, load_state, save_state, say, write_json

FORM_NAME = "隐患上报与治理"
PREFIX = "【隐患随手拍】"       # 任务标题都带这个前缀，重复执行时按标题认是不是自己建的
BEIJING = timezone(timedelta(hours=8))
REMIND_AT = "09:00"            # 任务上「发送时间」那组占位值里的时分（实测对日期提醒不起作用，见 _placeholder）


def now_beijing():
    """消息中心里的时间都按北京时间记（它的 php-fpm 设的是 Asia/Shanghai），不能用本机的钟。"""
    return datetime.now(BEIJING).replace(tzinfo=None)


def _placeholder(kind, at=REMIND_AT):
    """任务上那组「发送时间」字段。这两类任务真正的触发不看它，但消息中心建任务时要一组合法的值，
    前端填的是「此刻 + 十年」（company-message-task.ts 的 collectScheduleFields）。这里照做，有两处是故意定的：

    · 时、分：消息中心的代码（Api.php formFireTimes）是「传来的日期不带时分，就拿任务上的 sendhour / sendminute
      当那天几点发」。前端填的是建任务那一刻的时分，这里固定成 REMIND_AT。**实测用不上**：forms-service 传日期时
      总是补成「日期 00:00:00」，所以日期提醒都在那一天的 0 点发，改这个值没有效果。
    · 月、日（只对「新数据提交时提醒」）：5174 上的消息中心（d1c0c7d）启用这类任务时会照这组月日时分往定时任务清单里
      写一行，每年到那个月日时分把没换过变量的正文原样再发一遍（上游 a2395dd 已改成不写，5174 还没更新到）。
      所以月日写成 2 月 30 日：这一行照样生成、照样装进 cron（实测 crontab 收下了），但永远不会到点。
      这一点和前端存出来的任务不一样；在「消息推送设置」界面里把这两条任务重新保存一次，月日会变回前端的写法。
    """
    hour, minute = at.split(":")
    far = (now_beijing() + timedelta(days=3652)).replace(hour=int(hour), minute=int(minute), second=0, microsecond=0)
    text = far.strftime("%Y-%m-%d %H:%M:%S")
    month, day = (2, 30) if kind == "data" else (far.month, far.day)
    return {"sendtime": text, "repeatend": text, "sendmonth": str(month), "sendday": str(day),
            "sendhour": far.strftime("%H"), "sendminute": far.strftime("%M"), "sendweek": "*"}


def crontab(c, action, body=None, timeout=60):
    """调消息中心。地址不经平台网关：https://<站点>/crontab/web/Api.<动作>，POST JSON，带登录令牌和企业号。"""
    url = "%s/crontab/web/Api.%s" % (c.base, action)
    payload = dict(body or {})
    payload.setdefault("cid", str(c.company_id))
    req = urllib.request.Request(
        url, data=json.dumps(payload, ensure_ascii=False).encode("utf-8"), method="POST",
        headers={"Content-Type": "application/json", "Accept": "application/json",
                 "Authorization": "Bearer %s" % c.token()})
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            status, text = resp.status, resp.read().decode("utf-8", "replace")
    except urllib.error.HTTPError as e:
        status, text = e.code, e.read().decode("utf-8", "replace")
    try:
        data = json.loads(text) if text.strip() else None
    except ValueError:
        data = text
    return status, data


def _unwrap(data):
    """消息中心的回答有时是 {ok, data, error}，有时直接是数据。"""
    if isinstance(data, dict) and "data" in data and ("ok" in data or "error" in data or "code" in data):
        return data["data"]
    return data


def tasks(c):
    status, data = crontab(c, "companymessagelist")
    rows = _unwrap(data)
    if status != 200 or not isinstance(rows, list):
        raise RuntimeError("companymessagelist %s %s" % (status, str(data)[:300]))
    return rows


# ---------------------------------------------------------------------------
# 任务定义
# ---------------------------------------------------------------------------

def _scope(members=(), fields=()):
    """接收范围。members: [{id, name}]（指定人员）；fields: [(字段 id, 字段标题)]（表单里的成员字段）。"""
    return {
        "allStaff": False, "orgTree": False,
        "specifiedUsers": bool(members), "formDesigner": bool(fields),
        "recipientMembers": [{"id": str(m["id"]), "name": m["name"]} for m in members],
        "recipientDepartments": [],
        "formMemberFields": [{"fieldKey": k, "fieldLabel": label, "fieldType": "member_single"} for k, label in fields],
    }


def _condition(key, label, ftype, op, value):
    return {"fieldKey": key, "fieldLabel": label, "fieldType": ftype, "operator": op, "value": value,
            "memberRefs": [], "departmentRefs": []}


def task_body(st, t, operator):
    """把一条任务定义拼成 Api.addcompanymessage 的请求体。"""
    sid, col = st["system_id"], st["col_hazard"]
    scope = _scope(t.get("members", ()), t.get("fields", ()))
    conditions = list(t.get("conditions", ()))
    field_keys = [k for k, _ in t.get("fields", ())]
    kind = t["kind"]                       # data | form
    remind = "on_submit" if kind == "data" else "form_datetime"
    label = "%s / %s" % (SYSTEM_NAME, FORM_NAME)

    targets, ids = [], []
    if scope["specifiedUsers"]:
        targets.append("specified_users")
        ids.append("m:" + ",".join(m["id"] for m in scope["recipientMembers"]))
    if scope["formDesigner"]:
        targets.append("form_designer:" + "|".join(field_keys))
        ids.append("f:" + ",".join(field_keys))

    date_key, date_label = t.get("date", ("", ""))
    mode, num, unit = t.get("offset", ("before", 1, "day"))
    meta = {
        "version": 1, "systemId": sid, "columnId": col,
        "businessFieldKeys": [],
        "scheduleMode": "business" if kind == "form" else "fixed",
        "businessTimeFieldKey": date_key, "businessTimeFieldLabel": date_label,
        "businessTimeOffsetMode": mode, "businessTimeOffsetValue": num, "businessTimeOffsetUnit": unit,
        "receiveScope": scope,
        "filterConditions": conditions,
        "remindType": remind,
        "remindConditionMode": "match" if conditions else "any",
        "createdAt": now_beijing().strftime("%Y-%m-%d %H:%M:%S"),
        "contentFieldMap": dict(t.get("vars", {})),
        "systemName": SYSTEM_NAME, "formName": FORM_NAME,
        "operator": operator,
    }
    if kind == "form":
        meta["formRepeatCycle"] = "不重复"
        meta["formRepeatEndDate"] = ""

    rules = {
        "systemId": sid, "columnId": col, "businessScenarioLabel": label, "logic": "and",
        "conditions": [{"fieldKey": x["fieldKey"], "fieldLabel": x["fieldLabel"], "fieldType": x["fieldType"],
                        "operator": x["operator"], "value": x["value"], "memberIds": [], "departmentIds": []}
                       for x in conditions],
    }
    if field_keys:
        rules["formMemberFieldKeys"] = field_keys

    body = {
        "title": PREFIX + t["title"],
        "types": kind,
        "level": t.get("level", "normal"),             # normal / important / urgent
        "contentType": "custom",
        "content": t["content"],
        "imageUr1": "", "imagePosition": "bottom",
        "repeatCycle": "不重复",
        "confirmMechanism": t.get("confirm", "不要求确认"),
        "pushMethods": t.get("channels", ["站内信"]),
        "clickAetionWrl": "",
        "receiveTargets": ",".join(targets),
        "sendmantype": "form" if scope["formDesigner"] else "specifial",
        "sendmanids": ";".join(ids),
        "sendtype": "%s::__meta=%s" % (label, urllib.parse.quote(json.dumps(meta, ensure_ascii=False), safe="")),
        "systemid": str(sid), "projectid": str(col),
        "conditiontype": "condition" if conditions else "anyone",
    }
    body.update(_placeholder(kind, t.get("at", REMIND_AT)))
    if conditions:
        body["condition"] = json.dumps({"logic": "and", "conditions": rules["conditions"]}, ensure_ascii=False)
    if field_keys:
        body["formMemberFieldKeys"] = ",".join(field_keys)
    if conditions or field_keys:
        body["filterRules"] = rules
        body["filter_rules"] = json.dumps(rules, ensure_ascii=False)
    if kind == "form":
        body.update(datefield=date_key, compare="local" if mode == "current" else mode,
                    comparenum=str(num), comparerate=unit)
    return body


# 日期提醒几点发：期限字段只有日期，forms-service 传给消息中心的是「日期 00:00:00」，任务上的时分用不上（见 _placeholder），
# 按「天」算偏移的话都落在 0 点。消息中心的偏移可以按小时算（Api.php formFireTimes：minute / hour / day），
# 所以改成从那天 0 点起按小时偏：都在北京时间早上 9 点发。界面上显示的是「之前 15 小时」这样的写法。
AT_9_DAY_BEFORE = ("before", 15, "hour")     # 期限前一天 09:00
AT_9_SAME_DAY = ("after", 9, "hour")         # 期限当天 09:00
AT_9_DAY_AFTER = ("after", 33, "hour")       # 期限后一天 09:00

VARS = {"hazard_no": "隐患编号", "location": "隐患位置", "risk_level": "风险等级", "description": "隐患描述",
        "reporter": "上报人", "rectify_deadline": "整改期限", "verify_deadline": "验证期限"}


def definitions(st):
    admin = st["admin_member"]
    return [
        {
            "key": "new", "kind": "data", "title": "新隐患上报",
            "members": [admin],
            # 隐患描述放最后、后面不再跟标点：描述自己多半以句号结尾
            "content": "{{reporter}} 上报了一条隐患，编号 {{hazard_no}}，位置：{{location}}，风险等级：{{risk_level}}。"
                       "请到「审批中心 · 待办」分派整改人和整改期限。隐患描述：{{description}}",
            "vars": {k: VARS[k] for k in ("reporter", "hazard_no", "location", "risk_level", "description")},
        },
        {
            "key": "major", "kind": "data", "title": "重大隐患上报", "level": "urgent", "confirm": "要求确认已读",
            "members": [admin],
            "conditions": [_condition("risk_level", "风险等级", "radio", "eq", "重大")],
            "content": "重大隐患：{{location}}，编号 {{hazard_no}}，上报人 {{reporter}}。"
                       "请立即组织处置并确认已读。隐患描述：{{description}}",
            "vars": {k: VARS[k] for k in ("location", "hazard_no", "reporter", "description")},
        },
        {
            "key": "rectify_due", "kind": "form", "title": "整改期限前一天提醒",
            "fields": [("rectifier", "整改人")],
            "date": ("rectify_deadline", "整改期限"), "offset": AT_9_DAY_BEFORE,
            "content": "隐患 {{hazard_no}}（{{location}}，{{risk_level}}）的整改期限是 {{rectify_deadline}}，明天到期。"
                       "已整改完的请到「审批中心 · 待办」提交整改结果。",
            "vars": {k: VARS[k] for k in ("hazard_no", "location", "risk_level", "rectify_deadline")},
        },
        {
            "key": "rectify_over", "kind": "form", "title": "整改期限已过提醒", "level": "important",
            "fields": [("rectifier", "整改人")],
            "date": ("rectify_deadline", "整改期限"), "offset": AT_9_DAY_AFTER,
            "content": "隐患 {{hazard_no}}（{{location}}，{{risk_level}}）的整改期限 {{rectify_deadline}} 已过。"
                       "还没提交整改结果的请尽快处理；已提交的请忽略这条提醒。",
            "vars": {k: VARS[k] for k in ("hazard_no", "location", "risk_level", "rectify_deadline")},
        },
        {
            "key": "verify_due", "kind": "form", "title": "验证期限当天提醒",
            "fields": [("verifier", "验证人")],
            "date": ("verify_deadline", "验证期限"), "offset": AT_9_SAME_DAY,
            "content": "隐患 {{hazard_no}}（{{location}}）的验证期限是 {{verify_deadline}}，今天到期。"
                       "整改人提交后请到「审批中心 · 待办」做现场验证；已验证的请忽略这条提醒。",
            "vars": {k: VARS[k] for k in ("hazard_no", "location", "verify_deadline")},
        },
    ]


# ---------------------------------------------------------------------------
# 建任务
# ---------------------------------------------------------------------------

def step(force=False, only=()):
    """按标题找，没有的建、建完启用。force 时把自己建过的（标题带前缀、挂在这张表单上的）删掉重建。
    only 给了就只管这几条（key）。

    删掉重建以后任务 id 会变，旧任务名下已经排好的日期提醒作业跟着停掉、不会转到新任务上
    （已有单据要等下次改期限才会重排），所以没事不要带 force。"""
    c, st = client(), load_state()
    operator = st["admin_member"]["name"]
    mine = {}
    for row in tasks(c):
        if str(row.get("title", "")).startswith(PREFIX) and str(row.get("projectid", "")) == str(st["col_hazard"]):
            mine.setdefault(row["title"], []).append(row)

    made = st.setdefault("message_tasks", {})
    for t in definitions(st):
        if only and t["key"] not in only:
            continue
        title = PREFIX + t["title"]
        old = mine.get(title, [])
        if old and not force:
            made[t["key"]] = str(old[0]["id"])
            say("message", t["key"], "已有", old[0]["id"], old[0].get("status"))
            if old[0].get("status") != "启用":
                _enable(c, t["key"], old[0]["id"])
            continue
        for row in old:
            status, data = crontab(c, "delcompanymessage", {"id": str(row["id"])})
            say("message", t["key"], "删掉旧的", row["id"], status)
            if status != 200:
                raise RuntimeError("delcompanymessage %s %s" % (status, str(data)[:300]))
        body = task_body(st, t, operator)
        write_json("message-%s.json" % t["key"], body)
        status, data = crontab(c, "addcompanymessage", body)
        if status != 200 or (isinstance(data, dict) and data.get("ok") is False):
            raise RuntimeError("addcompanymessage %s %s" % (status, str(data)[:400]))
        # 接口回的不一定带 id，按标题回头找
        row = next((r for r in tasks(c) if r.get("title") == title
                    and str(r.get("projectid", "")) == str(st["col_hazard"])), None)
        if not row:
            raise RuntimeError("建完找不到任务：%s（接口回 %s）" % (title, str(data)[:200]))
        made[t["key"]] = str(row["id"])
        save_state(st)
        say("message", t["key"], "建好", row["id"])
        _enable(c, t["key"], row["id"])
    save_state(st)


def _enable(c, key, task_id):
    """启用。任务刚建出来是停用的；forms-service 只认状态是「启用」的任务。"""
    status, data = crontab(c, "updatecompanystatus", {"id": str(task_id), "status": "启用"})
    say("message", key, "启用", task_id, "→", status, str(_unwrap(data))[:80])
    if status != 200 or (isinstance(data, dict) and data.get("ok") is False):
        raise RuntimeError("updatecompanystatus %s %s" % (status, str(data)[:300]))


def main():
    cmd = sys.argv[1] if len(sys.argv) > 1 else "list"
    if cmd == "build":
        args = sys.argv[2:]
        step(force="--force" in args, only=[a for a in args if not a.startswith("--")])
        return
    c = client()
    if cmd == "list":
        rows = tasks(c)
        write_json("message-list.json", rows)
        for r in rows:
            say(r.get("id"), "|", r.get("status"), "|", r.get("types"), "|", r.get("systemid"), r.get("projectid"),
                "|", r.get("sendmantype"), r.get("sendman"), r.get("sendmanids"), "|", r.get("title"))
        say("共", len(rows), "条")
    elif cmd == "show":
        status, data = crontab(c, "companymessagedetail", {"id": sys.argv[2]})
        write_json("message-detail-%s.json" % sys.argv[2], data)
        row = _unwrap(data) or {}
        for k, v in (row.items() if isinstance(row, dict) else []):
            text = urllib.parse.unquote(str(v)) if k == "sendtype" else str(v)
            say("%-18s %s" % (k, text[:600]))
    elif cmd == "inbox":
        n = int(sys.argv[2]) if len(sys.argv) > 2 else 10
        status, data = crontab(c, "mymessagelist", {"page": 1, "pagesize": n, "page_size": n})
        write_json("message-inbox.json", data)
        rows = _unwrap(data)
        rows = rows.get("list") or rows.get("rows") or rows.get("items") or [] if isinstance(rows, dict) else rows
        for r in (rows or [])[:n]:
            flags = [r.get("level") or "", "已读" if r.get("read") else "未读"]
            if r.get("needConfirm"):
                flags.append("已确认" if r.get("confirmed") else "待确认")
            say(r.get("id"), "|", r.get("sendTime"), "|", r.get("title"), "|", " ".join(flags), "| 任务",
                r.get("taskMessageId"))
            say("    ", r.get("content"))
        say("status", status, "共", len(rows or []), "条；角标", (data or {}).get("badge") if isinstance(data, dict) else "")
    else:
        say(__doc__)


if __name__ == "__main__":
    main()
