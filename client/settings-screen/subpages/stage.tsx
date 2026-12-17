/**
 * External dependencies
 */
import React, { useCallback, useEffect, useState } from 'react';
import { Breadcrumbs, Page } from '@wordpress/admin-ui';
import { Spinner } from '@wordpress/components';
import { useViewportMatch } from '@wordpress/compose';
import { useEntityRecord } from '@wordpress/core-data';
import { useDispatch, useRegistry, useSelect } from '@wordpress/data';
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
import { Draft, draftStoreName, DraftActions, getChanges } from './draft';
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
	const { invalidateResolution, saveEntityRecord } = useDispatch( 'core' );
	useEffect( () => {
		if ( wasLoaded ) {
			invalidateResolution( 'getEntityRecord', [ kind, name, recordId ] );
		}
		// Only when the page opens.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	const { record } = useEntityRecord< Settings >( kind, name, recordId );
	const registry = useRegistry();
	const draft: Draft = useSelect(
		( select ) => select( draftStoreName ).getDraft( name ),
		[ name ]
	);
	const {
		editDraft,
		reconcileDraft,
		discardDraft,
		setDraftSaving,
		finishDraftSave,
		setDraftNotice,
	} = useDispatch( draftStoreName ) as unknown as DraftActions;
	const isNarrow = useViewportMatch( 'medium', '<' );
	const { form } = useViewConfig( { kind, name } );
	// Discarding mounts the fields again, so work a field started, such as an upload, stops with it.
	const [ formKey, setFormKey ] = useState( 0 );
	const { fields, hasFields, loadError } = useSelect(
		( select ) => {
			const core = select( 'core' );
			const editor = select( editorStore );
			const fieldsStatus = getEntityFieldsStatus( editor, kind, name );
			return {
				fields: getEntityFields( editor, kind, name ),
				hasFields: fieldsStatus.hasLoaded,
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
	const savedRecord = ( record as Settings | false ) || undefined;
	const data = savedRecord && { ...savedRecord, ...draft.edits };
	const changes = savedRecord ? getChanges( draft.edits, savedRecord ) : {};
	const hasEdits = Object.keys( changes ).length > 0;
	const isBusy = draft.isSaving;
	// The message belongs to the page, so one that arrives after the page closed shows when it opens again.
	const { notice } = draft;
	// The draft keeps only edits that differ from the saved record, except during a save, which is
	// about to change it. This applies the rule again whenever the record or the save changes, such
	// as after a save that succeeds or fails, or a reload.
	useEffect( () => {
		if ( savedRecord && ! isBusy ) {
			reconcileDraft( name, savedRecord );
		}
	}, [ savedRecord, isBusy, name, reconcileDraft ] );
	const { validity, isValid } = useFormValidity(
		data ?? {},
		data ? fields : emptyFields,
		form ?? emptyForm
	);
	// A field can call this long after it rendered, such as when an upload finishes, so it reads the
	// saved record as it is now.
	const editSettings = ( edits: Settings ) => {
		const current = registry
			.select( 'core' )
			.getEntityRecord( kind, name, recordId ) as Settings | undefined;
		if ( current ) {
			editDraft( name, edits, current );
		}
	};
	const saveSettings = async () => {
		if ( isBusy || ! hasEdits || ! isValid ) {
			return;
		}
		setDraftSaving( name, true );
		try {
			// A copy of the changes: edits made during the save stay in the draft.
			await saveEntityRecord(
				kind,
				name,
				{ id: recordId, ...changes },
				{ throwOnError: true }
			);
			invalidateResolution( 'getEntityRecord', [
				kind,
				recordId,
				recordId,
			] );
			setDraftNotice( name, {
				status: 'success',
				message: __( 'Settings saved.', 'woocommerce-payments' ),
			} );
			finishDraftSave( name, changes );
		} catch ( error ) {
			setDraftNotice( name, {
				status: 'error',
				message: getErrorMessage(
					error,
					__( 'Unable to save settings.', 'woocommerce-payments' )
				),
			} );
			setDraftSaving( name, false );
		}
		// The page may have closed during the save, so apply the draft's rule here too, with the
		// saved record as it is now.
		const current = registry
			.select( 'core' )
			.getEntityRecord( kind, name, recordId ) as Settings | undefined;
		if ( current ) {
			reconcileDraft( name, current );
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
					discardDraft( name );
					setFormKey( ( key ) => key + 1 );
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
									setDraftNotice( name, undefined );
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
