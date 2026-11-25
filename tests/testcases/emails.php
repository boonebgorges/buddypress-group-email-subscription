<?php

/**
 * @group emails
 */
class BPGES_Tests_Emails extends BP_UnitTestCase {
	/**
	 * Rendered properties of the last email.
	 *
	 * @var array
	 */
	protected $email = array();

	public function set_up() {
		parent::set_up();

		require_once __DIR__ . '/../../admin.php';
		require_once __DIR__ . '/../../updater.php';
		new GES_Updater( true );

		foreach ( array( 'bp-ges-single', 'bp-ges-digest', 'bp-ges-notice', 'bp-ges-welcome' ) as $type ) {
			ass_set_email_type( $type, true );
		}

		$this->email = array();
		add_action( 'bp_send_email', array( $this, 'capture_email' ) );
		add_filter( 'bp_send_email_delivery_class', array( $this, 'use_mockmailer' ) );
	}

	public function tear_down() {
		remove_action( 'bp_send_email', array( $this, 'capture_email' ) );
		remove_filter( 'bp_send_email_delivery_class', array( $this, 'use_mockmailer' ) );
		parent::tear_down();
	}

	public function use_mockmailer() {
		return 'GES_Mock_Mailer';
	}

	/**
	 * Renders the email as the mailer does.
	 */
	public function capture_email( $email ) {
		$this->email = array(
			'subject'   => $email->get_subject( 'replace-tokens' ),
			'plaintext' => $email->get_content_plaintext( 'replace-tokens' ),
			'html'      => $email->get_template( 'add-content' ),
			'from'      => $email->get_from()->get_address(),
			'from_name' => $email->get_from()->get_name(),
			'reply_to'  => $email->get_reply_to()->get_address(),
		);
	}

	/**
	 * Creates a group with a single subscriber, along with an activity item.
	 */
	protected function create_activity( $subscription, $content, $type = 'activity_update' ) {
		$author_id  = self::factory()->user->create();
		$user_id    = self::factory()->user->create( array( 'user_email' => 'recipient@example.org' ) );
		$group_id   = self::factory()->group->create( array( 'creator_id' => $author_id ) );

		groups_join_group( $group_id, $user_id );
		ass_group_subscription( 'no', $author_id, $group_id );
		ass_group_subscription( $subscription, $user_id, $group_id );

		$activity_id = bp_activity_add(
			array(
				'component' => buddypress()->groups->id,
				'type'      => $type,
				'user_id'   => $author_id,
				'item_id'   => $group_id,
				'content'   => $content,
				'action'    => 'Foo posted an update',
			)
		);

		return compact( 'user_id', 'group_id', 'activity_id' );
	}

	protected function send_immediate( $content, $type = 'activity_update' ) {
		$created = $this->create_activity( 'supersub', $content, $type );

		$query = new BPGES_Queued_Item_Query(
			array(
				'user_id'     => $created['user_id'],
				'activity_id' => $created['activity_id'],
			)
		);

		$items = $query->get_results();
		$this->assertCount( 1, $items );
		bpges_generate_notification( reset( $items ) );
		$this->assertNotEmpty( $this->email );
	}

	public function test_tokens_in_content_should_not_be_expanded_in_immediate_email() {
		$this->send_immediate( 'START {{recipient.email}} {{{recipient.email}}} {{ges.unsubscribe}} END' );

		preg_match( '/START.*?END/s', $this->email['html'], $html );
		$this->assertNotEmpty( $html );
		$this->assertStringNotContainsString( 'recipient@example.org', $html[0] );
		$this->assertStringNotContainsString( 'access_key', $html[0] );

		// Readers should still see what was typed.
		$expected = 'START {{recipient.email}} {{{recipient.email}}} {{ges.unsubscribe}} END';
		$this->assertStringContainsString( $expected, html_entity_decode( $this->email['html'], ENT_QUOTES ) );
		$this->assertStringContainsString( $expected, $this->email['plaintext'] );
	}

	public function test_tokens_split_across_markup_should_not_be_expanded() {
		$this->send_immediate( 'START {<b></b>{recipient.email}} {&#123;recipient.email}} END' );

		preg_match( '/START.*?END/s', $this->email['html'], $html );
		$this->assertNotEmpty( $html );
		$this->assertStringNotContainsString( 'recipient@example.org', $html[0] );
	}

