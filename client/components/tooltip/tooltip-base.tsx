/**
 * External dependencies
 */
import React, { useEffect, useRef, useState, memo } from 'react';
import { createPortal } from 'react-dom';
import clsx from 'clsx';
import { debounce, noop } from 'lodash';

/**
 * Internal dependencies
 */
import './style.scss';

const defaultParentElement =
	document.getElementById( 'wpbody-content' ) || document.body;

const isEventTriggeredWithin = (
	event: MouseEvent,
	element?: ChildNode | null
) => {
	if ( ! element ) {
		return false;
	}
	if ( element === event.target ) {
		return true;
	}
	if ( event.target instanceof Node && element.contains( event.target ) ) {
		return true;
	}
	return false;
};

type UseHideDelayProps = {
	hideDelayMs?: number;
	triggerRef: React.RefObject< HTMLElement | null >;
	tooltipRef: React.RefObject< HTMLElement | null >;
	parentElement: HTMLElement;
	onHide?: () => void;
};
const useHideDelay = (
	isVisibleProp: boolean,
	{
		hideDelayMs = 600,
		triggerRef,
		tooltipRef,
		parentElement,
		onHide = noop,
	}: UseHideDelayProps
) => {
	const [ isVisible, setIsVisible ] = useState( isVisibleProp );
	// not using state for these, we don't need to cause a re-render
	const hasMountedRef = useRef( false );
	const onHideCallbackRef = useRef( onHide );
	// Render-time mirror of the prop → state for the show transition. The
	// previous value lives in state (not a ref) so react-hooks/refs stays
	// happy; the render-time setState still single-passes without committing,
	// keeping the "tooltip appears synchronously" invariant covered by the
	// `shows the tooltip synchronously on the render after isVisible flips to
	// true` pin test in __tests__/tooltip-base.test.tsx.
	const [ wasVisibleProp, setWasVisibleProp ] = useState( isVisibleProp );
	if ( wasVisibleProp !== isVisibleProp ) {
		setWasVisibleProp( isVisibleProp );
		if ( isVisibleProp && ! isVisible ) {
			setIsVisible( true );
		}
	}

	useEffect( () => {
		onHideCallbackRef.current = onHide;
	}, [ onHide ] );

	// Dispatch the "another tooltip opened" event when this one becomes visible.
	useEffect( () => {
		if ( ! hasMountedRef.current ) {
			hasMountedRef.current = true;
			return;
		}
		if ( isVisibleProp ) {
			parentElement.dispatchEvent( new Event( 'wcpay-tooltip-open' ) );
		}
	}, [ isVisibleProp, parentElement ] );

	// Delayed hide: when the prop flips off but the tooltip is still visible,
	// schedule the state flip so the fade-out animation can play.
	useEffect( () => {
		if ( isVisibleProp || ! isVisible ) {
			return;
		}
		const timer = setTimeout( () => {
			setIsVisible( false );
			onHideCallbackRef.current();
		}, hideDelayMs );

		return () => {
			clearTimeout( timer );
		};
	}, [ isVisibleProp, isVisible, hideDelayMs ] );

	// listen to other events to hide
	useEffect( () => {
		if ( ! isVisible ) return;

		// immediately hide this tooltip if another one opens
		const handleHideElement = () => {
			setIsVisible( false );
			onHideCallbackRef.current();
		};

		// do not hide the tooltip if a click event has occurred and the click happened within the tooltip or within the wrapped element
		const handleDocumentClick = ( event: MouseEvent ) => {
			if (
				isEventTriggeredWithin(
					event,
					triggerRef.current?.firstChild
				) ||
				isEventTriggeredWithin( event, tooltipRef.current )
			) {
				return;
			}

			setIsVisible( false );
			onHideCallbackRef.current();
		};

		document.addEventListener( 'click', handleDocumentClick );
		parentElement.addEventListener(
			'wcpay-tooltip-open',
			handleHideElement
		);

		return () => {
			document.removeEventListener( 'click', handleDocumentClick );
			parentElement.removeEventListener(
				'wcpay-tooltip-open',
				handleHideElement
			);
		};
	}, [ isVisible, triggerRef, tooltipRef, parentElement ] );

	return isVisible;
};

type TooltipPortalProps = {
	children: React.ReactNode;
	parentElement: HTMLElement;
};

