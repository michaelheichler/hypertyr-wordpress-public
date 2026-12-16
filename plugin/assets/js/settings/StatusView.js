/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Card, CardBody, Notice, Spinner } from '@wordpress/components';
import { checkSystemStatus, fetchSystemStatus } from '../lib/api';
import { adminLocale, boot, siteZone } from '../lib/boot';
import { platformDate } from '../lib/dates';
import { buildConnectionTriad, formatIsoOrEpoch } from './connectionTriad';

const formatTimestamp = ( seconds ) => {
	if ( ! seconds ) {
		return '';
	}
	return platformDate( seconds * 1000, adminLocale(), siteZone() );
};

const connectionLabel = ( status ) => {
	if ( status === 'connected' ) {
		return {
			tone: 'ok',
			label: __( 'Connected', 'hypertyr' ),
		};
	}
	if ( status === 'attention' ) {
		return {
			tone: 'warn',
			label: __( 'Attention needed', 'hypertyr' ),
		};
	}
	return {
		tone: 'idle',
		label: __( 'Not connected', 'hypertyr' ),
	};
};

function useSystemStatus() {
	const [ data, setData ] = useState( null );
	const [ loading, setLoading ] = useState( true );
	const [ checking, setChecking ] = useState( false );
	const [ error, setError ] = useState( false );

	useEffect( () => {
		let cancelled = false;
		fetchSystemStatus()
			.then( ( snapshot ) => {
				if ( ! cancelled ) {
					setData( snapshot );
					setError( false );
				}
			} )
			.catch( () => {
				if ( ! cancelled ) {
					setError( true );
				}
			} )
			.finally( () => {
				if ( ! cancelled ) {
					setLoading( false );
				}
			} );
		return () => {
			cancelled = true;
		};
	}, [] );

	const handleCheck = () => {
		setChecking( true );
		setError( false );
		checkSystemStatus()
			.then( ( snapshot ) => {
				setData( snapshot );
			} )
			.catch( () => {
				setError( true );
			} )
			.finally( () => {
				setChecking( false );
			} );
	};

	return { data, loading, checking, error, handleCheck };
}

function StatusHeader( { checkedText, checking, loading, handleCheck } ) {
	return (
		<div className="hypertyr-system-status__head">
			<div>
				<h2 className="hypertyr-system-status__title">
					{ __( 'System status', 'hypertyr' ) }
				</h2>
			</div>
			<div className="hypertyr-system-status__actions">
				{ checkedText && (
					<span
						className="hypertyr-system-status__checked"
						aria-live="polite"
					>
						{ sprintf(
							/* translators: Keep %s because it inserts the formatted date and time. */
							__( 'Last checked: %s', 'hypertyr' ),
							checkedText
						) }
					</span>
				) }
				<Button
					variant="secondary"
					onClick={ handleCheck }
					isBusy={ checking }
					disabled={ loading || checking }
				>
					{ checking
						? __( 'Checking…', 'hypertyr' )
						: __( 'Check now', 'hypertyr' ) }
				</Button>
			</div>
		</div>
	);
}

function StatusFact( { label, value } ) {
	return (
		<div className="hypertyr-system-status__fact">
			<dt>{ label }</dt>
			<dd>
				<span
					className={ `hypertyr-system-status__pill is-${ value.tone }` }
				>
					<span className="hypertyr-triad__glyph" aria-hidden="true">
						{ value.glyph }
					</span>
					{ value.label }
				</span>
			</dd>
		</div>
	);
}

function serviceDetails( service, connection = {} ) {
	const status =
		service?.connection_status ?? connection.state ?? 'disconnected';
	const local = status === 'disconnected';
	const connected = status === 'connected';
	const current =
		connected && status === connection.state
			? connection
			: { state: status };
	const triad = buildConnectionTriad( current, {
		serviceOnline: connected ? service?.online : undefined,
	} );
	const conn = {
		...connectionLabel( connected || local ? status : 'attention' ),
		glyph: connected || local ? triad.verified.glyph : '!',
	};
	const configuration = local || current.method ? triad.configuration : conn;
	const verifiedText = connected && formatIsoOrEpoch( current.verifiedAt );
	let health = triad.health;
	let copy = '';
	if ( ! local && ! connected ) {
		health = conn;
		copy = __( 'Reconnect to resume Checks and Certificates.', 'hypertyr' );
	} else if ( connected && typeof service?.online !== 'boolean' ) {
		health = {
			tone: 'idle',
			glyph: '○',
			label: __( 'Unavailable', 'hypertyr' ),
		};
	} else if ( connected ) {
		copy = service.online
			? __( 'The hypertyr service is online and ready.', 'hypertyr' )
			: __(
					'The hypertyr service is currently unreachable.',
					'hypertyr'
			  );
	}
	return { status, conn, configuration, verifiedText, health, copy };
}

