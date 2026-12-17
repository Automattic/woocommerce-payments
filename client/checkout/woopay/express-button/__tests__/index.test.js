/**
 * External dependencies
 */
import { screen, act, within } from '@testing-library/react';
import React from 'react';
import ReactDOM from 'react-dom';
import * as ReactDOMClient from 'react-dom/client';

const mockReact = React;
const mockReactDOM = ReactDOM;
const mockReactDOMClient = ReactDOMClient;

jest.unmock( 'tracks' );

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
	let originalConfig;
	let originalJQuery;
	let cartChangeHandler;

	beforeEach( () => {
		originalJQuery = global.jQuery;
		// The module subscribes to cart and checkout updates on jQuery's ready.
		global.jQuery = ( callback ) =>
			callback( () => ( {
				on: ( events, handler ) => {
					cartChangeHandler = handler;
				},
				off: () => {},
			} ) );
		savedCard = localStorage.getItem( CACHE_KEY );
		localStorage.removeItem( CACHE_KEY );
		originalConfig = Object.getOwnPropertyDescriptor(
			window,
			'wcpayConfig'
		);
		window.wcpayConfig = {
			woopayButton: { type: 'default', theme: 'dark', height: '48' },
			isShopperTrackingEnabled: false,
		};
		addListener = jest.spyOn( window, 'addEventListener' );
		createRoot = jest.spyOn( ReactDOMClient, 'createRoot' );
		jest.isolateModules( () => {
			// Keep the same React runtime as the renderer across isolated page loads.
			jest.doMock( 'react', () => mockReact );
			jest.doMock( 'react-dom', () => mockReactDOM );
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
			global.jQuery = originalJQuery;
			addListener.mockRestore();
			createRoot.mockRestore();
			jest.dontMock( 'react' );
			jest.dontMock( 'react-dom' );
			jest.dontMock( 'react-dom/client' );
			if ( originalConfig ) {
				Object.defineProperty( window, 'wcpayConfig', originalConfig );
			} else {
				delete window.wcpayConfig;
			}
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

	test( 'keeps the button in place while a checkout update redraws it', async () => {
		placeholder = document.createElement( 'div' );
		placeholder.id = 'wcpay-woopay-button';
		document.body.appendChild( placeholder );
		await firePageLoad();
		await within( placeholder ).findByRole( 'button', { name: 'WooPay' } );

		// Outside act(), as in the browser: the button must be back before the handler returns.
		const actEnvironment = global.IS_REACT_ACT_ENVIRONMENT;
		global.IS_REACT_ACT_ENVIRONMENT = false;
		try {
			cartChangeHandler();
		} finally {
			global.IS_REACT_ACT_ENVIRONMENT = actEnvironment;
		}

		expect( createRoot ).toHaveBeenCalledTimes( 2 );
		expect(
			within( placeholder ).getByRole( 'button', { name: 'WooPay' } )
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
