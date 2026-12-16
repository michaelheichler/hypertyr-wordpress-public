/* SPDX-License-Identifier: GPL-2.0-or-later */
import { _n, sprintf } from '@wordpress/i18n';
import { creditsLeft } from '../lib/quotaText';

export const ledeText = ( open, checking ) =>
	open > 0
		? sprintf(
				/* translators:because word order varies, %d holds the number of images */
				_n(
					'%d image needs a Label.',
					'%d images need a Label.',
					open,
					'hypertyr'
				),
				open
		  )
		: sprintf(
				/* translators:because word order varies, %d holds the number of images */
				_n(
					'DETECT by hypertyr checks %d image.',
					'DETECT by hypertyr checks %d images.',
					checking,
					'hypertyr'
				),
				checking
		  );

// Because short images get their card back while Quota remains.
export function ShortfallLine( { counts, checks } ) {
	const quotaLeft =
		!! checks?.offered &&
		( checks.remaining === null || checks.remaining >= 1 );
	if ( ! counts?.shortfall || quotaLeft ) {
		return null;
	}
	const all = counts.checks + counts.shortfall;
	return (
		<p className="hypertyr-wizard__shortfall">
			{ sprintf(
				/* translators:because order varies, %1$d checked, %2$d all images */
				_n(
					'The Quota covers %1$d of %2$d image. The rest get a Chosen Label.',
					'The Quota covers %1$d of %2$d images. The rest get a Chosen Label.',
					all,
					'hypertyr'
				),
				counts.checks,
				all
			) }
		</p>
	);
}

export function ChecksLeftLine( { plan } ) {
	if ( plan.remaining === null || plan.wanted <= plan.granted.size ) {
		return null;
	}
	return (
		<p className="hypertyr-wizard__shortfall" role="status">
			{ creditsLeft( plan.remaining ) }
		</p>
	);
}