	public function test_tokens_in_content_should_not_be_expanded_in_digest() {
		$created = $this->create_activity( 'dig', 'START <img src="https://example.com/?{{recipient.email}}"> END' );

		bpges_process_digest_for_user( $created['user_id'], 'dig', gmdate( 'Y-m-d H:i:s', time() + 10 ) );

		preg_match( '/START.*?END/s', $this->email['html'], $html );
		$this->assertNotEmpty( $html );
		$this->assertStringNotContainsString( 'recipient@example.org', $html[0] );
	}

	public function test_template_tokens_should_still_be_expanded() {
		$this->send_immediate( 'Hello' );

		$this->assertStringNotContainsString( '{{', $this->email['subject'] );
		$this->assertStringNotContainsString( '{{', $this->email['html'] );
		$this->assertStringNotContainsString( '{{', $this->email['plaintext'] );
		$this->assertStringContainsString( 'access_key=', $this->email['html'] );
	}

	public function test_braces_should_be_preserved_in_subject() {
		add_filter( 'bpges_notification_subject', array( $this, 'return_brace_subject' ) );
		$this->send_immediate( 'Hello' );
		remove_filter( 'bpges_notification_subject', array( $this, 'return_brace_subject' ) );

		$this->assertStringContainsString( 'Using {{recipient.email}} & {x}', $this->email['subject'] );
	}

	public function return_brace_subject() {
		return 'Using {{recipient.email}} & {x}';
	}

	public function test_encoded_markup_should_not_become_html() {
		$this->send_immediate( 'START &lt;form action="//example.com"&gt;&lt;img src=x onerror="alert(1)"&gt; END' );

		preg_match( '/START.*?END/s', $this->email['html'], $html );
		$this->assertNotEmpty( $html );
		$this->assertStringNotContainsString( '<form', $html[0] );
		$this->assertStringNotContainsString( '<img', $html[0] );
		$this->assertStringContainsString( '&lt;form', $html[0] );
	}

	public function test_double_encoded_markup_should_not_become_html() {
		$this->send_immediate( 'START &amp;lt;form&amp;gt; END' );

		$this->assertStringNotContainsString( '<form', $this->email['html'] );
	}

	public function test_unsafe_html_added_after_cleaning_should_be_stripped() {
		add_filter( 'ass_clean_content', array( $this, 'add_unsafe_html' ), 100 );
		$this->send_immediate( 'Hello' );
		remove_filter( 'ass_clean_content', array( $this, 'add_unsafe_html' ), 100 );

		$this->assertStringContainsString( '<a href="https://example.com">safe</a>', preg_replace( '/ style="[^"]*"/', '', $this->email['html'] ) );
		$this->assertStringNotContainsString( '<script>evil', $this->email['html'] );
	}

	public function add_unsafe_html( $content ) {
		return $content . ' <a href="https://example.com">safe</a><script>evil()</script>';
	}

	public function test_legitimate_text_should_be_preserved() {
		$this->send_immediate( 'Q&A: is 1 &lt; 2? "Yes", it\'s true' );

		$expected = 'Q&A: is 1 < 2? "Yes", it\'s true';
		$this->assertStringContainsString( $expected, html_entity_decode( $this->email['html'], ENT_QUOTES ) );
		$this->assertStringContainsString( 'Q&A: is 1', $this->email['plaintext'] );
	}

	public function test_clean_content_should_still_decode_entities_by_default() {
		$this->send_immediate( 'Hello' );
		$this->assertSame( 'Q&A', ass_clean_content( 'Q&amp;A' ) );
	}

	/**
	 * Sends a group's welcome email.
	 */
	protected function send_welcome( $welcome_email ) {
		$admin_id = self::factory()->user->create( array( 'user_email' => 'groupadmin@example.org' ) );
		$user_id  = self::factory()->user->create();
		$group_id = self::factory()->group->create(
			array(
				'creator_id' => $admin_id,
				'name'       => 'Welcoming Group',
			)
		);

		groups_update_groupmeta( $group_id, 'ass_welcome_email', $welcome_email );
		ass_send_welcome_email( $group_id, $user_id );
		$this->assertNotEmpty( $this->email );
	}

