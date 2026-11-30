<?php

/**
 * @group recipients
 */
class BPGES_Tests_Recipients extends BP_UnitTestCase {
	protected $author_id;
	protected $user_id;
	protected $group_id;
	protected $sent_to = array();

	public function set_up() {
		parent::set_up();

		require_once __DIR__ . '/../../admin.php';
		require_once __DIR__ . '/../../updater.php';
		new GES_Updater( true );

		$this->author_id = self::factory()->user->create();
		$this->user_id   = self::factory()->user->create();
		$this->group_id  = self::factory()->group->create(
			array(
				'creator_id' => $this->author_id,
				'status'     => 'hidden',
			)
		);

		ass_group_subscription( 'no', $this->author_id, $this->group_id );

		$this->sent_to = array();
		add_filter( 'ass_send_email_args', array( $this, 'capture_recipient' ) );
	}

	public function tear_down() {
		remove_filter( 'ass_send_email_args', array( $this, 'capture_recipient' ) );
		unset( $_POST['group_id'], $_POST['a'], $_REQUEST['_ajax_nonce'] );
		parent::tear_down();
	}

	public function capture_recipient( $args ) {
		$this->sent_to[] = (int) $args['tokens']['recipient.id'];
		return $args;
	}

	protected function create_activity() {
		return bp_activity_add(
			array(
				'component'     => buddypress()->groups->id,
				'type'          => 'activity_update',
				'user_id'       => $this->author_id,
				'item_id'       => $this->group_id,
				'content'       => 'Private content',
				'action'        => 'Foo posted an update',
				'hide_sitewide' => true,
			)
		);
	}

	protected function get_queued( $activity_id = null ) {
		$query = new BPGES_Queued_Item_Query(
			array(
				'user_id'     => $this->user_id,
				'activity_id' => $activity_id,
			)
		);

		return $query->get_results();
	}

	protected function queue( $type ) {
		$activity_id = $this->create_activity();

		BPGES_Queued_Item::bulk_insert(
			array(
				array(
					'user_id'       => $this->user_id,
					'group_id'      => $this->group_id,
					'activity_id'   => $activity_id,
					'type'          => $type,
					'date_recorded' => gmdate( 'Y-m-d H:i:s' ),
				),
			)
		);

		$items = $this->get_queued( $activity_id );
		return reset( $items );
	}

	protected function ban_user() {
		$member = new BP_Groups_Member( $this->user_id, $this->group_id );
		$member->ban();
	}

	protected function process_digest( $is_preview = false ) {
		bpges_process_digest_for_user( $this->user_id, 'dig', gmdate( 'Y-m-d H:i:s', time() + 10 ), $is_preview );
	}

	/**
	 * Makes an AJAX request to change subscription level.
	 *
	 * @return string Output.
	 */
	protected function do_ajax( $level, $nonce ) {
		$_POST['group_id']       = $this->group_id;
		$_POST['a']              = $level;
		$_REQUEST['_ajax_nonce'] = $nonce;

		ob_start();
		try {
			ass_group_ajax_callback();
		} catch ( WPDieException $e ) {
			unset( $e );
		}
		return ob_get_clean();
	}

	protected function get_nonce() {
		self::set_current_user( $this->user_id );
		return wp_create_nonce( 'bpges-sub-' . $this->group_id );
	}

	public function test_ajax_should_allow_members() {
		groups_join_group( $this->group_id, $this->user_id );

		$this->assertSame( 'dig', $this->do_ajax( 'dig', $this->get_nonce() ) );
		$this->assertSame( 'dig', ass_get_group_subscription_status( $this->user_id, $this->group_id ) );
	}

	public function test_ajax_should_reject_banned_user_with_valid_nonce() {
		groups_join_group( $this->group_id, $this->user_id );
		$nonce = $this->get_nonce();
		$this->ban_user();
		$this->assertFalse( groups_is_user_member( $this->user_id, $this->group_id ) );

		$this->do_ajax( 'supersub', $nonce );
		$this->assertFalse( ass_get_group_subscription_status( $this->user_id, $this->group_id ) );
	}

