// فحص آلي لكل مكونات المراقبة (الطلب 6 / القسم 1).
// التشغيل من جذر المشروع:   node monitoring/tests/check-monitoring.mjs
// النتيجة الصحيحة: كل الأسطر [PASS] وبالنهاية  RESULT: all checks passed
// ([WARN] = تنبيه غير قاتل، مثل عدم تطبيق patch منع /metrics من Nginx).
//
// متغيرات اختيارية: PROM_URL, GRAFANA_URL, API_URL, INVENTORY_URL

const PROM = process.env.PROM_URL || 'http://localhost:9090';
const GRAFANA = process.env.GRAFANA_URL || 'http://localhost:3000';
const API = process.env.API_URL || 'http://localhost:8000';
const INVENTORY = process.env.INVENTORY_URL || 'http://localhost:8080';
const ALERTMANAGER = process.env.ALERTMANAGER_URL || 'http://localhost:9093';
const APP_PORTS = (process.env.APP_PORTS || '8001,8002,8003').split(',');

let failed = 0;
let warned = 0;
const pass = (m) => console.log(`[PASS] ${m}`);
const fail = (m, why = '') => { failed++; console.log(`[FAIL] ${m}${why ? '  -> ' + why : ''}`); };
const warn = (m) => { warned++; console.log(`[WARN] ${m}`); };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function get(url, opts = {}) {
  try {
    const res = await fetch(url, { signal: AbortSignal.timeout(opts.timeout || 5000), headers: opts.headers });
    return { status: res.status, text: await res.text(), headers: res.headers };
  } catch (e) {
    return { status: 0, text: '', error: e.cause?.code || e.message, headers: new Headers() };
  }
}

async function promQuery(q) {
  const r = await get(`${PROM}/api/v1/query?query=${encodeURIComponent(q)}`);
  if (r.status !== 200) return null;
  try { return JSON.parse(r.text).data.result; } catch { return null; }
}

console.log('=== فحص المراقبة ===');

// 1) Prometheus
{
  const r = await get(`${PROM}/-/ready`);
  r.status === 200 ? pass('Prometheus جاهز (' + PROM + ')') : fail('Prometheus غير متاح', r.error || `HTTP ${r.status}`);
}

// 2) الأهداف (targets)
{
  const r = await get(`${PROM}/api/v1/targets`);
  if (r.status !== 200) {
    fail('قراءة الأهداف من Prometheus', r.error || `HTTP ${r.status}`);
  } else {
    const targets = JSON.parse(r.text).data.activeTargets;
    const byJob = {};
    for (const t of targets) (byJob[t.labels.job] ||= []).push(t);
    const expect = { 'laravel-app': 3, 'laravel-workers': 1, inventory: 1 };
    for (const [job, n] of Object.entries(expect)) {
      const list = byJob[job] || [];
      const up = list.filter((t) => t.health === 'up').length;
      if (list.length >= n && up === list.length) pass(`الهدف ${job}: ${up}/${list.length} UP`);
      else fail(`الهدف ${job}: ${up}/${list.length} UP (المتوقع ${n})`, list.filter((t) => t.health !== 'up').map((t) => `${t.labels.instance}: ${t.lastError || t.health}`).join(' | '));
    }
  }
}

// 3) قواعد التنبيه
{
  const r = await get(`${PROM}/api/v1/rules`);
  if (r.status !== 200) {
    fail('قراءة قواعد التنبيه', r.error || `HTTP ${r.status}`);
  } else {
    const names = JSON.parse(r.text).data.groups.flatMap((g) => g.rules.map((x) => x.name));
    for (const need of ['ServiceDown', 'HighErrorRate', 'EmailQueueBacklog']) {
      names.includes(need) ? pass(`قاعدة التنبيه ${need} محمّلة`) : fail(`قاعدة التنبيه ${need} غير موجودة`);
    }
  }
}

// 3b) Alertmanager (يرسل التنبيه كإيميل إلى Mailpit)
{
  const r = await get(`${ALERTMANAGER}/-/ready`);
  r.status === 200 ? pass('Alertmanager جاهز (' + ALERTMANAGER + ')') : fail('Alertmanager غير متاح', r.error || `HTTP ${r.status}`);
  const a = await get(`${PROM}/api/v1/alertmanagers`);
  try {
    const n = JSON.parse(a.text).data.activeAlertmanagers.length;
    n > 0 ? pass('Prometheus متصل بـ Alertmanager (يرسل له التنبيهات)') : fail('Prometheus لا يرى أي Alertmanager');
  } catch { fail('قراءة /api/v1/alertmanagers'); }
}

// 4) Grafana + اللوحة
{
  const h = await get(`${GRAFANA}/api/health`);
  h.status === 200 ? pass('Grafana شغّال (' + GRAFANA + ')') : fail('Grafana غير متاح', h.error || `HTTP ${h.status}`);
  const d = await get(`${GRAFANA}/api/dashboards/uid/ecom-overview`);
  d.status === 200 ? pass('لوحة ecom-overview محمّلة تلقائياً (provisioning)') : fail('لوحة ecom-overview غير موجودة', d.error || `HTTP ${d.status}`);
}

