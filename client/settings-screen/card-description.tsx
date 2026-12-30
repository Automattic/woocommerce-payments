/**
 * External dependencies
 */
import React from 'react';
import { ExternalLink } from '@wordpress/components';
import { Text } from '@wordpress/ui';

export const CardDescription = ( {
	text,
	link,
}: {
	text: string;
	link?: { href: string; label: string };
} ) => (
	<Text
		variant="body-md"
		render={ <p /> }
		className="wcpay-settings-screen__card-description"
	>
		{ text }
		{ link && (
			<>
				{ ' ' }
				<ExternalLink href={ link.href }>{ link.label }</ExternalLink>
			</>
		) }
	</Text>
);
