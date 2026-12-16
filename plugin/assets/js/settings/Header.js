/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';
import HypertyrLogo from '../components/HypertyrLogo';
import StatusChip from '../components/StatusChip';
import { boot } from '../lib/boot';

export default function Header( { connection, view = 'overview' } ) {
	const notificationsUrl = boot()?.urls?.notifications;
	const statusUrl = boot()?.urls?.status;
	return (
		<header className="hypertyr-header">
			<div className="hypertyr-header__brand">
				<HypertyrLogo className="hypertyr-header__logo" />
				<p className="hypertyr-header__product">
					{ __( 'AI Act Labels & DETECT by hypertyr', 'hypertyr' ) }
				</p>
			</div>
			<nav
				className="hypertyr-header__actions"
				aria-label={ __( 'hypertyr Settings', 'hypertyr' ) }
			>
				{ notificationsUrl && (
					<a
						className={ `hypertyr-header__nav-link${
							view === 'notifications' ? ' is-active' : ''
						}` }
						href={ notificationsUrl }
						aria-current={
							view === 'notifications' ? 'page' : undefined
						}
					>
						{ __( 'Notifications', 'hypertyr' ) }
					</a>
				) }
				{ statusUrl && (
					<a
						className={ `hypertyr-header__nav-link${
							view === 'status' ? ' is-active' : ''
						}` }
						href={ statusUrl }
						aria-current={ view === 'status' ? 'page' : undefined }
					>
						{ __( 'System status', 'hypertyr' ) }
					</a>
				) }
				<StatusChip connection={ connection } />
			</nav>
		</header>
	);
}
