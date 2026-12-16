/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, ExternalLink, Notice } from '@wordpress/components';
import { fetchQuota, issueCertificate, toFailure } from '../lib/api';
import labelThenTest from '../lib/labelThenTest';
import { adminLocale, boot, updateBoot } from '../lib/boot';
import { platformDate, UTC } from '../lib/dates';
import {
	verifiedPillMislabelText,
	causeText,
	certaintyName,
	inconclusiveCreditText,
	isDiffuseTier,
	kindOf,
	tierName,
	VERIFIED_PILL,
} from '../lib/labels';
import { quotaInfo } from '../lib/quota';
import { quotaSentence } from '../lib/quotaText';
import CheckSteps from './CheckSteps';
import LabelPicker, { mislabelReasons } from './LabelPicker';
import ResultChoice from './ResultChoice';
import UnisonoPassport from './UnisonoPassport';

function QuotaConfirm( { quota, label, onRun, onCancel, busy } ) {
	const info = quotaInfo( quota );
	if ( info.remaining < 1 ) {
		return (
			<Notice status="warning" isDismissible={ false }>
				{ quotaSentence( info ) }
			</Notice>
		);
	}
	return (
		<div className="hypertyr-inline-confirm">
			{ label && (
				<div className="hypertyr-test-label">
					<p
						className="hypertyr-muted"
						id={ `${ label.name }-intro` }
					>
						{ __(
							'Label the image before running a check.',
							'hypertyr'
						) }
					</p>
					<LabelPicker
						name={ label.name }
						value={ label.kind }
						onChange={ label.onChange }
						signal={ label.signal }
						hint={ label.hint }
						source={ label.source }
						sourceKind={ label.sourceKind }
						reasons={ label.reasons }
						disabled={ busy }
						labelledBy={ `${ label.name }-intro` }
					/>
				</div>
			) }
			<span>{ quotaSentence( info ) }</span>
			<Button
				variant="primary"
				isBusy={ busy }
				disabled={ busy || ( label && ! label.kind ) }
				data-hypertyr-track="panel.check"
				onClick={ onRun }
				__next40pxDefaultSize
			>
				{ label?.reasons
					? __( 'Keep Label and run Check', 'hypertyr' )
					: __( 'Run Check', 'hypertyr' ) }
			</Button>
			<Button
				variant="tertiary"
				onClick={ onCancel }
				__next40pxDefaultSize
			>
				{ __( 'Cancel', 'hypertyr' ) }
			</Button>
		</div>
	);
}

function ResultName( { test, result } ) {
	const certainty = certaintyName( result?.certainty );
	const diffuse = isDiffuseTier( result?.tier );
	const cause = diffuse ? causeText( result.cause ) : null;
	return (
		<>
			<p className="hypertyr-verdict-line">
				<span
					className={ `hypertyr-verdict hypertyr-verdict--${ test.tier }` }
				>
					{ tierName( test.tier ) }
				</span>
				{ certainty && (
					<span className="hypertyr-verdict-line__certainty">
						{ sprintf(
							/* translators:because word order varies, %s holds High or Medium */
							__( 'Signal strength %s', 'hypertyr' ),
							certainty
						) }
					</span>
				) }
			</p>
			{ cause && <p className="hypertyr-muted">{ cause }</p> }
			{ diffuse && (
				<p className="hypertyr-muted">{ inconclusiveCreditText() }</p>
			) }
			{ test.tier === 'leaning_synthetic' && (
				<p className="hypertyr-muted">
					{ __(
						'The image shows moderate synthetic traces, which does not confirm AI editing on its own.',
						'hypertyr'
					) }
				</p>
			) }
		</>
	);
}

// Because the Verified pill above already names its Result.
function AppliedVerifiedPill() {
	return (
		<p className="hypertyr-muted">
			{ __( 'The Verified pill is applied.', 'hypertyr' ) }
		</p>
	);
}

// Because the Certificate page states the withdrawal in UTC, the panel does too.
function Withdrawal( { at } ) {
	return (
		<Notice status="info" isDismissible={ false }>
			<p>
				{ at
					? sprintf(
							/* translators:because word order varies, %s holds the withdrawal date */
							__( 'Publication withdrawn on %s', 'hypertyr' ),
							platformDate( at, adminLocale(), UTC )
					  )
					: __( 'Publication withdrawn', 'hypertyr' ) }
			</p>
			<p>
				{ __(
					'The image keeps its Label without the Verified pill.',
					'hypertyr'
				) }
			</p>
		</Notice>
	);
}

