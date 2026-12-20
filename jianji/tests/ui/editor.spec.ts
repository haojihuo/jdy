import fs from 'node:fs';
import path from 'node:path';
import { expect, test, type Page } from '@playwright/test';

const TENANTS = JSON.parse(process.env.TENANTS ?? '{}');
const KEY: string = TENANTS.a?.api_key;
const BASE = process.env.UI_BASE ?? 'http://64.83.42.197:5174';
const FIX = '/opt/zhenyin/fixtures';
const RESULTS = path.resolve(__dirname, '../../test-results');

async function apiPost(p: string, body: unknown) {
  const r = await fetch(BASE + p, { method: 'POST', headers: { authorization: `Bearer ${KEY}`, 'content-type': 'application/json' }, body: JSON.stringify(body) });
  return r.json() as Promise<any>;
}

async function newTemplate(name = 'UI 测试模板') {
  return apiPost('/v1/templates', { name, aspect: '16:9' });
}

async function openEditor(page: Page, url: string) {
  await page.goto(url);
  await expect(page.getByTestId('editor')).toBeVisible();
}

async function waitSaved(page: Page) {
  await expect(page.getByTestId('save-status')).toHaveText('已自动保存', { timeout: 10_000 });
}

test('控制台：填入 API Key → 新建模板 → 自动打开编辑器', async ({ page, context }) => {
  await page.goto('/');
  await page.locator('#apikey').fill(KEY);
  await page.getByRole('button', { name: '使用' }).click();
  await expect(page.getByRole('heading', { name: '模板' })).toBeVisible();
  await page.locator('#new-tpl-name').fill('控制台新建');
  const popup = context.waitForEvent('page');
  await page.getByRole('button', { name: '新建并打开编辑器' }).click();
  const ed = await popup;
  await expect(ed.getByTestId('editor')).toBeVisible({ timeout: 20_000 });
  await expect(ed.getByTestId('tpl-name')).toHaveValue('控制台新建');
  // 编辑器地址里不带令牌
  expect(ed.url()).toMatch(/\/editor\/tpl_[A-Za-z0-9_-]+$/);
});

test('编辑器完整流程：示例视频、加文字、变量、拖动、时间轴、撤销、自动保存、发布、试渲染', async ({ page }) => {
  const t = await newTemplate('完整流程');
  await openEditor(page, t.editor_url);

  // 上传示例视频
  const chooser = page.waitForEvent('filechooser');
  await page.getByRole('button', { name: '示例视频', exact: true }).click();
  await (await chooser).setFiles(path.join(FIX, 'h720.mp4'));
  // 测试用 Chromium 不含 H.264 解码器，会额外提示“无法解码”，两种提示都算上传成功
  await expect(page.getByRole('status')).toContainText(/示例视频已更新|无法解码示例视频/, { timeout: 30_000 });
  await expect(page.locator('#insp-dur')).toHaveValue(/^(9\.9\d*|10(\.0\d*)?)$/);

  // 添加文字图层并改内容
  await page.getByTestId('add-text').click();
  await expect(page.locator('#insp-text')).toBeVisible();
  await page.locator('#insp-text').fill('标题：');
  await page.getByRole('button', { name: '+ 新建变量并插入' }).click();
  await expect(page.locator('#insp-text')).toHaveValue('标题：{{text1}}');
  await page.getByTestId('test-text1').fill('UI 自动化测试');
  await waitSaved(page);

  // 画布拖动改位置
  const xBefore = Number(await page.locator('#insp-x').inputValue());
  const box = (await page.getByTestId('stage-canvas').boundingBox())!;
  await page.getByTestId('stage-canvas').evaluate(() => (window as any).__zyEditor.seek(1));
  await page.waitForTimeout(300);
  await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
  await page.mouse.down();
  await page.mouse.move(box.x + box.width / 2 + 120, box.y + box.height / 2 + 10, { steps: 8 });
  await page.mouse.up();
  const xAfter = Number(await page.locator('#insp-x').inputValue());
  expect(xAfter).toBeGreaterThan(xBefore + 5);

  // 时间轴拖动改入点
  const bar = page.locator('[data-testid^="bar-"]').first();
  const bb = (await bar.boundingBox())!;
  const inBefore = Number(await page.locator('#insp-in').inputValue());
  await page.mouse.move(bb.x + bb.width / 2, bb.y + bb.height / 2);
  await page.mouse.down();
  await page.mouse.move(bb.x + bb.width / 2 + 60, bb.y + bb.height / 2, { steps: 6 });
  await page.mouse.up();
  const inAfter = Number(await page.locator('#insp-in').inputValue());
  expect(inAfter).toBeGreaterThan(inBefore);

  // 撤销：入点回到拖动前
  await page.locator('body').click({ position: { x: 5, y: 5 } }).catch(() => {});
  await page.keyboard.press('Control+z');
  await expect(page.locator('#insp-in')).toHaveValue(String(inBefore));
  await waitSaved(page);

  // 刷新后内容仍在（已保存到服务器）
  await page.reload();
  await expect(page.getByTestId('editor')).toBeVisible();
  await page.locator('.layer-list .li').first().click();
  await expect(page.locator('#insp-text')).toHaveValue('标题：{{text1}}');
  await expect(page.getByTestId('test-text1')).toHaveValue('UI 自动化测试');

  // 播放：时间码前进
  const tc0 = await page.getByTestId('timecode').textContent();
  await page.getByTestId('btn-play').click();
  await page.waitForTimeout(800);
  await page.getByTestId('btn-play').click();
  expect(await page.getByTestId('timecode').textContent()).not.toBe(tc0);

  // 发布
  await page.getByTestId('btn-publish').click();
  await expect(page.getByTestId('ver-tag')).toHaveText('已发布 v1', { timeout: 15_000 });

  // 试渲染：服务端真实出 3 秒片段
  await page.getByTestId('editor').evaluate(() => (window as any).__zyEditor.seek(1));
  await page.getByTestId('btn-preview').click();
  await expect(page.getByTestId('preview-video')).toBeVisible({ timeout: 90_000 });
  await page.screenshot({ path: path.join(RESULTS, 'ui-editor.png') });
});

