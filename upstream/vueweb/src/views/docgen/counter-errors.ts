import { ElMessage, ElMessageBox } from 'element-plus';
import { extractSystemAppErrorMessage } from '@/service/api/system-app';
import { type ShortItem, batchDeleteText, shortageText } from './counter-text';

/** 填单、删单时被「自动加减」拦下：把每一处写清楚，弹窗关掉后填的内容还在。不是这类错误返回 false，由原来的提示接着处理。 */

interface CounterBody {
  code?: string;
  message?: string;
  errors?: unknown;
  data?: { errors?: unknown } | null;
}

const TITLES: Record<string, string> = {
  COUNTER_NOT_ENOUGH: '数量不够，没有保存',
  COUNTER_INVALID_AMOUNT: '数量填得不对，没有保存',
  COUNTER_TARGET_INVALID: '选中的数据不能用，没有保存',
  COUNTER_BUSY: '没有保存，请再点一次',
  COUNTER_PAUSED: '这张表单暂时不能提交',
  COUNTER_SHARE: '这张表单不能从分享链接提交',
  COUNTER_CONFLICT: '别人先改过了，没有保存',
  COUNTER_NO_ANSWER: '没有等到结果',
};
/** 这几种不是填错了，不叫人「回去改」 */
const NOT_FILLED_WRONG = ['COUNTER_BUSY', 'COUNTER_PAUSED', 'COUNTER_SHARE', 'COUNTER_CONFLICT', 'COUNTER_NO_ANSWER'];

function listOf(body: CounterBody): ShortItem[] {
  const raw = body.errors ?? body.data?.errors;
  return Array.isArray(raw) ? raw.filter((x): x is ShortItem => Boolean(x) && typeof x === 'object') : [];
}

/** 单子其实已经存好（或删好），只是另一张表的数稍后才算完：不能说成没保存，不然会重复提交 */
export function isCounterLate(error: unknown): boolean {
  return (error as { response?: { data?: CounterBody } } | null)?.response?.data?.code === 'COUNTER_LATE';
}

/** 全是超过上限的，不能说「不够」；两种都有就都说 */
function overTitle(items: ShortItem[]): string {
  const over = items.filter((x) => x.out === false).length;
  if (!over) return '';
  return over === items.length ? '超过上限，没有保存' : '有的不够，有的超过上限，没有保存';
}

const linesOf = (code: string, items: ShortItem[]) => items.map((x) => (code === 'COUNTER_NOT_ENOUGH' ? shortageText(x) : x.message ?? '')).filter(Boolean);

export function showCounterError(error: unknown, action: 'save' | 'delete' = 'save'): boolean {
  const body = (error as { response?: { data?: CounterBody } } | null)?.response?.data;
  const code = String(body?.code ?? '');
  if (!body || !code.startsWith('COUNTER_')) return false;
  const items = listOf(body);
  const title = (code === 'COUNTER_NOT_ENOUGH' && overTitle(items)) || TITLES[code] || '没有保存';
  const lines = linesOf(code, items);
  const shown = lines.slice(0, 10);
  if (lines.length > shown.length) shown.push(`还有 ${lines.length - shown.length} 处`);
  const text = shown.length ? shown.join('\n') : body.message || (action === 'delete' ? '没有删除，请稍后再试' : '没有保存，请稍后再试');
  ElMessageBox.alert(text, action === 'delete' ? title.replace('没有保存', '没有删除') : title, { type: 'warning', confirmButtonText: action === 'delete' || NOT_FILLED_WRONG.includes(code) ? '知道了' : '知道了，回去改', customStyle: { whiteSpace: 'pre-line' } }).catch(() => undefined);
  return true;
}

/** 断网、超时、网关没等到：请求可能已经办成了，不能说「没有保存」，也不能只给一句英文 */
function isNoAnswer(error: unknown): boolean {
  const e = error as { isAxiosError?: boolean; response?: { status?: number; data?: CounterBody } } | null;
  if (e?.response?.data?.code) return e.response.data.code === 'COUNTER_NO_ANSWER';
  return e?.response ? [502, 503, 504].includes(e.response.status ?? 0) : e?.isAxiosError === true;
}

