// 沙箱框架里的运行库入口：把 SDK、组件包挂成全局（页面编出来的脚本从 window.PageSDK / window.PageKit 取），
// 然后按地址上的编号把页面的脚本和样式装进来、挂到 #app 上。
// 这个文件和 Vue、ECharts 一起被 build-runtime.mjs 拼成一个 runtime.js。
import { createApp } from 'vue';
import * as PageKit from './kit/index.js';
import * as PageSDK from './sdk.js';

window.PageSDK = PageSDK;
window.PageKit = PageKit;

// 点对点连接（WebRTC）不归响应头里的 connect-src 管；`webrtc 'block'` 那一条也不是每个浏览器都认
// （实测 Cursor 自带的 Chromium 就不认）。这里在页面的脚本装进来之前把建这种连接的入口从这一层拿掉。
// 这是加一道门槛，不是堵死：存心的人还能从一个空白子框架里再拿到一份（见实施记录「没堵死的口子」）。
for (const name of ['RTCPeerConnection', 'webkitRTCPeerConnection', 'RTCDataChannel', 'RTCSessionDescription', 'RTCIceCandidate']) {
  try {
    Object.defineProperty(window, name, { value: undefined, writable: false, configurable: false });
  } catch (e) {
    // 这个浏览器不让改就算了，还有另外两道
  }
}

const { call } = PageSDK.__internal;
const root = document.getElementById('app');

function crash(title, detail) {
  root.textContent = '';
  const box = document.createElement('div');
  box.className = 'pg-crash';
  const head = document.createElement('b');
  head.textContent = title;
  box.appendChild(head);
  box.appendChild(document.createTextNode(detail || ''));
  root.appendChild(box);
}

function tell(kind, message) {
  // 告诉平台页面（它不一定理会）。失败了不管。
  call('report', { kind, message: String(message).slice(0, 500) }, 5000).catch(() => {});
}

function load(tag, attrs) {
  return new Promise((resolve, reject) => {
    const el = document.createElement(tag);
    Object.assign(el, attrs);
    el.onload = () => resolve(el);
    el.onerror = () => reject(new Error('页面文件没有取到'));
    document.head.appendChild(el);
  });
}

async function start() {
  const key = new URLSearchParams(location.search).get('b') || '';
  if (!/^[a-f0-9]{16,64}$/.test(key)) {
    crash('页面打不开', '地址不对。');
    return;
  }
  // 自己在 …/pg/rt/<版本>/frame.html，页面文件在 …/pg/b/<编号>/
  const base = `../../b/${key}/`;
  try {
    await Promise.all([load('link', { rel: 'stylesheet', href: `${base}page.css` }), load('script', { src: `${base}page.js` })]);
  } catch (e) {
    crash('页面打不开', '页面文件没有取到，刷新一下试试。');
    tell('load', e.message);
    return;
  }
  const component = window.__PG_PAGE__ && window.__PG_PAGE__.default;
  if (!component) {
    crash('页面打不开', '页面文件不对。');
    tell('load', 'no component');
    return;
  }

  const app = createApp(component);
  for (const [name, c] of Object.entries(PageKit.components)) app.component(name, c);
  let crashed = false;
  app.config.errorHandler = (err, _instance, info) => {
    console.error(err);
    tell('error', `${err && err.message ? err.message : err} (${info})`);
    // 装的时候就出错：整页换成出错提示；装好以后某次点击出错：不动页面
    if (!mounted && !crashed) {
      crashed = true;
      crash('页面出错了', String(err && err.message ? err.message : err));
    }
  };
  let mounted = false;
  root.textContent = '';
  try {
    app.mount(root);
    mounted = true;
  } catch (err) {
    console.error(err);
    crash('页面出错了', String(err && err.message ? err.message : err));
    tell('error', err && err.message ? err.message : err);
    return;
  }
  if (!crashed) call('ready', null, 5000).catch(() => {});
}

window.addEventListener('unhandledrejection', (event) => {
  const reason = event.reason;
  tell('rejection', reason && reason.message ? reason.message : reason);
});

start();
