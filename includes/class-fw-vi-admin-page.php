<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * Unyson+ → Visitor Insights.
 *
 * One page whose `tab` picks the view, drawn inside the shared admin app
 * frame (FW_VI_App: a grouped sidebar, a top bar, the WordPress menu folded),
 * as SEO, the CRM and Membership are. A submenu of `fw-extensions` placed
 * through `fw_unysonplus_admin_submenu_order` — or a top-level menu for people
 * who may view the reports but not reach the Unyson+ menu; actions on
 * `load-{hook}` then a redirect; settings rendered by the options framework;
 * charts are inline SVG.
 *
 * Opening any tab first folds pending buffer files into the tables, so the
 * numbers are current even when WP-Cron is not.
 */
class FW_VI_Admin_Page {

	const PARENT_SLUG = 'fw-extensions';
	const PAGE_SLUG   = 'fw-visitor-insights';
	const NONCE       = 'fw_vi_action';
	const NOTICE      = 'fw_ext_vi_notice_';
	const RANGES      = array( 7, 30, 90, 365 );

	/** @var FW_Extension_Visitor_Insights */
	private $ext;

	/** @var string|null */
	private $hook = null;

	/**
	 * @param FW_Extension_Visitor_Insights $ext
	 */
	public function __construct( $ext ) {
		$this->ext = $ext;

		add_action( 'admin_menu', array( $this, '_action_admin_menu' ), 30 );
		add_filter( 'fw_unysonplus_admin_submenu_order', array( $this, '_filter_submenu_order' ) );
		add_filter( 'fw_ext_manager_settings_url', array( $this, '_filter_manager_settings_url' ), 10, 2 );
		add_action( 'admin_init', array( $this, '_redirect_manager_settings' ) );
	}

	/* ---------------------------------------------------------------------- *
	 * Menu, URLs, assets
	 * ---------------------------------------------------------------------- */

	/**
	 * @internal
	 */
	public function _action_admin_menu() {
		if ( ! FW_VI_Settings::can_view() ) {
			return;
		}

		$cap = (string) apply_filters( 'fw_ext_visitor_insights_view_cap', 'manage_options' );

		// Visitor Insights is an analytics dashboard you visit, not a tool you configure,
		// so it sits at the TOP LEVEL for everyone, beside the other apps - not inside the
		// Unyson+ (developer / site-config) menu. Previously admins saw it as a Unyson+
		// submenu.
		$this->hook = add_menu_page( __( 'Visitor Insights', 'fw' ), __( 'Visitor Insights', 'fw' ), $cap, self::PAGE_SLUG, array( $this, 'render_page' ), 'dashicons-chart-area', 29 );

		if ( $this->hook ) {
			FW_VI_App::app()->attach( $this->hook );
			add_action( 'load-' . $this->hook, array( $this, '_action_load' ) );
			add_action( 'admin_enqueue_scripts', array( $this, '_action_enqueue' ) );
		}
	}

	/**
	 * @internal
	 */
	public function _filter_submenu_order( $order ) {
		if ( ! in_array( self::PAGE_SLUG, (array) $order, true ) ) {
			$order[] = self::PAGE_SLUG;
		}

		return $order;
	}

	/**
	 * @internal
	 */
	public function _filter_manager_settings_url( $url, $name ) {
		return 'visitor-insights' === $name ? self::url( 'settings' ) : $url;
	}

