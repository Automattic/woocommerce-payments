/**
 * External dependencies
 */
import { screen, act, within } from '@testing-library/react';
import $ from 'jquery';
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
const WOOPAY_HOST = 'https://pay.woo.test';

const firePageLoad = () =>
	act( async () => {
		window.dispatchEvent( new Event( 'load' ) );
	} );

const triggerCheckoutUpdateOutsideAct = () => {
	// Outside act(), as in the browser: the button must be back before the handler returns.
	const actEnvironment = global.IS_REACT_ACT_ENVIRONMENT;
	global.IS_REACT_ACT_ENVIRONMENT = false;
	try {
		$( document.body ).trigger( 'updated_checkout' );
	} finally {
		global.IS_REACT_ACT_ENVIRONMENT = actEnvironment;
	}
};

describe( 'renderWooPayExpressButton', () => {
	let addListener;
	let createRoot;
	let placeholder;
	let savedCard;
	let originalConfig;
	let originalJQuery;
	let firstPartyAuth;
	let firstPartyAuthInit;

	beforeEach( async () => {
		originalJQuery = global.jQuery;
		global.jQuery = $;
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
			firstPartyAuth = require( '../woopay-first-party-auth' ).default;
			require( '..' );
		} );
		// The module subscribes to cart and checkout updates on jQuery's ready, which runs asynchronously.
		await new Promise( ( resolve ) => $( resolve ) );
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
			$( document.body ).off( 'updated_cart_totals updated_checkout' );
			global.jQuery = originalJQuery;
			firstPartyAuthInit?.mockRestore();
			firstPartyAuthInit = undefined;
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

		triggerCheckoutUpdateOutsideAct();

		expect( createRoot ).toHaveBeenCalledTimes( 2 );
		expect(
			within( placeholder ).getByRole( 'button', { name: 'WooPay' } )
		).toBeInTheDocument();
	} );

	test( 'keeps the WooPay link in place while a checkout update redraws it', async () => {
		window.wcpayConfig.isWoopayFirstPartyAuthEnabled = true;
		window.wcpayConfig.woopayHost = WOOPAY_HOST;
		// The sign-in iframe would add a React root of its own.
		firstPartyAuthInit = jest
			.spyOn( firstPartyAuth, 'init' )
			.mockImplementation( () => {} );
		placeholder = document.createElement( 'div' );
		placeholder.id = 'wcpay-woopay-button';
		document.body.appendChild( placeholder );
		await firePageLoad();
		await within( placeholder ).findByRole( 'link', { name: 'WooPay' } );

		triggerCheckoutUpdateOutsideAct();

		expect( createRoot ).toHaveBeenCalledTimes( 2 );
		expect(
			within( placeholder ).getByRole( 'link', { name: 'WooPay' } )
		).toHaveAttribute( 'href', 'https://pay.woo.test/woopay/' );
	} );

	test( 'should not render the express button component if placeholder is absent', async () => {
		await firePageLoad();

		expect(
			screen.queryByRole( 'button', { name: 'WooPay' } )
		).not.toBeInTheDocument();
		expect( createRoot ).not.toHaveBeenCalled();
	} );
} );
