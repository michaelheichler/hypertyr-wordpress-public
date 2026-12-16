/* SPDX-License-Identifier: GPL-2.0-or-later */
import { addFilter } from '@wordpress/hooks';
import { registerBlockType } from '@wordpress/blocks';
import { createHigherOrderComponent } from '@wordpress/compose';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { PanelBody, SelectControl, ToggleControl } from '@wordpress/components';
import { useEffect } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import AttachmentPanel from './components/AttachmentPanel';
import startTracking from './lib/analytics';
import { applyTheme } from './lib/theme';
import './styles/admin.scss';
import './styles/panel.scss';
import './styles/suggest.scss';
import './styles/editor.scss';

function themeImagePanel( panel ) {
	if ( panel ) {
		applyTheme( panel, panel );
	}
}

function BlockAttachmentPanel( { id } ) {
	useEffect( () => {
		startTracking( 'editor' );
	}, [] );
	return <AttachmentPanel key={ id } id={ id } showBrand={ false } />;
}

const withHypertyrPanel = createHigherOrderComponent(
	( BlockEdit ) => ( props ) => {
		if ( props.name !== 'core/image' || ! props.attributes.id ) {
			return <BlockEdit { ...props } />;
		}
		return (
			<>
				<BlockEdit { ...props } />
				<InspectorControls>
					<PanelBody
						ref={ themeImagePanel }
						title={ __( 'hypertyr Label & Check', 'hypertyr' ) }
						initialOpen={ false }
						className="hypertyr-root hypertyr-block-panel"
					>
						<BlockAttachmentPanel id={ props.attributes.id } />
					</PanelBody>
				</InspectorControls>
			</>
		);
	},
	'withHypertyrPanel'
);

addFilter( 'editor.BlockEdit', 'hypertyr/image-panel', withHypertyrPanel );

function StatementEdit( { attributes, setAttributes } ) {
	const blockProps = useBlockProps( {
		className: `hypertyr-root hypertyr-statement-editor is-${ attributes.style }`,
	} );
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Display options', 'hypertyr' ) }>
					<SelectControl
						label={ __( 'Style', 'hypertyr' ) }
						value={ attributes.style }
						options={ [
							{
								value: 'card',
								label: __( 'Card', 'hypertyr' ),
							},
							{
								value: 'compact',
								label: __( 'Compact', 'hypertyr' ),
							},
						] }
						onChange={ ( style ) => setAttributes( { style } ) }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
					<ToggleControl
						label={ __( 'Show live image counts', 'hypertyr' ) }
						checked={ !! attributes.show_counts }
						onChange={ ( showCounts ) =>
							setAttributes( { show_counts: showCounts } )
						}
						__nextHasNoMarginBottom
					/>
				</PanelBody>
			</InspectorControls>
			<div { ...blockProps }>
				<strong>{ __( 'Image transparency', 'hypertyr' ) }</strong>
				<p>
					{ __(
						'Images published on this website are disclosed with visible origin Labels and embedded provenance metadata in accordance with EU AI Act Article 50.',
						'hypertyr'
					) }
				</p>
			</div>
		</>
	);
}

registerBlockType( 'hypertyr/statement', {
	apiVersion: 3,
	title: __( 'Image transparency statement', 'hypertyr' ),
	description: __(
		'Displays an EU AI Act image transparency notice with live site counts.',
		'hypertyr'
	),
	category: 'widgets',
	icon: 'shield',
	attributes: {
		style: { type: 'string', default: 'card' },
		show_counts: { type: 'boolean', default: true },
	},
	edit: StatementEdit,
	save: () => null,
} );