const TooltipPortal: React.FC< React.PropsWithChildren< TooltipPortalProps > > =
	memo( ( { children, parentElement } ) => {
		// Null-guarded, one-shot ref init: the portal container element must
		// be created and appended on the first render tick so `createPortal`
		// can read it synchronously (the pin test
		// `shows the tooltip synchronously on the render after isVisible flips
		// to true` guards this). Lifting the node into state would require a
		// second render (first render returns null → one-frame delay on first
		// show), so we accept the lint carve-out instead of weakening the
		// invariant. See WOOPMNT-6292.
		const node = useRef< HTMLElement | null >( null );
		if ( node.current == null ) {
			node.current = document.createElement( 'div' );
			// eslint-disable-next-line react-hooks/refs
			parentElement.appendChild( node.current );
		}

		// on component unmount, clear any reference to the created node
		useEffect( () => {
			return () => {
				if ( node.current ) {
					parentElement.removeChild( node.current );
					node.current = null;
				}
			};
		}, [ parentElement ] );

		// eslint-disable-next-line react-hooks/refs
		return createPortal( children, node.current );
	} );

type TooltipBaseProps = {
	className?: string;
	children?: React.ReactNode;
	content: React.ReactNode;
	parentElement?: HTMLElement;
	hideDelayMs?: number;
	isVisible?: boolean;
	onHide?: () => void;
	maxWidth?: string;
};

const TooltipBase: React.FC< React.PropsWithChildren< TooltipBaseProps > > = ( {
	className,
	children,
	content,
	parentElement = defaultParentElement,
	hideDelayMs = 600,
	isVisible,
	onHide,
	maxWidth = '250px',
} ) => {
	const wrapperRef = useRef< HTMLDivElement >( null );
	const tooltipWrapperRef = useRef< HTMLDivElement >( null );

	// using a delayed hide, to allow the fade-out animation to complete
	const isTooltipVisible = useHideDelay( !! isVisible, {
		hideDelayMs,
		triggerRef: wrapperRef,
		tooltipRef: tooltipWrapperRef,
		parentElement,
		onHide,
	} );

	useEffect( () => {
		const calculateTooltipPosition = () => {
			// calculate the position of the tooltip based on the wrapper's bounding rect
			if ( ! isTooltipVisible ) {
				return;
			}

			const tooltipElement = tooltipWrapperRef.current;
			const wrappedElement = wrapperRef.current?.firstChild;
			if ( ! tooltipElement || ! wrappedElement ) {
				return;
			}

			if ( ! ( wrappedElement instanceof HTMLElement ) ) {
				return;
			}

			const viewportPadding = 8;

			tooltipElement.style.maxWidth = maxWidth;

			// Cap maxWidth to the viewport so the tooltip can never be wider
			// than the available space on narrow screens.
			const viewportMaxWidth = window.innerWidth - 2 * viewportPadding;
			if ( tooltipElement.offsetWidth > viewportMaxWidth ) {
				tooltipElement.style.maxWidth = `${ viewportMaxWidth }px`;
			}

			const wrappedElementRect = wrappedElement.getBoundingClientRect();
			const tooltipElementRect = tooltipElement.getBoundingClientRect();

			const tooltipHeight = tooltipElementRect.height;
			tooltipElement.style.top = `${
				wrappedElementRect.top - tooltipHeight - 8
			}px`;
			const elementMiddle =
				wrappedElement.offsetWidth / 2 + wrappedElementRect.left;
			const tooltipWidth = tooltipElement.offsetWidth;

			// Center on the trigger, then clamp inside the viewport so the
			// tooltip stays visible at any breakpoint or scroll position.
			const minLeft = viewportPadding;
			const maxLeft = window.innerWidth - tooltipWidth - viewportPadding;
			const tooltipLeft = Math.max(
				minLeft,
				Math.min( elementMiddle - tooltipWidth / 2, maxLeft )
			);

			tooltipElement.style.left = `${ tooltipLeft }px`;

			// make it visible only after all the calculations are done.
			tooltipElement.style.visibility = 'visible';
			tooltipElement.style.opacity = '1';
		};

		calculateTooltipPosition();

		const debouncedCalculation = debounce( calculateTooltipPosition, 150 );

		window.addEventListener( 'resize', debouncedCalculation );
		document.addEventListener( 'scroll', debouncedCalculation );

		return () => {
			window.removeEventListener( 'resize', debouncedCalculation );
			document.removeEventListener( 'scroll', debouncedCalculation );
		};
	}, [ isTooltipVisible, maxWidth ] );

	return (
		<>
			<div className="wcpay-tooltip__content-wrapper" ref={ wrapperRef }>
				{ children }
			</div>
			{ isTooltipVisible && (
				<TooltipPortal parentElement={ parentElement }>
					<div
						ref={ tooltipWrapperRef }
						className={ clsx( 'wcpay-tooltip__tooltip-wrapper', {
							'is-hiding': ! isVisible,
						} ) }
						role="tooltip"
					>
						<div
							className={ clsx(
								'wcpay-tooltip__tooltip',
								className
							) }
						>
							{ content }
						</div>
					</div>
				</TooltipPortal>
			) }
		</>
	);
};

export default TooltipBase;
