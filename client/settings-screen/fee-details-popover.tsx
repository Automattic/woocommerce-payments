/**
 * External dependencies
 */
import React, { Suspense, useRef } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { info } from '@wordpress/icons';
import { IconButton, Link, Popover, Spinner, Stack, Text } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import ErrorBoundary from 'wcpay/components/error-boundary';
import {
	formatFeeDocsLink,
	formatMethodFeesDescription,
	getMethodFeeDetails,
} from 'wcpay/utils/account-fees';
import type { AdditionalMethodFee } from 'wcpay/utils/account-fees';
import type { PaymentMethodFeesProps } from '../settings/payment-methods-list/payment-method-fees-context';
import { LazyFeeDetailsTable } from './lazy-fee-details-table';

/** The additional fees as plain text, for when the table's code fails to load. */
const FeeList = ( { fees }: { fees: AdditionalMethodFee[] } ) => (
	<>
		{ fees.map( ( { id, label, fee } ) => (
			<Text key={ id } variant="body-md" render={ <p /> }>
				{ sprintf(
					/* translators: %1$s: name of a fee, %2$s: the fee, for example "1.5%" */
					__( '%1$s: %2$s', 'woocommerce-payments' ),
					label,
					fee
				) }
			</Text>
		) ) }
	</>
);

/**
 * A payment method's base fee, with an info button that opens the full fee breakdown.
 *
 * The breakdown is in a popover rather than a tooltip so that keyboard and touch users can open
 * it and reach its link.
 */
const FeeDetailsPopover = ( { fees, methodLabel }: PaymentMethodFeesProps ) => {
	const details = getMethodFeeDetails( fees );
	const popupRef = useRef< HTMLDivElement >( null );

	return (
		<Stack direction="row" align="center" gap="xs">
			<Text
				variant="body-md"
				className="wcpay-settings-screen__item-muted"
			>
				{ formatMethodFeesDescription( fees ) }
			</Text>
			<Popover.Root>
				<Popover.Trigger
					render={
						<IconButton
							icon={ info }
							label={ sprintf(
								/* translators: %s: payment method name, for example "Card" */
								__(
									'Fee details for %s',
									'woocommerce-payments'
								),
								methodLabel
							) }
							variant="minimal"
							size="compact"
							tone="neutral"
						/>
					}
				/>
				{ /* Focus the popup, not its first link, so a screen reader starts from the title
				     instead of skipping the fees above "Learn more". */ }
				<Popover.Popup
					ref={ popupRef }
					initialFocus={ popupRef }
					className="wcpay-settings-screen__fee-details"
				>
					<Stack direction="column" gap="md">
						<Popover.Title>
							{ sprintf(
								/* translators: %s: payment method name, for example "Card" */
								__( '%s fees', 'woocommerce-payments' ),
								methodLabel
							) }
						</Popover.Title>
						<Popover.Description>
							{ sprintf(
								/* translators: %s: a fee, for example "2.9% + $0.30" */
								__(
									'Base fee: %s per transaction',
									'woocommerce-payments'
								),
								details.baseFee
							) }
						</Popover.Description>
						{ details.additionalFees.length > 0 && (
							<Stack direction="column" gap="xs">
								<Text
									variant="heading-md"
									// eslint-disable-next-line jsx-a11y/heading-has-content -- `Text` renders its children in the heading.
									render={ <h3 /> }
								>
									{ __(
										'Additional fees that may apply',
										'woocommerce-payments'
									) }
								</Text>
								<ErrorBoundary
									fallback={
										<FeeList
											fees={ details.additionalFees }
										/>
									}
								>
									<Suspense fallback={ <Spinner /> }>
										<LazyFeeDetailsTable
											fees={ details.additionalFees }
										/>
									</Suspense>
								</ErrorBoundary>
							</Stack>
						) }
						<Text variant="body-sm" render={ <p /> }>
							{ formatFeeDocsLink(
								details,
								<Link href={ details.docsUrl } openInNewTab />
							) }
						</Text>
					</Stack>
				</Popover.Popup>
			</Popover.Root>
		</Stack>
	);
};

export default FeeDetailsPopover;
