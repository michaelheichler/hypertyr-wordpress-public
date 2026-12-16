/* SPDX-License-Identifier: GPL-2.0-or-later */
const MONTHS = [
	'Jan',
	'Feb',
	'Mar',
	'Apr',
	'May',
	'Jun',
	'Jul',
	'Aug',
	'Sep',
	'Oct',
	'Nov',
	'Dec',
];

export const UTC = 'UTC';

const HOUR = 3600000;

const pad = ( number ) => String( number ).padStart( 2, '0' );

const isGerman = ( locale ) => /^de([-_]|$)/i.test( locale ?? '' );

const offsetParts = ( date, hours ) => {
	const shifted = new Date( date.getTime() + Number( hours || 0 ) * HOUR );
	return {
		year: shifted.getUTCFullYear(),
		month: shifted.getUTCMonth() + 1,
		day: shifted.getUTCDate(),
		hour: shifted.getUTCHours(),
		minute: shifted.getUTCMinutes(),
	};
};

const namedParts = ( date, timeZone ) => {
	const parts = new Intl.DateTimeFormat( 'en-US', {
		timeZone,
		year: 'numeric',
		month: 'numeric',
		day: 'numeric',
		hour: 'numeric',
		minute: 'numeric',
		hourCycle: 'h23',
	} ).formatToParts( date );
	return Object.fromEntries(
		parts
			.filter( ( { type } ) => type !== 'literal' )
			.map( ( { type, value } ) => [ type, Number( value ) ] )
	);
};

const isUtc = ( zone ) =>
	zone === UTC ||
	zone?.string === UTC ||
	( ! zone?.string && ! Number( zone?.offset ) );

const zoneParts = ( date, zone ) => {
	if ( isUtc( zone ) ) {
		return offsetParts( date, 0 );
	}
	if ( zone?.string ) {
		try {
			return namedParts( date, zone.string );
		} catch {
			return offsetParts( date, zone.offset );
		}
	}
	return offsetParts( date, zone?.offset );
};

export const platformDate = ( value, locale, zone, { time = true } = {} ) => {
	const date = value instanceof Date ? value : new Date( value );
	if ( Number.isNaN( date.getTime() ) ) {
		return '';
	}
	const { year, month, day, hour, minute } = zoneParts( date, zone );
	const clock = `${ pad( hour ) }:${ pad( minute ) }`;
	const german = isGerman( locale );
	const calendar = german
		? `${ pad( day ) }.${ pad( month ) }.${ year }`
		: `${ day } ${ MONTHS[ month - 1 ] } ${ year }`;
	if ( ! time ) {
		return calendar;
	}
	if ( isUtc( zone ) ) {
		return `${ calendar }, ${ clock } UTC`;
	}
	return german
		? `${ calendar }, ${ clock } Uhr`
		: `${ calendar }, ${ clock }`;
};
