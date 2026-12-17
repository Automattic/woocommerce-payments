/** @format **/

/**
 * External dependencies
 */
import React from 'react';
import {
	cleanup,
	render,
	screen,
	within,
	waitFor,
} from '@testing-library/react';
import user from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import DisputeRecommendationsCard from '../index';
import { getRecommendations } from 'wcpay/disputes/new-evidence/recommendations';
import { RECOMMENDATIONS_CATALOG } from 'wcpay/disputes/new-evidence/recommendation-catalog';
import { recordEvent } from 'wcpay/tracks';
import { _resetOutcomeViewTrackingForTests } from '../../dispute-outcome/tracks';
import type { ChargeDispute } from 'wcpay/types/charges';
import { overrideProperty } from 'jest-utils/browser-state';

jest.mock( 'wcpay/tracks', () => ( {
	recordEvent: jest.fn(),
} ) );

const sectionViewedEvent =
	'wcpay_dispute_outcome_recommendations_section_viewed';
const sectionViewedCalls = () =>
	( recordEvent as jest.Mock ).mock.calls.filter(
		( [ name ] ) => name === sectionViewedEvent
	);

const buildDispute = (
	overrides: Partial< ChargeDispute > = {}
): ChargeDispute =>
	( {
		id: 'dp_test',
		amount: 2000,
		currency: 'usd',
		charge: 'ch_test',
		order: null,
		balance_transactions: [],
		created: 1693453017,
		evidence: {},
		evidence_details: {
			due_by: 0,
			has_evidence: false,
			past_due: false,
			submission_count: 0,
		},
		issuer_evidence: null,
		metadata: {},
		payment_intent: 'pi_test',
		reason: 'product_not_received',
		status: 'lost',
		...overrides,
	} ) as ChargeDispute;

// "Won + PNR + physical with PARTIAL evidence" — triggers positives from
// Clusters 1/2/3 plus tips from any cluster whose `requireMissing` field
// is absent. Used for tests that need both sections to render.
const wonPhysicalShippingProvided = (
	extra: Partial< ChargeDispute > = {}
): ChargeDispute =>
	buildDispute( {
		status: 'won',
		reason: 'product_not_received',
		metadata: { __product_type: 'physical_product' },
		evidence: {
			shipping_tracking_number: '1Z999',
			shipping_carrier: 'UPS',
			shipping_date: '2026-04-15',
			shipping_address: '123 Main St',
			receipt: 'receipt-url',
			customer_communication: 'thread',
		},
		...extra,
	} );

// "Won + PNR + physical with FULL evidence" — every field Cluster 1/2/3/11a
// tips check for is provided, so only positives fire. Used for the single-
// section test.
const wonPhysicalFullEvidence = (): ChargeDispute =>
	buildDispute( {
		status: 'won',
		reason: 'product_not_received',
		metadata: { __product_type: 'physical_product' },
		evidence: {
			shipping_tracking_number: '1Z999',
			shipping_carrier: 'UPS',
			shipping_date: '2026-04-15',
			shipping_address: '123 Main St',
			shipping_documentation: 'tracked',
			customer_signature: 'signed.pdf',
			receipt: 'receipt-url',
			customer_communication: 'thread',
		},
	} );

// Cards collapse by default; items, modifiers, and the "Learn more" link
// only enter the DOM after the toggle is clicked.
const expandSection = ( name: RegExp ) =>
	user.click( screen.getByRole( 'button', { name } ) );

const toggleMore = async ( summary: HTMLElement ) => {
	const disclosure = summary.closest( 'details' );
	let toggled = false;
	const onToggle = () => {
		toggled = true;
	};
	disclosure?.addEventListener( 'toggle', onToggle );
	try {
		await user.click( summary );
		await waitFor( () => expect( toggled ).toBe( true ) );
	} finally {
		disclosure?.removeEventListener( 'toggle', onToggle );
	}
};

