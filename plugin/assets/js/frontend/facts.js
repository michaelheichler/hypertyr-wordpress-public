/* SPDX-License-Identifier: GPL-2.0-or-later */
import { config } from './dom';

const cache = new Map();

const factsUrl = ( rest, id, version, factsVersion ) => {
	const params = [
		version && `hv=${ encodeURIComponent( version ) }`,
		factsVersion && `fv=${ encodeURIComponent( factsVersion ) }`,
	].filter( Boolean );
	const query = params.length
		? `${ rest.includes( '?' ) ? '&' : '?' }${ params.join( '&' ) }`
		: '';
	return rest + id + query;
};

const expiresAt = ( response ) => {
	const policy = response.headers?.get( 'Cache-Control' );
	if ( /\bno-(store|cache)\b/i.test( policy ?? '' ) ) {
		return Date.now();
	}
	const maxAge = policy
		? Number( policy.match( /\bmax-age=(\d+)/i )?.[ 1 ] ?? 0 )
		: 300;
	const age = Number( response.headers?.get( 'Age' ) ) || 0;
	return Date.now() + Math.max( 0, maxAge - age ) * 1000;
};

export default function factsFor( rest, id, version, factsVersion ) {
	const url = factsUrl( rest, id, version, factsVersion );
	const cached = cache.get( url );
	if ( cached && cached.expires > Date.now() ) {
		return cached.pending;
	}

	const entry = { expires: Infinity };
	const options = { credentials: 'same-origin' };
	const nonce = config()?.rest_nonce;
	if ( nonce ) {
		options.mode = 'same-origin';
		options.headers = { 'X-WP-Nonce': nonce };
	}
	entry.pending = fetch( url, options )
		.then( async ( response ) => {
			if ( ! response.ok ) {
				throw new Error( response.status );
			}
			const expires = expiresAt( response );
			const data = await response.json();
			const canonical = data?.render_version
				? factsUrl( rest, id, data.render_version, factsVersion )
				: url;
			entry.expires = canonical === url ? expires : 0;
			if ( entry.expires <= Date.now() ) {
				cache.delete( url );
			}
			if (
				canonical !== url &&
				expires > Date.now() &&
				! ( cache.get( canonical )?.expires > Date.now() )
			) {
				cache.set( canonical, { pending: entry.pending, expires } );
			}
			return data;
		} )
		.catch( () => {
			cache.delete( url );
			return null;
		} );
	cache.set( url, entry );
	return entry.pending;
}
