<?php
// phpcs:disable WordPress.WP.AlternativeFunctions -- These E2E tests run outside WordPress and exercise HTTP/git behavior directly.

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) && ! class_exists( TestCase::class ) ) {
	exit;
}

/**
 * End-to-end test for the push-md plugin against a real WordPress
 * install backed by the new wpdb-backed Git filesystem.
 *
 * Skips unless the CI workflow sets PUSH_MD_E2E_BASE_URL,
 * PUSH_MD_E2E_USERNAME, and PUSH_MD_E2E_PASSWORD. The CI workflow
 * (`.github/workflows/push-md-e2e.yml`) handles all of the WordPress
 * setup (MySQL, wp-cli install, plugin activation, Application Password
 * creation, php -S launch). This file only exercises the running
 * server with the real `git` CLI plus a few REST assertions, so the
 * green build is direct evidence that the plugin can clone, push,
 * pull, and round-trip content end-to-end.
 */
class PMD_End_To_End_Test extends TestCase {

	private $base_url;
	private $username;
	private $password;
	private $auth_header;
	private $work_dir;

	/** @before */
	public function set_up() {
		$this->base_url = getenv( 'PUSH_MD_E2E_BASE_URL' );
		$this->username = getenv( 'PUSH_MD_E2E_USERNAME' );
		$this->password = getenv( 'PUSH_MD_E2E_PASSWORD' );

		if ( ! $this->base_url || ! $this->username || ! $this->password ) {
			$this->markTestSkipped(
				'Set PUSH_MD_E2E_BASE_URL, PUSH_MD_E2E_USERNAME, and PUSH_MD_E2E_PASSWORD to run.'
			);
		}

		$this->auth_header = 'Authorization: Basic ' . base64_encode( $this->username . ':' . $this->password );
		$this->work_dir    = sys_get_temp_dir() . '/push-md-e2e-' . uniqid();
		mkdir( $this->work_dir, 0700, true );
	}

	/** @after */
	public function tear_down() {
		if ( $this->work_dir && is_dir( $this->work_dir ) ) {
			$this->run_cmd( array( 'rm', '-rf', $this->work_dir ) );
		}
	}

	public function testSeedStatusReportsDone() {
		$body  = $this->curl_get( $this->base_url . '/wp-json/push-md/v1/seed-status' );
		$state = json_decode( $body, true );
		$this->assertIsArray( $state, "Unexpected seed-status response: $body" );
		$this->assertSame( 'done', $state['state'], "Seeder is not done: $body" );
		$this->assertSame( 100, $state['percent'], "Seeder percent is not 100: $body" );
		$this->assertGreaterThan( 0, $state['total'], "Seeder reports zero total posts: $body" );
	}

	public function testLegacyBranchPreviewMigrationIsIdempotent() {
		$branch = 'legacy/' . uniqid();
		$url    = $this->base_url . '/wp-json/push-md-test/v1/migrate-legacy-preview';
		$first  = $this->curl_post_json( $url, array( 'branch' => $branch ) );
		$this->assertSame( 200, $first['status'], 'Legacy migration helper failed: ' . $first['body'] );
		$first_result = json_decode( $first['body'], true );
		$this->assertNotEmpty( $first_result['id'] );
		$this->assertSame( 'push_md_active', $first_result['status'] );
		$this->assertSame( $branch, $first_result['branch'] );
		$this->assertSame( str_repeat( 'a', 40 ), $first_result['base_oid'] );
		$this->assertSame( str_repeat( 'b', 40 ), $first_result['tip_oid'] );
		$this->assertSame( 'pending', $first_result['review_state'] );
		$this->assertTrue( $first_result['option_removed'] );

		$second = $this->curl_post_json( $url, array( 'branch' => $branch ) );
		$this->assertSame( 200, $second['status'], 'Repeated legacy migration failed: ' . $second['body'] );
		$second_result = json_decode( $second['body'], true );
		$this->assertSame( $first_result['id'], $second_result['id'] );
		$this->assertSame( 'pending', $second_result['review_state'] );
		$this->assertTrue( $second_result['option_removed'] );
	}

	public function testSeedingSpansMultipleCronTicks() {
		// The CI workflow seeds 30 posts and drops a mu-plugin that
		// shrinks the batch size to 5 and the time budget to 0
		// seconds. That guarantees the seeder reschedules itself after
		// every batch, so finishing requires several cron ticks. If
		// any of that machinery breaks we'd silently lose resumability
		// — assert directly that the import didn't fit in one tick.
		$body  = $this->curl_get( $this->base_url . '/wp-json/push-md/v1/seed-status' );
		$state = json_decode( $body, true );
		$this->assertIsArray( $state, "Unexpected seed-status response: $body" );
		$this->assertGreaterThanOrEqual( 30, $state['total'], "Expected the bulk seed to leave >=30 posts to import: $body" );
		$this->assertGreaterThan( 1, $state['tick_count'], "Seeder finished in a single tick — resumability untested: $body" );
	}

	public function testInitialCommitIsParentless() {
		$clone_dir = $this->clone_repo( 'initial-commit' );
		$result    = $this->run_cmd(
			array( 'git', '-C', $clone_dir, 'log', '--all', '--format=%H %s', '--reverse' )
		);
		$lines = array_values( array_filter( explode( "\n", trim( $result['output'] ) ) ) );
		$this->assertNotEmpty( $lines );

		// First commit must be parent-less. Block themes also get a
		// theme-base commit before the squashed WordPress overlay.
		list( $first_oid, $first_subject ) = explode( ' ', $lines[0], 2 );
		$parents = $this->run_cmd( array( 'git', '-C', $clone_dir, 'rev-list', '--parents', '-n', '1', $first_oid ) );
		$this->assertSame( $first_oid, trim( $parents['output'] ), 'Initial commit must have no parents.' );
		if ( 'Initial theme base from WordPress' === $first_subject ) {
			$this->assertGreaterThanOrEqual( 2, count( $lines ) );
			list( , $second_subject ) = explode( ' ', $lines[1], 2 );
			$this->assertSame( 'Initial import from WordPress', $second_subject );
		} else {
			$this->assertSame( 'Initial import from WordPress', $first_subject );
		}

		// And no "Seed batch" commits should have leaked into trunk.
		$this->assertStringNotContainsString( 'Seed batch', $result['output'] );
	}

	public function testCloneFailsClosedWhenPageParentIsNotExported() {
		$suffix    = uniqid( 'trashed-parent-' );
		$parent_id = $this->create_page_via_rest(
			array(
				'slug'    => 'parent-' . $suffix,
				'title'   => 'Parent ' . $suffix,
				'status'  => 'publish',
				'content' => '<!-- wp:paragraph --><p>Parent ' . $suffix . '</p><!-- /wp:paragraph -->',
			)
		);
		$this->create_page_via_rest(
			array(
				'slug'    => 'child-' . $suffix,
				'title'   => 'Child ' . $suffix,
				'status'  => 'publish',
				'parent'  => $parent_id,
				'content' => '<!-- wp:paragraph --><p>Child ' . $suffix . '</p><!-- /wp:paragraph -->',
			)
		);

		try {
			$this->delete_page_via_rest( $parent_id );
			$result = $this->run_cmd(
				array( 'git', '-c', 'protocol.version=2', 'clone', $this->remote_url(), $this->work_dir . '/trashed-parent' ),
				true
			);
			$this->assertNotSame( 0, $result['code'], 'Clone should fail closed when an exported page has a trashed parent.' );
		} finally {
			$this->update_page_via_rest( $parent_id, array( 'status' => 'publish' ) );
		}
	}

