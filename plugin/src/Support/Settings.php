<?php

declare(strict_types=1);

namespace Hypertyr\Support;

use Hypertyr\Analytics\Analytics;
use Hypertyr\Analytics\Reporter;
use Hypertyr\Authorship\Authorship;
use Hypertyr\Authorship\ProtectionMode;
use Hypertyr\Authorship\Rights;
use Hypertyr\Connection\Account;
use Hypertyr\Jobs\Jobs;
use Hypertyr\Label\LabelKind;
use Hypertyr\Label\Placement;
use Hypertyr\Protect\AiProtection;
use Hypertyr\Protect\MatchingBudget;
use Hypertyr\Protect\PrivateCopies;
use Hypertyr\Protect\ProtectionService;

/**
 * @phpstan-type SettingsMap array{size: int, corner: string, opacity: int, variant: string, watermark: bool, pill_wording: string, auto_test: bool, test_role: 'administrators'|'editors'|'uploaders', qr: bool, popover_items: list<string>, download_protection: string, company: string, copyright_notice: bool, credit_role: string, ai_protection: string, delete_originals: bool, upload_wizard: bool, signed_c2pa_declaration: bool, declarant_role: string, invisible_mark: bool, analytics_site: bool, analytics_interaction: bool, matching_batch_limit: int, matching_monthly_limit: int, matching_auto_fingerprint: bool}
 * @phpstan-type PlacementMap array{corner: string, size: int, opacity: int, variant: string, watermark: bool, kind: string, wording: string}
 */
final class Settings {

	public const OPTION              = 'hypertyr_settings';
	public const POPOVER_ITEMS       = Account::POPOVER_ITEMS;
	public const CREDIT_COMPANY      = 'company';
	public const CREDIT_CREATOR      = 'creator';
	public const CREDIT_ROLES        = array( self::CREDIT_COMPANY, self::CREDIT_CREATOR );
	public const DECLARANT_CREATOR   = 'creator';
	public const DECLARANT_PUBLISHER = 'publisher';
	public const DECLARANT_ROLES     = array( self::DECLARANT_CREATOR, self::DECLARANT_PUBLISHER );
	public const TEST_ROLES          = array(
		'administrators' => 'manage_options',
		'editors'        => 'edit_others_posts',
		'uploaders'      => 'upload_files',
	);

	private const PLACEMENT_KEYS = array( 'corner', 'size', 'opacity', 'variant', 'watermark' );

	// Because only download protection rebuilds local copies without remote replay.
	private const COPY_KEYS = array(
		'download_protection' => true,
	);

	/** @return SettingsMap */
	public static function defaults(): array {
		return array(
			'size'                    => Placement::SIZE_DEFAULT,
			'corner'                  => Placement::CORNER_DEFAULT,
			'opacity'                 => 100,
			'variant'                 => 'auto',
			'watermark'               => true,
			'pill_wording'            => Placement::LABEL_WORDS,
			'auto_test'               => false,
			'test_role'               => 'editors',
			'qr'                      => true,
			'popover_items'           => self::POPOVER_ITEMS,
			'download_protection'     => ProtectionMode::DEFAULT->value,
			'company'                 => '',
			'copyright_notice'        => false,
			'credit_role'             => self::CREDIT_COMPANY,
			'ai_protection'           => AiProtection::Off->value,
			'delete_originals'        => false,
			'upload_wizard'           => true,
			'signed_c2pa_declaration' => false,
			'declarant_role'          => self::DECLARANT_CREATOR,
			'invisible_mark'          => false,
			'analytics_site'          => false,
			'analytics_interaction'   => false,
		) + self::matching_defaults();
	}

