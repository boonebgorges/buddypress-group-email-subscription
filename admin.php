<?php
/**
 * Admin code used by GES.
 *
 * @since 3.7.0
 */

/**
 * Adds "Group Email Options" panel under "Settings" in the admin/network admin.
 *
 * @since 2.1b
 */
function ass_admin_menu() {
	$admin_cap = bpges_admin_menu_cap();

	// Catch manual migration requests.
	if ( current_user_can( $admin_cap ) && ! empty( $_GET['page'] ) && 'ass_admin_options' === $_GET['page'] ) {
		if ( ! empty( $_GET['action'] ) && 'migrate_39' === $_GET['action'] ) {
			check_admin_referer( 'bpges_migrate_39' );

			$status = bpges_39_migration_status();

			if ( ! $status['subscription_table_created'] ) {
				bpges_install_subscription_table();
			} elseif ( ! $status['queued_items_table_created'] ) {
				bpges_install_queued_items_table();
			} elseif ( ! $status['subscriptions_migrated'] ) {
				bpges_39_launch_legacy_subscription_migration();
			} elseif ( ! $status['queued_items_migrated'] ) {
				bpges_39_launch_legacy_digest_queue_migration();
			}

			wp_safe_redirect( bpges_get_admin_panel_url() );
			die;
		}
	}

	if ( function_exists( 'bp_version' ) ) {
		// BP 1.6+ deprecated the "BuddyPress" top-level menu item.

		if ( is_multisite() && is_plugin_active_for_network( plugin_basename( __DIR__ . '/bp-activity-subscription.php' ) ) ) {
			// GES is network-activated, so show under Network Settings.
			$settings_page = 'settings.php';
			$admin_cap     = 'manage_network_options';

		} else {
			// Everything else.
			$settings_page = 'options-general.php';
		}

		$title = __( 'BP Group Email Options', 'buddypress-group-email-subscription' );

	} else {
		// BP 1.5 - Keep using the top-level "BuddyPress" menu item.
		$settings_page = 'bp-general-settings';
		$title         = __( 'Group Email Options', 'buddypress-group-email-subscription' );
	}

	add_submenu_page(
		$settings_page,
		$title,
		$title,
		$admin_cap,
		'ass_admin_options',
		'ass_admin_options'
	);
}
add_action( 'admin_menu', 'ass_admin_menu' );
add_action( 'network_admin_menu', 'ass_admin_menu' );

/**
 * Gets the capability for managing BPGES admin options.
 *
 * @since 3.9.3
 *
 * @return string
 */
function bpges_admin_menu_cap() {
	if ( is_multisite() && is_plugin_active_for_network( plugin_basename( __DIR__ ) . '/bp-activity-subscription.php' ) ) {
		$admin_cap = 'manage_network_options';
	} else {
		$admin_cap = 'manage_options';
	}

	/**
	 * Filters the capability for managing BPGES admin options.
	 *
	 * @since 3.9.3
	 *
	 * @param string $admin_cap
	 */
	return apply_filters( 'bpges_admin_menu_cap', $admin_cap );
}

/**
 * Gets the URL for the BPGES options panel.
 *
 * @since 3.9.0
 */
function bpges_get_admin_panel_url() {
	if ( is_multisite() && is_plugin_active_for_network( plugin_basename( __DIR__ ) . '/bp-activity-subscription.php' ) ) {
		// GES is network-activated, so show under Network Settings.
		$url = bp_get_admin_url( 'settings.php' );

	} else {
		// Everything else.
		$url = admin_url( 'options-general.php' );
	}

	return add_query_arg( 'page', 'ass_admin_options', $url );
}

/**
 * Checks whether an installation is from before BPGES 3.9 and needs migration.
 *
 * This is very rough!
 *
 * @since 3.9.1
 *
 * @return bool
 */
function bpges_is_legacy_installation() {
	global $wpdb, $bp;

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$is_legacy = $wpdb->get_var( "SELECT COUNT(*) FROM {$bp->groups->table_name_groupmeta} WHERE meta_key = 'ass_subscribed_users'" );

	return (bool) $is_legacy;
}

/**
 * Function to create the back end admin form.
 */
