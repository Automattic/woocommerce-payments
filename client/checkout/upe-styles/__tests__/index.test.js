/**
 * Internal dependencies
 */
import * as upeStyles from '..';
import { appearanceSelectors } from '..';

let page;

beforeEach( () => {
	page = document.createElement( 'div' );
	document.body.appendChild( page );
} );

afterEach( () => {
	page.remove();
} );

const addStyles = ( css ) => {
	const style = document.createElement( 'style' );
	style.textContent = css;
	page.appendChild( style );
};

const renderBlocksCheckout = () => {
	page.innerHTML = `
		<div class="wc-block-checkout__contact-fields">
			<div class="wc-block-components-text-input is-active">
				<input type="email" id="email" />
				<label for="email">Email address</label>
			</div>
		</div>`;
};

// Selector fallback is resolved and retained by the module. Each checkout
// fixture models a fresh page load, so it gets its own selector state.
const readAppearance = ( ...args ) => {
	let appearance;
	jest.isolateModules( () => {
		appearance = jest.requireActual( '..' ).getAppearance( ...args );
	} );
	return appearance;
};

describe( 'appearanceSelectors.updateSelectors', () => {
	it( 'uses primary selectors when they exist in the DOM', () => {
		page.innerHTML =
			'<div class="woocommerce-billing-fields__field-wrapper">' +
			'<input id="billing_first_name" type="text" />' +
			'</div>';

		const selectors = {
			appendTarget: '.woocommerce-billing-fields__field-wrapper',
			upeThemeInputSelector: '#billing_first_name',
			alternateSelectors: {
				appendTarget: 'form.checkout',
				upeThemeInputSelector: 'form.checkout input[type="text"]',
			},
		};

		const result = appearanceSelectors.updateSelectors( selectors, page );
		expect( result.appendTarget ).toBe(
			'.woocommerce-billing-fields__field-wrapper'
		);
		expect( result.upeThemeInputSelector ).toBe( '#billing_first_name' );
		expect( result ).not.toHaveProperty( 'alternateSelectors' );
	} );

	it( 'falls back to alternate selectors when primary are missing', () => {
		page.innerHTML =
			'<form class="checkout">' +
			'<input type="text" name="name" />' +
			'</form>';

		const selectors = {
			appendTarget: '.woocommerce-billing-fields__field-wrapper',
			upeThemeInputSelector: '#billing_first_name',
			alternateSelectors: {
				appendTarget: 'form.checkout',
				upeThemeInputSelector: 'form.checkout input[type="text"]',
			},
		};

		const result = appearanceSelectors.updateSelectors( selectors, page );
		expect( result.appendTarget ).toBe( 'form.checkout' );
		expect( result.upeThemeInputSelector ).toBe(
			'form.checkout input[type="text"]'
		);
	} );

	it( 'falls back array selectors when none of the primary match', () => {
		page.innerHTML =
			'<form class="checkout">' +
			'<div class="woocommerce">content</div>' +
			'</form>';

		const selectors = {
			upeThemeTextSelectors: [
				'#payment .payment_methods li .payment_box fieldset',
				'.woocommerce-checkout .form-row',
			],
			alternateSelectors: {
				upeThemeTextSelectors: [ 'form.checkout', '.woocommerce' ],
			},
		};

		const result = appearanceSelectors.updateSelectors( selectors, page );
		expect( result.upeThemeTextSelectors ).toEqual( [
			'form.checkout',
			'.woocommerce',
		] );
	} );

	it( 'keeps array selectors when at least one primary matches', () => {
		page.innerHTML =
			'<div class="woocommerce-checkout">' +
			'<div class="form-row">content</div>' +
			'</div>';

		const selectors = {
			upeThemeTextSelectors: [
				'#payment .payment_methods li .payment_box fieldset',
				'.woocommerce-checkout .form-row',
			],
			alternateSelectors: {
				upeThemeTextSelectors: [ 'form.checkout', '.woocommerce' ],
			},
		};

		const result = appearanceSelectors.updateSelectors( selectors, page );
		expect( result.upeThemeTextSelectors ).toEqual( [
			'#payment .payment_methods li .payment_box fieldset',
			'.woocommerce-checkout .form-row',
		] );
	} );
} );

