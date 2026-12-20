/* ==========================================================================
   津点云 · 应用市场与商业化 设计系统  ds.js  v1.0
   全局对象 DS：
     DS.icon(name, cls)            内联 SVG 图标（线性风格，24 栅格，1.6 描边）
     DS.cover(opts)                商品封面艺术图 SVG（system / ai / hardware / solution / aiico）
     DS.card(data)                 商品卡 HTML（4 种变体）
     DS.price(n, opts) / DS.stars(v) / DS.vlogo(name, cls) / DS.spark(points, color)
     DS.mountNav(opts) / DS.mountFooter()        商城前台顶栏、页脚
     DS.mountApp(opts)                           控制台 / 平台后台 / 伙伴控台 侧栏 + 顶栏
     DS.toast(msg, type) / DS.open(sel) / DS.close(sel) / DS.setTheme(t) / DS.hydrate(root)
   声明式用法（DS.hydrate 自动处理，页面加载后自动执行一次）：
     <i data-icon="cart"></i>
     <div class="cover" data-cover="system" data-hue="indigo" data-icon="shield"></div>
     <span data-stars="4.8"></span>
     <div class="tabs" data-tabs> <a class="tab active" data-tab="p1"> ... <div class="tab-pane active" id="p1">
     <button data-open="#m1"> / <button data-close> / <button data-toast="已加入购物车" data-toast-type="ok">
     <span data-countdown="86400"></span> / <b data-count-to="12860"></b> / class="reveal"
   ========================================================================== */
