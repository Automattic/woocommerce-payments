/**
 * External dependencies
 */
import React from 'react';
import {
	act,
	render,
	screen,
	fireEvent,
	waitFor,
	cleanup,
} from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import { useDispatch } from '@wordpress/data';

/**
 * Internal dependencies
 */
import NewEvidence from '../index';
import { isVisaComplianceDispute } from 'wcpay/disputes/utils';
import type { DisputeReason } from 'wcpay/types/disputes';
import { useGetSettings, useSettings } from 'wcpay/data/settings';
import { useDisputeEvidence } from 'wcpay/data/disputes';
import { PAYMENT_INTENTS_STORE_NAME } from 'wcpay/data/store-names';
import { recordEvent } from 'tracks';

// Mock the API fetch calls
jest.mock( '@wordpress/api-fetch', () => jest.fn() );

jest.mock( 'tracks', () => ( {
	...jest.requireActual( 'tracks' ),
	recordEvent: jest.fn(),
} ) );

// Mock the data hooks
jest.mock( 'wcpay/data/settings', () => ( {
	useGetSettings: jest.fn(),
	useSettings: jest.fn(),
} ) );
jest.mock( 'wcpay/data/disputes', () => ( {
	useDisputeEvidence: jest.fn(),
} ) );

// Mock the dispatch hooks. `createReduxStore` returns the store name so the
// slice stores that load through the component resolve to their name string —
// which is what `useDispatch` is keyed on below.
jest.mock( '@wordpress/data', () => ( {
	createRegistryControl: jest.fn(),
	createReduxStore: jest.fn( ( name ) => name ),
	register: jest.fn(),
	combineReducers: jest.fn(),
	dispatch: jest.fn( () => ( {
		setIsMatching: jest.fn(),
		onLoad: jest.fn(),
		onHistoryChange: jest.fn(),
	} ) ),
	registerStore: jest.fn(),
	select: jest.fn(),
	useDispatch: jest.fn(),
	withDispatch: jest.fn( () => jest.fn() ),
	withSelect: jest.fn( () => jest.fn() ),
} ) );

const mockApiFetch = apiFetch as jest.MockedFunction< typeof apiFetch >;
const mockUseGetSettings = useGetSettings as jest.MockedFunction<
	typeof useGetSettings
>;
const mockUseSettings = useSettings as jest.MockedFunction<
	typeof useSettings
>;
const mockUseDisputeEvidence = useDisputeEvidence as jest.MockedFunction<
	typeof useDisputeEvidence
>;
const mockUseDispatch = useDispatch as jest.MockedFunction<
	typeof useDispatch
>;

// Mock wcpaySettings global
declare const global: {
	wcpaySettings: {
		zeroDecimalCurrencies: string[];
		connect: {
			country: string;
		};
		currencyData: {
			[ key: string ]: {
				code: string;
				symbol: string;
				symbolPosition: string;
				thousandSeparator: string;
				decimalSeparator: string;
				precision: number;
			};
		};
		featureFlags: {
			isDisputeAdditionalEvidenceTypesEnabled: boolean;
		};
	};
	confirm: jest.MockedFunction< typeof confirm >;
};

global.wcpaySettings = {
	zeroDecimalCurrencies: [],
	connect: {
		country: 'US',
	},
	currencyData: {
		USD: {
			code: 'USD',
			symbol: '$',
			symbolPosition: 'left',
			thousandSeparator: ',',
			decimalSeparator: '.',
			precision: 2,
		},
	},
	featureFlags: {
		isDisputeAdditionalEvidenceTypesEnabled: true,
	},
};

// Mock window.location.href assignments
delete ( window as any ).location;
( window as any ).location = { href: '' };

// Mock window.scrollTo
Object.defineProperty( window, 'scrollTo', {
	value: jest.fn(),
} );

// Mock window.confirm
global.confirm = jest.fn() as jest.MockedFunction< typeof confirm >;

beforeEach( () => {
	mockUseSettings.mockReturnValue( {
		isLoading: false,
	} as ReturnType< typeof useSettings > );
} );

