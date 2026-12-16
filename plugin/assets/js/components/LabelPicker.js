/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	verifiedPillChoice,
	verifiedPillKind,
	CHECK,
	contradictsSignal,
	KINDS,
	kindOf,
	officialCard,
	VERIFIED_PILL,
} from '../lib/labels';
import BadgeSvgPreview from './BadgeSvgPreview';
import CheckOption from './CheckOption';
import { CheckPictogram } from './pickerIcons';
import PickerSignal, { provenanceText } from './PickerSignal';

export const mislabelReasons = ( data, kind, failure = null ) => {
	if ( ! kindOf( kind )?.human ) {
		return null;
	}
	if ( failure?.code === 'mislabel' && failure.kind === kind ) {
		return Object.values( failure.details ?? {} );
	}
	if ( data.attempt?.status === 'mislabel' && data.attempt.kind === kind ) {
		return data.attempt.reasons ?? [];
	}
	if ( data.label?.kind === kind && data.mislabel ) {
		return data.mislabel;
	}
	const known = data.mislabels_by_kind?.[ kind ];
	return known ?? ( contradictsSignal( data.signal, kind ) ? [] : null );
};

export function useArtworkVariant( ref ) {
	const [ variant, setVariant ] = useState( 'black' );
	useEffect( () => {
		const theme = ref.current?.closest( '[data-hypertyr-theme]' )?.dataset
			.hypertyrTheme;
		setVariant( theme === 'dark' ? 'white' : 'black' );
	}, [ ref ] );
	return variant;
}

const optionMedal = ( kind ) => {
	if ( kind.official ) {
		return {
			kind: kind.medalKind ?? 'human_generated',
			tone: kind.medalTone ?? 'authentic',
			text: kind.displayTitle ?? kind.title,
		};
	}
	if ( kind.verifiedPill ) {
		return {
			kind: verifiedPillKind( null, kind.verifiedPill ),
			tone: kind.verifiedPill,
			text: kind.title,
		};
	}
	return {
		kind: kind.value,
		tone: 'declared',
		text: kind.title,
	};
};

const optionClass = ( kind, selected, mislabel, dimmed ) =>
	[
		'hypertyr-picker__option',
		kind.verifiedPill && 'is-verified-pill',
		kind.official && 'is-official',
		dimmed && 'is-dimmed',
		selected && 'is-selected',
		selected && mislabel && 'is-mislabel',
	]
		.filter( Boolean )
		.join( ' ' );

function Option( {
	kind,
	name,
	selected,
	mislabel,
	dimmed,
	variant,
	disabled,
	onChange,
} ) {
	const id = `${ name }-${ kind.value }`;
	const described = [
		kind.description && `${ id }-text`,
		dimmed && `${ id }-dim`,
	]
		.filter( Boolean )
		.join( ' ' );
	const medal = optionMedal( kind );
	return (
		<label
			htmlFor={ id }
			className={ optionClass( kind, selected, mislabel, !! dimmed ) }
		>
			<input
				type="radio"
				id={ id }
				name={ name }
				value={ kind.value }
				checked={ selected }
				disabled={ disabled }
				aria-label={ kind.title }
				aria-describedby={ described }
				onChange={ () => onChange( kind.value ) }
			/>
			<span className="hypertyr-picker__stage">
				<span className="hypertyr-picker__badge">
					<span className="hypertyr-picker__medal" aria-hidden="true">
						<BadgeSvgPreview
							kind={ medal.kind }
							tone={ medal.tone }
							variant={ variant }
							compact
						/>
					</span>
					<span className="hypertyr-picker__label">
						{ medal.text }
					</span>
				</span>
				<span className="hypertyr-picker__check">
					<CheckPictogram />
				</span>
			</span>
			{ kind.description && (
				<span id={ `${ id }-text` } className="hypertyr-picker__text">
					{ kind.description }
				</span>
			) }
			{ dimmed && (
				<span id={ `${ id }-dim` } className="hypertyr-picker__why">
					{ dimmed }
				</span>
			) }
		</label>
	);
}

