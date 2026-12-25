<?php
/**
 * Class WC_Payments_Remote_Note_Service_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\Exceptions\Rest_Request_Exception;

/**
 * Class WC_Payments_Remote_Note_Service tests.
 */
class WC_Payments_Remote_Note_Service_Test extends WCPAY_UnitTestCase {

	/**
	 * Instance of WC_Payments_Remote_Note_Service under test.
	 *
	 * @var WC_Payments_Remote_Note_Service
	 */
	private $note_service;

	/**
	 * Mock of the data store.
	 *
	 * @var object
	 */
	private $mock_data_store;

	public function set_up() {
		parent::set_up();

		$this->mock_data_store = $this->getMockBuilder( WC_Data_Store::class )
			->disableOriginalConstructor()
			->setMethods( [ 'get_notes_with_name', 'create' ] )
			->getMock();
		$this->note_service    = new WC_Payments_Remote_Note_Service( $this->mock_data_store );
	}

	public function test_puts_simple_note() {
		$note_data = [
			'title'   => 'test',
			'content' => 'hello_world',
		];

		$this->mock_data_store
			->expects( $this->once() )
			->method( 'get_notes_with_name' )
			->willReturn( [] );

		$this->mock_data_store
			->expects( $this->once() )
			->method( 'create' )
			->with(
				$this->callback(
					function ( $note ) use ( $note_data ) {
						return $note->get_name() === 'wc-payments-remote-notes-4cb476ca6ef0efd3ab9cf8d7e76d5083'
							&& $note->get_title() === $note_data['title']
							&& $note->get_content() === $note_data['content'];
					}
				)
			);

		$result = $this->note_service->put_note( $note_data );

		$this->assertTrue( $result );
	}

	public function test_puts_note_with_name_and_actions() {
		$note_data = [
			'name'    => 'test_name',
			'title'   => 'test',
			'content' => 'hello_world',
			'actions' => [
				[
					'label'   => 'Settings',
					'status'  => 'unactioned',
					'url'     => 'wcpay_settings',
					'primary' => true,
				],
			],
		];

		$this->mock_data_store
			->expects( $this->once() )
			->method( 'get_notes_with_name' )
			->willReturn( [] );

		$this->mock_data_store
			->expects( $this->once() )
			->method( 'create' )
			->with(
				$this->callback(
					function ( $note ) use ( $note_data ) {
						$actions = $note->get_actions();
						return $note->get_name() === 'wc-payments-remote-notes-' . $note_data['name']
							&& $note->get_title() === $note_data['title']
							&& $note->get_content() === $note_data['content']
							&& 1 === count( $actions )
							&& admin_url( 'admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments' ) === $actions[0]->query;
					}
				)
			);

		$result = $this->note_service->put_note( $note_data );

		$this->assertTrue( $result );
	}

	public function test_puts_note_stores_classic_settings_url_when_settings_screen_enabled() {
		if ( ! function_exists( 'wp_register_entity_fields' ) ) {
			$this->markTestSkipped( 'Requires WordPress Entity Fields API.' );
		}

		require_once WCPAY_ABSPATH . 'tests/fixtures/settings-screen/settings-screen-stub.php';
		$feature_filter = static fn( array $features ) => array_merge( $features, [ 'experimental-admin-screens' ] );
		add_filter( 'woocommerce_admin_features', $feature_filter, PHP_INT_MAX );

		$created_note = null;
		$this->mock_data_store->method( 'get_notes_with_name' )->willReturn( [] );
		$this->mock_data_store
			->expects( $this->once() )
			->method( 'create' )
			->willReturnCallback(
				static function ( $note ) use ( &$created_note ) {
					$created_note = $note;
				}
			);

		try {
			set_current_screen( 'front' );
			$this->note_service->put_note(
				[
					'name'    => 'test_name',
					'title'   => 'test',
					'content' => 'hello_world',
					'actions' => [
						[
							'label' => 'Settings',
							'url'   => 'wcpay_settings',
						],
					],
				]
			);
		} finally {
			remove_filter( 'woocommerce_admin_features', $feature_filter, PHP_INT_MAX );
		}

		$this->assertNotNull( $created_note );
		$this->assertSame(
			admin_url( 'admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments' ),
			$created_note->get_actions()[0]->query
		);
	}

	/**
	 * @dataProvider provider_allowed_external_urls
	 */
	public function test_puts_note_with_allowed_external_action_url( string $url, string $expected_url ) {
		$this->mock_data_store
			->method( 'get_notes_with_name' )
			->willReturn( [] );

		$created_note = null;
		$this->mock_data_store
			->expects( $this->once() )
			->method( 'create' )
			->willReturnCallback(
				function ( $note ) use ( &$created_note ) {
					$created_note = $note;
				}
			);

		$result = $this->note_service->put_note( $this->get_note_data_with_action_url( $url ) );

		$this->assertTrue( $result );
		$this->assertSame( $expected_url, $created_note->get_actions()[0]->query );
	}

