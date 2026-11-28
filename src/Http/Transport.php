<?php

declare(strict_types=1);

namespace Daraja\Http;

use Daraja\Exception\TransportException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * Sends one request, turns PSR-18 failures into TransportException and writes a single
 * log line per call. Headers and bodies are never logged: they carry credentials and phone numbers.
 *
 * When asked to, it also repeats a request that was answered with HTTP 429, pausing between tries
 * according to the {@see RetryPolicy}. Only calls that are safe to repeat ask for this.
 *
 * @internal
 */
final readonly class Transport
{
    /** @var \Closure(int): void */
    private \Closure $sleep;

    /** @var \Closure(): float */
    private \Closure $random;

    /**
     * @param (\Closure(int): void)|null $sleep  pauses for this many milliseconds; defaults to usleep
     * @param (\Closure(): float)|null   $random a float in [0, 1) for the retry spread
     */
    public function __construct(
        private ClientInterface $client,
        private LoggerInterface $logger,
        private RetryPolicy $retry = new RetryPolicy(),
        ?\Closure $sleep = null,
        ?\Closure $random = null,
    ) {
        $this->sleep = $sleep ?? static function (int $ms): void {
            usleep($ms * 1000);
        };
        $this->random = $random ?? static fn (): float => mt_rand() / (mt_getrandmax() + 1);
    }

    public function send(RequestInterface $request, bool $retryRateLimit = false): ResponseInterface
    {
        for ($retries = 0; ; ++$retries) {
            $response = $this->sendOnce($request);
            if (!$retryRateLimit || $response->getStatusCode() !== 429 || $retries >= $this->retry->maxRetries) {
                return $response;
            }

            $delay = $this->retry->delayMs($retries + 1, self::retryAfter($response), ($this->random)());
            $this->logger->warning('Daraja rate limited the request, backing off', [
                'path' => $request->getUri()->getPath(),
                'retry' => $retries + 1,
                'delay_ms' => $delay,
            ]);
            ($this->sleep)($delay);
        }
    }

    /** The Retry-After header as whole seconds, or null when it is absent or not a plain number. */
    public static function retryAfter(ResponseInterface $response): ?int
    {
        $value = trim($response->getHeaderLine('Retry-After'));

        return preg_match('/^\d{1,6}$/', $value) === 1 ? (int) $value : null;
    }

    private function sendOnce(RequestInterface $request): ResponseInterface
    {
        $started = hrtime(true);
        $path = $request->getUri()->getPath();
        try {
            $response = $this->client->sendRequest($request);
        } catch (ClientExceptionInterface $e) {
            $this->logger->error('Daraja request failed', ['method' => $request->getMethod(), 'path' => $path, 'error' => $e->getMessage()]);
            throw new TransportException('Could not reach Daraja: ' . $e->getMessage(), 0, $e);
        }
        $this->logger->debug('Daraja request', [
            'method' => $request->getMethod(),
            'path' => $path,
            'status' => $response->getStatusCode(),
            'ms' => (int) ((hrtime(true) - $started) / 1_000_000),
        ]);

        return $response;
    }
}
