<?php

declare(strict_types=1);

namespace Daraja\Smoke;

use Daraja\Config\DarajaConfig;
use Daraja\Config\Environment;
use Daraja\Daraja;
use Daraja\Exception\ApiException;
use Daraja\Exception\AuthenticationException;
use Daraja\Exception\ConfigurationException;
use Daraja\Exception\DarajaException;
use Daraja\Exception\RateLimitException;
use Daraja\Exception\TransportException;
use Daraja\Http\RetryPolicy;
use Daraja\Stk\StkPushRequest;
use Daraja\Support\Msisdn;
use Psr\Http\Client\ClientInterface;

/**
 * One careful run against Safaricom's real sandbox: OAuth token, one STK push of KES 1 to a phone the
 * operator owns, then a polling STK query until the sandbox gives a final answer. Behind bin/sandbox-smoke.
 *
 * Guard rails:
 *  - Credentials come from the environment only, never from arguments, and are never printed.
 *  - It refuses to run unless --i-own-this-number=2547XXXXXXXX is given, so a real prompt never goes
 *    to a number nobody chose.
 *  - The amount is fixed at KES 1 and cannot be raised.
 *  - It only talks to the sandbox: DARAJA_ENV=production and DARAJA_BASE_URL are refused.
 *  - Everything printed passes through redaction: secrets are replaced and the phone number is
 *    masked, including inside the CheckoutRequestID, which contains it.
 *
 * It cannot receive the callback (it runs no server), so it settles on the STK query instead.
 * Run by hand, once, by the account owner. Tests drive it with a scripted HTTP client and never reach the network.
 */
final class SandboxSmoke
{
    public const AMOUNT_KES = 1;
    public const REQUIRED_ENV = ['DARAJA_CONSUMER_KEY', 'DARAJA_CONSUMER_SECRET', 'DARAJA_SHORTCODE', 'DARAJA_PASSKEY', 'DARAJA_CALLBACK_URL'];

    public const EXIT_OK = 0;
    public const EXIT_REFUSED = 1;
    public const EXIT_API_ERROR = 2;
    public const EXIT_NO_ANSWER = 3;
    public const EXIT_NOT_PAID = 4;

    private string $phone = '';

    /** @var list<string> */
    private array $secrets = [];

    /** @var \Closure(string): void */
    private \Closure $out;

    /** @var \Closure(string): void */
    private \Closure $err;

    /** @var \Closure(int): void */
    private \Closure $sleepMs;

    /** @var \Closure(): float */
    private \Closure $now;

    /**
     * @param array<string, mixed>           $env             the process environment (getenv())
     * @param (\Closure(string): void)|null  $out             where progress goes; defaults to STDOUT
     * @param (\Closure(string): void)|null  $err             where refusals and errors go; defaults to STDERR
     * @param (\Closure(int): void)|null     $sleepMs         pauses for this many milliseconds
     * @param (\Closure(): float)|null       $now             seconds, as a float; defaults to microtime(true)
     */
    public function __construct(
        private readonly array $env,
        private readonly ?ClientInterface $http = null,
        ?\Closure $out = null,
        ?\Closure $err = null,
        ?\Closure $sleepMs = null,
        ?\Closure $now = null,
        private readonly int $pollIntervalSeconds = 6,
        private readonly int $deadlineSeconds = 90,
    ) {
        $this->out = $out ?? static function (string $line): void {
            fwrite(STDOUT, $line . "\n");
        };
        $this->err = $err ?? static function (string $line): void {
            fwrite(STDERR, $line . "\n");
        };
        $this->sleepMs = $sleepMs ?? static function (int $ms): void {
            usleep($ms * 1000);
        };
        $this->now = $now ?? static fn (): float => microtime(true);
    }

