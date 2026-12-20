// 转发页：平台页面 ⇄ 这一层 ⇄ 里面真正跑页面的那一层。
// 多这一层只为一件事：这一层的响应头规定了「里面那一层只能打开本站 /pg/rt/ 下的地址」，
// 里面的页面想靠把自己跳到别的网站把数据带出去，会被浏览器拦下。
// 这一层没有页面的代码，只按编号把里面那一层装进来，再把两边的消息原样递过去。
(function () {
  var key = new URLSearchParams(location.search).get('b') || '';
  if (!/^[a-f0-9]{16,64}$/.test(key)) {
    document.body.textContent = '地址不对';
    return;
  }
  var frame = document.createElement('iframe');
  frame.setAttribute('sandbox', 'allow-scripts');
  frame.setAttribute('referrerpolicy', 'no-referrer');
  frame.src = 'frame.html?b=' + key;
  document.body.appendChild(frame);

  window.addEventListener('message', function (event) {
    var m = event.data;
    if (!m || typeof m !== 'object' || m.__pg !== 1) return;
    if (event.source === window.parent) {
      // 平台 → 页面
      if (frame.contentWindow) frame.contentWindow.postMessage(m, '*');
    } else if (event.source === frame.contentWindow) {
      // 页面 → 平台。平台那边只认它自己放的这个框架发来的、样子对的消息
      window.parent.postMessage(m, '*');
    }
  });
})();
