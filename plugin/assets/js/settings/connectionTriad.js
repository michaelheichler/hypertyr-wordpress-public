/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __, sprintf } from '@wordpress/i18n';
import { adminLocale, siteZone } from '../lib/boot';
import { platformDate } from '../lib/dates';

export const formatIsoOrEpoch = ( raw ) => {
	if ( ! raw ) {
		return '';
	}
	if ( typeof raw === 'number' ) {
		return platformDate( raw * 1000, adminLocale(), siteZone() );
	}
	const parsed = Date.parse( String( raw ) );
	if ( Number.isNaN( parsed ) ) {
		return '';
	}
	return platformDate( parsed, adminLocale(), siteZone() );
};

const formatDateOnlyEpoch = ( seconds ) =>
	seconds
		? platformDate( seconds * 1000, adminLocale(), siteZone(), {
				time: false,
		  } )
		: '';

const buildConfigurationLayer = ( method ) => {
	if ( method === 'oauth' ) {
		return {
			tone: 'ok',
			glyph: '●',
			label: __( 'hypertyr login (OAuth)', 'hypertyr' ),
		};
	}
	if ( method === 'key' ) {
		return {
			tone: 'ok',
			glyph: '●',
			label: __( 'Site key', 'hypertyr' ),
		};
	}
	return {
		tone: 'idle',
		glyph: '○',
		label: __( 'Local labels only', 'hypertyr' ),
		detail: __( 'No remote credentials stored.', 'hypertyr' ),
	};
};

const buildVerifiedLayer = ( state, connection ) => {
	const verifiedText =
		formatIsoOrEpoch( connection?.verifiedAt ) ||
		formatIsoOrEpoch( connection?.checkedAt );
	if ( state === 'connected' ) {
		return {
			tone: 'ok',
			glyph: '✓',
			label: __( 'Connected and verified', 'hypertyr' ),
			detail: verifiedText
				? sprintf(
						/* translators: Keep %s because it inserts the formatted date and time. */
						__( 'Verified on %s', 'hypertyr' ),
						verifiedText
				  )
				: null,
		};
	}
	if ( state === 'grace' ) {
		const until = formatDateOnlyEpoch( connection?.graceEndsAt );
		return {
			tone: 'warn',
			glyph: '!',
			label: __( 'Temporary outage (grace period)', 'hypertyr' ),
			detail: until
				? sprintf(
						/* translators: Keep %s because it inserts the formatted date. */
						__( 'Retrying until %s.', 'hypertyr' ),
						until
				  )
				: __( 'Automatic retries are active.', 'hypertyr' ),
		};
	}
	if ( state === 'revoked' || state === 'key_unreadable' ) {
		return {
			tone: 'error',
			glyph: '×',
			label: __( 'Connection rejected', 'hypertyr' ),
			detail: __(
				'Reconnect to resume Checks and Certificates.',
				'hypertyr'
			),
		};
	}
	if ( state === 'expired' ) {
		return {
			tone: 'error',
			glyph: '×',
			label: __( 'Connection paused', 'hypertyr' ),
			detail: __(
				'Grace period ended. Reconnect to resume Checks.',
				'hypertyr'
			),
		};
	}
	return {
		tone: 'idle',
		glyph: '○',
		label: __( 'Not connected', 'hypertyr' ),
	};
};

const buildLiveHealthLayer = ( serviceOnline, trustStatus ) => {
	if ( serviceOnline ) {
		return {
			tone: 'ok',
			glyph: '✓',
			label:
				trustStatus === 'verified_control'
					? __( 'Operational · DNS verified', 'hypertyr' )
					: __( 'Operational', 'hypertyr' ),
		};
	}
	return {
		tone: 'warn',
		glyph: '!',
		label: __( 'Unreachable', 'hypertyr' ),
	};
};

const buildHealthLayer = ( state, trustStatus, serviceOnline ) => {
	if ( typeof serviceOnline === 'boolean' ) {
		return buildLiveHealthLayer( serviceOnline, trustStatus );
	}
	if ( state === 'connected' ) {
		return {
			tone: 'ok',
			glyph: '✓',
			label:
				trustStatus === 'verified_control'
					? __( 'Ready · DNS verified', 'hypertyr' )
					: __( 'Ready', 'hypertyr' ),
		};
	}
	if ( state === 'grace' ) {
		return {
			tone: 'warn',
			glyph: '!',
			label: __( 'Service unreachable', 'hypertyr' ),
		};
	}
	if (
		state === 'revoked' ||
		state === 'key_unreadable' ||
		state === 'expired'
	) {
		return {
			tone: 'warn',
			glyph: '!',
			label: __( 'Checks paused', 'hypertyr' ),
		};
	}
	return {
		tone: 'idle',
		glyph: '○',
		label: __( 'Local mode', 'hypertyr' ),
	};
};

export const buildConnectionTriad = ( connection = {}, options = {} ) => {
	const state = connection?.state || 'disconnected';
	const method = connection?.method || '';
	const trustStatus = connection?.trust?.status || '';
	return {
		configuration: buildConfigurationLayer( method ),
		verified: buildVerifiedLayer( state, connection ),
		health: buildHealthLayer( state, trustStatus, options.serviceOnline ),
	};
};
