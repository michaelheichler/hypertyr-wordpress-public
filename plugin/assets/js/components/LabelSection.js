/* SPDX-License-Identifier: GPL-2.0-or-later */
import {
	createInterpolateElement,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, Notice } from '@wordpress/components';
import {
	RESULT_REPLACED,
	removeLabel,
	saveLabelPanel,
	setResultLabel,
	toFailure,
} from '../lib/api';
import { kindOf, OFFICIAL, officialChoiceOf } from '../lib/labels';
import { boot } from '../lib/boot';
import { CREDIT_CREATOR, creditRole, imageNamesCreator } from '../lib/credit';
import CurrentLabel from './CurrentLabel';
import LabelPicker, { mislabelReasons } from './LabelPicker';
import PanelSaveBar from './PanelSaveBar';
import LabelSize from './LabelSize';
import SuggestField from './SuggestField';
import RightsSwitches from './RightsSwitches';

const RIGHTS = [ 'copyright', 'ai_training_optout' ];

const shownName = ( view ) =>
	[ 'owner', 'image' ].includes( view?.authorship?.source )
		? ( view.authorship.creator ?? '' )
		: '';

const creatorNote = ( data ) => {
	const settings = boot()?.settings ?? {};
	if (
		! data.label ||
		settings.download_protection !== 'credited' ||
		data.authorship?.downloadable !== false
	) {
		return null;
	}
	if ( ( settings.company ?? '' ).trim() ) {
		return null;
	}
	return createInterpolateElement(
		CREDIT_CREATOR === creditRole( settings )
			? __(
					'“Credited” requires the <link>Content Creator name</link>.',
					'hypertyr'
				)
			: __(
					'“Credited” requires the <link>company name</link>.',
					'hypertyr'
				),
		{ link: <SettingsLink /> }
	);
};

const SettingsLink = ( { children } ) => (
	<a href={ `${ boot()?.urls?.settings ?? '' }#hypertyr-company` }>
		{ children }
	</a>
);

// Because a checked pill states a Result, no own Label equals it.
const isChecked = ( label ) =>
	!! label?.placement?.verified_pill || !! label?.placement?.detect;

const unsignedConflict = ( applied, signal ) =>
	boot()?.settings?.signed_c2pa_declaration &&
	applied?.kind === 'human_generated' &&
	! isChecked( applied ) &&
	applied.badge_layers?.c2pa === false &&
	kindOf( signal )?.human === false;

const savedState = ( data ) => {
	const applied = data.label;
	return {
		kind: isChecked( applied ) ? null : ( applied?.kind ?? '' ),
		size: applied?.placement?.size,
		creator: shownName( data ),
		copyright: !! data.authorship?.rights?.copyright,
		ai_training_optout: !! data.authorship?.rights?.ai_training_optout,
	};
};

const startingKind = ( data ) =>
	isChecked( data.label )
		? ''
		: ( data.label?.kind ?? data.attempt?.kind ?? data.suggested ?? '' );

// Because only the fields the panel shows can differ from the saved state.
const changedFields = ( data, draft, saved ) => {
	const differs = {
		kind: '' !== draft.kind && draft.kind !== saved.kind,
		size: !! data.label && draft.size !== saved.size,
		creator:
			imageNamesCreator( data.authorship, boot()?.settings ) &&
			( draft.creator ?? '' ).trim() !== saved.creator,
	};
	RIGHTS.forEach( ( flag ) => {
		differs[ flag ] =
			!! data.label &&
			!! data.authorship?.rights &&
			draft[ flag ] !== saved[ flag ];
	} );
	return Object.keys( differs ).filter( ( field ) => differs[ field ] );
};

// Because the owner ruling of 2026-11-23 asks for one Save, the controls only change this draft.
function useLabelDraft( data ) {
	const [ touched, setTouched ] = useState( {} );
	const saved = savedState( data );
	const draft = { ...saved, kind: startingKind( data ), ...touched };
	return {
		touched,
		draft,
		setTouched,
		changed: changedFields( data, draft, saved ),
		edit: ( field ) => ( value ) =>
			setTouched( ( current ) => ( { ...current, [ field ]: value } ) ),
		// Because a kind choice belongs to the Result on screen when the owner picked it.
		pickKind: ( kind ) =>
			setTouched( ( current ) => ( {
				...current,
				kind,
				chosenIn: data.check_id ?? null,
			} ) ),
		dropKind: () =>
			setTouched( ( current ) => {
				const rest = { ...current };
				delete rest.kind;
				delete rest.chosenIn;
				return rest;
			} ),
	};
}