describe( 'DisputeRecommendationsCard', () => {
	describe( 'section rendering', () => {
		it( 'renders the "What\'s working well" section when positives fire', () => {
			render(
				<DisputeRecommendationsCard
					dispute={ wonPhysicalShippingProvided() }
				/>
			);

			expect(
				screen.getByRole( 'heading', {
					name: /what's working well/i,
				} )
			).toBeInTheDocument();
		} );

		it( 'renders the "What could help next time" section when critical/tip fire', () => {
			const dispute = buildDispute( {
				status: 'lost',
				reason: 'product_not_received',
				metadata: { __product_type: 'physical_product' },
				evidence: {}, // multiple critical recommendations fire
			} );

			render( <DisputeRecommendationsCard dispute={ dispute } /> );

			expect(
				screen.getByRole( 'heading', {
					name: /what could help next time/i,
				} )
			).toBeInTheDocument();
		} );

		it( 'renders only sections that have matching entries', () => {
			// Won + PNR + physical with every applicable field provided:
			// positives fire, but every Tip's `requireMissing` clause fails →
			// only the "What's working well" section renders.
			const dispute = wonPhysicalFullEvidence();

			// Invariant guard: the rest of this test depends on the fixture
			// satisfying every requireMissing clause for won/PNR/physical.
			// If a new catalog entry introduces a key the fixture doesn't
			// cover, fail here with the offending ids — clearer than the
			// "unexpected heading" failure below.
			const unexpected = getRecommendations(
				{
					reason: dispute.reason,
					productType: 'physical_product',
					outcome: 'keep_doing',
					evidence: dispute.evidence,
				},
				RECOMMENDATIONS_CATALOG
			)
				.filter( ( r ) => r.urgency !== 'positive' )
				.map( ( r ) => r.id );
			expect( unexpected ).toEqual( [] );

			render( <DisputeRecommendationsCard dispute={ dispute } /> );

			expect(
				screen.getByRole( 'heading', {
					name: /what's working well/i,
				} )
			).toBeInTheDocument();
			expect(
				screen.queryByRole( 'heading', {
					name: /what could help next time/i,
				} )
			).not.toBeInTheDocument();
		} );

		it( 'returns null for a warning_closed dispute', () => {
			const dispute = buildDispute( {
				status: 'warning_closed',
				reason: 'product_not_received',
				metadata: { __product_type: 'physical_product' },
			} );

			const { container } = render(
				<DisputeRecommendationsCard dispute={ dispute } />
			);

			expect( container ).toBeEmptyDOMElement();
		} );

		it( 'returns null when no catalog entries match the dispute', () => {
			// Won dispute on a reason × productType the catalog has no entry for.
			const dispute = buildDispute( {
				status: 'won',
				reason: 'bank_cannot_process',
				metadata: { __product_type: 'physical_product' },
			} );

			const { container } = render(
				<DisputeRecommendationsCard dispute={ dispute } />
			);

			expect( container ).toBeEmptyDOMElement();
		} );
	} );

	describe( 'coaching-card heading by outcome', () => {
		// keep_doing tips fire on wins too, so the coaching card can show on a
		// won dispute; "What could help next time" reads like criticism after a
		// success, so it is reframed (design 2026-06-04).
		it( 'reframes the heading to "Tips for future disputes" on a won dispute', () => {
			render(
				<DisputeRecommendationsCard
					dispute={ wonPhysicalShippingProvided() }
				/>
			);

			expect(
				screen.getByRole( 'heading', {
					name: /tips for future disputes/i,
				} )
			).toBeInTheDocument();
			expect(
				screen.queryByRole( 'heading', {
					name: /what could help next time/i,
				} )
			).not.toBeInTheDocument();
		} );

		it( 'keeps "What could help next time" on a lost dispute', () => {
			const dispute = buildDispute( {
				status: 'lost',
				reason: 'product_not_received',
				metadata: { __product_type: 'physical_product' },
				evidence: { receipt: 'r' }, // dodge c15 so the card renders
			} );

			render( <DisputeRecommendationsCard dispute={ dispute } /> );

			expect(
				screen.getByRole( 'heading', {
					name: /what could help next time/i,
				} )
			).toBeInTheDocument();
			expect(
				screen.queryByRole( 'heading', {
					name: /tips for future disputes/i,
				} )
			).not.toBeInTheDocument();
		} );
	} );

	describe( 'urgency styling', () => {
		// Target a stable known item per urgency rather than counting matches:
		// counts shift as the catalog grows; the modifier class is the
		// behavior under test.

		it( 'applies the positive modifier class on Keep Doing entries', async () => {
			render(
				<DisputeRecommendationsCard
					dispute={ wonPhysicalShippingProvided() }
				/>
			);

			await expandSection( /what's working well/i );

			// c1-shipping-tracking-positive fires on this fixture (shipping
			// tracking number + carrier are both provided).
			expect(
				screen
					.getByRole( 'heading', {
						name: /strong shipping evidence/i,
					} )
					.closest( 'article' )
			).toHaveClass( 'dispute-recommendations__item--positive' );
		} );

		it( 'applies the critical modifier class on Critical entries', async () => {
			const dispute = buildDispute( {
				status: 'lost',
				reason: 'product_not_received',
				metadata: { __product_type: 'physical_product' },
				evidence: { receipt: 'receipt-url' }, // dodge c15 suppression
			} );

			render( <DisputeRecommendationsCard dispute={ dispute } /> );

			await expandSection( /what could help next time/i );

			// c1-shipping-tracking-critical fires on this fixture (shipping
			// tracking number is missing for a physical PNR dispute).
			expect(
				screen
					.getByRole( 'heading', {
						name: /add shipping tracking for every order/i,
					} )
					.closest( 'article' )
			).toHaveClass( 'dispute-recommendations__item--critical' );
		} );

		it( 'applies the tip modifier class on Tip entries', async () => {
			const dispute = buildDispute( {
				status: 'won',
				reason: 'fraudulent',
				metadata: { __product_type: 'physical_product' },
				// c3-communication-consider (no customer_communication) and
				// c8b-shipping-date-document (no shipping_date for physical +
				// fraudulent) both fire as tips. c5 is excluded by its
				// reasonIn list.
				evidence: { service_date: '2026-04-15' },
			} );

			render( <DisputeRecommendationsCard dispute={ dispute } /> );

			await expandSection( /tips for future disputes/i );

			expect(
				screen
					.getByRole( 'heading', {
						name: /document the shipping date/i,
					} )
					.closest( 'article' )
			).toHaveClass( 'dispute-recommendations__item--tip' );
		} );
	} );

	describe( 'capping at 3 per section with show-more', () => {
		it( 'shows three coaching entries before revealing the remaining entry', async () => {
			// A receipt is enough evidence to surface four coaching entries.
			const dispute = buildDispute( {
				status: 'lost',
				reason: 'product_not_received',
				metadata: { __product_type: 'physical_product' },
				evidence: { receipt: 'r' },
			} );

			render( <DisputeRecommendationsCard dispute={ dispute } /> );
			await expandSection( /what could help next time/i );

			const inlineItems = screen
				.getAllByRole( 'article' )
				.filter( ( article ) => ! article.closest( 'details' ) );
			expect( inlineItems ).toHaveLength( 3 );
			inlineItems.forEach( ( item ) => expect( item ).toBeVisible() );
			const coverLetter = screen.getByText(
				'Include a cover letter with your evidence'
			);
			expect( coverLetter ).not.toBeVisible();

			await toggleMore( screen.getByText( 'Show 1 more' ) );
			expect( coverLetter ).toBeVisible();
		} );
	} );

	describe( 'Cluster 8b shipping_date product-type scoping', () => {
		// Cluster 8b coaches on shipping_date for physical + fraudulent, keyed
		// off the field the wizard actually collects. The sibling Cluster 8
		// (service_date) is deferred upstream until the wizard collects it, so
		// the previous service_date regression tests live on the catalog side.
		it( 'fires the shipping_date positive on fraudulent + physical when shipping_date is provided (won)', async () => {
			const dispute = buildDispute( {
				status: 'won',
				reason: 'fraudulent',
				metadata: { __product_type: 'physical_product' },
				evidence: { shipping_date: '2026-04-15' },
			} );

			render( <DisputeRecommendationsCard dispute={ dispute } /> );

			await expandSection( /what's working well/i );

			expect(
				screen.getByRole( 'heading', {
					name: /shipping date on record/i,
				} )
			).toBeInTheDocument();
		} );

		it( 'fires the shipping_date tip on fraudulent + physical when shipping_date is missing (lost)', async () => {
			// Cluster 8b ships positive + tip only (no Critical), per RiskOps:
			// shipping date doesn't prove the cardholder made the purchase, so
			// it's worth surfacing as a tip, not a critical.
			const dispute = buildDispute( {
				status: 'lost',
				reason: 'fraudulent',
				metadata: { __product_type: 'physical_product' },
				evidence: { receipt: 'r' }, // dodge c15 suppression
			} );

			render( <DisputeRecommendationsCard dispute={ dispute } /> );

			await expandSection( /what could help next time/i );

			expect(
				screen.getByRole( 'heading', {
					name: /document the shipping date/i,
				} )
			).toBeInTheDocument();
			// And there is no longer a Critical "Include the shipping date".
			expect(
				screen.queryByRole( 'heading', {
					name: /include the shipping date/i,
				} )
			).not.toBeInTheDocument();
		} );

		it( 'keeps shipping guidance out of a won digital dispute', async () => {
			const dispute = buildDispute( {
				status: 'won',
				reason: 'fraudulent',
				metadata: { __product_type: 'digital_product_or_service' },
				evidence: {
					customer_communication: 'support-thread',
					shipping_date: '2026-04-15',
				},
			} );

			const { rerender } = render(
				<DisputeRecommendationsCard dispute={ dispute } />
			);
			await expandSection( /what's working well/i );
			await expandSection( /tips for future disputes/i );

			expect(
				screen.getByRole( 'heading', {
					name: /Customer communication on file/,
				} )
			).toBeVisible();
			expect(
				screen.getByRole( 'heading', {
					name: /Add access logs to your evidence/,
				} )
			).toBeVisible();
			expect(
				screen.queryByText( 'Shipping date on record' )
			).not.toBeInTheDocument();

			rerender(
				<DisputeRecommendationsCard
					dispute={ {
						...dispute,
						evidence: { customer_communication: 'support-thread' },
					} }
				/>
			);
			expect(
				screen.getByRole( 'heading', {
					name: /Add access logs to your evidence/,
				} )
			).toBeVisible();
			expect(
				screen.queryByText( 'Document the shipping date' )
			).not.toBeInTheDocument();
		} );
	} );

	describe( 'Cluster 15 suppression', () => {
		it( 'shows the catch-all critical and suppresses other criticals when no evidence is submitted', async () => {
			const dispute = buildDispute( {
				status: 'lost',
				reason: 'product_not_received',
				metadata: { __product_type: 'physical_product' },
				evidence: {}, // truly empty → c15 fires
			} );

			render( <DisputeRecommendationsCard dispute={ dispute } /> );

			await expandSection( /what could help next time/i );

			// c15 title visible
			expect(
				screen.getByRole( 'heading', {
					name: /submit evidence with your dispute response/i,
				} )
			).toBeInTheDocument();
			// Other criticals (e.g. c1 shipping tracking) suppressed
			expect(
				screen.queryByRole( 'heading', {
					name: /add shipping tracking for every order/i,
				} )
			).not.toBeInTheDocument();
		} );

		it( 'shows only the catch-all and suppresses tips that would otherwise fire', async () => {
			// fraudulent + physical with no evidence would surface the c8b
			// shipping-date tip and the c14 prior-history tip; suppressOthers
			// leaves only the catch-all on the card.
			const dispute = buildDispute( {
				status: 'lost',
				reason: 'fraudulent',
				metadata: { __product_type: 'physical_product' },
				evidence: {}, // truly empty → c15 fires, tips suppressed
			} );

			render( <DisputeRecommendationsCard dispute={ dispute } /> );

			await expandSection( /what could help next time/i );

			expect(
				screen.getByRole( 'heading', {
					name: /submit evidence with your dispute response/i,
				} )
			).toBeInTheDocument();
			expect(
				screen.queryByRole( 'heading', {
					name: /document the shipping date/i,
				} )
			).not.toBeInTheDocument();
			expect(
				screen.queryByRole( 'heading', {
					name: /mention prior good history with the customer/i,
				} )
			).not.toBeInTheDocument();
			// Exactly one recommendation row remains.
			expect( screen.getAllByRole( 'article' ) ).toHaveLength( 1 );
		} );
	} );

	describe( 'link rendering', () => {
		// Per RiskOps review: per-rec action links were removed in favor of a
		// single "Learn more" link next to the "What could help next time"
		// header, to align with WooPayments admin's restrained vocabulary.
		it( 'renders a "Learn more" link in the "What could help next time" section header', async () => {
			const dispute = buildDispute( {
				status: 'lost',
				reason: 'product_not_received',
				metadata: { __product_type: 'physical_product' },
				evidence: { receipt: 'r' }, // dodge c15 suppression
			} );

			render( <DisputeRecommendationsCard dispute={ dispute } /> );

			await expandSection( /what could help next time/i );

			const link = screen.getByRole( 'link', { name: /learn more/i } );
			expect( link ).toBeInTheDocument();
			expect( link ).toHaveAttribute(
				'href',
				'https://woocommerce.com/document/managing-payment-disputes/'
			);
		} );

		it( 'does not render the "Learn more" link in the "What\'s working well" section', async () => {
			// Won dispute that fires positives only: the Learn more link is
			// scoped to "What could help next time" and shouldn't appear here.
			// Expand the strengths card so the absence check isn't trivially
			// satisfied by the section being collapsed.
			render(
				<DisputeRecommendationsCard
					dispute={ wonPhysicalFullEvidence() }
				/>
			);

			await expandSection( /what's working well/i );

			expect(
				screen.queryByRole( 'link', { name: /learn more/i } )
			).not.toBeInTheDocument();
		} );
	} );
} );

describe( 'Event 2: recommendations_section_viewed', () => {
	beforeEach( () => {
		( recordEvent as jest.Mock ).mockClear();
		_resetOutcomeViewTrackingForTests();
	} );

	it( 'reports the ranked coaching entries and the number shown inline', async () => {
		const dispute = buildDispute( {
			status: 'lost',
			reason: 'product_not_received',
			metadata: { __product_type: 'physical_product' },
			evidence: { receipt: 'r' },
		} );
		// Supply measured lifts to the real catalog entries. The shipping
		// tracking and cover letter entries still exercise the unmeasured tie.
		const measuredLift: Record< string, number > = {
			'c3-communication-include': 20,
			'c11a-signature-include': 40,
		};
		const restoreLifts = RECOMMENDATIONS_CATALOG.filter(
			( { id } ) => id in measuredLift
		).map( ( recommendation ) =>
			overrideProperty(
				recommendation,
				'lift',
				measuredLift[ recommendation.id ]
			)
		);

		try {
			render( <DisputeRecommendationsCard dispute={ dispute } /> );
			await expandSection( /what could help next time/i );

			const inlineTitles = screen
				.getAllByRole( 'article' )
				.filter( ( article ) => ! article.closest( 'details' ) )
				.map(
					( article ) =>
						within( article ).getByRole( 'heading' ).textContent
				);
			expect( inlineTitles ).toEqual( [
				'Important: Include signed delivery proof',
				'Important: Include customer correspondence',
				'Important: Add shipping tracking for every order',
			] );
			const calls = sectionViewedCalls();
			expect( calls ).toHaveLength( 1 );
			expect( calls[ 0 ][ 1 ] ).toEqual(
				expect.objectContaining( {
					section: 'what_could_help',
					recommendation_count: 4,
					visible_count: 3,
					recommendation_ids: [
						'c11a-signature-include',
						'c3-communication-include',
						'c1-shipping-tracking-add',
						'c12-cover-letter-include',
					],
				} )
			);
		} finally {
			try {
				cleanup();
			} finally {
				restoreLifts.forEach( ( restore ) => restore() );
			}
		}
	} );

	it( 'fires for both sections when both render', () => {
		render(
			<DisputeRecommendationsCard
				dispute={ wonPhysicalShippingProvided() }
			/>
		);

		const sections = sectionViewedCalls().map(
			( [ , props ] ) => props.section
		);
		expect( sections ).toHaveLength( 2 );
		expect( sections ).toEqual(
			expect.arrayContaining( [
				'whats_working_well',
				'what_could_help',
			] )
		);
	} );

	it( 'dedups per section across unmount/remount of the same dispute', () => {
		const dispute = wonPhysicalShippingProvided();
		const { unmount } = render(
			<DisputeRecommendationsCard dispute={ dispute } />
		);
		expect( sectionViewedCalls() ).toHaveLength( 2 );

		// Production regression: payment-details remounts the card during
		// loading; the module-scoped Set must keep this at one per section.
		unmount();
		render( <DisputeRecommendationsCard dispute={ dispute } /> );

		expect( sectionViewedCalls() ).toHaveLength( 2 );
	} );

	it( 'fires no section event when the card renders nothing', () => {
		render(
			<DisputeRecommendationsCard
				dispute={ buildDispute( {
					status: 'warning_closed',
					reason: 'product_not_received',
					metadata: { __product_type: 'physical_product' },
				} ) }
			/>
		);

		expect( sectionViewedCalls() ).toHaveLength( 0 );
	} );
} );

describe( 'Event 4: action_clicked', () => {
	const actionCalls = () =>
		( recordEvent as jest.Mock ).mock.calls.filter(
			( [ name ] ) => name === 'wcpay_dispute_outcome_action_clicked'
		);

	beforeEach( () => {
		( recordEvent as jest.Mock ).mockClear();
		_resetOutcomeViewTrackingForTests();
	} );

	it( 'fires learn_more_clicked when the "Learn more" link is clicked', async () => {
		const dispute = buildDispute( {
			status: 'lost',
			reason: 'product_not_received',
			metadata: { __product_type: 'physical_product' },
			evidence: { receipt: 'r' },
		} );

		render( <DisputeRecommendationsCard dispute={ dispute } /> );
		await expandSection( /what could help next time/i );
		await user.click( screen.getByRole( 'link', { name: /learn more/i } ) );

		expect( actionCalls() ).toHaveLength( 1 );
		expect( actionCalls()[ 0 ][ 1 ] ).toEqual(
			expect.objectContaining( {
				action: 'learn_more_clicked',
				section: 'what_could_help',
				link_href:
					'https://woocommerce.com/document/managing-payment-disputes/',
			} )
		);
	} );

	it( 'fires show_more_expanded on expand only, not on collapse', async () => {
		// Four coaching entries (receipt dodges c15) overflow the cap-of-3 into
		// the show-more disclosure.
		const dispute = buildDispute( {
			status: 'lost',
			reason: 'product_not_received',
			metadata: { __product_type: 'physical_product' },
			evidence: { receipt: 'r' },
		} );

		render( <DisputeRecommendationsCard dispute={ dispute } /> );
		await expandSection( /what could help next time/i );

		const showMore = screen.getByText( 'Show 1 more' );
		const coverLetter = screen.getByText(
			'Include a cover letter with your evidence'
		);
		await toggleMore( showMore );
		expect( coverLetter ).toBeVisible();
		expect( actionCalls() ).toHaveLength( 1 );
		expect( actionCalls()[ 0 ][ 1 ] ).toEqual(
			expect.objectContaining( {
				action: 'show_more_expanded',
				section: 'what_could_help',
			} )
		);

		await toggleMore( showMore );
		expect( coverLetter ).not.toBeVisible();
		expect( actionCalls() ).toHaveLength( 1 );
	} );
} );
