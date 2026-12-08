import $ from 'jquery';
import showErrorCheckout from '../show-error-checkout';

describe( 'showErrorCheckout', () => {
	const originalJQuery = global.jQuery;

	beforeEach( () => {
		global.jQuery = $;
		$.scroll_to_notices = jest.fn();
		document.body.innerHTML = '<form class="checkout"></form>';
	} );

	afterEach( () => {
		global.jQuery = originalJQuery;
		delete $.scroll_to_notices;
		document.body.innerHTML = '';
	} );

	test( 'preserves WooCommerce notice markup', () => {
		showErrorCheckout(
			'<ul class="woocommerce-error" role="alert"><li><a href="https://example.com/help">Payment failed</a></li></ul>',
			false,
			false
		);

		const notice = document.querySelector( '.woocommerce-error' );

		expect( notice.tagName ).toBe( 'UL' );
		expect( notice.getAttribute( 'role' ) ).toBe( 'alert' );
		expect( notice.querySelector( 'a' ).href ).toBe(
			'https://example.com/help'
		);
	} );

	test( 'shows the notice when an earlier checkout notice has its own notices wrapper', () => {
		document.body.innerHTML =
			'<div class="woocommerce-notices-wrapper"></div>' +
			'<form class="checkout">' +
			'<div class="woocommerce-NoticeGroup woocommerce-NoticeGroup-checkout">' +
			'<div class="woocommerce-notices-wrapper">' +
			'<ul class="woocommerce-error"><li>Billing First name is a required field.</li></ul>' +
			'</div>' +
			'</div>' +
			'</form>';

		showErrorCheckout( 'Your card number is incomplete.', false, false );

		const notices = document.querySelectorAll( '.woocommerce-error' );
		expect( notices ).toHaveLength( 1 );
		expect( notices[ 0 ].textContent ).toBe(
			'Your card number is incomplete.'
		);
		expect( notices[ 0 ].closest( 'form.checkout' ).firstChild ).toBe(
			notices[ 0 ].closest( '.woocommerce-NoticeGroup-checkout' )
		);
	} );

	test.each( [ 'woocommerce-error', 'woocommerce-message' ] )(
		'shows the notice when an earlier .%s has its own notices wrapper',
		( noticeClass ) => {
			document.body.innerHTML =
				'<form class="checkout">' +
				`<div class="${ noticeClass }">` +
				'<div class="woocommerce-notices-wrapper"></div>' +
				'</div>' +
				'</form>';

			showErrorCheckout(
				'Your card number is incomplete.',
				false,
				false
			);

			const notices = document.querySelectorAll( '.woocommerce-error' );
			expect( notices ).toHaveLength( 1 );
			expect( notices[ 0 ].textContent ).toBe(
				'Your card number is incomplete.'
			);
			expect(
				document.querySelector( '.woocommerce-message' )
			).toBeNull();
		}
	);

	test( 'shows the notice when an earlier notice is itself a notices wrapper', () => {
		document.body.innerHTML =
			'<form class="checkout">' +
			'<div class="woocommerce-notices-wrapper woocommerce-message">Order updated.</div>' +
			'</form>';

		showErrorCheckout( 'Your card number is incomplete.', false, false );

		const notices = document.querySelectorAll( '.woocommerce-error' );
		expect( notices ).toHaveLength( 1 );
		expect( notices[ 0 ].textContent ).toBe(
			'Your card number is incomplete.'
		);
		expect( document.querySelector( '.woocommerce-message' ) ).toBeNull();
	} );

	test( 'with isFirst, skips an earlier notices wrapper inside an old notice', () => {
		document.body.innerHTML =
			'<div class="woocommerce-NoticeGroup woocommerce-NoticeGroup-checkout">' +
			'<div class="woocommerce-notices-wrapper">' +
			'<ul class="woocommerce-error"><li>Billing First name is a required field.</li></ul>' +
			'</div>' +
			'</div>' +
			'<div class="woocommerce-notices-wrapper" id="page-notices"></div>' +
			'<form class="checkout"></form>';

		showErrorCheckout( 'Your card number is incomplete.', true, false );

		const notices = document.querySelectorAll( '.woocommerce-error' );
		expect( notices ).toHaveLength( 1 );
		expect( notices[ 0 ].closest( '#page-notices' ) ).not.toBeNull();
	} );

	test( 'shows the notice when the earlier checkout notice group is itself a notices wrapper', () => {
		document.body.innerHTML =
			'<div class="woocommerce-notices-wrapper"></div>' +
			'<form class="checkout">' +
			'<div class="woocommerce-notices-wrapper woocommerce-NoticeGroup woocommerce-NoticeGroup-checkout">' +
			'<ul class="woocommerce-error" role="alert"><li>Billing First name is a required field.</li></ul>' +
			'</div>' +
			'</form>';

		showErrorCheckout( 'Your card number is incomplete.', false, false );

		const notices = document.querySelectorAll( '.woocommerce-error' );
		expect( notices ).toHaveLength( 1 );
		expect( notices[ 0 ].textContent ).toBe(
			'Your card number is incomplete.'
		);
		expect( notices[ 0 ].closest( 'form.checkout' ) ).not.toBeNull();
	} );

	test( 'keeps the notice out of the update_order_review notice group', () => {
		document.body.innerHTML =
			'<div class="woocommerce-notices-wrapper"></div>' +
			'<form class="checkout">' +
			'<div class="woocommerce-notices-wrapper woocommerce-NoticeGroup woocommerce-NoticeGroup-updateOrderReview">' +
			'<ul class="woocommerce-error" role="alert"><li>Sorry, we do not ship to this postcode.</li></ul>' +
			'</div>' +
			'</form>';

		showErrorCheckout( 'Your card number is incomplete.', false, false );
		// WooCommerce removes this group on the next successful order review refresh.
		$( '.woocommerce-NoticeGroup-updateOrderReview' ).remove();

		const notices = document.querySelectorAll( '.woocommerce-error' );
		expect( notices ).toHaveLength( 1 );
		expect( notices[ 0 ].textContent ).toBe(
			'Your card number is incomplete.'
		);
		expect( notices[ 0 ].closest( 'form.checkout' ) ).not.toBeNull();
	} );

	test( 'leaves the page untouched when every container sits inside a notice', () => {
		document.body.innerHTML =
			'<div class="woocommerce-error">' +
			'<div class="woocommerce-notices-wrapper"></div>' +
			'<form class="checkout"><p>Billing details</p></form>' +
			'</div>';
		const markupBefore = document.body.innerHTML;

		showErrorCheckout( 'Your card number is incomplete.', false, false );

		expect( document.body.innerHTML ).toBe( markupBefore );
		expect( $.scroll_to_notices ).not.toHaveBeenCalled();
	} );

	test( 'removes executable content from error messages', () => {
		showErrorCheckout(
			'<img src="x" onerror="window.attack()"><a href="javascript:window.attack()">Help</a><script>window.attack()</script>',
			false,
			false
		);

		const notice = document.querySelector( '.woocommerce-error' );

		expect( notice.querySelector( 'img' ).hasAttribute( 'onerror' ) ).toBe(
			false
		);
		expect( notice.querySelector( 'a' ).hasAttribute( 'href' ) ).toBe(
			false
		);
		expect( notice.querySelector( 'script' ) ).toBeNull();
	} );
} );