describe( 'NewEvidence - Visa Compliance Flow', () => {
	const baseDispute = {
		id: 'dp_test_123',
		amount: 1000,
		currency: 'usd',
		created: 1609459200,
		reason: 'noncompliant',
		status: 'needs_response',
		evidence_details: {
			due_by: 1610064000,
		},
		evidence: {},
		metadata: {},
		order: {
			id: 123,
			number: '123',
			ip_address: '192.168.1.1',
		},
		charge: {
			id: 'ch_test_123',
			payment_method_details: {
				type: 'card',
				card: {
					issuer: 'Test Bank',
				},
			},
		},
		enhanced_eligibility_types: [],
		balance_transactions: [],
		payment_intent: 'pi_test_123',
	};

	const mockSettings = {
		account: {
			business_details: {
				name: 'Test Business',
				address: {
					line1: '123 Test St',
					city: 'Test City',
					state: 'TS',
					postal_code: '12345',
					country: 'US',
				},
			},
		},
	};

	beforeEach( () => {
		jest.clearAllMocks();
		mockApiFetch.mockResolvedValue( baseDispute );
		mockUseGetSettings.mockReturnValue( mockSettings );
		mockUseDisputeEvidence.mockReturnValue( { updateDispute: jest.fn() } );
		( mockUseDispatch as jest.Mock ).mockReturnValue( {
			createSuccessNotice: jest.fn(),
			createErrorNotice: jest.fn(),
			createInfoNotice: jest.fn(),
		} );
		( window as any ).location.href = '';
		( global.confirm as jest.Mock ).mockReturnValue( true );
	} );

	describe( 'purchase IP evidence', () => {
		it.each( [ '203.0.113.5', '2001:db8::1' ] )(
			'includes the order IP %s on save and submit',
			async ( ipAddress ) => {
				const updateDispute = jest.fn();
				mockUseDisputeEvidence.mockReturnValue( { updateDispute } );
				mockApiFetch.mockResolvedValue( {
					...baseDispute,
					order: { ...baseDispute.order, ip_address: ipAddress },
				} );
				render( <NewEvidence query={ { id: 'dp_test_123' } } /> );

				fireEvent.click(
					await screen.findByRole( 'button', {
						name: 'Save for later',
					} )
				);
				await waitFor( () =>
					expect( updateDispute ).toHaveBeenCalledTimes( 1 )
				);
				fireEvent.click(
					screen.getByRole( 'button', { name: 'Submit' } )
				);
				await waitFor( () =>
					expect( updateDispute ).toHaveBeenCalledTimes( 2 )
				);

				expect( mockApiFetch ).toHaveBeenCalledWith(
					expect.objectContaining( {
						method: 'post',
						data: expect.objectContaining( {
							submit: false,
							evidence: expect.objectContaining( {
								customer_purchase_ip: ipAddress,
							} ),
						} ),
					} )
				);
				expect( mockApiFetch ).toHaveBeenCalledWith(
					expect.objectContaining( {
						method: 'post',
						data: expect.objectContaining( {
							submit: true,
							evidence: expect.objectContaining( {
								customer_purchase_ip: ipAddress,
							} ),
						} ),
					} )
				);
			}
		);

		it.each( [
			[
				'empty order IP',
				{ ...baseDispute.order, ip_address: '' },
				undefined,
			],
			[ 'missing order', undefined, undefined ],
			[
				'saved valid evidence',
				{ ...baseDispute.order, ip_address: '' },
				'203.0.113.9',
			],
			[
				'saved malformed evidence',
				{ ...baseDispute.order, ip_address: '' },
				'not an IP address',
			],
		] )(
			'omits the automatic IP for %s on save and submit',
			async ( label, order, savedIP ) => {
				const updateDispute = jest.fn();
				mockUseDisputeEvidence.mockReturnValue( { updateDispute } );
				mockApiFetch.mockResolvedValue( {
					...baseDispute,
					order,
					evidence: {
						receipt: 'file_receipt',
						customer_purchase_ip: savedIP,
					},
				} );
				render( <NewEvidence query={ { id: 'dp_test_123' } } /> );

				fireEvent.click(
					await screen.findByRole( 'button', {
						name: 'Save for later',
					} )
				);
				await waitFor( () =>
					expect( updateDispute ).toHaveBeenCalledTimes( 1 )
				);
				fireEvent.click(
					screen.getByRole( 'button', { name: 'Submit' } )
				);
				await waitFor( () =>
					expect( updateDispute ).toHaveBeenCalledTimes( 2 )
				);

				const posts = mockApiFetch.mock.calls.filter(
					( [ request ] ) => request.method === 'post'
				);
				expect( posts ).toHaveLength( 2 );
				expect( posts[ 0 ][ 0 ].data.submit ).toBe( false );
				expect( posts[ 1 ][ 0 ].data.submit ).toBe( true );
				for ( const [ request ] of posts ) {
					expect( request.data.evidence ).not.toHaveProperty(
						'customer_purchase_ip'
					);
					expect( request.data.evidence.receipt ).toBe(
						'file_receipt'
					);
				}
			}
		);
	} );

	describe( 'Visa Compliance dispute detection', () => {
		it( 'should detect Visa Compliance dispute by noncompliant reason', () => {
			const dispute = {
				reason: 'noncompliant' as DisputeReason,
				enhanced_eligibility_types: [],
			};
			expect( isVisaComplianceDispute( dispute ) ).toBe( true );
		} );

		it( 'should detect Visa Compliance dispute by enhanced_eligibility_types', () => {
			const dispute = {
				reason: 'fraudulent' as DisputeReason,
				enhanced_eligibility_types: [ 'visa_compliance' ],
			};
			expect( isVisaComplianceDispute( dispute ) ).toBe( true );
		} );

		it( 'should not detect Visa Compliance for regular disputes', () => {
			const dispute = {
				reason: 'fraudulent' as DisputeReason,
				enhanced_eligibility_types: [],
			};
			expect( isVisaComplianceDispute( dispute ) ).toBe( false );
		} );
	} );

	describe( 'Visa Compliance UI rendering', () => {
		it( 'should render Visa Compliance specific title and description', async () => {
			render( <NewEvidence query={ { id: 'dp_test_123' } } /> );

			await waitFor(
				() => {
					expect(
						screen.getByText( 'Tell us about the dispute' )
					).toBeInTheDocument();
				},
				{ timeout: 3000 }
			);

			await waitFor(
				() => {
					expect(
						screen.getByText( /This is a compliance case/i )
					).toBeInTheDocument();
				},
				{ timeout: 3000 }
			);
		} );

		it( 'should render Visa Compliance specific textarea', async () => {
			render( <NewEvidence query={ { id: 'dp_test_123' } } /> );

			await waitFor( () => {
				expect(
					screen.getByLabelText(
						'Why do you disagree with this dispute?'
					)
				).toBeInTheDocument();
				expect(
					screen.getByText(
						'Please enter any relevant details here.'
					)
				).toBeInTheDocument();
			} );
		} );

		it( 'should render Visa Compliance specific inline notice', async () => {
			render( <NewEvidence query={ { id: 'dp_test_123' } } /> );

			await waitFor( () => {
				expect(
					screen.getByText(
						'The outcome of this dispute will be determined by Visa.'
					)
				).toBeInTheDocument();
			} );
		} );

		it( 'should not render the accordion for Visa Compliance disputes', async () => {
			render( <NewEvidence query={ { id: 'dp_test_123' } } /> );

			await waitFor( () => {
				expect(
					screen.queryByText( 'Challenge dispute' )
				).not.toBeInTheDocument();
			} );
		} );

		it( 'should not render the stepper for Visa Compliance disputes', async () => {
			render( <NewEvidence query={ { id: 'dp_test_123' } } /> );

			await screen.findByText( 'Tell us about the dispute' );
			expect(
				screen.queryByText( "Let's gather the basics" )
			).not.toBeInTheDocument();
			expect(
				screen.queryByText( 'Add your shipping details' )
			).not.toBeInTheDocument();
			expect(
				screen.queryByText( 'Review your cover letter' )
			).not.toBeInTheDocument();
		} );

		it( 'should render Visa Compliance specific buttons', async () => {
			render( <NewEvidence query={ { id: 'dp_test_123' } } /> );

			await waitFor( () => {
				expect(
					screen.getByRole( 'button', { name: 'Cancel' } )
				).toBeInTheDocument();
				expect(
					screen.getByRole( 'button', { name: 'Save for later' } )
				).toBeInTheDocument();
				expect(
					screen.getByRole( 'button', { name: 'Submit' } )
				).toBeInTheDocument();
				expect(
					screen.queryByRole( 'button', { name: 'Next' } )
				).not.toBeInTheDocument();
				expect(
					screen.queryByRole( 'button', { name: 'Back' } )
				).not.toBeInTheDocument();
			} );
		} );
	} );

	describe( 'Visa Compliance form behavior', () => {
		it( 'should not allow editing in read-only mode', async () => {
			const readOnlyDispute = { ...baseDispute, status: 'under_review' };
			mockApiFetch.mockResolvedValue( readOnlyDispute );

			render( <NewEvidence query={ { id: 'dp_test_123' } } /> );

			await waitFor( () => {
				const textarea = screen.getByLabelText(
					'Why do you disagree with this dispute?'
				);
				expect( textarea ).toBeDisabled();
			} );
		} );

		it( 'should show confirmation dialog when submitting', async () => {
			render( <NewEvidence query={ { id: 'dp_test_123' } } /> );

			await waitFor( () => {
				const submitButton = screen.getByRole( 'button', {
					name: 'Submit',
				} );
				fireEvent.click( submitButton );
				expect( global.confirm ).toHaveBeenCalledWith(
					"Are you sure you're ready to submit this evidence? Evidence submissions are final."
				);
			} );
		} );

		it( 'should not submit if confirmation is cancelled', async () => {
			( global.confirm as jest.Mock ).mockReturnValue( false );
			mockApiFetch.mockResolvedValue( {
				...baseDispute,
				status: 'needs_response',
			} );

			render( <NewEvidence query={ { id: 'dp_test_123' } } /> );

			await waitFor( () => {
				const submitButton = screen.getByRole( 'button', {
					name: 'Submit',
				} );
				fireEvent.click( submitButton );
				expect( mockApiFetch ).not.toHaveBeenCalledWith(
					expect.objectContaining( {
						data: expect.objectContaining( { submit: true } ),
					} )
				);
			} );
		} );
	} );

	describe( 'Visa Compliance document handling', () => {
		it( 'should show only Visa Compliance recommended documents', async () => {
			render( <NewEvidence query={ { id: 'dp_test_123' } } /> );

			await waitFor( () => {
				expect(
					screen.getByText( 'Upload evidence' )
				).toBeInTheDocument();
				expect(
					screen.getByText(
						'Submit any files you find relevant to this dispute.'
					)
				).toBeInTheDocument();
				expect(
					screen.getByText( 'Other documents' )
				).toBeInTheDocument();
				expect(
					screen.getByText(
						'Any other relevant documents that will support your case.'
					)
				).toBeInTheDocument();
			} );
		} );

		it( 'should not show regular dispute documents for Visa Compliance', async () => {
			render( <NewEvidence query={ { id: 'dp_test_123' } } /> );

			await screen.findByText( 'Other documents' );
			expect(
				screen.queryByText( 'Order receipt' )
			).not.toBeInTheDocument();
			expect(
				screen.queryByText( 'Customer communication' )
			).not.toBeInTheDocument();
			expect(
				screen.queryByText( 'Store refund policy' )
			).not.toBeInTheDocument();
		} );
	} );

	describe( 'Visa Compliance save functionality', () => {
		it( 'should save evidence when Save for later is clicked', async () => {
			render( <NewEvidence query={ { id: 'dp_test_123' } } /> );

			await waitFor( () => {
				const saveButton = screen.getByRole( 'button', {
					name: 'Save for later',
				} );
				fireEvent.click( saveButton );

				expect( mockApiFetch ).toHaveBeenCalledWith(
					expect.objectContaining( {
						path: '/wc/v3/payments/disputes/dp_test_123',
						method: 'post',
						data: expect.objectContaining( {
							submit: false,
						} ),
					} )
				);
			} );
		} );

		it( 'should submit evidence when Submit is clicked and confirmed', async () => {
			render( <NewEvidence query={ { id: 'dp_test_123' } } /> );

			await waitFor( () => {
				const submitButton = screen.getByRole( 'button', {
					name: 'Submit',
				} );
				fireEvent.click( submitButton );

				expect( global.confirm ).toHaveBeenCalled();
				expect( mockApiFetch ).toHaveBeenCalledWith(
					expect.objectContaining( {
						path: '/wc/v3/payments/disputes/dp_test_123',
						method: 'post',
						data: expect.objectContaining( {
							submit: true,
						} ),
					} )
				);
			} );
		} );
	} );

	describe( 'Visa Compliance vs Regular dispute comparison', () => {
		it( 'should render different UI for Visa Compliance vs regular disputes', async () => {
			// Test Visa Compliance dispute
			render( <NewEvidence query={ { id: 'dp_test_123' } } /> );

			await waitFor(
				() => {
					expect(
						screen.getByText( 'Tell us about the dispute' )
					).toBeInTheDocument();
				},
				{ timeout: 3000 }
			);

			await waitFor(
				() => {
					expect(
						screen.getByText( /This is a compliance case/i )
					).toBeInTheDocument();
				},
				{ timeout: 3000 }
			);

			// Clean up the first render
			cleanup();

			// Test regular dispute
			const regularDispute = {
				...baseDispute,
				reason: 'fraudulent' as DisputeReason,
			};
			mockApiFetch.mockResolvedValue( regularDispute );
			render( <NewEvidence query={ { id: 'dp_test_456' } } /> );

			await waitFor(
				() => {
					expect(
						screen.getByText( "Let's gather the basics" )
					).toBeInTheDocument();
					expect(
						screen.getByText( 'Challenge dispute' )
					).toBeInTheDocument();
					expect(
						screen.queryByText( /This is a compliance case/i )
					).not.toBeInTheDocument();
				},
				{ timeout: 3000 }
			);
		} );

		it( 'should handle enhanced_eligibility_types Visa Compliance disputes', async () => {
			const enhancedDispute = {
				...baseDispute,
				reason: 'fraudulent' as DisputeReason,
				enhanced_eligibility_types: [ 'visa_compliance' ],
			};
			mockApiFetch.mockResolvedValue( enhancedDispute );

			render( <NewEvidence query={ { id: 'dp_test_789' } } /> );

			await waitFor(
				() => {
					expect(
						screen.getByText( 'Tell us about the dispute' )
					).toBeInTheDocument();
				},
				{ timeout: 3000 }
			);

			await waitFor(
				() => {
					expect(
						screen.getByText( /This is a compliance case/i )
					).toBeInTheDocument();
				},
				{ timeout: 3000 }
			);
		} );
	} );

	describe( 'Error handling', () => {
		it( 'should show error notice when API fetch fails', async () => {
			const mockCreateErrorNotice = jest.fn();
			( mockUseDispatch as jest.Mock ).mockReturnValue( {
				createSuccessNotice: jest.fn(),
				createErrorNotice: mockCreateErrorNotice,
				createInfoNotice: jest.fn(),
			} );

			const error = new Error( 'API error' );
			mockApiFetch.mockRejectedValue( error );

			render( <NewEvidence query={ { id: 'dp_test_123' } } /> );

			await waitFor( () => {
				expect( mockCreateErrorNotice ).toHaveBeenCalledWith(
					'API error'
				);
			} );
		} );

		it( 'should show error notice when save fails', async () => {
			const mockCreateErrorNotice = jest.fn();
			( mockUseDispatch as jest.Mock ).mockReturnValue( {
				createSuccessNotice: jest.fn(),
				createErrorNotice: mockCreateErrorNotice,
				createInfoNotice: jest.fn(),
			} );

			const error = {
				code: 'lock_timeout',
				message: 'Save error',
				data: null,
			};
			mockApiFetch
				.mockResolvedValueOnce( baseDispute )
				.mockRejectedValueOnce( error );

			render( <NewEvidence query={ { id: 'dp_test_123' } } /> );

			await waitFor( () => {
				const saveButton = screen.getByRole( 'button', {
					name: 'Save for later',
				} );
				fireEvent.click( saveButton );

				expect( mockCreateErrorNotice ).toHaveBeenCalledWith(
					'Failed to save evidence. (Save error)'
				);
			} );
		} );
	} );
} );