// 5) نقاط /metrics على كل نسخة مباشرة (المنافذ التجريبية 8001-8003)
for (const port of APP_PORTS) {
  await get(`http://localhost:${port}/api/v1/products?per_page=1`); // طلب واحد ليظهر بالمقاييس
  await sleep(400);
  const r = await get(`http://localhost:${port}/metrics`);
  if (r.status === 200 && r.text.includes('# TYPE http_requests_total counter') && r.text.includes('http_request_duration_seconds_bucket')) {
    pass(`/metrics على المنفذ ${port} يعرض مقاييس الطلبات وزمن الاستجابة`);
  } else {
    fail(`/metrics على المنفذ ${port}`, r.error || `HTTP ${r.status}` + (r.status === 200 ? ' (المقاييس ناقصة)' : ''));
  }
}

// 6) مقاييس العمال وحجم الطابور
{
  const r = await get(`http://localhost:${APP_PORTS[0]}/metrics/workers`);
  if (r.status !== 200) fail('/metrics/workers', r.error || `HTTP ${r.status}`);
  else {
    r.text.includes('queue_depth{queue="emails"}') ? pass('حجم طابور emails ظاهر (queue_depth)') : fail('queue_depth للطابور emails غير ظاهر');
    r.text.includes('rabbitmq_api_up 1') ? pass('واجهة RabbitMQ تردّ (rabbitmq_api_up 1)') : warn('rabbitmq_api_up ليس 1 — تحقّقي من RabbitMQ أو METRICS_RABBITMQ_URL');
    r.text.includes('worker_last_seen_timestamp') ? pass('نبض العمال ظاهر (worker_last_seen_timestamp)') : warn('لا نبض للعمال بعد (هل العمال شغّالون؟ انتظري ثواني)');
  }
}

// 7) /metrics ممنوعة عبر Nginx (الواجهة العامة)
{
  const r = await get(`${API}/metrics`);
  r.status === 404 ? pass('/metrics غير متاحة عبر Nginx (404)') : warn(`/metrics متاحة عبر Nginx (HTTP ${r.status}) — طبّقي patches/03-nginx-block-metrics.patch`);
}

// 8) مقاييس خدمة المستودع (Spring)
{
  const r = await get(`${INVENTORY}/actuator/prometheus`);
  r.status === 200 && r.text.includes('jvm_memory_used_bytes')
    ? pass('خدمة المستودع تعرض /actuator/prometheus')
    : fail('خدمة المستودع لا تعرض /actuator/prometheus', r.error || `HTTP ${r.status}` + ' — هل أعدتِ بناء الـ jar؟ (gradlew bootJar)');
}

// 9) اختبار شامل: الطلبات عبر Nginx تظهر فعلاً في Prometheus وموزعة على النسخ
{
  const before = await promQuery('sum by (app_instance) (http_requests_total)');
  const total = (res) => (res || []).reduce((s, r) => s + Number(r.value[1]), 0);
  const per = (res) => Object.fromEntries((res || []).map((r) => [r.metric.app_instance, Number(r.value[1])]));
  const N = 45;
  const seen = {};
  for (let i = 0; i < N; i++) {
    const r = await get(`${API}/api/v1/products?per_page=1`);
    const inst = r.headers.get('x-instance') || 'unknown';
    seen[inst] = (seen[inst] || 0) + 1;
  }
  console.log(`   توزيع Nginx الفعلي لـ ${N} طلب: ` + JSON.stringify(seen));
  let ok = false;
  let after = null;
  for (let t = 0; t < 8 && !ok; t++) {
    await sleep(2500);
    after = await promQuery('sum by (app_instance) (http_requests_total)');
    ok = total(after) - total(before) >= N - 2;
  }
  if (!before || !after) {
    fail('لا يمكن قراءة http_requests_total من Prometheus');
  } else if (ok) {
    pass(`Prometheus سجّل الطلبات الجديدة (+${total(after) - total(before)})`);
    const b = per(before), a = per(after);
    const used = Object.keys(a).filter((k) => (a[k] || 0) - (b[k] || 0) > 0);
    used.length >= 3
      ? pass('الطلبات ظهرت على النسخ الثلاث: ' + used.map((k) => `${k}(+${a[k] - (b[k] || 0)})`).join(' '))
      : warn('الطلبات ظهرت على أقل من 3 نسخ: ' + used.join(','));
  } else {
    fail('عدد الطلبات بـ Prometheus لم يزد كما يجب', `قبل=${total(before)} بعد=${total(after)}`);
  }
}

console.log(failed === 0
  ? `\nRESULT: all checks passed${warned ? ` (${warned} warning)` : ''}`
  : `\nRESULT: ${failed} check(s) FAILED`);
process.exit(failed === 0 ? 0 : 1);
