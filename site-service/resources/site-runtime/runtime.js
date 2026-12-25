/* jdy2 企业官网公共运行时（S1）：访问统计、留言提交、加载更多、白名单统计代码。不依赖任何库；只用 data-* 约定（S1-接口 §5.1）。 */
(function () {
  'use strict';
  var meta = function (n) { var m = document.querySelector('meta[name="' + n + '"]'); return m ? m.getAttribute('content') || '' : ''; };
  var api = meta('site-api');
  var pageKey = meta('site-page');
  var self = document.currentScript || document.querySelector('script[data-beacon],script[src*="site.js"]');
  var loadedAt = Date.now();
  var post = function (url, body) {
    return fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' }, body: JSON.stringify(body), credentials: 'omit' })
      .then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) { j.__status = r.status; return j; }); });
  };
  // 访问统计（只在发布出来的页面）
  if (api && self && self.getAttribute('data-beacon') === '1') {
    try {
      var payload = JSON.stringify({ p: pageKey });
      if (navigator.sendBeacon) { navigator.sendBeacon(api + '/visit', new Blob([payload], { type: 'application/json' })); }
      else { post(api + '/visit', { p: pageKey }); }
    } catch (e) { /* 统计失败不影响页面 */ }
  }
  // 白名单统计代码：百度统计 / 51la（只用 id 拼固定地址）
  if (self) {
    var prov = self.getAttribute('data-analytics'), aid = self.getAttribute('data-analytics-id') || '';
    if (/^[A-Za-z0-9_-]{4,64}$/.test(aid)) {
      var s = document.createElement('script'); s.async = true;
      if (prov === 'baidu') { s.src = 'https://hm.baidu.com/hm.js?' + aid; document.head.appendChild(s); }
      else if (prov === '51la') { s.src = 'https://js.users.51.la/' + aid + '.js'; document.head.appendChild(s); }
    }
  }
  var ready = function (fn) { if (document.readyState !== 'loading') { fn(); } else { document.addEventListener('DOMContentLoaded', fn); } };
  ready(function () {
    // 下面的图：离屏幕还有 1200 像素就开始加载（各浏览器自带的提前量不一样，有的滚到了才下载）
    if ('IntersectionObserver' in window) {
      var near = new IntersectionObserver(function (es) { es.forEach(function (e) { if (e.isIntersecting) { near.unobserve(e.target); e.target.loading = 'eager'; } }); }, { rootMargin: '1200px 0px' });
      Array.prototype.forEach.call(document.querySelectorAll('img[loading="lazy"]:not([fetchpriority="low"])'), function (im) { near.observe(im); });
    }
    // 留言：<form data-site-lead data-section="s9" data-success="提交成功"> + 字段 name/phone/company/email/need/message + 蜂罐 hp；提示放 [data-site-lead-msg]
    Array.prototype.forEach.call(document.querySelectorAll('form[data-site-lead]'), function (form) {
      form.addEventListener('submit', function (ev) {
        ev.preventDefault();
        var msg = form.querySelector('[data-site-lead-msg]');
        var say = function (t, ok) { if (msg) { msg.textContent = t; msg.setAttribute('data-state', ok ? 'ok' : 'error'); } };
        if (!api) { say('预览中不能提交', false); return; }
        var fields = {};
        ['name', 'phone', 'company', 'email', 'need', 'message'].forEach(function (k) { var el = form.elements[k]; if (el && el.value) { fields[k] = String(el.value).slice(0, 500); } });
        var hp = form.elements.hp ? form.elements.hp.value : '';
        var btn = form.querySelector('[type=submit]'); if (btn) { btn.disabled = true; }
        post(api + '/leads', { page: pageKey, section: form.getAttribute('data-section') || '', fields: fields, hp: hp, t: Math.round((Date.now() - loadedAt) / 1000) })
          .then(function (j) {
            if (j.__status === 200) { say(form.getAttribute('data-success') || '提交成功，我们会尽快联系您', true); form.reset(); }
            else { say(j.message || '提交失败，请稍后再试', false); }
          })
          .catch(function () { say('网络异常，请稍后再试', false); })
          .then(function () { if (btn) { btn.disabled = false; } });
      });
    });
    // 加载更多：<button data-site-more data-page data-section data-next> + 列表容器 [data-site-items="<section>"] + <template data-site-item>
    //   模板里 [data-slot="title"] 用 textContent 填；[data-slot-href="url"] 设 href；[data-slot-src="image"] 设 src
    Array.prototype.forEach.call(document.querySelectorAll('[data-site-more]'), function (btn) {
      btn.addEventListener('click', function () {
        var sec = btn.getAttribute('data-section'), next = parseInt(btn.getAttribute('data-next') || '2', 10);
        var box = document.querySelector('[data-site-items="' + sec + '"]');
        var tpl = box ? box.querySelector('template[data-site-item]') : null;
        if (!api || !box || !tpl) { return; }
        btn.disabled = true;
        fetch(api + '/items?page=' + encodeURIComponent(btn.getAttribute('data-page') || pageKey) + '&section=' + encodeURIComponent(sec) + '&n=' + next, { credentials: 'omit' })
          .then(function (r) { return r.json(); })
          .then(function (j) {
            var d = j && j.data ? j.data : { items: [] };
            (d.items || []).forEach(function (it) {
              var node = tpl.content.cloneNode(true);
              Array.prototype.forEach.call(node.querySelectorAll('[data-slot]'), function (el) { var v = it[el.getAttribute('data-slot')]; el.textContent = v == null ? '' : String(v); });
              Array.prototype.forEach.call(node.querySelectorAll('[data-slot-href]'), function (el) { var v = it[el.getAttribute('data-slot-href')]; if (typeof v === 'string' && /^(\.\.?\/|https?:\/\/|\/[^\/])/.test(v)) { el.setAttribute('href', v); } });
              Array.prototype.forEach.call(node.querySelectorAll('[data-slot-src]'), function (el) { var v = it[el.getAttribute('data-slot-src')]; if (typeof v === 'string' && /^(https?:\/\/|\/[^\/]|\.\.?\/)/.test(v)) { el.setAttribute('src', v); } else { el.removeAttribute('src'); } });
              box.insertBefore(node, tpl);
            });
            if (d.has_more) { btn.setAttribute('data-next', String(next + 1)); btn.disabled = false; } else { btn.parentNode && btn.parentNode.removeChild(btn); }
          })
          .catch(function () { btn.disabled = false; });
      });
    });
  });
})();
