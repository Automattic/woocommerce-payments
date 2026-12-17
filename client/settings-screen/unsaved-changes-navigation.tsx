/**
 * External dependencies
 */
import React, { useState } from 'react';
import { dispatch, select } from '@wordpress/data';
import { __ } from '@wordpress/i18n';
import { AlertDialog } from '@wordpress/ui';

export const getErrorMessage = ( error: unknown ): string =>
	typeof error === 'object' &&
	error !== null &&
	'message' in error &&
	typeof error.message === 'string' &&
	error.message !== ''
		? error.message
		: __( 'Unable to save settings.', 'woocommerce-payments' );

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
	onConfirm: () => Promise< { close?: boolean; error?: string } | void >;
}

/**
 * Standard `@wordpress/ui` confirmation dialog shown before in-app navigation when the current
 * settings page has unsaved edits.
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
			title={ __( 'You have unsaved changes', 'woocommerce-payments' ) }
			description={ __(
				'Save your changes before leaving this page, or cancel to stay.',
				'woocommerce-payments'
			) }
			confirmButtonText={ __(
				'Save and continue',
				'woocommerce-payments'
			) }
			cancelButtonText={ __( 'Cancel', 'woocommerce-payments' ) }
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
 * Navigates from the main settings page to a sub-page via `@wordpress/route`, prompting to save
 * first when the main settings record has unsaved edits.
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

	const handleConfirm = async () => {
		const { kind, recordId } = wcpaySettingsScreenConfig;
		try {
			await dispatch( 'core' ).saveEditedEntityRecord(
				kind,
				recordId,
				recordId,
				{ throwOnError: true }
			);
			if ( pendingPath ) {
				navigate( { to: pendingPath } );
			}
		} catch ( error ) {
			return {
				close: false,
				error: getErrorMessage( error ),
			};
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
