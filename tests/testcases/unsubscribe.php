<?php

/**
 * @group unsubscribe
 */
class BPGES_Tests_Unsubscribe extends BP_UnitTestCase {
	protected $user_id;
	protected $group_id;
	protected $old_displayed_user;
	protected $old_get;
	protected $old_post;

	public function set_up() {
		parent::set_up();

		$this->old_displayed_user = clone buddypress()->displayed_user;
		$this->old_get            = $_GET;
		$this->old_post           = $_POST;

		$this->user_id  = self::factory()->user->create();
		$this->group_id = self::factory()->group->create(
			array(
				'status' => 'hidden',
				'name'   => 'Secret Society',
				'slug'   => 'secret-society',
			)
		);

		groups_join_group( $this->group_id, $this->user_id );
		ass_group_subscription( 'supersub', $this->user_id, $this->group_id );
		self::set_current_user( 0 );

		// Requires built JavaScript files, which may not be present.
		remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
	}

	public function tear_down() {
		buddypress()->displayed_user = $this->old_displayed_user;

		$_GET  = $this->old_get;
		$_POST = $this->old_post;
		unset( $_REQUEST['_wpnonce'] );

		parent::tear_down();
	}

	/**
	 * Sets up a request.
	 */
	protected function request( $user_id, $args, $submit = false ) {
		buddypress()->displayed_user->id = $user_id;

		$_GET  = array_merge( array( 'bpass-action' => 'unsubscribe' ), $args );
		$_POST = array();

		if ( $submit ) {
			$_POST['submit']      = '1';
			$_REQUEST['_wpnonce'] = wp_create_nonce( bpges_unsubscribe_nonce_action( $user_id, isset( $args['group'] ) ? (int) $args['group'] : 0 ) );
		}

		return bpges_process_unsubscribe_request();
	}

	/**
	 * Gets the query args from a user's unsubscribe link.
	 */
	protected function get_link_args( $user_id, $group_id, $is_global = false ) {
		$query = wp_parse_url( ass_get_group_unsubscribe_link_for_user( $user_id, $group_id, $is_global ), PHP_URL_QUERY );
		wp_parse_str( $query, $args );
		return array_intersect_key( $args, array_flip( array( 'group', 'access_key' ) ) );
	}

	protected function render( $state ) {
		ob_start();
		bpges_render_unsubscribe_page( $state );
		return ob_get_clean();
	}

	protected function get_status( $user_id = null, $group_id = null ) {
		return ass_get_group_subscription_status( $user_id ? $user_id : $this->user_id, $group_id ? $group_id : $this->group_id );
	}

	public function test_keys_should_not_be_ambiguous() {
		$keys = array(
			bpges_get_unsubscribe_access_key( 3, 12 ),
			bpges_get_unsubscribe_access_key( 23, 1 ),
			bpges_get_unsubscribe_access_key( 123 ),
			bpges_get_unsubscribe_access_key( 12, 3 ),
		);

		$this->assertSame( $keys, array_unique( $keys ) );
	}

	public function test_links_should_contain_valid_keys() {
		$args = $this->get_link_args( $this->user_id, $this->group_id );
		$this->assertTrue( bpges_verify_unsubscribe_access_key( $args['access_key'], $this->user_id, $this->group_id ) );

		$args = $this->get_link_args( $this->user_id, $this->group_id, true );
		$this->assertTrue( bpges_verify_unsubscribe_access_key( $args['access_key'], $this->user_id ) );
	}

	public function test_invalid_keys_should_be_rejected() {
		foreach ( array( '', '0', 'foo', null, array(), array( 'foo' ) ) as $key ) {
			$this->assertFalse( bpges_verify_unsubscribe_access_key( $key, $this->user_id, $this->group_id ) );
		}

		$this->assertFalse( bpges_verify_unsubscribe_access_key( bpges_get_unsubscribe_access_key( 0 ), 0 ) );
	}

	public function test_legacy_keys_should_be_rejected() {
		$this->assertFalse( bpges_verify_unsubscribe_access_key( md5( "{$this->group_id}{$this->user_id}unsubscribe" . wp_salt() ), $this->user_id, $this->group_id ) );
		$this->assertFalse( bpges_verify_unsubscribe_access_key( md5( "{$this->user_id}unsubscribe" . wp_salt() ), $this->user_id ) );
	}

