/**
 * External dependencies
 */
import React from 'react';
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import MultiCurrencySettings from '..';
import EnabledCurrenciesList from '../enabled-currencies-list';
import StoreSettings from '../store-settings';

jest.mock( '../enabled-currencies-list', () => jest.fn() );
jest.mock( '../store-settings', () => jest.fn() );

describe( 'Multi-Currency Settings', () => {
	beforeEach( () => {
		EnabledCurrenciesList.mockReturnValue( <p>Enabled currencies list</p> );
		StoreSettings.mockReturnValue( <p>Store settings form</p> );
	} );
	test( 'includes the enabled currencies list and the store settings form', () => {
		render( <MultiCurrencySettings /> );

		expect( screen.getByText( 'Enabled currencies list' ) ).toBeVisible();
		expect( screen.getByText( 'Store settings form' ) ).toBeVisible();
	} );
} );
