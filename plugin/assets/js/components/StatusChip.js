/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __, sprintf } from '@wordpress/i18n';

import { adminLocale, siteZone } from '../lib/boot';
import { platformDate } from '../lib/dates';

const dateOf = ( seconds ) =>
	platformDate( seconds * 1000, adminLocale(), siteZone(), { time: false } );

export const connectionCopy = ( connection ) => {
	switch ( connection.state ) {
		case 'connected':
			return { tone: 'ok', text: __( 'Connected', 'hypertyr' ) };
		case 'grace':
			return {
				tone: 'warn',
				text: sprintf(
					/* translators:because word order varies, %s holds a date */
					__(
						'Retrying the connection to hypertyr until %s',
						'hypertyr'
					),
					dateOf( connection.graceEndsAt )
				),
			};
		case 'revoked':
			return { tone: 'error', text: __( 'Key revoked', 'hypertyr' ) };
		case 'key_unreadable':
			return {
				tone: 'error',
				text: __( 'Reconnect required', 'hypertyr' ),
			};
		case 'expired':
			return {
				tone: 'error',
				text: __( 'Services paused', 'hypertyr' ),
			};
		default:
			return {
				tone: 'idle',
				text: __( 'Labels without an Account', 'hypertyr' ),
			};
	}
};

export default function StatusChip( { connection } ) {
	const { tone, text } = connectionCopy( connection );
	return (
		<span className={ `hypertyr-status hypertyr-status--${ tone }` }>
			<span className="hypertyr-status__dot" aria-hidden="true" />
			{ text }
		</span>
	);
}