	public function test_ajax_should_reject_former_member_with_valid_nonce() {
		groups_join_group( $this->group_id, $this->user_id );
		$nonce = $this->get_nonce();
		groups_leave_group( $this->group_id, $this->user_id );
		$this->assertFalse( groups_is_user_member( $this->user_id, $this->group_id ) );

		$this->do_ajax( 'supersub', $nonce );
		$this->assertFalse( ass_get_group_subscription_status( $this->user_id, $this->group_id ) );
	}

	public function test_ajax_should_reject_invalid_levels() {
		groups_join_group( $this->group_id, $this->user_id );
		ass_group_subscription( 'dig', $this->user_id, $this->group_id );
		$nonce = $this->get_nonce();

		foreach ( array( 'delete', 'foo', array( 'dig' ) ) as $level ) {
			$this->do_ajax( $level, $nonce );
			$this->assertSame( 'dig', ass_get_group_subscription_status( $this->user_id, $this->group_id ) );
		}
	}

	public function test_activity_should_be_queued_for_members() {
		groups_join_group( $this->group_id, $this->user_id );
		ass_group_subscription( 'supersub', $this->user_id, $this->group_id );

		$this->assertCount( 1, $this->get_queued( $this->create_activity() ) );
	}

	public function test_activity_should_not_be_queued_for_nonmembers() {
		ass_group_subscription( 'supersub', $this->user_id, $this->group_id );
		$this->assertCount( 0, $this->get_queued( $this->create_activity() ) );

		ass_group_subscription( 'dig', $this->user_id, $this->group_id );
		$this->assertCount( 0, $this->get_queued( $this->create_activity() ) );
	}

	public function test_activity_should_not_be_queued_for_banned_user() {
		groups_join_group( $this->group_id, $this->user_id );
		$this->ban_user();
		ass_group_subscription( 'supersub', $this->user_id, $this->group_id );

		$this->assertCount( 0, $this->get_queued( $this->create_activity() ) );
	}

	public function test_activity_should_not_be_queued_for_unconfirmed_member() {
		groups_invite_user(
			array(
				'user_id'     => $this->user_id,
				'group_id'    => $this->group_id,
				'inviter_id'  => $this->author_id,
				'send_invite' => 1,
			)
		);
		ass_group_subscription( 'supersub', $this->user_id, $this->group_id );

		$this->assertCount( 0, $this->get_queued( $this->create_activity() ) );
	}

	public function test_filter_should_allow_nonmembers() {
		ass_group_subscription( 'supersub', $this->user_id, $this->group_id );

		add_filter( 'bpges_user_can_receive_group_email', '__return_true' );
		$items = $this->get_queued( $this->create_activity() );
		$this->assertCount( 1, $items );
		bpges_generate_notification( reset( $items ) );
		remove_filter( 'bpges_user_can_receive_group_email', '__return_true' );

		$this->assertSame( array( $this->user_id ), $this->sent_to );
	}

	public function test_immediate_should_be_sent_to_members() {
		groups_join_group( $this->group_id, $this->user_id );
		bpges_generate_notification( $this->queue( 'immediate' ) );

		$this->assertSame( array( $this->user_id ), $this->sent_to );
	}

	public function test_immediate_should_not_be_sent_to_nonmembers() {
		ass_group_subscription( 'supersub', $this->user_id, $this->group_id );
		bpges_generate_notification( $this->queue( 'immediate' ) );

		$this->assertSame( array(), $this->sent_to );
	}

	public function test_immediate_should_not_raise_error_for_member_without_subscription() {
		groups_join_group( $this->group_id, $this->user_id );
		ass_group_subscription( 'delete', $this->user_id, $this->group_id );
		bpges_generate_notification( $this->queue( 'immediate' ) );

		$this->assertSame( array( $this->user_id ), $this->sent_to );
	}

	public function test_digest_should_be_sent_to_members() {
		groups_join_group( $this->group_id, $this->user_id );
		ass_group_subscription( 'no', $this->user_id, $this->group_id );
		$this->queue( 'dig' );
		$this->process_digest();

		$this->assertSame( array( $this->user_id ), $this->sent_to );
		$this->assertCount( 0, $this->get_queued() );
	}

