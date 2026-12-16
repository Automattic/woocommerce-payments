/** @format **/

/**
 * External dependencies
 */
import React, { useState, useEffect, useMemo, useRef } from 'react';
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';
import { useDispatch } from '@wordpress/data';
import { chevronLeft, chevronRight } from '@wordpress/icons';
import HelpOutlineIcon from 'gridicons/dist/help-outline';

/**
 * Internal dependencies.
 */
import { recordEvent } from 'tracks';
import { TestModeNotice } from 'components/test-mode-notice';
import ErrorBoundary from 'components/error-boundary';
import Paragraphs from 'components/paragraphs';
import { reasons } from 'wcpay/disputes/strings';
import { isVisaComplianceDispute } from 'wcpay/disputes/utils';
import OrderLink from 'components/order-link';
import DisputeNotice from 'payment-details/dispute-details/dispute-notice';
import DisputeDueByDate from 'payment-details/dispute-details/dispute-due-by-date';
import { ClickTooltip } from 'components/tooltip';
import { HorizontalList } from 'components/horizontal-list';
import { formatExplicitCurrency } from 'multi-currency/interface/functions';
import { formatDateTimeFromTimestamp } from 'wcpay/utils/date-time';
import { getBankName } from 'utils/charge';
import { encodePathSegment } from 'utils/path-segment';
import {
	generateCoverLetter,
	getBusinessDetails,
	isSameCoverLetterIgnoringDate,
} from './cover-letter-generator';
import { useDisputeEvidence } from 'wcpay/data/disputes';
import { useGetSettings, useSettings } from 'wcpay/data/settings';
// The only dispatch made through this store handle invalidates getPaymentIntent,
// which now lives in the payment-intents store.
import { store as paymentIntentsStore } from 'wcpay/data/payment-intents';
import CustomerDetails from './customer-details';
import { getErrorMessage } from './utils';
import ProductDetails from './product-details';
import RecommendedDocuments from './recommended-documents';
import InlineNotice from 'components/inline-notice';
import ShippingDetails from './shipping-details';
import CoverLetter from './cover-letter';
import { resolveProductType } from './resolve-product-type';
import {
	resolveEvidenceStatuses,
	refundStatuses,
	duplicateStatuses,
} from './resolve-evidence-status';
import {
	Button,
	ExternalLink,
	HorizontalRule,
	Spinner,
	Flex,
	FlexItem,
	TextareaControl,
} from '@wordpress/components';
import { getAdminUrl } from 'wcpay/utils';
import { StepperPanel } from 'wcpay/components/stepper';
import {
	Accordion,
	AccordionBody,
	AccordionRow,
} from 'wcpay/components/accordion';
import Page from 'wcpay/components/page';
import { createInterpolateElement } from '@wordpress/element';
import {
	DOCUMENT_FIELD_KEYS,
	getRecommendedDocumentFields,
	getRecommendedShippingDocumentFields,
} from './recommended-document-fields';
import { RecommendedDocument, EvidenceState } from './types';

import './style.scss';
import RefundStatus from './refund-status';
import DuplicateStatus from './duplicate-status';
import ConfirmationScreen from './confirmation-screen';
import { needsShipping, ReasonsNoShipping } from './shipping-utils';

// Re-export for backwards compatibility
export { needsShipping, ReasonsNoShipping };

// Stepper headings/subheadings
const steps = [
	{
		heading: "Let's gather the basics",
		subheading:
			"The more info you can provide, the stronger your case will be. To speed things up, we've prefilled some fields for you — please check for accuracy and upload any relevant documents.",
	},
	{
		heading: 'Add your shipping details',
		subheading:
			"We've prefilled some of this for you — please check that it's correct and upload the recommended document.",
	},
	{
		heading: 'Review your cover letter',
		subheading:
			"Using the information you've provided, we've automatically generated a cover letter for you. Before submitting to your customer's bank, please check all of the details are correct and make any required changes.",
	},
];

const ownUploadErrorCodes = [
	'wcpay_evidence_file_max_size',
	'wcpay_evidence_file_php_upload_error',
];

const getDisputePath = ( id: string ) =>
	`/wc/v3/payments/disputes/${ encodePathSegment( id ) }`;

type SaveResult = 'saved' | 'unsaved' | 'over_page_limit';

