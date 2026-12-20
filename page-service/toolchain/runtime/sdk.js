// 页面 SDK：页面和平台之间唯一的一条路。
// 页面跑在沙箱框架里，连不了网、读不到平台的登录状态；要数据、要平台做事，都是给外面的平台页面发消息，
// 平台页面核对后用访问者自己的登录去问接口，再把结果发回来。每条消息带一个号，回答按号对上。
// 接口说明给写页面的人（和 AI）看的那份在 docs/sdk.md，改了这里要同步。
import { getCurrentInstance, isRef, onBeforeUnmount, ref, shallowRef, unref, watch } from 'vue';

const MARK = 1;
const CALL_TIMEOUT = 30000;
const MIN_REFRESH_SECONDS = 10;

let seq = 0;
const pending = new Map();
const listeners = new Map();

class PageError extends Error {
  constructor(code, message) {
    super(message);
    this.name = 'PageError';
    this.code = code;
  }
}

function post(message) {
  // 外面一层是固定的转发页；它的来源在沙箱里是不透明的，所以目标只能写 '*'。
  // 消息里没有登录凭据（页面本来就拿不到），内容是「要什么数据」这一类。
  window.parent.postMessage(message, '*');
}

function call(method, args, timeout = CALL_TIMEOUT) {
  return new Promise((resolve, reject) => {
    const id = `c${++seq}`;
    const timer = setTimeout(() => {
      pending.delete(id);
      reject(new PageError('TIMEOUT', '平台没有回应，请稍后再试'));
    }, timeout);
    pending.set(id, { resolve, reject, timer });
    post({ __pg: MARK, id, type: 'call', method, args: args === undefined ? null : args });
  });
}

window.addEventListener('message', (event) => {
  if (event.source !== window.parent) return;
  const m = event.data;
  if (!m || typeof m !== 'object' || m.__pg !== MARK) return;
  if (m.type === 'result' && typeof m.id === 'string') {
    const waiting = pending.get(m.id);
    if (!waiting) return;
    pending.delete(m.id);
    clearTimeout(waiting.timer);
    if (m.ok) {
      waiting.resolve(m.data);
    } else {
      const err = m.error && typeof m.error === 'object' ? m.error : {};
      waiting.reject(new PageError(String(err.code || 'FAILED'), String(err.message || '没有成功')));
    }
  } else if (m.type === 'event' && typeof m.name === 'string') {
    for (const fn of listeners.get(m.name) || []) {
      try {
        fn(m.data);
      } catch (e) {
        console.error(e);
      }
    }
  }
});

function on(name, fn) {
  if (!listeners.has(name)) listeners.set(name, new Set());
  listeners.get(name).add(fn);
  return () => listeners.get(name).delete(fn);
}

// 能过 postMessage 的才发：去掉响应式的壳、函数、循环引用
function plain(value) {
  if (value === undefined) return null;
  try {
    return JSON.parse(JSON.stringify(value));
  } catch {
    throw new PageError('BAD_ARGS', '参数里有传不过去的东西（只能是文字、数字、数组、普通对象）');
  }
}

let bootPromise = null;
function boot() {
  if (!bootPromise) {
    bootPromise = call('boot').catch((e) => {
      bootPromise = null;
      throw e;
    });
  }
  return bootPromise;
}

function pad(n) {
  return n < 10 ? `0${n}` : String(n);
}

function toDate(value) {
  if (value instanceof Date) return value;
  if (typeof value === 'number') return new Date(value < 1e11 ? value * 1000 : value);
  if (typeof value === 'string' && value.trim() !== '') {
    const s = value.trim();
    // "2026-12-05 10:00:00" 按本地时间读；带 T 和时区的照原样
    const m = s.match(/^(\d{4})-(\d{1,2})-(\d{1,2})(?:[ T](\d{1,2}):(\d{2})(?::(\d{2}))?)?$/);
    if (m) return new Date(+m[1], +m[2] - 1, +m[3], +(m[4] || 0), +(m[5] || 0), +(m[6] || 0));
    const d = new Date(s);
    return Number.isNaN(d.getTime()) ? null : d;
  }
  return null;
}

