/* SPDX-License-Identifier: GPL-2.0-or-later */
export default function Switch( {
	id,
	label,
	help,
	checked,
	onChange,
	disabled = false,
} ) {
	return (
		<div className="hypertyr-switch">
			<input
				type="checkbox"
				role="switch"
				id={ id }
				className="hypertyr-switch__input"
				checked={ checked }
				disabled={ disabled }
				aria-describedby={ help ? `${ id }-help` : undefined }
				onChange={ ( event ) => onChange( event.target.checked ) }
			/>
			<label htmlFor={ id } className="hypertyr-switch__label">
				<span className="hypertyr-switch__track" aria-hidden="true">
					<span className="hypertyr-switch__thumb" />
				</span>
				<span className="hypertyr-switch__text">{ label }</span>
			</label>
			{ help && (
				<p id={ `${ id }-help` } className="hypertyr-switch__help">
					{ help }
				</p>
			) }
		</div>
	);
}
