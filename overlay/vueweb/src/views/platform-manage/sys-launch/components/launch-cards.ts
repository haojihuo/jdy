import type { LaunchField, LaunchItem, LaunchItemCode, LaunchState } from '@/service/api/launch';

/** 上线准备每张卡的说明和表单（纯数据 + 纯函数，node 里可单测）。文案面向不懂技术的人。 */

export interface LaunchFormField {
  key: string;
  label: string;
  /** text 普通输入；secret 短密钥（输入时不显示）；pem 整段粘贴或选文件 */
  kind: 'text' | 'secret' | 'pem';
  placeholder?: string;
  hint?: string;
  optional?: boolean;
}

export interface LaunchCardMeta {
  title: string;
  what: string;
  without: string;
  where: string;
  /** 开通前必须知道的限制，如实写 */
  notes?: string[];
  testText?: string;
  testHint?: string;
  fields?: LaunchFormField[];
}

export const STATE_META: Record<LaunchState, { label: string; type: 'info' | 'warning' | 'success' | 'danger' }> = {
  EMPTY: { label: '未填', type: 'info' },
  UNTESTED: { label: '已填未测', type: 'warning' },
  OK: { label: '正常', type: 'success' },
  PROBLEM: { label: '有问题', type: 'danger' },
  UNKNOWN: { label: '读不到', type: 'info' },
};

