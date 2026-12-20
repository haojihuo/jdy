#!/usr/bin/env python3
"""系列短片（10 支）用的真实页面素材：从本地原型（http://localhost:5174，假后端）截图。

与 capture.py 的区别：所有截图都隐藏了侧栏品牌 Logo / 品牌字样（系列片要求 Logo 位置留空、后期贴），
并隐藏「套餐中心」菜单、首页「套餐与用量」卡片和公告（含额度/价格字眼）。
输出 ./shots2/*.png 与 ./shots2/shots2.js（拖拽/点击动画需要的坐标）。只读操作，不点保存。
"""
import json
import os

from playwright.sync_api import sync_playwright

HERE = os.path.dirname(os.path.abspath(__file__))
OUT = os.path.join(HERE, 'shots2')
BASE = 'http://localhost:5174'
LS = {'SOY_token': '"prototype-token"', 'SOY_companyId': '1', 'approval_system_id': '1', 'SOY_mixSiderFixed': '"N"',
      'SOY_themeColor': '"#2f6bff"', 'SOY_lang': '"zh-CN"', 'SOY_darkMode': 'false'}

FIELDS = [('流水号', '隐患编号'), ('单行文本', '隐患标题'), ('下拉框', '隐患等级'), ('日期时间', '发现时间'),
          ('部门单选', '所在部门'), ('成员单选', '整改责任人'), ('图片', '现场照片'), ('多行文本', '隐患描述')]
NODE_NAMES = ['部门负责人', '安全员 · 复核']
PROMPT = '帮我搭一套工厂安全隐患排查系统，要有整改审批和月度看板'
QUESTION = '本月哪个车间的隐患最多？整改率多少？'

CSS = '''
  .el-message, .el-notification { display: none !important; }
'''

POLISH_JS = '''(nodeNames) => {
  const map = {'未命名表单': '隐患登记表', '未命名栏目': '隐患整改审批', '未命名仪表盘': '安全生产看板',
               '夜深了，demo': '你好，欢迎回来', '演示企业（原型）': '示例制造有限公司'};
  const w = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
  let n; const pick = [];
  while ((n = w.nextNode())) {
    const t = n.nodeValue.trim();
    if (map[t]) n.nodeValue = n.nodeValue.replace(t, map[t]);
    else if (t.startsWith('演示企业（原型）')) n.nodeValue = n.nodeValue.replace('演示企业（原型）', '示例制造有限公司');
    if (t === '请选择' && n.parentElement && n.parentElement.closest('[class*=node]')) pick.push(n);
    // 品牌字样：一律清空（系列片 Logo 位置留空，后期贴）
    if (/津点云/.test(t)) {
      const h = n.parentElement;
      if (h && h.closest('.an__item, .an__body, [class*=announce], [class*=notice]')) {
        const card = h.closest('.an__item') || h; card.style.visibility = 'hidden';
      } else n.nodeValue = '';
    }
    if (/公测/.test(t) && n.parentElement && n.parentElement.children.length === 0) n.parentElement.style.visibility = 'hidden';
  }
  window.__pn = window.__pn || 0;
  pick.forEach(x => { if (nodeNames[window.__pn]) x.nodeValue = nodeNames[window.__pn++]; });
  // 侧栏 Logo（svg + 标题）留空
  document.querySelectorAll('h2').forEach(h => { if (!h.textContent.trim()) { const box = h.parentElement; if (box) box.style.visibility = 'hidden'; } });
  // 不出现套餐 / 定价相关入口与卡片、设计图目录浮钮
  document.querySelectorAll('li, [role=menuitem]').forEach(li => { if (li.textContent.trim() === '套餐中心') li.style.display = 'none'; });
  const hideCardWith = (txt) => {
    const w2 = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT); let m;
    while ((m = w2.nextNode())) if (m.nodeValue.trim() === txt) {
      let e = m.parentElement;
      for (let i = 0; i < 8 && e; i++) { const r = e.getBoundingClientRect(); if (r.width > 300 && r.height > 120) { e.style.visibility = 'hidden'; break; } e = e.parentElement; }
    }
  };
  hideCardWith('套餐与用量'); hideCardWith('公告与更新');
  document.querySelectorAll('button, div, a').forEach(b => { if (b.children.length < 3 && b.textContent.trim() === '设计图总目录') b.style.visibility = 'hidden'; });
}'''


