<?php

namespace App\Support\Metrics;

use Illuminate\Support\Facades\Redis;

/**
 * تخزين على Redis عبر predis (المشروع يستخدم predis وليس phpredis).
 * كل مقياس = Hash واحد:  prom:{scope}:{metric}
 */
class RedisMetricsStore implements MetricsStore
{
    public function __construct(private string $connection = 'default')
    {
    }

    public function incrMany(string $key, array $deltas): void
    {
        if ($deltas === []) {
            return;
        }

        Redis::connection($this->connection)->pipeline(function ($pipe) use ($key, $deltas) {
            foreach ($deltas as $field => $delta) {
                $pipe->hincrbyfloat($key, (string) $field, (string) $delta);
            }
        });
    }

    public function set(string $key, string $field, float $value): void
    {
        Redis::connection($this->connection)->hset($key, $field, (string) $value);
    }

    public function all(string $key): array
    {
        $result = Redis::connection($this->connection)->hgetall($key);

        return is_array($result) ? $result : [];
    }
}
