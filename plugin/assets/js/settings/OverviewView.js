/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';
import { Button, Notice } from '@wordpress/components';
import { useState } from '@wordpress/element';
import ServiceLock from '../components/ServiceLock';
import { RESULT_REPLACED, errorCode, retryAttachmentStep } from '../lib/api';
import ConnectCard from './ConnectCard';
import LivePreview from './LivePreview';
import { LockedNotice } from './Notices';
import RecentChecks from './RecentChecks';
import StatTiles from './StatTiles';
import SummaryCard from './SummaryCard';
import useOverview from './useOverview';

const RECONNECT = [ 'revoked', 'key_unreadable' ];
const ACCOUNT_SERVICES = [ 'checks', 'certificates' ];
const PAUSED_SERVICES = [ 'checks', 'certificates' ];

function Specimen( { settings } ) {
	return (
		<section
			className="hypertyr-card hypertyr-specimen"
			aria-labelledby="hypertyr-specimen-title"
		>
			<h2 id="hypertyr-specimen-title" className="hypertyr-card__title">
				{ __( 'Labels on this site', 'hypertyr' ) }
			</h2>
			<LivePreview settings={ settings } />
		</section>
	);
}

const failureKey = ( item ) =>
	[ item.id, item.kind, item.check_id ?? '', item.at ].join( ':' );

function FailedSteps( { failures, onReplaced } ) {
	const [ busyId, setBusyId ] = useState( 0 );
	const [ dismissed, setDismissed ] = useState( [] );
	const [ retryError, setRetryError ] = useState( '' );
	const visible = ( failures ?? [] ).filter(
		( item ) => ! dismissed.includes( failureKey( item ) )
	);
	const retry = async ( item ) => {
		const { id, check_id: checkId } = item;
		setBusyId( id );
		setRetryError( '' );
		try {
			await retryAttachmentStep(
				id,
				checkId ?? null,
				...( item.restart_token ? [ item.restart_token ] : [] )
			);
			setDismissed( ( list ) => [ ...list, failureKey( item ) ] );
		} catch ( failure ) {
			setRetryError(
				failure?.message ||
					__( 'Could not retry image processing.', 'hypertyr' )
			);
			if ( RESULT_REPLACED === errorCode( failure ) ) {
				onReplaced();
			}
		} finally {
			setBusyId( 0 );
		}
	};
	const notice = retryError && (
		<Notice status="error" isDismissible={ false }>
			{ retryError }
		</Notice>
	);
	if ( ! visible.length ) {
		return notice || null;
	}
	return (
		<Notice status="warning" isDismissible={ false }>
			<p>{ __( 'Image processing failed:', 'hypertyr' ) }</p>
			{ notice }
			<ul className="hypertyr-failures">
				{ visible.map( ( item ) => (
					<li key={ item.id }>
						<a href={ item.edit_url }>
							{ item.title || `#${ item.id }` }
						</a>
						{ item.message ? ` — ${ item.message }` : '' }{ ' ' }
						{ item.retryable && (
							<Button
								variant="link"
								isBusy={ busyId === item.id }
								disabled={ busyId === item.id }
								onClick={ () => retry( item ) }
							>
								{ __( 'Try again', 'hypertyr' ) }
							</Button>
						) }
					</li>
				) ) }
			</ul>
		</Notice>
	);
}

function Counts( { checks, exportUrl } ) {
	const { overview, error, reload } = useOverview();
	return (
		<>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<FailedSteps
				failures={ overview?.failures }
				onReplaced={ reload }
			/>
			<StatTiles overview={ overview } checks={ checks } />
			{ exportUrl && (
				<div className="hypertyr-overview__export">
					<Button
						variant="secondary"
						href={ exportUrl }
						__next40pxDefaultSize
					>
						{ __( 'Export disclosure CSV', 'hypertyr' ) }
					</Button>
					<span className="hypertyr-muted">
						{ __(
							'Downloads a spreadsheet summary of labelled and unlabelled images for compliance records.',
							'hypertyr'
						) }
					</span>
				</div>
			) }
			{ checks && <RecentChecks overview={ overview } /> }
		</>
	);
}

function Local( { state } ) {
	return (
		<>
			<Counts checks={ false } exportUrl={ state.urls?.overviewCsv } />
			<ServiceLock features={ ACCOUNT_SERVICES } action={ false } />
			<ConnectCard />
			<Specimen settings={ state.settings } />
		</>
	);
}

export default function OverviewView( { state } ) {
	const { connection } = state;
	if ( connection.state === 'disconnected' ) {
		return <Local state={ state } />;
	}
	const service = connection.service;
	return (
		<>
			{ RECONNECT.includes( connection.state ) && (
				<>
					<LockedNotice state={ connection.state } />
					<ConnectCard reconnect />
				</>
			) }
			{ [ 'unreachable', 'paused' ].includes( service ) && (
				<ServiceLock features={ PAUSED_SERVICES } compact />
			) }
			<SummaryCard state={ state } />
			<Counts
				checks={ !! state.capabilities?.tests }
				exportUrl={ state.urls?.overviewCsv }
			/>
		</>
	);
}
