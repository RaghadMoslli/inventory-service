<?php

namespace App\Http\Controllers;

use App\Support\Metrics\Metrics;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

class MetricsController extends Controller
{
    private const CONTENT_TYPE = 'text/plain; version=0.0.4; charset=utf-8';

    /** GET /metrics : مقاييس هذه النسخة فقط (app1 أو app2 أو app3) */
    public function app(Metrics $metrics): Response
    {
        return $this->text($metrics->render('instance'));
    }

    /** GET /metrics/workers : مقاييس العمال + حجم الطوابير من RabbitMQ */
    public function workers(Metrics $metrics): Response
    {
        $body = $metrics->render(Metrics::SCOPE_WORKERS);
        $body .= $this->queueGauges();

        return $this->text($body);
    }

    private function queueGauges(): string
    {
        $cfg = config('metrics.rabbitmq');
        $queues = config('metrics.queues', ['emails']);

        $depth = Metrics::header('queue_depth', 'gauge', 'Messages waiting in the queue (ready).');
        $unacked = Metrics::header('queue_unacked', 'gauge', 'Messages delivered to workers but not yet acknowledged.');
        $consumers = Metrics::header('queue_consumers', 'gauge', 'Workers currently consuming the queue.');
        $apiUp = 1;

        foreach ($queues as $queue) {
            $ready = $pending = $cons = 0;
            try {
                $url = sprintf('%s/api/queues/%s/%s', $cfg['url'], rawurlencode($cfg['vhost']), rawurlencode($queue));
                $res = Http::withBasicAuth($cfg['user'], $cfg['password'])->timeout($cfg['timeout'])->get($url);

                if ($res->successful()) {
                    $ready = (int) $res->json('messages_ready', 0);
                    $pending = (int) $res->json('messages_unacknowledged', 0);
                    $cons = (int) $res->json('consumers', 0);
                } elseif ($res->status() !== 404) { // 404 = الطابور لم يُنشأ بعد = فارغ
                    $apiUp = 0;
                }
            } catch (Throwable $e) {
                $apiUp = 0;
            }

            $depth .= Metrics::gaugeLine('queue_depth', ['queue' => $queue], $ready);
            $unacked .= Metrics::gaugeLine('queue_unacked', ['queue' => $queue], $pending);
            $consumers .= Metrics::gaugeLine('queue_consumers', ['queue' => $queue], $cons);
        }

        return $depth . $unacked . $consumers
            . Metrics::header('rabbitmq_api_up', 'gauge', '1 if the RabbitMQ management API answered.')
            . Metrics::gaugeLine('rabbitmq_api_up', [], $apiUp);
    }

    private function text(string $body): Response
    {
        return response($body, 200, ['Content-Type' => self::CONTENT_TYPE]);
    }
}
