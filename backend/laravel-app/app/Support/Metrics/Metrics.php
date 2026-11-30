<?php

namespace App\Support\Metrics;

/**
 * سجل المقاييس بصيغة Prometheus (بدون أي مكتبة خارجية).
 *
 * فكرة التخزين (مهمة): الطلبات موزعة على 3 نسخ وعدة عمليات، فلا يمكن حفظ العدّادات
 * بذاكرة العملية. نحفظها بـ Redis بمفتاح مختلف لكل نسخة (prom:app1:...) فتعرض كل نسخة
 * أرقامها فقط عند سحبها، ويبقى كل هدف مستقلاً في Prometheus (مطلوب لتنبيه "خدمة توقفت").
 * مقاييس العمال تُحفظ تحت scope اسمه "workers".
 */
class Metrics
{
    public const SCOPE_WORKERS = 'workers';

    /** @var array<string,array<string,mixed>> */
    private array $defs;

    public function __construct(
        private MetricsStore $store,
        private string $instance,
        array $httpBuckets = [0.05, 0.1, 0.25, 0.5, 1, 2.5, 5, 10],
        array $jobBuckets = [0.1, 0.25, 0.5, 1, 2.5, 5, 10, 30],
    ) {
        $this->defs = [
            'http_requests_total' => [
                'type' => 'counter',
                'help' => 'Total HTTP requests handled by this app instance.',
                'labels' => ['app_instance', 'method', 'route', 'status'],
                'scope' => 'instance',
            ],
            'http_request_duration_seconds' => [
                'type' => 'histogram',
                'help' => 'HTTP request duration in seconds.',
                'labels' => ['app_instance', 'method', 'route'],
                'scope' => 'instance',
                'buckets' => $httpBuckets,
            ],
            'jobs_processed_total' => [
                'type' => 'counter',
                'help' => 'Queue jobs handled by workers (result=success|failed|exception).',
                'labels' => ['queue', 'result', 'worker'],
                'scope' => self::SCOPE_WORKERS,
            ],
            'job_duration_seconds' => [
                'type' => 'histogram',
                'help' => 'Queue job duration in seconds.',
                'labels' => ['queue', 'worker'],
                'scope' => self::SCOPE_WORKERS,
                'buckets' => $jobBuckets,
            ],
            'worker_last_seen_timestamp' => [
                'type' => 'gauge',
                'help' => 'Unix time when the worker last polled its queue (heartbeat).',
                'labels' => ['worker'],
                'scope' => self::SCOPE_WORKERS,
            ],
        ];
    }

    public function instance(): string
    {
        return $this->instance;
    }

    public function inc(string $metric, array $labels, float $by = 1): void
    {
        $def = $this->def($metric, 'counter');
        $this->store->incrMany($this->key($def, $metric), [$this->labelField($def, $labels) => $by]);
    }

    public function observe(string $metric, array $labels, float $value): void
    {
        $def = $this->def($metric, 'histogram');
        $base = $this->labelField($def, $labels);

        // نخزّن عدد كل سلّة بشكل غير تراكمي، ونجمّعها وقت العرض
        $le = 'inf';
        foreach ($def['buckets'] as $bound) {
            if ($value <= $bound) {
                $le = self::num($bound);
                break;
            }
        }

        $this->store->incrMany($this->key($def, $metric), [
            $base . "\tb\t" . $le => 1,
            $base . "\tsum" => $value,
            $base . "\tcount" => 1,
        ]);
    }

    public function set(string $metric, array $labels, float $value): void
    {
        $def = $this->def($metric, 'gauge');
        $this->store->set($this->key($def, $metric), $this->labelField($def, $labels), $value);
    }

    /** يعرض كل مقاييس scope معيّن بصيغة نص Prometheus ('instance' أو 'workers') */
    public function render(string $scope): string
    {
        $wanted = $scope === self::SCOPE_WORKERS ? self::SCOPE_WORKERS : 'instance';
        $out = '';

        foreach ($this->defs as $name => $def) {
            if ($def['scope'] !== $wanted) {
                continue;
            }

            $rows = $this->store->all($this->key($def, $name));
            if ($rows === []) {
                continue;
            }

            $out .= "# HELP {$name} {$def['help']}\n# TYPE {$name} {$def['type']}\n";

            $out .= $def['type'] === 'histogram'
                ? $this->renderHistogram($name, $def, $rows)
                : $this->renderSimple($name, $rows);
        }

        return $out;
    }

