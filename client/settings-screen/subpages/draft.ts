/**
 * External dependencies
 */
import { createReduxStore } from '@wordpress/data';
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

export const draftStoreName = 'wcpay/settings-screen-drafts';

const emptyDraft: Draft = { edits: {}, isSaving: false };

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

type Action =
	| { type: 'EDIT'; page: string; edits: Settings; record: Settings }
	| { type: 'RECONCILE'; page: string; record: Settings }
	| { type: 'DISCARD'; page: string }
	| { type: 'SET_SAVING'; page: string; isSaving: boolean }
	| { type: 'FINISH_SAVE'; page: string; saved: Settings }
	| { type: 'SET_NOTICE'; page: string; notice?: DraftNotice };

const draftReducer = ( draft: Draft, action: Action ): Draft => {
	switch ( action.type ) {
		case 'EDIT': {
			const edits = { ...draft.edits, ...action.edits };
			// An edit back to the saved value leaves the draft, so it can't overwrite a newer value
			// that a reload or save brings later. During a save it stays, as the save is about to
			// change the saved value. Only the edited settings are compared, with the record as it
			// is now, so an edit that arrives late, such as an upload, leaves the others alone.
			if ( ! draft.isSaving ) {
				Object.keys( action.edits ).forEach( ( key ) => {
					if ( isEqual( edits[ key ], action.record[ key ] ) ) {
						delete edits[ key ];
					}
				} );
			}
			return { ...draft, edits, notice: undefined };
		}
		case 'RECONCILE': {
			const edits = getChanges( draft.edits, action.record );
			return Object.keys( edits ).length ===
				Object.keys( draft.edits ).length
				? draft
				: { ...draft, edits };
		}
		case 'DISCARD':
			return { ...draft, edits: {}, notice: undefined };
		case 'SET_SAVING':
			return {
				...draft,
				isSaving: action.isSaving,
				notice: action.isSaving ? undefined : draft.notice,
			};
		case 'FINISH_SAVE': {
			// What the save sent is saved, even if the server changed it, such as a shortcode it
			// rewrites. Edits made since then stay.
			const edits = Object.fromEntries(
				Object.entries( draft.edits ).filter(
					( [ key, value ] ) =>
						! ( key in action.saved ) ||
						! isEqual( value, action.saved[ key ] )
				)
			);
			return { ...draft, edits, isSaving: false };
		}
		case 'SET_NOTICE':
			return { ...draft, notice: action.notice };
	}
	return draft;
};

const actions = {
	/**
	 * Adds edits to a sub-page's draft, and clears its message.
	 *
	 * @param page   The sub-page's entity name.
	 * @param edits  The edits.
	 * @param record The saved record, as it is now.
	 */
	editDraft: ( page: string, edits: Settings, record: Settings ) => ( {
		type: 'EDIT' as const,
		page,
		edits,
		record,
	} ),
	/**
	 * Drops the draft's edits that match the saved record. Call it while no save is under way.
	 *
	 * @param page   The sub-page's entity name.
	 * @param record The saved record.
	 */
	reconcileDraft: ( page: string, record: Settings ) => ( {
		type: 'RECONCILE' as const,
		page,
		record,
	} ),
	/**
	 * Drops a sub-page's edits and message.
	 *
	 * @param page The sub-page's entity name.
	 */
	discardDraft: ( page: string ) => ( { type: 'DISCARD' as const, page } ),
	/**
	 * Marks a save of the draft as under way or done.
	 *
	 * @param page     The sub-page's entity name.
	 * @param isSaving Whether a save is under way.
	 */
	setDraftSaving: ( page: string, isSaving: boolean ) => ( {
		type: 'SET_SAVING' as const,
		page,
		isSaving,
	} ),
	/**
	 * Ends a save that succeeded. The edits it sent leave the draft, unless they changed since.
	 *
	 * @param page  The sub-page's entity name.
	 * @param saved The changes the save sent.
	 */
	finishDraftSave: ( page: string, saved: Settings ) => ( {
		type: 'FINISH_SAVE' as const,
		page,
		saved,
	} ),
	/**
	 * Sets the message a sub-page shows.
	 *
	 * @param page   The sub-page's entity name.
	 * @param notice The message, or `undefined` to clear it.
	 */
	setDraftNotice: ( page: string, notice?: DraftNotice ) => ( {
		type: 'SET_NOTICE' as const,
		page,
		notice,
	} ),
};

/*
 * Each sub-page keeps its draft here, apart from the saved record, as the WordPress Design System
 * "Settings Page" pattern does. A save sends a copy, and edits made meanwhile stay in the draft, so
 * they remain unsaved changes. The drafts last until the screen is closed, so leaving a sub-page and
 * opening it again keeps its edits, its save and its message.
 *
 * The store lives in the `wp-data` registry, which the screen's script and the sub-pages' script
 * modules share. The screen's script creates and registers it before the sub-pages load, and the
 * sub-pages reach it by name, so their bundle can leave the store out.
 */
export const createDraftStore = () =>
	createReduxStore( draftStoreName, {
		reducer: (
			state: Record< string, Draft > = {},
			action: { type: string; page?: string }
		) =>
			action.page
				? {
						...state,
						[ action.page ]: draftReducer(
							state[ action.page ] ?? emptyDraft,
							action as Action
						),
					}
				: state,
		actions,
		selectors: {
			/**
			 * Returns a sub-page's draft.
			 *
			 * @param state The drafts.
			 * @param page  The sub-page's entity name.
			 */
			getDraft: ( state: Record< string, Draft >, page: string ) =>
				state[ page ] ?? emptyDraft,
		},
	} );

/** The draft store's actions, for dispatching it by name. */
export type DraftActions = typeof actions;
