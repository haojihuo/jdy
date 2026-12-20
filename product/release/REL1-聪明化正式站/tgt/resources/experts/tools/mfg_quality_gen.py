#!/usr/bin/env python3
"""生成 ai-service/resources/experts/mfg_quality.json（制造业质量管理专家 · 切削刀具制造细分）。

主依据：《切削刀具质量管理系统_低代码建库与检验实施手册》（客户提供，F01~F56、九类刀具检验项目矩阵、
GB/T 2828.1 抽样简表、联动 L001~L095、打印 P01~P07、小中大厂裁剪）；旧蓝图（Q01~Q46）作补充。
设计与取舍见 product/48-刀具质量专家设计.md。

用法：python3 mfg_quality_gen.py [输出 json 路径] [AQL 方案行 csv 路径]
不给路径时写到 ../mfg_quality.json 和 ./mfg_quality_aql_plan_rows.csv（抽样规则表的导入数据）。
"""
import csv
import json
import os
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
OUT = sys.argv[1] if len(sys.argv) > 1 else os.path.join(HERE, '..', 'mfg_quality.json')
CSV_OUT = sys.argv[2] if len(sys.argv) > 2 else os.path.join(HERE, 'mfg_quality_aql_plan_rows.csv')

T, TA, N, D, S, MS, R, M, MM, DP, DM, SN, SUB, ATT, IMG = (
    'input_text', 'textarea', 'number', 'date_time', 'select', 'multi_select', 'radio', 'member_picker',
    'member_multi', 'department_picker', 'department_multi', 'serial_number', 'subform', 'attachment', 'image_upload')


def f(code, label, type_, req=False, opts=(), formula=None, children=None):
    d = {'code': code, 'label': label, 'type': type_, 'required': req, 'options': list(opts)}
    if formula:
        d['formula'] = formula
    if children:
        d['children'] = children
    return d


def fh(direction, kind, nodes, until_r4):
    """流转说明（同项目管理专家的约定）：up 往上审批 / down 向下发起 / peer 会签；approve / notify 告知确认 / handle 下发办理。"""
    return {'direction': direction, 'kind': kind, 'nodes': nodes, 'until_r4': until_r4}


def gen(target, trigger, when, carry, why):
    return {'target': target, 'trigger': trigger, 'when': when, 'carry': carry, 'why': why}


def form(key, name, node, purpose, fields, approval=None, prt='simple_record', reports=(), alerts=(), flow_hint=None, doc_gen=None, manual=None):
    assert node in ('form', 'flow_form')
    if node == 'flow_form':
        assert approval or flow_hint
    d = {'key': key, 'name': name, 'node_type': node, 'purpose': purpose, 'fields': fields,
         'approval_hint': approval, 'print_hint': prt, 'reports': list(reports), 'alerts': list(alerts)}
    if manual:
        d['manual_ref'] = manual
    if flow_hint:
        d['flow_hint'] = flow_hint
    if doc_gen:
        d['doc_gen'] = doc_gen
    return d


def mod(key, name, priority, purpose, refs, forms):
    return {'key': key, 'name': name, 'priority': priority, 'purpose': purpose, 'regulation_refs': refs, 'forms': forms}


def nz(code):
    """空值按 0 算（公式里减数为空时整式会变空）"""
    return 'IF(ISEMPTY([%s]),0,[%s])' % (code, code)


SEV = ['致命', '严重', '轻微']
STAGES4 = ['IQC', 'IPQC', 'FQC', 'OQC']
AQLS = ['0.065', '0.65', '1.0', '2.5', '其他']
# F4（HK4 L3）：选项按 GB/T 2828.1 常用 AQL 补全；AQLS 前四列仍是手册方案表（CSV）给出的那四列
AQL_OPTS = ['0.010', '0.015', '0.025', '0.040', '0.065', '0.10', '0.15', '0.25', '0.40', '0.65', '1.0', '1.5', '2.5', '4.0', '6.5', '10', '其他']
LEVELS = ['一般Ⅰ', '一般Ⅱ', '一般Ⅲ', 'S-1', 'S-2', 'S-3', 'S-4', '企业方案']
FAMILIES = ['钻头', '丝锥', '立铣刀', '铰刀', '可转位刀片', '镗刀', '拉刀', '齿轮滚刀', '超硬刀具', '其他铣刀', '锯片', '其他刀具']
STATUS_ACTIVE = ['在用', '停用']

# ───────────────────────── GB/T 2828.1 表 1 与表 2-A/2-B/2-C（手册 6.2、6.3，箭头已展开） ─────────────────────────
LETTER_ROWS = [  # (批量上界, 一般Ⅰ 一般Ⅱ 一般Ⅲ S-1 S-2 S-3 S-4)
    (8, 'AABAAAA'), (15, 'ABCAAAA'), (25, 'BCDAABB'), (50, 'CDEABBC'), (90, 'CEFBBCC'), (150, 'DFGBBCD'),
    (280, 'EGHBCDE'), (500, 'FHJBCDE'), (1200, 'GJKCCEF'), (3200, 'HKLCDEG'), (10000, 'JLMCDFG'),
    (35000, 'KMNCDFH'), (150000, 'LNPDEGJ'), (500000, 'MPQDEGJ'), (None, 'NQRDEHK')]
LETTERS = 'ABCDEFGHJKLMNPQR'
ROW_N = {'正常': [2, 3, 5, 8, 13, 20, 32, 50, 80, 125, 200, 315, 500, 800, 1250, 2000],
         '加严': [2, 3, 5, 8, 13, 20, 32, 50, 80, 125, 200, 315, 500, 800, 1250, 2000],
         '放宽': [2, 2, 2, 3, 5, 8, 13, 20, 32, 50, 80, 125, 200, 315, 500, 800]}
# 每格「有效 n/Ac」，四列依次为 AQL 0.065 / 0.65 / 1.0 / 2.5；本版三张表 Re 一律等于 Ac+1
AQL_PLANS = {
    '正常': 'A:200/0,20/0,13/0,5/0 B:200/0,20/0,13/0,5/0 C:200/0,20/0,13/0,5/0 D:200/0,20/0,13/0,5/0 E:200/0,20/0,13/0,20/1 F:200/0,20/0,13/0,20/1 G:200/0,20/0,50/1,32/2 H:200/0,80/1,50/1,50/3 J:200/0,80/1,80/2,80/5 K:200/0,125/2,125/3,125/7 L:200/0,200/3,200/5,200/10 M:200/0,315/5,315/7,315/14 N:800/1,500/7,500/10,500/21 P:800/1,800/10,800/14,500/21 Q:1250/2,1250/14,1250/21,500/21 R:2000/3,2000/21,1250/21,500/21',
    '加严': 'A:315/0,32/0,20/0,8/0 B:315/0,32/0,20/0,8/0 C:315/0,32/0,20/0,8/0 D:315/0,32/0,20/0,8/0 E:315/0,32/0,20/0,8/0 F:315/0,32/0,20/0,32/1 G:315/0,32/0,20/0,32/1 H:315/0,32/0,80/1,50/2 J:315/0,125/1,80/1,80/3 K:315/0,125/1,125/2,125/5 L:315/0,200/2,200/3,200/8 M:315/0,315/3,315/5,315/12 N:315/0,500/5,500/8,500/18 P:1250/1,800/8,800/12,500/18 Q:1250/1,1250/12,1250/18,500/18 R:2000/2,2000/18,1250/18,500/18',
    '放宽': 'A:80/0,8/0,5/0,2/0 B:80/0,8/0,5/0,2/0 C:80/0,8/0,5/0,2/0 D:80/0,8/0,5/0,2/0 E:80/0,8/0,5/0,13/1 F:80/0,8/0,5/0,13/1 G:80/0,8/0,32/1,13/1 H:80/0,50/1,32/1,20/2 J:80/0,50/1,32/1,32/3 K:80/0,50/1,50/2,50/5 L:80/0,80/2,80/3,80/7 M:80/0,125/3,125/5,125/10 N:500/1,200/5,200/7,125/10 P:500/1,315/7,315/10,125/10 Q:500/1,500/10,315/10,125/10 R:800/2,500/10,315/10,125/10',
}


def letter_formula():
    """原字码：按检验水平和批量 N 查表 1（区间含两端；N<2 不查表，按单件方案全检）"""
    branches = []
    for li, level in enumerate(LEVELS[:7]):
        conds = []
        prev = None
        for i, (hi, letters) in enumerate(LETTER_ROWS):
            letter = letters[li]
            nxt = LETTER_ROWS[i + 1][1][li] if i + 1 < len(LETTER_ROWS) else None
            if hi is None:
                conds.append('[lot_size]>0,"%s"' % letter)
            elif nxt != letter:
                conds.append('[lot_size]<=%d,"%s"' % (hi, letter))
            prev = letter
        branches.append((level, 'IFS(%s)' % ','.join(conds)))
    expr = '""'
    for level, ifs in reversed(branches):
        expr = 'IF([inspection_level]="%s",%s,%s)' % (level, ifs, expr)
    return 'IF(OR(ISEMPTY([lot_size]),[lot_size]<2),"",%s)' % expr


def row_n_formula():
    """原行 n：字码对应的原表样本量（尚未按箭头展开，展开后的有效 n 取抽样规则的方案行）"""
    pairs = ','.join('[code_letter]="%s",%d' % (c, n) for c, n in zip(LETTERS, ROW_N['正常']))
    return 'IF([code_letter]="",0,IF([severity_state]="放宽",IFS(%s),IFS(%s)))' % (
        ','.join('[code_letter]="%s",%d' % (c, n) for c, n in zip(LETTERS, ROW_N['放宽'])), pairs)


def aql_rows():
    rows = []
    for sev, text in AQL_PLANS.items():
        for cell in text.split(' '):
            letter, plans = cell.split(':')
            for aql, plan in zip(AQLS[:4], plans.split(',')):
                n, ac = plan.split('/')
                rows.append({'严格度': sev, '原字码': letter, '原行n': ROW_N[sev][LETTERS.index(letter)], 'AQL': aql,
                             '有效n': int(n), 'Ac': int(ac), 'Re': int(ac) + 1})
    return rows


# ───────────────────────── 通用子表：逐项实测 + 公差自动判定 ─────────────────────────
def measure_items(code='items', label='检验项目明细', item_options=None):
    item = f('item_name', '检验项目', S if item_options else T, True, item_options or ())
    return f(code, label, SUB, True, children=[
        item,
        f('char_class', '缺陷等级', S, False, SEV),
        f('nominal', '标准值', N),
        f('lower_limit', '下限', N),
        f('upper_limit', '上限', N),
        f('measured', '实测值', N),
        f('item_result', '单项判定', T, False, (),
          'IF(ISEMPTY([measured]),"待补测",IF(AND([measured]>=[lower_limit],[measured]<=[upper_limit]),"合格","不合格"))'),
        f('fail_flag', '超差计数', N, False, (),
          'IF(ISEMPTY([measured]),0,IF(AND([measured]>=[lower_limit],[measured]<=[upper_limit]),0,1))'),
        f('missing_flag', '漏测计数', N, False, (), 'IF(ISEMPTY([measured]),1,0)'),
        f('gauge_ref', '量具编号', T),
    ])


def judge_fields():
    return [
        f('fail_count', '超差项数', N, False, (), 'SUM([fail_flag])'),
        f('missing_count', '漏测项数', N, False, (), 'SUM([missing_flag])'),
        f('system_judgement', '系统判定', T, False, (),
          'IF([fail_count]>0,"不合格",IF([missing_count]>0,"待补测","合格"))'),
    ]


UNTIL = {
    'notify': '内置审批骨架只会往上走；告知确认先在单据里加「现场回执」子表逐条确认，R4 上线后改成告知确认节点（被告知人逐个点确认）',
    'handle': '内置审批骨架只会往上走；下发办理先用负责人字段指派执行人、执行结果在子表回填，R4 上线后改成下发办理节点',
    'peer': '内置骨架没有「并签」：先用两级审批（第一步任一通过），会签人在子表逐专业写意见；R4 上线后在流转设置里改成会签「全部通过」',
}

modules = []

# ═════════════════════════ core ═════════════════════════
modules.append(mod('master_data', '基础资料', 'core',
    '物料、客户、供应商主数据（与 ERP 专家同名同 key，组队时只建一份），加上刀具产品档案（手册 F25）和缺陷代码库',
    ['ISO 9001:2015 7.5 成文信息', 'ISO 9001:2015 8.5.2 标识和可追溯性', '手册 F25'], [
    form('frm_material', '物料档案', 'form', '登记产品、棒料、外购件的编码、牌号、单位与检验方式，是检验标准、批次追溯和缺陷统计的最小粒度', [
        f('material_code', '物料编码', T, True), f('material_name', '物料名称', T, True), f('spec', '规格型号', T),
        f('category', '物料分类', S, True, ['原材料', '辅料', '半成品', '成品', '外购件', '包装物']),
        f('product_family', '刀具品类', S, False, FAMILIES + ['非刀具零部件']),
        f('grade_no', '牌号', T), f('base_unit', '基本单位', S, True, ['支', '片', '件', '套', '根', '千克']),
        f('inspection_mode', '检验方式', S, True, ['免检', '抽检', '全检', '首批全检后抽检']),
        f('track_mode', '追溯方式', S, True, ['不追溯', '按批次', '按盘格', '按单支']),
        f('status', '状态', S, True, STATUS_ACTIVE)],
        prt='detail_label', reports=['按刀具品类统计物料数与检验方式分布'], alerts=['检验方式为抽检或全检但还没有有效检验标准的物料']),
    form('frm_customer', '客户档案', 'form', '记录客户和它的质量要求等级、报告语言；客诉、交付文件按客户取要求', [
        f('customer_code', '客户编码', T, True), f('customer_name', '客户名称', T, True),
        f('customer_type', '客户类型', S, True, ['终端制造企业', '经销商', '贴牌客户', '集团内部']),
        f('industry', '客户行业', S, False, ['汽车', '航空航天', '模具', '3C 电子', '通用机械', '能源', '其他']),
        f('quality_level', '质量要求等级', S, False, ['常规', '需随货检验报告', '需逐支或逐齿报告', '需 PPAP']),
        f('report_language', '报告语言', S, False, ['中文', '英文', '中英双语']),
        f('contact', '联系人', T), f('phone', '联系电话', T), f('owner_user', '客户负责人', M), f('status', '状态', S, True, STATUS_ACTIVE)],
        reports=['按质量要求等级统计客户数']),
    form('frm_supplier', '供应商档案', 'form', '棒料、涂层、热处理、刃口处理、修磨、检测校准供应商；批准范围在供方批准卡，评分在供应商评价', [
        f('supplier_code', '供应商编码', T, True), f('supplier_name', '供应商名称', T, True),
        f('supply_category', '供应类别', MS, True, ['棒料毛坯', '热处理', '涂层', '刃口处理', '磨削修磨', '检测校准', '成品', '辅材包材', '其他']),
        f('process_site', '实际加工地点', T), f('contact', '联系人', T), f('phone', '联系电话', T),
        f('grade', '供应商评级', S, False, ['A 优选', 'B 合格', 'C 观察', 'D 暂停或退出']),
        f('cert_expiry', '体系证书有效期', D), f('status', '状态', S, True, ['合格', '观察', '暂停', '退出'])],
        reports=['按供应类别与评级统计供应商'], alerts=['体系证书 30 天内到期的供应商']),
    form('frm_tool_product', '刀具产品与客户料号档案', 'form', '刀具产品版本：品类、基体结构、切削材料、涂层体系、追溯粒度，规格参数和客户交叉料号放子表（手册 F25）', [
        f('tool_code', '产品编码', T, True), f('material', '对应物料', T), f('tool_name', '产品名称', T, True),
        f('tool_family', '品类', S, True, ['钻头', '丝锥', '立铣刀', '铰刀', '车刀片及可转位刀片', '镗刀', '拉刀', '滚刀', 'PCD及CBN超硬刀具', '其他']),
        f('body_structure', '基体结构', S, True, ['整体', '焊接', '机夹', '可换头', '复合', '其他']),
        f('cutting_material', '切削材料', S, True, ['高速钢', '硬质合金', '陶瓷', '金属陶瓷', 'PCD', 'CBN或PCBN', '其他']),
        f('grade_no', '牌号', T), f('product_version', '产品版次', T, True), f('coating_system', '涂层体系', T),
        f('trace_level', '追溯粒度', S, True, ['批', '盘格', '单支']), f('drawing', '受控图纸', ATT),
        f('specs', '规格参数', SUB, False, children=[
            f('param_name', '参数名', T, True), f('nominal_value', '标称数值', N),
            f('param_unit', '单位', S, False, ['mm', 'μm', '°', '个', '其他']), f('text_value', '文字参数', T), f('position', '部位', T)]),
        f('cross_refs', '客户交叉号', SUB, False, children=[
            f('customer_ref', '客户', T, True), f('customer_part_no', '客户料号', T, True), f('customer_version', '客户版次', T)]),
        f('status', '状态', S, True, ['草稿', '有效', '停用'])],
        prt='detail_label', reports=['按品类和切削材料统计产品数'], manual='F25'),
    form('frm_defect_code', '缺陷代码库', 'form', '统一缺陷名称、类别和等级（致命/严重/轻微，手册 4 章判级），柏拉图、PPM、8D 都按它统计', [
        f('defect_code', '缺陷代码', T, True), f('defect_name', '缺陷名称', T, True),
        f('defect_category', '缺陷类别', S, True, ['尺寸超差', '形位与跳动超差', '刃口缺陷', '外观缺陷', '涂层缺陷', '材料与硬度', '螺纹与牙型', '标识包装与混料', '性能与寿命']),
        f('severity', '缺陷等级', S, True, SEV),
        f('applicable_family', '适用刀具品类', MS, False, FAMILIES + ['通用']), f('description', '判定说明', TA),
        f('example_image', '限度样本照片', IMG), f('status', '状态', S, True, STATUS_ACTIVE)],
        reports=['按缺陷类别统计缺陷代码数']),
]))

modules.append(mod('inspection_planning', '检验特性与抽样规则', 'core',
    '规定检什么（特性与方法卡）、什么时候检多少（检验标准＝检验计划与反应规则）、怎么抽（GB/T 2828.1 抽样规则与转移）；检验单的项目、公差、抽样方案都从这里带出',
    ['ISO 9001:2015 8.6 产品和服务的放行', 'GB/T 2828.1-2012 计数抽样检验程序', '手册 F04、F29、F30、F38，第 06 章'], [
    form('frm_inspection_item', '检验特性与方法卡', 'flow_form',
         '一个特性一张卡：适用刀具品类与矩阵编码（如 DR08、EM24）、检验阶段、基准、量值类型、测量方案、判定模型和缺陷等级；测点子表写每个测站/齿位的限值，带保护带时系统算出接收限（手册 F29、第 05 章项目卡）', [
        f('feature_code', '特性码', T, True), f('feature_name', '特性名', T, True), f('matrix_code', '矩阵编码', T),
        f('applicable_family', '适用刀具品类', MS, True, FAMILIES + ['通用']),
        f('applicable_object', '适用对象', S, True, ['刀具产品版', '采购物料', '服务工艺版']),
        f('stages', '检验阶段', MS, True, STAGES4),
        f('inspect_object', '检验对象', S, False, ['原料', '在制刀', '成品刀', '见证片', '试件', '包装', '组合体']),
        f('position_datum', '部位及基准', T, True),
        f('value_type', '量值类型', S, True, ['双侧', '仅上限', '仅下限', '属性', '分段']),
        f('unit', '单位', S, False, ['mm', 'μm', '°', 'HRC', 'HRA', 'HV', 'Ra μm', 'N·m', '个', '无']),
        f('instrument_type', '仪器类别', T),
        f('measure_scheme', '测量方案', S, True, ['逐点', '最大值', '最小值', '极差', '倒锥', '算术均值', '属性判级', '外部验证算法']),
        f('result_group', '结果分组', S, False, ['逐点', '逐齿', '逐站', '逐部位', '整支', '整样']),
        f('judge_model', '判定模型', S, True, ['闭区间直比', '保护带', '双方协议', '属性白名单']),
        f('defect_level', '缺陷等级', S, True, SEV), f('method_doc', '方法文件', ATT),
        f('points', '限值与测点', SUB, False, children=[
            f('station_no', '测站号', T, True), f('tooth_range', '齿位范围', T), f('section_pos', '截面位置', N),
            f('repeat_count', '重复数', N), f('nominal', '标称值', N), f('lower_limit', '下限', N), f('upper_limit', '上限', N),
            f('guard_band', '保护量', N), f('allowed_attrs', '允许属性', T),
            f('accept_lower', '接收下限', N, False, (), 'IF(ISEMPTY([guard_band]),[lower_limit],[lower_limit]+[guard_band])'),
            f('accept_upper', '接收上限', N, False, (), 'IF(ISEMPTY([guard_band]),[upper_limit],[upper_limit]-[guard_band])')]),
        f('status', '状态', S, True, ['草稿', '方法验证', '有效', '停用'])],
        approval='two_level', prt='standard_document', manual='F29',
        flow_hint=fh('peer', 'approve', '技术工艺 ＋ 计量并签 → 质量工程师批准；生效后告知确认：检验、生产', UNTIL['peer'])),
    form('frm_inspection_standard', '检验标准', 'form',
         '检验计划与反应规则（手册 F30）：按物料和检验环节列应检项，每项写频次方式、间隔、允许延迟、AQL、超时反应和失败反应；与 ERP 专家的「检验标准」同名同 key', [
        f('standard_no', '标准编号', T, True), f('material', '适用物料', T, True),
        f('inspection_stage', '检验环节', S, True, ['来料检验', '首件', '巡检', '末件', '委外回厂', '终检', '出货', '复验']),
        f('sampling_plan', '抽样规则', T), f('control_plan_no', '过程控制计划编号', T),
        f('items', '应检项', SUB, True, children=[
            f('item_name', '检验项目', T, True), f('feature_ref', '特性码', T), f('char_class', '缺陷等级', S, False, SEV),
            f('nominal', '标准值', N), f('lower_limit', '下限', N), f('upper_limit', '上限', N),
            f('freq_mode', '频次方式', S, False, ['逐件', '逐批', '计数抽样', '事件', '时间', '产量', '时间或产量先到']),
            f('interval_pcs', '间隔支数', N), f('interval_min', '间隔分钟', N), f('allowed_delay', '允许延迟分钟', N),
            f('aql', 'AQL', S, False, AQL_OPTS),
            f('timeout_reaction', '超时反应', S, False, ['告警', '禁转', '停止放行', '人工停机确认']),
            f('fail_reaction', '失败反应', T)]),
        f('standard_version', '版本号', T, True), f('effective_date', '生效日期', D, True),
        f('status', '状态', S, True, ['草稿', '待试算', '生效', '停用'])],
        prt='standard_document', reports=['按检验环节统计应检项数'], manual='F30'),
    form('frm_control_plan', '过程控制计划', 'flow_form',
         '按工序列控制对象、严重度、控制动作（首件/巡检/末件/防错/点检/试切…）、频次、异常反应和恢复条件；批准后派生检验标准的应检项（手册 F04、L008）', [
        f('plan_no', '计划编号', SN, True), f('material', '产品', T, True), f('product_version', '产品版次', T),
        f('plan_stage', '适用阶段', S, True, ['样刀', '试产', '量产', '重磨', '返工返修', '进料', '委外回厂']),
        f('items', '工序控制项', SUB, True, children=[
            f('process_step', '工序', T, True), f('control_object', '控制对象', T, True), f('severity', '严重度', S, False, SEV),
            f('control_action', '控制动作', S, True, ['首件', '自检', '巡检', '末件', '专检', '防错', '设备点检', '试切', '证书核对']),
            f('frequency', '频次与触发', T),
            f('abnormal_reaction', '异常反应', S, False, ['暂停开工', '暂停转序', '隔离', '追溯', '加严', '复测', '重做首件', '通知客户']),
            f('recovery_condition', '恢复条件', T)]),
        f('trial_result', '试算结论', S, False, ['未试算', '通过', '不通过']), f('owner', '编制人', M, True), f('version', '版本', T, True)],
        approval='two_level', prt='standard_document', manual='F04',
        flow_hint=fh('peer', 'approve', '技术工艺 ＋ 质量工程师并签 → 质量经理批准；生效后告知确认：生产、检验', UNTIL['peer']),
        doc_gen=[gen('frm_inspection_standard', 'approved', '控制计划批准生效', [['plan_no', 'control_plan_no'], ['material', 'material']],
                     '控制计划批准后按工序派生检验标准草稿，应检项从控制项带出，不再手抄（手册 L008）')]),
    form('frm_sampling_plan', '抽样规则与连续批履历', 'flow_form',
         '一个检验系列（供应商＋物料＋缺陷等级）一张：方案行放 GB/T 2828.1 表 2-A/2-B/2-C 展开后的有效 n、Ac（Re=Ac+1 自动算）；逐批历史按手册 6.5.2 算转移得分动作和累计分；主表按 6.5.1 给出下批严格度建议（手册 F38）', [
        f('rule_no', '规则编号', SN, True), f('series', '检验系列', T, True), f('supplier', '供应商', T), f('material', '物料', T),
        f('inspection_level', '检验水平', S, True, LEVELS), f('defect_level', '缺陷等级', S, True, SEV),
        f('count_basis', '计数单位', S, True, ['不合格品百分数', '每百单位不合格数']),
        f('current_severity', '当前严格度', S, True, ['正常', '加严', '放宽', '暂停']),
        # F4（HK4 N6）：来料检验单选了抽样规则，带出这一系列常用批量下的 n、Ac（方案行是子表，平台带不出子表的行）
        f('std_n', '常用样本量n', N), f('std_ac', '常用Ac', N),
        f('plan_rows', '一次方案行', SUB, True, children=[
            f('lot_low', '批量下界', N, True), f('lot_high', '批量上界', N),
            f('row_severity', '严格度', S, True, ['正常', '加严', '放宽']), f('orig_letter', '原字码', T),
            f('aql', 'AQL', S, True, AQL_OPTS), f('eff_letter', '有效字码', T), f('eff_n', '有效n', N, True),
            f('ac', 'Ac', N, True), f('re', 'Re', N, False, (), 'IF(ISEMPTY([ac]),0,[ac]+1)')]),
        f('history', '逐批历史', SUB, False, children=[
            f('lot_seq', '批序', N, True), f('lot_ref', '检验批号', T), f('initial_submit', '原始提交', S, True, ['是', '否']),
            f('lot_decision', '批判断', S, True, ['接收', '拒收', '不计', '待判']),
            f('plan_ac', '本批方案Ac', N), f('defects_d', '本批不符合数d', N),
            f('trial_ac', '一档更严AQL试判Ac', N, False, (),
              'IF([plan_ac]=2,1,IF([plan_ac]=3,2,IF([plan_ac]=5,3,IF([plan_ac]=7,5,IF([plan_ac]=10,7,IF([plan_ac]=14,10,IF([plan_ac]=21,14,0)))))))'),
            f('score_action', '得分动作', T, False, (),
              'IF(OR([lot_decision]="不计",[lot_decision]="待判",[initial_submit]="否"),"不计",IF([lot_decision]<>"接收","清零",IF([plan_ac]<2,"加2分",IF([defects_d]<=[trial_ac],"加3分","清零"))))'),
            f('prev_score', '上批累计分', N),
            f('score_after', '本批后累计分', N, False, (),
              'IF([score_action]="清零",0,IF([score_action]="加2分",%s+2,IF([score_action]="加3分",%s+3,%s)))' % (nz('prev_score'), nz('prev_score'), nz('prev_score')))]),
        f('recent5_rejects', '近5个初检批拒收数', N), f('last_lot_rejected', '最近一批初检拒收', S, False, ['是', '否']),
        f('tightened_accept_run', '加严期间连续接收批数', N), f('tightened_reject_total', '加严期间累计拒收批数', N),
        f('latest_score', '当前转移得分', N), f('production_stable', '生产稳定', S, False, ['是', '否']),
        f('relax_approved', '负责部门同意放宽', S, False, ['是', '否']), f('supplier_improved', '暂停后改进已获认可', S, False, ['是', '否']),
        f('next_severity', '下批严格度建议', T, False, (),
          'IF([current_severity]="正常",IF([recent5_rejects]>=2,"加严",IF(AND([latest_score]>=30,[production_stable]="是",[relax_approved]="是"),"放宽","正常")),'
          'IF([current_severity]="加严",IF([tightened_reject_total]>=5,"暂停",IF([tightened_accept_run]>=5,"正常","加严")),'
          'IF([current_severity]="放宽",IF(OR([last_lot_rejected]="是",[production_stable]="否"),"正常","放宽"),'
          'IF([supplier_improved]="是","加严","暂停"))))')],
        approval='two_level', prt='standard_document', manual='F38',
        reports=['按检验系列看当前严格度与转移得分'], alerts=['严格度建议与当前严格度不一致、需要切换的系列']),
]))

