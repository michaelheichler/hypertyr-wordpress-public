/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Card, CardBody, Notice } from '@wordpress/components';
import { boot } from '../lib/boot';
import { reserves } from '../lib/rights';
import { canSignDeclaration } from '../lib/services';
import AiProtectionSlider from './AiProtectionSlider';
import ApplyChoice from './ApplyChoice';
import MatchingSettings from './MatchingSettings';
import ProtectionSlider from './ProtectionSlider';
import RolePicker, { declarantRole } from './RolePicker';
import SaveBar from './SaveBar';
import StatusBadge from './StatusBadge';
import Switch from './Switch';
import useSettingsDraft from './useSettingsDraft';

const SENTENCES = {
	off: __(
		'Only labelled images with their own switch reserve against AI training.',
		'hypertyr'
	),
	pictures: __(
		'All pictures on this site reserve against AI training.',
		'hypertyr'
	),
	site: __(
		'Pictures, pages, and texts on this site reserve against AI training.',
		'hypertyr'
	),
};

const reservationPrompt = ( count ) =>
	sprintf(
		/* translators:because plural forms vary, %s holds the labelled images */
		_n(
			'<b>%s labelled image</b> carries the previous reservation.',
			'<b>%s labelled images</b> carry the previous reservation.',
			count,
			'hypertyr'
		),
		count.toLocaleString()
	);

function c2paBadge( connection, checked ) {
	if ( ! canSignDeclaration( connection ) ) {
		return {
			state: 'unavailable',
			label: __( 'Unavailable right now', 'hypertyr' ),
		};
	}
	return checked
		? { state: 'on', label: __( 'On', 'hypertyr' ) }
		: { state: 'off', label: __( 'Off', 'hypertyr' ) };
}

function aiProtectionBadge( mode ) {
	return reserves( mode )
		? { state: 'on', label: __( 'On', 'hypertyr' ) }
		: { state: 'off', label: __( 'Off', 'hypertyr' ) };
}

function downloadProtectionBadge( mode ) {
	if ( mode === 'open' ) {
		return { state: 'off', label: __( 'Open', 'hypertyr' ) };
	}
	if ( mode === 'blocked' ) {
		return { state: 'on', label: __( 'Blocked', 'hypertyr' ) };
	}
	return { state: 'on', label: __( 'With source', 'hypertyr' ) };
}

const declareHelp = ( connection ) => {
	if ( canSignDeclaration( connection ) ) {
		return __(
			'Free hUp signing adds the publisher’s C2PA declaration online. The image stays on this site.',
			'hypertyr'
		);
	}
	return connection?.usable
		? __(
				'Signed declarations are unavailable right now for this site.',
				'hypertyr'
		  )
		: __(
				'Free signing requires a public HTTPS address for this site.',
				'hypertyr'
		  );
};

function DownloadProtectionBlock( { value, onChange } ) {
	const mode = value ?? 'credited';
	const badge = downloadProtectionBadge( mode );
	return (
		<div className="hypertyr-feature-block hypertyr-feature-block--divided">
			<div className="hypertyr-feature-block__head">
				<h3 className="hypertyr-feature-block__title">
					{ __( 'Download protection', 'hypertyr' ) }
				</h3>
				<StatusBadge state={ badge.state } label={ badge.label } />
			</div>
			<ProtectionSlider value={ mode } onChange={ onChange } />
		</div>
	);
}

function SignedDeclarationBlock( { connection, settings, change } ) {
	const c2paOn = Boolean( settings.signed_c2pa_declaration );
	const canDeclare = canSignDeclaration( connection );
	const c2paStatus = c2paBadge( connection, c2paOn );
	return (
		<div className="hypertyr-feature-block">
			<div className="hypertyr-feature-block__head">
				<h3 className="hypertyr-feature-block__title">
					{ __( 'Signed C2PA declaration', 'hypertyr' ) }
				</h3>
				<StatusBadge
					state={ c2paStatus.state }
					label={ c2paStatus.label }
				/>
			</div>
			<div className="hypertyr-declaration__switch">
				<Switch
					id="hypertyr-signed-c2pa-declaration"
					label={ __( 'Signed C2PA declaration', 'hypertyr' ) }
					help={ declareHelp( connection ) }
					checked={ c2paOn }
					disabled={ ! canDeclare }
					onChange={ change( 'signed_c2pa_declaration' ) }
				/>
			</div>
			{ canDeclare && (
				<RolePicker
					role={ declarantRole( settings ) }
					disabled={ ! c2paOn }
					onPick={ change( 'declarant_role' ) }
				/>
			) }
		</div>
	);
}

