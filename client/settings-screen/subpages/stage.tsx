/**
 * External dependencies
 */
import React, { useCallback, useEffect, useRef, useState } from 'react';
import { Breadcrumbs, Page } from '@wordpress/admin-ui';
import { Spinner } from '@wordpress/components';
import { useViewportMatch } from '@wordpress/compose';
import { useEntityRecord } from '@wordpress/core-data';
import { useDispatch, useSelect } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';
import { __ } from '@wordpress/i18n';
import { useParams } from '@wordpress/route';
import { Button, Notice, Stack } from '@wordpress/ui';
import { useViewConfig } from '@wordpress/views';
import { DataForm, useFormValidity } from 'dataviews-settings-screen';
import type { Field, Form } from 'dataviews-settings-screen';

/**
 * Internal dependencies
 */
import { getEntityFields, getEntityFieldsStatus } from './entity-fields';
import { getCrumbs, getSubPage, SubPage } from './pages';

type Settings = Record< string, unknown >;

const emptyForm: Form = { fields: [] };
const emptyFields: Field< Settings >[] = [];

/**
 * Use REST error messages without assuming requests reject with Error instances.
 */
const getErrorMessage = ( error: unknown, fallback: string ): string =>
	typeof error === 'object' &&
	error !== null &&
	'message' in error &&
	typeof error.message === 'string' &&
	error.message !== ''
		? error.message
		: fallback;

/**
 * Render and save one sub-page, the same way WooCommerce renders the main page.
 *
 * Each page is its own entity, so Save and Discard only cover this page's fields. Every page reads
 * the same settings record, so this page reloads it when it opens again and has the main page
 * reload it after a save.
 */
