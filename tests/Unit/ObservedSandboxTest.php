<?php

declare(strict_types=1);

namespace Daraja\Tests\Unit;

use Daraja\Callback\CallbackParser;
use Daraja\Exception\ApiException;
use Daraja\Exception\RateLimitException;
use Daraja\Http\Psr7\Response;
use Daraja\Http\Psr7\Stream;
use Daraja\Http\RetryPolicy;
use Daraja\Mock\MockConfig;
use Daraja\Stk\ObservedTiming;
use Daraja\Stk\StkOutcome;
use Daraja\Stk\StkPushRequest;
use Daraja\Stk\StkResultCode;
use Daraja\Tests\Support\Fixtures;
use Daraja\Tests\Support\Harness;
use Daraja\Tests\Support\MockWorld;
use Daraja\Tests\Support\RecordingClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the real Safaricom sandbox did on 2026-11-28, as seen through the project's M-Pesa gateway
 * (tests/Fixtures/observed-2026-11-28). A small sample, not an official contract, and not something
 * daraja-php itself has run against: these tests prove the library copes with those shapes and that
 * the mock server can produce each of them.
 */
final class ObservedSandboxTest extends TestCase
{
    private const DIR = 'observed-2026-11-28/';
    private const CHECKOUT_ID = 'ws_CO_28112026101530254700000001';

    private static function fixture(string $name): string
    {
        return Fixtures::raw(self::DIR . $name);
    }

    /** Walk into decoded JSON by keys, failing the test if the path is not there. */
    private static function at(mixed $node, string|int ...$path): mixed
    {
        foreach ($path as $key) {
            self::assertIsArray($node);
            self::assertArrayHasKey($key, $node);
            $node = $node[$key];
        }

        return $node;
    }

    private static function decode(string $raw): mixed
    {
        return json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    }

    // ------------------------------------------------------------ callbacks

    public function testSuccessCallbackWithABalanceItemThatHasNoValueParses(): void
    {
        $raw = self::fixture('stk_callback_success');
        self::assertStringContainsString('{"Name": "Balance"}', $raw, 'the fixture must keep the Balance item without a Value key');

        $cb = CallbackParser::parseStk($raw);
        self::assertTrue($cb->isSuccessful());
        self::assertSame('The service request is processed successfully.', $cb->resultDesc);
        self::assertNotNull($cb->amount);
        self::assertSame(100, $cb->amount->cents);
        self::assertSame('UKS1AB2CD3', $cb->mpesaReceiptNumber);
        self::assertNotNull($cb->transactionDate);
        self::assertSame('2026-11-28T10:15:41+03:00', $cb->transactionDate->format('c'));
        self::assertNotNull($cb->phoneNumber);
        self::assertSame('254700000001', $cb->phoneNumber->value);
        self::assertArrayHasKey('Balance', $cb->metadata);
        self::assertNull($cb->metadata['Balance'], 'a missing Value is kept as null, not invented');
    }

    public function testAMaskedPhoneNumberDoesNotBreakASuccessCallback(): void
    {
        // The gateway can mask the phone number. The exact masking is not known, so this shape is illustrative.
        $raw = str_replace('"Value": 254700000001', '"Value": "2547****0001"', self::fixture('stk_callback_success'));
        $cb = CallbackParser::parseStk($raw);
        self::assertTrue($cb->isSuccessful());
        self::assertNull($cb->phoneNumber);
        self::assertSame('2547****0001', $cb->metadata['PhoneNumber']);
    }

    public function testACancelledCallbackKeepsTheObservedDescription(): void
    {
        $cb = CallbackParser::parseStk(self::fixture('stk_callback_cancelled_1032'));
        self::assertSame(1032, $cb->resultCode);
        self::assertSame('Request Cancelled by user.', $cb->resultDesc);
        self::assertSame(StkResultCode::CancelledByUser, $cb->result());
        self::assertSame(StkOutcome::Cancelled, $cb->outcome());
        self::assertNull($cb->amount);
    }

    public function testANoResponseCallbackIsATimeout(): void
    {
        $cb = CallbackParser::parseStk(self::fixture('stk_callback_no_response_1037'));
        self::assertSame(1037, $cb->resultCode);
        self::assertSame('No response from user.', $cb->resultDesc);
        self::assertSame(StkResultCode::UserUnreachable, $cb->result());
        self::assertSame(StkOutcome::TimedOut, $cb->outcome());
    }

