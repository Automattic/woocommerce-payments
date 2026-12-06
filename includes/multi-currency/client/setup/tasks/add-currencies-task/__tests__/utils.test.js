/**
 * Internal dependencies
 */
import {
	ConcatenateCurrencyStrings,
	StringRepresentationOfCurrency,
} from '../utils';

const availableCurrencies = {
	USD: {
		code: 'USD',
		rate: 1,
		name: 'United States (US) dollar',
		id: 'usd',
		is_default: true,
		flag: '🇺🇸',
		symbol: '$',
	},
	CAD: {
		code: 'CAD',
		rate: '1.206823',
		name: 'Canadian dollar',
		id: 'cad',
		is_default: false,
		flag: '🇨🇦',
		symbol: '$',
	},
	GBP: {
		code: 'GBP',
		rate: '0.708099',
		name: 'Pound sterling',
		id: 'gbp',
		is_default: false,
		flag: '🇬🇧',
		symbol: '£',
	},
	EUR: {
		code: 'EUR',
		rate: '0.826381',
		name: 'Euro',
		id: 'eur',
		is_default: false,
		flag: '🇪🇺',
		symbol: '€',
	},
	AED: {
		code: 'AED',
		rate: '3.6732',
		name: 'United Arab Emirates dirham',
		id: 'aed',
		is_default: false,
		flag: '🇦🇪',
		symbol: 'د.إ',
	},
	CDF: {
		code: 'CDF',
		rate: '2000',
		name: 'Congolese franc',
		id: 'cdf',
		is_default: false,
		flag: '🇨🇩',
		symbol: 'Fr',
	},
	AUD: {
		code: 'AUD',
		rate: 1.79,
		name: 'Australian dollar',
		id: 'aud',
		is_default: false,
		flag: '🇦🇺',
		symbol: '$',
	},
	JPY: {
		code: 'JPY',
		rate: 1,
		name: 'Japanese yen',
		id: 'jpy',
		is_default: false,
		flag: '🇯🇵',
		symbol: '¥',
	},
	INR: {
		code: 'INR',
		rate: 1,
		name: 'Indian rupee',
		id: 'inr',
		is_default: false,
		flag: '🇮🇳',
		symbol: '₹',
		is_zero_decimal: false,
		last_updated: 1630070442,
	},
	DKK: {
		code: 'DKK',
		rate: '6.144615',
		name: 'Danish krone',
		id: 'dkk',
		is_default: false,
		flag: '🇩🇰',
		symbol: 'DKK',
	},
	BIF: {
		code: 'BIF',
		rate: '1974',
		name: 'Burundian franc',
		id: 'bif',
		is_default: false,
		flag: '🇧🇮',
		symbol: 'Fr',
	},
	CLP: {
		code: 'CLP',
		rate: '706.8',
		name: 'Chilean peso',
		id: 'clp',
		is_default: false,
		flag: '🇨🇱',
		symbol: '$',
	},
};

describe( 'Multi-currency setup utility functions', () => {
	it( 'should represent the currencies correctly', () => {
		const labels = [
			[ availableCurrencies.USD, 'United States (US) dollar ($ USD)' ],
			[ availableCurrencies.JPY, 'Japanese yen (¥ JPY)' ],
			[ availableCurrencies.DKK, 'Danish krone (DKK)' ],
			[ availableCurrencies.EUR, 'Euro (€ EUR)' ],
			[ availableCurrencies.CLP, 'Chilean peso ($ CLP)' ],
			[ undefined, '' ],
		];
		for ( const [ currency, expected ] of labels ) {
			expect( StringRepresentationOfCurrency( currency ) ).toBe(
				expected
			);
		}
	} );

	it( 'should concatenate the string representations right', () => {
		const cases = [
			[ [], '' ],
			[ [ 'USD' ], 'United States (US) dollar ($ USD)' ],
			[
				[ 'USD', 'CAD' ],
				'United States (US) dollar ($ USD) and Canadian dollar ($ CAD)',
			],
			[
				[ 'USD', 'CAD', 'GBP' ],
				'United States (US) dollar ($ USD) and Canadian dollar ($ CAD)',
			],
			[
				[ 'USD', 'CAD', 'GBP', 'EUR' ],
				'United States (US) dollar ($ USD), Canadian dollar ($ CAD), and Euro (€ EUR)',
			],
		];
		for ( const [ codes, expected ] of cases ) {
			const currencies = Object.fromEntries(
				Object.entries( availableCurrencies ).map(
					( [ code, currency ] ) => [ code, { ...currency } ]
				)
			);
			expect(
				ConcatenateCurrencyStrings( codes, 'GBP', currencies )
			).toBe( expected );
			expect( currencies ).toStrictEqual( availableCurrencies );
		}
	} );
} );