describe( 'Getting styles for automated theming', () => {
	const mockElement = document.createElement( 'input' );
	// camelCase for direct property access (styles.fontFamily)
	const cssPropertiesCamel = {
		fontFamily:
			'"Source Sans Pro", HelveticaNeue-Light, "Helvetica Neue Light"',
		color: 'rgb(109, 109, 109)',
		backgroundColor: 'rgba(0, 0, 0, 0)',
		unsuportedProperty: 'some value',
		outlineColor: 'rgb(150, 88, 138)',
		outlineWidth: '1px',
		fontSize: '12px',
		padding: '10px',
	};
	// dashed for getPropertyValue (styles.getPropertyValue('font-family'))
	const cssPropertiesDashed = {
		'font-family':
			'"Source Sans Pro", HelveticaNeue-Light, "Helvetica Neue Light"',
		color: 'rgb(109, 109, 109)',
		'background-color': 'rgba(0, 0, 0, 0)',
		'unsuported-property': 'some value',
		'outline-color': 'rgb(150, 88, 138)',
		'outline-width': '1px',
		'font-size': '12px',
		padding: '10px',
	};
	const mockCSStyleDeclaration = {
		...cssPropertiesCamel,
		length: 8,
		0: 'color',
		1: 'backgroundColor',
		2: 'fontFamily',
		3: 'unsuportedProperty',
		4: 'outlineColor',
		5: 'outlineWidth',
		6: 'fontSize',
		7: 'padding',
		getPropertyValue: ( propertyName ) =>
			cssPropertiesDashed[ propertyName ],
	};

	test( 'getFieldStyles returns correct styles for inputs', () => {
		const scope = {
			querySelector: jest.fn( () => mockElement ),
			defaultView: {
				getComputedStyle: jest.fn( () => mockCSStyleDeclaration ),
			},
		};

		const fieldStyles = upeStyles.getFieldStyles(
			'.woocommerce-checkout .form-row input',
			'.Input',
			null,
			scope
		);
		expect( fieldStyles ).toEqual( {
			backgroundColor: 'rgba(0, 0, 0, 0)',
			color: 'rgb(109, 109, 109)',
			fontFamily:
				'"Source Sans Pro", HelveticaNeue-Light, "Helvetica Neue Light"',
			fontSize: '12px',
			outline: '1px solid rgb(150, 88, 138)',
			padding: '10px',
		} );
	} );

	test( 'getFieldStyles returns empty object if it can not find the element', () => {
		const scope = {
			querySelector: jest.fn( () => undefined ),
		};

		const fieldStyles = upeStyles.getFieldStyles(
			'.i-do-not-exist',
			'.Input',
			null,
			scope
		);
		expect( fieldStyles ).toEqual( {} );
	} );

	test( 'getFontRulesFromPage returns font rules from allowed font providers', () => {
		const mockStyleSheets = {
			length: 5,
			0: {
				href: 'https://not-supported-fonts-domain.com/style.css?ver=1.1.1',
			},
			1: { href: null },
			2: {
				href:
					// eslint-disable-next-line max-len
					'https://fonts.googleapis.com/css?family=Source+Sans+Pro%3A400%2C300%2C300italic%2C400italic%2C600%2C700%2C900&subset=latin%2Clatin-ext&ver=3.6.0',
			},
			3: {
				href: 'https://fonts.bunny.net/css?family=Inter:400,700',
			},
			4: {
				href: 'https://fonts.wp.com/css?family=Open+Sans:400,700',
			},
		};
		const original = Object.getOwnPropertyDescriptor(
			document,
			'styleSheets'
		);
		Object.defineProperty( document, 'styleSheets', {
			configurable: true,
			get: () => mockStyleSheets,
		} );

		let fontRules;
		try {
			fontRules = upeStyles.getFontRulesFromPage();
		} finally {
			if ( original ) {
				Object.defineProperty( document, 'styleSheets', original );
			} else {
				delete document.styleSheets;
			}
		}
		expect( fontRules ).toEqual( [
			{
				cssSrc:
					// eslint-disable-next-line max-len
					'https://fonts.googleapis.com/css?family=Source+Sans+Pro%3A400%2C300%2C300italic%2C400italic%2C600%2C700%2C900&subset=latin%2Clatin-ext&ver=3.6.0',
			},
			{ cssSrc: 'https://fonts.bunny.net/css?family=Inter:400,700' },
			{
				cssSrc: 'https://fonts.wp.com/css?family=Open+Sans:400,700',
			},
		] );
	} );

	test( 'getFontRulesFromPage returns empty array if there are no fonts from allowed providers', () => {
		const mockStyleSheets = {
			length: 2,
			0: {
				href: 'https://not-supported-fonts-domain.com/style.css?ver=1.1.1',
			},
			1: { href: null },
		};
		const scope = {
			styleSheets: mockStyleSheets,
		};

		const fontRules = upeStyles.getFontRulesFromPage( scope );
		expect( fontRules ).toEqual( [] );
	} );

	test( 'getAppearance returns the object with filtered CSS rules for UPE theming', () => {
		const scope = {
			querySelector: jest.fn( () => mockElement ),
			createElement: jest.fn( ( htmlTag ) =>
				document.createElement( htmlTag )
			),
			defaultView: {
				getComputedStyle: jest.fn( () => mockCSStyleDeclaration ),
			},
		};

		const appearance = readAppearance( 'shortcode_checkout', false, scope );
		expect( appearance ).toEqual( {
			variables: {
				colorBackground: '#ffffff',
				colorText: 'rgb(109, 109, 109)',
				fontFamily:
					'"Source Sans Pro", HelveticaNeue-Light, "Helvetica Neue Light"',
				fontSizeBase: '12px',
			},
			theme: 'stripe',
			rules: {
				'.Input': {
					backgroundColor: 'rgba(0, 0, 0, 0)',
					color: 'rgb(109, 109, 109)',
					fontFamily:
						'"Source Sans Pro", HelveticaNeue-Light, "Helvetica Neue Light"',
					outline: '1px solid rgb(150, 88, 138)',
					fontSize: '12px',
					padding: '10px',
				},
				'.Input--invalid': {
					backgroundColor: 'rgba(0, 0, 0, 0)',
					color: 'rgb(109, 109, 109)',
					fontFamily:
						'"Source Sans Pro", HelveticaNeue-Light, "Helvetica Neue Light"',
					outline: '1px solid rgb(150, 88, 138)',
					fontSize: '12px',
					padding: '10px',
				},
				'.Label': {
					color: 'rgb(109, 109, 109)',
					fontFamily:
						'"Source Sans Pro", HelveticaNeue-Light, "Helvetica Neue Light"',
					fontSize: '12px',
					padding: '10px',
				},
				'.Label--resting': {
					fontSize: '12px',
				},
				'.Tab': {
					backgroundColor: 'rgba(0, 0, 0, 0)',
					color: 'rgb(109, 109, 109)',
					fontFamily:
						'"Source Sans Pro", HelveticaNeue-Light, "Helvetica Neue Light"',
				},
				'.Tab:hover': {
					backgroundColor: 'rgba(18, 18, 18, 0)',
					color: 'rgb(255, 255, 255)',
					fontFamily:
						'"Source Sans Pro", HelveticaNeue-Light, "Helvetica Neue Light"',
				},
				'.Tab--selected': {
					backgroundColor: 'rgba(0, 0, 0, 0)',
					color: 'rgb(109, 109, 109)',
					outline: '1px solid rgb(150, 88, 138)',
				},
				'.TabIcon:hover': {
					color: 'rgb(255, 255, 255)',
				},
				'.TabIcon--selected': {
					color: 'rgb(109, 109, 109)',
				},
				'.Text': {
					color: 'rgb(109, 109, 109)',
					fontFamily:
						'"Source Sans Pro", HelveticaNeue-Light, "Helvetica Neue Light"',
					fontSize: '12px',
					padding: '10px',
				},
				'.Text--redirect': {
					color: 'rgb(109, 109, 109)',
					fontFamily:
						'"Source Sans Pro", HelveticaNeue-Light, "Helvetica Neue Light"',
					fontSize: '12px',
					padding: '10px',
				},
				'.Block': {
					padding: '10px',
					backgroundColor: '#ffffff',
				},
			},
			labels: 'above',
		} );
	} );

	test( 'getFieldStyles prioritizes content-area selectors over bare fallback', () => {
		const contentElement = document.createElement( 'a' );
		const bareElement = document.createElement( 'a' );
		const accentColor = 'rgb(0, 102, 204)';
		const navColor = 'rgb(255, 0, 0)';
		const accentStyleDeclaration = {
			...cssPropertiesCamel,
			color: accentColor,
			getPropertyValue: ( prop ) => {
				if ( prop === 'color' ) return accentColor;
				return cssPropertiesDashed[ prop ];
			},
		};
		const navStyleDeclaration = {
			...cssPropertiesCamel,
			color: navColor,
			getPropertyValue: ( prop ) => {
				if ( prop === 'color' ) return navColor;
				return cssPropertiesDashed[ prop ];
			},
		};

		// Both 'form.checkout a' and bare 'a' match, but the first should win.
		const scope = {
			querySelector: jest.fn( ( selector ) => {
				if ( selector === 'form.checkout a' ) return contentElement;
				if ( selector === 'a' ) return bareElement;
				return null;
			} ),
			defaultView: {
				getComputedStyle: jest.fn( ( el ) =>
					el === contentElement
						? accentStyleDeclaration
						: navStyleDeclaration
				),
			},
		};

		const fieldStyles = upeStyles.getFieldStyles(
			[ 'form.checkout a', '.woocommerce a', 'a' ],
			'.Label',
			null,
			scope
		);

		expect( fieldStyles.color ).toBe( accentColor );
		expect( scope.querySelector ).toHaveBeenCalledWith( 'form.checkout a' );
	} );

	const blocksFields = `
		<div class="wc-block-checkout__contact-fields">
			<div class="wc-block-components-text-input">
				<input type="email" id="email" style="font-size: 19px" />
				<label for="email" style="color: rgb(12, 34, 56)">Email</label>
			</div>
		</div>`;
	const classicPrimaryFields = `
		<div class="woocommerce-billing-fields__field-wrapper">
			<p class="form-row">
				<label for="billing_first_name" style="color: rgb(78, 90, 12)">Name</label>
				<input type="text" id="billing_first_name" style="font-size: 15px" />
			</p>
		</div>`;
	const classicAlternativeFields = `
		<label for="alternate_name" style="color: rgb(90, 12, 34)">Name</label>
		<input type="text" id="alternate_name" style="font-size: 21px" />`;

	describe( 'when elementsLocation is shortcode_checkout', () => {
		test( 'getAppearance uses the correct appearanceSelectors based on the elementsLocation', () => {
			page.innerHTML = `
				${ blocksFields }
				<div class="woocommerce-checkout">
					<form class="checkout">
						${ classicAlternativeFields }
						${ classicPrimaryFields }
					</form>
				</div>`;

			const primary = readAppearance( 'shortcode_checkout' );
			expect( primary.rules[ '.Input' ].fontSize ).toBe( '15px' );
			expect( primary.rules[ '.Label' ].color ).toBe( 'rgb(78, 90, 12)' );

			page.innerHTML = `
				${ blocksFields }
				<form class="checkout">${ classicAlternativeFields }</form>`;

			const fallback = readAppearance( 'shortcode_checkout' );
			expect( fallback.rules[ '.Input' ].fontSize ).toBe( '21px' );
			expect( fallback.rules[ '.Label' ].color ).toBe(
				'rgb(90, 12, 34)'
			);
		} );
	} );

	for ( const elementsLocation of [ 'blocks_checkout', 'other' ] ) {
		describe( `when elementsLocation is ${ elementsLocation }`, () => {
			test( 'getAppearance uses the correct appearanceSelectors based on the elementsLocation', () => {
				page.innerHTML = `
					${ blocksFields }
					<div class="woocommerce-checkout">
						<form class="checkout">${ classicPrimaryFields }</form>
					</div>`;

				const blocks = readAppearance( elementsLocation );
				expect( blocks.rules[ '.Input' ].fontSize ).toBe( '19px' );
				expect( blocks.rules[ '.Label' ].color ).toBe(
					'rgb(12, 34, 56)'
				);
			} );
		} );
	}
} );

