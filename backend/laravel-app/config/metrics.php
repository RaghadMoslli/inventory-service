<?php


return [
    "enabled" => (bool) env("METRICS_ENABLED", true),

    "redis_connection" => env("METRICS_REDIS_CONNECTION", "default"),

    "http_buckets" => [0.05, 0.1, 0.25, 0.5, 1, 2.5, 5, 10],

    "job_buckets" => [0.1, 0.25, 0.5, 1, 2.5, 5, 10, 30],

    "queues" => array_values(array_filter(array_map("trim", explode(",", (string) env("METRICS_QUEUES", "emails,broadcasts"))))),

    "rabbitmq" => [
        "url" => rtrim((string) env("METRICS_RABBITMQ_URL", "http://rabbitmq:15672"), "/"),
        "user" => env("RABBITMQ_USER", "guest"),
        "password" => env("RABBITMQ_PASSWORD", "guest"),
        "vhost" => env("RABBITMQ_VHOST", "/"),
        "timeout" => (int) env("METRICS_RABBITMQ_TIMEOUT", 2),
    ],
];
