# `Request_Account_Capability` request class

[ℹ️ This document is a part of __WooCommerce Payments Server Requests__](../README.md)

## Description

The `WCPay\Core\Server\Request\Request_Account_Capability` class is used to construct the request for requesting a Stripe capability (e.g. `card_payments`) on the connected account. The response contains the resulting capability `status`.

## Parameters

| Parameter       | Setter                                      | Immutable | Required | Default value |
|-----------------|---------------------------------------------|:---------:|:--------:|:-------------:|
| `capability_id` | `set_capability_id( string $capability_id )` |     -     |   Yes    |       -       |
| `requested`     | `set_requested( bool $requested )`          |     -     |   Yes    |       -       |
| `source`        | `set_source( string $source )`              |     -     |    No    |       -       |

`requested` is sent as a JSON boolean (`true`/`false`), unlike most requests, whose `true` becomes the string `'true'`; the class lists it in `JSON_BOOLEAN_PARAMS`.

`source` marks requests that the plugin sends on its own (e.g. `background_request`), so the server can tell them from merchant-initiated ones.

## Filter

- Name: `wcpay_request_account_capability`
- Arguments: None.

## Example:

```php
$request = Request_Account_Capability::create();
$request->set_capability_id( 'card_payments' );
$request->set_requested( true );
$request->set_source( 'background_request' );
$response = $request->send();
$status   = $response['status'] ?? null;
```
