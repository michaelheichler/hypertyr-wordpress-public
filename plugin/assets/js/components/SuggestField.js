/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';

const remainderOf = ( value, suggestion ) => {
	const typed = value ?? '';
	if (
		! suggestion ||
		typed.length >= suggestion.length ||
		! suggestion.toLowerCase().startsWith( typed.toLowerCase() )
	) {
		return '';
	}
	return suggestion.slice( typed.length );
};

export default function SuggestField( {
	id,
	label,
	value,
	suggestion,
	onChange,
	onCommit,
	help,
	disabled = false,
} ) {
	const typed = value ?? '';
	const ghost = remainderOf( typed, suggestion );
	const accept = () => {
		onChange( suggestion );
		onCommit?.( suggestion );
	};
	const onKeyDown = ( event ) => {
		if ( ! ghost ) {
			return;
		}
		const atEnd = event.target.selectionStart === typed.length;
		const tab = event.key === 'Tab' && '' !== typed;
		if ( tab || ( event.key === 'ArrowRight' && atEnd ) ) {
			event.preventDefault();
			accept();
		}
	};
	const described = help ? `${ id }-help` : '';
	return (
		<div className="hypertyr-suggest">
			<label htmlFor={ id } className="hypertyr-field-label">
				{ label }
			</label>
			<div className="hypertyr-suggest__box">
				<span className="hypertyr-suggest__mirror" aria-hidden="true">
					<span className="hypertyr-suggest__typed">{ typed }</span>
					{ ghost && (
						<span className="hypertyr-suggest__ghost">
							{ ghost }
						</span>
					) }
				</span>
				<input
					id={ id }
					type="text"
					className="hypertyr-suggest__input"
					value={ typed }
					maxLength={ 160 }
					autoComplete="off"
					disabled={ disabled }
					aria-describedby={ described || undefined }
					onChange={ ( event ) => onChange( event.target.value ) }
					onKeyDown={ onKeyDown }
					onBlur={ ( event ) => onCommit?.( event.target.value ) }
				/>
				{ ghost && ! disabled && (
					<button
						type="button"
						className="hypertyr-suggest__use"
						onMouseDown={ ( event ) => event.preventDefault() }
						onClick={ accept }
					>
						{ __( 'Use', 'hypertyr' ) }
						<kbd aria-hidden="true">
							{ '' === typed ? '→' : 'Tab' }
						</kbd>
					</button>
				) }
			</div>
			{ help && (
				<p id={ `${ id }-help` } className="hypertyr-help">
					{ help }
				</p>
			) }
		</div>
	);
}
