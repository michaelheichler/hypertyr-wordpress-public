<?php

declare(strict_types=1);

namespace Hypertyr\Connection;

final class Account {

	public const POPOVER_ITEMS = array( 'label', 'origin', 'date', 'verdict', 'signal', 'tested_at', 'qr', 'certificate' );
	public const SCOPE_INSPECT = 'wordpress:inspect';

	/**
	 * @param array<string, bool>              $features
	 * @param array<string, bool|list<string>> $capabilities
	 * @param array<string, mixed>|null        $trust
	 * @param array<string, mixed>|null        $notifications
	 * @param array<int, string>               $scopes
	 */
	public function __construct(
		public readonly string $site_id,
		public readonly string $email_masked,
		public readonly string $display_name,
		public readonly Quota $quota,
		public readonly array $features,
		public readonly string $tier = 'beta',
		public readonly array $capabilities = array(),
		public readonly int $prize_tests = 0,
		public readonly ?array $trust = null,
		public readonly bool $declarations_available = false,
		public readonly bool $wordpress_only = false,
		public readonly ?string $connection_verified_at = null,
		public readonly ?array $notifications = null,
		public readonly bool $beta_phase = true,
		public readonly array $scopes = array()
	) {}

	/** @param array<mixed> $site */
	public static function from_array( array $site ): self {
		$account        = self::array_field( $site, 'account' );
		$quota_raw      = self::array_field( $site, 'quota' );
		$prize_raw      = self::array_field( $site, 'prize' );
		$declarations   = self::array_field( $site, 'declarations' );
		$tier           = sanitize_key( self::str_value( $site['tier'] ?? ( $quota_raw['subscription_level'] ?? 'beta' ), 'beta' ) );
		$wordpress_only = ! empty( $site['wordpress_only'] ) || str_starts_with( $tier, 'wordpress_' ) || 'free' === $tier;
		$capabilities   = self::clean_capabilities( self::array_field( $site, 'capabilities' ), $tier, $wordpress_only );
		$features       = self::clean_features( self::array_field( $site, 'features' ), $capabilities );
		$verified_at    = self::optional_text( $site['connection_verified_at'] ?? null );
		$beta_phase     = array_key_exists( 'beta_phase', $site ) ? (bool) $site['beta_phase'] : true;
		$scopes         = self::parse_scopes( $site['scopes'] ?? ( $site['scope'] ?? null ) );
		return new self(
			sanitize_text_field( self::str_value( $site['connected_site_id'] ?? '' ) ),
			sanitize_text_field( self::str_value( $account['email_masked'] ?? '' ) ),
			sanitize_text_field( self::str_value( $account['display_name'] ?? '' ) ),
			Quota::from_array( $quota_raw ),
			$features,
			$tier,
			$capabilities,
			self::non_negative_int( $prize_raw['won_tests'] ?? 0 ),
			self::clean_trust( $site['trust'] ?? null ),
			! empty( $declarations['available'] ),
			$wordpress_only,
			$verified_at,
			self::clean_notifications( $site['notifications'] ?? null ),
			$beta_phase,
			$scopes
		);
	}

	public const LOCAL_POPOVER = array( 'label', 'origin', 'date' );

	// Because a site without Account declares Labels but reaches no service.
	public static function local(): self {
		return new self(
			'',
			'',
			'',
			Quota::from_array( array() ),
			array(
				'watermark' => false,
				'tests'     => false,
			),
			'local',
			array(
				'tests'               => false,
				'auto_test'           => false,
				'qr'                  => false,
				'protect'             => false,
				'download_protection' => false,
				'mark'                => false,
				'extended_cert'       => false,
				'popover'             => self::LOCAL_POPOVER,
			)
		);
	}

	/** @param array<mixed> $quota */
	public function with_quota( array $quota ): self {
		return new self( $this->site_id, $this->email_masked, $this->display_name, $this->quota->merge( $quota ), $this->features, $this->tier, $this->capabilities, $this->prize_tests, $this->trust, $this->declarations_available, $this->wordpress_only, $this->connection_verified_at, $this->notifications, $this->beta_phase, $this->scopes );
	}

