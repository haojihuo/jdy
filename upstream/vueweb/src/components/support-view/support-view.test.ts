/**
 * Y3 代查看前端纯函数测试。跑法（vueweb 目录）：npx tsx --test src/components/support-view/support-view.test.ts
 * 守护：代查看标签页里 token 只在内存、读写只碰 sessionStorage 的 sv_ 前缀、员工本人 localStorage 不被读到 token / 不被写；
 * 退出清干净；倒计时与打码；路由 meta。
 */
import assert from 'node:assert/strict';
import { test } from 'node:test';

class MemStorage {
  m = new Map<string, string>();
  get length() {
    return this.m.size;
  }
  key(i: number) {
    return [...this.m.keys()][i] ?? null;
  }
  getItem(k: string) {
    return this.m.has(k) ? (this.m.get(k) as string) : null;
  }
  setItem(k: string, v: string) {
    this.m.set(k, String(v));
  }
  removeItem(k: string) {
    this.m.delete(k);
  }
  clear() {
    this.m.clear();
  }
}

const local = new MemStorage();
const session = new MemStorage();
(globalThis as any).window = { sessionStorage: session, localStorage: local };

function store(backing: MemStorage, prefix: string) {
  return {
    set(k: string, v: unknown) {
      backing.setItem(prefix + k, JSON.stringify(v));
    },
    get(k: string) {
      const r = backing.getItem(prefix + k);
      return r === null ? null : JSON.parse(r);
    },
    remove(k: string) {
      backing.removeItem(prefix + k);
    },
    clear() {
      backing.clear();
    },
  };
}

test('代查看标签页：token 只在内存，写只落 sessionStorage，员工本人登录态不动', async () => {
  const m = await import('./support-session');
  const stg = m.jdy2SupportAwareStorage<any>(store(local, 'SOY_'), store(session, 'SOY_sv_'), 'SOY_');
  local.setItem('SOY_token', JSON.stringify('staff-own-token'));
  local.setItem('SOY_themeColor', JSON.stringify('#f00'));
  // 非代查看：完全是原来的 localStg
  assert.equal(stg.get('token'), 'staff-own-token');
  assert.equal(m.isSupportMode(), false);
  assert.equal(m.ownStaffToken('SOY_'), 'staff-own-token');

  m.startSupportSession('jdy2sv_xxx', { session_id: 5, company_id: 12, staff_name: '张三', expires_at: new Date(Date.now() + 3600_000).toISOString() }, 'SOY_');
  assert.equal(m.isSupportMode(), true);
  assert.equal(stg.get('token'), 'jdy2sv_xxx');
  assert.equal(m.supportToken(), 'jdy2sv_xxx');
  assert.equal(stg.get('companyId'), 12);
  stg.set('token', 'jdy2sv_rotated');
  stg.set('userInfo', { a: 1 });
  assert.equal(stg.get('token'), 'jdy2sv_rotated');
  assert.equal(local.getItem('SOY_token'), JSON.stringify('staff-own-token'), '员工本人 token 不被覆盖');
  assert.equal(local.getItem('SOY_userInfo'), null);
  assert.equal([...session.m.values()].some(v => v.includes('jdy2sv_')), false, 'sessionStorage 里没有只读 token');
  assert.equal(stg.get('themeColor'), '#f00', '偏好类键回退读本人设置');
  stg.clear();
  assert.equal(m.isSupportMode(), false);
  assert.equal(m.hasSupportToken(), false);
  assert.equal(local.getItem('SOY_token'), JSON.stringify('staff-own-token'));
  assert.equal([...session.m.keys()].filter(k => k.startsWith('SOY_sv_')).length, 0);
});

test('倒计时与员工打码', async () => {
  const m = await import('./support-session');
  const now = Date.now();
  assert.equal(m.formatSupportRemaining(m.supportRemainingMs({ session_id: 1, company_id: 2, expires_at: new Date(now + 52 * 60_000 + 5000).toISOString() }, now)), '52 分钟');
  assert.equal(m.formatSupportRemaining(2 * 3600_000 + 5 * 60_000), '2 小时 5 分');
  assert.equal(m.formatSupportRemaining(0), '已到期');
  assert.equal(m.formatSupportRemaining(null), '');
  assert.equal(m.maskStaff('张三'), '平台客服 张*');
  assert.equal(m.maskStaff(''), '平台客服');
});

test('路由 meta：进入页 constant 隐藏，两页走服务端菜单', async () => {
  const { supportViewRoutePatches } = await import('./support-routes');
  const by = Object.fromEntries(supportViewRoutePatches.map(p => [p.name, p.meta]));
  assert.equal(by['support-enter']?.constant, true);
  assert.equal(by['support-enter']?.hideInMenu, true);
  assert.equal(by['platform-manage_support-view']?.requiresServerMenu, true);
  assert.equal(by['org-security_support-grants']?.requiresServerMenu, true);
});
