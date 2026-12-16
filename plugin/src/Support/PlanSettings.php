<?php

declare(strict_types=1);

namespace Hypertyr\Support;

use Hypertyr\Authorship\ProtectionMode;
use Hypertyr\Connection\Account;
use Hypertyr\Protect\AiProtection;

final class PlanSettings {

	private const REQUIREMENTS = array(
		'ai_protection'             => 'protect',
		'matching_batch_limit'      => 'protect',
		'matching_monthly_limit'    => 'protect',
		'matching_auto_fingerprint' => 'protect',
		'download_protection'       => 'download_protection',
		'invisible_mark'            => 'mark',
		'auto_test'                 => 'auto_test',
		'test_role'                 => 'tests',
		'pill_wording'              => 'tests',
		'qr'                        => 'qr',
	);

	/** @param array<mixed> $input */
	public static function allows( Account $account, array $input ): bool {
		foreach ( array_intersect_key( self::REQUIREMENTS, $input ) as $capability ) {
			if ( ! $account->can( $capability ) ) {
				return false;
			}
		}
		return true;
	}

	/** @return array<string, mixed> */
	public static function visible( Account $account ): array {
		$settings                        = Settings::all();
		$settings['download_protection'] = ProtectionMode::current()->value;
		$settings['ai_protection']       = AiProtection::current()->value;
		$defaults                        = Settings::defaults();
		foreach ( self::REQUIREMENTS as $key => $capability ) {
			if ( ! $account->can( $capability ) ) {
				$settings[ $key ] = $defaults[ $key ];
			}
		}
		$settings['qr'] = $account->can( 'qr' ) && $settings['qr'];
		return $settings;
	}
}