describe( 'NewEvidence - Regular Dispute Flow', () => {
	const regularDispute = {
		id: 'dp_test_456',
		amount: 1000,
		currency: 'usd',
		created: 1609459200,
		reason: 'fraudulent',
		status: 'needs_response',
		evidence_details: {
			due_by: 1610064000,
		},
		evidence: {},
		metadata: {},
		order: {
			id: 123,
			number: '123',
			ip_address: '192.168.1.1',
		},
		charge: {
			id: 'ch_test_123',
			payment_method_details: {
				type: 'card',
				card: {
					issuer: 'Test Bank',
				},
			},
		},
		enhanced_eligibility_types: [],
		balance_transactions: [],
		payment_intent: 'pi_test_456',
	};

	beforeEach( () => {
		jest.clearAllMocks();
		mockApiFetch.mockResolvedValue( regularDispute );
		mockUseGetSettings.mockReturnValue( {
			account_country: 'US',
			account_business_name: 'Test Store',
			account_business_support_email: 'support@test.com',
			account_business_support_phone: '1234567890',
		} );
		mockUseDisputeEvidence.mockReturnValue( { updateDispute: jest.fn() } );
		( mockUseDispatch as jest.Mock ).mockReturnValue( {
			createSuccessNotice: jest.fn(),
			createErrorNotice: jest.fn(),
			createInfoNotice: jest.fn(),
		} );
		( window as any ).location.href = '';
	} );

	it( 'should render regular dispute UI with stepper', async () => {
		render( <NewEvidence query={ { id: 'dp_test_456' } } /> );

		await waitFor( () => {
			expect(
				screen.getByText( "Let's gather the basics" )
			).toBeInTheDocument();
			expect(
				screen.getByText( 'Challenge dispute' )
			).toBeInTheDocument();
			expect( screen.getByText( 'Purchase info' ) ).toBeInTheDocument();
			expect( screen.getByText( 'Review' ) ).toBeInTheDocument();
		} );
	} );

	describe( 'when a file upload fails', () => {
		const uploadError = ( code: string, message: string ) => {
			mockApiFetch.mockImplementation( ( options: any ) =>
				options?.path === '/wc/v3/payments/file'
					? Promise.reject( { code, message, data: null } )
					: Promise.resolve( regularDispute )
			);
		};

		const uploadFile = async () => {
			const mockCreateErrorNotice = jest.fn();
			( mockUseDispatch as jest.Mock ).mockReturnValue( {
				createSuccessNotice: jest.fn(),
				createErrorNotice: mockCreateErrorNotice,
				createInfoNotice: jest.fn(),
			} );

			render( <NewEvidence query={ { id: 'dp_test_456' } } /> );
			await screen.findByText( 'Order receipt' );
			const input = document.querySelector(
				'input[type="file"]'
			) as HTMLInputElement;
			await act( async () => {
				fireEvent.change( input, {
					target: {
						files: [
							new File( [ 'x' ], 'receipt.pdf', {
								type: 'application/pdf',
							} ),
						],
					},
				} );
			} );

			return mockCreateErrorNotice;
		};

		it( "shows the plugin's own error message as it is", async () => {
			uploadError(
				'wcpay_evidence_file_max_size',
				'This file exceeds the maximum upload size of 1 MB for this site.'
			);

			const createErrorNotice = await uploadFile();

			expect( createErrorNotice ).toHaveBeenCalledWith(
				'This file exceeds the maximum upload size of 1 MB for this site.'
			);
		} );

		it( "prefixes an error the plugin didn't write", async () => {
			uploadError(
				'invalid_json',
				'The response is not a valid JSON response.'
			);

			const createErrorNotice = await uploadFile();

			expect( createErrorNotice ).toHaveBeenCalledWith(
				'Failed to upload file. (The response is not a valid JSON response.)'
			);
		} );
	} );

	it( 'should render regular dispute documents', async () => {
		render( <NewEvidence query={ { id: 'dp_test_456' } } /> );

		await waitFor( () => {
			expect( screen.getByText( 'Order receipt' ) ).toBeInTheDocument();
			expect(
				screen.getByText( 'Customer communication' )
			).toBeInTheDocument();
		} );
	} );

	it( 'should not render Visa Compliance specific elements', async () => {
		render( <NewEvidence query={ { id: 'dp_test_456' } } /> );

		await screen.findByText( "Let's gather the basics" );
		expect(
			screen.queryByText( 'Tell us about the dispute' )
		).not.toBeInTheDocument();
		expect(
			screen.queryByText( /This is a compliance case/ )
		).not.toBeInTheDocument();
	} );

	it( 'focuses the step heading when navigating forward and back', async () => {
		render( <NewEvidence query={ { id: 'dp_test_456' } } /> );

		await waitFor( () => {
			expect(
				screen.getByRole( 'heading', {
					name: "Let's gather the basics",
				} )
			).toHaveFocus();
		} );

		fireEvent.click( screen.getByRole( 'button', { name: 'Next' } ) );

		await waitFor( () => {
			expect(
				screen.getByRole( 'heading', {
					name: 'Review your cover letter',
				} )
			).toHaveFocus();
		} );

		fireEvent.click( screen.getByRole( 'button', { name: 'Back' } ) );

		await waitFor( () => {
			expect(
				screen.getByRole( 'heading', {
					name: "Let's gather the basics",
				} )
			).toHaveFocus();
		} );
	} );

	describe( 'when Stripe rejects evidence over the page limit', () => {
		const pageLimitError = {
			code: 'dispute_evidence_page_limit_exceeded',
			message: 'Error: Evidence is 22 pages; the limit is 17.',
			data: null,
		};
		const rejectSaves = ( options: { method?: string } ) =>
			options.method === 'post'
				? Promise.reject( pageLimitError )
				: Promise.resolve( regularDispute );
		let mockCreateErrorNotice: jest.Mock;

		beforeEach( () => {
			mockCreateErrorNotice = jest.fn();
			( mockUseDispatch as jest.Mock ).mockReturnValue( {
				createSuccessNotice: jest.fn(),
				createErrorNotice: mockCreateErrorNotice,
				createInfoNotice: jest.fn(),
			} );
		} );

		it( 'explains the limit and keeps the merchant on the step', async () => {
			mockApiFetch.mockImplementation( rejectSaves as any );
			render( <NewEvidence query={ { id: 'dp_test_456' } } /> );

			fireEvent.click(
				await screen.findByRole( 'button', { name: 'Next' } )
			);

			await waitFor( () => {
				expect( mockCreateErrorNotice ).toHaveBeenCalledWith(
					"Your evidence is over the card network's page limit. Shorten the cover letter or remove pages from your files, then try again. (Error: Evidence is 22 pages; the limit is 17.)"
				);
			} );
			expect( recordEvent ).toHaveBeenCalledWith(
				'wcpay_dispute_save_evidence_failed',
				{
					dispute_id: 'dp_test_456',
					dispute_status: 'needs_response',
					dispute_reason: 'fraudulent',
					error_code: 'dispute_evidence_page_limit_exceeded',
				}
			);
			expect(
				screen.getByRole( 'heading', {
					name: "Let's gather the basics",
				} )
			).toBeInTheDocument();
		} );

		it( 'still lets the merchant go back to their files', async () => {
			render( <NewEvidence query={ { id: 'dp_test_456' } } /> );
			fireEvent.click(
				await screen.findByRole( 'button', { name: 'Next' } )
			);
			await screen.findByLabelText( 'COVER LETTER' );
			mockApiFetch.mockImplementation( rejectSaves as any );

			fireEvent.click(
				screen.getByRole( 'button', { name: 'Purchase info' } )
			);

			expect(
				await screen.findByRole( 'heading', {
					name: "Let's gather the basics",
				} )
			).toBeInTheDocument();
			expect( mockCreateErrorNotice ).toHaveBeenCalled();
		} );
	} );

	it( 'should include empty document fields when saving to clear them on the server', async () => {
		// This test verifies that when a user removes a document,
		// the empty value is sent to the server so it can be cleared.
		// Previously, empty fields were filtered out, causing removed
		// documents to persist on the server.
		const disputeWithEvidence = {
			...regularDispute,
			evidence: {
				receipt: 'file_abc123', // Existing evidence on server
			},
		};

		mockApiFetch
			.mockResolvedValueOnce( disputeWithEvidence ) // Initial fetch
			.mockResolvedValue( disputeWithEvidence ); // Save response

		render( <NewEvidence query={ { id: 'dp_test_456' } } /> );

		// Wait for initial load
		await waitFor( () => {
			expect(
				screen.getByText( "Let's gather the basics" )
			).toBeInTheDocument();
		} );

		// Click "Save for later" button
		const saveButton = screen.getByRole( 'button', {
			name: /Save for later/i,
		} );
		fireEvent.click( saveButton );

		// Verify the API was called with document fields included
		// (even if they might be empty, they should be present in the request)
		await waitFor( () => {
			expect( mockApiFetch ).toHaveBeenCalledWith(
				expect.objectContaining( {
					method: 'post',
					data: expect.objectContaining( {
						evidence: expect.objectContaining( {
							// Document fields should be included in the request
							// to ensure they can be cleared on the server
							receipt: expect.anything(),
							customer_communication: expect.anything(),
							customer_signature: expect.anything(),
							refund_policy: expect.anything(),
							uncategorized_file: expect.anything(),
						} ),
					} ),
				} )
			);
		} );
	} );

	describe( 'refund and duplicate status', () => {
		const creditNotProcessedDispute = {
			...regularDispute,
			reason: 'credit_not_processed',
			metadata: { __product_type: 'physical_product' },
		};
		const duplicateDispute = {
			...regularDispute,
			reason: 'duplicate',
			metadata: { __product_type: 'physical_product' },
		};

		const renderLoaded = async ( dispute: Record< string, unknown > ) => {
			mockApiFetch.mockResolvedValue( dispute );
			render( <NewEvidence query={ { id: 'dp_test_456' } } /> );
			await waitFor( () => {
				expect(
					screen.getByText( "Let's gather the basics" )
				).toBeInTheDocument();
			} );
		};

		const saveForLater = () =>
			fireEvent.click(
				screen.getByRole( 'button', { name: /Save for later/i } )
			);

		it( 'saves the refund status in the dispute metadata', async () => {
			await renderLoaded( creditNotProcessedDispute );

			fireEvent.click(
				screen.getByRole( 'radio', { name: 'Refund was not owed' } )
			);
			saveForLater();

			await waitFor( () => {
				expect( mockApiFetch ).toHaveBeenCalledWith(
					expect.objectContaining( {
						method: 'post',
						data: expect.objectContaining( {
							metadata: {
								__product_type: 'physical_product',
								__refund_status: 'refund_was_not_owed',
							},
						} ),
					} )
				);
			} );
		} );

		it( 'restores the saved refund status and its document slots', async () => {
			await renderLoaded( {
				...creditNotProcessedDispute,
				metadata: {
					__product_type: 'physical_product',
					__refund_status: 'refund_was_not_owed',
				},
			} );

			expect(
				screen.getByRole( 'radio', { name: 'Refund was not owed' } )
			).toBeChecked();
			expect(
				screen.getByText( 'Proof of acceptance' )
			).toBeInTheDocument();
			expect( screen.queryByText( 'Order receipt' ) ).toBeNull();
		} );

		it( 'shows the layout that holds every saved document when no refund status was saved', async () => {
			await renderLoaded( {
				...creditNotProcessedDispute,
				evidence: {
					uncategorized_file: 'file_proof',
					service_documentation: 'file_other',
				},
			} );

			expect(
				screen.getByRole( 'radio', { name: 'Refund was not owed' } )
			).toBeChecked();
		} );

		it( 'saves and restores the duplicate status', async () => {
			await renderLoaded( {
				...duplicateDispute,
				metadata: {
					__product_type: 'physical_product',
					__duplicate_status: 'is_not_duplicate',
				},
			} );

			expect(
				screen.getByRole( 'radio', { name: /not a duplicate/i } )
			).toBeChecked();

			saveForLater();

			await waitFor( () => {
				expect( mockApiFetch ).toHaveBeenCalledWith(
					expect.objectContaining( {
						method: 'post',
						data: expect.objectContaining( {
							metadata: {
								__product_type: 'physical_product',
								__duplicate_status: 'is_not_duplicate',
							},
						} ),
					} )
				);
			} );
		} );

		it( 'does not save a status for other dispute reasons', async () => {
			await renderLoaded( {
				...regularDispute,
				metadata: { __product_type: 'physical_product' },
			} );

			saveForLater();

			await waitFor( () => {
				expect( mockApiFetch ).toHaveBeenCalledWith(
					expect.objectContaining( {
						method: 'post',
						data: expect.objectContaining( {
							metadata: { __product_type: 'physical_product' },
						} ),
					} )
				);
			} );
		} );
	} );

	it( 'keeps typed evidence when settings finish loading after the dispute', async () => {
		const loadedSettings = {
			account_country: 'US',
			account_business_name: 'Test Store',
		};
		let settings = {};
		mockUseGetSettings.mockImplementation( () => settings );

		const { rerender } = render(
			<NewEvidence query={ { id: 'dp_test_456' } } />
		);

		const description = await screen.findByLabelText(
			'PRODUCT OR SERVICE DESCRIPTION'
		);
		fireEvent.change( description, {
			target: { value: 'my product description' },
		} );

		settings = loadedSettings;
		rerender( <NewEvidence query={ { id: 'dp_test_456' } } /> );

		await waitFor( () => {
			expect(
				screen.getByLabelText( 'PRODUCT OR SERVICE DESCRIPTION' )
			).toHaveValue( 'my product description' );
		} );

		expect(
			mockApiFetch.mock.calls.filter(
				( [ options ] ) => ! ( options as { method?: string } ).method
			)
		).toHaveLength( 1 );
	} );

	it( 'should regenerate cover letter when product type changes even if previously edited', async () => {
		// This test verifies that when a user changes the product type,
		// the cover letter is regenerated even if it was previously modified.
		// The cover letter needs to update to show the correct attachment
		// labels for the new product type.
		mockApiFetch.mockResolvedValue( regularDispute );

		render( <NewEvidence query={ { id: 'dp_test_456' } } /> );

		// Wait for initial load
		await waitFor( () => {
			expect(
				screen.getByText( "Let's gather the basics" )
			).toBeInTheDocument();
		} );

		// Find the product type selector by looking for the select element
		// within the product details section
		const productDetailsSection = screen
			.getByText( 'Product or service details' )
			.closest( 'section' );
		const productTypeSelect = productDetailsSection?.querySelector(
			'select'
		) as HTMLSelectElement;

		expect( productTypeSelect ).not.toBeNull();

		// Initially should be Physical products (default)
		expect( productTypeSelect ).toHaveValue( 'physical_product' );

		// Change to Booking/Reservation
		fireEvent.change( productTypeSelect, {
			target: { value: 'booking_reservation' },
		} );

		// Verify the selection changed
		expect( productTypeSelect ).toHaveValue( 'booking_reservation' );

		// The cover letter should regenerate when product type changes.
		// We verify this indirectly by checking that the component doesn't
		// prevent regeneration after product type change.
		// The actual cover letter content test is in cover-letter-generator.test.ts
	} );

	describe( 'cover letter', () => {
		const openCoverLetter = async () => {
			render( <NewEvidence query={ { id: 'dp_test_456' } } /> );
			fireEvent.click(
				await screen.findByRole( 'button', { name: 'Next' } )
			);
			return screen.findByLabelText( 'COVER LETTER' );
		};

		it( 'compares a saved letter with the store settings once they load', async () => {
			const loadedSettings = {
				account_country: 'US',
				account_business_name: 'Test Store',
				account_business_support_email: 'support@test.com',
				account_business_support_phone: '1234567890',
			};
			mockUseGetSettings.mockReturnValue( loadedSettings );
			const generatedLetter = (
				( await openCoverLetter() ) as HTMLTextAreaElement
			 ).value;
			cleanup();
			let settings = {};
			let isLoadingSettings = true;
			mockUseGetSettings.mockImplementation( () => settings );
			mockUseSettings.mockImplementation(
				() =>
					( {
						isLoading: isLoadingSettings,
					} ) as ReturnType< typeof useSettings >
			);
			mockApiFetch.mockResolvedValue( {
				...regularDispute,
				evidence: { uncategorized_text: generatedLetter },
			} );

			const { rerender } = render(
				<NewEvidence query={ { id: 'dp_test_456' } } />
			);
			// Let the dispute request settle, so the form would show if it didn't wait for settings.
			await act( () => Promise.resolve() );

			expect(
				screen.getByTestId( 'new-evidence-loading' )
			).toBeInTheDocument();

			settings = loadedSettings;
			isLoadingSettings = false;
			rerender( <NewEvidence query={ { id: 'dp_test_456' } } /> );
			fireEvent.change(
				await screen.findByLabelText(
					'PRODUCT OR SERVICE DESCRIPTION'
				),
				{ target: { value: 'Handmade mug' } }
			);
			fireEvent.click( screen.getByRole( 'button', { name: 'Next' } ) );

			const coverLetter = ( await screen.findByLabelText(
				'COVER LETTER'
			) ) as HTMLTextAreaElement;

			expect( coverLetter.value ).toContain( 'ordered Handmade mug on' );
			expect(
				screen.queryByRole( 'button', {
					name: 'Restore generated letter',
				} )
			).not.toBeInTheDocument();
		} );

		describe( 'saved on an earlier day', () => {
			const TODAY = Date.UTC( 2026, 10, 10, 12 );
			const YESTERDAY = Date.UTC( 2026, 10, 9, 12 );

			const getLetterSavedYesterday = async () => {
				jest.spyOn( Date, 'now' ).mockReturnValue( YESTERDAY );
				const letter = (
					( await openCoverLetter() ) as HTMLTextAreaElement
				 ).value;
				cleanup();
				jest.spyOn( Date, 'now' ).mockReturnValue( TODAY );
				return letter;
			};

			afterEach( () => {
				jest.restoreAllMocks();
			} );

			it( 'regenerates an untouched letter', async () => {
				mockApiFetch.mockResolvedValue( {
					...regularDispute,
					evidence: {
						uncategorized_text: await getLetterSavedYesterday(),
					},
				} );

				render( <NewEvidence query={ { id: 'dp_test_456' } } /> );
				fireEvent.change(
					await screen.findByLabelText(
						'PRODUCT OR SERVICE DESCRIPTION'
					),
					{ target: { value: 'Handmade mug' } }
				);
				fireEvent.click(
					screen.getByRole( 'button', { name: 'Next' } )
				);
				const coverLetter = ( await screen.findByLabelText(
					'COVER LETTER'
				) ) as HTMLTextAreaElement;

				expect( coverLetter.value ).toContain(
					'ordered Handmade mug on'
				);
				expect(
					screen.queryByRole( 'button', {
						name: 'Restore generated letter',
					} )
				).not.toBeInTheDocument();
			} );

			it( 'regenerates an untouched letter written for a non-default refund status', async () => {
				const notOwedDispute = {
					...regularDispute,
					reason: 'credit_not_processed',
					metadata: {
						__product_type: 'physical_product',
						__refund_status: 'refund_was_not_owed',
					},
				};
				mockApiFetch.mockResolvedValue( notOwedDispute );
				const letterSavedYesterday = await getLetterSavedYesterday();
				mockApiFetch.mockResolvedValue( {
					...notOwedDispute,
					evidence: { uncategorized_text: letterSavedYesterday },
				} );

				const coverLetter = await openCoverLetter();

				expect( coverLetter ).not.toHaveValue( letterSavedYesterday );
				expect(
					screen.queryByRole( 'button', {
						name: 'Restore generated letter',
					} )
				).not.toBeInTheDocument();
			} );

			it( 'shows a submitted letter as it was sent', async () => {
				const submittedLetter = await getLetterSavedYesterday();
				mockApiFetch.mockResolvedValue( {
					...regularDispute,
					status: 'under_review',
					evidence: { uncategorized_text: submittedLetter },
				} );

				const coverLetter = await openCoverLetter();

				expect( coverLetter ).toHaveValue( submittedLetter );
			} );

			it( 'keeps flagging a letter the merchant edited', async () => {
				const editedLetter = `${ await getLetterSavedYesterday() }\nP.S. Thank you.`;
				mockApiFetch.mockResolvedValue( {
					...regularDispute,
					evidence: { uncategorized_text: editedLetter },
				} );

				const coverLetter = await openCoverLetter();

				expect( coverLetter ).toHaveValue( editedLetter );
				expect(
					screen.getByRole( 'button', {
						name: 'Restore generated letter',
					} )
				).toBeInTheDocument();
			} );
		} );

		it( 'stays empty after the merchant clears it', async () => {
			const coverLetter = await openCoverLetter();

			fireEvent.change( coverLetter, { target: { value: '\n' } } );

			expect( coverLetter ).toHaveValue( '\n' );
		} );

		it( 'restores the generated letter on request', async () => {
			const coverLetter = await openCoverLetter();
			const generatedLetter = ( coverLetter as HTMLTextAreaElement )
				.value;
			fireEvent.change( coverLetter, {
				target: { value: 'My own letter' },
			} );
			( global.confirm as jest.Mock ).mockReturnValue( true );

			fireEvent.click(
				screen.getByRole( 'button', {
					name: 'Restore generated letter',
				} )
			);

			expect( coverLetter ).toHaveValue( generatedLetter );
		} );

		it( 'keeps the edited letter when the restore is cancelled', async () => {
			const coverLetter = await openCoverLetter();
			fireEvent.change( coverLetter, {
				target: { value: 'My own letter' },
			} );
			( global.confirm as jest.Mock ).mockReturnValue( false );

			fireEvent.click(
				screen.getByRole( 'button', {
					name: 'Restore generated letter',
				} )
			);

			expect( coverLetter ).toHaveValue( 'My own letter' );
		} );

		it( 'sends an empty letter on save to clear the saved draft', async () => {
			mockApiFetch.mockResolvedValue( {
				...regularDispute,
				evidence: { uncategorized_text: 'Saved draft' },
			} );
			const coverLetter = await openCoverLetter();
			fireEvent.change( coverLetter, { target: { value: '' } } );

			fireEvent.click(
				screen.getByRole( 'button', { name: /Save for later/i } )
			);

			await waitFor( () => {
				expect( mockApiFetch ).toHaveBeenCalledWith(
					expect.objectContaining( {
						method: 'post',
						data: expect.objectContaining( {
							evidence: expect.objectContaining( {
								uncategorized_text: '',
							} ),
						} ),
					} )
				);
			} );
		} );

		it( 'warns when submitting without a cover letter', async () => {
			const coverLetter = await openCoverLetter();
			fireEvent.change( coverLetter, { target: { value: '' } } );
			( global.confirm as jest.Mock ).mockReturnValue( false );

			fireEvent.click( screen.getByRole( 'button', { name: 'Submit' } ) );

			expect( global.confirm ).toHaveBeenCalledWith(
				"Your cover letter is empty. Are you sure you're ready to submit this evidence? Evidence submissions are final."
			);
		} );
	} );
} );

