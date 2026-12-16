/* SPDX-License-Identifier: GPL-2.0-or-later */
import { Fragment } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { LockedNotice } from './Notices';
import { groupAnchor, settingsGroups } from './settingsGroups';

const LOCKED = [ 'revoked', 'key_unreadable' ];

function Group( { group } ) {
	const anchor = groupAnchor( group.id );
	const classes = group.repeatsTitle
		? 'hypertyr-group hypertyr-group--repeats-title'
		: 'hypertyr-group';
	return (
		<section
			id={ anchor }
			className={ classes }
			aria-labelledby={ `${ anchor }-title` }
		>
			<h2 id={ `${ anchor }-title` } className="hypertyr-group__title">
				{ group.heading ?? group.title }
			</h2>
			{ group.render() }
		</section>
	);
}

export default function SettingsView( { state } ) {
	const { connection, urls } = state;
	const toOverview = [
		{ label: __( 'Open Overview', 'hypertyr' ), url: urls.overview },
	];
	const groups = settingsGroups( state );
	let lastSection = '';
	return (
		<>
			{ LOCKED.includes( connection.state ) && (
				<LockedNotice
					state={ connection.state }
					actions={ toOverview }
				/>
			) }
			{ groups.map( ( group ) => {
				const showDivider =
					Boolean( group.sectionTitle ) &&
					group.section !== lastSection;
				const showRule =
					Boolean( group.sectionRule ) &&
					group.section !== lastSection;
				lastSection = group.section ?? '';
				return (
					<Fragment key={ group.id }>
						{ showDivider && (
							<div
								className="hypertyr-section-divider"
								data-section={ group.section }
							>
								<span>{ group.sectionTitle }</span>
							</div>
						) }
						{ showRule && (
							<hr
								className="hypertyr-section-rule"
								data-section={ group.section }
							/>
						) }
						<Group group={ group } />
					</Fragment>
				);
			} ) }
		</>
	);
}
