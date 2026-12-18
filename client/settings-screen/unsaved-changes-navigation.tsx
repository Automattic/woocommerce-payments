/**
 * External dependencies
 */
import React, { useState } from 'react';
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

export const isModifiedClick = ( event: React.MouseEvent ): boolean =>
	event.metaKey ||
	event.ctrlKey ||
	event.shiftKey ||
	event.altKey ||
	event.button !== 0;

interface UnsavedChangesDialogProps {
	open: boolean;
	onOpenChange: ( open: boolean ) => void;
	onConfirm: () => void;
}

/**
 * Standard `@wordpress/ui` confirmation dialog shown before in-app navigation when the current
 * settings page has unsaved edits, following Gutenberg's Save & Submit "Unsaved changes on exit"
 * pattern.
 */
export const UnsavedChangesDialog = ( {
	open,
	onOpenChange,
	onConfirm,
}: UnsavedChangesDialogProps ) => (
	<AlertDialog.Root
		open={ open }
		onOpenChange={ onOpenChange }
		onConfirm={ onConfirm }
	>
		<AlertDialog.Popup
			intent="irreversible"
			title={ __( 'Discard unsaved changes?', 'woocommerce-payments' ) }
			description={ __(
				'Your changes will be lost if you leave this page.',
				'woocommerce-payments'
			) }
			confirmButtonText={ __(
				'Discard changes',
				'woocommerce-payments'
			) }
			cancelButtonText={ __( 'Keep editing', 'woocommerce-payments' ) }
		/>
	</AlertDialog.Root>
);

const useFallbackNavigate =
	() =>
	( { to }: { to: string } ) => {
		const url = new URL( window.location.href );
		url.searchParams.set( 'p', to );
		window.location.assign( url.toString() );
	};

/**
 * Navigates from the main settings page to a sub-page via `@wordpress/route`, prompting to discard
 * edits first when the main settings record has unsaved changes.
 */
export const useMainPageNavigation = () => {
	const [ pendingPath, setPendingPath ] = useState< string | null >( null );
	const useRouteNavigate =
		window.wcpaySettingsScreen?.useNavigate ?? useFallbackNavigate;
	const navigate = useRouteNavigate();

	const navigateTo = ( path: string ) => {
		const { kind, recordId } = wcpaySettingsScreenConfig;
		const hasEdits = select( 'core' ).hasEditsForEntityRecord(
			kind,
			recordId,
			recordId
		);
		if ( hasEdits ) {
			setPendingPath( path );
			return;
		}
		navigate( { to: path } );
	};

	const handleLinkClick = ( event: React.MouseEvent ) => {
		if ( isModifiedClick( event ) ) {
			return;
		}
		const anchor = ( event.target as HTMLElement | null )?.closest(
			'a[href]'
		) as HTMLAnchorElement | null;
		if ( ! anchor || anchor.target === '_blank' ) {
			return;
		}
		const path = getInAppSettingsPath(
			anchor.href,
			wcpaySettingsScreenConfig.recordId
		);
		if ( ! path ) {
			return;
		}
		event.preventDefault();
		navigateTo( path );
	};

	const handleConfirm = () => {
		const { kind, recordId } = wcpaySettingsScreenConfig;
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
		if ( pendingPath ) {
			navigate( { to: pendingPath } );
		}
	};

	const dialog = (
		<UnsavedChangesDialog
			open={ pendingPath !== null }
			onOpenChange={ ( open ) => {
				if ( ! open ) {
					setPendingPath( null );
				}
			} }
			onConfirm={ handleConfirm }
		/>
	);

	return { handleLinkClick, dialog };
};