	public function test_digest_should_not_be_sent_to_nonmembers_and_items_should_be_discarded() {
		$this->queue( 'dig' );
		$this->process_digest();

		$this->assertSame( array(), $this->sent_to );
		$this->assertCount( 0, $this->get_queued() );
	}

	public function test_digest_preview_should_not_discard_items() {
		$this->queue( 'dig' );

		ob_start();
		$this->process_digest( true );
		$output = ob_get_clean();

		$this->assertStringNotContainsString( 'Private content', $output );
		$this->assertCount( 1, $this->get_queued() );
	}

	public function test_digest_should_only_exclude_groups_where_user_is_not_member() {
		$this->queue( 'dig' );

		$other_group = self::factory()->group->create( array( 'creator_id' => $this->author_id ) );
		groups_join_group( $other_group, $this->user_id );
		ass_group_subscription( 'no', $this->user_id, $other_group );
		$activity_id = self::factory()->activity->create(
			array(
				'component' => 'groups',
				'type'      => 'activity_update',
				'user_id'   => $this->author_id,
				'item_id'   => $other_group,
				'content'   => 'Permitted content',
			)
		);
		ass_queue_activity_item( $activity_id, $this->user_id, $other_group, 'dig' );

		ob_start();
		$this->process_digest( true );
		$output = ob_get_clean();

		$this->assertStringContainsString( 'Permitted content', $output );
		$this->assertStringNotContainsString( 'Private content', $output );
	}

	/**
	 * Creates a comment on an activity item in a new group.
	 *
	 * @return array
	 */
	protected function create_comment( $current_group_id = 0, $root_args = array() ) {
		$commenter_id = self::factory()->user->create();
		$root_group   = self::factory()->group->create( array( 'creator_id' => $commenter_id ) );
		$root_id      = self::factory()->activity->create(
			array_merge(
				array(
					'component' => 'groups',
					'type'      => 'activity_update',
					'user_id'   => $commenter_id,
					'item_id'   => $root_group,
				),
				$root_args
			)
		);

		groups_join_group( $root_group, $this->user_id );
		ass_group_subscription( 'supersub', $this->user_id, $root_group );

		$old_group = buddypress()->groups->current_group;

		buddypress()->groups->current_group = $current_group_id ? groups_get_group( $current_group_id ) : 0;

		$comment_id = bp_activity_new_comment(
			array(
				'activity_id' => $root_id,
				'content'     => 'A comment',
				'user_id'     => $commenter_id,
			)
		);

		buddypress()->groups->current_group = $old_group;

		$this->assertNotEmpty( $comment_id );

		return compact( 'commenter_id', 'root_group', 'comment_id' );
	}

	public function test_comment_should_not_be_queued_for_unrelated_current_group() {
		groups_join_group( $this->group_id, $this->user_id );
		ass_group_subscription( 'supersub', $this->user_id, $this->group_id );

		$created = $this->create_comment( $this->group_id );

		$groups = wp_list_pluck( $this->get_queued( $created['comment_id'] ), 'group_id' );
		$this->assertSame( array( $created['root_group'] ), array_map( 'intval', array_values( $groups ) ) );
	}

	public function test_comment_should_be_queued_when_there_is_no_current_group() {
		$created = $this->create_comment();

		$items = $this->get_queued( $created['comment_id'] );
		$this->assertCount( 1, $items );
		$this->assertSame( $created['root_group'], (int) reset( $items )->group_id );
	}

	public function test_comment_on_nongroup_activity_should_not_be_queued() {
		groups_join_group( $this->group_id, $this->user_id );
		ass_group_subscription( 'supersub', $this->user_id, $this->group_id );

		$created = $this->create_comment( $this->group_id, array( 'component' => 'activity' ) );
		$this->assertCount( 0, $this->get_queued( $created['comment_id'] ) );
	}

