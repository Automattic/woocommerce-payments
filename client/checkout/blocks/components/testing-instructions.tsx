/**
 * External dependencies
 */
import React from 'react';
import clsx from 'clsx';

/**
 * Internal dependencies
 */
import { getUPEConfig } from 'wcpay/utils/checkout';

interface TestingInstructionsProps {
	instructions: string;
	theme?: string;
}

/**
 * The "Use test card..." text shown above the payment fields in test mode.
 */
export const TestingInstructions = ( {
	instructions,
	theme,
}: TestingInstructionsProps ): JSX.Element | null => {
	// Most methods have no instructions; an empty paragraph would still add spacing.
	if ( ! getUPEConfig( 'testMode' ) || ! instructions ) {
		return null;
	}

	return (
		<p
			className={ clsx( 'content', {
				[ `theme--${ theme }` ]: theme,
			} ) }
			dangerouslySetInnerHTML={ {
				__html: instructions,
			} }
		/>
	);
};