function SubPageForm( { page }: { page: SubPage } ) {
	const { kind, recordId } = wcpaySettingsScreenConfig;
	const { name, label } = page;
	const wasLoaded = useSelect(
		( select ) =>
			select( 'core' ).hasFinishedResolution( 'getEntityRecord', [
				kind,
				name,
				recordId,
			] ),
		// Only whether it was loaded when the page opens.
		// eslint-disable-next-line react-hooks/exhaustive-deps
		[]
	);
	const { invalidateResolution } = useDispatch( 'core' );
	useEffect( () => {
		if ( wasLoaded ) {
			invalidateResolution( 'getEntityRecord', [ kind, name, recordId ] );
		}
		// Only when the page opens.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	const { record, editedRecord, hasEdits, edit, save } =
		useEntityRecord< Settings >( kind, name, recordId );
	const isNarrow = useViewportMatch( 'medium', '<' );
	const { form } = useViewConfig( { kind, name } );
	// Discarding mounts the fields again, so work a field started, such as an upload, stops with it.
	const [ formKey, setFormKey ] = useState( 0 );
	const [ notice, setNotice ] = useState< {
		status: 'success' | 'error';
		message: string;
	} >();
	const { fields, hasFields, isSaving, loadError } = useSelect(
		( select ) => {
			const core = select( 'core' );
			const editor = select( editorStore );
			const fieldsStatus = getEntityFieldsStatus( editor, kind, name );
			return {
				fields: getEntityFields( editor, kind, name ),
				hasFields: fieldsStatus.hasLoaded,
				isSaving: core.isSavingEntityRecord( kind, name, recordId ),
				loadError:
					core.getResolutionError( 'getEntityRecord', [
						kind,
						name,
						recordId,
					] ) ?? fieldsStatus.error,
			};
		},
		[ kind, name, recordId ]
	);
	// The record is `false` until it loads. Validate without fields until then, so their getters never read it.
	const data = ( editedRecord as Settings | false ) || undefined;
	const { validity, isValid } = useFormValidity(
		data ?? {},
		data ? fields : emptyFields,
		form ?? emptyForm
	);
	// Edits made while the settings save stay unsaved changes. core-data compares an edit with the
	// values from before the save, so an edit back to one of them would be dropped when the response
	// arrives. They are applied again once the save settles, against the saved values. The buffer
	// exists only during a save, and a form that closes drops it: applying its edits afterwards would
	// overwrite newer edits made on the page after it opened again.
	const editsWhileSavingRef = useRef< Settings | null >( null );
	useEffect(
		() => () => {
			editsWhileSavingRef.current = null;
		},
		[]
	);
	// The save is under way from the click. core-data marks it as saving only once its request starts,
	// which on a page that opened again waits for the record to reload.
	const [ isSubmitting, setIsSubmitting ] = useState( false );
	const isBusy = isSaving || isSubmitting;
	const editSettings = ( edits: Settings ) => {
		setNotice( undefined );
		edit( edits );
		if ( editsWhileSavingRef.current ) {
			Object.assign( editsWhileSavingRef.current, edits );
		}
	};
	const saveSettings = async () => {
		if ( isBusy || ! hasEdits || ! isValid ) {
			return;
		}
		setNotice( undefined );
		setIsSubmitting( true );
		const editsWhileSaving: Settings = {};
		editsWhileSavingRef.current = editsWhileSaving;
		try {
			await save();
			invalidateResolution( 'getEntityRecord', [
				kind,
				recordId,
				recordId,
			] );
			setNotice( {
				status: 'success',
				message: __( 'Settings saved.', 'woocommerce-payments' ),
			} );
		} catch ( error ) {
			setNotice( {
				status: 'error',
				message: getErrorMessage(
					error,
					__( 'Unable to save settings.', 'woocommerce-payments' )
				),
			} );
		}
		// The form closed during the save.
		if ( editsWhileSavingRef.current !== editsWhileSaving ) {
			return;
		}
		editsWhileSavingRef.current = null;
		setIsSubmitting( false );
		if ( Object.keys( editsWhileSaving ).length ) {
			edit( editsWhileSaving );
		}
	};
	const hasLoadError = !! loadError;
	const isReady = ! hasLoadError && !! data && !! form && hasFields;
	// Notice.List announces only the notices added after it mounts, so notices wait for the list.
	// A load error that is already cached when the page opens is then announced too.
	const [ hasNoticeList, setHasNoticeList ] = useState( false );
	const noticeListRef = useCallback( ( list: HTMLDivElement | null ) => {
		setHasNoticeList( !! list );
	}, [] );
	const showLoadError = hasNoticeList && hasLoadError;
	const showNotice = hasNoticeList && !! notice;
	const formActions = (
		<Stack direction="row" gap="sm" justify="end">
			<Button
				variant="outline"
				size="compact"
				disabled={ isBusy || ! hasEdits }
				onClick={ () => {
					if ( record ) {
						edit( record );
						setNotice( undefined );
						setFormKey( ( key ) => key + 1 );
					}
				} }
			>
				{ __( 'Discard changes', 'woocommerce-payments' ) }
			</Button>
			<Button
				variant="solid"
				size="compact"
				loading={ isBusy }
				disabled={ isBusy || ! hasEdits || ! isValid }
				onClick={ () => void saveSettings() }
			>
				{ __( 'Save changes', 'woocommerce-payments' ) }
			</Button>
		</Stack>
	);
	return (
		<Page
			ariaLabel={ label }
			breadcrumbs={
				<Breadcrumbs
					items={ getCrumbs( page, window.location.href ) }
				/>
			}
			showSidebarToggle={ false }
			hasPadding
			// The Page header doesn't wrap its actions, so they move below the form on small screens.
			actions={ isReady && ! isNarrow ? formActions : undefined }
		>
			<Stack
				direction="column"
				// The list stays mounted to announce notices, so the gap only applies while one shows.
				gap={ showLoadError || showNotice ? 'lg' : undefined }
				className="wcpay-settings-screen__subpage"
			>
				<Notice.List ref={ noticeListRef }>
					{ showLoadError && (
						<Notice.Root intent="error" politeness="assertive">
							<Notice.Description>
								{ getErrorMessage(
									loadError,
									__(
										'Unable to load settings.',
										'woocommerce-payments'
									)
								) }
							</Notice.Description>
						</Notice.Root>
					) }
					{ showNotice && (
						<Notice.Root
							intent={ notice.status }
							politeness={
								notice.status === 'error'
									? 'assertive'
									: 'polite'
							}
						>
							<Notice.Description>
								{ notice.message }
							</Notice.Description>
							<Notice.CloseIconButton
								onClick={ () => {
									setNotice( undefined );
								} }
							/>
						</Notice.Root>
					) }
				</Notice.List>
				{ ! hasLoadError && (
					<Stack direction="column" gap="lg">
						{ ! isReady && (
							<Stack direction="row" justify="center">
								<Spinner />
							</Stack>
						) }
						{ isReady && (
							<DataForm
								key={ formKey }
								data={ data }
								fields={ fields }
								form={ form }
								validity={ validity }
								onChange={ editSettings }
							/>
						) }
						{ isReady && isNarrow && formActions }
					</Stack>
				) }
			</Stack>
		</Page>
	);
}

/**
 * Show the WooPayments sub-page whose path matches the route.
 */
function SubPageStage() {
	const { subpage }: { subpage?: string } = useParams( { strict: false } );
	const page = getSubPage( subpage );
	return page ? <SubPageForm key={ page.name } page={ page } /> : null;
}

export const stage = SubPageStage;