	public function test_reply_to_comment_should_be_queued_for_root_group() {
		$created = $this->create_comment();
		$comment = new BP_Activity_Activity( $created['comment_id'] );

		$reply_id = bp_activity_new_comment(
			array(
				'activity_id' => $comment->item_id,
				'parent_id'   => $comment->id,
				'content'     => 'A reply',
				'user_id'     => $created['commenter_id'],
			)
		);

		$items = $this->get_queued( $reply_id );
		$this->assertCount( 1, $items );
		$this->assertSame( $created['root_group'], (int) reset( $items )->group_id );
	}

	/**
	 * Requests a change to a member's subscription, as made via a group's Manage Members page.
	 *
	 * @param string $nonce_action Nonce action. Defaults to the one for the current user and group.
	 */
	protected function manage_member( $level, $nonce_action = null ) {
		require_once __DIR__ . '/../../screen-admin.php';

		self::set_current_user( $this->author_id );

		if ( null === $nonce_action ) {
			$nonce_action = bpges_member_email_status_nonce_action( $this->user_id, $this->group_id );
		}

		$bp   = buddypress();
		$keys = array( 'current_component', 'current_action', 'action_variables', 'is_item_admin' );
		$old  = array();
		foreach ( $keys as $key ) {
			$old[ $key ] = isset( $bp->{$key} ) ? $bp->{$key} : null;
		}
		$old_group = $bp->groups->current_group;

		$bp->current_component     = 'groups';
		$bp->current_action        = 'admin';
		$bp->action_variables      = array( 'manage-members', 'email', $level, (string) $this->user_id );
		$bp->is_item_admin         = true;
		$bp->groups->current_group = groups_get_group( $this->group_id );

		$_REQUEST['_wpnonce'] = wp_create_nonce( $nonce_action );

		try {
			ass_manage_members_email_update();
		} catch ( WPDieException $e ) {
			unset( $e );
		}

		unset( $_REQUEST['_wpnonce'] );
		foreach ( $keys as $key ) {
			$bp->{$key} = $old[ $key ];
		}
		$bp->groups->current_group = $old_group;

		return ass_get_group_subscription_status( $this->user_id, $this->group_id );
	}

	public function test_group_admin_should_be_able_to_change_member_subscription() {
		groups_join_group( $this->group_id, $this->user_id );
		$this->assertSame( 'dig', $this->manage_member( 'dig' ) );
	}

	public function test_group_admin_should_not_be_able_to_subscribe_nonmember() {
		$this->assertFalse( $this->manage_member( 'supersub' ) );
	}

	public function test_group_admin_should_not_be_able_to_subscribe_banned_member() {
		groups_join_group( $this->group_id, $this->user_id );
		$this->ban_user();
		$this->assertFalse( $this->manage_member( 'supersub' ) );
	}

	public function test_group_admin_should_not_be_able_to_change_member_subscription_when_disabled() {
		groups_join_group( $this->group_id, $this->user_id );
		ass_group_subscription( 'no', $this->user_id, $this->group_id );

		bp_update_option( 'ass-admin-can-edit-email', 'no' );
		$status = $this->manage_member( 'supersub' );
		bp_delete_option( 'ass-admin-can-edit-email' );

		$this->assertSame( 'no', $status );
	}

	public function test_manage_member_nonce_should_be_specific_to_user_and_group() {
		groups_join_group( $this->group_id, $this->user_id );
		ass_group_subscription( 'no', $this->user_id, $this->group_id );

		$this->assertSame( 'no', $this->manage_member( 'supersub', 'ass_member_email_status' ) );
		$this->assertSame( 'no', $this->manage_member( 'supersub', bpges_member_email_status_nonce_action( $this->author_id, $this->group_id ) ) );
		$this->assertSame( 'no', $this->manage_member( 'supersub', bpges_member_email_status_nonce_action( $this->user_id, $this->group_id + 1 ) ) );
	}

	public function test_manage_member_links_should_use_valid_nonce() {
		groups_join_group( $this->group_id, $this->user_id );
		self::set_current_user( $this->author_id );

		ob_start();
		ass_manage_members_email_status( $this->user_id, groups_get_group( $this->group_id ) );
		$output = ob_get_clean();

		preg_match( '/_wpnonce=([a-z0-9]+)/', $output, $matches );
		$this->assertNotEmpty( $matches );
		$this->assertNotFalse( wp_verify_nonce( $matches[1], bpges_member_email_status_nonce_action( $this->user_id, $this->group_id ) ) );
	}