modules.append(mod('incoming_qc', '来料检验', 'core',
    '棒料、外购件进厂：核证书、按抽样规则抽检、按用途分量，未分配量不为零不能结单（手册 F07）',
    ['ISO 9001:2015 8.4 外部提供的过程、产品和服务的控制', 'GB/T 2828.1'], [
    form('frm_incoming_inspection', '来料检验单', 'flow_form', '收货＋IQC：原料批或炉号、证书核对、逐项实测、AQL 判定，按可用/限用/隔离/退供分量（手册 F07）', [
        f('inspection_no', '检验单号', SN, True), f('supplier', '供应商', T, True), f('delivery_note', '送货单号', T),
        f('receive_time', '收货时间', D, True), f('receiver', '收货人', M), f('material', '物料', T, True),
        f('raw_batch', '原料批或炉号', T, True), f('grade_no', '牌号', T), f('received_qty', '实收量', N, True),
        f('cert_check', '证书核对', S, True, ['不要求', '待补', '相符', '不符', '覆盖不足']), f('cert_file', '材质证明', ATT),
        f('sampling_plan', '抽样规则', T), f('sample_qty', '样本量', N), f('ac', '接收数Ac', N),
        f('defect_found', '发现不合格品数', N),
        f('aql_judgement', 'AQL判定', T, False, (),
          'IF(OR(ISEMPTY([defect_found]),ISEMPTY([ac])),"待判",IF([defect_found]<=[ac],"接收","拒收"))'),
        measure_items(), *judge_fields(),
        f('usage', '用途分量', SUB, False, children=[
            f('usage_type', '用途', S, True, ['可用', '限用', '隔离', '退供', '试验消耗', '留样', '报废']),
            f('usage_qty', '分量', N, True), f('location', '库位', T)]),
        f('allocated_qty', '已分配量', N, False, (), 'SUM([usage_qty])'),
        f('unallocated_qty', '未分配量', N, False, (), '[received_qty]-[allocated_qty]'),
        f('conclusion', '进料结论', S, True, ['接收', '拒收', '让步接收', '待判']),
        f('inspector', '检验员', M, True), f('inspect_date', '检验日期', D, True)],
        approval='owner_then_leader', prt='material_label', manual='F07',
        reports=['按供应商统计来料批首次接收率'], alerts=['证书待补或不符仍未处理的来料'],
        flow_hint=fh('up', 'approve', '检验员判定 → 质量工程师确认；确认后告知确认：仓库（按分量入库或隔离）、采购', UNTIL['notify']),
        doc_gen=[gen('frm_ncr', 'approved', '进料结论为「拒收」或「让步接收」', [['material', 'material'], ['raw_batch', 'batch_no'], ['inspection_no', 'source_doc']],
                     '来料不合格直接开不合格与围堵单，物料、炉批、来源单号带过去'),
                 gen('frm_scar', 'approved', '进料结论为「拒收」且问题在供方', [['supplier', 'supplier']], '供方原因的拒收批向供方发纠正措施请求（手册 L032）')]),
]))

modules.append(mod('process_qc', '过程检验', 'core',
    '首件确认（每台设备、每次设置单独许可）、自检、巡检、末件；履行偏差（迟到、漏检）单独记录（手册 F08、F09）',
    ['ISO 9001:2015 8.5.1 生产和服务提供的控制', 'IATF 16949 9.1.1.1 制造过程的监视和测量'], [
    form('frm_first_article', '首件确认单', 'flow_form', '开批、换型、换装、砂轮修整、程序调整、复机后的首件：逐项实测，判定开工决定和覆盖的生产序号；调机样不得算进批量（手册 F08）', [
        f('fa_no', '首件单号', SN, True), f('batch_no', '工单批', T, True), f('material', '产品', T),
        f('process_step', '工序', T, True), f('machine', '设备', T, True), f('setup_no', '工位及设置号', T),
        f('program_version', '程序版', T),
        f('trigger_reason', '触发原因', MS, True, ['开批', '换型', '换机换位', '换料', '换装', '砂轮修整', '程序调整', '复机', '异常恢复', '其他']),
        f('setup_limit', '调机样上限', N), f('setup_used', '调机实耗', N),
        f('setup_over', '调机是否超限', T, False, (), 'IF(OR(ISEMPTY([setup_limit]),ISEMPTY([setup_used])),"未填",IF([setup_used]>[setup_limit],"超限","未超"))'),
        measure_items(), *judge_fields(),
        f('conclusion', '首件结论', S, True, ['合格', '不合格']),
        f('start_decision', '开工决定', S, True, ['待判', '允许批量', '仅限调机', '暂停开工']),
        f('cover_from', '覆盖起始序号', N), f('cover_to', '覆盖截止序号', N),
        f('inspector', '检验员', M, True), f('inspect_time', '检验时间', D, True)],
        approval='owner_then_leader', prt='first_article_report', manual='F08',
        reports=['首件一次通过率（按工序、设备）'],
        flow_hint=fh('up', 'approve', '检验员判定 → 质量工程师确认；告知确认：生产班组长、技术工艺（只在本设备本设置生效）', UNTIL['notify']),
        doc_gen=[gen('frm_ncr', 'approved', '开工决定为「暂停开工」', [['batch_no', 'batch_no'], ['material', 'material'], ['fa_no', 'source_doc']],
                     '首件不过要开异常单查原因，不能靠反复调机消化（手册 L016）')]),
    form('frm_patrol_inspection', '巡检与末件单', 'form', '自检、巡检、末件、补检都记在这里：应检时点、实检时刻、允许延迟，系统判履行偏差；末件异常要追前一可信支序以后的产品（手册 F09）', [
        f('patrol_no', '记录编号', SN, True), f('batch_no', '工单批', T, True), f('process_step', '工序', T, True),
        f('machine', '设备', T), f('shift', '班次', S, False, ['白班', '中班', '夜班']),
        f('node_type', '节点类型', S, True, ['自检', '巡检', '末件', '补检']),
        f('trigger_basis', '触发口径', S, False, ['按时间', '按件数', '时间或件数先到', '事件触发']),
        f('due_time', '应检时点', D), f('actual_time', '实检时刻', D, True),
        f('allowed_delay', '允许延迟分钟', N), f('delay_minutes', '实际偏离分钟', N),
        f('perform_status', '履行偏差', T, False, (),
          'IF(ISEMPTY([delay_minutes]),"未到",IF([delay_minutes]<0,"提前",IF([delay_minutes]<=%s,"按时","迟到")))' % nz('allowed_delay')),
        measure_items(), *judge_fields(),
        f('last_trusted_seq', '前一可信支序', N),
        f('abnormal_action', '异常处理', S, True, ['无异常', '停机调整', '隔离可疑品', '追溯前段产品', '通知质量']),
        f('inspector', '检验员', M, True)],
        prt='inspection_report', manual='F09', reports=['巡检次数与异常统计（按工序）'], alerts=['迟到或逾期未检的巡检节点']),
]))

modules.append(mod('inspection_lot', '抽样检验与实测', 'core',
    '检验批冻结母体、系统查 GB/T 2828.1 字码、按判组比 Ac/Re 出组结论和批结论；逐支逐齿实测单保留每个齿位、截面、测次的原始读数（手册 F36、F37，第 06 章）',
    ['GB/T 2828.1-2012', 'GB/T 18779.1-2022 按规范验证合格或不合格的判定规则', '手册第 06 章'], [
    form('frm_inspection_lot', '检验批与抽样执行', 'flow_form',
         '批量 N＋检验水平 → 系统查表得原字码和原行 n；每个判组（按缺陷等级）填 AQL 和从抽样规则方案行取的有效 n、Ac，系统算 Re、应抽 n（≥N 转全检）和组结论；任一组拒收整批拒收，证据不齐只能待判（手册 F36）', [
        f('lot_no', '检验批号', SN, True), f('stage', '检验阶段', S, True, STAGES4),
        f('source_doc', '报检来源单号', T, True), f('submit_type', '提交性质', S, True, ['原始', '复验', '再提交']),
        f('material', '物料或产品', T), f('batch_no', '批次号', T),
        f('inspect_unit', '检验单位', S, True, ['支', '片', '件', '盒', '箱', '套']),
        f('lot_size', '批量N', N, True), f('inspection_level', '检验水平', S, True, LEVELS),
        f('severity_state', '当批严格度', S, True, ['正常', '加严', '放宽']),
        f('code_letter', '原字码', T, False, (), letter_formula()),
        f('orig_n', '原行n', N, False, (), row_n_formula()),
        f('groups', '判组', SUB, True, children=[
            f('group_no', '判组号', T, True), f('defect_level', '缺陷等级', S, True, SEV), f('aql', 'AQL', S, True, AQL_OPTS),
            f('scheme', '方案', S, False, ['全检', '正常一次', '加严一次', '放宽一次', '固定样本', '其他受控方案']),
            f('eff_n', '有效n', N), f('ac', 'Ac', N),
            f('re', 'Re', N, False, (), 'IF(ISEMPTY([ac]),0,[ac]+1)'),
            f('required_n', '应抽n', N, False, (), 'IF(ISEMPTY([eff_n]),0,IF([eff_n]>=[lot_size],[lot_size],[eff_n]))'),
            f('full_inspect', '转全检', T, False, (), 'IF(AND(NOT(ISEMPTY([eff_n])),[eff_n]>=[lot_size]),"是","否")'),
            f('valid_samples', '有效样本数', N), f('defects_d', '不符合计数d', N), f('pending_defects', '待查缺陷数', N),
            f('group_result', '组结论', T, False, (),
              'IF(OR(ISEMPTY([defects_d]),ISEMPTY([ac])),"待判",IF([defects_d]>=[ac]+1,"拒收",IF(OR([valid_samples]<[required_n],%s>0),"待判","接收")))' % nz('pending_defects')),
            f('reject_flag', '拒收组计数', N, False, (), 'IF(AND(NOT(ISEMPTY([defects_d])),NOT(ISEMPTY([ac])),[defects_d]>=[ac]+1),1,0)'),
            f('open_flag', '未决组计数', N, False, (), 'IF(OR(ISEMPTY([defects_d]),ISEMPTY([ac]),[valid_samples]<[required_n],%s>0),1,0)' % nz('pending_defects'))]),
        f('reject_groups', '拒收组数', N, False, (), 'SUM([reject_flag])'),
        f('open_groups', '未决组数', N, False, (), 'SUM([open_flag])'),
        f('lot_result', '批结论', T, False, (), 'IF([reject_groups]>0,"拒收",IF([open_groups]>0,"待判","接收"))'),
        f('samples', '抽取名单', SUB, False, children=[
            f('sample_no', '样本号', T, True), f('sample_location', '实物位置', T),
            f('sample_state', '样本状态', S, True, ['候选', '已取', '有效', '无效待查', '批准替换']), f('replace_reason', '替换原因', T)]),
        f('inspector', '检验员', M, True), f('judge_time', '判定时间', D)],
        approval='owner_then_leader', prt='standard_document', manual='F36',
        reports=['批接收率（按阶段、物料）'], alerts=['批结论待判超过 2 天的检验批'],
        flow_hint=fh('up', 'approve', '检验员判定 → 质量工程师复核；判定后告知确认：生产、仓库、采购（拒收批先冻结）', UNTIL['notify']),
        doc_gen=[gen('frm_ncr', 'approved', '批结论为「拒收」', [['lot_no', 'source_doc'], ['material', 'material'], ['batch_no', 'batch_no']],
                     '拒收批整批围堵：开不合格与围堵单（手册 L073）'),
                 gen('frm_quality_hold', 'approved', '批结论为「拒收」', [['lot_no', 'trigger_doc'], ['material', 'material'], ['batch_no', 'batch_no']],
                     '拒收批立即冻结；去掉已知坏件不等于解除（手册 L073）')]),
    form('frm_measurement', '逐支逐齿实测单', 'form',
         '一支刀（一个样本）一张：每行一个测点（特性码、齿号、截面、测次），原始读数×换算倍率＋修正量得有效数值，按上下限判；应测位置数减已测位置数就是「这齿没数」；复测开新轮次，原始附件（量仪导出 CSV、报告）挂在单上（手册 F37）', [
        f('measure_no', '实测单号', SN, True), f('lot_no', '检验批号', T), f('sample_no', '样本号或刀号', T, True),
        f('round_no', '测量轮次', N, True), f('retest_reason', '复测理由', T),
        f('gauge_no', '量仪编号', T), f('program_version', '测量程序版', T),
        f('items', '测点', SUB, True, children=[
            f('item_name', '特性码或项目', T, True), f('tooth_no', '齿号', T), f('section_pos', '实际截面', N), f('repeat_no', '测次', N),
            f('measured', '原始读数', N), f('conv_factor', '换算倍率', N), f('correction', '修正量', N),
            f('eff_value', '有效数值', N, False, (),
              'IF(ISEMPTY([measured]),0,[measured]*IF(ISEMPTY([conv_factor]),1,[conv_factor])+%s)' % nz('correction')),
            f('lower_limit', '下限', N), f('upper_limit', '上限', N),
            f('item_result', '单项判定', T, False, (),
              'IF(ISEMPTY([measured]),"待补测",IF(AND([eff_value]>=[lower_limit],[eff_value]<=[upper_limit]),"合格","不合格"))'),
            f('fail_flag', '超差计数', N, False, (),
              'IF(ISEMPTY([measured]),0,IF(AND([eff_value]>=[lower_limit],[eff_value]<=[upper_limit]),0,1))'),
            f('missing_flag', '漏测计数', N, False, (), 'IF(ISEMPTY([measured]),1,0)'),
            f('present_flag', '已测计数', N, False, (), 'IF(ISEMPTY([measured]),0,1)'),
            f('evidence', '证据有效性', S, False, ['待核', '有效', '无效', '不适用'])]),
        f('expected_points', '应测位置数', N),
        f('measured_points', '已测位置数', N, False, (), 'SUM([present_flag])'),
        f('missing_positions', '待补位置数', N, False, (), 'IF(ISEMPTY([expected_points]),0,[expected_points]-[measured_points])'),
        *judge_fields(),
        f('sample_result', '样本结论', T, False, (),
          'IF([fail_count]>0,"不合格",IF(OR([missing_count]>0,[missing_positions]>0),"待判","合格"))'),
        f('defects', '缺陷', SUB, False, children=[
            f('defect_serial', '缺陷流水号', T, True), f('defect_ref', '缺陷代码', T), f('defect_position', '位置', T),
            f('defect_level', '等级', S, True, SEV), f('defect_photo', '缺陷图片', IMG),
            f('valid_mark', '有效标记', S, True, ['确认', '待查', '撤销'])]),
        f('raw_file', '原始附件', ATT), f('measurer', '测量人', M, True), f('measure_time', '测量时间', D, True)],
        prt='inspection_report', manual='F37', reports=['按特性统计超差测点数'], alerts=['已提交但仍有待补位置的实测单']),
]))

modules.append(mod('final_qc', '终检与出货', 'core',
    '终检批决定按实物分量放行；出货核准临发再查冻结和随货文件；交付文件（合格证、实测报告、材质/涂层/试切证明）逐份签发、核覆盖（手册 F12、F13、F23）',
    ['ISO 9001:2015 8.6 产品和服务的放行', 'ISO 9001:2015 8.5.4 防护'], [
    form('frm_final_inspection', '终检及批决定', 'flow_form', '完工批报验 → 引用检验批结论 → 按常规入库/指定客户/仅试切/留样/隔离/返工返修/报废分量；未分配量不为零不能结单（手册 F12）', [
        f('final_no', '终检单号', SN, True), f('batch_no', '完工批', T, True), f('material', '产品', T, True),
        f('report_qty', '报验量', N, True), f('lot_no', '检验批号', T),
        f('lot_result', '检验批结论', S, False, ['接收', '拒收', '待判']), f('first_submit', '原始提交', S, True, ['是', '否']),
        f('defect_qty', '不合格数量', N),
        f('allocations', '批准用途分量', SUB, True, children=[
            f('use_type', '批准用途', S, True, ['常规入库', '指定客户', '仅试切', '留样', '隔离', '返工返修', '报废', '试验消耗']),
            f('alloc_qty', '分量', N, True), f('alloc_customer', '限定客户', T), f('concession_ref', '让步许可号', T)]),
        f('allocated_qty', '已分配量', N, False, (), 'SUM([alloc_qty])'),
        f('unallocated_qty', '未分配量', N, False, (), '[report_qty]-[allocated_qty]'),
        f('conclusion', '批决定', S, True, ['放行', '部分放行', '不放行', '待判']),
        f('releaser', '放行人', M, True), f('inspect_date', '决定日期', D, True)],
        approval='two_level', prt='standard_document', manual='F12',
        reports=['成品批一次接收率月度趋势'], alerts=['未分配量不为零的终检单'],
        flow_hint=fh('up', 'approve', '质量工程师 → 质量经理（正式授权放行人）；批准后告知确认：仓库、销售、生产', UNTIL['notify']),
        doc_gen=[gen('frm_outgoing_inspection', 'approved', '批决定为「放行」或「部分放行」且有待发订单', [['batch_no', 'batch_no'], ['material', 'material']],
                     '放行分量进出货核准候选；终检通过不等于可以发运（手册 L025）'),
                 gen('frm_ncr', 'approved', '批决定为「不放行」', [['batch_no', 'batch_no'], ['material', 'material'], ['final_no', 'source_doc']],
                     '不放行批开不合格与围堵单')]),
    form('frm_outgoing_inspection', '包装与出货核准单', 'flow_form', '按箱扫码对订单：包装复核、拟发量、实发量、随货文件齐套、临发再查冻结，存在冻结或核验不一致系统直接给出「不得发运」（手册 F13）', [
        f('oqc_no', '出货核准单号', SN, True), f('customer', '交付客户', T, True), f('ship_batch', '发运批号', T, True),
        f('delivery_type', '交付类别', S, True, ['销售发货', '样刀试交', '补发', '服务返还']),
        f('order_no', '订单号', T), f('batch_no', '成品批号', T), f('material', '产品', T),
        f('lines', '发运行', SUB, True, children=[
            f('box_no', '箱号或单支码', T, True),
            f('pack_check', '包装复核', S, True, ['待核', '符合', '不符合', '批准不适用']),
            f('planned_qty', '拟发量', N, True), f('shipped_qty', '实发量', N),
            f('doc_ready', '随货文件', S, False, ['齐全', '缺件', '不要求'])]),
        f('planned_total', '拟发合计', N, False, (), 'SUM([planned_qty])'),
        f('ship_qty', '实发合计', N, False, (), 'SUM([shipped_qty])'),
        f('latest_check', '最新核验结果', S, True, ['未复核', '一致可执行', '存在阻断', '等待回执']),
        f('hold_check', '冻结核查', S, True, ['无冻结', '存在冻结']),
        f('approve_ship', '发运核准', T, False, (), 'IF(OR([latest_check]<>"一致可执行",[hold_check]="存在冻结"),"不得发运","可发运")'),
        f('ship_date', '发运日期', D, True), f('confirmed_defect_qty', '客户确认不良数', N), f('inspector', '检验员', M, True)],
        approval='owner_then_leader', prt='standard_document', manual='F13',
        reports=['客户确认不良 PPM（按客户、月份）'],
        flow_hint=fh('up', 'approve', '检验员核箱 → 质量经理核准；核准后告知确认：销售、仓库、财务；换箱、补装或新增冻结要重新核准', UNTIL['notify']),
        doc_gen=[gen('frm_delivery_doc', 'approved', '核准后按客户要求逐份签发随货文件', [['oqc_no', 'oqc_no'], ['customer', 'customer'], ['batch_no', 'batch_no'], ['material', 'material']],
                     '合格证、实测报告等每份文件一张交付文件记录，覆盖对象与发运行对应（手册 L026）')]),
    form('frm_delivery_doc', '交付文件记录', 'flow_form', '合格证、符合性声明、实测报告、材质/涂层/试切/修磨证明的签发、重发、更正与撤销；应覆盖位置数与有效位置数不一致不得签发（手册 F23，打印 P02 出厂合格证）', [
        f('doc_no', '报告标识', SN, True), f('customer', '交付客户', T, True), f('oqc_no', '出货核准单号', T),
        f('doc_type', '文件类别', S, True, ['合格证', '符合性声明', '实测报告', '材质证明', '涂层证明', '试切报告', '修磨报告', '其他']),
        f('language', '签发语言', S, False, ['中文', '英文', '中英双语']),
        f('issue_action', '签发动作', S, True, ['首次签发', '原件重发', '更正签发', '撤销']), f('original_doc', '原签发记录', T),
        f('material', '产品名称', T, True), f('spec', '规格型号', T), f('batch_no', '批次号', T), f('quantity', '数量', N),
        f('exec_standard', '执行标准', T), f('conclusion', '检验结论', S, True, ['合格', '让步放行']),
        f('report_scope', '报告口径', S, False, ['逐支', '逐齿', '抽样实测', '获准汇总', '代表样验证', '仅声明']),
        f('expected_positions', '应覆盖位置数', N), f('valid_positions', '有效位置数', N),
        f('coverage_gap', '缺失位置数', N, False, (), 'IF(ISEMPTY([expected_positions]),0,[expected_positions]-%s)' % nz('valid_positions')),
        f('issue_check', '签发核查', T, False, (), 'IF([coverage_gap]>0,"覆盖不足，不得签发","可签发")'),
        f('approver', '批准人', M), f('issue_time', '签发时间', D), f('issued_file', '签发文件', ATT),
        f('receipt', '接收结果', S, False, ['待送达', '已送达', '已签收', '已拒收', '撤回已确认', '无法联系'])],
        approval='two_level', prt='quality_certificate', manual='F23'),
]))

