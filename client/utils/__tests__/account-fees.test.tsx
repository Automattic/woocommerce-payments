/**
 * External dependencies
 */
import React from 'react';
import { getDefaultNormalizer, render, within } from '@testing-library/react';

/**
 * Internal dependencies
 */
import {
	formatAccountFeesDescription,
	formatMethodFeesDescription,
	formatMethodFeesTooltip,
	getCurrentBaseFee,
	getMethodFeeDetails,
} from '../account-fees';
import { createSiteTimezoneSetter } from 'jest-utils/site-timezone';
import { overrideProperty } from 'jest-utils/browser-state';
import { BaseFee, DiscountFee, FeeStructure } from 'wcpay/types/fees';

const { toBeVisible } = jest.requireActual< {
	toBeVisible: ( element: HTMLElement ) => { pass: boolean };
} >( '@testing-library/jest-dom/matchers' );

function getVisibleText( element: Element ) {
	const walker = document.createTreeWalker( element, NodeFilter.SHOW_TEXT );
	const text = [];
	for ( let node = walker.nextNode(); node; node = walker.nextNode() ) {
		if ( node.parentElement && toBeVisible( node.parentElement ).pass ) {
			text.push( node.textContent );
		}
	}
	return getDefaultNormalizer()( text.join( '' ) );
}

declare const global: {
	wcpaySettings: {
		accountStatus?: { country: string };
		connect?: { country: string };
	};
};

const mockAccountFees = (
	base: BaseFee,
	discounts = [] as Array< any >
): FeeStructure => {
	const result = {
		base: base,
		discount: [],
		additional: {
			percentage_rate: 0,
			fixed_rate: 0,
			currency: 'USD',
		},
		fx: {
			percentage_rate: 0,
			fixed_rate: 0,
			currency: 'USD',
		},
	} as FeeStructure;

	for ( const index in discounts ) {
		const providedDiscount = discounts[ index ];
		const constructedDiscount = {
			discount: providedDiscount.discount || 0,
			fixed_rate: providedDiscount.fixed_rate || 0,
			percentage_rate: providedDiscount.percentage_rate || 0,
			end_time: providedDiscount.end_time || null,
			volume_allowance: providedDiscount.volume_allowance || null,
			volume_currency: providedDiscount.volume_currency || null,
			current_volume: providedDiscount.current_volume || null,
			currency: 'USD',
		} as DiscountFee;
		result.discount.push( constructedDiscount );
	}

	return result;
};

