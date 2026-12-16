/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';

// Because the backend reports only these states, no step is invented.
const steps = () => [
	__( 'In the queue', 'hypertyr' ),
	__( 'Analysis', 'hypertyr' ),
	__( 'Result', 'hypertyr' ),
];

const stepClass = ( index, active ) =>
	[
		'hypertyr-steps__step',
		index < active && 'is-done',
		index === active && 'is-active',
	]
		.filter( Boolean )
		.join( ' ' );

export default function CheckSteps( { status } ) {
	const active = status === 'processing' ? 1 : 0;
	return (
		<ol
			className="hypertyr-steps"
			aria-label={ __( 'Check progress', 'hypertyr' ) }
		>
			{ steps().map( ( label, index ) => (
				<li
					key={ label }
					className={ stepClass( index, active ) }
					aria-current={ index === active ? 'step' : undefined }
				>
					<span className="hypertyr-steps__dot" aria-hidden="true" />
					<span className="hypertyr-steps__label">{ label }</span>
				</li>
			) ) }
		</ol>
	);
}
