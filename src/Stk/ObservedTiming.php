<?php

declare(strict_types=1);

namespace Daraja\Stk;

/**
 * How long things took, in seconds, when real prompts were sent to real phones through the project's
 * M-Pesa gateway against Safaricom's sandbox on 2026-11-28. A small sample, not an official contract:
 * Safaricom publishes none of these numbers and they can change.
 *
 * Use them to size a polling deadline, never to decide that a customer did not pay.
 */
final class ObservedTiming
{
    /** The prompt stayed on the phone for about this long. */
    public const PROMPT_LIFETIME = 25;

    /** A success callback arrived 9 to 11 seconds after the push. */
    public const SUCCESS_CALLBACK_MIN = 9;
    public const SUCCESS_CALLBACK_MAX = 11;

    /** A "Request Cancelled by user." callback (1032) arrived 8 to 16 seconds after the push. */
    public const CANCEL_CALLBACK_MIN = 8;
    public const CANCEL_CALLBACK_MAX = 16;

    /** A "No response from user." callback (1037) arrived about this long after the push. */
    public const NO_RESPONSE_CALLBACK = 26;

    private function __construct()
    {
    }
}