export const sdk = {
  /** 现在打开页面的是谁。{ user_id, member_id, name, dept_id, dept_name } */
  me() {
    return boot().then((b) => ({ ...b.viewer }));
  },

  /** 这个页面叫什么、在哪个系统的哪个栏目。{ id, name, system_id, column_id } */
  page() {
    return boot().then((b) => ({ ...b.page }));
  },

  /**
   * 按数据清单取数。name 是清单里数据源的名字；params 只能带清单里登记过的参数，
   * 外加 page、page_size、sort（字段名，前面加 - 是从大到小）、order（asc / desc）。
   * 回 { items, total, page, page_size, has_more, updated_at }。
   */
  query(name, params) {
    return call('query', { source: String(name), params: plain(params || {}) });
  },

  /** 一个数据源有哪些字段。回 [{ name, label, type }]，type 是 text / number / date / member / department / file。 */
  fields(name) {
    return boot().then((b) => {
      const source = (b.sources || []).find((s) => s.key === name);
      if (!source) throw new PageError('UNKNOWN_SOURCE', `数据清单里没有名叫 ${name} 的数据源`);
      return source.fields.map((f) => ({ ...f }));
    });
  },

  /**
   * 打开平台里的东西。页面只说数据源的名字，它读的是哪个栏目由平台按数据清单去认。
   *   sdk.open({ source: 'hazards', record: row._id })  打开这个数据源里的一条记录（平台上弹出只读的查看窗口）
   *   sdk.open({ source: 'hazards' })                    跳到这个数据源读的那个栏目
   *   sdk.open({ column: 187 })                          跳到本系统的另一个栏目（不是数据源的，比如一个仪表盘）
   * 回 { opened: true }；没打开回 { opened: false, reason }——reason 是 no_access（这个人对那张表单没有查看权限）、
   * missing（记录不在了）、preview（预览里不跳转）、failed / unresolved（暂时打不开）。
   * 没打开时平台已经给了提示，页面不用再提示，也不会抛错。
   */
  open(target) {
    const t = target && typeof target === 'object' ? plain(target) : null;
    if (!t || (t.source === undefined && t.column === undefined)) {
      return Promise.reject(new PageError('BAD_ARGS', "没有说要打开什么：sdk.open({ source: '数据源名字', record: 行的 _id })"));
    }
    // 早先的写法 { column, record } 平台还认（已经发布的老版本在用）；新存的版本自检会要求写 source
    return call('open', t);
  },

  /** 在平台上弹一条提示。type：success / warning / error / info（缺省）。 */
  toast(message, type = 'info') {
    return call('toast', { message: String(message), type: String(type) });
  },

  /** 让人确认一下。回 true（确定）/ false（取消）。 */
  confirm(message, options) {
    const o = options && typeof options === 'object' ? options : {};
    return call('confirm', { message: String(message), title: o.title ? String(o.title) : '', ok: o.ok ? String(o.ok) : '', cancel: o.cancel ? String(o.cancel) : '' }, 10 * 60 * 1000);
  },

  /** 全屏 / 退出全屏。不带参数是切换。回现在是不是全屏。 */
  fullscreen(on) {
    return call('fullscreen', { on: on === undefined ? null : !!on });
  },

  /**
   * 每隔几秒做一次（最少 10 秒，写得再小也按 10 秒）。页面不在眼前时不做，回到眼前马上补一次。
   * 回一个函数，调它就停。在组件里用的话组件卸载时自己停。
   */
  autoRefresh(fn, seconds = 30) {
    const every = Math.max(MIN_REFRESH_SECONDS, Number(seconds) || 0) * 1000;
    let stopped = false;
    let missed = false;
    const tick = () => {
      if (stopped) return;
      if (document.hidden) {
        missed = true;
        return;
      }
      Promise.resolve()
        .then(fn)
        .catch((e) => console.error(e));
    };
    const timer = setInterval(tick, every);
    const onShow = () => {
      if (!document.hidden && missed) {
        missed = false;
        tick();
      }
    };
    document.addEventListener('visibilitychange', onShow);
    const stop = () => {
      stopped = true;
      clearInterval(timer);
      document.removeEventListener('visibilitychange', onShow);
    };
    if (getCurrentInstance()) onBeforeUnmount(stop);
    return stop;
  },

  /** 动作（改数据、调 AI 小工具）。这一期没有。 */
  run() {
    return Promise.reject(new PageError('NOT_YET', '动作下一期才有，这一期页面只能看数据'));
  },

  /** 把一个字段的值变成能直接显示的文字：成员、部门显示名字，多个用顿号连起来，空的是空字符串。 */
  text(value) {
    if (value === null || value === undefined) return '';
    if (Array.isArray(value)) return value.map((v) => sdk.text(v)).filter((s) => s !== '').join('、');
    if (typeof value === 'object') {
      if (typeof value.name === 'string') return value.name;
      if (typeof value.label === 'string') return value.label;
      if (typeof value.text === 'string') return value.text;
      if (value.value !== undefined && typeof value.value !== 'object') return String(value.value);
      return '';
    }
    return String(value);
  },

  /** 把一个字段的值变成数字；不是数字回 0。 */
  number(value) {
    const n = typeof value === 'number' ? value : parseFloat(sdk.text(value));
    return Number.isFinite(n) ? n : 0;
  },

  /** 日期字段的值 → 文字。fmt 里的 YYYY MM DD HH mm ss 会被换掉；缺省 'YYYY-MM-DD'。认不出来的原样回。 */
  date(value, fmt = 'YYYY-MM-DD') {
    const d = toDate(value);
    if (!d) return sdk.text(value);
    return fmt
      .replace('YYYY', String(d.getFullYear()))
      .replace('MM', pad(d.getMonth() + 1))
      .replace('DD', pad(d.getDate()))
      .replace('HH', pad(d.getHours()))
      .replace('mm', pad(d.getMinutes()))
      .replace('ss', pad(d.getSeconds()));
  },

  /** 图片 / 附件字段的值 → [{ url, name }]，url 可以直接放进 <img :src>。只有平台文件服务里的文件有地址。 */
  images(value) {
    const list = Array.isArray(value) ? value : value ? [value] : [];
    const out = [];
    for (const item of list) {
      const raw = typeof item === 'string' ? item : item && typeof item === 'object' ? item.url || item.access_url || item.path : null;
      if (typeof raw !== 'string') continue;
      // 存的可能是带域名的完整地址（域名还可能是旧的）：只认文件服务那一段路径，一律从本站取
      const at = raw.indexOf('/storage/');
      if (at < 0) continue;
      const path = raw.slice(at).split('#')[0];
      out.push({ url: path, name: item && typeof item === 'object' && typeof item.name === 'string' ? item.name : '' });
    }
    return out;
  },

  /** 平台那边的事件。现在只有 'refresh'（用户点了平台上的刷新）。回一个取消的函数。 */
  on,
};

