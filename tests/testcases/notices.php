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
}