	/**
	 * @group welcome
	 */
	public function test_welcome_email_should_be_sanitized_when_sent() {
		// Simulates content saved before sanitization was introduced.
		$this->send_welcome(
			array(
				'enabled' => 'yes',
				'subject' => 'Hi <script>alert(1)</script>',
				'content' => 'START <a href="https://example.com">link</a><script>evil()</script><form action="//example.com"><input name="x"></form> {{recipient.email}} END',
			)
		);

		preg_match( '/START.*?END/s', $this->email['html'], $html );
		$this->assertNotEmpty( $html );
		$this->assertStringContainsString( 'href="https://example.com"', $html[0] );
		$this->assertStringNotContainsString( '<script', $html[0] );
		$this->assertStringNotContainsString( '<form', $html[0] );
		$this->assertStringNotContainsString( '<input', $html[0] );
		$this->assertStringNotContainsString( '@example.org', $html[0] );
		$this->assertStringNotContainsString( '<script', $this->email['subject'] );
	}

	/**
	 * @group welcome
	 */
	public function test_welcome_email_should_not_disclose_group_admin_address() {
		$default = new BP_Email( 'bp-ges-welcome' );

		$this->send_welcome(
			array(
				'enabled' => 'yes',
				'subject' => 'Hi',
				'content' => 'Welcome',
			)
		);

		$this->assertSame( $default->get_from()->get_address(), $this->email['from'] );
		$this->assertSame( $default->get_from()->get_name(), $this->email['from_name'] );
		$this->assertSame( $default->get_reply_to()->get_address(), $this->email['reply_to'] );
		$this->assertStringNotContainsString( 'groupadmin@example.org', implode( ' ', $this->email ) );
	}

	/**
	 * @group welcome
	 */
	public function test_welcome_email_should_be_sanitized_when_saved() {
		$found = bpges_sanitize_welcome_email(
			array(
				'enabled' => 'yes',
				'subject' => 'Hi <b>you</b> & "me"',
				'content' => "Line one\n\n<a href=\"https://example.com\">link</a><script>evil()</script>",
				'other'   => 'foo',
			)
		);

		$this->assertSame(
			array(
				'enabled' => 'yes',
				'subject' => 'Hi you & "me"',
				'content' => "Line one\n\n<a href=\"https://example.com\">link</a>evil()",
			),
			$found
		);
	}

	/**
	 * @group welcome
	 */
	public function test_welcome_email_sanitization_should_handle_unexpected_types() {
		$empty = array(
			'subject' => '',
			'content' => '',
		);

		$this->assertSame( $empty, bpges_sanitize_welcome_email( 'foo' ) );
		$this->assertSame( $empty, bpges_sanitize_welcome_email( array() ) );
		$this->assertSame(
			$empty,
			bpges_sanitize_welcome_email(
				array(
					'enabled' => array( 'yes' ),
					'subject' => array( 'foo' ),
					'content' => array( 'foo' ),
				)
			)
		);
	}

	/**
	 * @group welcome
	 */
	public function test_welcome_email_should_be_sent_when_global_unsubscribe_is_enabled() {
		bp_update_option( 'ass-global-unsubscribe-link', 'yes' );

		$this->send_welcome(
			array(
				'enabled' => 'yes',
				'subject' => 'Hi',
				'content' => 'Welcome',
			)
		);

		$this->assertStringContainsString( 'Welcome', $this->email['html'] );
	}

	/**
	 * @group welcome
	 */
	public function test_welcome_email_should_contain_global_unsubscribe_link_when_using_wp_mail() {
		bp_update_option( 'ass-global-unsubscribe-link', 'yes' );

		$user_id  = self::factory()->user->create();
		$group_id = self::factory()->group->create();

		groups_update_groupmeta(
			$group_id,
			'ass_welcome_email',
			array(
				'enabled' => 'yes',
				'subject' => 'Hi',
				'content' => 'Welcome',
			)
		);

		$content  = '';
		$callback = function ( $plaintext, $original ) use ( &$content ) {
			$content = $original;
			return $plaintext;
		};

		add_filter( 'bp_email_use_wp_mail', '__return_true' );
		add_filter( 'bpges_wp_mail_content', $callback, 10, 2 );
		ass_send_welcome_email( $group_id, $user_id );
		remove_filter( 'bpges_wp_mail_content', $callback, 10 );
		remove_filter( 'bp_email_use_wp_mail', '__return_true' );

		$this->assertStringContainsString( 'Welcome', $content );
		$this->assertStringContainsString( ass_get_group_unsubscribe_link_for_user( $user_id, 0, true ), $content );
	}
}
