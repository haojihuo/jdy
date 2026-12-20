// 大模型替身的「业务回答」：按提示词认出是哪一步，给出像样的设备维修系统 / 10 张 / 40 张制造企业系统。不联网。
const think = s => s.repeat(1);
const base = ['设备档案','客户档案','供应商档案','物料档案','仓库档案','车间档案','工序档案','车辆档案','项目档案','合同档案'];
const biz = ['采购申请','维修申请','领料申请','销售订单','生产工单','发货单','质检记录','设备点检','保养计划','保养记录','报价申请','入库单','出库单','盘点单','退货申请','返工申请','工时登记','停机记录','能耗登记','安全检查','隐患整改','培训记录','用车申请','派车记录','费用报销','付款申请','开票申请','收款登记','客户拜访','客户投诉'];
export function forms(n) {
  if (n <= 3) return [{ n: '维修申请', flow: true, ref: '设备档案' }, { n: '设备档案', base: true }, { n: '巡检记录', ref: '设备档案' }];
  const b = Math.max(2, Math.floor(n / 4)), B = base.slice(0, b), out = [];
  biz.slice(0, n - b).forEach((x, i) => out.push({ n: x, flow: i % 3 === 0 || /申请|报销/.test(x) && i < 9, ref: B[i % b], prev: i ? biz[i - 1] : '' }));
  B.forEach(x => out.push({ n: x, base: true })); return out;
}
const keyOf = n => 'frm_' + ({ 维修申请: 'repair', 设备档案: 'device', 巡检记录: 'check' }[n] ?? (base.includes(n) ? 'base' + (base.indexOf(n) + 1) : 'biz' + (biz.indexOf(n) + 1)));
const opt = a => a.map(l => ({ label: l, value: l }));
const F = (key, label, type, x = {}) => ({ key, label, type, required: false, ...x });
function fields(name, all) {
  if (name === '设备档案') return [F('device_name', '设备名称', 'input_text', { required: true, span: '1/2' }), F('device_no', '设备编号', 'serial_number', { span: '1/2' }), F('place', '存放位置', 'input_text', { span: '1/2', description: '写到车间和工位' }), F('kind', '设备类型', 'select', { options: opt(['生产', '办公', '运输']), span: '1/2' }), F('buy_date', '购置日期', 'date_time', { format: 'YYYY-MM-DD' }), F('price', '购置金额', 'number', { semantic: 'money' }), F('keeper', '保管人', 'member_picker'), F('remark', '备注', 'textarea')];
  if (name === '维修申请') return [F('repair_no', '维修单号', 'serial_number'), F('device', '维修设备', 'select_data', { required: true, relation: { targetFormKey: keyOf('设备档案'), displayFields: ['设备名称', '设备编号'], fillMappings: [{ from: 'place', to: 'place' }] } }), F('place', '存放位置', 'input_text'), F('level', '紧急程度', 'radio', { required: true, options: opt(['一般', '紧急']), default: '一般' }), F('fee', '预计费用', 'number', { required: true, semantic: 'money' }), F('need_date', '期望完成日期', 'date_time', { format: 'YYYY-MM-DD' }), F('detail', '故障描述', 'textarea', { description: '写清什么时候坏的' }), F('parts', '更换配件', 'subform', { children: [F('part_name', '配件名称', 'input_text', { required: true }), F('part_qty', '数量', 'number'), F('part_price', '单价', 'number', { semantic: 'money' }), F('part_sum', '小计', 'number', { semantic: 'money', formula: '[part_qty] * [part_price]' })] }), F('parts_total', '配件合计', 'number', { semantic: 'money', formula: 'SUM([part_sum])' })];
  if (name === '巡检记录') return [F('check_no', '巡检单号', 'serial_number'), F('device', '巡检设备', 'select_data', { required: true, relation: { targetFormKey: keyOf('设备档案'), displayFields: ['设备名称'], fillMappings: [] } }), F('check_date', '巡检日期', 'date_time', { format: 'YYYY-MM-DD' }), F('result', '巡检结果', 'radio', { options: opt(['正常', '异常']), required: true }), F('items', '检查项目', 'checkbox', { options: opt(['外观', '润滑', '电气', '安全防护']) }), F('photo', '现场照片', 'image_upload'), F('checker', '巡检人', 'member_picker'), F('remark', '备注', 'textarea')];
  const me = all.find(x => x.n === name) ?? { base: true }, short = name.replace(/申请|记录|档案|登记/g, '');
  if (me.base) return [F('name', short + '名称', 'input_text', { required: true }), F('no', short + '编号', 'serial_number'), F('kind', '分类', 'select', { options: opt(['甲类', '乙类', '丙类']) }), F('owner', '负责人', 'member_picker'), F('dept', '所属部门', 'department_picker'), F('phone', '联系电话', 'input_text'), F('start', '启用日期', 'date_time', { format: 'YYYY-MM-DD' }), F('note', '备注', 'textarea')];
  const rs = (me.ref ?? '设备档案').replace('档案', ''), dev = me.ref === '设备档案';
  const o = [F('title', '事项', 'input_text', { required: true }), F('no', '单据编号', 'serial_number'), F('kind', '分类', 'select', { options: opt(['常规', '加急', '补单']) }), F('day', '日期', 'date_time', { format: 'YYYY-MM-DD' }), F('owner', '负责人', 'member_picker'), F('dept', '部门', 'department_picker'), F('phone', '联系电话', 'input_text'),
    F('base', '关联' + rs, 'select_data', { required: true, relation: { targetFormKey: keyOf(me.ref ?? '设备档案'), displayFields: [rs + '名称'], fillMappings: dev ? [] : [{ from: 'phone', to: 'phone' }] } }),
    F('amount', '金额', 'number', { required: true, semantic: 'money' }), F('qty', '数量', 'number'), F('total', '合计', 'number', { semantic: 'money', formula: '[amount] * [qty]' }), F('lines', '明细', 'subform', { children: [F('item', '品名', 'input_text', { required: true }), F('item_qty', '件数', 'number'), F('item_price', '单价', 'number'), F('item_sum', '小计', 'number', { formula: '[item_qty] * [item_price]' })] }), F('files', '附件', 'attachment'), F('note', '说明', 'textarea')];
  if (me.prev && all.some(x => x.n === me.prev)) o.push(F('prev', '上游单据', 'select_data', { relation: { targetFormKey: keyOf(me.prev), displayFields: [me.prev === '维修申请' ? '维修单号' : '事项'], fillMappings: [] } }));
  return o;
}
const num = t => { const m = [...t.matchAll(/(\d+)\s*张/g)].map(x => +x[1]).filter(x => [3, 10, 40].includes(x)); return m[0] ?? 3; };
export function answer(b) {
  const ms = b.messages ?? [], txt = m => typeof m?.content === 'string' ? m.content : JSON.stringify(m?.content ?? ''), sys = ms.filter(m => m.role === 'system').map(txt).join('\n'), user = ms.filter(m => m.role === 'user').map(txt).join('\n'), all = sys + user;
  if (sys.includes('该交给哪位行业专家主导')) return ['route', { expert_code: null, confidence: 0.2, system_type: '设备管理系统', reason: '需求不属于某个行业的整套系统', members: [], uncovered: [] }];
  if (sys.includes('明确要求把一个**新的业务领域**')) return ['expand', { members: [] }];
  if (sys.includes('意图分类器')) { const s = user.split('用户这句话：').pop(); return ['intent', { thinking: '我理解你是想改一下这套系统，我直接改。', intent: /[？?吗]/.test(s) ? 'question' : 'quick_edit', confidence: 0.95, reason: '目标明确' }]; }
  if (sys.includes('【本轮任务：需求澄清】')) { const n = num(user); return ['clarify', { thinking: think('我理解你要把设备从建档、报修到巡检都管起来。报修要不要审批、审批看不看金额，会决定维修申请这张表单的字段和审批流，所以先问清楚这两件事，其余的我按常见做法来安排。'), domain: 'other', app: { name: n === 3 ? '设备管理' : '综合管理' }, summary: '把日常单据和基础资料集中管起来', modules: n === 3 ? [['device', '设备档案'], ['repair', '维修管理'], ['check', '巡检管理']].map(([key, name]) => ({ key, name, description: name, recommended: true, needsApproval: key === 'repair', needsPrint: false })) : [['sale', '采购销售'], ['make', '生产仓储'], ['fin', '行政财务'], ['base', '基础资料']].map(([key, name], i) => ({ key, name, description: name, recommended: true, needsApproval: i < 3, needsPrint: false })), questions: [{ key: 'approve_level', title: '维修和申请类单据要几级审批？', type: 'single', required: true, why: '决定审批流怎么走', options: [{ key: 'amount', label: '主管审，金额大的再加一级', recommended: true }, { key: 'one', label: '只要主管审' }] }, { key: 'photo', title: '巡检要拍照留底吗？', type: 'single', required: false, why: '决定要不要照片字段', options: [{ key: 'yes', label: '要', recommended: true }, { key: 'no', label: '不要' }] }] }]; }
  if (sys.includes('把已经确认的业务模块清单，落成平台里的栏目树') || sys.includes('【本轮任务：只铺一个模块的栏目】')) {
    const n = num(user), fs = forms(n), one = sys.includes('只铺一个模块'), mk = one ? (/key=([a-z_0-9]+)/.exec(user)?.[1] ?? 'device') : '';
    if (n === 3) return ['outline', { thinking: '设备是中心：先有档案，维修和巡检都指向它。维修要花钱，走审批。', app: { name: '设备管理' }, columns: [{ key: 'grp_device', name: '设备管理', node_type: 'group', parent_key: null }, ...fs.map(f => ({ key: keyOf(f.n), name: f.n, node_type: f.flow ? 'flow_form' : 'form', parent_key: 'grp_device', module: keyOf(f.n).slice(4), purpose: f.n, needsPrint: false }))] }];
    const gs = [['sale', '采购销售'], ['make', '生产仓储'], ['fin', '行政财务'], ['base', '基础资料']], bz = fs.filter(f => !f.base), at = f => f.base ? 3 : Math.floor(bz.indexOf(f) * 3 / bz.length), use = gs.map((g, i) => [g, i]).filter(([g]) => !one || g[0] === mk);
    return ['outline', { thinking: '按业务先后分成几块，基础资料单独放，单据都引用它。', app: { name: '综合管理' }, columns: use.flatMap(([g, i]) => [{ key: 'grp_' + g[0], name: g[1], node_type: 'group', parent_key: null }, ...fs.filter(f => at(f) === i).map(f => ({ key: keyOf(f.n), name: f.n, node_type: f.flow ? 'flow_form' : 'form', parent_key: 'grp_' + g[0], module: g[0], purpose: f.n, needsPrint: false }))]) }];
  }
  if (sys.includes('正在为一张具体的业务表单设计字段')) { const name = /本次要设计的表单：(.+)/.exec(user)?.[1].trim() ?? '', n = num(user), sib = (user.match(/frm_[a-z0-9_]+/g) ?? []).length; return ['fields:' + name, { title: name, fields: fields(name, forms(sib > 15 ? 40 : sib > 3 ? 10 : n)) }]; }
  if (sys.includes('【可选的审批骨架')) { const part = (user.split('需要配审批流的流程表单')[1] ?? '').split('全部表单及其字段')[0], ks = [...new Set(part.match(/frm_[a-z0-9_]+/g) ?? [])]; return ['artifacts', { approval_flows: ks.map(k => ({ columnKey: k, patternCode: 'amount_threshold', params: { amountFieldKey: k === 'frm_repair' && !user.includes('frm_biz') && part.includes('fee') ? 'fee' : k === 'frm_repair' ? 'fee' : 'amount', thresholds: [5000, 20000], approverMode: 'deptLeader', deptLeaderLevel: 1 } })), print_templates: [], data_flows: [] }]; }
  if (sys.includes('translate') || sys.includes('翻译成一组结构化操作')) return ['modify', modify(user)];
  if (sys.includes('"relations"')) return ['relations', { relations: [] }];
  return ['other', null];
}
function modify(user) {
  const t = user.split('用户这次的要求：').pop();
  if (/保养/.test(t)) return { thinking: '加一张保养记录，关联设备档案。', reply: '已经把「保养记录」加进清单。', needs_clarification: false, ops: [{ op: 'add_form', key: 'frm_maintain', name: '保养记录', nodeType: 'form', parentKey: 'grp_device', purpose: '记录每次保养' }] };
  return { thinking: '这句话没有说清要改哪里。', reply: '你想改哪张表单的哪个地方？', needs_clarification: true, ops: [] };
}
