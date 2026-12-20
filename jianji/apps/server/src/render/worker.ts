import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import type { FastifyBaseLogger } from 'fastify';
import { config } from '../config';
import { pool, q, q1 } from '../db';
import { safeSend } from '../security/ssrf';
import { enqueueWebhook, type RenderRow } from '../services/renders';
import { absPath } from '../storage';
import { hmac, sleep } from '../util';
import { AUDIO_LIBRARY } from '@zhenyin/engine';
import { libraryFile } from '../media/library';
import { resolveEncoder } from './encoder';
import { executeRender, registerFonts, toRenderError } from './pipeline';

const WEBHOOK_BACKOFF = [10, 30, 120, 600, 1800, 3600, 10800, 21600];

/**
 * 领取任务（租户间轮转）：
 *  1. 每个租户取一条最早的排队任务作为候选；
 *  2. 过滤掉已达并发上限的租户；
 *  3. 按 优先级 → 正在运行数 → 最近一次开始时间（越久没被服务越靠前）排序；
 *  4. 依次尝试原子地把候选从 queued 改成 running，多个 Worker 并发时只有一个能改成功。
 */
async function claim(workerId: string): Promise<RenderRow | null> {
  const cands = await q<{ id: string }>(
    `WITH cand AS (
       SELECT DISTINCT ON (r.tenant_id) r.id, r.tenant_id, r.priority, r.created_at
       FROM renders r WHERE r.status = 'queued' AND r.run_after <= now()
       ORDER BY r.tenant_id, r.priority DESC, r.created_at
     )
     SELECT c.id FROM cand c
     JOIN tenants t ON t.id = c.tenant_id
     LEFT JOIN LATERAL (
       SELECT count(*) FILTER (WHERE x.status = 'running') AS running, max(x.started_at) AS last_start
       FROM renders x WHERE x.tenant_id = c.tenant_id AND (x.status = 'running' OR x.started_at > now() - interval '10 minutes')
     ) s ON true
     WHERE COALESCE(s.running, 0) < t.max_concurrency
     ORDER BY c.priority DESC, COALESCE(s.running, 0), s.last_start NULLS FIRST, c.created_at
     LIMIT 5`,
  );
  for (const c of cands) {
    const row = await q1<RenderRow>(
      `UPDATE renders SET status = 'running', started_at = now(), heartbeat_at = now(),
              attempts = attempts + 1, worker_id = $2, progress = 0
       WHERE id = $1 AND status = 'queued' RETURNING *`,
      [c.id, workerId],
    );
    if (row) return row;
  }
  return null;
}

async function pushOutput(r: RenderRow, file: string) {
  const url = r.input.upload_url!;
  let last: { status: string; http_status?: number; error?: string; at: string } = { status: 'failed', at: '' };
  for (let i = 0; i < 3; i++) {
    try {
      const size = fs.statSync(file).size;
      const res = await safeSend(url, {
        method: 'PUT',
        headers: { 'content-type': 'video/mp4', 'content-length': String(size), ...(r.input.upload_headers ?? {}) },
        body: fs.createReadStream(file),
        timeoutMs: 10 * 60_000,
      });
      last = { status: res.status >= 200 && res.status < 300 ? 'delivered' : 'failed', http_status: res.status, at: new Date().toISOString() };
      if (last.status === 'delivered' || (res.status >= 400 && res.status < 500 && res.status !== 429)) break;
    } catch (e: any) {
      last = { status: 'failed', error: String(e?.message ?? e).slice(0, 300), at: new Date().toISOString() };
      if (e?.code === 'url_forbidden') break;
    }
    await sleep(2000 * (i + 1));
  }
  return last;
}