    public function testObservedTimingsAreInternallyConsistent(): void
    {
        self::assertLessThan(ObservedTiming::NO_RESPONSE_CALLBACK, ObservedTiming::PROMPT_LIFETIME);
        self::assertLessThanOrEqual(ObservedTiming::SUCCESS_CALLBACK_MAX, ObservedTiming::SUCCESS_CALLBACK_MIN + 2);
        self::assertGreaterThan(ObservedTiming::CANCEL_CALLBACK_MIN, ObservedTiming::CANCEL_CALLBACK_MAX);
        self::assertSame(ObservedTiming::NO_RESPONSE_CALLBACK, (new MockConfig())->stkTimeoutSeconds, 'the mock times a prompt out when the sandbox did');
    }

    // ------------------------------------------------------------ STK query

    public function testPushAnswerParses(): void
    {
        $h = Harness::make(RecordingClient::json(200, self::fixture('stk_push_accepted')));
        $response = $h->daraja->stk()->push(new StkPushRequest(1, '0700000001', 'https://shop.example/cb', 'ORD-1', 'Order'));
        self::assertSame(self::CHECKOUT_ID, $response->checkoutRequestId);
        self::assertSame('Success. Request accepted for processing', $response->responseDescription);
        self::assertSame('', $response->customerMessage, 'CustomerMessage was not in the answer');
    }

    /** @return iterable<string, array{string}> */
    public static function pendingAnswers(): iterable
    {
        yield 'empty errorMessage' => ['stk_query_pending_empty'];
        yield 'The transaction does not Exist' => ['stk_query_pending_not_exist'];
    }

    #[DataProvider('pendingAnswers')]
    public function testHttp500WhileProcessingMeansStillProcessing(string $fixture): void
    {
        $h = Harness::make(RecordingClient::json(500, self::fixture($fixture)));
        $result = $h->daraja->stk()->query(self::CHECKOUT_ID);
        self::assertTrue($result->pending);
        self::assertNull($result->resultCode);
        self::assertNull($result->outcome(), 'still processing is neither paid nor failed');
        self::assertFalse($result->isSuccessful());
    }

    public function testThePendingMessageIsComparedLooselyButTheStatusAndCodeAreNot(): void
    {
        $body = static fn (string $code, string $message): string => json_encode(['requestId' => 'x', 'errorCode' => $code, 'errorMessage' => $message], JSON_THROW_ON_ERROR);

        foreach (['THE TRANSACTION DOES NOT EXIST.', '  the transaction does not exist  ', 'The transaction is being processed'] as $message) {
            $h = Harness::make(RecordingClient::json(500, $body('500.001.1001', $message)));
            self::assertTrue($h->daraja->stk()->query(self::CHECKOUT_ID)->pending, $message);
        }

        // The same code with a different message is one of the documented real failures, not "processing".
        foreach (['The merchant does not exist', 'Unable to lock subscriber, a transaction is already in process for the current subscriber'] as $message) {
            $h = Harness::make(RecordingClient::json(500, $body('500.001.1001', $message)));
            try {
                $h->daraja->stk()->query(self::CHECKOUT_ID);
                self::fail('expected an ApiException for: ' . $message);
            } catch (ApiException $e) {
                self::assertSame('500.001.1001', $e->errorCode);
                self::assertSame($message, $e->errorMessage);
            }
        }

        // The right code on another status is not the observed answer either.
        $h = Harness::make(RecordingClient::json(400, $body('500.001.1001', '')));
        $this->expectException(ApiException::class);
        $h->daraja->stk()->query(self::CHECKOUT_ID);
    }

    public function testQuerySuccessWithStringCodes(): void
    {
        $raw = self::fixture('stk_query_success');
        self::assertStringContainsString('"ResponseCode": "0"', $raw);
        self::assertStringContainsString('"ResultCode": "0"', $raw);

        $h = Harness::make(RecordingClient::json(200, $raw));
        $result = $h->daraja->stk()->query(self::CHECKOUT_ID);
        self::assertFalse($result->pending);
        self::assertTrue($result->isSuccessful());
        self::assertSame(0, $result->resultCode);
        self::assertSame(StkOutcome::Success, $result->outcome());
        self::assertSame('The service request is processed successfully.', $result->resultDesc);
        self::assertSame(self::CHECKOUT_ID, $result->checkoutRequestId, 'the answer had no CheckoutRequestID, so the one asked about is kept');
    }

    // ------------------------------------------------------------ HTTP 429