/**
 * 在组件里取数的省事写法：
 *   const { items, total, loading, error, reload } = useQuery('hazards', () => ({ keyword: keyword.value, page: page.value }), { refresh: 30 });
 * params 可以是普通对象、ref、或者一个返回对象的函数；里面用到的值变了会自动重新取（隔 250 毫秒，连着改只取最后一次）。
 * refresh：每隔几秒自动重新取（最少 10 秒），不写就不自动取。immediate：false 时不马上取，等调 reload()。
 */
export function useQuery(name, params, options) {
  const o = options && typeof options === 'object' ? options : {};
  const data = shallowRef(null);
  const items = shallowRef([]);
  const total = ref(0);
  const loading = ref(false);
  const error = ref(null);
  let turn = 0;

  const current = () => {
    const p = typeof params === 'function' ? params() : unref(params);
    return p && typeof p === 'object' ? p : {};
  };

  async function reload(silent = false) {
    const mine = ++turn;
    if (!silent) loading.value = true;
    try {
      const result = await sdk.query(name, current());
      if (mine !== turn) return data.value; // 后发的先到了：旧的不要
      data.value = result;
      items.value = result.items;
      total.value = result.total;
      error.value = null;
      return result;
    } catch (e) {
      if (mine === turn) error.value = e && e.message ? e.message : '取数没有成功';
      return null;
    } finally {
      if (mine === turn) loading.value = false;
    }
  }

  if (typeof params === 'function' || isRef(params) || (params && typeof params === 'object')) {
    let timer = null;
    const stop = watch(
      () => JSON.stringify(current()),
      () => {
        clearTimeout(timer);
        timer = setTimeout(() => reload(), 250);
      },
    );
    if (getCurrentInstance()) {
      onBeforeUnmount(() => {
        clearTimeout(timer);
        stop();
      });
    }
  }
  if (o.refresh) sdk.autoRefresh(() => reload(true), o.refresh);
  const off = on('refresh', () => reload());
  if (getCurrentInstance()) onBeforeUnmount(off);
  if (o.immediate !== false) reload();

  return { data, items, total, loading, error, reload };
}

/** 运行库自己用的（frame.js）：告诉平台页面装好了 / 出错了。页面不要调。 */
export const __internal = { call, boot, post, MARK };
