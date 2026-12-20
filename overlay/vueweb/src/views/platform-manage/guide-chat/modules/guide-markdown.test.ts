import assert from 'node:assert/strict';
import { before, test } from 'node:test';
import { Window } from 'happy-dom';

// DOMPurify 在加载时就要拿到 window，所以先备好再动态引入
let md: typeof import('./guide-markdown');
before(async () => {
  const window = new Window();
  Object.assign(globalThis, { window, document: window.document });
  md = await import('./guide-markdown');
});

test('引用：[[编号]] 换成数字，认不出的去掉', () => {
  const ids = ['form.a', 'flow.b'];
  assert.equal(md.cleanAnswer('先做一 [[form.a]][[flow.b, form.a]]。再做 [[x.y]]', ids), '先做一[1][2][1]。再做');
});

test('流式：末尾没写完的引用、链接、标签先不显示', () => {
  for (const tail of ['[[', '[[form', '[[form.a]', '<a hre'])
    assert.equal(md.cleanAnswer(`点「保存」${tail}`, ['form.a'], true), '点「保存」', tail);
  assert.equal(md.cleanAnswer('看[这里](https://ev', [], true), '看这里');
});

test('不可信内容：链接、图片、网址、HTML 都出不来', () => {
  const evil = [
    '看[这里](https://evil.com/a(1)) ![图](https://evil.com/x.png) 或 https://evil.com/b',
    '<img src=x onerror=alert(1)><script>alert(1)</script>',
    '[点我](javascript:alert(1))',
    '<svg\nonload=alert(1)>',
  ].join('\n\n');
  const html = md.renderGuideMarkdown(evil, []);
  assert.doesNotMatch(html, /<a|<img|<script|<svg|evil\.com|javascript:|href|src=/i);
  assert.match(html, /看这里/);
});

test('过滤白名单：就算前面漏了，危险标签和属性也会被去掉', () => {
  // 一次只放一种：happy-dom 的节点遍历有缺陷，一个标签被拆掉后会漏看它后面的兄弟节点，浏览器里没有这个问题
  const clean = md.sanitizeGuideHtml;
  assert.equal(clean('<p onclick="x()" style="color:red" data-x="1">字</p>'), '<p>字</p>');
  assert.equal(clean('<p>看<a href="https://e.com">链</a></p>'), '<p>看链</p>');
  assert.equal(clean('<p>图<img src=x onerror=alert(1)></p>'), '<p>图</p>');
  assert.equal(clean('<p>字<script>alert(1)</script></p>'), '<p>字</p>');
  assert.equal(clean('<iframe src="https://e.com"></iframe>'), '');
});

test('步骤：空行、续行、夹段落，编号都不重来', () => {
  const html = md.markdownToHtml('1. 打开\n\n2. 点「新增」\n   再填名称\n   - 子项\n\n说明一句\n\n3. 保存');
  assert.equal(
    html,
    '<ol><li>打开</li><li>点「新增」 再填名称<ul><li>子项</li></ul></li></ol><p>说明一句</p><ol start="3"><li>保存</li></ol>',
  );
});

test('标题、粗体、代码、表格、角标', () => {
  assert.equal(md.markdownToHtml('### 怎么做\n**先**用 `a<b` [1][9]', 1),
    '<h4>怎么做</h4><p><strong>先</strong>用 <code>a&lt;b</code> <sup class="guide-cite" data-cite="1">1</sup>[9]</p>'); // prettier-ignore
  const table = md.renderGuideMarkdown('| 项 | 值 |\n|---|---|\n| a | 1 |', []);
  assert.match(table, /<table><thead><tr><th>项<\/th><th>值<\/th><\/tr><\/thead><tbody><tr><td>a<\/td><td>1<\/td>/);
  assert.match(md.renderGuideMarkdown('字[1]', ['a.b']), /<sup class="guide-cite" data-cite="1">1<\/sup>/);
});

test('没闭合的代码块、空内容不报错', () => {
  assert.equal(md.markdownToHtml('```\nabc'), '<pre><code>abc</code></pre>');
  assert.equal(md.renderGuideMarkdown('', []), '');
});
