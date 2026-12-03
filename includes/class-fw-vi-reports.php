<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * Reads for the traffic screens. Every query is a range scan on a table's
 * `(page_id, day, …)` primary key or its `day` index.
 */
class FW_VI_Reports {

	/**
	 * The period the screens show, set once per request from the address
	 * (`days` = today / yesterday / a number of days, or `from` + `to`). While
	 * it is set, range() and previous_range() return it whatever number of
	 * days they are passed, so every report follows the one picker.
	 *
	 * @var array|null { key, from, to, days, label }
	 */
	private static $period = null;

	/** The longest range that can be picked. */
	const MAX_DAYS = 730;

	/**
	 * @return array key => label, in menu order
	 */
	public static function presets() {
		return array(
			'today'     => __( 'Today', 'fw' ),
			'yesterday' => __( 'Yesterday', 'fw' ),
			'7'         => __( 'Last 7 days', 'fw' ),
			'30'        => __( 'Last 30 days', 'fw' ),
			'90'        => __( 'Last 90 days', 'fw' ),
			'365'       => __( 'Last 12 months', 'fw' ),
		);
	}

	/**
	 * The earliest day the site still keeps.
	 *
	 * @return string Y-m-d
	 */
	public static function first_day() {
		return wp_date( 'Y-m-d', time() - ( max( 30, (int) FW_VI_Settings::get()['retention_days'] ) - 1 ) * DAY_IN_SECONDS );
	}

	/**
	 * @param string $key  today / yesterday / a number of days / custom
	 * @param string $from Y-m-d, for custom
	 * @param string $to   Y-m-d, for custom
	 *
	 * @return array { key, from, to, days, label }
	 */
	public static function resolve( $key, $from = '', $to = '' ) {
		$today   = wp_date( 'Y-m-d' );
		$presets = self::presets();
		$key     = (string) $key;
		$is_date = function ( $d ) {
			return (bool) preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', (string) $d, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
		};

		if ( 'custom' === $key && $is_date( $from ) && $is_date( $to ) ) {
			if ( $from > $to ) {
				list( $from, $to ) = array( $to, $from );
			}
			$to   = min( $to, $today );
			$from = max( min( $from, $to ), wp_date( 'Y-m-d', strtotime( $to . ' 12:00:00' ) - ( self::MAX_DAYS - 1 ) * DAY_IN_SECONDS ) );
		} elseif ( 'today' === $key ) {
			$from = $to = $today;
		} elseif ( 'yesterday' === $key ) {
			$from = $to = wp_date( 'Y-m-d', time() - DAY_IN_SECONDS );
		} else {
			$key  = isset( $presets[ $key ] ) ? $key : '30';
			$from = wp_date( 'Y-m-d', time() - ( (int) $key - 1 ) * DAY_IN_SECONDS );
			$to   = $today;
		}

		$days = (int) round( ( strtotime( $to . ' 12:00:00' ) - strtotime( $from . ' 12:00:00' ) ) / DAY_IN_SECONDS ) + 1;

		if ( 'custom' === $key ) {
			$fmt   = function ( $d, $year ) {
				return date_i18n( $year ? 'M j, Y' : 'M j', strtotime( $d . ' 12:00:00' ) );
			};
			$label = $from === $to ? $fmt( $from, true ) : $fmt( $from, substr( $from, 0, 4 ) !== substr( $to, 0, 4 ) ) . ' – ' . $fmt( $to, true );
		} else {
			$label = $presets[ $key ];
		}

		return array( 'key' => $key, 'from' => $from, 'to' => $to, 'days' => $days, 'label' => $label );
	}

	/**
	 * The period asked for in the address of this request.
	 *
	 * @return array
	 */
	public static function from_request() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only report filters
		$from = isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '';
		$to   = isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '';
		$key  = isset( $_GET['days'] ) ? sanitize_key( wp_unslash( $_GET['days'] ) ) : '30';
		// phpcs:enable

