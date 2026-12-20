import fs from 'node:fs';
import path from 'node:path';
import Fastify from 'fastify';
import { buildApp } from './api/app';
import { runCli } from './cli';
import { assertProductionConfig, config } from './config';
import { migrate, pool } from './db';
import { startWorker } from './render/worker';

async function main() {
  if (process.argv[2] === 'cli') return runCli(process.argv[3] ?? '');
  assertProductionConfig();
  for (const d of ['assets', 'outputs', 'tmp', 'cache']) fs.mkdirSync(path.join(config.dataDir, d), { recursive: true });
  await migrate();

  if (config.role === 'worker') {
    // Worker 只需要日志，不监听端口
    const log = Fastify({ logger: { level: process.env.LOG_LEVEL ?? 'info' } }).log;
    await startWorker(log);
    const stop = async () => {
      log.info('worker shutting down');
      await pool.end().catch(() => {});
      process.exit(0);
    };
    process.on('SIGTERM', stop);
    process.on('SIGINT', stop);
    return;
  }

  const app = await buildApp();
  if (config.role === 'all') await startWorker(app.log);
  await app.listen({ port: config.port, host: config.host });
  const stop = async () => {
    await app.close().catch(() => {});
    await pool.end().catch(() => {});
    process.exit(0);
  };
  process.on('SIGTERM', stop);
  process.on('SIGINT', stop);
}

main().catch((e) => {
  console.error(e);
  process.exit(1);
});
