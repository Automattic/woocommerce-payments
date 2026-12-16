import $ from 'jquery';
import showErrorCheckout from '../show-error-checkout';

const CARD_ERROR = 'Your card number is incomplete.';

const getOnlyNotice = () => {
	const notices = document.querySelectorAll( '.woocommerce-error' );
	expect( notices ).toHaveLength( 1 );
	expect( notices[ 0 ].textContent ).toBe(
		'Your card number is incomplete.'
	);
	return notices[ 0 ];
};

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

		showErrorCheckout( CARD_ERROR, false, false );

		const notice = getOnlyNotice();
		expect( notice.closest( 'form.checkout' ).firstChild ).toBe(
			notice.closest( '.woocommerce-NoticeGroup-checkout' )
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

			showErrorCheckout( CARD_ERROR, false, false );

			getOnlyNotice();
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

		showErrorCheckout( CARD_ERROR, false, false );

		getOnlyNotice();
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

		showErrorCheckout( CARD_ERROR, true, false );

		expect( getOnlyNotice().closest( '#page-notices' ) ).not.toBeNull();
	} );

	test( 'shows the notice when the earlier checkout notice group is itself a notices wrapper', () => {
		document.body.innerHTML =
			'<div class="woocommerce-notices-wrapper"></div>' +
			'<form class="checkout">' +
			'<div class="woocommerce-notices-wrapper woocommerce-NoticeGroup woocommerce-NoticeGroup-checkout">' +
			'<ul class="woocommerce-error" role="alert"><li>Billing First name is a required field.</li></ul>' +
			'</div>' +
			'</form>';

		showErrorCheckout( CARD_ERROR, false, false );

		expect( getOnlyNotice().closest( 'form.checkout' ) ).not.toBeNull();
	} );

	test.each( [
		'woocommerce-notices-wrapper woocommerce-NoticeGroup woocommerce-NoticeGroup-updateOrderReview',
		'woocommerce-notices-wrapper woocommerce-NoticeGroup-updateOrderReview',
	] )(
		'keeps the notice out of the update_order_review notice group (%s)',
		( groupClasses ) => {
			document.body.innerHTML =
				'<div class="woocommerce-notices-wrapper"></div>' +
				'<form class="checkout">' +
				`<div class="${ groupClasses }">` +
				'<ul class="woocommerce-info"><li>Shipping costs updated.</li></ul>' +
				'</div>' +
				'</form>';

			showErrorCheckout( CARD_ERROR, false, false );
			// WooCommerce removes this group on the next order review refresh.
			$( '.woocommerce-NoticeGroup-updateOrderReview' ).remove();

			expect( getOnlyNotice().closest( 'form.checkout' ) ).not.toBeNull();
		}
	);

	test( 'uses a theme notices wrapper that is also a notice group when there is no checkout form', () => {
		document.body.innerHTML =
			'<div class="woocommerce-notices-wrapper woocommerce-NoticeGroup" id="theme-notices"></div>' +
			'<form id="order_review"></form>';

		showErrorCheckout( CARD_ERROR, false, false );

		expect( getOnlyNotice().closest( '#theme-notices' ) ).not.toBeNull();
	} );

	test( 'removes old notices and stops when no container is left', () => {
		document.body.innerHTML =
			'<div class="woocommerce-error">' +
			'<div class="woocommerce-notices-wrapper"></div>' +
			'</div>' +
			'<form id="order_review"></form>';
		const onCheckoutError = jest.fn();
		$( document.body ).on( 'checkout_error', onCheckoutError );

		showErrorCheckout( CARD_ERROR, false, false );

		expect( document.body.innerHTML ).toBe(
			'<form id="order_review"></form>'
		);
		expect( $.scroll_to_notices ).not.toHaveBeenCalled();
		expect( onCheckoutError ).not.toHaveBeenCalled();
		$( document.body ).off( 'checkout_error', onCheckoutError );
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
