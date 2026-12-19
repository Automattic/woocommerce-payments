<?php
/**
 * Class TranslationsLoaderTest
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Tests\Internal\PluginManagement;

use PHPUnit\Framework\MockObject\MockObject;
use WCPAY_UnitTestCase;
use WCPay\Internal\Logger;
use WCPay\Internal\PluginManagement\TranslationsLoader;
use WCPay\Internal\Proxy\HooksProxy;

/**
 * Tests for the TranslationsLoader class.
 */
class TranslationsLoaderTest extends WCPAY_UnitTestCase {

	/**
	 * @var Logger|MockObject
	 */
	private $mock_logger;

	/**
	 * @var TranslationsLoader
	 */
	private $sut;

	/**
	 * Body the stubbed translations endpoint answers with.
	 *
	 * @var string
	 */
	private $response_body = '';

	public function set_up() {
		parent::set_up();
		$this->mock_logger = $this->createMock( Logger::class );
		$this->sut         = new TranslationsLoader( $this->mock_logger, $this->createMock( HooksProxy::class ) );

		add_filter( 'get_available_languages', [ $this, 'available_languages' ] );
		add_filter( 'pre_http_request', [ $this, 'translations_response' ], 10, 3 );
	}

	public function tear_down() {
		remove_filter( 'get_available_languages', [ $this, 'available_languages' ] );
		remove_filter( 'pre_http_request', [ $this, 'translations_response' ], 10 );
		parent::tear_down();
	}

	public function available_languages(): array {
		return [ 'nl_NL' ];
	}

	public function translations_response( $preempt, $args, $url ) {
		if ( false === strpos( $url, 'translate.wordpress.com/api/translations-updates' ) ) {
			return $preempt;
		}
		return [
			'headers'  => [],
			'body'     => $this->response_body,
			'response' => [
				'code'    => 200,
				'message' => 'OK',
			],
			'cookies'  => [],
		];
	}

	/**
	 * @dataProvider provider_bodies_that_are_not_a_json_object
	 */
	public function test_load_wcpay_translations_keeps_transient_when_body_is_not_a_json_object( string $body ) {
		$this->response_body = $body;
		$transient           = (object) [ 'translations' => [ [ 'slug' => 'other-plugin' ] ] ];

		$this->mock_logger
			->expects( $this->once() )
			->method( 'error' )
			->with( $this->stringContains( 'Unexpected response body.' ) );

		$result = $this->sut->load_wcpay_translations( $transient );

		$this->assertSame( $transient, $result );
		$this->assertSame( [ [ 'slug' => 'other-plugin' ] ], $result->translations );
	}

	public function provider_bodies_that_are_not_a_json_object(): array {
		return [
			'HTML page'  => [ '<html><body>Bad gateway</body></html>' ],
			'empty body' => [ '' ],
			'JSON true'  => [ 'true' ],
		];
	}

	public function test_load_wcpay_translations_keeps_transient_when_language_pack_is_not_an_array() {
		// Valid JSON of an unexpected shape: reading 'wp_locale' from the string "x" is a TypeError on PHP 8.
		$this->response_body = wp_json_encode( [ 'data' => [ 'woocommerce-payments' => [ 'x' ] ] ] );
		$transient           = (object) [ 'translations' => [ [ 'slug' => 'other-plugin' ] ] ];

		$this->mock_logger
			->expects( $this->once() )
			->method( 'error' )
			->with( $this->stringContains( 'Error with loading WooPayments translations' ) );

		$result = $this->sut->load_wcpay_translations( $transient );

		$this->assertSame( $transient, $result );
		$this->assertSame( [ [ 'slug' => 'other-plugin' ] ], $result->translations );
	}

	public function test_get_translations_update_data_returns_no_translations_when_plugin_is_missing_from_response() {
		$this->response_body = wp_json_encode( [ 'data' => [] ] );

		$this->assertSame( [], $this->sut->get_translations_update_data() );
	}
}