	public function provider_allowed_external_urls(): array {
		return [
			'woo.com'                  => [ 'https://woo.com/security', 'https://woo.com/security' ],
			'woocommerce.com'          => [ 'https://woocommerce.com/posts/security-update/', 'https://woocommerce.com/posts/security-update/' ],
			'wordpress.com'            => [ 'https://wordpress.com', 'https://wordpress.com' ],
			'subdomain'                => [ 'https://developer.woocommerce.com/2026/12/09/security/?utm_source=wcpay#details', 'https://developer.woocommerce.com/2026/12/09/security/?utm_source=wcpay#details' ],
			'nested subdomain'         => [ 'https://a.b.woocommerce.com/path', 'https://a.b.woocommerce.com/path' ],
			'public-api.wordpress.com' => [ 'https://public-api.wordpress.com/wpcom/v2/unsubscribe', 'https://public-api.wordpress.com/wpcom/v2/unsubscribe' ],
			'uppercase host'           => [ 'https://WooCommerce.COM/security', 'https://WooCommerce.COM/security' ],
			'uppercase scheme'         => [ 'HTTPS://woocommerce.com/security', 'https://woocommerce.com/security' ],
			'percent-encoded query'    => [ 'https://woocommerce.com/p?x=%41&y=caf%C3%A9', 'https://woocommerce.com/p?x=%41&y=caf%C3%A9' ],
			'array query'              => [ 'https://woocommerce.com/?a[]=1', 'https://woocommerce.com/?a%5B%5D=1' ],
			'space in query'           => [ 'https://woocommerce.com/search?q=a b', 'https://woocommerce.com/search?q=a%20b' ],
			'trailing newline'         => [ "https://woocommerce.com/security\n", 'https://woocommerce.com/security' ],
			'backslash in host'        => [ 'https://evil.com\\.woocommerce.com/', 'https://evil.com.woocommerce.com/' ],
		];
	}

	/**
	 * @dataProvider provider_disallowed_external_urls
	 */
	public function test_throws_on_disallowed_external_action_url( $url ) {
		$this->mock_data_store
			->expects( $this->never() )
			->method( 'create' );

		$this->expectException( Rest_Request_Exception::class );
		$this->note_service->put_note( $this->get_note_data_with_action_url( $url ) );
	}

	public function provider_disallowed_external_urls(): array {
		return [
			'not allowed domain'                 => [ 'https://example.com/security' ],
			'http scheme'                        => [ 'http://woocommerce.com/security' ],
			'protocol-relative'                  => [ '//woocommerce.com/security' ],
			'missing scheme'                     => [ 'woocommerce.com/security' ],
			'javascript scheme'                  => [ 'javascript:alert(1)//woocommerce.com' ],
			'domain as prefix'                   => [ 'https://woocommerce.com.example.com/security' ],
			'wordpress.com subdomain'            => [ 'https://example.wordpress.com/security' ],
			'public-api.wordpress.com subdomain' => [ 'https://a.public-api.wordpress.com/' ],
			'domain as suffix of name'           => [ 'https://evilwoocommerce.com/security' ],
			'domain in path'                     => [ 'https://example.com/woocommerce.com' ],
			'domain in user info'                => [ 'https://woocommerce.com@example.com/security' ],
			'credentials'                        => [ 'https://user:pass@woocommerce.com/security' ],
			'username only'                      => [ 'https://user@woocommerce.com/security' ],
			'backslash before user info'         => [ 'https://evil.com\\@woocommerce.com/security' ],
			'trailing dot host'                  => [ 'https://woocommerce.com./security' ],
			'percent in host'                    => [ 'https://evil.com%2f.woocommerce.com/' ],
			'pipe in host'                       => [ 'https://evil.com|.woocommerce.com/' ],
			'relative admin path'                => [ 'admin.php?page=wc-settings' ],
			'empty'                              => [ '' ],
			'not a string'                       => [ [ 'https://woocommerce.com' ] ],
		];
	}

	public function test_does_not_put_duplicate_notes() {
		$note_data = [
			'title'   => 'test',
			'content' => 'hello_world',
		];

		$this->mock_data_store
			->expects( $this->once() )
			->method( 'get_notes_with_name' )
			->willReturn( [ 'not_empty' ] );

		$this->mock_data_store
			->expects( $this->never() )
			->method( 'create' );

		$result = $this->note_service->put_note( $note_data );

		$this->assertFalse( $result );
	}

	public function test_throws_on_malformed_data() {
		$note_data = [
			'title' => 'test',
		];

		$this->mock_data_store
			->expects( $this->never() )
			->method( 'get_notes_with_name' );

		$this->mock_data_store
			->expects( $this->never() )
			->method( 'create' );

		$this->expectException( Rest_Request_Exception::class );
		$this->note_service->put_note( $note_data );
	}

	public function test_delete_notes() {
		global $wpdb;

		$real_data_store = WC_Data_Store::load( 'admin-note' );
		$note_service    = new WC_Payments_Remote_Note_Service( $real_data_store );

		$note_data = [
			'title'   => 'test',
			'content' => 'hello_world',
		];

		$note_service->put_note( $note_data );

		$notes_before = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}wc_admin_notes WHERE name LIKE %s",
				'wc-payments-remote-notes-%'
			)
		);
		$this->assertEquals( 1, $notes_before );

		$note_service->delete_notes();

		$notes_after = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}wc_admin_notes WHERE name LIKE %s",
				'wc-payments-remote-notes-%'
			)
		);
		$this->assertEquals( 0, $notes_after );
	}

	private function get_note_data_with_action_url( $url ): array {
		return [
			'name'    => 'test_name',
			'title'   => 'test',
			'content' => 'hello_world',
			'actions' => [
				[
					'label' => 'Read more',
					'url'   => $url,
				],
			],
		];
	}
}
