/**
 * External dependencies
 */
import React from 'react';
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { getFieldParts } from '../field-parts';

describe( 'payout schedule notice', () => {
	const { payout_schedule_notice: notice } = getFieldParts();
	const Notice = notice.render as React.ComponentType< {
		item: Record< string, unknown >;
	} >;
	const unlocked = {
		deposit_status: 'enabled',
		deposit_restrictions: 'deposits_unrestricted',
		deposit_completed_waiting_period: true,
	};

	it( 'shows only while the schedule is locked', () => {
		expect( notice.isVisible?.( unlocked ) ).toBe( false );
		expect(
			notice.isVisible?.( {
				...unlocked,
				deposit_completed_waiting_period: false,
			} )
		).toBe( true );
	} );

	it( 'explains a restricted schedule', () => {
		render(
			<Notice
				item={ {
					...unlocked,
					deposit_restrictions: 'schedule_restricted',
				} }
			/>
		);
		expect(
			screen.getByText( /currently unavailable for your store/, {
				selector: '.wcpay-inline-notice__content',
			} )
		).toBeInTheDocument();
	} );

	it( 'explains the waiting period for new accounts', () => {
		render(
			<Notice
				item={ {
					...unlocked,
					deposit_completed_waiting_period: false,
				} }
			/>
		);
		expect(
			screen.getByText( /7-day waiting period/, {
				selector: '.wcpay-inline-notice__content',
			} )
		).toBeInTheDocument();
	} );
} );

it( 'shows the fraud protection error only when the rules failed to load', () => {
	const { fraud_protection_error: error } = getFieldParts();
	expect(
		error.isVisible?.( { advanced_fraud_protection_settings: 'error' } )
	).toBe( true );
	expect(
		error.isVisible?.( { advanced_fraud_protection_settings: [] } )
	).toBe( false );
} );
