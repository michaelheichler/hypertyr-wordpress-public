/* SPDX-License-Identifier: GPL-2.0-or-later */
import { createRoot } from '@wordpress/element';
import domReady from '@wordpress/dom-ready';
import { __, _n, sprintf } from '@wordpress/i18n';
import AttachmentPanel from './components/AttachmentPanel';
import { fetchQuota, fetchState } from './lib/api';
import { bulkTestPlan } from './lib/quota';
import { quotaSentence } from './lib/quotaText';
import { applyTheme } from './lib/theme';
import { versionSource } from './lib/imageVersion';
import addUnlabelledFilter from './lib/unlabelledFilter';
import './styles/admin.scss';
import './styles/panel.scss';
import './styles/suggest.scss';

addUnlabelledFilter();

const roots = new Map();

const mount = ( node ) => {
	node.dataset.mounted = '1';
	node.addEventListener( 'change', ( event ) => event.stopPropagation() );
	node.addEventListener( 'keydown', ( event ) => {
		if ( event.key !== 'Escape' ) {
			event.stopPropagation();
		}
	} );
	applyTheme( node );
	const root = createRoot( node );
	roots.set( node, root );
	const id = Number( node.dataset.attachmentId );
	root.render( <AttachmentPanel key={ id } id={ id } /> );
};

const pruneDisconnected = () => {
	roots.forEach( ( root, node ) => {
		if ( ! node.isConnected ) {
			root.unmount();
			roots.delete( node );
		}
	} );
};

const scan = () => {
	pruneDisconnected();
	document
		.querySelectorAll( '.hypertyr-attachment:not([data-mounted])' )
		.forEach( mount );
};

const bustThumbnails = ( { id, version } ) => {
	window.wp?.media?.attachment?.( id )?.fetch();
	document
		.querySelectorAll(
			`[data-id="${ id }"] img, #post-${ id } img, #thumbnail-head-${ id } img`
		)
		.forEach( ( image ) => versionSource( image, version ) );
	// Because the modal preview carries no attachment ID, its panel names it.
	document.querySelectorAll( '.attachment-details' ).forEach( ( details ) => {
		const image = details.querySelector( '.details-image' );
		if (
			image &&
			details.querySelector(
				`.hypertyr-attachment[data-attachment-id="${ id }"]`
			)
		) {
			versionSource( image, version );
		}
	} );
};

const confirmText = ( count, { info, capped } ) => {
	const question = sprintf(
		/* translators:because plural forms vary, %d holds the selected images */
		_n(
			'Should %d Check start?',
			'Should %d Checks start?',
			count,
			'hypertyr'
		),
		count
	);
	const lines = [ question, quotaSentence( info ) ];
	if ( capped ) {
		lines.push(
			__( 'Images beyond the Quota stay unchecked.', 'hypertyr' )
		);
	}
	return lines.join( ' ' );
};

const confirmBar = ( count, plan, onConfirm ) => {
	const bar = document.createElement( 'div' );
	bar.className = 'notice notice-warning hypertyr-bulk-confirm';
	const text = document.createElement( 'p' );
	text.textContent = confirmText( count, plan );
	const label = document.createElement( 'label' );
	const publish = document.createElement( 'input' );
	publish.type = 'checkbox';
	publish.checked = true;
	label.append( publish, ' ', __( 'Publish Certificate', 'hypertyr' ) );
	const actions = document.createElement( 'p' );
	const confirm = document.createElement( 'button' );
	confirm.type = 'button';
	confirm.className = 'button button-primary';
	confirm.textContent = __( 'Run Checks', 'hypertyr' );
	confirm.disabled = plan.allowed < 1;
	confirm.addEventListener( 'click', () => onConfirm( publish.checked ) );
	const cancel = document.createElement( 'button' );
	cancel.type = 'button';
	cancel.className = 'button-link';
	cancel.textContent = __( 'Cancel', 'hypertyr' );
	cancel.addEventListener( 'click', () => bar.remove() );
	actions.append( confirm, ' ', cancel );
	bar.append( text, label, actions );
	return bar;
};

const bulkConfirm = () => {
	const form = document.getElementById( 'posts-filter' );
	form?.addEventListener( 'submit', async ( event ) => {
		const action = [
			...form.querySelectorAll(
				'select[name="action"], select[name="action2"]'
			),
		]
			.map( ( select ) => select.value )
			.find( ( value ) => value !== '-1' );
		const count = form.querySelectorAll(
			'input[name="media[]"]:checked'
		).length;
		if (
			action !== 'hypertyr_test' ||
			form.dataset.hypertyrConfirmed === '1' ||
			! count
		) {
			return;
		}
		event.preventDefault();
		document.querySelector( '.hypertyr-bulk-confirm' )?.remove();
		let quota;
		try {
			quota = await fetchQuota();
		} catch ( failure ) {
			const notice = document.createElement( 'div' );
			notice.className = 'notice notice-error hypertyr-bulk-confirm';
			const text = document.createElement( 'p' );
			text.textContent =
				failure?.message ||
				__(
					'The Quota could not be loaded. Checks were not started.',
					'hypertyr'
				);
			notice.append( text );
			form.before( notice );
			return;
		}
		const submit = ( publish ) => {
			const choice = document.createElement( 'input' );
			choice.type = 'hidden';
			choice.name = 'hypertyr_publish_certificate';
			choice.value = publish ? '1' : '0';
			form.append( choice );
			form.dataset.hypertyrConfirmed = '1';
			form.requestSubmit();
		};
		const bar = confirmBar( count, bulkTestPlan( quota, count ), submit );
		form.before( bar );
		bar.querySelector( 'button' ).focus();
	} );
};

const bulkProgress = () => {
	const notice = document.querySelector( '.hypertyr-bulk-notice' );
	const tick = async () => {
		const pending = ( await fetchState().catch( () => null ) )?.queue?.bulk;
		if ( ! pending ) {
			return;
		}
		const done = pending.labels + pending.tests === 0;
		notice.querySelector( 'p' ).textContent = done
			? __(
					'The queued work is done. A reload of the page shows every Label and Result.',
					'hypertyr'
				)
			: sprintf(
					/* translators:because order varies, %1$d holds Labels, %2$d Checks */
					__(
						'The queue is still running. %1$d Labels and %2$d Checks are waiting.',
						'hypertyr'
					),
					pending.labels,
					pending.tests
				);
		if ( ! done ) {
			window.setTimeout( tick, 5000 );
		}
	};
	if ( notice ) {
		window.setTimeout( tick, 3000 );
	}
};

domReady( () => {
	scan();
	let scheduled = false;
	const scheduleScan = () => {
		if ( scheduled ) {
			return;
		}
		scheduled = true;
		Promise.resolve().then( () => {
			scheduled = false;
			scan();
		} );
	};
	new window.MutationObserver( scheduleScan ).observe( document.body, {
		childList: true,
		subtree: true,
	} );
	document.addEventListener( 'hypertyr:image-changed', ( event ) =>
		bustThumbnails( event.detail )
	);
	bulkConfirm();
	bulkProgress();
} );