    /** @param list<string> $argv as in $_SERVER['argv'], with the script name first */
    public function run(array $argv): int
    {
        $args = \array_slice($argv, 1);
        $options = [];
        foreach ($args as $arg) {
            if (preg_match('/^--([a-z\-]+)(?:=(.*))?$/', $arg, $m) !== 1) {
                return $this->refuse('Unrecognised argument. Run with --help.');
            }
            $options[$m[1]] = $m[2] ?? '1';
        }
        foreach (array_keys($options) as $name) {
            if (!\in_array($name, ['help', 'dry-run', 'i-own-this-number', 'amount'], true)) {
                return $this->refuse('Unrecognised option --' . $name . '. Run with --help.');
            }
        }
        if (isset($options['help'])) {
            ($this->out)(self::usage());

            return self::EXIT_OK;
        }

        // 1. The explicit acknowledgement comes first, before anything else is looked at.
        $number = $options['i-own-this-number'] ?? '';
        if ($number === '') {
            return $this->refuse(
                "Refusing to run without --i-own-this-number=2547XXXXXXXX.\n"
                . "This sends a real payment prompt to that phone. Use only a number you own.\n"
                . 'Nothing was sent.',
            );
        }
        if (preg_match('/^254[71]\d{8}$/', $number) !== 1 || Msisdn::tryParse($number) === null) {
            return $this->refuse('--i-own-this-number must be a full Kenyan mobile number in the form 2547XXXXXXXX or 2541XXXXXXXX, digits only. Nothing was sent.');
        }
        $this->phone = $number;

        // 2. The amount can only stay at the cap.
        if (isset($options['amount']) && $options['amount'] !== (string) self::AMOUNT_KES) {
            return $this->refuse('The amount is capped at KES ' . self::AMOUNT_KES . ' and cannot be changed. Nothing was sent.');
        }

        // 3. Sandbox only, credentials from the environment only.
        $config = $this->configFromEnvironment();
        if (\is_int($config)) {
            return $config;
        }
        $callbackUrl = $this->env('DARAJA_CALLBACK_URL');

        $host = parse_url($callbackUrl, PHP_URL_HOST);
        ($this->out)($this->redact(\sprintf(
            "Sandbox smoke test. KES %d to %s through Safaricom's sandbox. Callback host: %s.",
            self::AMOUNT_KES,
            $this->maskedPhone(),
            \is_string($host) ? $host : 'unknown',
        )));
        if (isset($options['dry-run'])) {
            ($this->out)('Dry run: the settings are valid. Nothing was sent.');

            return self::EXIT_OK;
        }

        $daraja = Daraja::create(
            $config,
            $this->http,
            retry: new RetryPolicy(),
            sleep: $this->sleepMs,
        );

        try {
            return $this->exercise($daraja, $callbackUrl);
        } catch (RateLimitException) {
            return $this->fail("Safaricom's sandbox is rate limiting this app (HTTP 429) and did not recover after several waits. Wait a few minutes and run again.");
        } catch (AuthenticationException $e) {
            return $this->fail('The access token was refused: ' . $this->describe($e) . ' Check DARAJA_CONSUMER_KEY and DARAJA_CONSUMER_SECRET.');
        } catch (ApiException $e) {
            return $this->fail('The sandbox rejected the request: ' . $this->describe($e));
        } catch (TransportException) {
            return $this->fail('Could not reach the sandbox. Check the network and try again.');
        } catch (DarajaException $e) {
            return $this->fail('Stopped: ' . $e->getMessage());
        }
    }

    private function exercise(Daraja $daraja, string $callbackUrl): int
    {
        $out = $this->out;

        $daraja->tokens->token();
        $out('1/3 Access token: ok.');

        $push = $daraja->stk()->push(new StkPushRequest(self::AMOUNT_KES, $this->phone, $callbackUrl, 'SMOKE', 'Smoke test'));
        $out($this->redact('2/3 STK push accepted: ' . $push->responseDescription . ' (' . $push->checkoutRequestId . ').'));
        $out('Look at the phone now: enter the PIN, cancel, or ignore the prompt. Polling the STK query.');

        $started = ($this->now)();
        while (true) {
            ($this->sleepMs)($this->pollIntervalSeconds * 1000);
            $elapsed = (int) round(($this->now)() - $started);
            $result = $daraja->stk()->query($push->checkoutRequestId);

            if ($result->pending) {
                $out(\sprintf('    %ds: still processing.', $elapsed));
                if ($elapsed >= $this->deadlineSeconds) {
                    return $this->giveUp($elapsed);
                }
                continue;
            }

            $desc = $this->redact($result->resultDesc ?? '');
            if ($result->isSuccessful()) {
                $out(\sprintf('3/3 STK query: result 0, "%s".', $desc));
                $out('Token, push and query all worked against the sandbox. Whether a sandbox payment debits a real wallet has not been checked.');

                return self::EXIT_OK;
            }
            $out(\sprintf('3/3 STK query: result %d, "%s".', $result->resultCode ?? -1, $desc));
            ($this->err)('Token, push and query all worked, but the payment did not complete.');

            return self::EXIT_NOT_PAID;
        }
    }

    private function giveUp(int $elapsed): int
    {
        ($this->err)(\sprintf(
            'No final answer after %d seconds: the STK query still says processing. The prompt may have expired unanswered, or the sandbox may not report it. The payment was not confirmed.',
            $elapsed,
        ));

        return self::EXIT_NO_ANSWER;
    }

