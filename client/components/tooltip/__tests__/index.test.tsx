/** @format **/

/**
 * External dependencies
 */
import React, { act } from 'react';
import { render, screen, fireEvent, waitFor } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { setupUserWithFakeTimers } from 'jest-utils/user-event-timers';
import { HoverTooltip, ClickTooltip } from '..';

let user: ReturnType< typeof setupUserWithFakeTimers >;

beforeEach( () => {
	user = setupUserWithFakeTimers();
} );

afterEach( () => {
	jest.useRealTimers();
} );

describe( 'HoverTooltip', () => {
	it( 'does not render its content when hidden', () => {
		const handleHideMock = jest.fn();
		render(
			<HoverTooltip
				isVisible={ false }
				content="Tooltip content"
				onHide={ handleHideMock }
			>
				<span>Trigger element</span>
			</HoverTooltip>
		);

		jest.runAllTimers();

		expect(
			screen.queryByText( 'Tooltip content' )
		).not.toBeInTheDocument();
		expect( screen.queryByText( 'Trigger element' ) ).toBeInTheDocument();
		expect( handleHideMock ).not.toHaveBeenCalled();
	} );

	it( 'renders its content when opened', () => {
		const handleHideMock = jest.fn();
		render(
			<HoverTooltip
				isVisible
				content="Tooltip content"
				onHide={ handleHideMock }
			>
				<span>Trigger element</span>
			</HoverTooltip>
		);

		jest.runAllTimers();

		expect( screen.queryByText( 'Tooltip content' ) ).toBeInTheDocument();
		expect( screen.queryByText( 'Trigger element' ) ).toBeInTheDocument();
		expect( handleHideMock ).not.toHaveBeenCalled();
	} );

	it( 'renders its content when clicked', async () => {
		const handleHideMock = jest.fn();
		render(
			<HoverTooltip content="Tooltip content" onHide={ handleHideMock }>
				<span>Trigger element</span>
			</HoverTooltip>
		);

		jest.runAllTimers();

		expect(
			screen.queryByText( 'Tooltip content' )
		).not.toBeInTheDocument();

		await user.click( screen.getByText( 'Trigger element' ) );

		jest.runAllTimers();

		expect( screen.queryByText( 'Tooltip content' ) ).toBeInTheDocument();
		expect( handleHideMock ).not.toHaveBeenCalled();

		await user.click( screen.getByText( 'Trigger element' ) );
		jest.runAllTimers();

		expect( handleHideMock ).toHaveBeenCalled();
	} );

	it( 'renders and hides its content when hovered', async () => {
		const handleHideMock = jest.fn();
		render(
			<HoverTooltip content="Tooltip content" onHide={ handleHideMock }>
				<span>Trigger element</span>
			</HoverTooltip>
		);

		expect(
			screen.queryByText( 'Tooltip content' )
		).not.toBeInTheDocument();

		act( () => {
			fireEvent.mouseOver( screen.getByText( 'Trigger element' ) );
			jest.runAllTimers();
		} );

		expect( screen.queryByText( 'Tooltip content' ) ).toBeInTheDocument();
		expect( handleHideMock ).not.toHaveBeenCalled();

		act( () => {
			fireEvent.mouseLeave( screen.getByText( 'Trigger element' ) );
			jest.advanceTimersByTime( 1000 );
		} );

		await waitFor( () => {
			expect(
				screen.queryByText( 'Tooltip content' )
			).not.toBeInTheDocument();
		} );

		expect( handleHideMock ).toHaveBeenCalled();
	} );
} );

