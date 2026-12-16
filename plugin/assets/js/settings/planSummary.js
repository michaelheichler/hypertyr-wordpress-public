/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';
import { reserves } from '../lib/rights';
import { canSignDeclaration, hasMark } from '../lib/services';

export const PROTECT_NAME = 'hypertyr PROTECT';

export const isBetaPhase = ( state ) => state?.connection?.betaPhase !== false;

export const hasExtendedCert = ( state ) =>
	state?.capabilities?.extended_cert === true;

export const wordpressPlanLabel = ( tier ) => {
	if ( tier === 'wordpress_premium' ) {
		return __( 'WordPress Premium', 'hypertyr' );
	}
	if ( tier === 'wordpress_plus' || tier === 'wordpress_standalone' ) {
		return __( 'WordPress Plus', 'hypertyr' );
	}
	return tier === 'wordpress_free' ? __( 'Free', 'hypertyr' ) : null;
};

export function planLabel( state ) {
	const connection = state?.connection ?? {};
	const tier = state?.tier ?? connection.quota?.subscription_level ?? '';
	if ( ! connection.usable || tier === 'free' || tier === 'local' ) {
		return __( 'Free', 'hypertyr' );
	}
	const wordpress = wordpressPlanLabel( tier );
	if ( wordpress ) {
		return wordpress;
	}
	if ( tier === 'beta' ) {
		return __( 'DETECT Beta', 'hypertyr' );
	}
	return __( 'DETECT Subscription', 'hypertyr' );
}

function protectRowState( state ) {
	const connection = state?.connection ?? {};
	const settings = state?.settings ?? {};
	const active =
		( state.capabilities?.protect && reserves( settings.ai_protection ) ) ||
		( state.capabilities?.download_protection &&
			[ 'blocked', 'credited' ].includes(
				settings.download_protection
			) ) ||
		( canSignDeclaration( connection ) &&
			settings.signed_c2pa_declaration );
	return active
		? { state: 'on', label: __( 'On', 'hypertyr' ) }
		: { state: 'off', label: __( 'Off', 'hypertyr' ) };
}

function markRowState( state ) {
	const connection = state?.connection ?? {};
	const settings = state?.settings ?? {};
	if ( ! hasMark( connection ) ) {
		return {
			state: 'not-included',
			label: __( 'Not included', 'hypertyr' ),
		};
	}
	if ( ! settings.signed_c2pa_declaration ) {
		return {
			state: 'unavailable',
			label: __( 'Unavailable right now', 'hypertyr' ),
		};
	}
	return settings.invisible_mark
		? { state: 'on', label: __( 'On', 'hypertyr' ) }
		: { state: 'off', label: __( 'Off', 'hypertyr' ) };
}

function certRowState( state ) {
	const caps = state?.capabilities ?? {};
	if ( ! caps.qr ) {
		return {
			state: 'not-included',
			label: __( 'Not included', 'hypertyr' ),
		};
	}
	if ( hasExtendedCert( state ) ) {
		return { state: 'included', label: __( 'All included', 'hypertyr' ) };
	}
	return { state: 'included', label: __( 'CERT Light', 'hypertyr' ) };
}

export function productCoverage( state ) {
	const declaration = state.capabilities?.download_protection
		? __( 'Download protection', 'hypertyr' )
		: 'hUp';
	return [
		{
			id: 'defaults',
			name: __( 'Labels', 'hypertyr' ),
			summary: __( 'EU AI Act Labels on this site', 'hypertyr' ),
			...{ state: 'on', label: __( 'On', 'hypertyr' ) },
		},
		{
			id: 'protect',
			name: PROTECT_NAME,
			summary: state.capabilities?.protect
				? __(
						'Signed declarations and AI training protection',
						'hypertyr'
				  )
				: declaration,
			...protectRowState( state ),
		},
		{
			id: 'mark',
			name: 'hypertyr MARK',
			summary: __(
				'Invisible watermark on downloaded images',
				'hypertyr'
			),
			...markRowState( state ),
		},
		{
			id: 'cert',
			name: 'hypertyr CERT',
			summary: __( 'Certificates and download QR codes', 'hypertyr' ),
			...certRowState( state ),
		},
	].filter( ( row ) => row.state !== 'not-included' );
}
