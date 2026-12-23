/**
 * External Dependencies
 */
import React, { useCallback, useEffect, useId, useRef, useState } from 'react';
import { check, chevronDown, chevronUp, Icon } from '@wordpress/icons';
import clsx from 'clsx';
import { __ } from '@wordpress/i18n';
import { useSelect, UseSelectState } from 'downshift';

/**
 * Internal Dependencies
 */
import './style.scss';

export interface ListItem {
	key: string;
	name: string;
	group?: string;
	context?: string;
	className?: string;
	items?: string[];
}

export interface GroupedSelectControlProps< ItemType > {
	label: string;
	options: ItemType[];
	value?: ItemType | null;
	placeholder?: string;
	searchable?: boolean;
	name?: string;
	className?: string;
	onChange?: ( changes: Partial< UseSelectState< ItemType > > ) => void;
}

const GroupedSelectControl = < ItemType extends ListItem >( {
	name,
	className,
	label,
	options: listItems,
	onChange: onSelectedItemChange,
	value,
	placeholder,
	searchable,
}: GroupedSelectControlProps< ItemType > ): JSX.Element => {
	const searchRef = useRef< HTMLInputElement >( null );
	const toggleButtonRef = useRef< HTMLButtonElement >( null );
	const restoreFocusRef = useRef( false );
	const instanceId = useId();
	const previousStateRef = useRef<
		| {
				visibleItems: Set< string >;
		  }
		| undefined
	>( undefined );
	const groupKeys = listItems
		.filter( ( item ) => item.items?.length )
		.map( ( group ) => group.key );

	const [ openedGroups, setOpenedGroups ] = useState(
		new Set( [ groupKeys[ 0 ] ] )
	);

	const [ visibleItems, setVisibleItems ] = useState(
		new Set( [ ...groupKeys, ...( listItems[ 0 ]?.items || [] ) ] )
	);

	const [ searchText, setSearchText ] = useState( '' );

	const itemsToRender = listItems.filter( ( item ) =>
		visibleItems.has( item.key )
	);

	// Groups only toggle their items, which search has already expanded, so
	// search results show them as headings that can't be highlighted or picked.
	const isSearching = searchText !== '';
	const selectableItems = isSearching
		? itemsToRender.filter( ( item ) => ! item.items )
		: itemsToRender;
	const getGroupHeadingId = ( groupKey: string ) =>
		`${ instanceId }-group-${ groupKey }`;
	const labelId = `${ instanceId }-label`;
	const menuId = `${ instanceId }-menu`;
	const getItemId = ( index: number ) => `${ instanceId }-item-${ index }`;

	const {
		isOpen,
		selectedItem,
		getToggleButtonProps,
		getMenuProps,
		getLabelProps,
		highlightedIndex,
		getItemProps,
		setHighlightedIndex,
	} = useSelect( {
		items: selectableItems,
		labelId,
		menuId,
		getItemId,
		itemToString: ( item ) => item?.name || '',
		selectedItem: value || ( {} as ItemType ),
		onSelectedItemChange,
		onIsOpenChange: ( { isOpen: willOpen, type } ) => {
			restoreFocusRef.current =
				! willOpen &&
				( type === useSelect.stateChangeTypes.MenuKeyDownEnter ||
					type === useSelect.stateChangeTypes.MenuKeyDownEscape ||
					type === useSelect.stateChangeTypes.ItemClick ||
					type === useSelect.stateChangeTypes.ToggleButtonClick );
		},
		stateReducer: ( state, { changes, type } ) => {
			if (
				searchable &&
				type === useSelect.stateChangeTypes.MenuKeyDownCharacter
			) {
				return state;
			}

			if ( changes.selectedItem && changes.selectedItem.items ) {
				const key = changes.selectedItem.key;
				if ( openedGroups.has( key ) ) {
					openedGroups.delete( key );
					changes.selectedItem.items.forEach( ( itemKey ) =>
						visibleItems.delete( itemKey )
					);
				} else {
					openedGroups.add( key );
					changes.selectedItem.items.forEach( ( itemKey ) =>
						visibleItems.add( itemKey )
					);
				}
				setOpenedGroups( openedGroups );
				setVisibleItems( visibleItems );
				return state;
			}

			return changes;
		},
	} );

	// Focus sits inside the menu, so closing it would leave focus on the page
	// body; send it back to the field after a pick, Escape or a click on the
	// field, which Safari doesn't focus. A click elsewhere keeps its own focus.
	useEffect( () => {
		if ( ! isOpen && restoreFocusRef.current ) {
			restoreFocusRef.current = false;
			toggleButtonRef.current?.focus();
		}
	}, [ isOpen ] );

	const handleSearch = ( {
		target,
	}: React.ChangeEvent< HTMLInputElement > ) => {
		if ( ! previousStateRef.current ) {
			previousStateRef.current = {
				visibleItems: visibleItems,
			};
		}

		let nextVisibleItems: Set< string >;
		if ( target.value === '' ) {
			nextVisibleItems = previousStateRef.current.visibleItems;
			previousStateRef.current = undefined;
		} else {
			const filteredItems = listItems.filter(
				( item ) =>
					item?.group &&
					`${ item.name } ${ item.context || '' }`
						.toLowerCase()
						.includes( target.value.toLowerCase() )
			);
			const filteredGroups = filteredItems.map(
				( item ): string => item?.group || ''
			);
			nextVisibleItems = new Set( [
				...filteredItems.map( ( i ) => i.key ),
				...filteredGroups,
			] );
		}

		// Downshift keeps the highlighted index when the items change, so it
		// would point at whichever option moved into that position. Follow the
		// selected option instead, or highlight nothing if it isn't listed.
		const nextSelectableItems = listItems.filter(
			( item ) =>
				nextVisibleItems.has( item.key ) &&
				( target.value === '' || ! item.items )
		);
		setHighlightedIndex(
			nextSelectableItems.findIndex(
				( item ) => item.key === selectedItem?.key
			)
		);
		setVisibleItems( nextVisibleItems );
		setSearchText( target.value );
	};

	// Hoisted so the ref reads happen inside DOM event handlers (post-commit),
	// not in the render body where react-hooks/refs flags them.
	const handleMenuFocus = useCallback( () => {
		searchRef.current?.focus();
	}, [] );

	const handleMenuBlur = useCallback( ( event: any ) => {
		if ( event.relatedTarget === searchRef.current ) {
			event.nativeEvent.preventDownshiftDefault = true;
		}
	}, [] );

	// `getMenuProps` is a downshift accessor that just merges the handlers
	// into the spread menu props — it does not read `searchRef` itself; the
	// ref is only read inside the hoisted DOM-event handlers (post-commit).
	// The rule flags the shape of the call rather than an actual render-time
	// ref read, so a focused carve-out is warranted here.
	// eslint-disable-next-line react-hooks/refs
	const menuProps = getMenuProps( {
		className: 'wcpay-component-grouped-select-control__list',
		'aria-hidden': ! isOpen,
		onFocus: handleMenuFocus,
		onBlur: handleMenuBlur,
		onKeyDown: ( event: any ) => {
			if ( event.code === 'Space' ) {
				event.nativeEvent.preventDownshiftDefault = true;
			}
		},
	} );

	// Search headings are not in `selectableItems`, so only option rows take
	// the next index.
	let selectableIndex = 0;

	return (
		<div
			className={ clsx(
				'wcpay-component-grouped-select-control',
				className
			) }
		>
			{ /* eslint-disable-next-line jsx-a11y/label-has-associated-control */ }
			<label
				{ ...getLabelProps( {
					className: 'wcpay-component-grouped-select-control__label',
				} ) }
			>
				{ label }
			</label>
			<button
				{ ...getToggleButtonProps( {
					ref: toggleButtonRef,
					type: 'button',
					className: clsx(
						'components-text-control__input wcpay-component-grouped-select-control__button',
						{ placeholder }
					),
					name,
				} ) }
			>
				<span className="wcpay-component-grouped-select-control__button-value">
					{ selectedItem?.name || placeholder }
				</span>
				<Icon
					icon={ chevronDown }
					className="wcpay-component-grouped-select-control__button-icon"
				/>
			</button>
			<ul { ...menuProps }>
				{ isOpen && (
					<>
						{ searchable && (
							// Focus moves here while the menu is open, so the
							// input has to announce the highlighted option;
							// Downshift only marks it on the unfocused menu.
							<input
								className="wcpay-component-grouped-select-control__search"
								ref={ searchRef }
								type="text"
								role="combobox"
								aria-labelledby={ labelId }
								aria-controls={ menuId }
								aria-expanded={ isOpen }
								aria-autocomplete="list"
								aria-activedescendant={
									selectableItems[ highlightedIndex ]
										? getItemId( highlightedIndex )
										: undefined
								}
								value={ searchText }
								onChange={ handleSearch }
								tabIndex={ -1 }
								placeholder={ __(
									'Search…',
									'woocommerce-payments'
								) }
							/>
						) }
						<div className="wcpay-component-grouped-select-control__list-container">
							{ itemsToRender.map( ( item ) => {
								const isGroup = !! item.items;

								if ( isSearching && isGroup ) {
									return (
										<li
											key={ item.key }
											id={ getGroupHeadingId( item.key ) }
											role="presentation"
											className="wcpay-component-grouped-select-control__item is-group"
										>
											<div className="wcpay-component-grouped-select-control__item-content">
												{ item.name }
											</div>
											<Icon
												icon={ chevronUp }
												size={ 18 }
											/>
										</li>
									);
								}

								const index = selectableIndex++;

								return (
									<li
										key={ item.key }
										{ ...getItemProps( {
											item,
											index,
											'aria-describedby':
												isSearching && item.group
													? getGroupHeadingId(
															item.group
														)
													: undefined,
											className: clsx(
												'wcpay-component-grouped-select-control__item',
												item.className,
												{
													'is-highlighted':
														index ===
														highlightedIndex,
												},
												{
													'is-group': isGroup,
													'is-item': ! isGroup,
												}
											),
										} ) }
									>
										<div className="wcpay-component-grouped-select-control__item-content">
											{ item.name }
										</div>
										{ item.key === selectedItem?.key && (
											<Icon icon={ check } />
										) }
										{ isGroup && (
											<Icon
												icon={
													openedGroups.has( item.key )
														? chevronUp
														: chevronDown
												}
												size={ 18 }
											/>
										) }
									</li>
								);
							} ) }
						</div>
					</>
				) }
			</ul>
		</div>
	);
};

export default GroupedSelectControl;
