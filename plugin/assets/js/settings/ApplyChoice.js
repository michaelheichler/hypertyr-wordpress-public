/* SPDX-License-Identifier: GPL-2.0-or-later */
import {
	createInterpolateElement,
	useEffect,
	useRef,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button } from '@wordpress/components';

// Because Credits and PROTECT both ask once which labelled images change.
export default function ApplyChoice( { count, prompt, onChoose } ) {
	const group = useRef( null );
	useEffect( () => group.current?.querySelector( 'button' )?.focus(), [] );
	return (
		<div
			ref={ group }
			className="hypertyr-apply"
			role="group"
			aria-labelledby="hypertyr-apply-prompt"
			data-count={ count }
		>
			<p id="hypertyr-apply-prompt" className="hypertyr-apply__prompt">
				{ createInterpolateElement( prompt, { b: <b /> } ) }
			</p>
			<div className="hypertyr-apply__actions">
				<Button
					variant="primary"
					data-apply="all"
					onClick={ () => onChoose( 'all' ) }
					__next40pxDefaultSize
				>
					{ __( 'Update all images', 'hypertyr' ) }
				</Button>
				<Button
					variant="secondary"
					data-apply="new"
					onClick={ () => onChoose( 'new' ) }
					__next40pxDefaultSize
				>
					{ __( 'Only new images', 'hypertyr' ) }
				</Button>
				<Button
					variant="tertiary"
					data-apply="cancel"
					onClick={ () => onChoose( null ) }
					__next40pxDefaultSize
				>
					{ __( 'Cancel', 'hypertyr' ) }
				</Button>
			</div>
		</div>
	);
}
