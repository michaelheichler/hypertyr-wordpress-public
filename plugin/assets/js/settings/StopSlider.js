/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useRef } from '@wordpress/element';

const KEY_STEP = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 };

// Because Download protection and PROTECT share one slider, both feel alike.
export default function StopSlider( {
	label,
	stops,
	value,
	onChange,
	className = '',
	disabled = false,
	children,
} ) {
	const buttons = useRef( [] );
	const index = Math.max(
		0,
		stops.findIndex( ( stop ) => stop.value === value )
	);
	const choose = ( next ) => {
		if ( disabled ) {
			return;
		}
		const target = Math.min( stops.length - 1, Math.max( 0, next ) );
		buttons.current[ target ]?.focus();
		if ( target !== index ) {
			onChange( stops[ target ].value );
		}
	};
	const onKeyDown = ( event ) => {
		let next = null;
		if ( event.key in KEY_STEP ) {
			next = index + KEY_STEP[ event.key ];
		} else if ( event.key === 'Home' ) {
			next = 0;
		} else if ( event.key === 'End' ) {
			next = stops.length - 1;
		}
		if ( next !== null ) {
			event.preventDefault();
			choose( next );
		}
	};
	return (
		<div className={ `hypertyr-protection ${ className }`.trim() }>
			<span className="hypertyr-field-label" aria-hidden="true">
				{ label }
			</span>
			<div
				className="hypertyr-protection__track"
				role="radiogroup"
				aria-label={ label }
				aria-disabled={ disabled || undefined }
				data-mode={ stops[ index ].value }
				style={ { '--stop': index } }
			>
				<span
					className="hypertyr-protection__thumb"
					aria-hidden="true"
				/>
				{ stops.map( ( stop, position ) => (
					<button
						key={ stop.value }
						ref={ ( node ) =>
							( buttons.current[ position ] = node )
						}
						type="button"
						role="radio"
						aria-checked={ position === index }
						tabIndex={ position === index ? 0 : -1 }
						disabled={ disabled }
						className="hypertyr-protection__option"
						onClick={ () => choose( position ) }
						onKeyDown={ onKeyDown }
					>
						<stop.Icon />
						{ stop.label }
					</button>
				) ) }
			</div>
			{ children }
		</div>
	);
}