modules.append(mod('nonconformance', '不合格与处置', 'core',
    '异常先登记事实与可疑范围（不合格与围堵单），冻结立即生效，处置按实物分量评审（返工/返修/让步/报废/退货/挑选），让步有额度和期限，返工返修按轮次复验（手册 F15、F16、F17、F39、F52，7.3 分流）',
    ['ISO 9001:2015 8.7 不合格输出的控制', 'IATF 16949 8.7.1 让步放行'], [
    form('frm_ncr', '不合格与围堵单', 'flow_form', '任何岗位都能发起：异常来源、严重度、缺陷事实（产生工序、应检出工序、实际发现工序）、围堵对象（厂内/委外/在途/客户处）和控制结果；去向不明的量单独算（手册 F15）', [
        f('ncr_no', '异常单号', SN, True),
        f('source_stage', '异常来源', S, True, ['来料', '首件', '巡检', '末件', '委外', '终检', '出货', '计量', '客诉', '审核', '过程报警', '其他']),
        f('found_time', '发现时间', D, True), f('severity', '严重度', S, True, SEV),
        f('material', '物料或产品', T), f('batch_no', '批次号', T), f('source_doc', '来源单号', T), f('defect_code', '缺陷代码', T),
        f('defect_facts', '缺陷事实', SUB, True, children=[
            f('defect_category', '缺陷类别', T, True), f('defect_position', '部位', T), f('requirement_gap', '要求及差异', T),
            f('cause_step', '产生工序', T), f('planned_step', '计划检出工序', T), f('found_step', '实际发现工序', T)]),
        f('containment', '围堵对象', SUB, True, children=[
            f('location_type', '位置类型', S, True, ['厂内', '委外', '在途', '客户未用', '客户已用', '待查']),
            f('scope_qty', '范围数量', N, True),
            f('control_result', '控制结果', S, True, ['待确认', '已隔离', '已退回', '外部已控制', '已使用待评估', '有据排除', '去向不明']),
            f('uncontrolled_qty_row', '未受控数量', N, False, (),
              'IF(OR([control_result]="去向不明",[control_result]="待确认"),[scope_qty],0)')]),
        f('nc_qty', '可疑总量', N, False, (), 'SUM([scope_qty])'),
        f('uncontrolled_qty', '未受控量', N, False, (), 'SUM([uncontrolled_qty_row])'),
        f('immediate_action', '风险及即时措施', TA, True), f('reporter', '发现人', M, True)],
        approval='two_level', prt='standard_document', manual='F15',
        reports=['缺陷柏拉图（按缺陷代码）'], alerts=['仍有未受控量的异常单'],
        flow_hint=fh('up', 'approve', '任何岗位发起 → 质量工程师 → 质量经理；严重加质量经理终审，致命或不能排除人身风险时质量经理与厂长联合审查', UNTIL['notify']),
        doc_gen=[gen('frm_quality_hold', 'manual', '登记异常的同时（冻结不等审批）', [['ncr_no', 'trigger_doc'], ['material', 'material'], ['batch_no', 'batch_no']],
                     '围堵对象立刻冻结；冻结按原因独立，即使还没定责（手册 L031）'),
                 gen('frm_nonconformance', 'approved', '质量工程师确认需要评审处置', [['ncr_no', 'ncr_no'], ['material', 'material'], ['batch_no', 'batch_no'], ['nc_qty', 'nc_qty']],
                     '异常单批准后按实物分量建处置单（手册 L032）'),
                 gen('frm_corrective_action', 'approved', '严重度为「严重」「致命」，或同类重复发生、客户指定', [['ncr_no', 'source_nc_no'], ['material', 'material']],
                     '严重、致命、复发或客户指定必须立纠正措施项目（手册 L033）')]),
    form('frm_nonconformance', '不合格品处置', 'flow_form', 'MRB 评审：按处置方式和数量分行（一批可以挑选 60、返工 30、报废 10），未分配量为零才算评完；金额分档决定加签；与 ERP 专家的「不合格品处置」同名同 key（手册 F16）', [
        f('nc_no', '处置单号', SN, True), f('ncr_no', '异常单号', T, True), f('inspection_no', '检验单号', T),
        f('material', '物料', T, True), f('batch_no', '批次号', T), f('nc_qty', '待处置数量', N, True),
        f('report_date', '登记日期', D, True),
        f('defect_category', '缺陷类别', S, True, ['尺寸超差', '形位与跳动超差', '刃口缺陷', '外观缺陷', '涂层缺陷', '材料与硬度', '螺纹与牙型', '标识包装与混料', '性能与寿命']),
        f('responsible_party', '责任方', S, True, ['供应商', '本厂工序', '委外厂', '设计', '客户使用', '待查']),
        f('nc_description', '不合格描述', TA, True), f('cause_analysis', '原因分析', TA), f('review_members', '评审成员', MM),
        f('allocations', '处置分配', SUB, True, children=[
            f('disposition_way', '处置方式', S, True, ['返工', '返修', '让步', '报废', '退货', '挑选']),
            f('alloc_qty', '分配数量', N, True), f('done_qty', '已执行量', N),
            f('remaining_qty', '剩余待执行量', N, False, (), '[alloc_qty]-%s' % nz('done_qty'))]),
        f('allocated_total', '已分配量', N, False, (), 'SUM([alloc_qty])'),
        f('unallocated_qty', '未分配量', N, False, (), '[nc_qty]-[allocated_total]'),
        f('disposition', '主要处置方式', S, True, ['返工', '返修', '让步', '报废', '退货', '挑选']),
        f('disposition_note', '处置意见', TA), f('est_cost', '预计费用', N),
        f('cost_tier', '金额档', T, False, (),
          'IF(ISEMPTY([est_cost]),"无费用",IF([est_cost]<1000,"按基础审批",IF([est_cost]<10000,"加财务和质量经理会签","财务和质量经理会签后厂长终批")))'),
        f('approver', '批准人', M),
        f('recheck_result', '验收结论', S, False, ['符合原要求', '按许可接收', '不符合', '无法判定', '无实物复验']),
        f('nc_status', '处置状态', S, True, ['评审中', '处置中', '复验中', '已关闭'])],
        approval='two_level', prt='nc_disposition_sheet', manual='F16',
        reports=['按处置方式统计数量'], alerts=['登记超过 3 天仍未关闭的处置单'],
        flow_hint=fh('peer', 'approve', '技术工艺 ＋ 质量工程师并签 → 质量经理；1,000 元以上加财务会签，10,000 元以上厂长终批', UNTIL['peer']),
        doc_gen=[gen('frm_rework', 'approved', '处置分配里有「返工」或「返修」', [['nc_no', 'nc_no'], ['material', 'material'], ['batch_no', 'batch_no']],
                     '返工、返修按受控路线另开执行单，按轮次复验（手册 L034、L035）'),
                 gen('frm_concession', 'approved', '处置分配里有「让步」', [['nc_no', 'nc_no'], ['material', 'material'], ['batch_no', 'batch_no']],
                     '让步要另批限定客户、用途、数量和期限的许可，有许可仍要检其他特性（手册 L036）'),
                 gen('frm_scrap_writeoff', 'approved', '处置分配里有「报废」或「退货」', [['nc_no', 'nc_no']],
                     '报废、退供要实物见证和账务核销，仅批准未执行不减账（手册 L037、L038）')]),
    form('frm_concession', '偏离与让步许可', 'flow_form', '事前偏离与事后让步：限客户、用途、数量和期限；额度流水按预占、核销、释放、冲回记账，剩余额度为零或过期就不能再用；不改写原判（手册 F17）', [
        f('concession_no', '许可编号', SN, True), f('permit_type', '许可类别', S, True, ['偏离', '让步']),
        f('nc_no', '处置单号', T), f('material', '产品', T, True), f('batch_no', '批次号', T),
        f('deviation', '偏差及原因', TA, True), f('usage_limit', '用途及限制', TA, True), f('risk_measures', '风险与补偿措施', TA),
        f('effective_time', '生效时间', D, True), f('expire_time', '失效时间', D, True),
        f('customer_approval', '客户批准要求', S, True, ['必须', '不适用']), f('customer_doc', '客户书面确认', ATT),
        f('quota_unit', '额度单位', S, True, ['支', '片', '件', '批']), f('quota_total', '许可总量', N, True),
        f('ledger', '额度流水', SUB, False, children=[
            f('quota_action', '额度动作', S, True, ['预占', '核销', '释放预占', '冲回核销']), f('action_qty', '动作数量', N, True),
            f('ledger_source', '来源单号', T), f('action_time', '执行时间', D),
            f('reserve_delta', '预占变动', N, False, (), 'IF([quota_action]="预占",[action_qty],IF(OR([quota_action]="核销",[quota_action]="释放预占"),0-[action_qty],0))'),
            f('used_delta', '已用变动', N, False, (), 'IF([quota_action]="核销",[action_qty],IF([quota_action]="冲回核销",0-[action_qty],0))')]),
        f('reserved_balance', '预占余额', N, False, (), 'SUM([reserve_delta])'),
        f('used_quota', '已用额度', N, False, (), 'SUM([used_delta])'),
        f('remaining_quota', '剩余额度', N, False, (), '[quota_total]-[reserved_balance]-[used_quota]'),
        f('status', '状态', S, True, ['待批准', '有效', '已用完', '已失效', '已撤销'])],
        approval='two_level', prt='standard_document', manual='F17', alerts=['7 天内失效或剩余额度为零的许可'],
        flow_hint=fh('peer', 'approve', '技术工艺 ＋ 质量工程师并签 → 质量经理；客户指定、改变规格或客户财产时先取得客户书面确认再执行', UNTIL['peer'])),
    form('frm_quality_hold', '冻结与解除执行单', 'flow_form', '冻结立即生效（不等审批），逐对象、逐地点收回执；解除另立单，只解本原因，同一实物还有别的冻结仍保持受限（手册 F39）', [
        f('hold_no', '冻结单号', SN, True), f('hold_action', '执行动作', S, True, ['冻结', '解除']),
        f('control_reason', '控制原因', S, True, ['检验异常', '计量失准', '客户投诉', '追溯缺失', '外协风险', '审核发现', '其他']),
        f('fact_basis', '事实依据', TA, True), f('trigger_doc', '原始触发单号', T), f('hold_time', '控制时点', D, True),
        f('material', '物料或产品', T), f('batch_no', '批次号', T),
        f('objects', '分对象限制', SUB, True, children=[
            f('object_ref', '受限实物或批', T, True), f('hold_unit', '单位', S, False, ['支', '片', '盒', '箱', '批']),
            f('hold_qty', '本次数量', N, True), f('restrict_actions', '限制动作', T), f('current_location', '当前地点', T),
            f('keeper', '实物责任人', T), f('receipt_deadline', '回执期限', D)]),
        f('hold_total', '受限合计', N, False, (), 'SUM([hold_qty])'),
        f('receipts', '现场回执', SUB, False, children=[
            f('receipt_type', '回执种类', S, True, ['系统限制', '实物隔离', '外部确认', '在途拦截', '解除执行', '差异复核']),
            f('receipt_by', '执行人', T), f('receipt_time', '回执时间', D), f('confirm_qty', '确认数量', N),
            f('receipt_result', '回执结果', S, True, ['待确认', '成功', '部分完成', '失败', '无法定位']), f('receipt_photo', '现场证据', IMG),
            f('receipt_open', '未完成计数', N, False, (), 'IF([receipt_result]="成功",0,1)')]),
        f('open_receipts', '未完成回执数', N, False, (), 'SUM([receipt_open])'),
        f('release_basis', '解除依据', TA), f('hold_status', '状态', S, True, ['限制生效', '待回执', '已核实', '已解除'])],
        approval='two_level', prt='standard_document', manual='F39',
        reports=['按控制原因统计冻结数量'], alerts=['冻结超过 7 天仍未解除的批次'],
        flow_hint=fh('down', 'notify', '质量（或检验、仓库、计量）发起即生效 → 告知确认：仓库、生产、销售、采购、检验逐地点回执；解除另立单，质量经理批准后才生效', UNTIL['notify'])),
    form('frm_rework', '返工返修执行单', 'flow_form', '按处置行下发：受控路线、最大允许次数，投入子表系统算本次轮次并拦超上限；交回子表记复验结果，未交回数不能为负（手册 F52）', [
        f('rework_no', '返处单号', SN, True), f('nc_no', '处置单号', T, True), f('job_type', '作业类型', S, True, ['返工', '返修']),
        f('material', '产品', T), f('batch_no', '原批次', T), f('route', '受控路线', TA, True), f('max_times', '最大允许次数', N, True),
        f('inputs', '返处投入', SUB, True, children=[
            f('input_ref', '投入实物', T, True), f('input_qty', '投入数量', N, True), f('past_rounds', '已执行次数', N),
            f('this_round', '本次轮次', N, False, (), 'IF(ISEMPTY([past_rounds]),1,[past_rounds]+1)'),
            f('round_check', '轮次核查', T, False, (), 'IF([this_round]>[max_times],"超上限，禁止投入","允许")'),
            f('remaining_stock', '实测剩余余量', N)]),
        f('input_total', '投料数', N, False, (), 'SUM([input_qty])'),
        f('returns', '交回与复验', SUB, False, children=[
            f('return_ref', '交回实物', T, True), f('return_qty', '交回数量', N, True), f('recheck_lot', '复验批号', T),
            f('exec_result', '执行结果', S, True, ['待复验', '满足原要求', '符合返修约定', '复验失败', '无法继续'])]),
        f('return_total', '已交回数', N, False, (), 'SUM([return_qty])'),
        f('open_qty', '未交回数', N, False, (), '[input_total]-[return_total]'),
        f('owner', '执行负责人', M, True), f('plan_finish', '计划完成', D)],
        approval='owner_then_leader', prt='standard_document', manual='F52',
        flow_hint=fh('down', 'handle', '质量按处置行下发 → 生产按受控路线执行（执行负责人）→ 检验复验交回；复验失败回处置单再评', UNTIL['handle'])),
]))

modules.append(mod('capa', '8D 与纠正措施', 'core',
    '8D、纠正措施、预防改进一张单：原因假设逐条验证、措施逐条下发执行、有效性按最少观察量验证，未达观察量不得关闭（手册 F19，打印 P05）',
    ['ISO 9001:2015 10.2 不合格和纠正措施', 'IATF 16949 10.2.3 问题解决'], [
    form('frm_corrective_action', '纠正预防措施', 'flow_form', '项目类型 8D/纠正措施/预防改进；D1~D8 的长文写在主表供 8D 报告打印，原因、措施、有效性验证放三张子表；与 ERP 专家的「纠正预防措施」同名同 key（手册 F19）', [
        f('capa_no', '措施单号', SN, True), f('project_type', '项目类型', S, True, ['8D', '纠正措施', '预防改进']),
        f('source_nc_no', '来源单号', T), f('customer', '客户', T), f('material', '产品', T),
        f('d1_team', '小组成员', T, True), f('d2_problem', '问题与范围', TA, True), f('d3_containment', '临时围堵措施', TA),
        f('root_cause', '根本原因（发生与流出）', TA), f('corrective_action', '永久纠正措施', TA), f('d6_validation', '实施与验证', TA),
        f('preventive_action', '预防再发与横向展开', TA), f('d8_closure', '关闭与经验', TA),
        f('causes', '原因及验证', SUB, False, children=[
            f('cause_type', '原因类别', S, True, ['发生原因', '流出原因', '系统原因', '潜在风险']), f('hypothesis', '原因假设', T, True),
            f('verify_method', '验证方法', T), f('cause_verdict', '查证结论', S, True, ['已证实', '已排除', '证据不足', '待验证'])]),
        f('actions', '措施及横向排查', SUB, False, children=[
            f('action_nature', '措施性质', S, True, ['临时纠正', '永久纠正', '风险预防', '横向排查']), f('action_plan', '实施范围及方案', T, True),
            f('executor', '执行人', T), f('action_due', '计划完成', D), f('action_done', '完成情况', S, False, ['未完成', '已完成'])]),
        f('effectiveness', '有效性验证', SUB, False, children=[
            f('criteria', '目标与判据', T, True), f('min_obs', '最少观察量', N), f('actual_obs', '实际有效量', N),
            f('obs_check', '观察量核查', T, False, (), 'IF(ISEMPTY([actual_obs]),"待验证",IF([actual_obs]<%s,"样本不足","可判定"))' % nz('min_obs')),
            f('eff_verdict', '验证结论', S, False, ['待验证', '样本不足', '有效', '无效'])]),
        f('owner', '责任人', M, True), f('due_date', '完成期限', D, True),
        f('verify_result', '有效性结论', S, False, ['待验证', '有效', '无效']),
        f('capa_status', '状态', S, True, ['已立项', '围堵中', '分析中', '实施中', '验证中', '已关闭'])],
        approval='two_level', prt='eight_d_report', manual='F19',
        reports=['按来源统计纠正措施关闭率'], alerts=['超过完成期限仍未关闭的措施'],
        flow_hint=fh('up', 'approve', '质量工程师立项 → 质量经理批准；措施按子表逐条向下发起给执行人办理，验证人收口；告知确认：体系、销售、生产', UNTIL['handle']),
        doc_gen=[gen('frm_engineering_change', 'approved', '已验证的永久措施涉及图纸、工艺、程序或检验计划变更', [['capa_no', 'source_doc'], ['material', 'material']],
                     '只把已批准的措施转成工程变更，变更再去改控制计划和检验标准（手册 L047）'),
                 gen('frm_qualification', 'approved', '措施要求培训或资格更新', [['capa_no', 'source_doc']], '措施落到人：安排培训考核（手册 L047）')]),
]))

modules.append(mod('customer_quality', '客诉与退回', 'core',
    '客诉受理即计时，缺批号也受理；涉诉交付、失效模式、工况、退回接收在一张单上，技术结论区分产品原因与应用因素（手册 F18）',
    ['ISO 9001:2015 9.1.2 顾客满意', 'IATF 16949 10.2.6 顾客投诉和使用现场失效试验分析'], [
    form('frm_customer_complaint', '客诉与退回单', 'flow_form', '客户原述、严重度、首次和最终回复期限；涉诉明细按崩刃/断刀/断锥/脱焊/寿命不足/成孔超差/螺纹异常等失效模式记；退回实物隔离，不回可售库存（手册 F18）', [
        f('complaint_no', '客诉编号', SN, True), f('customer', '投诉客户', T, True), f('customer_case_no', '客户案件号', T),
        f('customer_statement', '客户原述', TA, True), f('received_time', '受理时间', D, True), f('severity', '严重度', S, False, SEV),
        f('first_reply_deadline', '首次回复期限', D), f('final_reply_deadline', '最终回复期限', D),
        f('involved', '涉及交付与工况', SUB, True, children=[
            f('orig_ship', '原发运批号', T), f('lot_ref', '涉诉批号或刀号', T), f('reported_qty', '报告数量', N),
            f('confirmed_qty', '确认不良数', N),
            f('failure_mode', '失效模式', S, True, ['崩刃', '断刀', '断锥', '脱焊', '寿命不足', '成孔超差', '螺纹异常', '表面异常', '混料错标', '其他']),
            f('machining_condition', '工件与加工条件', T), f('evidence_photo', '箱照或现场照片', IMG)]),
        f('reported_total', '报告数量合计', N, False, (), 'SUM([reported_qty])'),
        f('confirmed_total', '确认不良合计', N, False, (), 'SUM([confirmed_qty])'),
        f('returns', '退回与接收', SUB, False, children=[
            f('rma_ref', '退货授权号', T), f('expected_qty', '预计数量', N), f('return_received', '实收数量', N),
            f('broken_pieces', '断片数', N), f('quarantine_location', '隔离库位', T)]),
        f('tech_conclusion', '技术结论', S, False, ['产品原因', '应用因素', '共同因素', '未复现', '证据不足', '其他']),
        f('customer_feedback', '客户反馈', S, False, ['待回复', '接受', '部分接受', '复议', '无回复']),
        f('status', '状态', S, True, ['待响应', '已受理', '围堵中', '调查中', '待回复', '待验证', '已关闭']),
        f('owner', '质量负责人', M, True)],
        approval='two_level', prt='standard_document', manual='F18',
        reports=['按失效模式统计客诉'], alerts=['受理满 1 天仍待响应的客诉'],
        flow_hint=fh('up', 'approve', '质量工程师 → 质量经理 → 销售确认对外回复；受理后告知确认：生产、技术、仓库', UNTIL['notify']),
        doc_gen=[gen('frm_ncr', 'approved', '受理后需要内部调查和围堵', [['complaint_no', 'source_doc']], '客诉进内部异常单查范围、冻结在库同批（手册 L044）'),
                 gen('frm_corrective_action', 'approved', '技术结论为「产品原因」或「共同因素」', [['complaint_no', 'source_nc_no'], ['customer', 'customer']],
                     '产品原因的客诉开 8D，客户编号带过去（手册 L046）')]),
]))

