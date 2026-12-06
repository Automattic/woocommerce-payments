/**
 * External dependencies
 */
import React from 'react';
import {
	act,
	cleanup,
	render,
	screen,
	waitFor,
	within,
} from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import { setup as setupLiveRegions } from '@wordpress/a11y';
import { useDispatch } from '@wordpress/data';
import { useUserPreferences } from '@woocommerce/data';
import { recordEvent } from 'tracks';

/**
 * Internal dependencies
 */
import ReportFeedbackSurvey from '..';
import { overrideWindowMethod } from 'jest-utils/browser-state';

jest.mock( '@wordpress/api-fetch' );
jest.mock( '@wordpress/data', () => ( {
	useDispatch: jest.fn(),
} ) );
jest.mock( '@woocommerce/data', () => ( {
	useUserPreferences: jest.fn(),
} ) );

const mockApiFetch = apiFetch as jest.MockedFunction< typeof apiFetch >;
const mockUseDispatch = useDispatch as jest.MockedFunction<
	typeof useDispatch
>;
const mockUseUserPreferences = useUserPreferences as jest.MockedFunction<
	typeof useUserPreferences
>;
const mockRecordEvent = recordEvent as jest.MockedFunction<
	typeof recordEvent
>;
const mockUpdateUserPreferences = jest.fn();
const mockCreateSuccessNotice = jest.fn();

declare const global: {
	wcpaySettings: {
		featureFlags: Record< string, boolean >;
	};
};

const renderSurvey = () => render( <ReportFeedbackSurvey /> );

const renderSurveyWithFocusTarget = () => {
	const ReportFeedbackSurveyWithFocusTarget =
		ReportFeedbackSurvey as React.ComponentType< {
			focusAfterCloseRef: React.RefObject< HTMLElement | null >;
		} >;

	const SurveyWithFocusTarget = () => {
		const focusAfterCloseRef = React.useRef< HTMLDivElement >( null );

		return (
			<>
				<div ref={ focusAfterCloseRef } tabIndex={ -1 }>
					Balance summary
				</div>
				<ReportFeedbackSurveyWithFocusTarget
					focusAfterCloseRef={ focusAfterCloseRef }
				/>
			</>
		);
	};

	return render( <SurveyWithFocusTarget /> );
};

