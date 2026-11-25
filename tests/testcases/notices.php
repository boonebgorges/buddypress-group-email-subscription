<?php

/**
 * @group notices
 */
class BPGES_Tests_Notices extends BP_UnitTestCase {
	/**
	 * Creates a notice activity item, mirroring ass_admin_notice().
	 *
	 * @param string $subject Notice subject, unslashed.
	 * @return int Activity ID.
	 */
	protected function create_notice( $subject ) {
		$user_id  = self::factory()->user->create();
		$group_id = self::factory()->group->create( array( 'creator_id' => $user_id ) );

		$fake          = new stdClass();
		$fake->item_id = $group_id;
		$fake->user_id = $user_id;

		// Prevent notifications from being sent.
		remove_action( 'bp_activity_after_save', 'ass_group_notification_activity', 50 );

		// As in ass_admin_notice(), values are slashed, and a tags-only body is reduced to an empty string.
		$activity_id = bp_activity_add(
			array(
				'component' => buddypress()->groups->id,
				'type'      => 'bpges_notice',
				'user_id'   => $user_id,
				'content'   => '<script></script>',
				'item_id'   => $group_id,
				'action'    => bpges_format_activity_action_bpges_notice( '', $fake, wp_slash( $subject ) ),
			)
		);

		add_action( 'bp_activity_after_save', 'ass_group_notification_activity', 50 );

		bp_activity_add_meta( $activity_id, 'bpges_notice_subject', wp_slash( $subject ) );

		return $activity_id;
	}

	public function test_notice_subject_should_be_escaped_in_generated_action() {
		$activity_id = $this->create_notice( '<img src=x onerror="alert(1)">' );

		$found = bp_activity_get( array( 'in' => array( $activity_id ), 'show_hidden' => true ) );
		$this->assertStringNotContainsString( '<img', $found['activities'][0]->action );

		$activity = new BP_Activity_Activity( $activity_id );
		$this->assertStringNotContainsString( '<img', $activity->action );
		$this->assertStringContainsString( '&lt;img src=x onerror=&quot;alert(1)&quot;&gt;', $activity->action );
	}

	public function test_notice_subject_should_be_escaped_when_passed_as_parameter() {
		$activity          = new stdClass();
		$activity->item_id = self::factory()->group->create();
		$activity->user_id = self::factory()->user->create();

		$action = bpges_format_activity_action_bpges_notice( '', $activity, '<img src=x onerror="alert(1)">' );

		$this->assertStringNotContainsString( '<img', $action );
	}

	public function test_notice_subject_should_be_escaped_in_admin_activity_list() {
		$activity_id = $this->create_notice( '<img src=x onerror="alert(1)">' );

		require_once ABSPATH . 'wp-admin/includes/admin.php';
		set_current_screen( 'toplevel_page_bp-activity' );

		$found = bp_activity_get( array( 'in' => array( $activity_id ), 'show_hidden' => true ) );
		$item  = (array) $found['activities'][0];
		$this->assertSame( '', $item['content'] );

		$table = new BP_Activity_List_Table();
		ob_start();
		$table->column_comment( $item );
		$output = ob_get_clean();

		set_current_screen( 'front' );

		$this->assertStringNotContainsString( '<img src=x', $output );
		$this->assertStringContainsString( '&lt;img src=x', $output );
	}

	public function test_legitimate_notice_subject_should_be_preserved() {
		$activity_id = $this->create_notice( 'Q&A on Boone\'s "big" plan' );
		$activity    = new BP_Activity_Activity( $activity_id );

		$this->assertStringContainsString( 'Q&A on Boone\'s "big" plan', html_entity_decode( $activity->action, ENT_QUOTES ) );
		$this->assertSame( 'Q&A on Boone\'s "big" plan', bp_activity_get_meta( $activity_id, 'bpges_notice_subject', true ) );
	}

	/**
	 * Submits a form on a group's Manage > Email Options page.
	 */
	protected function submit_group_admin_form( $callback, $group_id, $user_id, $post, $nonce_name, $nonce_action ) {
		require_once __DIR__ . '/../../screen-admin.php';

		self::set_current_user( $user_id );

		$bp   = buddypress();
		$keys = array( 'current_component', 'current_action', 'action_variables' );
		$old  = array();
		foreach ( $keys as $key ) {
			$old[ $key ] = isset( $bp->{$key} ) ? $bp->{$key} : null;
		}
		$old_group = $bp->groups->current_group;
		$old_post  = $_POST;

		$bp->current_component     = 'groups';
		$bp->current_action        = 'admin';
		$bp->action_variables      = array( 'notifications' );
		$bp->groups->current_group = groups_get_group( $group_id );

		// As in WordPress, superglobals are slashed.
		$_POST                   = wp_slash( $post );
		$_REQUEST[ $nonce_name ] = wp_create_nonce( $nonce_action );

		add_filter( 'pre_http_request', array( $this, 'block_request' ) );
		call_user_func( $callback );
		remove_filter( 'pre_http_request', array( $this, 'block_request' ) );

		unset( $_REQUEST[ $nonce_name ] );
		$_POST = $old_post;
		foreach ( $keys as $key ) {
			$bp->{$key} = $old[ $key ];
		}
		$bp->groups->current_group = $old_group;
	}

