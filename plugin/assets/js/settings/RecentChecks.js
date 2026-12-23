/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';
import { Card, CardBody } from '@wordpress/components';
import { adminLocale, siteZone } from '../lib/boot';
import { platformDate } from '../lib/dates';
import { tierName } from '../lib/labels';
import { queueMessage, waitingForCheck } from '../lib/checkQueue';

export const resultChip = ( check ) => {
	if ( waitingForCheck( check ) ) {
		return {
			tone: 'pending',
			text:
				check.status === 'queued'
					? queueMessage()
					: __( 'Check running', 'hypertyr' ),
		};
	}
	if ( check.status === 'failed' ) {
		return { tone: 'failed', text: __( 'Check failed', 'hypertyr' ) };
	}
	return { tone: check.tier, text: tierName( check.tier ) };
};

function Thumbnail( { url } ) {
	return url ? (
		<img
			className="hypertyr-recent__thumb"
			src={ url }
			alt=""
			loading="lazy"
		/>
	) : (
		<span className="hypertyr-recent__thumb" aria-hidden="true" />
	);
}

function Row( { check } ) {
	const { tone, text } = resultChip( check );
	return (
		<li className="hypertyr-recent__row">
			<Thumbnail url={ check.thumbnail } />
			<a className="hypertyr-recent__title" href={ check.edit_url }>
				{ check.title || __( '(no title)', 'hypertyr' ) }
			</a>
			<span
				className={ `hypertyr-chip hypertyr-chip--verdict hypertyr-chip--is-${ tone }` }
				style={
					check.status === 'queued'
						? {
								whiteSpace: 'normal',
								lineHeight: 1.4,
								maxWidth: '24ch',
							}
						: undefined
				}
			>
				{ text }
			</span>
			<span className="hypertyr-recent__date hypertyr-muted">
				{ check.at
					? platformDate( check.at * 1000, adminLocale(), siteZone() )
					: '' }
			</span>
		</li>
	);
}

export default function RecentChecks( { overview } ) {
	const recent = overview?.recent ?? [];
	return (
		<Card
			className="hypertyr-card hypertyr-recent"
			aria-busy={ overview === null }
		>
			<CardBody>
				<h2 className="hypertyr-card__title">
					{ __( 'Recent Checks', 'hypertyr' ) }
				</h2>
				{ overview !== null && recent.length === 0 && (
					<p className="hypertyr-muted hypertyr-recent__empty">
						{ __(
							'No Check has run on this site yet.',
							'hypertyr'
						) }
					</p>
				) }
				{ recent.length > 0 && (
					<ul className="hypertyr-recent__list">
						{ recent.map( ( check ) => (
							<Row key={ check.id } check={ check } />
						) ) }
					</ul>
				) }
			</CardBody>
		</Card>
	);
}