modules.append(mod('measurement', '计量管理', 'core',
    '计量设备按通道管量程、分辨力和到期；校准、期间核查、失准调查一张单，失准要往前追最后可信点以后测过的批（手册 F14、F41）',
    ['ISO 9001:2015 7.1.5 监视和测量资源', 'ISO 10012 测量管理体系'], [
    form('frm_gauge', '计量设备卡', 'form', '刀具测量机、影像仪、显微镜、轮廓仪、跳动仪、粗糙度仪、量规、标准器：通道量程、校准周期，下次到期日系统算（手册 F14）', [
        f('gauge_no', '计量编号', T, True), f('gauge_name', '名称', T, True),
        f('instrument_type', '仪器类别', S, True, ['刀具测量机', '影像仪', '显微镜', '轮廓仪', '测长仪', '跳动仪', '粗糙度仪', '量规', '标准器', '硬度计', '涂层测厚仪', '其他']),
        f('model_spec', '型号规格', T), f('location', '使用部门或位置', T), f('keeper', '保管人', M),
        f('last_cal_date', '上次校准日期', D, True), f('cal_cycle_days', '校准周期（天）', N, True),
        f('next_cal_date', '下次到期日期', D, False, (), 'DATEDELTA([last_cal_date],[cal_cycle_days])'),
        f('channels', '测量通道', SUB, False, children=[
            f('channel_no', '通道', T, True), f('range_low', '量程下限', N), f('range_high', '量程上限', N),
            f('resolution', '分辨力', N), f('max_error', '最大允许误差', N)]),
        f('status', '使用限制', S, True, ['待确认', '可用', '限用', '停用', '封存', '报废'])],
        prt='detail_label', manual='F14', reports=['按仪器类别统计设备数'], alerts=['30 天内到期或已过期的可用、限用设备']),
    form('frm_calibration', '量具校准核查与失准调查', 'flow_form', '检定、校准、期间核查、维修后确认、失准调查：核查点误差系统算、超差自动标出；失准影响子表列受影响检验批和处置（手册 F41）', [
        f('cal_no', '记录编号', SN, True), f('gauge_no', '计量编号', T, True),
        f('cal_type', '类别', S, True, ['检定', '校准', '期间核查', '维修后确认', '失准调查']),
        f('agency', '校准机构', T), f('cert_no', '证书号', T), f('report', '证书或原始数据', ATT),
        f('last_trusted_time', '前次可信时刻', D),
        f('points', '核查点', SUB, True, children=[
            f('channel_ref', '通道', T), f('std_value', '标准值', N, True), f('before_reading', '调整前示值', N, True),
            f('after_reading', '调整后示值', N),
            f('error', '误差', N, False, (), '[before_reading]-[std_value]'), f('allowed_error', '允许误差', N),
            f('point_result', '确认结果', T, False, (),
              'IF(ISEMPTY([allowed_error]),"待判",IF(ABS([before_reading]-[std_value])<=[allowed_error],"符合","超差"))'),
            f('out_flag', '超差计数', N, False, (), 'IF(ISEMPTY([allowed_error]),0,IF(ABS([before_reading]-[std_value])<=[allowed_error],0,1))')]),
        f('out_points', '超差点数', N, False, (), 'SUM([out_flag])'),
        f('impact', '失准影响', SUB, False, children=[
            f('affected_lot', '受影响检验批', T, True), f('affected_qty', '数量', N),
            f('impact_action', '处置', S, False, ['复测', '冻结', '通知客户', '有据排除'])]),
        f('use_decision', '使用决定', S, True, ['待确认', '可用', '限用', '停用']),
        # F5（HK5 H8）：校准周期和计量设备卡同一个单位（天），选了计量编号带过来；下次计划按天推
        f('cal_date', '校准日期', D, True), f('cal_cycle_days', '校准周期（天）', N),
        f('next_plan', '下次计划', D, False, (), 'DATEDELTA([cal_date],[cal_cycle_days])')],
        approval='owner_then_leader', prt='standard_document', manual='F41',
        reports=['校准合格率与超差点统计'],
        flow_hint=fh('up', 'approve', '计量员 → 质量工程师；超差时告知确认：检验、生产、仓库（到期禁用，反查覆盖批）', UNTIL['notify']),
        doc_gen=[gen('frm_quality_hold', 'approved', '超差点数大于 0 且影响已放行的批', [['cal_no', 'trigger_doc']],
                     '失准往前追：冻结最后可信点以后测量放行的批，已发货另开客户风险沟通（手册 L079）')]),
]))

# ═════════════════════════ recommended ═════════════════════════
modules.append(mod('traceability', '批次与序列追溯', 'recommended',
    '工单与实物批、盘格、单支身份；实物流转按来源/去向/损耗守恒核对；样品和留样单独记在管余量；报工与设置变更触发重做首件，设备点检越界触发异常（手册 F11、F32、F33、F34、F40）。批次档案、追溯关系与 ERP 专家同名同 key',
    ['ISO 9001:2015 8.5.2 标识和可追溯性', 'IATF 16949 8.5.2.1'], [
    form('frm_batch', '批次档案', 'form', '工单与实物批档案：来源（订单/备库/试制/修磨/返工）、材料批、身份级别（批/盘格/单支），实物子批放子表（手册 F32）', [
        f('batch_no', '批次号', T, True), f('work_order', '生产工单号', T),
        f('source', '来源', S, True, ['订单', '备库', '试制', '修磨', '补产', '返工', '返修']),
        f('material', '产品', T, True), f('raw_batch', '材料批', T), f('grade_no', '材料牌号', T), f('production_date', '计划开工', D),
        f('quantity', '计划量', N, True), f('consumed_qty', '实际消耗', N),
        f('remaining_qty', '剩余量', N, False, (), '[quantity]-%s' % nz('consumed_qty')),
        f('identity_level', '身份级别', S, True, ['批', '盘格', '单支']),
        f('sub_lots', '实物子批', SUB, False, children=[
            f('sub_lot_no', '子批号', T, True), f('tray_no', '盘号', T), f('slot_no', '格位', T),
            f('init_qty', '初始数量', N, True), f('service_round', '服务轮次', N)]),
        f('quality_status', '质量状态', S, True, ['待检', '合格', '不合格', '冻结', '让步'])],
        prt='finished_label', manual='F32', reports=['按产品统计在制批数']),
    form('frm_trace_link', '追溯关系', 'form', '实物流转与包装追溯：每次收货、投料、加工、拆分、合并、外发、回厂、装箱、报废记一条，对象明细分来源/去向/损耗，系统算守恒差额（手册 F40）', [
        f('link_no', '事件号', SN, True),
        f('event_type', '动作', S, True, ['收货', '投料', '退料', '加工', '拆分', '合并', '移库', '外发', '回厂', '取样', '归还', '装箱', '拆箱', '交接', '报废', '退供', '冲正']),
        f('input_batch', '来源批次', T), f('output_batch', '去向批次', T), f('related_doc_no', '关联单号', T),
        f('objects', '对象明细', SUB, True, children=[
            f('direction', '方向', S, True, ['来源', '去向', '损耗', '外部流入', '外部流出']), f('object_ref', '实物', T, True),
            f('object_qty', '数量', N, True), f('box_code', '容器或箱码', T),
            f('in_qty', '输入量', N, False, (), 'IF(OR([direction]="来源",[direction]="外部流入"),[object_qty],0)'),
            f('out_qty', '输出量', N, False, (), 'IF(OR([direction]="去向",[direction]="外部流出"),[object_qty],0)'),
            f('loss_qty', '损耗量', N, False, (), 'IF([direction]="损耗",[object_qty],0)')]),
        f('quantity', '输入合计', N, False, (), 'SUM([in_qty])'),
        f('output_total', '输出合计', N, False, (), 'SUM([out_qty])'),
        f('loss_total', '损耗合计', N, False, (), 'SUM([loss_qty])'),
        f('balance_diff', '守恒差额', N, False, (), '[quantity]-[output_total]-[loss_total]'),
        f('unit', '单位', S, True, ['支', '片', '件', '盒', '箱', '千克']),
        f('event_time', '发生时间', D, True), f('operator', '交接人', M),
        f('account_check', '账实确认', S, False, ['未核', '一致', '差异'])],
        manual='F40', alerts=['守恒差额不为零的流转事件']),
    form('frm_retained_sample', '样品流转与留样卡', 'flow_form', '检验样、试切样、留样、见证片、试棒：取样、送检、借出、归还、消耗、报废逐条登记，系统算在管余量（手册 F11）', [
        f('sample_card_no', '样品卡号', SN, True),
        f('sample_type', '样品类型', S, True, ['检验样', '试切样', '留样', '见证片', '试棒']),
        f('purpose', '用途', MS, True, ['检验', '试切', '客户确认', '留样', '外检']),
        f('batch_no', '来源批次', T, True), f('original_qty', '原始取样量', N, True),
        f('actions', '流转动作', SUB, False, children=[
            f('sample_action', '动作', S, True, ['取样', '送检', '借出', '归还', '消耗', '报废']), f('sample_qty', '数量', N, True),
            f('sample_time', '时间', D), f('handler', '经手人', T),
            f('leave_qty', '离管数量', N, False, (), 'IF(OR([sample_action]="归还",[sample_action]="消耗",[sample_action]="报废"),[sample_qty],0)')]),
        f('left_total', '已离管数量', N, False, (), 'SUM([leave_qty])'),
        f('in_custody', '在管余量', N, False, (), '[original_qty]-[left_total]'),
        f('expire_date', '留样到期日', D), f('location', '存放位置', T), f('keeper', '保管人', M, True)],
        approval='owner_then_leader', manual='F11', alerts=['30 天内到期的留样'],
        flow_hint=fh('up', 'approve', '计量或实验室人员 → 质量工程师', UNTIL['notify'])),
    form('frm_process_report', '工序报工与设置变更', 'form', '人工报工或定时导入：准备、换装、修整、补偿、报工、停机、复机逐事件记，系统算生产数和设置变化次数，有变化就提示重做首件（手册 F33；实时计数、计数器归零由 MES 负责）', [
        f('report_no', '报工单号', SN, True), f('batch_no', '工单批', T, True), f('process_step', '工序', T, True),
        f('machine', '机台', T, True), f('shift', '班次', S, False, ['白班', '中班', '夜班']), f('setup_no', '设置号', T),
        f('program_version', '程序版', T),
        f('events', '加工事件', SUB, True, children=[
            f('event', '事件', S, True, ['准备', '换装', '修整', '补偿', '报工', '停机', '复机', '归零', '结批', '交班']),
            f('event_time', '事件时刻', D), f('usage', '加工用途', S, False, ['调机', '试制', '正常', '返工', '返修']),
            f('seq_from', '生产序始', N), f('seq_to', '生产序止', N), f('actual_qty', '实际数量', N), f('change_note', '变化内容', T),
            f('report_qty', '报工数量', N, False, (), 'IF([event]="报工",%s,0)' % nz('actual_qty')),
            f('setup_flag', '设置变化计数', N, False, (), 'IF(OR([event]="换装",[event]="修整",[event]="补偿",[event]="复机"),1,0)')]),
        f('produced_qty', '生产数', N, False, (), 'SUM([report_qty])'),
        f('setup_changes', '设置变化次数', N, False, (), 'SUM([setup_flag])'),
        f('first_article_needed', '首件提示', T, False, (), 'IF([setup_changes]>0,"设置有变化，原首件许可终止，需重做首件","无需重做首件")'),
        f('operator', '操作者', M, True)],
        manual='F33',
        doc_gen=[gen('frm_first_article', 'manual', '设置变化次数大于 0', [['batch_no', 'batch_no'], ['process_step', 'process_step'], ['machine', 'machine'], ['setup_no', 'setup_no']],
                     '换装、修整、补偿、复机后原首件许可终止，从报工带出工单、工序和机台建首件（手册 L066）')]),
    form('frm_equipment_check', '工艺条件与设备点检', 'form', '砂轮、冷却温度、过滤、浓度、夹持、振动、环境：数值按上下限判、属性按正常异常判，越界项数大于 0 就要召集复核并追查上次可信点以后的产品（手册 F34）', [
        f('check_no', '点检单号', SN, True), f('machine', '设备', T, True), f('process_step', '工序', T),
        f('last_trusted_time', '上次可信点', D),
        f('observations', '条件观测', SUB, True, children=[
            f('check_item', '项目', S, True, ['砂轮', '冷却温度', '过滤', '浓度', '夹持', '振动', '环境', '其他']),
            f('obs_lower', '下限', N), f('obs_upper', '上限', N), f('obs_value', '实值', N),
            f('attr_result', '属性结果', S, False, ['正常', '异常', '未定']),
            f('obs_result', '结论', T, False, (),
              'IF(ISEMPTY([obs_value]),IF([attr_result]="正常","符合",IF([attr_result]="异常","越界","待核")),IF(AND([obs_value]>=[obs_lower],[obs_value]<=[obs_upper]),"符合","越界"))'),
            f('obs_out', '越界计数', N, False, (),
              'IF(ISEMPTY([obs_value]),IF([attr_result]="异常",1,0),IF(AND([obs_value]>=[obs_lower],[obs_value]<=[obs_upper]),0,1))')]),
        f('out_count', '越界项数', N, False, (), 'SUM([obs_out])'),
        f('checker', '点检人', M, True), f('check_time', '点检时间', D, True)],
        manual='F34',
        doc_gen=[gen('frm_ncr', 'manual', '越界项数大于 0', [['check_no', 'source_doc']], '条件越界即限制，召集现场复核后再缩小范围（手册 L069）')]),
]))

modules.append(mod('supplier_quality', '供应商质量', 'recommended',
    '供方按地点、供应类别和用途批准（仅送样/限量试用/常规供应），试用额度扣减；绩效按首次接收、准时、资料、整改四项加权；问题批发纠正措施请求分节点催回复（手册 F06、F45、F46）',
    ['ISO 9001:2015 8.4', 'IATF 16949 8.4.2.4 供应商监视'], [
    form('frm_supplier_approval', '供方批准卡', 'flow_form', '准入原因、评价方式，批准范围子表按供应类别给批准用途和试用额度，系统算剩余试用量（手册 F06）', [
        f('approval_no', '批准卡号', SN, True), f('supplier', '供应商', T, True), f('process_site', '实际加工地点', T, True),
        f('admission_reason', '准入原因', S, True, ['首次导入', '新增范围', '周期复评', '变更复评', '恢复供货']),
        f('eval_methods', '评价方式', MS, True, ['资料审查', '样品验证', '现场审核', '首批验证', '历史绩效']),
        f('scopes', '批准范围', SUB, True, children=[
            f('supply_type', '供应类别', S, True, ['棒料毛坯', '热处理', '涂层', '刃口处理', '磨削修磨', '检测校准', '成品', '辅材包材', '其他']),
            f('approved_use', '批准用途', S, True, ['仅送样', '限量试用', '常规供应', '不批准']),
            f('trial_total', '试用总量', N), f('trial_reserved', '已预占', N), f('trial_consumed', '已消耗', N),
            f('trial_left', '剩余试用量', N, False, (), '%s-%s-%s' % (nz('trial_total'), nz('trial_reserved'), nz('trial_consumed')))]),
        f('valid_until', '有效期至', D), f('conclusion', '批准结论', S, True, ['批准', '有条件批准', '不批准'])],
        approval='two_level', prt='standard_document', manual='F06', alerts=['30 天内到期需复评的批准范围'],
        flow_hint=fh('peer', 'approve', '供方质量工程师 ＋ 技术工艺评价 → 质量经理批准；生效后告知确认：仓库、生产', UNTIL['peer'])),
    form('frm_supplier_evaluation', '供应商评价', 'form', '按评价期统计首次接收率、准时交付率、资料完整率、整改履约率，加权 45/25/15/15 得综合分和建议等级、拟定动作；与 ERP 专家的「供应商评价」同名同 key（手册 F45）', [
        f('eval_no', '评价编号', T, True), f('supplier', '供应商', T, True), f('eval_period', '评价期', T, True),
        f('valid_lots', '有效原始批数', N),
        f('first_accept_rate', '首次接收率', N, True), f('on_time_rate', '准时交付率', N, True),
        f('doc_complete_rate', '资料完整率', N), f('rectify_rate', '整改履约率', N),
        f('total_score', '综合得分', N, False, (),
          'ROUND([first_accept_rate]*0.45+[on_time_rate]*0.25+%s*0.15+%s*0.15,1)' % (nz('doc_complete_rate'), nz('rectify_rate'))),
        f('grade_suggest', '建议等级', T, False, (),
          'IF([total_score]>=90,"A 优选",IF([total_score]>=80,"B 合格",IF([total_score]>=70,"C 观察","D 暂停或退出")))'),
        f('grade', '评定等级', S, True, ['A 优选', 'B 合格', 'C 观察', 'D 暂停或退出']),
        f('action', '拟定动作', S, True, ['常规', '观察', '加严', '暂停', '限制复供', '全面复供', '退出']),
        f('evaluator', '评价人', M, True)],
        manual='F45', reports=['供应商评分排名']),
    form('frm_scar', '供方纠正措施请求', 'flow_form', '协查或正式纠正措施：对外问题描述、整改节点（确认收悉/临时围堵/原因分析/永久措施/验证资料/最终回复）逐个约期审查，复供前验证通过才能恢复（手册 F46）', [
        f('scar_no', '请求编号', SN, True), f('request_nature', '请求性质', S, True, ['协查', '正式纠正措施']),
        f('supplier', '供应商', T, True), f('process_site', '实际加工地点', T), f('ncr_no', '来源异常单号', T),
        f('severity', '严重度', S, True, SEV), f('problem_desc', '对外问题描述', TA, True),
        f('nodes', '整改节点与回复', SUB, True, children=[
            f('node_type', '节点类型', S, True, ['确认收悉', '临时围堵', '原因分析', '永久措施', '验证资料', '最终回复']),
            f('node_deadline', '约定期限', D), f('submit_time', '提交时间', D), f('reply_file', '供方回复', ATT),
            f('review_decision', '审查决定', S, True, ['待审查', '接受', '退回', '补证'])]),
        f('verifications', '复供前验证', SUB, False, children=[
            f('verify_condition', '验证条件', T, True), f('verify_lot', '验证批', T),
            f('verify_result', '验证结论', S, True, ['待验证', '样本不足', '通过', '不通过'])]),
        f('status', '状态', S, True, ['已发起', '待回复', '验证中', '待批准', '已关闭'])],
        approval='two_level', prt='standard_document', manual='F46', alerts=['节点超过约定期限仍未回复的请求'],
        flow_hint=fh('peer', 'handle', '质量向供方发起 → 供方按节点回复（附件或邮件导入）→ 供方质量工程师审查 → 质量经理批准复供', UNTIL['handle'])),
]))

modules.append(mod('spc_msa', '测量系统与过程监控', 'recommended',
    'MSA 按研究类型记 EV、AV、PV，系统算 GRR、%GRR 和 ndc；过程监控记控制限和统计量，系统判越限、算 Cpk。控制图和判异规则由外部统计工具算好后导入，平台不做实时 SPC（手册 F42、F43、10.2）',
    ['IATF 16949 7.1.5.1.1 测量系统分析', 'AIAG MSA 第 4 版', 'AIAG SPC 第 2 版'], [
    form('frm_msa_study', '测量系统分析', 'flow_form', '交叉/嵌套 GRR、属性一致性、偏倚、线性、稳定性：GRR = √(EV²+AV²)，%GRR = 6·GRR ÷ 公差，ndc = 1.41·PV ÷ GRR（手册 F42）', [
        f('msa_no', '研究编号', SN, True), f('feature_code', '特性', T, True), f('gauge_no', '计量编号', T),
        f('study_type', '研究类型', S, True, ['交叉GRR', '嵌套GRR', '属性一致性', '偏倚', '线性', '稳定性']),
        f('ev', '重复性EV', N), f('av', '再现性AV', N), f('pv', '零件变差PV', N), f('tolerance', '公差', N),
        f('grr', 'GRR', N, False, (), 'ROUND(SQRT([ev]*[ev]+[av]*[av]),4)'),
        f('grr_pct', '%GRR（公差）', N, False, (), 'IF(%s>0,ROUND([grr]*6/[tolerance]*100,2),0)' % nz('tolerance')),
        f('ndc', '可区分类别数ndc', N, False, (), 'IF([grr]>0,ROUND(1.41*[pv]/[grr],1),0)'),
        f('conclusion', '批准结论', S, True, ['待评审', '适用', '限用', '不适用']), f('limit_note', '限用条件', T),
        f('report', '研究报告', ATT), f('analyst', '分析人', M, True)],
        approval='owner_then_leader', prt='standard_document', manual='F42', alerts=['%GRR 大于 30% 仍在用的测量系统'],
        flow_hint=fh('up', 'approve', '计量员 → 质量经理；告知确认：检验、技术工艺', UNTIL['notify'])),
    form('frm_spc_monitor', '过程监控与SPC报警', 'form', '特性、图类型、控制限按批次或班次录入或导入统计量，系统判越限；均值、标准差、规格限给出时系统算 Cpk；报警只启动调查，不重判产品（手册 F43）', [
        f('spc_no', '监控编号', SN, True), f('feature_code', '特性', T, True), f('material', '产品', T), f('process_step', '工序', T),
        f('chart_type', '图类型', S, True, ['I-MR', 'Xbar-R', 'Xbar-S', 'p', 'np', 'c', 'u', '其他']),
        f('record_date', '记录日期', D, True), f('baseline_note', '基线说明', T),
        f('points', '监控点', SUB, True, children=[
            f('group_no', '组号', T, True), f('point_time', '时点', D), f('statistic', '统计量', N, True),
            f('center_line', '中心线', N), f('ucl', '上控制限', N), f('lcl', '下控制限', N),
            f('over_limit', '越限', T, False, (), 'IF(OR(ISEMPTY([ucl]),ISEMPTY([lcl])),"待判",IF(OR([statistic]>[ucl],[statistic]<[lcl]),"是","否"))'),
            f('over_flag', '越限计数', N, False, (), 'IF(OR(ISEMPTY([ucl]),ISEMPTY([lcl])),0,IF(OR([statistic]>[ucl],[statistic]<[lcl]),1,0))')]),
        f('over_count', '越限点数', N, False, (), 'SUM([over_flag])'),
        f('process_mean', '过程均值', N), f('process_sigma', '过程标准差', N), f('usl', '规格上限', N), f('lsl', '规格下限', N),
        f('cpk', 'Cpk', N, False, (),
          'IF(%s>0,ROUND(IF([usl]-[process_mean]<[process_mean]-[lsl],[usl]-[process_mean],[process_mean]-[lsl])/(3*[process_sigma]),2),0)' % nz('process_sigma')),
        f('alarm_level', '报警级别', S, True, ['无', '提示', '暂停流转']), f('chart_file', '控制图', ATT)],
        manual='F43', reports=['SPC 越限与 Cpk 月度汇总'], alerts=['越限点数大于 0 且报警级别为暂停流转的特性']),
]))