// Because a kind or restore binds the save to the Check the owner chose in, the request names that Check.
const panelChanges = ( data, { draft, touched, changed }, keep ) => {
	const changes = {};
	changed.forEach( ( field ) => {
		changes[ field ] =
			'creator' === field ? draft.creator.trim() : draft[ field ];
	} );
	if ( ! changed.includes( 'kind' ) ) {
		return changes;
	}
	changes.check_id =
		'chosenIn' in touched ? touched.chosenIn : ( data.check_id ?? null );
	if ( OFFICIAL === draft.kind ) {
		delete changes.kind;
		changes.restore = true;
	} else {
		changes.keep_mislabel = keep;
	}
	return changes;
};

function useFocusChoice( section ) {
	const [ focusChoice, setFocusChoice ] = useState( 0 );
	useEffect( () => {
		const root = section.current;
		if ( ! focusChoice || ! root ) {
			return;
		}
		(
			root.querySelector(
				'.hypertyr-picker input[type="radio"]:checked'
			) ??
			root.querySelector( '.hypertyr-picker input[type="radio"]' ) ??
			root.querySelector( '.hypertyr-current__change' )
		)?.focus();
	}, [ focusChoice, section ] );
	return () => setFocusChoice( ( tick ) => tick + 1 );
}

const isPickerOpen = ( { applied, data, editing, reasons, failure } ) => {
	// Because a checked pill states a Result, its picker stays folded.
	if ( ! isChecked( applied ) || editing || reasons || failure ) {
		return true;
	}
	return !! ( applied && mislabelReasons( data, applied.kind, failure ) );
};

const labelSectionView = ( { data, draft, changed, failure, editing } ) => {
	const applied = data.label;
	const declared = data.result?.declared;
	// Because the picker offers the official Label as its first card, only a declaration keeps a button.
	const canRestore = boot().capabilities?.tests === true;
	const redeclarable =
		canRestore && !! declared && applied?.kind !== declared;
	const official =
		canRestore && officialChoiceOf( data.result ) && ! isChecked( applied );
	const kindChanged = changed.includes( 'kind' );
	const reasons = mislabelReasons( data, draft.kind, failure );
	const keep = kindChanged && !! reasons;
	const open = isPickerOpen( { applied, data, editing, reasons, failure } );
	return {
		applied,
		declared,
		redeclarable,
		official,
		kindChanged,
		reasons,
		keep,
		open,
	};
};

const runLabelSave = async ( ctx ) => {
	const { data, form, view, onChange, setBusy, setFailure, setEditing } = ctx;
	const restoring = view.kindChanged && OFFICIAL === form.draft.kind;
	setBusy( 'save' );
	setFailure( null );
	try {
		const nextView = await saveLabelPanel(
			data.id,
			panelChanges( data, form, view.keep )
		);
		form.setTouched( {} );
		setEditing( false );
		onChange( nextView, true );
	} catch ( error ) {
		const next = toFailure(
			error,
			view.kindChanged && ! restoring ? form.draft.kind : ''
		);
		setFailure( next );
		if ( RESULT_REPLACED === next.code ) {
			form.dropKind();
		}
		onChange( null, false );
	} finally {
		setBusy( '' );
		ctx.refocus();
	}
};

const runLabelRemove = async ( ctx ) => {
	const { data, form, onChange, setBusy, setFailure, refocus } = ctx;
	setBusy( 'remove' );
	setFailure( null );
	try {
		const nextView = await removeLabel( data.id );
		form.setTouched( {} );
		onChange( nextView, true );
		refocus();
	} catch ( error ) {
		setFailure( toFailure( error ) );
	} finally {
		setBusy( '' );
	}
};

const runLabelRestore = async ( ctx ) => {
	const { data, form, view, onChange, setBusy, setFailure } = ctx;
	setBusy( 'restore' );
	setFailure( null );
	try {
		const updated = await setResultLabel(
			data.id,
			view.declared,
			true,
			data.check_id
		);
		form.setTouched( {} );
		onChange( updated, true );
	} catch ( error ) {
		setFailure( toFailure( error ) );
		onChange( null );
	} finally {
		setBusy( '' );
	}
};

const buildLabelActions = ( ctx ) => ( {
	save: () => runLabelSave( ctx ),
	discard: () => {
		ctx.form.setTouched( {} );
		ctx.setFailure( null );
		ctx.setEditing( false );
		// Because the bar and its focused button leave, focus returns to the Label.
		ctx.refocus();
	},
	edit: () => {
		ctx.setEditing( true );
		ctx.refocus();
	},
	remove: () => runLabelRemove( ctx ),
	restore: () => runLabelRestore( ctx ),
} );

