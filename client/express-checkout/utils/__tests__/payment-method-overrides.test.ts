/**
 * Internal dependencies
 */
import {
	getPaymentMethodsOverride,
	splitAmazonPayFromWallets,
	adjustButtonHeights,
} from '../payment-method-overrides';

describe( 'getPaymentMethodsOverride', () => {
	test( 'enables only applePay with "always" mode', () => {
		const result = getPaymentMethodsOverride( 'applePay' );
		expect( result.paymentMethods.applePay ).toBe( 'always' );
		expect( result.paymentMethods.googlePay ).toBe( 'never' );
		expect( result.paymentMethods.amazonPay ).toBe( 'never' );
	} );

	test( 'enables only googlePay with "always" mode', () => {
		const result = getPaymentMethodsOverride( 'googlePay' );
		expect( result.paymentMethods.googlePay ).toBe( 'always' );
		expect( result.paymentMethods.applePay ).toBe( 'never' );
		expect( result.paymentMethods.amazonPay ).toBe( 'never' );
	} );

	test( 'enables amazonPay with "auto" mode (not "always")', () => {
		const result = getPaymentMethodsOverride( 'amazonPay' );
		expect( result.paymentMethods.amazonPay ).toBe( 'auto' );
		expect( result.paymentMethods.applePay ).toBe( 'never' );
		expect( result.paymentMethods.googlePay ).toBe( 'never' );
	} );

	test( 'disables all other methods (link, paypal, klarna)', () => {
		const result = getPaymentMethodsOverride( 'applePay' );
		expect( result.paymentMethods.link ).toBe( 'never' );
		expect( result.paymentMethods.paypal ).toBe( 'never' );
		expect( result.paymentMethods.klarna ).toBe( 'never' );
	} );
} );

describe( 'adjustButtonHeights', () => {
	const baseOptions = ( overrides = {} ) => ( {
		buttonHeight: 48,
		buttonTheme: {
			applePay: 'black',
			googlePay: 'black',
		},
		buttonType: {
			applePay: 'plain',
			googlePay: 'plain',
		},
		...overrides,
	} );

	test( 'increases Apple Pay height by 0.4px when theme is black', () => {
		const result = adjustButtonHeights( baseOptions(), 'applePay' );
		expect( result.buttonHeight ).toBe( 48.4 );
	} );

	test( 'does not adjust Apple Pay height when theme is not black', () => {
		const result = adjustButtonHeights(
			baseOptions( {
				buttonTheme: { applePay: 'white', googlePay: 'black' },
			} ),
			'applePay'
		);
		expect( result.buttonHeight ).toBe( 48 );
	} );

	test( 'decreases Google Pay height by 2px when theme is white', () => {
		const result = adjustButtonHeights(
			baseOptions( {
				buttonTheme: { applePay: 'black', googlePay: 'white' },
			} ),
			'googlePay'
		);
		expect( result.buttonHeight ).toBe( 46 );
	} );

	test( 'does not adjust Google Pay height when theme is not white', () => {
		const result = adjustButtonHeights( baseOptions(), 'googlePay' );
		expect( result.buttonHeight ).toBe( 48 );
	} );

	test( 'clamps height to minimum 40px', () => {
		const result = adjustButtonHeights(
			baseOptions( {
				buttonHeight: 40,
				buttonTheme: { applePay: 'black', googlePay: 'white' },
			} ),
			'googlePay'
		);
		expect( result.buttonHeight ).toBe( 40 );
	} );

	test( 'clamps height to maximum 55px', () => {
		const result = adjustButtonHeights(
			baseOptions( { buttonHeight: 56 } ),
			'amazonPay'
		);
		expect( result.buttonHeight ).toBe( 55 );
	} );

	test( 'does not mutate the original options object', () => {
		const original = baseOptions();
		adjustButtonHeights( original, 'applePay' );
		expect( original.buttonHeight ).toBe( 48 );
	} );
} );

describe( 'splitAmazonPayFromWallets', () => {
	const neverShown = {
		link: 'never',
		paypal: 'never',
		klarna: 'never',
	} as const;

	test.each( [
		{
			name: 'gives Amazon Pay its own group next to Apple Pay and Google Pay',
			wallets: {
				applePay: 'always',
				googlePay: 'always',
				amazonPay: 'auto',
			},
			expected: [
				{
					applePay: 'always',
					googlePay: 'always',
					amazonPay: 'never',
					link: 'never',
					paypal: 'never',
					klarna: 'never',
				},
				{
					applePay: 'never',
					googlePay: 'never',
					amazonPay: 'auto',
					link: 'never',
					paypal: 'never',
					klarna: 'never',
				},
			],
		},
		{
			name: 'gives Amazon Pay its own group next to Apple Pay alone',
			wallets: {
				applePay: 'always',
				googlePay: 'never',
				amazonPay: 'auto',
			},
			expected: [
				{
					applePay: 'always',
					googlePay: 'never',
					amazonPay: 'never',
					link: 'never',
					paypal: 'never',
					klarna: 'never',
				},
				{
					applePay: 'never',
					googlePay: 'never',
					amazonPay: 'auto',
					link: 'never',
					paypal: 'never',
					klarna: 'never',
				},
			],
		},
		{
			name: 'gives Amazon Pay its own group next to Google Pay alone',
			wallets: {
				applePay: 'never',
				googlePay: 'always',
				amazonPay: 'auto',
			},
			expected: [
				{
					applePay: 'never',
					googlePay: 'always',
					amazonPay: 'never',
					link: 'never',
					paypal: 'never',
					klarna: 'never',
				},
				{
					applePay: 'never',
					googlePay: 'never',
					amazonPay: 'auto',
					link: 'never',
					paypal: 'never',
					klarna: 'never',
				},
			],
		},
		{
			name: 'keeps Apple Pay and Google Pay in one group without Amazon Pay',
			wallets: {
				applePay: 'always',
				googlePay: 'always',
				amazonPay: 'never',
			},
			expected: [
				{
					applePay: 'always',
					googlePay: 'always',
					amazonPay: 'never',
					link: 'never',
					paypal: 'never',
					klarna: 'never',
				},
			],
		},
		{
			name: 'keeps Amazon Pay in one group when it is the only wallet',
			wallets: {
				applePay: 'never',
				googlePay: 'never',
				amazonPay: 'auto',
			},
			expected: [
				{
					applePay: 'never',
					googlePay: 'never',
					amazonPay: 'auto',
					link: 'never',
					paypal: 'never',
					klarna: 'never',
				},
			],
		},
	] as const )( '$name', ( { wallets, expected } ) => {
		expect(
			splitAmazonPayFromWallets( { ...wallets, ...neverShown } )
		).toEqual( expected );
	} );
} );