	protected function create_spam_activity() {
		add_filter( 'bp_activity_is_spam_before_save', array( $this, 'return_one' ) );
		$activity_id = $this->create_activity();
		remove_filter( 'bp_activity_is_spam_before_save', array( $this, 'return_one' ) );

		$activity = new BP_Activity_Activity( $activity_id );
		$this->assertSame( 1, (int) $activity->is_spam );

		return $activity_id;
	}

	public function return_one() {
		return 1;
	}

	public function test_spam_should_not_be_queued() {
		groups_join_group( $this->group_id, $this->user_id );

		ass_group_subscription( 'supersub', $this->user_id, $this->group_id );
		$this->assertCount( 0, $this->get_queued( $this->create_spam_activity() ) );

		ass_group_subscription( 'dig', $this->user_id, $this->group_id );
		$this->assertCount( 0, $this->get_queued( $this->create_spam_activity() ) );
	}

	public function test_immediate_should_not_be_sent_for_activity_marked_as_spam_after_queueing() {
		groups_join_group( $this->group_id, $this->user_id );
		ass_group_subscription( 'supersub', $this->user_id, $this->group_id );
		$item = $this->queue( 'immediate' );

		$activity = new BP_Activity_Activity( $item->activity_id );
		bp_activity_mark_as_spam( $activity );
		$activity->save();

		bpges_generate_notification( $item );
		$this->assertSame( array(), $this->sent_to );
	}

	public function test_digest_should_not_include_activity_marked_as_spam_after_queueing() {
		groups_join_group( $this->group_id, $this->user_id );
		ass_group_subscription( 'dig', $this->user_id, $this->group_id );
		$item = $this->queue( 'dig' );

		$activity = new BP_Activity_Activity( $item->activity_id );
		bp_activity_mark_as_spam( $activity );
		$activity->save();

		$this->process_digest();
		$this->assertSame( array(), $this->sent_to );
	}

	public function test_immediate_should_not_be_sent_for_deleted_activity() {
		groups_join_group( $this->group_id, $this->user_id );
		ass_group_subscription( 'supersub', $this->user_id, $this->group_id );
		$item = $this->queue( 'immediate' );

		bp_activity_delete( array( 'id' => $item->activity_id ) );

		bpges_generate_notification( $item );
		$this->assertSame( array(), $this->sent_to );
	}

	public function test_comment_should_not_be_queued_again_when_saved() {
		$created = $this->create_comment();
		$items   = $this->get_queued( $created['comment_id'] );
		$this->assertCount( 1, $items );
		reset( $items )->delete();

		$comment = new BP_Activity_Activity( $created['comment_id'] );
		bp_activity_mark_as_spam( $comment );
		$comment->save();
		bp_activity_mark_as_ham( $comment );
		$comment->save();

		$this->assertCount( 0, $this->get_queued( $created['comment_id'] ) );
	}

	public function test_comment_author_should_not_be_immediately_notified() {
		ass_group_subscription( 'supersub', $this->author_id, $this->group_id );
		groups_join_group( $this->group_id, $this->user_id );
		ass_group_subscription( 'supersub', $this->user_id, $this->group_id );

		$other_id = self::factory()->user->create();
		groups_join_group( $this->group_id, $other_id );
		ass_group_subscription( 'supersub', $other_id, $this->group_id );

		$root_id    = $this->create_activity();
		$comment_id = bp_activity_new_comment(
			array(
				'activity_id' => $root_id,
				'content'     => 'A comment',
				'user_id'     => $this->user_id,
			)
		);

		$query = new BPGES_Queued_Item_Query( array( 'activity_id' => $comment_id ) );
		$users = array_map( 'intval', wp_list_pluck( $query->get_results(), 'user_id' ) );
		$this->assertContains( $other_id, $users );
		$this->assertNotContains( $this->user_id, $users );
	}

