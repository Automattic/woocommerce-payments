/**
 * External dependencies
 */
import React, { createContext, useContext } from 'react';
import { Link, Notice, Stack, Switch, Text } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import {
	getDuplicateNoticeMessage,
	PaymentMethodToPluginsMap,
	useDuplicateNotice,
} from 'wcpay/settings/payment-methods-list/payment-method-data';

export type DuplicateNoticesState = {
	duplicates: PaymentMethodToPluginsMap;
	dismissedNotices: PaymentMethodToPluginsMap;
	onDismiss: ( next: PaymentMethodToPluginsMap ) => void;
};

export const DuplicateNoticesContext = createContext< DuplicateNoticesState >( {
	duplicates: {},
	dismissedNotices: {},
	onDismiss: () => undefined,
} );

export const StatusNotice = ( {
	intent = 'warning',
	onDismiss,
	children,
}: {
	intent?: 'info' | 'warning' | 'error';
	onDismiss?: () => void;
	children: React.ReactNode;
} ) => (
	<Notice.Root intent={ intent }>
		<Notice.Description>{ children }</Notice.Description>
		{ onDismiss && <Notice.CloseIconButton onClick={ onDismiss } /> }
	</Notice.Root>
);

export const useDuplicatePaymentMethodNotice = (
	paymentMethod: string
): React.ReactNode => {
	const { duplicates, dismissedNotices, onDismiss } = useContext(
		DuplicateNoticesContext
	);
	const gateways = duplicates[ paymentMethod ];
	const { isDismissed, handleDismiss } = useDuplicateNotice(
		paymentMethod,
		gateways ?? [],
		dismissedNotices,
		onDismiss
	);

	if ( ! gateways || isDismissed ) {
		return null;
	}

	return (
		<StatusNotice onDismiss={ handleDismiss }>
			{ getDuplicateNoticeMessage( ( href ) => (
				<Link href={ href } />
			) ) }
		</StatusNotice>
	);
};

export type RowSubItem = {
	label: string;
	badges?: React.ReactNode;
	description: React.ReactNode;
	icon: React.ComponentType;
	fees?: React.ReactNode;
};

type PaymentMethodRowProps = {
	id: string;
	toggleLabel?: string;
	checked: boolean;
	disabled?: boolean;
	onChange: ( checked: boolean ) => void;
	items: [ RowSubItem, ...RowSubItem[] ];
	compactDescription?: boolean;
	action?: React.ReactNode;
	notices?: React.ReactNode;
	testId?: string;
};

export const PaymentMethodRow = ( {
	id,
	toggleLabel,
	checked,
	disabled = false,
	onChange,
	items,
	compactDescription = false,
	action,
	notices,
	testId,
}: PaymentMethodRowProps ) => (
	<li id={ id } className="wcpay-settings-screen__payment-method-row">
		<div className="wcpay-settings-screen__payment-method-grid">
			<div className="wcpay-settings-screen__payment-method-toggle">
				<Switch
					aria-label={ toggleLabel ?? items[ 0 ].label }
					checked={ checked }
					disabled={ disabled }
					onCheckedChange={ ( isChecked ) => onChange( isChecked ) }
					data-testid={ testId }
				/>
			</div>
			<Stack
				direction="column"
				gap="md"
				className="wcpay-settings-screen__payment-method-main"
			>
				{ items.map( ( subItem ) => {
					const Icon = subItem.icon;
					return (
						<div
							key={ subItem.label }
							className="wcpay-settings-screen__payment-method-item-grid"
						>
							<Stack
								direction="row"
								gap="sm"
								align="center"
								wrap="wrap"
								className="wcpay-settings-screen__payment-method-title"
							>
								<Text variant="body-md">{ subItem.label }</Text>
								{ subItem.badges }
							</Stack>
							{ subItem.fees && (
								<div className="wcpay-settings-screen__payment-method-fees">
									{ subItem.fees }
								</div>
							) }
							<Text
								variant={
									compactDescription ? 'body-sm' : 'body-md'
								}
								render={ <p /> }
								className="wcpay-settings-screen__payment-method-description wcpay-settings-screen__item-muted"
							>
								{ subItem.description }
							</Text>
							<div
								aria-hidden="true"
								className="wcpay-settings-screen__payment-method-icon"
							>
								<Icon />
							</div>
						</div>
					);
				} ) }
				{ action && (
					<div className="wcpay-settings-screen__payment-method-action">
						{ action }
					</div>
				) }
			</Stack>
		</div>
		{ notices && (
			<div className="wcpay-settings-screen__payment-method-notices">
				{ notices }
			</div>
		) }
	</li>
);
