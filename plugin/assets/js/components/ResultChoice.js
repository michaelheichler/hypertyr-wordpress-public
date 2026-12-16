/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, Notice } from '@wordpress/components';
import { RESULT_REPLACED, setResultLabel, toFailure } from '../lib/api';
import LabelPicker, { mislabelReasons } from './LabelPicker';

const initialChoice = ( data ) =>
	[ data.label?.kind, data.suggested ].find( ( kind ) =>
		data.result.choices.includes( kind )
	) ?? '';

const introText = ( publishes, verifiedPill ) => {
	if ( verifiedPill ) {
		return __(
			'A Chosen Label from this Result replaces the Verified pill.',
			'hypertyr'
		);
	}
	return publishes
		? __(
				'This Result gets no Verified pill. The Chosen Label links the Certificate.',
				'hypertyr'
		  )
		: __(
				'This Result gets no Verified pill. The private Certificate names the Chosen Label as declared by the creator.',
				'hypertyr'
		  );
};

export default function ResultChoice( { data, onChange, onReplaced } ) {
	const publishes = !! data.result.public_certificate;
	const verifiedPill = !! data.label?.placement?.verified_pill;
	// Because the choice belongs to the Result on screen when the owner picked it.
	const [ pick, setPick ] = useState( () => ( {
		kind: initialChoice( data ),
		checkId: data.check_id,
	} ) );
	const choice = pick.kind;
	const setChoice = ( kind ) => setPick( { kind, checkId: data.check_id } );
	const [ busy, setBusy ] = useState( false );
	const [ failure, setFailure ] = useState( null );
	const reasons = mislabelReasons( data, choice, failure );
	const name = `hypertyr-result-kind-${ data.id }`;

	const apply = async () => {
		setBusy( true );
		setFailure( null );
		try {
			onChange(
				await setResultLabel(
					data.id,
					choice,
					!! reasons,
					pick.checkId
				),
				true
			);
		} catch ( error ) {
			const next = toFailure( error, choice );
			// Because the refreshed Check may remove this picker, the Check section keeps the notice.
			if ( RESULT_REPLACED === next.code ) {
				setPick( { kind: '', checkId: null } );
				onReplaced( next );
			} else {
				setFailure( next );
			}
			onChange( null, false );
		} finally {
			setBusy( false );
		}
	};

	return (
		<div className="hypertyr-result-choice">
			<p className="hypertyr-muted" id={ `${ name }-intro` }>
				{ introText( publishes, verifiedPill ) }
			</p>
			<LabelPicker
				name={ name }
				value={ choice }
				onChange={ setChoice }
				signal={ data.signal }
				source={ data.source }
				sourceKind={ data.source_kind }
				reasons={ reasons }
				disabled={ busy }
				labelledBy={ `${ name }-intro` }
				kinds={ data.result.choices }
			/>
			{ failure && failure.code !== 'mislabel' && (
				<Notice status="error" isDismissible={ false }>
					{ failure.message }
				</Notice>
			) }
			<Button
				variant="primary"
				className="hypertyr-result-choice__action"
				isBusy={ busy }
				disabled={ busy || ! choice }
				onClick={ () => apply() }
			>
				{ publishes
					? __( 'Link Certificate', 'hypertyr' )
					: __( 'Set Chosen Label', 'hypertyr' ) }
			</Button>
		</div>
	);
}
