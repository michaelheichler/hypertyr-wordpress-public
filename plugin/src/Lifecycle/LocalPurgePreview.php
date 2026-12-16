<?php

declare(strict_types=1);

namespace Hypertyr\Lifecycle;

use Hypertyr\Events\EventQueue;
use Hypertyr\Jobs\Jobs;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Media\DownloadRendition;
use Hypertyr\Media\RenderVersion;
use Hypertyr\Wizard\UploaderPreference;
use Hypertyr\Wizard\WizardSession;

final class LocalPurgePreview {

	private const COPY_INFIXES = array( '-hypertyr-big-', '-hypertyr-small-' );

	public const ATTACHMENT_META_KEYS = array(
		DownloadRendition::FILE,
		DownloadRendition::SMALL,
		RenderVersion::VERSION,
	);

	/**
	 * @return array<string, mixed>
	 */
	public static function site(): array {
		$attachment_ids = self::rendition_attachment_ids();
		$event_table    = self::table_exists( EventQueue::table() );
		return array(
			'site_id'  => get_current_blog_id(),
			'site_url' => home_url(),
			'remove'   => array(
				'post_meta_rows'          => self::count_post_meta_rows(),
				'post_meta_keys'          => self::post_meta_keys(),
				'labelled_attachments'    => self::count_labelled_attachments(),
				'download_copy_files'     => self::count_download_copies( $attachment_ids ),
				'attachment_meta_entries' => self::count_attachment_meta_entries( $attachment_ids ),
				'options'                 => self::hypertyr_options(),
				'transients'              => self::count_transients(),
				'locks'                   => self::count_locks(),
				'user_meta_rows'          => self::count_user_meta_rows(),
				'cron_hooks'              => UninstallRetention::scheduled_hypertyr_cron_hooks(),
				'action_scheduler'        => self::count_action_scheduler_rows(),
				'event_queue_table'       => $event_table,
				'event_queue_rows'        => $event_table ? self::count_table_rows( EventQueue::table() ) : 0,
			),
			'preserve' => array(
				'original_media_files'     => true,
				'core_attachment_metadata' => true,
				'foreign_plugin_data'      => true,
				'other_multisite_tenants'  => true,
			),
		);
	}

