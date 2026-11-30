// لوحة تحكم محلية لعرض النظام وتشغيل سيناريوهات الاختبار بأزرار بدل التيرمينال.
// التشغيل من جذر المشروع:   node monitoring/control-panel/server.mjs
// ثم افتحي:                 http://localhost:4000
//
// بدون أي مكتبة خارجية (Node 18+). تنفّذ فقط أوامر معرّفة مسبقاً (قائمة بيضاء)،
// وتستمع على 127.0.0.1 فقط، فلا يمكن استدعاؤها من خارج جهازك.

import http from 'node:http';
import { spawn } from 'node:child_process';
import { readFile } from 'node:fs/promises';
import { existsSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const ROOT = process.env.PROJECT_ROOT || process.cwd();
const PORT = Number(process.env.PANEL_PORT || 4000);
const PROM = (process.env.PROM_URL || 'http://localhost:9090').replace(/\/$/, '');
const GRAFANA = (process.env.GRAFANA_URL || 'http://localhost:3000').replace(/\/$/, '');
const API = (process.env.API_URL || 'http://localhost:8000').replace(/\/$/, '');
const ALERTMANAGER = (process.env.ALERTMANAGER_URL || 'http://localhost:9093').replace(/\/$/, '');
const MAILPIT = (process.env.MAILPIT_URL || 'http://localhost:8025').replace(/\/$/, '');
const RABBIT_UI = process.env.RABBIT_UI_URL || 'http://localhost:15672';

const COMPOSE_FILES = (process.env.COMPOSE_FILES || 'docker-compose.yml,docker-compose.monitoring.yml')
  .split(',').map((f) => f.trim()).filter((f) => f && existsSync(path.join(ROOT, f)));
const composeArgs = (...rest) => ['compose', ...COMPOSE_FILES.flatMap((f) => ['-f', f]), ...rest];

const WORKERS = ['laravel-queue-emails-1', 'laravel-queue-emails-2', 'laravel-queue-emails-3'];
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

// ------------------------------------------------------------------ الوظائف (jobs)
const jobs = new Map();
let jobSeq = 0;

function newJob(title) {
  const job = { id: ++jobSeq, title, lines: [], done: false, code: null, startedAt: Date.now() };
  jobs.set(job.id, job);
  if (jobs.size > 30) jobs.delete(jobs.keys().next().value);
  return job;
}
const log = (job) => (line) => { for (const l of String(line).split(/\r?\n/)) if (l.trim() !== '') job.lines.push(l); };

function run(cmd, args, job, extraEnv = {}) {
  return new Promise((resolve) => {
    const say = log(job);
    say(`$ ${cmd} ${args.join(' ')}`);
    let child;
    try {
      child = spawn(cmd, args, { cwd: ROOT, env: { ...process.env, ...extraEnv }, windowsHide: true });
    } catch (e) {
      say(`تعذّر تشغيل الأمر: ${e.message}`);
      return resolve(1);
    }
    child.stdout.on('data', (d) => say(d.toString()));
    child.stderr.on('data', (d) => say(d.toString()));
    child.on('error', (e) => {
      say(e.code === 'ENOENT'
        ? `الأمر "${cmd}" غير موجود على جهازك. ${cmd === 'k6' ? 'ثبّتي k6 أولاً (winget install k6 --source winget).' : ''}`
        : `خطأ: ${e.message}`);
      resolve(1);
    });
    child.on('close', (code) => resolve(code ?? 1));
  });
}

async function jsonFetch(url, opts = {}) {
  const res = await fetch(url, { signal: AbortSignal.timeout(opts.timeout || 8000), ...opts });
  let body = null;
  try { body = await res.json(); } catch { /* ليس JSON */ }
  return { status: res.status, body, headers: res.headers };
}

// ------------------------------------------------------------------ سيناريوهات داخلية (HTTP)
async function pool(n, concurrency, fn) {
  let next = 0;
  const workers = Array.from({ length: Math.min(concurrency, n) }, async () => {
    while (next < n) { const i = next++; await fn(i); }
  });
  await Promise.all(workers);
}

function summarize(say, statuses, instances, ms) {
  say(`انتهى في ${(ms / 1000).toFixed(1)} ثانية`);
  say('رموز الحالة: ' + Object.entries(statuses).map(([k, v]) => `${k}=${v}`).join('  '));
  say('توزيع النسخ: ' + Object.entries(instances).map(([k, v]) => `${k}=${v}`).join('  '));
}

async function trafficRead(job, n) {
  const say = log(job);
  const statuses = {}, instances = {};
  const t0 = Date.now();
  await pool(n, 6, async () => {
    try {
      const r = await fetch(`${API}/api/v1/products?per_page=1`, { signal: AbortSignal.timeout(15000) });
      statuses[r.status] = (statuses[r.status] || 0) + 1;
      const inst = r.headers.get('x-instance') || 'unknown';
      instances[inst] = (instances[inst] || 0) + 1;
      await r.arrayBuffer();
    } catch (e) { statuses.error = (statuses.error || 0) + 1; }
  });
  summarize(say, statuses, instances, Date.now() - t0);
  return 0;
}

async function trafficOrders(job, n, productId) {
  const say = log(job);
  const reg = await jsonFetch(`${API}/api/v1/auth/register`, {
    method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify({ name: 'Panel User', email: `panel.${Date.now()}@example.test`, password: 'password123' }),
  }).catch((e) => ({ status: 0, body: { error: e.message } }));
  const token = reg.body?.access_token;
  if (!token) { say(`فشل إنشاء مستخدم تجريبي (HTTP ${reg.status}). هل النظام شغّال؟`); return 1; }
  say(`أُنشئ مستخدم تجريبي. إرسال ${n} طلب شراء للمنتج ${productId} (5 بالتزامن)...`);

  const statuses = {}, instances = {};
  const t0 = Date.now();
  await pool(n, 5, async () => {
    try {
      const r = await fetch(`${API}/api/v1/orders`, {
        method: 'POST', signal: AbortSignal.timeout(30000),
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', Authorization: `Bearer ${token}` },
        body: JSON.stringify({ items: [{ product_id: productId, quantity: 1 }] }),
      });
      statuses[r.status] = (statuses[r.status] || 0) + 1;
      const inst = r.headers.get('x-instance') || 'unknown';
      instances[inst] = (instances[inst] || 0) + 1;
      await r.arrayBuffer();
    } catch (e) { statuses.error = (statuses.error || 0) + 1; }
  });
  summarize(say, statuses, instances, Date.now() - t0);
  const bad = Object.entries(statuses).filter(([k]) => k === 'error' || Number(k) >= 500).reduce((s, [, v]) => s + v, 0);
  if (bad) say(`ملاحظة: ${bad} طلب انتهى بخطأ خادم (وهذا ما يرفع تنبيه HighErrorRate إذا استمر).`);
  return 0;
}

// ------------------------------------------------------------------ الأزرار المسموحة (قائمة بيضاء)
const int = (v, def, min, max) => { const x = Number.parseInt(v, 10); return Number.isFinite(x) ? Math.min(max, Math.max(min, x)) : def; };

const dockerSvc = (verb, services) => async (job) => run('docker', composeArgs(verb, ...services), job);

const ACTIONS = {
  'stop-app1': { title: 'إيقاف app1', run: dockerSvc('stop', ['app1']) },
  'start-app1': { title: 'تشغيل app1', run: dockerSvc('start', ['app1']) },
  'stop-app2': { title: 'إيقاف app2', run: dockerSvc('stop', ['app2']) },
  'start-app2': { title: 'تشغيل app2', run: dockerSvc('start', ['app2']) },
  'stop-app3': { title: 'إيقاف app3', run: dockerSvc('stop', ['app3']) },
  'start-app3': { title: 'تشغيل app3', run: dockerSvc('start', ['app3']) },
  'stop-inventory': { title: 'إيقاف خدمة المستودع', run: dockerSvc('stop', ['inventory']) },
  'start-inventory': { title: 'تشغيل خدمة المستودع', run: dockerSvc('start', ['inventory']) },
  'stop-workers': { title: 'إيقاف العمال الثلاثة', run: dockerSvc('stop', WORKERS) },
  'start-workers': { title: 'تشغيل العمال الثلاثة', run: dockerSvc('start', WORKERS) },
  'start-all': {
    title: 'تشغيل كل ما أُوقف',
    run: dockerSvc('start', ['app1', 'app2', 'app3', 'inventory', ...WORKERS]),
  },
  'seed-stock': {
    title: 'ضبط مخزون المنتج 1 على 100000',
    run: (job) => run('docker', composeArgs('exec', '-T', 'inventory-db', 'psql', '-U', 'postgres', '-d', 'inventory_db', '-c',
      'INSERT INTO stock(product_id,available,reserved) VALUES (1,100000,0) ON CONFLICT (product_id) DO UPDATE SET available=100000, reserved=0;'), job),
  },
  'clear-mailpit': {
    title: 'تفريغ بريد Mailpit',
    run: async (job) => {
      const say = log(job);
      try { const r = await fetch(`${MAILPIT}/api/v1/messages`, { method: 'DELETE', signal: AbortSignal.timeout(5000) }); say(`Mailpit: HTTP ${r.status}`); return r.ok ? 0 : 1; }
      catch (e) { say(`تعذّر الوصول إلى Mailpit: ${e.cause?.code || e.message}`); return 1; }
    },
  },
  'traffic-read': { title: 'حركة خفيفة (عرض منتجات)', run: (job, p) => trafficRead(job, int(p.n, 60, 1, 500)) },
  'traffic-orders': { title: 'طلبات شراء', run: (job, p) => trafficOrders(job, int(p.n, 40, 1, 300), int(p.product, 1, 1, 1000)) },
  'load-test': {
    title: 'اختبار حمل k6',
    run: (job, p) => run('k6', ['run', '-e', `RUN=ui${Date.now()}`, '-e', 'PRODUCT_ID=1',
      '-e', `TOTAL=${int(p.total, 500, 10, 3000)}`, '-e', `VUS=${int(p.vus, 50, 1, 200)}`, 'scaling-tests/04-load-500.js'], job),
  },
  'check-monitoring': {
    title: 'فحص المراقبة الآلي',
    run: (job) => run(process.execPath, [path.join(ROOT, 'monitoring/tests/check-monitoring.mjs')], job),
  },
};

// ------------------------------------------------------------------ الحالة (Prometheus + Docker)
async function promQ(q) {
  const r = await jsonFetch(`${PROM}/api/v1/query?query=${encodeURIComponent(q)}`, { timeout: 2500 });
  if (r.status !== 200 || r.body?.status !== 'success') throw new Error('query failed');
  return r.body.data.result;
}
const num = (res) => (res && res[0] ? Number(res[0].value[1]) : null);

let dockerCache = { at: 0, value: null };
async function dockerPs() {
  if (Date.now() - dockerCache.at < 3000) return dockerCache.value;
  const value = await new Promise((resolve) => {
    let out = '';
    let child;
    try { child = spawn('docker', composeArgs('ps', '-a', '--format', 'json'), { cwd: ROOT, windowsHide: true }); }
    catch { return resolve({ ok: false, services: [] }); }
    const timer = setTimeout(() => { child.kill(); resolve({ ok: false, services: [] }); }, 6000);
    child.stdout.on('data', (d) => (out += d));
    child.on('error', () => { clearTimeout(timer); resolve({ ok: false, services: [] }); });
    child.on('close', () => {
      clearTimeout(timer);
      let rows = [];
      try { const j = JSON.parse(out); rows = Array.isArray(j) ? j : [j]; }
      catch { rows = out.split('\n').filter(Boolean).map((l) => { try { return JSON.parse(l); } catch { return null; } }).filter(Boolean); }
      resolve({
        ok: rows.length > 0,
        services: rows.map((r) => ({ service: r.Service || r.Name, state: r.State, health: r.Health || '', status: r.Status })),
      });
    });
  });
  dockerCache = { at: Date.now(), value };
  return value;
}

async function status() {
  const out = { time: Date.now(), prometheus: { up: false }, targets: [], alerts: [], kpi: {}, perInstance: [], queues: [], workers: [], docker: await dockerPs() };
  try {
    const [targets, alerts] = await Promise.all([
      jsonFetch(`${PROM}/api/v1/targets`, { timeout: 2500 }),
      jsonFetch(`${PROM}/api/v1/alerts`, { timeout: 2500 }),
    ]);
    out.prometheus.up = targets.status === 200;
    out.targets = (targets.body?.data?.activeTargets || []).map((t) => ({
      job: t.labels.job, instance: t.labels.instance, health: t.health, error: t.lastError || '',
    }));
    out.alerts = (alerts.body?.data?.alerts || []).map((a) => ({
      name: a.labels.alertname, state: a.state, severity: a.labels.severity || '',
      summary: a.annotations?.summary || '', target: a.labels.instance || a.labels.job || a.labels.queue || a.labels.worker || '',
    }));

    const q = await Promise.allSettled([
      promQ('sum(rate(http_requests_total[1m]))'),
      promQ('sum(rate(http_requests_total{status=~"5.."}[1m])) / clamp_min(sum(rate(http_requests_total[1m])), 1)'),
      promQ('histogram_quantile(0.5, sum by (le) (rate(http_request_duration_seconds_bucket[1m])))'),
      promQ('histogram_quantile(0.95, sum by (le) (rate(http_request_duration_seconds_bucket[1m])))'),
      promQ('histogram_quantile(0.99, sum by (le) (rate(http_request_duration_seconds_bucket[1m])))'),
      promQ('sum by (app_instance) (rate(http_requests_total[1m]))'),
      promQ('queue_depth'),
      promQ('queue_consumers'),
      promQ('sum by (worker) (rate(jobs_processed_total{result="success"}[1m]))'),
    ]);
    const v = (i) => (q[i].status === 'fulfilled' ? q[i].value : null);
    out.kpi = { rps: num(v(0)), errRatio: num(v(1)), p50: num(v(2)), p95: num(v(3)), p99: num(v(4)) };
    out.perInstance = (v(5) || []).map((r) => ({ name: r.metric.app_instance, rps: Number(r.value[1]) })).sort((a, b) => a.name.localeCompare(b.name));
    const consumers = Object.fromEntries((v(7) || []).map((r) => [r.metric.queue, Number(r.value[1])]));
    out.queues = (v(6) || []).map((r) => ({ queue: r.metric.queue, depth: Number(r.value[1]), consumers: consumers[r.metric.queue] ?? null }));
    out.workers = (v(8) || []).map((r) => ({ worker: r.metric.worker, rate: Number(r.value[1]) })).sort((a, b) => a.worker.localeCompare(b.worker));
  } catch { /* Prometheus غير متاح */ }
  return out;
}

// ------------------------------------------------------------------ HTTP
const LOCAL_HOSTS = new Set([`localhost:${PORT}`, `127.0.0.1:${PORT}`]);
const send = (res, code, body, type = 'application/json; charset=utf-8') => {
  res.writeHead(code, { 'Content-Type': type, 'Cache-Control': 'no-store' });
  res.end(typeof body === 'string' || Buffer.isBuffer(body) ? body : JSON.stringify(body));
};
const readBody = (req) => new Promise((resolve) => {
  let data = '';
  req.on('data', (c) => { data += c; if (data.length > 10_000) req.destroy(); });
  req.on('end', () => { try { resolve(JSON.parse(data || '{}')); } catch { resolve({}); } });
});

const server = http.createServer(async (req, res) => {
  try {
    // حماية من DNS rebinding: نقبل فقط الطلبات الموجهة إلى localhost
    if (!LOCAL_HOSTS.has(req.headers.host || '')) return send(res, 403, { error: 'forbidden host' });
    const url = new URL(req.url, `http://${req.headers.host}`);

    if (req.method === 'GET' && url.pathname === '/') {
      return send(res, 200, await readFile(path.join(HERE, 'index.html')), 'text/html; charset=utf-8');
    }
    if (req.method === 'GET' && url.pathname === '/api/config') {
      return send(res, 200, {
        grafana: GRAFANA, prometheus: PROM, alertmanager: ALERTMANAGER, mailpit: MAILPIT, rabbit: RABBIT_UI,
        dashboard: `${GRAFANA}/d/ecom-overview?orgId=1&refresh=5s&kiosk`,
        actions: Object.fromEntries(Object.entries(ACTIONS).map(([k, a]) => [k, a.title])),
      });
    }
    if (req.method === 'GET' && url.pathname === '/api/status') return send(res, 200, await status());

    if (req.method === 'POST' && url.pathname === '/api/action') {
      if (req.headers['x-panel'] !== '1') return send(res, 403, { error: 'missing header' });
      const body = await readBody(req);
      const action = ACTIONS[body.action];
      if (!action) return send(res, 400, { error: 'unknown action' });
      const job = newJob(action.title);
      Promise.resolve(action.run(job, body.params || {}))
        .then((code) => { job.code = code; })
        .catch((e) => { log(job)(`خطأ: ${e.message}`); job.code = 1; })
        .finally(() => { job.done = true; log(job)(job.code === 0 ? '✔ انتهى بنجاح' : `✖ انتهى برمز ${job.code}`); });
      return send(res, 200, { id: job.id });
    }

    const m = url.pathname.match(/^\/api\/job\/(\d+)$/);
    if (req.method === 'GET' && m) {
      const job = jobs.get(Number(m[1]));
      if (!job) return send(res, 404, { error: 'no such job' });
      const since = Number(url.searchParams.get('since') || 0);
      return send(res, 200, { id: job.id, title: job.title, done: job.done, code: job.code, lines: job.lines.slice(since), next: job.lines.length });
    }
    send(res, 404, { error: 'not found' });
  } catch (e) {
    send(res, 500, { error: e.message });
  }
});

server.listen(PORT, '127.0.0.1', () => {
  console.log(`لوحة التحكم تعمل:  http://localhost:${PORT}`);
  console.log(`مجلد المشروع: ${ROOT}`);
  console.log(`ملفات compose: ${COMPOSE_FILES.join(', ') || '(لم يُعثر على docker-compose.yml — شغّلي الأمر من جذر المشروع)'}`);
});