	/**
	 * @internal
	 */
	public function _redirect_manager_settings() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- a read-only redirect
		if ( isset( $_GET['page'], $_GET['sub-page'], $_GET['extension'] )
			&& 'fw-extensions' === $_GET['page'] && 'extension' === $_GET['sub-page'] && 'visitor-insights' === $_GET['extension']
			&& 'GET' === strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) ) {
			wp_safe_redirect( self::url( 'settings' ) );
			exit;
		}
		// phpcs:enable
	}

	/**
	 * @param string $tab
	 * @param array  $args
	 *
	 * @return string
	 */
	public static function url( $tab = '', array $args = array(), $period = null ) {
		$url = admin_url( 'admin.php?page=' . self::PAGE_SLUG );

		if ( '' !== $tab && 'overview' !== $tab ) {
			$args['tab'] = $tab;
		}

		// Links keep the period on screen (the old `days` argument callers
		// still pass is replaced by it), unless a period is given.
		if ( $period || FW_VI_Reports::period() ) {
			unset( $args['days'], $args['from'], $args['to'] );
			$args = array_merge( $args, FW_VI_Reports::period_args( $period ) );
		}

		return $args ? add_query_arg( $args, $url ) : $url;
	}

	/**
	 * @return string
	 */
	private function tab() {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		// The one-page view is reached from a page, not from the sidebar.
		return in_array( $tab, array_merge( FW_VI_App::views(), array( 'page' ) ), true ) ? $tab : 'overview';
	}

	/**
	 * @return int
	 */
	private function days() {
		if ( ! FW_VI_Reports::period() ) {
			FW_VI_Reports::use_period( FW_VI_Reports::from_request() );
		}

		return FW_VI_Reports::period()['days'];
	}

	/**
	 * @internal
	 */
	public function _action_enqueue( $hook ) {
		if ( $hook !== $this->hook ) {
			return;
		}

		$ver = $this->ext->manifest->get_version();

		if ( 'settings' === $this->tab() ) {
			fw()->backend->enqueue_options_static( $this->ext->get_settings_options() );
		}

		wp_enqueue_style( 'fw-vi-admin', $this->ext->get_uri( '/static/css/admin.css' ), array(), $ver );

		if ( 'recordings' === $this->tab() && isset( $_GET['sid'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			FW_VI_Recordings::enqueue_player( $this->ext );
		}
		wp_enqueue_script( 'fw-vi-admin', $this->ext->get_uri( '/static/js/admin/admin.js' ), array(), $ver, true );

		if ( 'map' === $this->tab() ) {
			wp_enqueue_script( 'fw-vi-map', $this->ext->get_uri( '/static/js/admin/visitor-map.js' ), array(), $ver, true );
		}
		wp_localize_script( 'fw-vi-admin', 'UPVIA', array(
			'live'  => esc_url_raw( rest_url( FW_VI_REST::NS . '/live' ) ),
			'nonce' => wp_create_nonce( 'wp_rest' ),
			'l10n'  => array(
				'reach'     => __( 'Reached by', 'fw' ),
				'time'      => __( 'Avg time in view', 'fw' ),
				'section'   => __( 'Section', 'fw' ),
				'none'      => __( 'No data for this page, device and period yet.', 'fw' ),
				'views'     => __( '%s page views', 'fw' ),
				'low'       => __( 'Under 100 page views: too few for a reliable map, so read it with care.', 'fw' ),
				'missing'   => __( '%s clicks landed on elements that are no longer on this page.', 'fw' ),
				'noSection' => __( 'This page has no builder sections.', 'fw' ),
				'visitors'  => __( 'page views in the last 5 minutes', 'fw' ),
				'quiet'     => __( 'Nobody right now.', 'fw' ),
				'saveImage' => __( 'Save image', 'fw' ),
			),
		) );
	}

	/* ---------------------------------------------------------------------- *
	 * Actions
	 * ---------------------------------------------------------------------- */

	/**
	 * @internal
	 */
	public function _action_load() {
		FW_VI_Rollup::run();

		$action = isset( $_POST['fw_vi_action'] ) ? sanitize_key( wp_unslash( $_POST['fw_vi_action'] ) ) : '';

		if ( '' === $action || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		check_admin_referer( self::NONCE );

		// Goals and funnels own their actions; each returns its notice.
		foreach ( array( 'goals' => array( 'FW_VI_Goals', 'handle' ), 'funnels' => array( 'FW_VI_Funnels', 'handle' ), 'experiments' => array( 'FW_VI_Experiments', 'handle' ), 'recordings' => array( 'FW_VI_Recordings', 'handle' ), 'overview' => array( 'FW_VI_Annotations', 'handle' ) ) as $tab => $handler ) {
			$message = call_user_func( $handler, $action );

			if ( null !== $message ) {
				if ( 'experiments' === $tab ) {
					FW_VI_Cache::purge(); // the variant CSS sits in cached pages
				}
				$this->notice( 'success', esc_html( $message ) );
				$extra = ( 'experiments' === $tab && method_exists( 'FW_VI_Experiments', 'redirect_args' ) ) ? FW_VI_Experiments::redirect_args() : array();
				$this->redirect( self::url( $tab, array_merge( array( 'days' => $this->days() ), $extra ) ) );
			}
		}

		$result = FW_VI_Geo_Admin::handle( $action );
		if ( null !== $result ) {
			$this->notice( $result[0], esc_html( $result[1] ) );
			$this->redirect( self::url( 'settings' ) );
		}

		$result = FW_VI_Transfer::handle( $action );
		if ( null !== $result ) {
			$this->notice( $result[0], esc_html( $result[1] ) );
			$this->redirect( self::url( 'transfer' ) );
		}

		if ( 'save_settings' === $action ) {
			$before = (array) fw_get_db_ext_settings_option( $this->ext->get_name() );
			$values = array_merge( $before, fw_get_options_values_from_input( $this->ext->get_settings_options() ) );

			fw_set_db_ext_settings_option( $this->ext->get_name(), null, $values );
			FW_VI_Settings::flush();
			FW_VI_Collector::maybe_write_config( true );

			$this->notice( 'success', FW_VI_Cache::purge()
				? __( 'Settings saved. Your page cache was cleared, so visitors get the change straight away.', 'fw' )
				: __( 'Settings saved. If your site uses a page cache, clear it so cached pages pick up the change.', 'fw' ) );
			$this->redirect( self::url( 'settings' ) );
		}

		if ( 'remove_data' === $action ) {
			$confirm = isset( $_POST['confirm'] ) ? sanitize_text_field( wp_unslash( $_POST['confirm'] ) ) : '';

			if ( 'DELETE' !== strtoupper( $confirm ) ) {
				$this->notice( 'error', __( 'Type DELETE to confirm removing all Visitor Insights data.', 'fw' ) );
				$this->redirect( self::url( 'settings' ) );
			}

			foreach ( FW_VI_Collector::buffer_files() as $file ) {
				@unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			}

			FW_VI_Recordings::delete_all();
			FW_VI_Installer::uninstall();
			FW_VI_Installer::install();

			$this->notice( 'success', __( 'All Visitor Insights data was removed. Collection continues from now.', 'fw' ) );
			$this->redirect( self::url( 'settings' ) );
		}

		if ( 'alerts_check' === $action ) {
			$found = FW_VI_Alerts::check();
			$this->notice( $found ? 'warning' : 'success', $found
				? esc_html__( 'Yesterday:', 'fw' ) . ' ' . esc_html( implode( ' · ', wp_list_pluck( $found, 'title' ) ) )
				: esc_html__( 'Nothing unusual yesterday — no alert would be sent.', 'fw' ) );
			$this->redirect( self::url( 'settings' ) );
		}

		if ( 'digest_test' === $action ) {
			$ok = FW_VI_Digest::send( array( wp_get_current_user()->user_email ) );
			$this->notice( $ok ? 'success' : 'error', $ok ? __( 'Test email sent to you.', 'fw' ) : __( 'The email could not be sent. Check that this site can send mail.', 'fw' ) );
			$this->redirect( self::url( 'settings' ) );
		}

		$message = FW_VI_Own_Browser::handle( $action );
		if ( null !== $message ) {
			$this->notice( 'success', esc_html( $message ) );
			$this->redirect( self::url( 'settings' ) );
		}

		if ( 'retest' === $action ) {
			FW_VI_Collector::maybe_write_config( true );
			$this->notice( 'success', __( 'Collector checked.', 'fw' ) );
			$this->redirect( self::url( 'settings' ) );
		}
	}

	private function redirect( $url ) {
		wp_safe_redirect( $url );
		exit;
	}

	private function notice( $type, $message ) {
		set_transient( self::NOTICE . get_current_user_id(), array( 'type' => $type, 'message' => $message ), MINUTE_IN_SECONDS );
	}

	/* ---------------------------------------------------------------------- *
	 * Render
	 * ---------------------------------------------------------------------- */

	public function render_page() {
		if ( ! FW_VI_Settings::can_view() ) {
			wp_die( esc_html__( 'You are not allowed to view Visitor Insights.', 'fw' ) );
		}

		$tab = $this->tab();

		ob_start();
		$this->days(); // sets the period every report reads
		if ( in_array( $tab, array( 'overview', 'map', 'page', 'keywords', 'referrers', 'paths', 'outbound', 'bots', 'pages', 'heatmaps', 'goals', 'funnels', 'forms', 'search', 'frustration', 'performance' ), true ) ) {
			$this->render_range( $tab );
		}

		$bar = array(
			'crumbs'  => 'overview' === $tab ? array() : array( array( __( 'Visitor Insights', 'fw' ), self::url() ) ),
			'actions' => (string) ob_get_clean(),
			'class'   => 'fw-vi',
		);

		if ( 'page' === $tab ) {
			$detail          = isset( $_GET['pid'] ) ? FW_VI_Reports::page( absint( $_GET['pid'] ), $this->days() ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$bar['title']    = $detail ? ( '' !== $detail->title ? $detail->title : FW_VI_Keywords::show_path( $detail->path ) ) : __( 'Page', 'fw' );
			$bar['crumbs'][] = array( __( 'Pages', 'fw' ), self::url( 'pages', array( 'days' => $this->days() ) ) );
		}

		FW_VI_App::app()->open( 'page' === $tab ? 'pages' : $tab, $bar );

		$this->render_notice();
		?>
			<?php
			switch ( $tab ) {
				case 'pages':
					$this->render_pages();
					FW_VI_Visits::render_ends( $this->days() );
					break;
				case 'page':
					$this->render_page_detail();
					break;
				case 'map':
					FW_VI_Map::render( $this->days() );
					break;
				case 'paths':
					FW_VI_Visits::render( $this->days() );
					break;
				case 'outbound':
					FW_VI_Outbound::render( $this->days() );
					break;
				case 'bots':
					FW_VI_Bots::render( $this->days() );
					break;
				case 'heatmaps':
					$this->render_heatmaps();
					break;
				case 'goals':
					FW_VI_Goals::render( $this->days(), array( $this, 'form_fields' ) );
					break;
				case 'funnels':
					FW_VI_Funnels::render( $this->days(), array( $this, 'form_fields' ) );
					break;
				case 'frustration':
					FW_VI_Errors::render( $this->days() );
					break;
				case 'experiments':
					FW_VI_Experiments::render( $this->days(), array( $this, 'form_fields' ) );
					break;
				case 'forms':
					FW_VI_Form_Analytics::render( $this->days() );
					break;
				case 'search':
					FW_VI_Search::render( $this->days() );
					break;
				case 'recordings':
					FW_VI_Recordings::render( array( $this, 'form_fields' ) );
					break;
				case 'performance':
					$device = isset( $_GET['device'] ) ? sanitize_key( wp_unslash( $_GET['device'] ) ) : 'm'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
					FW_VI_Vitals::render( $this->days(), in_array( $device, array( 'd', 't', 'm' ), true ) ? $device : 'm' );
					break;
				case 'live':
					$this->render_live();
					break;
				case 'settings':
					$this->render_settings();
					break;
				case 'keywords':
					FW_VI_Keywords::render( $this->days(), isset( $_GET['path'] ) ? sanitize_text_field( wp_unslash( $_GET['path'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
					break;
				case 'referrers':
					FW_VI_Referrers::render( $this->days() );
					break;
				case 'transfer':
					FW_VI_Transfer::render( array( $this, 'form_fields' ) );
					break;
				default:
					$this->render_overview();
			}

		FW_VI_App::app()->close();
	}

	/**
	 * Nonce and action fields for a form on one of the tabs.
	 *
	 * @param string $action
	 */
	public function form_fields( $action ) {
		wp_nonce_field( self::NONCE );
		printf( '<input type="hidden" name="fw_vi_action" value="%s">', esc_attr( $action ) );
	}

	private function render_notice() {
		$key    = self::NOTICE . get_current_user_id();
		$notice = get_transient( $key );

		if ( $notice ) {
			delete_transient( $key );
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $notice['type'] ), wp_kses_post( $notice['message'] ) );
		}

		if ( get_option( 'fw_ext_vi_stale_buffer' ) > time() - 2 * DAY_IN_SECONDS && current_user_can( 'manage_options' ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Some visitor data waited more than a day to be processed and was discarded. WP-Cron may not be running on this site; reports still update whenever you open this screen.', 'fw' ) . '</p></div>';
		}
	}

	/**
	 * The date picker: a button naming the period, opening the quick picks and
	 * a calendar (static/js/admin/admin.js builds the calendar from data-picker).
	 *
	 * @param string $tab
	 */
	private function render_range( $tab ) {
		$this->days();
		$period = FW_VI_Reports::period();

		// What else the screen is filtered by stays when the period changes.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$keep = array_filter( array(
			'device' => isset( $_GET['device'] ) ? sanitize_key( wp_unslash( $_GET['device'] ) ) : '',
			'pid'    => isset( $_GET['pid'] ) ? absint( $_GET['pid'] ) : 0,
			'entry'  => isset( $_GET['entry'] ) ? absint( $_GET['entry'] ) : 0,
			'ch'     => isset( $_GET['ch'] ) ? sanitize_key( wp_unslash( $_GET['ch'] ) ) : '',
			'path'   => isset( $_GET['path'] ) ? sanitize_text_field( wp_unslash( $_GET['path'] ) ) : '',
			'mode'   => isset( $_GET['mode'] ) ? sanitize_key( wp_unslash( $_GET['mode'] ) ) : '',
		) );
		$edited = 'heatmaps' === $tab && isset( $_GET['days'] ) && 'edited' === $_GET['days'];
		// phpcs:enable

		$presets = array();
		foreach ( FW_VI_Reports::presets() as $key => $label ) {
			$presets[] = array( (string) $key, $label, self::url( $tab, $keep, FW_VI_Reports::resolve( $key ) ) );
		}
		if ( 'heatmaps' === $tab ) {
			$presets[] = array( 'edited', __( 'Since the page was last edited', 'fw' ), add_query_arg( 'days', 'edited', self::url( $tab, $keep, FW_VI_Reports::resolve( '30' ) ) ) );
		}

		global $wpdb;
		$first = FW_VI_Reports::first_day();
		$data  = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT day FROM ' . FW_VI_Installer::table( 'views' ) . ' WHERE page_id = 0 AND day >= %s', $first ) ); // phpcs:ignore WordPress.DB
		$days  = array();
		for ( $i = 0; $i < 7; $i++ ) {
			$days[] = date_i18n( 'D', strtotime( 'Sunday +' . $i . ' days' ) );
		}
		$months = array();
		for ( $i = 1; $i <= 12; $i++ ) {
			$months[] = date_i18n( 'F', mktime( 12, 0, 0, $i, 1, 2000 ) );
		}

		$config = array(
			'key'      => $edited ? 'edited' : $period['key'],
			'from'     => $period['from'],
			'to'       => $period['to'],
			'min'      => $first,
			'max'      => wp_date( 'Y-m-d' ),
			'presets'  => $presets,
			'data'     => $data,
			'url'      => self::url( $tab, $keep, FW_VI_Reports::resolve( 'custom', $period['from'], $period['to'] ) ),
			'weekDays' => $days,
			'months'   => $months,
			'firstDay' => (int) get_option( 'start_of_week', 0 ),
			'l10n'     => array(
				'apply'   => __( 'Apply', 'fw' ),
				'cancel'  => __( 'Cancel', 'fw' ),
				'prev'    => __( 'Earlier month', 'fw' ),
				'next'    => __( 'Later month', 'fw' ),
				'start'   => __( 'Pick the first day.', 'fw' ),
				'end'     => __( 'Now pick the last day, or Apply for one day.', 'fw' ),
				'hasData' => __( 'Days with visits are underlined.', 'fw' ),
				/* translators: %s: a date */
				'kept'    => sprintf( __( 'This site keeps reports from %s.', 'fw' ), date_i18n( get_option( 'date_format' ), strtotime( $first . ' 12:00:00' ) ) ),
			),
		);
		?>
		<span class="fw-vi-picker" data-picker="<?php echo esc_attr( wp_json_encode( $config ) ); ?>">
			<button type="button" class="fw-vi-picker__btn" aria-haspopup="dialog" aria-expanded="false">
				<span class="dashicons dashicons-calendar-alt" aria-hidden="true"></span>
				<span class="fw-vi-picker__label"><?php echo esc_html( $edited ? __( 'Since the page was last edited', 'fw' ) : $period['label'] ); ?></span>
				<span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
			</button>
		</span>
		<?php
	}

	private function render_empty() {
		?>
		<div class="fw-vi-empty">
			<h2><?php esc_html_e( 'No visits recorded yet', 'fw' ); ?></h2>
			<p><?php esc_html_e( 'Visitor Insights is collecting. Visits from the browser you log in with are not counted, so open your site in a private window to see the first page view appear here within a minute or two.', 'fw' ); ?></p>
			<p class="description"><?php echo esc_html( 'direct' === get_option( FW_VI_Collector::OPT_ENDPOINT ) ? __( 'Collector: direct (fast path).', 'fw' ) : __( 'Collector: REST fallback (the direct collector is not reachable on this server).', 'fw' ) ); ?></p>
		</div>
		<?php
	}

	private function render_overview() {
		$days   = $this->days();
		$totals = FW_VI_Reports::totals( $days );

		if ( ! $totals['views'] ) {
			$this->render_empty();
			return;
		}

		list( $pf, $pt ) = FW_VI_Reports::previous_range( $days );
		$prev            = FW_VI_Reports::totals_between( $pf, $pt );

		$tiles = array(
			array( __( 'Page views', 'fw' ), number_format_i18n( $totals['views'] ), FW_VI_Reports::change( $totals['views'], $prev['views'] ) ),
			array( __( 'Unique visitors', 'fw' ), number_format_i18n( $totals['uniques'] ), FW_VI_Reports::change( $totals['uniques'], $prev['uniques'] ) ),
			array( __( 'Avg time on page', 'fw' ), self::duration( $totals['engaged'] ), FW_VI_Reports::change( $totals['engaged'], $prev['engaged'] ) ),
			array( __( 'Pages viewed', 'fw' ), number_format_i18n( $totals['pages'] ), FW_VI_Reports::change( $totals['pages'], $prev['pages'] ) ),
		);

		$conv = array_sum( wp_list_pluck( FW_VI_Goals::totals( $days ), 'n' ) );
		if ( $conv ) {
			global $wpdb;
			$pconv   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(n),0) FROM ' . FW_VI_Installer::table( 'goals' ) . ' WHERE day BETWEEN %s AND %s', $pf, $pt ) ); // phpcs:ignore WordPress.DB
			$tiles[] = array( __( 'Goal completions', 'fw' ), number_format_i18n( $conv ), FW_VI_Reports::change( $conv, $pconv ) );
		}
		?>
		<div class="fw-vi-tiles">
			<?php foreach ( $tiles as $t ) : ?>
				<div class="fw-vi-tile"><span><?php echo esc_html( $t[0] ); ?></span><strong><?php echo esc_html( $t[1] ); ?></strong><?php echo isset( $t[2] ) ? wp_kses_post( $t[2] ) : ''; ?></div>
			<?php endforeach; ?>
		</div>
		<p class="fw-vi-compare-note"><?php echo esc_html( sprintf( _n( 'Changes compare with the day before.', 'Changes compare with the %d days before.', $days, 'fw' ), $days ) ); ?></p>

		<div class="fw-vi-card"><?php self::chart( FW_VI_Reports::series( $days ), FW_VI_Annotations::in_range( $days ) ); ?></div>
		<?php FW_VI_Annotations::render_form( $days, array( $this, 'form_fields' ) ); ?>
		<?php FW_VI_Segments::render( $days ); ?>

		<div class="fw-vi-card">
			<h2><?php esc_html_e( 'Top pages', 'fw' ); ?></h2>
			<?php $this->pages_table( FW_VI_Reports::top_pages( $days, 10 ) ); ?>
			<p><a href="<?php echo esc_url( self::url( 'pages', array( 'days' => $days ) ) ); ?>"><?php esc_html_e( 'All pages →', 'fw' ); ?></a></p>
		</div>
		<?php FW_VI_Export::buttons( $days ); ?>

		<div class="fw-vi-grid">
			<?php
			$labels = array(
				'ch'  => __( 'Channels', 'fw' ),
				'ref' => __( 'Referrers', 'fw' ),
				'us'  => __( 'Campaign sources', 'fw' ),
				'uc'  => __( 'Campaigns', 'fw' ),
				'dev' => __( 'Devices', 'fw' ),
				'br'  => __( 'Browsers', 'fw' ),
				'os'  => __( 'Operating systems', 'fw' ),
				'cc'  => __( 'Countries', 'fw' ),
				'ci'  => __( 'Cities', 'fw' ),
				'rt'  => __( 'New and returning', 'fw' ),
				'um'  => __( 'Campaign mediums', 'fw' ),
			);
			$names  = array( 'd' => __( 'Desktop', 'fw' ), 't' => __( 'Tablet', 'fw' ), 'm' => __( 'Mobile', 'fw' ) );

			foreach ( $labels as $dim => $label ) {
				$rows = FW_VI_Reports::breakdown( $dim, $days, 8 );

				if ( ! $rows && in_array( $dim, array( 'ch', 'us', 'uc', 'um', 'cc', 'ci', 'rt' ), true ) ) {
					continue;
				}

				$sum = max( 1, array_sum( $rows ) );
				echo '<div class="fw-vi-card fw-vi-break"><h2>' . esc_html( $label ) . '</h2>';

				if ( ! $rows ) {
					echo '<p class="description">' . esc_html( 'ref' === $dim ? __( 'All visits so far came directly or from this site.', 'fw' ) : __( 'Nothing yet.', 'fw' ) ) . '</p>';
				}

				foreach ( $rows as $val => $n ) {
					$name = 'dev' === $dim && isset( $names[ $val ] ) ? $names[ $val ] : $val;
					$name = 'ch' === $dim ? ( FW_VI_Channels::labels()[ $val ] ?? $val ) : $name;
					$name = 'rt' === $dim ? ( 'r' === $val ? __( 'Returning', 'fw' ) : __( 'New', 'fw' ) ) : $name;
					if ( 'ci' === $dim ) {
						$ci   = explode( '|', (string) $val );
						$name = implode( ', ', array_filter( array( $ci[2] ?? '', $ci[1] ?? '', $ci[0] ?? '' ) ) );
					}
					printf(
						'<div class="fw-vi-bar"><span class="fw-vi-bar__fill" style="width:%1$s%%"></span><span class="fw-vi-bar__label">%2$s</span><span class="fw-vi-bar__n">%3$s</span></div>',
						esc_attr( round( 100 * $n / $sum, 1 ) ),
						esc_html( $name ),
						esc_html( number_format_i18n( $n ) )
					);
				}
				echo '</div>';
			}
			?>
		</div>
		<?php
	}

	private function render_pages() {
		$days = $this->days();
		$rows = FW_VI_Reports::top_pages( $days, 500 );
		$ch   = isset( $_GET['ch'] ) ? sanitize_key( wp_unslash( $_GET['ch'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$ch   = isset( FW_VI_Channels::labels()[ $ch ] ) ? $ch : '';

		if ( ! $rows ) {
			$this->render_empty();
			return;
		}

		// Channel filter: views from that channel only, pages re-ranked by them.
		if ( '' !== $ch ) {
			$by   = FW_VI_Segments::pages_for( $ch, $days );
			$rows = array_values( array_filter( $rows, function ( $r ) use ( $by ) {
				return isset( $by[ $r->id ] );
			} ) );
			foreach ( $rows as $r ) {
				$r->views = (int) $by[ $r->id ];
				unset( $r->prev );
			}
			usort( $rows, function ( $a, $b ) {
				return $b->views <=> $a->views;
			} );
		}

		echo '<form method="get" class="fw-vi-filter"><input type="hidden" name="page" value="' . esc_attr( self::PAGE_SLUG ) . '"><input type="hidden" name="tab" value="pages">' . FW_VI_Reports::period_inputs();
		echo '<label>' . esc_html__( 'Visits from', 'fw' ) . ' <select name="ch" onchange="this.form.submit()"><option value="">' . esc_html__( 'All channels', 'fw' ) . '</option>';
		foreach ( FW_VI_Channels::labels() as $k => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $k ), selected( $ch, $k, false ), esc_html( $label ) );
		}
		echo '</select></label>';
		if ( '' !== $ch ) {
			echo ' <span class="description">' . esc_html__( 'Views are from this channel only; the other columns are for all visits.', 'fw' ) . '</span>';
		}
		echo '</form>';

		echo '<div class="fw-vi-card">';
		$this->pages_table( $rows );
		echo '</div>';
		FW_VI_Export::buttons( $days );
	}

	/**
	 * @param array $rows from FW_VI_Reports::top_pages()
	 */
	private function pages_table( array $rows ) {
		$recs = FW_VI_Recordings::counts_by_path();
		?>
		<table class="widefat striped fw-vi-table">
			<thead><tr>
				<th><?php esc_html_e( 'Page', 'fw' ); ?></th>
				<th class="num"><?php esc_html_e( 'Views', 'fw' ); ?></th>
				<th class="num" title="<?php esc_attr_e( 'Against the period before', 'fw' ); ?>"><?php esc_html_e( 'Change', 'fw' ); ?></th>
				<th class="num"><?php esc_html_e( 'Unique', 'fw' ); ?></th>
				<th class="num"><?php esc_html_e( 'Avg time', 'fw' ); ?></th>
				<th class="num" title="<?php esc_attr_e( 'Share of page views that scrolled at least half-way down', 'fw' ); ?>"><?php esc_html_e( 'Read half', 'fw' ); ?></th>
				<th></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $rows as $r ) : ?>
				<tr>
					<td>
						<a class="fw-vi-pagelink" href="<?php echo esc_url( self::url( 'page', array( 'pid' => $r->id, 'days' => $this->days() ) ) ); ?>"><strong><?php echo esc_html( '' !== $r->title ? $r->title : FW_VI_Keywords::show_path( $r->path ) ); ?></strong></a><br>
						<a href="<?php echo esc_url( FW_VI_Reports::url( $r->path ) ); ?>" target="_blank" rel="noopener"><code><?php echo esc_html( $r->path ); ?></code></a>
					</td>
					<td class="num"><?php echo esc_html( number_format_i18n( $r->views ) ); ?></td>
					<td class="num"><?php echo isset( $r->prev ) ? wp_kses_post( FW_VI_Reports::change( $r->views, $r->prev ) ) : ''; ?></td>
					<td class="num"><?php echo esc_html( number_format_i18n( $r->uniques ) ); ?></td>
					<td class="num"><?php echo esc_html( self::duration( $r->engaged ) ); ?></td>
					<td class="num"><?php echo null === $r->half ? '—' : esc_html( $r->half . '%' ); ?></td>
					<td class="num">
						<a class="button button-small" href="<?php echo esc_url( self::url( 'heatmaps', array( 'path' => $r->path ) ) ); ?>"><?php esc_html_e( 'Heatmap', 'fw' ); ?></a>
						<?php if ( ! empty( $recs[ $r->path ] ) ) : ?>
							<a class="button button-small" title="<?php esc_attr_e( 'Recordings of this page', 'fw' ); ?>" href="<?php echo esc_url( self::url( 'recordings', array( 'rec_path' => $r->path ) ) ); ?>"><span class="dashicons dashicons-video-alt3" style="font-size:16px;width:16px;height:16px;vertical-align:-4px"></span> <?php echo (int) $recs[ $r->path ]; ?></a>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * A ranked list of label => count, as bars.
	 *
	 * @param array  $rows  label => n
	 * @param string $empty
	 */
	private static function bars( array $rows, $empty ) {
		if ( ! $rows ) {
			echo '<p class="description">' . esc_html( $empty ) . '</p>';
			return;
		}
		$max = max( 1, max( $rows ) );
		foreach ( $rows as $label => $n ) {
			printf(
				'<div class="fw-vi-bar"><span class="fw-vi-bar__fill" style="width:%1$s%%"></span><span class="fw-vi-bar__label">%2$s</span><span class="fw-vi-bar__n">%3$s</span></div>',
				esc_attr( round( 100 * $n / $max, 1 ) ),
				esc_html( (string) $label ),
				esc_html( number_format_i18n( $n ) )
			);
		}
	}

	/**
	 * Everything about one page: traffic, where its visitors came from, what
	 * they did, and where they went next.
	 */
	private function render_page_detail() {
		global $wpdb;

		$days = $this->days();
		$pid  = isset( $_GET['pid'] ) ? absint( $_GET['pid'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = $pid ? FW_VI_Reports::page( $pid, $days ) : null;

		if ( ! $page ) {
			echo '<div class="fw-vi-empty"><h2>' . esc_html__( 'Page not found', 'fw' ) . '</h2><p><a href="' . esc_url( self::url( 'pages' ) ) . '">' . esc_html__( 'Back to Pages', 'fw' ) . '</a></p></div>';
			return;
		}

		$ch_labels = FW_VI_Channels::labels();
		$path      = $page->path;
		$recs      = FW_VI_Recordings::counts_by_path();

		// Where visitors came from.
		$channels = array();
		foreach ( FW_VI_Reports::for_page( 'chdaily', 'ch, SUM(views) n', 'GROUP BY ch ORDER BY n DESC', $pid, $days ) as $r ) {
			$channels[ $ch_labels[ $r->ch ] ?? $r->ch ] = (int) $r->n;
		}
		$refs = array();
		foreach ( FW_VI_Reports::breakdown( 'rp', $days, 10, $pid ) as $v => $n ) {
			$refs[ 'https://' . $v ] = (int) $n;
		}
		foreach ( FW_VI_Reports::breakdown( 'ref', $days, 10, $pid ) as $v => $n ) {
			$shared = 0;
			foreach ( $refs as $u => $c ) {
				$shared += 0 === strpos( $u, 'https://' . $v . '/' ) ? $c : 0;
			}
			if ( $n > $shared ) {
				$refs[ $v . ' ' . __( '(page not shared)', 'fw' ) ] = (int) $n - $shared;
			}
		}
		arsort( $refs );

		$kws   = array();
		$match = function ( $p ) use ( $path ) {
			return untrailingslashit( (string) $p ) === untrailingslashit( $path );
		};
		foreach ( FW_VI_Keywords::recorded( $days ) as $r ) {
			if ( $match( $r[1] ) ) {
				$kws[ $r[0] ] = ( $kws[ $r[0] ] ?? 0 ) + $r[2];
			}
		}
		$gsc = FW_VI_Keywords::console( $days );
		foreach ( $gsc['rows'] as $r ) {
			if ( $match( $r[1] ) && $r[2] > 0 ) {
				$kws[ $r[0] ] = ( $kws[ $r[0] ] ?? 0 ) + $r[2];
			}
		}
		arsort( $kws );
		$kws = array_slice( $kws, 0, 10, true );

		// Visits through this page.
		list( $from, $to ) = FW_VI_Reports::range( $days );
		$vt      = FW_VI_Installer::table( 'visits' );
		$entries = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$vt} WHERE entry = %d AND day BETWEEN %s AND %s", $pid, $from, $to ) ); // phpcs:ignore WordPress.DB
		$bounces = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$vt} WHERE entry = %d AND pages = 1 AND day BETWEEN %s AND %s", $pid, $from, $to ) ); // phpcs:ignore WordPress.DB
		$exits   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$vt} WHERE exit_page = %d AND day BETWEEN %s AND %s", $pid, $from, $to ) ); // phpcs:ignore WordPress.DB
		$flow    = FW_VI_Visits::next_pages( $pid, $days );

		$outbound = array();
		foreach ( FW_VI_Reports::for_page( 'outbound', 'kind, url, SUM(n) n', 'GROUP BY kind, url ORDER BY n DESC LIMIT 10', $pid, $days ) as $r ) {
			$outbound[ ( 'd' === $r->kind ? __( 'Download:', 'fw' ) : __( 'Exit link:', 'fw' ) ) . ' ' . $r->url ] = (int) $r->n;
		}
		$names = wp_list_pluck( FW_VI_Goals::all(), 'name' );
		$goals = array();
		foreach ( FW_VI_Reports::for_page( 'goals', 'goal, SUM(n) n', 'GROUP BY goal ORDER BY n DESC', $pid, $days ) as $r ) {
			$goals[ $names[ $r->goal ] ?? $r->goal ] = (int) $r->n;
		}
		$forms = FW_VI_Reports::for_page( 'forms', 'form, MAX(label) label, SUM(starts) starts, SUM(submits) submits, SUM(abandons) abandons', 'GROUP BY form ORDER BY starts DESC', $pid, $days );

		$devices = array();
		$dn      = array( 'd' => __( 'Desktop', 'fw' ), 't' => __( 'Tablet', 'fw' ), 'm' => __( 'Mobile', 'fw' ) );
		foreach ( FW_VI_Reports::breakdown( 'dev', $days, 3, $pid ) as $k => $n ) {
			$devices[ $dn[ $k ] ?? $k ] = (int) $n;
		}
		$places = array();
		foreach ( FW_VI_Reports::breakdown( 'ci', $days, 8, $pid ) as $k => $n ) {
			$c = explode( '|', (string) $k );
			$places[ implode( ', ', array_filter( array( $c[2] ?? '', $c[1] ?? '', $c[0] ?? '' ) ) ) ] = (int) $n;
		}
		if ( ! $places ) {
			foreach ( FW_VI_Reports::breakdown( 'cc', $days, 8, $pid ) as $k => $n ) {
				$places[ $k ] = (int) $n;
			}
		}
		?>
		<div class="fw-vi-pagehead">
			<code><?php echo esc_html( FW_VI_Keywords::show_path( $path ) ); ?></code>
			<a class="button button-small" href="<?php echo esc_url( FW_VI_Reports::url( $path ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open page', 'fw' ); ?></a>
			<a class="button button-small" href="<?php echo esc_url( self::url( 'heatmaps', array( 'path' => $path ) ) ); ?>"><?php esc_html_e( 'Heatmap', 'fw' ); ?></a>
			<?php if ( ! empty( $recs[ $path ] ) ) : ?>
				<a class="button button-small" href="<?php echo esc_url( self::url( 'recordings', array( 'rec_path' => $path ) ) ); ?>"><?php printf( esc_html__( 'Recordings (%d)', 'fw' ), (int) $recs[ $path ] ); ?></a>
			<?php endif; ?>
			<a class="button button-small" href="<?php echo esc_url( self::url( 'paths', array( 'entry' => $pid, 'days' => $days ) ) ); ?>"><?php esc_html_e( 'Visits that started here', 'fw' ); ?></a>
			<?php if ( $page->post_id && current_user_can( 'edit_post', (int) $page->post_id ) ) : ?>
				<a class="button button-small" href="<?php echo esc_url( (string) get_edit_post_link( (int) $page->post_id ) ); ?>"><?php esc_html_e( 'Edit page', 'fw' ); ?></a>
			<?php endif; ?>
		</div>

		<div class="fw-vi-tiles">
			<div class="fw-vi-tile"><span><?php esc_html_e( 'Page views', 'fw' ); ?></span><strong><?php echo esc_html( number_format_i18n( $page->views ) ); ?></strong><?php echo wp_kses_post( FW_VI_Reports::change( $page->views, $page->prev ) ); ?></div>
			<div class="fw-vi-tile"><span><?php esc_html_e( 'Unique visitors', 'fw' ); ?></span><strong><?php echo esc_html( number_format_i18n( $page->uniques ) ); ?></strong></div>
			<div class="fw-vi-tile"><span><?php esc_html_e( 'Avg time on page', 'fw' ); ?></span><strong><?php echo esc_html( self::duration( $page->engaged ) ); ?></strong></div>
			<div class="fw-vi-tile"><span><?php esc_html_e( 'Read half', 'fw' ); ?></span><strong><?php echo null === $page->half ? '—' : esc_html( $page->half . '%' ); ?></strong></div>
			<div class="fw-vi-tile"><span><?php esc_html_e( 'Entry page of', 'fw' ); ?></span><strong><?php echo esc_html( number_format_i18n( $entries ) ); ?></strong><em><?php echo $entries ? esc_html( sprintf( __( '%s%% bounced', 'fw' ), number_format_i18n( 100 * $bounces / $entries ) ) ) : esc_html__( 'visits', 'fw' ); ?></em></div>
			<div class="fw-vi-tile"><span><?php esc_html_e( 'Exit page of', 'fw' ); ?></span><strong><?php echo esc_html( number_format_i18n( $exits ) ); ?></strong><em><?php esc_html_e( 'visits', 'fw' ); ?></em></div>
		</div>

		<div class="fw-vi-card"><?php self::chart( FW_VI_Reports::series( $days, $pid ) ); ?></div>

		<h2 class="fw-vi-section"><?php esc_html_e( 'How visitors found this page', 'fw' ); ?></h2>
		<div class="fw-vi-grid">
			<div class="fw-vi-card"><h2><?php esc_html_e( 'Channels', 'fw' ); ?></h2><?php self::bars( $channels, __( 'No visits in this period.', 'fw' ) ); ?></div>
			<div class="fw-vi-card"><h2><?php esc_html_e( 'Keywords', 'fw' ); ?></h2><?php self::bars( $kws, FW_VI_Keywords::console_ready() ? __( 'No search terms for this page in this period.', 'fw' ) : __( 'None recorded. Connect Search Console (SEO → Search Console) to see the search terms for this page.', 'fw' ) ); ?></div>
			<div class="fw-vi-card"><h2><?php esc_html_e( 'Referring pages', 'fw' ); ?></h2><?php self::bars( $refs, __( 'No other site sent visitors here in this period.', 'fw' ) ); ?></div>
		</div>

		<h2 class="fw-vi-section"><?php esc_html_e( 'How visitors move through it', 'fw' ); ?></h2>
		<div class="fw-vi-grid fw-vi-grid--2">
			<div class="fw-vi-card"><h2><?php esc_html_e( 'Came from', 'fw' ); ?></h2><?php self::bars( array_slice( $flow['prev'], 0, 10, true ), __( 'No visits through this page in the visit log yet.', 'fw' ) ); ?></div>
			<div class="fw-vi-card"><h2><?php esc_html_e( 'Went next', 'fw' ); ?></h2><?php self::bars( array_slice( $flow['next'], 0, 10, true ), __( 'No visits through this page in the visit log yet.', 'fw' ) ); ?></div>
		</div>

		<h2 class="fw-vi-section"><?php esc_html_e( 'What they did', 'fw' ); ?></h2>
		<div class="fw-vi-grid">
			<div class="fw-vi-card"><h2><?php esc_html_e( 'Goals completed here', 'fw' ); ?></h2><?php self::bars( $goals, __( 'No goals completed on this page in this period.', 'fw' ) ); ?></div>
			<div class="fw-vi-card"><h2><?php esc_html_e( 'Exit links and downloads', 'fw' ); ?></h2><?php self::bars( $outbound, __( 'Nobody left this page by a link or a download in this period.', 'fw' ) ); ?></div>
			<div class="fw-vi-card">
				<h2><?php esc_html_e( 'Forms', 'fw' ); ?></h2>
				<?php if ( ! $forms ) : ?>
					<p class="description"><?php esc_html_e( 'No form activity on this page in this period.', 'fw' ); ?></p>
				<?php else : ?>
					<table class="widefat striped fw-vi-table">
						<thead><tr><th><?php esc_html_e( 'Form', 'fw' ); ?></th><th class="num"><?php esc_html_e( 'Started', 'fw' ); ?></th><th class="num"><?php esc_html_e( 'Sent', 'fw' ); ?></th><th class="num"><?php esc_html_e( 'Gave up', 'fw' ); ?></th></tr></thead>
						<tbody>
						<?php foreach ( $forms as $f ) : ?>
							<tr><td><?php echo esc_html( '' !== (string) $f->label ? $f->label : $f->form ); ?></td><td class="num"><?php echo esc_html( number_format_i18n( $f->starts ) ); ?></td><td class="num"><?php echo esc_html( number_format_i18n( $f->submits ) ); ?></td><td class="num"><?php echo esc_html( number_format_i18n( $f->abandons ) ); ?></td></tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</div>
		</div>

		<h2 class="fw-vi-section"><?php esc_html_e( 'Who visited', 'fw' ); ?></h2>
		<div class="fw-vi-grid fw-vi-grid--2">
			<div class="fw-vi-card"><h2><?php esc_html_e( 'Devices', 'fw' ); ?></h2><?php self::bars( $devices, __( 'No visits in this period.', 'fw' ) ); ?></div>
			<div class="fw-vi-card"><h2><?php esc_html_e( 'Places', 'fw' ); ?></h2><?php self::bars( $places, __( 'No locations recorded for this page in this period.', 'fw' ) ); ?></div>
		</div>
		<?php
	}

	private function render_heatmaps() {
		$pages = FW_VI_Reports::top_pages( 365, 100 );
		$path  = isset( $_GET['path'] ) ? sanitize_text_field( wp_unslash( $_GET['path'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( '' === $path ) {
			$path = $pages ? $pages[0]->path : (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		}

		$path = '/' . ltrim( $path, '/' );
		?>
		<?php $mode = isset( $_GET['mode'] ) && in_array( $_GET['mode'], array( 'clicks', 'scroll', 'attention', 'elements', 'frustration', 'moves' ), true ) ? sanitize_key( $_GET['mode'] ) : 'clicks'; // phpcs:ignore WordPress.Security ?>
		<?php
		$hp     = FW_VI_Reports::period();
		$edited = isset( $_GET['days'] ) && 'edited' === $_GET['days']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
		<div class="fw-vi-hm" data-src="<?php echo esc_url( FW_VI_Heatmaps::view_url( $path, true ) ); ?>" data-mode="<?php echo esc_attr( $mode ); ?>" data-days="<?php echo esc_attr( $edited ? 'edited' : ( 'custom' === $hp['key'] ? 'custom' : $hp['key'] ) ); ?>" data-from="<?php echo esc_attr( $hp['from'] ); ?>" data-to="<?php echo esc_attr( $hp['to'] ); ?>">
			<form class="fw-vi-hm__bar" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>">
				<input type="hidden" name="tab" value="heatmaps">
				<?php echo $edited ? '<input type="hidden" name="days" value="edited">' : FW_VI_Reports::period_inputs(); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				<label><span class="screen-reader-text"><?php esc_html_e( 'Page', 'fw' ); ?></span>
					<select name="path" onchange="this.form.submit()">
						<?php if ( ! wp_list_filter( $pages, array( 'path' => $path ) ) ) : ?>
							<option value="<?php echo esc_attr( $path ); ?>" selected><?php echo esc_html( $path ); ?></option>
						<?php endif; ?>
						<?php foreach ( $pages as $p ) : ?>
							<option value="<?php echo esc_attr( $p->path ); ?>" <?php selected( $p->path, $path ); ?>>
								<?php echo esc_html( ( '' !== $p->title ? $p->title . ' — ' : '' ) . $p->path . ' (' . number_format_i18n( $p->views ) . ')' ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</label>

				<span class="fw-vi-seg" data-name="mode" role="group" aria-label="<?php esc_attr_e( 'Map', 'fw' ); ?>">
					<button type="button" data-value="clicks" class="is-active"><?php esc_html_e( 'Clicks', 'fw' ); ?></button>
					<button type="button" data-value="scroll"><?php esc_html_e( 'Scroll reach', 'fw' ); ?></button>
					<button type="button" data-value="attention"><?php esc_html_e( 'Attention', 'fw' ); ?></button>
					<button type="button" data-value="elements"><?php esc_html_e( 'Elements', 'fw' ); ?></button>
					<button type="button" data-value="frustration"><?php esc_html_e( 'Frustration', 'fw' ); ?></button>
					<?php if ( FW_VI_Settings::get()['track_moves'] ) : ?>
						<button type="button" data-value="moves"><?php esc_html_e( 'Movement', 'fw' ); ?></button>
					<?php endif; ?>
				</span>

				<span class="fw-vi-seg" data-name="device" role="group" aria-label="<?php esc_attr_e( 'Device', 'fw' ); ?>">
					<button type="button" data-value="d" class="is-active"><span class="dashicons dashicons-desktop"></span> <?php esc_html_e( 'Desktop', 'fw' ); ?></button>
					<button type="button" data-value="t"><span class="dashicons dashicons-tablet"></span> <?php esc_html_e( 'Tablet', 'fw' ); ?></button>
					<button type="button" data-value="m"><span class="dashicons dashicons-smartphone"></span> <?php esc_html_e( 'Mobile', 'fw' ); ?></button>
				</span>

				<label><span class="screen-reader-text"><?php esc_html_e( 'Visits from', 'fw' ); ?></span>
					<select data-name="ch" title="<?php esc_attr_e( 'Only visits from this channel (counted from Visitor Insights 1.0.6 on)', 'fw' ); ?>">
						<?php foreach ( FW_VI_Heatmaps::channel_choices() as $k => $label ) : ?>
							<option value="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>

				<a class="button" href="<?php echo esc_url( FW_VI_Heatmaps::view_url( $path, false ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open full size', 'fw' ); ?></a>
				<button type="button" class="button" data-export><span class="dashicons dashicons-format-image" style="vertical-align:-4px"></span> <?php esc_html_e( 'Download image', 'fw' ); ?></button>
				<?php $recs = FW_VI_Recordings::count_for( $path ); ?>
				<?php if ( $recs ) : ?>
					<a class="button" href="<?php echo esc_url( self::url( 'recordings', array( 'rec_path' => $path ) ) ); ?>"><span class="dashicons dashicons-video-alt3" style="vertical-align:-4px"></span> <?php echo esc_html( sprintf( _n( '%s recording of this page', '%s recordings of this page', $recs, 'fw' ), number_format_i18n( $recs ) ) ); ?></a>
				<?php endif; ?>
			</form>

			<p class="fw-vi-hm__info" aria-live="polite"></p>

			<div class="fw-vi-hm__stage"><iframe title="<?php esc_attr_e( 'Heatmap', 'fw' ); ?>" loading="eager"></iframe></div>

			<div class="fw-vi-card fw-vi-hm__sections">
				<h2><?php esc_html_e( 'Sections', 'fw' ); ?></h2>
				<p class="description"><?php esc_html_e( 'How many page views reached each builder section, and how long it stayed in view (at least half of it visible, tab in front).', 'fw' ); ?></p>
				<div class="fw-vi-hm__table"></div>
			</div>
		</div>
		<?php
	}

	private function render_live() {
		?>
		<div class="fw-vi-card fw-vi-live" data-live>
			<p class="fw-vi-live__count"><strong>–</strong> <span><?php esc_html_e( 'page views in the last 5 minutes', 'fw' ); ?></span></p>
			<div class="fw-vi-live__pages"></div>
			<p class="description"><?php esc_html_e( 'Updates every 15 seconds. Visits arrive within about a minute.', 'fw' ); ?></p>
		</div>
		<?php
	}

	private function render_settings() {
		$schema   = $this->ext->get_settings_options();
		$values   = (array) fw_get_db_ext_settings_option( $this->ext->get_name() );
		$endpoint = get_option( FW_VI_Collector::OPT_ENDPOINT );
		$consent  = function_exists( 'wp_has_consent' );
		?>
		<div class="fw-vi-card fw-vi-status">
			<h2><?php esc_html_e( 'Status', 'fw' ); ?></h2>
			<ul>
				<li><?php echo 'direct' === $endpoint
					? '<span class="dashicons dashicons-yes-alt"></span> ' . esc_html__( 'Collector: direct. Visits are recorded without loading WordPress.', 'fw' )
					: '<span class="dashicons dashicons-info"></span> ' . esc_html__( 'Collector: REST fallback. The direct collector is not reachable on this server, so visits are recorded through the WordPress REST API (slower, still complete).', 'fw' ); ?></li>
				<li><?php echo $consent
					? '<span class="dashicons dashicons-yes-alt"></span> ' . esc_html__( 'A consent plugin using the WordPress Consent API is active. Tracking waits for "anonymous statistics" consent.', 'fw' )
					: '<span class="dashicons dashicons-info"></span> ' . esc_html__( 'No consent plugin using the WordPress Consent API is active. The Consent setting below decides.', 'fw' ); ?></li>
				<?php if ( FW_VI_Settings::get()['recording'] ) : ?>
					<li><?php echo ( 'api' === FW_VI_Settings::get()['rec_consent'] && ! $consent )
						? '<span class="dashicons dashicons-warning" style="color:#d63638"></span> ' . esc_html__( 'Session recording is on but waits for a consent plugin that supports the WordPress Consent API, and none is active — so nothing is being recorded.', 'fw' )
						: '<span class="dashicons dashicons-video-alt3"></span> ' . esc_html__( 'Session recording is on: visits are recorded only after the visitor consents. Let visitors delete their own recording with [visitor_insights_recording].', 'fw' ); ?></li>
				<?php endif; ?>
				<li><span class="dashicons dashicons-shield"></span> <?php echo wp_kses( __( 'Let visitors opt out with the <code>[visitor_insights_optout]</code> shortcode, e.g. on your privacy policy page.', 'fw' ), array( 'code' => array() ) ); ?></li>
			</ul>
			<form method="post" action="<?php echo esc_url( self::url( 'settings' ) ); ?>">
				<?php wp_nonce_field( self::NONCE ); ?>
				<input type="hidden" name="fw_vi_action" value="retest" />
				<button type="submit" class="button button-small"><?php esc_html_e( 'Check the collector again', 'fw' ); ?></button>
			</form>
			<form method="post" action="<?php echo esc_url( self::url( 'settings' ) ); ?>" style="margin-top:8px">
				<?php wp_nonce_field( self::NONCE ); ?>
				<input type="hidden" name="fw_vi_action" value="digest_test" />
				<button type="submit" class="button button-small"><?php esc_html_e( 'Send me a test of the weekly email', 'fw' ); ?></button>
			</form>
			<form method="post" action="<?php echo esc_url( self::url( 'settings' ) ); ?>" style="margin-top:8px">
				<?php wp_nonce_field( self::NONCE ); ?>
				<input type="hidden" name="fw_vi_action" value="alerts_check" />
				<button type="submit" class="button button-small"><?php esc_html_e( 'Check yesterday for alerts now', 'fw' ); ?></button>
			</form>
			<?php if ( function_exists( 'fw_ai_register_ability' ) ) : ?>
				<p class="description" style="margin-top:12px"><?php esc_html_e( 'The AI Assistant can read these reports: ask it, for example, "Which section of the home page loses mobile visitors?" or "Why is nobody clicking the pricing button?"', 'fw' ); ?></p>
			<?php endif; ?>
		</div>

		<?php FW_VI_Own_Browser::render( self::url( 'settings' ), self::NONCE ); ?>

		<form method="post" class="fw-vi-settings-form" action="<?php echo esc_url( self::url( 'settings' ) ); ?>">
			<?php wp_nonce_field( self::NONCE ); ?>
			<input type="hidden" name="fw_vi_action" value="save_settings" />
			<?php echo fw()->backend->render_options( $schema, $values ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			<p class="submit"><button type="submit" class="button button-primary"><?php esc_html_e( 'Save Changes', 'fw' ); ?></button></p>
		</form>

		<?php FW_VI_Geo_Admin::render( array( $this, 'form_fields' ) ); ?>

		<div class="fw-vi-danger">
			<h2><?php esc_html_e( 'Remove all data', 'fw' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Deletes every report, heatmap and section statistic. Deactivating the extension never does this. This cannot be undone.', 'fw' ); ?></p>
			<form method="post" action="<?php echo esc_url( self::url( 'settings' ) ); ?>">
				<?php wp_nonce_field( self::NONCE ); ?>
				<input type="hidden" name="fw_vi_action" value="remove_data" />
				<label><?php esc_html_e( 'Type DELETE to confirm:', 'fw' ); ?> <input type="text" name="confirm" class="regular-text" autocomplete="off" /></label>
				<button type="submit" class="button button-secondary"><?php esc_html_e( 'Remove all Visitor Insights data', 'fw' ); ?></button>
			</form>
		</div>
		<?php
	}

	/**
	 * @param float $seconds
	 *
	 * @return string
	 */
	private static function duration( $seconds ) {
		$s = (int) round( $seconds );

		return $s >= 60 ? sprintf( '%dm %02ds', intdiv( $s, 60 ), $s % 60 ) : $s . 's';
	}

	/**
	 * Views per day, uniques as the darker inner bar. Each day carries a
	 * <title> with its numbers; the chart has a text alternative.
	 *
	 * @param array $series [ {date, views, uniques} ]
	 */
	private static function chart( array $series, array $notes = array() ) {
		$n     = count( $series );
		$max   = max( 1, max( wp_list_pluck( $series, 'views' ) ) );
		$scale = self::nice( $max );
		$w     = 1000;
		$h     = 220;
		$pl    = 44;
		$pb    = 24;
		$slot  = ( $w - $pl ) / max( 1, $n );
		$bar   = max( 1, min( 28, $slot * 0.72 ) );
		$total = array_sum( wp_list_pluck( $series, 'views' ) );
		$every = max( 1, (int) ceil( $n / 8 ) );
		$label = sprintf( __( 'Page views per day: %1$s over %2$d days, highest %3$s in a day.', 'fw' ), number_format_i18n( $total ), $n, number_format_i18n( $max ) );
		?>
		<svg class="fw-vi-chart" viewBox="0 0 <?php echo (int) $w; ?> <?php echo (int) ( $h + $pb ); ?>" role="img" aria-label="<?php echo esc_attr( $label ); ?>">
			<?php for ( $g = 0; $g <= 4; $g++ ) : ?>
				<?php $y = $h - ( $h - 10 ) * $g / 4; ?>
				<line class="fw-vi-chart__grid" x1="<?php echo (int) $pl; ?>" x2="<?php echo (int) $w; ?>" y1="<?php echo esc_attr( $y ); ?>" y2="<?php echo esc_attr( $y ); ?>" />
				<text class="fw-vi-chart__axis" x="<?php echo (int) ( $pl - 8 ); ?>" y="<?php echo esc_attr( $y + 4 ); ?>" text-anchor="end"><?php echo esc_html( number_format_i18n( $scale * $g / 4 ) ); ?></text>
			<?php endfor; ?>
			<?php foreach ( $series as $i => $d ) : ?>
				<?php
				$x  = $pl + $slot * $i + ( $slot - $bar ) / 2;
				$vh = ( $h - 10 ) * $d['views'] / $scale;
				$uh = ( $h - 10 ) * min( $d['uniques'], $d['views'] ) / $scale;
				$ts = strtotime( $d['date'] . ' 12:00:00' );
				?>
				<g>
					<title><?php echo esc_html( date_i18n( get_option( 'date_format' ), $ts ) . ': ' . sprintf( __( '%1$s views, %2$s unique visitors', 'fw' ), number_format_i18n( $d['views'] ), number_format_i18n( $d['uniques'] ) ) ); ?></title>
					<rect class="fw-vi-chart__hit" x="<?php echo esc_attr( $pl + $slot * $i ); ?>" y="0" width="<?php echo esc_attr( $slot ); ?>" height="<?php echo (int) $h; ?>" />
					<?php if ( $d['views'] ) : ?>
						<rect class="fw-vi-chart__bar" x="<?php echo esc_attr( $x ); ?>" y="<?php echo esc_attr( $h - $vh ); ?>" width="<?php echo esc_attr( $bar ); ?>" height="<?php echo esc_attr( $vh ); ?>" rx="2" />
						<rect class="fw-vi-chart__bar fw-vi-chart__bar--u" x="<?php echo esc_attr( $x ); ?>" y="<?php echo esc_attr( $h - $uh ); ?>" width="<?php echo esc_attr( $bar ); ?>" height="<?php echo esc_attr( $uh ); ?>" rx="2" />
					<?php endif; ?>
				</g>
				<?php if ( 0 === $i % $every ) : ?>
					<text class="fw-vi-chart__axis" x="<?php echo esc_attr( $pl + $slot * $i + $slot / 2 ); ?>" y="<?php echo (int) ( $h + 17 ); ?>" text-anchor="middle"><?php echo esc_html( date_i18n( 'M j', $ts ) ); ?></text>
				<?php endif; ?>
			<?php endforeach; ?>
			<?php foreach ( $series as $i => $d ) : ?>
				<?php if ( ! empty( $notes[ $d['date'] ] ) ) : ?>
					<?php $nx = $pl + $slot * $i + $slot / 2; ?>
					<g class="fw-vi-chart__note">
						<title><?php echo esc_html( date_i18n( get_option( 'date_format' ), strtotime( $d['date'] . ' 12:00:00' ) ) . ': ' . implode( ' · ', $notes[ $d['date'] ] ) ); ?></title>
						<line x1="<?php echo esc_attr( $nx ); ?>" x2="<?php echo esc_attr( $nx ); ?>" y1="6" y2="<?php echo (int) $h; ?>" />
						<circle cx="<?php echo esc_attr( $nx ); ?>" cy="6" r="5" />
					</g>
				<?php endif; ?>
			<?php endforeach; ?>
		</svg>
		<p class="fw-vi-chart__legend">
			<span class="fw-vi-swatch"></span><?php esc_html_e( 'Page views', 'fw' ); ?>
			<span class="fw-vi-swatch fw-vi-swatch--u"></span><?php esc_html_e( 'Unique visitors', 'fw' ); ?>
		</p>
		<?php
	}

	/**
	 * A round axis top whose quarters are round numbers.
	 *
	 * @param int $max
	 *
	 * @return int
	 */
	private static function nice( $max ) {
		$quarter = max( 1, $max / 4 );
		$mag     = pow( 10, floor( log10( $quarter ) ) );

		foreach ( array( 1, 2, 2.5, 5, 10 ) as $m ) {
			$step = $m * $mag;
			if ( $step >= $quarter && floor( $step ) === $step ) {
				return (int) ( $step * 4 );
			}
		}

		return (int) ceil( $quarter ) * 4;
	}
}
