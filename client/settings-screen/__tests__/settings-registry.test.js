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
	getEntityTuple,
} from '../settings-registry';
import { SETTINGS_STORE_NAME } from '../../data/store-names';
import AppleGooglePayExpressCheckoutItem from '../../settings/express-checkout/apple-google-pay-item';

const entity = [ 'woo_settings_payments', 'woopayments', 'woopayments' ];
const saved = {
	id: 'woopayments',
	enabled_payment_method_ids: [ 'card', 'ideal', 'klarna' ],
	is_payment_request_enabled: true,
	is_woopay_enabled: true,
};

const setup = ( entityName = 'woopayments', record = saved ) => {
	const target = [ 'woo_settings_payments', entityName, 'woopayments' ];
	const parent = createRegistry();
	parent.register( coreStore );
	parent.dispatch( coreStore ).addEntities( [
		{
			kind: target[ 0 ],
			name: target[ 1 ],
			key: 'id',
			baseURL: '/test/settings',
		},
	] );
	parent
		.dispatch( coreStore )
		.receiveEntityRecords( target[ 0 ], target[ 1 ], record );
	return {
		parent,
		target,
		registry: createSettingsRegistry( parent, entityName ),
	};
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

it.each( [
	[
		'updateEnabledPaymentMethodIds',
		[ [ 'card' ] ],
		{ enabled_payment_method_ids: [ 'card' ] },
	],
	[
		'updateSelectedPaymentMethod',
		[ 'bancontact' ],
		{
			enabled_payment_method_ids: [
				'card',
				'ideal',
				'klarna',
				'bancontact',
			],
		},
	],
	[
		'updateIsPaymentRequestEnabled',
		[ false ],
		{ is_payment_request_enabled: false },
	],
	[ 'updateIsWooPayEnabled', [ false ], { is_woopay_enabled: false } ],
] )(
	'forwards %s to the core entity record',
	( actionName, args, expected ) => {
		const { parent, registry } = setup();
		registry.dispatch( SETTINGS_STORE_NAME )[ actionName ]( ...args );
		expect(
			parent.select( coreStore ).getEntityRecordEdits( ...entity )
		).toEqual( expected );
	}
);

it( 'ignores setters while the entity record is saving and exposes save and resolution state', () => {
	const { parent, registry } = setup();
	const originalSelect = parent.select.bind( parent );
	const saveError = new Error( 'Save failed' );
	let saving = true;

	jest.spyOn( parent, 'select' ).mockImplementation( ( storeName ) => {
		const selectors = originalSelect( storeName );
		if ( storeName !== coreStore ) {
			return selectors;
		}
		return {
			...selectors,
			isSavingEntityRecord: () => saving,
			getLastEntitySaveError: () => saveError,
		};
	} );

	expect( registry.select( SETTINGS_STORE_NAME ).isSavingSettings() ).toBe(
		true
	);
	expect( registry.select( SETTINGS_STORE_NAME ).getSavingError() ).toBe(
		saveError
	);
	expect( registry.select( SETTINGS_STORE_NAME ).isResolving() ).toBe( true );

	parent.dispatch( coreStore ).finishResolution( 'getEntityRecord', entity );
	expect( registry.select( SETTINGS_STORE_NAME ).isResolving() ).toBe(
		false
	);

	registry.dispatch( SETTINGS_STORE_NAME ).updateIsWooPayEnabled( false );
	expect(
		parent.select( coreStore ).getEntityRecordEdits( ...entity )
	).toBeUndefined();

	saving = false;
	registry.dispatch( SETTINGS_STORE_NAME ).updateIsWooPayEnabled( false );
	expect(
		parent.select( coreStore ).getEntityRecordEdits( ...entity )
	).toEqual( { is_woopay_enabled: false } );
} );

it( 'edits a non-default sub-page entity name against the shared record', () => {
	const { parent, target, registry } = setup( 'woopayments/woopay' );
	registry.dispatch( SETTINGS_STORE_NAME ).updateIsWooPayEnabled( false );
	expect(
		parent.select( coreStore ).getEntityRecordEdits( ...target )
	).toEqual( { is_woopay_enabled: false } );
} );

it( 'routes edits through setOnChange when provided so DataForm can clear saved notices', () => {
	const { parent, registry } = setup();
	const onChange = jest.fn();
	registry.setOnChange( onChange );

	registry.dispatch( SETTINGS_STORE_NAME ).updateIsWooPayEnabled( false );

	expect( onChange ).toHaveBeenCalledWith( { is_woopay_enabled: false } );
	expect(
		parent.select( coreStore ).getEntityRecordEdits( ...entity )
	).toBeUndefined();
} );

it( 'reads kind and recordId from wcpaySettingsScreenConfig', () => {
	const originalConfig = global.wcpaySettingsScreenConfig;
	try {
		global.wcpaySettingsScreenConfig = {
			kind: 'custom_kind',
			recordId: 'custom_id',
		};
		expect( getEntityTuple() ).toEqual( [
			'custom_kind',
			'custom_id',
			'custom_id',
		] );
		expect( getEntityTuple( 'custom_id/subpage' ) ).toEqual( [
			'custom_kind',
			'custom_id/subpage',
			'custom_id',
		] );
	} finally {
		global.wcpaySettingsScreenConfig = originalConfig;
	}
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
} );

describe( 'getCurrentEntityName', () => {
	const initialHref = window.location.href;
	afterEach( () => {
		window.history.replaceState( {}, '', initialHref );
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
