/**
 * External dependencies
 */
import { act, render, screen } from '@testing-library/react';
import { createRegistry, RegistryProvider } from '@wordpress/data';
import { dirname, join } from 'node:path';

/**
 * Internal dependencies
 */
import InboxPanel from '..';
import { overrideProperty } from 'jest-utils/browser-state';

const { store: notesStore } = require(
	join( dirname( require.resolve( '@woocommerce/data' ) ), 'notes' )
);
let noticesStore;
jest.isolateModules( () => {
	( { store: noticesStore } = jest.requireActual(
		require.resolve( '@wordpress/notices', {
			paths: [ require.resolve( '@wordpress/core-data' ) ],
		} )
	) );
} );

const inboxQuery = {
	page: 1,
	per_page: 25,
	status: 'unactioned',
	type: [ 'info', 'marketing', 'survey', 'warning' ],
	orderby: 'date',
	order: 'desc',
	source: 'woocommerce-payments',
	_fields: [
		'id',
		'name',
		'title',
		'content',
		'type',
		'status',
		'actions',
		'date_created',
		'date_created_gmt',
		'layout',
		'image',
		'is_deleted',
		'source',
	],
};

const noteTitles = [
	'Verify your payout details',
	'Review a recent payment',
	'Your account is ready',
];
const notes = noteTitles.map( ( title, index ) => ( {
	id: index + 1,
	name: 'merchant-note-' + ( index + 1 ),
	title,
	content: 'Open your payment account for details.',
	is_deleted: false,
	status: 'unactioned',
	actions: [
		{
			id: index + 1,
			label: 'View details',
			url: '/wp-admin/admin.php?page=wc-admin',
		},
	],
} ) );

describe( 'InboxPanel', () => {
	let container;
	let panel;
	let registry;
	let actions;
	let restoreObserver;

	beforeEach( () => {
		container = document.body.appendChild(
			document.createElement( 'div' )
		);
		registry = createRegistry();
		registry.register( notesStore );
		registry.register( noticesStore );
		actions = registry.dispatch( notesStore );
		// jsdom has no viewport observer. Keep the real note card and its
		// actions without running visibility tracking.
		restoreObserver = overrideProperty(
			window,
			'IntersectionObserver',
			function () {
				return {
					observe: jest.fn(),
					unobserve: jest.fn(),
					disconnect: jest.fn(),
				};
			}
		);
	} );

	afterEach( () => {
		try {
			panel?.unmount();
		} finally {
			container.remove();
			restoreObserver();
			panel = undefined;
		}
	} );

	async function renderInbox( {
		data = notes,
		resolving = false,
		batchUpdating = false,
	} = {} ) {
		await actions.setNotes( data );
		await actions.setNotesQuery(
			inboxQuery,
			data.map( ( note ) => note.id )
		);
		if ( resolving ) {
			await actions.startResolution( 'getNotes', [ inboxQuery ] );
		} else {
			await actions.finishResolution( 'getNotes', [ inboxQuery ] );
		}
		await actions.setIsRequesting( 'batchUpdateNotes', batchUpdating );
		panel = render(
			<RegistryProvider value={ registry }>
				<InboxPanel />
			</RegistryProvider>,
			{ container }
		);
	}

	const placeholder = () => {
		// The loading section precedes the section that holds the notes.
		// Hidden icons and other affordances inside notes are outside it.
		const notesArea = container.firstElementChild?.lastElementChild;
		const skeleton = notesArea?.previousElementSibling?.firstElementChild;
		return skeleton?.getAttribute( 'aria-hidden' ) === 'true'
			? skeleton
			: null;
	};

	function expectPlaceholderAndNoNotes() {
		expect( placeholder() ).toBeVisible();
		for ( const title of noteTitles ) {
			expect(
				screen.queryByRole( 'link', { name: title } )
			).not.toBeInTheDocument();
		}
		expect( screen.queryByRole( 'menu' ) ).not.toBeInTheDocument();
	}

	test( 'shows only the placeholder while resolving an inbox with cached notes', async () => {
		await renderInbox( { resolving: true } );

		expectPlaceholderAndNoNotes();
		await act( async () => {
			await actions.finishResolution( 'getNotes', [ inboxQuery ] );
		} );
		expect(
			screen.getByRole( 'link', { name: 'Verify your payout details' } )
		).toBeVisible();
		expect( placeholder() ).not.toBeInTheDocument();
	} );

	test( 'shows only the placeholder while batch updating cached notes', async () => {
		await renderInbox( { batchUpdating: true } );

		expectPlaceholderAndNoNotes();
		await act( async () => {
			await actions.setIsRequesting( 'batchUpdateNotes', false );
		} );
		expect(
			screen.getByRole( 'link', { name: 'Verify your payout details' } )
		).toBeVisible();
		expect( placeholder() ).not.toBeInTheDocument();
	} );

	test( 'shows actionable notes once the inbox is ready', async () => {
		await renderInbox();

		expect( placeholder() ).not.toBeInTheDocument();
		for ( const title of noteTitles ) {
			expect( screen.getByRole( 'link', { name: title } ) ).toBeVisible();
		}
	} );

	test( 'shows the empty inbox message when no notes are available', async () => {
		await renderInbox( { data: [] } );

		expect(
			screen.getByText( /your inbox will start to fill up/ )
		).toBeVisible();
		expect( screen.queryByRole( 'menu' ) ).not.toBeInTheDocument();
	} );
} );
