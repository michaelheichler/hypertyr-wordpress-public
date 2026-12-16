/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';

const GLYPHS = {
	on: (
		<path
			d="M4 8.2L6.8 11 12.2 5"
			stroke="currentColor"
			strokeWidth="1.9"
			strokeLinecap="round"
			strokeLinejoin="round"
		/>
	),
	included: (
		<path
			d="M4 8.2L6.8 11 12.2 5"
			stroke="currentColor"
			strokeWidth="1.9"
			strokeLinecap="round"
			strokeLinejoin="round"
		/>
	),
	off: (
		<circle cx="8" cy="8" r="4.2" stroke="currentColor" strokeWidth="1.6" />
	),
	'not-included': (
		<>
			<circle
				cx="8"
				cy="8"
				r="5.2"
				stroke="currentColor"
				strokeWidth="1.5"
			/>
			<path
				d="M4.6 11.4L11.4 4.6"
				stroke="currentColor"
				strokeWidth="1.5"
				strokeLinecap="round"
			/>
		</>
	),
	unavailable: (
		<>
			<path
				d="M8 2.4L13.8 12.8H2.2L8 2.4Z"
				stroke="currentColor"
				strokeWidth="1.5"
				strokeLinejoin="round"
			/>
			<path
				d="M8 6.2V9.3M8 11.2V11.4"
				stroke="currentColor"
				strokeWidth="1.6"
				strokeLinecap="round"
			/>
		</>
	),
};

const defaultLabel = ( state ) =>
	( {
		on: __( 'On', 'hypertyr' ),
		off: __( 'Off', 'hypertyr' ),
		included: __( 'Included', 'hypertyr' ),
		'not-included': __( 'Not included', 'hypertyr' ),
		unavailable: __( 'Unavailable right now', 'hypertyr' ),
	} )[ state ] ?? state;

export default function StatusBadge( { state, label } ) {
	const key = GLYPHS[ state ] ? state : 'off';
	return (
		<span
			className={ `hypertyr-state-badge is-${ key }` }
			data-state={ key }
		>
			<svg
				width="13"
				height="13"
				viewBox="0 0 16 16"
				fill="none"
				aria-hidden="true"
				focusable="false"
			>
				{ GLYPHS[ key ] }
			</svg>
			<span>{ label ?? defaultLabel( key ) }</span>
		</span>
	);
}