const recordOf = (error: unknown) => /"mongo_instance_id":"(\w+)"/.exec(String((error as { config?: { data?: unknown } } | null)?.config?.data ?? ''))?.[1] ?? '';
/** 上次没等到结果的那张单：紧接着再存被说「别人改过」，多半就是自己上次已经存好了 */
let unsure = '';

function showUnsure(error: unknown, action: 'save' | 'delete'): boolean {
  const record = recordOf(error);
  const code = (error as { response?: { data?: CounterBody } } | null)?.response?.data?.code;
  const stale = code === 'INSTANCE_STALE' && record !== '' && record === unsure;
  if (!stale) unsure = isNoAnswer(error) ? record : '';
  if (!stale && (!isNoAnswer(error) || code)) return false;
  const text = stale
    ? '上次保存没有等到结果，之后这张单子有了改动：可能就是您上次存好的，也可能是别人改的。请先记下现在填的内容，再重新打开核对。'
    : action === 'delete'
      ? '网络断了或者太慢，可能已经删掉了。请刷新列表看一下。'
      : '网络断了或者太慢，可能已经存好，也可能没有。请先刷新列表看一下，确认没有再提交。';
  ElMessageBox.alert(text, stale ? '可能上次已经存好了' : '没有等到结果', { type: 'warning', confirmButtonText: '知道了' }).catch(() => undefined);
  return true;
}

/** 保存、删除失败时的提示：自动加减拦下的单独说清，其余和原来一样。返回 true 表示其实已经办成，调用处要照成功收尾 */
export function showSaveError(error: unknown, action: 'save' | 'delete' = 'save'): boolean {
  if (isCounterLate(error)) {
    ElMessageBox.alert(extractSystemAppErrorMessage(error), action === 'delete' ? '已经删除' : '已经保存', { type: 'success', confirmButtonText: '知道了' }).catch(() => undefined);
    return true;
  }
  if (showUnsure(error, action)) return false;
  if (!showCounterError(error, action)) ElMessage.error(extractSystemAppErrorMessage(error));
  return false;
}

/** 照常保存了，但有数超出范围，或者有一项由系统计算、没有收 */
export function showCounterWarnings(saved: unknown): void {
  const { counter_warnings: over, counter_ignored: ignored } = (saved ?? {}) as { counter_warnings?: unknown; counter_ignored?: unknown };
  const list = (v: unknown): unknown[] => (Array.isArray(v) ? v : []);
  const text = [
    ...list(over).map((x) => (typeof x === 'string' ? x : shortageText((x ?? {}) as ShortItem))),
    ...list(ignored).map((x) => (x as { message?: string } | null)?.message ?? ''),
  ].filter(Boolean);
  if (text.length) ElMessage({ type: 'warning', message: `${/^已经?保存/.test(text[0]) ? '' : '已保存。'}${text.slice(0, 3).join('；')}`, duration: 8000, showClose: true });
}

/** 批量删除里一条没删成的原因 */
function deleteReason(error: unknown): string {
  const response = (error as { response?: { data?: CounterBody } } | null)?.response;
  if (isNoAnswer(error)) return '没有等到结果，请在列表里看它还在不在';
  const code = String(response?.data?.code ?? '');
  if (!code.startsWith('COUNTER_')) return extractSystemAppErrorMessage(error);
  return linesOf(code, listOf(response!.data!)).slice(0, 3).join('；') || response!.data?.message || '请稍后再试';
}

/** 批量删除：每条各记各的结果（error 为空 = 删成了），列表刷新后调用 */
export function showBatchDeleteResult(results: { name: string; error?: unknown }[]): void {
  const late = results.filter((x) => isCounterLate(x.error)).length;
  const fails = results.filter((x) => x.error && !isCounterLate(x.error)).map((x) => ({ name: x.name, reason: deleteReason(x.error) }));
  if (!late && !fails.length) {
    ElMessage.success('已删除选中数据');
    return;
  }
  const title = !fails.length ? '已经删除' : fails.length === results.length ? '没有删除' : '有的没有删除';
  ElMessageBox.alert(batchDeleteText(results.length, late, fails), title, { type: fails.length ? 'warning' : 'success', confirmButtonText: '知道了', customStyle: { whiteSpace: 'pre-line' } }).catch(() => undefined);
}
