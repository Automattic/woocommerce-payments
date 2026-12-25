/** @format */
/**
 * External dependencies
 */
import { cleanup, render, screen } from '@testing-library/react';
import React from 'react';
import type { DateSettings } from '@wordpress/date/build-types';

/**
 * Internal dependencies
 */
import DisputeNotice from '../dispute-notice';
import type { Dispute } from 'wcpay/types/disputes';
import type { Charge } from 'wcpay/types/charges';
import preserveWordPressAnnouncements from 'jest-utils/preserve-wordpress-announcements';

// The repository's declaration for @wordpress/date exposes only dateI18n.
const { __experimentalGetSettings: getDateSettings, setSettings } =
	jest.requireActual< typeof import( '@wordpress/date/build-types' ) >(
		'@wordpress/date'
	);

let incomingDateSettings: DateSettings;
let restoreAnnouncements: () => void;

beforeEach( () => {
	restoreAnnouncements = preserveWordPressAnnouncements();
	incomingDateSettings = getDateSettings() as DateSettings;
	setSettings( {
		...incomingDateSettings,
		timezone: { string: 'UTC', offset: '0', abbr: 'UTC' },
	} );
} );

afterEach( () => {
	try {
		cleanup();
	} finally {
		setSettings( incomingDateSettings );
		restoreAnnouncements();
	}
} );

const getBaseDispute = (): Dispute => ( {
	id: 'dp_1',
	amount: 5000,
	charge: { id: 'ch_mock' } as Charge,
	order: null,
	balance_transactions: [
		{
			amount: -5000,
			currency: 'usd',
			fee: 1500,
			reporting_category: 'dispute',
		},
	],
	created: 1693453017,
	currency: 'usd',
	evidence: {},
	evidence_details: {
		due_by: 1694303999,
		has_evidence: false,
		past_due: false,
		submission_count: 0,
	},
	issuer_evidence: null,
	metadata: {},
	payment_intent: 'pi_1',
	reason: 'fraudulent',
	status: 'needs_response',
} );

describe( 'DisputeNotice - Visa Compliance', () => {
	const visaDispute: Dispute = {
		...getBaseDispute(),
		reason: 'noncompliant',
	};

	test( 'renders Visa compliance notice with bank name', () => {
		render(
			<DisputeNotice
				dispute={ visaDispute }
				isUrgent={ true }
				paymentMethod="card"
				bankName="Chase Bank"
			/>
		);

		expect( screen.getByText( 'Error notice' ) ).toBeInTheDocument();
		expect(
			screen.getByText(
				'Your customer’s bank, Chase Bank, claims this payment violates Visa’s rules. If you accept the dispute, you will forfeit the funds and pay the dispute fee. Challenging adds an additional $500 USD dispute fee that is only returned to you if you win.'
			)
		).toBeVisible();
		expect(
			screen.getByText(
				'You can challenge the dispute by 11:59 PM on September 9, 2023, or accept it.'
			)
		).toBeVisible();
		expect(
			screen.queryByRole( 'button', { name: /Dismiss this notice/i } )
		).not.toBeInTheDocument();
	} );

	test( 'renders Visa compliance notice without bank name', () => {
		const { container } = render(
			<DisputeNotice
				dispute={ visaDispute }
				isUrgent={ true }
				paymentMethod="card"
				bankName={ null }
			/>
		);

		const notice = container.querySelector( '.dispute-notice' );
		expect( notice ).toBeInTheDocument();

		// Should show generic "Your customer's bank" text
		expect( notice?.textContent ).toMatch(
			/Your customer.s bank claims this payment violates Visa.s rules/i
		);

		// Should not mention specific bank name
		expect( notice?.textContent ).not.toMatch( /Chase Bank/i );

		// Check for the $500 fee mention
		expect( notice?.textContent ).toMatch(
			/Challenging adds an additional \$500 USD/i
		);

		expect( container ).toMatchSnapshot();
	} );

	test( 'does not render Visa compliance text for other dispute reasons', () => {
		render(
			<DisputeNotice
				dispute={ getBaseDispute() }
				isUrgent={ true }
				paymentMethod="card"
				bankName="Chase Bank"
			/>
		);

		expect(
			screen.getByText(
				'The cardholder claims this is an unauthorized transaction.'
			)
		).toBeVisible();
		expect(
			screen.queryByText( /violates Visa.s rules|additional \$500 USD/i )
		).not.toBeInTheDocument();
	} );

	test( 'renders with warning status when not urgent', () => {
		render(
			<DisputeNotice
				dispute={ visaDispute }
				isUrgent={ false }
				paymentMethod="card"
				bankName="Chase Bank"
			/>
		);

		expect( screen.getByText( 'Warning notice' ) ).toBeInTheDocument();
		expect( screen.queryByText( 'Error notice' ) ).not.toBeInTheDocument();
		expect(
			screen.getByText(
				'You can challenge the dispute by 11:59 PM on September 9, 2023, or accept it.'
			)
		).toBeVisible();
	} );
} );