export async function startWorker(log: FastifyBaseLogger) {
  const missing = registerFonts();
  if (missing.length) log.warn({ missing }, '部分字体文件缺失，渲染会使用回退字体');
  const encoder = await resolveEncoder((m) => log.warn(m));
  log.info({ encoder }, 'video encoder');
  // 预先合成内置音频，避免第一个用到它的任务多等几秒
  for (const a of AUDIO_LIBRARY) await libraryFile(a.id).catch((e) => log.warn(e, 'library synth failed'));
  const workerId = `${os.hostname()}-${process.pid}`;
  const concurrency = Math.max(1, config.workerConcurrency);
  let active = 0;
  let wakeUp: (() => void) | null = null;
  const wake = () => wakeUp?.();

  const listener = await pool.connect();
  listener.on('error', (e) => {
    log.error(e, 'LISTEN 连接断开，进程退出由容器重启');
    process.exit(1);
  });
  listener.on('notification', wake);
  await listener.query('LISTEN zhenyin_renders');

  async function runJob(job: RenderRow) {
    const ac = new AbortController();
    let progress = 0;
    const hb = setInterval(async () => {
      try {
        const r = await q1("UPDATE renders SET heartbeat_at = now(), progress = $2 WHERE id = $1 AND status = 'running' RETURNING id", [job.id, progress]);
        if (!r) ac.abort();
      } catch (e) {
        log.warn(e, 'heartbeat failed');
      }
    }, 5000);
    const t0 = Date.now();
    try {
      const res = await executeRender(job, { signal: ac.signal, onProgress: (p) => (progress = p) });
      const row = await q1<RenderRow>(
        `UPDATE renders SET status = 'succeeded', progress = 1, finished_at = now(), output_key = $2, output_size = $3, output_meta = $4,
                warnings = warnings || $5::jsonb, error_code = NULL, error_message = NULL
         WHERE id = $1 AND status = 'running' RETURNING *`,
        [job.id, res.outputKey, res.size, res.meta, JSON.stringify(res.warnings)],
      );
      if (!row) {
        fs.rmSync(absPath(res.outputKey), { force: true });
        return;
      }
      log.info({ render: job.id, ms: Date.now() - t0, size: res.size }, 'render succeeded');
      if (row.input.upload_url) {
        const delivery = await pushOutput(row, absPath(res.outputKey));
        await q('UPDATE renders SET delivery = $2 WHERE id = $1', [row.id, delivery]);
        row.delivery = delivery;
      }
      await enqueueWebhook(row);
    } catch (e) {
      const err = toRenderError(e);
      if (err.code === 'internal_error') log.error(e, 'render internal error');
      if (err.code === 'canceled') return;
      if (err.retryable && job.attempts < config.maxAttempts) {
        await q(
          `UPDATE renders SET status = 'queued', worker_id = NULL, run_after = now() + make_interval(secs => $2),
                  error_code = $3, error_message = $4 WHERE id = $1 AND status = 'running'`,
          [job.id, 10 * 2 ** job.attempts, err.code, err.message],
        );
        log.warn({ render: job.id, code: err.code }, 'render will retry');
      } else {
        const row = await q1<RenderRow>(
          `UPDATE renders SET status = 'failed', finished_at = now(), error_code = $2, error_message = $3
           WHERE id = $1 AND status = 'running' RETURNING *`,
          [job.id, err.code, err.message],
        );
        log.info({ render: job.id, code: err.code }, 'render failed');
        if (row) await enqueueWebhook(row);
      }
    } finally {
      clearInterval(hb);
    }
  }

  // 主循环
  (async () => {
    for (;;) {
      try {
        if (active < concurrency) {
          const job = await claim(workerId);
          if (job) {
            active++;
            runJob(job).finally(() => {
              active--;
              wake();
            });
            continue;
          }
        }
      } catch (e) {
        log.error(e, 'claim failed');
      }
      await new Promise<void>((r) => {
        wakeUp = r;
        setTimeout(r, 2000);
      });
      wakeUp = null;
    }
  })();

  // 心跳超时的任务重新排队（Worker 崩溃、容器被杀）
  setInterval(async () => {
    try {
      const rows = await q<RenderRow>(
        `UPDATE renders SET
           status = CASE WHEN attempts >= $1 THEN 'failed' ELSE 'queued' END,
           error_code = CASE WHEN attempts >= $1 THEN 'worker_lost' ELSE 'worker_lost_retry' END,
           error_message = CASE WHEN attempts >= $1 THEN '渲染进程多次异常退出' ELSE '渲染进程异常退出，已重新排队' END,
           finished_at = CASE WHEN attempts >= $1 THEN now() ELSE NULL END,
           run_after = now() + interval '3 seconds', worker_id = NULL
         WHERE status = 'running' AND heartbeat_at < now() - interval '45 seconds' RETURNING *`,
        [config.maxAttempts],
      );
      for (const r of rows) {
        log.warn({ render: r.id, status: r.status }, 'stale render recovered');
        if (r.status === 'failed') await enqueueWebhook(r);
      }
      if (rows.length) wake();
    } catch (e) {
      log.error(e, 'sweeper failed');
    }
  }, 15_000);

  // Webhook 投递
  setInterval(async () => {
    try {
      const due = await q<any>(
        `UPDATE webhook_deliveries d SET next_attempt_at = now() + interval '90 seconds'
         FROM tenants t
         WHERE d.id IN (SELECT id FROM webhook_deliveries WHERE status = 'pending' AND next_attempt_at <= now()
                        ORDER BY next_attempt_at LIMIT 10 FOR UPDATE SKIP LOCKED)
           AND t.id = d.tenant_id
         RETURNING d.*, t.webhook_secret`,
      );
      await Promise.all(
        due.map(async (d) => {
          const body = JSON.stringify(d.payload);
          const ts = Math.floor(Date.now() / 1000);
          let status: number | null = null;
          let error: string | null = null;
          try {
            const res = await safeSend(d.url, {
              method: 'POST',
              headers: {
                'content-type': 'application/json',
                'x-zhenyin-event': d.event,
                'x-zhenyin-delivery': d.id,
                'x-zhenyin-signature': `t=${ts},v1=${hmac(d.webhook_secret, `${ts}.${body}`)}`,
              },
              body,
              timeoutMs: config.webhookTimeoutMs,
            });
            status = res.status;
          } catch (e: any) {
            error = String(e?.message ?? e).slice(0, 300);
          }
          if (status !== null && status >= 200 && status < 300) {
            await q("UPDATE webhook_deliveries SET status = 'delivered', attempts = attempts + 1, last_status = $2, delivered_at = now() WHERE id = $1", [d.id, status]);
          } else {
            const attempts = d.attempts + 1;
            const next = WEBHOOK_BACKOFF[Math.min(attempts - 1, WEBHOOK_BACKOFF.length - 1)];
            await q(
              `UPDATE webhook_deliveries SET attempts = $2::int, last_status = $3::int, last_error = $4::text,
                 status = CASE WHEN $2::int >= $5::int THEN 'failed' ELSE 'pending' END,
                 next_attempt_at = now() + make_interval(secs => $6::int) WHERE id = $1`,
              [d.id, attempts, status, error, WEBHOOK_BACKOFF.length, next],
            );
          }
        }),
      );
    } catch (e) {
      log.error(e, 'webhook dispatch failed');
    }
  }, 2000);

  // 清理：过期成片、临时目录、源视频缓存、过期编辑会话
  const cleanup = async () => {
    try {
      const keys = await q<{ output_key: string }>(
        `SELECT output_key FROM renders WHERE output_key IS NOT NULL AND output_expired = false
         GROUP BY output_key HAVING max(finished_at) < now() - make_interval(days => $1)`,
        [config.retentionDays],
      );
      for (const k of keys) {
        fs.rmSync(absPath(k.output_key), { force: true });
        await q('UPDATE renders SET output_expired = true WHERE output_key = $1', [k.output_key]);
      }
      const sweep = (dir: string, maxAgeMs: number) => {
        if (!fs.existsSync(dir)) return;
        for (const f of fs.readdirSync(dir)) {
          const p = path.join(dir, f);
          try {
            if (Date.now() - fs.statSync(p).mtimeMs > maxAgeMs) fs.rmSync(p, { recursive: true, force: true });
          } catch {
            /* 并发删除 */
          }
        }
      };
      sweep(path.join(config.dataDir, 'cache'), 60 * 60_000);
      sweep(path.join(config.dataDir, 'tmp'), 24 * 3600_000);
      await q('DELETE FROM editor_logins WHERE expires_at < now()');
    } catch (e) {
      log.error(e, 'cleanup failed');
    }
  };
  setInterval(cleanup, 3600_000);
  setTimeout(cleanup, 30_000);
  log.info({ workerId, concurrency }, 'render worker started');
}
