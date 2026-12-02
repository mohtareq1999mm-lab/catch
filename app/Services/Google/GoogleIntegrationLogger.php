<?php

declare(strict_types=1);

namespace App\Services\Google;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sanitized diagnostic logger for Google integrations.
 *
 * Strictly enforces an allowlist of 10 approved diagnostic fields and strips
 * credentials, tokens, OAuth parameters, headers, payment data, and customer
 * PII BEFORE the payload reaches Laravel's Log facade.
 */
class GoogleIntegrationLogger
{
    /**
     * Exact allowlist of diagnostic context keys permitted in logs.
     *
     * @var array<int, string>
     */
    public const ALLOWED_FIELDS = [
        'service',
        'operation',
        'environment',
        'status',
        'http_status',
        'customer_id',
        'google_request_id',
        'error_code',
        'sanitized_message',
        'timestamp',
    ];

    /**
     * Valid status values.
     *
     * @var array<int, string>
     */
    private const ALLOWED_STATUSES = [
        'success',
        'failed',
        'blocked',
    ];

    /**
     * Record a sanitized Google integration diagnostic log entry.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>  The exact sanitized payload that was logged.
     */
    public function record(array $context, ?string $level = null): array
    {
        $sanitized = $this->buildPayload($context);

        if (! (bool) config('google.logging.enabled', true)) {
            return $sanitized;
        }

        $resolvedLevel = $level ?? match ($sanitized['status']) {
            'failed' => 'error',
            'blocked' => 'warning',
            default => 'info',
        };

        $channel = config('google.logging.channel');

        try {
            $logger = is_string($channel) && trim($channel) !== ''
                ? Log::channel(trim($channel))
                : Log::getFacadeRoot();

            if ($logger !== null && method_exists($logger, $resolvedLevel)) {
                $logger->{$resolvedLevel}('google.integration.diagnostic', $sanitized);
            } else {
                Log::info('google.integration.diagnostic', $sanitized);
            }
        } catch (Throwable) {
            try {
                Log::info('google.integration.diagnostic', $sanitized);
            } catch (Throwable) {
            }
        }

        return $sanitized;
    }

    /**
     * Build a strictly allowlisted and sanitized diagnostic payload.
     *
     * Any key not in ALLOWED_FIELDS (such as Authorization, developer-token,
     * refresh_token, access_token, client_secret, code, code_verifier, state,
     * email, phone, address, card, nested arrays, raw bodies, etc.) is dropped
     * unconditionally.
     *
     * @param  array<string, mixed>  $context
     * @return array{
     *     service: string,
     *     operation: string,
     *     environment: string,
     *     status: string,
     *     http_status: ?int,
     *     customer_id: ?string,
     *     google_request_id: ?string,
     *     error_code: ?string,
     *     sanitized_message: ?string,
     *     timestamp: string
     * }
     */
    public function buildPayload(array $context): array
    {
        $service = $this->sanitizeIdentifier($context['service'] ?? 'google') ?? 'google';
        $operation = $this->sanitizeIdentifier($context['operation'] ?? 'unknown') ?? 'unknown';
        $environment = strtolower(trim((string) app()->environment()));

        $rawStatus = is_scalar($context['status'] ?? null)
            ? strtolower(trim((string) $context['status']))
            : 'failed';
        $status = in_array($rawStatus, self::ALLOWED_STATUSES, true) ? $rawStatus : 'failed';

        $httpStatus = isset($context['http_status']) && is_int($context['http_status'])
            ? $context['http_status']
            : (isset($context['http_status']) && is_string($context['http_status']) && ctype_digit($context['http_status'])
                ? (int) $context['http_status']
                : null);

        $customerId = $this->maskCustomerId($context['customer_id'] ?? null);
        $googleRequestId = $this->sanitizeRequestId($context['google_request_id'] ?? null);
        $errorCode = $this->sanitizeIdentifier($context['error_code'] ?? null);

        $rawMessage = $context['sanitized_message'] ?? $context['message'] ?? ($context['exception'] ?? null);
        $sanitizedMessage = $this->sanitizeMessage($rawMessage);

        return [
            'service' => $service,
            'operation' => $operation,
            'environment' => $environment,
            'status' => $status,
            'http_status' => $httpStatus,
            'customer_id' => $customerId,
            'google_request_id' => $googleRequestId,
            'error_code' => $errorCode,
            'sanitized_message' => $sanitizedMessage,
            'timestamp' => now()->toIso8601String(),
        ];
    }

    /**
     * Mask a Google Ads Customer ID so only the last 4 digits remain visible
     * (e.g., "123-456-7890" -> "***-***-7890").
     */
    public function maskCustomerId(mixed $customerId): ?string
    {
        if (! is_string($customerId) && ! is_int($customerId)) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', (string) $customerId) ?? '';
        if ($digits === '') {
            return null;
        }

        if (strlen($digits) <= 4) {
            return '****';
        }

        return '***-***-' . substr($digits, -4);
    }

