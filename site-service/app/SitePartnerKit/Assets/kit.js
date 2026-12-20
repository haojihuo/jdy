/* jdy2 服务商区块行为（Q2 Partner Kit，平台自己的脚本；服务商包里不能有任何 JS）。
   只认 data-jdy-carousel / tabs / accordion / lightbox 四种，渐进增强：没有脚本时内容照常可读。同一页只初始化一次。 */
(function () {
  if (window.__jdyKit) return;
  window.__jdyKit = 1;
  var d = document;
  function A(sel, root) { return Array.prototype.slice.call((root || d).querySelectorAll(sel)); }
  function own(root, sel, attr) { return A(sel, root).filter(function (el) { return el.closest('[' + attr + ']') === root; }); }
  var rm = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
  function init() {
    A('[data-jdy-carousel]').forEach(function (c) {
      var s = own(c, '[data-jdy-slide]', 'data-jdy-carousel'), dots = own(c, '[data-jdy-dot]', 'data-jdy-carousel'), n = s.length, i = 0, t;
      var sec = parseInt(c.getAttribute('data-jdy-interval') || '5', 10); if (!(sec >= 2 && sec <= 15)) sec = 5;
      if (n < 1) return;
      function go(k) {
        i = (k + n) % n;
        s.forEach(function (el, j) { el.classList.toggle('is-active', j === i); if (j === i) el.removeAttribute('aria-hidden'); else el.setAttribute('aria-hidden', 'true'); });
        dots.forEach(function (el, j) { el.classList.toggle('is-active', j === i); el.setAttribute('aria-current', j === i ? 'true' : 'false'); });
      }
      function play() { clearInterval(t); if (c.hasAttribute('data-jdy-autoplay') && !rm && n > 1) t = setInterval(function () { go(i + 1); }, sec * 1000); }
      dots.forEach(function (b, k) { b.addEventListener('click', function () { go(k); play(); }); });
      own(c, '[data-jdy-prev]', 'data-jdy-carousel').forEach(function (b) { b.addEventListener('click', function () { go(i - 1); play(); }); });
      own(c, '[data-jdy-next]', 'data-jdy-carousel').forEach(function (b) { b.addEventListener('click', function () { go(i + 1); play(); }); });
      c.addEventListener('mouseenter', function () { clearInterval(t); });
      c.addEventListener('mouseleave', play);
      go(0); play();
    });
    A('[data-jdy-tabs]').forEach(function (w) {
      var tabs = own(w, '[data-jdy-tab]', 'data-jdy-tabs'), panels = own(w, '[data-jdy-panel]', 'data-jdy-tabs');
      function show(k) {
        tabs.forEach(function (b, j) { b.classList.toggle('is-active', j === k); b.setAttribute('aria-selected', j === k ? 'true' : 'false'); b.setAttribute('role', 'tab'); });
        panels.forEach(function (p, j) { p.classList.toggle('is-active', j === k); p.hidden = j !== k; p.setAttribute('role', 'tabpanel'); });
      }
      tabs.forEach(function (b, k) { b.addEventListener('click', function () { show(k); }); });
      if (tabs.length) show(0);
    });
    A('[data-jdy-accordion]').forEach(function (w) {
      own(w, '[data-jdy-toggle]', 'data-jdy-accordion').forEach(function (b) {
        var p = b.nextElementSibling;
        if (!p || !p.hasAttribute('data-jdy-panel')) return;
        b.setAttribute('aria-expanded', 'false'); p.hidden = true;
        b.addEventListener('click', function () {
          var open = b.getAttribute('aria-expanded') !== 'true';
          b.setAttribute('aria-expanded', open ? 'true' : 'false'); b.classList.toggle('is-open', open); p.hidden = !open;
        });
      });
    });
    A('a[data-jdy-lightbox]').forEach(function (a) {
      a.addEventListener('click', function (e) {
        var href = a.getAttribute('href') || '';
        // 只放大图片：站内相对地址、https 图片、data:image；其他一律按普通链接处理（不导航到奇怪的地方：href 本身由平台生成）
        if (!/^(\.{0,2}\/|https:\/\/|data:image\/(png|jpeg|gif|webp);)/.test(href) || /^javascript:/i.test(href)) return;
        e.preventDefault();
        var o = d.createElement('div'), im = d.createElement('img');
        o.className = 'jdy-lb'; o.setAttribute('role', 'dialog'); o.setAttribute('aria-label', a.getAttribute('title') || '');
        o.style.cssText = 'position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,.85);display:flex;align-items:center;justify-content:center;cursor:zoom-out';
        im.src = href; im.alt = a.getAttribute('title') || ''; im.style.cssText = 'max-width:92vw;max-height:92vh;object-fit:contain';
        o.appendChild(im);
        function close() { o.remove(); d.removeEventListener('keydown', key); }
        function key(ev) { if (ev.key === 'Escape') close(); }
        o.addEventListener('click', close); d.addEventListener('keydown', key);
        d.body.appendChild(o);
      });
    });
  }
  if (d.readyState === 'loading') d.addEventListener('DOMContentLoaded', init); else init();
})();
