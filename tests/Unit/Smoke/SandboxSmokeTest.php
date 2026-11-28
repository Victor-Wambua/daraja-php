<?php

declare(strict_types=1);

namespace Daraja\Tests\Unit\Smoke;

use Daraja\Smoke\SandboxSmoke;
use Daraja\Tests\Support\Fixtures;
use Daraja\Tests\Support\RecordingClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/** bin/sandbox-smoke, driven with a scripted HTTP client. Nothing here reaches the network. */
final class SandboxSmokeTest extends TestCase
{
    private const KEY = 'consumer-key-AAAA1111';
    private const SECRET = 'consumer-secret-BBBB2222';
    private const PASSKEY = 'passkey-CCCC3333';
    private const CALLBACK = 'https://hooks.example.test/mpesa/9f3a1c-secret-path';
    private const PHONE = '254700000001';

    /** @var list<string> */
    private array $out = [];

    /** @var list<string> */
    private array $err = [];

    /** @var list<int> */
    private array $sleeps = [];

    private float $clock = 1000.0;

    /** @return array<string, string> */
    private static function env(): array
    {
        return [
            'DARAJA_CONSUMER_KEY' => self::KEY,
            'DARAJA_CONSUMER_SECRET' => self::SECRET,
            'DARAJA_SHORTCODE' => '174379',
            'DARAJA_PASSKEY' => self::PASSKEY,
            'DARAJA_CALLBACK_URL' => self::CALLBACK,
        ];
    }

    /**
     * @param array<string, string>  $env
     * @param list<string>           $args
     */
    private function smoke(array $env, array $args, ?RecordingClient $http = null): int
    {
        $smoke = new SandboxSmoke(
            $env,
            $http ?? new RecordingClient(),
            function (string $line): void {
                $this->out[] = $line;
            },
            function (string $line): void {
                $this->err[] = $line;
            },
            function (int $ms): void {
                $this->sleeps[] = $ms;
                $this->clock += $ms / 1000;
            },
            fn (): float => $this->clock,
        );

        return $smoke->run(['bin/sandbox-smoke', ...$args]);
    }

    private function everything(): string
    {
        return implode("\n", [...$this->out, ...$this->err]);
    }

    private function assertNothingSensitiveWasPrinted(): void
    {
        $all = $this->everything();
        foreach ([self::KEY, self::SECRET, self::PASSKEY, self::CALLBACK, 'secret-path', self::PHONE, '0700000001', 'fake-access-token'] as $secret) {
            self::assertStringNotContainsString($secret, $all, 'printed: ' . $secret);
        }
    }

    private static function json(int $status, string $body): ResponseInterface
    {
        return RecordingClient::json($status, $body);
    }

    private static function queryOk(string $code = '0', string $desc = 'The service request is processed successfully.'): ResponseInterface
    {
        return self::json(200, json_encode(['ResponseCode' => '0', 'ResultCode' => $code, 'ResultDesc' => $desc], JSON_THROW_ON_ERROR));
    }

    private static function pending(): ResponseInterface
    {
        return self::json(500, Fixtures::raw('observed-2026-11-28/stk_query_pending_empty'));
    }

    private static function script(ResponseInterface ...$afterPush): RecordingClient
    {
        return new RecordingClient(
            self::json(200, Fixtures::raw('oauth_token')),
            self::json(200, Fixtures::raw('observed-2026-11-28/stk_push_accepted')),
            ...$afterPush,
        );
    }

    // ------------------------------------------------------------ refusals

    public function testItRefusesWithoutTheOwnershipFlag(): void
    {
        $http = new RecordingClient();
        self::assertSame(SandboxSmoke::EXIT_REFUSED, $this->smoke(self::env(), [], $http));
        self::assertStringContainsString('--i-own-this-number=2547XXXXXXXX', $this->everything());
        self::assertStringContainsString('Nothing was sent', $this->everything());
        self::assertSame([], $http->requests);
        self::assertSame([], $this->out);
    }

    /** @return iterable<string, array{string}> */
    public static function badNumbers(): iterable
    {
        yield 'the placeholder' => ['2547XXXXXXXX'];
        yield 'local form' => ['0700000001'];
        yield 'with a plus' => ['+254700000001'];
        yield 'with spaces' => ['254 700 000 001'];
        yield 'too short' => ['25470000001'];
        yield 'landline' => ['254200000001'];
        yield 'empty' => [''];
    }

    #[DataProvider('badNumbers')]
    public function testItRefusesAnythingButAFullNumber(string $number): void
    {
        $http = new RecordingClient();
        self::assertSame(SandboxSmoke::EXIT_REFUSED, $this->smoke(self::env(), ['--i-own-this-number=' . $number], $http));
        self::assertSame([], $http->requests);
        self::assertSame([], $this->out);
    }

