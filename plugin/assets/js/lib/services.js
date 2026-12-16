/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';

export const LOCKED = [ 'local', 'paused', 'reconnect' ];

const BY_STATE = {
	connected: 'ready',
	grace: 'unreachable',
	expired: 'paused',
	disconnected: 'local',
	revoked: 'reconnect',
	key_unreadable: 'reconnect',
};

// Because a state pushed by the connect form may lack the service field.
export const serviceOf = ( connection ) =>
	connection?.service ??
	BY_STATE[ connection?.state ] ??
	( connection?.usable ? 'ready' : 'local' );

export const isLocked = ( connection ) =>
	LOCKED.includes( serviceOf( connection ) );

export const hasPaidChecks = ( state ) =>
	state.capabilities?.tests === true &&
	! isLocked( state.connection ) &&
	! [ 'free', 'wordpress_free', 'local' ].includes( state.tier );

// Because D125 grants MARK only through the paid package, a missing flag means no MARK.
export const hasMark = ( connection ) =>
	!! connection?.usable && connection?.features?.watermark === true;

export const canSignDeclaration = ( connection ) =>
	( connection?.state === 'disconnected' &&
		connection?.declarationsAvailable === true ) ||
	( !! connection?.usable && connection?.declarationsAvailable !== false );

export const FEATURES = {
	inspection: {
		name: __( 'Origin inspection', 'hypertyr' ),
		does: __(
			'Local inspection reads existing origin information before a Human Declaration is published.',
			'hypertyr'
		),
	},
	watermark: {
		name: __( 'Invisible Watermark and signed C2PA', 'hypertyr' ),
		does: __(
			'The service adds an invisible watermark and a signed declaration to downloaded copies.',
			'hypertyr'
		),
	},
	checks: {
		name: __( 'DETECT by hypertyr', 'hypertyr' ),
		does: __(
			'DETECT checks whether AI was used to create or edit an image.',
			'hypertyr'
		),
	},
	certificates: {
		name: __( 'CERT by hypertyr', 'hypertyr' ),
		does: __(
			'CERT by hypertyr signs every Result as a Certificate and adds a QR code to downloads.',
			'hypertyr'
		),
	},
};

export const stateLine = ( service ) =>
	( {
		unreachable: __(
			'The plugin cannot reach hypertyr and retries on its own.',
			'hypertyr'
		),
		paused: __(
			'These features pause until hypertyr confirms the connection.',
			'hypertyr'
		),
		reconnect: __( 'The site key no longer works.', 'hypertyr' ),
	} )[ service ] ?? '';