    /** سطر gauge يُركَّب يدوياً (مثل حجم الطابور) */
    public static function gaugeLine(string $name, array $labels, float $value): string
    {
        return $name . self::labelsText($labels) . ' ' . self::num($value) . "\n";
    }

    public static function header(string $name, string $type, string $help): string
    {
        return "# HELP {$name} {$help}\n# TYPE {$name} {$type}\n";
    }

    // ---------------------------------------------------------------- داخلي

    private function renderSimple(string $name, array $rows): string
    {
        ksort($rows);
        $out = '';
        foreach ($rows as $field => $value) {
            $labels = json_decode((string) $field, true);
            if (! is_array($labels)) {
                continue;
            }
            $out .= $name . self::labelsText($labels) . ' ' . self::num((float) $value) . "\n";
        }

        return $out;
    }

    private function renderHistogram(string $name, array $def, array $rows): string
    {
        // field = labelsJson \t b \t le  |  labelsJson \t sum  |  labelsJson \t count
        $series = [];
        foreach ($rows as $field => $value) {
            $parts = explode("\t", (string) $field);
            $labelsJson = $parts[0];
            $series[$labelsJson] ??= ['b' => [], 'sum' => 0.0, 'count' => 0.0];
            if (($parts[1] ?? '') === 'b' && isset($parts[2])) {
                $series[$labelsJson]['b'][$parts[2]] = (float) $value;
            } elseif (($parts[1] ?? '') === 'sum') {
                $series[$labelsJson]['sum'] = (float) $value;
            } elseif (($parts[1] ?? '') === 'count') {
                $series[$labelsJson]['count'] = (float) $value;
            }
        }
        ksort($series);

        $out = '';
        foreach ($series as $labelsJson => $s) {
            $labels = json_decode((string) $labelsJson, true);
            if (! is_array($labels)) {
                continue;
            }

            $cumulative = 0.0;
            foreach ($def['buckets'] as $bound) {
                $cumulative += $s['b'][self::num($bound)] ?? 0.0;
                $out .= $name . '_bucket' . self::labelsText($labels + ['le' => self::num($bound)]) . ' ' . self::num($cumulative) . "\n";
            }
            $cumulative += $s['b']['inf'] ?? 0.0;
            $out .= $name . '_bucket' . self::labelsText($labels + ['le' => '+Inf']) . ' ' . self::num($cumulative) . "\n";
            $out .= $name . '_sum' . self::labelsText($labels) . ' ' . self::num($s['sum']) . "\n";
            $out .= $name . '_count' . self::labelsText($labels) . ' ' . self::num($s['count']) . "\n";
        }

        return $out;
    }

    private function def(string $metric, string $type): array
    {
        $def = $this->defs[$metric] ?? null;
        if ($def === null || $def['type'] !== $type) {
            throw new \InvalidArgumentException("Unknown {$type} metric: {$metric}");
        }

        return $def;
    }

    private function key(array $def, string $metric): string
    {
        $scope = $def['scope'] === self::SCOPE_WORKERS ? self::SCOPE_WORKERS : $this->instance;

        return "prom:{$scope}:{$metric}";
    }

    /** نرتّب القيم حسب أسماء الـ labels المعرّفة حتى يكون الحقل ثابتاً */
    private function labelField(array $def, array $labels): string
    {
        $ordered = [];
        foreach ($def['labels'] as $name) {
            $ordered[$name] = (string) ($labels[$name] ?? '');
        }

        return json_encode($ordered, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function labelsText(array $labels): string
    {
        if ($labels === []) {
            return '';
        }
        $pairs = [];
        foreach ($labels as $k => $v) {
            $pairs[] = $k . '="' . str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], (string) $v) . '"';
        }

        return '{' . implode(',', $pairs) . '}';
    }

    public static function num(float|int $v): string
    {
        $v = (float) $v;
        if (is_nan($v)) {
            return 'NaN';
        }
        if (is_infinite($v)) {
            return $v > 0 ? '+Inf' : '-Inf';
        }
        if (floor($v) === $v && abs($v) < 1e15) {
            return (string) (int) $v;
        }

        return rtrim(rtrim(sprintf('%.9F', $v), '0'), '.');
    }
}
