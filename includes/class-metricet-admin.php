<?php
/**
 * The wp-admin pages and AJAX (wordpress-plugin/docs/wordpress-plugin.md §9.4).
 *
 * - Metricet → Summary: cards, 30-day chart, top sources/pages, plan bar.
 * - Metricet → Full dashboard: the Metricet panel in an iframe (§8).
 * - Metricet → Settings: connection, consent, roles, heatmap/recording, health.
 *
 * Every number and every lock comes from Metricet's API through the server;
 * the plugin key never reaches the browser.
 *
 * @package Metricet
 */

defined( 'ABSPATH' ) || exit;

class Metricet_Admin {

	const SUMMARY_SLUG  = 'metricet';
	const FULL_SLUG     = 'metricet-full';
	const SETTINGS_SLUG = 'metricet-settings';

	/** Pages of the embedded panel (EmbedSession::PAGES on the server). */
	const EMBED_PAGES = array( 'dashboard', 'heatmaps', 'recordings', 'events', 'funnels', 'insights', 'ecommerce', 'links' );

	public function register() {
		add_action( 'admin_menu', array( $this, 'menus' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_notices', array( $this, 'notices' ) );
		add_action( 'admin_post_metricet_save_settings', array( $this, 'save_settings' ) );

		foreach ( array( 'summary', 'embed_token', 'refresh_status', 'health', 'toggle' ) as $action ) {
			add_action( 'wp_ajax_metricet_' . $action, array( $this, 'ajax_' . $action ) );
		}
	}

	// ---------------------------------------------------------------- menus

	public function menus() {
		if ( ! Metricet_Options::current_user_can_view() ) {
			return;
		}
		// 'read' + our own role check: viewers do not need manage_options.
		add_menu_page( __( 'Metricet', 'metricet' ), __( 'Metricet', 'metricet' ), 'read', self::SUMMARY_SLUG, array( $this, 'render_summary' ), 'dashicons-chart-area', 3 );
		add_submenu_page( self::SUMMARY_SLUG, __( 'Summary', 'metricet' ), __( 'Summary', 'metricet' ), 'read', self::SUMMARY_SLUG, array( $this, 'render_summary' ) );
		add_submenu_page( self::SUMMARY_SLUG, __( 'Full dashboard', 'metricet' ), __( 'Full dashboard', 'metricet' ), 'read', self::FULL_SLUG, array( $this, 'render_full' ) );
		add_submenu_page( self::SUMMARY_SLUG, __( 'Settings', 'metricet' ), __( 'Settings', 'metricet' ), 'manage_options', self::SETTINGS_SLUG, array( $this, 'render_settings' ) );
	}

	public function assets( $hook ) {
		$ours = false !== strpos( (string) $hook, 'metricet' ) || 'index.php' === $hook;
		if ( ! $ours || ! Metricet_Options::current_user_can_view() ) {
			return;
		}
		wp_enqueue_style( 'metricet-admin', METRICET_URL . 'assets/admin.css', array(), METRICET_VERSION );
		wp_enqueue_script( 'metricet-admin', METRICET_URL . 'assets/admin.js', array(), METRICET_VERSION, true );
		wp_localize_script(
			'metricet-admin',
			'MetricetAdmin',
			array(
				'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
				'nonce'     => wp_create_nonce( 'metricet_ajax' ),
				'apiOrigin' => self::api_origin(),
				'fullUrl'   => self::full_url(),
				'i18n'      => self::js_strings(),
			)
		);
	}

	public function notices() {
		$notice = Metricet_Connect::pull_notice();
		if ( $notice ) {
			printf(
				'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
				esc_attr( 'error' === $notice['type'] ? 'error' : 'success' ),
				esc_html( $notice['message'] )
			);
		}
		// "Disconnected" only on our own pages: no site-wide nags (wordpress.org guideline 11).
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		self::tracking_alerts( $screen );
		if ( $screen && false !== strpos( (string) $screen->id, 'metricet' ) ) {
			echo self::update_box_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
		}
		if ( $screen && false !== strpos( (string) $screen->id, 'metricet' ) && Metricet_Options::is_disconnected_remotely() && current_user_can( 'manage_options' ) ) {
			printf(
				'<div class="notice notice-warning"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
				esc_html__( 'This site was disconnected from Metricet, so visits are not being recorded.', 'metricet' ),
				esc_url( Metricet_Connect::page_url() ),
				esc_html__( 'Connect again', 'metricet' )
			);
		}
	}

	/**
	 * Connected, but nothing is being collected yet: say so in bold, on every
	 * Metricet page and the plugins screen (where you land after installing);
	 * on the WordPress dashboard the Metricet widget says it. Not on every
	 * admin page: wordpress.org asks plugins not to nag site-wide (guideline 11).
	 */
	public static function tracking_alerts( $screen ) {
		if ( ! current_user_can( 'manage_options' ) || ! Metricet_Options::is_connected() ) {
			return;
		}
		$id = $screen ? (string) $screen->id : '';
		if ( false === strpos( $id, 'metricet' ) && 'plugins' !== $id ) {
			return;
		}
		echo self::tracking_alert_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
	}

	/**
	 * "Version x is out" on Metricet's own pages (WP-65), from the same list
	 * WordPress uses for the plugins screen, so the button here and the one
	 * there always agree. '' when up to date or the user cannot update.
	 */
	public static function update_box_html() {
		if ( ! class_exists( 'Metricet_Updater' ) || ! current_user_can( 'update_plugins' ) ) {
			return '';
		}
		$file    = Metricet_Updater::plugin_file();
		$updates = get_site_transient( 'update_plugins' );
		if ( ! is_object( $updates ) || empty( $updates->response[ $file ] ) ) {
			return '';
		}
		$offer   = (object) $updates->response[ $file ];
		$version = isset( $offer->new_version ) ? (string) $offer->new_version : '';
		if ( '' === $version || ! version_compare( $version, METRICET_VERSION, '>' ) ) {
			return '';
		}

		$info  = Metricet_Updater::latest();
		$items = ( $info && $info['version'] === $version ) ? array_slice( Metricet_Updater::changelog( $info ), 0, 5 ) : array();
		$list  = '';
		foreach ( $items as $item ) {
			$list .= '<li>' . esc_html( $item ) . '</li>';
		}

		$auto = function_exists( 'wp_is_auto_update_enabled_for_type' ) && wp_is_auto_update_enabled_for_type( 'plugin' )
			&& in_array( $file, (array) get_site_option( 'auto_update_plugins', array() ), true );
		$url  = wp_nonce_url( self_admin_url( 'update.php?action=upgrade-plugin&plugin=' . rawurlencode( $file ) ), 'upgrade-plugin_' . $file );

		return sprintf(
			'<div class="notice notice-info metricet-update"><p><strong>%1$s</strong> %2$s</p>%3$s<p><a class="button button-primary" href="%4$s">%5$s</a></p></div>',
			/* translators: 1: new version, 2: installed version */
			esc_html( sprintf( __( 'Metricet %1$s is available (you have %2$s).', 'metricet' ), $version, METRICET_VERSION ) ),
			esc_html( $auto ? __( 'Automatic updates are on, so WordPress will install it by itself within a few hours.', 'metricet' ) : __( 'Your settings and numbers stay as they are.', 'metricet' ) ),
			$list ? '<ul class="metricet-update-log">' . $list . '</ul>' : '',
			esc_url( $url ),
			esc_html__( 'Update now', 'metricet' )
		);
	}

	/** WP-97: the site is on another address than when it was connected. */
	private static function address_alert_html() {
		$form = function ( $action, $label, $css ) {
			return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-inline-end:8px">'
				. '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">'
				. wp_nonce_field( 'metricet_address', '_wpnonce', true, false )
				. '<button type="submit" class="button ' . esc_attr( $css ) . '">' . esc_html( $label ) . '</button></form>';
		};
		return sprintf(
			'<div class="notice notice-error metricet-alert"><p><strong>%1$s</strong> %2$s</p><p>%3$s%4$s</p></div>',
			esc_html__( 'Metricet has paused: this site is on a new address.', 'metricet' ),
			esc_html(
				sprintf(
					/* translators: 1: address when connected, 2: address now */
					__( 'It was connected at %1$s and is now at %2$s. If this is a copy (staging, local, backup), its visits and orders must not mix with the real site, so nothing is sent until you choose.', 'metricet' ),
					Metricet_Options::connected_address(),
					Metricet_Options::address_key( home_url( '/' ) )
				)
			),
			$form( 'metricet_address_same', __( 'This is the real site now: keep tracking', 'metricet' ), 'button-primary' ),
			$form( 'metricet_address_copy', __( 'This is a copy: disconnect it here only', 'metricet' ), '' )
		);
	}

	/** The alert itself, also used inside the dashboard widget. '' when all is well. */
	public static function tracking_alert_html() {
		if ( ! Metricet_Options::is_connected() ) {
			return '';
		}
		$settings = admin_url( 'admin.php?page=' . self::SETTINGS_SLUG );
		if ( Metricet_Options::address_changed() ) {
			return self::address_alert_html();
		}
		if ( ! Metricet_Options::settings()['tracking_enabled'] ) {
			return sprintf(
				'<div class="notice notice-error metricet-alert"><p><strong>%1$s</strong> %2$s</p><p><a class="button button-primary" href="%3$s#metricet-enable-tracking">%4$s</a></p></div>',
				esc_html__( 'Metricet is connected but is not collecting anything yet.', 'metricet' ),
				esc_html__( 'You have not turned on "Send visits". Until you do, no visit to your site is recorded.', 'metricet' ),
				esc_url( $settings ),
				esc_html__( 'Turn on "Send visits"', 'metricet' )
			);
		}
		if ( Metricet_Health::manual_code_present() ) {
			return sprintf(
				'<div class="notice notice-warning metricet-alert"><p><strong>%1$s</strong> %2$s</p><p><a class="button" href="%3$s#metricet-manual">%4$s</a></p></div>',
				esc_html__( 'An older copy of the Metricet code is still on your site.', 'metricet' ),
				esc_html__( 'The plugin waits until you remove it, so no visit is counted twice. Your numbers are safe meanwhile.', 'metricet' ),
				esc_url( $settings ),
				esc_html__( 'Show me how', 'metricet' )
			);
		}
		return '';
	}

	// ---------------------------------------------------------------- pages

	public function render_summary() {
		if ( ! Metricet_Options::is_connected() ) {
			$this->render_connect();
			return;
		}
		$this->open( __( 'Metricet summary', 'metricet' ), 'summary' );
		?>
		<div class="mtp-body metricet-summary" data-metricet-summary data-range="30d">
			<div class="mtp-toolbar">
				<div class="mtp-range" role="group" aria-label="<?php esc_attr_e( 'Date range', 'metricet' ); ?>">
					<button type="button" data-range="today" aria-pressed="false"><?php esc_html_e( 'Today', 'metricet' ); ?></button>
					<button type="button" data-range="7d" aria-pressed="false"><?php esc_html_e( 'Last 7 days', 'metricet' ); ?></button>
					<button type="button" data-range="30d" aria-pressed="true"><?php esc_html_e( 'Last 30 days', 'metricet' ); ?></button>
					<button type="button" class="metricet-locked-range" data-locked-range="range_90d" data-premium-range="90d" aria-pressed="false"><?php echo self::lock_icon(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?><?php esc_html_e( 'Last 90 days', 'metricet' ); ?></button>
					<button type="button" class="metricet-locked-range" data-locked-range="custom_range" data-premium-range="custom" aria-pressed="false" aria-haspopup="dialog"><?php echo self::lock_icon(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?><span data-metricet-custom-label><?php esc_html_e( 'Custom range', 'metricet' ); ?></span></button>
				</div>
				<div class="mtp-picker" data-metricet-picker role="dialog" aria-label="<?php esc_attr_e( 'Custom range', 'metricet' ); ?>" hidden></div>
				<span class="mtp-live" data-metricet-live hidden><span class="mtp-pulse" aria-hidden="true"></span><strong data-metricet-live-n></strong> <?php esc_html_e( 'on the site right now', 'metricet' ); ?></span>
				<span class="mtp-period" data-metricet-period></span>
				<button type="button" class="mtp-btn mtp-btn-ghost mtp-reload" data-metricet-reload title="<?php esc_attr_e( 'Get the latest numbers', 'metricet' ); ?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 11a8 8 0 1 0-2.3 5.7M20 5v6h-6"/></svg><?php esc_html_e( 'Refresh', 'metricet' ); ?></button>
			</div>
			<div class="mtp-notice-slot" data-metricet-planbar></div>

			<div class="mtp-kpis" data-metricet-cards>
				<?php for ( $i = 0; $i < 4; $i++ ) : ?>
					<div class="mtp-card mtp-kpi is-loading" aria-hidden="true"><span class="mtp-skel mtp-skel-sm"></span><span class="mtp-skel mtp-skel-lg"></span><span class="mtp-skel"></span></div>
				<?php endfor; ?>
			</div>

			<div class="mtp-card mtp-chart-card">
				<div class="mtp-card-title">
					<?php esc_html_e( 'Visits over time', 'metricet' ); ?>
					<?php self::tip( __( 'Each point is one day; for Today, one hour. The solid line is visits (each time someone comes to the site); the dashed line is visitors (different people). Move the pointer over the chart to see the details.', 'metricet' ), __( 'Visits over time', 'metricet' ) ); ?>
					<span class="mtp-legend"><span><i class="is-visits"></i><?php esc_html_e( 'Visits', 'metricet' ); ?></span><span><i class="is-visitors"></i><?php esc_html_e( 'Visitors', 'metricet' ); ?></span></span>
				</div>
				<div class="mtp-chart" data-metricet-chart><span class="mtp-skel mtp-skel-chart"></span></div>
			</div>

			<div class="mtp-two">
				<div class="mtp-card mtp-pad">
					<h2 class="mtp-card-title"><?php esc_html_e( 'Where visitors come from', 'metricet' ); ?>
						<?php self::tip( __( 'How visitors reached the site. "Direct" means they typed the address or came from somewhere that does not pass it on, like Telegram.', 'metricet' ), __( 'Sources', 'metricet' ) ); ?>
						<span class="mtp-muted"><?php esc_html_e( 'share of visits', 'metricet' ); ?></span></h2>
					<ul class="mtp-rows" data-metricet-sources></ul>
				</div>
				<div class="mtp-card mtp-pad">
					<h2 class="mtp-card-title"><?php esc_html_e( 'Most visited pages', 'metricet' ); ?>
						<?php self::tip( __( 'Pages with the most visits in this period.', 'metricet' ), __( 'Pages', 'metricet' ) ); ?>
						<span class="mtp-muted"><?php esc_html_e( 'visits', 'metricet' ); ?></span></h2>
					<ul class="mtp-rows" data-metricet-pages></ul>
				</div>
			</div>

			<div class="mtp-card mtp-upsell" data-metricet-upsell hidden>
				<span class="mtp-crown" aria-hidden="true"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"><path d="M3 8l4.5 4L12 5l4.5 7L21 8l-2 11H5z"/></svg></span>
				<div>
					<h3><?php esc_html_e( 'See exactly where your visitors click', 'metricet' ); ?></h3>
					<p><?php esc_html_e( 'Heatmaps, session recordings, a 90-day range and smart reports come with Metricet premium.', 'metricet' ); ?></p>
				</div>
				<div class="mtp-acts">
					<a class="mtp-btn mtp-btn-primary" data-metricet-upgrade href="#" target="_blank" rel="noopener"><?php esc_html_e( 'See the plans', 'metricet' ); ?></a>
					<button type="button" class="mtp-x" data-metricet-upsell-close aria-label="<?php esc_attr_e( 'Close', 'metricet' ); ?>">×</button>
				</div>
			</div>

			<div class="mtp-foot">
				<a class="mtp-btn mtp-btn-primary" href="<?php echo esc_url( self::full_url() ); ?>"><?php esc_html_e( 'Open the full dashboard', 'metricet' ); ?></a>
				<button type="button" class="mtp-btn mtp-btn-ghost" data-metricet-refresh><?php esc_html_e( 'Refresh plan status', 'metricet' ); ?></button>
				<span class="mtp-muted" data-metricet-updated></span>
			</div>
		</div>
		<?php
		$this->close();
	}

	public function render_full() {
		if ( ! Metricet_Options::is_connected() ) {
			$this->render_connect();
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page choice.
		$page  = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'dashboard';
		$page  = in_array( $page, self::EMBED_PAGES, true ) ? $page : 'dashboard';
		$token = ( new Metricet_Api_Client() )->embed_token( $page, self::wp_user_hash() );

		$this->open( __( 'Metricet dashboard', 'metricet' ), 'full', 'metricet-full' );
		echo '<div class="mtp-frame-wrap">';
		if ( is_wp_error( $token ) || empty( $token['url'] ) ) {
			echo '<div class="mtp-alert is-bad">' . esc_html( is_wp_error( $token ) ? $token->get_error_message() : __( 'The dashboard could not be opened.', 'metricet' ) ) . '</div>';
		} elseif ( ! self::is_api_url( $token['url'] ) ) {
			echo '<div class="mtp-alert is-bad">' . esc_html__( 'The dashboard could not be opened.', 'metricet' ) . '</div>';
		} else {
			// WP-100: an outline of the dashboard while it loads, instead of a blank frame.
			echo '<div class="mtp-frame-stage is-loading" data-metricet-stage><div class="mtp-frame-skel" aria-hidden="true">';
			echo '<span class="mtp-skel mtp-skel-lg"></span><div class="mtp-frame-skel-row">';
			for ( $i = 0; $i < 4; $i++ ) {
				echo '<span class="mtp-frame-skel-box"><span class="mtp-skel mtp-skel-sm"></span><span class="mtp-skel mtp-skel-lg"></span></span>';
			}
			echo '</div><span class="mtp-frame-skel-chart mtp-skel"></span></div>';
			printf(
				'<iframe class="metricet-frame" data-metricet-frame data-page="%1$s" src="%2$s" title="%3$s" style="height:700px" referrerpolicy="strict-origin-when-cross-origin"></iframe>',
				esc_attr( $page ),
				esc_url( $token['url'] ),
				esc_attr__( 'Metricet dashboard', 'metricet' )
			);
			echo '</div>';
		}
		echo '</div>';
		$this->close();
	}

	public function render_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'metricet' ), 403 );
		}
		if ( ! Metricet_Options::is_connected() ) {
			$this->render_connect();
			return;
		}
		$settings = Metricet_Options::settings();
		$roles    = wp_roles()->get_names();
		$c        = Metricet_Options::connection();
		$this->open( __( 'Metricet settings', 'metricet' ), 'settings' );
		?>
		<div class="mtp-body metricet-settings" data-metricet-settings>
			<div class="mtp-set-grid">
				<div class="mtp-stack">
					<div class="mtp-card mtp-pad">
						<h2 class="mtp-card-title"><?php esc_html_e( 'Tracking', 'metricet' ); ?></h2>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="metricet-consent" data-metricet-autosubmit>
							<input type="hidden" name="action" value="metricet_consent">
							<?php wp_nonce_field( 'metricet_consent' ); ?>
							<div class="mtp-opt">
								<div>
									<h3><label for="metricet-enable-tracking"><?php esc_html_e( 'Send this site\'s visits to Metricet', 'metricet' ); ?></label></h3>
									<p><?php esc_html_e( 'When on, a small script on your pages sends page views (address, referrer, device, approximate location) to Metricet. Nothing is sent before you turn this on.', 'metricet' ); ?>
										<a href="https://www.metricet.com/privacy-policy" target="_blank" rel="noopener"><?php esc_html_e( 'Privacy policy', 'metricet' ); ?></a></p>
									<p class="mtp-ask"><strong><?php esc_html_e( 'Did you add the Metricet code to this site before, by hand or with Google Tag Manager?', 'metricet' ); ?></strong>
										<?php esc_html_e( 'Remove that copy: the plugin adds the code itself from now on, and your past numbers stay. A copy in the theme is found on its own; one in Google Tag Manager cannot be seen from here, so turn that tag off in Tag Manager.', 'metricet' ); ?></p>
								</div>
								<span class="mtp-switch"><input type="checkbox" id="metricet-enable-tracking" name="metricet_enable_tracking" value="1" <?php checked( $settings['tracking_enabled'] ); ?>><span aria-hidden="true"></span></span>
							</div>
							<noscript><?php submit_button( __( 'Save', 'metricet' ), 'primary', 'submit', false ); ?></noscript>
						</form>
						<?php if ( $settings['tracking_enabled'] && Metricet_Health::manual_code_present() ) : ?>
							<div class="mtp-manual" id="metricet-manual">
								<h3><?php esc_html_e( 'An older copy of the Metricet code is on your site', 'metricet' ); ?></h3>
								<p><?php esc_html_e( 'Until you remove it, the plugin does not add its own code, so no visit is counted twice. That copy keeps counting meanwhile: nothing is lost, and your past numbers stay. Where to look:', 'metricet' ); ?></p>
								<ol>
									<li><?php esc_html_e( 'A header/footer plugin (Insert Headers and Footers, WPCode, Head & Footer Code…): delete the Metricet code there.', 'metricet' ); ?></li>
									<li><?php esc_html_e( 'Your theme: Appearance → Theme File Editor → header.php (or the theme\'s "custom code" setting).', 'metricet' ); ?></li>
									<li><?php esc_html_e( 'Google Tag Manager: turn off the Metricet tag.', 'metricet' ); ?></li>
									<li><?php esc_html_e( 'Then clear your site\'s cache and press "Check again".', 'metricet' ); ?></li>
								</ol>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
									<input type="hidden" name="action" value="metricet_recheck">
									<?php wp_nonce_field( 'metricet_recheck' ); ?>
									<?php submit_button( __( 'Check again', 'metricet' ), 'mtp-btn mtp-btn-primary', 'submit', false ); ?>
								</form>
							</div>
						<?php endif; ?>
						<div class="mtp-opt" data-metricet-toggle-row="heatmap_enabled">
							<div>
								<h3><label for="metricet-heatmap"><?php esc_html_e( 'Heatmaps', 'metricet' ); ?></label> <span class="mtp-lock-note" data-metricet-lock-note hidden><?php echo self::lock_icon(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?><?php esc_html_e( 'Premium', 'metricet' ); ?></span></h3>
								<p><?php esc_html_e( 'Where visitors click and how far they scroll on each page, in colour.', 'metricet' ); ?></p>
							</div>
							<span class="mtp-switch"><input type="checkbox" id="metricet-heatmap" data-metricet-toggle="heatmap_enabled" disabled><span aria-hidden="true"></span></span>
						</div>
						<div class="mtp-opt" data-metricet-toggle-row="recording_enabled">
							<div>
								<h3><label for="metricet-recording"><?php esc_html_e( 'Session recordings', 'metricet' ); ?></label> <span class="mtp-lock-note" data-metricet-lock-note hidden><?php echo self::lock_icon(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?><?php esc_html_e( 'Premium', 'metricet' ); ?></span></h3>
								<p><?php esc_html_e( 'Watch a visit like a video. Passwords and payment fields are never recorded.', 'metricet' ); ?></p>
							</div>
							<span class="mtp-switch"><input type="checkbox" id="metricet-recording" data-metricet-toggle="recording_enabled" disabled><span aria-hidden="true"></span></span>
						</div>
						<p class="mtp-hint" data-metricet-toggle-note role="status"></p>
					</div>

					<div class="mtp-card mtp-pad">
						<h2 class="mtp-card-title"><?php esc_html_e( 'Who is counted and who can see the numbers', 'metricet' ); ?></h2>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="metricet_save_settings">
							<?php wp_nonce_field( 'metricet_save_settings' ); ?>
							<h3 class="mtp-field-label"><?php esc_html_e( 'Do not track these roles', 'metricet' ); ?>
								<?php self::tip( __( 'Your own visits and your team\'s would skew the numbers. Logged-in users with these roles are not counted.', 'metricet' ) ); ?></h3>
							<div class="mtp-chips" role="group" aria-label="<?php esc_attr_e( 'Do not track these roles', 'metricet' ); ?>">
								<?php foreach ( $roles as $role => $name ) : ?>
									<label class="mtp-chip"><input type="checkbox" name="excluded_roles[]" value="<?php echo esc_attr( $role ); ?>" <?php checked( in_array( $role, $settings['excluded_roles'], true ) ); ?>><span><?php echo self::check_icon(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?><?php echo esc_html( translate_user_role( $name ) ); ?></span></label>
								<?php endforeach; ?>
							</div>
							<h3 class="mtp-field-label"><?php esc_html_e( 'Can see Metricet (besides administrators)', 'metricet' ); ?></h3>
							<div class="mtp-chips" role="group" aria-label="<?php esc_attr_e( 'Can see Metricet (besides administrators)', 'metricet' ); ?>">
								<?php
								foreach ( $roles as $role => $name ) :
									if ( 'administrator' === $role ) {
										continue;
									}
									?>
									<label class="mtp-chip"><input type="checkbox" name="viewer_roles[]" value="<?php echo esc_attr( $role ); ?>" <?php checked( in_array( $role, $settings['viewer_roles'], true ) ); ?>><span><?php echo self::check_icon(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?><?php echo esc_html( translate_user_role( $name ) ); ?></span></label>
								<?php endforeach; ?>
							</div>
							<?php if ( Metricet_Woo::woo_active() ) : ?>
								<?php $detected = Metricet_Currency::unit_auto(); ?>
								<h3 class="mtp-field-label"><label for="metricet-currency-unit"><?php esc_html_e( 'Store prices are in', 'metricet' ); ?></label>
									<?php self::tip( __( 'Sales are shown in Metricet in toman. Change this only if the automatic choice is wrong, for example when your prices are in toman but WooCommerce is set to rial.', 'metricet' ) ); ?></h3>
								<select id="metricet-currency-unit" name="currency_unit" class="mtp-select">
									<option value="auto" <?php selected( $settings['currency_unit'], 'auto' ); ?>>
										<?php
										/* translators: %s: currency unit detected from WooCommerce, e.g. "Rial" */
										printf( esc_html__( 'Automatic (%s)', 'metricet' ), esc_html( Metricet_Currency::label( $detected ) ) );
										?>
									</option>
									<?php foreach ( array_keys( Metricet_Currency::UNITS ) as $unit ) : ?>
										<option value="<?php echo esc_attr( $unit ); ?>" <?php selected( $settings['currency_unit'], $unit ); ?>><?php echo esc_html( Metricet_Currency::label( $unit ) ); ?></option>
									<?php endforeach; ?>
								</select>
							<?php endif; ?>
							<div class="mtp-save"><?php submit_button( __( 'Save', 'metricet' ), 'mtp-btn mtp-btn-primary', 'submit', false ); ?></div>
						</form>
					</div>
				</div>

				<div class="mtp-stack">
					<div class="mtp-card mtp-pad">
						<h2 class="mtp-card-title"><?php esc_html_e( 'Health', 'metricet' ); ?>
							<?php self::tip( __( 'Metricet checks that the tracking code is on your pages and that visits are arriving.', 'metricet' ) ); ?>
							<span class="mtp-muted" data-metricet-health-time></span></h2>
						<div class="mtp-health" data-metricet-health><span class="mtp-skel mtp-skel-lg"></span></div>
						<div class="mtp-save"><button type="button" class="mtp-btn mtp-btn-ghost" data-metricet-health-run><?php esc_html_e( 'Check again', 'metricet' ); ?></button></div>
					</div>

					<div class="mtp-card mtp-pad">
						<h2 class="mtp-card-title"><?php esc_html_e( 'Connection', 'metricet' ); ?></h2>
						<dl class="mtp-kv">
							<dt><?php esc_html_e( 'Status', 'metricet' ); ?></dt><dd><span class="mtp-badge is-good"><?php esc_html_e( 'Connected', 'metricet' ); ?></span></dd>
							<dt><?php esc_html_e( 'Site', 'metricet' ); ?></dt><dd dir="ltr"><?php echo esc_html( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ); ?></dd>
							<dt><?php esc_html_e( 'Connected since', 'metricet' ); ?></dt><dd><?php echo esc_html( wp_date( get_option( 'date_format' ), (int) $c['connected_at'] ) ); ?></dd>
							<dt><?php esc_html_e( 'Plan', 'metricet' ); ?></dt><dd data-metricet-plan-text>…</dd>
						</dl>
						<div class="mtp-save"><a class="mtp-btn mtp-btn-ghost" href="https://www.metricet.com/contact" target="_blank" rel="noopener"><?php esc_html_e( 'Support', 'metricet' ); ?></a></div>
					</div>

					<div class="mtp-card mtp-pad mtp-danger">
						<h2 class="mtp-card-title"><?php esc_html_e( 'Disconnect', 'metricet' ); ?></h2>
						<p class="mtp-hint"><?php esc_html_e( 'Visits stop being recorded. Numbers already in Metricet stay there.', 'metricet' ); ?></p>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm(<?php echo esc_attr( wp_json_encode( __( 'Disconnect from Metricet? Visits will stop being recorded.', 'metricet' ) ) ); ?>);">
							<input type="hidden" name="action" value="metricet_disconnect">
							<?php wp_nonce_field( 'metricet_disconnect' ); ?>
							<?php submit_button( __( 'Disconnect', 'metricet' ), 'mtp-btn mtp-btn-danger', 'submit', false ); ?>
						</form>
					</div>
				</div>
			</div>
		</div>
		<?php
		$this->close();
	}

	/** Not connected yet: what Metricet is, how connecting works, the button, and the paste-a-key fallback. */
	private function render_connect() {
		$this->open( __( 'Connect to Metricet', 'metricet' ), null );
		if ( ! current_user_can( 'manage_options' ) ) {
			echo '<div class="mtp-body"><div class="mtp-card mtp-pad"><p>' . esc_html__( 'An administrator needs to connect this site to Metricet first.', 'metricet' ) . '</p></div></div>';
			$this->close();
			return;
		}
		$base      = Metricet_Api_Client::base();
		$steps     = array(
			array(
				__( 'Click "Connect to Metricet"', 'metricet' ),
				__( 'The button just below. You go to the Metricet page in this same tab.', 'metricet' ),
				'<rect x="40" y="20" width="140" height="64" rx="10" class="f-surface"/><rect x="58" y="36" width="70" height="8" rx="4" class="f-line"/><rect x="58" y="52" width="104" height="18" rx="9" class="f-accent"/><path d="M150 66l14 10-6 1.5 3.5 7-3 1.5-3.5-7-5 3.5z" class="f-ink"/>',
			),
			array(
				__( 'Log in to Metricet', 'metricet' ),
				__( 'With your mobile number and a text-message code. No account yet? You sign up on the same page.', 'metricet' ),
				'<rect x="62" y="10" width="96" height="86" rx="12" class="f-surface"/><rect x="76" y="20" width="68" height="7" rx="3.5" class="f-line"/><rect x="74" y="36" width="72" height="14" rx="5" class="f-canvas"/><rect x="74" y="58" width="15" height="15" rx="4" class="f-soft"/><rect x="93" y="58" width="15" height="15" rx="4" class="f-soft"/><rect x="112" y="58" width="15" height="15" rx="4" class="f-soft"/><rect x="131" y="58" width="15" height="15" rx="4" class="f-canvas"/><rect x="74" y="79" width="72" height="10" rx="5" class="f-accent"/>',
			),
			array(
				__( 'Confirm or create this site', 'metricet' ),
				__( 'If this site is already in your Metricet account, confirm it and its past numbers stay. If not, it is created for you.', 'metricet' ),
				'<rect x="34" y="18" width="152" height="68" rx="10" class="f-surface"/><circle cx="58" cy="42" r="10" class="f-soft"/><rect x="76" y="36" width="80" height="7" rx="3.5" class="f-line"/><rect x="76" y="48" width="50" height="6" rx="3" class="f-canvas"/><rect x="50" y="64" width="120" height="12" rx="6" class="f-accent"/>',
			),
			array(
				__( 'Turn on "Send visits"', 'metricet' ),
				__( 'Back here, on the settings page. Until you do, nothing is collected: this is your permission.', 'metricet' ),
				'<rect x="40" y="26" width="140" height="52" rx="10" class="f-surface"/><rect x="56" y="44" width="60" height="7" rx="3.5" class="f-line"/><rect x="56" y="56" width="40" height="6" rx="3" class="f-canvas"/><rect x="132" y="40" width="34" height="20" rx="10" class="f-accent"/><circle cx="156" cy="50" r="7" class="f-white"/>',
			),
			array(
				__( 'See your numbers here', 'metricet' ),
				__( 'A few minutes later the first visits show up in this dashboard.', 'metricet' ),
				'<rect x="30" y="16" width="160" height="72" rx="10" class="f-surface"/><path d="M44 72 C70 60, 84 66, 104 52 S140 42, 176 30 V80 H44Z" class="f-soft"/><path d="M44 72 C70 60, 84 66, 104 52 S140 42, 176 30" class="s-accent"/><circle cx="176" cy="30" r="12" class="f-good"/><path d="M170.5 30.5l3.6 3.6 6.4-7" class="s-white"/>',
			),
		);
		$key_steps = array(
			/* translators: %s: Metricet address */
			sprintf( __( 'Log in to the Metricet panel at %s.', 'metricet' ), '<a href="' . esc_url( $base . '/panel' ) . '" target="_blank" rel="noopener" dir="ltr">' . esc_html( (string) wp_parse_url( $base, PHP_URL_HOST ) ) . '</a>' ),
			esc_html__( 'Open "Sites" and press "Tracking code" next to this site. (No site for it yet? Add it there first.)', 'metricet' ),
			esc_html__( 'At the bottom of that page, in "WordPress plugin", press "Create plugin key".', 'metricet' ),
			esc_html__( 'Copy the key (it starts with mtk_), paste it below and press "Connect with this key".', 'metricet' ),
		);
		?>
		<div class="mtp-body metricet-connect">
			<?php if ( Metricet_Options::is_disconnected_remotely() ) : ?>
				<div class="mtp-alert is-warn"><?php esc_html_e( 'This site was disconnected from Metricet (the key was removed in the Metricet panel, or the site was deleted).', 'metricet' ); ?></div>
			<?php endif; ?>

			<div class="mtp-card mtp-pad mtp-intro">
				<h2><?php esc_html_e( 'Connect this WordPress to Metricet', 'metricet' ); ?></h2>
				<p class="mtp-lead"><?php esc_html_e( 'Five short steps, about a minute. This is the whole way:', 'metricet' ); ?></p>
				<ol class="mtp-timeline">
					<?php foreach ( $steps as $i => $s ) : ?>
						<li class="mtp-tl-step">
							<span class="mtp-tl-num"><?php echo esc_html( number_format_i18n( $i + 1 ) ); ?></span>
							<span class="mtp-step-art" aria-hidden="true"><svg viewBox="0 0 220 104"><?php echo $s[2]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG above. ?></svg></span>
							<h3><?php echo esc_html( $s[0] ); ?></h3>
							<p><?php echo esc_html( $s[1] ); ?></p>
						</li>
					<?php endforeach; ?>
				</ol>
			</div>

			<h2 class="mtp-ways-title"><?php esc_html_e( 'Two ways to connect; pick one', 'metricet' ); ?></h2>
			<div class="mtp-ways">
				<div class="mtp-card mtp-pad mtp-way is-main">
					<span class="mtp-way-tag"><?php esc_html_e( 'Way 1 · recommended', 'metricet' ); ?></span>
					<h3><?php esc_html_e( 'Connect with one click', 'metricet' ); ?></h3>
					<p><?php esc_html_e( 'You log in to Metricet, confirm this site, and come straight back here. Steps 1 to 3 above happen on their own.', 'metricet' ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mtp-acts">
						<input type="hidden" name="action" value="metricet_connect">
						<?php wp_nonce_field( 'metricet_connect' ); ?>
						<?php submit_button( __( 'Connect to Metricet', 'metricet' ), 'mtp-btn mtp-btn-primary mtp-btn-lg hero', 'submit', false ); ?>
					</form>
					<p class="mtp-hint"><?php esc_html_e( 'No account? You sign up on the same page with your mobile number.', 'metricet' ); ?></p>
				</div>
				<div class="mtp-card mtp-pad mtp-way">
					<span class="mtp-way-tag"><?php esc_html_e( 'Way 2 · with a connection key', 'metricet' ); ?></span>
					<h3><?php esc_html_e( 'Bring a key from your Metricet panel', 'metricet' ); ?></h3>
					<p><?php esc_html_e( 'Useful if the button does not work for you, or someone else manages your Metricet account.', 'metricet' ); ?></p>
					<ol class="mtp-keysteps">
						<?php foreach ( $key_steps as $k ) : ?>
							<li>
							<?php
							echo wp_kses(
								$k,
								array(
									'a' => array(
										'href'   => true,
										'target' => true,
										'rel'    => true,
										'dir'    => true,
									),
								)
							);
							?>
								</li>
						<?php endforeach; ?>
					</ol>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mtp-keybox">
						<input type="hidden" name="action" value="metricet_paste_key">
						<?php wp_nonce_field( 'metricet_paste_key' ); ?>
						<label class="screen-reader-text" for="metricet_key"><?php esc_html_e( 'Plugin key from the Metricet panel (tracking code page)', 'metricet' ); ?></label>
						<input type="text" id="metricet_key" name="metricet_key" dir="ltr" autocomplete="off" spellcheck="false" placeholder="mtk_…">
						<?php submit_button( __( 'Connect with this key', 'metricet' ), 'mtp-btn mtp-btn-ghost', 'submit', false ); ?>
					</form>
				</div>
			</div>

			<div class="mtp-card mtp-pad mtp-help">
				<div>
					<h3><?php esc_html_e( 'Need more help?', 'metricet' ); ?></h3>
					<p><?php esc_html_e( 'Tell us where you are stuck and we will walk you through it.', 'metricet' ); ?></p>
				</div>
				<a class="mtp-btn mtp-btn-ghost" href="<?php echo esc_url( $base . '/contact' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Contact Metricet', 'metricet' ); ?></a>
			</div>
			<p class="mtp-hint mtp-privacy"><?php esc_html_e( 'Metricet is an external service: connecting sends this site\'s address to metricet.com.', 'metricet' ); ?>
				<a href="https://www.metricet.com/privacy-policy" target="_blank" rel="noopener"><?php esc_html_e( 'Privacy policy', 'metricet' ); ?></a></p>
				<?php // A terms-of-service link goes here once metricet.com has that page (wordpress-plugin/docs/wordpress-plugin-tasks.md WP-51). ?>
		</div>
		<?php
		$this->close();
	}

	public function save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'metricet' ), 403 );
		}
		check_admin_referer( 'metricet_save_settings' );

		$known    = array_keys( wp_roles()->get_names() );
		$excluded = isset( $_POST['excluded_roles'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['excluded_roles'] ) ) : array();
		$viewers  = isset( $_POST['viewer_roles'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['viewer_roles'] ) ) : array();

		$changes = array(
			'excluded_roles' => array_values( array_intersect( $excluded, $known ) ),
			'viewer_roles'   => array_values( array_diff( array_intersect( $viewers, $known ), array( 'administrator' ) ) ),
		);
		if ( isset( $_POST['currency_unit'] ) ) {
			$unit = sanitize_text_field( wp_unslash( $_POST['currency_unit'] ) );
			if ( Metricet_Currency::AUTO === $unit || isset( Metricet_Currency::UNITS[ $unit ] ) ) {
				$changes['currency_unit'] = $unit;
			}
		}
		Metricet_Options::update_settings( $changes );
		Metricet_Connect::notice( 'success', __( 'Settings saved.', 'metricet' ) );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SETTINGS_SLUG ) );
		exit;
	}