	/** @return SettingsMap */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		return self::sanitize( array_merge( self::defaults(), is_array( $stored ) ? $stored : array() ) );
	}

	public static function get( string $key ): mixed {
		return self::all()[ $key ] ?? null;
	}

	/**
	 * @param array<mixed> $input
	 * @return SettingsMap
	 */
	public static function save( array $input, string $apply_to = 'new', bool $publish_policy = false ): array {
		$before = self::all();
		if ( $publish_policy ) {
			// Read live values because reconnecting can leave stale settings.
			if ( isset( $input['download_protection'] ) ) {
				$before['download_protection'] = ProtectionMode::current()->value;
			}
			if ( isset( $input['ai_protection'] ) ) {
				$before['ai_protection'] = AiProtection::current()->value;
			}
		}
		$clean    = self::sanitize( array_merge( $before, array_intersect_key( $input, self::defaults() ) ) );
		$changed  = self::credit( $before ) !== self::credit( $clean );
		$previous = $changed && 'all' !== $apply_to ? Rights::site() : null;
		if ( $publish_policy ) {
			ProtectionService::settings( $input );
		}
		if ( null !== $previous ) {
			Rights::freeze_missing( $previous );
		}
		update_option( self::OPTION, $clean );
		if ( $before['analytics_site'] && ! $clean['analytics_site'] ) {
			Reporter::forget();
		}
		Analytics::settings_changed( $before, $clean );
		delete_transient( Authorship::SUGGESTIONS_TRANSIENT );
		if ( $changed && 'all' === $apply_to ) {
			Rights::rewrite_labelled();
		}
		if ( ( $changed && 'all' === $apply_to ) || array_intersect_key( $before, self::COPY_KEYS ) !== array_intersect_key( $clean, self::COPY_KEYS ) ) {
			Jobs::schedule_credit_render( null );
		}
		if ( $publish_policy && isset( $input['download_protection'] ) && ProtectionMode::Open !== ProtectionMode::current() ) {
			PrivateCopies::retire_public( ProtectionMode::Open->value === $before['download_protection'] );
		}
		return $clean;
	}

	/**
	 * @param array<mixed> $input
	 * @return SettingsMap
	 */
	public static function sanitize( array $input ): array {
		$defaults = self::defaults();
		return array(
			'size'                    => self::clamp( self::int_val( $input['size'] ?? null, $defaults['size'] ), Placement::SIZE_MIN, Placement::SIZE_MAX ),
			'corner'                  => self::one_of( $input['corner'] ?? '', Placement::CORNERS, $defaults['corner'] ),
			'opacity'                 => self::clamp( self::int_val( $input['opacity'] ?? null, $defaults['opacity'] ), Placement::OPACITY_MIN, 100 ),
			'variant'                 => self::one_of( $input['variant'] ?? '', Placement::VARIANTS, $defaults['variant'] ),
			'watermark'               => ! empty( $input['watermark'] ),
			'pill_wording'            => self::one_of( $input['pill_wording'] ?? '', array_keys( Placement::WORDINGS ), $defaults['pill_wording'] ),
			'auto_test'               => ! empty( $input['auto_test'] ),
			'test_role'               => self::test_role( $input['test_role'] ?? '', $defaults['test_role'] ),
			'qr'                      => ! empty( $input['qr'] ),
			'popover_items'           => self::popover_items( $input['popover_items'] ?? array() ),
			'download_protection'     => self::one_of( $input['download_protection'] ?? '', ProtectionMode::values(), $defaults['download_protection'] ),
			'company'                 => self::name( $input['company'] ?? '' ),
			'copyright_notice'        => ! empty( $input['copyright_notice'] ),
			'credit_role'             => self::one_of( $input['credit_role'] ?? '', self::CREDIT_ROLES, $defaults['credit_role'] ),
			'ai_protection'           => self::one_of( $input['ai_protection'] ?? '', AiProtection::values(), $defaults['ai_protection'] ),
			'delete_originals'        => ! empty( $input['delete_originals'] ),
			'upload_wizard'           => ! empty( $input['upload_wizard'] ),
			'signed_c2pa_declaration' => ! empty( $input['signed_c2pa_declaration'] ),
			'declarant_role'          => self::one_of( $input['declarant_role'] ?? '', self::DECLARANT_ROLES, $defaults['declarant_role'] ),
			'invisible_mark'          => ! empty( $input['signed_c2pa_declaration'] ) && ! empty( $input['invisible_mark'] ),
			'analytics_site'          => ! empty( $input['analytics_site'] ),
			// Because every interaction batch carries the site record, it needs both.
			'analytics_interaction'   => ! empty( $input['analytics_site'] ) && ! empty( $input['analytics_interaction'] ),
		) + self::sanitize_matching( $input );
	}

	public static function test_capability(): string {
		return self::TEST_ROLES[ self::all()['test_role'] ];
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return PlacementMap
	 */
	public static function placement( LabelKind $kind, array $overrides = array() ): array {
		$values = self::sanitize( array_merge( self::all(), array_intersect_key( $overrides, array_flip( self::PLACEMENT_KEYS ) ) ) );
		// Because the wording is one site setting that no single image overrides.
		return array(
			'corner'    => $values['corner'],
			'size'      => $values['size'],
			'opacity'   => $values['opacity'],
			'variant'   => $values['variant'],
			'watermark' => $values['watermark'],
			'kind'      => $kind->value,
			'wording'   => $values['pill_wording'],
		);
	}

	/** @return array{matching_batch_limit: int, matching_monthly_limit: int, matching_auto_fingerprint: bool} */
	private static function matching_defaults(): array {
		return array(
			'matching_batch_limit'      => MatchingBudget::DEFAULT_BATCH_LIMIT,
			'matching_monthly_limit'    => MatchingBudget::DEFAULT_MONTHLY_LIMIT,
			'matching_auto_fingerprint' => false,
		);
	}

	/**
	 * @param array<mixed> $input
	 * @return array{matching_batch_limit: int, matching_monthly_limit: int, matching_auto_fingerprint: bool}
	 */
	private static function sanitize_matching( array $input ): array {
		$batch_limit   = self::clamp( self::int_val( $input['matching_batch_limit'] ?? null, MatchingBudget::DEFAULT_BATCH_LIMIT ), MatchingBudget::MIN_BATCH_LIMIT, MatchingBudget::MAX_BATCH_LIMIT );
		$monthly_limit = self::clamp( self::int_val( $input['matching_monthly_limit'] ?? null, MatchingBudget::DEFAULT_MONTHLY_LIMIT ), 0, MatchingBudget::MAX_MONTHLY_LIMIT );
		return array(
			'matching_batch_limit'      => $batch_limit,
			'matching_monthly_limit'    => $monthly_limit,
			// Because automatic fingerprinting requires a positive monthly allowance.
			'matching_auto_fingerprint' => $monthly_limit > 0 && ! empty( $input['matching_auto_fingerprint'] ),
		);
	}

	// Because pictures and site both reserve, a move between them keeps snapshots.
	/**
	 * @param SettingsMap $settings
	 * @return array{0: string, 1: string, 2: bool, 3: bool}
	 */
	private static function credit( array $settings ): array {
		return array(
			$settings['company'],
			$settings['credit_role'],
			$settings['copyright_notice'],
			AiProtection::Off->value !== $settings['ai_protection'],
		);
	}

	/**
	 * @param 'administrators'|'editors'|'uploaders' $fallback
	 * @return 'administrators'|'editors'|'uploaders'
	 */
	private static function test_role( mixed $value, string $fallback ): string {
		return is_string( $value ) && array_key_exists( $value, self::TEST_ROLES ) ? $value : $fallback;
	}

	/** @return list<string> */
	private static function popover_items( mixed $raw ): array {
		$items = is_array( $raw ) ? array_filter( $raw, 'is_string' ) : array();
		return array_values( array_intersect( self::POPOVER_ITEMS, $items ) );
	}

	/**
	 * @param list<string> $allowed
	 */
	private static function one_of( mixed $value, array $allowed, string $fallback ): string {
		return is_string( $value ) && in_array( $value, $allowed, true ) ? $value : $fallback;
	}

	private static function name( mixed $value ): string {
		return is_string( $value ) ? mb_substr( sanitize_text_field( $value ), 0, 160 ) : '';
	}

	private static function int_val( mixed $value, int $fallback ): int {
		return is_numeric( $value ) ? (int) $value : $fallback;
	}

	private static function clamp( int $value, int $min, int $max ): int {
		return max( $min, min( $max, $value ) );
	}
}
