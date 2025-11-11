<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class RateLimitMiddleware
{
    private int $maxRequestsPerSecond;
    private int $maxRetries;
    private int $baseDelayMs;

    public function __construct()
    {
        $this->maxRequestsPerSecond = config('bitrix.rate_limit', 50);
        $this->maxRetries = config('bitrix.retry.max_attempts', 3);
        $this->baseDelayMs = config('bitrix.retry.base_delay_ms', 1000);
    }

    /**
     * Throttle API request using Redis sliding window
     *
     * @param callable $callback The API call to execute
     * @return mixed
     */
    public function throttle(callable $callback)
    {
        $attempt = 0;

        while ($attempt < $this->maxRetries) {
            // Check rate limit before making request
            $this->waitForRateLimit();

            try {
                $result = $callback();

                // Check if response indicates rate limiting
                if ($this->isRateLimitError($result)) {
                    $attempt++;
                    if ($attempt >= $this->maxRetries) {
                        Log::warning('Bitrix24 rate limit exceeded after max retries', [
                            'attempts' => $attempt,
                            'max_retries' => $this->maxRetries,
                        ]);
                        return $result;
                    }

                    $delayMs = $this->calculateBackoffDelay($attempt);
                    Log::info('Bitrix24 rate limit hit, retrying', [
                        'attempt' => $attempt,
                        'delay_ms' => $delayMs,
                    ]);

                    usleep($delayMs * 1000); // Convert ms to microseconds
                    continue;
                }

                return $result;
            } catch (\Exception $e) {
                // If it's a network/timeout error, retry with backoff
                if ($this->isRetryableError($e)) {
                    $attempt++;
                    if ($attempt >= $this->maxRetries) {
                        throw $e;
                    }

                    $delayMs = $this->calculateBackoffDelay($attempt);
                    Log::warning('Bitrix24 API error, retrying', [
                        'attempt' => $attempt,
                        'delay_ms' => $delayMs,
                        'error' => $e->getMessage(),
                    ]);

                    usleep($delayMs * 1000);
                    continue;
                }

                throw $e;
            }
        }

        throw new \RuntimeException('Max retry attempts exceeded for Bitrix24 API call');
    }

    /**
     * Wait if rate limit would be exceeded
     */
    private function waitForRateLimit(): void
    {
        $currentSecond = time();
        $cacheKey = "bitrix:rate_limit:{$currentSecond}";

        // Increment counter for current second
        $count = Cache::increment($cacheKey, 1);

        // Set TTL if this is first request in this second
        if ($count === 1) {
            Cache::put($cacheKey, 1, 2); // TTL 2 seconds for safety
        }

        // If we've hit the limit, wait until next second
        if ($count > $this->maxRequestsPerSecond) {
            $waitMs = 1000 - (int)((microtime(true) - floor(microtime(true))) * 1000);
            if ($waitMs > 0) {
                Log::debug('Rate limit reached, waiting', [
                    'current_count' => $count,
                    'limit' => $this->maxRequestsPerSecond,
                    'wait_ms' => $waitMs,
                ]);
                usleep($waitMs * 1000);
            }

            // Increment for next second
            $nextSecond = time();
            $nextKey = "bitrix:rate_limit:{$nextSecond}";
            Cache::increment($nextKey, 1);
            if (Cache::get($nextKey) === 1) {
                Cache::put($nextKey, 1, 2);
            }
        }
    }

    /**
     * Calculate exponential backoff delay
     */
    private function calculateBackoffDelay(int $attempt): int
    {
        return min(
            $this->baseDelayMs * (2 ** ($attempt - 1)),
            30000 // Max 30 seconds
        );
    }

    /**
     * Check if API response indicates rate limiting
     */
    private function isRateLimitError($result): bool
    {
        if (!is_array($result)) {
            return false;
        }

        // Check HTTP status
        if (isset($result['status']) && in_array($result['status'], [429, 503])) {
            return true;
        }

        // Check Bitrix24 error codes
        if (isset($result['error'])) {
            $errorCode = $result['error'];
            // Bitrix24 rate limit error codes
            if (in_array($errorCode, ['QUERY_LIMIT_EXCEEDED', 'THROTTLE_LIMIT_EXCEEDED', '503'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if exception is retryable
     */
    private function isRetryableError(\Exception $e): bool
    {
        $message = strtolower($e->getMessage());

        // Network/timeout errors
        if (str_contains($message, 'timeout') ||
            str_contains($message, 'connection') ||
            str_contains($message, 'network')) {
            return true;
        }

        // HTTP errors that should be retried
        if ($e instanceof \Illuminate\Http\Client\RequestException) {
            $statusCode = $e->response?->status();
            return in_array($statusCode, [429, 500, 502, 503, 504]);
        }

        return false;
    }

    /**
     * Log rate limit metrics
     */
    public function logMetrics(string $method, int $duration, bool $wasThrottled, int $attempts): void
    {
        try {
            \App\Models\ApiUsageMetric::create([
                'method' => $method,
                'endpoint' => 'bitrix24_api',
                'duration_ms' => $duration,
                'status_code' => 200,
                'is_error' => false,
                'error_message' => $wasThrottled ? "Throttled (attempts: {$attempts})" : null,
                'created_at' => now(),
            ]);
        } catch (\Exception $e) {
            // Ignore logging errors
        }
    }
}

