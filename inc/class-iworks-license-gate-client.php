<?php
/**
 * Client library for the iWorks License Gate server.
 *
 * A drop-in, single-class client for the iWorks License Gate server.
 * Embed it in any iWorks product to let the user save a license key,
 * check for available updates and receive license-gated updates from
 * the license server.
 *
 * Usage:
 *
 *     iworks_license_gate_client::get_instance( array(
 *         'slug'       => 'omnibus',
 *         'version'    => '1.2.3',
 *         'update_url' => 'https://premium.iworks.pl',
 *     ) );
 *
 * @package iworks_license_gate_client
 * @version 0.1.0
 */

/**
 * Bail if called directly.
 */if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The iWorks License Gate client.
 */
class iworks_license_gate_client {

	/**
	 * The single instance per product slug.
	 *
	 * @var array<string, iworks_license_gate_client>
	 */
	private static $instances = array();

	/**
	 * Whether the shared admin UI (settings page) was registered.
	 *
	 * @var bool
	 */
	private static $menu_registered = false;

	/**
	 * Product slug on the license server.
	 *
	 * @var string
	 */
	private $slug;

	/**
	 * Installed product version.
	 *
	 * @var string
	 */
	private $version;

	/**
	 * License server base URL.
	 *
	 * @var string
	 */
	private $update_url;

	/**
	 * API version segment used in server URLs.
	 *
	 * @var string
	 */
	private $api_version = 'v1';

	/**
	 * Prefix of the single option storing all client data.
	 *
	 * @var string
	 */
	private const OPTION_PREFIX = 'iwl_';

	/**
	 * Option name used to store all client data (key, license and
	 * update information) as one array.
	 *
	 * @var string
	 */
	private $option_name;

	/**
	 * All stored client data: key, license status, update data.
	 *
	 * @var array|null
	 */
	private $data;

	/**
	 * Get (or create) the client instance for a product.
	 *
	 * @since 0.1.0
	 *
	 * @param array $args {
	 *     Client configuration.
	 *
	 *     @type string $slug       Required. Product slug on the license server.
	 *     @type string $version    Required. Installed version.
	 *     @type string $update_url Required. License server base URL.
	 * }
	 * @return self
	 */
	public static function get_instance( array $args ): self {
		$slug = isset( $args['slug'] ) ? sanitize_key( $args['slug'] ) : '';
		if ( '' === $slug || ! isset( self::$instances[ $slug ] ) ) {
			self::$instances[ $slug ] = new self( $args );
		}
		return self::$instances[ $slug ];
	}

	/**
	 * Constructor. Use get_instance() instead.
	 *
	 * @param array $args Client configuration (see get_instance()).
	 */
	private function __construct( array $args ) {
		$this->slug        = sanitize_key( $args['slug'] ?? '' );
		$this->version     = sanitize_text_field( (string) ( $args['version'] ?? '' ) );
		$this->update_url  = untrailingslashit( esc_url_raw( (string) ( $args['update_url'] ?? '' ) ) );
		$this->option_name = self::OPTION_PREFIX . $this->slug;
		if ( '' === $this->slug || '' === $this->update_url ) {
			return;
		}
		add_action( 'init', array( $this, 'action_init' ) );
	}

