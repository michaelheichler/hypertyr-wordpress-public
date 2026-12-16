/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useRef, useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { adminLocale, boot } from '../lib/boot';
import StepHeading from './StepHeading';
import UploaderSwitch from './UploaderSwitch';

const megabytes = ( bytes ) =>
	new Intl.NumberFormat( adminLocale(), {
		style: 'unit',
		unit: 'megabyte',
		maximumFractionDigits: 0,
	} ).format( bytes / 1048576 );

const UploadPictogram = () => (
	<svg
		className="hypertyr-drop__icon"
		viewBox="0 0 48 48"
		aria-hidden="true"
		focusable="false"
	>
		<path
			d="M24 31V9m0 0-8.5 8.5M24 9l8.5 8.5"
			fill="none"
			stroke="currentColor"
			strokeWidth="3"
			strokeLinecap="round"
			strokeLinejoin="round"
		/>
		<path
			d="M8 29v6.5A4.5 4.5 0 0 0 12.5 40h23a4.5 4.5 0 0 0 4.5-4.5V29"
			fill="none"
			stroke="currentColor"
			strokeWidth="3"
			strokeLinecap="round"
		/>
	</svg>
);

const hint = ( limit ) =>
	limit > 0
		? sprintf(
				/* translators:because the unit format varies, %s holds the maximum file size */
				__(
					'Each file may be up to %s in size. JPEG, PNG and WebP images get a Label.',
					'hypertyr'
				),
				megabytes( limit )
		  )
		: __( 'JPEG, PNG and WebP images get a Label.', 'hypertyr' );

export default function SelectStep( { onSelect, headingRef } ) {
	const input = useRef( null );
	const [ over, setOver ] = useState( false );

	const drop = ( event ) => {
		event.preventDefault();
		setOver( false );
		onSelect( event.dataTransfer.files );
	};

	return (
		<>
			<StepHeading ref={ headingRef }>
				{ __( 'Upload images', 'hypertyr' ) }
			</StepHeading>
			<p className="hypertyr-wizard__lede">
				{ __(
					'Every image gets its Label right here. Inspection reads embedded provenance first and preselects a Label where it finds one.',
					'hypertyr'
				) }
			</p>
			<div
				className={ `hypertyr-drop${ over ? ' is-over' : '' }` }
				onDragOver={ ( event ) => {
					event.preventDefault();
					setOver( true );
				} }
				onDragLeave={ () => setOver( false ) }
				onDrop={ drop }
			>
				<UploadPictogram />
				<p className="hypertyr-drop__title">
					{ __( 'Drop files here', 'hypertyr' ) }
				</p>
				<Button
					variant="primary"
					className="hypertyr-drop__button"
					data-hypertyr-track="wizard.select"
					onClick={ () => input.current?.click() }
					__next40pxDefaultSize
				>
					{ __( 'Select files', 'hypertyr' ) }
				</Button>
				<input
					ref={ input }
					type="file"
					multiple
					tabIndex={ -1 }
					aria-hidden="true"
					className="hypertyr-wizard__input"
					onChange={ ( event ) => {
						onSelect( event.target.files );
						event.target.value = '';
					} }
				/>
				<p className="hypertyr-drop__hint">
					{ hint( boot().uploadMax ) }
				</p>
			</div>
			<UploaderSwitch core={ false } />
		</>
	);
}
