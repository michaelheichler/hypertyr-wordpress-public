/* SPDX-License-Identifier: GPL-2.0-or-later */

const MIN_HEIGHT = 22;
export const ARTWORK_BLEED = 1.04;
export const MARGIN_SHARE = 0.4;
const MAX_BOX_SHARE = 0.9;
const MAX_HEIGHT_SHARE = 0.2;

// Because the label generator sets the pill main word at this height share.
const PILL_WORD_CAP_SHARE = 0.255;
// Because the 22 px pill sets its main word cap at 5.61 px.
const SMALLEST_PILL_WORD_CAP = 5.6;
// Because WCAG 2.5.8 asks 24 CSS px for a target.
export const WCAG_TARGET_SIZE = 24;
// Because the Medal keeps this share of its diameter free on both corner edges.
export const MEDAL_MARGIN_SHARE = 0.3;
// Because the Medal box and its margins span these multiples of the diameter.
const MEDAL_FIT_WIDTH_DIVISOR = 1.8;
const MEDAL_FIT_HEIGHT_DIVISOR = 1.63;
// Because the word cap takes half of a capsule that is 0.34 of the diameter.
const BADGE_WORD_CAP_SHARE = 0.17;
// Because the declared HUMAN CREATED pill raster at 384 px measures 1836x399.
const HUMAN_CREATED_PILL_ASPECT = 1836 / 399;
// Because the Badge budget is the pill area on a 3:2 photo, whatever the photo.
const REFERENCE_PHOTO_SHAPE = 1.5;

export const badgeForm = ( diameter ) =>
	BADGE_WORD_CAP_SHARE * diameter >= SMALLEST_PILL_WORD_CAP
		? 'badge'
		: 'badge-mark';

export const pillPasses = ( {
	boxWidth,
	boxHeight,
	scale,
	windowWidth,
	windowHeight,
} ) => {
	const pillHeight = boxHeight / ARTWORK_BLEED;
	const margin = MARGIN_SHARE * pillHeight;
	return (
		( boxWidth + 2 * margin ) * scale <= windowWidth &&
		( boxHeight + 2 * margin ) * scale <= windowHeight &&
		PILL_WORD_CAP_SHARE * pillHeight * scale >= SMALLEST_PILL_WORD_CAP
	);
};

export const choose = ( {
	imageWidth,
	imageHeight,
	size,
	aspect,
	windowWidth,
	windowHeight,
	scale,
	target = 'rendition',
} ) => {
	const chosen = Math.max(
		MIN_HEIGHT,
		Math.min( ( imageWidth * size ) / 100, imageHeight * MAX_HEIGHT_SHARE )
	);
	const boxHeight = Math.min(
		chosen * ARTWORK_BLEED,
		( imageWidth * MAX_BOX_SHARE ) / aspect,
		imageHeight * MAX_BOX_SHARE
	);
	const pillHeight = boxHeight / ARTWORK_BLEED;
	const boxWidth = boxHeight * aspect;
	const margin = MARGIN_SHARE * pillHeight;
	const share = size / 100;
	const budget =
		share * share * HUMAN_CREATED_PILL_ASPECT * REFERENCE_PHOTO_SHAPE;

	let diameter = Math.min(
		Math.sqrt( ( 4 * budget * windowWidth * windowHeight ) / Math.PI ),
		windowWidth / MEDAL_FIT_WIDTH_DIVISOR,
		windowHeight / MEDAL_FIT_HEIGHT_DIVISOR
	);
	if ( target === 'browser' ) {
		diameter = Math.max( WCAG_TARGET_SIZE, diameter );
	}

	const pillFits = pillPasses( {
		boxWidth,
		boxHeight,
		scale,
		windowWidth,
		windowHeight,
	} );

	return {
		form: pillFits ? 'pill' : badgeForm( diameter ),
		diameter,
		pillBoxHeight: boxHeight,
		pillMargin: margin,
	};
};