function ReplaceLabel( { conflict, sourceKind, busy, onConfirm, onCancel } ) {
	const mislabel = verifiedPillMislabelText(
		conflict.replaces,
		conflict.verdict,
		{ [ conflict.kind ]: conflict.mislabel },
		sourceKind
	);
	return (
		<Notice
			status="warning"
			isDismissible={ false }
			className="hypertyr-conflict"
		>
			{ conflict.replaces && (
				<p>
					{ sprintf(
						/* translators:because word order varies, %s holds the Label name */
						__(
							'The Verified pill replaces the %s Label.',
							'hypertyr'
						),
						kindOf( conflict.replaces )?.title ?? ''
					) }
				</p>
			) }
			{ mislabel && <p>{ mislabel }</p> }
			<div className="hypertyr-row">
				<Button
					variant="primary"
					isBusy={ busy }
					disabled={ busy }
					onClick={ onConfirm }
					__next40pxDefaultSize
				>
					{ conflict.replaces
						? __(
								'Replace Label and apply Verified pill',
								'hypertyr'
						  )
						: __( 'Apply Verified pill', 'hypertyr' ) }
				</Button>
				<Button
					variant="tertiary"
					onClick={ onCancel }
					__next40pxDefaultSize
				>
					{ __( 'Cancel', 'hypertyr' ) }
				</Button>
			</div>
		</Notice>
	);
}

function CopyLinkButton( { url } ) {
	const [ copied, setCopied ] = useState( false );
	const copy = async () => {
		try {
			if ( window.navigator.clipboard?.writeText ) {
				await window.navigator.clipboard.writeText( url );
				setCopied( true );
				return;
			}
		} catch {
			// Because the clipboard API needs HTTPS, plain HTTP uses execCommand.
		}
		const area = document.createElement( 'textarea' );
		area.value = url;
		area.setAttribute( 'readonly', '' );
		area.style.position = 'fixed';
		area.style.opacity = '0';
		document.body.append( area );
		area.select();
		try {
			if ( document.execCommand( 'copy' ) ) {
				setCopied( true );
			}
		} finally {
			area.remove();
		}
	};
	return (
		<Button variant="link" onClick={ copy }>
			{ copied
				? __( 'Copied', 'hypertyr' )
				: __( 'Copy link', 'hypertyr' ) }
		</Button>
	);
}

function Verdict( {
	data,
	onChange,
	onCertify,
	onReplaced,
	conflict,
	onKeep,
	busy,
} ) {
	const { test, result } = data;
	const verifiedPill = test.stale
		? null
		: data.label?.placement?.verified_pill ?? null;
	const offersVerifiedPill = !! result?.choices.includes( VERIFIED_PILL );
	const declared = !! result?.declared;
	return (
		<div className="hypertyr-verdict-block">
			{ verifiedPill ? (
				<AppliedVerifiedPill />
			) : (
				<ResultName test={ test } result={ result } />
			) }
			{ ! test.stale && ! test.withdrawal && (
				<UnisonoPassport result={ result } />
			) }
			{ isDiffuseTier( result?.tier ) && ! declared && (
				<ResultChoice
					data={ data }
					onChange={ onChange }
					onReplaced={ onReplaced }
				/>
			) }
			{ test.withdrawal && <Withdrawal at={ test.withdrawal.at } /> }
			{ test.stale && ! test.withdrawal && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'The image changed after this Check, so the Verified pill is hidden. A new Check shows it again.',
						'hypertyr'
					) }
				</Notice>
			) }
			{ conflict && (
				<ReplaceLabel
					conflict={ conflict }
					sourceKind={ data.source_kind }
					busy={ busy }
					onConfirm={ () => onCertify( true ) }
					onCancel={ onKeep }
				/>
			) }
			{ offersVerifiedPill && ! verifiedPill && ! conflict && (
				<Button
					variant="secondary"
					isBusy={ busy }
					disabled={ busy }
					onClick={ () => onCertify( false ) }
					__next40pxDefaultSize
				>
					{ __( 'Apply Verified pill', 'hypertyr' ) }
				</Button>
			) }
			{ test.certificate_url && (
				<div className="hypertyr-row">
					<ExternalLink href={ test.certificate_url }>
						{ __( 'Open Certificate', 'hypertyr' ) }
					</ExternalLink>
					<CopyLinkButton url={ test.certificate_url } />
				</div>
			) }
		</div>
	);
}

