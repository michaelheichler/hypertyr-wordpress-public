/* SPDX-License-Identifier: GPL-2.0-or-later */
let current = window.hypertyrState ?? {};
const listeners = new Set();

export const boot = () => current;

export const adminLocale = () =>
	current.locale || document.documentElement.lang || undefined;

export const siteZone = () => current.timezone;

export const updateBoot = ( next ) => {
	current = { ...current, ...next };
	listeners.forEach( ( listener ) => listener( current ) );
};

export const subscribe = ( listener ) => {
	listeners.add( listener );
	return () => listeners.delete( listener );
};
