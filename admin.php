<?php
/**
 * Lantern Stoat site administrator settings and source receipts.
 *
 * @package LanternStoat
 */

defined( 'ABSPATH' ) || exit;

/**
 * Render one administrator-only page under Settings.
 */
function lantern_stoat_menu() {
	add_options_page(
		__( 'Lantern Stoat', 'lantern-stoat' ),
		__( 'Lantern Stoat', 'lantern-stoat' ),
		'manage_options',
		'lantern-stoat',
		'lantern_stoat_page'
	);
}
add_action( 'admin_menu', 'lantern_stoat_menu' );

/**
 * Load the inbox assets only on this settings screen.
 *
 * @param string $hook Current admin page.
 */
function lantern_stoat_admin_assets( $hook ) {
	if ( 'settings_page_lantern-stoat' !== $hook ) {
		return;
	}
	wp_enqueue_style( 'lantern-stoat', plugins_url( 'admin.css', __FILE__ ), array( 'dashicons' ), LANTERN_STOAT_VERSION );
	wp_enqueue_script( 'lantern-stoat', plugins_url( 'admin.js', __FILE__ ), array(), LANTERN_STOAT_VERSION, true );
}
add_action( 'admin_enqueue_scripts', 'lantern_stoat_admin_assets' );

/**
 * Give site administrators a way back from the Plugins list after checkout.
 *
 * @param array $links Row actions.
 * @return array
 */
function lantern_stoat_settings_link( $links ) {
	if ( current_user_can( 'manage_options' ) ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=lantern-stoat' ) ) . '">' . esc_html__( 'Settings', 'lantern-stoat' ) . '</a>' );
	}
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __DIR__ . '/lantern-stoat.php' ), 'lantern_stoat_settings_link' );

/**
 * Validate submitted settings. WordPress Settings API checks the capability and nonce.
 *
 * @param array $value Submitted settings.
 * @return array
 */
function lantern_stoat_validate_settings( $value ) {
	$config = array(
		'form_id' => absint( $value['form_id'] ?? 0 ),
		'sync'    => 0,
	);
	if ( 0 === $config['form_id'] ) {
		return $config;
	}
	$form = get_post( $config['form_id'] );
	if ( ! $form || 'wpforms' !== $form->post_type || 'publish' !== $form->post_status ) {
		add_settings_error( 'lantern_stoat_settings', 'form', __( 'Choose a published WPForms form. Monitoring is paused.', 'lantern-stoat' ) );
		$config['form_id'] = 0;
		return $config;
	}
	$config['sync'] = ! empty( $value['sync'] ) ? 1 : 0;
	return $config;
}

/**
 * Register the site's option. Settings are never exposed in the REST API.
 */
function lantern_stoat_register_settings() {
	register_setting(
		'lantern_stoat',
		'lantern_stoat_settings',
		array(
			'type'              => 'array',
			'sanitize_callback' => 'lantern_stoat_validate_settings',
			'show_in_rest'      => false,
		)
	);
}
add_action( 'admin_init', 'lantern_stoat_register_settings' );

/**
 * Render the configuration and current source receipts.
 */