export const CARD_META: Record<LaunchItemCode, LaunchCardMeta> = {
  BANK_TRANSFER: {
    title: '对公收款账户',
    what: '客户选「对公转账」时看到的收款户名、开户银行和账号。',
    without: '客户看不到对公转账。微信、支付宝也没开通的话，客户没有办法付款。',
    where: '公司开户许可证或网上银行的「账户信息」，问公司财务最快。',
    notes: ['账号填错会把钱收到别人那里，所以要输入两遍，保存后还要再核对一次才会给客户看到。'],
    testText: '核对并启用',
    testHint: '银行账户没有能自动测试的办法，由你当面核对。不会产生任何转账。',
    fields: [
      { key: 'payee_name', label: '收款户名', kind: 'text', placeholder: '公司全称，和开户资料一模一样' },
      { key: 'payee_account', label: '收款账号', kind: 'text', placeholder: '可以带空格，会自动去掉' },
      { key: 'payee_account_confirm', label: '再输一遍账号', kind: 'text', placeholder: '请对照开户资料重新输入，不要复制上面的' },
      { key: 'payee_bank', label: '开户银行', kind: 'text', placeholder: '例如：中国工商银行' },
      { key: 'payee_branch', label: '开户支行', kind: 'text', placeholder: '例如：北京中关村支行', optional: true },
    ],
  },
  REVIEWER: {
    title: '第二个审核人',
    what: '退款、保证金、佣金这类动钱的操作，必须一个人发起、另一个人复核。',
    without: '这些操作没人能复核，会一直卡在「待审核」。',
    where: '从平台管理员里选。先到「员工与角色」确认对方有自己的账号，不能共用。',
    notes: ['同一个人的两个账号只算一个人。'],
  },
  WECHAT_PAY: {
    title: '微信支付',
    what: '客户用微信扫码，把钱充进企业钱包，付完自动到账。',
    without: '客户看不到微信支付这个选项，其他付款方式不受影响。',
    where: '微信支付商户平台 →「账户中心 → API 安全」。商户号还要在「产品中心」开通 Native 支付，并关联好应用编号。',
    notes: [
      '只支持「微信支付公钥」这种验证方式。商户平台里如果只有「平台证书」，请先在「API 安全」申请微信支付公钥，否则现在接不上。',
      '只支持扫码付款。客户在手机上不能直接跳到微信付款，要用另一台设备显示收款码。',
      'APIv3 密钥要等第一笔真实付款才能确认填得对不对。填错了钱不会丢，系统会自动核对入账，同时这里会显示「有问题」。',
      '退款权限测试不了，正式开放前请先用小额付款退一次。',
    ],
    testText: '测试',
    testHint: '会向微信下一张 1 分钱的单并马上关掉，没人能付它，不会扣款。',
    fields: [
      { key: 'mch_id', label: '商户号', kind: 'text', placeholder: '10 位左右的数字' },
      { key: 'app_id', label: '应用编号（AppID）', kind: 'text', placeholder: 'wx 开头，共 18 位', hint: '已和商户号关联的公众号或小程序的编号。' },
      { key: 'serial_no', label: '商户证书序列号', kind: 'text', placeholder: '40 位数字和字母' },
      { key: 'private_key', label: '商户私钥', kind: 'pem', placeholder: '粘贴 apiclient_key.pem 里的全部内容' },
      { key: 'api_v3_key', label: 'APIv3 密钥', kind: 'secret', placeholder: '正好 32 位' },
      { key: 'public_key_id', label: '微信支付公钥 ID', kind: 'text', placeholder: 'PUB_KEY_ID_ 开头' },
      { key: 'public_key', label: '微信支付公钥', kind: 'pem', placeholder: '粘贴 pub_key.pem 里的全部内容' },
    ],
  },
  ALIPAY: {
    title: '支付宝',
    what: '客户用支付宝扫码，把钱充进企业钱包，付完自动到账。',
    without: '客户看不到支付宝这个选项，其他付款方式不受影响。',
    where: '支付宝开放平台 → 你的应用 →「开发设置 → 接口加签方式」。应用还要开通「当面付」并上线。',
    notes: ['只支持扫码付款。客户在手机上不能直接跳到支付宝付款，要用另一台设备显示收款码。', '加签方式只支持「公钥」，不支持「公钥证书」。选了证书方式的应用，现在接不上。', '退款权限测试不了，正式开放前请先用小额付款退一次。'],
    testText: '测试',
    testHint: '会向支付宝下一张 1 分钱的单并马上关掉，没人能付它，不会扣款。',
    fields: [
      { key: 'app_id', label: '应用编号（AppID）', kind: 'text', placeholder: '16 位数字' },
      { key: 'private_key', label: '应用私钥', kind: 'pem', placeholder: '粘贴生成密钥时保存的「应用私钥」' },
      { key: 'alipay_public_key', label: '支付宝公钥', kind: 'pem', placeholder: '粘贴开放平台显示的「支付宝公钥」', hint: '不是「应用公钥」，两个容易弄混。' },
    ],
  },
  HUIFU: {
    title: '扫码支付（汇付）',
    what: '客户扫一个码，用微信、支付宝或云闪付都能把钱充进企业钱包，付完自动到账。',
    without: '客户看不到「扫码支付」这个选项，其他付款方式不受影响。',
    where: '汇付斗拱控台：「开发设置」里有系统号、产品号，并在那里上传你们的公钥、复制汇付公钥；商户号是开户时给的；托管项目号要在「托管支付」里新建项目后得到。商户还要先开通「托管支付」。',
    notes: [
      '密钥只支持 RSA。「商户私钥」是你们自己生成、并把对应公钥上传到汇付控台的那一把；「汇付公钥」是控台给你们的那一把，两个不要弄混。',
      '付款结果的通知地址会在下单时自动带给汇付，不用在控台另外填。',
      '客户用电脑时扫码付款；在手机上打开付款单时，可以直接点「打开付款页」付款。',
      '退款权限测试不了，正式开放前请先用 0.01 元付款再退一次。',
    ],
    testText: '测试',
    testHint: '会向汇付下一张 0.01 元的单并马上关掉，没人能付它，不会扣款。',
    fields: [
      { key: 'sys_id', label: '系统号（sys_id）', kind: 'text', placeholder: '一串数字，直连商户一般就是自己的商户号' },
      { key: 'product_id', label: '产品号（product_id）', kind: 'text', placeholder: '汇付分配的，例如 YYZY' },
      { key: 'huifu_id', label: '商户号（huifu_id）', kind: 'text', placeholder: '一串数字，开户时生成' },
      { key: 'project_id', label: '托管项目号', kind: 'text', placeholder: '控台「托管支付」里新建项目后的项目号' },
      { key: 'private_key', label: '商户私钥', kind: 'pem', placeholder: '粘贴 RSA 商户私钥的全部内容' },
      { key: 'huifu_public_key', label: '汇付公钥', kind: 'pem', placeholder: '粘贴汇付控台给的「汇付公钥」', hint: '不是你们自己生成的公钥，两个容易弄混。' },
    ],
  },
  MAIL: {
    title: '发信邮箱',
    what: '平台用它给合作伙伴发审核结果、合同到期这类通知。',
    without: '邮件发不出去，对方只能在站内消息里看到。',
    where: '企业邮箱的「设置 → 客户端设置」，打开 SMTP 后会给一个授权码。',
    testText: '发测试邮件',
    testHint: '只发一封测试邮件，不会发给客户。发到了哪个邮箱，测试完会写在这张卡上。',
    fields: [
      { key: 'host', label: '发信服务器', kind: 'text', placeholder: '例如：smtp.exmail.qq.com' },
      { key: 'port', label: '端口', kind: 'text', placeholder: '465 或 587', hint: '不清楚就填 465。' },
      { key: 'username', label: '登录邮箱', kind: 'text', placeholder: '完整的邮箱地址' },
      { key: 'password', label: '授权码', kind: 'secret', placeholder: '多数邮箱要填授权码，不是登录密码' },
      { key: 'from_address', label: '发件人邮箱', kind: 'text', placeholder: '一般和登录邮箱相同' },
      { key: 'from_name', label: '发件人名称', kind: 'text', placeholder: '收件人会看到的名字' },
    ],
  },
  EGRESS_IP: {
    title: '公众号服务器 IP',
    what: '绑定公众号时，要把这些地址加进微信开发者平台的「API IP白名单」。',
    without: '白名单里没有它们，公众号的消息和菜单都会失败。',
    where: '不用你填，由技术人员登记。点「复制」，再到微信开发者平台（developers.weixin.qq.com）「我的业务 → 服务号 → 基础信息」，在「API IP白名单」右边点「编辑」粘贴进去。',
  },
  TEST_COMPANY: {
    title: '演练用测试企业',
    what: '开放新功能前，拿这家企业走一遍完整流程，不影响真实客户。',
    without: '服务商这类功能没法演练，也就不能正式打开。',
    where: '先像客户一样注册一家测试企业，再到「平台管理 → 客户中心」找到它，企业名称下面的 ID 就是企业编号。',
    testText: '检查',
    testHint: '只检查这家企业在不在、能不能用，不改动它。',
    fields: [{ key: 'company_id', label: '企业编号', kind: 'text', placeholder: '数字，客户中心里企业名称下面的 ID' }],
  },
};

