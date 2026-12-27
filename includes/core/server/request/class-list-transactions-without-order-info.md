# `List_Transactions_Without_Order_Info` request class

[ℹ️ This document is a part of __WooCommerce Payments Server Requests__](../README.md)

## Description

The `WCPay\Core\Server\Request\List_Transactions_Without_Order_Info` class lists transactions as the platform returns them. It takes the same parameters as [`List_Transactions`](class-list-transactions.md), but its response has no `order` or `payment_intent_id` keys: it skips the local order lookup, which on posts storage reads the charge ID of every order. Each row still carries the platform's `order_id` and `charge_id`.

## Filter

- Name: `wcpay_list_transactions_without_order_info_request`
- Arguments: none.

## Example

```php
$request = List_Transactions_Without_Order_Info::create();
$request->set_page( 1 );
$request->set_page_size( 20 );
$request->set_sort_by( 'date' );
$request->set_sort_direction( 'asc' );
$request->set_filters( [ 'source_is' => 'amazon_pay' ] );
$transactions = $request->send();
```