	public function testBranchPreviewPushRendersForAuthenticatedAdminWithoutMutatingLiveContent() {
		$suffix       = uniqid( 'branch-preview-' );
		$slug         = $suffix;
		$new_slug     = 'branch-only-' . $suffix;
		$live_slug    = 'live-only-' . $suffix;
		$branch       = 'preview/' . $suffix;
		$live_text    = 'Live branch preview ' . $suffix;
		$preview_text = 'Preview branch content ' . $suffix;
		$new_text     = 'Branch-only preview content ' . $suffix;
		$live_only    = 'Live-only concurrent content ' . $suffix;
		$post_id      = $this->create_post_via_rest(
			array(
				'slug'    => $slug,
				'title'   => 'Branch Preview ' . $suffix,
				'status'  => 'publish',
				'content' => '<!-- wp:paragraph --><p>' . $live_text . '</p><!-- /wp:paragraph -->',
			)
		);

		$revision_count_before = $this->count_revisions( $post_id, 'posts' );
		$clone_dir             = $this->clone_repo( 'branch-preview' );
		$this->configure_git( $clone_dir );
		$this->assertFileExists( $clone_dir . '/post/' . $slug . '.md' );

		$this->run_cmd( array( 'git', '-C', $clone_dir, 'checkout', '-b', $branch ) );
		$this->edit_file(
			$clone_dir . '/post/' . $slug . '.md',
			$live_text,
			$preview_text
		);
		file_put_contents(
			$clone_dir . '/post/' . $new_slug . '.md',
			"---\nstatus: \"publish\"\ntitle: \"Branch Only $suffix\"\n---\n\n$new_text\n"
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'post/' . $slug . '.md', 'post/' . $new_slug . '.md' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Preview branch content', '-m', 'Adds a new post and updates the existing preview.' ) );

		$push_result = $this->run_cmd( array( 'git', '-C', $clone_dir, 'push', 'origin', 'HEAD:refs/heads/' . $branch ) );
		$this->assertStringContainsString( 'Push MD stored preview branch ' . $branch . ' without changing WordPress content.', $push_result['output'] );
		$this->assertStringContainsString( 'Preview: ', $push_result['output'] );
		$this->assertStringContainsString( '?branch=', $push_result['output'] );
		$this->assertStringContainsString( 'Pull request: ', $push_result['output'] );
		$this->assertStringContainsString( '/wp-admin/tools.php?page=push-md&pr=', $push_result['output'] );
		$this->assertStringContainsString( 'Changed preview URLs:', $push_result['output'] );
		$this->assertStringContainsString( 'Updated post/' . $slug . '.md: ', $push_result['output'] );
		$this->assertStringContainsString( 'Created post/' . $new_slug . '.md: ', $push_result['output'] );
		$this->assertStringContainsString( '/' . rawurlencode( $slug ) . '/?branch=' . $branch, $push_result['output'] );
		$this->assertStringContainsString( '/' . rawurlencode( $new_slug ) . '/?branch=' . $branch, $push_result['output'] );

		$this->assertSame( $revision_count_before, $this->count_revisions( $post_id, 'posts' ), 'Branch push must not create WordPress revisions.' );
		$this->assertStringContainsString( $live_text, $this->fetch_content( $post_id, 'posts' ) );
		$this->assertStringNotContainsString( $preview_text, $this->fetch_content( $post_id, 'posts' ) );
		$this->assert_slug_absent( $new_slug, 'posts' );

		$preview_url = $this->base_url . '/' . rawurlencode( $slug ) . '/?branch=' . rawurlencode( $branch );
		$public_body = $this->curl_get_public( $preview_url );
		$this->assertStringContainsString( $live_text, $public_body );
		$this->assertStringNotContainsString( $preview_text, $public_body );
		$this->assertStringNotContainsString(
			$new_text,
			$this->curl_get_public( $this->base_url . '/' . rawurlencode( $new_slug ) . '/?branch=' . rawurlencode( $branch ) )
		);

		$preview_response = $this->curl_get_with_headers( $preview_url, true );
		$this->assertSame( 200, $preview_response['status'], 'Authenticated preview request should render the post.' );
		$this->assertStringContainsString( $preview_text, $preview_response['body'] );
		$this->assertStringNotContainsString( $live_text, $preview_response['body'] );
		$this->assertStringContainsString( 'PushMD Branch', $preview_response['body'] );
		$this->assertStringContainsString( 'Live site', $preview_response['body'] );
		$this->assertStringContainsString( $branch . ' (active)', $preview_response['body'] );
		$new_preview_response = $this->curl_get_with_headers(
			$this->base_url . '/' . rawurlencode( $new_slug ) . '/?branch=' . rawurlencode( $branch ),
			true
		);
		$this->assertSame( 200, $new_preview_response['status'], 'Authenticated preview request should render branch-only posts.' );
		$this->assertStringContainsString( $new_text, $new_preview_response['body'] );
		$home_preview_response = $this->curl_get_with_headers( $this->base_url . '/?branch=' . rawurlencode( $branch ), true );
		$this->assertSame( 200, $home_preview_response['status'], 'Authenticated preview homepage should render.' );
		$this->assertStringContainsString( $new_text, $home_preview_response['body'], 'Authenticated branch preview query loops should include branch-only posts.' );
		$this->assertStringNotContainsString( $new_text, $this->curl_get_public( $this->base_url . '/?branch=' . rawurlencode( $branch ) ) );
		$this->assertArrayHasKey( 'cache-control', $preview_response['headers'] );
		$this->assertArrayHasKey( 'x-push-md-preview-branch', $preview_response['headers'] );
		$this->assertStringContainsString( 'no-store', implode( ', ', $preview_response['headers']['cache-control'] ) );
		$this->assertSame( array( $branch ), $preview_response['headers']['x-push-md-preview-branch'] );
		$this->assertSame( $revision_count_before, $this->count_revisions( $post_id, 'posts' ), 'Preview rendering must not create WordPress revisions.' );

		$branches = array( 'branches' => $this->get_pull_requests() );
		$this->assertIsArray( $branches, 'Unexpected branch listing response.' );
		$this->assertArrayHasKey( 'branches', $branches );
		$branch_metadata = $this->find_branch_metadata( $branches['branches'], $branch );
		$this->assertNotEmpty( $branch_metadata, 'Preview branch metadata was not listed.' );
		$this->assertStringContainsString( '?branch=', $branch_metadata['url'] );
		$this->assertArrayHasKey( 'changed_urls', $branch_metadata );
		$this->assertIsArray( $branch_metadata['changed_urls'] );
		$updated_preview_url = $this->find_changed_url_item( $branch_metadata['changed_urls'], 'post/' . $slug . '.md' );
		$created_preview_url = $this->find_changed_url_item( $branch_metadata['changed_urls'], 'post/' . $new_slug . '.md' );
		$this->assertSame( 'updated', $updated_preview_url['action'] );
		$this->assertSame( 'created', $created_preview_url['action'] );
		$this->assertStringContainsString( '/' . rawurlencode( $slug ) . '/?branch=' . $branch, $updated_preview_url['url'] );
		$this->assertStringContainsString( '/' . rawurlencode( $new_slug ) . '/?branch=' . $branch, $created_preview_url['url'] );
		$this->assertArrayHasNoTokenKeys( $branch_metadata );
		$this->assertNotEmpty( $branch_metadata['pull_request_id'] );
		$this->assertNotEmpty( $branch_metadata['diff']['files'] );
		$this->assertNotEmpty( $branch_metadata['diff']['commits'] );
		$this->assertSame( 'Preview branch content', $branch_metadata['diff']['commits'][0]['subject'] );
		$this->assertSame( 'Adds a new post and updates the existing preview.', $branch_metadata['diff']['commits'][0]['description'] );
		$this->assertSame( 'pending', $branch_metadata['review_state'] );

		$description = 'This Pull Request updates preview content ' . $suffix;
		$description_response = $this->curl_post_json(
			$this->base_url . '/wp-json/wp/v2/push-md-pull-requests/' . $branch_metadata['pull_request_id'],
			array( 'content' => $description )
		);
		$this->assertSame( 200, $description_response['status'], 'The active Pull Request description should be editable: ' . $description_response['body'] );
		$description_item = json_decode( $description_response['body'], true );
		$this->assertSame( $description, $description_item['content']['raw'] );

		$general_note_response = $this->curl_post_json(
			$this->base_url . '/wp-json/wp/v2/comments',
			array(
				'post'    => $branch_metadata['pull_request_id'],
				'type'    => 'note',
				'content' => 'General Pull Request note ' . $suffix,
			)
		);
		$this->assertSame( 201, $general_note_response['status'], 'A general Pull Request Note should be created: ' . $general_note_response['body'] );
		$branches_after_general_note = array( 'branches' => $this->get_pull_requests() );
		$this->assertSame( 'pending', $this->find_branch_metadata( $branches_after_general_note['branches'], $branch )['review_state'], 'An ordinary Note must not change the review state.' );

		$approved_note_response = $this->curl_post_json(
			$this->base_url . '/wp-json/wp/v2/comments',
			array(
				'post'    => $branch_metadata['pull_request_id'],
				'type'    => 'note',
				'content' => 'Approve Pull Request ' . $suffix,
				'meta'    => array( 'push_md_review_state' => 'approved' ),
			)
		);
		$this->assertSame( 201, $approved_note_response['status'], 'A state-changing Note should be created: ' . $approved_note_response['body'] );
		$approved_note = json_decode( $approved_note_response['body'], true );
		$this->assertSame( 'approved', $approved_note['meta']['push_md_review_state'] );
		$branches_after_approval = array( 'branches' => $this->get_pull_requests() );
		$this->assertSame( 'approved', $this->find_branch_metadata( $branches_after_approval['branches'], $branch )['review_state'] );

		$approved_note_update = $this->curl_post_json(
			$this->base_url . '/wp-json/wp/v2/comments/' . $approved_note['id'],
			array( 'content' => 'State-changing Notes are immutable.' )
		);
		$this->assertSame( 409, $approved_note_update['status'], 'A state-changing Note must not be edited.' );
		$approved_note_delete = $this->curl_delete( $this->base_url . '/wp-json/wp/v2/comments/' . $approved_note['id'] . '?force=true' );
		$this->assertSame( 409, $approved_note_delete['status'], 'A state-changing Note must not be deleted.' );

		$invalid_state_response = $this->curl_post_json(
			$this->base_url . '/wp-json/wp/v2/comments',
			array(
				'post'    => $branch_metadata['pull_request_id'],
				'type'    => 'note',
				'content' => 'Invalid Pull Request state ' . $suffix,
				'meta'    => array( 'push_md_review_state' => 'not_registered' ),
			)
		);
		$this->assertSame( 400, $invalid_state_response['status'], 'An unregistered review state must be rejected.' );

		$inline_anchor = $this->find_diff_anchor( $branch_metadata['diff']['files'] );
		$this->assertNotEmpty( $inline_anchor, 'The changed files should expose at least one inline Note anchor.' );
		$inline_note_response = $this->curl_post_json(
			$this->base_url . '/wp-json/wp/v2/comments',
			array(
				'post'    => $branch_metadata['pull_request_id'],
				'type'    => 'note',
				'content' => 'Inline Pull Request note ' . $suffix,
				'meta'    => array(
					'push_md_path' => $inline_anchor['path'],
					'push_md_side' => $inline_anchor['side'],
					'push_md_line' => $inline_anchor['line'],
				),
			)
		);
		$this->assertSame( 201, $inline_note_response['status'], 'An inline Pull Request Note should be created: ' . $inline_note_response['body'] );
		$inline_note = json_decode( $inline_note_response['body'], true );
		$this->assertSame( $inline_anchor['path'], $inline_note['meta']['push_md_path'] );
		$this->assertSame( $inline_anchor['side'], $inline_note['meta']['push_md_side'] );
		$this->assertSame( $inline_anchor['line'], $inline_note['meta']['push_md_line'] );
		$this->assertSame( $branch_metadata['tip_oid'], $inline_note['push_md_tip_oid'] );

		$inline_state_response = $this->curl_post_json(
			$this->base_url . '/wp-json/wp/v2/comments',
			array(
				'post'    => $branch_metadata['pull_request_id'],
				'type'    => 'note',
				'content' => 'Inline state change ' . $suffix,
				'meta'    => array(
					'push_md_path'         => $inline_anchor['path'],
					'push_md_side'         => $inline_anchor['side'],
					'push_md_line'         => $inline_anchor['line'],
					'push_md_review_state' => 'approved',
				),
			)
		);
		$this->assertSame( 400, $inline_state_response['status'], 'An inline Note must not change the review state.' );

		$custom_state_response = $this->curl_post_json(
			$this->base_url . '/wp-json/wp/v2/comments',
			array(
				'post'    => $branch_metadata['pull_request_id'],
				'type'    => 'note',
				'content' => 'Request Pull Request changes ' . $suffix,
				'meta'    => array( 'push_md_review_state' => 'changes_requested' ),
			)
		);
		$this->assertSame( 201, $custom_state_response['status'], 'A filtered review state should be accepted: ' . $custom_state_response['body'] );
		$custom_state_note = json_decode( $custom_state_response['body'], true );
		$this->assertSame( 'changes_requested', $custom_state_note['meta']['push_md_review_state'] );
		$branches_after_custom_state = array( 'branches' => $this->get_pull_requests() );
		$this->assertSame( 'changes_requested', $this->find_branch_metadata( $branches_after_custom_state['branches'], $branch )['review_state'] );

		$final_approval_response = $this->curl_post_json(
			$this->base_url . '/wp-json/wp/v2/comments',
			array(
				'post'    => $branch_metadata['pull_request_id'],
				'type'    => 'note',
				'content' => 'Approve corrected Pull Request ' . $suffix,
				'meta'    => array( 'push_md_review_state' => 'approved' ),
			)
		);
		$this->assertSame( 201, $final_approval_response['status'], 'A later Note should correct the review state: ' . $final_approval_response['body'] );

		$invalid_anchor_response = $this->curl_post_json(
			$this->base_url . '/wp-json/wp/v2/comments',
			array(
				'post'    => $branch_metadata['pull_request_id'],
				'type'    => 'note',
				'content' => 'Invalid inline Pull Request note ' . $suffix,
				'meta'    => array(
					'push_md_path' => $inline_anchor['path'],
					'push_md_side' => $inline_anchor['side'],
					'push_md_line' => 999999,
				),
			)
		);
		$this->assertSame( 409, $invalid_anchor_response['status'], 'An inline Note must point at the current diff.' );

		$incomplete_anchor_response = $this->curl_post_json(
			$this->base_url . '/wp-json/wp/v2/comments',
			array(
				'post'    => $branch_metadata['pull_request_id'],
				'type'    => 'note',
				'content' => 'Incomplete inline Pull Request note ' . $suffix,
				'meta'    => array( 'push_md_path' => $inline_anchor['path'] ),
			)
		);
		$this->assertSame( 400, $incomplete_anchor_response['status'], 'An inline Note must provide the complete anchor.' );

		$direct_update_response = $this->curl_post_json(
			$this->base_url . '/wp-json/wp/v2/push-md-pull-requests/' . $branch_metadata['pull_request_id'],
			array( 'title' => 'REST must not update Pull Requests' )
		);
		$this->assertSame( 403, $direct_update_response['status'], 'The native controller must not update Pull Requests directly.' );
		$direct_create_response = $this->curl_post_json(
			$this->base_url . '/wp-json/wp/v2/push-md-pull-requests',
			array( 'title' => 'REST must not create Pull Requests' )
		);
		$this->assertSame( 403, $direct_create_response['status'], 'The native controller must not create Pull Requests directly.' );
		$direct_delete_response = $this->curl_delete(
			$this->base_url . '/wp-json/wp/v2/push-md-pull-requests/' . $branch_metadata['pull_request_id'] . '?force=true'
		);
		$this->assertSame( 403, $direct_delete_response['status'], 'The native controller must not delete Pull Requests directly.' );

		$live_only_id = $this->create_post_via_rest(
			array(
				'slug'    => $live_slug,
				'title'   => 'Live Only ' . $suffix,
				'status'  => 'publish',
				'content' => '<!-- wp:paragraph --><p>' . $live_only . '</p><!-- /wp:paragraph -->',
			)
		);

		$merge_response = $this->curl_post_json(
			$this->base_url . '/wp-json/push-md/v1/branches/merge',
			array(
				'branch' => $branch,
			)
		);
		$this->assertSame( 200, $merge_response['status'], 'Branch merge should succeed: ' . $merge_response['body'] );
		$merge = json_decode( $merge_response['body'], true );
		$this->assertSame( $branch, $merge['branch'] );
		$this->assertTrue( $merge['branch_deleted'], 'Merged preview branch ref should be deleted.' );
		$this->assertNotEmpty( $merge['changes'] );
		$this->assertStringContainsString( $preview_text, $this->fetch_content( $post_id, 'posts' ) );
		$new_post_id = $this->fetch_id_by_slug( $new_slug, 'posts' );
		$this->assertStringContainsString( $new_text, $this->fetch_content( $new_post_id, 'posts' ) );
		$this->assertStringContainsString( $live_only, $this->fetch_content( $live_only_id, 'posts' ) );
		$this->assertGreaterThan( $revision_count_before, $this->count_revisions( $post_id, 'posts' ), 'Branch merge should create a normal WordPress revision.' );
		$seed_status = json_decode( $this->curl_get( $this->base_url . '/wp-json/push-md/v1/seed-status' ), true );
		$this->assertIsArray( $seed_status, 'Unexpected seed status response after branch merge.' );
		$this->assertArrayHasKey( 'commits', $seed_status );
		$this->assertNotEmpty( $seed_status['commits'], 'Commit history should not be empty after branch merge.' );
		$this->assertSame( 'Preview branch content', $seed_status['commits'][0]['subject'], 'Branch merge should preserve the branch commit subject at the top of commit history.' );

		$merged_preview_response = $this->curl_get_with_headers( $preview_url, true );
		$this->assertSame( 200, $merged_preview_response['status'], 'Merged preview branch URL should fall back to the live site.' );
		$this->assertArrayNotHasKey( 'x-push-md-preview-branch', $merged_preview_response['headers'], 'Merged preview branch URLs should not activate preview rendering.' );

		$remote_branch = $this->run_cmd( array( 'git', 'ls-remote', $this->remote_url(), 'refs/heads/' . $branch ) );
		$this->assertSame( '', trim( $remote_branch['output'] ), 'Merged preview branch ref should no longer be advertised.' );

		$branches_after_merge = array( 'branches' => $this->get_pull_requests() );
		$merged_metadata      = $this->find_branch_metadata( $branches_after_merge['branches'], $branch );
		$this->assertNotEmpty( $merged_metadata, 'Merged preview branch metadata should remain available for history.' );
		$this->assertSame( 'merged', $merged_metadata['status'] );
		$this->assertFalse( $merged_metadata['active'] );
		$this->assertNotEmpty( $merged_metadata['merged_at'] );
		$this->assertSame( $branch, $merged_metadata['branch'] );
		$this->assertSame( 'approved', $merged_metadata['review_state'], 'Merge must preserve the review state.' );
		$this->assertNotEmpty( $merged_metadata['changed_urls'], 'Merged branch history should keep the changed URL list.' );
		$merged_pull_request = json_decode(
			$this->curl_get( $this->base_url . '/wp-json/wp/v2/push-md-pull-requests/' . $branch_metadata['pull_request_id'] . '?context=edit&_fields=content' ),
			true
		);
		$this->assertSame( $description, $merged_pull_request['content']['raw'], 'Merge must preserve the Pull Request description.' );
		$merged_description_update = $this->curl_post_json(
			$this->base_url . '/wp-json/wp/v2/push-md-pull-requests/' . $branch_metadata['pull_request_id'],
			array( 'content' => 'Merged descriptions are read-only.' )
		);
		$this->assertSame( 409, $merged_description_update['status'], 'A merged Pull Request description must be read-only.' );

		$closed_note_update = $this->curl_post_json(
			$this->base_url . '/wp-json/wp/v2/comments/' . $inline_note['id'],
			array( 'content' => 'Merged Pull Request Notes are immutable.' )
		);
		$this->assertSame( 409, $closed_note_update['status'], 'Merged Pull Request Notes must be read-only.' );
		$closed_note_delete = $this->curl_delete( $this->base_url . '/wp-json/wp/v2/comments/' . $inline_note['id'] . '?force=true' );
		$this->assertSame( 409, $closed_note_delete['status'], 'Merged Pull Request Notes must not be deleted.' );
	}

	public function testPreviewBranchUpdatesRenderLatestBranchCommitWithoutMutatingLiveContent() {
		$suffix             = uniqid( 'branch-update-' );
		$slug               = $suffix;
		$branch             = 'preview/' . $suffix;
		$live_text          = 'Live update branch preview ' . $suffix;
		$first_preview_text = 'First preview branch update ' . $suffix;
		$next_preview_text  = 'Second preview branch update ' . $suffix;
		$post_id            = $this->create_post_via_rest(
			array(
				'slug'    => $slug,
				'title'   => 'Branch Update Preview ' . $suffix,
				'status'  => 'publish',
				'content' => '<!-- wp:paragraph --><p>' . $live_text . '</p><!-- /wp:paragraph -->',
			)
		);

		$revision_count_before = $this->count_revisions( $post_id, 'posts' );
		$clone_dir             = $this->clone_repo( 'branch-update' );
		$this->configure_git( $clone_dir );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'checkout', '-b', $branch ) );

