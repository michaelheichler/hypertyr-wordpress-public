/* SPDX-License-Identifier: GPL-2.0-or-later */
export const QUOTA_MODE = {
	limited: 'limited',
	unlimited: 'unlimited',
	contact: 'contact',
};

export const quotaInfo = ( quota = {} ) => {
	const used = Math.max( 0, Number( quota?.used ?? 0 ) );
	if ( quota?.contact_sales === true ) {
		return { mode: QUOTA_MODE.contact, used, remaining: 0 };
	}
	if (
		quota?.unlimited === true ||
		quota?.limit === null ||
		quota?.remaining === null
	) {
		return { mode: QUOTA_MODE.unlimited, used, remaining: Infinity };
	}
	const limit = Math.max( 0, Number( quota?.limit ?? 0 ) );
	return {
		mode: QUOTA_MODE.limited,
		used,
		limit,
		remaining: Math.max(
			0,
			Number( quota?.remaining ?? Math.max( 0, limit - used ) )
		),
	};
};

export const isLimited = ( info ) => info.mode === QUOTA_MODE.limited;

export const bulkTestPlan = ( quota, count ) => {
	const info = quotaInfo( quota );
	const allowed = Math.min( count, Math.floor( info.remaining ) );
	return { info, allowed, capped: allowed < count };
};
