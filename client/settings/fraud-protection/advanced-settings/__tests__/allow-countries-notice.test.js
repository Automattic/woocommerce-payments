/**
 * External dependencies
 */
import React from 'react';
import { getDefaultNormalizer, within } from '@testing-library/react';

/**
 * Internal dependencies
 */
import AllowedCountriesNotice from '../allow-countries-notice';
import { renderRule, sellingLocations } from 'jest-utils/fraud-protection';

describe( 'Allowed countries rule card notice tests', () => {
	const originalWcSettings = global.wcSettings;
	afterEach( () => {
		global.wcSettings = originalWcSettings;
	} );

	test.each( [
		[ 'specific', false, 'outside of ', 'screened' ],
		[ 'specific', true, 'outside of ', 'blocked' ],
		[ 'all_except', false, '', 'screened' ],
		[ 'all_except', true, '', 'blocked' ],
	] )(
		'explains the %s country list with block set to %s',
		( mode, block, direction, action ) => {
			global.wcSettings = sellingLocations( mode, [ 'CA', 'US' ] );
			const { container } = renderRule(
				<AllowedCountriesNotice setting="test_key" />,
				{ test_key: { enabled: false, block } }
			);
			const notice = within( container );
			const message = `Orders from ${ direction }the following countries will be ${ action } by the filter:`;

			expect(
				notice.getByText( 'Information notice' )
			).toBeInTheDocument();
			const noticeText = notice.getByText( message ).textContent;
			expect( getDefaultNormalizer()( noticeText ) ).toBe(
				`${ message } Canada, United States`
			);
		}
	);

	test( 'decodes HTML entities in country names', () => {
		global.wcSettings = sellingLocations( 'specific', [ 'ST' ] );
		const { container } = renderRule(
			<AllowedCountriesNotice setting="test_key" />,
			{ test_key: { enabled: false, block: true } }
		);

		expect(
			within( container ).getByText( 'São Tomé and Príncipe' )
		).toBeVisible();
	} );
} );