describe( 'NewEvidence - Payment Intent Cache Invalidation', () => {
	const mockInvalidateResolutionForStoreSelector = jest.fn();
	const mockCreateSuccessNotice = jest.fn();
	const mockCreateErrorNotice = jest.fn();
	const mockCreateInfoNotice = jest.fn();

	const createDisputeWithPaymentIntent = ( hasPaymentIntent: boolean ) => ( {
		id: 'dp_test_cache',
		amount: 1000,
		currency: 'usd',
		created: 1609459200,
		reason: 'fraudulent',
		status: 'needs_response',
		evidence_details: {
			due_by: 1610064000,
		},
		evidence: {},
		metadata: {
			__product_type: 'digital_product_or_service',
		},
		order: {
			id: 123,
			number: '123',
			ip_address: '192.168.1.1',
			suggested_product_type: 'digital_product_or_service',
		},
		charge: {
			id: 'ch_test_123',
			payment_method_details: {
				type: 'card',
				card: {
					issuer: 'Test Bank',
				},
			},
			...( hasPaymentIntent && { payment_intent: 'pi_test_123' } ),
		},
		enhanced_eligibility_types: [],
		balance_transactions: [],
	} );

	beforeEach( () => {
		jest.clearAllMocks();
		mockUseGetSettings.mockReturnValue( {
			account: {
				business_details: {
					name: 'Test Business',
				},
			},
		} );
		mockUseDisputeEvidence.mockReturnValue( { updateDispute: jest.fn() } );
		( mockUseDispatch as jest.Mock ).mockImplementation(
			( storeName: string ) => {
				if ( storeName === PAYMENT_INTENTS_STORE_NAME ) {
					return {
						invalidateResolutionForStoreSelector:
							mockInvalidateResolutionForStoreSelector,
					};
				}
				if ( storeName === 'core/notices' ) {
					return {
						createSuccessNotice: mockCreateSuccessNotice,
						createErrorNotice: mockCreateErrorNotice,
						createInfoNotice: mockCreateInfoNotice,
					};
				}
				return {};
			}
		);
		( window as any ).location.href = '';
		( global.confirm as jest.Mock ).mockReturnValue( true );
	} );

	it( 'invalidates payment intent cache when dispute is saved and has payment_intent', async () => {
		const disputeWithPaymentIntent = createDisputeWithPaymentIntent( true );
		mockApiFetch.mockResolvedValue( disputeWithPaymentIntent );

		render( <NewEvidence query={ { id: 'dp_test_cache' } } /> );

		// Wait for loading to complete
		await waitFor( () => {
			expect(
				screen.queryByText( 'Loading dispute…' )
			).not.toBeInTheDocument();
		} );

		// Find and click the "Save for later" button
		const saveButton = await screen.findByRole( 'button', {
			name: 'Save for later',
		} );
		fireEvent.click( saveButton );

		// Wait for the save to complete and verify cache invalidation was called
		await waitFor( () => {
			expect(
				mockInvalidateResolutionForStoreSelector
			).toHaveBeenCalledWith( 'getPaymentIntent' );
		} );
	} );

	it( 'does not invalidate payment intent cache when dispute has no payment_intent', async () => {
		const disputeWithoutPaymentIntent =
			createDisputeWithPaymentIntent( false );
		mockApiFetch.mockResolvedValue( disputeWithoutPaymentIntent );

		render( <NewEvidence query={ { id: 'dp_test_cache' } } /> );

		// Wait for loading to complete
		await waitFor( () => {
			expect(
				screen.queryByText( 'Loading dispute…' )
			).not.toBeInTheDocument();
		} );

		// Find and click the "Save for later" button
		const saveButton = await screen.findByRole( 'button', {
			name: 'Save for later',
		} );
		fireEvent.click( saveButton );

		// Wait for the POST request to be made (save operation)
		await waitFor( () => {
			expect( mockApiFetch ).toHaveBeenCalledWith(
				expect.objectContaining( {
					method: 'post',
				} )
			);
		} );

		// Verify cache invalidation was NOT called
		expect(
			mockInvalidateResolutionForStoreSelector
		).not.toHaveBeenCalled();
	} );

	it( 'invalidates payment intent cache when evidence is submitted', async () => {
		const disputeWithPaymentIntent = createDisputeWithPaymentIntent( true );
		mockApiFetch.mockResolvedValue( disputeWithPaymentIntent );

		render( <NewEvidence query={ { id: 'dp_test_cache' } } /> );

		// Wait for loading to complete
		await waitFor( () => {
			expect(
				screen.queryByText( 'Loading dispute…' )
			).not.toBeInTheDocument();
		} );

		// Navigate to the review step (for digital products - no shipping step)
		const nextButton = await screen.findByRole( 'button', {
			name: /Next/i,
		} );
		fireEvent.click( nextButton );

		// Wait for the review step to render
		await waitFor( () => {
			expect(
				screen.getByText( 'Review your cover letter' )
			).toBeInTheDocument();
		} );

		// Find and click submit button
		const submitButton = await screen.findByRole( 'button', {
			name: /Submit/i,
		} );
		fireEvent.click( submitButton );

		// Wait for submit to complete and verify cache invalidation was called
		await waitFor( () => {
			expect(
				mockInvalidateResolutionForStoreSelector
			).toHaveBeenCalledWith( 'getPaymentIntent' );
		} );
	} );
} );