// --- Main Component ---
export default ( { query }: { query: { id: string } } ) => {
	const disputeId = query.id;
	const [ dispute, setDispute ] = useState< any >();
	const [ evidence, setEvidence ] = useState< EvidenceState >( {} );
	const [ productType, setProductType ] = useState< string >( '' );
	const [ isInitialLoading, setIsInitialLoading ] = useState( true );
	const [ currentStep, setCurrentStep ] = useState( 0 );
	const [ pageLimitError, setPageLimitError ] = useState< {
		message?: string;
	} >();
	const pageLimitNoticeRef = useRef< HTMLElement >( null );
	const [ isAccordionOpen, setIsAccordionOpen ] = useState( true );
	const [ productDescription, setProductDescription ] = useState( '' );
	const [ coverLetter, setCoverLetter ] = useState( '' );
	const [ isCoverLetterManuallyEdited, setIsCoverLetterManuallyEdited ] =
		useState( false );
	const [ shippingCarrier, setShippingCarrier ] = useState( '' );
	const [ shippingDate, setShippingDate ] = useState( '' );
	const [ shippingTrackingNumber, setShippingTrackingNumber ] =
		useState( '' );
	const [ shippingAddress, setShippingAddress ] = useState( '' );
	const [ isUploading, setIsUploading ] = useState<
		Record< string, boolean >
	>( {} );
	const [ fileSizes, setFileSizes ] = useState< Record< string, number > >(
		{}
	);
	// This is used to display the file name in the UI.
	const [ uploadedFiles, setUploadedFiles ] = useState<
		Record< string, string >
	>( {} );
	const { createSuccessNotice, createErrorNotice, createInfoNotice } =
		useDispatch( 'core/notices' );
	const storeDispatch = useDispatch( paymentIntentsStore ) as {
		invalidateResolutionForStoreSelector: ( selector: string ) => void;
	};
	const { updateDispute: updateDisputeInStore } = useDisputeEvidence();
	const settings = useGetSettings();
	const { isLoading: isLoadingSettings } = useSettings();
	const bankName = dispute?.charge ? getBankName( dispute.charge ) : null;
	const [ refundStatus, setRefundStatus ] = useState< string >(
		refundStatuses[ 0 ]
	);
	const [ duplicateStatus, setDuplicateStatus ] = useState< string >(
		duplicateStatuses[ 0 ]
	);

	// Refs for heading elements to focus on step navigation
	const stepHeadingRef = useRef< HTMLHeadingElement >( null );
	const [ showConfirmation, setShowConfirmation ] = useState( false );

	const getDisputeTracksProperties = () => ( {
		dispute_id: dispute.id,
		dispute_status: dispute.status,
		dispute_reason: dispute.reason,
	} );

	const isFeatureFlagEnabled =
		wcpaySettings?.featureFlags?.isDisputeAdditionalEvidenceTypesEnabled ||
		false;

	// --- Data loading ---
	useEffect( () => {
		// A saved letter counts as hand-edited when it differs from one generated now, and the
		// generated letter includes the support email and phone from settings. Comparing before
		// settings load would flag an untouched letter. A failed settings fetch still finishes
		// resolving, so the form loads with empty settings instead of waiting forever.
		if ( isLoadingSettings ) {
			return;
		}
		const fetchDispute = async () => {
			try {
				setIsInitialLoading( true );
				const d: any = await apiFetch( {
					path: getDisputePath( disputeId ),
				} );
				setDispute( d );
				const fetchedBankName = d.charge
					? getBankName( d.charge )
					: null;
				const isFetchedDisputeVisaCompliance =
					isVisaComplianceDispute( d );
				// Prefer the saved metadata value for product type, as it will be empty on the merchant's first visit.
				// After the merchant saves the dispute challenge, this metadata will be populated and should be used.
				const suggestedProductType = resolveProductType(
					d.metadata,
					d.order?.suggested_product_type,
					isFeatureFlagEnabled
				);
				setProductType( suggestedProductType );
				const savedStatuses = resolveEvidenceStatuses(
					d,
					suggestedProductType
				);
				setRefundStatus( savedStatuses.refundStatus );
				setDuplicateStatus( savedStatuses.duplicateStatus );
				// Load saved product description from evidence or level3 line items
				const level3ProductNames = d.charge?.level3?.line_items
					?.map( ( item: any ) => item.product_description )
					.filter( Boolean )
					.join( ', ' );
				setProductDescription(
					d.evidence?.product_description || level3ProductNames || ''
				);
				// Load saved shipping details from evidence
				setShippingCarrier( d.evidence?.shipping_carrier || '' );
				setShippingDate( d.evidence?.shipping_date || '' );
				setShippingTrackingNumber(
					d.evidence?.shipping_tracking_number || ''
				);
				setShippingAddress( d.evidence?.shipping_address || '' );
				// Load saved file IDs from evidence
				setEvidence( ( prev: EvidenceState ) => ( {
					...prev,
					receipt: d.evidence?.receipt || '',
					customer_communication:
						d.evidence?.customer_communication || '',
					customer_signature: d.evidence?.customer_signature || '',
					refund_policy: d.evidence?.refund_policy || '',
					duplicate_charge_documentation:
						d.evidence?.duplicate_charge_documentation || '',
					shipping_documentation:
						d.evidence?.shipping_documentation || '',
					service_documentation:
						d.evidence?.service_documentation || '',
					cancellation_policy: d.evidence?.cancellation_policy || '',
					cancellation_rebuttal:
						d.evidence?.cancellation_rebuttal || '',
					access_activity_log: d.evidence?.access_activity_log || '',
					uncategorized_file: d.evidence?.uncategorized_file || '',
				} ) );

				// Set cover letter from saved evidence or generate new one
				const savedCoverLetter = d.evidence?.uncategorized_text;
				if ( savedCoverLetter ) {
					setCoverLetter( savedCoverLetter );
					if (
						isFetchedDisputeVisaCompliance &&
						isFeatureFlagEnabled
					) {
						// For Visa Compliance disputes, always consider the cover letter as manually edited
						setIsCoverLetterManuallyEdited( true );
					} else {
						// Create a dispute object with current evidence state for comparison
						const disputeWithCurrentEvidence = {
							...d,
							evidence: {
								...d.evidence,
								product_description:
									d.evidence?.product_description || '',
								receipt: d.evidence?.receipt || '',
								customer_communication:
									d.evidence?.customer_communication || '',
								customer_signature:
									d.evidence?.customer_signature || '',
								refund_policy: d.evidence?.refund_policy || '',
								duplicate_charge_documentation:
									d.evidence
										?.duplicate_charge_documentation || '',
								shipping_documentation:
									d.evidence?.shipping_documentation || '',
								service_documentation:
									d.evidence?.service_documentation || '',
								cancellation_policy:
									d.evidence?.cancellation_policy || '',
								cancellation_rebuttal:
									d.evidence?.cancellation_rebuttal || '',
								access_activity_log:
									d.evidence?.access_activity_log || '',
								uncategorized_file:
									d.evidence?.uncategorized_file || '',
								shipping_carrier:
									d.evidence?.shipping_carrier || '',
								shipping_date: d.evidence?.shipping_date || '',
								shipping_tracking_number:
									d.evidence?.shipping_tracking_number || '',
								shipping_address:
									d.evidence?.shipping_address || '',
							},
						};
						// Only mark as manually edited if it differs from what would be auto-generated
						const generatedContent = generateCoverLetter(
							disputeWithCurrentEvidence,
							getBusinessDetails(),
							settings,
							fetchedBankName,
							savedStatuses.refundStatus,
							savedStatuses.duplicateStatus,
							suggestedProductType
						);
						setIsCoverLetterManuallyEdited(
							! isSameCoverLetterIgnoringDate(
								savedCoverLetter,
								generatedContent
							)
						);
					}
				} else if (
					isFetchedDisputeVisaCompliance &&
					isFeatureFlagEnabled
				) {
					setCoverLetter( '' );
					// For Visa Compliance disputes, always consider the cover letter as manually edited
					setIsCoverLetterManuallyEdited( true );
				} else {
					// Generate new cover letter
					const generatedCoverLetter = generateCoverLetter(
						d,
						getBusinessDetails(),
						settings,
						fetchedBankName,
						savedStatuses.refundStatus,
						savedStatuses.duplicateStatus,
						suggestedProductType
					);
					setCoverLetter( generatedCoverLetter );
					setIsCoverLetterManuallyEdited( false );
				}
			} catch ( error ) {
				createErrorNotice( getErrorMessage( error ) );
			} finally {
				setIsInitialLoading( false );
			}
		};
		fetchDispute();
		// Load once per dispute: each run resets the form to the saved evidence, so re-running when
		// settings or the status selections change would wipe what the merchant has typed. The
		// evidence update effect regenerates the cover letter when those values change.
		// isLoadingSettings flips to false once per page load, as nothing invalidates getSettings.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ disputeId, isLoadingSettings ] );

	// --- File name display logic ---
	useEffect( () => {
		const fetchFile = async () => {
			const allFileKeys = Object.values( DOCUMENT_FIELD_KEYS );
			// Filter out the file keys that are not in the dispute evidence.
			const fileKeys = allFileKeys.filter(
				( fileKey ) => dispute?.evidence?.[ fileKey ]
			);
			// If we don't have any file keys, return.
			if ( fileKeys.length === 0 ) return;
			// If we already loaded the file details, return.
			if ( Object.keys( uploadedFiles ).length > 0 ) return;
			try {
				// Build the URLS to bulk fetch the file details.
				const fileDetails = await Promise.all(
					fileKeys.map( async ( fileKey ) => {
						const fileId = dispute?.evidence?.[ fileKey ];
						if ( ! fileId ) return null;
						const file: any = await apiFetch( {
							path: `/wc/v3/payments/file/${ encodePathSegment(
								fileId
							) }/details`,
						} );
						return {
							fileKey: fileKey,
							filename: file.filename,
							size: file.size,
						};
					} )
				);
				const filteredFileDetails = fileDetails.filter(
					( fileDetail ) => fileDetail !== null
				);
				setUploadedFiles( ( prev ) => ( {
					...prev,
					...Object.fromEntries(
						filteredFileDetails.map( ( fileDetail ) => [
							fileDetail?.fileKey,
							fileDetail?.filename,
						] )
					),
				} ) );
				// Also set the file sizes
				setFileSizes( ( prev ) => ( {
					...prev,
					...Object.fromEntries(
						filteredFileDetails.map( ( fileDetail ) => [
							fileDetail?.fileKey,
							fileDetail?.size,
						] )
					),
				} ) );
			} catch ( error ) {
				createErrorNotice(
					__( 'Error retrieving file.', 'woocommerce-payments' )
				);
			}
		};
		fetchFile();
		// eslint-disable-next-line react-hooks/exhaustive-deps -- We only want to fetch the file details when uploadedFiles changes.
	}, [ dispute?.evidence ] );

	// --- Read-only logic ---
	const readOnly =
		dispute &&
		dispute.status !== 'needs_response' &&
		dispute.status !== 'warning_needs_response';

	// Update cover letter when evidence changes
	useEffect( () => {
		if ( ! dispute || ! settings ) return;
		// Show a submitted letter as the bank got it, not rebuilt with today's date.
		if ( readOnly ) {
			return;
		}

		// Get the document fields that are applicable for the current reason + product type
		// This ensures we only include evidence for fields shown in the current UI
		const applicableDocumentFields = getRecommendedDocumentFields(
			dispute.reason,
			dispute.reason === 'credit_not_processed'
				? refundStatus
				: undefined,
			dispute.reason === 'duplicate' ? duplicateStatus : undefined,
			productType,
			dispute.enhanced_eligibility_types
		);
		const applicableFieldKeys = new Set(
			applicableDocumentFields.map( ( field ) => field.key )
		);

		// Helper to get evidence value only if the field is applicable
		const getApplicableEvidence = (
			key: string,
			value: string | undefined
		) => ( applicableFieldKeys.has( key ) ? value || '' : '' );

		// Create a dispute object with current evidence state for generation
		// Only include evidence for fields that are applicable to the current product type
		const disputeWithCurrentEvidence = {
			...dispute,
			evidence: {
				...dispute.evidence,
				product_description: productDescription,
				receipt: getApplicableEvidence( 'receipt', evidence.receipt ),
				customer_communication: getApplicableEvidence(
					'customer_communication',
					evidence.customer_communication
				),
				customer_signature: getApplicableEvidence(
					'customer_signature',
					evidence.customer_signature
				),
				refund_policy: getApplicableEvidence(
					'refund_policy',
					evidence.refund_policy
				),
				duplicate_charge_documentation: getApplicableEvidence(
					'duplicate_charge_documentation',
					evidence.duplicate_charge_documentation
				),
				shipping_documentation: evidence.shipping_documentation,
				service_documentation: getApplicableEvidence(
					'service_documentation',
					evidence.service_documentation
				),
				cancellation_policy: getApplicableEvidence(
					'cancellation_policy',
					evidence.cancellation_policy
				),
				cancellation_rebuttal: getApplicableEvidence(
					'cancellation_rebuttal',
					evidence.cancellation_rebuttal
				),
				access_activity_log: getApplicableEvidence(
					'access_activity_log',
					evidence.access_activity_log
				),
				uncategorized_file: getApplicableEvidence(
					'uncategorized_file',
					evidence.uncategorized_file
				),
				shipping_carrier: shippingCarrier,
				shipping_date: shippingDate,
				shipping_tracking_number: shippingTrackingNumber,
				shipping_address: shippingAddress,
			},
		};

		const generatedCoverLetter = generateCoverLetter(
			disputeWithCurrentEvidence,
			getBusinessDetails(),
			settings,
			bankName,
			refundStatus,
			duplicateStatus,
			productType
		);

		// Only auto-update if not manually edited, or if the current content matches what was previously generated
		if (
			! isCoverLetterManuallyEdited ||
			coverLetter === generatedCoverLetter
		) {
			setCoverLetter( generatedCoverLetter );
			setIsCoverLetterManuallyEdited( false );
		}
	}, [
		dispute,
		settings,
		bankName,
		isCoverLetterManuallyEdited,
		evidence,
		productDescription,
		shippingCarrier,
		shippingDate,
		shippingTrackingNumber,
		shippingAddress,
		refundStatus,
		duplicateStatus,
		coverLetter,
		productType,
		readOnly,
	] );

	// --- Step logic ---
	const disputeReason = dispute?.reason;
	const hasShipping = needsShipping( disputeReason, productType );
	let panelHeadings = [ 'Purchase info', 'Review' ];
	const isVisaCompliance = isVisaComplianceDispute( dispute );
	if ( isVisaCompliance && isFeatureFlagEnabled ) {
		panelHeadings = [ 'Dispute information' ];
	} else if ( hasShipping ) {
		panelHeadings = [ 'Purchase info', 'Shipping details', 'Review' ];
	}

	useEffect( () => {
		setIsAccordionOpen( currentStep === 0 );
	}, [ currentStep ] );

	// Clear shipping information when shipping is not needed
	useEffect( () => {
		if ( ! hasShipping ) {
			setShippingCarrier( '' );
			setShippingDate( '' );
			setShippingTrackingNumber( '' );
			setShippingAddress( '' );
			// Clear shipping documentation from evidence
			setEvidence( ( prev: EvidenceState ) => ( {
				...prev,
				shipping_documentation: '',
			} ) );
		}
	}, [ hasShipping ] );

	// --- File upload logic ---
	const isUploadingEvidence = () =>
		Object.values( isUploading ).some( Boolean );

	// --- Save/submit logic ---
	const handleSaveSuccess = ( submit: boolean ) => {
		const message = submit
			? __( 'Evidence submitted!', 'woocommerce-payments' )
			: __( 'Evidence saved!', 'woocommerce-payments' );

		recordEvent(
			submit
				? 'wcpay_dispute_submit_evidence_success'
				: 'wcpay_dispute_save_evidence_success',
			getDisputeTracksProperties()
		);

		createSuccessNotice( message, {
			id: submit
				? 'evidence-submitted'
				: `evidence-saved-${ dispute.id }`,
		} );

		// Show confirmation screen for submissions
		if ( submit ) {
			setShowConfirmation( true );
		}
	};

	const handleSaveError = ( err: unknown, submit: boolean ): SaveResult => {
		const error = err as { code?: string; message?: string } | null;
		recordEvent(
			submit
				? 'wcpay_dispute_submit_evidence_failed'
				: 'wcpay_dispute_save_evidence_failed',
			{
				...getDisputeTracksProperties(),
				error_code: error?.code,
			}
		);

		if ( error?.code === 'dispute_evidence_page_limit_exceeded' ) {
			setPageLimitError( error );
			return 'over_page_limit';
		}

		const message = submit
			? __( 'Failed to submit evidence. (%s)', 'woocommerce-payments' )
			: __( 'Failed to save evidence. (%s)', 'woocommerce-payments' );
		createErrorNotice( sprintf( message, getErrorMessage( err ) ) );
		return 'unsaved';
	};

	const doSave = async (
		submit: boolean,
		notify = true
	): Promise< SaveResult > => {
		// Prevent submit if upload is in progress
		if ( isUploadingEvidence() ) {
			createInfoNotice(
				__(
					'Please wait until file upload is finished',
					'woocommerce-payments'
				)
			);
			return 'unsaved';
		}

		try {
			recordEvent(
				submit
					? 'wcpay_dispute_submit_evidence_clicked'
					: 'wcpay_dispute_save_evidence_clicked',
				getDisputeTracksProperties()
			);

			// Build base evidence object
			const baseEvidence = {
				...dispute.evidence,
				product_description: productDescription,
				receipt: evidence.receipt,
				customer_communication: evidence.customer_communication,
				customer_signature: evidence.customer_signature,
				refund_policy: evidence.refund_policy,
				duplicate_charge_documentation:
					evidence.duplicate_charge_documentation,
				service_documentation: evidence.service_documentation,
				cancellation_policy: evidence.cancellation_policy,
				cancellation_rebuttal: evidence.cancellation_rebuttal,
				access_activity_log: evidence.access_activity_log,
				uncategorized_file: evidence.uncategorized_file,
				uncategorized_text: coverLetter,
				customer_purchase_ip: dispute.order?.ip_address,
			};

			// Only include shipping information if shipping is needed
			if ( hasShipping ) {
				baseEvidence.shipping_documentation =
					evidence.shipping_documentation;
				baseEvidence.shipping_carrier = shippingCarrier;
				baseEvidence.shipping_date = shippingDate;
				baseEvidence.shipping_tracking_number = shippingTrackingNumber;
				baseEvidence.shipping_address = shippingAddress;
			} else {
				// Clear shipping information when not needed
				baseEvidence.shipping_documentation = '';
				baseEvidence.shipping_carrier = '';
				baseEvidence.shipping_date = '';
				baseEvidence.shipping_tracking_number = '';
				baseEvidence.shipping_address = '';
			}

			// Define shipping field keys that need special handling
			// These fields must always be sent to Stripe (even when empty) to clear existing data when shipping is not needed
			const shippingFieldKeys = [
				'shipping_documentation',
				'shipping_carrier',
				'shipping_date',
				'shipping_tracking_number',
				'shipping_address',
			];

			// Define document/file field keys that need special handling
			// These fields must be sent to Stripe even when empty to clear existing data
			// when a document is removed by the user
			const documentFieldKeys = [
				'receipt',
				'customer_communication',
				'customer_signature',
				'refund_policy',
				'duplicate_charge_documentation',
				'service_documentation',
				'cancellation_policy',
				'cancellation_rebuttal',
				'access_activity_log',
				'uncategorized_file',
			];

			// Filter evidence: include shipping, document and cover letter fields even if empty (to clear them),
			// but filter out other empty fields
			const evidenceToSend = Object.fromEntries(
				Object.entries( baseEvidence ).filter( ( [ key, value ] ) => {
					// Always include shipping fields (even if empty) to ensure they're cleared on Stripe
					if ( shippingFieldKeys.includes( key ) ) {
						return true;
					}
					// Always include document fields (even if empty) to ensure they're cleared on Stripe
					// when a document is removed by the user
					if ( documentFieldKeys.includes( key ) ) {
						return true;
					}
					// Stripe submits a saved draft letter unless an empty one replaces it
					if ( key === 'uncategorized_text' ) {
						return true;
					}
					// For other fields, only include if they have a value
					return value && value !== '';
				} )
			);

			// Save the choices that pick the document layout, so it shows the same slots on reload.
			const updatedMetadata = {
				...dispute.metadata,
				__product_type: productType,
				...( dispute.reason === 'credit_not_processed' && {
					__refund_status: refundStatus,
				} ),
				...( dispute.reason === 'duplicate' && {
					__duplicate_status: duplicateStatus,
				} ),
			};

			// Save to the dispute the server returned, not the ID from the page URL.
			const updatedDispute = await apiFetch( {
				path: getDisputePath( dispute.id ),
				method: 'post',
				data: {
					evidence: evidenceToSend,
					metadata: updatedMetadata,
					submit,
				},
			} );

			setPageLimitError( undefined );
			setDispute( updatedDispute );
			if ( notify ) {
				handleSaveSuccess( submit );
			}
			updateDisputeInStore( updatedDispute as any );

			// Invalidate payment intent cache so that payment details page shows updated dispute info
			if ( dispute.charge?.payment_intent ) {
				storeDispatch.invalidateResolutionForStoreSelector(
					'getPaymentIntent'
				);
			}

			if ( submit ) {
				setEvidence( {} );
			}
			return 'saved';
		} catch ( err ) {
			return handleSaveError( err, submit );
		}
	};

	// --- Accordion summary content (must be before any early returns) ---
	const summaryItems = useMemo( () => {
		if ( ! dispute ) return [];
		const disputeReasonSummary = reasons[ disputeReason ]?.summary || [];
		return [
			{
				title: __( 'Dispute Amount', 'woocommerce-payments' ),
				content: formatExplicitCurrency(
					dispute.amount,
					dispute.currency
				),
			},
			{
				title: __( 'Disputed On', 'woocommerce-payments' ),
				content: dispute.created
					? formatDateTimeFromTimestamp( dispute.created, {
							separator: ', ',
							includeTime: false,
						} )
					: '–',
			},
			{
				title: __( 'Reason', 'woocommerce-payments' ),
				content: (
					<>
						{ reasons[ disputeReason ]?.display || disputeReason }
						{ disputeReasonSummary.length > 0 && (
							<ClickTooltip
								buttonIcon={ <HelpOutlineIcon /> }
								buttonLabel={ __(
									'Learn more',
									'woocommerce-payments'
								) }
								content={
									<div className="dispute-reason-tooltip">
										<p>
											{ reasons[ disputeReason ]
												?.display || disputeReason }
										</p>
										<Paragraphs>
											{ disputeReasonSummary }
										</Paragraphs>
										<p>
											<a
												href="https://woocommerce.com/document/woopayments/fraud-and-disputes/managing-disputes/"
												target="_blank"
												rel="noopener noreferrer"
											>
												{ __(
													'Learn more',
													'woocommerce-payments'
												) }
											</a>
										</p>
									</div>
								}
							/>
						) }
					</>
				),
			},
			{
				title: __( 'Respond By', 'woocommerce-payments' ),
				content: (
					<DisputeDueByDate
						dueBy={ dispute.evidence_details?.due_by }
					/>
				),
			},
			{
				title: __( 'Order', 'woocommerce-payments' ),
				content: <OrderLink order={ dispute.order } />,
			},
		];
	}, [ dispute, disputeReason ] );

	// Focus on heading when step changes (must be before any early returns)
	useEffect( () => {
		// Use setTimeout to ensure the DOM has updated with the new step content
		const timeoutId = setTimeout( () => {
			stepHeadingRef.current?.focus();
		}, 100 );

		return () => clearTimeout( timeoutId );
	}, [ currentStep ] );

	useEffect( () => {
		pageLimitNoticeRef.current?.focus();
	}, [ pageLimitError ] );

	// --- Initial loading state ---
	if ( isInitialLoading ) {
		return (
			<Page>
				<ErrorBoundary>
					<Flex
						direction="column"
						align="center"
						justify="center"
						className="wcpay-dispute-evidence-new__loading"
						aria-busy="true"
						aria-live="polite"
						data-testid="new-evidence-loading"
					>
						<FlexItem>
							<Spinner />
						</FlexItem>
						<FlexItem>
							<div>
								{ __(
									'Loading dispute…',
									'woocommerce-payments'
								) }
							</div>
						</FlexItem>
					</Flex>
				</ErrorBoundary>
			</Page>
		);
	}

	// --- Handle step changes ---
	const goToStep = ( step: number ) => {
		setCurrentStep( step );
		window.scrollTo( { top: 0, behavior: 'smooth' } );
	};

	const handleStepChange = async ( newStep: number ) => {
		if ( ! readOnly ) {
			const result = await doSave( false, false );
			// Even going back would move focus and the announcement off the notice.
			if ( result === 'over_page_limit' ) {
				return;
			}
			if ( result === 'unsaved' && newStep > currentStep ) {
				return;
			}
		}
		goToStep( newStep );
	};

	// Each draft includes every step, even the evidence the merchant is trying to reach.
	const canEditWithoutSaving = pageLimitError && ! isUploadingEvidence();

	const updateProductType = ( newType: string ) => {
		recordEvent( 'wcpay_dispute_product_selected', {
			...getDisputeTracksProperties(),
			selection: newType,
		} );
		setProductType( newType );
		// Reset the manual edit flag so the cover letter regenerates with the new product type
		// This ensures attachment labels are updated to match the selected product type
		setIsCoverLetterManuallyEdited( false );
	};

	const handleRestoreCoverLetter = () => {
		if (
			coverLetter.trim() === '' ||
			window.confirm(
				__(
					'Replace your cover letter with the generated one? Your edits will be lost.',
					'woocommerce-payments'
				)
			)
		) {
			// Clearing the flag lets the cover letter effect regenerate the letter.
			setIsCoverLetterManuallyEdited( false );
		}
	};

	const updateProductDescription = ( value: string ) => {
		setProductDescription( value );
		setEvidence( ( prev: EvidenceState ) => ( {
			...prev,
			product_description: value,
		} ) );
	};

	const updateShippingCarrier = ( value: string ) => {
		setShippingCarrier( value );
		setEvidence( ( prev: EvidenceState ) => ( {
			...prev,
			shipping_carrier: value,
		} ) );
	};

	const updateShippingDate = ( value: string ) => {
		setShippingDate( value );
		setEvidence( ( prev: EvidenceState ) => ( {
			...prev,
			shipping_date: value,
		} ) );
	};

	const updateShippingTrackingNumber = ( value: string ) => {
		setShippingTrackingNumber( value );
		setEvidence( ( prev: EvidenceState ) => ( {
			...prev,
			shipping_tracking_number: value,
		} ) );
	};

	const updateShippingAddress = ( value: string ) => {
		setShippingAddress( value );
		setEvidence( ( prev: EvidenceState ) => ( {
			...prev,
			shipping_address: value,
		} ) );
	};

	// --- File upload logic ---
	const fileSizeExceeded = ( latestFileSize: number ) => {
		const fileSizeLimitInBytes = 4500000;
		const totalFileSize =
			Object.values( fileSizes ).reduce(
				( acc, fileSize ) => acc + fileSize,
				0
			) + latestFileSize;
		if ( fileSizeLimitInBytes < totalFileSize ) {
			createInfoNotice(
				__(
					"The files you've attached to this dispute as evidence will exceed the limit for a " +
						"dispute's total size. Try using smaller files as evidence. Hint: if you've attached " +
						'images, you might want to try providing them in lower resolutions.',
					'woocommerce-payments'
				)
			);
			return true;
		}
		return false;
	};

	const doUploadFile = async ( key: string, file: File ) => {
		if ( ! file ) return;

		if ( fileSizeExceeded( file.size ) ) {
			return;
		}

		recordEvent( 'wcpay_dispute_file_upload_started', {
			...getDisputeTracksProperties(),
			type: key,
		} );

		const body = new FormData();
		body.append( 'file', file );
		body.append( 'purpose', 'dispute_evidence' );

		// Set request status for UI.
		setIsUploading( ( prev ) => ( { ...prev, [ key ]: true } ) );

		// Force reload evidence components.
		setEvidence( ( e: EvidenceState ) => ( { ...e, [ key ]: '' } ) );

		try {
			const uploadedFile: any = await apiFetch( {
				path: '/wc/v3/payments/file',
				method: 'post',
				body,
			} );

			// Store uploaded file name in metadata to display in submitted evidence or saved for later form.
			setEvidence( ( e: EvidenceState ) => ( {
				...e,
				[ key ]: uploadedFile.id,
			} ) );
			// Store uploaded file name to avoid fetching the file details again.
			setUploadedFiles( ( prev ) => ( {
				...prev,
				[ key ]: uploadedFile.filename,
			} ) );
			setFileSizes( ( prev ) => ( {
				...prev,
				[ key ]: uploadedFile.size,
			} ) );

			recordEvent( 'wcpay_dispute_file_upload_success', {
				...getDisputeTracksProperties(),
				type: key,
			} );
		} catch ( err ) {
			recordEvent( 'wcpay_dispute_file_upload_failed', {
				...getDisputeTracksProperties(),
				message: getErrorMessage( err ),
			} );

			// The plugin's own upload messages already say what went wrong. Others,
			// from Stripe or apiFetch, get a prefix saying the upload failed.
			const errorCode = ( err as { code?: unknown } | null )?.code;
			createErrorNotice(
				typeof errorCode === 'string' &&
					ownUploadErrorCodes.includes( errorCode )
					? getErrorMessage( err )
					: sprintf(
							__(
								'Failed to upload file. (%s)',
								'woocommerce-payments'
							),
							getErrorMessage( err )
						)
			);

			// Force reload evidence components.
			setEvidence( ( e: EvidenceState ) => ( { ...e, [ key ]: '' } ) );
		} finally {
			setIsUploading( ( prev ) => ( { ...prev, [ key ]: false } ) );
		}
	};

	const doRemoveFile = ( key: string ) => {
		setEvidence( ( e: EvidenceState ) => ( { ...e, [ key ]: '' } ) );
		setFileSizes( ( prev ) => ( { ...prev, [ key ]: 0 } ) );
		// Remove the file name from the uploaded files.
		setUploadedFiles( ( prev ) => ( { ...prev, [ key ]: '' } ) );
	};

	// --- Recommended documents ---
	const recommendedDocumentFields = getRecommendedDocumentFields(
		disputeReason,
		disputeReason === 'credit_not_processed' ? refundStatus : undefined,
		disputeReason === 'duplicate' ? duplicateStatus : undefined,
		productType,
		dispute?.enhanced_eligibility_types
	);

	const recommendedShippingDocumentFields =
		getRecommendedShippingDocumentFields( disputeReason, productType );
	const recommendedDocumentsFields = recommendedDocumentFields.map(
		( field: RecommendedDocument ) => ( {
			key: field.key,
			label: field.label,
			description: field.description,
			fileName: uploadedFiles[ field.key ] || evidence[ field.key ] || '',
			fileSize: fileSizes[ field.key ] || 0,
			uploaded: !! evidence[ field.key ],
			isLoading: isUploading[ field.key ] || false,
			onFileChange: ( key: string, file: File ) =>
				readOnly
					? Promise.resolve()
					: Promise.resolve( doUploadFile( field.key, file ) ),
			onFileRemove: () =>
				readOnly
					? Promise.resolve()
					: Promise.resolve( doRemoveFile( field.key ) ),
			isBusy: isUploading[ field.key ] || false,
			readOnly: readOnly,
		} )
	);

	const recommendedShippingDocumentsFields =
		recommendedShippingDocumentFields.map(
			( field: RecommendedDocument ) => ( {
				key: field.key,
				label: field.label,
				description: field.description,
				fileName:
					uploadedFiles[ field.key ] || evidence[ field.key ] || '',
				fileSize: fileSizes[ field.key ] || 0,
				uploaded: !! evidence[ field.key ],
				isLoading: isUploading[ field.key ] || false,
				onFileChange: ( key: string, file: File ) =>
					readOnly
						? Promise.resolve()
						: Promise.resolve( doUploadFile( field.key, file ) ),
				onFileRemove: () =>
					readOnly
						? Promise.resolve()
						: Promise.resolve( doRemoveFile( field.key ) ),
				isBusy: isUploading[ field.key ] || false,
				readOnly: readOnly,
			} )
		);

	const inlineNotice = ( bankNameValue: string | null ) => (
		<InlineNotice
			icon
			isDismissible={ false }
			status="info"
			className="dispute-steps__notice-content"
		>
			{ createInterpolateElement(
				bankNameValue
					? sprintf(
							__(
								'<strong>The outcome of this dispute will be determined by %1$s.</strong> WooPayments has no influence over the decision and is not liable for any chargebacks.',
								'woocommerce-payments'
							),
							bankNameValue
						)
					: __(
							"<strong>The outcome of this dispute will be determined by the cardholder's bank.</strong> WooPayments has no influence over the decision and is not liable for any chargebacks.",
							'woocommerce-payments'
						),
				{
					strong: <strong />,
				}
			) }
		</InlineNotice>
	);

	const inlineNoticeVisaCompliance = () => (
		<InlineNotice
			icon
			isDismissible={ false }
			status="info"
			className="dispute-steps__notice-content"
		>
			{ createInterpolateElement(
				__(
					'<strong>The outcome of this dispute will be determined by Visa.</strong> WooPayments has no influence over the decision and is not liable for any chargebacks.',
					'woocommerce-payments'
				),
				{
					strong: <strong />,
				}
			) }
		</InlineNotice>
	);

	// --- Visa Compliance single-form content ---
	const renderVisaComplianceContent = () => {
		return (
			<>
				<h2 className="wcpay-dispute-evidence-new__stepper-title">
					{ __(
						'Tell us about the dispute',
						'woocommerce-payments'
					) }
				</h2>
				<p className="wcpay-dispute-evidence-new__stepper-subheading">
					{ __(
						'This is a compliance case and the issuer has indicated network rules have been violated. Please check for accuracy and upload any relevant documents.',
						'woocommerce-payments'
					) }
				</p>

				<section className="wcpay-dispute-evidence-visa-compliance">
					<h3 className="wcpay-dispute-evidence-visa-compliance__heading">
						{ __( 'Dispute details', 'woocommerce-payments' ) }
					</h3>
					<div className="wcpay-dispute-evidence-visa-compliance__subheading">
						{ __(
							'Input any context you think the issuer and network should have while reviewing this dispute.',
							'woocommerce-payments'
						) }
					</div>
					<TextareaControl
						className="wcpay-dispute-evidence-visa-compliance__textarea"
						__nextHasNoMarginBottom
						label={ __(
							'Why do you disagree with this dispute?',
							'woocommerce-payments'
						) }
						help={ __(
							'Please enter any relevant details here.',
							'woocommerce-payments'
						) }
						value={ coverLetter }
						onChange={ ( newValue: string ) => {
							if ( readOnly ) {
								return;
							}
							// Enforce 20000 character limit
							if ( newValue.length <= 20000 ) {
								setCoverLetter( newValue );
							}
						} }
						disabled={ readOnly }
						rows={ 10 }
					/>
				</section>

				<RecommendedDocuments
					fields={ recommendedDocumentsFields }
					readOnly={ readOnly }
				/>

				{ inlineNoticeVisaCompliance() }
			</>
		);
	};

	// --- Step content ---
	const renderStepContent = () => {
		if ( isVisaCompliance && isFeatureFlagEnabled ) {
			return renderVisaComplianceContent();
		}
		if ( currentStep === 0 ) {
			return (
				<>
					<h2
						className="wcpay-dispute-evidence-new__stepper-title"
						ref={ stepHeadingRef }
						tabIndex={ -1 }
					>
						{ steps[ 0 ].heading }
					</h2>
					<p className="wcpay-dispute-evidence-new__stepper-subheading">
						{ steps[ 0 ].subheading }
					</p>
					<CustomerDetails dispute={ dispute } />
					<ProductDetails
						productType={ productType }
						onProductTypeChange={ updateProductType }
						productDescription={ productDescription }
						onProductDescriptionChange={ updateProductDescription }
						readOnly={ readOnly }
					/>
					{ /* only show if the dispute reason is credit_not_processed */ }
					{ disputeReason === 'credit_not_processed' && (
						<RefundStatus
							refundStatus={ refundStatus }
							onRefundStatusChange={
								setRefundStatus as ( value: string ) => void
							}
							readOnly={ readOnly }
						/>
					) }
					{ /* only show if the dispute reason is duplicate */ }
					{ disputeReason === 'duplicate' && (
						<DuplicateStatus
							duplicateStatus={ duplicateStatus }
							onDuplicateStatusChange={
								setDuplicateStatus as ( value: string ) => void
							}
							readOnly={ readOnly }
						/>
					) }
					<RecommendedDocuments
						fields={ recommendedDocumentsFields }
						readOnly={ readOnly }
					/>
					{ inlineNotice( bankName ) }
				</>
			);
		}
		if ( hasShipping && currentStep === 1 ) {
			return (
				<>
					<h2
						className="wcpay-dispute-evidence-new__stepper-title"
						ref={ stepHeadingRef }
						tabIndex={ -1 }
					>
						{ steps[ 1 ].heading }
					</h2>
					<p className="wcpay-dispute-evidence-new__stepper-subheading">
						{ steps[ 1 ].subheading }
					</p>
					<ShippingDetails
						shippingCarrier={ shippingCarrier }
						shippingDate={ shippingDate }
						shippingTrackingNumber={ shippingTrackingNumber }
						shippingAddress={ shippingAddress }
						readOnly={ readOnly }
						onShippingCarrierChange={ updateShippingCarrier }
						onShippingDateChange={ updateShippingDate }
						onShippingTrackingNumberChange={
							updateShippingTrackingNumber
						}
						onShippingAddressChange={ updateShippingAddress }
					/>
					<RecommendedDocuments
						fields={ recommendedShippingDocumentsFields }
						readOnly={ readOnly }
					/>
					{ isVisaCompliance
						? inlineNoticeVisaCompliance()
						: inlineNotice( bankName ) }
				</>
			);
		}
		// Review step
		const reviewStep = hasShipping ? 2 : 1;
		if ( currentStep === reviewStep ) {
			return (
				<>
					<h2
						className="wcpay-dispute-evidence-new__stepper-title"
						ref={ stepHeadingRef }
						tabIndex={ -1 }
					>
						{ steps[ 2 ].heading }
					</h2>
					<p className="wcpay-dispute-evidence-new__stepper-subheading">
						{ steps[ 2 ].subheading }
					</p>
					{ /* Unmount the notice rather than drop its action: Notice runs its children's hooks to build the screen reader text, so losing the button mid-life crashes it. */ }
					{ isCoverLetterManuallyEdited && ! readOnly && (
						<InlineNotice
							icon
							isDismissible={ false }
							status="warning"
							className="wcpay-dispute-evidence-new__cover-letter-warning"
							actions={ [
								{
									label: __(
										'Restore generated letter',
										'woocommerce-payments'
									),
									onClick: handleRestoreCoverLetter,
								},
							] }
						>
							{ __(
								"You've made some manual edits to your cover letter. If you update your evidence again, those changes won't be reflected here automatically — but you can always make further edits yourself.",
								'woocommerce-payments'
							) }
						</InlineNotice>
					) }
					<CoverLetter
						value={ coverLetter }
						onChange={ ( newValue: string ) => {
							if ( readOnly ) {
								return;
							}

							// Create a dispute object with current evidence state for generation
							const disputeWithCurrentEvidence = {
								...dispute,
								evidence: {
									...dispute.evidence,
									product_description: productDescription,
									receipt: evidence.receipt,
									customer_communication:
										evidence.customer_communication,
									customer_signature:
										evidence.customer_signature,
									refund_policy: evidence.refund_policy,
									duplicate_charge_documentation:
										evidence.duplicate_charge_documentation,
									shipping_documentation:
										evidence.shipping_documentation,
									service_documentation:
										evidence.service_documentation,
									cancellation_policy:
										evidence.cancellation_policy,
									cancellation_rebuttal:
										evidence.cancellation_rebuttal,
									access_activity_log:
										evidence.access_activity_log,
									uncategorized_file:
										evidence.uncategorized_file,
									shipping_carrier: shippingCarrier,
									shipping_date: shippingDate,
									shipping_tracking_number:
										shippingTrackingNumber,
									shipping_address: shippingAddress,
								},
							};

							// Compare with what would be auto-generated
							const generatedContent = generateCoverLetter(
								disputeWithCurrentEvidence,
								getBusinessDetails(),
								settings,
								bankName,
								refundStatus,
								duplicateStatus,
								productType
							);
							setCoverLetter( newValue );
							setIsCoverLetterManuallyEdited(
								newValue !== generatedContent
							);
						} }
						readOnly={ readOnly }
					/>
					{ isVisaCompliance
						? inlineNoticeVisaCompliance()
						: inlineNotice( bankName ) }
				</>
			);
		}
		return null;
	};

	// --- Button rendering ---
	const renderButtons = () => {
		const reviewStep = hasShipping ? 2 : 1;
		if ( isVisaCompliance && isFeatureFlagEnabled ) {
			return (
				<div className="wcpay-dispute-evidence-new__button-row">
					<Button
						variant="secondary"
						onClick={ () =>
							( window.location.href = getAdminUrl( {
								page: 'wc-admin',
								path: '/payments/disputes/details',
								id: dispute?.id,
							} ) )
						}
						__next40pxDefaultSize
					>
						{ __( 'Cancel', 'woocommerce-payments' ) }
					</Button>
					<div className="wcpay-dispute-evidence-new__button-group-right">
						{ ! readOnly && (
							<Button
								variant="tertiary"
								onClick={ () => doSave( false ) }
								data-testid="save-for-later-button"
								__next40pxDefaultSize
							>
								{ __(
									'Save for later',
									'woocommerce-payments'
								) }
							</Button>
						) }
						{ ! readOnly && (
							<Button
								variant="primary"
								onClick={ () => {
									// Show browser confirmation dialog first
									const confirmed = window.confirm(
										__(
											"Are you sure you're ready to submit this evidence? Evidence submissions are final.",
											'woocommerce-payments'
										)
									);

									if ( confirmed ) {
										doSave( true );
									}
								} }
								data-testid="submit-evidence-button"
								__next40pxDefaultSize
							>
								{ __( 'Submit', 'woocommerce-payments' ) }
							</Button>
						) }
					</div>
				</div>
			);
		} else if ( currentStep === 0 ) {
			return (
				<div className="wcpay-dispute-evidence-new__button-row">
					<Button
						variant="secondary"
						onClick={ () =>
							( window.location.href = getAdminUrl( {
								page: 'wc-admin',
								path: '/payments/disputes/details',
								id: dispute?.id,
							} ) )
						}
						__next40pxDefaultSize
					>
						{ __( 'Cancel', 'woocommerce-payments' ) }
					</Button>
					<div className="wcpay-dispute-evidence-new__button-group-right">
						{ ! readOnly && (
							<Button
								variant="tertiary"
								onClick={ () => doSave( false ) }
								data-testid="save-for-later-button"
								__next40pxDefaultSize
							>
								{ __(
									'Save for later',
									'woocommerce-payments'
								) }
							</Button>
						) }
						<Button
							variant="primary"
							onClick={ () =>
								handleStepChange( currentStep + 1 )
							}
							icon={ chevronRight }
							iconPosition="right"
							__next40pxDefaultSize
						>
							{ __( 'Next', 'woocommerce-payments' ) }
						</Button>
					</div>
				</div>
			);
		} else if ( currentStep < reviewStep ) {
			return (
				<div className="wcpay-dispute-evidence-new__button-row">
					<Button
						variant="secondary"
						onClick={ () => goToStep( currentStep - 1 ) }
						icon={ chevronLeft }
						iconPosition="left"
						__next40pxDefaultSize
					>
						{ __( 'Back', 'woocommerce-payments' ) }
					</Button>
					<div className="wcpay-dispute-evidence-new__button-group-right">
						{ ! readOnly && (
							<Button
								variant="tertiary"
								onClick={ () => doSave( false ) }
								data-testid="save-for-later-button"
								__next40pxDefaultSize
							>
								{ __(
									'Save for later',
									'woocommerce-payments'
								) }
							</Button>
						) }
						<Button
							variant="primary"
							icon={ chevronRight }
							iconPosition="right"
							onClick={ () =>
								handleStepChange( currentStep + 1 )
							}
							__next40pxDefaultSize
						>
							{ __( 'Next', 'woocommerce-payments' ) }
						</Button>
					</div>
				</div>
			);
		}
		return (
			<div className="wcpay-dispute-evidence-new__button-row">
				<Button
					variant="secondary"
					icon={ chevronLeft }
					iconPosition="left"
					onClick={ () => goToStep( currentStep - 1 ) }
					__next40pxDefaultSize
				>
					{ __( 'Back', 'woocommerce-payments' ) }
				</Button>
				{ ! readOnly && (
					<div className="wcpay-dispute-evidence-new__button-group-right">
						<Button
							variant="tertiary"
							onClick={ () => doSave( false ) }
							data-testid="save-for-later-button"
							__next40pxDefaultSize
						>
							{ __( 'Save for later', 'woocommerce-payments' ) }
						</Button>
						<Button
							variant="primary"
							onClick={ () => {
								// Show browser confirmation dialog first
								const confirmed = window.confirm(
									coverLetter.trim() === ''
										? __(
												"Your cover letter is empty. Are you sure you're ready to submit this evidence? Evidence submissions are final.",
												'woocommerce-payments'
											)
										: __(
												"Are you sure you're ready to submit this evidence? Evidence submissions are final.",
												'woocommerce-payments'
											)
								);

								if ( confirmed ) {
									doSave( true );
								}
							} }
							data-testid="submit-evidence-button"
							__next40pxDefaultSize
						>
							{ __( 'Submit', 'woocommerce-payments' ) }
						</Button>
					</div>
				) }
			</div>
		);
	};

	// --- Main render ---
	return (
		<Page maxWidth={ 1032 } className="wcpay-dispute-evidence">
			<TestModeNotice currentPage="disputes" isDetailsView={ true } />
			<ErrorBoundary>
				<div className="wcpay-dispute-evidence-new">
					{ /* Section 1: Accordion (hidden for Visa Compliance) */ }
					{ ! ( isVisaCompliance && isFeatureFlagEnabled ) && (
						<Accordion highDensity>
							<AccordionBody
								title={ __(
									'Challenge dispute',
									'woocommerce-payments'
								) }
								opened={ isAccordionOpen }
								onToggle={ setIsAccordionOpen }
							>
								<AccordionRow>
									<div className="evidence-summary__body">
										{ dispute && (
											<DisputeNotice
												dispute={ dispute }
												isUrgent={ true }
												paymentMethod={
													dispute
														.payment_method_details
														?.type || null
												}
												bankName={ bankName }
											/>
										) }
										<HorizontalList
											items={ summaryItems }
										/>
									</div>
								</AccordionRow>
							</AccordionBody>
						</Accordion>
					) }
					{ /* Section 2: Visa Compliance, Stepper, or Confirmation */ }
					{ showConfirmation ? (
						<ConfirmationScreen
							disputeId={ disputeId }
							bankName={ bankName }
							isVisaComplianceDispute={ isVisaCompliance }
						/>
					) : (
						<div className="wcpay-dispute-evidence-new__stepper-section">
							<StepperPanel
								steps={ panelHeadings }
								currentStep={ currentStep }
								onStepClick={
									canEditWithoutSaving
										? goToStep
										: handleStepChange
								}
							/>
							<HorizontalRule className="wcpay-dispute-evidence-new__stepper-divider" />
							{ pageLimitError && (
								<InlineNotice
									status="error"
									icon
									isDismissible={ false }
								>
									<strong
										ref={ pageLimitNoticeRef }
										tabIndex={ -1 }
									>
										{ __(
											"Your evidence is over the card network's page limit. Your changes haven't been saved.",
											'woocommerce-payments'
										) }
									</strong>
									{ pageLimitError.message && (
										<p>{ pageLimitError.message }</p>
									) }
									<p>
										{ panelHeadings.length === 1
											? __(
													'Shorten your explanation or remove pages from your files, then try again.',
													'woocommerce-payments'
												)
											: __(
													'Select a step above to shorten your cover letter or remove pages from your files, then try again.',
													'woocommerce-payments'
												) }
									</p>
									<ExternalLink href="https://woocommerce.com/document/woopayments/fraud-and-disputes/managing-disputes/evidence-suggestions/#format-size-limits">
										{ __(
											'Learn more about dispute evidence',
											'woocommerce-payments'
										) }
									</ExternalLink>
								</InlineNotice>
							) }
							<div className="wcpay-dispute-evidence-new__stepper-content">
								{ renderStepContent() }
								{ renderButtons() }
							</div>
						</div>
					) }
				</div>
			</ErrorBoundary>
		</Page>
	);
};