    /**
     * Scrub free-text diagnostic messages (or Throwable chains) of tokens,
     * secrets, headers, OAuth codes, PKCE verifiers, state tokens, emails,
     * phone numbers, card numbers, and configured secret values before logging.
     *
     * Non-string/non-Throwable values (such as nested arrays or raw objects)
     * are omitted entirely (`null`) rather than serialized into logs.
     */
    public function sanitizeMessage(mixed $message): ?string
    {
        if ($message instanceof Throwable) {
            $parts = [];
            $current = $message;
            $depth = 0;

            while ($current !== null && $depth < 5) {
                $msg = trim($current->getMessage());
                if ($msg !== '') {
                    $parts[] = class_basename($current) . ': ' . $msg;
                }
                $current = $current->getPrevious();
                $depth++;
            }

            $message = implode(' | Caused by: ', $parts);
        }

        if (! is_string($message)) {
            return null;
        }

        $clean = trim(strip_tags($message));
        if ($clean === '') {
            return null;
        }

        // 1. Redact any currently configured secret values if they appear literally.
        foreach ($this->configuredSecretValues() as $secret) {
            $clean = str_ireplace($secret, '[REDACTED]', $clean);
        }

        // 2. Redact Bearer / OAuth tokens (ya29.*, 1//*, 4/0A*, GOCSPX-*, eyJ* JWTs).
        $clean = preg_replace('/\bBearer\s+[A-Za-z0-9\-._~+\/]+=*/i', 'Bearer [REDACTED]', $clean) ?? $clean;
        $clean = preg_replace('/\bya29\.[A-Za-z0-9\-._~]+/i', '[REDACTED_TOKEN]', $clean) ?? $clean;
        $clean = preg_replace('/\b1\/\/[A-Za-z0-9\-._~]+/i', '[REDACTED_REFRESH_TOKEN]', $clean) ?? $clean;
        $clean = preg_replace('/\b4\/[0-9A-Za-z\-._~]+/', '[REDACTED_OAUTH_CODE]', $clean) ?? $clean;
        $clean = preg_replace('/\bGOCSPX-[A-Za-z0-9\-._~]+/i', '[REDACTED_CLIENT_SECRET]', $clean) ?? $clean;
        $clean = preg_replace('/\beyJ[A-Za-z0-9\-_]+\.[A-Za-z0-9\-_]+\.[A-Za-z0-9\-_]*/', '[REDACTED_JWT]', $clean) ?? $clean;

        // 3. Redact key=value / key: value / JSON / query-string patterns for sensitive keys.
        $sensitiveKeysPattern = '(?:authorization|developer[-_]?token|refresh[-_]?token|access[-_]?token|client[-_]?secret|feed[-_]?token|code[-_]?verifier|oauth[-_]?code|code|state|password|secret|api[-_]?key|card[-_]?number|cvv|cvc)';
        $clean = preg_replace(
            '/("?' . $sensitiveKeysPattern . '"?\s*[:=]\s*)("[^"]*"|\'[^\']*\'|[^\s,&;}\]\)]+)/i',
            '$1"[REDACTED]"',
            $clean
        ) ?? $clean;

        // 4. Redact email addresses (PII).
        $clean = preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '[REDACTED_EMAIL]', $clean) ?? $clean;

        // 5. Redact phone-like sequences and payment card digits (10-19 digits).
        $clean = preg_replace('/\+?\d[\d\s\-]{8,18}\d/', '[REDACTED_NUMBER]', $clean) ?? $clean;

        return Str::limit($clean, 300, '');
    }

    private function sanitizeIdentifier(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $clean = preg_replace('/[^A-Za-z0-9_.\-:]/', '', trim($value)) ?? '';

        return $clean !== '' ? Str::limit($clean, 100, '') : null;
    }

    private function sanitizeRequestId(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $clean = preg_replace('/[^A-Za-z0-9_\-]/', '', trim($value)) ?? '';

        return $clean !== '' ? Str::limit($clean, 64, '') : null;
    }

    /**
     * Collect non-empty secret values from config so literal occurrences in
     * exception messages are always scrubbed.
     *
     * @return array<int, string>
     */
    private function configuredSecretValues(): array
    {
        $candidates = [
            config('google.merchant_center.feed_token'),
            config('google.ads.developer_token'),
            config('google.ads.oauth.client_secret'),
            config('google.ads.oauth.refresh_token'),
            config('services.google.client_secret'),
            config('google.ga4.measurement_protocol.api_secret'),
        ];

        $secrets = [];
        foreach ($candidates as $candidate) {
            if (is_string($candidate)) {
                $trimmed = trim($candidate);
                if (strlen($trimmed) >= 4) {
                    $secrets[] = $trimmed;
                }
            }
        }

        return $secrets;
    }
}