function useCheckActions( data, onChange ) {
	const [ quota, setQuota ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ kind, setKind ] = useState( data.suggested ?? null );
	const reasons = data.label ? null : mislabelReasons( data, kind, error );

	// Because a conflict confirmation must name the Check that raised it.
	const guard = async ( action, checkId = null ) => {
		setBusy( true );
		setError( null );
		try {
			await action();
		} catch ( failure ) {
			setError( { ...toFailure( failure, kind ), checkId } );
			onChange( null );
		} finally {
			setBusy( false );
		}
	};

	const prepare = () =>
		guard( async () => {
			const fresh = await fetchQuota();
			setQuota( fresh );
			updateBoot( {
				connection: { ...boot().connection, quota: fresh },
			} );
		} );
	const run = () =>
		guard( async () => {
			onChange(
				await labelThenTest( data.id, kind, {
					hasLabel: !! data.label,
					keepMislabel: !! reasons,
					checkId: data.check_id ?? null,
					onLabelled: ( view ) => onChange( view, true ),
				} )
			);
			setQuota( null );
			const fresh = await fetchQuota().catch( () => null );
			if ( fresh ) {
				updateBoot( {
					connection: { ...boot().connection, quota: fresh },
				} );
			}
		} );
	const certify = ( replaceLabel ) => {
		const checkId =
			replaceLabel && error?.checkId ? error.checkId : data.check_id;
		return guard(
			async () =>
				onChange(
					await issueCertificate( data.id, replaceLabel, checkId ),
					true
				),
			checkId
		);
	};
	return {
		quota,
		setQuota,
		busy,
		error,
		setError,
		kind,
		setKind,
		reasons,
		prepare,
		run,
		certify,
	};
}

const checkLabel = ( data, { kind, setKind, reasons } ) =>
	data.label
		? null
		: {
				kind,
				name: `hypertyr-test-kind-${ data.id }`,
				onChange: setKind,
				signal: data.signal,
				hint: data.hint,
				source: data.source,
				sourceKind: data.source_kind,
				reasons,
		  };

function RunningCheck( { status } ) {
	return (
		<>
			<p className="hypertyr-running" role="status">
				{ __(
					'DETECT by hypertyr is checking this image.',
					'hypertyr'
				) }
			</p>
			<CheckSteps status={ status } />
		</>
	);
}

function CheckRow( { id, test, busy, onPrepare } ) {
	return (
		<div className="hypertyr-row">
			<Button
				variant="secondary"
				isBusy={ busy }
				disabled={ busy }
				onClick={ onPrepare }
				__next40pxDefaultSize
			>
				{ test
					? __( 'Check again', 'hypertyr' )
					: __( 'Run Check', 'hypertyr' ) }
			</Button>
			{ test?.status === 'complete' &&
				boot().capabilities?.extended_cert && (
					<Button
						variant="link"
						href={ `${ boot().urls.pdf }&ids=${ id }` }
					>
						{ __( 'EU AI Act PDF', 'hypertyr' ) }
					</Button>
				) }
		</div>
	);
}

export default function TestSection( { data, onChange } ) {
	const test = data.test;
	const running = [ 'queued', 'processing' ].includes( test?.status );
	const actions = useCheckActions( data, onChange );
	const { quota, setQuota, busy, error, setError } = actions;

	return (
		<section
			className="hypertyr-section"
			aria-label={ __( 'Check', 'hypertyr' ) }
		>
			<h3 className="hypertyr-section__title">
				{ __( 'Verification with DETECT by hypertyr', 'hypertyr' ) }
			</h3>
			{ running && <RunningCheck status={ test.status } /> }
			{ test?.status === 'complete' && (
				<Verdict
					data={ data }
					onChange={ onChange }
					onCertify={ actions.certify }
					onReplaced={ ( failure ) =>
						setError( { ...failure, checkId: null } )
					}
					conflict={
						error?.code === 'conflict' ? error.details : null
					}
					onKeep={ () => setError( null ) }
					busy={ busy }
				/>
			) }
			{ test?.status === 'failed' && (
				<Notice status="error" isDismissible={ false }>
					{ __(
						'The Check did not finish, and a new Check is possible.',
						'hypertyr'
					) }
				</Notice>
			) }
			{ error && ! [ 'mislabel', 'conflict' ].includes( error.code ) && (
				<Notice
					status={
						error.code === 'monthly_upload_quota_exceeded'
							? 'warning'
							: 'error'
					}
					isDismissible={ false }
				>
					{ error.message }
				</Notice>
			) }
			{ quota && ! running && (
				<QuotaConfirm
					quota={ quota }
					label={ checkLabel( data, actions ) }
					busy={ busy }
					onRun={ actions.run }
					onCancel={ () => setQuota( null ) }
				/>
			) }
			{ ! quota && ! running && (
				<CheckRow
					id={ data.id }
					test={ test }
					busy={ busy }
					onPrepare={ actions.prepare }
				/>
			) }
		</section>
	);
}
