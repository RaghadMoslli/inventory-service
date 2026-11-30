<?php

/*
 | إعدادات المقاييس (الطلب 6 - القسم 1).
 | كل القيم لها افتراضيات تعمل بدون أي متغير بيئة إضافي.
 */
return [
    // تعطيل كامل للمقاييس عند الحاجة (METRICS_ENABLED=false)
    "enabled" => (bool) env("METRICS_ENABLED", true),

    // اتصال Redis المستخدم لتخزين العدّادات (نفس Redis الموجود بالمشروع)
    "redis_connection" => env("METRICS_REDIS_CONNECTION", "default"),

    // حدود زمن الاستجابة بالثواني (طلب الشراء أبطأ من عرض المنتجات)
    "http_buckets" => [0.05, 0.1, 0.25, 0.5, 1, 2.5, 5, 10],

    // حدود زمن تنفيذ مهمة الإيميل بالثواني
    "job_buckets" => [0.1, 0.25, 0.5, 1, 2.5, 5, 10, 30],

    // الطوابير المراد قياس حجمها
    "queues" => array_values(array_filter(array_map("trim", explode(",", (string) env("METRICS_QUEUES", "emails,broadcasts"))))),

    // واجهة إدارة RabbitMQ (تعطينا حجم الطابور وعدد المستهلكين)
    "rabbitmq" => [
        "url" => rtrim((string) env("METRICS_RABBITMQ_URL", "http://rabbitmq:15672"), "/"),
        "user" => env("RABBITMQ_USER", "guest"),
        "password" => env("RABBITMQ_PASSWORD", "guest"),
        "vhost" => env("RABBITMQ_VHOST", "/"),
        "timeout" => (int) env("METRICS_RABBITMQ_TIMEOUT", 2),
    ],
];
