# -*- coding: utf-8 -*-
"""数据工厂：两条数据流，都从「隐患上报与治理」这张表单取数。

  detail   隐患治理明细   一条隐患一行，多算出 治理阶段 / 是否逾期 / 上报月份 等几列 → 仪表盘的卡片、图、逾期清单
  area     区域治理统计   按所属区域汇总：隐患数、已关闭、未关闭、逾期、关闭率 → 仪表盘的区域统计表

数据工厂取不到审批状态（它只读表单自己的字段），所以「治理阶段」是照各环节填的字段推出来的，
推法在 STAGE 里。它的前提是办理人在各环节把该填的填了（分派填整改人、整改填完成时间、验证填结论和时间、
复核填结论和时间）；分派环节点了「不予受理」的，表单上没有痕迹，这里仍算「待分派」。

用法：
    python flows.py fields            看数据工厂眼里这张表单有哪些字段
    python flows.py show <detail|area> [条数]   看数据流的输出
    python build.py flows [--force]   登记数据源、保存、发布、运行、设定时
"""
import sys

import form_def
from common import call, client, load_state, save_state, say, write_json

FIELDS = {f["id"]: f for f in form_def.build()["fieldSchema"]}


def _d(resp):
    """数据工厂的回包自己还包着一层 {ok, message, data}，取里面的 data。"""
    if isinstance(resp, dict) and "data" in resp and ("ok" in resp or "message" in resp):
        return resp["data"]
    return resp

# 明细流带出去的字段（顺序就是输出表的列顺序）
DETAIL = ["hazard_no", "source", "reporter", "report_dept", "report_time", "area", "location", "category",
          "risk_level", "description", "rectifier", "verifier", "rectify_deadline", "verify_deadline",
          "rectify_finished_at", "rectify_amount", "verify_result", "verify_time", "review_result", "reviewer",
          "review_time"]

# 多久重算一遍。可选 every_5m / every_10m / every_30m / hourly / daily_1 / daily_2；数据多了（上万条）调稀一点
SCHEDULE = "every_10m"

# NOW() 是服务器的钟。5174 上是 UTC（比北京时间晚 8 小时），所以“今天”要到北京时间早上 8 点才翻篇：
# 整改期限是昨天的，早上 8 点以后才算逾期。数据工厂没有日期加减的函数，这 8 小时补不回来。
TODAY = "DATE_FORMAT(NOW(), '%Y-%m-%d')"

# 治理阶段：从后往前看哪个环节已经办过
STAGE = ("IF([review_result] = '通过', '已关闭', "
         "IF(LENGTH([rectifier]) = 0, '待分派', "
         "IF(LENGTH([rectify_finished_at]) = 0, '待整改', "
         "IF(OR(LENGTH([verify_time]) = 0, [verify_time] < [rectify_finished_at]), '待验证', "
         "IF([verify_result] = '不合格', '待整改', "
         "IF(OR(LENGTH([review_time]) = 0, [review_time] < [verify_time]), '待复核', '待验证'))))))")

# 还在整改人手里：没填完成时间，或者验证不合格退回来了
RECTIFYING = ("AND([review_result] != '通过', LENGTH([rectifier]) > 0, "
              "OR(LENGTH([rectify_finished_at]) = 0, "
              "AND([verify_result] = '不合格', LENGTH([verify_time]) > 0, [verify_time] >= [rectify_finished_at])))")
OVERDUE = "AND(%s, LENGTH([rectify_deadline]) > 0, [rectify_deadline] < %s)" % (RECTIFYING, TODAY)

FORMULAS = [
    ("治理阶段", "string", STAGE),
    ("是否关闭", "string", "IF([review_result] = '通过', '已关闭', '未关闭')"),
    ("是否逾期", "string", "IF(%s, '是', '否')" % OVERDUE),
    ("上报月份", "string", "DATE_FORMAT([report_time], '%Y-%m')"),
    # 三个 0 / 1 标记给汇总用（IF 的结果位置写成带引号的数字，裸数字发布校验过不去）
    ("关闭标记", "number", "IF([review_result] = '通过', '1', '0')"),
    ("未关闭标记", "number", "IF([review_result] = '通过', '0', '1')"),
    ("逾期标记", "number", "IF(%s, '1', '0')" % OVERDUE),
    ("统计时间", "string", "NOW()"),       # 这一遍是什么时候算的（服务器的钟）
]


