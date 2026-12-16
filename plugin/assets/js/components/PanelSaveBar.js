/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button } from '@wordpress/components';

export default function PanelSaveBar( {
	count,
	keep,
	busy,
	onSave,
	onDiscard,
} ) {
	return (
		<div className="hypertyr-panel-save" data-count={ count }>
			<p className="hypertyr-panel-save__state">
				{ sprintf(
					/* translators:because plural forms vary, %d holds the number of changed fields */
					_n(
						'%d change is not saved yet.',
						'%d changes are not saved yet.',
						count,
						'hypertyr'
					),
					count
				) }
			</p>
			<div className="hypertyr-panel-save__actions">
				<Button
					variant="primary"
					data-hypertyr-track="panel.save"
					className={ `hypertyr-action${ keep ? ' is-keep' : '' }` }
					disabled={ !! busy }
					isBusy={ busy === 'save' }
					onClick={ onSave }
					__next40pxDefaultSize
				>
					{ keep
						? __( 'Keep this Label', 'hypertyr' )
						: __( 'Save', 'hypertyr' ) }
				</Button>
				<Button
					variant="tertiary"
					data-hypertyr-track="panel.discard"
					disabled={ !! busy }
					onClick={ onDiscard }
					__next40pxDefaultSize
				>
					{ __( 'Discard', 'hypertyr' ) }
				</Button>
			</div>
		</div>
	);
}
