describe( 'WooPay appearance theming', () => {
	let page;
	let getAppearance;

	beforeEach( () => {
		jest.isolateModules( () => {
			( { getAppearance } = jest.requireActual( '..' ) );
		} );

		page = document.createElement( 'div' );
		page.className = 'woocommerce-checkout';
		page.innerHTML = `
			<header class="site-header">
				<nav><a href="/shop" style="color: white">Shop</a></nav>
			</header>
			<form class="checkout">
				<div id="customer_details" style="background-color: rgb(19, 24, 31)">
					<h2>Billing details</h2>
					<a href="/terms" style="color: rgb(0, 102, 204)">Terms</a>
					<div class="woocommerce-billing-fields__field-wrapper">
						<p class="form-row">
							<label for="billing_first_name" style="color: rgb(82, 105, 121)">Name</label>
							<input type="text" id="billing_first_name" style="font-size: 15px" />
						</p>
					</div>
				</div>
				<div id="payment" style="background-color: white">
					<button id="place_order" type="submit">Place order</button>
				</div>
				<table class="woocommerce-checkout-review-order-table" style="background-color: rgb(244, 245, 246)"></table>
			</form>
			<footer class="site-footer"><a href="/help">Help</a></footer>
			<div class="wc-block-checkout__contact-fields">
				<div class="wc-block-components-text-input">
					<label for="email" style="color: red">Email address</label>
					<input type="email" id="email" style="font-size: 19px" />
				</div>
			</div>`;
		document.body.appendChild( page );
	} );

	afterEach( () => {
		page.remove();
	} );

	test( 'getAppearance for woopay_shortcode_checkout includes WooPay rules with correct link priority', () => {
		const appearance = getAppearance( 'woopay_shortcode_checkout', true );

		expect( appearance.rules ).toHaveProperty( [ '.Header' ] );
		expect( appearance.rules ).toHaveProperty( [ '.Footer' ] );
		expect( appearance.rules ).toHaveProperty( [ '.Footer-link' ] );
		expect( appearance.rules ).toHaveProperty( [ '.Button' ] );
		expect( appearance.rules ).toHaveProperty( [ '.Heading' ] );
		expect( appearance.rules[ '.Link' ].color ).toBe( 'rgb(0, 102, 204)' );
		expect( appearance.rules[ '.Container' ]?.backgroundColor ).toBe(
			'rgb(244, 245, 246)'
		);
	} );

	test( 'getAppearance routes woopay_shortcode_checkout to wooPayClassicCheckout selectors', () => {
		const { variables, theme, rules } = getAppearance(
			'woopay_shortcode_checkout'
		);

		expect( rules[ '.Input' ].fontSize ).toBe( '15px' );
		expect( rules[ '.Label' ].color ).toBe( 'rgb(82, 105, 121)' );
		expect( variables.colorBackground ).toBe( 'rgb(19, 24, 31)' );
		expect( theme ).toBe( 'night' );

		const mapped = getAppearance( 'shortcode_checkout', true );
		expect( mapped.rules[ '.Link' ]?.color ).toBe( 'rgb(0, 102, 204)' );
		expect( mapped.rules[ '.Container' ]?.backgroundColor ).toBe(
			'rgb(244, 245, 246)'
		);
	} );
} );