CUBE_TYPES = {}     # 字段 code → 数据工厂给这个字段定的类型（step() 里从接口取；带时分的日期是 datetime）


def _col_type(code):
    # 类型照数据工厂自己报的来：把 datetime 写成 date，输出表里时分就被截掉了
    t = CUBE_TYPES.get(code)
    if t in ("number", "date", "datetime"):
        return t
    return "string"


def _field_node(codes):
    return {
        "selected_fields": [
            {"field_code": c, "name": FIELDS[c]["label"], "type": _col_type(c), "enabled": True,
             "source_column": c, "sort_order": i}
            for i, c in enumerate(codes)
        ],
        "formula_fields": [
            {"name": name, "type": typ, "expression": expr, "calc_kind": "formula", "sort_order": i}
            for i, (name, typ, expr) in enumerate(FORMULAS)
        ],
    }


def build_detail(source_code):
    names = [FIELDS[c]["label"] for c in DETAIL] + [f[0] for f in FORMULAS]
    return {
        "flow_name": "隐患治理明细",
        "nodes": [
            {"client_id": "n1_input", "type": "input", "name": "隐患上报与治理", "pos_x": 80, "pos_y": 160,
             "config": {"dataset_code": source_code, "select_field_codes": list(DETAIL)}},
            {"client_id": "n2_field", "type": "field", "name": "算阶段和逾期", "pos_x": 340, "pos_y": 160,
             "config": _field_node(DETAIL)},
            {"client_id": "n3_output", "type": "output", "name": "输出", "pos_x": 600, "pos_y": 160,
             "config": {"output_dataset_name": "隐患治理明细", "output_visible_fields": names}},
        ],
        "edges": [{"from_client_id": "n1_input", "to_client_id": "n2_field"},
                  {"from_client_id": "n2_field", "to_client_id": "n3_output"}],
    }


def build_area(source_code):
    # 公式里引用到的字段都得选上，少一个保存时就报“无效字段”
    codes = ["hazard_no", "area", "report_time", "rectifier", "rectify_deadline", "rectify_finished_at",
             "verify_result", "verify_time", "review_result", "review_time"]
    metrics = [("隐患编号", "string", "count", "隐患数"), ("关闭标记", "number", "sum", "已关闭"),
               ("未关闭标记", "number", "sum", "未关闭"), ("逾期标记", "number", "sum", "逾期未整改")]
    return {
        "flow_name": "区域治理统计",
        "nodes": [
            {"client_id": "n1_input", "type": "input", "name": "隐患上报与治理", "pos_x": 80, "pos_y": 160,
             "config": {"dataset_code": source_code, "select_field_codes": codes}},
            {"client_id": "n2_field", "type": "field", "name": "打标记", "pos_x": 320, "pos_y": 160,
             "config": _field_node(codes)},
            {"client_id": "n3_group", "type": "aggregate", "name": "按区域汇总", "pos_x": 560, "pos_y": 160,
             "config": {
                 "groupFields": [{"fieldCode": "所属区域", "fieldName": "所属区域", "fieldType": "string",
                                  "sortOrder": 0}],
                 "metrics": [{"fieldCode": f, "fieldName": f, "fieldType": t, "aggregateFunc": fn,
                              "aliasCode": "m_%d" % i, "aliasName": alias, "sortOrder": i}
                             for i, (f, t, fn, alias) in enumerate(metrics)],
             }},
            {"client_id": "n4_output", "type": "output", "name": "输出", "pos_x": 800, "pos_y": 160,
             "config": {"output_dataset_name": "区域治理统计",
                        "output_visible_fields": ["所属区域"] + [m[3] for m in metrics]}},
        ],
        "edges": [{"from_client_id": "n1_input", "to_client_id": "n2_field"},
                  {"from_client_id": "n2_field", "to_client_id": "n3_group"},
                  {"from_client_id": "n3_group", "to_client_id": "n4_output"}],
    }


FLOWS = [("detail", build_detail), ("area", build_area)]


