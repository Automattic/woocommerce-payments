/** @format */

/**
 * External dependencies
 */
import React from 'react';
import { render, screen } from '@testing-library/react';
import { createRegistry, RegistryProvider } from '@wordpress/data';

/**
 * Internal dependencies
 */
import TaskList from '..';
import { overrideProperty } from 'jest-utils/browser-state';

jest.mock( '@woocommerce/experimental', () => ( {
	CollapsibleList: ( { children } ) => <div>{ children }</div>,
	TaskItem: ( { title } ) => <div>{ title }</div>,
} ) );

let noticesStore;
jest.isolateModules( () => {
	( { store: noticesStore } = jest.requireActual(
		require.resolve( '@wordpress/notices', {
			paths: [ require.resolve( '@wordpress/core-data' ) ],
		} )
	) );
} );

const task = {
	key: 'review-payout',
	title: 'Review recent payout',
	completed: false,
	content: 'Check the destination before continuing.',
};

const taskTitle = () => screen.queryByText( 'Review recent payout' );

function renderTasks( visibility = {} ) {
	const registry = createRegistry();
	registry.register( noticesStore );
	render(
		<RegistryProvider value={ registry }>
			<TaskList
				tasks={ [ task ] }
				overviewTasksVisibility={ {
					deletedTodoTasks: [],
					dismissedTodoTasks: [],
					remindMeLaterTodoTasks: {},
					...visibility,
				} }
			/>
		</RegistryProvider>
	);
}

describe( 'TaskList', () => {
	it( 'shows an incomplete task', () => {
		renderTasks();

		expect( taskTitle() ).toBeVisible();
	} );

	it( 'does not show deleted tasks', () => {
		renderTasks( { deletedTodoTasks: [ task.key ] } );

		expect( taskTitle() ).not.toBeInTheDocument();
	} );

	it( 'does not show dismissed tasks', () => {
		renderTasks( { dismissedTodoTasks: [ task.key ] } );

		expect( taskTitle() ).not.toBeInTheDocument();
	} );

	const now = Date.parse( '2026-03-15T12:00:00Z' );

	it( 'does not show tasks before time', () => {
		const restoreClock = overrideProperty( Date, 'now', () => now );
		try {
			renderTasks( {
				remindMeLaterTodoTasks: {
					[ task.key ]: Date.parse( '2026-03-16T12:00:00Z' ),
				},
			} );

			expect( taskTitle() ).not.toBeInTheDocument();
		} finally {
			restoreClock();
		}
	} );

	it( 'shows snoozed tasks after one day', () => {
		const restoreClock = overrideProperty( Date, 'now', () => now );
		try {
			renderTasks( {
				remindMeLaterTodoTasks: {
					[ task.key ]: Date.parse( '2026-03-14T12:00:00Z' ),
				},
			} );

			expect( taskTitle() ).toBeVisible();
		} finally {
			restoreClock();
		}
	} );
} );
