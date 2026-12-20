#!/usr/bin/env python3
"""从本地原型（http://localhost:5174，假后端）截取真实页面的关键帧，供宣传片合成拖拽动画。

输出 ../src/shots/*.png（1920×1080）和 ../src/shots/shots.js（每一步的源/目标坐标）。
原型启动见 prototype/README.md。只读操作：在设计器里加字段、加节点，不点保存。
"""
import json
import os

from playwright.sync_api import sync_playwright

HERE = os.path.dirname(os.path.abspath(__file__))
OUT = os.path.join(HERE, 'shots')
BASE = 'http://localhost:5174'
# 原型假后端的固定演示登录态（prototype/mock_server.py 接受任意 token）
LS = {'SOY_token': '"prototype-token"', 'SOY_companyId': '1', 'approval_system_id': '1', 'SOY_mixSiderFixed': '"N"',
      'SOY_themeColor': '"#2f6bff"', 'SOY_lang': '"zh-CN"', 'SOY_darkMode': 'false'}

FIELDS = [('流水号', '隐患编号'), ('单行文本', '隐患标题'), ('下拉框', '隐患等级'), ('日期时间', '发现时间'),
          ('部门单选', '所在部门'), ('成员单选', '整改责任人'), ('图片', '现场照片'), ('多行文本', '隐患描述')]

NODE_NAMES = ['部门负责人', '安全员 · 复核']

HIDE_CSS = '''
  .el-message, .el-notification { display: none !important; }
'''


POLISH_JS = '''(nodeNames) => {
  const map = {'未命名表单': '隐患登记表', '未命名栏目': '隐患整改审批'};
  const w = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
  let n, k = 0; const pick = [];
  while ((n = w.nextNode())) {
    const t = n.nodeValue.trim();
    if (map[t]) n.nodeValue = n.nodeValue.replace(t, map[t]);
    if (t === '请选择' && n.parentElement && n.parentElement.closest('[class*=node]')) pick.push(n);
  }
  window.__pn = window.__pn || 0;
  pick.forEach(x => { if (nodeNames[window.__pn]) x.nodeValue = nodeNames[window.__pn++]; });
  // 不出现套餐（定价）相关入口
  document.querySelectorAll('li, [role=menuitem]').forEach(li => { if (li.textContent.trim() === '套餐中心') li.style.display = 'none'; });
}'''


def polish(pg, names=()):
    pg.evaluate(POLISH_JS, list(names))


def rect(loc):
    b = loc.bounding_box()
    return [round(b['x']), round(b['y']), round(b['width']), round(b['height'])]


def main():
    os.makedirs(OUT, exist_ok=True)
    meta = {'form': [], 'flow': []}
    with sync_playwright() as p:
        b = p.chromium.launch()
        pg = b.new_page(viewport={'width': 1920, 'height': 1080})
        pg.goto(BASE + '/')
        pg.evaluate('ls=>{for(const k in ls) localStorage.setItem(k,ls[k])}', LS)

        # ---------------- 表单设计器 ----------------
        pg.goto(BASE + '/form-designer')
        pg.wait_for_timeout(2500)
        pg.add_style_tag(content=HIDE_CSS)
        # 表单标题
        try:
            pg.get_by_text('表单属性', exact=True).click()
            pg.wait_for_timeout(400)
            inp = pg.locator('input[value="未命名表单"]').first
            if inp.count():
                inp.fill('隐患登记表')
                pg.wait_for_timeout(300)
            pg.get_by_text('组件属性', exact=True).click()
        except Exception as e:  # 标题改不了就保持原样
            print('title skip', e)
        # 关掉「试用 AI 生成表单」浮层
        close = pg.locator('.designer-empty-state button, [class*=empty] [class*=close]').first
        if close.count():
            try:
                close.click(timeout=1000)
            except Exception:
                pass
        pg.mouse.click(1000, 900)
        pg.wait_for_timeout(500)
        polish(pg)
        pg.screenshot(path=os.path.join(OUT, 'form0.png'))
        for i, (ctrl, title) in enumerate(FIELDS):
            btn = pg.get_by_role('button', name=ctrl, exact=True).first
            src = rect(btn)
            btn.dblclick()
            pg.wait_for_timeout(600)
            t = pg.locator('input[placeholder="请输入字段标题"]').first
            t.fill(title)
            pg.wait_for_timeout(500)
            dst = rect(pg.locator('.canvas-field--active').first)
            pg.mouse.move(-10, -10)
            polish(pg)
            pg.screenshot(path=os.path.join(OUT, f'form{i + 1}.png'))
            meta['form'].append({'ctrl': ctrl, 'title': title, 'src': src, 'dst': dst})
            print('form', i + 1, ctrl, src, dst)
        # 预览
        pv = pg.get_by_role('button', name='预览', exact=True).first
        meta['previewBtn'] = rect(pv)
        pv.click()
        pg.wait_for_timeout(1500)
        polish(pg)
        pg.screenshot(path=os.path.join(OUT, 'form_preview.png'))

        # ---------------- 审批流设计器 ----------------
        pg.goto(BASE + '/basic-settings/approval-flow-designer')
        pg.wait_for_timeout(2500)
        pg.add_style_tag(content=HIDE_CSS)
        polish(pg)
        pg.screenshot(path=os.path.join(OUT, 'flow0.png'))
        steps = ['审核节点', '审核节点', '条件分支']
        for i, kind in enumerate(steps):
            adds = pg.get_by_role('button', name='添加节点')
            add = adds.nth(adds.count() - 2 if adds.count() > 1 else 0) if kind == '条件分支' else adds.nth(adds.count() - 1)
            plus = rect(add)
            add.click()
            pg.wait_for_timeout(500)
            item = pg.get_by_role('button', name=kind, exact=True).first
            it = rect(item)
            polish(pg, NODE_NAMES)
            pg.screenshot(path=os.path.join(OUT, f'flow{i + 1}_menu.png'))
            item.click()
            pg.wait_for_timeout(900)
            pg.mouse.move(-10, -10)
            polish(pg, NODE_NAMES)
            pg.screenshot(path=os.path.join(OUT, f'flow{i + 1}.png'))
            meta['flow'].append({'kind': kind, 'plus': plus, 'item': it})
            print('flow', i + 1, kind, plus, it, adds.count())
        b.close()
    with open(os.path.join(OUT, 'shots.js'), 'w', encoding='utf-8') as f:
        f.write('window.SHOTS = ' + json.dumps(meta, ensure_ascii=False) + ';\n')


if __name__ == '__main__':
    main()
