/**
 * Internal dependencies
 */
import { getCardBrands } from '../card-brands';

const baseBrandNames = [
	'visa',
	'mastercard',
	'amex',
	'discover',
	'jcb',
	'unionpay',
];
const frenchBrandNames = [ ...baseBrandNames, 'cartes_bancaires' ];

const setCheckoutCountry = ( storeCountry ) =>
	Object.defineProperty( window, 'wcpay_upe_config', {
		configurable: true,
		value: storeCountry ? { storeCountry } : undefined,
	} );

const setAccountSettings = ( settings ) =>
	Object.defineProperty( window, 'wcpaySettings', {
		configurable: true,
		value: settings,
	} );

describe( 'getCardBrands', () => {
	const settingsKeys = [ 'wcpay_upe_config', 'wcpaySettings' ];
	let descriptors;

	beforeEach( () => {
		descriptors = settingsKeys.map( ( key ) =>
			Object.getOwnPropertyDescriptor( window, key )
		);
	} );

	afterEach( () => {
		settingsKeys.forEach( ( key, index ) => {
			const descriptor = descriptors[ index ];
			if ( descriptor ) {
				Object.defineProperty( window, key, descriptor );
			} else {
				delete window[ key ];
			}
		} );
	} );

	test( 'returns base brands for non-France merchants', () => {
		setAccountSettings( { accountStatus: { country: 'FR' } } );
		setCheckoutCountry( 'US' );

		expect( getCardBrands().map( ( brand ) => brand.name ) ).toStrictEqual(
			baseBrandNames
		);
	} );

	test( 'includes CB for France merchants', () => {
		setAccountSettings( { accountStatus: { country: 'US' } } );
		setCheckoutCountry( 'FR' );

		expect( getCardBrands().map( ( brand ) => brand.name ) ).toStrictEqual(
			frenchBrandNames
		);
	} );

	test( 'returns base brands when checkout config is missing', () => {
		setCheckoutCountry( undefined );

		for ( const settings of [
			{ accountStatus: { country: 'FR' } },
			{},
			undefined,
		] ) {
			setAccountSettings( settings );
			expect(
				getCardBrands().map( ( brand ) => brand.name )
			).toStrictEqual( baseBrandNames );
		}
	} );

	test( 'uses UPE config storeCountry when wcpaySettings is not available', () => {
		setAccountSettings( undefined );
		setCheckoutCountry( 'FR' );

		expect( getCardBrands().map( ( brand ) => brand.name ) ).toStrictEqual(
			frenchBrandNames
		);
	} );
} );