		return '' !== $from && '' !== $to ? self::resolve( 'custom', $from, $to ) : self::resolve( $key );
	}

	/**
	 * @param array|null $period from resolve(), or null to go back to plain day counts
	 */
	public static function use_period( $period ) {
		self::$period = $period;
	}

	/**
	 * @return array|null
	 */
	public static function period() {
		return self::$period;
	}

	/**
	 * What carries the period in a link or a form.
	 *
	 * @param array|null $period
	 *
	 * @return array days, or from + to
	 */
	public static function period_args( $period = null ) {
		$period = $period ? $period : self::$period;

		if ( ! $period ) {
			return array();
		}

		return 'custom' === $period['key'] ? array( 'from' => $period['from'], 'to' => $period['to'] ) : array( 'days' => $period['key'] );
	}

	/**
	 * Hidden fields that keep the period when a filter form is sent.
	 *
	 * @return string HTML
	 */
	public static function period_inputs() {
		$out = '';
		foreach ( self::period_args() as $k => $v ) {
			$out .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}

		return $out;
	}

	/**
	 * @param int $days
	 *
	 * @return array [from, to] as Y-m-d in the site's timezone, inclusive
	 */
	public static function range( $days ) {
		if ( self::$period ) {
			return array( self::$period['from'], self::$period['to'] );
		}

		$days = max( 1, (int) $days );

		return array( wp_date( 'Y-m-d', time() - ( $days - 1 ) * DAY_IN_SECONDS ), wp_date( 'Y-m-d' ) );
	}

	/**
	 * @param int $days
	 *
	 * @return array views, uniques, engaged (avg seconds per view), pages
	 */
	public static function totals( $days ) {
		list( $from, $to ) = self::range( $days );

		return self::totals_between( $from, $to );
	}

	/**
	 * The period of the same length just before range( $days ).
	 *
	 * @param int $days
	 *
	 * @return array [from, to]
	 */
	public static function previous_range( $days ) {
		if ( self::$period ) {
			$start = strtotime( self::$period['from'] . ' 12:00:00' );

			return array( wp_date( 'Y-m-d', $start - self::$period['days'] * DAY_IN_SECONDS ), wp_date( 'Y-m-d', $start - DAY_IN_SECONDS ) );
		}

		$days = max( 1, (int) $days );

		return array( wp_date( 'Y-m-d', time() - ( 2 * $days - 1 ) * DAY_IN_SECONDS ), wp_date( 'Y-m-d', time() - $days * DAY_IN_SECONDS ) );
	}

	/**
	 * @param string $from Y-m-d
	 * @param string $to   Y-m-d
	 *
	 * @return array views, uniques, engaged, pages
	 */
	public static function totals_between( $from, $to ) {
		global $wpdb;

		$t = FW_VI_Installer::table( 'views' );

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT COALESCE(SUM(views),0) v, COALESCE(SUM(uniques),0) u, COALESCE(SUM(engaged_ms),0) e FROM {$t} WHERE page_id = 0 AND day BETWEEN %s AND %s", $from, $to ) ); // phpcs:ignore WordPress.DB
		$pages = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT page_id) FROM {$t} WHERE page_id > 0 AND day BETWEEN %s AND %s AND views > 0", $from, $to ) ); // phpcs:ignore WordPress.DB

		return array(
			'views'   => (int) $row->v,
			'uniques' => (int) $row->u,
			'engaged' => $row->v ? round( $row->e / $row->v / 1000, 1 ) : 0,
			'pages'   => $pages,
		);
	}

	/**
	 * One entry per day of the range, zero-filled.
	 *
	 * @param int $days
	 *
	 * @return array [ {date, views, uniques} ]
	 */
	public static function series( $days, $page_id = 0 ) {
		global $wpdb;

		list( $from, $to ) = self::range( $days );
		$t    = FW_VI_Installer::table( 'views' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT day, SUM(views) v, SUM(uniques) u FROM {$t} WHERE page_id = %d AND day BETWEEN %s AND %s GROUP BY day", (int) $page_id, $from, $to ), OBJECT_K ); // phpcs:ignore WordPress.DB

		$out = array();
		for ( $ts = strtotime( $from . ' 12:00:00' ), $end = strtotime( $to . ' 12:00:00' ); $ts <= $end; $ts += DAY_IN_SECONDS ) {
			$d     = gmdate( 'Y-m-d', $ts );
			$out[] = array(
				'date'    => $d,
				'views'   => isset( $rows[ $d ] ) ? (int) $rows[ $d ]->v : 0,
				'uniques' => isset( $rows[ $d ] ) ? (int) $rows[ $d ]->u : 0,
			);
		}

		return $out;
	}

	/**
	 * Pages by views, with how many reached half-way down the page.
	 *
	 * @param int $days
	 * @param int $limit
	 *
	 * @return array
	 */
	public static function top_pages( $days, $limit = 20 ) {
		global $wpdb;

		list( $from, $to ) = self::range( $days );
		$v = FW_VI_Installer::table( 'views' );
		$p = FW_VI_Installer::table( 'pages' );
		$s = FW_VI_Installer::table( 'scroll' );

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT p.id, p.path, p.post_id, SUM(v.views) views, SUM(v.uniques) uniques, SUM(v.engaged_ms) engaged
			FROM {$v} v JOIN {$p} p ON p.id = v.page_id
			WHERE v.page_id > 0 AND v.day BETWEEN %s AND %s
			GROUP BY p.id ORDER BY views DESC LIMIT %d",
			$from, $to, $limit
		) ); // phpcs:ignore WordPress.DB

		if ( ! $rows ) {
			return array();
		}

		$ids  = implode( ',', array_map( 'intval', wp_list_pluck( $rows, 'id' ) ) );
		list( $pf, $pt ) = self::previous_range( $days );
		$prev = $wpdb->get_results( $wpdb->prepare( "SELECT page_id, SUM(views) v FROM {$v} WHERE page_id IN ({$ids}) AND day BETWEEN %s AND %s GROUP BY page_id", $pf, $pt ), OBJECT_K ); // phpcs:ignore WordPress.DB
		$half = $wpdb->get_results( $wpdb->prepare( "SELECT page_id, SUM(n) n FROM {$s} WHERE page_id IN ({$ids}) AND band = 50 AND day BETWEEN %s AND %s GROUP BY page_id", $from, $to ), OBJECT_K ); // phpcs:ignore WordPress.DB

		foreach ( $rows as $r ) {
			$r->views   = (int) $r->views;
			$r->uniques = (int) $r->uniques;
			$r->engaged = $r->views ? round( $r->engaged / $r->views / 1000, 1 ) : 0;
			$r->half    = $r->views && isset( $half[ $r->id ] ) ? min( 100, round( 100 * $half[ $r->id ]->n / $r->views ) ) : null;
			$r->title   = $r->post_id ? get_the_title( (int) $r->post_id ) : '';
			$r->prev    = isset( $prev[ $r->id ] ) ? (int) $prev[ $r->id ]->v : 0;
		}

		return $rows;
	}

	/**
	 * Site-wide counts for one dimension.
	 *
	 * @param string $dim ref|us|um|uc|cc|br|os|dev
	 * @param int    $days
	 * @param int    $limit
	 *
	 * @return array [ val => n ]
	 */
	public static function breakdown( $dim, $days, $limit = 10, $page_id = 0 ) {
		global $wpdb;

		list( $from, $to ) = self::range( $days );
		$t    = FW_VI_Installer::table( 'sources' );
		$page = $page_id ? $wpdb->prepare( ' AND page_id = %d', $page_id ) : '';

		return wp_list_pluck( $wpdb->get_results( $wpdb->prepare(
			"SELECT val, SUM(n) n FROM {$t} WHERE dim = %s AND day BETWEEN %s AND %s{$page} GROUP BY val ORDER BY n DESC LIMIT %d",
			$dim, $from, $to, $limit
		) ), 'n', 'val' ); // phpcs:ignore WordPress.DB
	}

	/**
	 * One page's figures for the period, shaped like a top_pages() row.
	 *
	 * @param int $page_id
	 * @param int $days
	 *
	 * @return object|null
	 */
	public static function page( $page_id, $days ) {
		global $wpdb;

		$p   = FW_VI_Installer::table( 'pages' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, path, post_id FROM {$p} WHERE id = %d", $page_id ) ); // phpcs:ignore WordPress.DB

		if ( ! $row ) {
			return null;
		}

		list( $from, $to ) = self::range( $days );
		list( $pf, $pt )   = self::previous_range( $days );
		$v = FW_VI_Installer::table( 'views' );
		$s = FW_VI_Installer::table( 'scroll' );

		$now  = $wpdb->get_row( $wpdb->prepare( "SELECT COALESCE(SUM(views),0) views, COALESCE(SUM(uniques),0) uniques, COALESCE(SUM(engaged_ms),0) engaged FROM {$v} WHERE page_id = %d AND day BETWEEN %s AND %s", $page_id, $from, $to ) ); // phpcs:ignore WordPress.DB
		$prev = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(views),0) FROM {$v} WHERE page_id = %d AND day BETWEEN %s AND %s", $page_id, $pf, $pt ) ); // phpcs:ignore WordPress.DB
		$half = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(n),0) FROM {$s} WHERE page_id = %d AND band = 50 AND day BETWEEN %s AND %s", $page_id, $from, $to ) ); // phpcs:ignore WordPress.DB

		$row->views   = (int) $now->views;
		$row->uniques = (int) $now->uniques;
		$row->engaged = $row->views ? round( $now->engaged / $row->views / 1000, 1 ) : 0;
		$row->half    = $row->views ? min( 100, round( 100 * $half / $row->views ) ) : null;
		$row->title   = $row->post_id ? get_the_title( (int) $row->post_id ) : '';
		$row->prev    = $prev;

		return $row;
	}

	/**
	 * Rows of a per-page table for one page and period.
	 *
	 * @param string $which  table key
	 * @param string $select columns and aggregates
	 * @param string $group  GROUP BY / ORDER BY tail
	 * @param int    $page_id
	 * @param int    $days
	 *
	 * @return array
	 */
	public static function for_page( $which, $select, $group, $page_id, $days ) {
		global $wpdb;

		list( $from, $to ) = self::range( $days );
		$t = FW_VI_Installer::table( $which );

		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT {$select} FROM {$t} WHERE page_id = %d AND day BETWEEN %s AND %s {$group}", $page_id, $from, $to ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Page views seen in the last five minutes. Batches arrive at most a
	 * minute or two late (the rollup runs once a minute), so this trails real
	 * time by about that much.
	 *
	 * @return array visitors, pages [ {path, n} ], devices [ d => n ]
	 */
	public static function live_visitors() {
		global $wpdb;

		$l     = FW_VI_Installer::table( 'live' );
		$p     = FW_VI_Installer::table( 'pages' );
		$since = time() - 300;

		$pages = $wpdb->get_results( $wpdb->prepare( "SELECT p.path, COUNT(*) n FROM {$l} l JOIN {$p} p ON p.id = l.page_id WHERE l.seen >= %d GROUP BY p.path ORDER BY n DESC LIMIT 20", $since ) ); // phpcs:ignore WordPress.DB
		$devs  = $wpdb->get_results( $wpdb->prepare( "SELECT device, COUNT(*) n FROM {$l} WHERE seen >= %d GROUP BY device", $since ), OBJECT_K ); // phpcs:ignore WordPress.DB

		return array(
			'visitors' => array_sum( array_map( 'intval', wp_list_pluck( $pages, 'n' ) ) ),
			'pages'    => array_map( function ( $r ) {
				return array( 'path' => $r->path, 'n' => (int) $r->n );
			}, $pages ),
			'devices'  => array(
				'd' => isset( $devs['d'] ) ? (int) $devs['d']->n : 0,
				't' => isset( $devs['t'] ) ? (int) $devs['t']->n : 0,
				'm' => isset( $devs['m'] ) ? (int) $devs['m']->n : 0,
			),
			'at'       => time(),
		);
	}

	/**
	 * "+12%" / "−8%" / "new" against a previous value, as HTML.
	 *
	 * @param float $now
	 * @param float $before
	 *
	 * @return string
	 */
	public static function change( $now, $before ) {
		if ( ! $before ) {
			return $now ? '<span class="fw-vi-delta is-up">' . esc_html__( 'new', 'fw' ) . '</span>' : '';
		}

		$d = 100 * ( $now - $before ) / $before;

		if ( abs( $d ) < 0.5 ) {
			return '<span class="fw-vi-delta">±0%</span>';
		}

		return sprintf( '<span class="fw-vi-delta %s">%s%s%%</span>', $d > 0 ? 'is-up' : 'is-down', $d > 0 ? '+' : '−', esc_html( number_format_i18n( abs( $d ), 0 ) ) );
	}

	/**
	 * A page's public URL from its stored path (which already includes any
	 * subdirectory the site lives in).
	 *
	 * @param string $path
	 *
	 * @return string
	 */
	public static function url( $path ) {
		$home = wp_parse_url( home_url() );
		$port = isset( $home['port'] ) ? ':' . $home['port'] : '';

		return $home['scheme'] . '://' . $home['host'] . $port . $path;
	}

	/**
	 * Pages visits started on, with how many left without a second page.
	 *
	 * @param int $days
	 * @param int $limit
	 *
	 * @return array
	 */
	public static function entry_pages( $days, $limit = 10 ) {
		return FW_VI_Visits::ends( 'entry', $days, $limit );
	}

	/**
	 * Pages visits ended on.
	 *
	 * @param int $days
	 * @param int $limit
	 *
	 * @return array
	 */
	public static function exit_pages( $days, $limit = 10 ) {
		return FW_VI_Visits::ends( 'exit_page', $days, $limit );
	}
}
