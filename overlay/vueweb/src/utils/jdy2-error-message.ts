import type { App } from 'vue';
import { ElMessage } from 'element-plus';

/**
 * 统一的「异常 → 给用户看的中文提示」（审计 Z-178 / UI-09）。
 *
 * 为什么要有这一层：各页面原来普遍写 `e?.response?.data?.message || e?.message || '…'`，
 * 后端字段缺失或前端代码自身出错时，`TypeError: x.map is not a function`、
 * `C.providers is not iterable` 这类混淆后的英文原文会直接弹给用户。
 *
 * 规则（宁可显示兜底文案，也不把开发信息给用户看）：
 * 1. 后端回包里的 `errors`（Laravel 校验）/ `message` 只有「含中文、且不像异常堆栈」时才采用；
 * 2. 有 HTTP 状态码时按状态码给通用说明（401/403/404/409/413/422/429/5xx）；
 * 3. 没有回包的网络错误、超时给网络提示；
 * 4. 前端自己抛的 Error 只在消息含中文时采用（各 API 文件习惯 `throw new Error('中文提示')`）；
 *    TypeError / SyntaxError / RangeError / ReferenceError 一律用兜底文案；
 * 5. 原始错误一律 console.error 留给排障，不进界面。
 *
 * 只做公共层；35 个 API 文件里各自的错误提取函数不逐个替换，新代码请直接用 jdy2ErrorMessage。
 */