(function () {
  'use strict';
  var script = document.currentScript;
  var BASE = script ? script.src.replace(/assets\/ds\.js.*$/, '') : '../';
  var DS = { base: BASE };
  var uid = 0;

  /* ------------------------------ 图标库 ------------------------------ */
  var I = {
    search: '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
    cart: '<path d="M3 4h2.5l2.2 11h10.6l2-8H6.6"/><circle cx="9.5" cy="19" r="1.4"/><circle cx="17" cy="19" r="1.4"/>',
    wallet: '<path d="M4 7.5A2.5 2.5 0 0 1 6.5 5H18v3"/><path d="M4 7.5V17a2.500 2.500 0 0 0 2.500 2.500H20V8H6.500A2.500 2.500 0 0 1 4 7.500Z"/><circle cx="16" cy="13.8" r="1"/>',
    bell: '<path d="M6 16v-5a6 6 0 1 1 12 0v5l1.5 2h-15L6 16Z"/><path d="M10 20.500a2 2 0 0 0 4 0"/>',
    user: '<circle cx="12" cy="8" r="3.6"/><path d="M4.500 20c.8-3.600 3.800-5.500 7.500-5.500s6.700 1.900 7.500 5.500"/>',
    users: '<circle cx="9" cy="8.500" r="3.200"/><path d="M2.800 19.500c.6-3.200 3-4.900 6.200-4.900s5.600 1.700 6.200 4.900"/><path d="M15.500 5.600a3.200 3.200 0 0 1 0 5.800M17.800 14.900c1.900.6 3.100 2.100 3.500 4.600"/>',
    building: '<path d="M5 20V5.500A1.500 1.500 0 0 1 6.500 4h7A1.500 1.500 0 0 1 15 5.500V20M15 10h3.500a1.500 1.500 0 0 1 1.500 1.500V20M3 20h18"/><path d="M8.500 8h3M8.500 12h3M8.500 16h3"/>',
    grid: '<rect x="4" y="4" width="6.5" height="6.5" rx="1.5"/><rect x="13.5" y="4" width="6.5" height="6.5" rx="1.5"/><rect x="4" y="13.5" width="6.5" height="6.5" rx="1.5"/><rect x="13.5" y="13.5" width="6.5" height="6.5" rx="1.5"/>',
    layers: '<path d="m12 3.500 8.500 4.500-8.500 4.500L3.500 8 12 3.500Z"/><path d="m3.500 12 8.500 4.500 8.500-4.500M3.500 16l8.500 4.500 8.500-4.500"/>',
    box: '<path d="M12 3 20 7.500v9L12 21l-8-4.500v-9L12 3Z"/><path d="m4 7.500 8 4.500 8-4.500M12 12v9"/>',
    cpu: '<rect x="6.500" y="6.500" width="11" height="11" rx="2"/><rect x="10" y="10" width="4" height="4" rx=".8"/><path d="M9.500 3.500v3M14.500 3.500v3M9.500 17.500v3M14.500 17.500v3M3.500 9.500h3M3.500 14.500h3M17.500 9.500h3M17.500 14.500h3"/>',
    sparkles: '<path d="M10 4.500 11.600 9a2 2 0 0 0 1.400 1.400l4.500 1.600-4.500 1.600a2 2 0 0 0-1.400 1.400L10 19.500 8.400 15A2 2 0 0 0 7 13.600L2.500 12 7 10.400A2 2 0 0 0 8.400 9L10 4.500Z"/><path d="M18.500 3.500v4M16.500 5.500h4M19 17v3M17.500 18.500h3"/>',
    bolt: '<path d="M13 3 5 13.500h6l-.5 7.500L19 10h-6V3Z"/>',
    shield: '<path d="M12 3.200 19 6v5.500c0 4.300-2.900 7.800-7 9.300-4.100-1.500-7-5-7-9.300V6l7-2.800Z"/>',
    'shield-check': '<path d="M12 3.200 19 6v5.500c0 4.300-2.900 7.800-7 9.300-4.100-1.500-7-5-7-9.300V6l7-2.800Z"/><path d="m9 12 2.200 2.200 4-4.200"/>',
    file: '<path d="M7.500 3.500h6L18 8v11a1.500 1.500 0 0 1-1.500 1.500h-9A1.500 1.500 0 0 1 6 19V5a1.500 1.500 0 0 1 1.500-1.500Z"/><path d="M13.500 3.500V8H18"/>',
    'file-text': '<path d="M7.500 3.500h6L18 8v11a1.500 1.500 0 0 1-1.500 1.500h-9A1.500 1.500 0 0 1 6 19V5a1.500 1.500 0 0 1 1.500-1.500Z"/><path d="M13.500 3.500V8H18M9 12.500h6M9 16h4"/>',
    clipboard: '<rect x="5.500" y="5" width="13" height="15.500" rx="2"/><path d="M9 5a1.500 1.500 0 0 1 1.500-1.500h3A1.500 1.500 0 0 1 15 5v1.500H9V5ZM9 11.500h6M9 15.500h4"/>',
    check: '<path d="m5 12.500 4.500 4.500L19 7.500"/>',
    'check-circle': '<circle cx="12" cy="12" r="8.500"/><path d="m8.500 12.200 2.500 2.500 4.500-5"/>',
    x: '<path d="M6 6l12 12M18 6 6 18"/>',
    plus: '<path d="M12 5v14M5 12h14"/>',
    minus: '<path d="M5 12h14"/>',
    'chevron-right': '<path d="m9 5.500 6.500 6.500L9 18.500"/>',
    'chevron-left': '<path d="M15 5.500 8.500 12l6.500 6.500"/>',
    'chevron-down': '<path d="m5.500 9 6.500 6.500L18.500 9"/>',
    'chevron-up': '<path d="m5.500 15 6.500-6.500L18.500 15"/>',
    'arrow-right': '<path d="M4.500 12h15M13.500 6l6 6-6 6"/>',
    'arrow-up-right': '<path d="M7 17 17 7M8.500 7H17v8.500"/>',
    'arrow-up': '<path d="M12 19.500v-15M6 10.500l6-6 6 6"/>',
    'arrow-down': '<path d="M12 4.500v15M6 13.500l6 6 6-6"/>',
    star: '<path d="m12 3.500 2.600 5.400 5.900.8-4.300 4.100 1 5.900L12 16.900l-5.200 2.800 1-5.900-4.300-4.100 5.900-.8L12 3.500Z"/>',
    heart: '<path d="M12 20s-7.500-4.500-7.500-10A4.300 4.300 0 0 1 12 7.300 4.300 4.300 0 0 1 19.500 10c0 5.500-7.500 10-7.500 10Z"/>',
    tag: '<path d="M3.500 12.300V5A1.500 1.500 0 0 1 5 3.500h7.300l8.200 8.200a1.500 1.500 0 0 1 0 2.100l-6.700 6.700a1.500 1.500 0 0 1-2.100 0l-8.200-8.200Z"/><circle cx="8" cy="8" r="1.2"/>',
    ticket: '<path d="M3.500 9V6.500A1.500 1.500 0 0 1 5 5h14a1.500 1.500 0 0 1 1.500 1.500V9a3 3 0 0 0 0 6v2.500A1.500 1.500 0 0 1 19 19H5a1.500 1.500 0 0 1-1.500-1.500V15a3 3 0 0 0 0-6Z"/><path d="M14 5v2.500M14 10.800v2.400M14 16.500V19"/>',
    gift: '<rect x="4" y="8.500" width="16" height="4" rx="1"/><path d="M5.500 12.500V20h13v-7.500M12 8.500V20M12 8.500S10.500 4 8 4.500s-1.500 4 4 4Zm0 0s1.500-4.500 4-4 1.500 4-4 4Z"/>',
    fire: '<path d="M12 21c-3.900 0-6.500-2.700-6.500-6.200 0-2.500 1.500-4.200 2.800-5.800.4 1.500 1.200 2.300 2.200 2.800C10 8 11.500 5 14 3c0 3 4.500 5.500 4.500 11.200 0 4-2.800 6.800-6.500 6.800Z"/>',
    clock: '<circle cx="12" cy="12" r="8.500"/><path d="M12 7.500V12l3 2"/>',
    calendar: '<rect x="4" y="5.500" width="16" height="14.500" rx="2"/><path d="M4 10h16M8.500 3.500v4M15.500 3.500v4"/>',
    chart: '<path d="M4 20h16M7 16.500v-5M12 16.500v-10M17 16.500v-8"/>',
    pie: '<path d="M11 4.500A8 8 0 1 0 19.500 13H11V4.500Z"/><path d="M14.500 3.800a7 7 0 0 1 5.700 5.700h-5.700V3.800Z"/>',
    trending: '<path d="m3.500 16.500 5.500-5.500 4 4 7.500-7.500M15 7.500h5.500V13"/>',
    settings: '<path d="M4 7h9M17 7h3M4 17h3M11 17h9"/><circle cx="15" cy="7" r="2"/><circle cx="9" cy="17" r="2"/>',
    home: '<path d="M4 10.500 12 4l8 6.500V19a1.500 1.500 0 0 1-1.500 1.500h-13A1.500 1.500 0 0 1 4 19v-8.500Z"/><path d="M9.500 20.500v-6h5v6"/>',
    store: '<path d="M4 9.500 5.500 4h13L20 9.500M4 9.500a2.700 2.700 0 0 0 5.300 0 2.700 2.700 0 0 0 5.400 0 2.700 2.700 0 0 0 5.300 0M5.500 12v8.500h13V12M10 20.500V16h4v4.500"/>',
    truck: '<path d="M3 6.500h10.500v10H3zM13.500 10h4l3 3.500v3h-7"/><circle cx="7" cy="17.500" r="1.800"/><circle cx="17" cy="17.500" r="1.800"/>',
    wrench: '<path d="M14.800 6.300a4 4 0 0 0-5.300 5.200L4 17a2.100 2.100 0 0 0 3 3l5.500-5.500a4 4 0 0 0 5.200-5.300l-2.500 2.500-2.200-.7-.7-2.200 2.500-2.500Z"/>',
    headset: '<path d="M4.500 14v-2a7.500 7.500 0 0 1 15 0v2"/><rect x="3.500" y="13.500" width="3.500" height="5.500" rx="1.500"/><rect x="17" y="13.500" width="3.500" height="5.500" rx="1.500"/><path d="M19 19c0 1.500-2 2-5 2"/>',
    download: '<path d="M12 4v11M7.500 11l4.500 4.500 4.500-4.500M4.500 19.500h15"/>',
    upload: '<path d="M12 15.500v-11M7.500 8.500 12 4l4.500 4.500M4.500 19.500h15"/>',
    eye: '<path d="M2.500 12S6 5.500 12 5.500s9.500 6.500 9.500 6.500-3.500 6.500-9.500 6.500S2.500 12 2.500 12Z"/><circle cx="12" cy="12" r="2.800"/>',
    lock: '<rect x="5" y="10.500" width="14" height="10" rx="2"/><path d="M8 10.500V8a4 4 0 0 1 8 0v2.500"/>',
    receipt: '<path d="M6 3.500h12v17l-2.400-1.500-2.400 1.500-2.400-1.500-2.400 1.500L6 20.500v-17Z"/><path d="M9 8.500h6M9 12.500h6"/>',
    pen: '<path d="M4 20h4L19.500 8.500a2.100 2.100 0 0 0-3-3L5 17l-1 3Z"/><path d="m14.500 7.500 3 3"/>',
    card: '<rect x="3" y="5.500" width="18" height="13" rx="2"/><path d="M3 10h18M7 15h3"/>',
    coins: '<circle cx="9" cy="9" r="5.500"/><path d="M14.800 9.200a5.500 5.500 0 1 1-5.600 5.600M9 7v4M7.500 9h3"/>',
    crown: '<path d="M4 17.500 3 8l5 3.500L12 5l4 6.500L21 8l-1 9.500H4ZM4.500 20.500h15"/>',
    medal: '<circle cx="12" cy="14.500" r="5.500"/><path d="M8.500 10 6 3.500h4l2 4 2-4h4L15.500 10"/>',
    globe: '<circle cx="12" cy="12" r="8.500"/><path d="M3.500 12h17M12 3.500c2.500 2.500 3.500 5.300 3.500 8.500s-1 6-3.500 8.500c-2.500-2.500-3.500-5.300-3.500-8.500s1-6 3.500-8.500Z"/>',
    wifi: '<path d="M3 9.500a13 13 0 0 1 18 0M6 13a8.500 8.500 0 0 1 12 0M9 16.300a4.300 4.300 0 0 1 6 0"/><circle cx="12" cy="19.300" r=".6"/>',
    sensor: '<circle cx="12" cy="12" r="2.200"/><path d="M7.800 7.800a6 6 0 0 0 0 8.400M16.200 7.800a6 6 0 0 1 0 8.400M5 5a10 10 0 0 0 0 14M19 5a10 10 0 0 1 0 14"/>',
    router: '<rect x="3.500" y="13" width="17" height="6.500" rx="2"/><path d="M7 16.300h.01M10.500 16.300h.01M16.500 13V8M13.800 6.300a3.800 3.800 0 0 1 5.400 0"/>',
    helmet: '<path d="M4 16.500v-2a8 8 0 0 1 16 0v2M2.500 16.500h19v2a1 1 0 0 1-1 1h-17a1 1 0 0 1-1-1v-2ZM10 6.800V11M14 6.800V11"/>',
    scan: '<path d="M4 8V5.500A1.500 1.500 0 0 1 5.500 4H8M16 4h2.500A1.500 1.500 0 0 1 20 5.500V8M20 16v2.500a1.500 1.500 0 0 1-1.500 1.500H16M8 20H5.500A1.500 1.500 0 0 1 4 18.500V16M4 12h16"/>',
    camera: '<path d="M4 8.500A1.500 1.500 0 0 1 5.500 7H8l1.500-2.500h5L16 7h2.500A1.500 1.500 0 0 1 20 8.500v9a1.500 1.500 0 0 1-1.500 1.500h-13A1.500 1.500 0 0 1 4 17.500v-9Z"/><circle cx="12" cy="13" r="3.200"/>',
    mic: '<rect x="9" y="3.500" width="6" height="10.500" rx="3"/><path d="M5.500 11.500a6.500 6.500 0 0 0 13 0M12 18v3"/>',
    message: '<path d="M4.500 5.500h15A1.500 1.500 0 0 1 21 7v9a1.500 1.500 0 0 1-1.500 1.500H11L6.500 21v-3.500h-2A1.500 1.500 0 0 1 3 16V7a1.500 1.500 0 0 1 1.500-1.500Z"/>',
    wand: '<path d="M5 19 15.500 8.500M14 7l3 3M17.500 3.500v3M16 5h3M20 10.500v2M19 11.500h2M9.500 4v2M8.500 5h2"/>',
    database: '<ellipse cx="12" cy="6.500" rx="7" ry="3"/><path d="M5 6.500v11c0 1.700 3.100 3 7 3s7-1.300 7-3v-11M5 12c0 1.700 3.100 3 7 3s7-1.300 7-3"/>',
    link: '<path d="M10 14a4 4 0 0 0 5.700 0l3-3A4 4 0 0 0 13 5.300l-1 1M14 10a4 4 0 0 0-5.700 0l-3 3a4 4 0 0 0 5.700 5.700l1-1"/>',
    filter: '<path d="M4 5.500h16l-6 7.500v6l-4-2v-4L4 5.500Z"/>',
    more: '<circle cx="5.500" cy="12" r="1.200"/><circle cx="12" cy="12" r="1.200"/><circle cx="18.500" cy="12" r="1.200"/>',
    menu: '<path d="M4 7h16M4 12h16M4 17h16"/>',
    sun: '<circle cx="12" cy="12" r="4"/><path d="M12 2.500V5M12 19v2.500M2.500 12H5M19 12h2.500M5.300 5.300l1.800 1.800M16.900 16.900l1.800 1.800M5.300 18.700l1.800-1.800M16.900 7.100l1.800-1.800"/>',
    moon: '<path d="M20 14.500A8.500 8.500 0 0 1 9.500 4 7.500 7.500 0 1 0 20 14.500Z"/>',
    refresh: '<path d="M19.500 12a7.500 7.500 0 0 1-13.300 4.700M4.500 12a7.500 7.500 0 0 1 13.300-4.700M18 3.500v4h-4M6 20.500v-4h4"/>',
    info: '<circle cx="12" cy="12" r="8.500"/><path d="M12 11v5.500M12 7.700h.01"/>',
    alert: '<path d="M12 4 21 19.500H3L12 4Z"/><path d="M12 10v4.500M12 17h.01"/>',
    help: '<circle cx="12" cy="12" r="8.500"/><path d="M9.500 9.500a2.500 2.500 0 1 1 3.500 2.300c-.7.4-1 .9-1 1.700M12 16.800h.01"/>',
    play: '<path d="M8 5.500v13l11-6.500L8 5.500Z"/>',
    'map-pin': '<path d="M12 21s-6.500-5.500-6.500-11a6.500 6.500 0 0 1 13 0c0 5.500-6.500 11-6.500 11Z"/><circle cx="12" cy="10" r="2.300"/>',
    thermometer: '<path d="M10 13.500v-8a2 2 0 0 1 4 0v8a4 4 0 1 1-4 0Z"/><path d="M12 9v7"/>',
    factory: '<path d="M3.500 20.500V10L9 13.500V10l5.500 3.500v-9h5v16h-16Z"/><path d="M7.500 17h2M12.500 17h2"/>',
    book: '<path d="M5 4.500h10.500A2.500 2.500 0 0 1 18 7v13.500H7.500A2.500 2.500 0 0 1 5 18V4.500Z"/><path d="M5 18a2.500 2.500 0 0 1 2.500-2.500H18"/>',
    target: '<circle cx="12" cy="12" r="8.500"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1.500"/>',
    flow: '<rect x="3.500" y="4" width="6" height="5" rx="1.200"/><rect x="14.500" y="4" width="6" height="5" rx="1.200"/><rect x="14.500" y="15" width="6" height="5" rx="1.200"/><path d="M9.500 6.500h5M6.500 9v6.500a2 2 0 0 0 2 2h6"/>',
    printer: '<path d="M7 8.500V4h10v4.500M7 17H5a1.500 1.500 0 0 1-1.500-1.500V10A1.500 1.500 0 0 1 5 8.500h14a1.500 1.500 0 0 1 1.500 1.500v5.500A1.500 1.500 0 0 1 19 17h-2"/><path d="M7 14h10v6.500H7z"/>',
    form: '<rect x="4" y="4" width="16" height="16" rx="2"/><path d="M8 9h8M8 13h8M8 17h4"/>',
    dashboard: '<rect x="4" y="4" width="7" height="9" rx="1.500"/><rect x="13" y="4" width="7" height="5" rx="1.500"/><rect x="13" y="11" width="7" height="9" rx="1.500"/><rect x="4" y="15" width="7" height="5" rx="1.500"/>',
    logout: '<path d="M10 4.500H6A1.500 1.500 0 0 0 4.500 6v12A1.500 1.500 0 0 0 6 19.500h4M15 8l4 4-4 4M19 12H9.500"/>',
    copy: '<rect x="8.500" y="8.500" width="11" height="11" rx="2"/><path d="M15.500 8.500V6A1.500 1.500 0 0 0 14 4.500H6A1.500 1.500 0 0 0 4.500 6v8A1.500 1.500 0 0 0 6 15.500h2.500"/>',
    trash: '<path d="M4.500 7h15M9.500 7V4.500h5V7M6.500 7l.8 12a1.500 1.500 0 0 0 1.500 1.500h6.400a1.500 1.500 0 0 0 1.500-1.500l.8-12M10 11v5.500M14 11v5.500"/>',
    qrcode: '<rect x="4" y="4" width="6" height="6" rx="1"/><rect x="14" y="4" width="6" height="6" rx="1"/><rect x="4" y="14" width="6" height="6" rx="1"/><path d="M14 14h2.500v2.500H14zM18.500 18.500H20V20M20 14v1.500M14 20h1.500"/>',
    thumb: '<path d="M7.500 11v9.500H5a1 1 0 0 1-1-1V12a1 1 0 0 1 1-1h2.500Zm0 0L11 3.500A2.500 2.500 0 0 1 13.500 6v4h4.800a1.800 1.800 0 0 1 1.800 2.100L19 18.900a1.800 1.800 0 0 1-1.800 1.600H7.500"/>',
    swap: '<path d="M4 8.500h15M15 4.500l4 4-4 4M20 15.500H5M9 11.500l-4 4 4 4"/>',
    percent: '<path d="M6 18 18 6"/><circle cx="7.500" cy="7.500" r="2.200"/><circle cx="16.500" cy="16.500" r="2.200"/>',
    quote: '<path d="M10 7c-3 1-4.500 3.200-4.500 6.500V17H10v-4.500H7.800c0-1.800.8-3 2.200-3.700V7ZM18.500 7c-3 1-4.500 3.200-4.500 6.500V17h4.500v-4.500h-2.200c0-1.800.8-3 2.200-3.700V7Z"/>',
    phone: '<rect x="7" y="3" width="10" height="18" rx="2.500"/><path d="M11 18h2"/>',
    key: '<circle cx="8" cy="15" r="4"/><path d="m11 12 8.500-8.500M16 7l2.500 2.500M13.500 9.500l2 2"/>',
    send: '<path d="M20.500 3.500 3.500 10l6.500 3 3 6.500 7.500-16ZM10 13l4.500-4.500"/>',
    stamp: '<path d="M9 13.500c.5-1.500-1.500-3-1.500-5.500a4.500 4.500 0 0 1 9 0c0 2.500-2 4-1.500 5.500M5 13.500h14a1 1 0 0 1 1 1v3H4v-3a1 1 0 0 1 1-1ZM5 20.500h14"/>',
    bank: '<path d="M3.500 9.500 12 4l8.500 5.500v1.500h-17V9.500ZM6 11v6.500M10 11v6.500M14 11v6.500M18 11v6.500M3.500 20.500h17M4.500 17.500h15"/>',
    rocket: '<path d="M12 15.500 8.500 12c.5-4 3-7.500 8-8.500 1 0 3 .5 3 3-1 5-4.500 7.500-8.500 8l1 1Z"/><path d="M8.500 12H5l2-3.500 3-.5M12 15.500V19l3.500-2 .5-3M5.500 15.500c-1.500 1-2 4.500-2 4.500s3.500-.5 4.500-2"/><circle cx="15" cy="9" r="1.300"/>'
  };
  DS.icons = Object.keys(I);
  DS.icon = function (name, cls) {
    return '<svg class="ico' + (cls ? ' ' + cls : '') + '" viewBox="0 0 24 24" aria-hidden="true">' + (I[name] || I.box) + '</svg>';
  };
  var ic = DS.icon;
  function icAt(name, x, y, size, color, sw) {
    return '<svg x="' + x + '" y="' + y + '" width="' + size + '" height="' + size + '" viewBox="0 0 24 24" fill="none" stroke="' + (color || '#fff') + '" stroke-width="' + (sw || 1.6) + '" stroke-linecap="round" stroke-linejoin="round">' + (I[name] || I.box) + '</svg>';
  }

  /* ------------------------------ 色系 ------------------------------ */
  var HUES = {
    indigo: ['#5b4bff', '#8f7bff', '#4cc9ff'], violet: ['#8b3dff', '#c084fc', '#f0abfc'], blue: ['#2563eb', '#60a5fa', '#a5f3fc'],
    cyan: ['#0891b2', '#22d3ee', '#a7f3d0'], teal: ['#0d9488', '#2dd4bf', '#bef264'], emerald: ['#059669', '#34d399', '#d9f99d'],
    amber: ['#d97706', '#fbbf24', '#fde68a'], orange: ['#ea580c', '#fb923c', '#fde047'], rose: ['#e11d48', '#fb7185', '#fdba74'],
    pink: ['#db2777', '#f472b6', '#c4b5fd'], slate: ['#475569', '#94a3b8', '#e2e8f0'], gold: ['#b7791f', '#f2c879', '#fff1c9']
  };
  DS.hues = HUES;
  function hx(h) { h = h.replace('#', ''); return [parseInt(h.substr(0, 2), 16), parseInt(h.substr(2, 2), 16), parseInt(h.substr(4, 2), 16)]; }
  function mix(a, b, t) { var x = hx(a), y = hx(b); return 'rgb(' + x.map(function (v, i) { return Math.round(v + (y[i] - v) * t); }).join(',') + ')'; }
  function hash(s) { var h = 7; s = String(s || ''); for (var i = 0; i < s.length; i++) h = (h * 31 + s.charCodeAt(i)) >>> 0; return h; }

  /* ------------------------------ 封面艺术图 ------------------------------ */
  function defs(u, c) {
    return '<defs>' +
      '<linearGradient id="g' + u + '" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="' + mix(c[0], '#0a0b12', .62) + '"/><stop offset=".55" stop-color="' + mix(c[0], '#07080c', .84) + '"/><stop offset="1" stop-color="' + mix(c[2], '#07080c', .8) + '"/></linearGradient>' +
      '<radialGradient id="a' + u + '"><stop offset="0" stop-color="' + c[0] + '" stop-opacity=".95"/><stop offset="1" stop-color="' + c[0] + '" stop-opacity="0"/></radialGradient>' +
      '<radialGradient id="b' + u + '"><stop offset="0" stop-color="' + c[2] + '" stop-opacity=".55"/><stop offset="1" stop-color="' + c[2] + '" stop-opacity="0"/></radialGradient>' +
      '<linearGradient id="s' + u + '" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stop-color="' + c[1] + '"/><stop offset="1" stop-color="' + c[2] + '"/></linearGradient>' +
      '<linearGradient id="t' + u + '" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="' + c[1] + '"/><stop offset="1" stop-color="' + c[0] + '"/></linearGradient>' +
      '<linearGradient id="f' + u + '" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="' + c[2] + '" stop-opacity=".45"/><stop offset="1" stop-color="' + c[2] + '" stop-opacity="0"/></linearGradient>' +
      '<linearGradient id="k' + u + '" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#4a5068"/><stop offset=".5" stop-color="#262a3a"/><stop offset="1" stop-color="#12141d"/></linearGradient>' +
      '<linearGradient id="h' + u + '" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#fff" stop-opacity=".5"/><stop offset=".5" stop-color="#fff" stop-opacity="0"/></linearGradient>' +
      '<radialGradient id="e' + u + '"><stop offset="0" stop-color="#000" stop-opacity=".7"/><stop offset="1" stop-color="#000" stop-opacity="0"/></radialGradient>' +
      '<pattern id="p' + u + '" width="20" height="20" patternUnits="userSpaceOnUse"><path d="M20 0H0V20" fill="none" stroke="#fff" stroke-opacity=".055"/></pattern>' +
      '<linearGradient id="q' + u + '" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#fff" stop-opacity=".9"/><stop offset="1" stop-color="#fff" stop-opacity="0"/></linearGradient>' +
      '<mask id="m' + u + '"><rect width="700" height="250" fill="url(#q' + u + ')"/></mask>' +
      '</defs>';
  }
  function sparkle(x, y, r, o) {
    return '<path d="M' + x + ' ' + (y - r) + 'q' + (r * .15) + ' ' + (r * .85) + ' ' + r + ' ' + r + 'q-' + (r * .85) + ' ' + (r * .15) + ' -' + r + ' ' + r + 'q-' + (r * .15) + ' -' + (r * .85) + ' -' + r + ' -' + r + 'q' + (r * .85) + ' -' + (r * .15) + ' ' + r + ' -' + r + 'Z" fill="#fff" opacity="' + (o || .9) + '"/>';
  }
  function tile(u, x, y, s, icon) {
    var r = s * .28;
    return '<g transform="translate(' + x + ' ' + y + ')"><rect x="4" y="10" width="' + (s - 8) + '" height="' + s + '" rx="' + r + '" fill="#000" opacity=".35"/>' +
      '<rect width="' + s + '" height="' + s + '" rx="' + r + '" fill="url(#t' + u + ')"/><rect width="' + s + '" height="' + s + '" rx="' + r + '" fill="url(#h' + u + ')" opacity=".7"/>' +
      '<rect x=".5" y=".5" width="' + (s - 1) + '" height="' + (s - 1) + '" rx="' + r + '" fill="none" stroke="#fff" stroke-opacity=".45"/>' + icAt(icon, s * .25, s * .25, s * .5, '#fff', 1.7) + '</g>';
  }
  var CHARTS = [
    'M0 44 C12 40 18 24 30 26 S50 40 62 22 S82 6 94 10',
    'M0 38 C14 42 20 12 34 16 S52 34 64 30 S84 4 94 14',
    'M0 48 C10 30 22 34 32 20 S54 28 66 12 S86 18 94 4'
  ];
  function artSystem(u, c, o) {
    var ch = CHARTS[hash(o.seed || o.icon) % 3], bars = '', i;
    for (i = 0; i < 4; i++) bars += '<rect x="16" y="' + (44 + i * 15) + '" width="32" height="6" rx="3" fill="' + (i === (hash(o.icon) % 4) ? c[1] : '#fff') + '" opacity="' + (i === (hash(o.icon) % 4) ? .95 : .16) + '"/>';
    var kp = '';
    for (i = 0; i < 3; i++) kp += '<rect x="' + (62 + i * 56) + '" y="32" width="50" height="30" rx="6" fill="#fff" opacity=".07"/><rect x="' + (69 + i * 56) + '" y="39" width="18" height="3.500" rx="1.700" fill="#fff" opacity=".3"/><rect x="' + (69 + i * 56) + '" y="48" width="' + (24 + i * 5) + '" height="7" rx="3" fill="' + (i === 0 ? c[2] : '#fff') + '" opacity="' + (i === 0 ? .95 : .7) + '"/>';
    var rows = '';
    for (i = 0; i < 5; i++) rows += '<circle cx="183" cy="' + (82 + i * 14) + '" r="2.500" fill="' + (i < 2 ? c[2] : '#fff') + '" opacity="' + (i < 2 ? 1 : .3) + '"/><rect x="190" y="' + (79.500 + i * 14) + '" width="' + (28 - (i % 3) * 5) + '" height="5" rx="2.500" fill="#fff" opacity=".2"/>';
    return '<g transform="translate(140 46) rotate(-5 118 80)">' +
      '<rect x="8" y="14" width="236" height="160" rx="12" fill="#000" opacity=".35"/>' +
      '<rect width="236" height="160" rx="12" fill="' + mix(c[0], '#10121c', .8) + '" fill-opacity=".86"/><rect width="236" height="160" rx="12" fill="url(#h' + u + ')" opacity=".12"/>' +
      '<rect x=".5" y=".5" width="235" height="159" rx="12" fill="none" stroke="#fff" stroke-opacity=".24"/>' +
      '<circle cx="14" cy="13" r="2.800" fill="#ff6b6b"/><circle cx="24" cy="13" r="2.800" fill="#ffd166"/><circle cx="34" cy="13" r="2.800" fill="#4ade80"/><rect x="92" y="9" width="52" height="8" rx="4" fill="#fff" opacity=".1"/>' +
      '<rect x="10" y="32" width="44" height="118" rx="6" fill="#fff" opacity=".05"/>' + bars + kp +
      '<rect x="62" y="70" width="106" height="80" rx="6" fill="#fff" opacity=".06"/><g transform="translate(68 86)"><path d="' + ch + ' V58 H0Z" fill="url(#f' + u + ')"/><path d="' + ch + '" fill="none" stroke="url(#s' + u + ')" stroke-width="2.200" stroke-linecap="round"/></g>' +
      '<rect x="174" y="70" width="52" height="80" rx="6" fill="#fff" opacity=".06"/>' + rows + '</g>' +
      tile(u, 44, 118, 76, o.icon || 'grid') + sparkle(128, 96, 7, .85) + sparkle(70, 66, 4, .5);
  }
  function artAI(u, c, o) {
    var cx = 268, cy = 125, s = '';
    s += '<path d="M-10 150 C70 110 110 190 190 140 S250 120 ' + cx + ' ' + cy + '" fill="none" stroke="url(#s' + u + ')" stroke-width="1.600" opacity=".9"/>' +
      '<path d="M-10 100 C60 130 120 60 180 100 S240 130 ' + cx + ' ' + cy + '" fill="none" stroke="url(#s' + u + ')" stroke-width="1.200" opacity=".55"/>' +
      '<path d="M-10 200 C80 180 130 220 200 170 S250 140 ' + cx + ' ' + cy + '" fill="none" stroke="url(#s' + u + ')" stroke-width="1" opacity=".35"/>';
    s += '<circle cx="' + cx + '" cy="' + cy + '" r="110" fill="url(#a' + u + ')" opacity=".55"/>';
    s += '<circle cx="' + cx + '" cy="' + cy + '" r="52" fill="none" stroke="' + c[1] + '" stroke-opacity=".6"/><circle cx="' + cx + '" cy="' + cy + '" r="78" fill="none" stroke="' + c[1] + '" stroke-opacity=".32" stroke-dasharray="3 6"/><circle cx="' + cx + '" cy="' + cy + '" r="106" fill="none" stroke="' + c[2] + '" stroke-opacity=".16"/>';
    s += '<circle cx="' + (cx + 52) + '" cy="' + cy + '" r="4" fill="' + c[2] + '"/><circle cx="' + (cx - 55) + '" cy="' + (cy - 55) + '" r="5" fill="#fff"/><circle cx="' + (cx + 38) + '" cy="' + (cy + 68) + '" r="3.500" fill="' + c[1] + '"/><circle cx="' + (cx - 26) + '" cy="' + (cy + 45) + '" r="2.500" fill="#fff" opacity=".7"/>';
    s += tile(u, cx - 34, cy - 34, 68, o.icon || 'sparkles');
    s += sparkle(cx + 70, cy - 62, 9, .95) + sparkle(cx - 86, cy + 20, 5, .6) + sparkle(96, 70, 6, .7);
    /* 左侧「对话气泡」玻璃片 */
    s += '<g transform="translate(34 92)"><rect width="120" height="34" rx="10" fill="#fff" opacity=".09"/><rect x=".5" y=".5" width="119" height="33" rx="10" fill="none" stroke="#fff" stroke-opacity=".2"/><rect x="12" y="10" width="64" height="5" rx="2.500" fill="#fff" opacity=".65"/><rect x="12" y="20" width="40" height="4" rx="2" fill="#fff" opacity=".3"/><circle cx="103" cy="17" r="7" fill="url(#t' + u + ')"/></g>' +
      '<g transform="translate(52 134)"><rect width="92" height="26" rx="9" fill="url(#t' + u + ')" opacity=".5"/><rect x="12" y="10.500" width="52" height="5" rx="2.500" fill="#fff" opacity=".8"/></g>';
    return s;
  }
  var DEVICES = {
    terminal: function (u, c) {
      var rows = '', i;
      for (i = 0; i < 4; i++) rows += '<circle cx="19" cy="' + (50 + i * 14) + '" r="3.200" fill="' + (i < 3 ? c[2] : '#fff') + '" opacity="' + (i < 3 ? 1 : .3) + '"/><rect x="27" y="' + (47.500 + i * 14) + '" width="' + (46 - i * 6) + '" height="5" rx="2.500" fill="#fff" opacity=".4"/>';
      return '<path d="M214 30 L330 -20 L400 60 Z" fill="' + c[2] + '" opacity=".1"/>' +
        '<g transform="translate(152 26) rotate(9 48 97)"><rect x="6" y="10" width="96" height="192" rx="18" fill="#000" opacity=".45"/>' +
        '<rect width="96" height="192" rx="17" fill="url(#k' + u + ')"/><rect x=".5" y=".5" width="95" height="191" rx="17" fill="none" stroke="#fff" stroke-opacity=".3"/>' +
        '<rect x="7" y="22" width="82" height="130" rx="8" fill="#05060a"/><rect x="7" y="22" width="82" height="130" rx="8" fill="url(#t' + u + ')" opacity=".32"/>' +
        '<rect x="14" y="30" width="36" height="6" rx="3" fill="#fff" opacity=".9"/><rect x="64" y="30" width="18" height="6" rx="3" fill="' + c[2] + '"/>' + rows +
        '<rect x="14" y="110" width="68" height="32" rx="6" fill="#fff" opacity=".1"/><path d="M20 134 l10 -10 l10 6 l14 -16 l14 8 l8 -6" fill="none" stroke="' + c[2] + '" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>' +
        '<rect x="28" y="7" width="40" height="7" rx="3.500" fill="#05060a"/><circle cx="76" cy="10.500" r="2.200" fill="' + c[2] + '"/>' +
        '<rect x="32" y="162" width="32" height="18" rx="9" fill="url(#t' + u + ')"/><rect x="12" y="166" width="12" height="10" rx="3" fill="#fff" opacity=".12"/><rect x="72" y="166" width="12" height="10" rx="3" fill="#fff" opacity=".12"/>' +
        '<rect x="-3" y="60" width="3" height="26" rx="1.500" fill="' + c[1] + '"/><rect x="7" y="22" width="82" height="130" rx="8" fill="url(#h' + u + ')" opacity=".22"/></g>';
    },
    sensor: function (u, c) {
      var v = '', i;
      for (i = 0; i < 5; i++) v += '<rect x="' + (180 + i * 9) + '" y="150" width="4" height="12" rx="2" fill="#000" opacity=".6"/>';
      return '<path d="M96 80a70 70 0 0 0 0 90M76 62a100 100 0 0 0 0 126M304 80a70 70 0 0 1 0 90M324 62a100 100 0 0 1 0 126" fill="none" stroke="' + c[2] + '" stroke-width="2" stroke-linecap="round" opacity=".5"/>' +
        '<circle cx="204" cy="134" r="74" fill="#000" opacity=".4"/><circle cx="200" cy="124" r="74" fill="url(#k' + u + ')"/><circle cx="200" cy="124" r="73.500" fill="none" stroke="#fff" stroke-opacity=".3"/>' +
        '<circle cx="200" cy="124" r="58" fill="#090a10"/><circle cx="200" cy="124" r="58" fill="none" stroke="url(#s' + u + ')" stroke-width="3.500" stroke-dasharray="250 400" stroke-linecap="round" transform="rotate(-150 200 124)"/>' +
        '<circle cx="200" cy="124" r="46" fill="url(#t' + u + ')" opacity=".22"/>' +
        '<rect x="170" y="98" width="34" height="18" rx="4" fill="#fff" opacity=".92"/><rect x="208" y="98" width="12" height="8" rx="3" fill="' + c[2] + '"/><rect x="176" y="124" width="48" height="5" rx="2.500" fill="#fff" opacity=".35"/><rect x="186" y="134" width="28" height="4" rx="2" fill="#fff" opacity=".2"/>' + v +
        '<circle cx="200" cy="62" r="3" fill="' + c[2] + '"/><circle cx="200" cy="62" r="7" fill="' + c[2] + '" opacity=".3"/><path d="M146 84a74 74 0 0 1 60 -34" fill="none" stroke="#fff" stroke-opacity=".5" stroke-width="2" stroke-linecap="round"/>';
    },
    gateway: function (u, c) {
      var led = '', p = '', v = '', i, cols = [c[2], c[2], '#4ade80', '#fff', '#fff'];
      for (i = 0; i < 5; i++) led += '<circle cx="' + (116 + i * 13) + '" cy="150" r="3" fill="' + cols[i] + '" opacity="' + (i < 3 ? 1 : .2) + '"/>' + (i < 3 ? '<circle cx="' + (116 + i * 13) + '" cy="150" r="6.500" fill="' + cols[i] + '" opacity=".25"/>' : '');
      for (i = 0; i < 4; i++) p += '<rect x="' + (216 + i * 20) + '" y="142" width="14" height="14" rx="3" fill="#05060a" stroke="#fff" stroke-opacity=".18"/>';
      for (i = 0; i < 9; i++) v += '<rect x="' + (112 + i * 8) + '" y="170" width="4" height="10" rx="2" fill="#000" opacity=".5"/>';
      return '<path d="M176 76a34 34 0 0 1 48 0M162 60a54 54 0 0 1 76 0M148 44a74 74 0 0 1 104 0" fill="none" stroke="' + c[2] + '" stroke-width="2.200" stroke-linecap="round" opacity=".6"/>' +
        '<rect x="118" y="46" width="7" height="84" rx="3.500" fill="url(#k' + u + ')" stroke="#fff" stroke-opacity=".25"/><rect x="275" y="46" width="7" height="84" rx="3.500" fill="url(#k' + u + ')" stroke="#fff" stroke-opacity=".25"/>' +
        '<rect x="98" y="124" width="216" height="82" rx="15" fill="#000" opacity=".4"/><rect x="92" y="114" width="216" height="82" rx="15" fill="url(#k' + u + ')"/><rect x="92.500" y="114.500" width="215" height="81" rx="15" fill="none" stroke="#fff" stroke-opacity=".3"/>' +
        '<rect x="104" y="124" width="192" height="8" rx="4" fill="url(#s' + u + ')" opacity=".85"/>' + led + p + v + '<rect x="216" y="168" width="54" height="5" rx="2.500" fill="#fff" opacity=".25"/><rect x="216" y="178" width="34" height="4" rx="2" fill="#fff" opacity=".14"/>';
    },
    helmet: function (u, c) {
      return '<ellipse cx="200" cy="72" rx="120" ry="60" fill="url(#a' + u + ')" opacity=".4"/>' +
        '<path d="M108 166 C108 92 150 52 200 52 C250 52 292 92 292 166 Z" fill="url(#t' + u + ')"/><path d="M108 166 C108 92 150 52 200 52 C250 52 292 92 292 166 Z" fill="url(#h' + u + ')" opacity=".55"/>' +
        '<path d="M108 166 C108 92 150 52 200 52 C250 52 292 92 292 166" fill="none" stroke="#fff" stroke-opacity=".5"/>' +
        '<path d="M188 53 h24 v112 h-24 Z" fill="#fff" opacity=".14"/><path d="M150 72 C134 96 130 130 130 164 M250 72 C266 96 270 130 270 164" fill="none" stroke="#000" stroke-opacity=".18" stroke-width="6" stroke-linecap="round"/>' +
        '<rect x="86" y="160" width="228" height="22" rx="11" fill="url(#k' + u + ')"/><rect x="86.500" y="160.500" width="227" height="21" rx="10.500" fill="none" stroke="#fff" stroke-opacity=".3"/>' +
        '<rect x="170" y="116" width="60" height="38" rx="10" fill="#0a0b12" stroke="#fff" stroke-opacity=".3"/><circle cx="189" cy="135" r="10" fill="#05060a" stroke="' + c[2] + '" stroke-width="2"/><circle cx="189" cy="135" r="4" fill="' + c[2] + '"/><circle cx="186.500" cy="132.500" r="1.500" fill="#fff"/>' +
        '<rect x="206" y="126" width="16" height="5" rx="2.500" fill="#4ade80"/><rect x="206" y="136" width="16" height="5" rx="2.500" fill="#fff" opacity=".3"/>' +
        '<rect x="120" y="168" width="60" height="5" rx="2.500" fill="' + c[2] + '" opacity=".9"/><rect x="292" y="140" width="14" height="24" rx="5" fill="url(#k' + u + ')" stroke="#fff" stroke-opacity=".25"/>';
    },
    camera: function (u, c) {
      return '<path d="M286 122 L420 40 L420 210 Z" fill="' + c[2] + '" opacity=".1"/>' +
        '<rect x="150" y="34" width="70" height="12" rx="6" fill="url(#k' + u + ')" stroke="#fff" stroke-opacity=".25"/><path d="M185 46 v24 q0 12 12 12 h8" fill="none" stroke="#3a4054" stroke-width="10" stroke-linecap="round"/>' +
        '<rect x="116" y="100" width="176" height="74" rx="37" fill="#000" opacity=".4"/><rect x="110" y="88" width="176" height="74" rx="37" fill="url(#k' + u + ')"/><rect x="110.500" y="88.500" width="175" height="73" rx="36.500" fill="none" stroke="#fff" stroke-opacity=".32"/>' +
        '<path d="M124 88 h130 q14 -14 0 -16 h-120 q-18 2 -10 16Z" fill="#3a4054" stroke="#fff" stroke-opacity=".2"/>' +
        '<circle cx="250" cy="125" r="29" fill="#05060a" stroke="#fff" stroke-opacity=".25"/><circle cx="250" cy="125" r="19" fill="url(#t' + u + ')"/><circle cx="250" cy="125" r="9" fill="#05060a"/><circle cx="245" cy="119" r="3.500" fill="#fff" opacity=".8"/>' +
        '<circle cx="134" cy="125" r="3.500" fill="#4ade80"/><circle cx="134" cy="125" r="8" fill="#4ade80" opacity=".25"/><rect x="148" y="116" width="54" height="5" rx="2.500" fill="#fff" opacity=".3"/><rect x="148" y="127" width="34" height="4" rx="2" fill="#fff" opacity=".16"/>' +
        '<g fill="none" stroke="' + c[2] + '" stroke-width="2" stroke-linecap="round"><path d="M318 96 v-10 h10M362 96 v-10 h-10M318 150 v10 h10M362 150 v10 h-10"/></g><rect x="328" y="108" width="24" height="30" rx="6" fill="' + c[2] + '" opacity=".18" stroke="' + c[2] + '"/>';
    },
    badge: function (u, c) {
      return '<path d="M176 20 L200 62 L224 20" fill="none" stroke="' + c[1] + '" stroke-width="6" stroke-linecap="round" opacity=".8"/>' +
        '<rect x="156" y="66" width="100" height="150" rx="18" fill="#000" opacity=".4"/><rect x="150" y="58" width="100" height="150" rx="18" fill="url(#k' + u + ')"/><rect x="150.500" y="58.500" width="99" height="149" rx="18" fill="none" stroke="#fff" stroke-opacity=".3"/>' +
        '<rect x="186" y="66" width="28" height="7" rx="3.500" fill="#05060a"/><rect x="160" y="82" width="80" height="78" rx="10" fill="#05060a"/><rect x="160" y="82" width="80" height="78" rx="10" fill="url(#t' + u + ')" opacity=".35"/>' +
        '<circle cx="200" cy="112" r="14" fill="none" stroke="' + c[2] + '" stroke-width="2"/><circle cx="200" cy="112" r="4" fill="' + c[2] + '"/><circle cx="200" cy="112" r="24" fill="none" stroke="' + c[2] + '" stroke-opacity=".35"/>' +
        '<rect x="172" y="144" width="56" height="5" rx="2.500" fill="#fff" opacity=".5"/><circle cx="200" cy="184" r="13" fill="#e11d48"/><circle cx="200" cy="184" r="13" fill="url(#h' + u + ')" opacity=".5"/><path d="M194 184h12M200 178v12" stroke="#fff" stroke-width="2.200" stroke-linecap="round"/>';
    }
  };
  function artHW(u, c, o) {
    var d = DEVICES[o.device] || DEVICES.terminal;
    return '<circle cx="200" cy="118" r="130" fill="url(#a' + u + ')" opacity=".5"/><ellipse cx="200" cy="222" rx="130" ry="14" fill="url(#e' + u + ')"/>' + d(u, c) + sparkle(322, 54, 6, .8) + sparkle(74, 190, 4, .5);
  }
  function artSolution(u, c, o) {
    var icons = o.icons || [o.icon || 'shield', 'clipboard', 'chart'], s = '', i;
    var pos = [[-78, 12, -11], [78, 12, 11], [0, 0, 0]], order = [0, 2, 1];
    for (i = 0; i < 3; i++) {
      var p = pos[i], mid = i === 2, k = order[i];
      s += '<g transform="translate(' + (213 + p[0]) + ' ' + (48 + p[1]) + ') rotate(' + p[2] + ' 55 75)">' +
        '<rect x="5" y="10" width="110" height="150" rx="14" fill="#000" opacity=".35"/>' +
        '<rect width="110" height="150" rx="14" fill="' + mix(c[0], '#11131d', mid ? .55 : .8) + '" fill-opacity=".92"/><rect width="110" height="150" rx="14" fill="url(#h' + u + ')" opacity="' + (mid ? .28 : .12) + '"/>' +
        '<rect x=".5" y=".5" width="109" height="149" rx="14" fill="none" stroke="#fff" stroke-opacity="' + (mid ? .45 : .22) + '"/>' +
        '<rect x="14" y="14" width="38" height="38" rx="11" fill="url(#t' + u + ')"/>' + icAt(icons[k] || 'box', 23, 23, 20, '#fff', 1.800) +
        '<rect x="14" y="64" width="62" height="7" rx="3.500" fill="#fff" opacity=".8"/><rect x="14" y="78" width="82" height="4.500" rx="2.200" fill="#fff" opacity=".22"/><rect x="14" y="88" width="56" height="4.500" rx="2.200" fill="#fff" opacity=".22"/>' +
        '<rect x="14" y="106" width="82" height="30" rx="8" fill="#fff" opacity=".07"/><path d="M22 128 l12 -9 l12 5 l14 -13 l14 6 l10 -8" fill="none" stroke="' + c[2] + '" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" opacity="' + (mid ? 1 : .5) + '"/></g>';
    }
    return '<circle cx="268" cy="120" r="120" fill="url(#a' + u + ')" opacity=".4"/><path d="M40 196 C130 236 400 236 500 186" fill="none" stroke="url(#s' + u + ')" stroke-width="1.200" stroke-dasharray="2 7" stroke-linecap="round"/>' + s + sparkle(94, 74, 7, .8) + sparkle(120, 168, 4, .5) + sparkle(378, 40, 5, .7);
  }
  /**
   * 生成封面 SVG
   * @param {Object} o { type:'system'|'ai'|'hardware'|'solution'|'aiico'|'plain', hue, icon, device, icons:[], seed, wide:Boolean }
   */
  DS.cover = function (o) {
    o = o || {};
    var u = ++uid, c = HUES[o.hue] || HUES.indigo, W = o.wide ? 620 : 400, dx = o.wide ? 210 : 0;
    if (o.type === 'aiico') {
      return '<svg viewBox="0 0 100 100" preserveAspectRatio="xMidYMid slice" xmlns="http://www.w3.org/2000/svg">' + defs(u, c) +
        '<rect width="100" height="100" fill="url(#t' + u + ')"/><circle cx="20" cy="10" r="60" fill="#fff" opacity=".2"/><circle cx="90" cy="100" r="50" fill="' + c[2] + '" opacity=".45"/>' +
        '<circle cx="50" cy="50" r="30" fill="none" stroke="#fff" stroke-opacity=".3"/><circle cx="50" cy="50" r="42" fill="none" stroke="#fff" stroke-opacity=".16" stroke-dasharray="2 5"/>' +
        icAt(o.icon || 'sparkles', 28, 28, 44, '#fff', 1.6) + sparkle(80, 22, 6, .9) + '</svg>';
    }
    var art = o.type === 'ai' ? artAI(u, c, o) : o.type === 'hardware' ? artHW(u, c, o) : o.type === 'solution' ? artSolution(u, c, o) : o.type === 'plain' ? '' : artSystem(u, c, o);
    return '<svg viewBox="0 0 ' + W + ' 250" preserveAspectRatio="xMidYMid slice" xmlns="http://www.w3.org/2000/svg">' + defs(u, c) +
      '<rect width="' + W + '" height="250" fill="url(#g' + u + ')"/>' +
      '<circle cx="' + (W * .78) + '" cy="30" r="190" fill="url(#a' + u + ')" opacity=".55"/><circle cx="' + (W * .12) + '" cy="250" r="170" fill="url(#b' + u + ')" opacity=".7"/>' +
      '<rect width="' + W + '" height="250" fill="url(#p' + u + ')" mask="url(#m' + u + ')"/>' +
      '<g transform="translate(' + dx + ' 0)">' + art + '</g></svg>';
  };

  /* ------------------------------ 小部件 ------------------------------ */
  DS.fmt = function (n) { return Number(n).toLocaleString('en-US'); };
  /** 价格：DS.price(2980, {orig:3980, unit:'/年', coupon:true, size:'lg'})；n 为 0 显示「免费」 */
  DS.price = function (n, o) {
    o = o || {};
    if (n === 0 || n === '0') return '<span class="price price-free ' + (o.size ? 'price-' + o.size : '') + '"><span class="n">免费</span>' + (o.unit ? '<span class="unit">' + o.unit + '</span>' : '') + '</span>';
    var parts = String(n).split('.'), int = DS.fmt(parts[0]);
    if (parts[1] && Number(parts[0]) < 100) { int = parts[0] + '.' + parts[1]; parts[1] = ''; } /* 小额单价（按次计费）不缩小小数位 */
    return '<span class="price-row">' + (o.coupon ? '<span class="price-coupon">' + (o.coupon === true ? '券后' : o.coupon) + '</span>' : '') +
      '<span class="price ' + (o.size ? 'price-' + o.size : '') + (o.cls ? ' ' + o.cls : '') + '"><span class="cur">¥</span><span class="n">' + int + '</span>' + (parts[1] ? '<span class="dec">.' + parts[1] + '</span>' : '') + (o.unit ? '<span class="unit">' + o.unit + '</span>' : '') + '</span>' +
      (o.orig ? '<span class="price-orig">¥' + DS.fmt(o.orig) + '</span>' : '') + '</span>';
  };
  DS.stars = function (v) {
    var s = ''; for (var i = 0; i < 5; i++) s += ic('star');
    return '<span class="stars" title="' + v + ' 分"><span class="bg">' + s + '</span><span class="fg" style="width:' + (v / 5 * 100) + '%">' + s + '</span></span>';
  };
  var VH = ['indigo', 'blue', 'cyan', 'teal', 'emerald', 'amber', 'orange', 'rose', 'pink', 'violet'];
  /** 服务商 logo 块：按名称稳定取色，显示首字 */
  DS.vlogo = function (name, cls) {
    var c = name === '津点云官方' || name === '津点云' ? HUES.indigo : HUES[VH[hash(name) % VH.length]];
    var inner = (name === '津点云官方' || name === '津点云') ? LOGO : '<span>' + String(name).charAt(0) + '</span>';
    return '<span class="vlogo ' + (cls || '') + '" style="--h1:' + c[0] + ';--h2:' + c[2] + '">' + inner + '</span>';
  };
  /** 迷你趋势线 SVG：DS.spark([3,5,4,8], '#34d399') */
  DS.spark = function (pts, color, cls) {
    var u = ++uid, max = Math.max.apply(null, pts), min = Math.min.apply(null, pts), n = pts.length, d = '';
    pts.forEach(function (p, i) { d += (i ? 'L' : 'M') + (i / (n - 1) * 100).toFixed(1) + ' ' + (34 - (p - min) / (max - min || 1) * 28).toFixed(1); });
    color = color || '#7c6cff';
    return '<svg class="' + (cls || 'kpi-spark') + '" viewBox="0 0 100 40" preserveAspectRatio="none"><defs><linearGradient id="sp' + u + '" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="' + color + '" stop-opacity=".35"/><stop offset="1" stop-color="' + color + '" stop-opacity="0"/></linearGradient></defs>' +
      '<path d="' + d + 'L100 40L0 40Z" fill="url(#sp' + u + ')"/><path d="' + d + '" fill="none" stroke="' + color + '" stroke-width="1.800" stroke-linecap="round" stroke-linejoin="round" vector-effect="non-scaling-stroke"/></svg>';
  };
  var LOGO = '<svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2.200" stroke-linecap="round" stroke-linejoin="round"><path d="M5 7.500h14M12 7.500V15a3.500 3.500 0 0 1-7 0"/><circle cx="18" cy="16.500" r="1.600" fill="#fff" stroke="none"/></svg>';
  DS.logo = function (sub) {
    return '<a class="brand" href="' + BASE + 'market/index.html"><span class="brand-mark">' + LOGO + '</span><span>津点云</span>' + (sub ? '<span class="brand-sub">' + sub + '</span>' : '') + '</a>';
  };

  var TAGS = { official: ['官方', 'shield-check'], hot: ['热销', 'fire'], 'new': ['新品', 'sparkles'], vendor: ['服务商', 'store'], hw: ['硬件', 'cpu'], ai: ['AI', 'sparkles'], solution: ['方案', 'layers'], service: ['实施服务', 'wrench'] };
  /** 标签：DS.tag('official') / DS.tag('hot', {solid:true, text:'TOP 1'}) */
  DS.tag = function (k, o) {
    o = o || {}; var t = TAGS[k] || [k];
    return '<span class="tag tag-' + k + (o.solid ? ' tag-solid' : '') + (o.cls ? ' ' + o.cls : '') + '">' + (t[1] && o.icon !== false ? ic(t[1]) : '') + (o.text || t[0]) + '</span>';
  };
  var TYPE_HREF = { system: 'system.html', ai: 'aitool.html', hardware: 'hardware.html', solution: 'solution.html' };
  /**
   * 商品卡
   * d = { type:'system'|'ai'|'hardware'|'solution', title, desc, price, orig, unit, coupon, rating, installs, installUnit,
   *       vendor, tags:['official','hot'...], hue, icon, device, icons, reason, chips:[], href }
   */
  DS.card = function (d) {
    var type = d.type || 'system', href = d.href || (BASE + 'market/' + TYPE_HREF[type]);
    var tags = (d.tags || []).map(function (t) { return DS.tag(t, { solid: true }); }).join('');
    var reason = d.reason ? '<div class="pcard-reason">' + ic('sparkles') + '<span class="ellipsis">' + d.reason + '</span></div>' : '';
    var meta = '<div class="pcard-meta">' + (d.rating ? '<span class="rate">' + ic('star') + d.rating + '</span><i class="sep"></i>' : '') + '<span>' + (d.installs || '') + '</span></div>';
    var price = DS.price(d.price, { orig: d.orig, unit: d.unit, coupon: d.coupon });
    var vendor = d.vendor ? '<span class="vendor-mini">' + DS.vlogo(d.vendor, 'vlogo-xs') + '<span>' + d.vendor + '</span></span>' : '';
    var chips = d.chips ? '<div class="pcard-chips">' + d.chips.map(function (c) { return '<span class="tag tag-mute">' + c + '</span>'; }).join('') + '</div>' : '';
    if (type === 'ai') {
      return '<a class="pcard pcard--ai" href="' + href + '"><div class="ai-ico" style="--c:' + (HUES[d.hue] || HUES.violet)[0] + '">' + DS.cover({ type: 'aiico', hue: d.hue || 'violet', icon: d.icon }) + '</div>' +
        '<div class="pcard-body">' + reason + '<div class="pcard-title"><span>' + d.title + '</span>' + (d.tags || []).map(function (t) { return DS.tag(t, { icon: false }); }).join('') + '</div>' +
        '<div class="pcard-desc">' + d.desc + '</div>' + '<div class="pcard-foot">' + price + '<span class="t-xs">' + (d.rating ? '<span class="rate">' + ic('star') + d.rating + '</span> · ' : '') + (d.installs || '') + '</span></div></div></a>';
    }
    var cover = '<div class="cover">' + DS.cover({ type: type, hue: d.hue, icon: d.icon, device: d.device, icons: d.icons, seed: d.title }) +
      '<div class="cover-badges">' + tags + '</div><button class="cover-fav" type="button" aria-label="收藏">' + ic('heart') + '</button></div>';
    return '<a class="pcard pcard--' + (type === 'hardware' ? 'hw' : type) + '" href="' + href + '">' + cover + '<div class="pcard-body">' + reason +
      '<div class="pcard-title"><span>' + d.title + '</span></div><div class="pcard-desc">' + d.desc + '</div>' + chips + meta +
      '<div class="pcard-foot">' + price + vendor + '</div></div></a>';
  };

  /* ------------------------------ 顶栏 / 页脚（商城前台） ------------------------------ */
  /* 统一演示数据（全站唯一来源；页面不要再覆盖 balance / cart） */
  var ORG = {
    name: '滨海新材料科技', full: '滨海新材料科技有限公司', short: '滨', user: '王海涛', role: '超级管理员 · 王海涛',
    plan: '专业版', cycle: '年付', expire: '2027-08-31', daysLeft: 268, daysUsedPct: 26.3, seats: '82 / 200',
    balance: '28,460', cash: '26,680.00', gift: '1,780.00', avail: '28,460.00', frozen: '2,480.00',
    balanceAfterPay: '10,262', cart: 6
  };
  DS.org = ORG;
  DS.home = 'http://localhost:5174/home';   /* 平台主站（低代码平台本体）入口 */
  var NAV = [
    ['home', '首页', 'market/index.html'], ['system', '系统包', 'market/category.html?type=system'], ['ai', 'AI 工具', 'market/category.html?type=ai'],
    ['solution', '行业方案', 'market/solution.html'], ['hardware', '物联网硬件', 'market/category.html?type=hardware'],
    ['service', '实施服务', 'market/category.html?type=service'], ['promo', '活动会场', 'market/promo.html', true]
  ];
  /** DS.mountNav({ active:'home', solid:false, paid:false })  注入吸顶玻璃顶栏；paid:true 时余额显示支付后的 ORG.balanceAfterPay */
  DS.mountNav = function (o) {
    o = o || {};
    var links = NAV.map(function (n) { return '<a class="nav-link' + (o.active === n[0] ? ' active' : '') + '" href="' + BASE + n[2] + '">' + n[1] + (n[3] ? '<i class="dot-new"></i>' : '') + '</a>'; }).join('');
    var cart = o.cart == null ? ORG.cart : o.cart, bal = o.balance || (o.paid ? ORG.balanceAfterPay : ORG.balance);
    var h = document.createElement('header');
    h.className = 'nav' + (o.solid ? ' nav-solid' : '');
    h.innerHTML = '<div class="wrap nav-in">' + DS.logo('应用市场') + '<nav class="nav-links">' + links + '</nav>' +
      '<div class="nav-tools"><label class="search">' + ic('search') + '<input type="text" placeholder="搜索应用、硬件、服务商" /><span class="kbd">⌘K</span></label>' +
      '<a class="nav-btn tooltip" data-tip="领券中心" href="' + BASE + 'market/promo.html">' + ic('ticket') + '</a>' +
      '<a class="nav-btn tooltip" data-tip="购物车" href="' + BASE + 'market/cart.html">' + ic('cart') + (cart ? '<span class="badge-num" id="ds-cart-num">' + cart + '</span>' : '') + '</a>' +
      '<a class="wallet-pill" href="' + BASE + 'console/wallet.html" title="企业钱包余额">' + ic('wallet') + '<span>余额</span><b>¥' + bal + '</b></a>' +
      '<a class="org-chip" title="' + ORG.name + ' · 进入企业控制台" href="' + BASE + 'console/apps.html"><span class="avatar">' + ORG.short + '</span><span class="org-meta" style="padding-right:8px"><span class="org-name ellipsis" style="display:block">' + ORG.name + '</span><span class="org-role" style="display:block">' + ORG.plan + ' · 进入控制台</span></span></a></div></div>';
    document.body.insertBefore(h, document.body.firstChild);
    var onScroll = function () { h.classList.toggle('is-stuck', window.scrollY > 12); };
    window.addEventListener('scroll', onScroll, { passive: true }); onScroll();
    document.addEventListener('keydown', function (e) { if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); h.querySelector('.search input').focus(); } });
    h.querySelector('.search input').addEventListener('keydown', function (e) { if (e.key === 'Enter') location.href = BASE + 'market/category.html?q=' + encodeURIComponent(e.target.value); });
    return h;
  };
  DS.mountFooter = function () {
    var cols = [
      ['应用市场', [['系统包', 'market/category.html?type=system'], ['AI 小工具', 'market/category.html?type=ai'], ['行业解决方案', 'market/solution.html'], ['物联网硬件', 'market/category.html?type=hardware'], ['活动会场', 'market/promo.html']]],
      ['企业服务', [['我的应用', 'console/apps.html'], ['企业钱包', 'console/wallet.html'], ['套餐中心', 'console/plan.html'], ['发票中心', 'console/invoice.html'], ['合同中心', 'console/contract.html']]],
      ['合作伙伴', [['服务商入驻', 'partner/index.html'], ['服务商工作台', 'partner/index.html'], ['上架规范', '#'], ['结算与分成', '#'], ['伙伴学院', '#']]],
      ['帮助与支持', [['新手指南', '#'], ['安装与交付说明', '#'], ['售后与退款政策', '#'], ['服务等级协议 SLA', '#'], ['联系客户成功', '#']]]
    ];
    var f = document.createElement('footer');
    f.className = 'footer';
    f.innerHTML = '<div class="wrap"><div class="footer-main"><div>' + DS.logo('应用市场') +
      '<p class="t-sm t-3 mt-4" style="max-width:320px;line-height:1.8">企业级低代码与 AI 应用市场。系统包一键安装、AI 小工具按量计费、软硬一体交付，让每一家企业都能用得起、用得好数字化。</p>' +
      '<div class="footer-trust"><span class="tag tag-lg">' + ic('shield-check') + '等保三级</span><span class="tag tag-lg">' + ic('lock') + 'ISO 27001</span><span class="tag tag-lg">' + ic('headset') + '7×12 客户成功</span></div></div>' +
      cols.map(function (c) { return '<div><h5>' + c[0] + '</h5><ul>' + c[1].map(function (l) { return '<li><a href="' + (l[1] === '#' ? '#' : BASE + l[1]) + '">' + l[0] + '</a></li>'; }).join('') + '</ul></div>'; }).join('') +
      '</div><div class="footer-bottom"><span>© 2026 津点云平台 · 应用市场与商业化设计稿（原型演示数据，非真实交易）</span><span class="row gap-4"><a href="' + BASE + 'index.html">设计图总目录</a><a href="' + BASE + 'assets/style-guide.html">设计系统</a></span></div></div>';
    document.body.appendChild(f);
    return f;
  };

  /* ------------------------------ 控制台 / 后台 骨架 ------------------------------ */
  /* 菜单项：[key, 文案, 图标, 选项]；选项 { soon:1 规划中（点击 toast）, n: 角标数, hot:1 红色角标, sub:1 二级缩进 }
     key 为文件名（不含 .html）时链接到 dir/key.html；key 以 # 开头为页内锚点 */
  var MENUS = {
    console: {
      sub: '企业控制台', dir: 'console', groups: [
        ['应用', [['apps', '我的应用', 'grid'], ['orders', '我的订单与售后', 'receipt']]],
        ['资金', [['wallet', '企业钱包', 'wallet'], ['plan', '套餐中心', 'crown']]],
        ['票据', [['invoice', '发票中心', 'file-text'], ['contract', '合同中心', 'pen']]]
      ]
    },
    /* 平台后台：按 product/07-平台管理.md §3 的 15 个一级菜单（M00~M14）统一配置，platform/ 全部页面共用 */
    platform: {
      sub: '平台管理', dir: 'platform', compact: true, groups: [
        ['总览', [['dashboard', '工作台 · 驾驶舱', 'dashboard']]],
        ['客户与交易', [['customer', '客户中心', 'building'], ['plans', '套餐与定价', 'crown', { soon: 1 }], ['products', '应用市场', 'store', { n: 12, hot: 1 }],
          ['orders', '订单与售后', 'receipt', { n: 7, hot: 1 }], ['finance', '财务中心', 'coins', { n: 9 }], ['invoice', '发票合同', 'stamp', { n: 12, sub: 1 }]]],
        ['增长与生态', [['partners', '合作伙伴', 'users', { n: 7 }], ['marketing', '营销中心', 'gift'], ['content', '内容中心', 'book', { soon: 1 }]]],
        ['服务与智能', [['ticket', '客服与工单', 'headset', { soon: 1 }], ['aiops', 'AI 运营', 'sparkles', { soon: 1 }]]],
        ['系统与治理', [['ops', '系统运维', 'cpu', { soon: 1 }], ['risk', '风控与安全', 'shield-check', { soon: 1 }], ['bi', '数据与 BI', 'chart', { soon: 1 }], ['settings', '平台设置', 'settings', { soon: 1 }]]]
      ]
    },
    partner: {
      sub: '合作伙伴控台', dir: 'partner', groups: [
        ['经营', [['index', '服务商工作台', 'dashboard'], ['#goods', '我的商品', 'box'], ['#orders', '订单与交付', 'truck']]],
        ['收益', [['#settle', '结算与提现', 'coins'], ['#review', '评价与口碑', 'thumb']]]
      ]
    }
  };
  DS.menus = MENUS;
  function sideItem(m, it, active) {
    var op = it[3] || {}, cls = 'side-item' + (active === it[0] ? ' active' : '') + (op.sub ? ' side-sub' : '');
    var attr = op.soon ? 'href="#" data-toast="「' + it[1] + '」规划中，菜单已按 07 方案预留" data-toast-type="info"'
      : 'href="' + (it[0].charAt(0) === '#' ? it[0] : BASE + m.dir + '/' + it[0] + '.html') + '"';
    var tail = op.n ? '<span class="side-n' + (op.hot ? ' hot' : '') + '">' + op.n + '</span>' : op.soon ? '<span class="side-soon">规划中</span>' : '';
    return '<a class="' + cls + '" ' + attr + '>' + (op.sub ? '' : ic(it[2])) + '<span>' + it[1] + '</span>' + tail + '</a>';
  }
  /**
   * DS.mountApp({ kind:'console'|'platform'|'partner', active:'wallet', crumb:['企业钱包'] })
   * 页面需先写好骨架：.app > aside#ds-side.side + .app-main > header#ds-top.app-top + main.app-body
   */
  DS.mountApp = function (o) {
    var m = MENUS[o.kind] || MENUS.console, side = document.getElementById('ds-side'), top = document.getElementById('ds-top');
    var who = o.kind === 'platform' ? { n: '平台运营中心', r: '超级管理员 · 周岚', s: '运' } : o.kind === 'partner' ? { n: '安盾数科', r: '金牌服务商 · 李思远', s: '安' } : { n: ORG.name, r: ORG.role, s: ORG.short };
    if (side) {
      side.classList.toggle('side-compact', !!m.compact);
      side.innerHTML = '<div class="side-brand">' + DS.logo(m.sub) + '</div>' +
        '<div class="side-switch">' + (o.kind === 'partner' ? DS.vlogo(who.n, 'vlogo-sm') : '<span class="avatar avatar-sm">' + who.s + '</span>') + '<span class="f-1"><b class="ellipsis" style="display:block;font-size:13px;line-height:1.3">' + who.n + '</b><span class="t-xs" style="font-size:11px">' + who.r + '</span></span>' + ic('chevron-down', 't-3') + '</div>' +
        m.groups.map(function (g) {
          return '<div class="side-group">' + g[0] + '</div>' + g[1].map(function (it) { return sideItem(m, it, o.active); }).join('');
        }).join('') +
        '<div class="side-foot"><a class="side-item" href="' + BASE + 'market/index.html">' + ic('store') + '<span>前往应用市场</span>' + ic('arrow-up-right', 't-4 ml-auto') + '</a>' +
        (o.kind === 'console' ? '<a class="side-item" href="' + DS.home + '">' + ic('home') + '<span>回到平台主站</span>' + ic('arrow-up-right', 't-4 ml-auto') + '</a>' +
          '<div class="side-card mt-3"><b class="t-1" style="font-size:13px">' + ORG.plan + ' · 剩余 ' + ORG.daysLeft + ' 天</b><div class="progress progress-sm mt-2"><i style="width:' + ORG.daysUsedPct + '%"></i></div><div class="mt-2">' + ORG.cycle + ' · ' + ORG.expire + ' 到期 · 席位 ' + ORG.seats + '</div></div>' : '') + '</div>';
    }
    if (top) {
      var crumb = ['<a href="' + BASE + m.dir + '/' + m.groups[0][1][0][0] + '.html">' + m.sub + '</a>'].concat(o.crumb || []).join(ic('chevron-right'));
      top.innerHTML = '<div class="crumb">' + crumb + '</div><div class="row gap-2 ml-auto">' +
        '<label class="search" style="width:260px">' + ic('search') + '<input type="text" placeholder="搜索订单号、应用、发票…" /></label>' +
        (o.kind === 'console' ? '<a class="wallet-pill" href="' + BASE + 'console/wallet.html">' + ic('wallet') + '<span>余额</span><b>¥' + ORG.balance + '</b></a>' : '') +
        '<button class="nav-btn tooltip" data-tip="帮助中心" type="button">' + ic('help') + '</button>' +
        '<button class="nav-btn tooltip" data-tip="消息" type="button">' + ic('bell') + '<span class="badge-num">5</span></button>' +
        '<span class="avatar" style="margin-left:6px">' + who.r.split('· ')[1].charAt(0) + '</span></div>';
    }
  };

  /* ------------------------------ 交互 ------------------------------ */
  DS.setTheme = function (t) { document.documentElement.setAttribute('data-theme', t); };
  DS.toggleTheme = function () { DS.setTheme(document.documentElement.getAttribute('data-theme') === 'light' ? 'dark' : 'light'); };
  var TICON = { ok: 'check-circle', err: 'alert', warn: 'alert', info: 'info' };
  DS.toast = function (msg, type, ms) {
    type = type || 'ok';
    var box = document.querySelector('.toast-box');
    if (!box) { box = document.createElement('div'); box.className = 'toast-box'; document.body.appendChild(box); }
    var t = document.createElement('div');
    t.className = 'toast ' + type; t.innerHTML = ic(TICON[type] || 'info') + '<span>' + msg + '</span>';
    box.appendChild(t);
    setTimeout(function () { t.classList.add('out'); setTimeout(function () { t.remove(); }, 320); }, ms || 2400);
  };
  DS.open = function (sel) { var m = typeof sel === 'string' ? document.querySelector(sel) : sel; if (m) { m.classList.add('open'); document.body.style.overflow = 'hidden'; } };
  DS.close = function (sel) { var m = typeof sel === 'string' ? document.querySelector(sel) : sel; if (m) { m.classList.remove('open'); document.body.style.overflow = ''; } };
  DS.countTo = function (el) {
    var to = parseFloat(el.getAttribute('data-count-to')), dec = (el.getAttribute('data-count-to').split('.')[1] || '').length, t0 = null, dur = 1400;
    function step(ts) { if (!t0) t0 = ts; var p = Math.min((ts - t0) / dur, 1), e = 1 - Math.pow(1 - p, 4), v = to * e; el.textContent = dec ? v.toFixed(dec) : DS.fmt(Math.round(v)); if (p < 1) requestAnimationFrame(step); }
    requestAnimationFrame(step);
  };
  function pad(n) { return (n < 10 ? '0' : '') + n; }

  /** 声明式组件初始化；动态插入 HTML 后可再次调用 DS.hydrate(container) */
  DS.hydrate = function (root) {
    root = root || document;
    root.querySelectorAll('[data-icon]:not([data-cover])').forEach(function (el) {
      var t = document.createElement('template');
      t.innerHTML = ic(el.getAttribute('data-icon'), el.className);
      var svg = t.content.firstChild; if (el.getAttribute('style')) svg.setAttribute('style', el.getAttribute('style'));
      el.replaceWith(svg);
    });
    root.querySelectorAll('[data-cover]').forEach(function (el) {
      if (el.__ds) return; el.__ds = 1;
      var d = el.dataset;
      el.insertAdjacentHTML('afterbegin', DS.cover({ type: d.cover, hue: d.hue, icon: d.icon, device: d.device, icons: d.icons ? d.icons.split(',') : null, seed: d.seed, wide: d.wide != null }));
    });
    root.querySelectorAll('[data-vlogo]').forEach(function (el) { el.outerHTML = DS.vlogo(el.getAttribute('data-vlogo'), el.className); });
    root.querySelectorAll('[data-stars]').forEach(function (el) { if (!el.__ds) { el.__ds = 1; el.innerHTML = DS.stars(parseFloat(el.getAttribute('data-stars'))); } });
    root.querySelectorAll('[data-price]').forEach(function (el) { if (!el.__ds) { el.__ds = 1; var d = el.dataset; el.innerHTML = DS.price(d.price, { orig: d.orig, unit: d.unit, coupon: d.coupon === '' ? true : d.coupon, size: d.size }); } });
    root.querySelectorAll('[data-spark]').forEach(function (el) { if (!el.__ds) { el.__ds = 1; el.insertAdjacentHTML('beforeend', DS.spark(el.getAttribute('data-spark').split(',').map(Number), el.getAttribute('data-spark-color'))); } });
    root.querySelectorAll('[data-countdown]').forEach(function (el) {
      if (el.__ds) return; el.__ds = 1; el.classList.add('countdown');
      var left = parseInt(el.getAttribute('data-countdown'), 10);
      (function tick() {
        var d = Math.floor(left / 86400), h = Math.floor(left % 86400 / 3600), m = Math.floor(left % 3600 / 60), s = left % 60;
        el.innerHTML = (d ? '<b>' + d + '</b><i>天</i>' : '') + '<b>' + pad(h) + '</b><i>:</i><b>' + pad(m) + '</b><i>:</i><b>' + pad(s) + '</b>';
        if (left-- > 0) setTimeout(tick, 1000);
      })();
    });
    if ('IntersectionObserver' in window) {
      var io = new IntersectionObserver(function (es) {
        es.forEach(function (e) {
          if (!e.isIntersecting) return;
          e.target.classList.add('in');
          if (e.target.hasAttribute('data-count-to')) DS.countTo(e.target);
          io.unobserve(e.target);
        });
      }, { threshold: .12, rootMargin: '0px 0px -40px 0px' });
      root.querySelectorAll('.reveal:not(.in), [data-count-to]').forEach(function (el) { if (!el.__io) { el.__io = 1; io.observe(el); } });
    } else { root.querySelectorAll('.reveal').forEach(function (el) { el.classList.add('in'); }); }
  };

  /* 事件委托：Tab / 弹窗 / Toast / 收藏 / 步进器 / 选项卡片 / chip */
  document.addEventListener('click', function (e) {
    var t = e.target, el;
    if ((el = t.closest('[data-tabs] .tab'))) {
      var box = el.closest('[data-tabs]');
      box.querySelectorAll('.tab').forEach(function (x) { x.classList.toggle('active', x === el); });
      var id = el.getAttribute('data-tab');
      if (id) { var pane = document.getElementById(id); if (pane) { Array.prototype.forEach.call(pane.parentNode.children, function (p) { if (p.classList.contains('tab-pane')) p.classList.toggle('active', p === pane); }); DS.hydrate(pane); } }
      box.dispatchEvent(new CustomEvent('ds:tab', { detail: { tab: id, el: el } }));
    }
    if ((el = t.closest('[data-open]'))) { e.preventDefault(); DS.open(el.getAttribute('data-open')); }
    if ((el = t.closest('[data-close]'))) { DS.close(el.closest('.mask')); }
    if (t.classList && t.classList.contains('mask')) DS.close(t);
    if ((el = t.closest('[data-toast]'))) { e.preventDefault(); DS.toast(el.getAttribute('data-toast'), el.getAttribute('data-toast-type') || 'ok'); }
    if ((el = t.closest('.cover-fav'))) { e.preventDefault(); e.stopPropagation(); el.classList.toggle('on'); DS.toast(el.classList.contains('on') ? '已加入收藏' : '已取消收藏', 'ok', 1400); }
    if ((el = t.closest('.stepper button'))) { var inp = el.parentNode.querySelector('input'), v = (parseInt(inp.value, 10) || 1) + (el.hasAttribute('data-inc') ? 1 : -1); inp.value = Math.max(1, v); inp.dispatchEvent(new Event('change', { bubbles: true })); }
    if ((el = t.closest('[data-group] > .opt, [data-group] > .chip, .btn-group > .btn'))) { Array.prototype.forEach.call(el.parentNode.children, function (x) { x.classList.toggle('active', x === el); }); }
    if ((el = t.closest('[data-theme-toggle]'))) DS.toggleTheme();
  });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') document.querySelectorAll('.mask.open').forEach(function (m) { DS.close(m); }); });

  window.DS = DS;
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { DS.hydrate(); });
  else DS.hydrate();
})();