describe( 'getAppearance floating label detection on blocks checkout', () => {
	const renderFloatingLabelCheckout = ( labelPosition ) => {
		renderBlocksCheckout();
		page.insertAdjacentHTML(
			'beforeend',
			'<div class="wc-block-components-radio-control__label-group">Card</div>'
		);
		addStyles( `
			.wc-block-components-text-input { color: rgb(29, 35, 39); font-size: 13px; }
			.wc-block-components-text-input input {
				font-size: 13px;
				line-height: 18px;
				padding-top: 10px;
				padding-bottom: 10px;
			}
			.wc-block-components-text-input label {
				color: rgb(100, 105, 112);
				font-size: 10px;
				line-height: 12px;
				position: ${ labelPosition };
			}
			.wc-block-components-radio-control__label-group { font-size: 12px; }
		` );
	};

	test( 'keeps floating labels and padding compensation when the theme label is absolutely positioned', () => {
		renderFloatingLabelCheckout( 'absolute' );
		const appearance = readAppearance( 'blocks_checkout' );

		expect( appearance.labels ).toBe( 'floating' );
		expect( appearance.rules ).toHaveProperty( [ '.Label--floating' ] );
		expect( appearance.rules[ '.Input' ].paddingTop ).toBe(
			'calc(10px - 12px - 4px - 1px)'
		);
	} );

	test( 'uses above labels and skips padding compensation when the theme label is static', () => {
		renderFloatingLabelCheckout( 'static' );
		const appearance = readAppearance( 'blocks_checkout' );

		expect( appearance.labels ).toBe( 'above' );
		expect( appearance.rules ).not.toHaveProperty( [ '.Label--floating' ] );
		expect( appearance.rules[ '.Input' ].paddingTop ).toBe( '10px' );
		expect( appearance.rules[ '.Input' ].paddingBottom ).toBe( '10px' );
	} );

	test( 'does not clamp fontSizeBase relative to the payment method labels', () => {
		renderFloatingLabelCheckout( 'absolute' );
		const appearance = readAppearance( 'blocks_checkout' );

		expect( appearance.variables.fontSizeBase ).toBe( '13px' );
	} );
} );

