<?php

namespace App\Providers;

use App\Http\Controllers\MetricsController;
use App\Http\Middleware\MetricsMiddleware;
use App\Support\Metrics\Metrics;
use App\Support\Metrics\RedisMetricsStore;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * يربط كل شيء بدون تعديل bootstrap/app.php:
 *  - يسجّل Metrics كخدمة واحدة
 *  - يضيف MetricsMiddleware كـ global middleware (أول واحد)
 *  - يسجّل مساري /metrics و /metrics/workers (بدون session/cookies)
 *  - يستمع لأحداث الطابور لقياس عمل العمال
 */
class MetricsServiceProvider extends ServiceProvider
{
    /** بدايات مهام شغّالة الآن (لحساب المدة) */
    private array $startedAt = [];

    public function register(): void
    {
        $this->app->singleton(Metrics::class, function () {
            return new Metrics(
                new RedisMetricsStore((string) config('metrics.redis_connection', 'default')),
                (string) config('app.instance_name', 'unknown'),
                (array) config('metrics.http_buckets'),
                (array) config('metrics.job_buckets'),
            );
        });
    }

    public function boot(): void
    {
        if (! config('metrics.enabled', true)) {
            return;
        }

        if (! $this->app->runningInConsole()) {
            $this->app->make(Kernel::class)->prependMiddleware(MetricsMiddleware::class);

            Route::get('/metrics', [MetricsController::class, 'app']);
            Route::get('/metrics/workers', [MetricsController::class, 'workers']);
        }

        $this->listenToQueue();
    }

    private function listenToQueue(): void
    {
        $worker = fn () => (string) (env('WORKER_NAME') ?: gethostname());
        $safe = function (callable $fn) {
            return function (...$args) use ($fn) {
                try {
                    $fn(...$args);
                } catch (Throwable $e) {
                    // المراقبة لا تكسر العامل
                }
            };
        };

        // نبض العامل: يتحدث كل دورة سحب، ويتوقف إذا مات العامل
        Event::listen(Looping::class, $safe(function (Looping $e) use ($worker) {
            app(Metrics::class)->set('worker_last_seen_timestamp', ['worker' => $worker()], microtime(true));
        }));

        Event::listen(JobProcessing::class, $safe(function (JobProcessing $e) {
            $this->startedAt[spl_object_id($e->job)] = microtime(true);
        }));

        Event::listen(JobProcessed::class, $safe(function (JobProcessed $e) use ($worker) {
            $this->finish($e->job, 'success', $worker());
        }));

        Event::listen(JobFailed::class, $safe(function (JobFailed $e) use ($worker) {
            $this->finish($e->job, 'failed', $worker());
        }));

        // استثناء مؤقت (قد تتم إعادة المحاولة)
        Event::listen(JobExceptionOccurred::class, $safe(function (JobExceptionOccurred $e) use ($worker) {
            app(Metrics::class)->inc('jobs_processed_total', [
                'queue' => (string) $e->job->getQueue(),
                'result' => 'exception',
                'worker' => $worker(),
            ]);
        }));
    }

    private function finish($job, string $result, string $worker): void
    {
        $metrics = app(Metrics::class);
        $queue = (string) $job->getQueue();

        $metrics->inc('jobs_processed_total', ['queue' => $queue, 'result' => $result, 'worker' => $worker]);

        $id = spl_object_id($job);
        if (isset($this->startedAt[$id])) {
            $metrics->observe('job_duration_seconds', ['queue' => $queue, 'worker' => $worker], microtime(true) - $this->startedAt[$id]);
            unset($this->startedAt[$id]);
        }
    }
}