describe( 'Account fees utility functions', () => {
	let restoreSettings: () => void;
	let promotionFees: Pick<
		typeof import( '../account-fees' ),
		'getDiscountBadgeText' | 'getDiscountTooltipText'
	>;

	beforeAll( () => {
		// The promotion copy uses WordPress date settings, which also change
		// Moment locale data. The rendered fee utilities use the regular renderer.
		jest.isolateModules( () => {
			const setSiteTimezone = createSiteTimezoneSetter();
			setSiteTimezone( {
				string: 'America/New_York',
				offset: '-5',
				abbr: 'EST',
			} );
			promotionFees = jest.requireActual( '../account-fees' );
		} );
	} );

	beforeEach( () => {
		restoreSettings = overrideProperty( window, 'wcpaySettings', {
			accountStatus: { country: 'US' },
			connect: { country: 'US' },
			zeroDecimalCurrencies: [],
			dateFormat: 'M j, Y',
			timeFormat: 'g:i a',
			currencyData: {
				US: {
					code: 'USD',
					symbol: '$',
					symbolPosition: 'left',
					thousandSeparator: ',',
					decimalSeparator: '.',
					precision: 2,
				},
				DE: {
					code: 'EUR',
					symbol: '€',
					symbolPosition: 'left',
					thousandSeparator: ',',
					decimalSeparator: '.',
					precision: 2,
				},
			},
		} );
	} );

	afterEach( () => {
		restoreSettings();
	} );

	describe( 'getCurrentBaseFee()', () => {
		it( 'returns first discount regardless of amount', () => {
			const accountFees = mockAccountFees(
				{
					percentage_rate: 0.123,
					fixed_rate: 456.78,
					currency: 'USD',
				},
				[ { discount: 0.1 }, { discount: 0.2 } ]
			);

			expect( getCurrentBaseFee( accountFees ) ).toEqual(
				accountFees.discount[ 0 ]
			);
		} );

		it( 'returns base if no discounts are present', () => {
			const accountFees = mockAccountFees( {
				percentage_rate: 0.123,
				fixed_rate: 456.78,
				currency: 'USD',
			} );
			expect( getCurrentBaseFee( accountFees ) ).toEqual(
				accountFees.base
			);
		} );
	} );

	describe( 'formatAccountFeesDescription()', () => {
		it( 'uses default formats if none specified', () => {
			const accountFees = mockAccountFees( {
				percentage_rate: 0.123,
				fixed_rate: 456.78,
				currency: 'USD',
			} );
			expect( formatAccountFeesDescription( accountFees ) ).toEqual(
				'12.3% + $4.57 per transaction'
			);
		} );

		it( 'uses first discount regardless of discounted amount', () => {
			const accountFees = mockAccountFees(
				{
					percentage_rate: 0.123,
					fixed_rate: 456.78,
					currency: 'USD',
				},
				[ { discount: 0.1 }, { discount: 0.2 } ]
			);

			expect( formatAccountFeesDescription( accountFees ) ).toEqual(
				<>
					<s>12.3% + $4.57 per transaction</s> 11.07% + $4.11 per
					transaction (10% discount)
				</>
			);
		} );

		it( 'uses percentage and fixed rate from discount object if no discount amount is available', () => {
			const accountFees = mockAccountFees(
				{
					percentage_rate: 0.123,
					fixed_rate: 456.78,
					currency: 'USD',
				},
				[ { percentage_rate: 12.3, fixed_rate: 4567.8 } ]
			);

			expect( formatAccountFeesDescription( accountFees ) ).toEqual(
				<>
					<s>12.3% + $4.57 per transaction</s> 1230% + $45.68 per
					transaction
				</>
			);
		} );

		it( 'uses discount amount if both it and percentage and fixed rate are available', () => {
			const accountFees = mockAccountFees(
				{
					percentage_rate: 0.123,
					fixed_rate: 456.78,
					currency: 'USD',
				},
				[ { discount: 0.1 } ]
			);

			expect( formatAccountFeesDescription( accountFees ) ).toEqual(
				<>
					<s>12.3% + $4.57 per transaction</s> 11.07% + $4.11 per
					transaction (10% discount)
				</>
			);
		} );

		it( 'does not return discount percentage if discount format is empty', () => {
			const accountFees = mockAccountFees(
				{
					percentage_rate: 0.123,
					fixed_rate: 456.78,
					currency: 'USD',
				},
				[ { discount: 0.1 } ]
			);

			expect(
				formatAccountFeesDescription( accountFees, { discount: '' } )
			).toEqual(
				<>
					<s>12.3% + $4.57 per transaction</s> 11.07% + $4.11 per
					transaction
				</>
			);
		} );

		it( 'only describes discount if it is different than base fee', () => {
			const accountFees = mockAccountFees(
				{
					percentage_rate: 0.123,
					fixed_rate: 456.78,
					currency: 'USD',
				},
				[ { percentage_rate: 0.123, fixed_rate: 456.78 } ]
			);

			expect( formatAccountFeesDescription( accountFees ) ).toEqual(
				'12.3% + $4.57 per transaction'
			);
		} );

		it( 'uses custom formats', () => {
			const accountFees = mockAccountFees(
				{
					percentage_rate: 0.123,
					fixed_rate: 456.78,
					currency: 'USD',
				},
				[ { discount: 0.1 }, { discount: 0.2 } ]
			);

			expect(
				formatAccountFeesDescription( accountFees, {
					fee: 'perc: %1$f fixed: %2$s',
					discount: 'disc perc: %f',
				} )
			).toEqual(
				<>
					<s>perc: 12.3 fixed: $4.57</s> perc: 11.07 fixed: $4.11 disc
					perc: 10
				</>
			);
		} );

		it( 'displays the base and discounted fee in the fee currency', () => {
			const accountFees = mockAccountFees(
				{
					percentage_rate: 0.123,
					fixed_rate: 456.78,
					currency: 'EUR',
				},
				[ { discount: 0.1 } ]
			);

			const { container } = render(
				formatAccountFeesDescription( accountFees )
			);

			expect( getVisibleText( container ) ).toBe(
				'12.3% + €4.57 per transaction 11.07% + €4.11 per transaction (10% discount)'
			);
		} );
	} );

	describe( 'formatMethodFeesDescription()', () => {
		it( 'returns fees in short format', () => {
			const methodFees = mockAccountFees( {
				percentage_rate: 0.123,
				fixed_rate: 456.78,
				currency: 'USD',
			} );

			expect( formatMethodFeesDescription( methodFees ) ).toEqual(
				'From 12.3% + $4.57'
			);
		} );

		it( 'returns discounted fees in short format (no discount % or base fee)', () => {
			const methodFees = mockAccountFees(
				{
					percentage_rate: 0.123,
					fixed_rate: 456.78,
					currency: 'USD',
				},
				[ { discount: 0.1 }, { discount: 0.2 } ]
			);

			expect( formatMethodFeesDescription( methodFees ) ).toEqual(
				<>From 11.07% + $4.11</>
			);
		} );

		it( 'returns "missing fees" if no fees are supplied', () => {
			expect( formatMethodFeesDescription( undefined ) ).toEqual(
				'missing fees'
			);
		} );
	} );

	describe( 'formatMethodFeesTooltip()', () => {
		it( 'displays base percentage and fixed fee - no custom fee nor discount', () => {
			const methodFees = mockAccountFees( {
				percentage_rate: 0.123,
				fixed_rate: 456.78,
				currency: 'USD',
			} );

			methodFees.additional = {
				percentage_rate: 0.01,
				fixed_rate: 0,
				currency: 'USD',
			};

			methodFees.fx = {
				percentage_rate: 0.01,
				fixed_rate: 0,
				currency: 'USD',
			};

			const { container } = render(
				formatMethodFeesTooltip( methodFees )
			);

			expect( container ).toMatchSnapshot();
		} );

		it( 'displays base fee, when only promo discount without percentage or fixed', () => {
			const methodFees = mockAccountFees(
				{
					percentage_rate: 0.123,
					fixed_rate: 456.78,
					currency: 'USD',
				},
				[ { discount: 0.2 } ]
			);

			methodFees.additional = {
				percentage_rate: 0.01,
				fixed_rate: 0,
				currency: 'USD',
			};

			methodFees.fx = {
				percentage_rate: 0.01,
				fixed_rate: 0,
				currency: 'USD',
			};

			const { container } = render(
				formatMethodFeesTooltip( methodFees )
			);

			expect( container ).toMatchSnapshot();
		} );
	} );

	describe( 'getMethodFeeDetails()', () => {
		const baseFee = {
			percentage_rate: 0.029,
			fixed_rate: 30,
			currency: 'USD',
		};
		const internationalFee = {
			percentage_rate: 0.015,
			fixed_rate: 0,
			currency: 'USD',
		};
		const fxFee = {
			percentage_rate: 0.01,
			fixed_rate: 0,
			currency: 'USD',
		};
		const noFee = { percentage_rate: 0, fixed_rate: 0, currency: 'USD' };

		const mockMethodFees = (
			{ additional = noFee, fx = noFee } = {},
			discounts: Array< any > = []
		): FeeStructure => ( {
			...mockAccountFees( baseFee, discounts ),
			additional,
			fx,
		} );

		it( 'lists the base fee, each additional fee and the total', () => {
			const details = getMethodFeeDetails(
				mockMethodFees( { additional: internationalFee, fx: fxFee } )
			);

			expect( details.baseFee ).toBe( '2.9% + $0.30' );
			expect( details.additionalFees ).toEqual( [
				{
					id: 'international',
					label: 'International payment method fee',
					fee: '1.5%',
				},
				{
					id: 'currency-conversion',
					label: 'Currency conversion fee',
					fee: '1%',
				},
			] );
			expect( details.total ).toBe( '5.4% + $0.30' );
		} );

		it( 'applies a discount to the base and international fees but not to the currency conversion fee', () => {
			const details = getMethodFeeDetails(
				mockMethodFees( { additional: internationalFee, fx: fxFee }, [
					{ discount: 0.5 },
				] )
			);

			expect( details.baseFee ).toBe( '1.45% + $0.15' );
			expect( details.additionalFees.map( ( { fee } ) => fee ) ).toEqual(
				[ '0.75%', '1%' ]
			);
			expect( details.total ).toBe( '3.2% + $0.15' );
		} );

		it( 'leaves out a currency conversion fee of zero', () => {
			const details = getMethodFeeDetails(
				mockMethodFees( { additional: internationalFee } )
			);

			expect( details.additionalFees.map( ( { id } ) => id ) ).toEqual( [
				'international',
			] );
			expect( details.total ).toBe( '4.4% + $0.30' );
		} );

		it( 'leaves out an international payment method fee of zero', () => {
			const details = getMethodFeeDetails(
				mockMethodFees( { fx: fxFee } )
			);

			expect( details.additionalFees.map( ( { id } ) => id ) ).toEqual( [
				'currency-conversion',
			] );
		} );

		it( 'uses custom pricing as the base fee, as the fee text does', () => {
			const fees = mockMethodFees( { additional: internationalFee }, [
				{ percentage_rate: 0.02, fixed_rate: 20 },
			] );

			expect( getMethodFeeDetails( fees ).baseFee ).toBe( '2% + $0.20' );
			expect(
				render( <>{ formatMethodFeesDescription( fees ) }</> ).container
					.textContent
			).toBe( 'From 2% + $0.20' );
			expect(
				getMethodFeeDetails( fees, { matchClassicTooltip: true } )
					.baseFee
			).toBe( '2.9% + $0.30' );
		} );

		it( 'applies a discount whose entry repeats the base fee', () => {
			const fees = mockMethodFees( { additional: internationalFee }, [
				{ ...baseFee, discount: 0.5 },
			] );

			const details = getMethodFeeDetails( fees );
			expect( details.baseFee ).toBe( '1.45% + $0.15' );
			expect( details.additionalFees.map( ( { fee } ) => fee ) ).toEqual(
				[ '0.75%' ]
			);
		} );

		it( 'leaves out an international fee that a full discount waives', () => {
			const fees = mockMethodFees(
				{ additional: internationalFee, fx: fxFee },
				[ { discount: 1 } ]
			);

			expect(
				getMethodFeeDetails( fees ).additionalFees.map(
					( { id } ) => id
				)
			).toEqual( [ 'currency-conversion' ] );
			expect(
				getMethodFeeDetails( fees, {
					matchClassicTooltip: true,
				} ).additionalFees.map( ( { fee } ) => fee )
			).toEqual( [ '0%', '1%' ] );
		} );

		it( 'shows a total of zero as 0% when a discount waives every fee', () => {
			const fees = mockMethodFees( { additional: internationalFee }, [
				{ discount: 1 },
			] );

			expect( getMethodFeeDetails( fees ).total ).toBe( '0%' );
			expect(
				getMethodFeeDetails( fees, { matchClassicTooltip: true } ).total
			).toBe( '' );
		} );

		it( 'shows a base fee of zero as 0%', () => {
			const fees = mockMethodFees( {}, [
				{ percentage_rate: 0, fixed_rate: 0 },
			] );

			expect( getMethodFeeDetails( fees ).baseFee ).toBe( '0%' );
		} );

		it( 'has no additional fees when only the base fee applies', () => {
			const details = getMethodFeeDetails( mockMethodFees() );

			expect( details.additionalFees ).toEqual( [] );
			expect( details.total ).toBe( '2.9% + $0.30' );
		} );
	} );

	describe( 'formatMethodFeesTooltip() country fee links', () => {
		const renderTooltipForCountry = ( country: string ) => {
			global.wcpaySettings = {
				...global.wcpaySettings,
				accountStatus: { country },
			};

			return render(
				formatMethodFeesTooltip(
					mockAccountFees( {
						percentage_rate: 0.123,
						fixed_rate: 456.78,
						currency: 'USD',
					} )
				)
			);
		};

		it( 'links a United Kingdom merchant to the united-kingdom fee section', () => {
			const { container } = renderTooltipForCountry( 'GB' );

			expect(
				within( container ).getByRole( 'link', {
					name: /Learn more/i,
				} )
			).toHaveAttribute(
				'href',
				'https://woocommerce.com/document/woopayments/fees/#united-kingdom'
			);
		} );

		it( 'links a Swedish merchant to the sweden fee section', () => {
			const { container } = renderTooltipForCountry( 'SE' );

			expect(
				within( container ).getByRole( 'link', {
					name: /Learn more/i,
				} )
			).toHaveAttribute(
				'href',
				'https://woocommerce.com/document/woopayments/fees/#sweden'
			);
		} );

		it( 'links an account in an unmapped country to the fees page with no anchor', () => {
			const { container } = renderTooltipForCountry( 'BR' );

			expect(
				within( container ).getByRole( 'link', {
					name: /Learn more/i,
				} )
			).toHaveAttribute(
				'href',
				'https://woocommerce.com/document/woopayments/fees/'
			);
		} );

		it( 'follows the account country when the store base country differs', () => {
			// The fees rendered above the link come from the account, so the
			// link has to describe the account's country. A store that changed
			// its base country after onboarding would otherwise read one
			// country's rates under a link promising another's.
			global.wcpaySettings = {
				...global.wcpaySettings,
				connect: { country: 'GB' },
				accountStatus: { country: 'US' },
			};

			const { container } = render(
				formatMethodFeesTooltip(
					mockAccountFees( {
						percentage_rate: 0.123,
						fixed_rate: 456.78,
						currency: 'USD',
					} )
				)
			);

			expect(
				within( container ).getByRole( 'link', {
					name: /Learn more/i,
				} )
			).toHaveAttribute(
				'href',
				'https://woocommerce.com/document/woopayments/fees/#united-states'
			);
		} );

		it( 'still offers the fees page when the account country is unknown', () => {
			// The cached account can carry fees while erroring out of a
			// status, leaving no country. Fees are on screen, so the link
			// that explains them should be too.
			global.wcpaySettings = {
				...global.wcpaySettings,
				accountStatus: undefined,
			};

			const { container } = render(
				formatMethodFeesTooltip(
					mockAccountFees( {
						percentage_rate: 0.123,
						fixed_rate: 456.78,
						currency: 'USD',
					} )
				)
			);

			expect(
				within( container ).getByRole( 'link', {
					name: /Learn more/i,
				} )
			).toHaveAttribute(
				'href',
				'https://woocommerce.com/document/woopayments/fees/'
			);
			expect(
				container.querySelector( '.wcpay-fees-tooltip__hint-text' )
					?.textContent
			).toMatch( /Learn more.* about WooPayments Fees$/ );
		} );
	} );

	describe( 'getDiscountBadgeText()', () => {
		it( 'returns discount percentage with end date when end_time is provided', () => {
			const discountFee: DiscountFee = {
				discount: 0.5,
				end_time: '2026-02-27 04:20:49',
				volume_allowance: null,
				volume_currency: null,
				current_volume: null,
				currency: 'USD',
				percentage_rate: 0,
				fixed_rate: 0,
			};

			const result = promotionFees.getDiscountBadgeText( discountFee );

			expect( result ).toBe( '50% off fees through Feb 26, 2026' );
		} );

		it( 'returns discount percentage without date when end_time is null', () => {
			const discountFee: DiscountFee = {
				discount: 0.25,
				end_time: null,
				volume_allowance: null,
				volume_currency: null,
				current_volume: null,
				currency: 'USD',
				percentage_rate: 0,
				fixed_rate: 0,
			};

			const result = promotionFees.getDiscountBadgeText( discountFee );

			expect( result ).toBe( '25% off fees' );
		} );

		it( 'returns empty string for zero discount', () => {
			const discountFee: DiscountFee = {
				discount: 0,
				end_time: null,
				volume_allowance: null,
				volume_currency: null,
				current_volume: null,
				currency: 'USD',
				percentage_rate: 0,
				fixed_rate: 0,
			};

			const result = promotionFees.getDiscountBadgeText( discountFee );

			expect( result ).toBe( '' );
		} );

		it( 'returns empty string for undefined discount', () => {
			const discountFee: DiscountFee = {
				end_time: null,
				volume_allowance: null,
				volume_currency: null,
				current_volume: null,
				currency: 'USD',
				percentage_rate: 0,
				fixed_rate: 0,
			};

			const result = promotionFees.getDiscountBadgeText( discountFee );

			expect( result ).toBe( '' );
		} );
	} );

	describe( 'getDiscountTooltipText()', () => {
		it( 'returns text with volume allowance and end time', () => {
			const discountFee: DiscountFee = {
				discount: 0.5,
				end_time: '2026-02-27 04:20:49',
				volume_allowance: 123456,
				volume_currency: 'usd',
				current_volume: null,
				currency: 'USD',
				percentage_rate: 0,
				fixed_rate: 0,
			};

			const result = promotionFees.getDiscountTooltipText( discountFee );

			expect( result ).toBe(
				'You are saving 50% on processing fees for the first $1,234.56 of total payment volume or through Feb 26, 2026.'
			);
		} );

		it( 'returns text with only volume allowance when end_time is null', () => {
			const discountFee: DiscountFee = {
				discount: 0.3,
				end_time: null,
				volume_allowance: 50250,
				volume_currency: 'usd',
				current_volume: null,
				currency: 'USD',
				percentage_rate: 0,
				fixed_rate: 0,
			};

			const result = promotionFees.getDiscountTooltipText( discountFee );

			expect( result ).toBe(
				'You are saving 30% on processing fees for the first $502.50 of total payment volume.'
			);
		} );

		it( 'returns text with only end time when volume_allowance is null', () => {
			const discountFee: DiscountFee = {
				discount: 0.2,
				end_time: '2026-02-27 04:20:49',
				volume_allowance: null,
				volume_currency: null,
				current_volume: null,
				currency: 'USD',
				percentage_rate: 0,
				fixed_rate: 0,
			};

			const result = promotionFees.getDiscountTooltipText( discountFee );

			expect( result ).toBe(
				'You are saving 20% on processing fees through Feb 26, 2026.'
			);
		} );

		it( 'returns basic text when neither volume_allowance nor end_time are provided', () => {
			const discountFee: DiscountFee = {
				discount: 0.15,
				end_time: null,
				volume_allowance: null,
				volume_currency: null,
				current_volume: null,
				currency: 'USD',
				percentage_rate: 0,
				fixed_rate: 0,
			};

			const result = promotionFees.getDiscountTooltipText( discountFee );

			expect( result ).toBe( 'You are saving 15% on processing fees.' );
		} );

		it( 'uses volume_currency when available, falls back to currency', () => {
			const discountFeeWithVolumeCurrency: DiscountFee = {
				discount: 0.1,
				end_time: null,
				volume_allowance: 10000,
				volume_currency: 'eur',
				current_volume: null,
				currency: 'USD',
				percentage_rate: 0,
				fixed_rate: 0,
			};

			expect(
				promotionFees.getDiscountTooltipText(
					discountFeeWithVolumeCurrency
				)
			).toBe(
				'You are saving 10% on processing fees for the first €100.00 of total payment volume.'
			);

			const discountFeeWithoutVolumeCurrency: DiscountFee = {
				discount: 0.1,
				end_time: null,
				volume_allowance: 10000,
				volume_currency: null,
				current_volume: null,
				currency: 'USD',
				percentage_rate: 0,
				fixed_rate: 0,
			};

			expect(
				promotionFees.getDiscountTooltipText(
					discountFeeWithoutVolumeCurrency
				)
			).toBe(
				'You are saving 10% on processing fees for the first $100.00 of total payment volume.'
			);
		} );
	} );
} );