    public function testTheFaultBodyIsReadAsAnErrorCodeAndMessage(): void
    {
        $e = ApiException::fromResponse(429, self::fixture('rate_limit_429'), 7);
        self::assertInstanceOf(RateLimitException::class, $e);
        self::assertTrue($e->isRateLimited());
        self::assertTrue($e->isServerSide());
        self::assertSame(7, $e->retryAfterSeconds);
        self::assertSame('policies.ratelimit.SpikeArrestViolation', $e->errorCode);
        self::assertStringStartsWith('Spike arrest violation.', $e->errorMessage);
        self::assertStringContainsString('policies.ratelimit.SpikeArrestViolation', $e->getMessage());
    }

    public function testAQueryRateLimitedWithAFaultBodyIsRetriedWithBackOff(): void
    {
        $sleeps = [];
        $rate = RecordingClient::json(429, self::fixture('rate_limit_429'));
        $h = Harness::recordingSleeps($sleeps, new RetryPolicy(jitterRatio: 0.0), $rate, $rate, RecordingClient::json(200, self::fixture('stk_query_success')));

        $result = $h->daraja->stk()->query(self::CHECKOUT_ID);

        self::assertTrue($result->isSuccessful());
        self::assertSame([2000, 4000], $sleeps, 'the pause doubles each time');
        self::assertCount(4, $h->http->requests, 'one token call and three query calls');
    }

    public function testBackOffGivesUpAndRaisesTheRateLimit(): void
    {
        $sleeps = [];
        $rate = RecordingClient::json(429, self::fixture('rate_limit_429'));
        $h = Harness::recordingSleeps($sleeps, new RetryPolicy(maxRetries: 2, jitterRatio: 0.0), $rate, $rate, $rate);

        try {
            $h->daraja->stk()->query(self::CHECKOUT_ID);
            self::fail('expected RateLimitException');
        } catch (RateLimitException $e) {
            self::assertSame('policies.ratelimit.SpikeArrestViolation', $e->errorCode);
        }
        self::assertSame([2000, 4000], $sleeps);
        self::assertCount(4, $h->http->requests);
    }

    public function testRetryAfterIsHonouredAndCapped(): void
    {
        $sleeps = [];
        $slow = new Response(429, ['Retry-After' => '9'], new Stream(self::fixture('rate_limit_429')));
        $huge = new Response(429, ['Retry-After' => '3600'], new Stream(self::fixture('rate_limit_429')));
        $h = Harness::recordingSleeps($sleeps, new RetryPolicy(jitterRatio: 0.0), $slow, $huge, RecordingClient::json(200, self::fixture('stk_query_success')));
        $h->daraja->stk()->query(self::CHECKOUT_ID);
        self::assertSame([9000, 60_000], $sleeps);
    }

    public function testAPaymentRequestIsNotRetriedAfter429(): void
    {
        $sleeps = [];
        $h = Harness::recordingSleeps($sleeps, null, RecordingClient::json(429, self::fixture('rate_limit_429')));
        try {
            $h->daraja->stk()->push(new StkPushRequest(1, '0700000001', 'https://shop.example/cb', 'ORD-1', 'Order'));
            self::fail('expected RateLimitException');
        } catch (RateLimitException $e) {
            self::assertTrue($e->isRateLimited());
        }
        self::assertSame([], $sleeps, 'replaying a payment request is the caller\'s decision');
        self::assertCount(2, $h->http->requests, 'one token call and one push');
    }

    public function testTheTokenRequestIsRetriedAfter429(): void
    {
        $sleeps = [];
        $http = new RecordingClient(
            RecordingClient::json(429, self::fixture('rate_limit_429')),
            RecordingClient::json(200, Fixtures::raw('oauth_token')),
            RecordingClient::json(200, self::fixture('stk_query_success')),
        );
        $config = Harness::config();
        $daraja = \Daraja\Daraja::create($config, $http, null, null, null, new RetryPolicy(jitterRatio: 0.0), static function (int $ms) use (&$sleeps): void {
            $sleeps[] = $ms;
        });
        self::assertTrue($daraja->stk()->query(self::CHECKOUT_ID)->isSuccessful());
        self::assertSame([2000], $sleeps);
    }

