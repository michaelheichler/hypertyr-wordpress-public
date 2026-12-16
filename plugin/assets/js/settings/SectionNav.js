/* SPDX-License-Identifier: GPL-2.0-or-later */
import { Fragment } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { groupAnchor, settingsGroups } from './settingsGroups';

export default function SectionNav( { state } ) {
	const groups = settingsGroups( state );
	let lastSection = '';
	return (
		<nav
			className="hypertyr-card hypertyr-sections"
			aria-labelledby="hypertyr-sections-title"
		>
			<h2
				id="hypertyr-sections-title"
				className="hypertyr-sections__title"
			>
				{ __( 'On this page', 'hypertyr' ) }
			</h2>
			<ul className="hypertyr-sections__list">
				{ groups.map( ( group ) => {
					const showHeader =
						Boolean( group.sectionTitle ) &&
						group.section !== lastSection;
					const showSep =
						Boolean( group.sectionRule ) &&
						group.section !== lastSection;
					lastSection = group.section ?? '';
					return (
						<Fragment key={ group.id }>
							{ showHeader && (
								<li
									className="hypertyr-sections__heading"
									aria-hidden="true"
								>
									{ group.sectionTitle }
								</li>
							) }
							{ showSep && (
								<li
									className="hypertyr-sections__sep"
									aria-hidden="true"
								/>
							) }
							<li>
								<a href={ `#${ groupAnchor( group.id ) }` }>
									{ group.title }
								</a>
							</li>
						</Fragment>
					);
				} ) }
				<li className="hypertyr-sections__back">
					<a href={ state.urls.overview }>
						{ __( 'Overview', 'hypertyr' ) }
					</a>
				</li>
			</ul>
		</nav>
	);
}
