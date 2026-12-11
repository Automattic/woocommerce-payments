/**
 * External dependencies
 */
import React, { Suspense, cloneElement, useRef } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { info } from '@wordpress/icons';
import { IconButton, Link, Popover, Stack, Text } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import ErrorBoundary from 'wcpay/components/error-boundary';
import {
	formatEffectiveMethodFeesDescription,
	formatFeeDocsLink,
	getMethodFeeDetails,
} from 'wcpay/utils/account-fees';
import type { AdditionalMethodFee } from 'wcpay/utils/account-fees';
import type { PaymentMethodFeesProps } from '../settings/payment-methods-list/payment-method-fees-context';
import { LazyFeeDetailsTable } from './lazy-fee-details-table';

// `IconButton` colours icons through `currentColor`, which `@wordpress/icons` adds only from 15.0.
// This screen bundles 10.x, so set it on the icon here.
const infoIcon = cloneElement( info, { fill: 'currentColor' } );

/** The additional fees as plain text, while the table's code loads or if it fails to load. */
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
 * A payment method's base fee, with an info button that opens the full fee breakdown. The fee text
 * and the popover use the same base fee, so they always agree.
 *
 * The breakdown is in a popover rather than a tooltip so that keyboard and touch users can open
 * it and reach its link.
 */
const FeeDetailsPopover = ( { fees, methodLabel }: PaymentMethodFeesProps ) => {
	const details = getMethodFeeDetails( fees );
	const titleRef = useRef< HTMLHeadingElement >( null );
	const feeList = <FeeList fees={ details.additionalFees } />;

	return (
		<Stack direction="row" align="center" gap="xs">
			<Text
				variant="body-md"
				className="wcpay-settings-screen__item-muted"
			>
				{ formatEffectiveMethodFeesDescription( fees ) }
			</Text>
			<Popover.Root>
				<Popover.Trigger
					render={
						<IconButton
							icon={ infoIcon }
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
				{ /* Focus the title, not the first link, so a screen reader starts from the top
				     instead of skipping the fees above "Learn more". The popup itself shows no
				     focus outline, so it cannot take focus instead. */ }
				<Popover.Popup
					initialFocus={ titleRef }
					className="wcpay-settings-screen__fee-details"
				>
					<Stack
						direction="column"
						gap="md"
						className="wcpay-settings-screen__fee-details-content"
					>
						<Popover.Title ref={ titleRef } tabIndex={ -1 }>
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
								<ErrorBoundary fallback={ feeList }>
									<Suspense fallback={ feeList }>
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