test('超长测试数据给出缩字 / 截断提示', async ({ page }) => {
  const t = await newTemplate('溢出提示');
  await openEditor(page, t.editor_url);
  await page.getByTestId('add-text').click();
  await page.locator('#insp-text').fill('这是一段非常非常非常非常非常非常非常非常非常长的文字内容用来触发截断');
  await expect(page.getByTestId('fit-warn')).toContainText('已截断');
  await page.locator('#insp-text').fill('这段文字稍微长一些需要缩小字号才能放下');
  await expect(page.getByTestId('fit-warn')).toContainText('自动缩小到');
});

test('两个窗口同时编辑：后保存的一方看到冲突提示，不会静默覆盖', async ({ browser }) => {
  const t = await newTemplate('冲突测试');
  const link2 = await apiPost(`/v1/templates/${t.id}/editor-sessions`, {});
  const c1 = await browser.newContext();
  const c2 = await browser.newContext();
  const p1 = await c1.newPage();
  const p2 = await c2.newPage();
  await openEditor(p1, t.editor_url);
  await openEditor(p2, link2.url);
  await p1.getByTestId('tpl-name').fill('窗口一的名字');
  await waitSaved(p1);
  await p2.getByTestId('tpl-name').fill('窗口二的名字');
  await expect(p2.getByText('模板已在其他窗口或其他人那里被修改')).toBeVisible({ timeout: 10_000 });
  await expect(p2.getByTestId('save-status')).toHaveText('保存冲突');
  await c1.close();
  await c2.close();
});

test('XSS：恶意模板名按文本显示，不执行脚本', async ({ page }) => {
  const evil = '<img src=x onerror="window.__xss=1">';
  const t = await newTemplate(evil);
  let dialog = false;
  page.on('dialog', () => (dialog = true));
  await page.goto('/');
  await page.locator('#apikey').fill(KEY);
  await page.getByRole('button', { name: '使用' }).click();
  await expect(page.getByRole('cell', { name: evil }).first()).toBeVisible();
  await openEditor(page, t.editor_url);
  await expect(page.getByTestId('tpl-name')).toHaveValue(evil);
  expect(await page.evaluate(() => (window as any).__xss)).toBeUndefined();
  expect(dialog).toBe(false);
});

test('失效链接显示友好提示；只读链接禁用编辑', async ({ page }) => {
  const r = await page.goto('/e/' + 'x'.repeat(32));
  expect(r?.status()).toBe(410);
  await expect(page.getByText('编辑链接已失效')).toBeVisible();
  const t = await newTemplate('只读');
  const v = await apiPost(`/v1/templates/${t.id}/editor-sessions`, { mode: 'view' });
  await openEditor(page, v.url);
  await expect(page.getByTestId('save-status')).toHaveText('只读模式');
  await expect(page.getByTestId('btn-publish')).toBeDisabled();
  await expect(page.getByTestId('add-text')).toBeDisabled();
});