modules.append(mod('qms_system', '体系与文件', 'recommended',
    '受控文件定向分发与旧版回收、培训考核与资格（资格决定谁能测哪些特性）、内外部审核发现与整改、管理评审',
    ['ISO 9001:2015 7.2 能力、7.5 成文信息、9.2 内部审核、9.3 管理评审'], [
    form('frm_controlled_document', '标准图文与受控分发', 'flow_form', '标准、图纸、技术协议、方法、作业书、程序、报告模板：版本、生效、复审，按岗位定向分发，旧版回收有证据（手册 F26）', [
        f('doc_no', '文件编号', T, True), f('doc_title', '文件题名', T, True),
        f('doc_category', '类别', S, True, ['标准', '图纸', '技术协议', '方法', '作业书', '程序', '标签', '报告模板', '客户批准', '制度', '其他']),
        f('version', '版本', T, True), f('replaces', '替代文件', T), f('effective_time', '生效时刻', D, True),
        f('next_review', '下次复审', D), f('secrecy', '密级', S, True, ['内部', '限技术', '限客户', '公开']),
        f('original_file', '受控原文', ATT, True), f('distribute_to', '发放部门', DM),
        f('distributions', '分发与回收', SUB, False, children=[
            f('receiver_post', '接收岗位', T, True), f('receiver', '实际接收人', T), f('sign_time', '签收时刻', D),
            f('recycle_req', '回收要求', S, False, ['禁下载', '电子失效', '回收纸本']),
            f('recycled', '旧版回收', S, False, ['未回收', '已回收', '不适用'])]),
        f('status', '状态', S, True, ['草稿', '审核中', '有效', '作废'])],
        approval='two_level', prt='standard_document', manual='F26', alerts=['30 天内到复审日期的文件'],
        flow_hint=fh('up', 'approve', '技术工艺编制 → 质量 → 体系专员批准；生效后告知确认：检验、生产、计量（签收即学习确认）', UNTIL['notify'])),
    form('frm_qualification', '培训考核与资格', 'flow_form', '课程或资质、合格分、是否要实操；学员逐个考核，系统判资格，授权的特性和工序写在行上，到期撤权（手册 F47）', [
        f('training_no', '培训编号', SN, True), f('course', '课程或资质', T, True), f('source_doc', '来源单号', T),
        f('posts', '适用岗位', T), f('trainer', '培训人', M, True), f('pass_score', '合格最低分', N, True),
        f('need_practice', '要求实操', S, True, ['是', '否']),
        f('retrain_trigger', '复训触发', MS, False, ['到期', '换版', '异常', '停岗复岗', '新设备']),
        f('trainees', '考核与资格', SUB, True, children=[
            f('trainee', '学员', T, True), f('exam_score', '考试分数', N),
            f('practice_result', '实操结果', S, False, ['未考', '通过', '失败', '不适用']),
            f('qualification', '资格', T, False, (),
              'IF(ISEMPTY([exam_score]),"待考",IF([exam_score]>=[pass_score],IF([practice_result]="失败","不通过","通过"),"不通过"))'),
            f('authorized_features', '授权特性或工序', T), f('valid_to', '有效止', D)]),
        f('training_date', '培训日期', D, True)],
        approval='owner_then_leader', prt='standard_document', manual='F47', alerts=['30 天内资格到期的人员'],
        flow_hint=fh('up', 'approve', '技术工艺 → 质量；授予后告知确认：生产、检验', UNTIL['notify'])),
    form('frm_audit_finding', '审核与改进单', 'flow_form', '内部、客户、第三方、供方、专项审核：取证与发现子表系统数不符合项，整改子表逐条跟踪验证（手册 F22）', [
        f('audit_no', '审核编号', SN, True),
        f('audit_type', '审核类型', S, True, ['内部审核', '客户审核', '第三方审核', '供方审核', '专项审核']),
        f('audit_scope', '审核目的及范围', TA, True), f('criteria', '适用准则', T), f('auditors', '审核组', T),
        f('plan_start', '计划开始', D, True), f('plan_end', '计划结束', D),
        f('findings', '取证与发现', SUB, True, children=[
            f('clause', '准则条款', T, True), f('fact', '客观事实', T, True),
            f('finding_type', '发现类别', S, True, ['符合', '不符合', '观察项', '改进建议']),
            f('finding_severity', '严重度', S, False, SEV),
            f('nc_flag', '不符合计数', N, False, (), 'IF([finding_type]="不符合",1,0)')]),
        f('nc_count', '不符合项数', N, False, (), 'SUM([nc_flag])'),
        f('rectifications', '整改与跟踪', SUB, False, children=[
            f('finding_ref', '对应发现', T, True), f('rectify_dept', '整改部门', T), f('rectify_deadline', '回复期限', D),
            f('rectify_result', '验证结论', S, True, ['待验证', '通过', '不通过', '需补证']),
            f('rectify_open', '未关闭计数', N, False, (), 'IF([rectify_result]="通过",0,1)')]),
        f('open_rectify', '未关闭整改数', N, False, (), 'SUM([rectify_open])'),
        f('status', '状态', S, True, ['已排期', '审核中', '整改中', '验证中', '已关闭'])],
        approval='two_level', prt='standard_document', manual='F22',
        flow_hint=fh('up', 'approve', '体系专员 → 质量经理；整改按子表逐条下发给整改部门，告知确认：厂长、技术、生产、采购', UNTIL['handle']),
        doc_gen=[gen('frm_corrective_action', 'approved', '不符合项数大于 0 且需要系统性改进', [['audit_no', 'source_nc_no']],
                     '审核不符合进纠正措施项目，仅有实物风险的才进围堵（手册 L053）')]),
    form('frm_management_review', '管理评审', 'form', '按 ISO 9001 9.3 输入（质量目标达成、客诉、审核结果、供方绩效、资源需求）评审，决议逐条跟踪（旧蓝图 Q 补充，手册未单列）', [
        f('review_no', '评审编号', SN, True), f('review_date', '评审日期', D, True), f('chair', '主持人', M, True),
        f('participants', '参加人', MM), f('review_inputs', '评审输入', TA, True), f('kpi_summary', '指标摘要', TA),
        f('decisions', '评审决议', SUB, True, children=[
            f('decision', '决议事项', T, True), f('decision_owner', '责任人', T), f('decision_due', '完成期限', D),
            f('decision_status', '状态', S, True, ['未开始', '进行中', '已完成'])]),
        f('minutes', '会议纪要', ATT)],
        prt='standard_document'),
]))

modules.append(mod('quality_cost', '质量成本与指标', 'recommended',
    '质量费用按预防/鉴定/内部失败/外部失败/回收冲减记账，原币×汇率得人民币，冲销取负；报废退供见证与账务核销；指标按统一口径（分子、分母、倍率）算并对目标（手册 F21、F48、F56，6.7 统计口径）',
    ['ISO 9001:2015 9.1.3 分析与评价', 'GB/T 13339 质量成本管理导则'], [
    form('frm_quality_cost', '质量费用明细', 'flow_form', '一条费用一张：类别、项目、记账方向、原币与汇率，系统算确认人民币额和净损失影响额；分摊到事件和成本中心（手册 F21）', [
        f('cost_no', '费用编号', SN, True), f('cost_date', '发生日期', D, True), f('source_doc', '归属事件单号', T),
        f('cost_category', '费用类别', S, True, ['预防', '鉴定', '内部失败', '外部失败', '回收冲减']),
        f('cost_item', '费用项目', S, True, ['培训', '风险改进', '检验试验', '校准', '报废', '返工返修', '筛选', '运费', '补制', '赔付', '残值', '供应商追偿', '其他']),
        f('direction', '记账方向', S, True, ['正记', '冲销']), f('currency', '原币', S, True, ['人民币', '美元', '欧元', '日元', '其他']),
        f('fx_rate', '折算汇率', N), f('apply_amount', '申请原币额', N), f('confirmed_amount', '确认原币额', N),
        f('amount', '确认人民币额', N, False, (),
          'IF(ISEMPTY([confirmed_amount]),0,ROUND([confirmed_amount]*IF(ISEMPTY([fx_rate]),1,[fx_rate])*IF([direction]="冲销",-1,1),2))'),
        f('net_loss', '净损失影响额', N, False, (),
          'IF(OR([cost_category]="内部失败",[cost_category]="外部失败"),[amount],IF([cost_category]="回收冲减",0-[amount],0))'),
        f('allocations', '费用分摊', SUB, False, children=[
            f('event_ref', '归属事件', T, True), f('cost_center', '成本中心', T, True), f('alloc_rmb', '分摊人民币额', N)]),
        f('recover_stage', '追回阶段', S, False, ['待申请', '已申请', '部分确认', '已确认', '部分收回', '已收回', '被拒'])],
        approval='amount_threshold', prt='standard_document', manual='F21', reports=['质量成本月报（按类别）'],
        flow_hint=fh('up', 'approve', '质量工程师 → 财务核实；1,000 元以上加质量经理，10,000 元以上厂长终批', UNTIL['peer'])),
    form('frm_quality_kpi', '质量目标与经营指标', 'flow_form', '指标编码（K01 来料批首次接收率、K02 首件一次通过率、K03 工序一次合格率、K12 客户确认不良 PPM…）：统计来源逐行纳入或排除，系统按 Σ分子÷Σ分母×倍率算结果并对目标（手册 F48、6.7）', [
        f('kpi_no', '指标记录号', SN, True),
        f('kpi_code', '指标', S, True, ['K01 来料批首次接收率', 'K02 首件一次通过率', 'K03 工序一次合格率', 'K04 工序最终合格率', 'K12 客户确认不良PPM', '其他']),
        f('period_start', '统计起日', D, True), f('period_end', '统计止日', D, True),
        f('aggregation', '聚合方式', S, True, ['百分率', 'PPM', '合计', '均值']),
        f('sources', '统计来源', SUB, True, children=[
            f('source_ref', '源单行', T, True), f('dedupe_key', '实物去重键', T), f('num_contrib', '分子贡献', N), f('den_contrib', '分母贡献', N),
            f('include', '是否纳入', S, True, ['纳入', '排除', '待决']), f('exclude_reason', '原因', T),
            f('num_in', '纳入分子', N, False, (), 'IF([include]="纳入",%s,0)' % nz('num_contrib')),
            f('den_in', '纳入分母', N, False, (), 'IF([include]="纳入",%s,0)' % nz('den_contrib'))]),
        f('numerator', '分子合计', N, False, (), 'SUM([num_in])'),
        f('denominator', '分母合计', N, False, (), 'SUM([den_in])'),
        f('multiplier', '倍率', N, False, (), 'IF([aggregation]="PPM",1000000,IF([aggregation]="百分率",100,1))'),
        f('result', '汇总结果', N, False, (), 'IF([denominator]>0,ROUND([numerator]/[denominator]*[multiplier],2),0)'),
        f('target_direction', '目标方向', S, True, ['不小于', '不大于', '仅观察']), f('target_value', '目标值', N),
        f('evaluation', '目标评价', T, False, (),
          'IF([denominator]<=0,"无数据",IF([target_direction]="仅观察","仅观察",IF([target_direction]="不小于",'
          'IF([numerator]/[denominator]*[multiplier]>=[target_value],"满足","未满足"),IF([numerator]/[denominator]*[multiplier]<=[target_value],"满足","未满足"))))')],
        approval='two_level', prt='standard_document', manual='F48',
        flow_hint=fh('up', 'approve', '质量工程师汇集 → 质量经理发布；告知确认：厂长、生产、技术、采购、销售', UNTIL['notify'])),
    form('frm_scrap_writeoff', '报废退供与账务核销', 'flow_form', '报废或退供：批准数量 → 实物履行（作废见证、供方签收）→ 库存及账务核销，系统算未完成实物量和未核账量；仅批准未执行不减账（手册 F56）', [
        f('writeoff_no', '核销单号', SN, True), f('writeoff_type', '核销类型', S, True, ['报废', '退供']), f('nc_no', '处置单号', T),
        f('ownership', '实物权属', S, True, ['自有', '客户', '供应商', '其他']), f('supplier', '接收供方', T),
        f('writeoff_unit', '核销单位', S, True, ['支', '片', '件', '千克']), f('approved_qty', '批准本次数量', N, True),
        f('unit_cost', '累计单位成本', N),
        f('scrap_amount', '核销金额', N, False, (), 'ROUND([approved_qty]*%s,2)' % nz('unit_cost')),
        f('executions', '实物履行', SUB, True, children=[
            f('exec_ref', '执行对象', T, True), f('exec_qty', '实际数量', N, True), f('exec_time', '执行时间', D),
            f('witness', '作废见证', IMG), f('exec_confirm', '实物确认', S, True, ['待核实', '已确认', '有差异']),
            f('confirmed_qty', '确认数量', N, False, (), 'IF([exec_confirm]="已确认",[exec_qty],0)')]),
        f('confirmed_total', '已确认实物量', N, False, (), 'SUM([confirmed_qty])'),
        f('open_physical', '未完成实物量', N, False, (), '[approved_qty]-[confirmed_total]'),
        f('postings', '库存及账务核销', SUB, False, children=[
            f('posting_action', '核账动作', S, True, ['核销', '冲销']), f('voucher_no', '过账凭证', T, True), f('post_qty', '过账数量', N, True),
            f('signed_qty', '有效核账量', N, False, (), 'IF([posting_action]="冲销",0-[post_qty],[post_qty])')]),
        f('posted_total', '已核账量', N, False, (), 'SUM([signed_qty])'),
        f('open_posting', '未核账量', N, False, (), '[confirmed_total]-[posted_total]')],
        approval='two_level', prt='standard_document', manual='F56', alerts=['已确认实物但未核账的核销单'],
        flow_hint=fh('up', 'approve', '质量工程师 → 财务 → 质量经理；金额 10,000 元以上厂长终批；告知确认：生产、仓库、采购', UNTIL['notify']),
        doc_gen=[gen('frm_quality_cost', 'approved', '核销完成、有成本', [['writeoff_no', 'source_doc'], ['scrap_amount', 'apply_amount']],
                     '报废损失自动进质量费用，残值另记回收冲减（手册 L095）')]),
]))

modules.append(mod('change_control', '客户要求与工程变更', 'recommended',
    '客户要求逐条澄清后才能接单；各专业会签可行性；图纸标注逐个气泡建档到检验特性；工程变更评估在库、在制、在途、委外、客户处的影响（手册 F01、F02、F03、F05）',
    ['ISO 9001:2015 8.2 产品和服务的要求', 'ISO 9001:2015 8.5.6 更改控制'], [
    form('frm_order_quality_review', '客户质量要求表', 'flow_form', '订单行的业务类型（目录复购/标品加严/选型替代/按图定制/来样改制/修磨）、需求数量与交期；需求条款逐条澄清，有待澄清或冲突条款系统提示不得正式接单（手册 F01）', [
        f('req_no', '要求表编号', SN, True), f('order_line', '订单行', T), f('customer', '客户', T, True), f('material', '产品', T),
        f('business_type', '业务类型', S, True, ['目录复购', '标品加严', '选型替代', '按图定制', '自主设计', '来样改制', '修磨']),
        f('demand_qty', '需求数量', N), f('promised_date', '约定交期', D),
        f('clauses', '需求条款', SUB, True, children=[
            f('clause_no', '条款号', T, True), f('original_text', '要求原文', T, True),
            f('constraint_object', '约束对象', S, True, ['刀具本体', '加工效果', '寿命', '工艺与来源', '包装标识', '交付资料', '其他']),
            f('evidence_type', '证据类型', T),
            f('confirm_status', '确认状态', S, True, ['待澄清', '已确认', '批准排除', '存在冲突']),
            f('clause_open', '未决计数', N, False, (), 'IF(OR([confirm_status]="待澄清",[confirm_status]="存在冲突"),1,0)')]),
        f('open_clauses', '未决条款数', N, False, (), 'SUM([clause_open])'),
        f('review_status', '澄清状态', T, False, (), 'IF([open_clauses]>0,"有条款未澄清，不得正式接单","条款已澄清")'),
        f('tech_confirmer', '技术确认方', M, True)],
        approval='owner_then_leader', prt='standard_document', manual='F01',
        flow_hint=fh('peer', 'approve', '销售发起 → 技术确认方澄清条款 → 质量会审', UNTIL['peer']),
        doc_gen=[gen('frm_feasibility_review', 'approved', '条款澄清完毕进入会审', [['req_no', 'req_no'], ['customer', 'customer'], ['material', 'material'], ['demand_qty', 'demand_qty']],
                     '每个报价轮次一份可行性评审，订单、数量带过去（手册 L002）')]),
    form('frm_feasibility_review', '工艺与测量可行性评审', 'flow_form', '设计、工艺、计量、质量、生产、采购、销售逐专业给意见和增量费用；系统汇总预计质量费用、不可行和未评专业数（手册 F02）', [
        f('review_no', '评审编号', SN, True), f('req_no', '客户要求表编号', T, True), f('customer', '客户', T), f('material', '产品', T),
        f('demand_qty', '需求数量', N),
        f('reviews', '专业评审', SUB, True, children=[
            f('discipline', '评审专业', S, True, ['设计', '工艺', '计量', '质量', '生产', '采购', '销售']),
            f('opinion', '专业意见', S, True, ['待评', '可行', '附条件可行', '不可行', '不适用']),
            f('conditions', '条件或风险', T), f('extra_cost', '增量费用', N),
            f('infeasible_flag', '不可行计数', N, False, (), 'IF([opinion]="不可行",1,0)'),
            f('pending_flag', '未评计数', N, False, (), 'IF([opinion]="待评",1,0)')]),
        f('quality_cost_est', '预计质量费用', N, False, (), 'SUM([extra_cost])'),
        f('infeasible_count', '不可行专业数', N, False, (), 'SUM([infeasible_flag])'),
        f('pending_count', '未评专业数', N, False, (), 'SUM([pending_flag])'),
        f('system_hint', '会审提示', T, False, (),
          'IF([infeasible_count]>0,"有专业不可行，只能附条件或不可承接",IF([pending_count]>0,"还有专业未评","各专业已评完"))'),
        f('allowed_commitment', '允许承诺', S, True, ['待澄清', '附条件报价', '仅试制', '正式接单', '不可承接'])],
        approval='two_level', prt='standard_document', manual='F02',
        flow_hint=fh('peer', 'approve', '技术、质量、计量、生产各专业会签（子表逐专业回执）→ 质量经理', UNTIL['peer'])),
    form('frm_drawing_map', '图纸特性对照表', 'form', '图纸上每个气泡号一行：原始标注、用途、验证阶段、公差形式、名义值和上下限，建档到检验特性；系统算未覆盖数（手册 F03）', [
        f('map_no', '对照表编号', SN, True), f('material', '产品', T, True), f('drawing_version', '图纸版次', T, True),
        f('expected_marks', '预计标注数', N, True),
        f('marks', '标注对照', SUB, True, children=[
            f('bubble_no', '气泡号', T, True), f('original_mark', '原始标注', T, True),
            f('mark_usage', '用途分类', S, False, ['功能', '装配', '工艺', '参考', '检验']),
            f('verify_stage', '验证阶段', S, False, ['来料', '加工中', '处理前', '处理后', '终检', '试切', '出货']),
            f('tol_form', '公差形式', S, False, ['双边', '仅上限', '仅下限', '分段', '属性', '复合']),
            f('nominal', '名义值', N), f('lower_limit', '下限', N), f('upper_limit', '上限', N), f('feature_ref', '特性码', T),
            f('handled', '处理结果', S, True, ['已建档', '待建档', '不适用']),
            f('built_flag', '已处理计数', N, False, (), 'IF([handled]="待建档",0,1)')]),
        f('built_count', '已处理数', N, False, (), 'SUM([built_flag])'),
        f('uncovered', '未覆盖数', N, False, (), '[expected_marks]-[built_count]')],
        manual='F03', alerts=['未覆盖数大于 0 的图纸']),
    form('frm_engineering_change', '工程变更影响单', 'flow_form', '设计、工艺、材料、供方、设备、程序、测量方法、检验计划、包装标识、报告的变更：切换事件、生效点，影响对象按在库/在制/在途/委外/客户处给过渡处置（手册 F05）', [
        f('ecn_no', '变更编号', SN, True), f('material', '产品', T), f('source_doc', '来源单号', T),
        f('change_category', '变更类别', MS, True, ['设计', '工艺', '材料', '供方', '设备', '软件程序', '测量方法', '检验计划', '包装标识', '报告']),
        f('change_desc', '变更内容', TA, True), f('switch_event', '切换事件', T), f('effective_point', '生效批或生效点', T),
        f('impacts', '影响对象', SUB, True, children=[
            f('impact_object', '对象', T, True), f('impact_stage', '所处环节', S, True, ['在库', '在制', '在途', '委外', '客户处']),
            f('transition', '过渡处置', S, True, ['用完旧版', '返工升级', '隔离评审', '报废', '不受影响'])]),
        f('customer_notice', '需通知客户', S, True, ['需要', '不需要']), f('owner', '负责人', M, True),
        f('status', '状态', S, True, ['影响评估', '待批准', '实施中', '已关闭'])],
        approval='two_level', prt='standard_document', manual='F05',
        flow_hint=fh('peer', 'approve', '技术工艺 ＋ 质量工程师并签 → 质量经理；影响对象按子表逐条下发核查', UNTIL['peer']),
        doc_gen=[gen('frm_control_plan', 'approved', '变更类别含工艺、设备、软件程序、测量方法或检验计划', [['material', 'material']],
                     '变更批准后出控制计划新版草稿，只更新适用范围（手册 L010）')]),
]))

# ═════════════════════════ optional：切削刀具分品类检验（手册第 04 章矩阵） ═════════════════════════
MATRIX = {
    '钻头': ['DR01 棒料牌号、烧结批与供货状态', 'DR02 毛坯外径、直线度与内冷孔位', 'DR03 柄径、削平面与夹持长度', 'DR04 总长、沟槽长与有效工作长度',
           'DR05 刃部直径与倒锥', 'DR06 钻芯厚度及轴向变化', 'DR07 螺旋角、槽形与旋向', 'DR08 顶角、半顶角及左右刃长', 'DR09 横刃、偏心与修薄',
           'DR10 后角、刃带与刃口缺陷', 'DR11 径向跳动与两刃高度差', 'DR12 内冷通道与出口', 'DR13 涂层与最终刃口', 'DR14 试钻孔质量', 'DR15 标记、装盒与随货资料'],
    '丝锥': ['TP01 钢材牌号、炉号及原始状态', 'TP02 热处理后硬度及异常组织', 'TP03 柄径、方头对边与方头长度', 'TP04 总长、螺纹部长度与颈部',
           'TP05 规格、牙型、旋向与头数', 'TP06 大径、牙底轮廓及前后变化', 'TP07 丝锥中径及制造精度', 'TP08 螺距、导程与累积偏差', 'TP09 牙型半角及牙顶、牙底',
           'TP10 切削锥与切入齿', 'TP11 排屑槽、螺尖或挤压棱', 'TP12 跳动、崩牙与表面处理', 'TP13 试攻底孔及扭矩', 'TP14 试攻内螺纹与有效深度', 'TP15 标记、套装与资料'],
    '立铣刀': ['EM21 合金棒、毛坯与牌号', 'EM22 柄径、总长、刃长与颈部', 'EM23 周刃外径与直径变化', 'EM24 周刃径向差与端刃轴向差', 'EM25 芯径、芯厚变化与槽形',
            'EM26 螺旋角、变导程与分齿', 'EM27 周刃前后角与刃带', 'EM28 端刃几何与中心切削', 'EM29 圆角、球面及过渡轮廓', 'EM30 刃口钝圆、倒棱及崩口',
            'EM31 表面纹理及磨削异常', 'EM32 涂前交接与涂层回验', 'EM33 试铣与使用验证', 'EM34 成品标识及报告对应', 'EM35 保护、分盒和箱单'],
    '铰刀': ['RM21 材料、预制毛坯与批次', 'RM22 热处理或镶刃连接', 'RM23 柄部及基准轴', 'RM24 切削锥与切入刃', 'RM25 校准部直径', 'RM26 倒锥及多截面变化',
           'RM27 圆柱刃带宽度与连续性', 'RM28 分齿、槽型及旋向', 'RM29 切削部与校准部跳动', 'RM30 前后角、铲背与刃口', 'RM31 阶梯、导向与内冷结构',
           'RM32 表面、涂层及最终尺寸', 'RM33 试铰孔径与形状', 'RM34 试孔表面与连续合格孔数', 'RM35 单支标记、实测报告与交付'],
    '可转位刀片': ['IN01 毛坯牌号、批号与硬度', 'IN02 烧结组织与孔隙', 'IN03 外形、内切圆与角部定位', 'IN04 厚度与支承面', 'IN05 固定孔、沉孔和中心位置',
              'IN06 刀尖圆角与修光段', 'IN07 后角与断屑槽', 'IN08 刃口处理与微崩', 'IN09 涂层及炉批一致性', 'IN10 转位重复性与装夹适配',
              'IN11 试车削与切屑控制', 'IN12 片型、槽型、牌号与箱签', 'IN13 分格与防磕碰'],
    '镗刀': ['BO01 杆坯及接口组件', 'BO02 刀片、垫片和紧固件', 'BO03 柄径、柄长与安装基准', 'BO04 刀座定位面与压紧孔', 'BO05 杆体直线度与装夹重复性',
           'BO06 切削刃位置与避让', 'BO07 微调范围、示值与回差', 'BO08 锁紧偏移与保持性', 'BO09 双刃或多刃调校', 'BO10 内冷通路与密封',
           'BO11 旋转配置与平衡', 'BO12 精镗试孔', 'BO13 型号与附件交付'],
    '拉刀': ['BR01 坯料、截面与材质', 'BR02 分区硬度与裂纹', 'BR03 柄部与拉床接口', 'BR04 前后导部与同轴关系', 'BR05 齿距与齿段排列', 'BR06 逐齿尺寸与齿升量',
           'BR07 容屑槽与分屑槽', 'BR08 前后角与刃带', 'BR09 校准段与末齿尺寸', 'BR10 键槽或花键轮廓', 'BR11 细长刀体直线度与跳动', 'BR12 试拉负荷与工件结果',
           'BR13 配套顺序与运输防护'],
    '齿轮滚刀': ['HB01 材料与预制坯', 'HB02 热处理与工作部完整性', 'HB03 内孔、键槽、轴台与总长', 'HB04 轴台径向与端面跳动', 'HB05 刀齿顶圆径向跳动',
             'HB06 容屑槽周节与分度', 'HB07 容屑槽导程、前面径向性', 'HB08 切削刃齿形与修形', 'HB09 轴向齿距与累积偏差', 'HB10 切削刃螺旋线及多头相位',
             'HB11 齿厚与铲背', 'HB12 刃口与涂后状态', 'HB13 试滚工件与干涉', 'HB14 刻字与报告配套'],
    '超硬刀具': ['SH01 超硬复合片或整体片牌号', 'SH02 总厚、功能层及界面', 'SH03 刀体、片座与钎料', 'SH04 切片轮廓与边缘完整性', 'SH05 装配位置与接合间隙',
             'SH06 钎焊过程证据', 'SH07 接头外观与内部缺欠', 'SH08 接合强度与工艺验证', 'SH09 刃磨、电加工或激光加工表面', 'SH10 刀片外形、厚度与刀尖位置',
             'SH11 负倒棱、钝化与刃口连续性', 'SH12 焊接成品功能几何', 'SH13 试切与使用确认', 'SH14 身份、防护与随件证明'],
}


