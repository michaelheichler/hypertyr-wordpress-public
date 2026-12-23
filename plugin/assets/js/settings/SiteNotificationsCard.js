/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Card,
	CardBody,
	ExternalLink,
	Notice,
	Spinner,
} from '@wordpress/components';
import { fetchSiteNotifications, saveSiteNotifications } from '../lib/api';
import { boot, updateBoot } from '../lib/boot';
import { formatIsoOrEpoch } from './connectionTriad';
import SaveBar, { SAVE } from './SaveBar';
import Switch from './Switch';

const DEFAULT_ACCOUNT = {
	connection_push: false,
	connection_email: true,
	failures_push: true,
	failures_email: true,
	batch_push: true,
	batch_email: true,
};

const DEFAULT_OVERRIDE = {
	mode: 'inherit',
	...DEFAULT_ACCOUNT,
};

const CHANNEL_KEYS = Object.keys( DEFAULT_ACCOUNT );

const normalizeChannels = ( source, fallback ) =>
	Object.fromEntries(
		CHANNEL_KEYS.map( ( key ) => [
			key,
			Boolean( source[ key ] ?? fallback[ key ] ),
		] )
	);

const normalizePayload = ( raw ) => {
	const override = raw?.override ?? {};
	const defaults = raw?.account_defaults ?? {};
	return {
		site_id: raw?.site_id || '',
		sender_address: raw?.sender_address || 'noreply@hypertyr.de',
		consent_updated_at: raw?.consent_updated_at || null,
		override: {
			mode: override.mode === 'custom' ? 'custom' : 'inherit',
			...normalizeChannels( override, DEFAULT_OVERRIDE ),
		},
		account_defaults: normalizeChannels( defaults, DEFAULT_ACCOUNT ),
	};
};

const emailChannelLabel = ( senderAddress ) =>
	sprintf(
		/* translators:because word order varies, %s holds the sender email address */
		__( 'Email (%s)', 'hypertyr' ),
		senderAddress
	);

const buildSiteRows = ( senderAddress ) => {
	const basis = __( 'GDPR Art. 6(1)(a) consent', 'hypertyr' );
	const pushLabel = __( 'Browser Push', 'hypertyr' );
	const emailLabel = emailChannelLabel( senderAddress );
	return [
		{
			key: 'connection',
			title: __( 'Connection verified and interrupted', 'hypertyr' ),
			description: __(
				'Confirmation when the site connects and immediate alert if the site key is revoked or expires.',
				'hypertyr'
			),
			frequency: __( 'Only on connection state changes', 'hypertyr' ),
		},
		{
			key: 'failures',
			title: __( 'Failed checks on this site', 'hypertyr' ),
			description: __(
				'Alert when an image check or certificate request fails on this site.',
				'hypertyr'
			),
			frequency: __( 'Per failed check (deduplicated)', 'hypertyr' ),
		},
		{
			key: 'batch',
			title: __( 'Upload Wizard batch completions', 'hypertyr' ),
			frequency: __( 'Once per completed batch', 'hypertyr' ),
		},
	].map( ( row ) => ( {
		...row,
		basis,
		pushKey: `${ row.key }_push`,
		emailKey: `${ row.key }_email`,
		pushLabel,
		emailLabel,
	} ) );
};

const accountSettingsUrl = ( state ) => {
	let origin = 'https://app.hypertyr.de';
	try {
		const url = new URL( state?.config?.links?.verify || origin );
		if ( url.protocol === 'https:' ) {
			origin = url.origin;
		}
	} catch {
		// Keep canonical host fallback because boot config may hold a malformed URL.
	}
	return `${ origin }/settings#section-benachrichtigungen`;
};