test('新图层与音频：形状、贴纸、二维码、打码、音频轨都能添加、编辑、保存并发布', async ({ page }) => {
  const t = await newTemplate('新能力');
  await openEditor(page, t.editor_url);
  for (const [kind, label] of [['shape', '形状图层'], ['sticker', '贴纸图层'], ['qrcode', '二维码图层'], ['mosaic', '打码图层']] as const) {
    await page.getByTestId(`add-${kind}`).click();
    await expect(page.getByTestId('insp-type')).toHaveText(label);
  }
  await expect(page.locator('[data-testid^="bar-l"]')).toHaveCount(4);

  // 贴纸换成爱心并加文字、循环动画
  await page.locator('.layer-list .li', { hasText: '贴纸 1' }).click();
  await page.getByRole('button', { name: '贴纸 爱心' }).click();
  await page.locator('#insp-label').fill('新品');
  await page.locator('#insp-loop').selectOption('blink');
  // 二维码内容
  await page.locator('.layer-list .li', { hasText: '二维码 1' }).click();
  await page.locator('#insp-qr').fill('https://example.com/ui-test');
  await expect(page.getByTestId('qr-warn')).toHaveCount(0);
  // 形状开启出现音效
  await page.locator('.layer-list .li', { hasText: '形状 1' }).click();
  await page.locator('#insp-sfx').check();
  await expect(page.locator('#insp-sfx-src')).toHaveValue('lib:sfx_pop');

  // 音频轨：默认内置背景音乐，时间轴出现带波形的音频条
  await page.getByTestId('add-audio').click();
  await expect(page.getByTestId('insp-type')).toHaveText('音频轨');
  await expect(page.locator('[data-testid^="bar-a"]')).toHaveCount(1);
  await expect(page.locator('[data-testid^="bar-a"] svg.wave')).toHaveCount(1, { timeout: 20_000 });
  await page.locator('#insp-track-src').selectOption('lib:bgm_warm');
  await page.locator('#insp-vol').fill('80');
  await waitSaved(page);

  // 刷新后全部仍在
  await page.reload();
  await expect(page.getByTestId('editor')).toBeVisible();
  await page.locator('.layer-list .li', { hasText: '贴纸 1' }).click();
  await expect(page.getByRole('button', { name: '贴纸 爱心' })).toHaveClass(/on/);
  await expect(page.locator('#insp-label')).toHaveValue('新品');
  await expect(page.locator('#insp-loop')).toHaveValue('blink');
  await page.locator('.layer-list .li', { hasText: '音频 1' }).click();
  await expect(page.locator('#insp-track-src')).toHaveValue('lib:bgm_warm');
  await expect(page.locator('#insp-vol')).toHaveValue('80');

  // 画布上能看到贴纸（取画布中心偏右上区域的像素不是纯背景）
  await page.getByTestId('editor').evaluate(() => (window as any).__zyEditor.seek(1));
  await page.waitForTimeout(400);
  const painted = await page.getByTestId('stage-canvas').evaluate((c: HTMLCanvasElement) => {
    const g = c.getContext('2d')!;
    const d = g.getImageData(Math.round(c.width * 0.85) - 10, Math.round(c.height * 0.25) - 10, 20, 20).data;
    let red = 0;
    for (let i = 0; i < d.length; i += 4) if (d[i] > 180 && d[i + 1] < 120) red++;
    return red;
  });
  expect(painted).toBeGreaterThan(50);

  await page.getByTestId('btn-publish').click();
  await expect(page.getByTestId('ver-tag')).toHaveText('已发布 v1', { timeout: 15_000 });
  await page.screenshot({ path: path.join(RESULTS, 'ui-features.png') });
});

for (const name of ['consistency', 'consistency-gfx']) {
  test(`预览与成片一致性（${name}）：编辑器画布与服务端成片同一时刻像素比对`, async ({ page }) => {
    const metaFile = path.join(RESULTS, 'functional', `${name}.json`);
    test.skip(!fs.existsSync(metaFile), '需要先跑 functional / features 套件');
    const meta = JSON.parse(fs.readFileSync(metaFile, 'utf8'));
    await page.addInitScript(([id, values]) => localStorage.setItem(`zy_test_${id}`, JSON.stringify(values)), [meta.template_id, meta.values] as const);
    await openEditor(page, meta.editor_url);
    await page.getByLabel('安全区').uncheck();
    // 页面 CSP 禁止 eval，waitForFunction 不可用，改为轮询 evaluate
    // 只有含文字的模板才需要等字体（编辑器只加载模板用到的字重）
    if (name === 'consistency')
      await expect
        .poll(() => page.evaluate(() => document.fonts.check('700 16px "Noto Sans SC"', '帧') && document.fonts.check('400 16px "Noto Serif SC"', '帧')), { timeout: 60_000 })
        .toBe(true);
    await expect.poll(() => page.evaluate(() => (document.querySelector('video') as HTMLVideoElement | null)?.readyState ?? 0), { timeout: 30_000 }).toBeGreaterThanOrEqual(2);
    await page.evaluate((t) => (window as any).__zyEditor.seek(t), meta.t);
    await page.waitForTimeout(1500);
    const dataUrl = await page.getByTestId('stage-canvas').evaluate((c: HTMLCanvasElement) => c.toDataURL('image/png'));
    fs.writeFileSync(path.join(RESULTS, 'functional', `${name}-editor.png`), Buffer.from(dataUrl.split(',')[1], 'base64'));
  });
}
