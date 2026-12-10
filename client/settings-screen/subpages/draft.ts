/**
 * External dependencies
 */
import { useSyncExternalStore } from 'react';
import isEqual from 'lodash/isEqual';

type Settings = Record< string, unknown >;

/** The message a sub-page shows after a save. */
export type DraftNotice = {
	status: 'success' | 'error';
	message: string;
};

/** A sub-page's unsaved edits, whether a save of them is under way, and its last message. */
export type Draft = {
	edits: Settings;
	isSaving: boolean;
	notice?: DraftNotice;
};

const emptyDraft: Draft = { edits: {}, isSaving: false };

/*
 * Each sub-page keeps its draft here, apart from the saved record, as the WordPress Design System
 * "Settings Page" pattern does. A save sends a copy, and edits made meanwhile stay in the draft, so
 * they remain unsaved changes, even one back to an earlier value. The drafts last until the screen
 * is closed, so leaving a sub-page and opening it again keeps its edits, its save and its message.
 */
const drafts = new Map< string, Draft >();
const listeners = new Set< () => void >();

/**
 * Returns a sub-page's draft.
 *
 * @param page The sub-page's entity name.
 */
export const getDraft = ( page: string ) => drafts.get( page ) ?? emptyDraft;

const setDraft = ( page: string, changes: Partial< Draft > ) => {
	drafts.set( page, { ...getDraft( page ), ...changes } );
	listeners.forEach( ( listener ) => listener() );
};

/**
 * Calls the listener whenever a draft changes, until the returned function is called.
 *
 * @param listener The listener.
 */
export const subscribeToDrafts = ( listener: () => void ) => {
	listeners.add( listener );
	return () => {
		listeners.delete( listener );
	};
};

/**
 * Returns a sub-page's draft, and renders again when it changes.
 *
 * @param page The sub-page's entity name.
 */
export const useDraft = ( page: string ) =>
	useSyncExternalStore( subscribeToDrafts, () => getDraft( page ) );

/**
 * Returns the edits that differ from the saved record.
 *
 * @param edits  The draft's edits.
 * @param record The saved record.
 */
export const getChanges = ( edits: Settings, record: Settings ) =>
	Object.fromEntries(
		Object.entries( edits ).filter(
			( [ key, value ] ) => ! isEqual( value, record[ key ] )
		)
	);

/**
 * Adds edits to a sub-page's draft, and clears its message.
 *
 * An edit back to the saved value leaves the draft, so a later reload or save of that setting
 * isn't overwritten by it. During a save it stays, because the save is about to change the saved
 * value.
 *
 * @param page   The sub-page's entity name.
 * @param edits  The edits.
 * @param record The saved record.
 */
export const editDraft = (
	page: string,
	edits: Settings,
	record: Settings
) => {
	const draft = getDraft( page );
	const merged = { ...draft.edits, ...edits };
	setDraft( page, {
		edits: draft.isSaving ? merged : getChanges( merged, record ),
		notice: undefined,
	} );
};

/**
 * Drops a sub-page's edits and message.
 *
 * @param page The sub-page's entity name.
 */
export const discardDraft = ( page: string ) => {
	setDraft( page, { edits: {}, notice: undefined } );
};

/**
 * Sets the message a sub-page shows.
 *
 * @param page   The sub-page's entity name.
 * @param notice The message, or `undefined` to clear it.
 */
export const setDraftNotice = ( page: string, notice?: DraftNotice ) => {
	setDraft( page, { notice } );
};

/**
 * Saves a copy of a sub-page's changes. When the save succeeds, edits that match the newly saved
 * record leave the draft, and edits made during the save that differ stay. When it fails, the
 * draft keeps everything.
 *
 * @param page    The sub-page's entity name.
 * @param changes The changes to save.
 * @param save    Saves the changes and returns the saved record.
 */
export const saveDraft = async (
	page: string,
	changes: Settings,
	save: ( changes: Settings ) => Promise< Settings | undefined >
) => {
	setDraft( page, { isSaving: true, notice: undefined } );
	try {
		const saved = await save( changes );
		const { edits } = getDraft( page );
		setDraft( page, {
			isSaving: false,
			edits: Object.fromEntries(
				Object.entries( edits ).filter(
					( [ key, value ] ) =>
						! (
							( key in changes &&
								isEqual( value, changes[ key ] ) ) ||
							isEqual( value, saved?.[ key ] )
						)
				)
			),
		} );
	} catch ( error ) {
		setDraft( page, { isSaving: false } );
		throw error;
	}
};