def rect(loc):
    b = loc.bounding_box()
    if not b:
        return None
    return [round(b['x']), round(b['y']), round(b['width']), round(b['height'])]


class Cap:
    def __init__(self, pg):
        self.pg = pg

    def go(self, path, wait=2500):
        self.pg.goto(BASE + path)
        self.pg.wait_for_timeout(wait)
        self.pg.add_style_tag(content=CSS)

    def shot(self, name, names=(), clip=None):
        self.pg.evaluate(POLISH_JS, list(names))
        self.pg.wait_for_timeout(120)
        kw = {'clip': clip} if clip else {}
        self.pg.screenshot(path=os.path.join(OUT, name + '.png'), **kw)
        print('shot', name)


def form_and_flow(c, meta):
    pg = c.pg
    c.go('/form-designer')
    try:
        pg.get_by_text('表单属性', exact=True).click(); pg.wait_for_timeout(400)
        inp = pg.locator('input[value="未命名表单"]').first
        if inp.count():
            inp.fill('隐患登记表'); pg.wait_for_timeout(300)
        pg.get_by_text('组件属性', exact=True).click()
    except Exception as e:
        print('title skip', e)
    pg.mouse.click(1000, 900); pg.wait_for_timeout(500)
    c.shot('form0')
    meta['form'] = []
    for i, (ctrl, title) in enumerate(FIELDS):
        btn = pg.get_by_role('button', name=ctrl, exact=True).first
        src = rect(btn)
        btn.dblclick(); pg.wait_for_timeout(600)
        pg.locator('input[placeholder="请输入字段标题"]').first.fill(title); pg.wait_for_timeout(500)
        dst = rect(pg.locator('.canvas-field--active').first)
        pg.mouse.move(-10, -10)
        c.shot(f'form{i + 1}')
        meta['form'].append({'ctrl': ctrl, 'title': title, 'src': src, 'dst': dst})
    pv = pg.get_by_role('button', name='预览', exact=True).first
    meta['previewBtn'] = rect(pv)
    pv.click(); pg.wait_for_timeout(1500)
    c.shot('form_preview')
    # 预览里填几项（真实输入框）
    try:
        ins = pg.locator('.el-drawer input[placeholder="请输入"]')
        if ins.count():
            ins.first.fill('二号车间配电箱柜门未关闭'); pg.wait_for_timeout(200)
        ta = pg.locator('.el-drawer textarea').first
        if ta.count():
            ta.fill('巡检发现配电箱柜门敞开，存在触电风险，需当日整改。')
    except Exception as e:
        print('fill skip', e)
    pg.wait_for_timeout(300)
    c.shot('form_preview_filled')
    # 手机 H5：同一份表单在 390 宽下单列展示
    pg.set_viewport_size({'width': 390, 'height': 844}); pg.wait_for_timeout(600)
    pg.add_style_tag(content='''
      .el-drawer{width:100vw!important}
      .el-drawer__header{margin-bottom:6px!important}
      .form-runtime-grid{grid-template-columns:1fr!important}
      .form-runtime-grid>*{grid-column:1/-1!important}
      .preview-canvas{grid-template-columns:1fr!important}
      .preview-canvas-shell,.preview-canvas-wrap,.preview-canvas,.form-runtime{width:100%!important;max-width:100%!important;padding-left:0!important;padding-right:0!important}
      .preview-drawer{width:100%!important}
    ''')
    pg.wait_for_timeout(800)
    c.shot('m_form')
    pg.evaluate('() => { const b = document.querySelector(".el-drawer__body"); if (b) b.scrollTop = 9999; }')
    pg.wait_for_timeout(300)
    c.shot('m_form2')
    pg.set_viewport_size({'width': 1920, 'height': 1080}); pg.wait_for_timeout(400)

    c.go('/basic-settings/approval-flow-designer')
    c.shot('flow0', NODE_NAMES)
    meta['flow'] = []
    for i, kind in enumerate(['审核节点', '审核节点', '条件分支']):
        adds = pg.get_by_role('button', name='添加节点')
        add = adds.nth(adds.count() - 2 if adds.count() > 1 else 0) if kind == '条件分支' else adds.nth(adds.count() - 1)
        plus = rect(add)
        add.click(); pg.wait_for_timeout(500)
        item = pg.get_by_role('button', name=kind, exact=True).first
        it = rect(item)
        c.shot(f'flow{i + 1}_menu', NODE_NAMES)
        item.click(); pg.wait_for_timeout(900)
        pg.mouse.move(-10, -10)
        c.shot(f'flow{i + 1}', NODE_NAMES)
        meta['flow'].append({'kind': kind, 'plus': plus, 'item': it})


