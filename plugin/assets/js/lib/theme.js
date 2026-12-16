/* SPDX-License-Identifier: GPL-2.0-or-later */
const channel = ( value ) => {
	const scaled = value / 255;
	return scaled <= 0.04045
		? scaled / 12.92
		: ( ( scaled + 0.055 ) / 1.055 ) ** 2.4;
};

const luminanceOf = ( colour ) => {
	const [ red = 255, green = 255, blue = 255, alpha = 1 ] = (
		colour.match( /[\d.]+/g ) ?? []
	).map( Number );
	if ( alpha === 0 ) {
		return null;
	}
	return (
		0.2126 * channel( red ) +
		0.7152 * channel( green ) +
		0.0722 * channel( blue )
	);
};

const groundLuminance = ( element ) => {
	for (
		let node = element;
		node && node !== document.documentElement;
		node = node.parentElement
	) {
		const luminance = luminanceOf(
			window.getComputedStyle( node ).backgroundColor
		);
		if ( luminance !== null ) {
			return luminance;
		}
	}
	return 1;
};

export const applyTheme = (
	root,
	ground = root.parentElement ?? document.body
) => {
	root.dataset.hypertyrTheme =
		groundLuminance( ground ) < 0.2 ? 'dark' : 'light';
};