	public function block_request() {
		return array( 'response' => array( 'code' => 200 ) );
	}

	/**
	 * Sends a notice, and returns the resulting activity item.
	 */
	protected function send_notice( $subject, $content, $level = 'supersub' ) {
		$user_id  = self::factory()->user->create();
		$group_id = self::factory()->group->create( array( 'creator_id' => $user_id ) );

		$this->member_id = self::factory()->user->create();
		groups_join_group( $group_id, $this->member_id );
		ass_group_subscription( $level, $this->member_id, $group_id );

		$this->submit_group_admin_form(
			'ass_admin_notice',
			$group_id,
			$user_id,
			array(
				'ass_admin_notice_send'    => '1',
				'ass_admin_notice_subject' => $subject,
				'ass_admin_notice'         => $content,
			),
			'bpges-admin-notice-nonce',
			'bpges_admin_notice'
		);

		$found = bp_activity_get(
			array(
				'show_hidden' => true,
				'filter'      => array(
					'action'     => 'bpges_notice',
					'primary_id' => $group_id,
				),
			)
		);

		return $found['activities'] ? $found['activities'][0] : null;
	}

	protected $member_id;

	public function test_submitted_notice_should_be_sanitized() {
		$activity = $this->send_notice( '<img src=x onerror="alert(1)">Q&A: Boone\'s "big" plan', 'Hello <b>there</b><script>evil()</script>' );

		$this->assertSame( 'Q&A: Boone\'s "big" plan', bp_activity_get_meta( $activity->id, 'bpges_notice_subject', true ) );
		$this->assertStringNotContainsString( '<img', $activity->action );
		$this->assertStringNotContainsString( '<script', $activity->content );
		$this->assertStringContainsString( '<b>there</b>', $activity->content );
	}

	public function test_backslashes_should_be_preserved_in_notice_content() {
		$activity = $this->send_notice( 'Subject', 'It\'s in C:\\foo' );
		$this->assertSame( 'It\'s in C:\\foo', stripslashes( $activity->content ) );
	}

	public function test_malformed_notice_should_not_be_sent() {
		$this->assertNull( $this->send_notice( 'Subject', array( 'foo' ) ) );
		$this->assertNull( $this->send_notice( 'Subject', '' ) );
	}

	public function test_malformed_notice_subject_should_be_ignored() {
		$activity = $this->send_notice( array( 'foo' ), 'Content' );
		$this->assertSame( '', bp_activity_get_meta( $activity->id, 'bpges_notice_subject', true ) );
	}

	public function test_notice_should_not_be_sent_when_disabled() {
		bp_update_option( 'ass-admin-can-send-email', 'no' );
		$activity = $this->send_notice( 'Subject', 'Content' );
		bp_delete_option( 'ass-admin-can-send-email' );

		$this->assertNull( $activity );
	}

	public function test_notice_should_respect_subscription_level() {
		foreach ( array( 'supersub' => 'immediate', 'dig' => 'dig', 'no' => null ) as $level => $expected ) {
			$activity = $this->send_notice( 'Subject', 'Content', $level );

			$query = new BPGES_Queued_Item_Query(
				array(
					'activity_id' => $activity->id,
					'user_id'     => $this->member_id,
				)
			);

			$this->assertSame( array_filter( array( $expected ) ), array_values( wp_list_pluck( $query->get_results(), 'type' ) ) );
			$this->assertFalse( has_filter( 'bp_ges_add_to_digest_queue_for_user', '__return_false' ) );
		}
	}

	public function test_forced_notice_should_be_immediate_for_digest_subscriber() {
		add_filter( 'bpges_force_immediate_admin_notice', '__return_true' );
		$activity = $this->send_notice( 'Subject', 'Content', 'dig' );
		remove_filter( 'bpges_force_immediate_admin_notice', '__return_true' );

		$query = new BPGES_Queued_Item_Query(
			array(
				'activity_id' => $activity->id,
				'user_id'     => $this->member_id,
			)
		);
		$this->assertSame( array( 'immediate' ), array_values( wp_list_pluck( $query->get_results(), 'type' ) ) );
	}

	public function test_welcome_email_should_not_be_saved_when_group_admin_email_is_disabled() {
		$user_id  = self::factory()->user->create();
		$group_id = self::factory()->group->create( array( 'creator_id' => $user_id ) );
		$args     = array(
			'ass_save_welcome_email',
			$group_id,
			$user_id,
			array(
				'ass_welcome_email_submit' => '1',
				'ass_welcome_email'        => array(
					'enabled' => 'yes',
					'subject' => 'Hi',
					'content' => 'Welcome',
				),
			),
			'_wpnonce',
			'ass_email_options',
		);

		bp_update_option( 'ass-admin-can-send-email', 'no' );
		call_user_func_array( array( $this, 'submit_group_admin_form' ), $args );
		bp_delete_option( 'ass-admin-can-send-email' );
		$this->assertEmpty( groups_get_groupmeta( $group_id, 'ass_welcome_email' ) );

		call_user_func_array( array( $this, 'submit_group_admin_form' ), $args );
		$this->assertSame( 'Welcome', groups_get_groupmeta( $group_id, 'ass_welcome_email' )['content'] );
	}
}
