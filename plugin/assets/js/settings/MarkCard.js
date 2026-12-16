/* SPDX-License-Identifier: GPL-2.0-or-later */
import { createInterpolateElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, Card, CardBody, Notice } from '@wordpress/components';
import { boot } from '../lib/boot';
import { hasMark } from '../lib/services';
import { isBetaPhase } from './planSummary';
import SaveBar from './SaveBar';
import StatusBadge from './StatusBadge';
import Switch from './Switch';
import useSettingsDraft from './useSettingsDraft';

const KEYS = [ 'invisible_mark' ];

const ContactLink = ( { children } ) => {
	const href = boot().config?.links?.contact;
	return href ? <a href={ href }>{ children }</a> : <span>{ children }</span>;
};

function jumpToC2pa() {
	const target = document.getElementById(
		'hypertyr-signed-c2pa-declaration'
	);
	if ( ! target ) {
		return;
	}
	target.scrollIntoView( { behavior: 'smooth', block: 'center' } );
	target.focus();
}

function markBadge( included, c2paOn, markOn ) {
	if ( ! included ) {
		return {
			state: 'not-included',
			label: __( 'Not included', 'hypertyr' ),
		};
	}
	if ( ! c2paOn ) {
		return {
			state: 'unavailable',
			label: __( 'Unavailable right now', 'hypertyr' ),
		};
	}
	return markOn
		? { state: 'on', label: __( 'On', 'hypertyr' ) }
		: { state: 'off', label: __( 'Off', 'hypertyr' ) };
}

function MarkLockedNotice( { beta } ) {
	return (
		<Notice
			status="info"
			isDismissible={ false }
			className="hypertyr-mark-card__notice"
			data-mark-locked
		>
			{ createInterpolateElement(
				beta
					? __(
							'Available after the beta phase. More information is available through <a>contact</a> with the hypertyr Team.',
							'hypertyr'
					  )
					: __(
							'<a>Contact hypertyr</a> about WordPress Premium or a full subscription.',
							'hypertyr'
					  ),
				{ a: <ContactLink /> }
			) }
		</Notice>
	);
}

function MarkPrereqNotice() {
	return (
		<div className="hypertyr-prereq-notice" role="note" data-mark-prereq>
			<p>
				{ __(
					'Invisible Watermark requires Signed C2PA declaration to be turned on in hypertyr PROTECT.',
					'hypertyr'
				) }
			</p>
			<Button
				variant="secondary"
				onClick={ jumpToC2pa }
				__next40pxDefaultSize
			>
				{ __( 'Go to Signed C2PA declaration', 'hypertyr' ) }
			</Button>
		</div>
	);
}

function MarkControls( { markOn, onChange, status, onSave, onDiscard } ) {
	return (
		<>
			<div className="hypertyr-mark-card__switch">
				<Switch
					id="hypertyr-invisible-mark"
					label={ __( 'Invisible Watermark', 'hypertyr' ) }
					checked={ markOn }
					onChange={ onChange }
				/>
			</div>
			<SaveBar
				status={ status }
				onSave={ onSave }
				onDiscard={ onDiscard }
				label={ __( 'Save watermark', 'hypertyr' ) }
				errorTitle={ __(
					'Could not save Invisible Watermark',
					'hypertyr'
				) }
				savedText={ __(
					'The watermark setting is saved.',
					'hypertyr'
				) }
			/>
		</>
	);
}

export default function MarkCard( { connection: propConnection } ) {
	const state = boot() ?? {};
	const connection = propConnection ?? state.connection ?? {};
	const included = hasMark( connection );
	const beta = isBetaPhase( { ...state, connection } );
	const { settings, status, change, save, reset } = useSettingsDraft( KEYS );
	const c2paOn = Boolean( settings.signed_c2pa_declaration );
	const markOn = Boolean( settings.invisible_mark );
	const badge = markBadge( included, c2paOn, markOn );

	return (
		<Card
			className={ `hypertyr-card hypertyr-mark-card${
				included ? '' : ' is-locked'
			}` }
		>
			<CardBody>
				<div className="hypertyr-feature-block">
					<div className="hypertyr-feature-block__head">
						<h3 className="hypertyr-feature-block__title">
							{ __( 'Invisible Watermark', 'hypertyr' ) }
						</h3>
						<StatusBadge
							state={ badge.state }
							label={ badge.label }
						/>
					</div>
					<p className="hypertyr-muted">
						{ __(
							'Adds an invisible watermark to labelled download copies.',
							'hypertyr'
						) }
					</p>
					{ ! included && <MarkLockedNotice beta={ beta } /> }
					{ included && ! c2paOn && <MarkPrereqNotice /> }
					{ included && c2paOn && (
						<MarkControls
							markOn={ markOn }
							onChange={ change( 'invisible_mark' ) }
							status={ status }
							onSave={ () => save() }
							onDiscard={ reset }
						/>
					) }
				</div>
			</CardBody>
		</Card>
	);
}
