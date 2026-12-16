/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Card, CardBody, Notice } from '@wordpress/components';
import {
	refreshConnection,
	requestSiteTrustChallenge,
	verifySiteTrust,
} from '../lib/api';
import { adminLocale, boot, siteZone, updateBoot } from '../lib/boot';
import { platformDate } from '../lib/dates';
import { hasPaidChecks } from '../lib/services';
import { buildConnectionTriad } from './connectionTriad';
import { planLabel, productCoverage } from './planSummary';
import QuotaMeter from './QuotaMeter';
import StatusBadge from './StatusBadge';

const sinceText = ( seconds ) =>
	seconds ? platformDate( seconds * 1000, adminLocale(), siteZone() ) : '';

const isGerman = () =>
	String( adminLocale() || '' )
		.toLowerCase()
		.startsWith( 'de' );

function SiteTrustSection( { trust, busy, onChallenge, onVerify } ) {
	if ( ! trust ) {
		return null;
	}
	const statement = isGerman()
		? trust.statement_de || trust.statement_en
		: trust.statement_en || trust.statement_de;
	const pending = trust.pending_challenge;
	const confirmed = trust.status === 'verified_control';
	return (
		<div className="hypertyr-trust">
			<div className="hypertyr-trust__head">
				<h3 className="hypertyr-trust__title">
					{ __( 'Site domain control', 'hypertyr' ) }
				</h3>
				{ trust.domain_ascii && (
					<code className="hypertyr-trust__domain">
						{ trust.domain_ascii }
					</code>
				) }
			</div>
			<p className="hypertyr-trust__status" data-status={ trust.status }>
				{ statement }
			</p>
			<p className="hypertyr-muted">
				{ __(
					'The confirmation lasts 30 days via a DNS record and resets if the site domain changes.',
					'hypertyr'
				) }
			</p>
			{ pending && (
				<div className="hypertyr-trust__challenge">
					<div className="hypertyr-trust__row">
						<span className="hypertyr-trust__label">
							{ __( 'Record name', 'hypertyr' ) }
						</span>
						<code className="hypertyr-trust__code">
							{ pending.record_name }
						</code>
					</div>
					<div className="hypertyr-trust__row">
						<span className="hypertyr-trust__label">
							{ __( 'Record value', 'hypertyr' ) }
						</span>
						<code className="hypertyr-trust__code">
							{ pending.record_value }
						</code>
					</div>
				</div>
			) }
			<div className="hypertyr-trust__actions">
				<Button
					variant="secondary"
					isBusy={ busy === 'trust_challenge' }
					disabled={ !! busy }
					onClick={ onChallenge }
					__next40pxDefaultSize
				>
					{ confirmed
						? __( 'Renew DNS record', 'hypertyr' )
						: __( 'Create DNS record', 'hypertyr' ) }
				</Button>
				{ pending && (
					<Button
						variant="primary"
						isBusy={ busy === 'trust_verify' }
						disabled={ !! busy }
						onClick={ onVerify }
						__next40pxDefaultSize
					>
						{ __( 'Check DNS record', 'hypertyr' ) }
					</Button>
				) }
			</div>
		</div>
	);
}

function CoverageTable( { state } ) {
	const rows = productCoverage( state );
	return (
		<div className="hypertyr-coverage">
			<h3 className="hypertyr-coverage__title">
				{ __( 'Included on this site', 'hypertyr' ) }
			</h3>
			<ul className="hypertyr-coverage__list">
				{ rows.map( ( row ) => (
					<li key={ row.id } className="hypertyr-coverage__row">
						<div className="hypertyr-coverage__meta">
							<a
								href={ `#hypertyr-group-${ row.id }` }
								className="hypertyr-coverage__name"
							>
								{ row.name }
							</a>
							<span className="hypertyr-coverage__summary">
								{ row.summary }
							</span>
						</div>
						<StatusBadge state={ row.state } label={ row.label } />
					</li>
				) ) }
			</ul>
		</div>
	);
}