function ServiceCard( { service, connection } ) {
	const { status, conn, configuration, verifiedText, health, copy } =
		serviceDetails( service, connection );
	const settingsUrl = boot()?.urls?.settings || '';
	const notificationsUrl = boot()?.urls?.notifications || '';
	return (
		<Card className="hypertyr-card hypertyr-system-status__card">
			<CardBody>
				<div className="hypertyr-system-status__card-head">
					<h3 className="hypertyr-card__title">
						{ __( 'Service status', 'hypertyr' ) }
					</h3>
					<span
						className={ `hypertyr-system-status__pill is-${ health.tone }` }
					>
						<span
							className="hypertyr-system-status__dot"
							aria-hidden="true"
						/>
						{ health.label }
					</span>
				</div>

				{ copy && (
					<p className="hypertyr-system-status__copy">{ copy }</p>
				) }

				<dl className="hypertyr-system-status__facts">
					<StatusFact
						label={ __( 'Configuration', 'hypertyr' ) }
						value={ configuration }
					/>
					<StatusFact
						label={ __( 'Site connection', 'hypertyr' ) }
						value={ conn }
					/>
					{ verifiedText && (
						<div className="hypertyr-system-status__fact">
							<dt>{ __( 'Verified connection', 'hypertyr' ) }</dt>
							<dd>{ verifiedText }</dd>
						</div>
					) }
					<StatusFact
						label={ __( 'Operational health', 'hypertyr' ) }
						value={ health }
					/>
				</dl>

				{ status !== 'connected' && settingsUrl && (
					<div className="hypertyr-system-status__cta">
						<Button variant="secondary" href={ settingsUrl }>
							{ __( 'Open settings', 'hypertyr' ) }
						</Button>
					</div>
				) }
				{ status === 'connected' && notificationsUrl && (
					<div className="hypertyr-system-status__cta">
						<Button variant="secondary" href={ notificationsUrl }>
							{ __( 'Manage notifications', 'hypertyr' ) }
						</Button>
					</div>
				) }
			</CardBody>
		</Card>
	);
}

export default function StatusView( { state } ) {
	const { data, loading, checking, error, handleCheck } = useSystemStatus();
	const installedVersion =
		data?.plugin?.installed_version || state?.version || boot()?.version;

	return (
		<div className="hypertyr-system-status">
			<StatusHeader
				checkedText={ formatTimestamp( data?.checked_at ) }
				checking={ checking }
				loading={ loading }
				handleCheck={ handleCheck }
			/>
			{ error && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'The status could not be refreshed right now. Check again shortly.',
						'hypertyr'
					) }
				</Notice>
			) }

			{ loading ? (
				<Card className="hypertyr-card hypertyr-system-status__loading">
					<CardBody>
						<Spinner />
						<span>
							{ __(
								'Checking plugin and service status…',
								'hypertyr'
							) }
						</span>
					</CardBody>
				</Card>
			) : (
				<div className="hypertyr-system-status__grid">
					<Card className="hypertyr-card hypertyr-system-status__card">
						<CardBody>
							<div className="hypertyr-system-status__card-head">
								<h3 className="hypertyr-card__title">
									{ __( 'Plugin version', 'hypertyr' ) }
								</h3>
							</div>

							<dl className="hypertyr-system-status__facts">
								<div className="hypertyr-system-status__fact">
									<dt>
										{ __(
											'Installed version',
											'hypertyr'
										) }
									</dt>
									<dd>
										<code className="hypertyr-system-status__version">
											{ installedVersion
												? `v${ installedVersion }`
												: '—' }
										</code>
									</dd>
								</div>
							</dl>
						</CardBody>
					</Card>
					<ServiceCard
						service={ data?.service }
						connection={ state?.connection }
					/>
				</div>
			) }
		</div>
	);
}
