const config = require( '@wordpress/scripts/config/webpack.config' );
const { BannerPlugin, Compilation } = require( 'webpack' );

const notice =
	'/* SPDX-License-Identifier: GPL-2.0-or-later */';
module.exports = {
	...config,
	plugins: [
		...config.plugins,
		new BannerPlugin( {
			banner: notice,
			raw: true,
			include: /\.(?:js|css)$/,
			stage: Compilation.PROCESS_ASSETS_STAGE_SUMMARIZE,
		} ),
	],
	output: {
		...config.output,
		clean: { keep: /^(fonts|images)\/|^\.craft-rules\.yml$/ },
	},
};
