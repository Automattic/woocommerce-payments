/**
 * Internal dependencies
 */
import { getCrumbs, getSubPage } from '../pages';
import { route } from '../route';

const mainPage = {
	name: 'woopayments',
	label: 'WooPayments settings',
};
const woopay = {
	name: 'woopayments/woopay',
	label: 'WooPay',
};

const originalConfig = ( global as Record< string, unknown > )
	.wcpaySettingsScreenConfig;

beforeEach( () => {
	( global as Record< string, unknown > ).wcpaySettingsScreenConfig = {
		kind: 'woo_settings_payments',
		baseURL: '/wc/v3/payments/settings-dataform',
		recordId: 'woopayments',
		entities: [ mainPage, woopay ],
		fraudRulesUrl: '',
	};
} );

afterEach( () => {
	( global as Record< string, unknown > ).wcpaySettingsScreenConfig =
		originalConfig;
} );

describe( 'getSubPage', () => {
	it( 'finds a sub-page by its path below the main page', () => {
		expect( getSubPage( 'woopay' ) ).toBe( woopay );
	} );

	it.each( [ undefined, '', 'nope', 'woopayments' ] )(
		'finds no sub-page for %p',
		( path ) => {
			expect( getSubPage( path ) ).toBeUndefined();
		}
	);
} );

describe( 'route', () => {
	it( 'opens a registered sub-page', () => {
		expect( () =>
			route.beforeLoad( { params: { subpage: 'woopay' } } )
		).not.toThrow();
	} );

	it( 'shows "not found" for an unknown sub-page', () => {
		let thrown: unknown;
		try {
			route.beforeLoad( { params: { subpage: 'nope' } } );
		} catch ( error ) {
			thrown = error;
		}
		expect( thrown ).toMatchObject( { isNotFound: true } );
	} );

	it( 'returns the sub-page label as route title and undefined for unknown sub-pages', () => {
		expect( route.title( { params: { subpage: 'woopay' } } ) ).toBe(
			'WooPay'
		);
		expect(
			route.title( { params: { subpage: 'nope' } } )
		).toBeUndefined();
	} );
} );

it( 'links the breadcrumbs to the classic Payments settings and the main page', () => {
	expect(
		getCrumbs( woopay, 'https://example.com/wp-admin/admin.php?page=x' )
	).toEqual( [
		{
			label: 'Payments',
			to: 'https://example.com/wp-admin/admin.php?page=wc-settings&tab=checkout',
		},
		{
			label: 'WooPayments settings',
			to: '/settings/payments/woopayments',
		},
		{ label: 'WooPay' },
	] );
} );
