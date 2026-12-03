<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * The heatmap view: the live page itself, loaded with `?fw_vi_view=<nonce>`,
 * with an overlay drawn on top by static/js/admin/heatmap-viewer.js.
 *
 * Two ways in:
 *  - the Heatmaps tab frames the page at a device width (`fw_vi_frame=1`) and
 *    drives the overlay with postMessage;
 *  - "Heatmap" in the admin bar opens the same view at full size, where the
 *    overlay shows its own small toolbar — the fallback for sites whose
 *    security headers refuse to be framed.
 *
 * The view is admin-only and nonce-checked, so it is never cached and never
 * tracked; builder ids are stamped on it exactly as on a tracked page.
 */
class FW_VI_Heatmaps {

	/** @var FW_Extension_Visitor_Insights */
	private $ext;

	/**
	 * @param FW_Extension_Visitor_Insights $ext
	 */
	public function __construct( $ext ) {
		$this->ext = $ext;

		if ( ! is_admin() ) {
			// On `wp`, not `template_redirect`: the admin bar initialises at
			// template_redirect priority 0, and hiding it after that leaves its
			// 32px offset on <html> inside the frame.
			add_action( 'wp', array( $this, '_action_view_headers' ), 99 );
			add_action( 'wp_enqueue_scripts', array( $this, '_action_enqueue' ) );
			add_action( 'admin_bar_menu', array( $this, '_action_admin_bar' ), 90 );
		}
	}

	/**
	 * @param string $path
	 * @param bool   $framed
	 *
	 * @return string
	 */
	public static function view_url( $path, $framed = true ) {
		$args = array( FW_VI_Front::VIEW_ARG => wp_create_nonce( 'fw_vi_view' ) );

		if ( $framed ) {
			$args['fw_vi_frame'] = 1;
		}

		return add_query_arg( $args, FW_VI_Reports::url( $path ) );
	}

