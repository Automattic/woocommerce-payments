/**
 * External dependencies
 */
import React, { useContext } from 'react';
import NoticeOutlineIcon from 'gridicons/dist/notice-outline';

/**
 * Internal dependencies
 */
import InlineNotice from 'wcpay/components/inline-notice';
import { TipIcon } from 'wcpay/icons';
import RuleCardInfoNoticesContext from './rule-card-notice-context';

const supportedTypes = [ 'error', 'warning', 'info' ] as const;

type NoticeType = ( typeof supportedTypes )[ number ];

interface FraudProtectionRuleCardNoticeProps {
	type: NoticeType;
}

const FraudProtectionRuleCardNotice: React.FC<
	React.PropsWithChildren< FraudProtectionRuleCardNoticeProps >
> = ( { type, children } ) => {
	const showWarningsAsInfo = useContext( RuleCardInfoNoticesContext );
	if ( ! supportedTypes.includes( type ) ) {
		return null;
	}

	const isConvertedWarning = showWarningsAsInfo && type === 'warning';
	const status = isConvertedWarning ? 'info' : type;
	let icon: React.ReactNode | boolean = <NoticeOutlineIcon />;
	if ( isConvertedWarning ) {
		icon = true;
	} else if ( type === 'info' ) {
		icon = <TipIcon />;
	}

	return (
		<InlineNotice
			status={ status }
			icon={ icon }
			children={ children }
			isDismissible={ false }
		/>
	);
};

export default FraudProtectionRuleCardNotice;
