<?php

/**
 * @group locale
 */
class BPGES_Tests_Locale extends BP_UnitTestCase {
	/**
	 * Rendered emails, keyed by recipient address.
	 *
	 * @var array
	 */
	protected $emails = array();

	public function set_up() {
		parent::set_up();

		require_once __DIR__ . '/../../admin.php';
		require_once __DIR__ . '/../../updater.php';
		new GES_Updater( true );

		foreach ( array( 'bp-ges-single', 'bp-ges-digest', 'bp-ges-notice', 'bp-ges-welcome' ) as $type ) {
			ass_set_email_type( $type, true );
		}

		// The tests load the plugin from outside of WP_PLUGIN_DIR, so WP can't find its translations.
		$GLOBALS['wp_textdomain_registry']->set_custom_path( 'buddypress-group-email-subscription', BPGES_PLUGIN_DIR . '/languages' );

		$this->emails = array();
		add_action( 'bp_send_email', array( $this, 'capture_email' ) );
		add_filter( 'bp_send_email_delivery_class', array( $this, 'use_mockmailer' ) );
	}

	public function tear_down() {
		remove_action( 'bp_send_email', array( $this, 'capture_email' ) );
		remove_filter( 'bp_send_email_delivery_class', array( $this, 'use_mockmailer' ) );
		restore_current_locale();
		parent::tear_down();
	}

	public function use_mockmailer() {
		return 'GES_Mock_Mailer';
	}

	/**
	 * Renders the email as the mailer does.
	 */
	public function capture_email( $email ) {
		$to = $email->get_to();

		$this->emails[ reset( $to )->get_address() ] = array(
			'subject' => $email->get_subject( 'replace-tokens' ),
			'html'    => html_entity_decode( $email->get_template( 'add-content' ), ENT_QUOTES, 'UTF-8' ),
		);
	}

	/**
	 * Creates a group with an English and a German subscriber, and an activity item.
	 */
	protected function create_activity( $subscription ) {
		$author_id = self::factory()->user->create();
		$group_id  = self::factory()->group->create( array( 'creator_id' => $author_id ) );
		ass_group_subscription( 'no', $author_id, $group_id );

		$users = array();
		foreach ( array( 'de' => 'de_DE', 'en' => '' ) as $key => $locale ) {
			$users[ $key ] = self::factory()->user->create( array( 'user_email' => $key . '@example.org' ) );
			update_user_meta( $users[ $key ], 'locale', $locale );
			groups_join_group( $group_id, $users[ $key ] );
			ass_group_subscription( $subscription, $users[ $key ], $group_id );
		}

		$activity_id = bp_activity_add(
			array(
				'component' => buddypress()->groups->id,
				'type'      => 'activity_update',
				'user_id'   => $author_id,
				'item_id'   => $group_id,
				'content'   => 'Hello',
				'action'    => 'Foo posted an update',
			)
		);

		return compact( 'users', 'group_id', 'activity_id' );
	}

	public function data_recipient_order() {
		return array(
			'German first'  => array( array( 'de', 'en' ) ),
			'English first' => array( array( 'en', 'de' ) ),
		);
	}

	/**
	 * Both orders are tested because digest items are cached between recipients.
	 *
	 * @dataProvider data_recipient_order
	 */
	public function test_digest_should_use_recipient_locale( $order ) {
		$created = $this->create_activity( 'dig' );

		foreach ( $order as $key ) {
			bpges_process_digest_for_user( $created['users'][ $key ], 'dig', gmdate( 'Y-m-d H:i:s', time() + 10 ) );
			$this->assertFalse( is_locale_switched() );
		}

		$german = $this->emails['de@example.org'];
		$this->assertStringContainsString( 'Deine tägliche Zusammenfassung', $german['subject'] );
		$this->assertStringContainsString( 'Zusammenfassung der Gruppen', $german['html'] );
		$this->assertStringContainsString( '>Anzeigen</a>', $german['html'] );
		$this->assertStringContainsString( 'E-Mail-Einstellungen ändern', $german['html'] );

		$english = $this->emails['en@example.org'];
		$this->assertStringContainsString( 'Your daily digest', $english['subject'] );
		$this->assertStringContainsString( 'Group Summary', $english['html'] );
		$this->assertStringContainsString( '>View</a>', $english['html'] );
		$this->assertStringContainsString( 'Change email settings', $english['html'] );
	}