function lantern_stoat_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	global $wpdb;
	$config = lantern_stoat_settings();
	$forms  = get_posts(
		array(
			'post_type'      => 'wpforms',
			'post_status'    => 'publish',
			'posts_per_page' => 100,
			'orderby'        => 'title',
			'order'          => 'ASC',
		)
	);
	$subscription = lantern_stoat_subscription();

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Private, bounded receipt list must reflect newly completed submissions.
	$receipts = $wpdb->get_results( $wpdb->prepare( "SELECT reference, form_id, created_gmt, native_mail, handoff FROM %i WHERE handoff NOT IN ('unconfirmed','failed') ORDER BY created_gmt DESC, id DESC LIMIT 100", $wpdb->prefix . 'lantern_stoat_receipts' ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded, separately retained retry queue from the plugin-owned table.
	$retry_queue = $wpdb->get_results( $wpdb->prepare( "SELECT reference, form_id, created_gmt, native_mail, handoff FROM %i WHERE handoff IN ('unconfirmed','failed') ORDER BY created_gmt, id LIMIT 250", $wpdb->prefix . 'lantern_stoat_receipts' ) );
	wp_prime_option_caches( array( 'lantern_stoat_last_overflow', 'lantern_stoat_last_insert_failure' ) );
	$overflow_at = get_option( 'lantern_stoat_last_overflow', '' );
	$failure_at  = get_option( 'lantern_stoat_last_insert_failure', '' );
	$native_statuses = array(
		'accepted'   => __( 'Accepted by WordPress mail', 'lantern-stoat' ),
		'failed'     => __( 'Notification failed. Check the form recipient and mail settings.', 'lantern-stoat' ),
		'unobserved' => __( 'Outcome unobserved. Check the form notification and mail logs.', 'lantern-stoat' ),
	);
	$statuses = array(
		'local'       => __( 'On this site only', 'lantern-stoat' ),
		'unconfirmed' => __( 'Inbox sync unconfirmed', 'lantern-stoat' ),
		'synced'      => __( 'Received by pickup inbox', 'lantern-stoat' ),
		'overflow'    => __( 'Retry queue was full. Retry from this receipt while it remains available.', 'lantern-stoat' ),
		'failed'      => __( 'Inbox sync unconfirmed. Retry when connected.', 'lantern-stoat' ),
	);
	$ready = $subscription['service_ready'];
	$page  = admin_url( 'options-general.php?page=lantern-stoat' );
	$tabs  = array();
	if ( $ready ) {
		$tabs['inbox'] = __( 'Inbox', 'lantern-stoat' );
		$tabs['mcp']   = __( 'AI / MCP', 'lantern-stoat' );
	}
	$tabs['form']     = __( 'Form settings', 'lantern-stoat' );
	$tabs['billing']  = __( 'Billing', 'lantern-stoat' );
	$tabs['receipts'] = __( 'Receipts', 'lantern-stoat' );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Select a read-only view from the fixed list above.
	$view = isset( $_GET['lf_view'] ) ? sanitize_key( wp_unslash( $_GET['lf_view'] ) ) : '';
	if ( ! isset( $tabs[ $view ] ) ) {
		$view = $ready ? 'inbox' : 'form';
	}
	$selected = $config['form_id'] ? get_post( $config['form_id'] ) : null;
	$sharing  = $config['sync'] && $selected && 'wpforms' === $selected->post_type && 'publish' === $selected->post_status && function_exists( 'wpforms' );
	$warnings = array();
	if ( $retry_queue || $overflow_at ) {
		$warnings[] = __( 'Some requests may be missing from the inbox.', 'lantern-stoat' );
	}
	if ( in_array( 'failed', wp_list_pluck( array_merge( (array) $receipts, (array) $retry_queue ), 'native_mail' ), true ) ) {
		$warnings[] = __( 'WordPress reported a failed quote notification.', 'lantern-stoat' );
	}
	?>
	<div class="wrap lfg">
		<div class="lfg-bar">
			<div>
				<h1><?php esc_html_e( 'Lantern Stoat', 'lantern-stoat' ); ?></h1>
				<p><?php esc_html_e( 'Quote pickup for WPForms', 'lantern-stoat' ); ?></p>
			</div>
			<nav aria-label="<?php esc_attr_e( 'Lantern Stoat', 'lantern-stoat' ); ?>">
				<?php foreach ( $tabs as $key => $label ) : ?>
					<a href="<?php echo esc_url( add_query_arg( 'lf_view', $key, $page ) ); ?>" <?php if ( $key === $view ) : ?>aria-current="page"<?php endif; ?>><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
		</div>
		<hr class="wp-header-end" />
		<?php if ( $failure_at ) : ?>
			<div class="notice notice-error inline"><p>
				<?php
				/* translators: %s: most recent local receipt write failure in UTC. */
				printf( esc_html__( 'WordPress could not save a quote receipt at %s UTC. Check your WPForms notifications for missed requests and verify database permissions.', 'lantern-stoat' ), esc_html( $failure_at ) );
				?>
			</p></div>
		<?php endif; ?>
		<?php if ( 'receipts' !== $view && $warnings ) : ?>
			<p class="lfg-warning"><span class="dashicons dashicons-warning" aria-hidden="true"></span>
				<?php echo esc_html( implode( ' ', $warnings ) ); ?>
				<a href="<?php echo esc_url( add_query_arg( 'lf_view', 'receipts', $page ) ); ?>"><?php esc_html_e( 'Review receipts', 'lantern-stoat' ); ?></a>
			</p>
		<?php endif; ?>
		<?php if ( 'inbox' === $view ) : ?>
			<?php lantern_stoat_inbox( $sharing, $selected->post_title ?? '' ); ?>
		<?php elseif ( 'mcp' === $view && $ready ) : ?>
			<?php lantern_stoat_mcp_panel(); ?>
		<?php elseif ( 'form' === $view ) : ?>
			<div class="lfg-beacon">
				<div class="lfg-message">
					<h2><?php esc_html_e( 'Give every request a reference', 'lantern-stoat' ); ?></h2>
					<p><?php esc_html_e( 'Choose a quote form. Each new request gets a matching reference in your WPForms email and your local receipts.', 'lantern-stoat' ); ?></p>
				</div>
				<div class="lfg-window" aria-hidden="true"></div>
			</div>
			<section class="lfg-panel lfg-options">
				<h2><?php esc_html_e( 'Quote form', 'lantern-stoat' ); ?></h2>
				<form method="post" action="options.php">
					<?php settings_fields( 'lantern_stoat' ); ?>
					<label for="lantern-stoat-form"><?php esc_html_e( 'Form ID', 'lantern-stoat' ); ?></label>
					<input type="number" id="lantern-stoat-form" name="lantern_stoat_settings[form_id]" min="0" step="1" list="lantern-stoat-forms" value="<?php echo esc_attr( $config['form_id'] ); ?>" />
					<datalist id="lantern-stoat-forms">
						<?php foreach ( $forms as $form ) : ?>
							<option value="<?php echo esc_attr( $form->ID ); ?>"><?php echo esc_html( $form->post_title ); ?></option>
						<?php endforeach; ?>
					</datalist>
					<p class="description"><?php esc_html_e( 'Find the ID under WPForms → All Forms. Save it to record receipts on this site. Enter 0 to pause.', 'lantern-stoat' ); ?></p>
					<p><label><input type="checkbox" name="lantern_stoat_settings[sync]" value="1" <?php checked( (int) $config['sync'], 1 ); ?> />
						<?php esc_html_e( 'Share each request’s reference, form ID and email notification status with Purpose Built Automation for the paid team inbox.', 'lantern-stoat' ); ?>
					</label></p>
					<p class="lfg-privacy"><span class="dashicons dashicons-lock" aria-hidden="true"></span><?php esc_html_e( 'Contact details and quote text stay on your site and in your WPForms email.', 'lantern-stoat' ); ?></p>
					<?php submit_button(); ?>
				</form>
			</section>
		<?php endif; ?>
		<?php if ( 'billing' === $view || ( 'form' === $view && ! $ready ) ) : ?>
			<section class="lfg-panel lfg-options">
				<h2><?php esc_html_e( 'Site subscription', 'lantern-stoat' ); ?></h2>
				<p class="lfg-price"><strong><?php esc_html_e( 'US$99', 'lantern-stoat' ); ?></strong> <?php esc_html_e( 'per site, billed annually', 'lantern-stoat' ); ?></p>
				<p><?php esc_html_e( 'The team inbox tracks pickup deadlines for one form. There is no setup fee. Cancel in the billing portal to stop renewal. Access continues through the paid year.', 'lantern-stoat' ); ?></p>
				<?php
				$subscription_labels = array(
					'unlinked'    => __( 'This site has no linked subscription.', 'lantern-stoat' ),
					'pending'     => __( 'Checkout started. Waiting for payment confirmation.', 'lantern-stoat' ),
					'inactive'    => __( 'The linked subscription or checkout is inactive.', 'lantern-stoat' ),
					'unavailable' => __( 'The service could not verify this subscription for the current site address. Inbox access and new checkout are paused. Use Manage billing for the linked subscription.', 'lantern-stoat' ),
					'paid'        => $subscription['service_ready']
						? __( 'Subscription active. Your pickup inbox is ready.', 'lantern-stoat' )
						: __( 'Payment confirmed. Your pickup inbox is awaiting provisioning.', 'lantern-stoat' ),
				);
				?>
				<p><strong><?php echo esc_html( $subscription_labels[ $subscription['state'] ] ); ?></strong></p>
				<?php if ( $config['sync'] && in_array( $subscription['state'], array( 'unlinked', 'inactive', 'pending' ), true ) ) : ?>
					<p><?php esc_html_e( 'Checkout sends this site’s URL and a private installation identifier to Purpose Built Automation. Stripe displays the plan, recurring price and terms before you pay. After checkout, return to Settings → Lantern Stoat and select Check subscription.', 'lantern-stoat' ); ?></p>
					<p><a href="<?php echo esc_url( admin_url( 'options-general.php?page=lantern-stoat' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Keep these settings open in a new tab', 'lantern-stoat' ); ?></a></p>
					<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
						<input type="hidden" name="action" value="lantern_stoat_checkout" />
						<?php wp_nonce_field( 'lantern_stoat_checkout' ); ?>
						<?php submit_button( __( 'Continue to Stripe Checkout', 'lantern-stoat' ), 'primary', 'submit', false ); ?>
					</form>
				<?php endif; ?>
				<?php if ( 'unlinked' !== $subscription['state'] ) : ?>
					<p><a class="button" href="<?php echo esc_url( admin_url( 'options-general.php?page=lantern-stoat' ) ); ?>"><?php esc_html_e( 'Check subscription', 'lantern-stoat' ); ?></a></p>
				<?php endif; ?>
				<?php if ( in_array( $subscription['state'], array( 'paid', 'inactive', 'unavailable' ), true ) ) : ?>
					<?php lantern_stoat_action_button( 'portal', __( 'Manage billing or cancel', 'lantern-stoat' ) ); ?>
				<?php endif; ?>
				<?php if ( 'unlinked' !== $subscription['state'] ) : ?>
					<details><summary><?php esc_html_e( 'Reinstall or unlink this site', 'lantern-stoat' ); ?></summary>
						<p><?php esc_html_e( 'Uninstall removes current receipts and settings. A linked site keeps its subscription link and any older migration backup. Use Manage billing to stop renewal before unlinking. Unlinking stops sharing here. It does not cancel billing or revoke existing AI connections. Revoke those in your AI client.', 'lantern-stoat' ); ?></p>
						<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
							<input type="hidden" name="action" value="lantern_stoat_unlink" />
							<?php wp_nonce_field( 'lantern_stoat_unlink' ); ?>
							<label><input type="checkbox" name="confirm_unlink" value="yes" required /> <?php esc_html_e( 'Permanently forget this subscription link on this site.', 'lantern-stoat' ); ?></label>
							<?php submit_button( __( 'Unlink permanently', 'lantern-stoat' ), 'secondary', 'submit', false ); ?>
						</form>
					</details>
				<?php endif; ?>
			</section>
		<?php endif; ?>
		<?php if ( 'receipts' === $view ) : ?>
			<section class="lfg-panel lfg-receipts">
				<?php if ( $overflow_at ) : ?>
					<div class="notice notice-warning inline"><p>
						<?php
						/* translators: %s: most recent queue overflow timestamp in UTC. */
						printf( esc_html__( 'The 250-request retry queue reached capacity at %s UTC. Newer unsynced requests moved into the recent receipt history, which rotates after 100 entries. Check your ordinary WPForms notifications for displaced requests.', 'lantern-stoat' ), esc_html( $overflow_at ) );
						?>
					</p></div>
				<?php endif; ?>
				<?php foreach ( array( 'retry' => $retry_queue, 'recent' => $receipts ) as $section => $rows ) : ?>
					<?php if ( 'retry' === $section ) : ?>
						<h2><?php esc_html_e( 'Requests awaiting inbox sync', 'lantern-stoat' ); ?></h2>
						<p><?php esc_html_e( 'Up to 250 unresolved requests are retained separately. To retry, connect the subscription and enable sharing for the same form. A retry uses the original reference. The pickup clock starts when the hosted inbox first receives it. The table shows when WordPress received the form.', 'lantern-stoat' ); ?></p>
					<?php else : ?>
						<h2><?php esc_html_e( 'Recent quote receipts', 'lantern-stoat' ); ?></h2>
						<p><?php esc_html_e( 'The latest 100 other receipts appear here. Mail acceptance alone does not confirm delivery or pickup.', 'lantern-stoat' ); ?></p>
					<?php endif; ?>
					<?php if ( empty( $rows ) ) : ?>
						<p><?php echo 'retry' === $section ? esc_html__( 'No requests awaiting sync.', 'lantern-stoat' ) : esc_html__( 'No recent receipts.', 'lantern-stoat' ); ?></p>
						<?php continue; ?>
					<?php endif; ?>
					<div class="lfg-scroll" tabindex="0"><table class="widefat">
						<thead><tr>
							<th scope="col"><?php esc_html_e( 'Received (UTC)', 'lantern-stoat' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Reference', 'lantern-stoat' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Form ID', 'lantern-stoat' ); ?></th>
							<th scope="col"><?php esc_html_e( 'WPForms notification', 'lantern-stoat' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Pickup inbox sync', 'lantern-stoat' ); ?></th>
						</tr></thead>
						<tbody>
						<?php foreach ( $rows as $receipt ) : ?>
							<tr>
								<td><?php echo esc_html( $receipt->created_gmt ); ?></td>
								<td>
									<code id="lfg-ref-<?php echo esc_attr( $receipt->reference ); ?>"><?php echo esc_html( 'LF-' . $receipt->reference ); ?></code>
									<?php lantern_stoat_email_links( $receipt->reference ); ?>
								</td>
								<td><?php echo esc_html( $receipt->form_id ); ?></td>
								<td><?php echo esc_html( $native_statuses[ $receipt->native_mail ] ?? $native_statuses['unobserved'] ); ?></td>
								<td><?php echo esc_html( $statuses[ $receipt->handoff ] ?? $statuses['unconfirmed'] ); ?>
									<?php if ( $config['sync'] && $subscription['service_ready'] && (int) $config['form_id'] === (int) $receipt->form_id && in_array( $receipt->handoff, array( 'failed', 'unconfirmed', 'overflow' ), true ) ) : ?>
										<?php lantern_stoat_action_button( 'retry', __( 'Retry inbox sync', 'lantern-stoat' ), $receipt->reference ); ?>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table></div>
				<?php endforeach; ?>
				<p class="lfg-feedback" role="status" data-ok="<?php esc_attr_e( 'Reference copied', 'lantern-stoat' ); ?>" data-outlook="<?php esc_attr_e( 'Reference copied — paste into Outlook search', 'lantern-stoat' ); ?>" data-fail="<?php esc_attr_e( 'Select the reference and copy it manually.', 'lantern-stoat' ); ?>"></p>
			</section>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * Render zero-PII 1-click email lookup links for an opaque UUIDv4 quote reference.
 *
 * Gmail supports direct `#search/` deep links; Outlook Web does not support a
 * public search query parameter, so Outlook links copy the reference via JS
 * before opening Outlook Web in a new tab.
 *
 * @param string $reference Opaque UUIDv4 quote reference (without LF- prefix).
 */
function lantern_stoat_email_links( $reference ) {
	if ( ! is_string( $reference ) || ! wp_is_uuid( $reference, 4 ) ) {
		return;
	}
	$ref_code  = 'LF-' . $reference;
	$gmail_url = 'https://mail.google.com/mail/#search/' . rawurlencode( $ref_code );
	?>
	<span class="lfg-mail-links">
		<a class="lfg-mail-link" href="<?php echo esc_url( $gmail_url ); ?>" target="_blank" rel="noopener noreferrer" aria-label="<?php /* translators: %s: opaque quote reference. */ echo esc_attr( sprintf( __( 'Search %s in Gmail', 'lantern-stoat' ), $ref_code ) ); ?>"><?php esc_html_e( 'Gmail', 'lantern-stoat' ); ?></a>
		<a class="lfg-mail-link lfg-outlook-link" href="<?php echo esc_url( 'https://outlook.office.com/mail/' ); ?>" target="_blank" rel="noopener noreferrer" data-lfg-ref="<?php echo esc_attr( $ref_code ); ?>" aria-label="<?php /* translators: %s: opaque quote reference. */ echo esc_attr( sprintf( __( 'Copy %s and open Outlook', 'lantern-stoat' ), $ref_code ) ); ?>"><?php esc_html_e( 'Outlook', 'lantern-stoat' ); ?></a>
	</span>
	<?php
}

/**
 * Render a nonce bound to this action and opaque quote reference.
 *
 * @param string $action Plugin-owned action.
 * @param string $label Button label.
 * @param string $reference Optional quote UUID.
 */
function lantern_stoat_action_button( $action, $label, $reference = '' ) {
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="<?php echo esc_attr( 'lantern_stoat_' . $action ); ?>" />
		<?php if ( $reference ) : ?>
			<input type="hidden" name="reference" value="<?php echo esc_attr( $reference ); ?>" />
		<?php endif; ?>
		<?php wp_nonce_field( 'lantern_stoat_' . $action . $reference ); ?>
		<button type="submit" class="button" <?php if ( $reference ) : ?>aria-describedby="lfg-ref-<?php echo esc_attr( $reference ); ?>"<?php endif; ?>><?php echo esc_html( $label ); ?></button>
	</form>
	<?php
}

/**
 * Format a service timestamp in the site's timezone.
 *
 * @param string $date ISO timestamp.
 * @return string
 */
function lantern_stoat_local_time( $date ) {
	$time = is_string( $date ) && '' !== $date ? strtotime( $date ) : false;
	return false === $time ? '—' : wp_date( 'M j, g:i a', $time );
}

/**
 * Show the service's current page. A pickup records responsibility only.
 *
 * @param bool   $sharing Whether this form can share receipts.
 * @param string $form_name Published form title.
 */
function lantern_stoat_inbox( $sharing, $form_name ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, bounded list pagination.
	$offset = isset( $_GET['lf_inbox_offset'] ) ? min( 1000000, absint( $_GET['lf_inbox_offset'] ) ) : 0;
	$reply  = lantern_stoat_site_request( 'list', array( 'offset' => $offset ) );
	$page   = admin_url( 'options-general.php?page=lantern-stoat' );
	$labels = array(
		'overdue'   => __( 'Overdue', 'lantern-stoat' ),
		'waiting'   => __( 'Waiting', 'lantern-stoat' ),
		'picked_up' => __( 'Picked up', 'lantern-stoat' ),
	);
	$icons  = array( 'overdue' => 'warning', 'waiting' => 'clock', 'picked_up' => 'yes-alt' );
	$groups = array_fill_keys( array_keys( $labels ), array() );
	$valid  = is_array( $reply['items'] ?? null );
	$more   = true === ( $reply['has_more'] ?? false );
	foreach ( $valid ? $reply['items'] : array() as $item ) {
		if ( ! is_array( $item ) || ! is_string( $item['reference'] ?? null ) || ! wp_is_uuid( $item['reference'], 4 )
			|| ! is_string( $item['status'] ?? null ) || ! isset( $groups[ $item['status'] ] ) ) {
			$valid = false;
			break;
		}
		$groups[ $item['status'] ][] = $item;
	}
	$counts = array_map( 'count', $groups );
	$open   = $counts['overdue'] + $counts['waiting'];
	$total  = array_sum( $counts );
	if ( ! $valid ) {
		$title = __( 'Inbox unavailable', 'lantern-stoat' );
		$hint  = __( 'Refresh to try again. Check Receipts for requests saved on this site.', 'lantern-stoat' );
	} elseif ( $open ) {
		/* translators: %s: number of unclaimed requests. */
		$title = sprintf( _n( '%s quote needs an owner', '%s quotes need an owner', $open, 'lantern-stoat' ), number_format_i18n( $open ) );
		if ( $counts['overdue'] ) {
			/* translators: %s: number of overdue requests on this page. */
			$hint = sprintf( _n( '%s request is overdue. Copy its reference to find the email.', '%s requests are overdue. Copy a reference to find the email.', $counts['overdue'], 'lantern-stoat' ), number_format_i18n( $counts['overdue'] ) );
		} else {
			$hint = __( 'Pick up a request before its deadline to take responsibility for follow-up.', 'lantern-stoat' );
		}
	} elseif ( $total ) {
		$title = __( 'All caught up on this page', 'lantern-stoat' );
		$hint  = __( 'Every quote shown here has an owner. Follow up with each customer by email.', 'lantern-stoat' );
	} else {
		$title = $offset ? __( 'No quotes on this page', 'lantern-stoat' ) : __( 'No quotes in this inbox', 'lantern-stoat' );
		$hint  = $sharing ? __( 'Send a test request through your form, then refresh the inbox.', 'lantern-stoat' ) : __( 'Enable sharing in Form settings to see new requests here.', 'lantern-stoat' );
	}
	?>
	<div class="lfg-beacon">
		<div class="lfg-message">
			<div class="lfg-source">
				<?php if ( $sharing ) : ?>
					<span class="lfg-dot"></span>
					<?php
					/* translators: %s: published WPForms form name. */
					printf( esc_html__( 'Monitoring %s', 'lantern-stoat' ), esc_html( $form_name ) );
					?>
				<?php else : ?>
					<a href="<?php echo esc_url( add_query_arg( 'lf_view', 'form', $page ) ); ?>"><?php esc_html_e( 'Sharing paused. Check form settings', 'lantern-stoat' ); ?></a>
				<?php endif; ?>
				<?php if ( $more || $offset ) : ?>
					<span><?php esc_html_e( 'Showing this page only', 'lantern-stoat' ); ?></span>
				<?php endif; ?>
			</div>
			<h2><?php echo esc_html( $title ); ?></h2>
			<p><?php echo esc_html( $hint ); ?></p>
		</div>
		<div class="lfg-window<?php if ( $valid && $counts['overdue'] ) : ?> lfg-lit<?php endif; ?>" aria-hidden="true"></div>
	</div>
	<section class="lfg-panel lfg-inbox">
		<div class="lfg-heading">
			<h2><?php esc_html_e( 'Team pickup inbox', 'lantern-stoat' ); ?></h2>
			<a class="lfg-refresh" href="<?php echo esc_url( add_query_arg( 'lf_inbox_offset', $offset, $page ) ); ?>"><span class="dashicons dashicons-update" aria-hidden="true"></span><?php esc_html_e( 'Refresh', 'lantern-stoat' ); ?></a>
		</div>
		<p><?php esc_html_e( 'Status updates when you open or refresh this page. There are no background updates.', 'lantern-stoat' ); ?></p>
		<?php if ( $offset ) : ?>
			<p><a href="<?php echo esc_url( add_query_arg( 'lf_inbox_offset', max( 0, $offset - 100 ), $page ) ); ?>"><?php esc_html_e( 'Previous inbox page', 'lantern-stoat' ); ?></a></p>
		<?php endif; ?>
		<?php if ( $valid && $total ) : ?>
			<div class="lfg-filters" hidden>
				<?php foreach ( array( 'all' => __( 'All', 'lantern-stoat' ) ) + $labels as $key => $name ) : ?>
					<button type="button" data-filter="<?php echo esc_attr( $key ); ?>" aria-pressed="<?php echo 'all' === $key ? 'true' : 'false'; ?>"><?php echo esc_html( $name ); ?> <span><?php echo esc_html( $counts[ $key ] ?? $total ); ?></span></button>
				<?php endforeach; ?>
			</div>
			<p class="lfg-none" role="status" hidden><?php esc_html_e( 'No matching requests on this page.', 'lantern-stoat' ); ?></p>
			<table class="lfg-quotes">
				<thead><tr>
					<th scope="col"><?php esc_html_e( 'Quote reference', 'lantern-stoat' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'lantern-stoat' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Wait time', 'lantern-stoat' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Pickup', 'lantern-stoat' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( array_merge( ...array_values( $groups ) ) as $item ) : ?>
					<?php
					$status  = $item['status'];
					$minutes = absint( $item['minutes_waiting'] ?? 0 );
					$done    = 'picked_up' === $status;
					?>
					<tr data-status="<?php echo esc_attr( $status ); ?>">
						<td>
							<div class="lfg-reference">
								<details>
									<summary id="lfg-ref-<?php echo esc_attr( $item['reference'] ); ?>"><?php echo esc_html( 'LF-' . substr( $item['reference'], 0, 8 ) ); ?></summary>
									<code><?php echo esc_html( 'LF-' . $item['reference'] ); ?></code>
								</details>
								<button type="button" hidden class="lfg-copy" aria-describedby="lfg-ref-<?php echo esc_attr( $item['reference'] ); ?>" aria-label="<?php esc_attr_e( 'Copy full reference', 'lantern-stoat' ); ?>" title="<?php esc_attr_e( 'Copy full reference', 'lantern-stoat' ); ?>"><span class="dashicons dashicons-admin-page" aria-hidden="true"></span></button>
								<?php lantern_stoat_email_links( $item['reference'] ); ?>
							</div>
							<small><?php
								/* translators: 1: form number, 2: local receipt date and time. */
								printf( esc_html__( 'Form %1$d · Synced %2$s', 'lantern-stoat' ), absint( $item['form_id'] ?? 0 ), esc_html( lantern_stoat_local_time( $item['received_at'] ?? '' ) ) );
							?></small>
						</td>
						<td><span class="lfg-tag"><span class="dashicons dashicons-<?php echo esc_attr( $icons[ $status ] ); ?>" aria-hidden="true"></span><?php echo esc_html( $labels[ $status ] ); ?></span></td>
						<td>
							<span class="lfg-mobile-label"><?php esc_html_e( 'Wait time', 'lantern-stoat' ); ?> </span><strong><?php
								/* translators: %s: elapsed minutes before pickup or current wait. */
								printf( esc_html__( '%s min', 'lantern-stoat' ), esc_html( number_format_i18n( $minutes ) ) );
							?></strong>
							<?php if ( ! $done ) : ?>
								<small><?php
									/* translators: %s: pickup deadline in the site's timezone. */
									printf( esc_html__( 'Due %s', 'lantern-stoat' ), esc_html( lantern_stoat_local_time( $item['due_at'] ?? '' ) ) );
								?></small>
							<?php endif; ?>
						</td>
						<td>
							<?php if ( $done ) : ?>
								<?php echo esc_html( lantern_stoat_local_time( $item['acknowledged_at'] ?? '' ) ); ?>
							<?php else : ?>
								<?php lantern_stoat_action_button( 'pickup', __( 'Mark picked up', 'lantern-stoat' ), $item['reference'] ); ?>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<p class="lfg-tip"><?php esc_html_e( 'Find the reference in your WPForms email. Pickup records that someone will follow up. You still need to reply to the customer.', 'lantern-stoat' ); ?></p>
			<?php if ( $more && $offset + $total <= 1000000 ) : ?>
				<p><a href="<?php echo esc_url( add_query_arg( 'lf_inbox_offset', $offset + $total, $page ) ); ?>"><?php esc_html_e( 'Next inbox page', 'lantern-stoat' ); ?></a></p>
			<?php endif; ?>
		<?php elseif ( $valid && ! $offset ) : ?>
			<p><?php esc_html_e( 'New requests will appear here with their pickup deadlines.', 'lantern-stoat' ); ?></p>
		<?php endif; ?>
		<p class="lfg-feedback" role="status" data-ok="<?php esc_attr_e( 'Reference copied', 'lantern-stoat' ); ?>" data-outlook="<?php esc_attr_e( 'Reference copied — paste into Outlook search', 'lantern-stoat' ); ?>" data-fail="<?php esc_attr_e( 'Select the reference and copy it manually.', 'lantern-stoat' ); ?>"></p>
	</section>
	<?php
}

/**
 * Match entire URLs so credentials, alternate ports, paths, queries and
 * fragments cannot change the destination. Keep test pairings on the test origin.
 *
 * @param mixed $url Server URL returned with the pairing code.
 * @return bool
 */
function lantern_stoat_mcp_url_allowed( $url ) {
	$base = lantern_stoat_service_base();
	if ( LANTERN_STOAT_CHECKOUT_ORIGIN === $base ) {
		return 'https://mcp.purposebuiltautomation.com/mcp' === $url || $base . '/mcp' === $url;
	}
	return '' !== $base && $base . '/mcp' === $url
		&& ( 'https' === wp_parse_url( $base, PHP_URL_SCHEME )
			|| in_array( wp_parse_url( $base, PHP_URL_HOST ), LANTERN_STOAT_LOOPBACK_HOSTS, true ) );
}

/**
 * Render the AI / MCP connector pairing panel for paid installations.
 * Pairing codes are short-lived (10 minutes) and never stored in wp_options.
 */
function lantern_stoat_mcp_panel() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$pairing = array();
	$failed  = false;
	$method  = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
	if ( 'POST' === $method && isset( $_POST['lantern_stoat_mcp_pair_nonce'] ) ) {
		check_admin_referer( 'lantern_stoat_mcp_pair', 'lantern_stoat_mcp_pair_nonce' );
		$reply = lantern_stoat_site_request(
			'mcp-pair',
			array(
				'site_admin' => hash_hmac( 'sha256', (string) get_current_user_id(), lantern_stoat_site_key() ),
			)
		);
		if ( true === ( $reply['ok'] ?? false )
			&& lantern_stoat_mcp_url_allowed( $reply['mcp_url'] ?? null )
			&& is_string( $reply['pairing_code'] ?? null ) && '' !== $reply['pairing_code'] ) {
			$pairing = $reply;
		} else {
			$failed = true;
		}
	}
	?>
	<section class="lfg-panel lfg-options">
		<h2><?php esc_html_e( 'Connect ChatGPT, Claude, or Gemini (MCP)', 'lantern-stoat' ); ?></h2>
		<p><?php esc_html_e( 'Check overdue quotes and record pickup from your AI client. Open or refresh the WordPress inbox to see the latest status.', 'lantern-stoat' ); ?></p>
		<p class="lfg-privacy"><span class="dashicons dashicons-lock" aria-hidden="true"></span><?php esc_html_e( 'Generating a code sends your site connection and an opaque, site-specific administrator identifier to Purpose Built Automation. Visitor names, contact details and quote text stay out of the connector.', 'lantern-stoat' ); ?></p>
		<p><?php esc_html_e( 'Revoke the connector in your AI client to disconnect it now. Canceling auto-renewal in Stripe keeps access active through the end of the paid period.', 'lantern-stoat' ); ?></p>
		<?php if ( $failed ) : ?>
			<div class="notice notice-error inline"><p><?php esc_html_e( 'Could not verify the pairing response. Check your subscription and service configuration before trying again.', 'lantern-stoat' ); ?></p></div>
		<?php endif; ?>
		<?php if ( ! empty( $pairing['pairing_code'] ) ) : ?>
			<div class="notice notice-success inline">
				<p><strong><?php esc_html_e( 'MCP Server URL:', 'lantern-stoat' ); ?></strong> <code><?php echo esc_html( $pairing['mcp_url'] ); ?></code></p>
				<p><strong><?php esc_html_e( 'One-time pairing code (expires in 10 minutes, not saved in WordPress):', 'lantern-stoat' ); ?></strong></p>
				<p><input type="text" readonly class="large-text code" value="<?php echo esc_attr( $pairing['pairing_code'] ); ?>" aria-label="<?php esc_attr_e( 'One-time AI pairing code', 'lantern-stoat' ); ?>" /></p>
				<ol>
					<li><?php esc_html_e( 'Open ChatGPT, Claude, or Gemini and add a custom remote MCP connector using the MCP Server URL above.', 'lantern-stoat' ); ?></li>
					<li><?php esc_html_e( 'When the Lantern Stoat OAuth sign-in screen opens, paste this pairing code and click Approve & Connect Site.', 'lantern-stoat' ); ?></li>
					<li><?php esc_html_e( 'Ask your assistant: "Check my Lantern Stoat inbox status" or "List overdue quotes".', 'lantern-stoat' ); ?></li>
				</ol>
			</div>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( add_query_arg( 'lf_view', 'mcp', admin_url( 'options-general.php?page=lantern-stoat' ) ) ); ?>">
			<?php wp_nonce_field( 'lantern_stoat_mcp_pair', 'lantern_stoat_mcp_pair_nonce' ); ?>
			<?php submit_button( __( 'Generate 10-minute AI pairing code', 'lantern-stoat' ), 'primary', 'submit', false ); ?>
		</form>
	</section>
	<?php
}

/**
 * Apply one authorized action. Public REST or AJAX endpoints are unnecessary.
 */
function lantern_stoat_admin_action() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Administrator access is required.', 'lantern-stoat' ), '', array( 'response' => 403 ) );
	}
	$action = substr( current_action(), strlen( 'admin_post_lantern_stoat_' ) );
	// Read only the UUID required to verify the action-specific nonce below.
	$reference = isset( $_POST['reference'] ) ? sanitize_text_field( wp_unslash( $_POST['reference'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
	check_admin_referer( 'lantern_stoat_' . $action . $reference );
	if ( 'portal' === $action ) {
		$reply = lantern_stoat_site_request( 'portal' );
		lantern_stoat_stripe_redirect( $reply['portal_url'] ?? '', 'billing.stripe.com' );
	}
	if ( 'unlink' === $action ) {
		if ( 'yes' !== ( isset( $_POST['confirm_unlink'] ) ? sanitize_text_field( wp_unslash( $_POST['confirm_unlink'] ) ) : '' ) ) {
			wp_die( esc_html__( 'Confirm permanent unlinking before continuing.', 'lantern-stoat' ) );
		}
		// Retire the migrated copy too. A different legacy subscription may still be billable.
		$session = get_option( 'lantern_stoat_session' );
		if ( $session && $session === get_option( 'leadflow_guard_session' ) ) {
			delete_option( 'leadflow_guard_session' );
			delete_option( 'leadflow_guard_billing_site' );
			delete_option( 'leadflow_guard_site_key' );
		}
		delete_option( 'lantern_stoat_session' );
		delete_option( 'lantern_stoat_billing_site' );
		delete_option( 'lantern_stoat_site_key' );
		$config         = lantern_stoat_settings();
		$config['sync'] = 0;
		update_option( 'lantern_stoat_settings', $config );
	} else {
		if ( ! wp_is_uuid( $reference, 4 ) ) {
			wp_die( esc_html__( 'Invalid quote reference.', 'lantern-stoat' ) );
		}
		$ok = false;
		if ( 'pickup' === $action ) {
			$reply = lantern_stoat_site_request(
				'pickup',
				array(
					'reference'  => $reference,
					'site_admin' => hash_hmac( 'sha256', (string) get_current_user_id(), lantern_stoat_site_key() ),
				)
			);
			$ok = true === ( $reply['ok'] ?? false ) && $reference === ( $reply['reference'] ?? '' );
		} elseif ( 'retry' === $action ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Retry the immutable local receipt from the plugin's own table.
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT form_id,native_mail,handoff FROM %i WHERE reference = %s', $wpdb->prefix . 'lantern_stoat_receipts', $reference ) );
			if ( $row && in_array( $row->handoff, array( 'failed', 'unconfirmed', 'overflow' ), true ) ) {
				$ok = lantern_stoat_sync_receipt( $reference, (int) $row->form_id, $row->native_mail );
			}
		}
		if ( ! $ok ) {
			wp_die( esc_html__( 'The service did not confirm this action. Return to the inbox and refresh before retrying.', 'lantern-stoat' ) );
		}
	}
	wp_safe_redirect( admin_url( 'options-general.php?page=lantern-stoat' ) );
	exit;
}
add_action( 'admin_post_lantern_stoat_retry', 'lantern_stoat_admin_action' );
add_action( 'admin_post_lantern_stoat_pickup', 'lantern_stoat_admin_action' );
add_action( 'admin_post_lantern_stoat_portal', 'lantern_stoat_admin_action' );
add_action( 'admin_post_lantern_stoat_unlink', 'lantern_stoat_admin_action' );