	// ---------------------------------------------------------------- AJAX

	public function ajax_summary() {
		$this->ajax_guard( false );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- checked in ajax_guard.
		$range = isset( $_GET['range'] ) ? sanitize_key( wp_unslash( $_GET['range'] ) ) : '7d';
		$from  = isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '';
		$to    = isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '';
		$force = ! empty( $_GET['force'] );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$client = new Metricet_Api_Client();
		$status = $client->status();
		$data   = $client->summary( $range, false, $from, $to, $force );

		if ( is_wp_error( $data ) ) {
			wp_send_json_error(
				array(
					'code'    => $data->get_error_code(),
					'message' => $data->get_error_message(),
				),
				'metricet_premium_required' === $data->get_error_code() ? 403 : 200
			);
		}
		wp_send_json_success(
			array(
				'summary' => $data,
				'status'  => is_wp_error( $status ) ? null : self::public_status( $status ),
			)
		);
	}

	public function ajax_refresh_status() {
		$this->ajax_guard( false );
		$status = ( new Metricet_Api_Client() )->status( true );
		Metricet_Options::flush_cache();
		if ( is_wp_error( $status ) ) {
			wp_send_json_error(
				array(
					'code'    => $status->get_error_code(),
					'message' => $status->get_error_message(),
				)
			);
		}
		wp_send_json_success( array( 'status' => self::public_status( $status ) ) );
	}

