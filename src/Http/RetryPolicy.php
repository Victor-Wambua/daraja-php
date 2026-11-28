<?php

declare(strict_types=1);

namespace Daraja\Http;

use Daraja\Exception\ConfigurationException;

/**
 * How long to back off after HTTP 429 and how many times to try again.
 *
 * Applies only to calls that are safe to repeat (the OAuth token and the STK query). The delay
 * doubles each time up to a ceiling, never undercuts a Retry-After header (up to a minute), and
 * adds a little random spread so many workers do not come back in the same second.
 *
 * The defaults are conservative guesses, not Safaricom numbers. The one rate limit message seen
 * through the project's gateway on 2026-11-28 allowed 30 messages a minute with a burst of 3.
 */
final readonly class RetryPolicy
{
    public const MAX_RETRY_AFTER_MS = 60_000;

    public function __construct(
        public int $maxRetries = 3,
        public int $baseDelayMs = 2000,
        public int $maxDelayMs = 15_000,
        public float $jitterRatio = 0.25,
    ) {
        if ($maxRetries < 0 || $baseDelayMs < 0 || $maxDelayMs < $baseDelayMs || $jitterRatio < 0.0 || $jitterRatio > 1.0) {
            throw new ConfigurationException('Retry policy values are out of range.');
        }
    }

    public static function none(): self
    {
        return new self(maxRetries: 0);
    }

    /**
     * @param int        $retryNumber       1 for the first retry
     * @param float      $random            a number in [0, 1) used for the spread
     */
    public function delayMs(int $retryNumber, ?int $retryAfterSeconds = null, float $random = 0.0): int
    {
        $delay = min($this->maxDelayMs, $this->baseDelayMs * (2 ** max(0, $retryNumber - 1)));
        if ($retryAfterSeconds !== null && $retryAfterSeconds > 0) {
            $delay = max($delay, min(self::MAX_RETRY_AFTER_MS, $retryAfterSeconds * 1000));
        }

        return $delay + (int) round($delay * $this->jitterRatio * $random);
    }
}
