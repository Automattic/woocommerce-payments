/**
 * External dependencies
 */
import React from 'react';
import { act, renderHook } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { OnboardingContextProvider, useOnboardingContext } from '../context';

describe( 'OnboardingContext', () => {
	it( 'updates the business type while retaining other fields and records validation state', () => {
		const { result } = renderHook( useOnboardingContext, {
			wrapper: ( { children } ) => (
				<OnboardingContextProvider
					initialData={ {
						country: 'US',
						business_type: 'individual',
					} }
				>
					{ children }
				</OnboardingContextProvider>
			),
		} );
		expect( result.current.data ).toStrictEqual( {
			country: 'US',
			business_type: 'individual',
		} );
		expect( result.current.errors ).toStrictEqual( {} );
		expect( result.current.touched ).toStrictEqual( {} );

		act( () => {
			result.current.setData( { business_type: 'company' } );
			result.current.setErrors( { business_type: 'Required' } );
			result.current.setTouched( { business_type: true } );
		} );

		expect( result.current.data ).toStrictEqual( {
			country: 'US',
			business_type: 'company',
		} );
		expect( result.current.errors ).toStrictEqual( {
			business_type: 'Required',
		} );
		expect( result.current.touched ).toStrictEqual( {
			business_type: true,
		} );
	} );

	it( 'removes cleared field errors while retaining the other errors', () => {
		const { result } = renderHook( useOnboardingContext, {
			wrapper: OnboardingContextProvider,
		} );

		act( () => {
			result.current.setErrors( {
				firstName: 'Required',
				lastName: 'Required',
			} );
		} );
		expect( result.current.errors ).toStrictEqual( {
			firstName: 'Required',
			lastName: 'Required',
		} );
		act( () => {
			result.current.setErrors( { lastName: undefined } );
		} );

		expect( result.current.errors ).toStrictEqual( {
			firstName: 'Required',
		} );
	} );
} );
