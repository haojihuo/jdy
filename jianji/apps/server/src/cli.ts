import { pool, q, q1 } from './db';
import { migrate } from './db';
import { newId, randomToken, sha256 } from './util';

function arg(name: string, def?: string): string | undefined {
  const i = process.argv.indexOf(`--${name}`);
  return i > 0 ? process.argv[i + 1] : def;
}

async function createKey(tenantId: string) {
  const key = `zy_live_${randomToken(24)}`;
  await q('INSERT INTO api_keys (id, tenant_id, key_hash, prefix) VALUES ($1,$2,$3,$4)', [newId('key'), tenantId, sha256(key), key.slice(0, 12)]);
  return key;
}

/** 管理命令只能在服务器上执行（docker compose exec），不开放 HTTP 管理接口 */
export async function runCli(cmd: string) {
  await migrate();
  try {
    switch (cmd) {
      case 'create-tenant': {
        const id = newId('tnt');
        const secret = `whsec_${randomToken(24)}`;
        await q('INSERT INTO tenants (id, name, webhook_secret, max_concurrency, max_queued, rate_limit_per_min) VALUES ($1,$2,$3,$4,$5,$6)', [
          id,
          arg('name', '默认租户'),
          secret,
          Number(arg('concurrency', '2')),
          Number(arg('queue', '1000')),
          Number(arg('rate', '300')),
        ]);
        const key = await createKey(id);
        console.log(JSON.stringify({ tenant_id: id, api_key: key, webhook_secret: secret }));
        break;
      }
      case 'init-platform': {
        // 平台租户初始化（deploy/init-platform-tenant.sh 调用，stdout 直接重定向进 600 权限的文件，终端只打印前缀）。
        // 同名租户已存在则拒绝，防止重复执行时悄悄多出一个租户；要补 Key 用 create-key。
        const name = arg('name', '');
        if (!name) throw new Error('缺少 --name');
        const dup = await q1('SELECT id FROM tenants WHERE name = $1', [name]);
        if (dup) throw new Error(`同名租户已存在：${dup.id}（需要新 Key 请用 create-key --tenant ${dup.id}）`);
        const id = newId('tnt');
        const secret = `whsec_${randomToken(24)}`;
        await q('INSERT INTO tenants (id, name, webhook_secret, max_concurrency, max_queued, rate_limit_per_min) VALUES ($1,$2,$3,$4,$5,$6)', [
          id,
          name,
          secret,
          Number(arg('concurrency', '1')),
          Number(arg('queue', '2000')),
          Number(arg('rate', '600')),
        ]);
        const key = await createKey(id);
        console.log(JSON.stringify({ tenant_id: id, name, api_key: key, api_key_prefix: key.slice(0, 12), webhook_secret: secret }));
        break;
      }
      case 'create-key': {
        const t = await q1('SELECT id FROM tenants WHERE id = $1', [arg('tenant')]);
        if (!t) throw new Error('租户不存在');
        console.log(JSON.stringify({ api_key: await createKey(t.id) }));
        break;
      }
      case 'revoke-key': {
        const rows = await q('UPDATE api_keys SET revoked_at = now() WHERE prefix = $1 AND revoked_at IS NULL RETURNING id', [arg('prefix')]);
        console.log(JSON.stringify({ revoked: rows.length }));
        break;
      }
      case 'list-tenants': {
        const rows = await q(
          `SELECT t.id, t.name, t.max_concurrency, t.max_queued, t.rate_limit_per_min, t.disabled,
                  (SELECT count(*)::int FROM api_keys k WHERE k.tenant_id = t.id AND k.revoked_at IS NULL) AS keys
           FROM tenants t ORDER BY t.created_at`,
        );
        console.log(JSON.stringify(rows, null, 2));
        break;
      }
      case 'set-limits': {
        await q(
          'UPDATE tenants SET max_concurrency = COALESCE($2, max_concurrency), max_queued = COALESCE($3, max_queued), rate_limit_per_min = COALESCE($4, rate_limit_per_min) WHERE id = $1',
          [arg('tenant'), arg('concurrency') ? Number(arg('concurrency')) : null, arg('queue') ? Number(arg('queue')) : null, arg('rate') ? Number(arg('rate')) : null],
        );
        console.log('ok');
        break;
      }
      default:
        console.log('用法: cli create-tenant --name 名称 [--concurrency 2 --queue 1000 --rate 300] | init-platform --name 名称 [--concurrency 1 --queue 2000 --rate 600] | create-key --tenant ID | revoke-key --prefix zy_live_xxxx | list-tenants | set-limits --tenant ID [...]');
        process.exitCode = 2;
    }
  } finally {
    await pool.end();
  }
}