function ass_admin_options() {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing
	if ( ! empty( $_POST ) ) {
		if ( ass_update_dashboard_settings() ) {
			?>

			<div id="message" class="updated">
				<p><?php esc_html_e( 'Settings saved.', 'buddypress-group-email-subscription' ); ?></p>
			</div>

			<?php
		}
	}

	$is_legacy_installation = bpges_is_legacy_installation();

	if ( $is_legacy_installation ) {
		$status = bpges_39_migration_status();

		$table_class   = 'bpges-migration-step-success';
		$table_message = __( 'Complete!', 'buddypress-group-email-subscription' );
		if ( ! $status['subscription_table_created'] || ! $status['queued_items_table_created'] ) {
			$table_class   = 'bpges-migration-step-failure';
			$table_message = '';
		}

		$subs_class   = 'bpges-migration-step-success';
		$subs_message = __( 'Complete!', 'buddypress-group-email-subscription' );
		if ( $status['subscription_migration_in_progress'] ) {
			$subs_class   = 'bpges-migration-step-in-progress';
			$subs_message = __( 'In Progress', 'buddypress-group-email-subscription' );
		} elseif ( ! $status['subscriptions_migrated'] ) {
			$subs_class   = 'bpges-migration-step-failure';
			$subs_message = '';
		}

		$queued_class   = 'bpges-migration-step-success';
		$queued_message = __( 'Complete!', 'buddypress-group-email-subscription' );
		if ( $status['queued_items_migration_in_progress'] ) {
			$queued_class   = 'bpges-migration-step-in-progress';
			$queued_message = __( 'In Progress', 'buddypress-group-email-subscription' );
		} elseif ( ! $status['queued_items_migrated'] ) {
			$queued_class   = 'bpges-migration-step-failure';
			$queued_message = '';
		}
	}

	//set the first time defaults
	$ass_digest_time = bp_get_option( 'ass_digest_time' );
	if ( ! $ass_digest_time ) {
		$ass_digest_time = [
			'hours'   => '05',
			'minutes' => '00',
		];
	}

	$ass_weekly_digest = bp_get_option( 'ass_weekly_digest' );
	if ( ! $ass_weekly_digest ) {
		$ass_weekly_digest = 0; // sunday
	}

	$next = gmdate( 'r', wp_next_scheduled( 'ass_digest_event' ) );
	?>
	<div class="wrap">
		<h2><?php esc_html_e( 'Group Email Subscription Settings', 'buddypress-group-email-subscription' ); ?></h2>

		<form id="ass-admin-settings-form" method="post" action="admin.php?page=ass_admin_options">
		<?php wp_nonce_field( 'ass_admin_settings' ); ?>

		<h3><?php esc_html_e( 'Digests & Summaries', 'buddypress-group-email-subscription' ); ?></h3>

		<p><b><a href="<?php echo esc_url( get_bloginfo( 'url' ) ); ?>?sum=1" target="_blank"><?php echo wp_kses_post( __( 'View queued digest items</a></b> (in new window)<br>As admin, you can see what is currently in the email queue by adding ?sum=1 to your url. This will not fire the digest, it will just show you what is waiting to be sent.', 'buddypress-group-email-subscription' ) ); ?><br>
		</p>

		<p>
			<label for="ass_digest_time"><?php echo wp_kses_post( '<strong>Daily Digests</strong> should be sent at this time:', 'buddypress-group-email-subscription' ); ?> </label>
			<select name="ass_digest_time[hours]" id="ass_digest_time[hours]">
				<?php for ( $i = 0; $i <= 23; $i++ ) : ?>
					<?php
					if ( $i < 10 ) {
						$i = '0' . $i;
					}
					?>

					<option value="<?php echo esc_attr( $i ); ?>" <?php selected( $i, $ass_digest_time['hours'] ); ?>><?php echo esc_html( $i ); ?></option>
				<?php endfor; ?>
			</select>

			<select name="ass_digest_time[minutes]" id="ass_digest_time[minutes]">
				<?php for ( $i = 0; $i <= 55; $i += 5 ) : ?>
					<?php
					if ( $i < 10 ) {
						$i = '0' . $i;
					}
					?>

					<option value="<?php echo esc_attr( $i ); ?>" <?php selected( $i, $ass_digest_time['minutes'] ); ?>><?php echo esc_html( $i ); ?></option>
				<?php endfor; ?>
			</select>
		</p>

		<p>
			<label for="ass_weekly_digest"><?php echo wp_kses_post( '<strong>Weekly Summaries</strong> should be sent on:', 'buddypress-group-email-subscription' ); ?> </label>
			<select name="ass_weekly_digest" id="ass_weekly_digest">
				<option value="1" <?php selected( 1, (int) $ass_weekly_digest ); ?>><?php esc_html_e( 'Monday', 'buddypress-group-email-subscription' ); ?></option>
				<option value="2" <?php selected( 2, (int) $ass_weekly_digest ); ?>><?php esc_html_e( 'Tuesday', 'buddypress-group-email-subscription' ); ?></option>
				<option value="3" <?php selected( 3, (int) $ass_weekly_digest ); ?>><?php esc_html_e( 'Wednesday', 'buddypress-group-email-subscription' ); ?></option>
				<option value="4" <?php selected( 4, (int) $ass_weekly_digest ); ?>><?php esc_html_e( 'Thursday', 'buddypress-group-email-subscription' ); ?></option>
				<option value="5" <?php selected( 5, (int) $ass_weekly_digest ); ?>><?php esc_html_e( 'Friday', 'buddypress-group-email-subscription' ); ?></option>
				<option value="6" <?php selected( 6, (int) $ass_weekly_digest ); ?>><?php esc_html_e( 'Saturday', 'buddypress-group-email-subscription' ); ?></option>
				<option value="0" <?php selected( 0, (int) $ass_weekly_digest ); ?>><?php esc_html_e( 'Sunday', 'buddypress-group-email-subscription' ); ?></option>
			</select>
			<!-- (the summary will be sent one hour after the daily digests) -->
		</p>

		<p>
			<i>
				<?php
				$weekday = [
					__( 'Sunday', 'buddypress-group-email-subscription' ),
					__( 'Monday', 'buddypress-group-email-subscription' ),
					__( 'Tuesday', 'buddypress-group-email-subscription' ),
					__( 'Wednesday', 'buddypress-group-email-subscription' ),
					__( 'Thursday', 'buddypress-group-email-subscription' ),
					__( 'Friday', 'buddypress-group-email-subscription' ),
					__( 'Saturday', 'buddypress-group-email-subscription' ),
				];

				echo esc_html(
					sprintf(
						// translators: 1: server timezone, 2: server timezone abbreviation, 3: server time, 4: server time in 24-hour format, 5: day of the week.
						__( 'The server timezone is %1$s (%2$s); the current server time is %3$s (%4$s); and the day is %5$s.', 'buddypress-group-email-subscription' ),
						esc_html( gmdate( 'T' ) ),
						esc_html( gmdate( 'e' ) ),
						esc_html( gmdate( 'g:ia' ) ),
						esc_html( gmdate( 'H:i' ) ),
						esc_html( $weekday[ gmdate( 'w' ) ] )
					)
				);
				?>
			</i>
		</p>
		<br>

		<h3><?php esc_html_e( 'Global Unsubscribe Link', 'buddypress-group-email-subscription' ); ?></h3>
		<fieldset>
		<legend><?php esc_html_e( 'Add a link in the emails and on the notifications settings page allowing users to unsubscribe from all their groups at once:', 'buddypress-group-email-subscription' ); ?></legend>
			<?php $global_unsubscribe_link = bp_get_option( 'ass-global-unsubscribe-link' ); ?>
			<label><input <?php checked( $global_unsubscribe_link, 'yes' ); ?> type="radio" name="ass-global-unsubscribe-link" value="yes"> <?php esc_html_e( 'yes', 'buddypress-group-email-subscription' ); ?></label> &nbsp;
			<label><input <?php checked( $global_unsubscribe_link, '' ); ?> type="radio" name="ass-global-unsubscribe-link" value=""> <?php esc_html_e( 'no', 'buddypress-group-email-subscription' ); ?></label>
		</fieldset>
		<br />
		<br />

		<h3><?php esc_html_e( 'Group Admin Abilities', 'buddypress-group-email-subscription' ); ?></h3>

		<fieldset>
			<legend><?php esc_html_e( 'Allow group admins and mods to change members\' email subscription settings: ', 'buddypress-group-email-subscription' ); ?></legend>

			<?php $admins_can_edit_status = bp_get_option( 'ass-admin-can-edit-email' ); ?>

			<label><input type="radio" name="ass-admin-can-edit-email" value="yes" <?php checked( 'yes' === $admins_can_edit_status || ! $admins_can_edit_status ); ?>> <?php esc_html_e( 'yes', 'buddypress-group-email-subscription' ); ?></label> &nbsp;
			<label><input type="radio" name="ass-admin-can-edit-email" value="no" <?php checked( 'no' === $admins_can_edit_status ); ?>> <?php esc_html_e( 'no', 'buddypress-group-email-subscription' ); ?></label>
		</fieldset>

		<br />

		<fieldset>
			<legend><?php esc_html_e( 'Allow group admins to override subscription settings and send an email to everyone in their group: ', 'buddypress-group-email-subscription' ); ?></legend>

			<?php $admins_can_send_email = bp_get_option( 'ass-admin-can-send-email' ); ?>

			<label><input type="radio" name="ass-admin-can-send-email" value="yes" <?php checked( 'yes' === $admins_can_send_email || ! $admins_can_send_email ); ?>> <?php esc_html_e( 'yes', 'buddypress-group-email-subscription' ); ?></label> &nbsp;
			<label><input type="radio" name="ass-admin-can-send-email" value="no" <?php checked( 'no' === $admins_can_send_email ); ?>> <?php esc_html_e( 'no', 'buddypress-group-email-subscription' ); ?></label>
		</fieldset>

		<br>
		<br>

		<h3><?php esc_html_e( 'Default Group Settings', 'buddypress-group-email-subscription' ); ?></h3>

		<p><?php esc_html_e( 'Use this setting to control the default subscription level for groups on this site. Note that this global default can be overridden on a per-group basis by the administrators of specific groups.', 'buddypress-group-email-subscription' ); ?></p>

		<?php
		$global_default = bpges_get_global_default_subscription();
		$all_levels     = bpges_subscription_levels();
		?>

		<label for="global-default-subscription">
			<?php esc_html_e( 'Global default subscription level', 'buddypress-group-email-subscription' ); ?>
			<select name="global-default-subscription" id="global-default-subscription">
				<?php foreach ( $all_levels as $level_slug => $level_data ) : ?>
					<option value="<?php echo esc_attr( $level_slug ); ?>" <?php selected( $level_slug, $global_default ); ?>><?php echo esc_html( $level_data['label'] ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>

		<br />
		<br />

		<h3><?php esc_html_e( 'Spam Prevention', 'buddypress-group-email-subscription' ); ?></h3>
			<p><?php esc_html_e( 'To help protect against spam, you may wish to require a user to have been a member of the site for a certain amount of days before any group updates are emailed to the other group members. This is disabled by default.', 'buddypress-group-email-subscription' ); ?> </p>

			<label for="ass_register_req"><?php esc_html_e( 'Minimum age (in days) of user account before users can send group updates:', 'buddypress-group-email-subscription' ); ?></label>
			<input type="text" size="1" name="ass_registered_req" value="<?php echo esc_attr( bp_get_option( 'ass_registered_req' ) ); ?>" style="text-align:center"/>


			<p class="submit">
				<input type="submit" value="<?php esc_html_e( 'Save Settings', 'buddypress-group-email-subscription' ); ?>" id="bp-admin-ass-submit" name="bp-admin-ass-submit" class="button-primary">
			</p>

		</form>

		<?php if ( $is_legacy_installation ) : ?>
			<hr />

			<div class="bpges-migration-tools">
				<h3><?php esc_html_e( 'Migration Status', 'buddypress-group-email-subscription' ); ?></h3>
				<p><?php esc_html_e( 'BuddyPress Group Email Subscription version 3.9 includes a number of important database migration routines.', 'buddypress-group-email-subscription' ); ?></p>

				<ol>
					<li class="bpges-migration-step <?php echo esc_attr( $table_class ); ?>">
						<?php esc_html_e( 'Create database tables', 'buddypress-group-email-subscription' ); ?>
						<?php if ( $table_message ) : ?>
							<em> - <?php echo esc_html( $table_message ); ?></em>
						<?php endif; ?>
					</li>

					<li class="bpges-migration-step <?php echo esc_attr( $subs_class ); ?>">
						<?php esc_html_e( 'Migrate subscriptions', 'buddypress-group-email-subscription' ); ?>
						<?php if ( $subs_message ) : ?>
							<em> - <?php echo esc_html( $subs_message ); ?></em>
						<?php endif; ?>
					</li>

					<li class="bpges-migration-step <?php echo esc_attr( $queued_class ); ?>">
						<?php esc_html_e( 'Migrate queued items', 'buddypress-group-email-subscription' ); ?>
						<?php if ( $queued_message ) : ?>
							<em> - <?php echo esc_html( $queued_message ); ?></em>
						<?php endif; ?>
					</li>
				</ol>

				<?php
				$fix_link = bpges_get_admin_panel_url();
				$fix_link = add_query_arg( 'action', 'migrate_39', $fix_link );
				$fix_link = wp_nonce_url( $fix_link, 'bpges_migrate_39' );
				?>

				<?php if ( ! $status['subscription_migration_in_progress'] && ! $status['queued_items_migration_in_progress'] ) : ?>
					<p><?php esc_html_e( 'If you need to re-run or restart the migration process, you can do so with the following link:', 'buddypress-group-email-subscription' ); ?> <a href="<?php echo esc_url( $fix_link ); ?>"><?php esc_html_e( 'Manually trigger the migration process.', 'buddypress-group-email-subscription' ); ?></a></p>
				<?php else : ?>
					<p><?php esc_html_e( 'Some migrations are currently in progress. Please reload this page in a few moments.', 'buddypress-group-email-subscription' ); ?></p>
				<?php endif; ?>

				<p><a href="https://github.com/boonebgorges/buddypress-group-email-subscription/wiki/Migrating-to-3.9.0"><?php esc_html_e( 'Learn more about the 3.9 migration process.', 'buddypress-group-email-subscription' ); ?></a></p>

				<style type="text/css">
					.bpges-migration-step:before {
						font-family: "dashicons";
						font-size: 2em;
						margin-left: 8px;
						vertical-align: middle;
					}
					.bpges-migration-step-success:before {
						color: green;
						content: "\f147";
					}
					.bpges-migration-step-failure:before {
						color: red;
						content: "\f158";
					}
					.bpges-migration-step-in-progress:before {
						content: "\f469";
					}
				</style>
			</div>
		<?php endif; ?>


		<hr>
		<form action="https://www.paypal.com/cgi-bin/webscr" method="post" target="_blank">
			<a href="https://wordpress.org/plugins/buddypress-group-email-subscription" target="_blank"><?php esc_html_e( 'If you enjoy using this plugin, please rate it.', 'buddypress-group-email-subscription' ); ?></a><br>
			<?php esc_html_e( 'Please make a donation to the team to support ongoing development.', 'buddypress-group-email-subscription' ); ?><br>
			<input type="hidden" name="cmd" value="_s-xclick">
			<input type="hidden" name="hosted_button_id" value="PXD76LU2VQ5AS">
			<input type="image" src="https://www.paypal.com/en_US/i/btn/btn_donate_SM.gif" border="0" name="submit" alt="PayPal - The safer, easier way to pay online!">
			<img alt="" border="0" src="https://www.paypal.com/en_US/i/scr/pixel.gif" width="1" height="1" />
		</form>

	</div>
	<?php
}

/**
 * Save the back-end admin settings.
 */
function ass_update_dashboard_settings() {
	check_admin_referer( 'ass_admin_settings' );

	if ( ! is_super_admin() ) {
		return;
	}

	// Values are validated by the functions they're passed to.
	// phpcs:disable WordPress.Security.ValidatedSanitizedInput

	/* The daily digest time has been changed */
	if ( isset( $_POST['ass_digest_time']['hours'], $_POST['ass_digest_time']['minutes'] ) && is_array( $_POST['ass_digest_time'] ) ) {
		ass_set_daily_digest_time( wp_unslash( $_POST['ass_digest_time']['hours'] ), wp_unslash( $_POST['ass_digest_time']['minutes'] ) );
	}

	/* The weekly digest day has been changed */
	if ( isset( $_POST['ass_weekly_digest'] ) ) {
		ass_set_weekly_digest_time( wp_unslash( $_POST['ass_weekly_digest'] ) );
	}

	// phpcs:enable WordPress.Security.ValidatedSanitizedInput

	$allowed_values = array(
		'ass-global-unsubscribe-link' => array( 'yes', '' ),
		'ass-admin-can-edit-email'    => array( 'yes', 'no' ),
		'ass-admin-can-send-email'    => array( 'yes', 'no' ),
	);

	foreach ( $allowed_values as $option => $allowed ) {
		if ( ! isset( $_POST[ $option ] ) || ! is_string( $_POST[ $option ] ) ) {
			continue;
		}

		$value = sanitize_text_field( wp_unslash( $_POST[ $option ] ) );
		if ( in_array( $value, $allowed, true ) ) {
			bp_update_option( $option, $value );
		}
	}

	if ( isset( $_POST['ass_registered_req'] ) && is_string( $_POST['ass_registered_req'] ) ) {
		$registered_req = sanitize_text_field( wp_unslash( $_POST['ass_registered_req'] ) );

		// An empty value disables the requirement.
		if ( '' === $registered_req ) {
			bp_update_option( 'ass_registered_req', '' );
		} elseif ( is_numeric( $registered_req ) ) {
			bp_update_option( 'ass_registered_req', absint( $registered_req ) );
		}
	}

	if ( ! empty( $_POST['global-default-subscription'] ) ) {
		$global_default_raw = sanitize_text_field( wp_unslash( $_POST['global-default-subscription'] ) );

		$all_levels = bpges_subscription_levels();
		if ( isset( $all_levels[ $global_default_raw ] ) ) {
			bp_update_option( 'bpges_global_default_subscription', $global_default_raw );
		}
	}

	return true;
}

/**
 * Manage each group member's email subscription settings from the "Groups"
 * dashboard page.
 *
 * Only works in BP 1.8+.
 *
 * @uses ass_manage_members_email_status()
 */
function ass_groups_admin_manage_member_row( $user_id, $group ) {
	ass_manage_members_email_status( $user_id, $group );
}
add_action( 'bp_groups_admin_manage_member_row', 'ass_groups_admin_manage_member_row', 10, 2 );

/**
 * Install GES emails during email installation routine for BuddyPress.
 *
 * @since 3.7.0
 *
 * @param bool $post_exists_check Should we check to see if our email post types exist before installing?
 *                                Default: true.
 */
function ass_install_emails( $post_exists_check = true ) {
	if ( ! function_exists( 'ass_set_email_type' ) ) {
		require_once __DIR__ . '/bp-activity-subscription-functions.php';
	}

	if ( ! $post_exists_check ) {
		// No need to check if our post types exist.
		ass_set_email_type( 'bp-ges-single', false );
		ass_set_email_type( 'bp-ges-digest', false );
		ass_set_email_type( 'bp-ges-notice', false );
		ass_set_email_type( 'bp-ges-welcome', false );

	} else {
		// Only create email post types if they do not exist.
		switch_to_blog( bp_get_root_blog_id() );

		$ges_types = array( 'bp-ges-single', 'bp-ges-digest', 'bp-ges-notice', 'bp-ges-welcome' );

		// Try to fetch email posts with our taxonomy.
		$emails = get_posts(
			[
				'fields'           => 'ids',
				'post_status'      => 'publish',
				'post_type'        => bp_get_email_post_type(),
				'posts_per_page'   => 4,
				'suppress_filters' => false,
				'tax_query'        => array(
					'relation' => 'OR',
					array(
						'taxonomy' => bp_get_email_tax_type(),
						'field'    => 'slug',
						'terms'    => $ges_types,
					),
				),
			]
		);

		// See if our taxonomies are attached to our email posts.
		$found = array();
		foreach ( $emails as $post_id ) {
			$tax   = wp_get_object_terms( $post_id, bp_get_email_tax_type(), array( 'fields' => 'slugs' ) );
			$found = array_merge( $found, (array) $tax );
		}

		restore_current_blog();

		// Find out if we need to create any posts.
		$to_create = array_diff( $ges_types, $found );
		if ( empty( $to_create ) ) {
			return;
		}

		// Create posts with our email types.
		if ( ! function_exists( 'ass_set_email_type' ) ) {
			require_once __DIR__ . '/bp-activity-subscription-functions.php';
		}
		foreach ( $to_create as $email_type ) {
			ass_set_email_type( $email_type, false );
		}
	}
}

// Install our emails if necessary.
add_action(
	'bp_core_install_emails',
	function () {
		ass_install_emails();
	}
);

/**
 * Show admin notice when editing a BP email in the admin dashboard.
 *
 * @since 3.7.0
 */
function ass_bp_email_admin_notice() {
	// Bail if not using BP 2.5 or if not editing a BP email.
	if ( ! function_exists( 'bp_get_email_post_type' ) ) {
		return;
	}
	if ( get_current_screen()->post_type !== bp_get_email_post_type() ) {
		return;
	}

	// Output notice; hidden by default.
	echo '<div id="bp-ges-notice" class="updated" style="display:none;">';
	printf(
		'<p>%s</p>',
		sprintf(
			wp_kses_post( 'This email is handled by the Group Email Subscription plugin and uses customized tokens.  <a target="_blank" href="%s">Learn more about GES tokens on our wiki</a>.', 'buddypress-group-email-subscription' ),
			esc_url( 'https://github.com/boonebgorges/buddypress-group-email-subscription/wiki/Email-Tokens#tokens' )
		)
	);
	echo '</div>';

	// Inline JS.
	$inline_js = <<<EOD

jQuery( function( $ ) {
	$( '#bp-email-typechecklist input:checked' ).each( function() {
		// If current email is used by GES, show our notice.
		if ( $(this).val().lastIndexOf( 'bp-ges-', 0 ) === 0 ) {
			$( '#bp-ges-notice' ).show();
			return false;
		}
	} );
} );

EOD;

	echo '<script type="text/javascript">' . esc_js( $inline_js ) . '</script>';
}
add_action( 'admin_head-post.php', 'ass_bp_email_admin_notice' );

/**
 * Utility function to check for 3.9 migration status.
 *
 * @since 3.9.0
 *
 * @return array
 */
function bpges_39_migration_status() {
	global $wpdb;

	$retval = [
		'subscription_table_created'         => (bool) bp_get_option( '_ges_39_subscriptions_table_created' ),
		'queued_items_table_created'         => (bool) bp_get_option( '_ges_39_queued_items_table_created' ),
		'subscriptions_migrated'             => (bool) bp_get_option( '_ges_39_subscriptions_migrated' ),
		'queued_items_migrated'              => (bool) bp_get_option( '_ges_39_digest_queue_migrated' ),
		'subscription_migration_in_progress' => (bool) bp_get_option( '_ges_39_subscription_migration_in_progress' ),
		'queued_items_migration_in_progress' => (bool) bp_get_option( '_ges_39_digest_queue_migration_in_progress' ),
	];

	return $retval;
}

/**
 * Show admin notices related to BPGES 3.9 migration.
 *
 * @since 3.9.0
 */
function bpges_39_migration_admin_notice() {
	if ( ! current_user_can( bpges_admin_menu_cap() ) ) {
		return;
	}

	// Don't show on BPGES settings panel.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( isset( $_GET['page'] ) && 'ass_admin_options' === $_GET['page'] ) {
		return;
	}

	$status = bpges_39_migration_status();

	if ( $status['subscription_table_created'] && $status['queued_items_table_created'] && $status['subscriptions_migrated'] && $status['queued_items_migrated'] ) {
		return;
	}

	$is_legacy_installation = bpges_is_legacy_installation();
	if ( ! $is_legacy_installation ) {
		return;
	}

	// Output notice; hidden by default.
	echo '<div id="bp-ges-notice" class="error"><p>';
	esc_html_e( 'Some BuddyPress Group Email Subscription migration tasks have not successfully completed.', 'buddypress-group-email-subscription' );
	printf(
		' <a href="%s">%s</a>',
		esc_url( bpges_get_admin_panel_url() ),
		esc_html__( 'Visit the BPGES settings page to fix this problem.', 'buddypress-group-email-subscription' )
	);
	echo '</p></div>';
}
add_action( 'admin_head', 'bpges_39_migration_admin_notice' );

