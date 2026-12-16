/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useEffect, useId, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { boot, subscribe, updateBoot } from '../lib/boot';
import { FEATURES, serviceOf, stateLine } from '../lib/services';
import PinMark from '../pin/PinMark';

const BUTTON = 'components-button is-next-40px-default-size';
const REFRESH = { path: '/hypertyr/v1/connection/refresh', method: 'POST' };

// Because the lock sits inside many screens, it uses the global apiFetch.
const refresh = () =>
	window.wp?.apiFetch
		? window.wp.apiFetch( REFRESH )
		: Promise.reject( new Error( 'apiFetch unavailable' ) );

export function Action( { service } ) {
	const { canManage, urls } = boot();
	const [ busy, setBusy ] = useState( false );
	if ( ! canManage ) {
		return (
			<p className="hypertyr-service__hint">
				{ __(
					'A site administrator can connect this site to hypertyr.',
					'hypertyr'
				) }
			</p>
		);
	}
	if ( service === 'local' || service === 'reconnect' ) {
		return (
			<a
				href={ service === 'local' ? urls.connect : urls.overview }
				className={ `${ BUTTON } is-primary hypertyr-service__action` }
				data-hypertyr-track={ `service.${ service }` }
			>
				{ service === 'local'
					? __( 'Connect with hypertyr', 'hypertyr' )
					: __( 'Connect again', 'hypertyr' ) }
			</a>
		);
	}
	const retry = () => {
		setBusy( true );
		refresh()
			.then( updateBoot, () => undefined )
			.finally( () => setBusy( false ) );
	};
	return (
		<button
			type="button"
			onClick={ retry }
			disabled={ busy }
			aria-busy={ busy }
			className={ `${ BUTTON } is-secondary hypertyr-service__action${
				busy ? ' is-busy' : ''
			}` }
			data-hypertyr-track="service.retry"
		>
			{ __( 'Check connection', 'hypertyr' ) }
		</button>
	);
}

function Signal() {
	return (
		<span className="hypertyr-service__signal" aria-hidden="true">
			<PinMark className="hypertyr-service__mark" />
		</span>
	);
}

export function useService() {
	const [ service, setService ] = useState( serviceOf( boot().connection ) );
	useEffect(
		() =>
			subscribe( ( state ) =>
				setService( serviceOf( state.connection ) )
			),
		[]
	);
	return service;
}

// Because every backend feature shares one locked grammar, none looks disabled.
export default function ServiceLock( {
	features,
	compact = false,
	action = true,
	service: forced,
} ) {
	const live = useService();
	const service = forced ?? live;
	const reason = stateLine( service );
	const titleId = useId();
	const items = features.map( ( key ) => FEATURES[ key ] ).filter( Boolean );
	const classes = [
		'hypertyr-service',
		`hypertyr-service--${ service }`,
		compact && 'hypertyr-service--compact',
	]
		.filter( Boolean )
		.join( ' ' );
	return (
		<section className={ classes } aria-labelledby={ titleId }>
			<Signal />
			<div className="hypertyr-service__body">
				<ul className="hypertyr-service__list">
					{ items.map( ( item, index ) => (
						<li
							key={ item.name }
							className="hypertyr-service__item"
						>
							<span
								id={ index === 0 ? titleId : undefined }
								className="hypertyr-service__name"
							>
								{ item.name }
							</span>
							<span className="hypertyr-service__does">
								{ item.does }
							</span>
						</li>
					) ) }
				</ul>
				{ action && reason && (
					<p className="hypertyr-service__state">
						<span
							className="hypertyr-service__dot"
							aria-hidden="true"
						/>
						{ reason }
					</p>
				) }
			</div>
			{ action && <Action service={ service } /> }
		</section>
	);
}