describe( 'ClickTooltip', () => {
	it( 'does not render its content when hidden', () => {
		const handleHideMock = jest.fn();
		render(
			<ClickTooltip
				isVisible={ false }
				content="Tooltip content"
				onHide={ handleHideMock }
			>
				<span>Trigger element</span>
			</ClickTooltip>
		);

		jest.runAllTimers();

		expect(
			screen.queryByText( 'Tooltip content' )
		).not.toBeInTheDocument();
		expect( screen.queryByText( 'Trigger element' ) ).toBeInTheDocument();
		expect( handleHideMock ).not.toHaveBeenCalled();
	} );

	it( 'renders its content when opened', () => {
		const handleHideMock = jest.fn();
		render(
			<ClickTooltip
				isVisible
				content="Tooltip content"
				onHide={ handleHideMock }
			>
				<span>Trigger element</span>
			</ClickTooltip>
		);

		jest.runAllTimers();

		expect( screen.queryByText( 'Tooltip content' ) ).toBeInTheDocument();
		expect( screen.queryByText( 'Trigger element' ) ).toBeInTheDocument();
		expect( handleHideMock ).not.toHaveBeenCalled();
	} );

	it( 'keeps an initially visible tooltip inside its button after a rerender', () => {
		const { rerender } = render(
			<ClickTooltip isVisible content="Initial">
				<span>Trigger</span>
			</ClickTooltip>
		);

		rerender(
			<ClickTooltip isVisible content="Updated">
				<span>Trigger</span>
			</ClickTooltip>
		);

		expect( screen.getByRole( 'button' ) ).toContainElement(
			screen.getByText( 'Updated' )
		);
	} );

	it( 'renders and hides its content when clicked', async () => {
		const handleHideMock = jest.fn();
		render(
			<>
				<ClickTooltip
					content="Tooltip content"
					onHide={ handleHideMock }
				>
					<span>Trigger element</span>
				</ClickTooltip>
				<button type="button">Outside tooltip</button>
			</>
		);

		jest.runAllTimers();

		expect(
			screen.queryByText( 'Tooltip content' )
		).not.toBeInTheDocument();

		await user.click( screen.getByText( 'Trigger element' ) );
		jest.runAllTimers();

		expect( screen.queryByText( 'Tooltip content' ) ).toBeInTheDocument();
		expect( handleHideMock ).not.toHaveBeenCalled();

		await user.click( screen.getByText( 'Trigger element' ) );

		await act( async () => {
			jest.runAllTimers();
		} );

		expect(
			screen.queryByText( 'Tooltip content' )
		).not.toBeInTheDocument();
		expect( handleHideMock ).toHaveBeenCalled();

		handleHideMock.mockClear();
		await user.click( screen.getByText( 'Trigger element' ) );

		expect(
			screen.getByRole( 'tooltip', { name: 'Tooltip content' } )
		).toBeVisible();
		expect( handleHideMock ).not.toHaveBeenCalled();

		await user.click(
			screen.getByRole( 'button', { name: 'Outside tooltip' } )
		);

		expect(
			screen.queryByRole( 'tooltip', { name: 'Tooltip content' } )
		).not.toBeInTheDocument();
		expect( handleHideMock ).toHaveBeenCalledTimes( 1 );
	} );

	it( `doesn't show or hide on hover events`, () => {
		const handleHideMock = jest.fn();
		render(
			<ClickTooltip content="Tooltip content" onHide={ handleHideMock }>
				<span>Trigger element</span>
			</ClickTooltip>
		);

		expect(
			screen.queryByText( 'Tooltip content' )
		).not.toBeInTheDocument();

		act( () => {
			fireEvent.mouseOver( screen.getByText( 'Trigger element' ) );
			jest.runAllTimers();
		} );

		expect(
			screen.queryByText( 'Tooltip content' )
		).not.toBeInTheDocument();
		expect( handleHideMock ).not.toHaveBeenCalled();

		act( () => {
			fireEvent.mouseLeave( screen.getByText( 'Trigger element' ) );
			jest.advanceTimersByTime( 1000 );
		} );

		expect(
			screen.queryByText( 'Tooltip content' )
		).not.toBeInTheDocument();
		expect( handleHideMock ).not.toHaveBeenCalled();
	} );

	it( `correctly navigates to link in tooltip content via keyboard navigation`, async () => {
		const handleHideMock = jest.fn();
		render(
			<ClickTooltip
				content={
					// Tooltip content includes a link element which should be navigable via keyboard
					<span>
						Tooltip content <a href="woocommerce.com">Link</a>
					</span>
				}
				onHide={ handleHideMock }
			>
				<span role="button" tabIndex={ 0 }>
					Trigger element
				</span>
			</ClickTooltip>
		);

		expect(
			screen.queryByText( 'Tooltip content' )
		).not.toBeInTheDocument();

		await user.click( screen.getByText( 'Trigger element' ) );
		fireEvent.focus( screen.getByText( 'Trigger element' ) );
		jest.runAllTimers();

		expect( screen.queryByText( 'Tooltip content' ) ).toBeInTheDocument();
		expect( handleHideMock ).not.toHaveBeenCalled();

		await user.tab();

		expect(
			screen.getAllByRole( 'link', { name: 'Link' } )[ 0 ]
		).toHaveFocus();
	} );
} );

describe( 'Tooltips', () => {
	it( 'hides a pinned tooltip when another tooltip with the same parent opens on hover', () => {
		const onHide = jest.fn();
		render(
			<>
				<HoverTooltip content="Pinned tooltip" onHide={ onHide }>
					<span>First trigger</span>
				</HoverTooltip>
				<HoverTooltip content="Hovered tooltip">
					<span>Second trigger</span>
				</HoverTooltip>
			</>
		);

		expect( screen.queryByRole( 'tooltip' ) ).not.toBeInTheDocument();
		fireEvent.click( screen.getByText( 'First trigger' ) );
		expect(
			screen.getByRole( 'tooltip', { name: 'Pinned tooltip' } )
		).toBeVisible();
		expect( onHide ).not.toHaveBeenCalled();

		// Hover without a second click or a focus change, which can hide the pinned tooltip separately.
		fireEvent.mouseOver(
			screen.getByRole( 'button', { name: 'Second trigger' } )
		);

		expect(
			screen.getByRole( 'tooltip', { name: 'Hovered tooltip' } )
		).toBeVisible();
		expect(
			screen.queryByRole( 'tooltip', { name: 'Pinned tooltip' } )
		).not.toBeInTheDocument();
		expect( onHide ).toHaveBeenCalledTimes( 1 );
	} );
} );
