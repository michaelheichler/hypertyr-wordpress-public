/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button, Card, CardBody, Notice } from '@wordpress/components';
import { disconnect, removeAllLabels } from '../lib/api';
import { boot, updateBoot } from '../lib/boot';

function InlineConfirm( {
	ariaLabel,
	prompt,
	confirmLabel,
	isBusy,
	disabled,
	onConfirm,
	onCancel,
} ) {
	return (
		<div
			className="hypertyr-inline-confirm"
			role="group"
			aria-label={ ariaLabel }
		>
			<span>{ prompt }</span>
			<Button
				variant="primary"
				isDestructive
				isBusy={ isBusy }
				disabled={ disabled }
				onClick={ onConfirm }
				__next40pxDefaultSize
			>
				{ confirmLabel }
			</Button>
			<Button
				variant="tertiary"
				disabled={ disabled }
				onClick={ onCancel }
				__next40pxDefaultSize
			>
				{ __( 'Cancel', 'hypertyr' ) }
			</Button>
		</div>
	);
}

function DisconnectRow( { busy, confirming, onStart, onCancel, onConfirm } ) {
	return (
		<div className="hypertyr-remove-card__row">
			<div className="hypertyr-remove-card__copy">
				<h3 className="hypertyr-feature-block__title">
					{ __( 'Disconnect this site', 'hypertyr' ) }
				</h3>
				<p className="hypertyr-muted">
					{ __(
						'Disconnects this site from the hypertyr Account. Existing Labels stay active locally, while Checks and Certificates pause until reconnected.',
						'hypertyr'
					) }
				</p>
			</div>
			<div className="hypertyr-remove-card__action">
				{ ! confirming && (
					<Button
						variant="secondary"
						isDestructive
						disabled={ Boolean( busy ) }
						onClick={ onStart }
						__next40pxDefaultSize
					>
						{ __( 'Disconnect', 'hypertyr' ) }
					</Button>
				) }
				{ confirming && (
					<InlineConfirm
						ariaLabel={ __( 'Confirm disconnect', 'hypertyr' ) }
						prompt={ __(
							'Disconnect this site from hypertyr?',
							'hypertyr'
						) }
						confirmLabel={ __( 'Disconnect', 'hypertyr' ) }
						isBusy={ busy === 'disconnect' }
						disabled={ Boolean( busy ) }
						onConfirm={ onConfirm }
						onCancel={ onCancel }
					/>
				) }
			</div>
		</div>
	);
}

function RemoveLabelsRow( {
	count,
	busy,
	confirming,
	onStart,
	onCancel,
	onConfirm,
} ) {
	const hasLabels = count > 0;
	return (
		<div className="hypertyr-remove-card__row">
			<div className="hypertyr-remove-card__copy">
				<h3 className="hypertyr-feature-block__title">
					{ __( 'Remove all Labels', 'hypertyr' ) }
				</h3>
				<p className="hypertyr-muted">
					{ __(
						'Removes all hypertyr Labels from images on this site. Original image files stay untouched.',
						'hypertyr'
					) }
				</p>
				<p className="hypertyr-muted">
					{ hasLabels
						? sprintf(
								/* translators:because plural forms vary, %s holds the labelled image count */
								_n(
									'%s labelled image is currently on this site.',
									'%s labelled images are currently on this site.',
									count,
									'hypertyr'
								),
								count.toLocaleString()
						  )
						: __(
								'No labelled images are currently on this site.',
								'hypertyr'
						  ) }
				</p>
			</div>
			<div className="hypertyr-remove-card__action">
				{ ! confirming && (
					<Button
						variant="secondary"
						isDestructive
						disabled={ ! hasLabels || Boolean( busy ) }
						onClick={ onStart }
						__next40pxDefaultSize
					>
						{ __( 'Remove all Labels', 'hypertyr' ) }
					</Button>
				) }
				{ confirming && (
					<InlineConfirm
						ariaLabel={ __(
							'Confirm removing all Labels',
							'hypertyr'
						) }
						prompt={ __(
							'Remove all Labels on this site? This cannot be undone.',
							'hypertyr'
						) }
						confirmLabel={ __( 'Remove all Labels', 'hypertyr' ) }
						isBusy={ busy === 'remove_labels' }
						disabled={ Boolean( busy ) }
						onConfirm={ onConfirm }
						onCancel={ onCancel }
					/>
				) }
			</div>
		</div>
	);
}