def tool_form(key, family, purpose, special, verdict_code, verdict_label, verdict_formula):
    fields = [
        f('record_no', '检验记录号', SN, True), f('tool_code', '产品编码', T, True), f('batch_no', '批次号', T, True),
        f('stage', '检验阶段', S, True, STAGES4), f('sample_no', '样本号或刀号', T, True), f('gauge_no', '主要量仪编号', T),
        *special,
        f(verdict_code, verdict_label, T, False, (), verdict_formula),
        measure_items(label='矩阵项目实测', item_options=MATRIX[family]), *judge_fields(),
        f('conclusion', '检验结论', S, True, ['合格', '不合格', '待判']),
        f('inspector', '检验员', M, True), f('inspect_time', '检验时间', D, True)]
    return form(key, family + '检验记录', 'form', purpose, fields, prt='inspection_report', manual='第 04 章 4.x ' + family,
                reports=['按矩阵项目统计%s超差次数' % family])


L_ = lambda a, b: 'IF(ISEMPTY([%s]),"待补测",IF(AND([%s]>=[%s],[%s]<=[%s]),"合格","不合格"))' % (a, a, b + '_lower', a, b + '_upper')

modules.append(mod('tool_inspection', '刀具分品类检验', 'optional',
    '按手册第 04 章九类刀具检验项目矩阵各出一张检验记录：矩阵项目做下拉（DR/TP/EM/RM/IN/BO/BR/HB/SH 编码），再加该品类最容易判错的专用测量和系统判定；追问卡没选的品类不建',
    ['手册第 04 章、第 05 章项目卡', 'GB/T 25667 整体硬质合金麻花钻', 'GB/T 3464、GB/T 968 丝锥', 'GB/T 6119 立铣刀', 'GB/T 1131、GB/T 4256 铰刀', 'GB/T 2075 可转位刀片', 'JB/T 10231 刀具产品检测方法'], [
    tool_form('frm_insp_drill', '钻头', '双刃钻分别录左右半顶角：合成顶角合格但半角差超限也要拦下（手册 4.1 现场验证）；两刃轴向高差单独判', [
        f('left_half_angle', '左半顶角', N), f('right_half_angle', '右半顶角', N),
        f('point_angle', '顶角', N, False, (), '[left_half_angle]+[right_half_angle]'),
        f('half_angle_diff', '半角差', N, False, (), 'ABS([left_half_angle]-[right_half_angle])'),
        f('half_angle_tol', '半角差允许值', N), f('lip_height_diff', '两刃轴向高差', N), f('lip_height_tol', '高差允许值', N),
        f('coolant', '内冷', S, False, ['无内冷', '内冷通畅', '单路堵塞', '流量不足'])],
        'point_check', '钻尖判定',
        'IF(OR(ISEMPTY([left_half_angle]),ISEMPTY([right_half_angle])),"待补测",IF(OR([half_angle_diff]>[half_angle_tol],AND(NOT(ISEMPTY([lip_height_diff])),[lip_height_diff]>[lip_height_tol])),"不合格","合格"))'),
    tool_form('frm_insp_tap', '丝锥', '切削丝锥和挤压丝锥分开；丝锥本体中径和试攻螺纹（通止规）分开判：试攻合格但中径没测，本体仍是待检（手册 4.2 现场验证）', [
        f('tap_type', '丝锥类型', S, True, ['切削丝锥', '挤压丝锥']), f('thread_spec', '螺纹规格', T, True),
        f('hand', '旋向', S, False, ['右旋', '左旋']), f('pd_measured', '中径实测', N), f('pd_lower', '中径下限', N), f('pd_upper', '中径上限', N),
        f('go_gauge', '通规', S, False, ['通过', '不通过', '未检']), f('nogo_gauge', '止规', S, False, ['合格', '超出允许旋入', '未检']),
        f('trial_result', '试攻螺纹', T, False, (),
          'IF(OR([go_gauge]="未检",[nogo_gauge]="未检"),"未试攻",IF(AND([go_gauge]="通过",[nogo_gauge]="合格"),"试攻螺纹合格","试攻螺纹不合格"))'),
        f('pilot_hole', '试攻底孔直径', N)],
        'pd_result', '丝锥本体中径', 'IF(ISEMPTY([pd_measured]),"丝锥本体待检",IF(AND([pd_measured]>=[pd_lower],[pd_measured]<=[pd_upper]),"合格","不合格"))'),
    tool_form('frm_insp_endmill', '立铣刀', '逐齿录周刃外径和径向读数：周刃径向差＝最大减最小；已测齿数少于刃数就是「这齿没数」，不能判合格（手册 IC05、IC06）', [
        f('flutes', '刃数', N, True),
        f('teeth', '逐齿读数', SUB, True, children=[
            f('tooth_no', '齿号', T, True), f('od_reading', '周刃外径读数', N), f('runout_reading', '径向读数', N),
            f('tooth_present', '已测计数', N, False, (), 'IF(ISEMPTY([runout_reading]),0,1)')]),
        f('od_max', '外径最大', N, False, (), 'MAX([od_reading])'), f('od_min', '外径最小', N, False, (), 'MIN([od_reading])'),
        f('max_reading', '径向读数最大', N, False, (), 'MAX([runout_reading])'),
        f('min_reading', '径向读数最小', N, False, (), 'MIN([runout_reading])'),
        f('runout_diff', '周刃径向差', N, False, (), '[max_reading]-[min_reading]'),
        f('runout_tol', '径向差允许值', N), f('teeth_measured', '已测齿数', N, False, (), 'SUM([tooth_present])'),
        f('teeth_missing', '缺测齿数', N, False, (), '[flutes]-[teeth_measured]'), f('edge_radius', '刃口钝圆', N)],
        'runout_result', '径向差判定', 'IF([teeth_missing]>0,"缺齿位待补测",IF([runout_diff]>[runout_tol],"不合格","合格"))'),
    tool_form('frm_insp_reamer', '铰刀', '校准部前、中、后三站直径：倒锥（μm每100mm）＝(前站−后站)×1000÷站距×100，中站高出前后站连线就是鼓形（手册 IC10）', [
        f('teeth_count', '齿数', N), f('front_dia', '前站直径', N), f('mid_dia', '中站直径', N), f('rear_dia', '后站直径', N),
        f('station_span', '前后站距', N),
        f('back_taper', '倒锥', N, False, (), 'IF(%s<=0,0,ROUND(([front_dia]-[rear_dia])*1000/[station_span]*100,1))' % nz('station_span')),
        f('bulge', '中间鼓形', N, False, (), 'ROUND(([mid_dia]-([front_dia]+[rear_dia])/2)*1000,1)'),
        f('dia_lower', '直径下限', N), f('dia_upper', '直径上限', N), f('taper_lower', '倒锥下限', N), f('taper_upper', '倒锥上限', N),
        f('trial_hole', '试铰孔径', N)],
        'reamer_result', '校准部判定',
        'IF(OR(ISEMPTY([front_dia]),ISEMPTY([rear_dia])),"待补测",IF(AND([front_dia]>=[dia_lower],[front_dia]<=[dia_upper],[back_taper]>=[taper_lower],[back_taper]<=[taper_upper],[bulge]<=0),"合格","不合格"))'),
    tool_form('frm_insp_insert', '可转位刀片', '内切圆、厚度、刀尖圆角按片型判；转位重复性逐角录，最大减最小（手册 4.5）', [
        f('insert_model', '片型与槽型', T, True), f('grade_no', '牌号', T),
        f('ic_measured', '内切圆实测', N), f('ic_lower', '内切圆下限', N), f('ic_upper', '内切圆上限', N),
        f('thickness', '厚度', N), f('corner_radius', '刀尖圆角', N),
        f('corners', '转位读数', SUB, False, children=[f('corner_no', '角号', T, True), f('position_reading', '刃尖位置读数', N)]),
        f('corner_max', '刃尖位置最大', N, False, (), 'MAX([position_reading])'),
        f('corner_min', '刃尖位置最小', N, False, (), 'MIN([position_reading])'),
        f('index_spread', '转位重复性', N, False, (), '[corner_max]-[corner_min]'), f('spread_tol', '重复性允许值', N)],
        'insert_result', '外形与转位判定',
        'IF(ISEMPTY([ic_measured]),"待补测",IF(AND([ic_measured]>=[ic_lower],[ic_measured]<=[ic_upper],OR(ISEMPTY([spread_tol]),[index_spread]<=[spread_tol])),"合格","不合格"))'),
    tool_form('frm_insp_boring', '镗刀', '微调示值逐步核对：实测变化减示值即示值误差；锁紧前后偏移单独判（手册 4.6 BO07、BO08）', [
        f('tool_type', '结构', S, True, ['镗刀杆', '微调镗头', '双刃镗刀', '多刃镗刀']),
        f('adjustments', '示值核对', SUB, False, children=[
            f('dial_step', '示值', N, True), f('measured_change', '实测变化', N),
            f('step_error', '示值误差', N, False, (), 'IF(ISEMPTY([measured_change]),0,[measured_change]-[dial_step])')]),
        f('max_step_error', '最大示值误差', N, False, (), 'MAX([step_error])'),
        f('min_step_error', '最小示值误差', N, False, (), 'MIN([step_error])'),
        f('error_tol', '示值误差允许值', N), f('backlash', '回差', N), f('lock_shift', '锁紧偏移', N), f('lock_tol', '锁紧偏移允许值', N),
        f('trial_bore', '精镗试孔径', N)],
        'boring_result', '微调与锁紧判定',
        'IF(ISEMPTY([error_tol]),"待补测",IF(OR([max_step_error]>[error_tol],0-[min_step_error]>[error_tol],AND(NOT(ISEMPTY([lock_shift])),ABS([lock_shift])>[lock_tol])),"不合格","合格"))'),
    tool_form('frm_insp_broach', '拉刀', '逐齿录设计尺寸和实测尺寸，超差齿数、缺测齿数系统数；齿升量逐齿记（手册 4.7 BR06）', [
        f('tooth_count', '总齿数', N, True), f('size_tol', '单齿尺寸允许偏差', N),
        f('teeth', '逐齿尺寸', SUB, True, children=[
            f('tooth_no', '齿号', T, True), f('design_size', '设计尺寸', N, True), f('measured_size', '实测尺寸', N),
            f('design_rise', '设计齿升量', N), f('measured_rise', '实测齿升量', N),
            f('size_dev', '尺寸偏差', N, False, (), 'IF(ISEMPTY([measured_size]),0,[measured_size]-[design_size])'),
            f('tooth_out', '超差齿计数', N, False, (), 'IF(ISEMPTY([measured_size]),0,IF(ABS([measured_size]-[design_size])>[size_tol],1,0))'),
            f('tooth_miss', '缺测计数', N, False, (), 'IF(ISEMPTY([measured_size]),1,0)')]),
        f('out_teeth', '超差齿数', N, False, (), 'SUM([tooth_out])'),
        f('missing_teeth', '缺测齿数', N, False, (), 'SUM([tooth_miss])')],
        'broach_result', '逐齿判定', 'IF([out_teeth]>0,"不合格",IF([missing_teeth]>0,"待补测","合格"))'),
    tool_form('frm_insp_hob', '齿轮滚刀', '刀齿顶圆径向跳动按圆周位置读数算最大减最小；轴向齿距、累积偏差、齿形偏差按精度等级判（手册 4.8）', [
        f('gear_module', '模数', N, True), f('starts', '头数', N), f('accuracy_grade', '精度等级', S, True, ['AA', 'A', 'B', 'C']),
        f('tips', '顶圆测点', SUB, False, children=[f('tip_position', '圆周位置', T, True), f('tip_reading', '顶圆读数', N)]),
        f('tip_max', '顶圆读数最大', N, False, (), 'MAX([tip_reading])'),
        f('tip_min', '顶圆读数最小', N, False, (), 'MIN([tip_reading])'),
        f('tip_runout', '顶圆径向跳动', N, False, (), '[tip_max]-[tip_min]'), f('runout_tol', '跳动允许值', N),
        f('axial_pitch_dev', '轴向齿距偏差', N), f('cum_pitch_dev', '累积偏差', N), f('pitch_tol', '齿距允许值', N),
        f('profile_dev', '齿形偏差', N), f('profile_tol', '齿形允许值', N)],
        'hob_result', '滚刀判定',
        'IF(OR(ISEMPTY([runout_tol]),ISEMPTY([profile_dev])),"待补测",IF(OR([tip_runout]>[runout_tol],ABS(%s)>%s,[profile_dev]>[profile_tol]),"不合格","合格"))' % (nz('cum_pitch_dev'), nz('pitch_tol'))),
    tool_form('frm_insp_superhard', '超硬刀具', 'PCD、CBN、PCBN：功能层厚、钎焊间隙、负倒棱、最大崩缺和接头检查；可同时叠加对应刀型的几何项目（手册 4.9）', [
        f('superhard_type', '超硬材料', S, True, ['PCD', 'CBN', 'PCBN']), f('structure', '结构', S, True, ['焊接', '整体片', '机夹']),
        f('blank_thickness', '总厚', N), f('layer_thickness', '功能层厚', N),
        f('braze_gap', '钎焊间隙', N), f('gap_upper', '间隙上限', N), f('chamfer_width', '负倒棱宽', N), f('chamfer_angle', '负倒棱角', N),
        f('max_chip', '最大崩缺', N), f('chip_limit', '崩缺限值', N),
        f('joint_check', '接头检查', S, True, ['合格', '缺焊', '裂纹', '气孔超限', '未检'])],
        'sh_result', '超硬判定',
        'IF([joint_check]="未检","待补测",IF(OR([joint_check]<>"合格",AND(NOT(ISEMPTY([braze_gap])),[braze_gap]>[gap_upper]),AND(NOT(ISEMPTY([max_chip])),[max_chip]>[chip_limit])),"不合格","合格"))'),
]))

modules.append(mod('tool_outsourcing', '刀具涂层与热处理委外', 'optional',
    '涂层、热处理、刃口处理外协：外发行逐行算未结量，回厂按类别登记，未结量不为零不能关单；炉次装架记产品、试棒、见证片，见证片膜厚和附着力判炉批（手册 F10、F35、IC01、IC02）',
    ['手册 F10、F35', 'JB/T 11442 刀具涂层检测'], [
    form('frm_coating_outsource', '送外与回厂对账单', 'flow_form', '一张单一个受托方：外发行（外发量、已回厂、批准损失→未结量），回厂登记按加工回厂/未加工退回/补回/厂外报废/短少待查分类（手册 F10）', [
        f('outsource_no', '送外单号', SN, True), f('supplier', '受托方', T, True),
        f('process_type', '委外工艺', S, True, ['涂层', '热处理', '刃口处理', '磨削修磨', '其他']),
        f('service_version', '工艺版', T), f('send_date', '外发日期', D, True), f('agreed_return', '约定回厂日', D),
        f('lines', '外发行', SUB, True, children=[
            f('lot_ref', '外发批或盘', T, True), f('send_qty', '外发量', N, True), f('returned_qty', '已回厂', N), f('approved_loss', '批准损失', N),
            f('open_qty', '未结量', N, False, (), '[send_qty]-%s-%s' % (nz('returned_qty'), nz('approved_loss')))]),
        f('send_total', '外发合计', N, False, (), 'SUM([send_qty])'),
        f('open_total', '未结合计', N, False, (), 'SUM([open_qty])'),
        f('returns', '回厂登记', SUB, False, children=[
            f('return_category', '业务类别', S, True, ['加工回厂', '未加工退回', '补回', '厂外报废', '厂外消耗', '短少待查', '超收待查']),
            f('reg_qty', '登记量', N, True), f('furnace_ref', '炉次', T), f('reg_time', '登记时间', D)]),
        f('close_hint', '关单核查', T, False, (), 'IF([open_total]>0,"未结量不为零，不能关单","可关单")'),
        f('first_pass_qty', '回厂一次合格数', N), f('supplier_cert', '炉批证书', ATT), f('reconcile_date', '核销日期', D)],
        approval='owner_then_leader', prt='standard_document', manual='F10',
        reports=['委外炉批一次通过率'], alerts=['超过约定回厂日仍有未结量的送外单'],
        flow_hint=fh('up', 'approve', '采购（供方管理）→ 质量工程师；回厂告知确认：仓库、检验', UNTIL['notify']),
        doc_gen=[gen('frm_furnace_batch', 'manual', '受托方出炉', [['outsource_no', 'outsource_no'], ['supplier', 'supplier']],
                     '一炉多批、一批多炉都要能追：出炉建炉次装架记录（手册 L019、L070）')]),
    form('frm_furnace_batch', '委外炉次与装架', 'form', '炉号、炉次、过程曲线和炉批证书；装架明细分产品、试棒、见证片，系统只把产品行计入刀具数；见证片膜厚和附着力判炉批（手册 F35、IC01、IC02）', [
        f('furnace_record_no', '炉次记录号', SN, True), f('supplier', '外协厂', T), f('outsource_no', '送外单号', T),
        f('furnace_no', '炉号', T, True), f('furnace_run', '炉次', T, True), f('start_time', '开始时间', D, True), f('end_time', '结束时间', D),
        f('racks', '装架明细', SUB, True, children=[
            f('rack_pos', '架位', T, True), f('object_type', '对象', S, True, ['产品', '试棒', '见证片']), f('rack_lot', '批或盘', T, True),
            f('rack_qty', '数量', N, True), f('product_qty', '产品数量', N, False, (), 'IF([object_type]="产品",[rack_qty],0)')]),
        f('tool_count', '刀具数', N, False, (), 'SUM([product_qty])'),
        f('witness_thickness', '见证片膜厚', N), f('thickness_lower', '膜厚下限', N), f('thickness_upper', '膜厚上限', N),
        f('adhesion_class', '压痕分级', S, False, ['HF1', 'HF2', 'HF3', 'HF4', 'HF5', 'HF6']),
        f('adhesion_result', '附着力判定', S, False, ['合格', '不合格', '待测']),
        f('coating_result', '炉批判定', T, False, (),
          'IF(ISEMPTY([witness_thickness]),"待测",IF(AND([witness_thickness]>=[thickness_lower],[witness_thickness]<=[thickness_upper],[adhesion_result]="合格"),"合格","不合格"))'),
        f('process_curve', '过程曲线', ATT), f('furnace_cert', '炉批证书', ATT)],
        manual='F35', alerts=['炉批判定不合格的炉次']),
]))

modules.append(mod('tool_cutting_test', '刀具试切与寿命验证', 'optional',
    '研发对照、样刀确认、批功能验证、客户调查、寿命复验：按工况段记加工量、合格量和终止原因；没有失效的样本是右删失，只能说寿命不低于已观察量（手册 F44）',
    ['手册 F44', 'ISO 8688 铣削刀具寿命试验'], [
    form('frm_cutting_test', '试切与寿命验证', 'flow_form', '试验目的、工件材料与批号、机床、计数单位、终止准则；工况段子表记转速、进给、加工量、合格量、终止原因和删失标记，系统算单位成本和失效段数（手册 F44）', [
        f('test_no', '试验编号', SN, True), f('purpose', '试验目的', S, True, ['研发对照', '样刀确认', '批功能验证', '客户调查', '寿命复验']),
        f('tool_code', '产品编码', T), f('workpiece_material', '工件材料与批号', T, True), f('machine', '机床', T),
        f('count_unit', '计数单位', S, True, ['孔', '件', '米', '分钟']), f('end_criteria', '终止准则', T, True), f('target_life', '目标寿命', N),
        f('segments', '工况段', SUB, True, children=[
            f('tool_ref', '样刀号', T, True), f('seg_no', '段号', N), f('speed', '转速', N), f('feed', '进给值', N),
            f('feed_unit', '进给单位', S, False, ['mm每齿', 'mm每转', 'mm每分钟']), f('seg_amount', '本段加工量', N, True), f('seg_good', '本段合格量', N),
            f('stop_reason', '终止原因', S, True, ['换工况', '按计划结束', '失效', '非刀具原因', '无效']),
            f('censor', '删失标记', S, False, ['完整观测', '右删失', '区间删失', '不适用']), f('direct_cost', '直接成本', N),
            f('unit_cost', '单位成本', N, False, (), 'IF(%s<=0,0,ROUND(%s/[seg_good],4))' % (nz('seg_good'), nz('direct_cost'))),
            f('fail_seg', '失效计数', N, False, (), 'IF([stop_reason]="失效",1,0)')]),
        f('total_amount', '累计加工量', N, False, (), 'SUM([seg_amount])'),
        f('total_good', '累计合格量', N, False, (), 'SUM([seg_good])'),
        f('failures', '失效段数', N, False, (), 'SUM([fail_seg])'),
        f('life_note', '寿命口径', T, False, (), 'IF([failures]=0,"无失效（右删失），只能说寿命不低于已观察加工量","有失效样本，可按失效点统计")'),
        f('conclusion', '批准结论', S, True, ['待判', '达标', '未达标', '证据不足', '无效'])],
        approval='two_level', prt='standard_document', manual='F44', reports=['按产品统计试切达标率'],
        flow_hint=fh('peer', 'approve', '技术工艺 ＋ 计量并签 → 质量；评定后告知确认：销售、生产', UNTIL['peer'])),
]))

modules.append(mod('tool_regrind', '刀具重磨服务', 'optional',
    '客户刀具收件、可修性评估、客户授权、修磨与再涂、修后复验、逐支归还或经授权报废；轮次超上限系统拦，未交代数量不为零不能关单（手册 F20）',
    ['手册 F20'], [
    form('frm_regrind_service', '服务修磨单', 'flow_form', '收刀子表按客户刀号逐支记历史轮次、可修性和服务内容，系统算本次轮次；归还子表记修后复验和最终去向（手册 F20）', [
        f('regrind_no', '服务单号', SN, True), f('customer', '资产客户', T, True), f('receive_time', '接收时间', D, True),
        f('max_rounds', '允许最大修磨轮次', N), f('received_count', '收刀总数', N, True),
        f('tools', '收刀与评估', SUB, True, children=[
            f('customer_tool_no', '客户刀号', T, True), f('orig_serial', '原制造身份', T), f('past_rounds', '历史轮次', N),
            f('this_round', '本次轮次', N, False, (), 'IF(ISEMPTY([past_rounds]),1,[past_rounds]+1)'),
            f('round_check', '轮次核查', T, False, (), 'IF(ISEMPTY([max_rounds]),"未设上限",IF([this_round]>[max_rounds],"超上限，需客户授权报废或改制","允许"))'),
            f('repairability', '可修性', S, True, ['按原要求可修', '改规格可修', '不可修', '待确认']),
            f('service', '服务内容', S, False, ['端面重磨', '周刃重磨', '退涂再涂', '改制', '原件返还', '授权报废']), f('receive_photo', '收件照片', IMG)]),
        f('returns', '修后验证与归还', SUB, False, children=[
            f('return_tool', '归还刀号', T, True), f('recheck', '修后复验', S, False, ['合格', '不合格', '待检']),
            f('destination', '实物去向', S, True, ['修复归还', '不可修归还', '经授权报废', '暂存待定']), f('return_doc', '交付记录', T),
            f('returned_flag', '已交代计数', N, False, (), 'IF([destination]="暂存待定",0,1)')]),
        f('returned_count', '已交代数量', N, False, (), 'SUM([returned_flag])'),
        f('unaccounted', '未交代数量', N, False, (), '[received_count]-[returned_count]'),
        f('customer_auth', '客户授权', ATT), f('status', '状态', S, True, ['已收件', '待授权', '修磨中', '复验中', '待归还', '已关闭'])],
        approval='two_level', prt='standard_document', manual='F20', alerts=['未交代数量不为零超过 15 天的服务单'],
        flow_hint=fh('up', 'approve', '技术工艺评估 → 质量 → 销售确认客户授权；授权缺失不得改制，告知确认：仓库、生产', UNTIL['notify'])),
]))

