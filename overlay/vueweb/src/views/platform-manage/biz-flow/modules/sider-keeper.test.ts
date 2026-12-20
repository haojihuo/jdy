import assert from 'node:assert/strict';
import test from 'node:test';
import { createSiderKeeper } from './sider-keeper';

/** 照 store/modules/app/index.ts 的手机端逻辑搭一个假的 appStore */
function setup(collapse = false, mobile = false) {
  const jobs: (() => void)[] = [];
  const s = { collapse, mobile, backup: null as boolean | null };
  const sets: boolean[] = [];
  const change = (v: boolean) => {
    if (s.collapse === v) return;
    s.collapse = v;
    keeper.siderChanged(v);
  };
  const keeper = createSiderKeeper({
    get: () => s.collapse,
    set: (v) => {
      sets.push(v);
      change(v);
    },
    isMobile: () => s.mobile,
    patchMobileBackup: (v) => {
      s.backup = v;
    },
    defer: (fn) => jobs.push(fn),
  });
  const resize = (to: boolean) => {
    s.mobile = to;
    keeper.mobileChanged(to);
    if (to) {
      s.backup = s.collapse;
      change(true);
    } else if (s.backup !== null) {
      change(s.backup);
      s.backup = null;
    }
    jobs.splice(0).forEach((fn) => fn());
  };
  return { s, sets, keeper, change, resize };
}

test('进来收起，离开恢复；重复触发不会重复保存', () => {
  const { s, sets, keeper } = setup();
  keeper.enter();
  keeper.enter();
  assert.equal(s.collapse, true);
  keeper.leave();
  keeper.leave();
  assert.equal(s.collapse, false);
  assert.deepEqual(sets, [true, false]);
});

test('缓存的页面再次进入，还会收起和恢复', () => {
  const { s, keeper } = setup();
  for (let i = 0; i < 2; i += 1) {
    keeper.enter();
    assert.equal(s.collapse, true);
    keeper.leave();
    assert.equal(s.collapse, false);
  }
});

test('本来就是收起的，离开后仍然收起', () => {
  const { s, sets, keeper } = setup(true);
  keeper.enter();
  keeper.leave();
  assert.equal(s.collapse, true);
  assert.deepEqual(sets, []);
});

test('用户在页面里点开过：不再收起，离开也不改', () => {
  const { s, sets, keeper, change } = setup();
  keeper.enter();
  change(false);
  keeper.leave();
  assert.equal(s.collapse, false);
  keeper.enter();
  assert.equal(s.collapse, false);
  change(true);
  keeper.leave();
  assert.equal(s.collapse, true, '用户最后自己收起的，离开后保持');
  assert.deepEqual(sets, [true]);
});

test('在别的页面点开、收起左侧栏，不算在这个页面里点过', () => {
  const { s, keeper, change } = setup();
  keeper.enter();
  keeper.leave();
  change(true);
  change(false);
  keeper.enter();
  assert.equal(s.collapse, true);
});

test('手机上不插手：打开菜单再离开，状态原样', () => {
  const { s, sets, keeper, change } = setup(true, true);
  keeper.enter();
  change(false);
  keeper.leave();
  assert.equal(s.collapse, false);
  assert.deepEqual(sets, []);
});

test('宽屏进来、缩到手机宽度后离开：不会弹出手机菜单，回到宽屏恢复展开', () => {
  const { s, keeper, resize } = setup();
  keeper.enter();
  resize(true);
  keeper.leave();
  assert.equal(s.collapse, true);
  resize(false);
  assert.equal(s.collapse, false);
});

test('手机宽度进来、拉回宽屏：appStore 还原成展开后再收起，离开时恢复展开', () => {
  const { s, keeper, resize } = setup();
  resize(true);
  keeper.enter();
  resize(false);
  assert.equal(s.collapse, true);
  keeper.leave();
  assert.equal(s.collapse, false);
});