function UninstallRow( { pluginsUrl } ) {
	return (
		<div className="hypertyr-remove-card__row">
			<div className="hypertyr-remove-card__copy">
				<h3 className="hypertyr-feature-block__title">
					{ __( 'Uninstall plugin', 'hypertyr' ) }
				</h3>
				<p className="hypertyr-muted">
					{ __(
						'WordPress keeps Labels, settings and original images when you uninstall hypertyr. Disconnect first to revoke site access.',
						'hypertyr'
					) }
				</p>
			</div>
			{ pluginsUrl && (
				<div className="hypertyr-remove-card__action">
					<Button
						variant="secondary"
						href={ pluginsUrl }
						__next40pxDefaultSize
					>
						{ __( 'Open Plugins', 'hypertyr' ) }
					</Button>
				</div>
			) }
		</div>
	);
}

function removalNotice( result ) {
	if ( ! result ) {
		return '';
	}
	const removed = Number( result.removed ?? 0 );
	const kept = Number( result.kept ?? 0 );
	if ( kept > 0 ) {
		return sprintf(
			/* translators:because word order varies, %1$d is removed count and %2$d is kept count */
			__(
				'%1$d Labels were removed. %2$d Labels with a recorded Certificate declaration stay on this site.',
				'hypertyr'
			),
			removed,
			kept
		);
	}
	return sprintf(
		/* translators:because plural forms vary, %d holds the removed label count */
		_n(
			'%d Label was removed from this site.',
			'%d Labels were removed from this site.',
			removed,
			'hypertyr'
		),
		removed
	);
}

function RemoveNotices( { error, outcome } ) {
	return (
		<>
			{ error && (
				<Notice
					status="error"
					isDismissible={ false }
					className="hypertyr-remove-card__notice"
				>
					<strong>{ error.title }</strong>
					{ error.detail ? ` ${ error.detail }` : '' }
				</Notice>
			) }
			{ outcome && (
				<Notice
					status="success"
					isDismissible={ false }
					className="hypertyr-remove-card__notice"
				>
					{ outcome }
				</Notice>
			) }
		</>
	);
}

export default function RemoveCard( { connection: propConnection } ) {
	const state = boot() ?? {};
	const connection = propConnection ?? state.connection ?? {};
	const [ busy, setBusy ] = useState( '' );
	const [ confirm, setConfirm ] = useState( '' );
	const [ error, setError ] = useState( null );
	const [ outcome, setOutcome ] = useState( '' );
	const count = Number( state.labelled_count ?? 0 );
	const pluginsUrl = state.urls?.plugins || '';

	const runAction = ( name, action, errorTitle ) => async () => {
		setBusy( name );
		setError( null );
		setOutcome( '' );
		try {
			setOutcome( await action() );
		} catch ( failure ) {
			setError( { title: errorTitle, detail: failure?.message || '' } );
		} finally {
			setBusy( '' );
			setConfirm( '' );
		}
	};

	const runDisconnect = runAction(
		'disconnect',
		async () => {
			updateBoot( await disconnect() );
			return __( 'The site was disconnected from hypertyr.', 'hypertyr' );
		},
		__( 'Could not disconnect this site', 'hypertyr' )
	);

	const runRemoveLabels = runAction(
		'remove_labels',
		async () => {
			const result = await removeAllLabels();
			if ( result?.state ) {
				updateBoot( result.state );
			}
			return removalNotice( result );
		},
		__( 'Could not remove all Labels', 'hypertyr' )
	);

	return (
		<Card className="hypertyr-card hypertyr-remove-card">
			<CardBody>
				<RemoveNotices error={ error } outcome={ outcome } />
				{ connection.usable && (
					<DisconnectRow
						busy={ busy }
						confirming={ confirm === 'disconnect' }
						onStart={ () => setConfirm( 'disconnect' ) }
						onCancel={ () => setConfirm( '' ) }
						onConfirm={ runDisconnect }
					/>
				) }
				<RemoveLabelsRow
					count={ count }
					busy={ busy }
					confirming={ confirm === 'remove_labels' }
					onStart={ () => setConfirm( 'remove_labels' ) }
					onCancel={ () => setConfirm( '' ) }
					onConfirm={ runRemoveLabels }
				/>
				<UninstallRow pluginsUrl={ pluginsUrl } />
			</CardBody>
		</Card>
	);
}
