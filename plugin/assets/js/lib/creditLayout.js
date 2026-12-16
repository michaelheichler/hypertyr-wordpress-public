/* SPDX-License-Identifier: GPL-2.0-or-later */

// Because the burned capsule comes from PHP CreditLayout, these shares mirror it.
const SHARE = {
	font: 0.33,
	margin: 0.4,
	bleed: 1.04,
	gap: 0.14,
	row: 0.52,
	frame: 0.3 + 0.3,
	block: 0.2,
};
const ITEM_GAP_EM = 0.45;
const LINE_HEIGHT = 1.25;
export const MIN_FONT_PX = 11;

const fits = ( width, height, frame ) =>
	Math.ceil( width ) <= frame.imageWidth - 2 * frame.margin &&
	height + frame.gap + frame.boxHeight + 2 * frame.margin <=
		frame.imageHeight;

export function creditLayout( {
	imageWidth,
	imageHeight,
	pillHeight,
	lines,
	measure,
} ) {
	const px = Math.round( pillHeight * SHARE.font );
	const [ company, creator ] = lines;
	if ( px < MIN_FONT_PX || ! company ) {
		return 'none';
	}
	const frame = {
		imageWidth,
		imageHeight,
		margin: Math.round( pillHeight * SHARE.margin ),
		boxHeight: Math.round( pillHeight * SHARE.bleed ),
		gap: Math.round( pillHeight * SHARE.gap ),
	};
	const itemGap = ITEM_GAP_EM * px;
	const chrome = SHARE.frame * pillHeight;
	const companyWidth = measure( company, px, 600 );
	const creatorWidth = creator ? measure( creator, px, 500 ) : 0;
	const oneLine =
		chrome +
		companyWidth +
		( creator ? 2 * itemGap + measure( '·', px, 500 ) + creatorWidth : 0 );
	if ( fits( oneLine, Math.round( SHARE.row * pillHeight ), frame ) ) {
		return 'one_line';
	}
	const twoLines = Math.ceil(
		SHARE.block * pillHeight + 2 * LINE_HEIGHT * px
	);
	if (
		creator &&
		fits( chrome + Math.max( companyWidth, creatorWidth ), twoLines, frame )
	) {
		return 'two_lines';
	}
	return 'none';
}
