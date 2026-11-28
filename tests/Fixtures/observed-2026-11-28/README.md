# Observed through the gateway, 2026-11-28

These files are the response and callback shapes seen on 2026-11-28 when the project's M-Pesa gateway
([mpesa-gateway](https://github.com/Victor-Wambua/mpesa-gateway)) sent real STK prompts to real phones through
Safaricom's **sandbox**, and read back what the sandbox answered.

What they are, honestly:

- **Reconstructed, not raw captures.** Field names, value types, status codes and description strings are as observed.
  Every id, phone number, receipt and timestamp is made up, so nothing here identifies a person or a payment.
- **Seen through the gateway**, not by daraja-php. This library has never been run against the real sandbox.
- **A small sample, not an official contract.** Two payments of KES 1 were completed with a PIN on the owner's own numbers; the
  other prompts were cancelled or left unanswered. Safaricom can answer differently tomorrow, and other result codes were not seen.
- Whether approving a sandbox payment debits a real wallet was not checked.

| File | What was seen |
| --- | --- |
| `stk_push_accepted.json` | The push answer: `ResponseCode "0"`, `ResponseDescription "Success. Request accepted for processing"`, and a `CheckoutRequestID` of the form `ws_CO_<ddMMyyyyHHmmss><msisdn>`. |
| `stk_callback_success.json` | Result 0 after 9 to 11 seconds. The `Balance` item carries a `Name` and **no `Value` key**. |
| `stk_callback_cancelled_1032.json` | Result 1032, `"Request Cancelled by user."`, after about 8 to 16 seconds. |
| `stk_callback_no_response_1037.json` | Result 1037, `"No response from user."`, after about 26 seconds (the prompt lasts about 25). |
| `stk_query_pending_empty.json` | While the payment was still processing: HTTP 500, `500.001.1001`, an **empty** `errorMessage`. |
| `stk_query_pending_not_exist.json` | The same, with `"The transaction does not Exist"`. |
| `stk_query_success.json` | After completion: HTTP 200, `ResponseCode` and `ResultCode` as **strings**. |
| `rate_limit_429.json` | HTTP 429 under load, with an Apigee `fault` body instead of `errorCode`. |

Safaricom's documentation gives `500.001.1001` other meanings (wrong merchant or credentials, "Unable to lock
subscriber, a transaction is already in process"), so the library treats it as "still processing" only with HTTP 500
and one of the known messages. See `StkService::isStillProcessing()`.
