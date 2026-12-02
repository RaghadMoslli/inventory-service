<?php

namespace App\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
class RedactSensitiveProcessor implements ProcessorInterface{
    private const SENSITIVE_KEYS = [
        'password',
        'passwd',
        'token',
        'access_token',
        'refresh_token',
        'secret',
        'client_secret',
        'authorization',
        'cookie',
        'api_key',
        'apikey',
    ];

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: $this->redactString($record->message),
            context: $this->redactArray($record->context),
            extra: $this->redactArray($record->extra),
        );
    }

    private function redactArray(array $data): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && $this->isSensitiveKey($key)) {
                $result[$key] = '[REDACTED]';
            } elseif (is_array($value)) {
                $result[$key] = $this->redactArray($value);
            } elseif (is_string($value)) {
                $result[$key] = $this->redactString($value);
            } else {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    private function isSensitiveKey(string $key): bool
    {
        $key = strtolower(str_replace('-', '_', $key));

        foreach (self::SENSITIVE_KEYS as $sensitiveKey) {
            if (str_contains($key, $sensitiveKey)) {
                return true;
            }
        }

        return false;
    }

    private function redactString(string $value): string
    {
        // Hide Bearer tokens.
        $value = preg_replace(
            '/(Bearer\s+)[A-Za-z0-9._~+\/=-]+/i',
            '$1[REDACTED]',
            $value
        );

        // Hide JWT tokens.
        $value = preg_replace(
            '/\beyJ[A-Za-z0-9_-]*\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\b/',
            '[REDACTED_JWT]',
            $value
        );

        // Hide bcrypt password hashes.
        $value = preg_replace(
            '#\$2[aby]\$\d{2}\$[./A-Za-z0-9]{53}#',
            '[REDACTED_HASH]',
            $value
        );

        return $value;
    }
}
