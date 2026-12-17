/**
 * External dependencies
 */
import React from 'react';
import { createRegistry, RegistryProvider } from '@wordpress/data';
import { store as coreStore } from '@wordpress/core-data';
import { act, render, screen, fireEvent } from '@testing-library/react';

/**
 * Internal dependencies
 */
import {
	createSettingsRegistry,
	getCurrentEntityName,
	getSettingsRegistry,
} from '../settings-registry';
import { SETTINGS_STORE_NAME } from '../../data/store-names';
import AppleGooglePayExpressCheckoutItem from '../../settings/express-checkout/apple-google-pay-item';
import { createDraftStore, draftStoreName } from '../subpages/draft';

// WordPress loads one `wp-data` script, whose `subscribe` can listen to one store. Resolve the copy
// that core-data uses, as the project's own copy is older and always listens to every store.
jest.mock( '@wordpress/data', () => {
	const { createRequire } = jest.requireActual( 'node:module' );
	return jest.requireActual(
		createRequire( require.resolve( '@wordpress/core-data' ) ).resolve(
			'@wordpress/data'
		)
	);
} );

const entity = [ 'woo_settings_payments', 'woopayments', 'woopayments' ];
const saved = {
	id: 'woopayments',
	enabled_payment_method_ids: [ 'card', 'ideal', 'klarna' ],
	is_payment_request_enabled: true,
	is_woopay_enabled: true,
};

const setup = () => {
	const parent = createRegistry();
	parent.register( coreStore );
	parent.dispatch( coreStore ).addEntities( [
		{
			kind: entity[ 0 ],
			name: entity[ 1 ],
			key: 'id',
			baseURL: '/test/settings',
		},
	] );
	parent
		.dispatch( coreStore )
		.receiveEntityRecords( entity[ 0 ], entity[ 1 ], saved );
	return { parent, registry: createSettingsRegistry( parent ) };
};

it( 'writes existing payment-method actions into the entity without changing the saved record', () => {
	const { parent, registry } = setup();
	registry
		.dispatch( SETTINGS_STORE_NAME )
		.updateUnselectedPaymentMethod( 'ideal' );
	expect(
		parent.select( coreStore ).getEntityRecordEdits( ...entity )
	).toEqual( { enabled_payment_method_ids: [ 'card', 'klarna' ] } );
	expect( parent.select( coreStore ).getEntityRecord( ...entity ) ).toEqual(
		saved
	);
	expect(
		registry.select( SETTINGS_STORE_NAME ).getEnabledPaymentMethodIds()
	).toEqual( [ 'card', 'klarna' ] );
	parent.dispatch( coreStore ).editEntityRecord( ...entity, saved );
	expect( registry.select( SETTINGS_STORE_NAME ).isDirty() ).toBe( false );
} );

it( 'reuses the real express component and reacts to the shared Discard operation', () => {
	const { parent, registry } = setup();
	render(
		<RegistryProvider value={ registry }>
			<ul>
				<AppleGooglePayExpressCheckoutItem />
			</ul>
		</RegistryProvider>
	);
	const checkbox = screen.getByRole( 'checkbox' );
	expect( checkbox ).toBeChecked();
	fireEvent.click( checkbox );
	expect(
		parent.select( coreStore ).getEntityRecordEdits( ...entity )
	).toEqual( { is_payment_request_enabled: false } );
	expect( checkbox ).not.toBeChecked();
	act( () => {
		parent.dispatch( coreStore ).editEntityRecord( ...entity, saved );
	} );
	expect( checkbox ).toBeChecked();
	expect(
		screen.getByRole( 'link', { name: /Customize/ } )
	).toBeInTheDocument();
} );

it( 'reads and writes a sub-page draft instead of the entity', () => {
	const subPage = 'woopayments/woopay';
	const parent = createRegistry();
	parent.register( coreStore );
	// The sub-page form and the existing controls come from different bundles, and share this store.
	parent.register( createDraftStore() );
	parent.dispatch( coreStore ).addEntities( [
		{
			kind: entity[ 0 ],
			name: subPage,
			key: 'id',
			baseURL: '/test/settings',
		},
	] );
	parent.dispatch( coreStore ).receiveEntityRecords( entity[ 0 ], subPage, {
		...saved,
		payment_request_button_theme: 'dark',
	} );
	const registry = createSettingsRegistry( parent, subPage );
	// The adapter's own subscription, which the existing controls' hooks listen to.
	const listener = jest.fn();
	registry.stores[ SETTINGS_STORE_NAME ].subscribe( listener );

	// Such as the button preview, while the merchant changes the button theme.
	parent
		.dispatch( draftStoreName )
		.editDraft( subPage, { payment_request_button_theme: 'light' }, saved );

	expect( listener ).toHaveBeenCalled();
	expect(
		registry.select( SETTINGS_STORE_NAME ).getPaymentRequestButtonTheme()
	).toBe( 'light' );

	// A sub-page keeps edits made during a save as unsaved changes.
	parent.dispatch( draftStoreName ).setDraftSaving( subPage, true );
	registry.dispatch( SETTINGS_STORE_NAME ).updateIsWooPayEnabled( false );

	expect( parent.select( draftStoreName ).getDraft( subPage ).edits ).toEqual(
		{
			payment_request_button_theme: 'light',
			is_woopay_enabled: false,
		}
	);
	expect(
		parent
			.select( coreStore )
			.getEntityRecordEdits( entity[ 0 ], subPage, 'woopayments' )
	).toBeUndefined();
} );

it( 'reuses one adapter per registry and page', () => {
	const { parent } = setup();

	expect( getSettingsRegistry( parent, 'woopayments/woopay' ) ).toBe(
		getSettingsRegistry( parent, 'woopayments/woopay' )
	);
	expect( getSettingsRegistry( parent, 'woopayments/woopay' ) ).not.toBe(
		getSettingsRegistry( parent, 'woopayments/amazon-pay' )
	);
} );

describe( 'getCurrentEntityName', () => {
	const { location } = window;
	afterEach( () => {
		window.history.replaceState( {}, '', location.href );
	} );

	it.each( [
		[ '/settings/payments/woopayments', 'woopayments' ],
		[ '/settings/payments/woopayments/woopay', 'woopayments/woopay' ],
		[ '/settings/payments/woopayments/woopay/', 'woopayments/woopay' ],
	] )( 'reads %s as %s', ( path, name ) => {
		window.history.replaceState(
			{},
			'',
			`/wp-admin/admin.php?page=wc-settings-screen-wp-admin&p=${ encodeURIComponent(
				path
			) }`
		);
		expect( getCurrentEntityName() ).toBe( name );
	} );
} );
