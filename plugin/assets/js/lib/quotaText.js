/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __, _n, sprintf } from '@wordpress/i18n';
import { QUOTA_MODE } from './quota';
import { boot } from './boot';

const CREDITS_PER_CHECK = 2;
export const checkCredits = ( checks ) => checks * CREDITS_PER_CHECK;

export const checkCost = () =>
	sprintf(
		/* translators:because word order varies, %d holds the price in credits */
		__( 'Each check costs %d credits.', 'hypertyr' ),
		CREDITS_PER_CHECK
	);

// Because the numbers must follow the language of the text around them.
export const quotaNumber = ( value ) =>
	new Intl.NumberFormat(
		(
			boot().locale ||
			document.documentElement.lang ||
			undefined
		)?.replace( '_', '-' ),
		{ maximumFractionDigits: 1 }
	).format( value );

export const quotaName = ( info ) =>
	info.mode === QUOTA_MODE.contact
		? __(
				'The Marketing Department of hypertyr assigns this Quota on request.',
				'hypertyr'
		  )
		: __( 'Unlimited (Admin)', 'hypertyr' );

export const creditsLeft = ( checks ) => {
	const credits = checkCredits( checks );
	return sprintf(
		/* translators:because plural forms vary, %s holds available credits */
		_n( '%s credit remains.', '%s credits remain.', credits, 'hypertyr' ),
		quotaNumber( credits )
	);
};

export const usageText = ( info ) => {
	const used = checkCredits( info.used );
	return sprintf(
		/* translators:because plural forms vary, %s holds credits used */
		_n(
			'%s credit used this period',
			'%s credits used this period',
			used,
			'hypertyr'
		),
		quotaNumber( used )
	);
};

export const quotaSentence = ( info ) => {
	if ( info.mode === QUOTA_MODE.limited ) {
		return `${ checkCost() } ${ creditsLeft( info.remaining ) }`;
	}
	if ( info.mode === QUOTA_MODE.contact ) {
		return quotaName( info );
	}
	const used = checkCredits( info.used );
	return sprintf(
		/* translators:because plural forms vary, %s holds credits used */
		_n(
			'This unlimited admin account has used %s credit this month.',
			'This unlimited admin account has used %s credits this month.',
			used,
			'hypertyr'
		),
		quotaNumber( used )
	);
};

export const quotaSummary = ( info ) =>
	info.mode === QUOTA_MODE.contact
		? quotaName( info )
		: `${ quotaName( info ) } · ${ usageText( info ) }`;