    public function testRetryPolicyArithmetic(): void
    {
        $p = new RetryPolicy(maxRetries: 5, baseDelayMs: 1000, maxDelayMs: 5000, jitterRatio: 0.5);
        self::assertSame(1000, $p->delayMs(1));
        self::assertSame(2000, $p->delayMs(2));
        self::assertSame(4000, $p->delayMs(3));
        self::assertSame(5000, $p->delayMs(4), 'capped at the ceiling');
        self::assertSame(1500, $p->delayMs(1, null, 1.0), 'jitter only ever adds');
        self::assertSame(3000, $p->delayMs(1, 3), 'Retry-After wins when it is longer');
        self::assertSame(1000, $p->delayMs(1, 0));
        self::assertSame(0, RetryPolicy::none()->maxRetries);
    }

    public function testRetryPolicyRejectsNonsense(): void
    {
        $this->expectException(\Daraja\Exception\ConfigurationException::class);
        new RetryPolicy(baseDelayMs: 5000, maxDelayMs: 1000);
    }

    // ------------------------------------------------------------ the mock can produce each of these

    private function pushOn(MockWorld $w): string
    {
        return $w->daraja->stk()->push(new StkPushRequest(1, '0700000001', 'http://127.0.0.1:4151/cb', 'ORD-1', 'Order'))->checkoutRequestId;
    }

    public function testTheMockBuildsCheckoutIdsInTheObservedShape(): void
    {
        $w = new MockWorld();
        $id = $this->pushOn($w);
        // The harness clock is 09:30:45 UTC on 2026-01-15, which is 12:30:45 in Nairobi.
        self::assertSame('ws_CO_15012026123045254700000001', $id);
        self::assertSame('ws_CO_15012026123046254700000001', $this->pushOn($w), 'a second push in the same second still gets its own id');
    }