const CJK = /[㐀-鿿]/;
/** 看起来是服务端异常 / 堆栈 / SQL 原文的，不给用户看 */
const LOOKS_TECHNICAL =
  /SQLSTATE|Exception|Stack trace|stack trace|Traceback|\bat [\w$.]+ \(|\/var\/www|\/opt\/|\.php\b|undefined|null|is not (a function|iterable|defined)|Cannot read propert/i;
const MAX_LEN = 200;

const PROGRAMMING_ERRORS = ['TypeError', 'SyntaxError', 'RangeError', 'ReferenceError', 'URIError', 'EvalError'];

interface ResponseLike {
  status?: number;
  data?: unknown;
}

function asRecord(value: unknown): Record<string, unknown> | null {
  return value && typeof value === 'object' ? (value as Record<string, unknown>) : null;
}

/** 是否可以原样展示给用户 */
export function isUserFacingText(text: unknown): text is string {
  if (typeof text !== 'string') return false;
  const s = text.trim();
  if (!s || s.length > MAX_LEN) return false;
  if (!CJK.test(s)) return false;
  return !LOOKS_TECHNICAL.test(s);
}

function messageFromBody(data: unknown): string | null {
  const body = asRecord(data);
  if (!body) return isUserFacingText(data) ? (data as string).trim() : null;

  // Laravel 校验错误：{ message, errors: { field: ['…'] } }，字段级提示比总述更具体
  const errors = asRecord(body.errors);
  if (errors) {
    for (const value of Object.values(errors)) {
      const first = Array.isArray(value) ? value[0] : value;
      if (isUserFacingText(first)) return first.trim();
    }
  }
  for (const key of ['message', 'msg', 'error', 'detail']) {
    const v = body[key];
    if (isUserFacingText(v)) return v.trim();
  }
  return null;
}

function messageFromStatus(status: number): string | null {
  if (status === 401) return '登录已过期，请重新登录';
  if (status === 403) return '没有权限执行此操作，请联系企业管理员';
  if (status === 404) return '请求的内容不存在或已被删除';
  if (status === 409) return '数据已被其他人修改，请刷新后重试';
  if (status === 413) return '上传的内容过大';
  if (status === 422) return '提交的内容不符合要求，请检查后重试';
  if (status === 429) return '操作太频繁，请稍后再试';
  if (status >= 500) return '服务暂时不可用，请稍后重试';
  return null;
}

/**
 * 把任意异常转成一句可以给用户看的中文提示。
 *
 * @param error 捕获到的异常（axios 错误、Error、字符串都可以）
 * @param fallback 无法给出具体原因时显示的文案，应写清「做什么失败了」
 */
export function jdy2ErrorMessage(error: unknown, fallback = '操作失败，请稍后重试'): string {
  if (error === null || error === undefined) return fallback;

  if (typeof error === 'string') return isUserFacingText(error) ? error.trim() : fallback;

  const err = asRecord(error);
  if (!err) return fallback;

  const response = asRecord(err.response) as ResponseLike | null;
  if (response) {
    const fromBody = messageFromBody(response.data);
    if (fromBody) return fromBody;
    const fromStatus = typeof response.status === 'number' ? messageFromStatus(response.status) : null;
    if (fromStatus) return fromStatus;
    return fallback;
  }

  // axios 没拿到回包：超时 / 断网 / 被取消
  const code = typeof err.code === 'string' ? err.code : '';
  if (code === 'ECONNABORTED' || code === 'ETIMEDOUT') return '请求超时，请稍后重试';
  if (code === 'ERR_NETWORK' || err.isAxiosError === true) return '网络连接异常，请检查网络后重试';

  const name = typeof err.name === 'string' ? err.name : '';
  if (PROGRAMMING_ERRORS.includes(name)) {
    // 前端代码自身的问题：原文留在控制台，界面只给兜底
    // eslint-disable-next-line no-console
    console.error('[jdy2]', error);
    return fallback;
  }

  if (isUserFacingText(err.message)) return (err.message as string).trim();
  return fallback;
}

/** 形如 [{ message, field }, …] 的 async-validator 字段错误列表 */
function isFieldErrorList(value: unknown): boolean {
  return (
    Array.isArray(value) &&
    value.length > 0 &&
    value.every((item) => {
      const rec = asRecord(item);
      return Boolean(rec) && typeof rec!.message === 'string' && 'field' in rec!;
    })
  );
}

/**
 * Element Plus / async-validator 表单校验失败的拒绝值。
 * 校验没过时字段下面已经显示了红字提示，不是程序异常；`await formRef.validate()` 没 catch 时会冒到这里。
 * 形态：`false`；`{ 字段名: [{ message, field }] }`；`{ errors: [...], fields: {...} }`。
 */
function isFormValidationRejection(error: unknown): boolean {
  if (error === false) return true;
  const err = asRecord(error);
  if (!err || error instanceof Error) return false;
  if (isFieldErrorList(err.errors) && asRecord(err.fields)) return true;
  const values = Object.values(err);
  return values.length > 0 && values.every(isFieldErrorList);
}

/** ElMessageBox 取消、axios 取消、表单校验没过这类「不是错误」的拒绝值 */
function isBenignRejection(error: unknown): boolean {
  if (error === 'cancel' || error === 'close') return true;
  if (isFormValidationRejection(error)) return true;
  const err = asRecord(error);
  if (!err) return false;
  const name = typeof err.name === 'string' ? err.name : '';
  return name === 'AbortError' || name === 'CanceledError' || err.__CANCEL__ === true;
}

let lastToastAt = 0;
/** 同一时间段里多个组件连续出错时只弹一次，避免满屏提示 */
const TOAST_INTERVAL_MS = 5000;

/**
 * 全局兜底：组件 setup / 渲染 / 侦听器 / 事件处理里没被捕获的异常。
 * 原文写控制台；界面只提示「页面出现异常」，不展示英文原文。
 */
export function setupJdy2ErrorHandler(app: App): void {
  app.config.errorHandler = (error, _instance, info) => {
    if (isBenignRejection(error)) return;
    // eslint-disable-next-line no-console
    console.error('[jdy2] 未捕获的页面异常', info, error);
    // 复核 R3-19：接口错误（带 response 或 axios 标记）多半已由页面自己提示过再往外抛，
    // 这里再弹一次会重复；只有前端自身的异常才给统一提示。
    const rec = asRecord(error);
    if (rec && (asRecord(rec.response) || rec.isAxiosError === true)) return;
    const now = Date.now();
    if (now - lastToastAt < TOAST_INTERVAL_MS) return;
    lastToastAt = now;
    ElMessage.error('页面出现异常，部分内容可能没有正确显示，请刷新后重试');
  };
}
