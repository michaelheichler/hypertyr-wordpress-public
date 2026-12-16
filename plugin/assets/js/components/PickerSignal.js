/* SPDX-License-Identifier: GPL-2.0-or-later */
import { createInterpolateElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { kindOf } from '../lib/labels';
import {
	CameraPictogram,
	EditorPictogram,
	MislabelPictogram,
	ProvenancePictogram,
} from './pickerIcons';

export const provenanceText = ( source, sourceKind ) => {
	if ( sourceKind === 'c2pa' && source ) {
		return createInterpolateElement(
			__(
				'C2PA names <source /> as the source of this image.',
				'hypertyr'
			),
			{ source: <strong>{ source }</strong> }
		);
	}
	return __(
		'Embedded provenance marks this image as made with AI.',
		'hypertyr'
	);
};

const mislabelText = ( reasons, source, sourceKind ) =>
	reasons?.find( ( reason ) => reason?.message )?.message ??
	provenanceText( source, sourceKind );

const hintText = ( hint ) =>
	createInterpolateElement(
		hint.type === 'editor'
			? __(
					'This image was likely edited with <name />, so HUMAN CREATED is the suggested Label.',
					'hypertyr'
			  )
			: __(
					'Camera <name /> captured this image, so HUMAN CREATED is the suggested Label.',
					'hypertyr'
			  ),
		{ name: <strong>{ hint.text }</strong> }
	);

function HintLine( { hint } ) {
	return (
		<p className="hypertyr-signal is-hint">
			{ hint.type === 'editor' ? (
				<EditorPictogram />
			) : (
				<CameraPictogram />
			) }
			<span>{ hintText( hint ) }</span>
		</p>
	);
}

export default function PickerSignal( {
	mislabel,
	reasons,
	signal,
	source,
	sourceKind,
	hint,
} ) {
	if ( mislabel ) {
		return (
			<p className="hypertyr-signal is-mislabel">
				<MislabelPictogram />
				<span>{ mislabelText( reasons, source, sourceKind ) }</span>
			</p>
		);
	}
	if ( kindOf( signal )?.human !== false ) {
		return hint?.text ? <HintLine hint={ hint } /> : null;
	}
	return (
		<p className="hypertyr-signal">
			<ProvenancePictogram />
			<span>{ provenanceText( source, sourceKind ) }</span>
		</p>
	);
}