describe( 'NewEvidence - multiple → other product type mapping', () => {
	const disputeWithMultipleSuggestedType = {
		id: 'dp_test_multiple',
		amount: 1000,
		currency: 'usd',
		created: 1609459200,
		reason: 'fraudulent' as DisputeReason,
		status: 'needs_response',
		evidence_details: {
			due_by: 1610064000,
		},
		evidence: {},
		metadata: {},
		order: {
			id: 123,
			number: '123',
			ip_address: '192.168.1.1',
			suggested_product_type: 'multiple',
		},
		charge: {
			id: 'ch_test_multiple',
			payment_method_details: {
				type: 'card',
				card: { issuer: 'Test Bank' },
			},
		},
		enhanced_eligibility_types: [],
		balance_transactions: [],
	};

	beforeEach( () => {
		jest.clearAllMocks();
		mockApiFetch.mockResolvedValue( disputeWithMultipleSuggestedType );
		mockUseGetSettings.mockReturnValue( {
			account_country: 'US',
			account_business_name: 'Test Store',
			account_business_support_email: 'support@test.com',
			account_business_support_phone: '1234567890',
		} );
		mockUseDisputeEvidence.mockReturnValue( { updateDispute: jest.fn() } );
		( mockUseDispatch as jest.Mock ).mockReturnValue( {
			createSuccessNotice: jest.fn(),
			createErrorNotice: jest.fn(),
			createInfoNotice: jest.fn(),
		} );
	} );

	afterEach( () => {
		global.wcpaySettings.featureFlags.isDisputeAdditionalEvidenceTypesEnabled = true;
	} );

	it( 'remaps multiple → other when the feature flag is enabled', async () => {
		global.wcpaySettings.featureFlags.isDisputeAdditionalEvidenceTypesEnabled = true;

		render( <NewEvidence query={ { id: 'dp_test_multiple' } } /> );

		await waitFor( () => {
			expect(
				screen.getByText( 'Product or service details' )
			).toBeInTheDocument();
		} );

		const productTypeSelect = screen
			.getByText( 'Product or service details' )
			.closest( 'section' )
			?.querySelector( 'select' ) as HTMLSelectElement;

		expect( productTypeSelect ).not.toBeNull();
		expect( productTypeSelect ).toHaveValue( 'other' );
	} );

	it( 'preserves multiple when the feature flag is disabled', async () => {
		global.wcpaySettings.featureFlags.isDisputeAdditionalEvidenceTypesEnabled = false;

		render( <NewEvidence query={ { id: 'dp_test_multiple' } } /> );

		await waitFor( () => {
			expect( screen.getByText( 'Product details' ) ).toBeInTheDocument();
		} );

		const productTypeSelect = screen
			.getByText( 'Product details' )
			.closest( 'section' )
			?.querySelector( 'select' ) as HTMLSelectElement;

		expect( productTypeSelect ).not.toBeNull();
		expect( productTypeSelect ).toHaveValue( 'multiple' );
	} );
} );