	/**
	 * @return bool
	 */
	private static function framed() {
		return isset( $_GET['fw_vi_frame'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * @internal
	 */
	public function _action_view_headers() {
		if ( 'view' !== FW_VI_Front::mode() ) {
			return;
		}

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}

		nocache_headers();

		// Visitors never see the admin bar, so every click was recorded on a page
		// without it. Showing it here would push the page down under the dots
		// (32px, 46px on narrow screens) while fixed elements stay put, so no
		// single offset could line them up. Framed or full screen, the page is
		// shown as visitors saw it; the overlay's own toolbar has the way out.
		show_admin_bar( false );
	}

	/**
	 * @internal
	 */
	public function _action_enqueue() {
		if ( 'view' !== FW_VI_Front::mode() ) {
			return;
		}

		$ver = $this->ext->manifest->get_version();

		wp_enqueue_script( 'fw-vi-simpleheat', $this->ext->get_uri( '/static/js/vendor/simpleheat.js' ), array(), '0.4.0', true );
		wp_enqueue_script( 'fw-vi-viewer', $this->ext->get_uri( '/static/js/admin/heatmap-viewer.js' ), array( 'fw-vi-simpleheat' ), $ver, true );
		wp_localize_script( 'fw-vi-viewer', 'UPVIV', array(
			'rest'   => esc_url_raw( rest_url( FW_VI_REST::NS . '/heatmap' ) ),
			'nonce'  => wp_create_nonce( 'wp_rest' ),
			'path'   => FW_VI_Front::path(),
			'framed' => self::framed(),
			'admin'  => admin_url( 'admin.php?page=fw-visitor-insights&tab=heatmaps' ),
			'channels' => self::channel_choices(),
			'h2c'    => $this->ext->get_uri( '/static/js/vendor/html2canvas.min.js' ) . '?ver=2.4.5',
			'l10n'   => self::l10n(),
		) );
	}

	/**
	 * The viewer's strings; shared with the Live Editor overlay.
	 *
	 * @return array
	 */
	public static function l10n() {
		return array(
			'clicks'    => __( 'Clicks', 'fw' ),
			'scroll'    => __( 'Scroll reach', 'fw' ),
			'attention' => __( 'Attention', 'fw' ),
			'elements'  => __( 'Elements', 'fw' ),
			'frustration' => __( 'Frustration', 'fw' ),
			'moves'     => __( 'Movement', 'fw' ),
			'rage'      => __( '%s rage', 'fw' ),
			'dead'      => __( '%s dead', 'fw' ),
			'errorc'    => __( '%s error', 'fw' ),
			'pageLevel' => __( 'Outside any element: %s', 'fw' ),
			'download'  => __( 'Download image', 'fw' ),
			'save'      => __( 'Save image', 'fw' ),
			'desktop'   => __( 'Desktop data', 'fw' ),
			'tablet'    => __( 'Tablet data', 'fw' ),
			'mobile'    => __( 'Mobile data', 'fw' ),
			'views'     => __( '%s page views', 'fw' ),
			'none'      => __( 'No data for this page, device and period yet.', 'fw' ),
			'reached'   => __( 'Reached by %s', 'fw' ),
			'avg'       => __( 'avg %ss in view', 'fw' ),
			'ofClicks'  => __( '%s of clicks', 'fw' ),
			'missing'   => __( '%s clicks landed on elements no longer on this page.', 'fw' ),
			'close'     => __( 'Close heatmap', 'fw' ),
			'days'      => __( 'Last %s days', 'fw' ),
			'low'       => __( 'Under 100 page views: too few for a reliable map, so read it with care.', 'fw' ),
			'periods'   => self::period_choices(),
		);
	}

	/** Below this many page views a map shows chance more than a pattern. */
	const LOW = 100;

	/**
	 * @return array period => label, in menu order
	 */
	public static function periods() {
		return array(
			'today'     => __( 'Today', 'fw' ),
			'yesterday' => __( 'Yesterday', 'fw' ),
			'7'         => __( 'Last 7 days', 'fw' ),
			'30'        => __( 'Last 30 days', 'fw' ),
			'90'        => __( 'Last 90 days', 'fw' ),
			'365'       => __( 'Last 12 months', 'fw' ),
			'edited'    => __( 'Since the page was last edited', 'fw' ),
		);
	}

	/**
	 * The periods as [ value, label ] pairs, for the scripts' menus.
	 *
	 * @return array
	 */
	public static function period_choices() {
		$out = array();
		foreach ( self::periods() as $k => $label ) {
			$out[] = array( (string) $k, $label );
		}

		return $out;
	}

	/**
	 * Dates for a period. "edited" starts on the day the page's post was last
	 * modified (site time), so the map shows only the layout it has now; that
	 * day also holds clicks from before the edit, as days are the smallest unit.
	 *
	 * @param string $period
	 * @param int    $post_id
	 * @param string $from    Y-m-d, for custom
	 * @param string $to      Y-m-d, for custom
	 *
	 * @return array { period, from, to, label, edited }
	 */
	public static function period( $period, $post_id = 0, $from = '', $to = '' ) {
		$period = (string) $period;
		$labels = self::periods();
		$today  = wp_date( 'Y-m-d' );

		if ( 'custom' === $period ) {
			$p = FW_VI_Reports::resolve( 'custom', $from, $to );

			return array( 'period' => 'custom' === $p['key'] ? 'custom' : $p['key'], 'from' => $p['from'], 'to' => $p['to'], 'label' => $p['label'], 'edited' => '' );
		}

		if ( 'today' === $period ) {
			return array( 'period' => $period, 'from' => $today, 'to' => $today, 'label' => $labels[ $period ], 'edited' => '' );
		}

		if ( 'yesterday' === $period ) {
			$day = wp_date( 'Y-m-d', time() - DAY_IN_SECONDS );

			return array( 'period' => $period, 'from' => $day, 'to' => $day, 'label' => $labels[ $period ], 'edited' => '' );
		}

		if ( 'edited' === $period ) {
			$post = $post_id ? get_post( $post_id ) : null;

			if ( $post ) {
				$day = (string) get_post_modified_time( 'Y-m-d', false, $post );
				$day = $day > $today ? $today : $day;

				/* translators: %s: a date */
				return array( 'period' => $period, 'from' => $day, 'to' => $today, 'label' => sprintf( __( 'Since the last edit (%s)', 'fw' ), date_i18n( get_option( 'date_format' ), strtotime( $day . ' 12:00:00' ) ) ), 'edited' => $day );
			}

			// An archive, or a page with no post behind it, has no edit date.
			$period = '30';
		}

		$days = (int) $period;
		$days = $days > 0 ? min( 730, $days ) : 30;

		list( $from, $to ) = FW_VI_Reports::range( $days );

		/* translators: %d: number of days */
		return array( 'period' => (string) $days, 'from' => $from, 'to' => $to, 'label' => isset( $labels[ (string) $days ] ) ? $labels[ (string) $days ] : sprintf( __( 'Last %d days', 'fw' ), $days ), 'edited' => '' );
	}

	/**
	 * The same shape as data(), drawn only from the visits of one traffic
	 * channel (table 'hmch', recorded from Visitor Insights 1.0.6 on).
	 *
	 * @return array
	 */
	private static function data_for_channel( $path, $device, $from, $to, $ch ) {
		global $wpdb;

		$page = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . FW_VI_Installer::table( 'pages' ) . ' WHERE path = %s', $path ) ); // phpcs:ignore WordPress.DB
		$out  = array( 'path' => $path, 'device' => $device, 'from' => $from, 'to' => $to, 'ch' => $ch, 'views' => 0, 'elem' => array(), 'grid' => array(), 'scroll' => array(), 'sections' => array(), 'friction' => array(), 'moves' => array() );

		if ( ! $page ) {
			return $out;
		}

		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT kind, item, a, b, SUM(n) n FROM ' . FW_VI_Installer::table( 'hmch' ) . ' WHERE page_id = %d AND device = %s AND ch = %s AND day BETWEEN %s AND %s GROUP BY kind, item, a, b',
			$page, $device, $ch, $from, $to
		) ); // phpcs:ignore WordPress.DB

		$sec = array();
		$fk  = array( 1 => 'r', 2 => 'd', 3 => 'e' );

		foreach ( $rows as $r ) {
			$n = (int) $r->n;
			switch ( $r->kind ) {
				case 'v':
					$out['views'] += $n;
					break;
				case 'e':
					$out['elem'][] = array( $r->item, (int) $r->a, (int) $r->b, $n );
					break;
				case 'c':
					$out['grid'][] = array( (int) $r->a, (int) $r->b, $n );
					break;
				case 's':
					$out['scroll'][] = array( (int) $r->a, $n );
					break;
				case 'r':
					$sec[ $r->item ][0] = ( $sec[ $r->item ][0] ?? 0 ) + $n;
					break;
				case 't':
					$sec[ $r->item ][1] = ( $sec[ $r->item ][1] ?? 0 ) + $n;
					break;
				case 'm':
					$out['moves'][] = array( $r->item, (int) $r->a, (int) $r->b, $n );
					break;
				case 'f':
					$out['friction'][] = array( $r->item, $fk[ (int) $r->a ] ?? 'r', $n );
					break;
			}
		}

		foreach ( $sec as $item => $v ) {
			$out['sections'][] = array( $item, (int) ( $v[0] ?? 0 ), (int) ( $v[1] ?? 0 ) );
		}

		return $out;
	}

	/**
	 * Channel labels for the viewer's channel menu ('' = all).
	 *
	 * @return array
	 */
	public static function channel_choices() {
		return array_merge( array( '' => __( 'All channels', 'fw' ) ), FW_VI_Channels::labels() );
	}

	/**
	 * "Heatmap" in the admin bar on any front-end page.
	 *
	 * @internal
	 *
	 * @param WP_Admin_Bar $bar
	 */
	public function _action_admin_bar( $bar ) {
		if ( ! is_admin_bar_showing() || ! FW_VI_Settings::can_view() || 'view' === FW_VI_Front::mode() ) {
			return;
		}

		$bar->add_node( array(
			'id'    => 'fw-vi-heatmap',
			'title' => '<span class="ab-icon dashicons dashicons-visibility" style="top:2px"></span>' . esc_html__( 'Heatmap', 'fw' ),
			'href'  => self::view_url( FW_VI_Front::path(), false ),
			'meta'  => array( 'title' => __( 'Show this page\'s Visitor Insights heatmap', 'fw' ) ),
		) );
	}

	/**
	 * Everything the overlay draws, for one page, device and period, with the
	 * period's dates and label, and whether there are too few page views to
	 * trust the map.
	 *
	 * @param string     $path
	 * @param string     $device d|t|m
	 * @param string|int $period a number of days, or today / yesterday / edited
	 * @param string     $ch
	 * @param string     $from   Y-m-d, when $period is custom
	 * @param string     $to     Y-m-d, when $period is custom
	 *
	 * @return array
	 */
	public static function data( $path, $device, $period, $ch = '', $from = '', $to = '' ) {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, post_id FROM ' . FW_VI_Installer::table( 'pages' ) . ' WHERE path = %s', $path ) ); // phpcs:ignore WordPress.DB
		$p   = self::period( $period, $row ? (int) $row->post_id : 0, $from, $to );
		$out = '' !== $ch
			? self::data_for_channel( $path, $device, $p['from'], $p['to'], $ch )
			: self::data_for_page( $row ? (int) $row->id : 0, $path, $device, $p['from'], $p['to'] );

		return array_merge( $out, $p, array( 'low' => (int) $out['views'] < self::LOW ) );
	}

	/**
	 * @return array
	 */
	private static function data_for_page( $page, $path, $device, $from, $to ) {
		global $wpdb;

		$out  = array(
			'path'     => $path,
			'device'   => $device,
			'from'     => $from,
			'to'       => $to,
			'views'    => 0,
			'elem'     => array(),
			'grid'     => array(),
			'scroll'   => array(),
			'sections' => array(),
			'friction' => array(),
			'moves'    => array(),
		);

		if ( ! $page ) {
			return $out;
		}

		$where = array( $page, $device, $from, $to );
		$sql   = function ( $cols, $table, $group ) {
			return "SELECT {$cols} FROM " . FW_VI_Installer::table( $table ) . " WHERE page_id = %d AND device = %s AND day BETWEEN %s AND %s GROUP BY {$group}";
		};

		$out['views'] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(views),0) FROM ' . FW_VI_Installer::table( 'views' ) . ' WHERE page_id = %d AND device = %s AND day BETWEEN %s AND %s', $where ) ); // phpcs:ignore WordPress.DB

		foreach ( $wpdb->get_results( $wpdb->prepare( $sql( 'item, ox, oy, SUM(n) n', 'elem', 'item, ox, oy' ), $where ), ARRAY_N ) as $r ) { // phpcs:ignore WordPress.DB
			$out['elem'][] = array( $r[0], (int) $r[1], (int) $r[2], (int) $r[3] );
		}

		foreach ( $wpdb->get_results( $wpdb->prepare( $sql( 'cx, cy, SUM(n) n', 'clicks', 'cx, cy' ), $where ), ARRAY_N ) as $r ) { // phpcs:ignore WordPress.DB
			$out['grid'][] = array( (int) $r[0], (int) $r[1], (int) $r[2] );
		}

		foreach ( $wpdb->get_results( $wpdb->prepare( $sql( 'band, SUM(n) n', 'scroll', 'band' ), $where ), ARRAY_N ) as $r ) { // phpcs:ignore WordPress.DB
			$out['scroll'][] = array( (int) $r[0], (int) $r[1] );
		}

		$out['sections'] = FW_VI_Sections::for_page( $page, $device, $from, $to );

		foreach ( $wpdb->get_results( $wpdb->prepare( $sql( 'item, kind, SUM(n) n', 'friction', 'item, kind' ), $where ), ARRAY_N ) as $r ) { // phpcs:ignore WordPress.DB
			$out['friction'][] = array( $r[0], $r[1], (int) $r[2] );
		}

		foreach ( $wpdb->get_results( $wpdb->prepare( $sql( 'item, a, b, SUM(n) n', 'moves', 'item, a, b' ), $where ), ARRAY_N ) as $r ) { // phpcs:ignore WordPress.DB
			$out['moves'][] = array( $r[0], (int) $r[1], (int) $r[2], (int) $r[3] );
		}

		return $out;
	}
}
