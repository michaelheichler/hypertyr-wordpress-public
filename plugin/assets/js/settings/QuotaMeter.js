/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __, _n, sprintf } from '@wordpress/i18n';
import { adminLocale, siteZone } from '../lib/boot';
import { platformDate } from '../lib/dates';
import { isLimited, quotaInfo } from '../lib/quota';
import { checkCredits, quotaNumber, quotaSummary } from '../lib/quotaText';

const longDate = ( value ) =>
	value
		? platformDate( value, adminLocale(), siteZone(), { time: false } )
		: '';

function Renewal( { quota } ) {
	return quota.period_end ? (
		<p className="hypertyr-muted">
			{ sprintf(
				/* translators:because word order varies, %s holds a date */
				__( 'The Quota renews on %s.', 'hypertyr' ),
				longDate( quota.period_end )
			) }
		</p>
	) : null;
}

function OpenQuota( { quota, info } ) {
	return (
		<div className="hypertyr-quota">
			<p className="hypertyr-quota__figure">
				<span className="hypertyr-quota__unit">
					{ quotaSummary( info ) }
				</span>
			</p>
			<Renewal quota={ quota } />
		</div>
	);
}

export default function QuotaMeter( { quota } ) {
	const info = quotaInfo( quota );
	if ( ! isLimited( info ) ) {
		return <OpenQuota quota={ quota } info={ info } />;
	}
	const limit = checkCredits( info.limit );
	const remaining = checkCredits( info.remaining );
	const share = limit
		? Math.max(
				0,
				Math.min( 100, ( ( limit - remaining ) / limit ) * 100 )
		  )
		: 0;
	return (
		<div className="hypertyr-quota">
			<p className="hypertyr-quota__figure">
				<span className="hypertyr-quota__number">
					{ quotaNumber( remaining ) }
				</span>{ ' ' }
				<span className="hypertyr-quota__unit">
					{ sprintf(
						/* translators:because word order varies, %s holds the Quota limit */
						_n(
							'of %s credit left',
							'of %s credits left',
							limit,
							'hypertyr'
						),
						quotaNumber( limit )
					) }
				</span>
			</p>
			<div
				className="hypertyr-quota__bar"
				role="meter"
				aria-valuemin={ 0 }
				aria-valuemax={ limit }
				aria-valuenow={ limit - remaining }
				aria-label={ __( 'Credits used', 'hypertyr' ) }
			>
				<span style={ { width: `${ share }%` } } />
			</div>
			<Renewal quota={ quota } />
		</div>
	);
}
