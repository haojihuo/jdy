/**
 * 打包 / 机审扫描报告：问题码 → 中文名与「怎么改」（MK 的 kit：Portable/Report、MarketLinter、LeakScanner、PiiScanner、ContentScanner）。
 * 报告每项形状 {level, code, msg, ref, path}（泄漏扫描另带 file / value / what）。
 *
 * 总控联调清单（MK → MF2）：二维码 purpose=view_single（查看单条）整条不随包导出（QR_VIEW_SINGLE_SKIPPED）；
 * 如果有打印模板通过 qrConfigId 引用了它，那张打印模板导出时报包外引用 EXTERNAL_REF（error，挡住上架）。
 * 这种组合要给明确修复提示：见 qrViewSingleHint / isQrViewSingleRef。
 */

export interface ScanHint {
  name: string;
  /** 所属闸门 */
  gate: 'G1' | 'G2' | 'G3' | 'G4' | 'PACK';
  fix: string;
}

export const GATE_NAMES: Record<string, string> = {
  PACK: '打包',
  G1: '市场规范（G1）',
  G2: '原企业数据残留（G2）',
  G3: '个人信息（G3）',
  G4: '内容安全（G4）',
  G5: '试装（G5）',
  G6: '冒烟（G6）',
  G7: '升级演练（G7）',
  G8: '结构查重（G8）',
};

const H = (name: string, gate: ScanHint['gate'], fix: string): ScanHint => ({ name, gate, fix });