	/**
	 * Init hooks.
	 *
	 * @since 0.1.0
	 * @return void
	 */
	public function action_init(): void {
		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'filter_update_plugins' ) );
		add_filter( 'plugins_api', array( $this, 'filter_plugins_api' ), 10, 3 );
		$this->schedule_weekly_check();
		add_action( $this->cron_hook(), array( $this, 'run_scheduled_check' ) );
		if ( is_admin() ) {
			add_action( 'admin_menu', array( $this, 'action_admin_menu' ) );
			add_action( 'admin_notices', array( $this, 'action_admin_notices' ) );
			add_action( 'admin_post_iworks_license_gate_save_key', array( $this, 'handle_save_key' ) );
			add_action( 'wp_ajax_iworks_license_gate_reveal_key', array( $this, 'ajax_reveal_key' ) );
			add_action( 'wp_ajax_iworks_license_gate_check_license', array( $this, 'ajax_check_license' ) );
			// First check right away when a key is saved but never verified.
			if ( '' !== $this->get_license_key() && null === $this->get_license_status() ) {
				$this->check_license();
			}
		}
	}

	/**
	 * Weekly cron hook name for this product.
	 *
	 * @since 0.1.0
	 * @return string
	 */
	private function cron_hook(): string {
		return 'iworks_license_gate_client_check_' . $this->slug;
	}

	/**
	 * Schedule the weekly license check.
	 *
	 * @since 0.1.0
	 * @return void
	 */
	private function schedule_weekly_check(): void {
		$hook = $this->cron_hook();
		if ( ! wp_next_scheduled( $hook ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'weekly', $hook );
		}
	}

	/**
	 * Cron callback: re-check the license once a week.
	 *
	 * Skips silently when no key is saved; a network failure keeps the
	 * last known status.
	 *
	 * @since 0.1.0
	 * @return void
	 */
	public function run_scheduled_check(): void {
		if ( '' === $this->get_license_key() ) {
			return;
		}
		$this->check_license();
	}

	/**
	 * Register the "iWorks Licenses" settings screen.
	 *
	 * @since 0.1.0
	 * @return void
	 */
	public function action_admin_menu(): void {
		if ( self::$menu_registered ) {
			return;
		}
		self::$menu_registered = true;
		add_options_page(
			__( 'iWorks Licenses', 'iworks-license-gate-client' ),
			__( 'iWorks Licenses', 'iworks-license-gate-client' ),
			'manage_options',
			'iworks-licenses',
			array( $this, 'render_page' )
		);
	}

	/**
	 * Collect license rows from all iWorks pro plugins.
	 *
	 * The page and notice content is provided by the host plugins
	 * through the "iworks/license-gate/licenses" filter. Each row:
	 *
	 *     array(
	 *         'name'         => (string) Plugin name,
	 *         'slug'         => (string) Product slug,
	 *         'version'      => (string) Installed version,
	 *         'key'          => (string) Saved license key ('' = missing),
	 *         'valid'        => (bool|null) null = not validated yet,
	 *         'settings_url' => (string) Optional custom key-entry URL,
	 *     )
	 *
	 * @since 0.1.0
	 * @return array<int, array>
	 */
	private function get_rows(): array {
		$rows = apply_filters( 'iworks/license-gate/licenses', array() );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Render the "iWorks Licenses" settings screen.
	 *
	 * @since 0.1.0
	 * @return void
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$rows  = $this->get_rows();
		$edit  = isset( $_GET['edit'] ) ? sanitize_key( wp_unslash( $_GET['edit'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$saved = isset( $_GET['saved'] ) ? sanitize_key( wp_unslash( $_GET['saved'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'iWorks Licenses', 'iworks-license-gate-client' ); ?> <button type="button" class="button" id="iwlg-check-all"><?php echo esc_html( _n( 'Check license', 'Check licenses', count( $rows ), 'iworks-license-gate-client' ) ); ?></button></h1>
			<?php if ( '1' === $saved ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'License key saved.', 'iworks-license-gate-client' ); ?></p></div>
			<?php endif; ?>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Plugin', 'iworks-license-gate-client' ); ?></th>
						<th><?php esc_html_e( 'Version', 'iworks-license-gate-client' ); ?></th>
						<th><?php esc_html_e( 'Available version', 'iworks-license-gate-client' ); ?></th>
						<th><?php esc_html_e( 'License key', 'iworks-license-gate-client' ); ?></th>
						<th><?php esc_html_e( 'Valid till', 'iworks-license-gate-client' ); ?></th>
						<th><?php esc_html_e( 'Action', 'iworks-license-gate-client' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php if ( empty( $rows ) ) : ?>
					<tr><td colspan="6"><?php esc_html_e( 'No iWorks pro plugins registered.', 'iworks-license-gate-client' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $rows as $row ) : ?>
					<?php
					$slug = isset( $row['slug'] ) ? sanitize_key( $row['slug'] ) : '';
					$name = isset( $row['name'] ) && '' !== $row['name'] ? $row['name'] : $slug;
					$key  = isset( $row['key'] ) ? (string) $row['key'] : '';
					$update_data = $this->get_update_data();
					$available   = is_array( $update_data ) ? (string) ( $update_data['data']['version'] ?? '' ) : '';
					?>
					<tr id="<?php echo esc_attr( $slug ); ?>">
						<td><strong><?php echo esc_html( $name ); ?></strong></td>
						<td><?php echo esc_html( $row['version'] ?? '' ); ?></td>
						<td class="iwlg-available-version" data-slug="<?php echo esc_attr( $slug ); ?>"><?php echo esc_html( '' !== $available ? $available : '—' ); ?></td>
						<td>
							<?php if ( '' === $key ) : ?>
								<span style="color:#b32d2e;"><?php esc_html_e( 'No license key yet — enter it to unlock updates and support.', 'iworks-license-gate-client' ); ?></span>
							<?php elseif ( false === ( $row['valid'] ?? null ) ) : ?>
								<span style="color:#b32d2e;"><?php esc_html_e( 'This license key doesn’t seem to be valid. Please double-check it.', 'iworks-license-gate-client' ); ?></span>
							<?php else : ?>
								<span class="iwlg-key-row">
									<?php
									$status    = $this->get_license_status();
									$valid     = $status['result']['valid'] ?? '';
									$key_class = ( 'yes' === $valid ) ? ' iwl-valid' : ( ( 'no' === $valid ) ? ' iwl-invalid' : '' );
									?>
									<code class="iwlg-key-value<?php echo esc_attr( $key_class ); ?>"><?php echo esc_html( $this->mask_key( $key ) ); ?></code>
									<button type="button" class="button-link iwlg-reveal-key"
										data-slug="<?php echo esc_attr( $slug ); ?>"
										data-nonce="<?php echo esc_attr( wp_create_nonce( 'iworks-license-gate-reveal-key' ) ); ?>"
										aria-label="<?php esc_attr_e( 'Show license key', 'iworks-license-gate-client' ); ?>"><span class="dashicons dashicons-visibility" aria-hidden="true"></span></button>
								</span>
							<?php endif; ?>
						</td>
						<td class="iwlg-valid-till" data-slug="<?php echo esc_attr( $slug ); ?>"><?php echo esc_html( $this->valid_till_label() ); ?></td>
						<td>
							<a href="<?php echo esc_url( $this->get_edit_url( $row ) ); ?>"><?php esc_html_e( 'Enter key', 'iworks-license-gate-client' ); ?></a>
							| <button type="button" class="button-link iwlg-check-license"
								data-slug="<?php echo esc_attr( $slug ); ?>"
								data-nonce="<?php echo esc_attr( wp_create_nonce( 'iworks-license-gate-check-license' ) ); ?>"><?php esc_html_e( 'Check', 'iworks-license-gate-client' ); ?></button>
						</td>
					</tr>
					<?php if ( $slug === $edit ) : ?>
						<tr>
							<td colspan="6">
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
									<?php wp_nonce_field( 'iworks-license-gate-save-key' ); ?>
									<input type="hidden" name="action" value="iworks_license_gate_save_key" />
									<input type="hidden" name="slug" value="<?php echo esc_attr( $slug ); ?>" />
									<label for="iworks-license-key-<?php echo esc_attr( $slug ); ?>"><?php esc_html_e( 'License key', 'iworks-license-gate-client' ); ?></label>
									<input type="text" id="iworks-license-key-<?php echo esc_attr( $slug ); ?>" name="license_key" value="" class="regular-text" />
									<?php submit_button( __( 'Save license key', 'iworks-license-gate-client' ), 'primary', 'submit', false ); ?>
								</form>
							</td>
						</tr>
					<?php endif; ?>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<script>
		(function() {
			var style = document.createElement('style');
			style.textContent = '.iwlg-key-row{display:inline-flex;align-items:center;gap:4px;vertical-align:middle;white-space:nowrap;}'
				+ '.iwlg-key-value.iwl-valid{color:#00a32a;}'
				+ '.iwlg-key-value.iwl-invalid{color:#d63638;font-weight:600;}';
			document.head.appendChild(style);
			function bindReveal(button) {
				button.addEventListener('click', function() {
					var icon = button.querySelector('.dashicons');
					var code = button.closest('td').querySelector('.iwlg-key-value');
					if (button.dataset.open === '1') {
						code.textContent = code.dataset.masked;
						icon.className = 'dashicons dashicons-visibility';
						button.dataset.open = '';
						return;
					}
					button.disabled = true;
					var request = new XMLHttpRequest();
					request.open('POST', <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, true);
					request.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
					request.onload = function() {
						button.disabled = false;
						try {
							var response = JSON.parse(request.responseText);
							if (response.success && response.data && response.data.key) {
								code.dataset.masked = code.textContent;
								code.textContent = response.data.key;
								icon.className = 'dashicons dashicons-hidden';
								button.dataset.open = '1';
							}
						} catch (error) {}
					};
					request.send('action=iworks_license_gate_reveal_key&slug=' + encodeURIComponent(button.dataset.slug) + '&nonce=' + encodeURIComponent(button.dataset.nonce));
				});
			}
			function showModal(message) {
				var existing = document.getElementById('iwlg-license-modal');
				if (existing) {
					existing.remove();
				}
				var wrap = document.createElement('div');
				wrap.id = 'iwlg-license-modal';
				wrap.style.cssText = 'position:fixed;inset:0;z-index:100050;display:flex;align-items:center;justify-content:center;padding:1.5rem;';
				var overlay = document.createElement('div');
				overlay.style.cssText = 'position:absolute;inset:0;background:rgba(0,0,0,0.45);';
				var box = document.createElement('div');
				box.style.cssText = 'position:relative;max-width:420px;width:100%;background:#fff;border-radius:8px;box-shadow:0 10px 40px rgba(0,0,0,0.3);padding:1.25rem 1.5rem;';
				var text = document.createElement('p');
				text.style.cssText = 'margin:0 0 1em;color:#b32d2e;';
				text.textContent = message;
				var close = document.createElement('button');
				close.type = 'button';
				close.className = 'button button-primary';
				close.textContent = <?php echo wp_json_encode( __( 'OK', 'iworks-license-gate-client' ) ); ?>;
				close.addEventListener('click', function() { wrap.remove(); });
				box.appendChild(text);
				box.appendChild(close);
				wrap.appendChild(overlay);
				wrap.appendChild(box);
				document.body.appendChild(wrap);
				close.focus();
			}
			function performCheck(button) {
				return new Promise(function(resolve) {
					button.disabled = true;
					var request = new XMLHttpRequest();
					request.open('POST', <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, true);
					request.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
					request.onload = function() {
						button.disabled = false;
						try {
							var response = JSON.parse(request.responseText);
							if (!response.success) {
								var message = response.data;
								if (message && 'object' === typeof message) {
									message = message.message;
								}
								showModal(message || <?php echo wp_json_encode( __( 'License check failed.', 'iworks-license-gate-client' ) ); ?>);
								resolve();
								return;
							}
							var data = response.data || {};
							var cell = document.querySelector('.iwlg-valid-till[data-slug="' + button.dataset.slug + '"]');
							if (cell && data.label) {
								cell.textContent = data.label;
							}
							var avail = document.querySelector('.iwlg-available-version[data-slug="' + button.dataset.slug + '"]');
							if (avail && 'string' === typeof data.available_version && '' !== data.available_version) {
								avail.textContent = data.available_version;
							}
							var code = document.querySelector('.iwlg-key-row .iwlg-key-value');
							if (code && data.valid) {
								code.classList.remove('iwl-valid', 'iwl-invalid');
								if ('yes' === data.valid) {
									code.classList.add('iwl-valid');
								} else if ('no' === data.valid) {
									code.classList.add('iwl-invalid');
								}
							}
							if (data.valid && 'no' === data.valid) {
								showModal(<?php echo wp_json_encode( __( 'This license is not valid.', 'iworks-license-gate-client' ) ); ?>);
							}
						} catch (error) {}
						resolve();
					};
					request.onerror = function() { button.disabled = false; resolve(); };
					request.send('action=iworks_license_gate_check_license&slug=' + encodeURIComponent(button.dataset.slug) + '&nonce=' + encodeURIComponent(button.dataset.nonce));
				});
			}
			function bindCheck(button) {
				button.addEventListener('click', function() { performCheck(button); });
			}
			document.querySelectorAll('.iwlg-reveal-key').forEach(bindReveal);
			document.querySelectorAll('.iwlg-check-license').forEach(bindCheck);
			var checkAll = document.getElementById('iwlg-check-all');
			if (checkAll) {
				checkAll.addEventListener('click', function() {
					checkAll.disabled = true;
					var buttons = Array.prototype.slice.call(document.querySelectorAll('.iwlg-check-license'));
					var loop = function(index) {
						if (index >= buttons.length) {
							checkAll.disabled = false;
							return;
						}
						performCheck(buttons[index]).then(function() { loop(index + 1); });
					};
					loop(0);
				});
			}
		})();
		</script>
		<?php
	}

	/**
	 * AJAX handler: reveal the full license key.
	 *
	 * Nonce + capability protected; answers only for the product this
	 * client instance manages.
	 *
	 * @since 0.1.0
	 * @return void
	 */
	public function ajax_reveal_key(): void {
		check_ajax_referer( 'iworks-license-gate-reveal-key', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'You do not have permission to view license keys.', 'iworks-license-gate-client' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$slug = isset( $_POST['slug'] ) ? sanitize_key( wp_unslash( $_POST['slug'] ) ) : '';
		// phpcs:enable
		if ( $slug !== $this->slug ) {
			wp_send_json_error( __( 'Unknown product.', 'iworks-license-gate-client' ) );
		}
		$key = $this->get_license_key();
		if ( '' === $key ) {
			wp_send_json_error( __( 'No license key yet — enter it to unlock updates and support.', 'iworks-license-gate-client' ) );
		}
		wp_send_json_success( array( 'key' => $key ) );
	}

	/**
	 * Label for the "Valid till" column.
	 *
	 * Renders the cached expiry date, or "—" when the license was
	 * never checked or the server did not reveal an expiry date (the
	 * date is only returned when the checked site is the activated
	 * one).
	 *
	 * @since 0.1.0
	 * @return string
	 */
	private function valid_till_label(): string {
		$status = $this->get_license_status();
		$expiry = $status['result']['expiry_date'] ?? '';
		if ( ! is_string( $expiry ) || '' === $expiry || '0000-00-00' === $expiry ) {
			return '—';
		}
		$timestamp = strtotime( $expiry );
		if ( false === $timestamp ) {
			return '—';
		}
		return date_i18n( get_option( 'date_format' ), $timestamp );
	}

	/**
	 * AJAX handler: check the license now.
	 *
	 * Nonce + capability protected. On a slug mismatch this instance
	 * returns silently so another client instance (several products
	 * share the same AJAX action) can answer the request.
	 *
	 * @since 0.1.0
	 * @return void
	 */
	public function ajax_check_license(): void {
		check_ajax_referer( 'iworks-license-gate-check-license', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'You do not have permission to check licenses.', 'iworks-license-gate-client' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$slug = isset( $_POST['slug'] ) ? sanitize_key( wp_unslash( $_POST['slug'] ) ) : '';
		// phpcs:enable
		if ( $slug !== $this->slug ) {
			return;
		}
		// Without a key only the available version is refreshed; the
		// license check would only answer "no key saved".
		$empty_key = '' === $this->get_license_key();
		$result    = $empty_key ? null : $this->check_license();
		if ( null !== $result && is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}
		// Refresh the available version alongside the license check;
		// a network failure keeps the cached value.
		$available_version = '';
		$update            = $this->check_version();
		if ( ! is_wp_error( $update ) ) {
			$available_version = (string) ( $update['version'] ?? '' );
		}
		if ( $empty_key ) {
			wp_send_json_success(
				array(
					'valid'             => '',
					'expired'           => '',
					'expiry_date'       => '',
					'label'             => '',
					'available_version' => $available_version,
				)
			);
		}
		wp_send_json_success(
			array(
				'valid'             => (string) ( $result['valid'] ?? '' ),
				'expired'           => (string) ( $result['expired'] ?? '' ),
				'expiry_date'       => (string) ( $result['expiry_date'] ?? '' ),
				'label'             => $this->valid_till_label(),
				'available_version' => $available_version,
			)
		);
	}

	/**
	 * Handle the license key save from the settings screen.
	 *
	 * @since 0.1.0
	 * @return void
	 */
	public function handle_save_key(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to save license keys.', 'iworks-license-gate-client' ) );
		}
		check_admin_referer( 'iworks-license-gate-save-key' );
		$slug = isset( $_POST['slug'] ) ? sanitize_key( wp_unslash( $_POST['slug'] ) ) : '';
		$key  = isset( $_POST['license_key'] ) ? sanitize_text_field( wp_unslash( $_POST['license_key'] ) ) : '';
		$url  = admin_url( 'options-general.php?page=iworks-licenses' );
		if ( '' === $slug ) {
			wp_safe_redirect( $url );
			exit;
		}
		$handled = false;
		foreach ( $this->get_rows() as $row ) {
			if ( ( $row['slug'] ?? '' ) !== $slug ) {
				continue;
			}
			if ( isset( $row['save'] ) && is_callable( $row['save'] ) ) {
				call_user_func( $row['save'], $key );
				$handled = true;
				break;
			}
		}
		if ( ! $handled && isset( self::$instances[ $slug ] ) ) {
			self::$instances[ $slug ]->save_license_key( $key );
			$handled = true;
		}
		// Check the freshly saved key immediately: the result (valid,
		// expired, expiry date) is cached and shown in the list. Empty
		// key = removal; nothing to check.
		if ( $handled && '' !== $key && isset( self::$instances[ $slug ] ) ) {
			self::$instances[ $slug ]->check_license();
		}
		wp_safe_redirect(
			add_query_arg(
				array(
					'saved' => 1,
				),
				$url
			) . '#' . rawurlencode( $slug )
		);
		exit;
	}

	/**
	 * Show a non-dismissible warning on every admin screen for each
	 * iWorks pro plugin without a valid license.
	 *
	 * @since 0.1.0
	 * @return void
	 */
	public function action_admin_notices(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && 'settings_page_iworks-licenses' === $screen->id ) {
			return;
		}
		foreach ( $this->get_rows() as $row ) {
			$slug = isset( $row['slug'] ) ? sanitize_key( $row['slug'] ) : '';
			$key  = isset( $row['key'] ) ? (string) $row['key'] : '';
			$name = isset( $row['name'] ) && '' !== $row['name'] ? $row['name'] : $slug;
			/**
			 * Each instance reports only its own product, so a notice
			 * appears exactly once per plugin, even when several iWorks
			 * plugins use the client on the same site.
			 */
			if ( $slug !== $this->slug ) {
				continue;
			}
			$missing = '' === $key;
			if ( true === ( $row['valid'] ?? null ) ) {
				continue;
			}
			/**
			 * The "Almost there" prompt makes no sense on development
			 * environments: suppressed for any environment other than
			 * production, unless IWORKS_DEV_MODE is defined and true.
			 * Invalid/expired notices always show.
			 */
			$dev_mode = defined( 'IWORKS_DEV_MODE' ) && true === IWORKS_DEV_MODE;
			if ( $missing && ! $dev_mode && function_exists( 'wp_get_environment_type' ) && 'production' !== wp_get_environment_type() ) {
				continue;
			}
			$status = $this->get_license_status();
			$result = is_array( $status ) ? ( $status['result'] ?? array() ) : array();
			$notice = '';
			if ( ! $missing && 'no' === ( $result['valid'] ?? 'yes' ) ) {
				$notice = sprintf(
					/* translators: %s: plugin name */
					__( 'The license key for <strong>%s</strong> is invalid. Check the key or buy a license on iworks.pl.', 'iworks-license-gate-client' ),
					esc_html( $name )
				);
			} elseif ( ! $missing && 'yes' === ( $result['expired'] ?? 'no' ) ) {
				$notice = sprintf(
					/* translators: %s: plugin name */
					__( 'The license for <strong>%s</strong> has expired. Renew it on premium.iworks.pl to keep receiving updates.', 'iworks-license-gate-client' ),
					esc_html( $name )
				);
			} elseif ( $missing ) {
				$notice = sprintf(
					/* translators: %s: plugin name */
					__( 'Almost there! To receive updates and support for <strong>%s</strong>, please enter your license key.', 'iworks-license-gate-client' ),
					esc_html( $name )
				);
			} else {
				continue;
			}
			$class = ( ! $missing && '' !== $notice ) ? 'notice-error' : 'notice-warning';
			?>
			<div class="notice <?php echo esc_attr( $class ); ?>">
				<p>
					<?php echo wp_kses_post( $notice ); ?>
					<?php if ( $missing ) : ?>
						<a href="<?php echo esc_url( $this->get_edit_url( $row ) ); ?>"><?php esc_html_e( 'Enter your license key — it only takes a moment.', 'iworks-license-gate-client' ); ?></a>
					<?php endif; ?>
				</p>
			</div>
			<?php
		}
	}

	/**
	 * The URL of the screen where the license key can be entered.
	 *
	 * @since 0.1.0
	 *
	 * @param array $row License row.
	 * @return string
	 */
	private function get_edit_url( array $row ): string {
		if ( ! empty( $row['settings_url'] ) ) {
			return (string) $row['settings_url'];
		}
		$slug = isset( $row['slug'] ) ? sanitize_key( $row['slug'] ) : '';
		return admin_url( 'options-general.php?page=iworks-licenses&edit=' . rawurlencode( $slug ) ) . '#' . rawurlencode( $slug );
	}

	/**
	 * Mask a license key, keeping only the first and last 4 characters.
	 *
	 * @since 0.1.0
	 *
	 * @param string $key License key.
	 * @return string
	 */
	/**
	 * Length of a proper license key (IWL-XXXXX-XXXXX-XXXXX).
	 *
	 * The mask always shows this number of dots, no matter how long
	 * the actually entered key is.
	 *
	 * @since 0.1.0
	 */
	private const KEY_LENGTH = 21;

	/**
	 * Mask the license key: a fixed number of dots, matching the
	 * length of a proper key (the entered key may be shorter or
	 * longer, the mask stays the same).
	 *
	 * @since 0.1.0
	 * @param string $key Unused; kept for signature stability.
	 * @return string
	 */
	private function mask_key( string $key ): string {
		return str_repeat( '•', self::KEY_LENGTH );
	}

	/**
	 * Inject a license-gated update into the update-plugins transient.
	 *
	 * @since 0.1.0
	 *
	 * @param object $transient Update plugins transient.
	 * @return object
	 */
	public function filter_update_plugins( $transient ) {
		if ( empty( $transient->checked ) || ! isset( $transient->response ) ) {
			return $transient;
		}
		$plugin_file = $this->get_plugin_file();
		if ( null === $plugin_file ) {
			return $transient;
		}
		$result = $this->check_version();
		if ( is_wp_error( $result ) ) {
			return $transient;
		}
		$latest = (string) ( $result['version'] ?? '' );
		if ( '' === $latest || ! version_compare( $latest, $this->version, '>' ) ) {
			return $transient;
		}
		$transient->response[ $plugin_file ] = (object) array(
			'slug'        => $this->slug,
			'plugin'      => $plugin_file,
			'new_version' => $latest,
			'url'         => $this->update_url,
			'package'     => $this->update_url . $this->api_path( '/download' ),
		);
		unset( $transient->no_update[ $plugin_file ] );
		return $transient;
	}

	/**
	 * Provide plugin information for the "View details" dialog.
	 *
	 * @since 0.1.0
	 *
	 * @param false|object|array $result The result of the plugins_api call.
	 * @param string             $action The requested action.
	 * @param object             $args   Arguments for the call.
	 * @return false|object|array Unchanged unless the slug matches.
	 */
	public function filter_plugins_api( $result, string $action, $args ) {
		if ( 'plugin_information' !== $action || ( $args->slug ?? '' ) !== $this->slug ) {
			return $result;
		}
		$info = $this->request(
			$this->api_path( '/info' ),
			array( 'slug' => $this->slug ),
			'GET'
		);
		if ( is_wp_error( $info ) ) {
			return $result;
		}
		return (object) array(
			'name'          => $info['name'] ?? $this->slug,
			'slug'          => $this->slug,
			'version'       => $info['version'] ?? '',
			'download_link' => $this->update_url . $this->api_path( '/download' ),
			'sections'      => $info['sections'] ?? array(),
		);
	}

	/**
	 * Find the plugin file of this product within the installed plugins.
	 *
	 * @since 0.1.0
	 * @return string|null Plugin file path relative to the plugins directory.
	 */
	private function get_plugin_file(): ?string {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = get_plugins();
		foreach ( $plugins as $file => $data ) {
			$dir = strtok( $file, '/' );
			if ( $this->slug === $dir ) {
				return $file;
			}
		}
		// Development checkouts may live in a suffixed directory (e.g. "slug-dev");
		// fall back to the Text Domain header, which carries the product slug.
		foreach ( $plugins as $file => $data ) {
			if ( ( $data['TextDomain'] ?? '' ) === $this->slug ) {
				return $file;
			}
		}
		return null;
	}

	/**
	 * Get the saved license key.
	 *
	 * @since 0.1.0
	 * @return string
	 */
	public function get_license_key(): string {
		return (string) ( $this->get_data()['key'] ?? '' );
	}

	/**
	 * All stored client data.
	 *
	 * Loads the single "iwl_<slug>" option. Legacy sites that still
	 * use the old separate key/status options are migrated on the
	 * fly; the old options are removed once the new one is written.
	 *
	 * @since 0.1.0
	 * @return array {
	 *     @type string     $key     License key, empty string when none.
	 *     @type array|null $license Last license check (result + checked_at).
	 *     @type array|null $update  Last version check (data + checked_at).
	 * }
	 */
	private function get_data(): array {
		if ( is_array( $this->data ) ) {
			return $this->data;
		}
		$data = get_option( $this->option_name );
		if ( ! is_array( $data ) ) {
			$data = array();
		}
		// Migrate the legacy separate options.
		if ( '' === ( $data['key'] ?? '' ) ) {
			$legacy_key = get_option( 'iworks_license_gate_client_key_' . $this->slug );
			if ( is_string( $legacy_key ) && '' !== $legacy_key ) {
				$data['key'] = $legacy_key;
			}
		}
		if ( null === ( $data['license'] ?? null ) ) {
			$legacy_status = get_option( 'iworks_license_gate_client_status_' . $this->slug );
			if ( is_array( $legacy_status ) ) {
				$data['license'] = $legacy_status;
			}
		}
		$data = array_merge(
			array(
				'key'     => '',
				'license' => null,
				'update'  => null,
			),
			$data
		);
		$this->data = $data;
		return $this->data;
	}

	/**
	 * Debug log for the license check answer.
	 *
	 * Writes to the PHP error log (usually wp-content/debug.log with
	 * WP_DEBUG_LOG) when WP_DEBUG is on, or anytime via the
	 * "iworks/license-gate-client/debug" filter:
	 *
	 *     add_filter( 'iworks/license-gate-client/debug', '__return_true' );
	 *
	 * @since 0.1.0
	 * @param string $message Log line.
	 * @return void
	 */
	private function debug_log( string $message ): void {
		if ( ! apply_filters( 'iworks/license-gate-client/debug', defined( 'WP_DEBUG' ) && WP_DEBUG ) ) {
			return;
		}
		if ( defined( 'WP_DEBUG_LOG' ) && false === WP_DEBUG_LOG ) {
			return;
		}
		error_log( '[iworks-license-gate-client] ' . $message );
	}

	/**
	 * Merge and store parts of the client data array.
	 *
	 * @since 0.1.0
	 * @param array $parts Data parts to overwrite.
	 * @return void
	 */
	private function save_data( array $parts ): void {
		$data = array_merge( $this->get_data(), $parts );
		$this->data = $data;
		update_option( $this->option_name, $data, false );
		// Cleanup after a successful migration.
		delete_option( 'iworks_license_gate_client_key_' . $this->slug );
		delete_option( 'iworks_license_gate_client_status_' . $this->slug );
	}

	/**
	 * Save the license key.
	 *
	 * @since 0.1.0
	 *
	 * @param string $key License key.
	 * @return void
	 */
	public function save_license_key( string $key ): void {
		// The cached license/update data is dropped as well, so the key
		// field does not show stale valid/invalid colors from a
		// previously saved key.
		$this->save_data(
			array(
				'key'     => sanitize_text_field( strtoupper( trim( $key ) ) ),
				'license' => null,
				'update'  => null,
			)
		);
	}

	/**
	 * Activate the saved license key for the current site.
	 *
	 * @since 0.1.0
	 * @return array|WP_Error Decoded server response or error.
	 */
	public function activate() {
		$key = $this->get_license_key();
		if ( '' === $key ) {
			return new WP_Error( 'iworks-license-gate-client/no-key', __( 'No license key saved.', 'omnibus' ) );
		}
		return $this->request(
			$this->api_path( '/activate' ),
			array(
				'key'      => $key,
				'site_url' => home_url(),
			)
		);
	}

	/**
	 * Deactivate the site.
	 *
	 * @since 0.1.0
	 *
	 * @param string $token Token returned by activation.
	 * @return array|WP_Error Decoded server response or error.
	 */
	public function deactivate( string $token ) {
		return $this->request(
			$this->api_path( '/deactivate' ),
			array( 'token' => $token )
		);
	}

	/**
	 * Check the latest available version of the product.
	 *
	 * @since 0.1.0
	 * @return array|WP_Error Array with version, last_update, changelog or error.
	 */
	public function check_version() {
		$result = $this->request(
			$this->api_path( '/version' ),
			array( 'slug' => $this->slug ),
			'GET'
		);
		if ( ! is_wp_error( $result ) ) {
			$this->save_data(
				array(
					'update' => array(
						'data'       => $result,
						'checked_at' => time(),
					),
				)
			);
		}
		return $result;
	}

	/**
	 * The last known update data (from the cache only).
	 *
	 * @since 0.1.0
	 * @return array|null Cached update data with "data" and "checked_at", null when never checked.
	 */
	public function get_update_data(): ?array {
		return $this->get_data()['update'] ?? null;
	}

	/**
	 * Check the license by key and site URL.
	 *
	 * Sends both the key and the current site URL, so the server also
	 * answers the expiry date when this site is the activated one. A
	 * successful result is cached (used by the weekly cron and the
	 * admin notice); a network failure keeps the last known status.
	 *
	 * @since 0.1.0
	 * @return array|WP_Error Decoded response (valid, expired[, expiry_date, product]) or error.
	 */
	public function check_license() {
		$key = $this->get_license_key();
		if ( '' === $key ) {
			return new WP_Error( 'iworks-license-gate-client/no-key', __( 'No license key saved.', 'iworks-license-gate-client' ) );
		}
		$result = $this->request(
			$this->api_path( '/license' ),
			array(
				'key'      => $key,
				'site_url' => home_url(),
			)
		);
		$this->debug_log(
			sprintf(
				'check: key=%s answer=%s',
				$key,
				is_wp_error( $result ) ? 'error: ' . $result->get_error_message() : (string) wp_json_encode( $result )
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$this->save_data(
			array(
				'license' => array(
					'result'     => $result,
					'checked_at' => time(),
				),
			)
		);
		return $result;
	}

	/**
	 * The last known license status (from the cache only).
	 *
	 * @since 0.1.0
	 * @return array|null Cached status with "result" and "checked_at", null when never checked.
	 */
	public function get_license_status(): ?array {
		return $this->get_data()['license'] ?? null;
	}

	/**
	 * Whether an update is available.
	 *
	 * @since 0.1.0
	 * @return bool|WP_Error True when a newer version exists, false otherwise.
	 */
	public function has_update() {
		$result = $this->check_version();
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$latest = (string) ( $result['version'] ?? '' );
		return '' !== $latest && version_compare( $latest, $this->version, '>' );
	}

	/**
	 * Build a full API path for the configured API version.
	 *
	 * @since 0.1.0
	 *
	 * @param string $route Route path, e.g. "/activate".
	 * @return string Path starting with /wp-json.
	 */
	private function api_path( string $route ): string {
		return '/wp-json/iworks-license-gate/' . rawurlencode( $this->api_version ) . $route;
	}

	/**
	 * Perform a request against the license server.
	 *
	 * @since 0.1.0
	 *
	 * @param string $path  API path starting with /wp-json.
	 * @param array  $body  Request body.
	 * @param string $method HTTP method.
	 * @return array|WP_Error Decoded JSON response or error.
	 */
	private function request( string $path, array $body = array(), string $method = 'POST' ) {
		$url = $this->update_url . $path;
		if ( 'GET' === $method && ! empty( $body ) ) {
			$url  = add_query_arg( array_map( 'rawurlencode', $body ), $url );
			$body = array();
		}
		// Self-signed local environments (.test) skip certificate
		// verification; real hosts (e.g. premium.iworks.pl) are always
		// verified. The filter allows a manual override.
		$host  = (string) wp_parse_url( $this->update_url, PHP_URL_HOST );
		$local = (bool) preg_match( '/\.test$/', $host );
		$sslverify = apply_filters( 'iworks/license-gate-client/sslverify', ! $local, $this->slug );
		$response  = ( 'GET' === $method )
			? wp_remote_get(
				$url,
				array(
					'timeout'   => 10,
					'sslverify' => $sslverify,
				)
			)
			: wp_remote_post(
				$url,
				array(
					'timeout'   => 10,
					'body'      => $body,
					'sslverify' => $sslverify,
				)
			);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = intval( wp_remote_retrieve_response_code( $response ) );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code >= 300 ) {
			$message = is_array( $body ) ? (string) ( $body['message'] ?? '' ) : '';
			return new WP_Error(
				'iworks-license-gate-client/http-' . $code,
				'' !== $message ? $message : sprintf( /* translators: %d: HTTP status code */ __( 'Unexpected server response: %d.', 'omnibus' ), $code )
			);
		}
		return is_array( $body ) ? $body : array();
	}
}
