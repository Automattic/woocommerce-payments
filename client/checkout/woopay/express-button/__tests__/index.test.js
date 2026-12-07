/**
 * External dependencies
 */
import { screen, act, within } from '@testing-library/react';
import React from 'react';
import * as ReactDOMClient from 'react-dom/client';

/**
 * Internal dependencies
 */
import { getConfig } from 'utils/checkout';

const mockReact = React;
const mockReactDOMClient = ReactDOMClient;

jest.mock( 'utils/checkout', () => ( {
	getConfig: jest.fn(),
} ) );

jest.mock( 'tracks', () => ( {
	recordUserEvent: jest.fn(),
} ) );

jest.mock( '../preferred-card-fetch', () => ( {
	fetchPreferredCard: jest.fn().mockResolvedValue( null ),
} ) );

const CACHE_KEY = 'woopay_preferred_card';

const firePageLoad = () =>
	act( async () => {
		window.dispatchEvent( new Event( 'load' ) );
	} );

describe( 'renderWooPayExpressButton', () => {
	let addListener;
	let createRoot;
	let placeholder;
	let savedCard;

	beforeEach( () => {
		savedCard = localStorage.getItem( CACHE_KEY );
		localStorage.removeItem( CACHE_KEY );
		getConfig.mockImplementation(
			( key ) =>
				( {
					woopayButton: {
						type: 'default',
						theme: 'dark',
						height: '48',
					},
				} )[ key ]
		);
		addListener = jest.spyOn( window, 'addEventListener' );
		createRoot = jest.spyOn( ReactDOMClient, 'createRoot' );
		jest.isolateModules( () => {
			// Keep the same React runtime as the renderer across isolated page loads.
			jest.doMock( 'react', () => mockReact );
			jest.doMock( 'react-dom/client', () => mockReactDOMClient );
			require( '..' );
		} );
	} );

	afterEach( () => {
		try {
			for ( const [ type, listener ] of addListener.mock.calls ) {
				if ( type === 'load' ) {
					window.removeEventListener( type, listener );
				}
			}
			act( () => {
				for ( const { value: root } of createRoot.mock.results ) {
					root?.unmount();
				}
			} );
		} finally {
			addListener.mockRestore();
			createRoot.mockRestore();
			jest.dontMock( 'react' );
			jest.dontMock( 'react-dom/client' );
			getConfig.mockReset();
			placeholder?.remove();
			placeholder = undefined;
			if ( savedCard !== null ) {
				localStorage.setItem( CACHE_KEY, savedCard );
			} else {
				localStorage.removeItem( CACHE_KEY );
			}
		}
	} );

	test( 'render the button component in placeholder', async () => {
		placeholder = document.createElement( 'div' );
		placeholder.id = 'wcpay-woopay-button';
		document.body.appendChild( placeholder );

		await firePageLoad();

		expect(
			await within( placeholder ).findByRole( 'button', {
				name: 'WooPay',
			} )
		).toBeInTheDocument();
	} );

	test( 'should not render the express button component if placeholder is absent', async () => {
		await firePageLoad();

		expect(
			screen.queryByRole( 'button', { name: 'WooPay' } )
		).not.toBeInTheDocument();
		expect( createRoot ).not.toHaveBeenCalled();
	} );
} );