export const SCAN_HINTS: Record<string, ScanHint> = {
  // —— 打包（Portabilizer / PortableRefs / 适配器）——
  EXTERNAL_REF: H('引用了包外对象', 'PACK', '市场包不支持跨包引用：把被引用的对象一起勾选打包，或在原系统里去掉这处引用后重新打包。'),
  EXTERNAL_SYSTEM_REF: H('引用了其他系统', 'PACK', '把被引用系统的对象一起打包，或去掉跨系统引用（关联表单、数据源）。'),
  UNRESOLVED_DEF_REF: H('引用找不到', 'PACK', '被引用的对象已删除或无权读取：在原系统修复引用后重新打包。'),
  DEPARTMENT_CLEARED: H('部门已清空', 'PACK', '上架包不带部门：审批人、发布范围里的部门会被清空，安装时由买家重新绑定。确认不影响使用即可。'),
  DEPT_CONDITION: H('审批条件用到部门', 'PACK', '部门条件安装后会失效，建议改用角色条件。'),
  UNMAPPED_MEMBER: H('成员未归并为角色', 'PACK', '在打包向导「角色归并」一步，把审批人 / 抄送人里的具体成员归到角色上。'),
  PARTNER_MEMBER_REF: H('引用了本企业成员', 'PACK', '把具体成员换成角色，买家安装时再绑定到自己的人。'),
  QR_VIEW_SINGLE_SKIPPED: H('「查看单条」二维码未随包', 'PACK', '这类二维码绑定的是具体记录，不能随包走；买家安装后可自行生成。若有打印模板用到它，见下方 EXTERNAL_REF 的修复提示。'),
  ASSET_NOT_FETCHED: H('附件 / 图片未取到', 'PACK', '检查图片是否仍可访问，或改用平台上传的图片后重新打包。'),
  DATAFACTORY_REF: H('数据工厂引用', 'PACK', '数据工厂引用了未打包的对象，请一起勾选或去掉引用。'),
  MIGRATION_REQUIRED: H('需要数据迁移', 'PACK', '本版本改了字段类型：请在打包向导里声明迁移脚本，否则老客户升级会丢数据。'),
  // —— G1 市场 lint ——
  MULTI_SYSTEM: H('包含多个系统', 'G1', '一个商品只能包含一个系统；拆成多个商品，或做成组合。'),
  MULTI_SERIAL: H('多个流水号字段', 'G1', '一张表单只保留一个流水号字段。'),
  ROLE_UNDECLARED: H('角色未声明', 'G1', '在打包向导「角色」一步声明用到的角色。'),
  ROLE_UNUSED: H('声明了没用到的角色', 'G1', '去掉多余的角色声明。'),
  APPROVER_ROLE_MODE: H('审批人不是角色模式', 'G1', '审批节点请改为「按角色」指定审批人。'),
  CONDITION_FIELD_MISSING: H('审批条件字段缺失', 'G1', '条件里用到的字段已删除，请修改审批条件。'),
  FLOW_FORM_WITHOUT_FLOW: H('流程表单没有流程', 'G1', '给该流程表单配置审批流，或改为普通表单。'),
  FIELD_CODE_DUPLICATE: H('字段编码重复', 'G1', '修改重复的字段编码。'),
  FIELD_CODE_INVALID: H('字段编码不合法', 'G1', '字段编码只能用字母、数字、下划线。'),
  PRINT_OUT_OF_BOUNDS: H('打印元素超出纸张', 'G1', '在打印模板设计里把元素移回纸张范围内。'),
  WIDGET_MISSING_STYLE: H('看板组件缺样式', 'G1', '重新保存一次该看板组件。'),
  DF_FORMULA_FIELD_NOT_SELECTED: H('数据流公式字段未选', 'G1', '在数据流里补选公式用到的字段。'),
  DOCGEN_CYCLE: H('单据转换循环', 'G1', '单据转换规则形成了循环，请断开其中一条。'),
  AI_BINDING_UNPINNED: H('AI 工具绑定未固定', 'G1', '把 AI 小工具一起打包或声明「需另购」。'),
  PUBLISH_SCOPE_CHANGED: H('发布范围改变', 'G1', '确认发布范围的变化是有意为之。'),
  REQUIRES_FIELDS_UNCOVERED: H('模板需求字段未覆盖', 'G1', '模板声明的需求字段要覆盖模板里实际用到的字段。'),
  REQUIRES_FIELD_UNUSED: H('声明了没用到的需求字段', 'G1', '去掉多余的需求字段。'),
  TEMPLATE_EMPTY: H('模板为空', 'G1', '模板里至少要有一个对象。'),
  TEMPLATE_NO_FORM: H('模板没有表单', 'G1', '表单模板至少要包含一张表单。'),
  VERSION_NOT_INCREASED: H('版本号没有增加', 'G1', '新版本号要大于上一版。'),
  VERSION_BUMP_TOO_SMALL: H('版本号升级幅度不够', 'G1', '有破坏性变更时要升主版本号。'),
  VERSION_PATCH_ADDS: H('补丁版本新增了对象', 'G1', '新增对象请升次版本号。'),
  BREAKING_NOT_DECLARED: H('破坏性变更未声明', 'G1', '删字段、改字段类型要在更新日志里声明并升主版本。'),
  // —— G2 泄漏 ——
  LEAK: H('原企业数据残留', 'G2', '包里出现了原企业的 id / 成员 / 部门 / 企业名 / 文件域名：到报告定位的对象里删除或改成占位后重新打包。'),
  // —— G3 个人信息 ——
  PII: H('个人信息', 'G3', '默认值、选项、说明文字里出现手机号 / 身份证 / 邮箱等个人信息，请删除。'),
  PII_PHONE: H('手机号', 'G3', '删除包里的手机号。'),
  PII_IDCARD: H('身份证号', 'G3', '删除包里的身份证号。'),
  PII_EMAIL: H('邮箱', 'G3', '删除包里的邮箱。'),
  // —— G4 内容安全 ——
  EXTERNAL_URL_UNDECLARED: H('未声明的外链', 'G4', '在打包向导「外链声明」里声明该域名，或删除外链；未声明一律驳回。'),
  EXTERNAL_URL_DECLARED: H('已声明的外链', 'G4', '人审会核对外链用途。'),
  EXTERNAL_IMAGE: H('外链图片', 'G4', '图片请上传到平台，不要引用外部地址。'),
  CSS_EXTERNAL_URL: H('样式里的外链', 'G4', '删除样式中的外部 url()。'),
  HTML_INJECTION: H('富文本脚本', 'G4', '删除 <script>、事件属性、javascript: 链接、iframe。'),
  HTML_NOT_WHITELISTED: H('富文本不在白名单', 'G4', '去掉不允许的标签或属性。'),
  SVG_UNSAFE: H('SVG 含脚本', 'G4', '换成不含脚本的 SVG / PNG。'),
  FORMULA_UNSAFE: H('公式不安全', 'G4', '公式只能用白名单函数。'),
  DATAFLOW_SQL_NODE: H('数据流 SQL 节点', 'G4', '市场包不允许自定义 SQL 节点，改用标准节点。'),
  DATAFLOW_SQL_LITERAL: H('数据流写死 SQL', 'G4', '去掉 SQL 里写死的值。'),
  SCHEDULE_TOO_FREQUENT: H('定时过于频繁', 'G4', '定时间隔不得小于平台下限，安装时也会按买家套餐收紧。'),
  PUBLISH_SCOPE_WIDE: H('发布范围过大', 'G4', '默认发布范围请改为「按角色」。'),
  AI_PROMPT_INJECTION: H('提示词注入风险', 'G4', '修改 AI 工具提示词，去掉要求模型忽略规则的内容。'),
  AI_PROMPT_EXFIL: H('提示词外传风险', 'G4', '提示词里不要要求把数据发送到外部。'),
  AI_TOOL_NETWORK: H('AI 工具联网', 'G4', '声明联网用途，平台安全复核。'),
  AI_TOOL_CAP_HIGH: H('AI 单次消耗过高', 'G4', '降低单次最大消耗或拆分工具。'),
  AI_TOOL_UNDECLARED_IO: H('AI 读写未声明', 'G4', '在工具定义里声明读写的字段。'),
};

