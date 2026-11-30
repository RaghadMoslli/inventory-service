<?php

namespace App\Support\Metrics;

/**
 * مخزن العدّادات. التنفيذ الحقيقي على Redis (مشترك بين النسخ والعمال).
 * فصلناه كواجهة حتى نختبر المنطق بدون Redis.
 */
interface MetricsStore
{
    /** @param array<string,float|int> $deltas field => قيمة الزيادة */
    public function incrMany(string $key, array $deltas): void;

    public function set(string $key, string $field, float $value): void;

    /** @return array<string,string> field => value */
    public function all(string $key): array;
}
