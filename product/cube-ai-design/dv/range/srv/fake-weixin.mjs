// 可编程假微信。用法：node fake-weixin.mjs <端口>，只听 127.0.0.1。
// 把被测平台各服务的 WEIXIN_API_BASE_URL（以及开放平台 sns 接口）指到它就行；路径带不带 /weixin 前缀都认。
//
// 和真微信不同的是：它可以让你指定「这一次换码返回哪个微信身份」，所以能走完扫码自检、能让管理员的微信冒充成员。
// 指定身份两种办法：
//   1) 写在授权码里：<appid>.<身份名>.<随便一个序号>，例如 wxa1.boss.7 → 在应用 wxa1 下、微信身份叫 boss
//   2) 排队（覆盖授权码里写的）：POST /__next {"who":"boss"}，下一次换码不管码里写谁都返回 boss；可一次排多个：POST /__next [{"who":"a"},{"who":"b"}]
// 同一个人（who 相同）在不同 appid 下 openid 不同、unionid 相同，跟真微信一致；一个授权码只能换一次；只能在签发它的 appid 上换。
//
// 运维接口（都是 127.0.0.1 本地调试用，不经鉴权）：
//   GET  /__calls              最近的请求（只有路径、appid、who，不含密钥）
//   POST /__reset              清空全部状态
//   POST /__error {"path":"stable_token","reply":{"errcode":40164,"errmsg":"ip not in whitelist"}}   让某接口报错；reply 传 null 取消
import http from 'node:http';
import crypto from 'node:crypto';

const port = Number(process.argv[2]);
if (!(port > 1024 && port < 65536)) {
  console.error('用法：node fake-weixin.mjs <端口>');
  process.exit(2);
}
const sha = (s) => crypto.createHash('sha256').update(String(s)).digest('hex');
const fresh = () => ({ used: new Set(), next: [], calls: [], errors: {}, secrets: {}, menus: {}, tokens: {} });
let S = fresh();

http
  .createServer((q, r) => {
    const chunks = [];
    q.on('data', (c) => chunks.push(c)).on('end', () => {
      const u = new URL(q.url, 'http://x');
      const p = u.pathname.replace(/^\/weixin(?=\/)/, '');
      let b = {};
      try {
        b = JSON.parse(Buffer.concat(chunks).toString());
      } catch {}
      const out = (j) => {
        r.setHeader('content-type', 'application/json');
        r.end(JSON.stringify(j));
      };
      // ---- 运维接口 ----
      if (p === '/__next') {
        S.next.push(...[].concat(b));
        return out({ ok: true, queue: S.next.length });
      }
      if (p === '/__calls') return out(S.calls);
      if (p === '/__reset') {
        S = fresh();
        return out({ ok: true });
      }
      if (p === '/__error') {
        if (b && b.reply) S.errors[b.path] = b.reply;
        else delete S.errors[b.path];
        return out({ ok: true });
      }
      // ---- 当成微信 ----
      const call = { path: p };
      S.calls.push(call);
      if (S.calls.length > 500) S.calls.shift();
      for (const k in S.errors) if (p.includes(k)) return out(S.errors[k]);
      // 第一次见到某 appid 记住它的密钥，以后对不上就报密钥错（跟真微信一样）
      const secretOk = (appid, secret) => !!appid && !!secret && (S.secrets[appid] ??= sha(secret)) === sha(secret);
      const app = S.tokens[u.searchParams.get('access_token')] ?? '';

      if (p.endsWith('/stable_token') || p.endsWith('/cgi-bin/token')) {
        const appid = b.appid ?? u.searchParams.get('appid');
        const secret = b.secret ?? u.searchParams.get('secret');
        if (!secretOk(appid, secret)) return out({ errcode: 40125, errmsg: 'invalid appsecret' });
        const t = 'AT_' + sha(appid).slice(0, 20);
        S.tokens[t] = appid;
        return out({ access_token: t, expires_in: 7200 });
      }
      if (p.endsWith('/sns/oauth2/access_token')) {
        const appid = u.searchParams.get('appid');
        const code = u.searchParams.get('code') ?? '';
        if (!secretOk(appid, u.searchParams.get('secret'))) return out({ errcode: 40125, errmsg: 'invalid appsecret' });
        const [owner, who] = code.split('.');
        if (owner !== appid || !who) return out({ errcode: 40029, errmsg: 'invalid code' });
        if (S.used.has(code)) return out({ errcode: 40163, errmsg: 'code been used' });
        S.used.add(code);
        const person = S.next.shift()?.who ?? who;
        call.appid = appid;
        call.who = person;
        return out({ access_token: 'U', expires_in: 7200, openid: 'o' + sha(appid + '|' + person).slice(0, 27), unionid: 'u' + sha(person).slice(0, 27), scope: 'snsapi_base' });
      }
      if (p.endsWith('/get_current_selfmenu_info')) return out({ is_menu_open: S.menus[app] ? 1 : 0, selfmenu_info: S.menus[app] ?? { button: [] } });
      if (p.endsWith('/menu/create')) {
        S.menus[app] = b;
        return out({ errcode: 0, errmsg: 'ok' });
      }
      if (p.endsWith('/menu/get')) return out(S.menus[app] ? { menu: S.menus[app] } : { errcode: 46003, errmsg: 'menu no exist' });
      // 其它（发模板消息、拿 ticket 等）：统一成功，不是本轮重点
      return out({ errcode: 0, errmsg: 'ok', msgid: 1, ticket: 't', expires_in: 7200, template_list: [], total: 0, count: 0, data: { openid: [] } });
    });
  })
  .listen(port, '127.0.0.1', () => console.log('假微信已起，端口 ' + port));