    public function testTheMocksSuccessCallbackHasTheObservedShape(): void
    {
        $w = new MockWorld();
        $id = $this->pushOn($w);
        $w->app->scenarios()->resolveStk($w->store->pendingStk()[0]->id, 'accept');
        $this->assertSame($id, $w->store->transactionByCheckoutId($id)?->checkoutRequestId);
        $w->outbound->enqueue(RecordingClient::json(200, '{}'));
        $w->dispatcher->tick();
        $sent = (string) $w->outbound->last()->getBody();

        $mine = self::decode($sent);
        $seen = self::decode(self::fixture('stk_callback_success'));
        $names = static function (mixed $d): array {
            $items = self::at($d, 'Body', 'stkCallback', 'CallbackMetadata', 'Item');
            self::assertIsArray($items);

            return array_column($items, 'Name');
        };
        self::assertSame($names($seen), $names($mine));
        self::assertSame(['Name' => 'Balance'], self::at($mine, 'Body', 'stkCallback', 'CallbackMetadata', 'Item', 2), 'Balance has a Name and no Value key');
        self::assertSame(self::at($seen, 'Body', 'stkCallback', 'ResultDesc'), self::at($mine, 'Body', 'stkCallback', 'ResultDesc'));

        $parsed = CallbackParser::parseStk($sent);
        self::assertTrue($parsed->isSuccessful());
        self::assertNull($parsed->metadata['Balance']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function failureCallbacks(): iterable
    {
        yield 'cancel' => ['cancel', 'stk_callback_cancelled_1032'];
        yield 'no response' => ['timeout', 'stk_callback_no_response_1037'];
    }

    #[DataProvider('failureCallbacks')]
    public function testTheMocksFailureCallbacksUseTheObservedWords(string $action, string $fixture): void
    {
        $w = new MockWorld();
        $this->pushOn($w);
        $w->app->scenarios()->resolveStk($w->store->pendingStk()[0]->id, $action);
        $w->outbound->enqueue(RecordingClient::json(200, '{}'));
        $w->dispatcher->tick();
        $mine = CallbackParser::parseStk((string) $w->outbound->last()->getBody());
        $seen = CallbackParser::parseStk(self::fixture($fixture));
        self::assertSame($seen->resultCode, $mine->resultCode);
        self::assertSame($seen->resultDesc, $mine->resultDesc);
    }

    public function testAnUnansweredPromptEndsAtTheObservedMoment(): void
    {
        $w = new MockWorld();
        $id = $this->pushOn($w);
        $w->clock->advance(ObservedTiming::NO_RESPONSE_CALLBACK - 1);
        $w->dispatcher->tick();
        self::assertTrue($w->daraja->stk()->query($id)->pending, 'still open one second before');
        $w->clock->advance(1);
        $w->outbound->enqueue(RecordingClient::json(200, '{}'));
        $w->dispatcher->tick();
        self::assertSame(1037, $w->daraja->stk()->query($id)->resultCode);
    }

    /** @return iterable<string, array{string, string}> */
    public static function pendingStyles(): iterable
    {
        yield 'empty' => ['empty', 'stk_query_pending_empty'];
        yield 'not_exist' => ['not_exist', 'stk_query_pending_not_exist'];
    }

    #[DataProvider('pendingStyles')]
    public function testTheMockAnswersAPendingQueryLikeTheSandboxDid(string $style, string $fixture): void
    {
        $w = new MockWorld(new MockConfig(queryPendingStyle: $style));
        $id = $this->pushOn($w);
        $response = $w->call('POST', '/mpesa/stkpushquery/v1/query', $this->queryBody($w, $id), $w->daraja->tokens->token());

        self::assertSame(500, $response->status);
        $mine = MockWorld::decode($response);
        $seen = self::decode(self::fixture($fixture));
        self::assertSame($id, $mine['requestId'], 'requestId is the CheckoutRequestID, as seen');
        self::assertSame(self::at($seen, 'errorCode'), $mine['errorCode']);
        self::assertSame(self::at($seen, 'errorMessage'), $mine['errorMessage']);
        self::assertTrue($w->daraja->stk()->query($id)->pending);
    }

    public function testTheMockCanStillUseTheOlderPendingWording(): void
    {
        $w = new MockWorld(new MockConfig(queryPendingStyle: 'processing'));
        $id = $this->pushOn($w);
        $mine = MockWorld::decode($w->call('POST', '/mpesa/stkpushquery/v1/query', $this->queryBody($w, $id), $w->daraja->tokens->token()));
        self::assertSame('The transaction is being processed', $mine['errorMessage']);
        self::assertTrue($w->daraja->stk()->query($id)->pending);
    }

    public function testTheMockRejectsAnUnknownPendingStyle(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new MockConfig(queryPendingStyle: 'chatty');
    }

    public function testTheMocksQuerySuccessHasStringCodes(): void
    {
        $w = new MockWorld();
        $id = $this->pushOn($w);
        $w->app->scenarios()->resolveStk($w->store->pendingStk()[0]->id, 'accept', false);
        $mine = MockWorld::decode($w->call('POST', '/mpesa/stkpushquery/v1/query', $this->queryBody($w, $id), $w->daraja->tokens->token()));
        $seen = self::decode(self::fixture('stk_query_success'));
        foreach (['ResponseCode', 'ResultCode', 'ResultDesc'] as $key) {
            self::assertSame(self::at($seen, $key), $mine[$key], $key);
        }
    }

    public function testTheMockCanAnswer429WithTheObservedFaultBody(): void
    {
        $w = new MockWorld();
        $id = $this->pushOn($w);
        $token = $w->daraja->tokens->token();
        $w->store->armRateLimit(2);

        $first = $w->call('POST', '/mpesa/stkpushquery/v1/query', $this->queryBody($w, $id), $token);
        self::assertSame(429, $first->status);
        self::assertSame(
            self::decode(self::fixture('rate_limit_429')),
            MockWorld::decode($first),
        );
        self::assertSame(429, $w->call('POST', '/mpesa/stkpushquery/v1/query', $this->queryBody($w, $id), $token)->status);
        self::assertSame(500, $w->call('POST', '/mpesa/stkpushquery/v1/query', $this->queryBody($w, $id), $token)->status, 'the third call is the pending answer again');
    }

    public function testTheClientRidesOutArmed429sAgainstTheMock(): void
    {
        $w = new MockWorld();
        $id = $this->pushOn($w);
        $sleeps = [];
        $daraja = \Daraja\Daraja::create(MockWorld::darajaConfig($w->config), $w->http(), null, null, $w->clock, new RetryPolicy(jitterRatio: 0.0), static function (int $ms) use (&$sleeps): void {
            $sleeps[] = $ms;
        });
        $w->store->armRateLimit(2);
        $result = $daraja->stk()->query($id);
        self::assertTrue($result->pending);
        self::assertSame([2000, 4000], $sleeps);
    }

    /** @return array<string, mixed> */
    private function queryBody(MockWorld $w, string $checkoutId): array
    {
        $timestamp = '20260115123045';

        return [
            'BusinessShortCode' => 174379,
            'Password' => \Daraja\Stk\StkPassword::generate('174379', $w->config->passKey, $timestamp),
            'Timestamp' => $timestamp,
            'CheckoutRequestID' => $checkoutId,
        ];
    }
}
