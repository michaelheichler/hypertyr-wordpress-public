<?php

declare(strict_types=1);

namespace Hypertyr\Wizard;

final class WizardSession {

	public const OPTION       = 'hypertyr_wizard';
	public const SESSION_META = '_hypertyr_wizard_session';
	public const PARAM        = 'hypertyr_wizard';
	private const LIFETIME    = DAY_IN_SECONDS;

	private function __construct(
		public readonly int $user_id,
		public readonly string $id,
		public readonly int $started_at
	) {}

	public static function register(): void {
		add_action( 'rest_after_insert_attachment', array( self::class, 'join' ), 10, 3 );
	}

	public static function current( int $user_id ): ?self {
		$stored = get_user_option( self::OPTION, $user_id );
		if ( ! is_array( $stored ) || ! is_string( $stored['id'] ?? null ) || '' === $stored['id'] ) {
			return null;
		}
		$raw_started = $stored['started_at'] ?? 0;
		$started_at  = is_int( $raw_started ) || is_numeric( $raw_started ) ? (int) $raw_started : 0;
		$session     = new self( $user_id, $stored['id'], $started_at );
		if ( $started_at <= time() - self::LIFETIME && ! array_filter( $session->image_ids(), static fn ( int $id ): bool => WizardChecks::RUNNING === WizardChecks::state( $id ) ) ) {
			return null;
		}
		return $session;
	}

	// Hide the pin when inactive because the Unlabelled filter replaces it.
	public static function for_pin( int $user_id ): ?self {
		return WizardAccess::wizard_active( $user_id ) ? self::current( $user_id ) : null;
	}

	public static function start( int $user_id ): self {
		$session = new self( $user_id, wp_generate_uuid4(), time() );
		update_user_option(
			$user_id,
			self::OPTION,
			array(
				'id'         => $session->id,
				'started_at' => $session->started_at,
			)
		);
		return $session;
	}

	public static function end( int $user_id ): void {
		delete_user_option( $user_id, self::OPTION );
	}

	// Because a shared record would lose parallel uploads.
	public static function join( \WP_Post $attachment, \WP_REST_Request $request, bool $creating ): void {
		$param   = $request->get_param( self::PARAM );
		$session = $creating && is_string( $param ) ? self::for_upload( $param ) : null;
		if ( null !== $session ) {
			update_post_meta( $attachment->ID, self::SESSION_META, $session->id );
		}
	}

	private static function for_upload( string $wanted ): ?self {
		$user_id = get_current_user_id();
		$session = WizardAccess::wizard_active( $user_id ) ? self::current( $user_id ) : null;
		return null !== $session && $session->id === $wanted ? $session : null;
	}

	public function contains( int $attachment_id ): bool {
		return 'attachment' === get_post_type( $attachment_id )
			&& (int) get_post_field( 'post_author', $attachment_id ) === $this->user_id
			&& get_post_meta( $attachment_id, self::SESSION_META, true ) === $this->id;
	}

	/**
	 * @return list<int>
	 */
	public function image_ids(): array {
		// Because whole posts prime the post and meta caches that every image check reads.
		$posts = get_posts(
			array(
				'post_type'              => 'attachment',
				'post_status'            => 'inherit',
				'author'                 => $this->user_id,
				'posts_per_page'         => -1,
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'   => self::SESSION_META,
						'value' => $this->id,
					),
				),
			)
		);
		$ids   = array_map( static fn ( \WP_Post|int $post ): int => $post instanceof \WP_Post ? $post->ID : $post, $posts );
		return array_values( array_filter( $ids, static fn ( int $id ): bool => current_user_can( 'edit_post', $id ) ) );
	}
}
