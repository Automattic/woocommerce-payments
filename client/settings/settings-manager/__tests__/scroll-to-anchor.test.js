/**
 * External dependencies
 */
import React from 'react';
import { render, screen } from '@testing-library/react';
import { getHistory } from '@woocommerce/navigation';
import { createRegistry, RegistryProvider } from '@wordpress/data';

/**
 * Internal dependencies
 */
import SettingsManager from '..';
import { store } from 'wcpay/data/settings';

jest.mock( '../../express-checkout', () => () => null );
jest.mock( '../../buy-now-pay-later-section', () => () => null );
jest.mock( '../../general-settings', () => () => null );
jest.mock( '../../transactions', () => () => null );
jest.mock( '../../deposits', () => () => null );
jest.mock( '../../advanced-settings', () => () => null );
jest.mock( '../../fraud-protection', () => () => null );
jest.mock( '../../save-settings-section', () => () => null );
jest.mock( '../../notification-settings', () => () => null );
jest.mock( '../../../vat/form-modal', () => () => null );
jest.mock( 'promotions/spotlight', () => () => null );

const renderSettingsManager = () => {
	const registry = createRegistry();
	registry.register( store );
	registry.dispatch( store ).finishResolution( 'getSettings', [] );
	render(
		<RegistryProvider value={ registry }>
			<SettingsManager />
		</RegistryProvider>
	);
};

describe( 'SettingsManager scrolling to the anchor', () => {
	const originalSettings = global.wcpaySettings;
	const originalBeforeUnload = window.onbeforeunload;
	const originalPath =
		window.location.pathname +
		window.location.search +
		window.location.hash;
	const originalHistoryState = window.history.state;
	const navigation = getHistory();
	const originalNavigationState = navigation.location.state;
	let scrollTo;

	beforeEach( () => {
		global.wcpaySettings = {
			accountStatus: {},
			dismissedDuplicateNotices: {},
		};
		scrollTo = jest.spyOn( window, 'scrollTo' ).mockImplementation();
	} );

	afterEach( () => {
		jest.restoreAllMocks();
		window.onbeforeunload = originalBeforeUnload;
		global.wcpaySettings = originalSettings;
		navigation.replace( originalPath, originalNavigationState );
		window.history.replaceState( originalHistoryState, '', originalPath );
	} );

	it( 'scrolls to the element in the anchor query arg', () => {
		navigation.replace( { search: '?anchor=%23payment-methods' } );
		jest.replaceProperty( window, 'pageYOffset', 120 );

		const getBoundingClientRect = Element.prototype.getBoundingClientRect;
		jest.spyOn(
			Element.prototype,
			'getBoundingClientRect'
		).mockImplementation( function () {
			if ( this.id === 'payment-methods' ) {
				return new DOMRect( 0, 340, 300, 150 );
			}
			return getBoundingClientRect.call( this );
		} );

		renderSettingsManager();

		expect( scrollTo ).toHaveBeenCalledTimes( 1 );
		expect( scrollTo ).toHaveBeenCalledWith( {
			top: 350,
			behavior: 'smooth',
		} );
	} );

	it( 'does not scroll when the anchor matches no element', () => {
		navigation.replace( { search: '?anchor=%23payment-method-nope' } );

		renderSettingsManager();

		expect(
			screen.getByRole( 'heading', {
				name: 'Payments accepted on checkout',
			} )
		).toBeVisible();
		expect( scrollTo ).not.toHaveBeenCalled();
	} );

	it( 'still renders when the anchor is not a valid selector', () => {
		navigation.replace( { search: '?anchor=%5B' } );

		renderSettingsManager();

		expect(
			screen.getByRole( 'heading', {
				name: 'Payments accepted on checkout',
			} )
		).toBeVisible();
		expect( scrollTo ).not.toHaveBeenCalled();
	} );
} );