function AiTrainingBlock( { mode, reachable, onChange } ) {
	const aiStatus = aiProtectionBadge( mode );
	return (
		<div className="hypertyr-feature-block hypertyr-feature-block--divided">
			<div className="hypertyr-feature-block__head">
				<h3 className="hypertyr-feature-block__title">
					{ __( 'AI training protection', 'hypertyr' ) }
				</h3>
				<StatusBadge
					state={ aiStatus.state }
					label={ aiStatus.label }
				/>
			</div>
			<AiProtectionSlider value={ mode } onChange={ onChange } />
			<p className="hypertyr-protect-card__says" aria-live="polite">
				{ SENTENCES[ mode ] ?? SENTENCES.off }
			</p>
			{ false === reachable && (
				<Notice
					status="info"
					isDismissible={ false }
					className="hypertyr-protect-card__notice"
					data-tdmrep-unreachable
				>
					{ __(
						'WordPress runs in a subfolder, so full-site protection cannot cover the domain root. Picture protection still applies.',
						'hypertyr'
					) }
				</Notice>
			) }
		</div>
	);
}

const savedMessage = ( applied ) =>
	'all' === applied
		? __(
				'The protection settings are saved. Labelled images update in the background.',
				'hypertyr'
		  )
		: __( 'The protection settings are saved.', 'hypertyr' );

function ProtectionSave( { draft, state, training, downloads } ) {
	const { settings, status, save, reset } = draft;
	const [ asking, setAsking ] = useState( false );
	const [ applied, setApplied ] = useState( null );
	const count = Number( state.labelled_count ?? 0 );
	const mode = settings.ai_protection ?? 'off';

	const requestSave = () => {
		const flips =
			reserves( mode ) !== reserves( state.settings?.ai_protection );
		if ( training && count > 0 && flips ) {
			setAsking( true );
			return;
		}
		setApplied( null );
		save();
	};

	const choose = ( applyTo ) => {
		setAsking( false );
		if ( null === applyTo ) {
			return;
		}
		setApplied( applyTo );
		save( { apply_to: applyTo } );
	};

	if ( asking ) {
		return (
			<ApplyChoice
				count={ count }
				prompt={ reservationPrompt( count ) }
				onChoose={ choose }
			/>
		);
	}
	const paid = training || downloads;
	return (
		<SaveBar
			status={ status }
			onSave={ requestSave }
			onDiscard={ reset }
			label={
				paid
					? __( 'Save protection', 'hypertyr' )
					: __( 'Save declaration settings', 'hypertyr' )
			}
			errorTitle={ __( 'Could not save settings', 'hypertyr' ) }
			savedText={
				paid
					? savedMessage( applied )
					: __( 'The declaration settings are saved.', 'hypertyr' )
			}
		/>
	);
}

export default function ProtectCard( { connection: propConnection } ) {
	const state = boot() ?? {};
	const connection = propConnection ?? state.connection ?? {};
	const training = state.capabilities?.protect === true;
	const downloads = state.capabilities?.download_protection === true;
	const draft = useSettingsDraft( [
		'signed_c2pa_declaration',
		'declarant_role',
		...( downloads ? [ 'download_protection' ] : [] ),
		...( training ? [ 'ai_protection' ] : [] ),
	] );
	const { settings, change } = draft;
	return (
		<Card className="hypertyr-card hypertyr-protect-card">
			<CardBody>
				<SignedDeclarationBlock
					connection={ connection }
					settings={ settings }
					change={ change }
				/>
				{ downloads && (
					<DownloadProtectionBlock
						value={ settings.download_protection }
						onChange={ change( 'download_protection' ) }
					/>
				) }
				{ training && (
					<AiTrainingBlock
						mode={ settings.ai_protection ?? 'off' }
						reachable={ state.tdmrep_reachable }
						onChange={ change( 'ai_protection' ) }
					/>
				) }
				{ ( downloads || training ) && (
					<p>
						{ __(
							'When protection is enabled, WordPress sends the settings and coded image references to hypertyr. Each download with a source needs approval. The image stays on this site during approval.',
							'hypertyr'
						) }
					</p>
				) }
				<ProtectionSave
					draft={ draft }
					state={ state }
					training={ training }
					downloads={ downloads }
				/>
				{ training && <MatchingSettings /> }
			</CardBody>
		</Card>
	);
}