modules.append(mod('apqp', '新品质量策划（APQP/PPAP）', 'optional',
    'IATF 16949 客户：新品项目按阶段交付、试制额度单独管、客户认可形式（签样/首件鉴定/PPAP/试切报告）；过程风险按所选方法评，风险顺序数只在 RPN 法下算（手册 F27、F28）',
    ['IATF 16949 8.3', 'AIAG APQP 第 3 版', 'AIAG-VDA FMEA'], [
    form('frm_npi_project', '新品项目与认可', 'flow_form', '阶段、设计责任、目标日期、试制额度与累计占用，里程碑子表逐阶段核交付物；PPAP 等级与客户批准状态（手册 F27）', [
        f('project_no', '项目编号', SN, True), f('req_no', '客户要求表编号', T), f('material', '产品', T, True),
        f('stage', '阶段', S, True, ['方案', '设计验证', '样刀', '试产', '量产移交']),
        f('design_responsibility', '设计责任', S, True, ['本厂', '客户', '联合']), f('target_date', '目标日期', D, True),
        f('trial_quota', '试制额度', N), f('used_quota', '累计占用', N),
        f('quota_left', '剩余试制额度', N, False, (), '%s-%s' % (nz('trial_quota'), nz('used_quota'))),
        f('approval_forms', '认可形式', MS, False, ['内部签署', '客户签样', '首件鉴定', 'PPAP', '试切报告']),
        f('ppap_level', 'PPAP 等级', S, False, ['不要求', '1 级', '2 级', '3 级', '4 级', '5 级']),
        f('milestones', '里程碑与交付', SUB, True, children=[
            f('stage_name', '阶段名', T, True), f('milestone_owner', '负责人', T), f('promise_date', '承诺日', D),
            f('milestone_verdict', '验证结论', S, True, ['未交', '待核', '通过', '限用', '驳回'])]),
        f('customer_status', '客户批准状态', S, False, ['待审', '批准', '临时批准', '拒收'])],
        approval='two_level', prt='standard_document', manual='F27',
        flow_hint=fh('peer', 'approve', '技术工艺 ＋ 质量并签 → 质量经理；告知确认：销售、生产、采购', UNTIL['peer'])),
    form('frm_pfmea', '过程风险分析', 'flow_form', '按工序列失效模式、影响、原因、S/O/D；风险顺序数只在「风险顺序数法」下算，行动优先级按受控方法评定，高优先级要补措施（手册 F28）', [
        f('pfmea_no', '分析编号', SN, True), f('material', '产品', T, True), f('project_no', '新品项目编号', T),
        f('method', '方法', S, True, ['企业风险矩阵', '行动优先级法', '风险顺序数法']), f('reviewers', '会审人', T),
        f('rows', '风险行', SUB, True, children=[
            f('process_step', '工序', T, True), f('failure_mode', '失效模式', T, True), f('effect', '影响', T), f('cause', '原因', T),
            f('s', '严重度', N), f('o', '发生度', N), f('d', '探测度', N),
            f('rpn', '风险顺序数', N, False, (), 'IF([method]="风险顺序数法",[s]*[o]*[d],0)'),
            f('ap', '行动优先级', S, True, ['高', '中', '低', '另行评审']), f('action', '应对措施', T), f('action_owner', '措施责任人', T),
            f('high_flag', '高优先级计数', N, False, (), 'IF([ap]="高",1,0)')]),
        f('high_count', '高优先级项数', N, False, (), 'SUM([high_flag])'), f('version', '版本', T, True)],
        approval='two_level', prt='standard_document', manual='F28',
        flow_hint=fh('peer', 'approve', '技术工艺 ＋ 质量并签 → 质量经理', UNTIL['peer']),
        doc_gen=[gen('frm_control_plan', 'approved', '高优先级项数大于 0', [['material', 'material']], '高风险行补成控制计划的工序控制项（手册 L061）')]),
]))

# 引用字段标上 target_form_key：目录排序按它认上下游（OutlinePhase::link），组队时按它改成关联（ExpertTeam）
TARGETS = {
    'gauge_no': 'frm_gauge', 'ncr_no': 'frm_ncr', 'capa_no': 'frm_corrective_action', 'complaint_no': 'frm_customer_complaint',
    'defect_code': 'frm_defect_code', 'outsource_no': 'frm_coating_outsource', 'tool_code': 'frm_tool_product',
    'sampling_plan': 'frm_sampling_plan', 'batch_no': 'frm_batch', 'nc_no': 'frm_nonconformance', 'lot_no': 'frm_inspection_lot',
    'oqc_no': 'frm_outgoing_inspection', 'req_no': 'frm_order_quality_review', 'project_no': 'frm_npi_project',
    'material': 'frm_material', 'supplier': 'frm_supplier', 'customer': 'frm_customer',
}
NAMES = {fm['key']: fm['name'] for m in modules for fm in m['forms']}
for m in modules:
    for fm in m['forms']:
        for fld in fm['fields']:
            target = TARGETS.get(fld['code'])
            # 自己那张表里的同名字段是主键，不是引用
            if target and target != fm['key'] and fld['type'] == 'input_text':
                fld['target_form_key'] = target
                fld['target_form_name'] = NAMES[target]

# F4（HK4 N6）：选了关联记录后要带出的字段 [对方字段 code, 本表字段 code]；生成时进字段基线，模型据此写 fillMappings
FILLS = {
    ('frm_incoming_inspection', 'sampling_plan'): [['std_n', 'sample_qty'], ['std_ac', 'ac']],
    ('frm_incoming_inspection', 'material'): [['grade_no', 'grade_no']],
    # F5（HK5 H8）：校准核查单选了计量编号，带出设备卡上的校准周期（两边都按天）
    ('frm_calibration', 'gauge_no'): [['cal_cycle_days', 'cal_cycle_days']],
}
for m in modules:
    for fm in m['forms']:
        for fld in fm['fields']:
            if (fm['key'], fld['code']) in FILLS:
                assert fld.get('target_form_key'), fld
                fld['fill'] = FILLS[(fm['key'], fld['code'])]

# ───────────────────────── 追问卡 ─────────────────────────
questions = [
    {'key': 'tool_categories', 'title': '你们主要做哪几类刀具？', 'type': 'multiple',
     'options': ['钻头', '丝锥（含挤压丝锥）', '立铣刀', '铰刀', '可转位刀片（含车刀片）', '镗刀（含镗刀杆、微调镗头）', '拉刀', '齿轮滚刀',
                 '超硬刀具（PCD、CBN、PCBN）', '其他铣刀（面铣刀、成形铣刀）', '锯片', '不做刀具，是其他机械零部件'],
     'recommended': ['钻头', '立铣刀', '铰刀'],
     'why': '检验项目按刀具品类组织（手册第 04 章九类矩阵）：钻头看左右半顶角和横刃，丝锥分本体中径和试攻螺纹，立铣刀看逐齿径向差，铰刀看校准部倒锥和鼓形，拉刀逐齿尺寸，滚刀看顶圆跳动和齿距。没选的品类不建对应检验记录；面铣刀、锯片等用通用的逐支逐齿实测单',
     'affects': ['tool_inspection', 'master_data']},
    {'key': 'company_scale', 'title': '工厂规模和分工大概是哪种？', 'type': 'single',
     'options': ['小厂：单厂区，质量主管兼管例外', '中厂：多台磨床多班次，独立质量和计量岗，常态外协', '大厂：多工厂，集团统一管控版本'],
     'recommended': ['中厂：多台磨床多班次，独立质量和计量岗，常态外协'],
     'why': '手册按小厂 18 张、中厂 36 张、大厂 56 张裁剪。平台用精简、标准、完整三档对应：小厂先上检验、不合格、计量和出货这条主线，中厂补齐供方、追溯和变更，大厂再加新品策划和指标口径',
     'affects': ['nonconformance', 'qms_system', 'traceability']},
    {'key': 'outsourced_process', 'title': '涂层、热处理是外协还是自己做？', 'type': 'single',
     'options': ['涂层和热处理都外协', '只有涂层外协', '有自有涂层线和热处理', '产品不需要涂层和热处理'],
     'recommended': ['涂层和热处理都外协'],
     'why': '外协要管送外与回厂对账（未结量不为零不能关单）和炉次装架（一炉多批、见证片判炉批）；自有涂层线按过程检验管',
     'affects': ['tool_outsourcing', 'supplier_quality']},
    {'key': 'sampling_basis', 'title': '检验抽样按什么定？', 'type': 'single',
     'options': ['GB/T 2828.1 一次抽样（含正常、加严、放宽转移）', '关键特性全检、其余抽检', '客户指定方案'],
     'recommended': ['GB/T 2828.1 一次抽样（含正常、加严、放宽转移）'],
     'why': '按 GB/T 2828.1 时，检验批由批量和检验水平自动查出字码，抽样规则表记逐批历史并给出下批严格度；AQL 0.065、0.65、1.0、2.5 四列的方案行可以从手册表直接导入',
     'affects': ['inspection_planning', 'inspection_lot']},
    {'key': 'data_capture', 'title': '测量数据怎么进系统？', 'type': 'single',
     'options': ['人工录入', '量仪导出文件后导入', '已有采集软件或 MES，要求对接'],
     'recommended': ['量仪导出文件后导入'],
     'why': '平台不直接连量仪、不做 MES 实时计数和实时 SPC：人工录入或把量仪导出的 CSV、表格导入逐支逐齿实测单，原始文件挂在单上；需要实时采集时由仪器软件或采集网关负责，平台存结果',
     'affects': ['inspection_lot', 'spc_msa']},
    {'key': 'certification', 'title': '通过了或准备通过哪些体系认证？', 'type': 'single',
     'options': ['ISO 9001', 'IATF 16949（汽车客户）', 'AS9100（航空）', '暂无认证'],
     'recommended': ['ISO 9001'],
     'why': 'IATF 16949 要求新品项目认可、过程风险分析、MSA 和控制计划，会多出新品质量策划模块；只做 ISO 9001 时体系文件、内审和管理评审就够了',
     'affects': ['apqp', 'qms_system', 'spc_msa']},
    {'key': 'inspection_equipment', 'title': '主要有哪些检测设备？', 'type': 'multiple',
     'options': ['刀具测量机（Zoller、Walter 等）', '影像仪', '轮廓仪或粗糙度仪', '螺纹量规和塞规', '硬度计', '涂层测厚仪', '只有卡尺、千分尺等通用量具'],
     'recommended': ['刀具测量机（Zoller、Walter 等）', '影像仪', '硬度计'],
     'why': '设备决定检验项目能测多细（刃口钝圆、半顶角、逐齿径向差要刀具测量机）以及计量设备卡和 MSA 的对象',
     'affects': ['measurement', 'spc_msa']},
    {'key': 'trace_granularity', 'title': '追溯要细到什么程度？', 'type': 'single',
     'options': ['按生产批次', '批次加盘格（含委外炉次）', '单支刀具编号（激光打标）'],
     'recommended': ['批次加盘格（含委外炉次）'],
     'why': '整体硬质合金刀具和汽车客户常要逐支；一般标准刀具按批加盘格和炉次就能在客诉时定位到原料炉号和涂层炉次',
     'affects': ['traceability']},
    {'key': 'tool_special_work', 'title': '除常规检验外，还要管哪些刀具专项？', 'type': 'multiple',
     'options': ['涂层与热处理委外', '试切与寿命验证', '重磨与再涂层服务'],
     'recommended': ['涂层与热处理委外'],
     'why': '这几项是刀具厂区别于一般机加工厂的地方：委外未结量核销、试切寿命（右删失口径）、客户刀具重磨轮次追溯。没有的业务不生成',
     'affects': ['tool_outsourcing', 'tool_cutting_test', 'tool_regrind']},
    {'key': 'customer_report', 'title': '客户对随货资料有什么要求？', 'type': 'single',
     'options': ['只要合格证', '每批要检验报告', '关键客户要逐支或逐齿报告'],
     'recommended': ['每批要检验报告'],
     'why': '决定交付文件记录要签哪几类文件、报告口径和覆盖位置核对；逐齿报告要求逐支逐齿实测单的位置齐全',
     'affects': ['final_qc', 'customer_quality']},
    {'key': 'existing_systems', 'title': '现在已经在用哪些系统？', 'type': 'single',
     'options': ['已有 ERP，质量单独建', '没有系统，ERP 和质量一起建', '只做质量，不需要 ERP'],
     'recommended': ['已有 ERP，质量单独建'],
     'why': '已有 ERP 时物料、客户、供应商从 ERP 导入，这里只补质量字段；一起建时由 ERP 专家和质量专家共用同一份主数据，不重复建',
     'affects': ['master_data', 'traceability']},
]

completeness = []
for m in modules:
    if m['priority'] in ('core', 'recommended'):
        completeness.append({'kind': 'module_required', 'module': m['key']})
for form_key, code in [('frm_incoming_inspection', 'conclusion'), ('frm_incoming_inspection', 'items'), ('frm_first_article', 'items'),
                       ('frm_first_article', 'start_decision'), ('frm_inspection_lot', 'groups'), ('frm_inspection_lot', 'lot_result'),
                       ('frm_measurement', 'items'), ('frm_final_inspection', 'conclusion'), ('frm_outgoing_inspection', 'approve_ship'),
                       ('frm_ncr', 'containment'), ('frm_nonconformance', 'disposition'), ('frm_nonconformance', 'allocations'),
                       ('frm_quality_hold', 'objects'), ('frm_concession', 'expire_time'), ('frm_corrective_action', 'root_cause'),
                       ('frm_customer_complaint', 'received_time'), ('frm_gauge', 'next_cal_date'), ('frm_inspection_standard', 'items')]:
    completeness.append({'kind': 'field_required', 'form': form_key, 'code': code})

glossary = [
    ('QMS', '质量管理体系的信息化：把检验、不合格、纠正措施、计量、追溯串成闭环，而不是几张孤立的检验台账'),
    ('IQC / IPQC / FQC / OQC', '来料检验 / 制程（首件、巡检、末件）/ 成品最终检验 / 出货复核，手册矩阵按这四个阶段标注每个检验项目'),
    ('首件确认', '开批、换型、换装、砂轮修整、程序调整、复机后的首件；许可只在本设备本设置生效，同型号另一台机床不能借用'),
    ('原字码 / 有效字码', 'GB/T 2828.1 表 1 按批量和检验水平查出原字码；遇箭头沿同列找到有方案的行就是有效字码，n、Ac、Re 一起换'),
    ('Ac / Re', '接收数和拒收数：本判组不符合数 d ≤ Ac 接收，d ≥ Re 拒收；本手册三张一次抽样表里 Re 一律等于 Ac+1'),
    ('转移得分', '正常检验时按初检批累计：Ac 为 0 或 1 的方案接收一批加 2 分，Ac ≥2 时用更严一档 AQL 试判仍接收加 3 分，否则清零；满 30 分且生产稳定、负责部门同意才放宽'),
    ('加严 / 放宽 / 暂停', '正常检验最近 5 批里 2 批拒收转加严；加严连续 5 批接收回正常；加严期间累计 5 批拒收暂停；放宽出现一次拒收回正常'),
    ('保护带', '在公差限内侧再让出测量不确定度那一截作接收限，读数落在保护带里判待判而不是合格'),
    ('MRB', '不合格品评审：技术和质量并签，按处置方式和数量分行（挑选 60、返工 30、报废 10），未分配量为零才算评完'),
    ('偏离 / 让步', '偏离是事前允许按偏离要求生产，让步是事后接收已出现的不符合；都要限客户、用途、数量和期限，不改写原判'),
    ('冻结 / 隔离', '冻结是系统里限制领用、转序、发运（立即生效），隔离是现场把实物拉到隔离区；两件事要分别确认'),
    ('返工 / 返修', '返工是恢复到原要求；返修是达到经认可的预期用途，可能仍偏离原要求，必要时要让步许可'),
    ('8D', '八步问题解决法：组队、描述、围堵、根因（发生与流出）、措施、验证、预防、关闭；未达最少观察量不得关闭'),
    ('一次合格率 FPY', '首次加工即符合要求、无须返工返修的不同实物数 ÷ 已有明确首次去向的投入数；返工后合格的只进最终合格率'),
    ('客户确认不良 PPM', '归属于发货队列、去重且已确认的不良实物数 ÷ 同一队列实际发货支数 × 1,000,000；投诉单数、退货数不等于确认不良数'),
    ('MSA / GRR / ndc', '测量系统分析：GRR = √(EV²+AV²)，%GRR ≤10% 可接受、>30% 不可接受；ndc = 1.41×PV÷GRR，一般要求 ≥5'),
    ('Cpk', '过程能力指数：取 (USL−均值) 和 (均值−LSL) 中较小者除以 3σ；≥1.33 一般视为能力充足'),
    ('周刃径向差', '立铣刀各齿径向读数最大减最小，现场常叫刃口跳动；缺一个齿的读数不能判合格'),
    ('倒锥 / 鼓形', '铰刀、钻头校准部向柄部方向直径逐渐减小（μm 每 100mm）；中站高出前后站连线就是鼓形'),
    ('炉次', '涂层或热处理一炉一次；一炉可以装多个工单和材料批，见证片代表整炉判膜厚和附着力'),
    ('右删失', '试切到计划终点刀具仍未失效，只知道寿命不低于已观察加工量，不能当失效样本算平均寿命'),
    ('「大了两丝」', '车间口语：尺寸偏差 0.02 mm；先问是相对名义值还是上限、直径还是半径，再到实测单记原始读数'),
    ('「这齿没数」', '车间口语：应测齿位缺数据；缺测、漏导、实物断齿分别处理，空值不能当零'),
    ('「走特采」', '车间口语：让步接收或让步放行，要开偏离与让步许可，额度不得跨客户挪用'),
    ('「挂红牌，拉隔离区」', '车间口语：实物标识与隔离，系统冻结和现场隔离要分别确认回执'),
    ('「换轮了，再打个首件」', '车间口语：砂轮修整或更换后原首件许可终止，按报工里的设置变化重做首件'),
    ('「表不准了，往前追」', '车间口语：测量设备失准影响调查，追最后可信点以后测过的所有检验批，抽检 12 支影响的是它代表的整批'),
]
glossary = [{'term': t, 'explain': e} for t, e in glossary]

std_print_opts = {'printPurpose': 'document', 'heightMode': 'dynamic', 'repeatHeader': True}
print_templates = [
    {'code': 'inspection_report', 'name': '检验报告',
     'description': '手册 P01：A4 纵向，表头是检验批、样本号、产品、量仪，主体是测点明细（特性、齿号、截面、读数、上下限、判定），底部样本结论和检验员/审核/批准签字',
     'skeleton': {'cols': [90, 150, 90, 150], 'printOptions': std_print_opts, 'blocks': [
         {'type': 'title', 'height': 40, 'fontSize': 17}, {'type': 'header_pairs', 'columns': 2}, {'type': 'subform_table'},
         {'type': 'footer_block'},
         {'type': 'static_text', 'text': '判定依据：有效数值在上下限之间为合格；缺测位置不得判合格；抽样批未抽到的单支只显示所属批的抽样结果。', 'height': 30},
         {'type': 'signature_row', 'labels': ['检验员', '审核', '批准', '日期']}]}},
    {'code': 'quality_certificate', 'name': '出厂合格证',
     'description': '手册 P02：A5 横向随货合格证，一列表头（产品名称、规格型号、批次号、数量、执行标准、检验结论、报告标识）+ 合格声明 + 签发',
     'skeleton': {'cols': [90, 200], 'paper': {'type': 'A5', 'orientation': 'landscape'},
                  'printOptions': {'printPurpose': 'document', 'heightMode': 'dynamic', 'repeatHeader': False}, 'blocks': [
         {'type': 'title', 'height': 40, 'fontSize': 18}, {'type': 'header_pairs', 'columns': 1},
         {'type': 'static_text', 'text': '本产品经检验符合技术要求，准予出厂。', 'height': 30},
         {'type': 'signature_row', 'labels': ['检验员', '签发日期']}]}},
    {'code': 'nc_disposition_sheet', 'name': '不合格处置单',
     'description': '手册 P03：MRB 评审单，表头是处置单号、异常单号、物料、批次、数量、责任方，中间三栏长文（不合格描述 / 原因分析 / 处置意见），处置分配明细，底部多专业会签',
     'skeleton': {'cols': [90, 170, 90, 170], 'printOptions': {'printPurpose': 'document', 'heightMode': 'dynamic', 'repeatHeader': False}, 'blocks': [
         {'type': 'title', 'height': 40, 'fontSize': 17}, {'type': 'header_pairs', 'columns': 2},
         {'type': 'label_rows', 'labelCols': 1, 'rows': [
             {'slot': 'nc_description', 'label': '不合格描述', 'aliases': ['不合格现象', '问题描述'], 'height': 70},
             {'slot': 'cause_analysis', 'label': '原因分析', 'aliases': ['原因', '根本原因'], 'height': 70},
             {'slot': 'disposition_note', 'label': '处置意见', 'aliases': ['评审意见', '处置方式'], 'height': 60}]},
         {'type': 'signature_row', 'labels': ['发起人', '质量工程师', '技术工艺', '质量经理']}]}},
    {'code': 'first_article_report', 'name': '首件报告',
     'description': '手册 P04：A4 横向，表头是工单批、工序、设备、设置号、程序版、触发原因，主体逐项实测明细，底部开工决定、覆盖序号和检验员/质量确认签字',
     'skeleton': {'cols': [90, 150, 90, 150, 90, 150], 'paper': {'type': 'A4', 'orientation': 'landscape'}, 'printOptions': std_print_opts, 'blocks': [
         {'type': 'title', 'height': 40, 'fontSize': 17}, {'type': 'header_pairs', 'columns': 3}, {'type': 'subform_table'},
         {'type': 'footer_block'},
         {'type': 'static_text', 'text': '首件许可只对本设备、本设置号和所列覆盖序号有效；设置变化后须重做首件。', 'height': 26},
         {'type': 'signature_row', 'labels': ['检验员', '质量确认', '生产确认', '日期']}]}},
    {'code': 'eight_d_report', 'name': '8D 报告',
     'description': '手册 P05：表头是编号、项目类型、客户、产品、来源单，主体 D1~D8 八栏长文，底部编制/审核/批准，可直接发给客户',
     'skeleton': {'cols': [90, 170, 90, 170], 'printOptions': {'printPurpose': 'document', 'heightMode': 'dynamic', 'repeatHeader': False}, 'blocks': [
         {'type': 'title', 'height': 40, 'fontSize': 17}, {'type': 'header_pairs', 'columns': 2},
         {'type': 'label_rows', 'labelCols': 1, 'rows': [
             {'slot': 'd1_team', 'label': 'D1 小组成员', 'height': 36}, {'slot': 'd2_problem', 'label': 'D2 问题描述', 'height': 60},
             {'slot': 'd3_containment', 'label': 'D3 临时围堵措施', 'height': 60},
             {'slot': 'root_cause', 'label': 'D4 根本原因', 'aliases': ['根本原因（发生与流出）'], 'height': 70},
             {'slot': 'corrective_action', 'label': 'D5 永久纠正措施', 'aliases': ['永久纠正措施'], 'height': 60},
             {'slot': 'd6_validation', 'label': 'D6 实施与验证', 'height': 60},
             {'slot': 'preventive_action', 'label': 'D7 预防再发', 'aliases': ['预防再发与横向展开'], 'height': 50},
             {'slot': 'd8_closure', 'label': 'D8 关闭与经验', 'height': 40}]},
         {'type': 'signature_row', 'labels': ['编制', '审核', '批准', '日期']}]}},
    {'code': 'material_label', 'name': '物料标签',
     'description': '手册 P06：贴在来料包装上的小标签（建议 80×50 mm，打印设计器里改纸张），一列：物料、原料批或炉号、供应商、实收量、进料结论、检验员',
     'skeleton': {'cols': [70, 150], 'paper': {'type': 'A5', 'orientation': 'landscape'},
                  'printOptions': {'printPurpose': 'detail_label', 'heightMode': 'fixed', 'repeatHeader': False}, 'blocks': [
         {'type': 'title', 'height': 30, 'fontSize': 14}, {'type': 'header_pairs', 'columns': 1}]}},
    {'code': 'finished_label', 'name': '成品标签',
     'description': '手册 P07：成品盒或外箱标签（建议 60×40 mm，外箱 100×70 mm），一列：产品、批次号、数量、质量状态、生产日期',
     'skeleton': {'cols': [60, 140], 'paper': {'type': 'A5', 'orientation': 'landscape'},
                  'printOptions': {'printPurpose': 'detail_label', 'heightMode': 'fixed', 'repeatHeader': False}, 'blocks': [
         {'type': 'title', 'height': 28, 'fontSize': 14}, {'type': 'header_pairs', 'columns': 1}]}},
]