	/**
	 * @return list<int>
	 */
	public static function rendition_attachment_ids(): array {
		global $wpdb;
		$raw = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT DISTINCT post_id FROM %i WHERE meta_key = %s OR ( meta_key = %s AND meta_value LIKE %s )',
				$wpdb->postmeta,
				AttachmentState::LABEL_META,
				'_wp_attachment_metadata',
				'%' . $wpdb->esc_like( 'hypertyr_' ) . '%'
			)
		);
		$ids = array();
		foreach ( $raw as $post_id ) {
			if ( is_numeric( $post_id ) ) {
				$ids[] = (int) $post_id;
			}
		}
		return $ids;
	}

	/**
	 * @param array<int|string, mixed> $meta
	 */
	public static function has_hypertyr_attachment_meta( array $meta ): bool {
		foreach ( self::ATTACHMENT_META_KEYS as $key ) {
			if ( array_key_exists( $key, $meta ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param list<int> $attachment_ids
	 */
	private static function count_download_copies( array $attachment_ids ): int {
		$count = 0;
		foreach ( $attachment_ids as $attachment_id ) {
			$count += count( self::copy_files_for( $attachment_id ) );
		}
		return $count;
	}

	/**
	 * @param list<int> $attachment_ids
	 */
	private static function count_attachment_meta_entries( array $attachment_ids ): int {
		$count = 0;
		foreach ( $attachment_ids as $attachment_id ) {
			$meta = wp_get_attachment_metadata( $attachment_id, true );
			if ( is_array( $meta ) && self::has_hypertyr_attachment_meta( $meta ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * @return list<string>
	 */
	private static function copy_files_for( int $attachment_id ): array {
		$attached = self::attachment_path( $attachment_id );
		if ( '' === $attached ) {
			return array();
		}
		$dir     = dirname( $attached );
		$entries = is_dir( $dir ) ? scandir( $dir ) : false;
		if ( ! is_array( $entries ) ) {
			return array();
		}
		$stem     = pathinfo( $attached, PATHINFO_FILENAME );
		$prefixes = array_map( static fn ( string $infix ): string => $stem . $infix, self::COPY_INFIXES );
		$matches  = array();
		foreach ( $entries as $name ) {
			if ( self::matches_any_prefix( $name, $prefixes ) ) {
				$matches[] = $dir . '/' . $name;
			}
		}
		return $matches;
	}

	private static function attachment_path( int $attachment_id ): string {
		$attached = (string) get_attached_file( $attachment_id, true );
		if ( '' !== $attached ) {
			return $attached;
		}
		$relative = get_post_meta( $attachment_id, '_wp_attached_file', true );
		$basedir  = (string) ( wp_upload_dir()['basedir'] ?? '' );
		return is_string( $relative ) && '' !== $relative && '' !== $basedir
			? trailingslashit( $basedir ) . ltrim( $relative, '/' )
			: '';
	}

	/**
	 * @param list<string> $prefixes
	 */
	private static function matches_any_prefix( string $name, array $prefixes ): bool {
		foreach ( $prefixes as $prefix ) {
			if ( str_starts_with( $name, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	private static function count_post_meta_rows(): int {
		global $wpdb;
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE meta_key LIKE %s',
				$wpdb->postmeta,
				$wpdb->esc_like( '_hypertyr_' ) . '%'
			)
		);
	}

	/**
	 * @return list<string>
	 */
	private static function post_meta_keys(): array {
		global $wpdb;
		$raw = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT DISTINCT meta_key FROM %i WHERE meta_key LIKE %s',
				$wpdb->postmeta,
				$wpdb->esc_like( '_hypertyr_' ) . '%'
			)
		);
		return self::sorted_strings( $raw );
	}

	private static function count_labelled_attachments(): int {
		global $wpdb;
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT COUNT(DISTINCT post_id) FROM %i WHERE meta_key = %s',
				$wpdb->postmeta,
				AttachmentState::LABEL_META
			)
		);
	}

	/**
	 * @return list<string>
	 */
	private static function hypertyr_options(): array {
		global $wpdb;
		$raw = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT option_name FROM %i WHERE option_name LIKE %s AND option_name NOT LIKE %s',
				$wpdb->options,
				$wpdb->esc_like( 'hypertyr_' ) . '%',
				$wpdb->esc_like( 'hypertyr_lock_' ) . '%'
			)
		);
		return self::sorted_strings( $raw );
	}

	private static function count_transients(): int {
		global $wpdb;
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE option_name LIKE %s',
				$wpdb->options,
				$wpdb->esc_like( '_transient_hypertyr_' ) . '%'
			)
		);
	}

	private static function count_locks(): int {
		global $wpdb;
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE option_name LIKE %s',
				$wpdb->options,
				$wpdb->esc_like( 'hypertyr_lock_' ) . '%'
			)
		);
	}

	private static function count_user_meta_rows(): int {
		global $wpdb;
		$prefix = $wpdb->get_blog_prefix();
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE meta_key IN (%s, %s)',
				$wpdb->usermeta,
				$prefix . WizardSession::OPTION,
				$prefix . UploaderPreference::OPTION
			)
		);
	}

	private static function count_action_scheduler_rows(): int {
		global $wpdb;
		$actions = $wpdb->prefix . 'actionscheduler_actions';
		$groups  = $wpdb->prefix . 'actionscheduler_groups';
		if ( ! self::table_exists( $actions ) || ! self::table_exists( $groups ) ) {
			return 0;
		}
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i a INNER JOIN %i g ON g.group_id = a.group_id WHERE a.hook LIKE %s AND g.slug = %s',
				$actions,
				$groups,
				$wpdb->esc_like( Jobs::GROUP . '_' ) . '%',
				Jobs::GROUP
			)
		);
	}

	private static function table_exists( string $table ): bool {
		global $wpdb;
		$found = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) )
		);
		return $table === $found;
	}

	private static function count_table_rows( string $table ): int {
		global $wpdb;
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table )
		);
	}

	/**
	 * @param array<int, mixed> $values
	 * @return list<string>
	 */
	private static function sorted_strings( array $values ): array {
		$items = array();
		foreach ( $values as $value ) {
			if ( is_string( $value ) ) {
				$items[] = $value;
			}
		}
		sort( $items );
		return $items;
	}
}
