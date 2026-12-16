/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';

const PARAM = 'hypertyr_view';
const FILTER_ID = 'hypertyr-view-filter';

const labelFilters = ( Filters ) =>
	Filters.extend( {
		id: FILTER_ID,
		createFilters() {
			this.filters = {
				all: {
					text: __( 'All Labels', 'hypertyr' ),
					props: { [ PARAM ]: null },
					priority: 10,
				},
				unlabelled: {
					text: __( 'Unlabelled', 'hypertyr' ),
					props: { [ PARAM ]: 'unlabelled' },
					priority: 20,
				},
			};
		},
	} );

// Because the grid renders on jQuery ready, after this patch.
export default function addUnlabelledFilter( media = window.wp?.media ) {
	const Browser = media?.view?.AttachmentsBrowser;
	const Filters = media?.view?.AttachmentFilters;
	if ( ! Browser || ! Filters ) {
		return;
	}
	const LabelFilters = labelFilters( Filters );
	const createToolbar = Browser.prototype.createToolbar;
	Browser.prototype.createToolbar = function ( ...args ) {
		createToolbar.apply( this, args );
		if ( ! this.controller.isModeActive( 'grid' ) ) {
			return;
		}
		this.toolbar.set(
			'hypertyrLabelFilterLabel',
			new media.view.Label( {
				value: __( 'Filter by Label', 'hypertyr' ),
				attributes: { for: FILTER_ID },
				priority: -75,
			} ).render()
		);
		this.toolbar.set(
			'hypertyrLabelFilter',
			new LabelFilters( {
				controller: this.controller,
				model: this.collection.props,
				priority: -75,
			} ).render()
		);
	};
}