	/** @param array<int, string> $scopes */
	public function with_scopes( array $scopes ): self {
		return new self( $this->site_id, $this->email_masked, $this->display_name, $this->quota, $this->features, $this->tier, $this->capabilities, $this->prize_tests, $this->trust, $this->declarations_available, $this->wordpress_only, $this->connection_verified_at, $this->notifications, $this->beta_phase, self::parse_scopes( $scopes ) );
	}

	public function allows( string $feature ): bool {
		return true === ( $this->features[ $feature ] ?? null );
	}

	public function can( string $capability ): bool {
		return ! empty( $this->capabilities[ $capability ] );
	}

	public function has_scope( string $scope ): bool {
		return in_array( $scope, $this->scopes, true );
	}

	public function can_match(): bool {
		return $this->can( 'protect' ) && $this->has_scope( self::SCOPE_INSPECT );
	}

	/** @return list<string> */
	public function popover_items(): array {
		$items = $this->capabilities['popover'] ?? array();
		return is_array( $items ) ? $items : array();
	}

	/** @return array<int, string> */
	public static function parse_scopes( mixed $raw ): array {
		if ( is_string( $raw ) ) {
			$parts = preg_split( '/\s+/', trim( $raw ) );
			$raw   = is_array( $parts ) ? $parts : array();
		}
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$clean = array();
		foreach ( $raw as $item ) {
			if ( ! is_string( $item ) ) {
				continue;
			}
			$scope = trim( sanitize_text_field( $item ) );
			if ( '' !== $scope && 1 === preg_match( '/^[a-z0-9:_-]+$/i', $scope ) ) {
				$clean[ $scope ] = $scope;
			}
		}
		return array_values( $clean );
	}

	/** @return array<string, mixed> */
	public function to_array(): array {
		return array(
			'connected_site_id'      => $this->site_id,
			'account'                => array(
				'email_masked' => $this->email_masked,
				'display_name' => $this->display_name,
			),
			'quota'                  => $this->quota->to_array(),
			'features'               => $this->features,
			'tier'                   => $this->tier,
			'capabilities'           => $this->capabilities,
			'prize'                  => array( 'won_tests' => $this->prize_tests ),
			'trust'                  => $this->trust,
			'declarations'           => array( 'available' => $this->declarations_available ),
			'wordpress_only'         => $this->wordpress_only,
			'connection_verified_at' => $this->connection_verified_at,
			'notifications'          => $this->notifications,
			'beta_phase'             => $this->beta_phase,
			'scopes'                 => $this->scopes,
		);
	}

	/** @return array<string, mixed>|null */
	public static function clean_notifications( mixed $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$override_raw = self::array_field( $raw, 'override' );
		$defaults_raw = self::array_field( $raw, 'account_defaults' );
		$mode         = 'custom' === ( $override_raw['mode'] ?? '' ) ? 'custom' : 'inherit';
		$sender       = self::optional_text( $raw['sender_address'] ?? null ) ?? 'noreply@hypertyr.de';
		$updated_at   = self::optional_text( $raw['consent_updated_at'] ?? null );
		return array(
			'site_id'            => sanitize_text_field( self::str_value( $raw['site_id'] ?? '' ) ),
			'override'           => array( 'mode' => $mode ) + self::clean_notification_flags( $override_raw ),
			'account_defaults'   => self::clean_notification_flags( $defaults_raw ),
			'sender_address'     => $sender,
			'consent_updated_at' => $updated_at,
		);
	}

	/** @return array<string, mixed>|null */
	private static function clean_trust( mixed $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$status    = sanitize_key( self::str_value( $raw['status'] ?? 'unverified', 'unverified' ) );
		$challenge = null;
		if ( is_array( $raw['pending_challenge'] ?? null ) ) {
			$c         = $raw['pending_challenge'];
			$challenge = array(
				'method'       => 'dns_txt',
				'domain_ascii' => sanitize_text_field( self::str_value( $c['domain_ascii'] ?? '' ) ),
				'record_name'  => sanitize_text_field( self::str_value( $c['record_name'] ?? '' ) ),
				'record_type'  => 'TXT',
				'record_value' => sanitize_text_field( self::str_value( $c['record_value'] ?? '' ) ),
				'expires_at'   => sanitize_text_field( self::str_value( $c['expires_at'] ?? '' ) ),
			);
		}
		return array(
			'status'            => in_array( $status, array( 'verified_control', 'expired', 'unverified' ), true ) ? $status : 'unverified',
			'method'            => is_string( $raw['method'] ?? null ) ? sanitize_key( $raw['method'] ) : null,
			'domain_ascii'      => is_string( $raw['domain_ascii'] ?? null ) ? sanitize_text_field( $raw['domain_ascii'] ) : null,
			'confirmed_at'      => is_string( $raw['confirmed_at'] ?? null ) ? sanitize_text_field( $raw['confirmed_at'] ) : null,
			'expires_at'        => is_string( $raw['expires_at'] ?? null ) ? sanitize_text_field( $raw['expires_at'] ) : null,
			'statement_en'      => sanitize_text_field( self::str_value( $raw['statement_en'] ?? '' ) ),
			'statement_de'      => sanitize_text_field( self::str_value( $raw['statement_de'] ?? '' ) ),
			'pending_challenge' => $challenge,
		);
	}

