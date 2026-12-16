/* Proprietary, all rights reserved, not under the GPL. See LICENSE-PROPRIETARY. */
import ProductArtwork from './ProductArtwork';

const LETTERS_RIGHT = 1815.24;
const LETTERS_BOTTOM = 359.72;
const VIEW_WIDTH = 1632;
const CAP = 107.28;
const WORD_SCALE = 0.42;
const WORD_GAP = CAP * 0.36;
const WORD_MIN_CAP_PX = 5.5;

const WORD_SCALE_MAX = 0.6;

const wordScale = ( width ) =>
	Math.min(
		WORD_SCALE_MAX,
		Math.max( WORD_SCALE, ( WORD_MIN_CAP_PX * VIEW_WIDTH ) / width / CAP )
	);

export const PROTECT = {
	name: 'PROTECT',
	width: 1056.08,
	count: 7,
};

export const CERT = {
	name: 'CERT',
	width: 577.27,
	count: 4,
};

export const MARK = {
	name: 'MARK',
	width: 632.02,
	count: 4,
};

// Because the product name reads as a suffix, it ends flush with the R.
export default function ProductLockup( { word, width, className } ) {
	const scale = wordScale( width );
	const x = LETTERS_RIGHT - word.width * scale;
	const y = LETTERS_BOTTOM + WORD_GAP;
	return (
		<ProductArtwork
			word={ word }
			width={ width }
			className={ className }
			viewBox={ `184 150 ${ VIEW_WIDTH } 316` }
			transform={ `translate(${ x } ${ y }) scale(${ scale })` }
		/>
	);
}