const disconnectedNoticeCopy = ( connectionState ) => {
	if ( connectionState === 'grace' ) {
		return __(
			'The hypertyr service is currently unreachable (grace period active). Notification preferences are read-only until the connection recovers.',
			'hypertyr'
		);
	}
	if (
		connectionState === 'revoked' ||
		connectionState === 'key_unreadable' ||
		connectionState === 'expired'
	) {
		return __(
			'The site connection needs attention. Reconnect in Settings to update site notification preferences.',
			'hypertyr'
		);
	}
	return __(
		'This site is not connected to a hypertyr Account yet. Connect in Settings to configure Push and Email notifications.',
		'hypertyr'
	);
};

const persistSiteNotifications = async ( draft, setters ) => {
	setters.setSaveStatus( SAVE.saving );
	setters.setLoadError( '' );
	try {
		const result = await saveSiteNotifications( draft );
		const normalized = normalizePayload( result?.notifications ?? result );
		setters.setData( normalized );
		setters.setDraft( normalized.override );
		if ( result?.state ) {
			updateBoot( result.state );
		}
		setters.setSaveStatus( SAVE.saved );
	} catch {
		setters.setSaveStatus( SAVE.error );
	}
};

function useSiteNotifications( connection ) {
	const connected = connection.state === 'connected';
	const cached = normalizePayload( connection.notifications );
	const [ data, setData ] = useState( cached );
	const [ draft, setDraft ] = useState( cached.override );
	const [ loading, setLoading ] = useState(
		connected && ! connection.notifications
	);
	const [ loadError, setLoadError ] = useState( '' );
	const [ saveStatus, setSaveStatus ] = useState( SAVE.idle );

	useEffect( () => {
		if ( ! connected ) {
			setLoading( false );
			return undefined;
		}
		let cancelled = false;
		setLoadError( '' );
		fetchSiteNotifications()
			.then( ( res ) => {
				if ( ! cancelled ) {
					const normalized = normalizePayload(
						res?.notifications ?? res
					);
					setData( normalized );
					setDraft( normalized.override );
					setSaveStatus( SAVE.idle );
				}
			} )
			.catch( ( err ) => {
				if ( ! cancelled ) {
					setLoadError(
						err?.message ||
							__(
								'Notification settings could not be loaded right now.',
								'hypertyr'
							)
					);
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
	}, [ connected ] );

	const updateField = ( key, value ) => {
		setDraft( ( current ) => ( { ...current, [ key ]: value } ) );
		setSaveStatus( SAVE.dirty );
	};

	const handleSave = async () => {
		if ( ! connected ) {
			return;
		}
		await persistSiteNotifications( draft, {
			setData,
			setDraft,
			setLoadError,
			setSaveStatus,
		} );
	};

	return {
		connected,
		data,
		draft,
		loading,
		loadError,
		saveStatus,
		updateField,
		handleSave,
	};
}

function NotificationsHeader( { wordpressOnly, globalUrl } ) {
	return (
		<div className="hypertyr-notifications__head">
			<h3 className="hypertyr-card__title">
				{ __( 'Site notification preferences', 'hypertyr' ) }
			</h3>
			{ ! wordpressOnly && (
				<ExternalLink href={ globalUrl }>
					{ __( 'Global account settings', 'hypertyr' ) }
				</ExternalLink>
			) }
		</div>
	);
}

function DisconnectedGuard( { connectionState, settingsUrl } ) {
	return (
		<div className="hypertyr-notifications__guard">
			<Notice
				status={
					connectionState === 'disconnected' ? 'info' : 'warning'
				}
				isDismissible={ false }
			>
				<p>{ disconnectedNoticeCopy( connectionState ) }</p>
				{ settingsUrl && (
					<Button
						variant="secondary"
						href={ settingsUrl }
						__next40pxDefaultSize
					>
						{ __( 'Open settings', 'hypertyr' ) }
					</Button>
				) }
			</Notice>
		</div>
	);
}

function DeliveryModeOption( {
	id,
	value,
	selected,
	disabled,
	title,
	onSelect,
} ) {
	return (
		<div
			className={ `hypertyr-notifications__mode-option${
				selected ? ' is-selected' : ''
			}` }
		>
			<input
				id={ id }
				type="radio"
				name="hypertyr-site-notif-mode"
				value={ value }
				checked={ selected }
				disabled={ disabled }
				onChange={ onSelect }
			/>
			<label
				htmlFor={ id }
				className="hypertyr-notifications__mode-label"
			>
				{ title }
			</label>
		</div>
	);
}

function DeliveryModeFieldset( { mode, connected, onSelect } ) {
	return (
		<fieldset
			className="hypertyr-notifications__mode"
			disabled={ ! connected }
		>
			<legend className="hypertyr-notifications__legend">
				{ __( 'Delivery mode for this site', 'hypertyr' ) }
			</legend>
			<div
				className="hypertyr-notifications__mode-grid"
				role="radiogroup"
				aria-label={ __( 'Delivery mode for this site', 'hypertyr' ) }
			>
				<DeliveryModeOption
					id="hypertyr-site-notif-mode-inherit"
					value="inherit"
					selected={ mode === 'inherit' }
					disabled={ ! connected }
					title={ __( 'Inherit account defaults', 'hypertyr' ) }
					onSelect={ () => onSelect( 'inherit' ) }
				/>
				<DeliveryModeOption
					id="hypertyr-site-notif-mode-custom"
					value="custom"
					selected={ mode === 'custom' }
					disabled={ ! connected }
					title={ __( 'Customize for this site', 'hypertyr' ) }
					onSelect={ () => onSelect( 'custom' ) }
				/>
			</div>
		</fieldset>
	);
}

function NotificationRowInfo( { row } ) {
	return (
		<div className="hypertyr-notifications__info">
			<div className="hypertyr-notifications__row-title">
				{ row.title }
			</div>
			{ row.description && (
				<p className="hypertyr-notifications__row-desc">
					{ row.description }
				</p>
			) }
			<div className="hypertyr-notifications__meta">
				<span className="hypertyr-notifications__pill">
					{ row.frequency }
				</span>
				<span className="hypertyr-notifications__pill is-basis">
					{ row.basis }
				</span>
			</div>
		</div>
	);
}

function ChannelStateBadge( { label, enabled } ) {
	return (
		<span
			className={ `hypertyr-notifications__channel-state${
				enabled ? ' is-on' : ''
			}` }
		>
			<span aria-hidden="true">{ enabled ? '✓' : '○' }</span>
			{ enabled
				? sprintf(
						/* translators: Keep %s because it shows the notification channel. */
						__( '%s: On', 'hypertyr' ),
						label
					)
				: sprintf(
						/* translators: Keep %s because it shows the notification channel. */
						__( '%s: Off', 'hypertyr' ),
						label
					) }
		</span>
	);
}

function InheritMatrix( { rows, defaults } ) {
	return (
		<div className="hypertyr-notifications__matrix">
			<p className="hypertyr-notifications__summary-note">
				{ __(
					'Current account defaults applied to this site:',
					'hypertyr'
				) }
			</p>
			{ rows.map( ( row ) => (
				<div key={ row.key } className="hypertyr-notifications__row">
					<NotificationRowInfo row={ row } />
					<div className="hypertyr-notifications__defaults-state">
						<ChannelStateBadge
							label={ row.pushLabel }
							enabled={ Boolean( defaults[ row.pushKey ] ) }
						/>
						<ChannelStateBadge
							label={ row.emailLabel }
							enabled={ Boolean( defaults[ row.emailKey ] ) }
						/>
					</div>
				</div>
			) ) }
		</div>
	);
}

function CustomMatrix( { rows, draft, connected, onChange } ) {
	return (
		<div className="hypertyr-notifications__matrix">
			{ rows.map( ( row ) => (
				<div key={ row.key } className="hypertyr-notifications__row">
					<NotificationRowInfo row={ row } />
					<div className="hypertyr-notifications__switches">
						<Switch
							id={ `hypertyr-notif-${ row.pushKey }` }
							label={ row.pushLabel }
							checked={ Boolean( draft[ row.pushKey ] ) }
							disabled={ ! connected }
							onChange={ ( value ) =>
								onChange( row.pushKey, value )
							}
						/>
						<Switch
							id={ `hypertyr-notif-${ row.emailKey }` }
							label={ row.emailLabel }
							checked={ Boolean( draft[ row.emailKey ] ) }
							disabled={ ! connected }
							onChange={ ( value ) =>
								onChange( row.emailKey, value )
							}
						/>
					</div>
				</div>
			) ) }
		</div>
	);
}

function GdprFooter( { updatedText } ) {
	return (
		<div className="hypertyr-notifications__gdpr">
			<p className="hypertyr-muted">
				{ __(
					'Every optional channel requires explicit opt-in under GDPR Art. 6(1)(a). Changes take effect immediately and are recorded in the account consent log.',
					'hypertyr'
				) }
			</p>
			{ updatedText && (
				<p className="hypertyr-muted">
					{ sprintf(
						/* translators:because word order varies, %s holds a formatted date and time */
						__( 'Last consent update: %s', 'hypertyr' ),
						updatedText
					) }
				</p>
			) }
		</div>
	);
}

function NotificationsForm( {
	draft,
	connected,
	rows,
	defaults,
	updatedText,
	saveStatus,
	onChange,
	onSave,
} ) {
	return (
		<>
			<DeliveryModeFieldset
				mode={ draft.mode }
				connected={ connected }
				onSelect={ ( mode ) => onChange( 'mode', mode ) }
			/>
			{ draft.mode === 'inherit' ? (
				<InheritMatrix rows={ rows } defaults={ defaults } />
			) : (
				<CustomMatrix
					rows={ rows }
					draft={ draft }
					connected={ connected }
					onChange={ onChange }
				/>
			) }
			<GdprFooter updatedText={ updatedText } />
			{ connected && (
				<SaveBar
					status={ saveStatus }
					onSave={ onSave }
					label={ __( 'Save notification preferences', 'hypertyr' ) }
					savedText={ __(
						'Notification preferences saved.',
						'hypertyr'
					) }
				/>
			) }
		</>
	);
}

export default function SiteNotificationsCard( { state } ) {
	const connection = state?.connection ?? {};
	const {
		connected,
		data,
		draft,
		loading,
		loadError,
		saveStatus,
		updateField,
		handleSave,
	} = useSiteNotifications( connection );
	const rows = buildSiteRows( data.sender_address );
	const settingsUrl = boot()?.urls?.settings || '';
	const updatedText = formatIsoOrEpoch( data.consent_updated_at );

	return (
		<Card className="hypertyr-card hypertyr-notifications-card">
			<CardBody>
				<NotificationsHeader
					wordpressOnly={ Boolean( connection.wordpressOnly ) }
					globalUrl={ accountSettingsUrl( state ) }
				/>
				{ ! connected && (
					<DisconnectedGuard
						connectionState={ connection.state }
						settingsUrl={ settingsUrl }
					/>
				) }
				{ loadError && (
					<Notice status="warning" isDismissible={ false }>
						{ loadError }
					</Notice>
				) }
				{ loading ? (
					<div className="hypertyr-notifications__loading">
						<Spinner />
						<span>
							{ __(
								'Loading notification settings…',
								'hypertyr'
							) }
						</span>
					</div>
				) : (
					<NotificationsForm
						draft={ draft }
						connected={ connected }
						rows={ rows }
						defaults={ data.account_defaults }
						updatedText={ updatedText }
						saveStatus={ saveStatus }
						onChange={ updateField }
						onSave={ handleSave }
					/>
				) }
			</CardBody>
		</Card>
	);
}