	// Older responses set watermark for every site, so also require the explicit MARK grant.
	/**
	 * @param array<mixed> $raw
	 * @param array<string, bool|list<string>> $capabilities
	 * @return array<string, bool>
	 */
	private static function clean_features( array $raw, array $capabilities ): array {
		$features = array();
		foreach ( $raw as $key => $value ) {
			if ( is_string( $key ) ) {
				$features[ $key ] = true === $value;
			}
		}
		$features['tests']     = true === ( $capabilities['tests'] ?? null );
		$features['watermark'] = ( $features['watermark'] ?? false ) && true === ( $capabilities['mark'] ?? null );
		return $features;
	}

	/**
	 * @param array<mixed> $raw
	 * @return array<string, bool|list<string>>
	 */
	private static function clean_capabilities( array $raw, string $tier, bool $wordpress_only ): array {
		if ( in_array( $tier, array( 'free', 'wordpress_free', 'local' ), true ) || array() === $raw ) {
			return self::local()->capabilities;
		}
		$tests   = true === ( $raw['tests'] ?? null );
		$premium = ! $wordpress_only || 'wordpress_premium' === $tier;
		$popover = array_filter( self::array_field( $raw, 'popover' ), 'is_string' );
		return array(
			'tests'               => $tests,
			'auto_test'           => $tests && true === ( $raw['auto_test'] ?? null ),
			'qr'                  => true === ( $raw['qr'] ?? null ),
			'protect'             => $premium && true === ( $raw['protect'] ?? null ),
			'download_protection' => true === ( $raw['download_protection'] ?? null ),
			'mark'                => $premium && true === ( $raw['mark'] ?? null ),
			'extended_cert'       => ! $wordpress_only && true === ( $raw['extended_cert'] ?? null ),
			'popover'             => array_values( array_intersect( self::POPOVER_ITEMS, $popover ) ),
		);
	}

	/**
	 * @param array<mixed> $raw
	 * @return array<string, bool>
	 */
	private static function clean_notification_flags( array $raw ): array {
		return array(
			'connection_push'  => ! empty( $raw['connection_push'] ),
			'connection_email' => array_key_exists( 'connection_email', $raw ) ? (bool) $raw['connection_email'] : true,
			'failures_push'    => array_key_exists( 'failures_push', $raw ) ? (bool) $raw['failures_push'] : true,
			'failures_email'   => array_key_exists( 'failures_email', $raw ) ? (bool) $raw['failures_email'] : true,
			'batch_push'       => array_key_exists( 'batch_push', $raw ) ? (bool) $raw['batch_push'] : true,
			'batch_email'      => array_key_exists( 'batch_email', $raw ) ? (bool) $raw['batch_email'] : true,
		);
	}

	/**
	 * @param array<mixed> $source
	 * @return array<mixed>
	 */
	private static function array_field( array $source, string $key ): array {
		return is_array( $source[ $key ] ?? null ) ? $source[ $key ] : array();
	}

	private static function str_value( mixed $value, string $fallback = '' ): string {
		if ( is_string( $value ) ) {
			return $value;
		}
		return is_int( $value ) || is_float( $value ) ? (string) $value : $fallback;
	}

	private static function optional_text( mixed $value ): ?string {
		return is_string( $value ) && '' !== trim( $value ) ? sanitize_text_field( $value ) : null;
	}

	private static function non_negative_int( mixed $value ): int {
		return is_int( $value ) || is_float( $value ) || is_numeric( $value ) ? max( 0, (int) $value ) : 0;
	}
}
