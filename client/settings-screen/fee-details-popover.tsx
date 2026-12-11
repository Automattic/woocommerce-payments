/**
 * External dependencies
 */
import React, { cloneElement, useRef } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { info } from '@wordpress/icons';
import {
	IconButton,
	Link,
	Popover,
	Stack,
	Text,
	VisuallyHidden,
} from '@wordpress/ui';

/**
 * Internal dependencies
 */
import {
	formatEffectiveMethodFeesDescription,
	formatFeeDocsLink,
	getMethodFeeDetails,
} from 'wcpay/utils/account-fees';
import type { PaymentMethodFeesProps } from '../settings/payment-methods-list/payment-method-fees-context';

// `IconButton` colours icons through `currentColor`, which `@wordpress/icons` adds only from 15.0.
// This screen bundles 10.x, so set it on the icon here.
const infoIcon = cloneElement( info, { fill: 'currentColor' } );

/** A fee's name and amount, as a row of a description list. */
const FeeRow = ( { label, fee }: { label: string; fee: string } ) => (
	<Stack
		render={ <div /> }
		direction="row"
		justify="space-between"
		align="baseline"
		gap="md"
		className="wcpay-settings-screen__fee-row"
	>
		<Text variant="heading-md" render={ <dt /> }>
			{ label }
		</Text>
		<Text
			variant="body-md"
			render={ <dd /> }
			className="wcpay-settings-screen__item-muted"
		>
			{ fee }
		</Text>
	</Stack>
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
	const baseFeeRef = useRef< HTMLDListElement >( null );

	return (
		<Stack direction="row" align="center" gap="xs">
			{ /* The info button's colour at rest. `IconButton` has no muted tone to match the
			     design's grey for both (G10 in #12654). */ }
			<Text variant="body-md">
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
				{ /* Focus the base fee, not the first link, so a screen reader starts from the top
				     instead of skipping the fees above "Learn more". The title is visually hidden and
				     the popup shows no focus outline, so neither can take focus instead. */ }
				<Popover.Popup
					initialFocus={ baseFeeRef }
					className="wcpay-settings-screen__fee-details"
				>
					<Stack
						direction="column"
						gap="md"
						className="wcpay-settings-screen__fee-details-content"
					>
						<VisuallyHidden render={ <Popover.Title /> }>
							{ sprintf(
								/* translators: %s: payment method name, for example "Card" */
								__( '%s fees', 'woocommerce-payments' ),
								methodLabel
							) }
						</VisuallyHidden>
						<dl
							ref={ baseFeeRef }
							tabIndex={ -1 }
							className="wcpay-settings-screen__fee-list wcpay-settings-screen__fee-list--base"
						>
							<FeeRow
								label={ __(
									'Base fee',
									'woocommerce-payments'
								) }
								fee={ details.baseFee }
							/>
						</dl>
						{ details.additionalFees.length > 0 && (
							<Stack direction="column" gap="xs">
								<Text
									variant="heading-sm"
									// eslint-disable-next-line jsx-a11y/heading-has-content -- `Text` renders its children in the heading.
									render={ <h3 /> }
									className="wcpay-settings-screen__item-muted"
								>
									{ __(
										'Additional fees that may apply',
										'woocommerce-payments'
									) }
								</Text>
								<dl className="wcpay-settings-screen__fee-list">
									{ details.additionalFees.map(
										( { id, label, fee } ) => (
											<FeeRow
												key={ id }
												label={ label }
												fee={ fee }
											/>
										)
									) }
								</dl>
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
