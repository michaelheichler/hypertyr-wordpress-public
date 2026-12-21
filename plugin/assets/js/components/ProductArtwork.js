/* Proprietary, all rights reserved, not under the GPL. See LICENSE-PROPRIETARY. */
import { sha256 } from '@noble/hashes/sha2.js';
import { bytesToHex, utf8ToBytes } from '@noble/hashes/utils.js';
import { LogoShapes } from './HypertyrLogo';

// Pin each ordered array from PrivateDisplayOriginals::PATHS because the browser receives mutable data.
const PATH_DIGESTS = {
	CERT: 'a967082a23ec10f295c1ee4f7ac03ad1e1e3d828d62305205556ead7007472ee',
	MARK: 'a72ff049a1f4c88023fcfd8cce51e796db4d74757761a839344da8a920586c06',
	PROTECT: '0a48384fc4819f45ed57ff8dcfee87e2972e61b7ab6f021ea930566e3c9e650c',
};

function originalPaths( { name, count } ) {
	const supplied = window.hypertyrArtwork?.productPaths?.[ name ];
	if ( ! Array.isArray( supplied ) || supplied.length !== count ) {
		return null;
	}
	const paths = Array.from( supplied );
	if ( ! paths.every( ( d ) => typeof d === 'string' ) ) {
		return null;
	}
	const digest = bytesToHex( sha256( utf8ToBytes( JSON.stringify( paths ) ) ) );
	return digest === PATH_DIGESTS[ name ] ? paths : null;
}

export default function ProductArtwork( {
	word,
	width,
	className,
	viewBox,
	transform,
} ) {
	const paths = originalPaths( word );
	const label = `hypertyr ${ word.name }`;
	if ( ! paths ) {
		return <span className="screen-reader-text">{ label }</span>;
	}
	return (
		<svg
			className={ className }
			style={ { width: `${ width }px` } }
			viewBox={ viewBox }
			role="img"
			aria-label={ label }
			focusable="false"
		>
			<LogoShapes />
			<g fill="currentColor" fillRule="evenodd" transform={ transform }>
				{ paths.map( ( d ) => (
					<path key={ d } d={ d } />
				) ) }
			</g>
		</svg>
	);
}
