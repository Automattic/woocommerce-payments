/**
 * External dependencies
 */
import React from 'react';
import clsx from 'clsx';
import { ExternalLink } from '@wordpress/components';

export type Settings = Record< string, unknown >;

export type EditProps = {
	data: Settings;
	onChange: ( edits: Settings ) => void;
};

export const isTestAccount = ( item: Settings ): boolean =>
	item.is_test_mode_onboarding === true;

export const isTestModeLocked = ( item: Settings ): boolean =>
	isTestAccount( item ) || item.is_dev_mode_enabled === true;

export const isTestModeActive = ( item: Settings ): boolean =>
	isTestModeLocked( item ) || item.is_test_mode_enabled === true;

/** Description paragraph with an optional trailing documentation link. */
export const CardDescription = ( {
	text,
	link,
	className,
}: {
	text: string;
	link?: { href: string; label: string };
	className?: string;
} ) => (
	<p
		className={ clsx(
			'wcpay-settings-screen__card-description',
			className
		) }
	>
		{ text }
		{ link && (
			<>
				{ ' ' }
				<ExternalLink href={ link.href }>{ link.label }</ExternalLink>
			</>
		) }
	</p>
);