	public function test_group_details_should_not_be_disclosed_without_valid_key() {
		$other_user = self::factory()->user->create();

		$requests = array(
			array( 0, array() ),
			array( $this->user_id, array() ),
			array( $this->user_id, array( 'access_key' => 'foo' ) ),
			array( $other_user, $this->get_link_args( $this->user_id, $this->group_id ) ),
			array( $this->user_id, $this->get_link_args( $this->user_id, $this->group_id + 1 ) ),
		);

		foreach ( $requests as $request ) {
			foreach ( array( false, true ) as $submit ) {
				$state = $this->request( $request[0], array_merge( $request[1], array( 'group' => $this->group_id ) ), $submit );
				$this->assertSame( 'error', $state['status'] );

				$html = $this->render( $state );
				$this->assertStringNotContainsString( 'Secret Society', $html );
				$this->assertStringNotContainsString( 'secret-society', $html );
				$this->assertStringNotContainsString( '<form', $html );
				$this->assertSame( 'supersub', $this->get_status() );
			}
		}
	}

	public function test_valid_link_should_show_confirmation_without_unsubscribing() {
		$state = $this->request( $this->user_id, $this->get_link_args( $this->user_id, $this->group_id ) );
		$this->assertSame( 'confirm', $state['status'] );
		$this->assertSame( 'supersub', $this->get_status() );

		$html = $this->render( $state );
		$this->assertStringContainsString( 'Secret Society', $html );
		$this->assertStringContainsString( '<form', $html );
	}

	public function test_confirmation_should_unsubscribe_from_single_group() {
		$other_group = self::factory()->group->create();
		groups_join_group( $other_group, $this->user_id );
		ass_group_subscription( 'dig', $this->user_id, $other_group );

		$state = $this->request( $this->user_id, $this->get_link_args( $this->user_id, $this->group_id ), true );
		$this->assertSame( 'success', $state['status'] );
		$this->assertSame( 'no', $this->get_status() );
		$this->assertSame( 'dig', $this->get_status( null, $other_group ) );
		$this->assertStringContainsString( 'Secret Society', $this->render( $state ) );
	}

	public function test_posted_group_id_should_be_ignored() {
		$other_group = self::factory()->group->create();
		groups_join_group( $other_group, $this->user_id );
		ass_group_subscription( 'dig', $this->user_id, $other_group );

		$args = $this->get_link_args( $this->user_id, $this->group_id );
		$this->request( $this->user_id, $args, true );

		ass_group_subscription( 'supersub', $this->user_id, $this->group_id );
		$_POST['group_id'] = $other_group;
		bpges_process_unsubscribe_request();

		$this->assertSame( 'no', $this->get_status() );
		$this->assertSame( 'dig', $this->get_status( null, $other_group ) );
	}

	public function test_global_link_should_unsubscribe_from_all_groups() {
		bp_update_option( 'ass-global-unsubscribe-link', 'yes' );

		$other_group = self::factory()->group->create();
		groups_join_group( $other_group, $this->user_id );
		ass_group_subscription( 'dig', $this->user_id, $other_group );

		$args = $this->get_link_args( $this->user_id, 0, true );
		$this->assertArrayNotHasKey( 'group', $args );

		$state = $this->request( $this->user_id, $args );
		$this->assertSame( 'confirm', $state['status'] );
		$this->assertStringContainsString( '<form', $this->render( $state ) );

		$state = $this->request( $this->user_id, $args, true );
		$this->assertSame( 'success', $state['status'] );
		$this->assertSame( 'no', $this->get_status() );
		$this->assertSame( 'no', $this->get_status( null, $other_group ) );
		$this->render( $state );
	}

	public function test_unsubscribing_from_all_should_include_hidden_groups_when_viewed_by_another_user() {
		self::set_current_user( self::factory()->user->create() );
		ass_unsubscribe_user( $this->user_id );
		$this->assertSame( 'no', $this->get_status() );
	}