describe( 'getAppearance card field error text', () => {
	const renderClassicCheckout = () => {
		page.innerHTML = `
			<div class="woocommerce-checkout">
				<form class="checkout">
					<div class="woocommerce-billing-fields__field-wrapper">
						<p class="form-row">
							<label for="billing_first_name">First name</label>
							<input type="text" id="billing_first_name" />
						</p>
					</div>
				</form>
			</div>`;
	};

	test( 'blocks checkout: .Error uses the WooCommerce field error text style', () => {
		renderBlocksCheckout();
		addStyles( `
			.wc-block-components-text-input { color: rgb(51, 51, 51); }
			.wc-block-components-validation-error p {
				color: rgb(204, 24, 24);
				font-size: 14px;
				line-height: 14px;
				padding-top: 4px;
			}` );

		const appearance = readAppearance( 'blocks_checkout', false, document );

		expect( appearance.rules[ '.Error' ] ).toMatchObject( {
			color: 'rgb(204, 24, 24)',
			fontSize: '14px',
			lineHeight: '14px',
		} );
		expect( appearance.rules[ '.Error' ] ).not.toHaveProperty(
			'paddingTop'
		);
	} );

	test( 'blocks checkout: no .Error rule for WooPay', () => {
		renderBlocksCheckout();
		addStyles( `
			.wc-block-components-text-input { color: rgb(51, 51, 51); }
			.wc-block-components-validation-error p {
				color: rgb(204, 24, 24);
				font-size: 14px;
			}` );

		const appearance = readAppearance( 'blocks_checkout', true, document );

		expect( appearance.rules ).not.toHaveProperty( [ '.Error' ] );
	} );

	test( 'keeps the Stripe error style when the theme gives error text the normal text color', () => {
		renderBlocksCheckout();
		addStyles( `
			.wc-block-components-text-input { color: rgb(51, 51, 51); }
			.wc-block-components-validation-error p {
				color: rgb(51, 51, 51);
				font-size: 14px;
			}` );

		const appearance = readAppearance( 'blocks_checkout', false, document );

		expect( appearance.rules ).not.toHaveProperty( [ '.Error' ] );
	} );

	test( 'classic checkout: .Error uses the WooCommerce inline error style', () => {
		renderClassicCheckout();
		addStyles( `
			.woocommerce-checkout .form-row { color: rgb(51, 51, 51); }
			.woocommerce-checkout .checkout .checkout-inline-error-message {
				color: rgb(170, 0, 0);
				font-size: 12px;
			}` );

		const appearance = readAppearance(
			'shortcode_checkout',
			false,
			document
		);

		expect( appearance.rules[ '.Error' ] ).toMatchObject( {
			color: 'rgb(170, 0, 0)',
			fontSize: '12px',
		} );
	} );
} );

