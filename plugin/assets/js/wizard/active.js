/* SPDX-License-Identifier: GPL-2.0-or-later */
import { boot } from '../lib/boot';

let coreUploaderChosen = false;

document.addEventListener( 'hypertyr:uploader-changed', ( event ) => {
	coreUploaderChosen = !! event.detail?.core;
} );

export const wizardActive = () =>
	!! boot().uploadWizard?.active && ! coreUploaderChosen;