export function hintOf(code: string | null | undefined): ScanHint | null {
  if (!code) return null;
  if (SCAN_HINTS[code]) return SCAN_HINTS[code];
  if (code.startsWith('PII')) return SCAN_HINTS.PII;
  if (code.startsWith('LEAK')) return SCAN_HINTS.LEAK;
  return null;
}

/** 这条包外引用是不是「打印模板 qrConfigId → 查看单条二维码」 */
export function isQrViewSingleRef(issue: { code?: string; msg?: string | null; ref?: string | null; path?: string | null }): boolean {
  if (issue.code !== 'EXTERNAL_REF') return false;
  const text = `${issue.msg ?? ''} ${issue.path ?? ''}`;
  return /qrConfigId/i.test(text) || /\bqr:/.test(issue.msg ?? '');
}

export const QR_VIEW_SINGLE_FIX =
  '这张打印模板里有一个二维码组件引用了「查看单条」类型的二维码配置。这类二维码绑定的是原企业的具体记录，不能随包导出，所以打印模板出现了包外引用，导出失败。\n' +
  '修复：到「基础设置 → 打印模板」打开这张模板，删除该二维码组件（或改绑「新增数据」「列表」类型的二维码），保存后回到这里重新打包。买家安装后可以自己再加「查看单条」二维码。';

/** 报告里的对象键 → 可读名：form:xx / print:xx / qr:12 / flow:xx */
export function refLabel(ref: string | null | undefined): string {
  if (!ref) return '';
  const [kind, ...rest] = String(ref).split(':');
  const names: Record<string, string> = {
    sys: '系统',
    col: '栏目',
    form: '表单',
    flow: '审批',
    print: '打印模板',
    qr: '二维码',
    df: '数据工厂',
    dash: '看板',
    msg: '消息推送',
    docgen: '单据转换',
    ai: 'AI 工具',
    role: '角色',
  };
  return names[kind] ? `${names[kind]} ${rest.join(':')}` : String(ref);
}
