# Testing conventions and patterns

WooPayments-specific conventions for PHPUnit and Jest tests. For suite overviews and runner setup, see [tests/README.md](../../tests/README.md), [docs/test-matrix.md](../test-matrix.md), and the [E2E skill](../../.agents/skills/e2e-testing/SKILL.md).

## Shared test rules

- **Constants on arrange/act, literals on assert:** When a value has a named constant (such as `WCPay\Constants\Currency_Code` or status/enum constants), use the constant for incidental values in arrange/act (fixtures, mock return values, setup, inputs passed in their own statements). Use plain literals for anything that is the point of an assertion: expected values, mock `->with()` payloads, and even an act-input nested inside an `assert*()` wrapper. Reusing the SUT's own constant on both sides couples the test to a drifted constant. Exceptions where literals are the point: array keys, case-sensitive/invalid sentinels (such as lowercase Stripe codes), or tests of the constant/formatting logic itself. Quick guard: a constant should not appear inside an `assert*()` call.
- **Focused assertions over snapshots and duplicated blocks:** Legacy JS suites contain full-page `.snap` files and copy-pasted test blocks; do not imitate them in new or edited tests. Assert the observable outcome (roles, text, links, states, props passed to children) and parametrize repeated cases with `test.each` (JS) or `@dataProvider` (PHP). Reserve snapshots for small, deliberate data or markup contracts where the full shape is the point. When replacing snapshots, confirm the new assertions fail when the target behavior is mutated.
- **PHPCS suppressions in tests:** Always name the specific sniff. Never add bare `phpcs:ignore`, `phpcs:disable`, or `@codingStandardsIgnore*` comments. Check `phpcs.xml.dist` before adding an inline ignore, as `tests/` is already excluded from several sniffs.

## PHP unit tests

- **Base class:** Extend `WCPAY_UnitTestCase` (`tests/WCPAY_UnitTestCase.php`), not `WP_UnitTestCase`. It blocks all external HTTP requests (returning 503 by default), mocks geolocation from `tests/unit/test-data/ip-geolocation.json`, provides `mock_wcpay_request()`, and exposes gateway-map reflection helpers.
- **Lifecycle methods:** Use `set_up()` and `tear_down()` (snake_case), always calling `parent::set_up()` first and `parent::tear_down()` last.
- **State cleanup:** Restore any modified global state, gateway maps, options, WC session, and call `wcpay_get_test_container()->reset_all_replacements()` in `tear_down()` when replacing DI services via `wcpay_get_test_container()->replace( Service::class, $mock )`.
- **Mocking server requests:** Always use `mock_wcpay_request()` rather than mocking the API client directly for Request-based code:

```php
$payment_intent = WC_Helper_Intention::create_intention( [
    'status'   => Intent_Status::PROCESSING,
    'metadata' => [ 'order_id' => (string) $order->get_id() ],
] );

$this->mock_wcpay_request(
    Get_Intention::class, // Request class to mock
    1,                    // Expected call count
    'pi_mock',            // Constructor ID (optional)
    $payment_intent       // Response (optional)
);
```

Signature: `mock_wcpay_request( string $request_class, int $total_api_calls = 1, $request_class_constructor_id = null, $response = null, $api_client_mock = null, $http_mock = null, bool $force_request_mock = false ): Request|MockObject`.

- **Test helpers (`tests/unit/helpers/`):** Prefer helpers over manual object setup:
  - `WC_Helper_Order::create_order( $customer_id, $total, $product )`
  - `WC_Helper_Intention::create_intention()`, `create_charge()`, `create_setup_intention()`
  - `WC_Helper_Product::create_simple_product()`
  - `WC_Helper_Subscription`, `WC_Helper_Token` (`create_token`, `create_amazon_pay_token`, `create_link_token`)
  - `WC_Helper_Persistent_Object_Cache` (for simulating shared object-cache races)
- **Captured payment fixtures:** Realistic Stripe response fixtures with fee breakdowns live in `tests/fixtures/captured-payments/`.

## JavaScript unit tests

- **Location & config:** Co-located in `client/<area>/__tests__/*.test.tsx`, configured in `tests/js/jest.config.js` (`@wordpress/jest-preset-default`). Module alias `wcpay` maps to `client/`.
- **API mocking with MSW:** MSW is configured globally in `tests/js/jest-msw-setup.js`. Override handlers per test via `jest-utils/msw-server`:

```tsx
import { http, HttpResponse } from 'msw';
import { server } from 'jest-utils/msw-server';

beforeEach( () => {
    server.use(
        http.get( '/wc/v3/payments/settings', () =>
            HttpResponse.json( { enabled: true } )
        )
    );
} );
```

- **Vanilla JS (non-React) storefront tests** (such as `includes/multi-currency/client/async-renderer/`): Use plain Jest without React Testing Library or MSW. Mock `global.fetch` and `global.jQuery` directly inside `beforeEach`/`afterEach` (never at `describe` level, so state cleans up even when an assertion fails mid-test), reset DOM with `document.body.textContent = ''`, and instantiate the class under test fresh per test.
