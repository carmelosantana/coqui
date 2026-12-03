<?php

declare(strict_types=1);

namespace CoquiBot\Coqui\Exception;

use CarmeloSantana\PHPAgents\Exception\ProviderException;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;

/**
 * Classifies provider errors as retryable or fatal.
 *
 * Used by FallbackProvider to decide whether to attempt a fallback model
 * when the primary provider fails. Rate limits (429), server errors (5xx),
 * and network timeouts are retryable. Auth errors (401/403) and client
 * errors (400, 404, 422) are fatal. An in-band stream error has no status,
 * so it is judged by its type: caller faults are fatal, the rest retryable.
 */
final class ProviderErrorClassifier
{
    /**
     * In-band stream error types that mean the request itself was wrong, so
     * another provider would fail the same way. Mirrors the 4xx statuses that
     * do not fail over. Any other in-band type (overloaded, server, rate limit,
     * untyped) fails over.
     */
    private const array STREAM_CALLER_FAULTS = [
        'invalid_request_error' => 'bad_request',
        'invalid_request' => 'bad_request',
        'authentication_error' => 'auth_error',
        'permission_error' => 'auth_error',
        'invalid_api_key' => 'auth_error',
        'not_found_error' => 'not_found',
    ];

    /**
     * Check if the error is retryable (fallback candidate).
     */
    public static function isRetryable(\Throwable $e): bool
    {
        $streamType = self::streamErrorType($e);
        if ($streamType !== null) {
            return !isset(self::STREAM_CALLER_FAULTS[$streamType]);
        }

        $statusCode = self::extractStatusCode($e);

        if ($statusCode !== null) {
            return match (true) {
                $statusCode === 429 => true,                    // Rate limited
                $statusCode >= 500 && $statusCode < 600 => true, // Server error
                $statusCode === 408 => true,                    // Request timeout
                default => false,
            };
        }

        // Network-level errors (connection refused, DNS, timeout)
        $message = strtolower($e->getMessage());
        return str_contains($message, 'timeout')
            || str_contains($message, 'connection refused')
            || str_contains($message, 'could not resolve')
            || str_contains($message, 'network')
            || str_contains($message, 'timed out');
    }

    /**
     * Extract HTTP status code from the exception, if available.
     */
    public static function extractStatusCode(\Throwable $e): ?int
    {
        if ($e instanceof ClientExceptionInterface || $e instanceof ServerExceptionInterface) {
            return $e->getResponse()->getStatusCode();
        }

        // Check for status code in exception message (common pattern)
        if (preg_match('/\b(4\d{2}|5\d{2})\b/', $e->getMessage(), $matches)) {
            return (int) $matches[1];
        }

        return null;
    }

    /**
     * Get a human-readable classification of the error.
     */
    public static function classify(\Throwable $e): string
    {
        $streamType = self::streamErrorType($e);
        if ($streamType !== null) {
            return self::STREAM_CALLER_FAULTS[$streamType] ?? 'stream_error';
        }

        $statusCode = self::extractStatusCode($e);

        return match (true) {
            $statusCode === 429 => 'rate_limited',
            $statusCode === 401 || $statusCode === 403 => 'auth_error',
            $statusCode === 400 => 'bad_request',
            $statusCode === 404 => 'not_found',
            $statusCode !== null && $statusCode >= 500 => 'server_error',
            $statusCode === 408 => 'timeout',
            self::isRetryable($e) => 'network_error',
            default => 'unknown',
        };
    }

    /**
     * The type of an in-band `error` frame a provider streamed after a 200
     * (ProviderException::streamError(), message `type: message`), or null.
     * It carries no HTTP status, so it is classified by type instead.
     */
    private static function streamErrorType(\Throwable $e): ?string
    {
        if (!$e instanceof ProviderException) {
            return null;
        }

        return preg_match('/^([a-z0-9_]{1,64}): /', $e->getMessage(), $m) === 1 ? $m[1] : null;
    }
}
