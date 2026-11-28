<?php

declare(strict_types=1);

namespace Daraja\Stk;

use Daraja\Config\DarajaConfig;
use Daraja\Exception\ApiException;
use Daraja\Exception\ConfigurationException;
use Daraja\Exception\ValidationException;
use Daraja\Http\ApiClient;
use Daraja\Support\Clock;

/** Lipa na M-Pesa Online (STK Push): initiate and query. */
final readonly class StkService
{
    public const PUSH_PATH = '/mpesa/stkpush/v1/processrequest';
    public const QUERY_PATH = '/mpesa/stkpushquery/v1/query';

    /**
     * The error code the STK query answered with, as HTTP 500, while a payment was still processing.
     *
     * Observed through the project's M-Pesa gateway against Safaricom's sandbox on 2026-11-28, not an official
     * promise. The message was either empty or "The transaction does not Exist". Safaricom's own documentation gives
     * the same code other meanings (a wrong merchant or credentials, "Unable to lock subscriber"), so the code alone
     * is not read as "pending": see {@see self::isStillProcessing()}.
     */
    public const PENDING_ERROR_CODE = '500.001.1001';

    /**
     * Messages that go with {@see self::PENDING_ERROR_CODE} when the payment is still being processed, compared
     * case-insensitively and ignoring a final full stop. The first two were seen in the sandbox on 2026-11-28; the
     * third is the wording older developer reports use and the mock can still produce.
     */
    public const PENDING_ERROR_MESSAGES = ['', 'the transaction does not exist', 'the transaction is being processed'];

    public function __construct(
        private DarajaConfig $config,
        private ApiClient $api,
        private Clock $clock,
    ) {
    }

    public function push(StkPushRequest $request): StkPushResponse
    {
        if (mb_strlen($request->accountReference) > $this->config->accountReferenceMaxLength) {
            throw new ValidationException(\sprintf('Account reference is longer than %d characters.', $this->config->accountReferenceMaxLength));
        }
        if (mb_strlen($request->transactionDesc) > $this->config->transactionDescMaxLength) {
            throw new ValidationException(\sprintf('Transaction description is longer than %d characters.', $this->config->transactionDescMaxLength));
        }
        if ($this->config->isProduction() && preg_match('#^https://#i', $request->callbackUrl) !== 1) {
            throw new ValidationException('Production callback URLs must use https.');
        }

        $timestamp = StkPassword::timestamp($this->clock->now());
        $response = $this->api->post(self::PUSH_PATH, [
            'BusinessShortCode' => (int) $this->config->shortCode,
            'Password' => StkPassword::generate($this->config->shortCode, $this->requirePassKey(), $timestamp),
            'Timestamp' => $timestamp,
            'TransactionType' => $request->type->value,
            'Amount' => $request->amount,
            'PartyA' => (int) $request->phoneNumber->value,
            'PartyB' => (int) ($request->partyB ?? $this->config->shortCode),
            'PhoneNumber' => (int) $request->phoneNumber->value,
            'CallBackURL' => $request->callbackUrl,
            'AccountReference' => $request->accountReference,
            'TransactionDesc' => $request->transactionDesc,
        ]);
        ApiClient::assertAccepted($response);

        return new StkPushResponse(
            merchantRequestId: $response->string('MerchantRequestID'),
            checkoutRequestId: $response->string('CheckoutRequestID'),
            responseCode: $response->string('ResponseCode'),
            responseDescription: $response->looseString('ResponseDescription'),
            customerMessage: $response->looseString('CustomerMessage'),
        );
    }

    public function query(string $checkoutRequestId): StkQueryResult
    {
        if ($checkoutRequestId === '' || preg_match('/^[\w\-]{1,100}$/', $checkoutRequestId) !== 1) {
            throw new ValidationException('CheckoutRequestID looks malformed.');
        }

        $timestamp = StkPassword::timestamp($this->clock->now());
        try {
            $response = $this->api->post(self::QUERY_PATH, [
                'BusinessShortCode' => (int) $this->config->shortCode,
                'Password' => StkPassword::generate($this->config->shortCode, $this->requirePassKey(), $timestamp),
                'Timestamp' => $timestamp,
                'CheckoutRequestID' => $checkoutRequestId,
            ], safeToRepeat: true);
        } catch (ApiException $e) {
            if (self::isStillProcessing($e)) {
                return new StkQueryResult($checkoutRequestId, pending: true);
            }
            throw $e;
        }

        // ResponseCode and ResultCode are strings ("0") here but ResultCode is an integer in the callback; Payload::int accepts both.
        return new StkQueryResult(
            checkoutRequestId: $response->optionalString('CheckoutRequestID') ?? $checkoutRequestId,
            pending: false,
            resultCode: $response->int('ResultCode'),
            resultDesc: $response->looseString('ResultDesc'),
            merchantRequestId: $response->optionalString('MerchantRequestID'),
        );
    }

    /**
     * HTTP 500 with {@see self::PENDING_ERROR_CODE} and one of the known messages means "no final answer yet".
     * It is not a failure and it is not proof of payment. Keep asking until a result arrives, a callback comes,
     * or your own deadline passes. The same code with any other message, or with another status, is raised as an error.
     */
    public static function isStillProcessing(ApiException $e): bool
    {
        if ($e->httpStatus !== 500 || $e->errorCode !== self::PENDING_ERROR_CODE) {
            return false;
        }

        return \in_array(strtolower(rtrim(trim($e->errorMessage), '.')), self::PENDING_ERROR_MESSAGES, true);
    }

    private function requirePassKey(): string
    {
        if ($this->config->passKey === '') {
            throw new ConfigurationException('A passkey is required for STK Push. Set DarajaConfig::$passKey.');
        }

        return $this->config->passKey;
    }
}
