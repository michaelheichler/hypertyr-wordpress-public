/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';

export const queueMessage = () =>
	__( 'Please wait while your check is in the queue.', 'hypertyr' );

export const waitingForCheck = ( test ) =>
	[ 'queued', 'processing' ].includes( test?.status );

const transportCodes = [
	'fetch_error',
	'invalid_json',
	'hypertyr_unreachable',
	'hypertyr_server_error',
	'hypertyr_intake_unavailable',
	'hypertyr_rate_limited',
];

export const uncertainResponse = ( error ) => {
	const status = error?.data?.status ?? error?.status;
	if ( error?.code && ! transportCodes.includes( error.code ) ) {
		return false;
	}
	return ! status || status === 408 || status === 429 || status >= 500;
};

// Only repeat reads because another submission could buy a second check.
export async function readBackCheck( error, read, found ) {
	if ( ! uncertainResponse( error ) ) {
		throw error;
	}
	let delay = 1000;
	let empty = false;
	for (;;) {
		try {
			const view = await read();
			if ( found( view ) ) {
				return view;
			}
			if ( empty ) {
				break;
			}
			empty = true;
		} catch ( failure ) {
			if ( ! uncertainResponse( failure ) ) {
				throw failure;
			}
		}
		await new Promise( ( resolve ) => window.setTimeout( resolve, delay ) );
		delay = Math.min( delay * 2, 30000 );
	}
	throw error;
}
