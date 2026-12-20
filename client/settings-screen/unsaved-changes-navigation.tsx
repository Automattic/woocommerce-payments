/**
 * External dependencies
 */
import React, { useState } from 'react';
import { Button } from '@wordpress/components';
import { dispatch, select } from '@wordpress/data';
import { __ } from '@wordpress/i18n';
import { AlertDialog } from '@wordpress/ui';

/**
 * Returns the in-app router path when `href` points to the WooPayments settings screen or one of
 * its sub-pages, or `null` for external/classic URLs.
 */
export const getInAppSettingsPath = (
	href: string,
	recordId: string,
	baseUrl: string = window.location.href
): string | null => {
	try {
		const target = new URL( href, baseUrl );
		const current = new URL( baseUrl );
		if ( target.origin !== current.origin ) {
			return null;
		}
		const path = target.searchParams.get( 'p' );
		if ( ! path ) {
			return null;
		}
		const prefix = `/settings/payments/${ recordId }`;
		if ( path === prefix || path.startsWith( `${ prefix }/` ) ) {
			return path;
		}
	} catch {
		return null;
	}
	return null;
};

const isModifiedClick = ( event: React.MouseEvent ): boolean =>
	event.metaKey ||
	event.ctrlKey ||
	event.shiftKey ||
	event.altKey ||
	event.button !== 0;

const getClickedSettingsPath = (
	event: React.MouseEvent,
	recordId: string
): string | null => {
	if ( isModifiedClick( event ) ) {
		return null;
	}
	const anchor = ( event.target as HTMLElement | null )?.closest(
		'a[href]'
	) as HTMLAnchorElement | null;
	if ( ! anchor || anchor.target === '_blank' ) {
		return null;
	}
	return getInAppSettingsPath( anchor.href, recordId );
};

/**
 * Prompts before in-app settings navigation when the current page has unsaved edits, following
 * Gutenberg's Save & Submit "Unsaved changes on exit" pattern.
 */
export const useUnsavedChangesNavigation = ( {
	hasEdits,
	onDiscard,
	navigate,
	interceptClean = false,
}: {
	hasEdits: () => boolean;
	onDiscard: () => void;
	navigate: ( options: { to: string } ) => void;
	interceptClean?: boolean;
} ) => {
	const [ pendingPath, setPendingPath ] = useState< string | null >( null );

	const handleLinkClick = ( event: React.MouseEvent ) => {
		const dirty = hasEdits();
		if ( ! dirty && ! interceptClean ) {
			return;
		}
		const path = getClickedSettingsPath(
			event,
			wcpaySettingsScreenConfig.recordId
		);
		if ( ! path ) {
			return;
		}
		event.preventDefault();
		if ( dirty ) {
			event.stopPropagation();
			setPendingPath( path );
		} else {
			navigate( { to: path } );
		}
	};

	const dialog = (
		<AlertDialog.Root
			open={ pendingPath !== null }
			onOpenChange={ ( open ) => {
				if ( ! open ) {
					setPendingPath( null );
				}
			} }
			onConfirm={ () => {
				onDiscard();
				if ( pendingPath ) {
					navigate( { to: pendingPath } );
				}
			} }
		>
			<AlertDialog.Popup
				intent="irreversible"
				title={ __(
					'Discard unsaved changes?',
					'woocommerce-payments'
				) }
				description={ __(
					'Your changes will be lost if you leave this page.',
					'woocommerce-payments'
				) }
				confirmButtonText={ __(
					'Discard changes',
					'woocommerce-payments'
				) }
				cancelButtonText={ __(
					'Keep editing',
					'woocommerce-payments'
				) }
			/>
		</AlertDialog.Root>
	);

	return { handleLinkClick, dialog };
};

const useFallbackNavigate =
	() =>
	( { to }: { to: string } ) => {
		const url = new URL( window.location.href );
		url.searchParams.set( 'p', to );
		window.location.assign( url.toString() );
	};

/** Navigates from the main settings page to a sub-page via `@wordpress/route`, prompting on unsaved edits. */
export const useMainPageNavigation = () => {
	const useRouteNavigate =
		window.wcpaySettingsScreen?.useNavigate ?? useFallbackNavigate;
	const navigate = useRouteNavigate();
	const { kind, recordId } = wcpaySettingsScreenConfig;

	return useUnsavedChangesNavigation( {
		interceptClean: true,
		navigate,
		hasEdits: () =>
			select( 'core' ).hasEditsForEntityRecord(
				kind,
				recordId,
				recordId
			),
		onDiscard: () => {
			const record = select( 'core' ).getEntityRecord(
				kind,
				recordId,
				recordId
			) as Record< string, unknown > | undefined;
			if ( record ) {
				dispatch( 'core' ).editEntityRecord(
					kind,
					recordId,
					recordId,
					record
				);
			}
		},
	} );
};

export const FraudRulesLink = () => {
	const { handleLinkClick, dialog } = useMainPageNavigation();

	return (
		<>
			<Button
				variant="secondary"
				className="wcpay-settings-screen__fraud-rules-link"
				href={ wcpaySettingsScreenConfig.fraudRulesUrl }
				aria-label={ __(
					'Configure advanced fraud protection rules',
					'woocommerce-payments'
				) }
				onClick={ handleLinkClick }
			>
				{ __( 'Configure', 'woocommerce-payments' ) }
			</Button>
			{ dialog }
		</>
	);
};