	public function test_single_group_key_should_not_work_globally() {
		bp_update_option( 'ass-global-unsubscribe-link', 'yes' );

		$args = $this->get_link_args( $this->user_id, $this->group_id );
		unset( $args['group'] );

		$state = $this->request( $this->user_id, $args, true );
		$this->assertSame( 'error', $state['status'] );
		$this->assertSame( 'supersub', $this->get_status() );
	}

	public function test_global_link_should_not_work_when_disabled() {
		bp_update_option( 'ass-global-unsubscribe-link', '' );

		$state = $this->request( $this->user_id, $this->get_link_args( $this->user_id, 0, true ), true );
		$this->assertSame( 'error', $state['status'] );
		$this->assertSame( 'supersub', $this->get_status() );
	}

	public function test_submission_should_require_nonce() {
		$this->request( $this->user_id, $this->get_link_args( $this->user_id, $this->group_id ) );
		$_POST['submit'] = '1';

		try {
			bpges_process_unsubscribe_request();
			$this->fail( 'Expected request to be rejected.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 'supersub', $this->get_status() );
		}
	}

	public function test_deleted_group_should_be_error() {
		$args = $this->get_link_args( $this->user_id, 999999 );
		$this->assertSame( 'error', $this->request( $this->user_id, $args )['status'] );
	}

	public function test_handler_should_run_after_displayed_user_is_set() {
		$this->assertFalse( has_action( 'bp_init', 'ass_user_unsubscribe_form' ) );
		$this->assertSame( 0, has_action( 'template_redirect', 'ass_user_unsubscribe_form' ) );
	}

	public function test_digest_links_should_contain_valid_keys() {
		bp_update_option( 'ass-global-unsubscribe-link', 'yes' );

		$activity_id = self::factory()->activity->create(
			array(
				'component' => 'groups',
				'type'      => 'activity_update',
				'item_id'   => $this->group_id,
			)
		);

		ob_start();
		bpges_generate_digest( $this->user_id, 'dig', array( $this->group_id => array( $activity_id ) ), true );
		$output = html_entity_decode( ob_get_clean(), ENT_QUOTES );

		$this->assertStringContainsString( ass_get_group_unsubscribe_link_for_user( $this->user_id, $this->group_id ), $output );
		$this->assertStringContainsString( ass_get_group_unsubscribe_link_for_user( $this->user_id, 0, true ), $output );
	}

	/**
	 * Requests the 'unsubscribe from all' action on a user's settings page.
	 */
	protected function settings_request( $current_user_id, $displayed_user_id, $nonce_user_id = null ) {
		bp_update_option( 'ass-global-unsubscribe-link', 'yes' );
		self::set_current_user( $current_user_id );

		$bp            = buddypress();
		$old_component = $bp->current_component;

		$bp->current_component  = 'settings';
		$bp->displayed_user->id = $displayed_user_id;

		$_GET['ass_unsubscribe'] = 'all';
		$_REQUEST['_wpnonce']    = wp_create_nonce( 'ass_unsubscribe_all_' . ( $nonce_user_id ? $nonce_user_id : $displayed_user_id ) );

		try {
			ass_user_unsubscribe_action();
		} catch ( WPDieException $e ) {
			unset( $e );
		}

		$bp->current_component = $old_component;
	}

	public function test_settings_action_should_work_for_own_profile() {
		$this->settings_request( $this->user_id, $this->user_id );
		$this->assertSame( 'no', $this->get_status() );
	}

	public function test_settings_action_should_not_work_for_another_user() {
		$attacker = self::factory()->user->create();

		$this->settings_request( $attacker, $this->user_id );
		$this->assertSame( 'supersub', $this->get_status() );

		$this->settings_request( $attacker, $this->user_id, $attacker );
		$this->assertSame( 'supersub', $this->get_status() );
	}

	public function test_settings_action_should_work_for_administrator() {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}

		$this->settings_request( $admin, $this->user_id );
		$this->assertSame( 'no', $this->get_status() );
	}

	public function test_settings_nonce_should_be_specific_to_user() {
		$this->settings_request( $this->user_id, $this->user_id, $this->user_id + 1 );
		$this->assertSame( 'supersub', $this->get_status() );
	}
}