describe( 'getAppearance invalid input height on blocks checkout', () => {
	const renderCheckoutWithFieldStyles = ( labelPosition ) => {
		renderBlocksCheckout();
		addStyles( `
			.wc-block-components-text-input input { padding: 16px 12px; line-height: 25px; }
			.wc-block-components-text-input.is-active input { padding: 24px 9px 8px; }
			.wc-block-components-text-input label {
				position: ${ labelPosition };
				font-size: 18px;
				line-height: 18px;
			}` );
	};

	test( 'invalid inputs get the same padding as valid inputs with floating labels', () => {
		renderCheckoutWithFieldStyles( 'absolute' );

		const { labels, rules } = readAppearance(
			'blocks_checkout',
			false,
			document
		);

		expect( labels ).toBe( 'floating' );
		expect( rules[ '.Input--invalid' ].paddingTop ).toBe(
			'calc(24px - 18px - 4px - 1px)'
		);
		expect( rules[ '.Input--invalid' ].paddingBottom ).toBe( '7px' );
		expect( rules[ '.Input--invalid' ].paddingTop ).toBe(
			rules[ '.Input' ].paddingTop
		);
		expect( rules[ '.Input--invalid' ].paddingBottom ).toBe(
			rules[ '.Input' ].paddingBottom
		);
	} );

	test( 'invalid inputs match valid padding when labels sit above the field', () => {
		renderCheckoutWithFieldStyles( 'static' );

		const { labels, rules } = readAppearance(
			'blocks_checkout',
			false,
			document
		);

		expect( labels ).toBe( 'above' );
		expect( rules[ '.Input--invalid' ].paddingTop ).toBe( '24px' );
		expect( rules[ '.Input--invalid' ].paddingBottom ).toBe( '8px' );
	} );
} );

describe( 'getAppearance invalid input padding for WooPay', () => {
	test( 'leaves the WooPay invalid input padding as measured', () => {
		renderBlocksCheckout();
		addStyles( `
			.wc-block-components-text-input input { padding: 16px 12px; line-height: 25px; }
			.wc-block-components-text-input.is-active input { padding: 24px 9px 8px; }
			.wc-block-components-text-input label {
				position: absolute;
				font-size: 18px;
				line-height: 18px;
			}` );

		const { rules } = readAppearance( 'blocks_checkout', true, document );

		expect( rules[ '.Input--invalid' ].paddingTop ).toBe( '16px' );
		expect( rules[ '.Input--invalid' ].paddingBottom ).toBe( '16px' );
	} );
} );
