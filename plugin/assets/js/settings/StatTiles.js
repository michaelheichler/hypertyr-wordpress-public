/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';
import { quotaNumber } from '../lib/quotaText';

const TILES = [
	{ key: 'labelled', label: __( 'Images with a Label', 'hypertyr' ) },
	{ key: 'unlabelled', label: __( 'Images without a Label', 'hypertyr' ) },
	{
		key: 'ai_unlabelled',
		label: __( 'AI provenance, without Label', 'hypertyr' ),
	},
	{ key: 'running', label: __( 'Checks running', 'hypertyr' ), checks: true },
];

function Figure( { value } ) {
	if ( value === undefined ) {
		return (
			<span
				className="hypertyr-stat__number is-loading"
				aria-hidden="true"
			/>
		);
	}
	return (
		<span className="hypertyr-stat__number">{ quotaNumber( value ) }</span>
	);
}

function Tile( { tile, value, href } ) {
	const body = (
		<>
			<Figure value={ value } />
			<span className="hypertyr-stat__label">{ tile.label }</span>
			{ href && (
				<span className="hypertyr-stat__more">
					{ __( 'Show in Media Library', 'hypertyr' ) }
				</span>
			) }
		</>
	);
	return (
		<li className="hypertyr-stat">
			{ href ? (
				<a className="hypertyr-stat__body" href={ href }>
					{ body }
				</a>
			) : (
				<div className="hypertyr-stat__body">{ body }</div>
			) }
		</li>
	);
}

export default function StatTiles( { overview, checks } ) {
	const tiles = TILES.filter( ( tile ) => checks || ! tile.checks );
	return (
		<ul
			className="hypertyr-stats"
			aria-label={ __( 'Images on this site', 'hypertyr' ) }
			aria-busy={ overview === null }
		>
			{ tiles.map( ( tile ) => (
				<Tile
					key={ tile.key }
					tile={ tile }
					value={ overview?.counts?.[ tile.key ] }
					href={ overview?.links?.[ tile.key ] }
				/>
			) ) }
		</ul>
	);
}
