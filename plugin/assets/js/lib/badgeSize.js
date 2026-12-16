/* SPDX-License-Identifier: GPL-2.0-or-later */

export const DEFAULT_BADGE_PX = 36;

export const badgeDimensions = ( width, height = DEFAULT_BADGE_PX ) => {
	if ( width <= 145 ) {
		return { height: 28, inset: 6, tile: 'micro' };
	}
	if ( width <= 220 ) {
		return { height: height * 0.82, inset: 8, tile: 'compact' };
	}
	return { height, inset: 12, tile: null };
};