def slot(code, label, aliases, type_='string'):
    return {'code': code, 'label': label, 'aliases': aliases, 'type': type_}


def flow(code, name, kind, priority, schedule, desc, form_key, slots, steps, dataset):
    return {'code': code, 'name': name, 'kind': kind, 'priority': priority, 'schedule': schedule, 'description': desc,
            'source': {'form_key': form_key, 'form_name': NAMES[form_key], 'slots': slots}, 'steps': steps,
            'output': {'name': '输出', 'dataset_name': dataset}}


def month(slot_name):
    return {'name': '月份', 'type': 'string', 'expression': "DATE_FORMAT([{{%s}}],'%%Y-%%m')" % slot_name}


def keep(*pairs):
    out = []
    for p in pairs:
        d = {'slot': p[0], 'as': p[1]}
        if len(p) > 2:
            d['type'] = p[2]
        out.append(d)
    return out


def overdue(code, name, priority, schedule, desc, form_key, slots, keeps, days_expr, days_name, conds, dataset):
    return flow(code, name, 'alert', priority, schedule, desc, form_key, slots,
                [{'type': 'clean', 'name': '列设置', 'keep': keeps, 'formulas': [{'name': days_name, 'type': 'integer', 'expression': days_expr}]},
                 {'type': 'row_filter', 'name': '筛选', 'logic': 'AND', 'conditions': conds}], dataset)


def cond(col, op, val):
    return {'column': col, 'operator': op, 'value': val}


data_flows = [
    flow('iqc_pass_rate_by_supplier', '来料批首次接收率（按供应商）', 'report', 10, 'weekly_mon_1',
         '按月份和供应商统计来料检验批数与接收批数，算 K01 来料批首次接收率；让步、再提交接收不算首次接收（手册 6.7）。',
         'frm_incoming_inspection', {
             'no': slot('inspection_no', '检验单号', ['单号']), 'supplier': slot('supplier', '供应商', ['供应商名称']),
             'date': slot('inspect_date', '检验日期', ['日期'], 'date'), 'conclusion': slot('conclusion', '进料结论', ['结论', '判定'])},
         [{'type': 'clean', 'name': '列设置', 'keep': keep(('no', '检验单号'), ('supplier', '供应商')),
           'formulas': [month('date'), {'name': '接收批', 'type': 'number', 'expression': "IF([{{conclusion}}]='接收',1,0)"}]},
          {'type': 'aggregate', 'name': '分组', 'group': [{'column': '月份', 'type': 'string'}, {'column': '供应商', 'type': 'string'}],
           'metrics': [{'func': 'count', 'column': '检验单号', 'type': 'string', 'as': '来料批次数'},
                       {'func': 'sum', 'column': '接收批', 'type': 'number', 'as': '首次接收批数'}]},
          {'type': 'derive', 'name': '计算接收率', 'formulas': [{'name': '来料批首次接收率', 'type': 'number', 'expression': 'ROUND([首次接收批数]/[来料批次数]*100,2)'}]}],
         '来料批首次接收率'),
    flow('first_article_pass_rate', '首件一次通过率', 'report', 12, 'weekly_mon_1',
         '按月份和工序统计首件次数与一次通过次数（K02），首件通过率低说明换型、调机或程序管理有问题。',
         'frm_first_article', {
             'no': slot('fa_no', '首件单号', ['单号']), 'step': slot('process_step', '工序', ['工序名称']),
             'time': slot('inspect_time', '检验时间', ['日期'], 'date'), 'conclusion': slot('conclusion', '首件结论', ['结论'])},
         [{'type': 'clean', 'name': '列设置', 'keep': keep(('no', '首件单号'), ('step', '工序')),
           'formulas': [month('time'), {'name': '通过', 'type': 'number', 'expression': "IF([{{conclusion}}]='合格',1,0)"}]},
          {'type': 'aggregate', 'name': '分组', 'group': [{'column': '月份', 'type': 'string'}, {'column': '工序', 'type': 'string'}],
           'metrics': [{'func': 'count', 'column': '首件单号', 'type': 'string', 'as': '首件次数'},
                       {'func': 'sum', 'column': '通过', 'type': 'number', 'as': '一次通过次数'}]},
          {'type': 'derive', 'name': '计算通过率', 'formulas': [{'name': '首件一次通过率', 'type': 'number', 'expression': 'ROUND([一次通过次数]/[首件次数]*100,2)'}]}],
         '首件一次通过率'),
    flow('final_pass_rate_monthly', '成品批一次接收率月度趋势', 'report', 14, 'weekly_mon_1',
         '按月份和产品统计原始提交的终检批数、放行批数和不合格数量，看成品质量趋势；再提交批不重复计入。',
         'frm_final_inspection', {
             'no': slot('final_no', '终检单号', ['单号']), 'material': slot('material', '产品', ['物料', '产品名称']),
             'date': slot('inspect_date', '决定日期', ['日期'], 'date'), 'qty': slot('report_qty', '报验量', ['数量'], 'number'),
             'defect': slot('defect_qty', '不合格数量', ['不良数量'], 'number'), 'decision': slot('conclusion', '批决定', ['结论'])},
         [{'type': 'clean', 'name': '列设置', 'keep': keep(('no', '终检单号'), ('material', '产品'), ('qty', '报验量', 'number'), ('defect', '不合格数量', 'number')),
           'formulas': [month('date'), {'name': '放行批', 'type': 'number', 'expression': "IF([{{decision}}]='放行',1,0)"}]},
          {'type': 'aggregate', 'name': '分组', 'group': [{'column': '月份', 'type': 'string'}, {'column': '产品', 'type': 'string'}],
           'metrics': [{'func': 'count', 'column': '终检单号', 'type': 'string', 'as': '终检批数'},
                       {'func': 'sum', 'column': '放行批', 'type': 'number', 'as': '放行批数'},
                       {'func': 'sum', 'column': '报验量', 'type': 'number', 'as': '报验合计'},
                       {'func': 'sum', 'column': '不合格数量', 'type': 'number', 'as': '不合格合计'}]},
          {'type': 'derive', 'name': '计算接收率', 'formulas': [{'name': '批一次接收率', 'type': 'number', 'expression': 'ROUND([放行批数]/[终检批数]*100,2)'}]}],
         '成品批一次接收率月度趋势'),
    flow('defect_pareto', '缺陷柏拉图', 'report', 16, 'weekly_mon_1',
         '按缺陷代码汇总不合格与围堵单的次数和可疑数量，从多到少排就是柏拉图。',
         'frm_ncr', {
             'no': slot('ncr_no', '异常单号', ['单号']), 'defect': slot('defect_code', '缺陷代码', ['缺陷', '缺陷名称']),
             'stage': slot('source_stage', '异常来源', ['来源环节']), 'qty': slot('nc_qty', '可疑总量', ['数量'], 'number')},
         [{'type': 'clean', 'name': '列设置', 'keep': keep(('no', '异常单号'), ('defect', '缺陷'), ('stage', '异常来源'), ('qty', '可疑总量', 'number'))},
          {'type': 'aggregate', 'name': '分组', 'group': [{'column': '缺陷', 'type': 'string'}],
           'metrics': [{'func': 'count', 'column': '异常单号', 'type': 'string', 'as': '发生次数'},
                       {'func': 'sum', 'column': '可疑总量', 'type': 'number', 'as': '数量合计'}]}],
         '缺陷柏拉图'),
    flow('customer_ppm', '客户确认不良 PPM', 'report', 18, 'weekly_mon_1',
         '按月份和客户汇总实发数量与客户确认不良数，K12 PPM = 确认不良 ÷ 实发 × 1,000,000；投诉单数、退货数不算确认不良。',
         'frm_outgoing_inspection', {
             'customer': slot('customer', '交付客户', ['客户']), 'date': slot('ship_date', '发运日期', ['日期'], 'date'),
             'ship': slot('ship_qty', '实发合计', ['实发数量', '数量'], 'number'), 'bad': slot('confirmed_defect_qty', '客户确认不良数', ['不良数'], 'number')},
         [{'type': 'clean', 'name': '列设置', 'keep': keep(('customer', '客户'), ('ship', '实发数量', 'number'), ('bad', '客户确认不良数', 'number')),
           'formulas': [month('date')]},
          {'type': 'aggregate', 'name': '分组', 'group': [{'column': '月份', 'type': 'string'}, {'column': '客户', 'type': 'string'}],
           'metrics': [{'func': 'sum', 'column': '实发数量', 'type': 'number', 'as': '实发合计'},
                       {'func': 'sum', 'column': '客户确认不良数', 'type': 'number', 'as': '不良合计'}]},
          {'type': 'derive', 'name': '计算 PPM', 'formulas': [{'name': 'PPM', 'type': 'number', 'expression': 'IF([实发合计]>0,ROUND([不良合计]/[实发合计]*1000000,0),0)'}]}],
         '客户确认不良PPM'),
    flow('supplier_score_ranking', '供应商评分排名', 'report', 20, 'weekly_mon_1',
         '按供应商汇总评价的综合得分，配合来料首次接收率决定加严、发纠正措施请求或暂停。',
         'frm_supplier_evaluation', {
             'no': slot('eval_no', '评价编号', ['单号']), 'supplier': slot('supplier', '供应商', ['供应商名称']),
             'score': slot('total_score', '综合得分', ['总分', '得分'], 'number'), 'grade': slot('grade', '评定等级', ['等级'])},
         [{'type': 'clean', 'name': '列设置', 'keep': keep(('no', '评价编号'), ('supplier', '供应商'), ('score', '综合得分', 'number'), ('grade', '评定等级'))},
          {'type': 'aggregate', 'name': '分组', 'group': [{'column': '供应商', 'type': 'string'}],
           'metrics': [{'func': 'avg', 'column': '综合得分', 'type': 'number', 'as': '平均得分'},
                       {'func': 'min', 'column': '综合得分', 'type': 'number', 'as': '最低得分'},
                       {'func': 'count', 'column': '评价编号', 'type': 'string', 'as': '评价次数'}]}],
         '供应商评分排名'),
    flow('spc_trend_report', 'SPC 越限与 Cpk 月度汇总', 'report', 22, 'weekly_mon_1',
         '按月份和特性汇总监控记录数、越限点数和平均 Cpk；控制图本身由统计工具出，平台只汇总结果。',
         'frm_spc_monitor', {
             'no': slot('spc_no', '监控编号', ['单号']), 'feature': slot('feature_code', '特性', ['控制特性']),
             'date': slot('record_date', '记录日期', ['日期'], 'date'), 'over': slot('over_count', '越限点数', ['越限'], 'number'),
             'cpk': slot('cpk', 'Cpk', ['过程能力'], 'number')},
         [{'type': 'clean', 'name': '列设置', 'keep': keep(('no', '监控编号'), ('feature', '特性'), ('over', '越限点数', 'number'), ('cpk', 'Cpk', 'number')),
           'formulas': [month('date')]},
          {'type': 'aggregate', 'name': '分组', 'group': [{'column': '月份', 'type': 'string'}, {'column': '特性', 'type': 'string'}],
           'metrics': [{'func': 'count', 'column': '监控编号', 'type': 'string', 'as': '记录数'},
                       {'func': 'sum', 'column': '越限点数', 'type': 'number', 'as': '越限点合计'},
                       {'func': 'avg', 'column': 'Cpk', 'type': 'number', 'as': '平均Cpk'}]}],
         'SPC越限与Cpk月度汇总'),
    flow('quality_cost_report', '质量成本月报', 'report', 24, 'weekly_mon_1',
         '按月份和费用类别汇总确认人民币额与净损失影响额，看内外部失败成本占比；冲销取负，回收冲减抵减净损失。',
         'frm_quality_cost', {
             'date': slot('cost_date', '发生日期', ['日期'], 'date'), 'category': slot('cost_category', '费用类别', ['类别']),
             'gross': slot('amount', '确认人民币额', ['金额'], 'number'), 'net': slot('net_loss', '净损失影响额', ['损失金额'], 'number')},
         [{'type': 'clean', 'name': '列设置', 'keep': keep(('category', '费用类别'), ('gross', '确认人民币额', 'number'), ('net', '净损失影响额', 'number')),
           'formulas': [month('date')]},
          {'type': 'aggregate', 'name': '分组', 'group': [{'column': '月份', 'type': 'string'}, {'column': '费用类别', 'type': 'string'}],
           'metrics': [{'func': 'sum', 'column': '确认人民币额', 'type': 'number', 'as': '费用合计'},
                       {'func': 'sum', 'column': '净损失影响额', 'type': 'number', 'as': '净损失合计'}]}],
         '质量成本月报'),
    flow('patrol_inspection_report', '巡检次数与异常统计', 'report', 26, 'daily_1',
         '按日期和工序统计巡检、末件次数和系统判定不合格的次数，配合检验标准的频次看巡检是否到位。',
         'frm_patrol_inspection', {
             'no': slot('patrol_no', '记录编号', ['单号']), 'step': slot('process_step', '工序', ['工序名称']),
             'actual': slot('actual_time', '实检时刻', ['巡检时间', '日期'], 'date'), 'judge': slot('system_judgement', '系统判定', ['判定'])},
         [{'type': 'clean', 'name': '列设置', 'keep': keep(('no', '记录编号'), ('step', '工序')),
           'formulas': [{'name': '日期', 'type': 'string', 'expression': "DATE_FORMAT([{{actual}}],'%Y-%m-%d')"},
                        {'name': '异常', 'type': 'number', 'expression': "IF([{{judge}}]='不合格',1,0)"}]},
          {'type': 'aggregate', 'name': '分组', 'group': [{'column': '日期', 'type': 'string'}, {'column': '工序', 'type': 'string'}],
           'metrics': [{'func': 'count', 'column': '记录编号', 'type': 'string', 'as': '巡检次数'},
                       {'func': 'sum', 'column': '异常', 'type': 'number', 'as': '异常次数'}]}],
         '巡检次数与异常统计'),
    flow('coating_batch_pass', '委外炉批一次通过率', 'report', 30, 'weekly_mon_1',
         '刀具细分：按月份汇总送外数量、回厂一次合格数和未结量，给涂层、热处理供应商打分。',
         'frm_coating_outsource', {
             'no': slot('outsource_no', '送外单号', ['单号']), 'send': slot('send_total', '外发合计', ['外发量'], 'number'),
             'good': slot('first_pass_qty', '回厂一次合格数', ['合格数'], 'number'), 'open': slot('open_total', '未结合计', ['未结量'], 'number'),
             'date': slot('reconcile_date', '核销日期', ['日期'], 'date')},
         [{'type': 'clean', 'name': '列设置', 'keep': keep(('no', '送外单号'), ('send', '外发量', 'number'), ('good', '一次合格数', 'number'), ('open', '未结量', 'number')),
           'formulas': [month('date')]},
          {'type': 'aggregate', 'name': '分组', 'group': [{'column': '月份', 'type': 'string'}],
           'metrics': [{'func': 'count', 'column': '送外单号', 'type': 'string', 'as': '送外单数'},
                       {'func': 'sum', 'column': '外发量', 'type': 'number', 'as': '外发合计'},
                       {'func': 'sum', 'column': '一次合格数', 'type': 'number', 'as': '一次合格合计'},
                       {'func': 'sum', 'column': '未结量', 'type': 'number', 'as': '未结合计'}]},
          {'type': 'derive', 'name': '计算通过率', 'formulas': [{'name': '委外一次通过率', 'type': 'number', 'expression': 'IF([外发合计]>0,ROUND([一次合格合计]/[外发合计]*100,2),0)'}]}],
         '委外炉批一次通过率'),
    overdue('ncr_overdue_alert', '不合格品超时未处置预警', 11, 'daily_1',
            '列出处置状态未关闭、且登记超过 3 天的不合格品处置单；冻结品久拖不决会被误用或占库。', 'frm_nonconformance', {
                'no': slot('nc_no', '处置单号', ['单号']), 'material': slot('material', '物料', ['产品']), 'batch': slot('batch_no', '批次号', ['批号']),
                'qty': slot('nc_qty', '待处置数量', ['数量'], 'number'), 'status': slot('nc_status', '处置状态', ['状态']),
                'created': slot('report_date', '登记日期', ['日期'], 'date')},
            keep(('no', '处置单号'), ('material', '物料'), ('batch', '批次号'), ('qty', '待处置数量', 'number'), ('status', '处置状态')),
            'DATEDIFF(TODAY(),[{{created}}])', '已登记天数', [cond('处置状态', '!=', '已关闭'), cond('已登记天数', '>', '3')], '不合格品超时未处置预警'),
    overdue('capa_overdue_alert', '纠正措施逾期预警', 13, 'daily_1',
            '列出超过完成期限仍未关闭的纠正预防措施，按逾期天数排查责任人。', 'frm_corrective_action', {
                'no': slot('capa_no', '措施单号', ['单号']), 'owner': slot('owner', '责任人', ['负责人']),
                'due': slot('due_date', '完成期限', ['期限'], 'date'), 'status': slot('capa_status', '状态', ['措施状态'])},
            keep(('no', '措施单号'), ('owner', '责任人'), ('status', '状态')),
            'DATEDIFF(TODAY(),[{{due}}])', '逾期天数', [cond('状态', '!=', '已关闭'), cond('逾期天数', '>', '0')], '纠正措施逾期预警'),
    overdue('gauge_calibration_due_alert', '计量设备到期预警', 15, 'daily_1',
            '列出 30 天内到期或已过期的可用、限用计量设备；过期设备测出的数据不能作为放行依据。', 'frm_gauge', {
                'no': slot('gauge_no', '计量编号', ['编号']), 'name': slot('gauge_name', '名称', ['设备名称']),
                'location': slot('location', '使用部门或位置', ['使用部门', '位置']), 'next': slot('next_cal_date', '下次到期日期', ['到期日期'], 'date'),
                'status': slot('status', '使用限制', ['状态'])},
            keep(('no', '计量编号'), ('name', '名称'), ('location', '使用部门'), ('status', '使用限制')),
            'DATEDIFF([{{next}}],TODAY())', '剩余天数', [cond('使用限制', '!=', '待确认'), cond('使用限制', '!=', '停用'), cond('使用限制', '!=', '封存'), cond('使用限制', '!=', '报废'),
             cond('剩余天数', '<=', '30')], '计量设备到期预警'),
    overdue('complaint_response_alert', '客诉超时未响应预警', 17, 'hourly',
            '列出状态为待响应且受理满 1 天的客诉（按天计）。首次响应慢是客户最在意的。', 'frm_customer_complaint', {
                'no': slot('complaint_no', '客诉编号', ['单号']), 'customer': slot('customer', '投诉客户', ['客户']),
                'received': slot('received_time', '受理时间', ['投诉时间'], 'date'), 'status': slot('status', '状态', ['处理状态']),
                'owner': slot('owner', '质量负责人', ['负责人'])},
            keep(('no', '客诉编号'), ('customer', '客户'), ('status', '状态'), ('owner', '负责人')),
            'DATEDIFF(TODAY(),[{{received}}])', '已过天数', [cond('状态', '=', '待响应'), cond('已过天数', '>=', '1')], '客诉超时未响应预警'),
    overdue('quality_hold_alert', '冻结超时预警', 19, 'daily_1',
            '列出冻结超过 7 天仍未解除的冻结单，冻结拖久了要么误发、要么积压。', 'frm_quality_hold', {
                'no': slot('hold_no', '冻结单号', ['单号']), 'material': slot('material', '物料或产品', ['物料', '产品']),
                'batch': slot('batch_no', '批次号', ['批号']), 'time': slot('hold_time', '控制时点', ['冻结时间', '日期'], 'date'),
                'status': slot('hold_status', '状态', ['冻结状态'])},
            keep(('no', '冻结单号'), ('material', '物料'), ('batch', '批次号'), ('status', '状态')),
            'DATEDIFF(TODAY(),[{{time}}])', '冻结天数', [cond('状态', '!=', '已解除'), cond('冻结天数', '>', '7')], '冻结超时预警'),
    overdue('concession_expiry_alert', '让步许可到期预警', 21, 'daily_1',
            '列出 7 天内到期的有效偏离与让步许可；过期许可不能再核销额度。', 'frm_concession', {
                'no': slot('concession_no', '许可编号', ['单号']), 'material': slot('material', '产品', ['物料']),
                'expire': slot('expire_time', '失效时间', ['到期日期'], 'date'), 'status': slot('status', '状态', ['许可状态'])},
            keep(('no', '许可编号'), ('material', '产品'), ('status', '状态')),
            'DATEDIFF([{{expire}}],TODAY())', '剩余天数', [cond('状态', '=', '有效'), cond('剩余天数', '<=', '7')], '让步许可到期预警'),
]

about = [
    '内置「制造业质量管理专家（QMS）」知识包，手写而非模型生成；行业细分：切削刀具制造（钻头、丝锥、立铣刀、铰刀、可转位刀片、镗刀、拉刀、齿轮滚刀、超硬刀具等）。',
    '主依据：《切削刀具质量管理系统_低代码建库与检验实施手册》（客户提供：F01~F56、九类检验项目矩阵、GB/T 2828.1 抽样表、联动 L001~L095、打印 P01~P07）；',
    '旧蓝图《铣刀与铰刀制造企业质量管理系统业务需求与实施蓝图》作补充；表单上的 manual_ref 标手册编号。设计与取舍见 product/48-刀具质量专家设计.md。',
    '由 resources/experts/tools/mfg_quality_gen.py 生成，改包请改脚本再生成；脚本同时输出 AQL 方案行 CSV（抽样规则表的导入数据）。',
    '',
    '和 ERP 专家的关系：物料档案、客户档案、供应商档案、供应商评价、批次档案、追溯关系、检验标准、不合格品处置、纠正预防措施',
    '与 ERP 专家同名同 key，两位专家一起建系统时 TeamPackComposer 合并成一份，不重复建主数据。',
    '',
    'flow_hint / doc_gen 是给流转设置（R4）和生成规则用的标注，约定同项目管理专家（product/49）。',
]

pack = {'__about': about, 'modules': modules, 'questions': questions, 'completeness_rules': completeness,
        'glossary': glossary, 'print_templates': print_templates, 'data_flows': data_flows}

with open(OUT, 'w', encoding='utf-8') as fh_:
    json.dump(pack, fh_, ensure_ascii=False, indent=2)
    fh_.write('\n')

with open(CSV_OUT, 'w', encoding='utf-8', newline='') as fh_:
    rows = aql_rows()
    w = csv.DictWriter(fh_, fieldnames=list(rows[0].keys()))
    w.writeheader()
    w.writerows(rows)

cnt = {}
for m in modules:
    cnt[m['priority']] = cnt.get(m['priority'], 0) + len(m['forms'])
print('modules', len(modules), 'forms', sum(cnt.values()), cnt, 'flows', len(data_flows), 'questions', len(questions))
