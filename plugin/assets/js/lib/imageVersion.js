const stamped = ( source, version ) => {
	const url = new URL( source, document.baseURI );
	if ( [ 'http:', 'https:' ].includes( url.protocol ) ) {
		url.searchParams.set( 'hv', version );
		return url.href;
	}
	return source;
};

export const versionSource = ( image, version ) => {
	const srcset = image.getAttribute( 'srcset' );
	if ( srcset ) {
		image.setAttribute(
			'srcset',
			srcset.replace(
				/(^|,\s*)(\S+?)(?=\s|,(?:\s|$)|$)/g,
				( match, prefix, url ) => prefix + stamped( url, version )
			)
		);
	}
	const source = image.getAttribute( 'src' );
	if ( source ) {
		image.setAttribute( 'src', stamped( source, version ) );
	}
};
