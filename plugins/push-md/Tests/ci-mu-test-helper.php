<?php
/**
 * Plugin Name: Push MD CI Test Helper (must-use)
 * Description: Shrinks the seeder's batch size, time budget, and tick
 *              reschedule delay so CI can verify that a multi-tick
 *              import really resumes correctly across cron runs. Drop
 *              this file in `wp-content/mu-plugins/` from the e2e
 *              workflow only.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_filter( 'push_md_seed_batch_size', static function () {
	return 5;
} );

// Zero-second budget forces budget_exhausted() to fire after every
// batch, so the seeder reschedules itself even if the host can run
// the whole thing in one tick.
add_filter( 'push_md_seed_time_budget_seconds', static function () {
	return 0.0;
} );

// Reschedule "in the future" with no delay so wp-cli's
// `cron event run --due-now` picks up the next tick on the very next
// invocation.
add_filter( 'push_md_seed_tick_reschedule_seconds', static function () {
	return 0;
} );

// WP-CLI 3 skips `cron event run --due-now` while the cron lock is held. Web
// cron takes that lock during setup, before any server runs that could release it.
defined( 'DISABLE_WP_CRON' ) || define( 'DISABLE_WP_CRON', true );
add_filter( 'pre_transient_doing_cron', '__return_zero' );

add_filter(
	'push_md_review_states',
	static function ( $states ) {
		$states['changes_requested'] = array(
			'label' => 'Changes requested',
		);

		return $states;
	}
);

add_action(
	'rest_api_init',
	static function () {
		register_rest_route(
			'push-md-test/v1',
			'/migrate-legacy-preview',
			array(
				'methods'             => 'POST',
				'permission_callback' => static function () {
					return current_user_can( 'manage_options' );
				},
				'callback'            => static function ( WP_REST_Request $request ) {
					$branch_name = sanitize_text_field( $request->get_param( 'branch' ) );
					update_option(
						'push_md_branch_previews',
						array(
							$branch_name => array(
								'branch'     => $branch_name,
								'owner'      => get_current_user_id(),
								'base_oid'   => str_repeat( 'a', 40 ),
								'tip_oid'    => str_repeat( 'b', 40 ),
								'created_at' => 1700000000,
								'updated_at' => 1700000100,
							),
						),
						false
					);
					Push_MD_Pull_Requests::migrate_legacy_branch_previews();

					$posts = get_posts(
						array(
							'post_type'      => Push_MD_Pull_Requests::POST_TYPE,
							'post_status'    => Push_MD_Pull_Requests::STATUS_ACTIVE,
							'posts_per_page' => 1,
							'meta_key'       => 'push_md_branch', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
							'meta_value'     => $branch_name, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
						)
					);
					$post  = empty( $posts ) ? null : $posts[0];

					return rest_ensure_response(
						array(
							'id'             => $post ? $post->ID : 0,
							'status'         => $post ? $post->post_status : '',
							'branch'         => $post ? get_post_meta( $post->ID, 'push_md_branch', true ) : '',
							'base_oid'       => $post ? get_post_meta( $post->ID, 'push_md_base_oid', true ) : '',
							'tip_oid'        => $post ? get_post_meta( $post->ID, 'push_md_tip_oid', true ) : '',
							'review_state'   => $post ? get_post_meta( $post->ID, 'push_md_review_state', true ) : '',
							'option_removed' => null === get_option( 'push_md_branch_previews', null ),
						)
					);
				},
				'args'                => array(
					'branch' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}
);

// E2E role users ("pmd-reader-*") may read every currently exported item, as on
// a site whose content is all public. The shared CI site also holds drafts and
// templates, which would otherwise deny access before the role is considered.
// They also lack unfiltered_html, as Editors do on multisite.
add_filter(
	'map_meta_cap',
	static function ( $caps, $cap, $user_id ) {
		if ( 'read_post' !== $cap && 'unfiltered_html' !== $cap ) {
			return $caps;
		}
		$user = get_userdata( $user_id );
		if ( $user && 0 === strpos( $user->user_login, 'pmd-reader-' ) ) {
			return array( 'read_post' === $cap ? 'read' : 'do_not_allow' );
		}

		return $caps;
	},
	10,
	3
);
