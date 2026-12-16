/* SPDX-License-Identifier: GPL-2.0-or-later */
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import { boot } from '../lib/boot';

const parse = ( text ) => {
	try {
		return JSON.parse( text );
	} catch {
		return null;
	}
};

const mediaUrl = ( sessionId ) => {
	const url = new window.URL( boot().urls.media, window.location.href );
	url.searchParams.set( 'hypertyr_wizard', sessionId );
	return url.toString();
};

// Because fetch reports no upload progress, the core media route gets an XHR.
export default function uploadFile( file, sessionId, onProgress ) {
	return new Promise( ( resolve, reject ) => {
		const request = new window.XMLHttpRequest();
		request.open( 'POST', mediaUrl( sessionId ) );
		request.setRequestHeader(
			'X-WP-Nonce',
			apiFetch.nonceMiddleware?.nonce ?? ''
		);
		request.upload.addEventListener( 'progress', ( event ) => {
			if ( event.lengthComputable ) {
				onProgress( event.loaded / event.total );
			}
		} );
		request.addEventListener( 'load', () => {
			const body = parse( request.responseText );
			if ( request.status >= 200 && request.status < 300 && body?.id ) {
				resolve( body );
				return;
			}
			reject(
				new Error( body?.message || __( 'Upload failed', 'hypertyr' ) )
			);
		} );
		request.addEventListener( 'error', () =>
			reject( new Error( __( 'Upload failed', 'hypertyr' ) ) )
		);
		const body = new window.FormData();
		body.append( 'file', file, file.name );
		request.send( body );
	} );
}