    private function configFromEnvironment(): DarajaConfig|int
    {
        $missing = [];
        foreach (self::REQUIRED_ENV as $name) {
            if ($this->env($name) === '') {
                $missing[] = $name;
            }
        }
        if ($missing !== []) {
            return $this->refuse('Missing environment variables: ' . implode(', ', $missing) . '. Nothing was sent.');
        }
        $envName = $this->env('DARAJA_ENV');
        if ($envName !== '' && $envName !== 'sandbox') {
            return $this->refuse('This script only talks to the sandbox. Unset DARAJA_ENV or set it to sandbox. Nothing was sent.');
        }
        if ($this->env('DARAJA_BASE_URL') !== '') {
            return $this->refuse('This script only talks to Safaricom\'s sandbox. Unset DARAJA_BASE_URL. Nothing was sent.');
        }

        $this->secrets = array_values(array_filter([
            $this->env('DARAJA_CONSUMER_KEY'),
            $this->env('DARAJA_CONSUMER_SECRET'),
            $this->env('DARAJA_PASSKEY'),
            $this->env('DARAJA_CALLBACK_URL'),
        ], static fn (string $s): bool => \strlen($s) >= 4));
        usort($this->secrets, static fn (string $a, string $b): int => \strlen($b) <=> \strlen($a));

        $callback = $this->env('DARAJA_CALLBACK_URL');
        if (preg_match('#^https://[^/\s]+#i', $callback) !== 1 || filter_var($callback, FILTER_VALIDATE_URL) === false) {
            return $this->refuse('DARAJA_CALLBACK_URL must be a public https URL. Nothing was sent.');
        }

        try {
            return new DarajaConfig(
                consumerKey: $this->env('DARAJA_CONSUMER_KEY'),
                consumerSecret: $this->env('DARAJA_CONSUMER_SECRET'),
                shortCode: $this->env('DARAJA_SHORTCODE'),
                passKey: $this->env('DARAJA_PASSKEY'),
                environment: Environment::Sandbox,
            );
        } catch (ConfigurationException $e) {
            return $this->refuse($e->getMessage() . ' Nothing was sent.');
        }
    }

    private function env(string $name): string
    {
        $value = $this->env[$name] ?? null;

        return \is_string($value) ? trim($value) : '';
    }

    /** What Safaricom said, without secrets or the full phone number. */
    private function describe(ApiException $e): string
    {
        $parts = ['HTTP ' . $e->httpStatus];
        if ($e->errorCode !== '') {
            $parts[] = 'code ' . $e->errorCode;
        }
        if ($e->errorMessage !== '') {
            $parts[] = '"' . $e->errorMessage . '"';
        }

        return $this->redact(implode(', ', $parts) . '.');
    }

    private function maskedPhone(): string
    {
        return $this->phone === '' ? '' : substr($this->phone, 0, 4) . '****' . substr($this->phone, -3);
    }

    /** Replace every secret value and every form of the phone number before anything is printed. */
    private function redact(string $text): string
    {
        foreach ($this->secrets as $secret) {
            $text = str_replace($secret, '[redacted]', $text);
        }
        if ($this->phone !== '') {
            $masked = $this->maskedPhone();
            $text = str_replace([$this->phone, '+' . $this->phone, '0' . substr($this->phone, 3)], $masked, $text);
        }

        return $text;
    }

    private function refuse(string $message): int
    {
        ($this->err)($this->redact($message));

        return self::EXIT_REFUSED;
    }

    private function fail(string $message): int
    {
        ($this->err)($this->redact($message));

        return self::EXIT_API_ERROR;
    }

    public static function usage(): string
    {
        return <<<'TXT'
            Usage: bin/sandbox-smoke --i-own-this-number=2547XXXXXXXX [--dry-run]

            One run against Safaricom's real sandbox: OAuth token, one STK push of KES 1, then a polling
            STK query until the sandbox gives a final answer. A real prompt goes to the phone you name,
            so name only a number you own.

            Settings, from the environment only (never from arguments):
              DARAJA_CONSUMER_KEY, DARAJA_CONSUMER_SECRET   your Daraja sandbox app
              DARAJA_SHORTCODE, DARAJA_PASSKEY              the sandbox short code and passkey
              DARAJA_CALLBACK_URL                           a public https URL (this script does not receive it)

            Options:
              --i-own-this-number=2547XXXXXXXX   required; the phone that will get the prompt
              --dry-run                          check the settings and print the plan; send nothing
              --help

            The amount is fixed at KES 1. Secrets and the full phone number are never printed.
            Exit codes: 0 the sandbox confirmed the payment, 1 refused to run, 2 the sandbox or the network
            failed, 3 no final answer in time, 4 the payment did not complete (cancelled, unanswered, declined).
            TXT;
    }
}