/**
 * Install/update subscription database table.
 *
 * @since 3.9.0
 */
function bpges_install_subscription_table() {
	global $wpdb;

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$sql             = array();
	$charset_collate = $wpdb->get_charset_collate();
	$bp_prefix       = bp_core_get_table_prefix();

	$sql[] = "CREATE TABLE {$bp_prefix}bpges_subscriptions (
				id bigint(20) NOT NULL AUTO_INCREMENT PRIMARY KEY,
				user_id bigint(20) NOT NULL,
				group_id bigint(20) NOT NULL,
				type varchar(75) NOT NULL,
				KEY user_id (user_id),
				KEY group_id (group_id),
				KEY user_type (user_id,type)
			) {$charset_collate};";

	dbDelta( $sql );

	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', "{$bp_prefix}bpges_subscriptions" ) ) ) {
		bp_add_option( '_ges_39_subscriptions_table_created', 1 );
	}
}

/**
 * Install/update queued items database table.
 *
 * @since 3.9.0
 */
function bpges_install_queued_items_table() {
	global $wpdb;

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$sql             = array();
	$charset_collate = $wpdb->get_charset_collate();
	$bp_prefix       = bp_core_get_table_prefix();

	$sql[] = "CREATE TABLE {$bp_prefix}bpges_queued_items (
				id bigint(20) NOT NULL AUTO_INCREMENT PRIMARY KEY,
				user_id bigint(20) NOT NULL,
				group_id bigint(20) NOT NULL,
				activity_id bigint(20) NOT NULL,
				type varchar(75) NOT NULL,
				date_recorded datetime NOT NULL default '0000-00-00 00:00:00',
				KEY user_id (user_id),
				KEY group_id (group_id),
				KEY activity_id (activity_id),
				KEY user_group_type_date (user_id,type,date_recorded),
				UNIQUE KEY user_group_activity_type (user_id,group_id,activity_id,type)
			) {$charset_collate};";

	dbDelta( $sql );

	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', "{$bp_prefix}bpges_queued_items" ) ) ) {
		bp_add_option( '_ges_39_queued_items_table_created', 1 );
	}
}