describe( 'ReportFeedbackSurvey', () => {
	const liveRegionSelector = '.a11y-speak-region, #a11y-speak-intro-text';
	let restoreSettings: () => void;
	let restoreLiveRegions: () => void;

	beforeEach( () => {
		restoreSettings = overrideWindowMethod( 'wcpaySettings', {
			...( global.wcpaySettings ?? {} ),
			featureFlags: {
				...( global.wcpaySettings?.featureFlags ?? {} ),
				reportsArea: true,
			},
		} );

		// WordPress renders notices' live regions outside the React tree.
		const incomingRegions = Array.from(
			document.querySelectorAll( liveRegionSelector )
		).map( ( region ) => {
			const placeholder = document.createComment(
				'WordPress live region'
			);
			region.replaceWith( placeholder );
			return () => placeholder.replaceWith( region );
		} );
		restoreLiveRegions = () => {
			document
				.querySelectorAll( liveRegionSelector )
				.forEach( ( region ) => region.remove() );
			incomingRegions.forEach( ( restore ) => restore() );
		};
		setupLiveRegions();

		mockUpdateUserPreferences.mockReset();
		mockUseUserPreferences.mockReset().mockReturnValue( {
			updateUserPreferences: mockUpdateUserPreferences,
			wc_payments_reports_feedback_dismissed: undefined,
		} as any );
		mockApiFetch.mockReset().mockResolvedValue( {} );
		mockUseDispatch.mockReturnValue( {
			createSuccessNotice: mockCreateSuccessNotice,
		} as any );
	} );

	afterEach( () => {
		try {
			cleanup();
		} finally {
			restoreLiveRegions();
			restoreSettings();
		}
	} );

	it( 'renders collapsed and records the view event once', async () => {
		const { rerender } = renderSurvey();

		expect(
			screen.getByText(
				'Did this report give you the information you needed?'
			)
		).toBeInTheDocument();
		expect(
			screen.queryByLabelText(
				'What did you use this report for? (optional)'
			)
		).not.toBeInTheDocument();
		expect(
			screen.getByRole( 'group', { name: 'Report feedback rating' } )
		).toBeInTheDocument();

		await waitFor( () => {
			expect( mockRecordEvent ).toHaveBeenCalledWith(
				'wcpay_reports_feedback_view',
				{ report_type: 'balance' }
			);
		} );

		rerender( <ReportFeedbackSurvey /> );

		expect( mockRecordEvent ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'expands for both thumbs and does not auto-submit', async () => {
		renderSurvey();

		const thumbsUpButton = screen.getByRole( 'button', {
			name: 'This report was helpful',
		} );
		expect( thumbsUpButton ).toHaveAttribute( 'aria-expanded', 'false' );

		await userEvent.click( thumbsUpButton );

		const thumbsUpTextarea = screen.getByLabelText(
			'What did you use this report for? (optional)'
		);
		const expandedRegionId = thumbsUpButton.getAttribute( 'aria-controls' );

		expect( expandedRegionId ).toBeTruthy();
		expect(
			document.getElementById( expandedRegionId as string )
		).toContainElement( thumbsUpTextarea );
		expect( thumbsUpButton ).toHaveAttribute( 'aria-expanded', 'true' );
		await waitFor( () => expect( thumbsUpTextarea ).toHaveFocus() );

		expect( thumbsUpTextarea ).toBeInTheDocument();
		expect( mockRecordEvent ).toHaveBeenCalledWith(
			'wcpay_reports_feedback_thumbs_up',
			{ report_type: 'balance' }
		);
		expect( mockApiFetch ).not.toHaveBeenCalled();

		await userEvent.click(
			screen.getByRole( 'button', {
				name: 'This report was not helpful',
			} )
		);

		expect(
			screen.getByLabelText( "What's missing? (optional)" )
		).toBeInTheDocument();
		expect( mockRecordEvent ).toHaveBeenCalledWith(
			'wcpay_reports_feedback_thumbs_down',
			{ report_type: 'balance' }
		);
		expect( mockApiFetch ).not.toHaveBeenCalled();
	} );

	it( 'collapses and clears without persisting when cancelled', async () => {
		renderSurvey();

		await userEvent.click(
			screen.getByRole( 'button', { name: 'This report was helpful' } )
		);
		await userEvent.type(
			screen.getByLabelText(
				'What did you use this report for? (optional)'
			),
			'checking balance'
		);
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Cancel' } )
		);

		expect(
			screen.queryByLabelText(
				'What did you use this report for? (optional)'
			)
		).not.toBeInTheDocument();
		expect( mockUpdateUserPreferences ).not.toHaveBeenCalled();
		expect( mockRecordEvent ).not.toHaveBeenCalledWith(
			'wcpay_reports_feedback_dismiss',
			expect.anything()
		);
		expect( mockRecordEvent ).toHaveBeenCalledWith(
			'wcpay_reports_feedback_cancel',
			{ report_type: 'balance' }
		);

		await userEvent.click(
			screen.getByRole( 'button', { name: 'This report was helpful' } )
		);

		expect(
			screen.getByLabelText(
				'What did you use this report for? (optional)'
			)
		).toHaveValue( '' );
	} );

	it( 'submits text feedback, persists dismissal, shows success notice, and hides on success', async () => {
		renderSurvey();

		await userEvent.click(
			screen.getByRole( 'button', {
				name: 'This report was not helpful',
			} )
		);
		await userEvent.type(
			screen.getByLabelText( "What's missing? (optional)" ),
			'  missing export details  '
		);
		await act( async () => {
			await userEvent.click(
				screen.getByRole( 'button', { name: 'Send' } )
			);
		} );

		await waitFor( () => {
			expect( mockApiFetch ).toHaveBeenCalledWith( {
				path: '/wc/v3/payments/survey/reports-feedback',
				method: 'POST',
				data: {
					rating: 'thumbs-down',
					comments: 'missing export details',
				},
			} );
		} );
		expect( mockRecordEvent ).toHaveBeenCalledWith(
			'wcpay_reports_feedback_submit',
			{ report_type: 'balance', sentiment: 'down', has_text: true }
		);
		expect( mockUpdateUserPreferences ).toHaveBeenCalledWith( {
			wc_payments_reports_feedback_dismissed: expect.any( Number ),
		} );
		expect( mockCreateSuccessNotice ).toHaveBeenCalledWith(
			'Thanks for your feedback!',
			{
				id: 'wcpay-reports-feedback-submitted',
				type: 'snackbar',
			}
		);
		await waitFor( () => {
			expect(
				screen.queryByText(
					'Did this report give you the information you needed?'
				)
			).not.toBeInTheDocument();
		} );
	} );

	it( 'hides after successful submit even when dismissal persistence fails', async () => {
		mockUpdateUserPreferences.mockRejectedValueOnce(
			new Error( 'preference write failed' )
		);
		renderSurvey();

		await userEvent.click(
			screen.getByRole( 'button', { name: 'This report was helpful' } )
		);
		await act( async () => {
			await userEvent.click(
				screen.getByRole( 'button', { name: 'Send' } )
			);
		} );

		await waitFor( () => {
			expect( mockApiFetch ).toHaveBeenCalledWith( {
				path: '/wc/v3/payments/survey/reports-feedback',
				method: 'POST',
				data: {
					rating: 'thumbs-up',
					comments: '',
				},
			} );
		} );
		await waitFor( () => {
			expect(
				screen.queryByText(
					'Did this report give you the information you needed?'
				)
			).not.toBeInTheDocument();
		} );
		expect(
			mockRecordEvent.mock.calls.map( ( [ event ] ) => event )
		).not.toContain( 'wcpay_reports_feedback_submit_error' );
		expect( mockUpdateUserPreferences ).toHaveBeenCalledWith( {
			wc_payments_reports_feedback_dismissed: expect.any( Number ),
		} );
		expect(
			screen.queryByText(
				'Your feedback could not be sent. Please try again.'
			)
		).not.toBeInTheDocument();
	} );

	it( 'submits without text', async () => {
		renderSurvey();

		await userEvent.click(
			screen.getByRole( 'button', { name: 'This report was helpful' } )
		);
		await act( async () => {
			await userEvent.click(
				screen.getByRole( 'button', { name: 'Send' } )
			);
		} );

		await waitFor( () => {
			expect( mockApiFetch ).toHaveBeenCalledWith( {
				path: '/wc/v3/payments/survey/reports-feedback',
				method: 'POST',
				data: {
					rating: 'thumbs-up',
					comments: '',
				},
			} );
		} );
		expect( mockRecordEvent ).toHaveBeenCalledWith(
			'wcpay_reports_feedback_submit',
			{ report_type: 'balance', sentiment: 'up', has_text: false }
		);
	} );

	it( 'keeps the form open after submit error and allows retry', async () => {
		mockApiFetch
			.mockRejectedValueOnce( new Error( 'request failed' ) )
			.mockResolvedValueOnce( {} );
		const { container } = renderSurvey();

		await userEvent.click(
			screen.getByRole( 'button', { name: 'This report was helpful' } )
		);
		await act( async () => {
			await userEvent.click(
				screen.getByRole( 'button', { name: 'Send' } )
			);
		} );

		expect(
			await within( container ).findByText(
				'Your feedback could not be sent. Please try again.'
			)
		).toBeVisible();
		expect(
			screen
				.getAllByText(
					'Your feedback could not be sent. Please try again.'
				)
				.some( ( message ) => {
					const region = message.closest(
						'[aria-live], [role="alert"], [role="status"]'
					);
					const politeness = region?.getAttribute( 'aria-live' );
					return (
						! message.closest( '[aria-hidden="true"], [hidden]' ) &&
						( politeness === 'polite' ||
							politeness === 'assertive' ||
							politeness === null )
					);
				} )
		).toBe( true );
		expect(
			screen.getByLabelText(
				'What did you use this report for? (optional)'
			)
		).toBeInTheDocument();
		expect( mockUpdateUserPreferences ).not.toHaveBeenCalled();
		expect( mockRecordEvent ).toHaveBeenCalledWith(
			'wcpay_reports_feedback_submit_error',
			{ report_type: 'balance', sentiment: 'up', has_text: false }
		);

		await act( async () => {
			await userEvent.click(
				screen.getByRole( 'button', { name: 'Send' } )
			);
		} );

		await waitFor( () => {
			expect( mockApiFetch ).toHaveBeenCalledTimes( 2 );
			expect( mockUpdateUserPreferences ).toHaveBeenCalledWith( {
				wc_payments_reports_feedback_dismissed: expect.any( Number ),
			} );
		} );
		expect( mockCreateSuccessNotice ).toHaveBeenCalledWith(
			'Thanks for your feedback!',
			{ id: 'wcpay-reports-feedback-submitted', type: 'snackbar' }
		);
		expect(
			within( container ).queryByRole( 'button', { name: 'Send' } )
		).not.toBeInTheDocument();
	} );

	it( 'persists dismissal and hides when closed', async () => {
		renderSurvey();

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Dismiss feedback survey' } )
		);

		expect( mockRecordEvent ).toHaveBeenCalledWith(
			'wcpay_reports_feedback_dismiss',
			{ report_type: 'balance' }
		);
		expect( mockUpdateUserPreferences ).toHaveBeenCalledWith( {
			wc_payments_reports_feedback_dismissed: expect.any( Number ),
		} );
		expect(
			screen.queryByText(
				'Did this report give you the information you needed?'
			)
		).not.toBeInTheDocument();
	} );

	it( 'moves focus to the provided stable target when dismissed', async () => {
		renderSurveyWithFocusTarget();

		const closeButton = screen.getByRole( 'button', {
			name: 'Dismiss feedback survey',
		} );

		await userEvent.click( closeButton );

		expect( screen.getByText( 'Balance summary' ) ).toHaveFocus();
	} );

	it( 'moves focus to the provided stable target when submitted', async () => {
		renderSurveyWithFocusTarget();

		await userEvent.click(
			screen.getByRole( 'button', { name: 'This report was helpful' } )
		);
		await act( async () => {
			await userEvent.click(
				screen.getByRole( 'button', { name: 'Send' } )
			);
		} );

		await waitFor( () => {
			expect( screen.getByText( 'Balance summary' ) ).toHaveFocus();
		} );
	} );

	it( 'renders nothing and records no view event when already dismissed', () => {
		mockUseUserPreferences.mockReturnValue( {
			updateUserPreferences: mockUpdateUserPreferences,
			wc_payments_reports_feedback_dismissed: 1780000000,
		} as any );

		renderSurvey();

		expect(
			screen.queryByText(
				'Did this report give you the information you needed?'
			)
		).not.toBeInTheDocument();
		expect( mockRecordEvent ).not.toHaveBeenCalled();
	} );

	it( 'renders nothing and does not read preferences when reports area is disabled', () => {
		global.wcpaySettings.featureFlags.reportsArea = false;

		renderSurvey();

		expect(
			screen.queryByText(
				'Did this report give you the information you needed?'
			)
		).not.toBeInTheDocument();
		expect( mockUseUserPreferences ).not.toHaveBeenCalled();
		expect( mockRecordEvent ).not.toHaveBeenCalled();
	} );
} );
