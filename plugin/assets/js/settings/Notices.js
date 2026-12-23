/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Notice } from '@wordpress/components';

const OUTCOMES = {
	connected: [
		'success',
		__( 'This site is now connected to hypertyr.', 'hypertyr' ),
	],
	oauth_state: [
		'error',
		__(
			'The connection request expired or came from another session, so the connection has to start again.',
			'hypertyr'
		),
	],
	invalid_grant: [
		'error',
		__(
			'The hypertyr service rejected the approval code, so the connection has to start again.',
			'hypertyr'
		),
	],
	access_denied: [
		'warning',
		__(
			'The connection request was cancelled before approval. A new attempt can be started at any time.',
			'hypertyr'
		),
	],
	blocked_request: [
		'error',
		__(
			'WordPress blocks connections from this site to hypertyr. The HTTP settings in wp-config.php need to allow app.hypertyr.de.',
			'hypertyr'
		),
	],
	plan_required: [
		'error',
		__(
			'This account has no subscription or beta access. Labels work without signing in.',
			'hypertyr'
		),
	],
	unconfirmed: [
		'warning',
		__(
			'The plugin cannot reach hypertyr and retries on its own.',
			'hypertyr'
		),
	],
	unreachable: [
		'error',
		__(
			'The hypertyr service is unreachable right now. A new attempt is possible in a moment.',
			'hypertyr'
		),
	],
};

export function OutcomeNotice() {
	const outcome = new URLSearchParams( window.location.search ).get(
		'hypertyr_notice'
	);
	const [ visible, setVisible ] = useState( !! outcome );
	if ( ! visible || ! outcome ) {
		return null;
	}
	const [ status, message ] = Object.hasOwn( OUTCOMES, outcome )
		? OUTCOMES[ outcome ]
		: [
				'error',
				__(
					'The connection did not complete and has to start again.',
					'hypertyr'
				),
			];
	return (
		<Notice
			status={ status }
			onRemove={ () => setVisible( false ) }
			className="hypertyr-outcome"
		>
			{ message }
		</Notice>
	);
}

export function LockedNotice( { state, actions = [] } ) {
	const messages = {
		revoked: __(
			'hypertyr rejected the site key. Reconnect this site.',
			'hypertyr'
		),
		key_unreadable: __(
			'WordPress could not verify the saved connection. Reconnect this site to hypertyr.',
			'hypertyr'
		),
		expired: __(
			'Verifying the connection failed for more than 7 days, so the plugin locked new Labels and Checks. A verified connection unlocks it.',
			'hypertyr'
		),
	};
	const message = messages[ state ];
	return (
		<Notice status="error" isDismissible={ false } actions={ actions }>
			{ message }
		</Notice>
	);
}

export function ExposedNotice( { health } ) {
	if ( health?.state !== 'exposed' ) {
		return null;
	}
	const message =
		health.server === 'nginx'
			? __(
					'The web server serves the private folder with the originals. nginx needs this rule in the server block:',
					'hypertyr'
				)
			: __(
					'The web server serves the private folder with the originals and ignores the protection file .htaccess in it. The hosting settings need to allow .htaccess files. Where the host delivers files through nginx, this rule belongs in the server block:',
					'hypertyr'
				);
	return (
		<Notice
			status="error"
			isDismissible={ false }
			className="hypertyr-exposed"
		>
			<p>{ message }</p>
			<pre className="hypertyr-snippet">{ health.snippet }</pre>
		</Notice>
	);
}