/**
 * Migrates the legacy subscriptions for a single group.
 *
 * @since 3.9.2
 *
 * @param int $group_id
 */
function bpges_39_migrate_group_subscriptions( $group_id ) {
	$group_subscriptions = groups_get_groupmeta( $group_id, 'ass_subscribed_users', true );

	if ( is_array( $group_subscriptions ) ) {
		foreach ( $group_subscriptions as $user_id => $type ) {
			$query = new BPGES_Subscription_Query(
				[
					'user_id'  => $user_id,
					'group_id' => $group_id,
				]
			);

			$existing = $query->get_results();
			if ( $existing ) {
				// Nothing to migrate.
				groups_update_groupmeta( $group_id, '_ges_subscriptions_migrated', 1 );
				continue;
			}

			$subscription           = new BPGES_Subscription();
			$subscription->user_id  = $user_id;
			$subscription->group_id = $group_id;
			$subscription->type     = $type;
			$subscription->save();
		}
	}

	groups_update_groupmeta( $group_id, '_ges_subscriptions_migrated', 1 );
}
/**

 * Migrates the legacy queued items for a single user.
 *
 * @since 3.9.2
 *
 * @param int $user_id
 */
function bpges_39_migrate_user_queued_items( $user_id ) {
	$user_queues = bp_get_user_meta( $user_id, 'ass_digest_items', true );
	foreach ( $user_queues as $digest_type => $user_groups ) {
		foreach ( $user_groups as $group_id => $activity_ids ) {
			$query = new BPGES_Subscription_Query(
				[
					'user_id'  => $user_id,
					'group_id' => $group_id,
				]
			);

			$existing = $query->get_results();
			if ( ! $existing ) {
				// Nothing to migrate.
				bp_update_user_meta( $user_id, '_ges_digest_queue_migrated', 1 );
				continue;
			}

			$subscription = reset( $existing );

			$to_queue = array();
			foreach ( $activity_ids as $activity_id ) {
				// Don't migrate deleted, stale, or other invalid items.
				if ( ! bp_ges_activity_is_valid_for_digest( $activity_id, $digest_type, $user_id ) ) {
					continue;
				}

				$to_queue[] = array(
					'user_id'       => $user_id,
					'group_id'      => $group_id,
					'activity_id'   => $activity_id,
					'type'          => $digest_type,
					'date_recorded' => gmdate( 'Y-m-d H:i:s' ),
				);
			}

			if ( $to_queue ) {
				BPGES_Queued_Item::bulk_insert( $to_queue );
			}
		}
	}

	// Delete the legacy queue, to avoid double-processing.
	bp_update_user_meta( $user_id, '_ges_digest_queue_migrated', 1 );
}

