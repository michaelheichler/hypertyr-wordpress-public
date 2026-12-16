/* SPDX-License-Identifier: GPL-2.0-or-later */
export const config = () => window.hypertyrFrontend ?? null;

export const element = ( tag, className, text ) => {
	const node = document.createElement( tag );
	if ( className ) {
		node.className = className;
	}
	if ( text !== undefined ) {
		node.textContent = text;
	}
	return node;
};
