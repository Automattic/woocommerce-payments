/**
 * External dependencies
 */
import React, { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import interpolateComponents from '@automattic/interpolate-components';
import { CardDivider, ExternalLink, Flex } from '@wordpress/components';

/**
 * Internal dependencies
 */
import { CardBody } from 'wcpay/components/card';
import type * as AccountOverview from 'wcpay/types/account-overview';
import BalanceBlock from './balance-block';
import HelpOutlineIcon from 'gridicons/dist/help-outline';
import InlineNotice from '../inline-notice';
import InstantPayoutButton from 'wcpay/deposits/instant-payouts';
import { getUnavailableReason } from 'wcpay/deposits/instant-payouts/unavailable-reason';
import OverviewCard from 'wcpay/components/overview-card';
import SendMoneyIcon from 'assets/images/icons/send-money.svg?asset';
import {
	TotalBalanceTooltip,
	AvailableBalanceTooltip,
} from './balance-tooltip';
import { fundLabelStrings } from './strings';
import { ClickTooltip } from '../tooltip';
import { formatCurrency } from 'multi-currency/interface/functions';
import { useAllDepositsOverviews } from 'wcpay/data/deposits';
import { useSelectedCurrency } from 'wcpay/overview/hooks';
import { saveOption } from 'wcpay/data/settings/actions';
import './style.scss';

const useInstantDepositNoticeState = () => {
	const [ isDismissed, setIsDismissed ] = useState(
		wcpaySettings.isInstantDepositNoticeDismissed
	);

	const setInstantDepositNoticeDismissed = () => {
		setIsDismissed( true );
		wcpaySettings.isInstantDepositNoticeDismissed = true;
		saveOption( 'wcpay_instant_deposit_notice_dismissed', true );
	};

	return {
		isInstantDepositNoticeDismissed: isDismissed,
		handleDismissInstantDepositNotice: setInstantDepositNoticeDismissed,
	};
};

const BalancesLoadingState: React.FC = () => {
	const currencyCode = wcpaySettings.accountDefaultCurrency;
	return (
		<CardBody className="wcpay-account-balances__balances">
			<BalanceBlock
				id={ `wcpay-account-balances-${ currencyCode }-total` }
				title={ fundLabelStrings.total }
				amount={ 0 }
				currencyCode={ currencyCode }
				isLoading
			/>
			<BalanceBlock
				id={ `wcpay-account-balances-${ currencyCode }-available` }
				title={ fundLabelStrings.available }
				amount={ 0 }
				currencyCode={ currencyCode }
				isLoading
			/>
		</CardBody>
	);
};

/**
 * Says why the merchant, who could get instant payouts before, can get none now.
 */
const InstantPayoutUnavailableNotice: React.FC<
	Pick< AccountOverview.OverviewsResponse, 'overviews' >
> = ( { overviews: { account, currencies } } ) => {
	const { id, text, link } = getUnavailableReason(
		account,
		// Another currency than the selected one can have funds for it.
		currencies.filter( ( { instant } ) => ! instant?.amount )
	);
	const isProblem = id === 'paused' || id === 'unavailable';

	return (
		<>
			<CardDivider />
			<CardBody>
				<InlineNotice
					className="wcpay-account-balances__instant-deposit-unavailable"
					status={ isProblem ? 'warning' : 'info' }
					isDismissible={ false }
				>
					{ text }
					{ link && (
						<>
							{ ' ' }
							<ExternalLink href={ link.href }>
								{ link.label }
							</ExternalLink>
						</>
					) }
				</InlineNotice>
			</CardBody>
		</>
	);
};

/**
 * Renders account balances for the selected currency.
 */
const AccountBalances: React.FC = () => {
	const { overviews, isLoading } = useAllDepositsOverviews();
	const { selectedCurrency } = useSelectedCurrency();

	const {
		isInstantDepositNoticeDismissed,
		handleDismissInstantDepositNotice,
	} = useInstantDepositNoticeState();

	if ( ! isLoading && overviews.currencies.length === 0 ) {
		return null;
	}

	if ( isLoading ) {
		return (
			<OverviewCard
				title={ __( 'Balance', 'woocommerce-payments' ) }
				className="wcpay-account-balances"
				isLoading
				LoadingState={ BalancesLoadingState }
			/>
		);
	}

	const { currencies, account } = overviews;

	const depositCurrencyOverviews = currencies.map(
		( overview: AccountOverview.Overview ) => ( {
			name: overview.currency,
			currencyCode: overview.currency,
			availableFunds: overview.available?.amount ?? 0,
			pendingFunds: overview.pending?.amount ?? 0,
			delayDays: account?.deposits_schedule.delay_days ?? 0,
			instantBalance: overview.instant,
		} )
	);

	const selectedOverview =
		depositCurrencyOverviews.find(
			( overview ) => overview.name === selectedCurrency
		) || depositCurrencyOverviews[ 0 ];

	const totalBalance =
		selectedOverview.availableFunds + selectedOverview.pendingFunds;

	return (
		<>
			<OverviewCard
				title={ __( 'Balance', 'woocommerce-payments' ) }
				className="wcpay-account-balances"
				isLoading={ false }
				LoadingState={ BalancesLoadingState }
			>
				<CardBody className="wcpay-account-balances__balances">
					<BalanceBlock
						id={ `wcpay-account-balances-${ selectedOverview.currencyCode }-total` }
						title={ fundLabelStrings.total }
						amount={ totalBalance }
						currencyCode={ selectedOverview.currencyCode }
						tooltip={
							<TotalBalanceTooltip balance={ totalBalance } />
						}
					/>
					<BalanceBlock
						id={ `wcpay-account-balances-${ selectedOverview.currencyCode }-available` }
						title={ fundLabelStrings.available }
						amount={ selectedOverview.availableFunds }
						currencyCode={ selectedOverview.currencyCode }
						tooltip={
							<AvailableBalanceTooltip
								balance={ selectedOverview.availableFunds }
							/>
						}
					/>
				</CardBody>
			</OverviewCard>
			{ selectedOverview.instantBalance &&
				selectedOverview.instantBalance.amount > 0 && (
					<Flex
						gap={ 0 }
						className="wcpay-account-balances__instant-deposit"
						direction="column"
						align="start"
					>
						{ ! isInstantDepositNoticeDismissed && (
							<InlineNotice
								className="wcpay-account-balances__instant-deposit-notice"
								icon={ <img src={ SendMoneyIcon } alt="" /> }
								isDismissible={ true }
								onRemove={ () =>
									handleDismissInstantDepositNotice()
								}
							>
								{ sprintf(
									__(
										/* translators: %$1$s: Available instant payout amount, %2$s: Instant payout fee percentage */
										'Get %1$s via instant payout. Funds are typically in your bank account within 30 mins. Fee: %2$s%%.',
										'woocommerce-payments'
									),
									formatCurrency(
										selectedOverview.instantBalance.amount,
										selectedOverview.instantBalance.currency
									),
									selectedOverview.instantBalance
										.fee_percentage
								) }
							</InlineNotice>
						) }

						<Flex justify="flex-start">
							<InstantPayoutButton
								instantBalance={
									selectedOverview.instantBalance
								}
							/>
							{ isInstantDepositNoticeDismissed && ( // Show the tooltip only when the notice is dismissed.
								<ClickTooltip
									buttonIcon={ <HelpOutlineIcon /> }
									buttonLabel={ __(
										'Learn more about instant payouts',
										'woocommerce-payments'
									) }
									content={
										/* 'With instant payout you can receive requested funds in your bank account within 30 mins for a 1.5% fee. Learn more' */

										interpolateComponents( {
											mixedString: sprintf(
												__(
													/* translators: %s: Instant payout fee percentage */
													'With {{strong}}instant payout{{/strong}} you can receive requested funds in your bank account within 30 mins for a %s%% fee. {{learnMoreLink}}Learn more{{/learnMoreLink}}',
													'woocommerce-payments'
												),
												selectedOverview.instantBalance
													.fee_percentage
											),
											components: {
												strong: <strong />,
												learnMoreLink: (
													// @ts-expect-error: children is provided when interpolating the component
													<ExternalLink
														href={
															'https://woocommerce.com/document/woopayments/payouts/instant-payouts/'
														}
													/>
												),
											},
										} )
									}
								/>
							) }
						</Flex>
					</Flex>
				) }
			{ wcpaySettings.instantDepositsPreviouslyEligible &&
				! selectedOverview.instantBalance?.amount && (
					<InstantPayoutUnavailableNotice overviews={ overviews } />
				) }
		</>
	);
};

export default AccountBalances;
