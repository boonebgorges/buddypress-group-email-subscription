<?php

/**
 * @group async
 */
class BPGES_Tests_Async extends BP_UnitTestCase {
	protected $requests = array();
	protected $sent_to  = array();

	public function set_up() {
		parent::set_up();

		require_once __DIR__ . '/../../admin.php';
		require_once __DIR__ . '/../../updater.php';
		new GES_Updater( true );

		$this->requests = array();
		$this->sent_to  = array();

		add_filter( 'pre_http_request', array( $this, 'capture_request' ), 10, 3 );
		add_filter( 'ass_send_email_args', array( $this, 'capture_recipient' ) );
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'capture_request' ), 10 );
		remove_filter( 'ass_send_email_args', array( $this, 'capture_recipient' ) );
		unset( $_REQUEST['nonce'], $_POST['type'], $_POST['activity_id'], $_POST['timestamp'] );
		parent::tear_down();
	}

	public function capture_request( $retval, $args, $url ) {
		$this->requests[] = compact( 'args', 'url' );
		return array( 'response' => array( 'code' => 200 ) );
	}

	public function capture_recipient( $args ) {
		$this->sent_to[] = (int) $args['tokens']['recipient.id'];
		return $args;
	}

	/**
	 * Creates an activity item in a group with one subscriber.
	 */
	protected function create_activity( $level ) {
		$author_id = self::factory()->user->create();
		$user_id   = self::factory()->user->create();
		$group_id  = self::factory()->group->create( array( 'creator_id' => $author_id ) );

		groups_join_group( $group_id, $user_id );
		ass_group_subscription( 'no', $author_id, $group_id );
		ass_group_subscription( $level, $user_id, $group_id );

		$this->requests = array();

		$activity_id = bp_activity_add(
			array(
				'component' => buddypress()->groups->id,
				'type'      => 'activity_update',
				'user_id'   => $author_id,
				'item_id'   => $group_id,
				'content'   => 'Foo',
				'action'    => 'Foo posted an update',
			)
		);

		return compact( 'user_id', 'activity_id' );
	}

	/**
	 * Handles a captured request, as admin-ajax.php would.
	 */
	protected function handle( $request ) {
		wp_parse_str( wp_parse_url( $request['url'], PHP_URL_QUERY ), $query );

		$this->assertNotFalse( has_action( 'wp_ajax_' . $query['action'] ) );
		$this->assertNotFalse( has_action( 'wp_ajax_nopriv_' . $query['action'] ) );

		$_REQUEST['nonce'] = $query['nonce'];
		foreach ( $request['args']['body'] as $key => $value ) {
			$_POST[ $key ] = $value;
		}

		$died = false;
		try {
			bpges_send_queue()->maybe_handle();
		} catch ( WPDieException $e ) {
			$died = true;
		}

		$this->assertTrue( $died );
	}

	public function test_immediate_dispatch_and_handling() {
		// Ensure that hooks are registered for the static instance.
		bpges_send_queue()->__construct();

		$created = $this->create_activity( 'supersub' );
		$this->assertCount( 1, $this->requests );

		$request = $this->requests[0];
		$this->assertStringContainsString( 'admin-ajax.php?action=wp_bpges_send_queue&nonce=', $request['url'] );
		$this->assertSame(
			array(
				'type'        => 'immediate',
				'activity_id' => $created['activity_id'],
			),
			$request['args']['body']
		);
		$this->assertFalse( $request['args']['blocking'] );
		$this->assertEquals( 10, $request['args']['timeout'] );
		$this->assertEquals( 10, $request['args']['redirection'] );

		$this->handle( $request );
		$this->assertSame( array( $created['user_id'] ), $this->sent_to );

		$query = new BPGES_Queued_Item_Query( array( 'activity_id' => $created['activity_id'] ) );
		$this->assertCount( 0, $query->get_results() );
	}

	public function test_digest_dispatch_and_handling() {
		bpges_send_queue()->__construct();

		$created = $this->create_activity( 'dig' );
		$this->assertCount( 0, $this->requests );

		// Digests only include items queued before the run.
		$GLOBALS['wpdb']->update(
			bp_core_get_table_prefix() . 'bpges_queued_items',
			array( 'date_recorded' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ),
			array( 'activity_id' => $created['activity_id'] )
		);

		ass_daily_digest_fire();
		$this->assertCount( 1, $this->requests );
		$this->assertSame( 'dig', $this->requests[0]['args']['body']['type'] );

		$this->handle( $this->requests[0] );
		$this->assertSame( array( $created['user_id'] ), $this->sent_to );
	}
}
