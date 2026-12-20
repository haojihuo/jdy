/**
 * 说人话（product/41 第 6 节）：界面上给普通用户看的字，不出现表单、字段、控件、审批流、驾驶舱这类词。
 *
 * AI 说的话由服务端换好（ai-service PlainReply，接口里 content 是换过的，tech_content 是原话）；
 * 这里管的是前端自己拼的字：进度提示、改动说明、右侧面板标题。两边用同一张词表的思路，前端只放界面上会出现的那几个。
 *
 * 「看技术细节」开关见 use-tech-details.ts。
 */

/** 整句先换（进度提示里固定的几句），再按词换。长的在前 */
const PHRASES: Array<[string, string]> = [
  ['正在生成表单字段', '正在设计每张单据要填的内容'],
  ['表单字段生成完成', '每张单据要填的内容设计好了'],
  ['正在打通表单关联', '正在把单据之间连起来'],
  ['表单关联已打通', '单据之间已经连好'],
  ['跨表单关联', '单据之间的引用'],
  ['正在配置审批流与打印模板', '正在设置审批和打印样式'],
  ['审批流与打印模板配置完成', '审批和打印样式设置好了'],
  ['打印模板与审批流', '打印样式和审批'],
  ['打印模板', '打印样式'],
];

const WORDS: Array<[string, string]> = [
  ['流程表单', '要审批的单据'],
  ['子表单', '明细'],
  ['明细表', '明细'],
  ['表单字段', '填写项'],
  ['表单', '单据'],
  ['字段类型', '填写方式'],
  ['字段', '填写项'],
  ['控件类型', '填写方式'],
  ['控件属性', '这一项怎么填'],
  ['控件', '填写项'],
  ['单行文本', '文字'],
  ['多行文本', '多行文字'],
  ['下拉框', '选项'],
  ['下拉', '选项'],
  ['审批流程', '审批'],
  ['审批流', '审批'],
  ['审批节点', '审批步骤'],
  ['节点', '步骤'],
  ['数据驾驶舱', '经营看板'],
  ['驾驶舱', '经营看板'],
  ['仪表盘', '看板'],
  ['数据工厂报表', '统计'],
  ['数据流', '统计'],
  ['栏目', '菜单'],
  ['行业蓝本', '行业常见做法'],
  ['蓝本', '行业常见做法'],
  ['版式', '样式'],
  ['数据隔离', '按人分开看数据'],
];

/** 换成业务话。keep 是用户自己说过的话：他说过的词不换 */
export function plainText(text: string, keep = ''): string {
  if (!text) return text;
  let out = text;
  PHRASES.forEach(([from, to]) => {
    if (!keep.includes(from)) out = out.split(from).join(to);
  });
  // 按词换：一次扫过去，长的优先，换过的字不会被再换一次
  const words = WORDS.filter(([from]) => !keep || !WORDS.some(([w]) => keep.includes(w) && (from.includes(w) || w.includes(from)))).sort((a, b) => b[0].length - a[0].length);
  if (!words.length) return out;
  const pattern = new RegExp(words.map(([from]) => from.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('|'), 'g');
  const map = new Map(words);
  return out.replace(pattern, (hit) => map.get(hit) ?? hit).replace(/单单据/g, '单');
}

/** 企业管理员（不含企业主 / 超管：老板正是要听业务话的人）或服务商，默认打开「看技术细节」 */
export function defaultsOn(identity: unknown, isOwner: unknown, isPartner: boolean): boolean {
  if (isPartner) return true;
  if (isOwner === true || identity === 'super_admin' || identity === '企业超级管理员') return false;
  return identity === '管理员' || identity === 'admin';
}
