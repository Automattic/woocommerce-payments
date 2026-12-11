/**
 * External dependencies
 */
import React from 'react';
import clsx from 'clsx';

/**
 * Internal dependencies
 */
import { Skeleton } from './skeleton';

interface CardSkeletonProps {
	isHidden?: boolean;
	isStatic?: boolean;
	onTransitionEnd?: () => void;
	rowCount?: number;
}

interface SkeletonLayoutProps {
	isStatic: boolean;
}

const SingleRowSkeleton = ( { isStatic }: SkeletonLayoutProps ) => (
	<div className="wcpay-skeleton-row">
		<Skeleton
			width="50%"
			height="3rem"
			borderRadius="4px"
			isStatic={ isStatic }
		/>
		<Skeleton
			width="25%"
			height="3rem"
			borderRadius="4px"
			isStatic={ isStatic }
		/>
		<Skeleton
			width="25%"
			height="3rem"
			borderRadius="4px"
			isStatic={ isStatic }
		/>
	</div>
);

const TwoRowSkeleton = ( { isStatic }: SkeletonLayoutProps ) => (
	<>
		<Skeleton height="3.5rem" borderRadius="4px" isStatic={ isStatic } />
		<div className="wcpay-skeleton-row">
			<Skeleton
				height="3.5rem"
				borderRadius="4px"
				isStatic={ isStatic }
			/>
			<Skeleton
				height="3.5rem"
				borderRadius="4px"
				isStatic={ isStatic }
			/>
		</div>
	</>
);

const ThreeRowSkeleton = ( { isStatic }: SkeletonLayoutProps ) => (
	<>
		<Skeleton
			className="wcpay-skeleton-row"
			height="3.5rem"
			borderRadius="4px"
			isStatic={ isStatic }
		/>
		<Skeleton
			className="wcpay-skeleton-row"
			height="3.5rem"
			borderRadius="4px"
			isStatic={ isStatic }
		/>
		<Skeleton
			className="wcpay-skeleton-row"
			height="3.5rem"
			borderRadius="4px"
			isStatic={ isStatic }
		/>
	</>
);

const skeletonByRowCount: Record< number, React.FC< SkeletonLayoutProps > > = {
	1: SingleRowSkeleton,
	2: TwoRowSkeleton,
	3: ThreeRowSkeleton,
};

export const CardSkeleton = ( {
	isHidden = false,
	isStatic = false,
	onTransitionEnd,
	rowCount = 2,
}: CardSkeletonProps ): JSX.Element => {
	const SkeletonLayout = skeletonByRowCount[ rowCount ] || TwoRowSkeleton;

	return (
		<div
			className={ clsx( 'wcpay-payment-element-skeleton', {
				'is-hidden': isHidden,
				'is-static': isStatic,
			} ) }
			aria-hidden={ isHidden }
			onTransitionEnd={ onTransitionEnd }
		>
			<SkeletonLayout isStatic={ isStatic } />
		</div>
	);
};