describe( 'DisputeNotice - Klarna Inquiries', () => {
	test( 'renders return-specific banner for credit_not_processed Klarna inquiry', () => {
		const dispute: Dispute = {
			...getBaseDispute(),
			reason: 'credit_not_processed',
			status: 'warning_needs_response',
		};

		const { container } = render(
			<DisputeNotice
				dispute={ dispute }
				isUrgent={ true }
				paymentMethod="klarna"
				bankName={ null }
			/>
		);

		const notice = container.querySelector( '.dispute-notice' );
		expect( notice ).toBeInTheDocument();

		// Should show return-specific text
		expect( notice?.textContent ).toMatch( /reporting a return/i );
		expect( notice?.textContent ).toMatch(
			/standard part of Klarna's returns process/i
		);
		expect( notice?.textContent ).toMatch( /may escalate to a dispute/i );

		// Should include Learn more link
		const link = notice?.querySelector( 'a' );
		expect( link ).toBeInTheDocument();
		expect( link ).toHaveAttribute(
			'href',
			'https://woocommerce.com/document/woopayments/payment-methods/buy-now-pay-later/#klarna-inquiries-returns'
		);
	} );

	test( 'renders per-reason banner for fraudulent Klarna inquiry', () => {
		const dispute: Dispute = {
			...getBaseDispute(),
			reason: 'fraudulent',
			status: 'warning_needs_response',
		};

		const { container } = render(
			<DisputeNotice
				dispute={ dispute }
				isUrgent={ true }
				paymentMethod="klarna"
				bankName={ null }
			/>
		);

		const notice = container.querySelector( '.dispute-notice' );
		expect( notice ).toBeInTheDocument();

		// Should show per-reason clause
		expect( notice?.textContent ).toMatch(
			/filed an inquiry through Klarna, claiming this transaction was unauthorized/i
		);
		expect( notice?.textContent ).toMatch(
			/working it out with the customer directly or issuing a refund/i
		);

		// Should NOT show return-specific text
		expect( notice?.textContent ).not.toMatch( /reporting a return/i );
	} );

	test( 'renders fallback banner for unknown Klarna inquiry reason', () => {
		const dispute: Dispute = {
			...getBaseDispute(),
			reason: 'general',
			status: 'warning_needs_response',
		};

		const { container } = render(
			<DisputeNotice
				dispute={ dispute }
				isUrgent={ true }
				paymentMethod="klarna"
				bankName={ null }
			/>
		);

		const notice = container.querySelector( '.dispute-notice' );
		expect( notice ).toBeInTheDocument();

		// Should show fallback clause
		expect( notice?.textContent ).toMatch(
			/filed an inquiry through Klarna, regarding this transaction/i
		);
	} );

	test( 'includes deadline in Klarna inquiry banners', () => {
		const dispute: Dispute = {
			...getBaseDispute(),
			reason: 'product_not_received',
			status: 'warning_needs_response',
		};

		const { container } = render(
			<DisputeNotice
				dispute={ dispute }
				isUrgent={ true }
				paymentMethod="klarna"
				bankName={ null }
			/>
		);

		const notice = container.querySelector( '.dispute-notice' );
		expect( notice?.textContent ).toMatch(
			/11:59 PM on September 9, 2023/i
		);
	} );
} );