const offeredKinds = ( kinds, verifiedPill ) =>
	kinds
		? kinds
				.map( ( choice ) =>
					choice === VERIFIED_PILL
						? verifiedPillChoice( verifiedPill )
						: kindOf( choice )
				)
				.filter( Boolean )
		: KINDS;

function PickerLockNotice( { onUnlock } ) {
	return (
		<p className="hypertyr-picker__lock">
			<span>
				{ __(
					'The provenance of this image sets its Label.',
					'hypertyr'
				) }
			</span>{ ' ' }
			<button
				type="button"
				className="hypertyr-picker__unlock"
				onClick={ onUnlock }
			>
				{ __( 'Change Label', 'hypertyr' ) }
			</button>
		</p>
	);
}

function PickerLabelsGroup( {
	options,
	name,
	value,
	signal,
	mislabel,
	why,
	variant,
	disabled,
	locked,
	onChange,
} ) {
	return (
		<div className="hypertyr-picker__labels">
			{ options.map( ( kind ) => {
				const contradicts = contradictsSignal( signal, kind.value );
				return (
					<Option
						key={ kind.value }
						kind={ kind }
						name={ name }
						selected={ value === kind.value }
						mislabel={ mislabel }
						dimmed={ contradicts && why }
						variant={ variant }
						disabled={ disabled || ( locked && contradicts ) }
						onChange={ onChange }
					/>
				);
			} ) }
		</div>
	);
}

function PickerOptionList( {
	options,
	official,
	check,
	name,
	value,
	signal,
	mislabel,
	why,
	variant,
	disabled,
	locked,
	label,
	labelledBy,
	onChange,
} ) {
	return (
		<div
			className="hypertyr-picker__options"
			role="radiogroup"
			aria-label={ labelledBy ? undefined : label }
			aria-labelledby={ labelledBy ?? undefined }
		>
			{ official && (
				<Option
					kind={ official }
					name={ name }
					selected={ value === official.value }
					mislabel={ false }
					dimmed={ false }
					variant={ variant }
					disabled={ disabled }
					onChange={ onChange }
				/>
			) }
			<PickerLabelsGroup
				options={ options }
				name={ name }
				value={ value }
				signal={ signal }
				mislabel={ mislabel }
				why={ why }
				variant={ variant }
				disabled={ disabled }
				locked={ locked }
				onChange={ onChange }
			/>
			{ check && (
				<CheckOption
					check={ check }
					name={ name }
					selected={ value === CHECK }
					disabled={ disabled }
					onChange={ onChange }
				/>
			) }
		</div>
	);
}

export default function LabelPicker( {
	name,
	value,
	onChange,
	signal = null,
	source = null,
	sourceKind = null,
	hint = null,
	reasons = null,
	disabled = false,
	label = __( 'Choose a Label', 'hypertyr' ),
	labelledBy = null,
	kinds = null,
	verifiedPill = null,
	check = null,
	officialResult = null,
} ) {
	const root = useRef( null );
	const variant = useArtworkVariant( root );
	const mislabel =
		( !! reasons && !! kindOf( value )?.human ) ||
		contradictsSignal( signal, value );
	const why = provenanceText( source, sourceKind );
	const [ unlocked, setUnlocked ] = useState( false );
	const options = offeredKinds( kinds, verifiedPill );
	const official = officialCard( officialResult );
	const locked =
		! unlocked &&
		! mislabel &&
		options.some( ( kind ) => contradictsSignal( signal, kind.value ) );

	return (
		<div className="hypertyr-picker" ref={ root }>
			<div className="hypertyr-picker__signal" aria-live="polite">
				<PickerSignal
					mislabel={ mislabel }
					reasons={ reasons }
					signal={ signal }
					source={ source }
					sourceKind={ sourceKind }
					hint={ hint }
				/>
			</div>
			<PickerOptionList
				options={ options }
				official={ official }
				check={ check }
				name={ name }
				value={ value }
				signal={ signal }
				mislabel={ mislabel }
				why={ why }
				variant={ variant }
				disabled={ disabled }
				locked={ locked }
				label={ label }
				labelledBy={ labelledBy }
				onChange={ onChange }
			/>
			{ locked && ! disabled && (
				<PickerLockNotice onUnlock={ () => setUnlocked( true ) } />
			) }
		</div>
	);
}
