/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Notice } from '@wordpress/components';
import { fetchDuplicates } from '../lib/api';
import { boot } from '../lib/boot';
import ImageMatching from './ImageMatching';

const MAX_SHOWN = 3;

const matchLabel = ( kind ) =>
	( {
		exact: __( 'Same image', 'hypertyr' ),
		reencoded: __( 'Resized copy', 'hypertyr' ),
		cropped: __( 'Cropped copy', 'hypertyr' ),
	} )[ kind ] ?? __( 'Matching image', 'hypertyr' );

export default function DuplicateNotice( { id, data } ) {
	const paid = boot()?.capabilities?.protect === true;
	if (
		! id ||
		! data?.supported ||
		( ! paid && ( data.label || data.test || data.attempt ) )
	) {
		return null;
	}
	return <DuplicateLookup key={ id } id={ id } paid={ paid } />;
}

function DuplicateLookup( { id, paid } ) {
	const [ snapshot, setSnapshot ] = useState( null );

	useEffect( () => {
		let cancelled = false;
		Promise.resolve( fetchDuplicates( id ) )
			.then( ( response ) => {
				if ( ! cancelled ) {
					setSnapshot( response );
				}
			} )
			.catch( () => {
				if ( ! cancelled ) {
					setSnapshot( null );
				}
			} );
		return () => {
			cancelled = true;
		};
	}, [ id ] );

	return (
		<>
			{ paid && snapshot?.available === true && (
				<ImageMatching
					id={ id }
					snapshot={ snapshot }
					onResult={ setSnapshot }
				/>
			) }
			<MatchList
				matches={
					Array.isArray( snapshot?.matches )
						? snapshot.matches.slice( 0, MAX_SHOWN )
						: []
				}
			/>
		</>
	);
}

function MatchList( { matches } ) {
	if ( matches.length === 0 ) {
		return null;
	}

	const hasCheckedMatch = matches.some( ( item ) => item.checked );

	return (
		<Notice
			status="info"
			isDismissible={ false }
			className="hypertyr-duplicates"
		>
			<p className="hypertyr-duplicates__lead">
				{ hasCheckedMatch
					? __(
							'A matching checked image already exists in the Media Library.',
							'hypertyr'
					  )
					: __(
							'A matching image already exists in the Media Library.',
							'hypertyr'
					  ) }
			</p>
			<ul className="hypertyr-duplicates__list">
				{ matches.map( ( item ) => {
					const name =
						item.title?.trim() ||
						sprintf(
							/* translators:because word order varies, %d holds the attachment ID */
							__( 'Image #%d', 'hypertyr' ),
							item.attachment_id
						);
					return (
						<li
							key={ item.attachment_id }
							className="hypertyr-duplicates__item"
						>
							{ item.edit_url ? (
								<a href={ item.edit_url }>{ name }</a>
							) : (
								<span>{ name }</span>
							) }
							<span className="hypertyr-duplicates__kind">
								{ matchLabel( item.kind ) }
							</span>
						</li>
					);
				} ) }
			</ul>
		</Notice>
	);
}