	public function ajax_embed_token() {
		$this->ajax_guard( false );
		$page  = isset( $_POST['page'] ) ? sanitize_key( wp_unslash( $_POST['page'] ) ) : 'dashboard'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in ajax_guard.
		$page  = in_array( $page, self::EMBED_PAGES, true ) ? $page : 'dashboard';
		$token = ( new Metricet_Api_Client() )->embed_token( $page, self::wp_user_hash() );
		if ( is_wp_error( $token ) || empty( $token['url'] ) || ! self::is_api_url( $token['url'] ) ) {
			wp_send_json_error( array( 'message' => is_wp_error( $token ) ? $token->get_error_message() : '' ) );
		}
		wp_send_json_success( array( 'url' => esc_url_raw( $token['url'] ) ) );
	}

	public function ajax_health() {
		$this->ajax_guard( true );
		$result = ( new Metricet_Health() )->run( true );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		wp_send_json_success( $result );
	}

	public function ajax_toggle() {
		$this->ajax_guard( true );
		$field = isset( $_POST['field'] ) ? sanitize_key( wp_unslash( $_POST['field'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in ajax_guard.
		if ( ! in_array( $field, array( 'heatmap_enabled', 'recording_enabled' ), true ) ) {
			wp_send_json_error( array( 'message' => '' ), 400 );
		}
		$on     = ! empty( $_POST['on'] ) && '0' !== $_POST['on']; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$result = ( new Metricet_Api_Client() )->settings( array( $field => $on ? '1' : '0' ) );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				array(
					'code'    => $result->get_error_code(),
					'message' => $result->get_error_message(),
				)
			);
		}
		wp_send_json_success( $result );
	}

	/** Viewer (or admin for $admin_only) with a valid nonce, or a JSON 403. */
	private function ajax_guard( $admin_only ) {
		if ( ! check_ajax_referer( 'metricet_ajax', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session expired. Reload the page.', 'metricet' ) ), 403 );
		}
		$allowed = $admin_only ? current_user_can( 'manage_options' ) : Metricet_Options::current_user_can_view();
		if ( ! $allowed ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'metricet' ) ), 403 );
		}
		if ( ! Metricet_Options::is_connected() ) {
			wp_send_json_error(
				array(
					'code'    => 'metricet_not_connected',
					'message' => __( 'This site is not connected to Metricet yet.', 'metricet' ),
				)
			);
		}
	}

	// ---------------------------------------------------------------- helpers

	/** The parts of /status the browser needs; never the key or tokens. */
	public static function public_status( array $status ) {
		return array(
			'plan'        => isset( $status['plan'] ) ? $status['plan'] : array(),
			'features'    => isset( $status['features'] ) ? $status['features'] : array(),
			'usage'       => isset( $status['usage'] ) ? $status['usage'] : array(),
			'settings'    => isset( $status['settings'] ) ? $status['settings'] : array(),
			'upgrade_url' => isset( $status['upgrade_url'] ) && self::is_api_url( $status['upgrade_url'] ) ? esc_url_raw( $status['upgrade_url'] ) : '',
			'stale'       => ! empty( $status['stale'] ),
		);
	}

	/** Only Metricet URLs may become iframe sources or links. */
	public static function is_api_url( $url ) {
		$api = wp_parse_url( Metricet_Api_Client::base() );
		$got = wp_parse_url( (string) $url );
		if ( ! $api || ! $got || empty( $got['host'] ) ) {
			return false;
		}
		$host = strtolower( $got['host'] );
		$base = strtolower( $api['host'] );
		// www.metricet.com and metricet.com are the same service.
		$strip = function ( $h ) {
			return 0 === strpos( $h, 'www.' ) ? substr( $h, 4 ) : $h;
		};
		return $strip( $host ) === $strip( $base )
			&& ( isset( $got['port'] ) ? $got['port'] : null ) === ( isset( $api['port'] ) ? $api['port'] : null )
			&& in_array( isset( $got['scheme'] ) ? $got['scheme'] : '', array( 'http', 'https' ), true );
	}

	/** The scheme://host[:port] of the Metricet API: the only origin postMessage is accepted from. */
	public static function api_origin() {
		$p = wp_parse_url( Metricet_Api_Client::base() );
		return $p ? $p['scheme'] . '://' . $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' ) : '';
	}

	/** A stable, non-reversible id for the WordPress user, for Metricet's logs. */
	public static function wp_user_hash() {
		return substr( hash_hmac( 'sha256', (string) get_current_user_id(), wp_salt( 'auth' ) ), 0, 32 );
	}

	public static function full_url( $view = null ) {
		return add_query_arg(
			array_filter(
				array(
					'page' => self::FULL_SLUG,
					'view' => $view,
				)
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Opens a plugin page: the shared header with the plan badge and the tabs.
	 *
	 * @param string      $title Page title (screen readers; notices go after the header).
	 * @param string|null $tab   Current tab, or null when not connected (no tabs).
	 * @param string      $extra Extra class on the wrap.
	 */
	private function open( $title, $tab = null, $extra = '' ) {
		echo '<div class="wrap metricet-wrap ' . esc_attr( $extra ) . '"><div class="mtp-app">';
		echo '<h1 class="screen-reader-text">' . esc_html( $title ) . '</h1>';
		$connected = Metricet_Options::is_connected();
		$tabs      = array(
			'summary'  => array( __( 'Summary', 'metricet' ), add_query_arg( array( 'page' => self::SUMMARY_SLUG ), admin_url( 'admin.php' ) ), '<path d="M4 19V5M4 19h16M8 15l4-4 3 3 5-6"/>' ),
			'full'     => array( __( 'Full dashboard', 'metricet' ), self::full_url(), '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 9h18M9 20V9"/>' ),
			'settings' => array( __( 'Settings', 'metricet' ), add_query_arg( array( 'page' => self::SETTINGS_SLUG ), admin_url( 'admin.php' ) ), '<path d="M4 7h10M18 7h2M4 17h2M10 17h10"/><circle cx="16" cy="7" r="2"/><circle cx="8" cy="17" r="2"/>' ),
		);
		if ( ! current_user_can( 'manage_options' ) ) {
			unset( $tabs['settings'] );
		}
		?>
		<div class="mtp-head">
			<div class="mtp-head-row">
				<span class="mtp-logo"><svg viewBox="0 0 32 32" aria-hidden="true"><rect width="32" height="32" rx="9" class="f-accent"/><path d="M8 21.5V13l5 5.5 6-8 5 6.5v4.5" fill="none" stroke="#fff" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/></svg><?php esc_html_e( 'Metricet', 'metricet' ); ?></span>
				<?php if ( $connected ) : ?>
					<span class="mtp-site"><span class="mtp-dot" aria-hidden="true"></span><bdi><?php echo esc_html( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ); ?></bdi></span>
				<?php endif; ?>
				<?php
				if ( $connected ) {
					self::plan_header(); // WP-102: plan and buy button on every page.
				}
				?>
				<span class="mtp-spacer"></span>
				<?php if ( $connected ) : ?>
					<a class="mtp-btn mtp-btn-ghost" href="<?php echo esc_url( Metricet_Api_Client::base() . '/panel' ); ?>" target="_blank" rel="noopener"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"/></svg><?php esc_html_e( 'Open in Metricet', 'metricet' ); ?></a>
				<?php endif; ?>
			</div>
			<?php if ( $connected && $tab ) : ?>
				<nav class="mtp-tabs" aria-label="<?php esc_attr_e( 'Metricet', 'metricet' ); ?>">
					<?php foreach ( $tabs as $key => $t ) : ?>
						<a class="mtp-tab" href="<?php echo esc_url( $t[1] ); ?>" <?php echo $key === $tab ? 'aria-current="page"' : ''; ?>><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><?php echo $t[2]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG above. ?></svg><?php echo esc_html( $t[0] ); ?></a>
					<?php endforeach; ?>
				</nav>
			<?php endif; ?>
		</div>
		<hr class="wp-header-end">
		<?php
	}

	/**
	 * The plan, always visible in the header, and for a free site a button
	 * straight to buying (WP-102). Drawn from the last /status the plugin
	 * kept, so it shows on every page without waiting; admin.js refreshes it,
	 * and fetches it when there is no copy yet.
	 */
	private static function plan_header() {
		$cached = get_transient( Metricet_Options::cache_key( 'status' ) );
		if ( ! is_array( $cached ) ) {
			$cached = get_transient( Metricet_Options::cache_key( 'status' ) . '_stale' );
		}
		$status  = is_array( $cached ) ? self::public_status( $cached ) : null;
		$plan    = $status ? $status['plan'] : array();
		$premium = ! empty( $plan['is_premium'] );
		$days    = isset( $plan['days_remaining'] ) ? (int) $plan['days_remaining'] : null;
		$url     = $status ? $status['upgrade_url'] : '';

		if ( ! $status ) {
			echo '<span class="mtp-badge is-plan" data-metricet-planbadge data-pending hidden></span>';
		} elseif ( $premium ) {
			$name  = ! empty( $plan['name'] ) ? $plan['name'] : __( 'Premium', 'metricet' );
			$label = null === $days ? $name : sprintf( /* translators: 1: plan name, 2: days */ __( '%1$s · %2$s days left', 'metricet' ), $name, number_format_i18n( $days ) );
			echo '<span class="mtp-badge is-premium" data-metricet-planbadge>★ ' . esc_html( $label ) . '</span>';
		} else {
			echo '<span class="mtp-badge is-free" data-metricet-planbadge>' . esc_html__( 'Free plan', 'metricet' ) . '</span>';
		}

		$show  = $status && $url && ( ! $premium || ( null !== $days && $days <= 7 ) );
		$label = $premium ? __( 'Renew', 'metricet' ) : __( 'Buy premium', 'metricet' );
		printf(
			'<a class="mtp-btn mtp-btn-buy" data-metricet-buy href="%1$s" target="_blank" rel="noopener"%2$s>%3$s%4$s</a>',
			esc_url( $url ? $url : '#' ),
			$show ? '' : ' hidden',
			'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 7l4 4 5-7 5 7 4-4-2 11H5z"/></svg>',
			esc_html( $label )
		);
	}

	private function close() {
		echo '</div></div>';
	}

	/**
	 * A "?" that explains a number. Hover, keyboard focus or a tap opens it.
	 *
	 * @param string      $text  Explanation.
	 * @param string|null $title Bold first line.
	 */
	private static function tip( $text, $title = null ) {
		echo '<span class="mtp-tip"><button type="button" aria-label="' . esc_attr__( 'What does this mean?', 'metricet' ) . '">؟</button><span class="mtp-tip-body" role="tooltip">';
		if ( $title ) {
			echo '<b>' . esc_html( $title ) . '</b>';
		}
		echo esc_html( $text ) . '</span></span>';
	}

	private static function lock_icon() {
		return '<svg class="mtp-ico-lock" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg>';
	}

	private static function check_icon() {
		return '<svg class="mtp-ico-check" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>';
	}

	/** Strings for admin.js, translated in PHP. */
	private static function js_strings() {
		return array(
			'visits'        => __( 'Visits', 'metricet' ),
			'visitors'      => __( 'Visitors', 'metricet' ),
			'pageviews'     => __( 'Page views', 'metricet' ),
			'online'        => __( 'Online now', 'metricet' ),
			'bounce'        => __( 'Bounce rate', 'metricet' ),
			'duration'      => __( 'Avg. visit', 'metricet' ),
			'vsPrevious'    => __( 'vs. previous period', 'metricet' ),
			'noData'        => __( 'No visits yet.', 'metricet' ),
			'stale'         => __( 'Metricet is not answering; showing the last numbers we have.', 'metricet' ),
			'error'         => __( 'Could not load numbers from Metricet.', 'metricet' ),
			'free'          => __( 'Free plan', 'metricet' ),
			'premium'       => __( 'Premium', 'metricet' ),
			/* translators: 1: page views used today, 2: daily limit */
			'usageFree'     => __( '%1$s of %2$s visits today', 'metricet' ),
			'unlimited'     => __( 'No visit limit', 'metricet' ),
			'blocked'       => __( 'Today\'s free limit is reached; new visits are not recorded until tomorrow.', 'metricet' ),
			'upgrade'       => __( 'Upgrade', 'metricet' ),
			'locked'        => __( 'Premium feature', 'metricet' ),
			'openFull'      => __( 'Full dashboard', 'metricet' ),
			'notConnected'  => __( 'Connect this site to Metricet to see its numbers here.', 'metricet' ),
			'connect'       => __( 'Connect', 'metricet' ),
			/* translators: %s: minutes until the change reaches the site */
			'saved'         => __( 'Saved. It can take up to %s minutes to apply on your site.', 'metricet' ),
			/* translators: %s: date and time of the last check */
			'healthChecked' => __( 'Last checked: %s', 'metricet' ),
			'toggleLocked'  => __( 'Heatmaps and session recordings are part of Metricet premium.', 'metricet' ),
			'refreshed'     => __( 'Plan status updated.', 'metricet' ),
			'whatIsThis'    => __( 'What does this mean?', 'metricet' ),
			'tipVisits'     => __( 'Each time someone comes to the site is one visit, however many pages they see. Coming back after 30 minutes of nothing starts a new visit.', 'metricet' ),
			'tipVisitors'   => __( 'Different people (strictly: different browsers). Someone who comes three times is one visitor and three visits.', 'metricet' ),
			'tipPageviews'  => __( 'All pages opened. Many pages per visit means people look around your site.', 'metricet' ),
			'tipBounce'     => __( 'Visits that saw one page and left. Lower is better; under 50% is good for a shop.', 'metricet' ),
			'tipUsage'      => __( 'The free plan records a set number of page views a day. After that, new visits are not recorded until tomorrow.', 'metricet' ),
			/* translators: %s: the number in the previous period */
			'prevValue'     => __( 'Previous period: %s', 'metricet' ),
			/* translators: %s: page views per visit, e.g. 2.7 */
			'perVisit'      => __( '%s pages per visit', 'metricet' ),
			/* translators: %s: average visit length, mm:ss */
			'avgVisit'      => __( 'Average visit %s', 'metricet' ),
			'onlineNote'    => __( 'right now', 'metricet' ),
			'vsDayBefore'   => __( 'vs. the day before', 'metricet' ),
			'chartToday'    => __( 'The day-by-day chart starts from the 7-day range.', 'metricet' ),
			'chartLabel'    => __( 'Visits per day', 'metricet' ),
			/* translators: 1: number of visits, 2: share, e.g. 42% */
			'rowVisits'     => __( '%1$s visits, %2$s of all', 'metricet' ),
			/* translators: 1: first day, 2: last day */
			'period'        => __( '%1$s to %2$s', 'metricet' ),
			/* translators: %s: time */
			'updated'       => __( 'Updated at %s', 'metricet' ),
			/* translators: %s: days left */
			'premiumDays'   => __( 'Premium, %s days left', 'metricet' ),
			/* translators: 1: plan name, 2: days */
			'planDays'      => __( '%1$s · %2$s days left', 'metricet' ),
			'buyPremium'    => __( 'Buy premium', 'metricet' ),
			'renew'         => __( 'Renew', 'metricet' ),
			'hOk'           => __( 'Everything works', 'metricet' ),
			'hNoData'       => __( 'No visits yet', 'metricet' ),
			'hOff'          => __( 'Tracking is off', 'metricet' ),
			'hCapped'       => __( 'Today\'s free limit is reached', 'metricet' ),
			'hUnknown'      => __( 'Could not check right now', 'metricet' ),
			'hStopped'      => __( 'Visits have stopped', 'metricet' ),
			'hDuplicate'    => __( 'The tracking code is on the page twice', 'metricet' ),
			'cSnippet'      => __( 'The tracking code is on your home page', 'metricet' ),
			'cNoSnippet'    => __( 'The tracking code was not found on your home page (clear your cache)', 'metricet' ),
			'cDuplicate'    => __( 'Another copy of the code is in your theme', 'metricet' ),
			'cUnreachable'  => __( 'WordPress could not open your home page to check it', 'metricet' ),
			/* translators: %s: date and time */
			'cLastVisit'    => __( 'Last visit: %s', 'metricet' ),
			'prevMonth'     => __( 'Previous month', 'metricet' ),
			'nextMonth'     => __( 'Next month', 'metricet' ),
			'thisMonth'     => __( 'This month', 'metricet' ),
			'lastMonth'     => __( 'Last month', 'metricet' ),
			'pickStart'     => __( 'Pick the first day', 'metricet' ),
			'pickEnd'       => __( 'Now pick the last day', 'metricet' ),
			'rangeTooLong'  => __( 'A range can be at most one year', 'metricet' ),
			'apply'         => __( 'Apply', 'metricet' ),
			'cancel'        => __( 'Cancel', 'metricet' ),
			'customRange'   => __( 'Custom range', 'metricet' ),
			'vsHourBefore'  => __( 'vs. the hour before', 'metricet' ),
			'vsWeekBefore'  => __( 'vs. the week before', 'metricet' ),
			'chartHourly'   => __( 'The hourly chart fills in as the day goes on.', 'metricet' ),
			'justRefreshed' => __( 'refreshed a moment ago; showing that copy', 'metricet' ),
			'jMonths'       => array( _x( 'Farvardin', 'Jalali month', 'metricet' ), _x( 'Ordibehesht', 'Jalali month', 'metricet' ), _x( 'Khordad', 'Jalali month', 'metricet' ), _x( 'Tir', 'Jalali month', 'metricet' ), _x( 'Mordad', 'Jalali month', 'metricet' ), _x( 'Shahrivar', 'Jalali month', 'metricet' ), _x( 'Mehr', 'Jalali month', 'metricet' ), _x( 'Aban', 'Jalali month', 'metricet' ), _x( 'Azar', 'Jalali month', 'metricet' ), _x( 'Dey', 'Jalali month', 'metricet' ), _x( 'Bahman', 'Jalali month', 'metricet' ), _x( 'Esfand', 'Jalali month', 'metricet' ) ),
			'jWeekdays'     => array( _x( 'Sa', 'weekday, short', 'metricet' ), _x( 'Su', 'weekday, short', 'metricet' ), _x( 'Mo', 'weekday, short', 'metricet' ), _x( 'Tu', 'weekday, short', 'metricet' ), _x( 'We', 'weekday, short', 'metricet' ), _x( 'Th', 'weekday, short', 'metricet' ), _x( 'Fr', 'weekday, short', 'metricet' ) ),
		);
	}
}