    public function testTheAmountCannotBeRaised(): void
    {
        $http = new RecordingClient();
        self::assertSame(SandboxSmoke::EXIT_REFUSED, $this->smoke(self::env(), ['--i-own-this-number=' . self::PHONE, '--amount=2'], $http));
        self::assertStringContainsString('capped at KES 1', $this->everything());
        self::assertSame([], $http->requests);

        $this->err = [];
        self::assertSame(SandboxSmoke::EXIT_OK, $this->smoke(self::env(), ['--i-own-this-number=' . self::PHONE, '--amount=1', '--dry-run'], $http));
    }

    public function testItNamesMissingSettingsWithoutEchoingValues(): void
    {
        $env = self::env();
        unset($env['DARAJA_PASSKEY'], $env['DARAJA_CALLBACK_URL']);
        $http = new RecordingClient();
        self::assertSame(SandboxSmoke::EXIT_REFUSED, $this->smoke($env, ['--i-own-this-number=' . self::PHONE], $http));
        self::assertStringContainsString('DARAJA_PASSKEY, DARAJA_CALLBACK_URL', $this->everything());
        self::assertSame([], $http->requests);
        $this->assertNothingSensitiveWasPrinted();
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function unsafeEnvironments(): iterable
    {
        yield 'production' => [['DARAJA_ENV' => 'production']];
        yield 'a base url override' => [['DARAJA_BASE_URL' => 'http://127.0.0.1:4150']];
        yield 'plain http callback' => [['DARAJA_CALLBACK_URL' => 'http://hooks.example.test/cb']];
        yield 'bad short code' => [['DARAJA_SHORTCODE' => 'abc']];
    }

    /** @param array<string, string> $override */
    #[DataProvider('unsafeEnvironments')]
    public function testItRefusesUnsafeSettings(array $override): void
    {
        $http = new RecordingClient();
        self::assertSame(SandboxSmoke::EXIT_REFUSED, $this->smoke($override + self::env(), ['--i-own-this-number=' . self::PHONE], $http));
        self::assertSame([], $http->requests, 'nothing may be sent');
        $this->assertNothingSensitiveWasPrinted();
    }

    public function testUnknownOptionsAreRefused(): void
    {
        self::assertSame(SandboxSmoke::EXIT_REFUSED, $this->smoke(self::env(), ['--i-own-this-number=' . self::PHONE, '--base-url=https://example.test']));
        self::assertSame(SandboxSmoke::EXIT_REFUSED, $this->smoke(self::env(), ['nonsense']));
    }

    public function testDryRunChecksTheSettingsAndSendsNothing(): void
    {
        $http = new RecordingClient();
        self::assertSame(SandboxSmoke::EXIT_OK, $this->smoke(self::env(), ['--i-own-this-number=' . self::PHONE, '--dry-run'], $http));
        self::assertSame([], $http->requests);
        self::assertStringContainsString('KES 1 to 2547****001', $this->everything());
        self::assertStringContainsString('Callback host: hooks.example.test', $this->everything());
        self::assertStringContainsString('Nothing was sent', $this->everything());
        $this->assertNothingSensitiveWasPrinted();
    }

    public function testHelpExplainsTheGuardRails(): void
    {
        self::assertSame(SandboxSmoke::EXIT_OK, $this->smoke([], ['--help']));
        $help = $this->everything();
        self::assertStringContainsString('--i-own-this-number', $help);
        self::assertStringContainsString('KES 1', $help);
        self::assertStringContainsString('never printed', $help);
    }

    // ------------------------------------------------------------ a run

    public function testTheHappyPathRunsTokenPushAndAPollingQuery(): void
    {
        $http = self::script(self::pending(), self::pending(), self::queryOk());
        self::assertSame(SandboxSmoke::EXIT_OK, $this->smoke(self::env(), ['--i-own-this-number=' . self::PHONE], $http));

        self::assertCount(5, $http->requests, 'token, push and three queries');
        $paths = array_map(static fn ($r): string => $r->getUri()->getPath(), $http->requests);
        self::assertSame(['/oauth/v1/generate', '/mpesa/stkpush/v1/processrequest', ...array_fill(0, 3, '/mpesa/stkpushquery/v1/query')], $paths);
        foreach ($http->requests as $request) {
            self::assertSame('sandbox.safaricom.co.ke', $request->getUri()->getHost());
            self::assertSame('https', $request->getUri()->getScheme());
        }

        $push = json_decode((string) $http->requests[1]->getBody(), true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($push);
        self::assertSame(1, $push['Amount']);
        self::assertSame(254700000001, $push['PhoneNumber']);
        self::assertSame(self::CALLBACK, $push['CallBackURL'], 'the real callback URL goes to Safaricom, only the printout hides it');

        self::assertSame([6000, 6000, 6000], $this->sleeps);
        $all = $this->everything();
        self::assertStringContainsString('1/3 Access token: ok.', $all);
        self::assertStringContainsString('2/3 STK push accepted', $all);
        self::assertStringContainsString('ws_CO_28112026101530' . '2547****001', $all, 'the CheckoutRequestID carries the phone number, so it is masked');
        self::assertStringContainsString('3/3 STK query: result 0', $all);
        self::assertStringContainsString('has not been checked', $all);
        self::assertSame([], $this->err);
        $this->assertNothingSensitiveWasPrinted();
    }

    public function testACancelledPaymentExitsNonZeroWithAPlainMessage(): void
    {
        $http = self::script(self::queryOk('1032', 'Request Cancelled by user.'));
        self::assertSame(SandboxSmoke::EXIT_NOT_PAID, $this->smoke(self::env(), ['--i-own-this-number=' . self::PHONE], $http));
        self::assertStringContainsString('result 1032, "Request Cancelled by user."', $this->everything());
        self::assertStringContainsString('did not complete', implode("\n", $this->err));
        $this->assertNothingSensitiveWasPrinted();
    }

    public function testNoFinalAnswerStopsAtTheDeadline(): void
    {
        $http = self::script(...array_fill(0, 30, self::pending()));
        self::assertSame(SandboxSmoke::EXIT_NO_ANSWER, $this->smoke(self::env(), ['--i-own-this-number=' . self::PHONE], $http));
        self::assertCount(2 + 15, $http->requests, '90 seconds at one query every 6 seconds');
        self::assertStringContainsString('No final answer after 90 seconds', implode("\n", $this->err));
        self::assertStringContainsString('The payment was not confirmed', implode("\n", $this->err));
    }

    public function testARateLimitedQueryBacksOffAndThenSucceeds(): void
    {
        $limited = self::json(429, Fixtures::raw('observed-2026-11-28/rate_limit_429'));
        $http = self::script($limited, $limited, self::queryOk());
        self::assertSame(SandboxSmoke::EXIT_OK, $this->smoke(self::env(), ['--i-own-this-number=' . self::PHONE], $http));
        self::assertGreaterThanOrEqual(2, \count(array_filter($this->sleeps, static fn (int $ms): bool => $ms >= 2000 && $ms !== 6000)), 'the client waited between 429s');
    }

    public function testPersistentRateLimitingExitsWithAPlainMessage(): void
    {
        $limited = self::json(429, Fixtures::raw('observed-2026-11-28/rate_limit_429'));
        $http = self::script($limited, $limited, $limited, $limited);
        self::assertSame(SandboxSmoke::EXIT_API_ERROR, $this->smoke(self::env(), ['--i-own-this-number=' . self::PHONE], $http));
        self::assertStringContainsString('rate limiting', implode("\n", $this->err));
        $this->assertNothingSensitiveWasPrinted();
    }

    public function testRejectedCredentialsAreReportedWithoutThem(): void
    {
        $http = new RecordingClient(self::json(400, json_encode([
            'requestId' => 'x',
            'errorCode' => '400.008.01',
            'errorMessage' => 'Invalid Authentication passed for ' . self::KEY . ':' . self::SECRET,
        ], JSON_THROW_ON_ERROR)));
        self::assertSame(SandboxSmoke::EXIT_API_ERROR, $this->smoke(self::env(), ['--i-own-this-number=' . self::PHONE], $http));
        $all = $this->everything();
        self::assertStringContainsString('400.008.01', $all);
        self::assertStringContainsString('Check DARAJA_CONSUMER_KEY', $all);
        self::assertStringContainsString('[redacted]', $all);
        $this->assertNothingSensitiveWasPrinted();
    }

    public function testAnErrorThatEchoesThePhoneNumberIsMasked(): void
    {
        $http = self::script(self::json(400, json_encode([
            'requestId' => 'x',
            'errorCode' => '400.002.02',
            'errorMessage' => 'Bad Request - Invalid PhoneNumber ' . self::PHONE . ' / 0700000001',
        ], JSON_THROW_ON_ERROR)));
        self::assertSame(SandboxSmoke::EXIT_API_ERROR, $this->smoke(self::env(), ['--i-own-this-number=' . self::PHONE], $http));
        self::assertStringContainsString('2547****001', $this->everything());
        $this->assertNothingSensitiveWasPrinted();
    }

    public function testAnUnexpectedQueryErrorStopsTheRun(): void
    {
        $http = self::script(self::json(500, json_encode(['requestId' => 'x', 'errorCode' => '500.001.1001', 'errorMessage' => 'The merchant does not exist'], JSON_THROW_ON_ERROR)));
        self::assertSame(SandboxSmoke::EXIT_API_ERROR, $this->smoke(self::env(), ['--i-own-this-number=' . self::PHONE], $http));
        self::assertStringContainsString('500.001.1001', implode("\n", $this->err));
        self::assertCount(3, $http->requests, 'it does not keep polling an error that is not "still processing"');
    }
}
