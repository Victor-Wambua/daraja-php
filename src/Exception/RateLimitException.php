<?php

declare(strict_types=1);

namespace Daraja\Exception;

/**
 * HTTP 429: the request was refused because too many were sent. Safe to repeat after a pause for
 * reads such as the STK query, which the client already does with back-off. A payment request is
 * not repeated for you; that stays your decision.
 */
final class RateLimitException extends ApiException
{
    public function __construct(
        string $message,
        int $httpStatus,
        string $errorCode = '',
        string $errorMessage = '',
        string $requestId = '',
        string $rawBody = '',
        ?\Throwable $previous = null,
        public readonly ?int $retryAfterSeconds = null,
    ) {
        parent::__construct($message, $httpStatus, $errorCode, $errorMessage, $requestId, $rawBody, $previous);
    }
}
