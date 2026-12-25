/**
 * Internal dependencies
 */
import { replaceProperties } from '../../__fixtures__/properties';
import {
	transformPrice,
	transformCartDataForShippingRates,
	transformCartDataForDisplayItems,
} from '../wc-to-stripe';

const shippingRatesCart = ( shippingRates ) => ( {
	shipping_rates: [ { package_id: 0, shipping_rates: shippingRates } ],
} );

const shippingRate = ( rateId, options ) => ( {
	rate_id: rateId,
	name: 'Standard shipping',
	price: '0',
	taxes: '0',
	currency_minor_unit: 2,
	meta_data: [],
	selected: false,
	...options,
} );

const mixedTaxCart = () => ( {
	items: [
		{
			name: 'Beanie',
			quantity: 2,
			prices: { price: '2382', currency_minor_unit: 2 },
			totals: {
				line_subtotal: '4400',
				line_subtotal_tax: '363',
				line_total: '3960',
				line_total_tax: '327',
				currency_minor_unit: 2,
			},
		},
	],
	totals: {
		total_discount: '440',
		total_discount_tax: '36',
		total_shipping: '1100',
		total_shipping_tax: '91',
		total_price: '5478',
		total_tax: '418',
		currency_minor_unit: 2,
	},
} );

describe( 'wc-to-stripe transformers', () => {
	let restoreConfig;

	beforeEach( () => {
		restoreConfig = replaceProperties( global, {
			wcpayExpressCheckoutParams: {
				checkout: {
					display_prices_with_tax: false,
					stripe_minor_unit: 2,
				},
			},
		} );
	} );

	afterEach( () => {
		restoreConfig();
	} );

	describe( 'transformCartDataForDisplayItems', () => {
		it( 'transforms the cart items and their names, if they contain special characters', () => {
			expect(
				transformCartDataForDisplayItems( {
					items: [
						{
							quantity: 2,
							name: 'Deposit',
							variation: [],
							item_data: [
								{
									name: 'Payment Plan',
									value: 'Deposit 30',
								},
								{
									key: 'Payable In Total',
									value: '&#36;45.00 payable over 20 days',
								},
							],
							totals: {
								line_subtotal: '1350',
								currency_minor_unit: 2,
							},
						},
						{
							quantity: 1,
							name: 'Physical subscription',
							totals: {
								line_subtotal: '4500',
								currency_minor_unit: 2,
							},
						},
						{
							quantity: 1,
							name: 'WC Bookings &#8211; Equipment Rental',
							item_data: [
								{
									name: 'Booking Date',
									value: 'August 3, 2024',
								},
								{ name: 'Qty (Sample person)', value: '1' },
								{
									name: 'Booking Type',
									value: 'Black folding chairs (Sample resource)',
								},
							],
							totals: {
								line_subtotal: '150',
								currency_minor_unit: 2,
							},
						},
					],
					totals: { total_price: '6000', currency_minor_unit: 2 },
				} )
			).toStrictEqual( [
				{
					amount: 1350,
					name: 'Deposit (x2) - Payment Plan: Deposit 30, Payable In Total: $45.00 payable over 20 days',
				},
				{ amount: 4500, name: 'Physical subscription' },
				{
					amount: 150,
					name:
						'WC Bookings – Equipment Rental - Booking Date: August 3, 2024, ' +
						'Qty (Sample person): 1, Booking Type: Black folding chairs (Sample resource)',
				},
			] );
		} );

		it( 'transforms the tax amount when present', () => {
			expect(
				transformCartDataForDisplayItems( {
					items: [],
					totals: {
						total_price: '545',
						total_tax: '545',
						currency_minor_unit: 2,
					},
				} )
			).toStrictEqual( [ { amount: 545, name: 'Tax' } ] );
		} );

		it( 'transforms the cart line items when the prices should be displayed with tax', () => {
			global.wcpayExpressCheckoutParams.checkout.display_prices_with_tax = true;

			expect(
				transformCartDataForDisplayItems( mixedTaxCart() )
			).toStrictEqual( [
				{ amount: 4763, name: 'Beanie (x2)' },
				{ amount: 1191, name: 'Shipping' },
				{ amount: -476, name: 'Discount' },
			] );
		} );

		it( 'transforms the cart line items when the prices should not be displayed with tax', () => {
			expect(
				transformCartDataForDisplayItems( mixedTaxCart() )
			).toStrictEqual( [
				{ amount: 4400, name: 'Beanie (x2)' },
				{ amount: 1100, name: 'Shipping' },
				{ amount: -440, name: 'Discount' },
				{ amount: 418, name: 'Tax' },
			] );
		} );

		it( 'transforms the tax amount when not present', () => {
			expect(
				transformCartDataForDisplayItems( {
					items: [],
					totals: {
						total_price: '0',
						total_tax: '0',
						currency_minor_unit: 2,
					},
				} )
			).toStrictEqual( [] );
		} );

		it( 'does not return line items when there is a discrepancy with the totals', () => {
			expect(
				transformCartDataForDisplayItems( {
					items: [
						{
							name: 'Deposit',
							totals: {
								line_subtotal: '1350',
								currency_minor_unit: 2,
							},
						},
					],
					totals: { total_price: '0', currency_minor_unit: 2 },
				} )
			).toStrictEqual( [] );
		} );
	} );

	describe( 'transformPrice', () => {
		it( 'transforms the price if the currency is configured with one decimal', () => {
			expect( transformPrice( 180, { currency_minor_unit: 1 } ) ).toBe(
				1800
			);
		} );

		it( 'transforms the price if the currency is configured with two decimals', () => {
			expect( transformPrice( 1800, { currency_minor_unit: 2 } ) ).toBe(
				1800
			);
		} );

		it( 'transforms the price if the currency is a zero decimal currency (e.g.: Yen)', () => {
			global.wcpayExpressCheckoutParams.checkout.stripe_minor_unit = 0;
			expect( transformPrice( 18, { currency_minor_unit: 0 } ) ).toBe(
				18
			);
		} );

		it( 'transforms the price if the currency a zero decimal currency (e.g.: Yen) but it is configured with one decimal', () => {
			global.wcpayExpressCheckoutParams.checkout.stripe_minor_unit = 0;
			expect( transformPrice( 180, { currency_minor_unit: 1 } ) ).toBe(
				18
			);
		} );

		it( 'rounds when narrowing precision to avoid Stripe rejecting non-integer amounts', () => {
			global.wcpayExpressCheckoutParams.checkout.stripe_minor_unit = 0;
			expect( transformPrice( 54125, { currency_minor_unit: 2 } ) ).toBe(
				541
			);
		} );

		it( 'transforms the price for USD configured with zero decimals (WOOPMNT-5506 regression guard)', () => {
			// A zero-decimal store needs widening for any currency Stripe bills in cents, including TWD and USD.
			expect( transformPrice( 15, { currency_minor_unit: 0 } ) ).toBe(
				1500
			);
		} );
	} );

	describe( 'transformCartDataForShippingRates', () => {
		const domesticRates = () =>
			shippingRatesCart( [
				shippingRate( 'flat_rate:14', {
					name: 'CA Flat rate',
					price: '1000',
					taxes: '300',
				} ),
				shippingRate( 'local_pickup:15', {
					name: 'Local pickup',
					price: '350',
					taxes: '105',
					selected: true,
				} ),
				shippingRate( 'free_shipping:13', { name: 'Free shipping' } ),
			] );

		it( 'transforms shipping rates, placing the selected one at the top of the list', () => {
			expect(
				transformCartDataForShippingRates( domesticRates() )
			).toStrictEqual( [
				{
					amount: 350,
					deliveryEstimate: '',
					id: 'local_pickup:15',
					displayName: 'Local pickup',
				},
				{
					amount: 1000,
					deliveryEstimate: '',
					id: 'flat_rate:14',
					displayName: 'CA Flat rate',
				},
				{
					amount: 0,
					deliveryEstimate: '',
					id: 'free_shipping:13',
					displayName: 'Free shipping',
				},
			] );
		} );

		it( 'transforms shipping rates when price should include totals', () => {
			global.wcpayExpressCheckoutParams.checkout.display_prices_with_tax = true;

			expect(
				transformCartDataForShippingRates( domesticRates() )
			).toStrictEqual( [
				{
					amount: 455,
					deliveryEstimate: '',
					id: 'local_pickup:15',
					displayName: 'Local pickup',
				},
				{
					amount: 1300,
					deliveryEstimate: '',
					id: 'flat_rate:14',
					displayName: 'CA Flat rate',
				},
				{
					amount: 0,
					deliveryEstimate: '',
					id: 'free_shipping:13',
					displayName: 'Free shipping',
				},
			] );
		} );

		it( 'keeps the selected rate and the first eight alternatives in the wallet', () => {
			const choices = Array.from( { length: 9 }, ( _, index ) =>
				shippingRate( `flat_rate:${ index + 1 }` )
			);
			choices.push(
				shippingRate( 'free_shipping:1', {
					name: 'Free shipping',
					selected: true,
				} )
			);

			const rates = transformCartDataForShippingRates(
				shippingRatesCart( choices )
			);

			expect( rates.map( ( rate ) => rate.id ) ).toStrictEqual( [
				'free_shipping:1',
				'flat_rate:1',
				'flat_rate:2',
				'flat_rate:3',
				'flat_rate:4',
				'flat_rate:5',
				'flat_rate:6',
				'flat_rate:7',
				'flat_rate:8',
			] );
			expect( rates[ 0 ] ).toStrictEqual( {
				amount: 0,
				deliveryEstimate: '',
				id: 'free_shipping:1',
				displayName: 'Free shipping',
			} );
		} );

		it( 'transforms shipping options for local pickup', () => {
			const pickup = shippingRate( 'pickup_location:1', {
				name: 'Local pickup &#8211; options coming from WooCommerce Blocks (Australian warehouse)',
				meta_data: [
					{ key: 'pickup_location', value: 'Australian warehouse' },
					{
						key: 'pickup_address',
						value: '42 Wallaby Way, Sydney New South Wales 200, Australia',
					},
					{ key: 'pickup_details', value: 'Ask for P. Sherman' },
				],
			} );

			expect(
				transformCartDataForShippingRates(
					shippingRatesCart( [ pickup ] )
				)
			).toStrictEqual( [
				{
					amount: 0,
					deliveryEstimate:
						'42 Wallaby Way, Sydney New South Wales 200, Australia - Ask for P. Sherman',
					id: 'pickup_location:1',
					displayName:
						'Local pickup – options coming from WooCommerce Blocks (Australian warehouse)',
				},
			] );
		} );
	} );
} );