/**
 * Launch the migration of legacy subscriptions.
 *
 * @since 3.9.0
 */
function bpges_39_launch_legacy_subscription_migration() {
	global $wpdb;

	if ( ! class_exists( 'WP_Background_Process' ) ) {
		require_once __DIR__ . '/lib/wp-background-processing/wp-background-processing.php';
	}

	if ( ! class_exists( 'BPGES_Async_Request' ) ) {
		require __DIR__ . '/classes/class-bpges-async-request.php';
	}

	if ( ! class_exists( 'BPGES_Async_Request_Subscription_Migrate' ) ) {
		require __DIR__ . '/classes/class-bpges-async-request-subscription-migrate.php';
	}

	$process = new BPGES_Async_Request_Subscription_Migrate();
	$process->dispatch();
}

/**
 * Launch the migration of legacy digest queues.
 *
 * @since 3.9.0
 */
function bpges_39_launch_legacy_digest_queue_migration() {
	global $wpdb;

	if ( ! class_exists( 'WP_Background_Process' ) ) {
		require_once __DIR__ . '/lib/wp-background-processing/wp-background-processing.php';
	}

	if ( ! class_exists( 'BPGES_Async_Request' ) ) {
		require __DIR__ . '/classes/class-bpges-async-request.php';
	}

	if ( ! class_exists( 'BPGES_Async_Request_Digest_Queue_Migrate' ) ) {
		require __DIR__ . '/classes/class-bpges-async-request-digest-queue-migrate.php';
	}

	$process = new BPGES_Async_Request_Digest_Queue_Migrate();
	$process->dispatch();
}