		$this->edit_file(
			$clone_dir . '/post/' . $slug . '.md',
			$live_text,
			$first_preview_text
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'post/' . $slug . '.md' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'First preview branch update' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'push', 'origin', 'HEAD:refs/heads/' . $branch ) );
		$first_tip = trim( $this->run_cmd( array( 'git', '-C', $clone_dir, 'rev-parse', 'HEAD' ) )['output'] );

		$first_preview_response = $this->curl_get_with_headers(
			$this->base_url . '/' . rawurlencode( $slug ) . '/?branch=' . rawurlencode( $branch ),
			true
		);
		$this->assertSame( 200, $first_preview_response['status'], 'Authenticated preview request should render the first branch tip.' );
		$this->assertStringContainsString( $first_preview_text, $first_preview_response['body'] );
		$this->assertStringNotContainsString( $live_text, $first_preview_response['body'] );
		$branches = array( 'branches' => $this->get_pull_requests() );
		$first_branch_metadata = $this->find_branch_metadata( $branches['branches'], $branch );
		$this->assertSame( $first_tip, $first_branch_metadata['tip_oid'] );
		$this->assertSame( 'pending', $first_branch_metadata['review_state'] );
		$description = 'Description preserved across pushes ' . $suffix;
		$description_response = $this->curl_post_json(
			$this->base_url . '/wp-json/wp/v2/push-md-pull-requests/' . $first_branch_metadata['pull_request_id'],
			array( 'content' => $description )
		);
		$this->assertSame( 200, $description_response['status'], 'The active Pull Request description should be editable: ' . $description_response['body'] );
		$approval_response = $this->curl_post_json(
			$this->base_url . '/wp-json/wp/v2/comments',
			array(
				'post'    => $first_branch_metadata['pull_request_id'],
				'type'    => 'note',
				'content' => 'Approve before another push ' . $suffix,
				'meta'    => array( 'push_md_review_state' => 'approved' ),
			)
		);
		$this->assertSame( 201, $approval_response['status'], 'The review state should be changeable before another push: ' . $approval_response['body'] );

		$this->edit_file(
			$clone_dir . '/post/' . $slug . '.md',
			$first_preview_text,
			$next_preview_text
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'post/' . $slug . '.md' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Second preview branch update' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'push', 'origin', 'HEAD:refs/heads/' . $branch ) );
		$next_tip = trim( $this->run_cmd( array( 'git', '-C', $clone_dir, 'rev-parse', 'HEAD' ) )['output'] );
		$this->assertNotSame( $first_tip, $next_tip );

		$next_preview_response = $this->curl_get_with_headers(
			$this->base_url . '/' . rawurlencode( $slug ) . '/?branch=' . rawurlencode( $branch ),
			true
		);
		$this->assertSame( 200, $next_preview_response['status'], 'Authenticated preview request should render the latest branch tip.' );
		$this->assertStringContainsString( $next_preview_text, $next_preview_response['body'] );
		$this->assertStringNotContainsString( $first_preview_text, $next_preview_response['body'] );
		$this->assertStringNotContainsString( $live_text, $next_preview_response['body'] );
		$branches = array( 'branches' => $this->get_pull_requests() );
		$next_branch_metadata = $this->find_branch_metadata( $branches['branches'], $branch );
		$this->assertSame( $next_tip, $next_branch_metadata['tip_oid'] );
		$this->assertSame( 'approved', $next_branch_metadata['review_state'], 'A later push must preserve the review state.' );
		$pull_request_after_push = json_decode(
			$this->curl_get( $this->base_url . '/wp-json/wp/v2/push-md-pull-requests/' . $first_branch_metadata['pull_request_id'] . '?context=edit&_fields=content' ),
			true
		);
		$this->assertSame( $description, $pull_request_after_push['content']['raw'], 'A later push must preserve the Pull Request description.' );

		$this->assertSame( $revision_count_before, $this->count_revisions( $post_id, 'posts' ), 'Preview branch updates must not create WordPress revisions.' );
		$this->assertStringContainsString( $live_text, $this->fetch_content( $post_id, 'posts' ) );
		$this->assertStringNotContainsString( $next_preview_text, $this->fetch_content( $post_id, 'posts' ) );

		$this->delete_preview_branch( $clone_dir, $branch );
		$branches_after_close = array( 'branches' => $this->get_pull_requests() );
		$closed_metadata      = $this->find_branch_metadata( $branches_after_close['branches'], $branch );
		$this->assertSame( 'closed', $closed_metadata['status'] );
		$this->assertSame( 'approved', $closed_metadata['review_state'], 'Closing a Pull Request must preserve the review state.' );
		$pull_request_after_close = json_decode(
			$this->curl_get( $this->base_url . '/wp-json/wp/v2/push-md-pull-requests/' . $first_branch_metadata['pull_request_id'] . '?context=edit&_fields=content' ),
			true
		);
		$this->assertSame( $description, $pull_request_after_close['content']['raw'], 'Closing a Pull Request must preserve its description.' );
		$closed_description_update = $this->curl_post_json(
			$this->base_url . '/wp-json/wp/v2/push-md-pull-requests/' . $first_branch_metadata['pull_request_id'],
			array( 'content' => 'Closed descriptions are read-only.' )
		);
		$this->assertSame( 409, $closed_description_update['status'], 'A closed Pull Request description must be read-only.' );
	}

	public function testPreviewBranchForceWithLeaseUpdateAfterRebaseResetsBaseToCurrentTrunk() {
		$suffix             = uniqid( 'branch-rebase-' );
		$slug               = $suffix;
		$live_slug          = 'live-only-' . $suffix;
		$branch             = 'preview/' . $suffix;
		$live_text          = 'Live rebase branch preview ' . $suffix;
		$first_preview_text = 'First rebase branch update ' . $suffix;
		$unsafe_text        = 'Unsafe rebase branch update ' . $suffix;
		$next_preview_text  = 'Second rebase branch update ' . $suffix;
		$live_only_text     = 'Live-only rebase content ' . $suffix;
		$post_id            = $this->create_post_via_rest(
			array(
				'slug'    => $slug,
				'title'   => 'Branch Rebase Preview ' . $suffix,
				'status'  => 'publish',
				'content' => '<!-- wp:paragraph --><p>' . $live_text . '</p><!-- /wp:paragraph -->',
			)
		);

		$clone_dir = $this->clone_repo( 'branch-rebase' );
		$this->configure_git( $clone_dir );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'checkout', '-b', $branch ) );
		$this->edit_file(
			$clone_dir . '/post/' . $slug . '.md',
			$live_text,
			$first_preview_text
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'post/' . $slug . '.md' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'First rebased preview branch update' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'push', 'origin', 'HEAD:refs/heads/' . $branch ) );
		$first_tip = trim( $this->run_cmd( array( 'git', '-C', $clone_dir, 'rev-parse', 'HEAD' ) )['output'] );

		$this->create_post_via_rest(
			array(
				'slug'    => $live_slug,
				'title'   => 'Live Only Rebase ' . $suffix,
				'status'  => 'publish',
				'content' => '<!-- wp:paragraph --><p>' . $live_only_text . '</p><!-- /wp:paragraph -->',
			)
		);

		$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'origin/trunk' ) );
		$this->edit_file(
			$clone_dir . '/post/' . $slug . '.md',
			$live_text,
			$unsafe_text
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'post/' . $slug . '.md' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Unsafe rebased preview branch update' ) );
		$unsafe_push_result = $this->run_cmd(
			array(
				'git',
				'-C',
				$clone_dir,
				'push',
				'--force-with-lease=refs/heads/' . $branch . ':' . $first_tip,
				'origin',
				'HEAD:refs/heads/' . $branch,
			),
			true
		);
		$this->assertNotSame( 0, $unsafe_push_result['code'], 'Preview branch replacements that are not based on current trunk should be rejected.' );
		$this->assertStringContainsString( 'Push rejected because preview branch replacements must be rebased onto the latest trunk.', $unsafe_push_result['output'] );
		$remote_branch_after_rejection = $this->run_cmd( array( 'git', 'ls-remote', $this->remote_url(), 'refs/heads/' . $branch ) );
		$this->assertStringContainsString( $first_tip, $remote_branch_after_rejection['output'], 'Rejected preview branch replacements should roll back the remote preview branch.' );

		$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', $first_tip ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'fetch', 'origin', 'trunk' ) );
		$rebased_base = trim( $this->run_cmd( array( 'git', '-C', $clone_dir, 'rev-parse', 'origin/trunk' ) )['output'] );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'rebase', 'origin/trunk' ) );
		$this->edit_file(
			$clone_dir . '/post/' . $slug . '.md',
			$first_preview_text,
			$next_preview_text
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'post/' . $slug . '.md' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Second rebased preview branch update' ) );
		$push_result = $this->run_cmd(
			array(
				'git',
				'-C',
				$clone_dir,
				'push',
				'--force-with-lease=refs/heads/' . $branch . ':' . $first_tip,
				'origin',
				'HEAD:refs/heads/' . $branch,
			)
		);
		$this->assertStringContainsString( 'Push MD replaced preview branch ' . $branch . ' after rebase without changing WordPress content.', $push_result['output'] );
		$this->assertStringContainsString( 'Preview base reset to trunk ' . substr( $rebased_base, 0, 12 ) . '.', $push_result['output'] );
		$next_tip = trim( $this->run_cmd( array( 'git', '-C', $clone_dir, 'rev-parse', 'HEAD' ) )['output'] );
		$this->assertNotSame( $first_tip, $next_tip );

		$next_preview_response = $this->curl_get_with_headers(
			$this->base_url . '/' . rawurlencode( $slug ) . '/?branch=' . rawurlencode( $branch ),
			true
		);
		$this->assertSame( 200, $next_preview_response['status'], 'Authenticated rebased preview request should render the latest branch tip.' );
		$this->assertStringContainsString( $next_preview_text, $next_preview_response['body'] );
		$this->assertStringNotContainsString( $first_preview_text, $next_preview_response['body'] );
		$this->assertStringContainsString( $live_text, $this->fetch_content( $post_id, 'posts' ) );
		$this->assertStringNotContainsString( $next_preview_text, $this->fetch_content( $post_id, 'posts' ) );

		$branches        = array( 'branches' => $this->get_pull_requests() );
		$branch_metadata = $this->find_branch_metadata( $branches['branches'], $branch );
		$this->assertSame( $next_tip, $branch_metadata['tip_oid'] );
		$this->assertSame( $rebased_base, $branch_metadata['base_oid'], 'Rebased preview updates should reset the preview base to current trunk.' );
		$this->assertNotEmpty( $this->find_changed_url_item( $branch_metadata['changed_urls'], 'post/' . $slug . '.md' ) );
		$this->assertSame( array(), $this->find_changed_url_item( $branch_metadata['changed_urls'], 'post/' . $live_slug . '.md' ) );

		$this->delete_preview_branch( $clone_dir, $branch );
	}

	public function testPreviewBranchMergeRejectsWhenSamePostChangedInWordPress() {
		$suffix          = uniqid( 'branch-conflict-' );
		$slug            = $suffix;
		$branch          = 'preview/' . $suffix;
		$live_text       = 'Live conflict branch preview ' . $suffix;
		$preview_text    = 'Preview conflict branch update ' . $suffix;
		$concurrent_text = 'Concurrent WordPress update ' . $suffix;
		$post_id         = $this->create_post_via_rest(
			array(
				'slug'    => $slug,
				'title'   => 'Branch Conflict Preview ' . $suffix,
				'status'  => 'publish',
				'content' => '<!-- wp:paragraph --><p>' . $live_text . '</p><!-- /wp:paragraph -->',
			)
		);

		$clone_dir = $this->clone_repo( 'branch-conflict' );
		$this->configure_git( $clone_dir );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'checkout', '-b', $branch ) );
		$this->edit_file(
			$clone_dir . '/post/' . $slug . '.md',
			$live_text,
			$preview_text
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'post/' . $slug . '.md' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Preview conflicting branch edit' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'push', 'origin', 'HEAD:refs/heads/' . $branch ) );

		sleep( 1 );
		$this->update_post_via_rest(
			$post_id,
			array(
				'content' => '<!-- wp:paragraph --><p>' . $concurrent_text . '</p><!-- /wp:paragraph -->',
			)
		);

		$merge_response = $this->curl_post_json(
			$this->base_url . '/wp-json/push-md/v1/branches/merge',
			array(
				'branch' => $branch,
			)
		);
		$this->assertSame( 400, $merge_response['status'], 'Branch merge should reject stale branch content: ' . $merge_response['body'] );
		$this->assertStringContainsString( 'WordPress content changed since the preview branch was created', $merge_response['body'] );
		$this->assertStringContainsString( $concurrent_text, $this->fetch_content( $post_id, 'posts' ) );
		$this->assertStringNotContainsString( $preview_text, $this->fetch_content( $post_id, 'posts' ) );

		$this->delete_preview_branch( $clone_dir, $branch );
	}

	/**
	 * HackerOne #4164135: a receive-pack request whose first command omits
	 * the old OID must not smuggle a ref update past the permission checks.
	 */
	public function testGitAccessRequiresPermissionToReadFullHistory() {
		$suffix        = uniqid( 'history-' );
		$branch        = 'preview/' . $suffix;
		$password_text = 'Password protected ' . $suffix;
		$trashed_text  = 'Trashed private ' . $suffix;
		$preview_text  = 'Unpublished preview ' . $suffix;
		$this->create_post_via_rest(
			array(
				'slug'     => $suffix,
				'title'    => 'Protected ' . $suffix,
				'status'   => 'publish',
				'password' => 'secret',
				'content'  => '<!-- wp:paragraph --><p>' . $password_text . '</p><!-- /wp:paragraph -->',
			)
		);
		$private_id = $this->create_page_via_rest(
			array(
				'slug'    => $suffix . '-private',
				'title'   => 'Private ' . $suffix,
				'status'  => 'private',
				'content' => '<!-- wp:paragraph --><p>' . $trashed_text . '</p><!-- /wp:paragraph -->',
			)
		);
		$admin_dir  = $this->clone_repo( 'history-admin' );
		$this->configure_git( $admin_dir );
		$this->run_cmd( array( 'git', '-C', $admin_dir, 'checkout', '-b', $branch ) );
		$this->edit_file( $admin_dir . '/post/' . $suffix . '.md', $password_text, $preview_text );
		$this->run_cmd( array( 'git', '-C', $admin_dir, 'commit', '-am', 'Preview' ) );
		$this->run_cmd( array( 'git', '-C', $admin_dir, 'push', 'origin', 'HEAD:refs/heads/' . $branch ) );
		$this->delete_page_via_rest( $private_id );

		$git_url = $this->base_url . '/wp-json/git/v1/md.git';
		foreach ( array( 'subscriber', 'contributor', 'author' ) as $role ) {
			$user = $this->create_user_with_application_password( $role, $suffix );
			foreach ( array( '/info/refs?service=git-upload-pack', '/info/refs?service=git-receive-pack' ) as $path ) {
				$response = $this->curl_get_with_headers( $git_url . $path, $user['header'] );
				$this->assertSame( 403, $response['status'], "$role must not read $path." );
			}
			foreach ( array( '/git-upload-pack', '/git-receive-pack' ) as $path ) {
				$response = $this->curl_post_json_with_auth( $git_url . $path, array(), $user['header'] );
				$this->assertSame( 403, $response['status'], "$role must not post to $path." );
			}
		}

		$editor     = $this->create_user_with_application_password( 'editor', $suffix );
		$editor_dir = $this->clone_repo( 'history-editor', $editor['username'], $editor['password'] );
		$history    = $this->run_cmd( array( 'git', '-C', $editor_dir, 'log', '--all', '-p' ) )['output'];
		$this->assertStringContainsString( $password_text, $history );
		$this->assertStringContainsString( $trashed_text, $history );
		$this->assertStringContainsString( $preview_text, $history );

		$this->configure_git( $editor_dir );
		$this->edit_file( $editor_dir . '/wp_template/blog-home.html', 'Template from WordPress', 'Template from Editor' );
		$this->run_cmd( array( 'git', '-C', $editor_dir, 'commit', '-am', 'Edit a template' ) );
		$push = $this->run_cmd( array( 'git', '-C', $editor_dir, 'push', 'origin', 'HEAD:trunk' ), true );
		$this->assertNotSame( 0, $push['code'] );
		$this->assertStringContainsString( 'permission to edit', $push['output'] );

		$this->delete_preview_branch( $admin_dir, $branch );
	}

	public function testMalformedReceivePackCommandCannotSmuggleRefUpdate() {
		$suffix    = uniqid( 'smuggle-' );
		$slug      = $suffix;
		$branch    = 'forged-' . $suffix;
		$live_text = 'Admin-owned content ' . $suffix;
		$marker    = '<script>window.name = "pmd-xss-' . $suffix . '";</script>';
		$post_id   = $this->create_post_via_rest(
			array(
				'slug'    => $slug,
				'title'   => 'Smuggle ' . $suffix,
				'status'  => 'publish',
				'content' => '<!-- wp:paragraph --><p>' . $live_text . '</p><!-- /wp:paragraph -->',
			)
		);
		$editor    = $this->create_user_with_application_password( 'editor', $suffix );
		$reader    = $this->create_user_with_application_password( 'subscriber', $suffix );
		$clone_dir = $this->clone_repo( 'smuggle', $editor['username'], $editor['password'] );
		$this->configure_git( $clone_dir );
		file_put_contents( $clone_dir . '/post/' . $slug . '.md', "\n" . $marker . "\n", FILE_APPEND );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-am', 'Forged preview' ) );
		$old_oid = trim( $this->run_cmd( array( 'git', '-C', $clone_dir, 'rev-parse', 'origin/trunk' ) )['output'] );
		$new_oid = trim( $this->run_cmd( array( 'git', '-C', $clone_dir, 'rev-parse', 'HEAD' ) )['output'] );
		$pack    = $this->build_pack( $clone_dir, $old_oid, $new_oid );

		$well_formed = array( "0000000000000000000000000000000000000000 $new_oid refs/heads/$branch\0report-status side-band-64k\n" );
		$malformed   = array(
			"$new_oid refs/heads/$branch\0report-status side-band-64k\n",
			"$old_oid $old_oid refs/heads/trunk\n",
		);

		$denied  = $this->post_receive_pack( $well_formed, $pack, $reader['header'] );
		$smuggle = $this->post_receive_pack( $malformed, $pack, $editor['header'] );
		$refs    = $this->run_cmd( array( 'git', 'ls-remote', $this->remote_url() ) )['output'];
		$preview = $this->curl_get_with_headers( $this->base_url . '/' . rawurlencode( $slug ) . '/?branch=' . rawurlencode( $branch ), true );

		$this->assertSame( 403, $denied['status'] );
		$this->assertStringNotContainsString( 'ok refs/heads/' . $branch, $smuggle['body'] );
		$this->assertStringNotContainsString( 'refs/heads/' . $branch, $refs );
		$this->assertStringContainsString( $old_oid . "\trefs/heads/trunk", $refs );
		$this->assertStringNotContainsString( $marker, $preview['body'] );
		$this->assertStringContainsString( $live_text, $this->fetch_content( $post_id, 'posts' ) );
	}

	public function testPreviewBranchFromUserWithoutUnfilteredHtmlIsSanitizedInPreviewAndMerge() {
		$suffix    = uniqid( 'kses-' );
		$slug      = $suffix;
		$branch    = 'preview/' . $suffix;
		$live_text = 'Editor content ' . $suffix;
		$safe_text = 'Editor preview ' . $suffix;
		$marker    = '<script>window.name = "pmd-xss-' . $suffix . '";</script>';
		$user      = $this->create_user_with_application_password( 'editor', $suffix );
		$post_id   = $this->create_post_via_rest(
			array(
				'slug'    => $slug,
				'title'   => 'Kses ' . $suffix,
				'status'  => 'publish',
				'author'  => $user['id'],
				'content' => '<!-- wp:paragraph --><p>' . $live_text . '</p><!-- /wp:paragraph -->',
			)
		);
		$clone_dir = $this->clone_repo( 'kses', $user['username'], $user['password'] );
		$this->configure_git( $clone_dir );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'checkout', '-b', $branch ) );
		$this->edit_file( $clone_dir . '/post/' . $slug . '.md', $live_text, $safe_text . "\n\n" . $marker );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-am', 'Editor preview with script' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'push', 'origin', 'HEAD:refs/heads/' . $branch ) );

		$preview = $this->curl_get_with_headers( $this->base_url . '/' . rawurlencode( $slug ) . '/?branch=' . rawurlencode( $branch ), true );
		$this->assertSame( 200, $preview['status'] );
		$this->assertStringContainsString( $safe_text, $preview['body'] );
		$this->assertStringNotContainsString( $marker, $preview['body'] );

		$merge = $this->curl_post_json( $this->base_url . '/wp-json/push-md/v1/branches/merge', array( 'branch' => $branch ) );
		$this->assertSame( 200, $merge['status'], 'Admin merge failed: ' . $merge['body'] );
		$this->assertStringContainsString( $safe_text, $this->fetch_content( $post_id, 'posts' ) );
		$this->assertStringNotContainsString( '<script', $this->fetch_content( $post_id, 'posts' ) );
	}

	public function testAuthorAndSubscriberCannotUpdateOrDeletePreviewBranch() {
		$suffix    = uniqid( 'owner-' );
		$branch    = 'preview/' . $suffix;
		$author    = $this->create_user_with_application_password( 'author', $suffix );
		$reader    = $this->create_user_with_application_password( 'subscriber', $suffix );
		$post_id   = $this->create_post_via_rest(
			array(
				'slug'    => $suffix,
				'title'   => 'Owner ' . $suffix,
				'status'  => 'publish',
				'author'  => $author['id'],
				'content' => '<!-- wp:paragraph --><p>Owner live ' . $suffix . '</p><!-- /wp:paragraph -->',
			)
		);
		$admin_dir = $this->clone_repo( 'owner-admin' );
		$this->configure_git( $admin_dir );
		$this->run_cmd( array( 'git', '-C', $admin_dir, 'checkout', '-b', $branch ) );
		$this->edit_file( $admin_dir . '/post/' . $suffix . '.md', 'Owner live', 'Admin preview' );
		$this->run_cmd( array( 'git', '-C', $admin_dir, 'commit', '-am', 'Admin preview' ) );
		$this->run_cmd( array( 'git', '-C', $admin_dir, 'push', 'origin', 'HEAD:refs/heads/' . $branch ) );
		$admin_tip = trim( $this->run_cmd( array( 'git', '-C', $admin_dir, 'rev-parse', 'HEAD' ) )['output'] );

		$this->edit_file( $admin_dir . '/post/' . $suffix . '.md', 'Admin preview', 'Author replacement' );
		$this->run_cmd( array( 'git', '-C', $admin_dir, 'commit', '-am', 'Author replacement' ) );
		$replace = $this->run_cmd( array( 'git', '-C', $admin_dir, 'push', $this->remote_url( $author['username'], $author['password'] ), 'HEAD:refs/heads/' . $branch ), true );
		$delete  = $this->run_cmd( array( 'git', '-C', $admin_dir, 'push', $this->remote_url( $reader['username'], $reader['password'] ), ':refs/heads/' . $branch ), true );

		$this->assertNotSame( 0, $replace['code'] );
		$this->assertStringContainsString( '403', $replace['output'] );
		$this->assertNotSame( 0, $delete['code'] );
		$this->assertStringContainsString( '403', $delete['output'] );
		$this->assertStringContainsString( $admin_tip . "\trefs/heads/" . $branch, $this->run_cmd( array( 'git', 'ls-remote', $this->remote_url() ) )['output'] );
		$this->assertStringContainsString( 'Owner live', $this->fetch_content( $post_id, 'posts' ) );

		$this->delete_preview_branch( $admin_dir, $branch );
	}

	public function testGzipEncodedUploadPackRequestIsDecoded() {
		$body = gzencode( "0014command=ls-refs\n0001000bunborn\n0000" );
		$ch   = curl_init( $this->base_url . '/wp-json/git/v1/md.git/git-upload-pack' );
		curl_setopt_array(
			$ch,
			array(
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_CUSTOMREQUEST  => 'POST',
				CURLOPT_HTTPHEADER     => array(
					$this->auth_header,
					'Content-Type: application/x-git-upload-pack-request',
					'Content-Encoding: gzip',
					'Git-Protocol: version=2',
				),
				CURLOPT_POSTFIELDS     => $body,
			)
		);
		$response = curl_exec( $ch );
		curl_close( $ch );

		$this->assertStringContainsString( 'refs/heads/trunk', $response );
	}

	public function testPreviewBranchRendersChangedTemplatePartForAuthenticatedAdminWithoutMutatingLiveContent() {
		$suffix       = uniqid( 'branch-template-' );
		$branch       = 'preview/' . $suffix;
		$preview_text = 'Preview footer template part ' . $suffix;
		$clone_dir    = $this->clone_repo( 'branch-template' );
		$this->configure_git( $clone_dir );

		$footer_files = glob( $clone_dir . '/wp_template_part/*/footer.html' );
		$this->assertNotEmpty( $footer_files, 'Expected an active theme footer template part.' );
		$footer_path     = $footer_files[0];
		$footer_relative = substr( $footer_path, strlen( $clone_dir ) + 1 );
		$original_footer = file_get_contents( $footer_path );
		$this->assertStringNotContainsString( $preview_text, $this->curl_get_public( $this->base_url . '/' ) );

		$this->run_cmd( array( 'git', '-C', $clone_dir, 'checkout', '-b', $branch ) );
		file_put_contents(
			$footer_path,
			'<!-- wp:group {"layout":{"type":"constrained"}} -->' . "\n"
			. '<div class="wp-block-group">' . "\n"
			. "\t" . '<!-- wp:paragraph -->' . "\n"
			. "\t" . '<p>' . $preview_text . '</p>' . "\n"
			. "\t" . '<!-- /wp:paragraph -->' . "\n"
			. '</div>' . "\n"
			. '<!-- /wp:group -->'
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', $footer_relative ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Preview footer template part' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'push', 'origin', 'HEAD:refs/heads/' . $branch ) );

		$public_preview_response = $this->curl_get_with_headers( $this->base_url . '/?branch=' . rawurlencode( $branch ), false );
		$this->assertSame( 200, $public_preview_response['status'], 'Public preview request should fall back to live content.' );
		$this->assertStringNotContainsString( $preview_text, $public_preview_response['body'] );

		$admin_preview_response = $this->curl_get_with_headers( $this->base_url . '/?branch=' . rawurlencode( $branch ), true );
		$this->assertSame( 200, $admin_preview_response['status'], 'Authenticated preview request should render the branch template part.' );
		$this->assertStringContainsString( $preview_text, $admin_preview_response['body'] );
		$this->assertArrayHasKey( 'x-push-md-preview-branch', $admin_preview_response['headers'] );
		$this->assertSame( array( $branch ), $admin_preview_response['headers']['x-push-md-preview-branch'] );
		$this->assertStringNotContainsString( $preview_text, $this->curl_get_public( $this->base_url . '/' ) );

		$this->run_cmd( array( 'git', '-C', $clone_dir, 'checkout', 'trunk' ) );
		$this->assertSame( $original_footer, file_get_contents( $footer_path ), 'Preview template part push must not mutate the live trunk checkout.' );

		$this->delete_preview_branch( $clone_dir, $branch );
	}

	public function testPreviewBranchRestRoutesRequireAdmin() {
		$suffix        = uniqid( 'branch-permission-' );
		$list_url      = $this->base_url . '/wp-json/wp/v2/push-md-pull-requests?context=edit&status=push_md_active,push_md_merged,push_md_closed';
		$merge_url     = $this->base_url . '/wp-json/push-md/v1/branches/merge';
		$branch        = 'preview/' . $suffix;
		$anonymous     = $this->curl_get_with_headers( $list_url, false );
		$anon_merge    = $this->curl_post_json_with_auth( $merge_url, array( 'branch' => $branch ), false );
		$username      = 'branch-subscriber-' . $suffix;
		$subscriber_id = $this->create_user_via_rest(
			array(
				'username' => $username,
				'email'    => $username . '@example.com',
				'password' => 'subscriber-password-' . $suffix,
				'roles'    => array( 'subscriber' ),
			)
		);
		$subscriber_password = $this->create_application_password_via_rest( $subscriber_id, 'Branch Permission E2E ' . $suffix );
		$subscriber_header   = 'Authorization: Basic ' . base64_encode( $username . ':' . $subscriber_password );
		$subscriber_list     = $this->curl_get_with_headers( $list_url, $subscriber_header );
		$subscriber_merge    = $this->curl_post_json_with_auth( $merge_url, array( 'branch' => $branch ), $subscriber_header );
		$admin_list          = $this->curl_get_with_headers( $list_url, true );
		$admin_pull_requests = json_decode( $admin_list['body'], true );
		$this->assertNotEmpty( $admin_pull_requests, 'The permission test requires an existing Pull Request.' );
		$subscriber_update = $this->curl_post_json_with_auth(
			$this->base_url . '/wp-json/wp/v2/push-md-pull-requests/' . $admin_pull_requests[0]['id'],
			array( 'content' => 'Subscribers cannot edit Pull Request descriptions.' ),
			$subscriber_header
		);

		$this->assertContains( $anonymous['status'], array( 401, 403 ), 'Anonymous branch list request should be denied.' );
		$this->assertContains( $anon_merge['status'], array( 401, 403 ), 'Anonymous branch merge request should be denied.' );
		$this->assertSame( 403, $subscriber_list['status'], 'Subscriber branch list request should be denied.' );
		$this->assertSame( 403, $subscriber_merge['status'], 'Subscriber branch merge request should be denied.' );
		$this->assertSame( 403, $subscriber_update['status'], 'Subscriber Pull Request description updates should be denied.' );
		$this->assertSame( 200, $admin_list['status'], 'Admin branch list request should be allowed.' );
	}

	public function testFullRoundTrip() {
		$hierarchy_suffix = uniqid( 'hierarchy-' );
		$parent_a_slug    = 'parent-a-' . $hierarchy_suffix;
		$parent_b_slug    = 'parent-b-' . $hierarchy_suffix;
		$child_slug       = 'shared-child-' . $hierarchy_suffix;
		$parent_a_id      = $this->create_page_via_rest(
			array(
				'slug'    => $parent_a_slug,
				'title'   => 'Parent A ' . $hierarchy_suffix,
				'status'  => 'publish',
				'content' => '<!-- wp:paragraph --><p>Parent A ' . $hierarchy_suffix . '</p><!-- /wp:paragraph -->',
			)
		);
		$parent_b_id      = $this->create_page_via_rest(
			array(
				'slug'    => $parent_b_slug,
				'title'   => 'Parent B ' . $hierarchy_suffix,
				'status'  => 'publish',
				'content' => '<!-- wp:paragraph --><p>Parent B ' . $hierarchy_suffix . '</p><!-- /wp:paragraph -->',
			)
		);
		$this->create_page_via_rest(
			array(
				'slug'    => $child_slug,
				'title'   => 'Shared Child A ' . $hierarchy_suffix,
				'status'  => 'publish',
				'parent'  => $parent_a_id,
				'content' => '<!-- wp:paragraph --><p>Shared Child A ' . $hierarchy_suffix . '</p><!-- /wp:paragraph -->',
			)
		);
		$this->create_page_via_rest(
			array(
				'slug'    => $child_slug,
				'title'   => 'Shared Child B ' . $hierarchy_suffix,
				'status'  => 'publish',
				'parent'  => $parent_b_id,
				'content' => '<!-- wp:paragraph --><p>Shared Child B ' . $hierarchy_suffix . '</p><!-- /wp:paragraph -->',
			)
		);

		$clone_dir = $this->clone_repo( 'clone' );

		$this->assertFileExists( $clone_dir . '/post/hello-world.md' );
		$this->assertFileExists( $clone_dir . '/page/sample-page.md' );
		$this->assertFileExists( $clone_dir . '/page/' . $parent_a_slug . '/' . $child_slug . '.md' );
		$this->assertFileExists( $clone_dir . '/page/' . $parent_b_slug . '/' . $child_slug . '.md' );
		$this->assertStringContainsString(
			'Shared Child A ' . $hierarchy_suffix,
			file_get_contents( $clone_dir . '/page/' . $parent_a_slug . '/' . $child_slug . '.md' )
		);
		$this->assertStringContainsString(
			'Shared Child B ' . $hierarchy_suffix,
			file_get_contents( $clone_dir . '/page/' . $parent_b_slug . '/' . $child_slug . '.md' )
		);
		$this->assertFileExists( $clone_dir . '/wp_template/blog-home.html' );
		$this->assertNotEmpty( glob( $clone_dir . '/wp_template/*/*.html' ), 'Expected active theme base templates to be exported.' );
		$this->assertNotEmpty( glob( $clone_dir . '/wp_template_part/*/*.html' ), 'Expected active theme base template parts to be exported.' );
		$this->assertNotEmpty( glob( $clone_dir . '/wp_theme/*/theme.json' ), 'Expected active theme theme.json to be exported.' );
		$this->assertNotEmpty( glob( $clone_dir . '/wp_global_styles/*.json' ), 'Expected active theme Global Styles overlay to be exported.' );
		$this->assertFileExists( $clone_dir . '/wp_knowledge/skills/push-md/SKILL.md' );
		$this->assertFileExists( $clone_dir . '/wp_knowledge/skills/push-md-template-editor/SKILL.md' );
		$this->assertStringContainsString(
			'Hello from WordPress',
			file_get_contents( $clone_dir . '/post/hello-world.md' )
		);
		$this->assertStringContainsString(
			'Template from WordPress',
			file_get_contents( $clone_dir . '/wp_template/blog-home.html' )
		);
		$pmd_skill              = file_get_contents( $clone_dir . '/wp_knowledge/skills/push-md/SKILL.md' );
		$template_editor_skill  = file_get_contents( $clone_dir . '/wp_knowledge/skills/push-md-template-editor/SKILL.md' );
		$this->assertStringContainsString(
			'Use the `push-md-template-editor` skill before editing',
			$pmd_skill
		);
		$this->assertStringContainsString(
			'`wp_global_styles/{theme}.json` contains the editable Global Styles overlay',
			$pmd_skill
		);
		$this->assertStringContainsString(
			'do not create flattened files such as `wp_template_part/twentytwentyfive-footer.html`',
			$pmd_skill
		);
		$this->assertStringContainsString(
			'The customized database post keeps the slug `footer` and stores `twentytwentyfive` in the `wp_theme` taxonomy.',
			$pmd_skill
		);
		$this->assertStringContainsString(
			'maps to the template-part ID `twentytwentyfive//footer`',
			$template_editor_skill
		);
		$this->assertStringContainsString(
			'Do not flatten theme-scoped paths into files such as `wp_template_part/twentytwentyfive-footer.html`',
			$template_editor_skill
		);
		$this->assertStringContainsString(
			'Edit `wp_global_styles/{theme}.json` when the user asks for site-wide theme.json-style changes.',
			$template_editor_skill
		);
		$this->assertStringContainsString(
			'Prefer editable core blocks',
			$template_editor_skill
		);
		$this->assertStringContainsString(
			'Run `git status --short` before committing or pushing',
			$template_editor_skill
		);

		// Capture the page ID up front: WordPress mangles the slug to
		// `renamed-sample-page__trashed` once we trash the page in step 6, so a
		// later slug lookup would not find it.
		$sample_page_id = $this->fetch_id_by_slug( 'sample-page', 'pages' );
		$this->assertStringContainsString(
			'id: "' . $sample_page_id . '"',
			file_get_contents( $clone_dir . '/page/sample-page.md' )
		);

		$this->configure_git( $clone_dir );

		$this->run_cmd( array( 'git', '-C', $clone_dir, 'mv', 'page/sample-page.md', 'page/renamed-sample-page.md' ) );
		$this->edit_file(
			$clone_dir . '/page/renamed-sample-page.md',
			'Page from WordPress',
			'Renamed page from Git'
		);
		$this->commit_and_push( $clone_dir, 'page/renamed-sample-page.md', 'Rename page from Git' );
		$this->assertSame( $sample_page_id, $this->fetch_id_by_slug( 'renamed-sample-page', 'pages' ) );
		$this->assert_slug_absent( 'sample-page', 'pages' );
		$this->assertStringContainsString(
			'Renamed page from Git',
			$this->fetch_content( $sample_page_id, 'pages' )
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'pull', '--rebase', 'origin', 'trunk' ) );

		$git_child_slug = 'git-child-' . $hierarchy_suffix;
		file_put_contents(
			$clone_dir . '/page/' . $parent_a_slug . '/' . $git_child_slug . '.md',
			"---\nstatus: \"publish\"\ntitle: \"Git Child $hierarchy_suffix\"\n---\n\nNested child from Git.\n"
		);
		$this->commit_and_push(
			$clone_dir,
			'page/' . $parent_a_slug . '/' . $git_child_slug . '.md',
			'Create nested child page from Git'
		);
		$git_child_id = $this->fetch_id_by_slug( $git_child_slug, 'pages' );
		$git_child    = $this->fetch_rest_item( $git_child_id, 'pages' );
		$this->assertSame( $parent_a_id, intval( $git_child['parent'] ) );
		$this->assertStringContainsString( 'Nested child from Git', $git_child['content']['raw'] );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'pull', '--rebase', 'origin', 'trunk' ) );

		unlink( $clone_dir . '/page/' . $parent_a_slug . '.md' );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', '-A' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Reject parent page delete with children' ) );
		$push_result = $this->run_cmd(
			array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ),
			true
		);
		$this->assertNotSame( 0, $push_result['code'], 'Parent page deletion with remaining children should have been rejected.' );
		$this->assertStringContainsString( 'Push rejected because deleting a parent page while keeping nested child page files would move child content.', $push_result['output'] );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'HEAD~1' ) );

		// Theme source JSON is exported for context, not edited through
		// Push MD.
		$theme_json_files = glob( $clone_dir . '/wp_theme/*/theme.json' );
		file_put_contents( $theme_json_files[0], "\n", FILE_APPEND );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', $theme_json_files[0] ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Edit theme base JSON from Git' ) );
		$push_result = $this->run_cmd(
			array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ),
			true
		);
		$this->assertNotSame( 0, $push_result['code'], 'Theme base JSON edits should have been rejected.' );
		$this->assertStringContainsString( 'Push rejected because theme base files are read-only in Push MD.', $push_result['output'] );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'HEAD~1' ) );

		$global_styles_files = glob( $clone_dir . '/wp_global_styles/*.json' );
		$this->assertNotEmpty( $global_styles_files, 'Expected an editable Global Styles overlay.' );
		$global_styles_path = $global_styles_files[0];
		file_put_contents(
			$global_styles_path,
			'{' . "\n"
			. "\t" . '"version": 3,' . "\n"
			. "\t" . '"styles": {' . "\n"
			. "\t\t" . '"color": {' . "\n"
			. "\t\t\t" . '"background": "#123456",' . "\n"
			. "\t\t\t" . '"text": "#ffffff"' . "\n"
			. "\t\t" . '}' . "\n"
			. "\t" . '}' . "\n"
			. '}'
		);
		$this->commit_and_push(
			$clone_dir,
			substr( $global_styles_path, strlen( $clone_dir ) + 1 ),
			'Customize global styles from Git'
		);
		$this->assertStringContainsString( '#123456', $this->curl_get( $this->base_url . '/' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'pull', '--rebase', 'origin', 'trunk' ) );
		$this->assertStringContainsString( '#123456', file_get_contents( $global_styles_path ) );
		$this->assertStringNotContainsString( 'isGlobalStylesUserThemeJSON', file_get_contents( $global_styles_path ) );

		$footer_files = glob( $clone_dir . '/wp_template_part/*/footer.html' );
		$this->assertNotEmpty( $footer_files, 'Expected an active theme footer template part.' );
		$footer_path  = $footer_files[0];
		$footer_theme = basename( dirname( $footer_path ) );
		file_put_contents(
			$footer_path,
			'<!-- wp:group {"align":"full","style":{"color":{"background":"#ff0000"}},"layout":{"type":"constrained"}} -->' . "\n"
			. '<div class="wp-block-group alignfull" style="background-color:#ff0000">' . "\n"
			. "\t" . '<!-- wp:paragraph {"style":{"color":{"text":"#ffffff"}}} -->' . "\n"
			. "\t" . '<p style="color:#ffffff">Theme footer customized from Git</p>' . "\n"
			. "\t" . '<!-- /wp:paragraph -->' . "\n"
			. '</div>' . "\n"
			. '<!-- /wp:group -->'
		);
		$this->commit_and_push(
			$clone_dir,
			substr( $footer_path, strlen( $clone_dir ) + 1 ),
			'Customize theme footer from Git'
		);
		$footer = json_decode(
			$this->curl_get( $this->base_url . '/wp-json/wp/v2/template-parts/' . rawurlencode( $footer_theme ) . '//footer?context=edit' ),
			true
		);
		$this->assertSame( 'custom', $footer['source'] );
		$this->assertGreaterThan( 0, intval( $footer['wp_id'] ) );
		$this->assertStringContainsString( 'Theme footer customized from Git', $footer['content']['raw'] );
		$this->assertStringContainsString( 'Theme footer customized from Git', $this->curl_get( $this->base_url . '/' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'pull', '--rebase', 'origin', 'trunk' ) );
		$this->assertFileDoesNotExist( $clone_dir . '/wp_template_part/' . $footer_theme . '-footer.html' );

		// 1) Update an existing post via Git push.
		$this->edit_file(
			$clone_dir . '/post/hello-world.md',
			'Hello from WordPress',
			'Updated from Git'
		);
		$this->commit_and_push( $clone_dir, 'post/hello-world.md', 'Update hello world from Git' );

		$post_id = $this->fetch_id_by_slug( 'hello-world', 'posts' );
		$this->assertStringContainsString(
			'Updated from Git',
			$this->fetch_content( $post_id, 'posts' )
		);

		// 2) Pull the resulting sync commit so HEAD is in sync with the
		// server before the next push.
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'pull', '--rebase', 'origin', 'trunk' ) );

		// 2a) A WordPress editor save with Gutenberg inline markup must
		// create a visible Git delta on the next fetch.
		$this->update_post_via_rest(
			$post_id,
			array(
				'content' => '<!-- wp:heading --><h2 class="wp-block-heading">Updated from Git <s>from editor</s></h2><!-- /wp:heading -->',
			)
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'pull', '--rebase', 'origin', 'trunk' ) );
		$this->assertStringContainsString(
			'## Updated from Git ~~from editor~~',
			file_get_contents( $clone_dir . '/post/hello-world.md' )
		);

		// 3) Update and create template HTML files without front matter.
		$this->edit_file(
			$clone_dir . '/wp_template/blog-home.html',
			'Template from WordPress',
			'Template updated from Git'
		);
		file_put_contents(
			$clone_dir . '/wp_template/custom-blog-card.html',
			'<!-- wp:paragraph --><p>Created template from Git.</p><!-- /wp:paragraph -->'
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'wp_template/blog-home.html', 'wp_template/custom-blog-card.html' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Update template HTML from Git' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ) );

		// 4) Template HTML files may be updated or created, but not deleted.
		unlink( $clone_dir . '/wp_template/custom-blog-card.html' );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', '-A' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Delete template HTML from Git' ) );
		$push_result = $this->run_cmd(
			array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ),
			true
		);
		$this->assertNotSame( 0, $push_result['code'], 'Template deletion should have been rejected.' );
		$this->assertStringContainsString( 'Push rejected because template HTML files cannot be deleted or renamed.', $push_result['output'] );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'HEAD~1' ) );

		// 5) Renames are also rejected because the path is the identity.
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'mv', 'wp_template/custom-blog-card.html', 'wp_template/renamed-blog-card.html' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Rename template HTML from Git' ) );
		$push_result = $this->run_cmd(
			array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ),
			true
		);
		$this->assertNotSame( 0, $push_result['code'], 'Template rename should have been rejected.' );
		$this->assertStringContainsString( 'Push rejected because template HTML files cannot be deleted or renamed.', $push_result['output'] );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'HEAD~1' ) );

		// 6) Create a new post and delete an existing page in one push.
		file_put_contents(
			$clone_dir . '/post/created-from-git.md',
			"---\nstatus: \"publish\"\ntitle: \"Created From Git\"\n---\n\nCreated from Git.\n"
		);
		unlink( $clone_dir . '/page/renamed-sample-page.md' );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', '-A' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Create and delete content from Git' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ) );

		$created_id = $this->fetch_id_by_slug( 'created-from-git', 'posts' );
		$this->assertStringContainsString(
			'Created from Git',
			$this->fetch_content( $created_id, 'posts' )
		);
		$this->assertSame( 'trash', $this->fetch_status( $sample_page_id, 'pages' ) );

		// 7) Front matter may carry the WordPress ID for rename
		// continuity, but invalid IDs, slugs, and types are rejected.
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'pull', '--rebase', 'origin', 'trunk' ) );
		file_put_contents(
			$clone_dir . '/post/rejected-id-frontmatter.md',
			"---\nid: \"0\"\nstatus: \"publish\"\ntitle: \"Rejected ID Front Matter\"\n---\n\nThis push must be rejected.\n"
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'post/rejected-id-frontmatter.md' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Reject post id front matter' ) );
		$push_result = $this->run_cmd(
			array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ),
			true
		);
		$this->assertNotSame( 0, $push_result['code'], 'ID front matter should have been rejected.' );
		$this->assertStringContainsString( 'Push rejected because Markdown front matter id must be a positive integer.', $push_result['output'] );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'HEAD~1' ) );

		file_put_contents(
			$clone_dir . '/post/rejected-slug-frontmatter.md',
			"---\nslug: \"rejected-slug-frontmatter\"\nstatus: \"publish\"\ntitle: \"Rejected Slug Front Matter\"\n---\n\nThis push must be rejected.\n"
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'post/rejected-slug-frontmatter.md' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Reject post slug front matter' ) );
		$push_result = $this->run_cmd(
			array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ),
			true
		);
		$this->assertNotSame( 0, $push_result['code'], 'Slug front matter should have been rejected.' );
		$this->assertStringContainsString( 'Push rejected because Markdown front matter must not include a slug.', $push_result['output'] );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'HEAD~1' ) );

		file_put_contents(
			$clone_dir . '/post/rejected-type-frontmatter.md',
			"---\ntype: \"post\"\nstatus: \"publish\"\ntitle: \"Rejected Type Front Matter\"\n---\n\nThis push must be rejected.\n"
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'post/rejected-type-frontmatter.md' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Reject post type front matter' ) );
		$push_result = $this->run_cmd(
			array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ),
			true
		);
		$this->assertNotSame( 0, $push_result['code'], 'Type front matter should have been rejected.' );
		$this->assertStringContainsString( 'Push rejected because Markdown front matter must not include a type.', $push_result['output'] );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'HEAD~1' ) );

		mkdir( $clone_dir . '/post/nested-path' );
		file_put_contents(
			$clone_dir . '/post/nested-path/rejected-nested-path.md',
			"---\nstatus: \"publish\"\ntitle: \"Rejected Nested Path\"\n---\n\nThis push must be rejected.\n"
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'post/nested-path/rejected-nested-path.md' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Reject nested post path' ) );
		$push_result = $this->run_cmd(
			array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ),
			true
		);
		$this->assertNotSame( 0, $push_result['code'], 'Nested post paths should have been rejected.' );
		$this->assertStringContainsString( 'Push rejected because post Markdown files must use post/<slug>.md paths.', $push_result['output'] );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'HEAD~1' ) );

		file_put_contents(
			$clone_dir . '/post/Rejected Upper Slug.md',
			"---\nstatus: \"publish\"\ntitle: \"Rejected Upper Slug\"\n---\n\nThis push must be rejected.\n"
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'post/Rejected Upper Slug.md' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Reject noncanonical post slug' ) );
		$push_result = $this->run_cmd(
			array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ),
			true
		);
		$this->assertNotSame( 0, $push_result['code'], 'Noncanonical post slugs should have been rejected.' );
		$this->assertStringContainsString( 'Push rejected because Markdown file slugs must already match WordPress slug formatting.', $push_result['output'] );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'HEAD~1' ) );

		mkdir( $clone_dir . '/wp_template/Bad Theme' );
		file_put_contents(
			$clone_dir . '/wp_template/Bad Theme/rejected-raw-path.html',
			'<!-- wp:paragraph --><p>This push must be rejected.</p><!-- /wp:paragraph -->'
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'wp_template/Bad Theme/rejected-raw-path.html' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Reject noncanonical template theme path' ) );
		$push_result = $this->run_cmd(
			array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ),
			true
		);
		$this->assertNotSame( 0, $push_result['code'], 'Noncanonical template theme paths should have been rejected.' );
		$this->assertStringContainsString( 'Push rejected because template theme path segments must already match WordPress slug formatting.', $push_result['output'] );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'HEAD~1' ) );

		file_put_contents(
			$clone_dir . '/wp_template/Rejected Raw Slug.html',
			'<!-- wp:paragraph --><p>This push must be rejected.</p><!-- /wp:paragraph -->'
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'wp_template/Rejected Raw Slug.html' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Reject noncanonical template slug path' ) );
		$push_result = $this->run_cmd(
			array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ),
			true
		);
		$this->assertNotSame( 0, $push_result['code'], 'Noncanonical template slug paths should have been rejected.' );
		$this->assertStringContainsString( 'Push rejected because template file slugs must already match WordPress slug formatting.', $push_result['output'] );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'HEAD~1' ) );

		file_put_contents(
			$clone_dir . '/wp_template/rejected-plain-html.html',
			"<div>This push must be rejected.</div>\n"
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'wp_template/rejected-plain-html.html' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Reject plain template HTML' ) );
		$push_result = $this->run_cmd(
			array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ),
			true
		);
		$this->assertNotSame( 0, $push_result['code'], 'Plain template HTML should have been rejected.' );
		$this->assertStringContainsString( 'Push rejected because template HTML files must contain serialized Gutenberg block markup.', $push_result['output'] );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'HEAD~1' ) );

		file_put_contents(
			$clone_dir . '/wp_global_styles/Bad-Theme.json',
			"{\"version\":3,\"settings\":{},\"styles\":{}}\n"
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'wp_global_styles/Bad-Theme.json' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Reject noncanonical Global Styles path' ) );
		$push_result = $this->run_cmd(
			array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ),
			true
		);
		$this->assertNotSame( 0, $push_result['code'], 'Noncanonical Global Styles filenames should have been rejected.' );
		$this->assertStringContainsString( 'Push rejected because the Global Styles theme filename must already match WordPress slug formatting.', $push_result['output'] );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'HEAD~1' ) );

		if ( @symlink( '../post/hello-world.md', $clone_dir . '/post/rejected-symlink.md' ) ) {
			$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'post/rejected-symlink.md' ) );
			$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Reject arbitrary symlink' ) );
			$push_result = $this->run_cmd(
				array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ),
				true
			);
			$this->assertNotSame( 0, $push_result['code'], 'Arbitrary symlinks should have been rejected.' );
			$this->assertStringContainsString( 'Push rejected because symlink files are generated by Push MD and cannot be created or modified.', $push_result['output'] );
			$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'HEAD~1' ) );
		}

		if ( is_link( $clone_dir . '/AGENTS.md' ) ) {
			$this->run_cmd( array( 'git', '-C', $clone_dir, 'rm', 'AGENTS.md' ) );
			$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Reject generated symlink deletion' ) );
			$push_result = $this->run_cmd(
				array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ),
				true
			);
			$this->assertNotSame( 0, $push_result['code'], 'Generated symlink deletion should have been rejected.' );
			$this->assertStringContainsString( 'Push rejected because symlink files are generated by Push MD and cannot be deleted or modified.', $push_result['output'] );
			$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'HEAD~1' ) );
		}

		file_put_contents(
			$clone_dir . '/post/rejected-executable.md',
			"---\nstatus: \"publish\"\ntitle: \"Rejected Executable\"\n---\n\nThis push must be rejected.\n"
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'post/rejected-executable.md' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'update-index', '--chmod=+x', 'post/rejected-executable.md' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Reject executable content file' ) );
		$push_result = $this->run_cmd(
			array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ),
			true
		);
		$this->assertNotSame( 0, $push_result['code'], 'Executable content files should have been rejected.' );
		$this->assertStringContainsString( 'Push rejected because executable file modes are not supported by Push MD content exports.', $push_result['output'] );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'HEAD~1' ) );

		file_put_contents(
			$clone_dir . '/post/rejected-multi-ref.md',
			"---\nstatus: \"publish\"\ntitle: \"Rejected Multi Ref\"\n---\n\nThis push must be rejected before WordPress writes.\n"
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'post/rejected-multi-ref.md' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Reject multi-ref push' ) );
		$push_result = $this->run_cmd(
			array( 'git', '-C', $clone_dir, 'push', 'origin', 'HEAD:trunk', 'HEAD:refs/heads/rejected-multi-ref' ),
			true
		);
		$this->assertNotSame( 0, $push_result['code'], 'Multi-ref pushes should have been rejected.' );
		$this->assertStringContainsString( 'Push rejected because Push MD only accepts one ref update at a time.', $push_result['output'] );
		$this->assert_slug_absent( 'rejected-multi-ref', 'posts' );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'HEAD~1' ) );

		$push_result = $this->run_cmd(
			array( 'git', '-C', $clone_dir, 'push', 'origin', ':trunk' ),
			true
		);
		$this->assertNotSame( 0, $push_result['code'], 'Deleting trunk should have been rejected.' );
		$this->assertStringContainsString( 'Push rejected because deleting trunk is not supported.', $push_result['output'] );

		// 8) Push validation must finish before any WordPress writes.
		file_put_contents(
			$clone_dir . '/page/atomic-valid-page.md',
			"---\nstatus: \"publish\"\ntitle: \"Atomic Valid Page\"\n---\n\nThis page must not be written if the push is rejected.\n"
		);
		file_put_contents(
			$clone_dir . '/post/atomic-invalid-status.md',
			"---\nstatus: \"invalid-status\"\ntitle: \"Atomic Invalid Status\"\n---\n\nThis push must be rejected.\n"
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'page/atomic-valid-page.md', 'post/atomic-invalid-status.md' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Reject atomic partial writes' ) );
		$push_result = $this->run_cmd(
			array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ),
			true
		);
		$this->assertNotSame( 0, $push_result['code'], 'Invalid status push should have been rejected.' );
		$this->assertStringContainsString( 'Push rejected because "invalid-status" is not a supported post status.', $push_result['output'] );
		$this->assert_slug_absent( 'atomic-valid-page', 'pages' );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'HEAD~1' ) );

		file_put_contents(
			$clone_dir . '/post/rejected-frontmatter.md',
			"---\nstatus: \"publish\"\ntitle: \"Rejected Front Matter\"\n\nThis push must be rejected.\n"
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'post/rejected-frontmatter.md' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Reject malformed front matter' ) );
		$push_result = $this->run_cmd(
			array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ),
			true
		);
		$this->assertNotSame( 0, $push_result['code'], 'Malformed front matter should have been rejected.' );
		$this->assertStringContainsString( 'Push rejected because Markdown front matter is missing its closing --- fence.', $push_result['output'] );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'HEAD~1' ) );

		file_put_contents(
			$clone_dir . '/post/rejected-invalid-date.md',
			"---\nstatus: \"publish\"\ndate: \"not a date\"\ntitle: \"Rejected Invalid Date\"\n---\n\nThis push must be rejected.\n"
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'post/rejected-invalid-date.md' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Reject invalid front matter date' ) );
		$push_result = $this->run_cmd(
			array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ),
			true
		);
		$this->assertNotSame( 0, $push_result['code'], 'Invalid date front matter should have been rejected.' );
		$this->assertStringContainsString( 'Push rejected because Markdown front matter date is invalid.', $push_result['output'] );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'HEAD~1' ) );

		file_put_contents(
			$clone_dir . '/post/rejected-impossible-date.md',
			"---\nstatus: \"publish\"\ndate: \"2024-02-31\"\ntitle: \"Rejected Impossible Date\"\n---\n\nThis push must be rejected.\n"
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'post/rejected-impossible-date.md' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Reject impossible front matter date' ) );
		$push_result = $this->run_cmd(
			array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ),
			true
		);
		$this->assertNotSame( 0, $push_result['code'], 'Impossible date front matter should have been rejected.' );
		$this->assertStringContainsString( 'Push rejected because Markdown front matter date is invalid.', $push_result['output'] );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'HEAD~1' ) );

		file_put_contents(
			$clone_dir . '/post/rejected-scheduled-no-date.md',
			"---\nstatus: \"scheduled\"\ntitle: \"Rejected Scheduled No Date\"\n---\n\nThis push must be rejected.\n"
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'post/rejected-scheduled-no-date.md' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Reject scheduled post without date' ) );
		$push_result = $this->run_cmd(
			array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ),
			true
		);
		$this->assertNotSame( 0, $push_result['code'], 'Scheduled posts without dates should have been rejected.' );
		$this->assertStringContainsString( 'Push rejected because scheduled posts must include a future date.', $push_result['output'] );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'HEAD~1' ) );

		file_put_contents(
			$clone_dir . '/post/rejected-scheduled-past-date.md',
			"---\nstatus: \"scheduled\"\ndate: \"2000-01-01T00:00:00Z\"\ntitle: \"Rejected Scheduled Past Date\"\n---\n\nThis push must be rejected.\n"
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'post/rejected-scheduled-past-date.md' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Reject scheduled post with past date' ) );
		$push_result = $this->run_cmd(
			array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ),
			true
		);
			$this->assertNotSame( 0, $push_result['code'], 'Scheduled posts with past dates should have been rejected.' );
			$this->assertStringContainsString( 'Push rejected because scheduled posts must include a date in the future.', $push_result['output'] );
			$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'HEAD~1' ) );

			file_put_contents(
				$clone_dir . '/post/rejected-published-future-date.md',
				"---\nstatus: \"publish\"\ndate: \"2099-01-01T00:00:00Z\"\ntitle: \"Rejected Published Future Date\"\n---\n\nThis push must be rejected.\n"
			);
			$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'post/rejected-published-future-date.md' ) );
			$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Reject published post with future date' ) );
			$push_result = $this->run_cmd(
				array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ),
				true
			);
			$this->assertNotSame( 0, $push_result['code'], 'Published posts with future dates should have been rejected.' );
			$this->assertStringContainsString( 'Push rejected because published posts must not include a future date.', $push_result['output'] );
			$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'HEAD~1' ) );

			file_put_contents(
				$clone_dir . '/post/rejected-nul-byte.md',
				"---\nstatus: \"publish\"\ntitle: \"Rejected NUL Byte\"\n---\n\nBefore " . "\0" . " after.\n"
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'post/rejected-nul-byte.md' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Reject NUL byte content' ) );
		$push_result = $this->run_cmd(
			array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ),
			true
		);
		$this->assertNotSame( 0, $push_result['code'], 'NUL byte content should have been rejected.' );
		$this->assertStringContainsString( 'Push rejected because content files must not contain NUL bytes.', $push_result['output'] );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'HEAD~1' ) );

		file_put_contents(
			$clone_dir . '/post/rejected-array-title.md',
			"---\nstatus: \"publish\"\ntitle:\n  - \"Array Title\"\n---\n\nThis push must be rejected.\n"
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'post/rejected-array-title.md' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Reject array front matter title' ) );
		$push_result = $this->run_cmd(
			array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ),
			true
		);
		$this->assertNotSame( 0, $push_result['code'], 'Array title front matter should have been rejected.' );
		$this->assertStringContainsString( 'Push rejected because Markdown front matter field "title" must be a scalar string or number.', $push_result['output'] );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'HEAD~1' ) );

		file_put_contents(
			$clone_dir . '/post/rejected-unknown-frontmatter.md',
			"---\nstatus: \"publish\"\nauthor: \"admin\"\ntitle: \"Rejected Unknown Front Matter\"\n---\n\nThis push must be rejected.\n"
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'post/rejected-unknown-frontmatter.md' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Reject unknown front matter' ) );
		$push_result = $this->run_cmd(
			array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ),
			true
		);
		$this->assertNotSame( 0, $push_result['code'], 'Unknown front matter should have been rejected.' );
		$this->assertStringContainsString( 'Push rejected because Markdown front matter field "author" is not supported.', $push_result['output'] );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'HEAD~1' ) );

		file_put_contents(
			$clone_dir . '/post/rejected-block-markup.md',
			"---\nstatus: \"publish\"\ntitle: \"Rejected Block Markup\"\n---\n\n<!-- wp:group {bad json} -->\nBroken block markup.\n<!-- /wp:group -->\n"
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'post/rejected-block-markup.md' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Reject malformed block markup' ) );
		$push_result = $this->run_cmd(
			array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ),
			true
		);
		$this->assertNotSame( 0, $push_result['code'], 'Malformed block markup should have been rejected.' );
		$this->assertStringContainsString( 'Push rejected because the content contains malformed Gutenberg block', $push_result['output'] );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'HEAD~1' ) );

		file_put_contents(
			$clone_dir . '/post/rejected-mismatched-blocks.md',
			"---\nstatus: \"publish\"\ntitle: \"Rejected Mismatched Blocks\"\n---\n\n<!-- wp:paragraph -->\n<p>Broken block markup.</p>\n<!-- /wp:group -->\n"
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'post/rejected-mismatched-blocks.md' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Reject mismatched block markup' ) );
		$push_result = $this->run_cmd(
			array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ),
			true
		);
		$this->assertNotSame( 0, $push_result['code'], 'Mismatched block delimiters should have been rejected.' );
		$this->assertStringContainsString( 'Push rejected because the content contains mismatched Gutenberg block delimiters.', $push_result['output'] );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'HEAD~1' ) );

		file_put_contents(
			$clone_dir . '/post/rejected-raw-block-in-markdown.md',
			"---\nstatus: \"publish\"\ntitle: \"Rejected Raw Block In Markdown\"\n---\n\n<!-- wp:acme/custom-block-2 {\"flag\":true} /-->\n"
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'post/rejected-raw-block-in-markdown.md' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Reject raw block in Markdown' ) );
		$push_result = $this->run_cmd(
			array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ),
			true
		);
		$this->assertNotSame( 0, $push_result['code'], 'Raw block delimiters in Markdown should have been rejected.' );
		$this->assertStringContainsString( 'Push rejected because Markdown content must not embed raw Gutenberg block delimiters inside HTML blocks.', $push_result['output'] );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'reset', '--hard', 'HEAD~1' ) );

		file_put_contents(
			$clone_dir . '/wp_template/custom-acme-block.html',
			'<!-- wp:acme/custom-block-2 {"flag":true} /-->'
		);
		$this->commit_and_push( $clone_dir, 'wp_template/custom-acme-block.html', 'Accept custom block markup' );

		file_put_contents(
			$clone_dir . '/post/delete-restore-e2e.md',
			"---\nstatus: \"publish\"\ntitle: \"Delete Restore E2E\"\n---\n\nRestore the same WordPress post.\n"
		);
		$this->commit_and_push( $clone_dir, 'post/delete-restore-e2e.md', 'Create delete restore post' );
		$restore_id = $this->fetch_id_by_slug( 'delete-restore-e2e', 'posts' );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'pull', '--rebase', 'origin', 'trunk' ) );
		unlink( $clone_dir . '/post/delete-restore-e2e.md' );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', '-A' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Trash delete restore post' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ) );
		$this->assertSame( 'trash', $this->fetch_status( $restore_id, 'posts' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'pull', '--rebase', 'origin', 'trunk' ) );
		file_put_contents(
			$clone_dir . '/post/delete-restore-e2e.md',
			"---\nstatus: \"publish\"\ntitle: \"Delete Restore E2E\"\n---\n\nRestored through Git.\n"
		);
		$this->commit_and_push( $clone_dir, 'post/delete-restore-e2e.md', 'Restore delete restore post' );
		$this->assertSame( $restore_id, $this->fetch_id_by_slug( 'delete-restore-e2e', 'posts' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'pull', '--rebase', 'origin', 'trunk' ) );

		// 9) Stale push: an out-of-date local commit must be rejected.
		$this->edit_file(
			$clone_dir . '/post/hello-world.md',
			'Updated from Git ~~from editor~~',
			'Stale local edit'
		);
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'add', 'post/hello-world.md' ) );
		$this->run_cmd( array( 'git', '-C', $clone_dir, 'commit', '-m', 'Stale local edit' ) );

		$this->update_post_via_rest(
			$post_id,
			array(
				'content' => '<!-- wp:paragraph --><p>Updated in WordPress</p><!-- /wp:paragraph -->',
			)
		);

		$push_result = $this->run_cmd(
			array( 'git', '-C', $clone_dir, 'push', 'origin', 'trunk' ),
			true
		);
		$this->assertNotSame( 0, $push_result['code'], 'Stale push should have been rejected.' );

		// 10) Persistence proof: a brand-new clone (no shared state with
		// $clone_dir) must see every commit and file from above.
		$fresh = $this->clone_repo( 'fresh' );
		$this->assertFileExists( $fresh . '/post/hello-world.md' );
		$this->assertFileExists( $fresh . '/post/created-from-git.md' );
		$this->assertFileExists( $fresh . '/wp_template/blog-home.html' );
		$this->assertFileExists( $fresh . '/wp_template/custom-blog-card.html' );
		$this->assertFileExists( $fresh . '/wp_template/custom-acme-block.html' );
		$this->assertFileDoesNotExist( $fresh . '/page/sample-page.md' );
		$this->assertFileDoesNotExist( $fresh . '/page/renamed-sample-page.md' );
		$this->assertFileDoesNotExist( $fresh . '/wp_template/renamed-blog-card.html' );
		$this->assertFileExists( $fresh . '/post/delete-restore-e2e.md' );
		$this->assertStringContainsString(
			'Template updated from Git',
			file_get_contents( $fresh . '/wp_template/blog-home.html' )
		);
		$this->assertStringContainsString(
			'Created template from Git',
			file_get_contents( $fresh . '/wp_template/custom-blog-card.html' )
		);
		$this->assertStringContainsString(
			'wp:acme/custom-block-2',
			file_get_contents( $fresh . '/wp_template/custom-acme-block.html' )
		);
		$log = $this->run_cmd( array( 'git', '-C', $fresh, 'log', '--format=%s' ) );
		$this->assertStringContainsString( 'Update hello world from Git', $log['output'] );
		$this->assertStringContainsString( 'Rename page from Git', $log['output'] );
		$this->assertStringContainsString( 'Update template HTML from Git', $log['output'] );
		$this->assertStringContainsString( 'Create and delete content from Git', $log['output'] );

		// 11) Pull Requests use the native CPT REST controller.
		$this->assertSame(
			200,
			$this->http_status( $this->base_url . '/wp-json/wp/v2/types/push_md_pull_request' )
		);
	}

	private function remote_url( $username = null, $password = null ) {
		$parts = parse_url( $this->base_url );
		$auth  = rawurlencode( $username ? $username : $this->username ) . ':' . rawurlencode( $password ? $password : $this->password );
		$host  = $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );

		return $parts['scheme'] . '://' . $auth . '@' . $host . '/wp-json/git/v1/md.git';
	}

	private function clone_repo( $name, $username = null, $password = null ) {
		$dir = $this->work_dir . '/' . $name;
		$this->run_cmd(
			array( 'git', '-c', 'protocol.version=2', 'clone', $this->remote_url( $username, $password ), $dir )
		);
		$status = $this->run_cmd( array( 'git', '-C', $dir, 'status', '--porcelain' ) );
		$this->assertSame( '', trim( $status['output'] ), 'Fresh clones should not have staged or unstaged changes.' );

		return $dir;
	}

	private function configure_git( $dir ) {
		$this->run_cmd( array( 'git', '-C', $dir, 'config', 'user.name', 'Push MD E2E' ) );
		$this->run_cmd( array( 'git', '-C', $dir, 'config', 'user.email', 'push-md-e2e@example.com' ) );
	}

	private function edit_file( $path, $needle, $replacement ) {
		$contents = file_get_contents( $path );
		file_put_contents( $path, str_replace( $needle, $replacement, $contents ) );
	}

	private function commit_and_push( $dir, $relative_path, $message ) {
		$this->run_cmd( array( 'git', '-C', $dir, 'add', $relative_path ) );
		$this->run_cmd( array( 'git', '-C', $dir, 'commit', '-m', $message ) );
		$this->run_cmd( array( 'git', '-C', $dir, 'push', 'origin', 'trunk' ) );
	}

	private function fetch_id_by_slug( $slug, $endpoint ) {
		$url = $this->base_url . '/wp-json/wp/v2/' . $endpoint
			. '?slug=' . rawurlencode( $slug ) . '&context=edit';
		$body  = $this->curl_get( $url );
		$items = json_decode( $body, true );
		$this->assertIsArray( $items, "Unexpected REST response for $endpoint?slug=$slug: $body" );
		$this->assertNotEmpty( $items, "No $endpoint match for slug $slug" );

		return intval( $items[0]['id'] );
	}

	private function assert_slug_absent( $slug, $endpoint ) {
		$url = $this->base_url . '/wp-json/wp/v2/' . $endpoint
			. '?slug=' . rawurlencode( $slug ) . '&context=edit';
		$body  = $this->curl_get( $url );
		$items = json_decode( $body, true );
		$this->assertIsArray( $items, "Unexpected REST response for $endpoint?slug=$slug: $body" );
		$this->assertSame( array(), $items, "Unexpected $endpoint match for slug $slug" );
	}

	private function fetch_content( $id, $endpoint ) {
		$body = $this->curl_get( $this->base_url . '/wp-json/wp/v2/' . $endpoint . '/' . $id . '?context=edit' );
		$post = json_decode( $body, true );

		return $post['content']['raw'];
	}

	private function fetch_status( $id, $endpoint ) {
		$body = $this->curl_get( $this->base_url . '/wp-json/wp/v2/' . $endpoint . '/' . $id . '?context=edit' );
		$post = json_decode( $body, true );

		return $post['status'];
	}

	private function fetch_rest_item( $id, $endpoint ) {
		$body = $this->curl_get( $this->base_url . '/wp-json/wp/v2/' . $endpoint . '/' . $id . '?context=edit' );
		$item = json_decode( $body, true );
		$this->assertIsArray( $item, "Unexpected REST response for $endpoint/$id: $body" );

		return $item;
	}

	private function create_page_via_rest( array $payload ) {
		$ch = curl_init( $this->base_url . '/wp-json/wp/v2/pages?context=edit' );
		curl_setopt_array(
			$ch,
			array(
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_CUSTOMREQUEST  => 'POST',
				CURLOPT_HTTPHEADER     => array( $this->auth_header, 'Content-Type: application/json' ),
				CURLOPT_POSTFIELDS     => pmd_e2e_json_encode( $payload ),
			)
		);
		$response = curl_exec( $ch );
		$status   = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		curl_close( $ch );
		$this->assertTrue( 200 === $status || 201 === $status, "REST page create failed: $response" );

		$page = json_decode( $response, true );
		$this->assertIsArray( $page, "Unexpected REST page create response: $response" );
		$this->assertArrayHasKey( 'id', $page, "REST page create response had no ID: $response" );

		return intval( $page['id'] );
	}

	private function create_post_via_rest( array $payload ) {
		$ch = curl_init( $this->base_url . '/wp-json/wp/v2/posts?context=edit' );
		curl_setopt_array(
			$ch,
			array(
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_CUSTOMREQUEST  => 'POST',
				CURLOPT_HTTPHEADER     => array( $this->auth_header, 'Content-Type: application/json' ),
				CURLOPT_POSTFIELDS     => pmd_e2e_json_encode( $payload ),
			)
		);
		$response = curl_exec( $ch );
		$status   = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		curl_close( $ch );
		$this->assertTrue( 200 === $status || 201 === $status, "REST post create failed: $response" );

		$post = json_decode( $response, true );
		$this->assertIsArray( $post, "Unexpected REST post create response: $response" );
		$this->assertArrayHasKey( 'id', $post, "REST post create response had no ID: $response" );

		return intval( $post['id'] );
	}

	private function update_page_via_rest( $id, array $payload ) {
		$ch = curl_init( $this->base_url . '/wp-json/wp/v2/pages/' . $id . '?context=edit' );
		curl_setopt_array(
			$ch,
			array(
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_CUSTOMREQUEST  => 'POST',
				CURLOPT_HTTPHEADER     => array( $this->auth_header, 'Content-Type: application/json' ),
				CURLOPT_POSTFIELDS     => pmd_e2e_json_encode( $payload ),
			)
		);
		$response = curl_exec( $ch );
		$status   = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		curl_close( $ch );
		$this->assertSame( 200, $status, "REST page update failed: $response" );
	}

	private function delete_page_via_rest( $id ) {
		$ch = curl_init( $this->base_url . '/wp-json/wp/v2/pages/' . $id . '?context=edit' );
		curl_setopt_array(
			$ch,
			array(
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_CUSTOMREQUEST  => 'DELETE',
				CURLOPT_HTTPHEADER     => array( $this->auth_header ),
			)
		);
		$response = curl_exec( $ch );
		$status   = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		curl_close( $ch );
		$this->assertSame( 200, $status, "REST page delete failed: $response" );
	}

	private function update_post_via_rest( $id, array $payload ) {
		$ch = curl_init( $this->base_url . '/wp-json/wp/v2/posts/' . $id . '?context=edit' );
		curl_setopt_array(
			$ch,
			array(
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_CUSTOMREQUEST  => 'POST',
				CURLOPT_HTTPHEADER     => array( $this->auth_header, 'Content-Type: application/json' ),
				CURLOPT_POSTFIELDS     => pmd_e2e_json_encode( $payload ),
			)
		);
		$response = curl_exec( $ch );
		$status   = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		curl_close( $ch );
		$this->assertSame( 200, $status, "REST update failed: $response" );
	}

	private function create_user_via_rest( array $payload ) {
		$response = $this->curl_post_json( $this->base_url . '/wp-json/wp/v2/users?context=edit', $payload );
		$this->assertTrue( 200 === $response['status'] || 201 === $response['status'], 'REST user create failed: ' . $response['body'] );

		$user = json_decode( $response['body'], true );
		$this->assertIsArray( $user, 'Unexpected REST user create response: ' . $response['body'] );
		$this->assertArrayHasKey( 'id', $user, 'REST user create response had no ID: ' . $response['body'] );

		return intval( $user['id'] );
	}

	private function create_application_password_via_rest( $user_id, $name ) {
		$response = $this->curl_post_json(
			$this->base_url . '/wp-json/wp/v2/users/' . $user_id . '/application-passwords',
			array(
				'name' => $name,
			)
		);
		$this->assertTrue( 200 === $response['status'] || 201 === $response['status'], 'REST application password create failed: ' . $response['body'] );

		$app_password = json_decode( $response['body'], true );
		$this->assertIsArray( $app_password, 'Unexpected REST application password create response: ' . $response['body'] );
		$this->assertArrayHasKey( 'password', $app_password, 'REST application password create response had no password: ' . $response['body'] );

		return preg_replace( '/\s+/', '', $app_password['password'] );
	}

	private function create_user_with_application_password( $role, $suffix ) {
		$username = 'pmd-reader-' . $role . '-' . $suffix;
		$user_id  = $this->create_user_via_rest(
			array(
				'username' => $username,
				'email'    => $username . '@example.com',
				'password' => 'password-' . $suffix,
				'roles'    => array( $role ),
			)
		);
		$password = $this->create_application_password_via_rest( $user_id, ucfirst( $role ) . ' E2E ' . $suffix );

		return array(
			'id'       => $user_id,
			'username' => $username,
			'password' => $password,
			'header'   => 'Authorization: Basic ' . base64_encode( $username . ':' . $password ),
		);
	}

	private function build_pack( $clone_dir, $old_oid, $new_oid ) {
		$pack_file = $this->work_dir . '/objects.pack';
		$command   = 'printf %s ' . escapeshellarg( "$new_oid\n^$old_oid\n" )
			. ' | git -C ' . escapeshellarg( $clone_dir ) . ' pack-objects --stdout --revs > ' . escapeshellarg( $pack_file );
		exec( $command, $output, $code );
		$this->assertSame( 0, $code, 'git pack-objects failed.' );

		return file_get_contents( $pack_file );
	}

	private function post_receive_pack( array $command_lines, $pack, $auth_header ) {
		$body = '';
		foreach ( $command_lines as $line ) {
			$body .= sprintf( '%04x', strlen( $line ) + 4 ) . $line;
		}
		$body .= '0000' . $pack;

		$ch = curl_init( $this->base_url . '/wp-json/git/v1/md.git/git-receive-pack' );
		curl_setopt_array(
			$ch,
			array(
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_CUSTOMREQUEST  => 'POST',
				CURLOPT_HTTPHEADER     => array( $auth_header, 'Content-Type: application/x-git-receive-pack-request' ),
				CURLOPT_POSTFIELDS     => $body,
			)
		);
		$response = curl_exec( $ch );
		$status   = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		curl_close( $ch );

		return array(
			'status' => $status,
			'body'   => $response,
		);
	}

	private function curl_get( $url ) {
		$ch = curl_init( $url );
		curl_setopt_array(
			$ch,
			array(
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_HTTPHEADER     => array( $this->auth_header ),
			)
		);
		$body = curl_exec( $ch );
		curl_close( $ch );

		return $body;
	}

	private function curl_get_public( $url ) {
		$ch = curl_init( $url );
		curl_setopt_array(
			$ch,
			array(
				CURLOPT_RETURNTRANSFER => true,
			)
		);
		$body = curl_exec( $ch );
		curl_close( $ch );

		return $body;
	}

	private function curl_get_with_headers( $url, $authenticated ) {
		$headers = array();
		$request_headers = $this->request_headers_for_auth( $authenticated );
		$options = array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HEADERFUNCTION => function ( $ch, $header ) use ( &$headers ) {
				unset( $ch );
				$length = strlen( $header );
				$header = trim( $header );
				if ( false !== strpos( $header, ':' ) ) {
					list( $name, $value ) = explode( ':', $header, 2 );
					$name = strtolower( trim( $name ) );
					if ( ! isset( $headers[ $name ] ) ) {
						$headers[ $name ] = array();
					}
					$headers[ $name ][] = trim( $value );
				}

				return $length;
			},
		);
		if ( $request_headers ) {
			$options[ CURLOPT_HTTPHEADER ] = $request_headers;
		}

		$ch = curl_init( $url );
		curl_setopt_array( $ch, $options );
		$body   = curl_exec( $ch );
		$status = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		curl_close( $ch );

		return array(
			'status'  => $status,
			'headers' => $headers,
			'body'    => $body,
		);
	}

	private function curl_post_json( $url, array $payload ) {
		return $this->curl_post_json_with_auth( $url, $payload, true );
	}

	private function curl_delete( $url ) {
		$ch = curl_init( $url );
		curl_setopt_array(
			$ch,
			array(
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_CUSTOMREQUEST  => 'DELETE',
				CURLOPT_HTTPHEADER     => array( $this->auth_header ),
			)
		);
		$body   = curl_exec( $ch );
		$status = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		curl_close( $ch );

		return array(
			'status' => $status,
			'body'   => $body,
		);
	}

	private function curl_post_json_with_auth( $url, array $payload, $authenticated ) {
		$ch = curl_init( $url );
		curl_setopt_array(
			$ch,
			array(
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_CUSTOMREQUEST  => 'POST',
				CURLOPT_HTTPHEADER     => $this->request_headers_for_auth( $authenticated, true ),
				CURLOPT_POSTFIELDS     => pmd_e2e_json_encode( $payload ),
			)
		);
		$body   = curl_exec( $ch );
		$status = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		curl_close( $ch );

		return array(
			'status' => $status,
			'body'   => $body,
		);
	}

	private function request_headers_for_auth( $authenticated, $include_json = false ) {
		$headers = array();
		if ( true === $authenticated ) {
			$headers[] = $this->auth_header;
		} elseif ( is_string( $authenticated ) && '' !== $authenticated ) {
			$headers[] = $authenticated;
		}
		if ( $include_json ) {
			$headers[] = 'Content-Type: application/json';
		}

		return $headers;
	}

	private function delete_preview_branch( $clone_dir, $branch ) {
		$delete_result = $this->run_cmd( array( 'git', '-C', $clone_dir, 'push', 'origin', ':refs/heads/' . $branch ) );
		$this->assertStringContainsString( 'Push MD deleted preview branch ' . $branch . '.', $delete_result['output'] );
	}

	private function http_status( $url ) {
		$ch = curl_init( $url );
		curl_setopt_array(
			$ch,
			array(
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_NOBODY         => true,
				CURLOPT_HTTPHEADER     => array( $this->auth_header ),
			)
		);
		curl_exec( $ch );
		$status = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		curl_close( $ch );

		return $status;
	}

	private function count_revisions( $id, $endpoint ) {
		$body      = $this->curl_get( $this->base_url . '/wp-json/wp/v2/' . $endpoint . '/' . $id . '/revisions?context=edit' );
		$revisions = json_decode( $body, true );
		$this->assertIsArray( $revisions, "Unexpected revisions response for $endpoint/$id: $body" );

		return count( $revisions );
	}

	private function get_pull_requests() {
		$url   = $this->base_url . '/wp-json/wp/v2/push-md-pull-requests'
			. '?context=edit&per_page=100&status=push_md_active,push_md_merged,push_md_closed'
			. '&_fields=id,status,date,modified,author,meta,push_md_preview_url,push_md_diff';
		$body  = $this->curl_get( $url );
		$items = json_decode( $body, true );
		$this->assertIsArray( $items, 'Unexpected Pull Request listing response: ' . $body );

		$pull_requests = array();
		foreach ( $items as $item ) {
			$meta   = isset( $item['meta'] ) && is_array( $item['meta'] ) ? $item['meta'] : array();
			$status = isset( $item['status'] ) ? $item['status'] : '';
			$diff   = isset( $item['push_md_diff'] ) && is_array( $item['push_md_diff'] )
				? $item['push_md_diff']
				: array( 'files' => array() );
			$changed_urls = array();
			foreach ( $diff['files'] as $file ) {
				$changed_urls[] = array(
					'action' => isset( $file['action'] ) ? $file['action'] : '',
					'path'   => isset( $file['path'] ) ? $file['path'] : '',
					'url'    => isset( $file['preview_url'] ) ? $file['preview_url'] : '',
				);
			}

			$pull_request = array(
				'pull_request_id' => isset( $item['id'] ) ? intval( $item['id'] ) : 0,
				'branch'          => isset( $meta['push_md_branch'] ) ? $meta['push_md_branch'] : '',
				'owner'           => isset( $item['author'] ) ? intval( $item['author'] ) : 0,
				'base_oid'        => isset( $meta['push_md_base_oid'] ) ? $meta['push_md_base_oid'] : '',
				'tip_oid'         => isset( $meta['push_md_tip_oid'] ) ? $meta['push_md_tip_oid'] : '',
				'review_state'    => isset( $meta['push_md_review_state'] ) ? $meta['push_md_review_state'] : 'pending',
				'url'             => isset( $item['push_md_preview_url'] ) ? $item['push_md_preview_url'] : '',
				'status'          => str_replace( 'push_md_', '', $status ),
				'active'          => 'push_md_active' === $status,
				'created_at'      => isset( $item['date'] ) ? strtotime( $item['date'] ) : 0,
				'updated_at'      => isset( $item['modified'] ) ? strtotime( $item['modified'] ) : 0,
				'changed_urls'    => $changed_urls,
				'diff'            => $diff,
			);
			if ( 'push_md_merged' === $status ) {
				$pull_request['merged_oid'] = isset( $meta['push_md_merged_oid'] ) ? $meta['push_md_merged_oid'] : '';
				$pull_request['merged_by']  = isset( $meta['push_md_merged_by'] ) ? intval( $meta['push_md_merged_by'] ) : 0;
				$pull_request['merged_at']  = $pull_request['updated_at'];
			}
			$pull_requests[] = $pull_request;
		}

		return $pull_requests;
	}

	private function find_diff_anchor( $files ) {
		foreach ( $files as $file ) {
			if ( empty( $file['path'] ) || empty( $file['rows'] ) ) {
				continue;
			}
			foreach ( $file['rows'] as $row ) {
				if ( ! empty( $row['new_line'] ) ) {
					return array(
						'path' => $file['path'],
						'side' => 'new',
						'line' => intval( $row['new_line'] ),
					);
				}
				if ( ! empty( $row['old_line'] ) ) {
					return array(
						'path' => $file['path'],
						'side' => 'old',
						'line' => intval( $row['old_line'] ),
					);
				}
			}
		}

		return array();
	}

	private function find_branch_metadata( $branches, $branch_name ) {
		if ( ! is_array( $branches ) ) {
			return array();
		}

		foreach ( $branches as $branch ) {
			if ( is_array( $branch ) && isset( $branch['branch'] ) && $branch_name === $branch['branch'] ) {
				return $branch;
			}
		}

		return array();
	}

	private function find_changed_url_item( $items, $path ) {
		if ( ! is_array( $items ) ) {
			return array();
		}

		foreach ( $items as $item ) {
			if ( is_array( $item ) && isset( $item['path'] ) && $path === $item['path'] ) {
				return $item;
			}
		}

		return array();
	}

	private function assertArrayHasNoTokenKeys( $value ) {
		if ( ! is_array( $value ) ) {
			return;
		}

		foreach ( $value as $key => $nested_value ) {
			$key = strtolower( (string) $key );
			$this->assertStringNotContainsString( 'token', $key );
			$this->assertStringNotContainsString( 'secret', $key );
			$this->assertArrayHasNoTokenKeys( $nested_value );
		}
	}

	private function run_cmd( array $args, $allow_failure = false ) {
		$command = '';
		foreach ( $args as $arg ) {
			$command .= escapeshellarg( $arg ) . ' ';
		}
		$command .= '2>&1';
		exec( $command, $output, $code );
		if ( ! $allow_failure && 0 !== $code ) {
			$this->fail( "Command failed (exit $code): $command\n" . implode( "\n", $output ) );
		}

		return array(
			'code'   => $code,
			'output' => implode( "\n", $output ),
		);
	}
}

function pmd_e2e_json_encode( $value ) {
	return json_encode( $value );
}
