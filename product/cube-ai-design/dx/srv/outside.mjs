// 外部入口：把浏览器的连接用 127.0.0.2 这个来源转给真 nginx。run/cut 存在时当作断网
import net from 'node:net'; import fs from 'node:fs';
const [lp, tp] = process.argv.slice(2).map(Number); const CUT = `/srv/jdy-work/${process.env.R}/run/cut`;
net.createServer(c => { if (fs.existsSync(CUT)) return c.destroy(); const t = net.connect({ host: '127.0.0.1', port: tp, localAddress: '127.0.0.2' }); c.pipe(t); t.pipe(c); const x = () => { c.destroy(); t.destroy(); }; c.on('error', x); t.on('error', x); c.on('close', x); t.on('close', x); }).listen(lp, '127.0.0.1');