	/**
	 * @dataProvider data_recipient_order
	 */
	public function test_immediate_email_should_use_recipient_locale( $order ) {
		$created = $this->create_activity( 'supersub' );

		foreach ( $order as $key ) {
			$query = new BPGES_Queued_Item_Query(
				array(
					'user_id'     => $created['users'][ $key ],
					'activity_id' => $created['activity_id'],
				)
			);

			$items = $query->get_results();
			bpges_generate_notification( reset( $items ) );
			$this->assertFalse( is_locale_switched() );
		}

		// The first string is passed as a token, and the second is added while rendering.
		$german = $this->emails['de@example.org'];
		$this->assertStringContainsString( 'Deine E-Mail-Einstellungen für diese Gruppe', $german['html'] );
		$this->assertStringContainsString( 'Individuelle Gruppen-Email-Einstellungen', $german['html'] );

		$english = $this->emails['en@example.org'];
		$this->assertStringContainsString( 'Your email setting for this group is', $english['html'] );
		$this->assertStringContainsString( 'Change group email Settings', $english['html'] );
	}

	public function test_locale_should_be_restored_when_immediate_email_is_not_sent() {
		$created = $this->create_activity( 'supersub' );

		$query = new BPGES_Queued_Item_Query(
			array(
				'user_id'     => $created['users']['de'],
				'activity_id' => $created['activity_id'],
			)
		);
		$items = $query->get_results();

		bp_activity_delete( array( 'id' => $created['activity_id'] ) );
		bpges_generate_notification( reset( $items ) );

		$this->assertEmpty( $this->emails );
		$this->assertFalse( is_locale_switched() );
	}

	public function test_welcome_email_should_use_recipient_locale() {
		$user_id  = self::factory()->user->create( array( 'user_email' => 'de@example.org' ) );
		$group_id = self::factory()->group->create();
		update_user_meta( $user_id, 'locale', 'de_DE' );

		groups_update_groupmeta(
			$group_id,
			'ass_welcome_email',
			array(
				'enabled' => 'yes',
				'subject' => 'Hi',
				'content' => 'Welcome',
			)
		);

		ass_send_welcome_email( $group_id, $user_id );

		$this->assertStringContainsString( 'Individuelle Gruppen-Email-Einstellungen', $this->emails['de@example.org']['html'] );
		$this->assertFalse( is_locale_switched() );
	}

	public function test_recipient_locale_should_be_filterable() {
		$created = $this->create_activity( 'dig' );
		$user_id = $created['users']['en'];

		$filter = function ( $locale, $filtered_user_id ) use ( $user_id ) {
			return $filtered_user_id === $user_id ? 'de_DE' : $locale;
		};

		add_filter( 'bpges_recipient_locale', $filter, 10, 2 );
		bpges_process_digest_for_user( $user_id, 'dig', gmdate( 'Y-m-d H:i:s', time() + 10 ) );
		remove_filter( 'bpges_recipient_locale', $filter, 10 );

		$this->assertStringContainsString( 'Deine tägliche Zusammenfassung', $this->emails['en@example.org']['subject'] );
		$this->assertFalse( is_locale_switched() );
	}

	public function test_empty_recipient_locale_should_not_switch_locale() {
		$created = $this->create_activity( 'dig' );

		add_filter( 'bpges_recipient_locale', '__return_empty_string' );
		bpges_process_digest_for_user( $created['users']['de'], 'dig', gmdate( 'Y-m-d H:i:s', time() + 10 ) );
		remove_filter( 'bpges_recipient_locale', '__return_empty_string' );

		$this->assertStringContainsString( 'Your daily digest', $this->emails['de@example.org']['subject'] );
	}

	/**
	 * An invalid placeholder causes a fatal error, which stops a whole batch of emails.
	 */
	public function test_bundled_translations_should_have_valid_placeholders() {
		$errors = array();

		foreach ( glob( BPGES_PLUGIN_DIR . '/languages/*.mo' ) as $file ) {
			$mo = new MO();
			$this->assertTrue( $mo->import_from_file( $file ), $file );

			foreach ( $mo->entries as $entry ) {
				// Strings without placeholders aren't passed to sprintf().
				if ( false === strpos( $entry->singular, '%' ) ) {
					continue;
				}

				foreach ( $entry->translations as $translation ) {
					// More arguments than any string uses, so that only invalid specifiers fail.
					try {
						sprintf( $translation, ...array_fill( 0, 20, 'x' ) );
					} catch ( ValueError $e ) {
						$errors[] = basename( $file ) . ': "' . $translation . '": ' . $e->getMessage();
					}
				}
			}
		}

		$this->assertSame( array(), $errors );
	}
}