def step(force=False):
    c, st = client(), load_state()
    sid, cid = st["system_id"], st["col_hazard"]
    app = {"app_id": sid}

    # 1 登记数据源（重复登记是覆盖，字段清单以最后一次为准，所以每次都按全部要用的字段登记）
    codes = sorted(set(DETAIL))
    _, ds = call(c, "POST", "/data-factory/datasets/cube-menu",
                 dict(app, system_id=sid, column_id=cid, dataset_name="隐患上报与治理", menu_name="隐患上报与治理",
                      fields=[{"field_code": x} for x in codes]))
    ds = _d(ds)
    write_json("df-dataset.json", ds)
    source_code = ds.get("source_code") or ds.get("dataset_code") or ds.get("code")
    if not source_code:
        raise SystemExit("登记数据源的回包里没找到 source_code，看 out/df-dataset.json")
    st["df_source_code"] = source_code
    save_state(st)
    say("dataset", source_code)
    _, cube = call(c, "GET", "/data-factory/cube/menus/%s/fields" % cid, query={"app_id": sid, "system_id": sid})
    CUBE_TYPES.update({f["field_code"]: f.get("field_type") for f in (_d(cube) or {}).get("fields") or []})

    flows = st.setdefault("flows", {})
    for key, fn in FLOWS:
        body = dict(app, **fn(source_code))
        write_json("flow-%s.json" % key, body)
        if flows.get(key) and not force:
            say("flow", key, "已有", flows[key], "（要重新下发带 --force）")
            continue
        if flows.get(key):
            body["flow_id"] = flows[key]
        else:
            # 同名的已经有了就接着用它（上一回建了没记下来的情况）
            _, lst = call(c, "GET", "/data-factory/flows", query=dict(app, keyword=body["flow_name"], per_page=50))
            lst = _d(lst)
            items = lst if isinstance(lst, list) else (lst or {}).get("items") or (lst or {}).get("list") or []
            same = [f for f in items if f.get("flow_name") == body["flow_name"] or f.get("name") == body["flow_name"]]
            if same:
                body["flow_id"] = same[0].get("id") or same[0].get("flow_id")
        _, saved = call(c, "POST", "/data-factory/flows/save", body, timeout=180)
        saved = _d(saved)
        write_json("flow-%s-saved.json" % key, saved)
        fid = saved.get("flow_id") or saved.get("id") or (saved.get("flow") or {}).get("id")
        if not fid:
            raise SystemExit("保存数据流的回包里没找到 flow_id，看 out/flow-%s-saved.json" % key)
        flows[key] = fid
        save_state(st)
        errs = saved.get("formula_reference_errors")
        say("flow", key, "saved", fid, "公式引用问题：", errs or "无")
        _, pub = call(c, "POST", "/data-factory/flows/%s/publish" % fid, app, timeout=300)
        write_json("flow-%s-published.json" % key, pub)
        say("flow", key, "published", str(_d(pub))[:300])
        # 定时重算：数据流每次是全量重算，不重算的话新报的隐患、办理进度、逾期都不会进看板
        _, sch = call(c, "POST", "/data-factory/flows/%s/schedule" % fid,
                      dict(app, is_enabled=True, preset_key=SCHEDULE), allow=(502,))
        say("flow", key, "schedule", str(_d(sch))[:300])


def output(c, st, key, per_page=20):
    fid = st["flows"][key]
    _, data = call(c, "GET", "/data-factory/flows/%s/output-data" % fid,
                   query={"app_id": st["system_id"], "page": 1, "per_page": per_page})
    return _d(data)


def main():
    cmd = sys.argv[1] if len(sys.argv) > 1 else "fields"
    c, st = client(), load_state()
    sid, cid = st["system_id"], st["col_hazard"]
    if cmd == "fields":
        _, data = call(c, "GET", "/data-factory/cube/menus/%s/fields" % cid, query={"app_id": sid, "system_id": sid})
        data = _d(data)
        write_json("df-cube-fields.json", data)
        items = data if isinstance(data, list) else (data.get("fields") or data.get("items") or [])
        for f in items:
            say(f.get("field_code") or f.get("code"), "|", f.get("field_name") or f.get("name") or f.get("label"),
                "|", f.get("field_type") or f.get("type"))
        if not items:
            say(str(data)[:600])
    elif cmd == "show":
        data = output(c, st, sys.argv[2], int(sys.argv[3]) if len(sys.argv) > 3 else 20)
        write_json("flow-%s-output.json" % sys.argv[2], data)
        rows = data.get("rows") or data.get("items") or data.get("data") or []
        cols = data.get("columns") or data.get("fields") or []
        say("columns:", [(x.get("code") or x.get("field_code") or x.get("key"), x.get("name") or x.get("label"))
                         if isinstance(x, dict) else x for x in cols])
        say("total:", data.get("total"), "rows shown:", len(rows))
        for r in rows:
            say(r)
    else:
        say(__doc__)


if __name__ == "__main__":
    main()