/** 卡片上的状态：停用过的写「已停用」，不写「已填未测」 */
export function stateLabel(it: LaunchItem): { label: string; type: 'info' | 'warning' | 'success' | 'danger' } {
  return it.disabled && it.state === 'UNTESTED' ? { label: '已停用', type: 'info' } : STATE_META[it.state];
}

/** 打开表单时的初值：掩码和密钥一律留空（留空 = 不改），只有能完整显示的才带出来 */
export function initialForm(meta: LaunchCardMeta, fields: Record<string, LaunchField>): Record<string, string> {
  const out: Record<string, string> = {};
  (meta.fields ?? []).forEach((f) => {
    const t = fields[f.key]?.text ?? '';
    out[f.key] = f.kind !== 'text' || isMasked(t) ? '' : t;
  });
  return out;
}

export function isMasked(text: string): boolean {
  return text.includes('•') || text === '已填写';
}

/** 已经填过的密钥：告诉用户留空就不变 */
export function fieldPlaceholder(f: LaunchFormField, saved?: LaunchField): string {
  return saved?.filled && (f.kind !== 'text' || isMasked(saved.text)) ? `已填写（${isMasked(saved.text) && saved.text !== '已填写' ? saved.text : '不显示'}），不改就留空` : (f.placeholder ?? '');
}

/** 提交前能在页面上发现的错；其余由后端逐项检查 */
export function checkForm(item: LaunchItemCode, meta: LaunchCardMeta, form: Record<string, string>, saved: Record<string, LaunchField>): Record<string, string> {
  const err: Record<string, string> = {};
  (meta.fields ?? []).forEach((f) => {
    if (f.optional || f.key === 'payee_account_confirm') return;
    if (!form[f.key]?.trim() && !saved[f.key]?.filled) err[f.key] = `请填写${f.label}`;
  });
  if (item === 'BANK_TRANSFER' && form.payee_account?.trim()) {
    const clean = (s = '') => s.replace(/[\s-]+/g, '');
    if (!form.payee_account_confirm?.trim()) err.payee_account_confirm = '请再输一遍账号';
    else if (clean(form.payee_account) !== clean(form.payee_account_confirm)) err.payee_account_confirm = '两次输入的账号不一样，请重新核对';
  }
  return err;
}

/** 账号 4 位一组，方便逐位核对 */
export function groupDigits(no: string): string {
  return no.replace(/(.{4})(?=.)/g, '$1 ');
}

/** 客户现在看到的情况：一句话 */
export function customerText(it: LaunchItem): string {
  if (!['BANK_TRANSFER', 'WECHAT_PAY', 'ALIPAY', 'HUIFU'].includes(it.item) || it.state === 'UNKNOWN') return '';
  if (it.disabled) return '已停用，客户现在看不到';
  if (it.pending_change && it.customer_visible) return '新填的还没启用，客户现在用的仍是上一次的';
  return it.customer_visible ? '客户付款时能看到' : '客户现在看不到';
}

/** 多台服务器里有没有跟上的 */
export function hostsText(it: LaunchItem): string {
  const hosts = it.hosts ?? [];
  if (!hosts.length) return '';
  const bad = hosts.filter((h) => !h.ok || !h.current).length;
  return bad ? `${hosts.length} 台服务器里有 ${bad} 台还没跟上` : `已在 ${hosts.length} 台服务器生效`;
}
