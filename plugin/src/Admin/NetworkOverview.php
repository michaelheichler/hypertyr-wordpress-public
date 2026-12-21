<?php

declare(strict_types=1);

namespace Hypertyr\Admin;

use Hypertyr\Connection\Account;
use Hypertyr\Connection\Connection;
use Hypertyr\Connection\ConnectionStore;
use Hypertyr\Connection\Quota;

final class NetworkOverview {

	public const PER_PAGE           = 50;
	private const CREDITS_PER_CHECK = 2;

	public static function register(): void {
		add_action( 'network_admin_menu', array( self::class, 'menu' ) );
	}

	public static function menu(): void {
		add_submenu_page(
			'settings.php',
			__( 'hypertyr', 'hypertyr' ),
			__( 'hypertyr', 'hypertyr' ),
			'manage_network_options',
			'hypertyr-network',
			array( self::class, 'render' )
		);
	}

	/**
	 * @return list<array{name: string, url: string, admin: string, state: string, account: Account}>
	 */
	public static function rows( int $page ): array {
		$rows  = array();
		$sites = get_sites(
			array(
				'number' => self::PER_PAGE,
				'offset' => ( $page - 1 ) * self::PER_PAGE,
			)
		);
		foreach ( $sites as $site ) {
			$blog_id   = (int) $site->blog_id;
			$raw_data  = get_blog_option( $blog_id, ConnectionStore::OPTION, array() );
			$data      = is_array( $raw_data ) ? $raw_data : array();
			$name      = get_blog_option( $blog_id, 'blogname' );
			$home      = get_blog_option( $blog_id, 'home' );
			$site_data = $data['site'] ?? array();
			$rows[]    = array(
				'name'    => is_string( $name ) ? $name : '',
				'url'     => get_home_url( $blog_id ),
				'admin'   => get_admin_url( $blog_id, 'admin.php?page=' . SettingsPage::SLUG ),
				'state'   => Connection::state_of( $data, is_string( $home ) ? $home : '' )->value,
				'account' => Account::from_array( is_array( $site_data ) ? $site_data : array() ),
			);
		}
		return $rows;
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'Only network administrators may open this page.', 'hypertyr' ), 403 );
		}
		$page  = max( 1, isset( $_GET['paged'] ) && is_scalar( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$total = (int) get_sites( array( 'count' => true ) );
		echo '<div class="wrap hypertyr-network"><h1>' . esc_html__( 'hypertyr across the network', 'hypertyr' ) . '</h1>';
		echo '<p>' . esc_html__( 'Each site connects to its own hypertyr Account, and the settings page of that site sets up or changes the connection.', 'hypertyr' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Site', 'hypertyr' ), __( 'Connection', 'hypertyr' ), __( 'Account', 'hypertyr' ), __( 'Credits used', 'hypertyr' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( self::rows( $page ) as $row ) {
			self::render_row( $row );
		}
		echo '</tbody></table>';
		echo wp_kses_post(
			(string) paginate_links(
				array(
					'base'    => add_query_arg( 'paged', '%#%' ),
					'format'  => '',
					'current' => $page,
					'total'   => (int) ceil( $total / self::PER_PAGE ),
				)
			)
		);
		echo '</div>';
	}

	/**
	 * @param array{name: string, url: string, admin: string, state: string, account: Account} $row
	 */
	private static function render_row( array $row ): void {
		$quota = $row['account']->quota;
		$text  = self::quota_text( $quota );
		echo '<tr><td><a href="' . esc_url( $row['admin'] ) . '"><strong>' . esc_html( $row['name'] ) . '</strong></a><br><span class="description">' . esc_html( $row['url'] ) . '</span></td>';
		echo '<td>' . esc_html( self::state_name( $row['state'] ) ) . '</td>';
		echo '<td>' . esc_html( $row['account']->email_masked ) . '</td><td>' . esc_html( $text ) . '</td></tr>';
	}

	private static function quota_text( Quota $quota ): string {
		if ( $quota->contact_sales() ) {
			return __( 'The Marketing Department of hypertyr assigns this Quota on request.', 'hypertyr' );
		}
		if ( $quota->is_unlimited() ) {
			/* translators:because word order varies, %s holds credits used this period */
			return sprintf( __( 'Unlimited (Admin), %s used', 'hypertyr' ), self::quota_number( $quota->used() ) );
		}
		$limit = $quota->to_array()['limit'] ?? null;
		return ! is_int( $limit ) && ! is_float( $limit ) ? '' : sprintf( '%s / %s', self::quota_number( $quota->used() ), self::quota_number( $limit ) );
	}

	private static function quota_number( int|float $checks ): string {
		return number_format_i18n( $checks * self::CREDITS_PER_CHECK );
	}

	private static function state_name( string $state ): string {
		return match ( $state ) {
			'connected' => __( 'Connected', 'hypertyr' ),
			'grace' => __( 'Verification pending', 'hypertyr' ),
			'revoked' => __( 'Key revoked', 'hypertyr' ),
			'expired' => __( 'Verification overdue', 'hypertyr' ),
			'key_unreadable' => __( 'Reconnect required', 'hypertyr' ),
			default => __( 'Not connected', 'hypertyr' ),
		};
	}
}