	public function test_activity_update_author_should_not_be_immediately_notified() {
		ass_group_subscription( 'supersub', $this->author_id, $this->group_id );
		$activity_id = $this->create_activity();

		$query = new BPGES_Queued_Item_Query( array( 'activity_id' => $activity_id ) );
		$this->assertCount( 0, $query->get_results() );
	}

	public function test_minimum_account_age_should_be_enforced() {
		$day = DAY_IN_SECONDS;
		$new = self::factory()->user->create( array( 'user_registered' => gmdate( 'Y-m-d H:i:s', time() - 29 * $day ) ) );
		$old = self::factory()->user->create( array( 'user_registered' => gmdate( 'Y-m-d H:i:s', time() - 31 * $day ) ) );

		bp_update_option( 'ass_registered_req', '30' );
		$this->assertFalse( ass_registered_long_enough( $new ) );
		$this->assertTrue( ass_registered_long_enough( $old ) );

		foreach ( array( '', '0', 'n/a' ) as $value ) {
			bp_update_option( 'ass_registered_req', $value );
			$this->assertTrue( ass_registered_long_enough( $new ) );
		}

		bp_delete_option( 'ass_registered_req' );
		$this->assertTrue( ass_registered_long_enough( $new ) );
	}

	public function test_minimum_account_age_should_not_depend_on_site_timezone() {
		$user = self::factory()->user->create( array( 'user_registered' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS + HOUR_IN_SECONDS ) ) );
		bp_update_option( 'ass_registered_req', '1' );
		update_option( 'gmt_offset', 10 );

		$result = ass_registered_long_enough( $user );

		update_option( 'gmt_offset', 0 );
		bp_delete_option( 'ass_registered_req' );
		$this->assertFalse( $result );
	}

	public function test_activity_by_new_account_should_not_be_queued() {
		groups_join_group( $this->group_id, $this->user_id );
		ass_group_subscription( 'supersub', $this->user_id, $this->group_id );

		bp_update_option( 'ass_registered_req', '30' );
		$queued = $this->get_queued( $this->create_activity() );
		bp_delete_option( 'ass_registered_req' );

		$this->assertCount( 0, $queued );
	}

	/**
	 * Submits the form on a group's Email Options page.
	 */
	protected function submit_group_settings( $level ) {
		require_once __DIR__ . '/../../screen-notifications.php';

		self::set_current_user( $this->user_id );

		$bp            = buddypress();
		$old_component = $bp->current_component;
		$old_action    = $bp->current_action;
		$old_group     = $bp->groups->current_group;
		$old_post      = $_POST;

		$bp->current_component     = 'groups';
		$bp->current_action        = 'notifications';
		$bp->groups->current_group = groups_get_group( $this->group_id );

		$nonce = wp_create_nonce( 'bpges_subscribe' );
		$_POST = array(
			'bpges-subscribe-nonce' => $nonce,
			'ass-save'              => '1',
			'ass_group_id'          => $this->group_id,
			'ass_group_subscribe'   => $level,
		);

		$_REQUEST['bpges-subscribe-nonce'] = $nonce;

		ass_update_group_subscribe_settings();

		unset( $_REQUEST['bpges-subscribe-nonce'] );
		$_POST                     = $old_post;
		$bp->current_component     = $old_component;
		$bp->current_action        = $old_action;
		$bp->groups->current_group = $old_group;

		return ass_get_group_subscription_status( $this->user_id, $this->group_id );
	}

	public function test_group_settings_form_should_only_accept_valid_levels() {
		groups_join_group( $this->group_id, $this->user_id );

		$this->assertSame( 'dig', $this->submit_group_settings( 'dig' ) );
		foreach ( array( 'delete', 'foo', '', array( 'sum' ) ) as $level ) {
			$this->assertSame( 'dig', $this->submit_group_settings( $level ) );
		}
		$this->assertSame( 'no', $this->submit_group_settings( 'no' ) );
	}

	public function test_group_settings_form_should_reject_nonmembers() {
		$this->assertFalse( $this->submit_group_settings( 'dig' ) );
	}
}