function LabelStatusHeader( { panel } ) {
	const { data, view, busy, actions } = panel;
	return (
		<>
			{ view.applied && (
				<CurrentLabel label={ view.applied } tier={ data.result?.tier }>
					{ ! view.open && (
						<Button
							variant="link"
							className="hypertyr-current__change"
							aria-expanded={ false }
							disabled={ !! busy }
							onClick={ actions.edit }
						>
							{ __( 'Change Label', 'hypertyr' ) }
						</Button>
					) }
				</CurrentLabel>
			) }
			{ unsignedConflict( view.applied, data.signal ) && (
				<p role="status">
					{ __(
						'The image metadata declares AI use. The Human Created label remains on the image without a C2PA signature.',
						'hypertyr'
					) }
				</p>
			) }
			{ data.result?.owner_override === true && (
				<p
					className="hypertyr-kept-label-note"
					data-testid="hypertyr-kept-label-note"
				>
					{ __(
						'With its own Label, the image carries no QR code and no Certificate link.',
						'hypertyr'
					) }
				</p>
			) }
			{ view.redeclarable && (
				<Button
					variant="secondary"
					disabled={ !! busy }
					isBusy={ busy === 'restore' }
					onClick={ actions.restore }
					__next40pxDefaultSize
				>
					{ __( 'Use declared Label', 'hypertyr' ) }
				</Button>
			) }
		</>
	);
}

function LabelPickerControls( { panel } ) {
	const { data, form, view, busy, actions } = panel;
	if ( ! view.open ) {
		return null;
	}
	const removable =
		view.applied && ! data.test?.chosen_label && ! data.result?.declared;
	return (
		<>
			<LabelPicker
				name={ `hypertyr-kind-${ data.id }` }
				value={ form.draft.kind }
				onChange={ form.pickKind }
				signal={ data.signal }
				hint={ data.hint }
				source={ data.source }
				sourceKind={ data.source_kind }
				reasons={ view.reasons }
				disabled={ !! busy }
				officialResult={ view.official ? data.result : null }
			/>
			{ removable && (
				<div className="hypertyr-actions">
					<Button
						variant="link"
						isBusy={ busy === 'remove' }
						disabled={ !! busy }
						onClick={ actions.remove }
					>
						{ __( 'Remove Label', 'hypertyr' ) }
					</Button>
				</div>
			) }
		</>
	);
}

function LabelCreatorControls( { panel } ) {
	const { data, form, view, busy } = panel;
	const { draft, edit, setTouched } = form;
	const note = creatorNote( data );
	return (
		<>
			{ view.applied && (
				<LabelSize
					value={ draft.size }
					disabled={ !! busy }
					onChange={ edit( 'size' ) }
				/>
			) }
			<div className="hypertyr-creator">
				{ imageNamesCreator( data.authorship, boot()?.settings ) && (
					<SuggestField
						id={ `hypertyr-creator-${ data.id }` }
						label={ __( 'Content Creator', 'hypertyr' ) }
						value={ draft.creator }
						suggestion={ data.authorship?.suggestion?.name }
						onChange={ edit( 'creator' ) }
						disabled={ !! busy }
					/>
				) }
				{ note && (
					<p className="hypertyr-creator__note" role="status">
						{ note }
					</p>
				) }
				{ data.label && data.authorship?.rights && (
					<RightsSwitches
						id={ data.id }
						rights={ draft }
						disabled={ !! busy }
						onChange={ ( flags ) =>
							setTouched( ( current ) => ( {
								...current,
								...flags,
							} ) )
						}
					/>
				) }
			</div>
		</>
	);
}

function LabelSectionFooter( { panel } ) {
	const { form, view, busy, failure, actions } = panel;
	return (
		<>
			{ failure && failure.code !== 'mislabel' && (
				<Notice status="error" isDismissible={ false }>
					{ failure.message }
				</Notice>
			) }
			<div className="hypertyr-panel-save__live" aria-live="polite">
				{ form.changed.length > 0 && (
					<PanelSaveBar
						count={ form.changed.length }
						keep={ view.keep }
						busy={ busy }
						onSave={ actions.save }
						onDiscard={ actions.discard }
					/>
				) }
			</div>
		</>
	);
}

export default function LabelSection( { data, onChange } ) {
	const form = useLabelDraft( data );
	const [ busy, setBusy ] = useState( '' );
	const [ failure, setFailure ] = useState( null );
	const [ editing, setEditing ] = useState( false );
	const section = useRef( null );
	const refocus = useFocusChoice( section );
	const view = labelSectionView( {
		data,
		draft: form.draft,
		changed: form.changed,
		failure,
		editing,
	} );
	const actions = buildLabelActions( {
		data,
		form,
		view,
		onChange,
		setBusy,
		setFailure,
		setEditing,
		refocus,
	} );
	const panel = { data, form, view, busy, failure, actions };

	return (
		<section
			ref={ section }
			className="hypertyr-section"
			aria-label={ __( 'Label', 'hypertyr' ) }
		>
			<h3 className="hypertyr-section__title">
				{ __( 'Label', 'hypertyr' ) }
			</h3>
			<LabelStatusHeader panel={ panel } />
			<LabelPickerControls panel={ panel } />
			<LabelCreatorControls panel={ panel } />
			<LabelSectionFooter panel={ panel } />
		</section>
	);
}