function AccountSummary( { account, currentPlan, connection } ) {
	return (
		<div>
			<div className="hypertyr-account__head">
				<h2 className="hypertyr-card__title">
					{ __( 'Account', 'hypertyr' ) }
				</h2>
				<span className="hypertyr-plan-pill">{ currentPlan }</span>
			</div>
			<p className="hypertyr-account__name">
				{ account.display_name || __( 'hypertyr Account', 'hypertyr' ) }
			</p>
			<p className="hypertyr-muted hypertyr-mono">
				{ account.email_masked }
			</p>
			{ connection.checkedAt && (
				<p className="hypertyr-muted">
					{ sprintf(
						/* translators:because word order varies, %s holds a date */
						__(
							'The connection was last verified on %s.',
							'hypertyr'
						),
						sinceText( connection.checkedAt )
					) }
				</p>
			) }
			{ connection.method === 'oauth' && (
				<p className="hypertyr-muted">
					{ __(
						'The site is connected via hypertyr login. A Site key requires disconnecting first.',
						'hypertyr'
					) }
				</p>
			) }
		</div>
	);
}

function TriadItem( { label, item } ) {
	return (
		<div className="hypertyr-triad__item">
			<dt>{ label }</dt>
			<dd>
				<span className={ `hypertyr-triad__badge is-${ item.tone }` }>
					<span className="hypertyr-triad__glyph" aria-hidden="true">
						{ item.glyph }
					</span>
					{ item.label }
				</span>
				{ item.detail && (
					<span className="hypertyr-triad__detail">
						{ item.detail }
					</span>
				) }
			</dd>
		</div>
	);
}

function ConnectionTriadList( { triad } ) {
	return (
		<dl
			className="hypertyr-triad"
			aria-label={ __( 'Connection status layers', 'hypertyr' ) }
		>
			<TriadItem
				label={ __( 'Configuration', 'hypertyr' ) }
				item={ triad.configuration }
			/>
			<TriadItem
				label={ __( 'Verified connection', 'hypertyr' ) }
				item={ triad.verified }
			/>
			<TriadItem
				label={ __( 'Operational health', 'hypertyr' ) }
				item={ triad.health }
			/>
		</dl>
	);
}

function AccountActions( { busy, onRefresh, notificationsUrl } ) {
	return (
		<div className="hypertyr-account__actions">
			<Button
				variant="secondary"
				isBusy={ busy === 'refresh' }
				disabled={ !! busy }
				onClick={ onRefresh }
				__next40pxDefaultSize
			>
				{ __( 'Verify connection', 'hypertyr' ) }
			</Button>
			{ notificationsUrl && (
				<Button
					variant="secondary"
					href={ notificationsUrl }
					__next40pxDefaultSize
				>
					{ __( 'Manage notifications', 'hypertyr' ) }
				</Button>
			) }
		</div>
	);
}

export default function AccountCard( { connection } ) {
	const [ busy, setBusy ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const [ trustOverride, setTrustOverride ] = useState( null );
	const state = boot() ?? {};
	const mergedState = { ...state, connection };
	const account = connection.account ?? {};
	const trust = trustOverride ?? connection.trust ?? null;
	const triad = buildConnectionTriad( { ...connection, trust } );
	const notificationsUrl = state.urls?.notifications || '';
	const currentPlan = planLabel( mergedState );

	const run = ( name, action ) => async () => {
		setBusy( name );
		setError( '' );
		try {
			const result = await action();
			if ( result?.state ) {
				updateBoot( result.state );
				setTrustOverride( result.state?.connection?.trust ?? null );
			} else {
				updateBoot( result );
				setTrustOverride( null );
			}
		} catch ( failure ) {
			setError( failure.message );
		} finally {
			setBusy( '' );
		}
	};

	return (
		<Card className="hypertyr-card hypertyr-account">
			<CardBody>
				<div className="hypertyr-account__grid">
					<AccountSummary
						account={ account }
						currentPlan={ currentPlan }
						connection={ connection }
					/>
					{ hasPaidChecks( mergedState ) && (
						<QuotaMeter quota={ connection.quota ?? {} } />
					) }
				</div>
				<CoverageTable state={ mergedState } />
				<ConnectionTriadList triad={ triad } />
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				<SiteTrustSection
					trust={ trust }
					busy={ busy }
					onChallenge={ run(
						'trust_challenge',
						requestSiteTrustChallenge
					) }
					onVerify={ run( 'trust_verify', verifySiteTrust ) }
				/>
				<AccountActions
					busy={ busy }
					onRefresh={ run( 'refresh', refreshConnection ) }
					notificationsUrl={ notificationsUrl }
				/>
			</CardBody>
		</Card>
	);
}
