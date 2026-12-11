/**
 * External dependencies
 */
import React from 'react';

/**
 * Internal dependencies
 */
import { CardSkeleton } from './card-skeleton';
import { ApmSkeleton } from './apm-skeleton';
import { TestingInstructions } from './testing-instructions';
import './editor-placeholder.scss';

interface EditorPlaceholderProps {
	paymentMethodId: string;
	testingInstructions?: string;
}

/**
 * Static stand-in for the payment fields in the page and Site editors.
 *
 * The editor renders the checkout inside a blob-URL iframe where Stripe
 * Elements never finish loading, so mounting them there leaves the loading
 * skeleton shimmering forever. Merchants can't edit these fields anyway.
 */
export const EditorPlaceholder = ( {
	paymentMethodId,
	testingInstructions,
}: EditorPlaceholderProps ): JSX.Element => (
	<>
		<TestingInstructions instructions={ testingInstructions } />
		<div className="wcpay-editor-placeholder">
			{ paymentMethodId === 'card' ? <CardSkeleton /> : <ApmSkeleton /> }
		</div>
	</>
);
