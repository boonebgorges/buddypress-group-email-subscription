<?php

/**
 * @group bbpress
 */
class BPGES_Tests_BBPress extends BP_UnitTestCase {
	protected $old_group;

	public function set_up() {
		parent::set_up();
		require_once __DIR__ . '/../../screen-bbpress.php';
		$this->old_group = buddypress()->groups->current_group;
	}

	public function tear_down() {
		buddypress()->groups->current_group = $this->old_group;
		parent::tear_down();
	}

	public function test_all_mail_subscribers_should_be_removed() {
		$group_id = self::factory()->group->create();
		$user_ids = self::factory()->user->create_many( 4 );

		foreach ( array( 'supersub', 'dig', 'no' ) as $i => $level ) {
			groups_join_group( $group_id, $user_ids[ $i ] );
			ass_group_subscription( $level, $user_ids[ $i ], $group_id );
		}

		buddypress()->groups->current_group = groups_get_group( $group_id );

		$found = ass_bbp_remove_topic_subscribers( $user_ids );
		$this->assertEqualSets( array( $user_ids[1], $user_ids[2], $user_ids[3] ), $found );
	}

	public function test_legacy_subscriptions_should_be_ignored() {
		$group_id = self::factory()->group->create();
		$user_id  = self::factory()->user->create();

		groups_update_groupmeta( $group_id, 'ass_subscribed_users', array( $user_id => 'supersub' ) );
		buddypress()->groups->current_group = groups_get_group( $group_id );

		$this->assertSame( array( $user_id ), ass_bbp_remove_topic_subscribers( array( $user_id ) ) );
	}

	public function test_should_not_fail_when_there_is_no_current_group() {
		buddypress()->groups->current_group = 0;
		$this->assertSame( array( 5 ), ass_bbp_remove_topic_subscribers( array( 5 ) ) );
	}
}
