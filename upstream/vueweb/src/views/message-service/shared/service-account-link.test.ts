import assert from 'node:assert/strict';
import test from 'node:test';
import { navigateActionUrl } from './navigate-action-url';
import { buildServiceAccountLink, getOriginalServiceAccountLink } from './service-account-link';

const ORIGIN = 'https://cloud.jdyclouds.com';

test('服务号链接指向提示页，站内信仍可取回原站内路径', () => {
  const bridge = buildServiceAccountLink('/cube/system-manage?id=1', ORIGIN);
  assert.ok(bridge?.includes('/message-pc-link.html?target='));
  assert.equal(
    getOriginalServiceAccountLink(bridge || '', ORIGIN),
    'https://cloud.jdyclouds.com/cube/system-manage?id=1',
  );
});

test('外部 PC 链接不直接交给微信卡片', () => {
  const bridge = buildServiceAccountLink('https://example.com/pc?a=1', ORIGIN);
  assert.ok(bridge?.includes('cloud.jdyclouds.com/message-pc-link.html'));
  assert.equal(getOriginalServiceAccountLink(bridge || '', ORIGIN), 'https://example.com/pc?a=1');
});

test('拒绝危险协议和其他站点伪造的提示页', () => {
  assert.equal(buildServiceAccountLink('data:text/html,unsafe', ORIGIN), null);
  assert.equal(
    getOriginalServiceAccountLink(
      'https://other.example/message-pc-link.html?target=https%3A%2F%2Fexample.com',
      ORIGIN,
    ),
    null,
  );
});

test('站内信点击时绕过提示页，打开原站内路径', async () => {
  const oldWindow = Object.getOwnPropertyDescriptor(globalThis, 'window');
  Object.defineProperty(globalThis, 'window', {
    configurable: true,
    value: { location: { origin: ORIGIN } },
  });
  try {
    const bridge = buildServiceAccountLink('/basic-settings/message-push', ORIGIN);
    let opened = '';
    const result = await navigateActionUrl(bridge || '', {
      push(path) {
        opened = path;
      },
    });
    assert.deepEqual(result, { ok: true, mode: 'internal' });
    assert.equal(opened, '/basic-settings/message-push');
  } finally {
    if (oldWindow) Object.defineProperty(globalThis, 'window', oldWindow);
    else Reflect.deleteProperty(globalThis, 'window');
  }
});
