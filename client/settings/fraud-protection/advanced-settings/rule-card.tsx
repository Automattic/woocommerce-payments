/**
 * External dependencies
 */
import React from 'react';
import { ExternalLink } from '@wordpress/components';

/**
 * Internal dependencies
 */
import { Card } from 'wcpay/components/card';
import './rule-card.scss';
import CardBody from '../../card-body';
import type { LinkRenderer } from './rule-data';

export const renderClassicLink: LinkRenderer = ( href, external ) =>
	external ? (
		// @ts-expect-error: children is provided when interpolating the component
		<ExternalLink href={ href } />
	) : (
		// eslint-disable-next-line jsx-a11y/anchor-has-content
		<a href={ href } />
	);

interface FraudProtectionRuleCardProps {
	title: string;
	id: string;
}

const FraudProtectionRuleCard: React.FC<
	React.PropsWithChildren< FraudProtectionRuleCardProps >
> = ( { title, children, id } ) => {
	return (
		<Card id={ id } className="fraud-protection-rule-card">
			<CardBody className="wcpay-card-body">
				<h4>{ title }</h4>
				{ children }
			</CardBody>
		</Card>
	);
};

export default FraudProtectionRuleCard;
