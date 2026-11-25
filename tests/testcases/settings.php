<?php

/**
 * @group settings
 */
class BPGES_Tests_Settings extends BP_UnitTestCase {
	protected $old_post;

	public function set_up() {
		parent::set_up();
		require_once __DIR__ . '/../../admin.php';
		$this->old_post = $_POST;
	}

	public function tear_down() {
		$_POST = $this->old_post;
		unset( $_REQUEST['_wpnonce'] );
		parent::tear_down();
	}

	protected function save( $post ) {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $user_id );
		}
		self::set_current_user( $user_id );

		$_POST                = wp_slash( $post );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'ass_admin_settings' );

		return ass_update_dashboard_settings();
	}

	public function test_valid_settings_should_be_saved() {
		$this->assertTrue(
			$this->save(
				array(
					'ass_digest_time'             => array(
						'hours'   => '07',
						'minutes' => '35',
					),
					'ass_weekly_digest'           => '2',
					'ass-global-unsubscribe-link' => 'yes',
					'ass-admin-can-edit-email'    => 'no',
					'ass-admin-can-send-email'    => 'no',
					'ass_registered_req'          => '30',
					'global-default-subscription' => 'dig',
				)
			)
		);

		$this->assertSame(
			array(
				'hours'   => '07',
				'minutes' => '35',
			),
			bp_get_option( 'ass_digest_time' )
		);
		$this->assertSame( '0735', gmdate( 'Hi', wp_next_scheduled( 'ass_digest_event' ) ) );
		$this->assertEquals( 2, bp_get_option( 'ass_weekly_digest' ) );
		$this->assertSame( '2', gmdate( 'w', wp_next_scheduled( 'ass_digest_event_weekly' ) ) );
		$this->assertSame( 'yes', bp_get_option( 'ass-global-unsubscribe-link' ) );
		$this->assertSame( 'no', bp_get_option( 'ass-admin-can-edit-email' ) );
		$this->assertSame( 'no', bp_get_option( 'ass-admin-can-send-email' ) );
		$this->assertEquals( 30, bp_get_option( 'ass_registered_req' ) );
		$this->assertSame( 'dig', bp_get_option( 'bpges_global_default_subscription' ) );
	}

	public function test_weekly_digest_can_be_set_to_sunday() {
		ass_set_weekly_digest_time( '4' );
		$this->save( array( 'ass_weekly_digest' => '0' ) );

		$this->assertEquals( 0, bp_get_option( 'ass_weekly_digest' ) );
		$this->assertSame( '0', gmdate( 'w', wp_next_scheduled( 'ass_digest_event_weekly' ) ) );
	}

	public function test_every_weekday_should_be_supported() {
		foreach ( array( 0, '1', 2, '3', 4, '5', 6 ) as $day ) {
			ass_set_weekly_digest_time( $day );
			$this->assertEquals( $day, gmdate( 'w', wp_next_scheduled( 'ass_digest_event_weekly' ) ) );
		}
	}

	public function test_invalid_weekday_should_be_rejected() {
		ass_set_weekly_digest_time( '4' );

		foreach ( array( '7', '-1', 'foo', '', null, array( '1' ) ) as $day ) {
			ass_set_weekly_digest_time( $day );
			$this->save( array( 'ass_weekly_digest' => $day ) );
			$this->assertEquals( 4, bp_get_option( 'ass_weekly_digest' ) );
			$this->assertSame( '4', gmdate( 'w', wp_next_scheduled( 'ass_digest_event_weekly' ) ) );
		}
	}

	public function test_invalid_digest_time_should_be_rejected() {
		ass_set_daily_digest_time( '05', '00' );

		$invalid = array(
			array(
				'hours'   => '24',
				'minutes' => '00',
			),
			array(
				'hours'   => '05',
				'minutes' => '60',
			),
			array(
				'hours'   => 'foo',
				'minutes' => '00',
			),
			array( 'hours' => '06' ),
			array(
				'hours'   => array( '06' ),
				'minutes' => '00',
			),
			'foo',
		);

		foreach ( $invalid as $time ) {
			$this->save( array( 'ass_digest_time' => $time ) );
			$this->assertSame(
				array(
					'hours'   => '05',
					'minutes' => '00',
				),
				bp_get_option( 'ass_digest_time' )
			);
		}
	}

	public function test_invalid_options_should_be_ignored() {
		bp_update_option( 'ass-global-unsubscribe-link', 'yes' );
		bp_update_option( 'ass-admin-can-edit-email', 'no' );
		bp_update_option( 'ass-admin-can-send-email', 'no' );
		bp_update_option( 'ass_registered_req', '30' );

		foreach ( array( 'foo', array( 'yes' ) ) as $value ) {
			$this->save(
				array(
					'ass-global-unsubscribe-link' => $value,
					'ass-admin-can-edit-email'    => $value,
					'ass-admin-can-send-email'    => $value,
					'ass_registered_req'          => $value,
				)
			);
		}

		// Missing values.
		$this->save( array( 'foo' => 'bar' ) );

		$this->assertSame( 'yes', bp_get_option( 'ass-global-unsubscribe-link' ) );
		$this->assertSame( 'no', bp_get_option( 'ass-admin-can-edit-email' ) );
		$this->assertSame( 'no', bp_get_option( 'ass-admin-can-send-email' ) );
		$this->assertEquals( 30, bp_get_option( 'ass_registered_req' ) );
	}

	public function test_options_can_be_disabled() {
		bp_update_option( 'ass-global-unsubscribe-link', 'yes' );
		bp_update_option( 'ass_registered_req', '30' );

		$this->save(
			array(
				'ass-global-unsubscribe-link' => '',
				'ass_registered_req'          => '',
			)
		);

		$this->assertSame( '', bp_get_option( 'ass-global-unsubscribe-link' ) );
		$this->assertSame( '', bp_get_option( 'ass_registered_req' ) );
	}

	public function test_settings_should_not_be_saved_by_nonadmin() {
		self::set_current_user( self::factory()->user->create() );
		$_POST                = array( 'ass-admin-can-send-email' => 'no' );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'ass_admin_settings' );

		$this->assertNotTrue( ass_update_dashboard_settings() );
		$this->assertNotSame( 'no', bp_get_option( 'ass-admin-can-send-email' ) );
	}
}
