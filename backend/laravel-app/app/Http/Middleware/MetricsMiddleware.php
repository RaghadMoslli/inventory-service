<?php

namespace App\Http\Middleware;

use App\Support\Metrics\Metrics;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * يسجّل لكل طلب: العدد (حسب النسخة/المسار/الحالة) وزمن الاستجابة.
 * التسجيل يتم بعد إرسال الرد (terminate) حتى لا يبطّئ الطلب، وأي خطأ بالتسجيل لا يكسر الطلب.
 */
class MetricsMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $start = microtime(true);
        $response = $next($request);
        $request->attributes->set('_metrics_duration', microtime(true) - $start);

        return $response;
    }

    public function terminate(Request $request, Response $response): void
    {
        if (! config('metrics.enabled', true)) {
            return;
        }

        $path = trim($request->path(), '/');
        if ($path === 'up' || $path === 'metrics' || str_starts_with($path, 'metrics/')) {
            return; // لا نقيس نقاط المراقبة نفسها
        }

        try {
            $metrics = app(Metrics::class);
            $route = $request->route();
            // نمط المسار (api/v1/orders/{order}) وليس الرابط الفعلي، لتجنب تضخم عدد السلاسل
            $routeLabel = $route ? '/' . ltrim($route->uri(), '/') : 'unmatched';

            $metrics->inc('http_requests_total', [
                'app_instance' => $metrics->instance(),
                'method' => $request->method(),
                'route' => $routeLabel,
                'status' => (string) $response->getStatusCode(),
            ]);

            $metrics->observe('http_request_duration_seconds', [
                'app_instance' => $metrics->instance(),
                'method' => $request->method(),
                'route' => $routeLabel,
            ], (float) $request->attributes->get('_metrics_duration', 0));
        } catch (Throwable $e) {
            // المراقبة يجب ألا تُسقط الخدمة
        }
    }
}