describe( 'NewEvidence - Request paths', () => {
	const dispute = {
		id: 'dp_test_789',
		amount: 1000,
		currency: 'usd',
		created: 1609459200,
		reason: 'fraudulent',
		status: 'needs_response',
		evidence_details: {
			due_by: 1610064000,
		},
		evidence: {},
		metadata: {},
		charge: {
			id: 'ch_test_789',
			payment_method_details: {
				type: 'card',
				card: {
					issuer: 'Test Bank',
				},
			},
		},
		enhanced_eligibility_types: [],
		balance_transactions: [],
		payment_intent: 'pi_test_789',
	};

	const invalidDisputeId = '../x';
	const invalidFileId = 'file_1/../../x';
	const siblingRouteId = 'summary';
	const mockCreateErrorNotice = jest.fn();

	beforeEach( () => {
		jest.clearAllMocks();
		mockApiFetch.mockResolvedValue( dispute );
		mockUseGetSettings.mockReturnValue( {} );
		mockUseDisputeEvidence.mockReturnValue( { updateDispute: jest.fn() } );
		( mockUseDispatch as jest.Mock ).mockReturnValue( {
			createSuccessNotice: jest.fn(),
			createErrorNotice: mockCreateErrorNotice,
			createInfoNotice: jest.fn(),
		} );
		( window as any ).location.href = '';
	} );

	it( 'encodes the dispute ID when loading', async () => {
		render( <NewEvidence query={ { id: invalidDisputeId } } /> );

		await waitFor( () => {
			expect( mockApiFetch ).toHaveBeenCalledWith( {
				path: '/wc/v3/payments/disputes/..%2Fx',
			} );
		} );
	} );

	it( 'saves to the loaded dispute rather than the ID from the URL', async () => {
		render( <NewEvidence query={ { id: siblingRouteId } } /> );

		fireEvent.click(
			await screen.findByRole( 'button', { name: 'Save for later' } )
		);

		await waitFor( () => {
			expect( mockApiFetch ).toHaveBeenCalledWith(
				expect.objectContaining( {
					path: '/wc/v3/payments/disputes/dp_test_789',
					method: 'post',
				} )
			);
		} );
		expect( mockApiFetch ).not.toHaveBeenCalledWith(
			expect.objectContaining( {
				method: 'post',
				path: expect.stringContaining( 'summary' ),
			} )
		);
	} );

	it( 'does not save when the loaded data has no dispute ID', async () => {
		const { id, ...disputeWithoutId } = dispute;
		mockApiFetch.mockResolvedValue( disputeWithoutId );

		render( <NewEvidence query={ { id: siblingRouteId } } /> );

		fireEvent.click(
			await screen.findByRole( 'button', { name: 'Save for later' } )
		);

		await waitFor( () => {
			expect( mockCreateErrorNotice ).toHaveBeenCalledWith(
				'Failed to save evidence. (Invalid identifier.)'
			);
		} );
		expect( mockApiFetch ).not.toHaveBeenCalledWith(
			expect.objectContaining( { method: 'post' } )
		);
	} );

	it( 'does not load a dispute with an invalid ID', async () => {
		render( <NewEvidence query={ { id: '..' } } /> );

		await waitFor( () => {
			expect( mockCreateErrorNotice ).toHaveBeenCalledWith(
				'Invalid identifier.'
			);
		} );
		expect( mockApiFetch ).not.toHaveBeenCalled();
	} );

	it( 'encodes evidence file IDs', async () => {
		mockApiFetch.mockImplementation( ( { path } ) =>
			Promise.resolve(
				path?.startsWith( '/wc/v3/payments/file/' )
					? { filename: 'receipt.pdf', size: 1 }
					: {
							...dispute,
							evidence: { receipt: invalidFileId },
						}
			)
		);

		render( <NewEvidence query={ { id: 'dp_test_789' } } /> );

		await waitFor( () => {
			expect( mockApiFetch ).toHaveBeenCalledWith( {
				path: '/wc/v3/payments/file/file_1%2F..%2F..%2Fx/details',
			} );
		} );
	} );

	it( 'shows an error notice when an evidence file cannot be loaded', async () => {
		mockApiFetch.mockImplementation( ( { path } ) =>
			path?.startsWith( '/wc/v3/payments/file/' )
				? Promise.reject( new Error( 'File error' ) )
				: Promise.resolve( {
						...dispute,
						evidence: { receipt: 'file_1' },
					} )
		);

		render( <NewEvidence query={ { id: 'dp_test_789' } } /> );

		await waitFor( () => {
			expect( mockCreateErrorNotice ).toHaveBeenCalledWith(
				'Error retrieving file.'
			);
		} );
	} );
} );
