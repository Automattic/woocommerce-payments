/**
 * External dependencies
 */
import React from 'react';
import { Link, Text } from '@wordpress/ui';

/** A card or tab description in muted text, with an optional link to the documentation. */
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
				<Link href={ link.href } openInNewTab>
					{ link.label }
				</Link>
			</>
		) }
	</Text>
);