def home_ai(c, meta):
    pg = c.pg
    c.go('/home')
    c.shot('home')
    inp = pg.locator('input[placeholder*="描述"], textarea[placeholder*="描述"]').first
    if inp.count():
        meta['homeInput'] = rect(inp)
        inp.click(); inp.fill(PROMPT); pg.wait_for_timeout(300)
        btn = pg.get_by_text('AI 生成系统', exact=True).first
        if btn.count():
            meta['homeBtn'] = rect(btn)
    pg.mouse.move(-10, -10)
    c.shot('home_typed')
    sys_card = pg.get_by_text('隐患随手拍', exact=True).first
    if sys_card.count():
        meta['homeSys'] = rect(sys_card)

    c.go('/ai-insight')
    c.shot('insight')
    q = pg.locator('textarea[placeholder*="AI"], textarea[placeholder*="发送"], textarea').first
    if q.count():
        meta['insightInput'] = rect(q)
        q.fill(QUESTION, force=True); pg.wait_for_timeout(300)
    pg.mouse.move(-10, -10)
    c.shot('insight_typed')


def dashboard(c, meta):
    pg = c.pg
    c.go('/dashboard-page/editor')
    c.shot('dash0')
    meta['dash'] = []
    targets = [('指标卡', (560, 230)), ('柱状图', (900, 470)), ('折线图', (560, 700))]
    for i, (name, (x, y)) in enumerate(targets):
        back = pg.get_by_text('返回组件库').first
        if back.count() and back.is_visible():
            meta.setdefault('dashBack', rect(back))
            back.click(); pg.wait_for_timeout(500)
            pg.mouse.move(-10, -10)
            c.shot(f'dash{i}b')
        it = pg.locator('.dashboard-page-editor__palette-item', has_text=name).first
        if not it.count():
            print('dash missing', name); continue
        src = rect(it)
        it.drag_to(pg.locator('body'), target_position={'x': x, 'y': y}); pg.wait_for_timeout(800)
        pg.mouse.move(-10, -10)
        c.shot(f'dash{i + 1}')
        meta['dash'].append({'name': name, 'src': src, 'dst': [x, y]})
    meta['dashWidgets'] = pg.evaluate('''() => {
      const out = {}; const w = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT); let n;
      while ((n = w.nextNode())) { const t = n.nodeValue.trim(); const m = t.match(/^(指标卡|柱状图|折线图)\\d$/);
        if (!m || out[m[1]]) continue; let e = n.parentElement;
        for (let i = 0; i < 8 && e; i++) { const r = e.getBoundingClientRect(); if (r.width > 180 && r.height > 100 && r.x > 400) { out[m[1]] = [Math.round(r.x), Math.round(r.y), Math.round(r.width), Math.round(r.height)]; break; } e = e.parentElement; } }
      return out; }''')

    c.go('/form-print/editor')
    c.shot('print0')


def mobile(b, meta):
    m = b.new_context(viewport={'width': 390, 'height': 844}, device_scale_factor=2, is_mobile=True, has_touch=True)
    mp = m.new_page()
    mp.goto(BASE + '/'); mp.evaluate('ls=>{for(const k in ls) localStorage.setItem(k,ls[k])}', LS)
    c = Cap(mp)
    for name, path in [('m_home', '/home'), ('m_todo', '/approval-app/todo'), ('m_insight', '/ai-insight')]:
        c.go(path)
        c.shot(name)
    m.close()


def main():
    os.makedirs(OUT, exist_ok=True)
    meta = {}
    with sync_playwright() as p:
        b = p.chromium.launch()
        pg = b.new_page(viewport={'width': 1920, 'height': 1080})
        pg.goto(BASE + '/'); pg.evaluate('ls=>{for(const k in ls) localStorage.setItem(k,ls[k])}', LS)
        c = Cap(pg)
        form_and_flow(c, meta)
        home_ai(c, meta)
        dashboard(c, meta)
        mobile(b, meta)
        b.close()
    with open(os.path.join(OUT, 'shots2.js'), 'w', encoding='utf-8') as f:
        f.write('window.SHOTS2 = ' + json.dumps(meta, ensure_ascii=False) + ';\n')
    print(json.dumps(meta, ensure_ascii=False))


if __name__ == '__main__':
    main()
