<?php
/**
 * فحص سريع لمنطق المقاييس بدون Redis وبدون PHPUnit (الحاوية مبنية بـ --no-dev).
 * التشغيل من جذر المشروع:
 *   docker compose exec app1 php tests/Unit/metrics_render_check.php
 * النتيجة الصحيحة: آخر سطر  "ALL CHECKS PASSED"
 */

require __DIR__ . '/../../app/Support/Metrics/MetricsStore.php';
require __DIR__ . '/../../app/Support/Metrics/Metrics.php';

use App\Support\Metrics\Metrics;
use App\Support\Metrics\MetricsStore;

class ArrayStore implements MetricsStore
{
    public array $data = [];

    public function incrMany(string $key, array $deltas): void
    {
        foreach ($deltas as $f => $d) {
            $this->data[$key][$f] = (string) (((float) ($this->data[$key][$f] ?? 0)) + $d);
        }
    }

    public function set(string $key, string $field, float $value): void
    {
        $this->data[$key][$field] = (string) $value;
    }

    public function all(string $key): array
    {
        return $this->data[$key] ?? [];
    }
}

$failures = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $name . ($ok || $detail === '' ? '' : "  -> $detail") . "\n";
    if (! $ok) {
        $failures++;
    }
}

$store = new ArrayStore();
$app1 = new Metrics($store, 'app1');
$app2 = new Metrics($store, 'app2');

// 1) عدّاد الطلبات
foreach ([200, 200, 201, 500] as $status) {
    $app1->inc('http_requests_total', ['app_instance' => 'app1', 'method' => 'GET', 'route' => '/api/v1/products', 'status' => (string) $status]);
}
$app2->inc('http_requests_total', ['app_instance' => 'app2', 'method' => 'POST', 'route' => '/api/v1/orders', 'status' => '201']);

$out1 = $app1->render('instance');
check('counter line for app1 (2x status 200)', str_contains($out1, 'http_requests_total{app_instance="app1",method="GET",route="/api/v1/products",status="200"} 2'), $out1);
check('app1 does not expose app2 series (no duplication)', ! str_contains($out1, 'app2'));
check('has HELP/TYPE counter', str_contains($out1, '# TYPE http_requests_total counter'));

// 2) هستوغرام: 0.03 -> bucket 0.05 ; 0.3 -> bucket 0.5 ; 20 -> +Inf
foreach ([0.03, 0.3, 20] as $v) {
    $app1->observe('http_request_duration_seconds', ['app_instance' => 'app1', 'method' => 'GET', 'route' => '/x'], $v);
}
$out1 = $app1->render('instance');
$lbl = 'app_instance="app1",method="GET",route="/x"';
check('histogram le=0.05 cumulative is 1', str_contains($out1, "http_request_duration_seconds_bucket{{$lbl},le=\"0.05\"} 1\n"), $out1);
check('histogram le=0.5 cumulative is 2', str_contains($out1, "http_request_duration_seconds_bucket{{$lbl},le=\"0.5\"} 2\n"));
check('histogram le=10 cumulative is 2', str_contains($out1, "http_request_duration_seconds_bucket{{$lbl},le=\"10\"} 2\n"));
check('histogram +Inf is 3', str_contains($out1, "http_request_duration_seconds_bucket{{$lbl},le=\"+Inf\"} 3\n"));
check('histogram count is 3', str_contains($out1, "http_request_duration_seconds_count{{$lbl}} 3\n"));
check('histogram sum is 20.33', str_contains($out1, "http_request_duration_seconds_sum{{$lbl}} 20.33\n"));

// 3) العمال (scope مشترك) + gauge
$app1->inc('jobs_processed_total', ['queue' => 'emails', 'result' => 'success', 'worker' => 'emails-1']);
$app2->inc('jobs_processed_total', ['queue' => 'emails', 'result' => 'success', 'worker' => 'emails-2']);
$app2->set('worker_last_seen_timestamp', ['worker' => 'emails-2'], 1700000000.5);
$w = $app1->render('workers');
check('workers scope shows both workers', str_contains($w, 'worker="emails-1"') && str_contains($w, 'worker="emails-2"'));
check('workers scope excludes http metrics', ! str_contains($w, 'http_requests_total'));
check('gauge rendered', str_contains($w, 'worker_last_seen_timestamp{worker="emails-2"} 1700000000.5'));

// 4) تهريب الرموز بالقيم
$app1->inc('http_requests_total', ['app_instance' => 'app1', 'method' => 'GET', 'route' => "/a\"b\\c\nd", 'status' => '200']);
check('label escaping', str_contains($app1->render('instance'), 'route="/a\\"b\\\\c\\nd"'));

// 5) سطر gauge يدوي + تنسيق الأرقام
check('gaugeLine', Metrics::gaugeLine('queue_depth', ['queue' => 'emails'], 7) === "queue_depth{queue=\"emails\"} 7\n");
check('num int', Metrics::num(5.0) === '5');
check('num float', Metrics::num(0.0123) === '0.0123');

// 6) مقياس غير معرّف
try {
    $app1->inc('nope', []);
    check('unknown metric throws', false);
} catch (InvalidArgumentException $e) {
    check('unknown metric throws', true);
}

echo $failures === 0 ? "ALL CHECKS PASSED\n" : "$failures CHECK(S) FAILED\n";
exit($failures === 0 ? 0 : 1);
