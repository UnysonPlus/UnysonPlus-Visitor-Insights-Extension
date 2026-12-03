<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * Section A/B testing: two versions of a section on the same page, each shown
 * to half the page views, with the winner decided by a goal.
 *
 * Both sections are built normally in the page builder. While an experiment
 * runs, a few bytes in <head> pick a variant for this page view (at random,
 * 50/50, before the page paints, so there is no flicker) and CSS hides the
 * other section. The choice is made in the browser, so it works behind page
 * caches. Nothing is stored on the device: a visitor who reloads may see the
 * other variant, and results credit a conversion to the variant the visitor
 * saw last.
 *
 * Results count visitors (today's visitor hash, like funnels) per variant and
 * how many of them completed the goal the same day. Confidence is a two-sided
 * test of the difference between the two conversion rates; at 95 % the result
 * is called. Without JavaScript only version A is shown.
 *
 * Builder ids are stamped on pages with an experiment even when the page is
 * not otherwise tracked (FW_VI_Element_IDs), because the CSS needs them.
 *
 * Page tests (roadmap 8g): version B is another page or draft. While the test
 * runs, page A's URL renders BOTH builder contents, each in a display:contents
 * wrapper, and the same early script shows one: cache-safe, no flicker, one URL.
 * Only the builder content is tested; the title, header image and SEO stay A's.
 *
 * Share (8g): the share of visitors who see B (10-90 %, default 50).
 * Keep (8g): one click ends the test and makes the winner permanent: a section
 * test deletes the losing section from the page; a page test that B wins
 * copies B's builder content into page A. The replaced content is kept on the
 * experiment so Undo can put it back.
 */
class FW_VI_Experiments {

	const OPT = 'fw_ext_vi_experiments';

	/** @var int a draft just copied as version B (preselected in the form) */
	private static $made_copy = 0;

	/** Query args the admin page keeps on its redirect after an action (the copy just made, and its page). */
	public static function redirect_args() {
		if ( ! self::$made_copy ) {
			return array();
		}
		$post = isset( $_POST['exp_post'] ) ? (int) $_POST['exp_post'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		return array( 'exp_type' => 'page', 'exp_post' => $post, 'exp_b_post' => self::$made_copy );
	}

	/** @var array|null experiments for the current request */
	private static $here = null;

	public function __construct() {
		if ( ! is_admin() ) {
			add_action( 'wp_head', array( $this, '_action_head' ), 1 );
			add_filter( 'the_content', array( $this, '_filter_page_test' ), 9999 );
		}
	}

	/**
	 * @return array id => { name, type section|page, post_id, a, b (section ids, or for a page test b = the B post
	 *               id), goal, share (B's share, %), status running|stopped|kept, winner ''|a|b, created, undo }
	 */
	public static function all() {
		$all = (array) get_option( self::OPT, array() );
		foreach ( $all as $id => $x ) {
			$all[ $id ] = array_merge( array( 'type' => 'section', 'share' => 50, 'undo' => null ), (array) $x );
		}
		return $all;
	}

	/** B's share of visitors, 10-90 %. */
	public static function share( array $x ) {
		return max( 10, min( 90, (int) ( isset( $x['share'] ) ? $x['share'] : 50 ) ) );
	}

	/**
	 * Experiments that change what the current page shows (running, or
	 * stopped with a winner). Empty in the admin, the Live Editor and a
	 * heatmap view, where both sections should stay visible.
	 *
	 * @return array
	 */
	public static function here() {
		if ( null !== self::$here ) {
			return self::$here;
		}

		if ( is_admin() || ! did_action( 'wp' ) || 'view' === FW_VI_Front::mode()
			|| isset( $_GET['fw-live-editor'] ) || isset( $_GET['fw-live-editor-frame'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return array();
		}

		$post  = FW_VI_Front::post_id();
		$found = array();

		if ( $post ) {
			foreach ( self::all() as $id => $x ) {
				if ( (int) $x['post_id'] === $post && 'kept' !== $x['status'] && ( 'running' === $x['status'] || ( '' !== $x['winner'] && 'section' === $x['type'] ) ) ) {
					$found[ $id ] = $x;
				}
			}
		}

		return self::$here = $found;
	}

	/**
	 * @internal
	 */
	public function _action_head() {
		$here = self::here();

		if ( ! $here ) {
			return;
		}

		$css = '';
		$run = array();

		foreach ( $here as $id => $x ) {
			$a = esc_attr( $x['a'] );
			$b = esc_attr( $x['b'] );

			if ( 'page' === $x['type'] ) {
				// Page test: both contents are on the page (_filter_page_test); show one. Without JS → A.
				$run[ $id ] = self::share( $x );
				$css .= ".upvi-xp{display:contents}html:not(.upvi-x-{$id}-b) .upvi-xp-b[data-upvi-x=\"{$id}\"],html.upvi-x-{$id}-b .upvi-xp-a[data-upvi-x=\"{$id}\"]{display:none!important}";
			} elseif ( 'running' === $x['status'] ) {
				$run[ $id ] = self::share( $x );
				// No class yet (no JS) → A. Class b → B.
				$css .= "html:not(.upvi-x-{$id}-b) [data-fw-item-id=\"{$b}\"],html.upvi-x-{$id}-b [data-fw-item-id=\"{$a}\"]{display:none!important}";
			} else {
				$css .= '[data-fw-item-id="' . ( 'a' === $x['winner'] ? $b : $a ) . '"]{display:none!important}';
			}
		}

		echo '<style id="upvi-x">' . $css . '</style>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- ids are sanitized keys and esc_attr'd item ids

		if ( $run ) {
			// { id: B's share in % }: each page view picks a version before the page paints.
			echo "<script id=\"upvi-x-js\">(function(e,r){var c=[],x={};for(var i in e){x[i]=Math.random()*100<e[i]?'b':'a';c.push('upvi-x-'+i+'-'+x[i]);}r.className+=' '+c.join(' ');window.UPVIX=x;})("
				. wp_json_encode( (object) $run ) . ",document.documentElement);</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput
		}
	}

	/**
	 * Page tests: page A's builder content and page B's, each in a wrapper the head CSS shows or hides.
	 *
	 * @internal
	 */
	public function _filter_page_test( $content ) {
		static $busy = false;
		if ( $busy || ! in_the_loop() || ! is_main_query() || ! is_singular() ) {
			return $content;
		}
		foreach ( self::here() as $id => $x ) {
			if ( 'page' !== $x['type'] || 'running' !== $x['status'] || (int) get_the_ID() !== (int) $x['post_id'] ) {
				continue;
			}
			$b_post = get_post( (int) $x['b'] );
			if ( ! $b_post || ! function_exists( 'fw_ext_page_builder_get_post_content' ) ) {
				continue;
			}
			$busy = true;
			global $post;
			$keep = $post;
			$post = $b_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- B renders as itself (dynamic content), then A is restored
			setup_postdata( $post );
			$b_html = apply_filters( 'the_content', fw_ext_page_builder_get_post_content( $b_post ) );
			$post = $keep; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			setup_postdata( $post );
			$busy = false;
			$k = esc_attr( $id );
			return '<div class="upvi-xp upvi-xp-a" data-upvi-x="' . $k . '">' . $content . '</div><div class="upvi-xp upvi-xp-b" data-upvi-x="' . $k . '">' . $b_html . '</div>';
		}
		return $content;
	}

	/* ---------------------------------------------------------------------- *
	 * Keep the winner (8g)
	 * ---------------------------------------------------------------------- */

	const META_JSON = 'fw:opt:ext:pb:page-builder:json';

	/** A page's builder tree (array of items) or null. */
	public static function tree( $post_id ) {
		$json = get_post_meta( (int) $post_id, self::META_JSON, true );
		$tree = is_string( $json ) ? json_decode( $json, true ) : null;
		return is_array( $tree ) ? $tree : null;
	}

	/** Store a builder JSON string on a page, the way the builder does (meta, fw_options, post_content). */
	public static function write_json( $post_id, $json ) {
		$post_id = (int) $post_id;
		$content = '';
		$ot      = fw()->backend->option_type( 'page-builder' );
		if ( $ot && method_exists( $ot, 'json_to_shortcodes' ) ) {
			$content = (string) $ot->json_to_shortcodes( $json );
		}
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_content' => $content, 'post_modified' => current_time( 'mysql' ), 'post_modified_gmt' => current_time( 'mysql', 1 ) ), array( 'ID' => $post_id ) ); // phpcs:ignore WordPress.DB
		clean_post_cache( $post_id );
		update_post_meta( $post_id, self::META_JSON, wp_slash( $json ) );
		update_post_meta( $post_id, 'fw:opt:ext:pb:builder-active', true );
		$fw = get_post_meta( $post_id, 'fw_options', true );
		$fw = is_array( $fw ) ? $fw : array();
		$fw['page-builder'] = array( 'json' => $json, 'builder_active' => true );
		update_post_meta( $post_id, 'fw_options', wp_slash( $fw ) );
		if ( class_exists( 'FW_Cache' ) ) {
			try {
				FW_Cache::del( 'fw:ext:page-builder:json-to-shortcodes/' . $post_id );
			} catch ( Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
				// Nothing cached.
			}
		}
		do_action( 'fw_vi_experiment_content_changed', $post_id );
	}

	/** The tree without the item whose unique_id is $uid (anywhere). */
	private static function without( array $items, $uid ) {
		$out = array();
		foreach ( $items as $it ) {
			if ( is_array( $it ) && isset( $it['atts']['unique_id'] ) && (string) $it['atts']['unique_id'] === (string) $uid ) {
				continue;
			}
			if ( is_array( $it ) && ! empty( $it['_items'] ) && is_array( $it['_items'] ) ) {
				$it['_items'] = self::without( $it['_items'], $uid );
			}
			$out[] = $it;
		}
		return $out;
	}

	/**
	 * Make the winner permanent. Returns a notice, or a WP_Error.
	 *
	 * @param string $id
	 * @param string $winner a|b
	 */
	public static function keep( $id, $winner ) {
		$all = self::all();
		if ( ! isset( $all[ $id ] ) || ! in_array( $winner, array( 'a', 'b' ), true ) ) {
			return new WP_Error( 'upvi_x', __( 'Unknown experiment.', 'fw' ) );
		}
		$x    = $all[ $id ];
		$post = (int) $x['post_id'];
		$old  = get_post_meta( $post, self::META_JSON, true );
		if ( ! is_string( $old ) || '' === $old ) {
			return new WP_Error( 'upvi_x', __( 'The page has no builder content to change.', 'fw' ) );
		}
		if ( 'page' === $x['type'] ) {
			if ( 'b' === $winner ) {
				$new = get_post_meta( (int) $x['b'], self::META_JSON, true );
				if ( ! is_string( $new ) || '' === $new ) {
					return new WP_Error( 'upvi_x', __( 'Version B has no builder content.', 'fw' ) );
				}
				self::write_json( $post, $new );
			}
			$note = 'b' === $winner
				? __( 'Kept version B: its content is now the live page. The version B page itself is left as it was; delete it when you are ready.', 'fw' )
				: __( 'Kept version A: the page stays as it is. The version B page is left as it was; delete it when you are ready.', 'fw' );
		} else {
			$tree = json_decode( $old, true );
			if ( ! is_array( $tree ) ) {
				return new WP_Error( 'upvi_x', __( 'The page has no builder content to change.', 'fw' ) );
			}
			$lose = 'a' === $winner ? $x['b'] : $x['a'];
			self::write_json( $post, wp_json_encode( self::without( $tree, $lose ) ) );
			$note = sprintf( __( 'Kept version %s: the other section is removed from the page.', 'fw' ), strtoupper( $winner ) );
		}
		$all[ $id ]['status'] = 'kept';
		$all[ $id ]['winner'] = $winner;
		$all[ $id ]['undo']   = ( 'page' === $x['type'] && 'a' === $winner ) ? null : $old;
		update_option( self::OPT, $all, false );
		return $note;
	}

	/** Put the page back as it was before Keep. */
	public static function undo_keep( $id ) {
		$all = self::all();
		if ( ! isset( $all[ $id ] ) || 'kept' !== $all[ $id ]['status'] ) {
			return new WP_Error( 'upvi_x', __( 'Nothing to undo.', 'fw' ) );
		}
		if ( is_string( $all[ $id ]['undo'] ) && '' !== $all[ $id ]['undo'] ) {
			self::write_json( (int) $all[ $id ]['post_id'], $all[ $id ]['undo'] );
		}
		$all[ $id ]['status'] = 'stopped';
		$all[ $id ]['winner'] = '';
		$all[ $id ]['undo']   = null;
		update_option( self::OPT, $all, false );
		return __( 'Undone: the page is back as it was, and the test is stopped with both versions shown. Start a new test to run it again.', 'fw' );
	}

	/** A draft copy of a page's builder content, to become version B. Returns the new post id or a WP_Error. */
	public static function copy_page( $post_id ) {
		$src  = get_post( (int) $post_id );
		$json = get_post_meta( (int) $post_id, self::META_JSON, true );
		if ( ! $src || ! is_string( $json ) || '' === $json ) {
			return new WP_Error( 'upvi_x', __( 'That page has no builder content to copy.', 'fw' ) );
		}
		$new = wp_insert_post( array(
			'post_type'   => $src->post_type,
			'post_status' => 'draft',
			'post_title'  => sprintf( __( '%s (version B)', 'fw' ), $src->post_title ),
			'post_name'   => $src->post_name . '-version-b',
		), true );
		if ( is_wp_error( $new ) ) {
			return $new;
		}
		self::write_json( $new, $json );
		return (int) $new;
	}

	/* ---------------------------------------------------------------------- *
	 * Rollup
	 * ---------------------------------------------------------------------- */

	/**
	 * Credit exposures and conversions. Touchpoints come from the rollup in
	 * time order: [ts, vh, vid, kind, value, day]; kind 'e' carries "id|a".
	 *
	 * @param array $tps
	 */
	public static function process( array $tps ) {
		global $wpdb;

		$all  = self::all();
		$live = array();

		foreach ( $all as $id => $x ) {
			if ( 'running' === $x['status'] ) {
				$live[ $id ] = $x['goal'];
			}
		}

		$tps = array_values( array_filter( $tps, function ( $tp ) {
			return 'e' === $tp[3] || 'g' === $tp[3];
		} ) );

		if ( ! $live || ! $tps ) {
			return;
		}

		$t      = FW_VI_Installer::table( 'xassign' );
		$assign = array();
		$q      = function ( $v ) use ( $wpdb ) {
			return $wpdb->prepare( '%s', $v );
		};
		$days   = implode( ',', array_map( $q, array_unique( wp_list_pluck( $tps, 5 ) ) ) );

		foreach ( array_chunk( array_unique( wp_list_pluck( $tps, 1 ) ), 500 ) as $chunk ) {
			foreach ( $wpdb->get_results( "SELECT * FROM {$t} WHERE day IN ({$days}) AND vh IN (" . implode( ',', array_map( $q, $chunk ) ) . ')' ) as $r ) { // phpcs:ignore WordPress.DB
				$assign[ "{$r->day}|{$r->exp}|{$r->vh}" ] = array( 'last' => $r->last, 'seen' => $r->seen, 'converted' => (int) $r->converted, 'changed' => false );
			}
		}

		$daily = array();

		foreach ( $tps as $tp ) {
			list( , $vh, , $kind, $value, $day ) = $tp;

			if ( 'e' === $kind ) {
				list( $id, $v ) = explode( '|', $value );

				if ( ! isset( $live[ $id ] ) ) {
					continue;
				}

				$k   = "$day|$id|$vh";
				$row = $assign[ $k ] ?? array( 'last' => $v, 'seen' => '', 'converted' => 0, 'changed' => true );

				if ( false === strpos( $row['seen'], $v ) ) {
					$row['seen']                   .= $v;
					$daily[ "$day|$id|$v" ]['vis'] = ( $daily[ "$day|$id|$v" ]['vis'] ?? 0 ) + 1;
				}

				$row['last']    = $v;
				$row['changed'] = true;
				$assign[ $k ]   = $row;
				continue;
			}

			foreach ( $live as $id => $goal ) {
				$k = "$day|$id|$vh";

				if ( $goal === $value && isset( $assign[ $k ] ) && ! $assign[ $k ]['converted'] ) {
					$assign[ $k ]['converted'] = 1;
					$assign[ $k ]['changed']   = true;
					$v                         = $assign[ $k ]['last'];
					$daily[ "$day|$id|$v" ]['conv'] = ( $daily[ "$day|$id|$v" ]['conv'] ?? 0 ) + 1;
				}
			}
		}

		$rows = array();
		foreach ( $assign as $k => $r ) {
			if ( $r['changed'] ) {
				list( $day, $id, $vh ) = explode( '|', $k );
				$rows[]                = $wpdb->prepare( '(%s,%s,%s,%s,%s,%d)', $day, $id, $vh, $r['last'], $r['seen'], $r['converted'] );
			}
		}
		foreach ( array_chunk( $rows, 400 ) as $chunk ) {
			$wpdb->query( "REPLACE INTO {$t} (day, exp, vh, last, seen, converted) VALUES " . implode( ',', $chunk ) ); // phpcs:ignore WordPress.DB
		}

		if ( $daily ) {
			$rows = array();
			foreach ( $daily as $k => $n ) {
				list( $day, $id, $v ) = explode( '|', $k );
				$rows[]               = $wpdb->prepare( '(%s,%s,%s,%d,%d)', $day, $id, $v, $n['vis'] ?? 0, $n['conv'] ?? 0 );
			}
			$wpdb->query( 'INSERT INTO ' . FW_VI_Installer::table( 'xdaily' ) . ' (day, exp, variant, visitors, conversions) VALUES ' . implode( ',', $rows )
				. ' ON DUPLICATE KEY UPDATE visitors = visitors + VALUES(visitors), conversions = conversions + VALUES(conversions)' ); // phpcs:ignore WordPress.DB
		}
	}

	/* ---------------------------------------------------------------------- *
	 * Results
	 * ---------------------------------------------------------------------- */

	/**
	 * @param string $id
	 *
	 * @return array { a: {visitors, conversions, rate}, b: …, uplift, confidence, winner }
	 */
	public static function results( $id ) {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT variant, SUM(visitors) v, SUM(conversions) c FROM ' . FW_VI_Installer::table( 'xdaily' ) . ' WHERE exp = %s GROUP BY variant', $id ), OBJECT_K ); // phpcs:ignore WordPress.DB
		$out  = array();

		foreach ( array( 'a', 'b' ) as $v ) {
			$n         = isset( $rows[ $v ] ) ? (int) $rows[ $v ]->v : 0;
			$c         = isset( $rows[ $v ] ) ? min( $n, (int) $rows[ $v ]->c ) : 0;
			$out[ $v ] = array( 'visitors' => $n, 'conversions' => $c, 'rate' => $n ? $c / $n : 0 );
		}

		$out['uplift']     = $out['a']['rate'] > 0 ? ( $out['b']['rate'] - $out['a']['rate'] ) / $out['a']['rate'] : null;
		$out['confidence'] = self::confidence( $out['a']['conversions'], $out['a']['visitors'], $out['b']['conversions'], $out['b']['visitors'] );
		$out['winner']     = $out['confidence'] >= 0.95 ? ( $out['b']['rate'] > $out['a']['rate'] ? 'b' : 'a' ) : '';

		return $out;
	}

	/**
	 * Two-proportion z-test, two-sided: the confidence that the two rates
	 * really differ (0–1).
	 */
	public static function confidence( $c1, $n1, $c2, $n2 ) {
		if ( $n1 < 1 || $n2 < 1 ) {
			return 0.0;
		}

		$p  = ( $c1 + $c2 ) / ( $n1 + $n2 );
		$se = sqrt( $p * ( 1 - $p ) * ( 1 / $n1 + 1 / $n2 ) );

		if ( $se <= 0 ) {
			return 0.0;
		}

		$z = abs( $c2 / $n2 - $c1 / $n1 ) / $se;

		return max( 0.0, min( 1.0, self::erf( $z / M_SQRT2 ) ) );
	}

	/**
	 * Abramowitz–Stegun 7.1.26 (|error| < 1.5e-7).
	 */
	private static function erf( $x ) {
		$t = 1 / ( 1 + 0.3275911 * $x );
		$y = 1 - ( ( ( ( ( 1.061405429 * $t - 1.453152027 ) * $t ) + 1.421413741 ) * $t - 0.284496736 ) * $t + 0.254829592 ) * $t * exp( -$x * $x );

		return $y;
	}

	/* ---------------------------------------------------------------------- *
	 * Admin tab
	 * ---------------------------------------------------------------------- */

	/**
	 * @param string $action
	 *
	 * @return string|null
	 */
	public static function handle( $action ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by FW_VI_Admin_Page
		$all = self::all();

		if ( 'exp_copy' === $action ) {
			$post = isset( $_POST['exp_post'] ) ? (int) $_POST['exp_post'] : 0;
			$new  = self::copy_page( $post );
			if ( is_wp_error( $new ) ) {
				return $new->get_error_message();
			}
			self::$made_copy = $new; // preselected as version B in the form below
			return sprintf( __( 'Made a draft copy, "%s". Change it in the Live Editor (link below), then start the test.', 'fw' ), get_the_title( $new ) );
		}

		if ( 'exp_add' === $action ) {
			$name  = isset( $_POST['exp_name'] ) ? sanitize_text_field( wp_unslash( $_POST['exp_name'] ) ) : '';
			$post  = isset( $_POST['exp_post'] ) ? (int) $_POST['exp_post'] : 0;
			$type  = isset( $_POST['exp_type'] ) && 'page' === $_POST['exp_type'] ? 'page' : 'section';
			$a     = isset( $_POST['exp_a'] ) ? sanitize_key( wp_unslash( $_POST['exp_a'] ) ) : '';
			$b     = isset( $_POST['exp_b'] ) ? sanitize_key( wp_unslash( $_POST['exp_b'] ) ) : '';
			$goal  = isset( $_POST['exp_goal'] ) ? FW_VI_Goals::key( wp_unslash( $_POST['exp_goal'] ) ) : '';
			$share = isset( $_POST['exp_share'] ) ? max( 10, min( 90, (int) $_POST['exp_share'] ) ) : 50;

			if ( 'page' === $type ) {
				$a      = '';
				$b      = isset( $_POST['exp_b_post'] ) ? (string) (int) $_POST['exp_b_post'] : '';
				$b_post = $b ? get_post( (int) $b ) : null;
				if ( '' === $name || ! $post || ! $b_post || (int) $b === $post || '' === $goal || ! self::tree( (int) $b ) ) {
					return __( 'A page test needs a name, a page, a different page or draft with builder content as version B, and a goal.', 'fw' );
				}
				foreach ( $all as $x ) {
					if ( 'running' === $x['status'] && (int) $x['post_id'] === $post ) {
						return __( 'This page already has a running experiment.', 'fw' );
					}
				}
			} else {
				$secs = FW_VI_Sections::items_of( $post );
				if ( '' === $name || ! $post || ! isset( $secs[ $a ], $secs[ $b ] ) || $a === $b || '' === $goal ) {
					return __( 'An experiment needs a name, a page, two different sections of that page and a goal.', 'fw' );
				}
				foreach ( $all as $x ) {
					if ( 'running' === $x['status'] && (int) $x['post_id'] === $post && ( 'page' === $x['type'] || array_intersect( array( $a, $b ), array( $x['a'], $x['b'] ) ) ) ) {
						return __( 'One of these sections, or the whole page, is already in a running experiment.', 'fw' );
					}
				}
			}


			$id         = substr( FW_VI_Goals::key( $name ), 0, 14 ) . '-' . strtolower( wp_generate_password( 4, false, false ) );
			$id         = preg_replace( '/[^a-z0-9-]/', '', $id );
			$all[ $id ] = array(
				'name'    => $name,
				'type'    => $type,
				'share'   => $share,
				'post_id' => $post,
				'a'       => $a,
				'b'       => $b,
				'goal'    => $goal,
				'status'  => 'running',
				'winner'  => '',
				'created' => wp_date( 'Y-m-d' ),
			);
			update_option( self::OPT, $all, true );

			return __( 'Experiment started.', 'fw' );
		}

		$id = isset( $_POST['exp'] ) ? sanitize_text_field( wp_unslash( $_POST['exp'] ) ) : '';

		if ( ! isset( $all[ $id ] ) ) {
			return null;
		}

		if ( 'exp_stop' === $action ) {
			$winner                = isset( $_POST['winner'] ) && in_array( $_POST['winner'], array( 'a', 'b' ), true ) ? sanitize_key( $_POST['winner'] ) : '';
			$all[ $id ]['status']  = 'stopped';
			$all[ $id ]['winner']  = $winner;
			update_option( self::OPT, $all, true );

			return $winner
				? __( 'Experiment stopped. Only the winning section is shown now; delete the other one in the builder when you are ready.', 'fw' )
				: __( 'Experiment stopped. Both sections are visible again.', 'fw' );
		}

		if ( 'exp_keep' === $action ) {
			$res = self::keep( $id, isset( $_POST['winner'] ) ? sanitize_key( wp_unslash( $_POST['winner'] ) ) : '' );
			return is_wp_error( $res ) ? $res->get_error_message() : $res;
		}

		if ( 'exp_undo' === $action ) {
			$res = self::undo_keep( $id );
			return is_wp_error( $res ) ? $res->get_error_message() : $res;
		}

		if ( 'exp_delete' === $action ) {
			unset( $all[ $id ] );
			update_option( self::OPT, $all, true );

			return __( 'Experiment removed.', 'fw' );
		}
		// phpcs:enable

		return null;
	}

	/** The Live Editor address of a post (draft or published). */
	private static function editor_url( $post_id ) {
		$url = get_permalink( (int) $post_id );
		if ( 'publish' !== get_post_status( (int) $post_id ) ) {
			$url = add_query_arg( 'preview', 'true', $url );
		}
		return add_query_arg( 'fw-live-editor', '1', $url );
	}

	/**
	 * @param int      $days (unused: an experiment reports its whole run)
	 * @param callable $form_open
	 */
	public static function render( $days, $form_open ) {
		$all   = self::all();
		$goals = FW_VI_Goals::all();

		foreach ( $all as $id => $x ) :
			$r     = self::results( $id );
			$page  = 'page' === $x['type'];
			$items = $page ? array() : FW_VI_Sections::items_of( (int) $x['post_id'] );
			$name  = function ( $v ) use ( $items, $x, $page ) {
				if ( $page ) {
					$pid = 'a' === $v ? (int) $x['post_id'] : (int) $x['b'];
					return get_post( $pid ) ? get_the_title( $pid ) : __( '(page removed)', 'fw' );
				}
				$item = $x[ $v ];
				return isset( $items[ $item ] ) && '' !== $items[ $item ]['label'] ? $items[ $item ]['label'] : __( '(section removed)', 'fw' );
			};
			$conf   = round( 100 * $r['confidence'] );
			$share  = self::share( $x );
			$status = array( 'running' => __( 'Running', 'fw' ), 'stopped' => __( 'Stopped', 'fw' ), 'kept' => __( 'Winner kept', 'fw' ) );
			?>
			<div class="fw-vi-card fw-vi-exp">
				<h2><?php echo esc_html( $x['name'] ); ?>
					<span class="fw-vi-chip is-<?php echo 'running' === $x['status'] ? 'good' : 'none'; ?>"><?php echo esc_html( $status[ $x['status'] ] ?? $x['status'] ); ?></span>
				</h2>
				<p class="description">
					<?php echo esc_html( $page ? __( 'Page test', 'fw' ) : __( 'Section test', 'fw' ) ); ?> ·
					<?php echo esc_html( get_the_title( (int) $x['post_id'] ) ); ?> ·
					<?php echo esc_html( sprintf( __( 'Goal: %s', 'fw' ), $goals[ $x['goal'] ]['name'] ?? $x['goal'] ) ); ?> ·
					<?php echo esc_html( sprintf( __( 'B shown to %d%% of visitors', 'fw' ), $share ) ); ?> ·
					<?php echo esc_html( sprintf( __( 'since %s', 'fw' ), $x['created'] ) ); ?>
				</p>
				<table class="widefat fw-vi-table">
					<thead><tr><th><?php esc_html_e( 'Version', 'fw' ); ?></th><th class="num"><?php esc_html_e( 'Visitors', 'fw' ); ?></th><th class="num"><?php esc_html_e( 'Completed the goal', 'fw' ); ?></th><th class="num"><?php esc_html_e( 'Rate', 'fw' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( array( 'a', 'b' ) as $v ) : ?>
						<tr class="<?php echo $r['winner'] === $v || $x['winner'] === $v ? 'fw-vi-win' : ''; ?>">
							<td><strong><?php echo esc_html( strtoupper( $v ) ); ?></strong> · <?php echo esc_html( $name( $v ) ); ?>
								<?php if ( $page && 'b' === $v && get_post( (int) $x['b'] ) ) : ?> · <a href="<?php echo esc_url( self::editor_url( (int) $x['b'] ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Edit', 'fw' ); ?></a><?php endif; ?></td>
							<td class="num"><?php echo esc_html( number_format_i18n( $r[ $v ]['visitors'] ) ); ?></td>
							<td class="num"><?php echo esc_html( number_format_i18n( $r[ $v ]['conversions'] ) ); ?></td>
							<td class="num"><?php echo esc_html( number_format_i18n( 100 * $r[ $v ]['rate'], 1 ) . '%' ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<p class="fw-vi-verdict">
					<?php
					if ( 'kept' === $x['status'] ) {
						echo esc_html( sprintf( __( 'Version %s was kept.', 'fw' ), strtoupper( $x['winner'] ) ) );
					} elseif ( $r['a']['visitors'] + $r['b']['visitors'] < 100 ) {
						esc_html_e( 'Too early to tell — wait for at least 100 visitors.', 'fw' );
					} elseif ( $r['winner'] ) {
						echo esc_html( sprintf( __( 'Version %1$s is better, with %2$s%% confidence.', 'fw' ), strtoupper( $r['winner'] ), $conf ) );
						if ( null !== $r['uplift'] ) {
							echo ' ' . esc_html( $r['uplift'] >= 0
								? sprintf( __( 'B converts %s%% better than A.', 'fw' ), number_format_i18n( 100 * $r['uplift'], 0 ) )
								: sprintf( __( 'B converts %s%% worse than A.', 'fw' ), number_format_i18n( -100 * $r['uplift'], 0 ) ) );
						}
					} else {
						echo esc_html( sprintf( __( 'No clear winner yet (%s%% confidence; 95%% is needed).', 'fw' ), $conf ) );
					}
					?>
				</p>
				<div class="fw-vi-exp__actions">
					<?php if ( 'kept' !== $x['status'] ) : ?>
						<?php foreach ( array( 'a', 'b' ) as $v ) :
							$what = $page
								? ( 'b' === $v ? __( 'Copies version B\'s content into the live page (the current content can be put back with Undo).', 'fw' ) : __( 'Ends the test; the page stays as it is.', 'fw' ) )
								: __( 'Ends the test and deletes the other section from the page (Undo puts it back).', 'fw' );
							?>
							<form method="post" onsubmit="return confirm(<?php echo esc_attr( wp_json_encode( sprintf( __( 'Keep version %s? %s', 'fw' ), strtoupper( $v ), $what ) ) ); ?>)">
								<?php call_user_func( $form_open, 'exp_keep' ); ?>
								<input type="hidden" name="exp" value="<?php echo esc_attr( $id ); ?>">
								<input type="hidden" name="winner" value="<?php echo esc_attr( $v ); ?>">
								<button class="button<?php echo $r['winner'] === $v ? ' button-primary' : ''; ?>"><?php echo esc_html( sprintf( __( 'Keep %s', 'fw' ), strtoupper( $v ) ) ); ?></button>
							</form>
						<?php endforeach; ?>
						<?php if ( 'running' === $x['status'] ) : ?>
							<form method="post">
								<?php call_user_func( $form_open, 'exp_stop' ); ?>
								<input type="hidden" name="exp" value="<?php echo esc_attr( $id ); ?>">
								<input type="hidden" name="winner" value="">
								<button class="button-link"><?php esc_html_e( 'Stop without choosing', 'fw' ); ?></button>
							</form>
						<?php endif; ?>
					<?php else : ?>
						<form method="post">
							<?php call_user_func( $form_open, 'exp_undo' ); ?>
							<input type="hidden" name="exp" value="<?php echo esc_attr( $id ); ?>">
							<button class="button"><?php esc_html_e( 'Undo keep', 'fw' ); ?></button>
						</form>
					<?php endif; ?>
					<form method="post">
						<?php call_user_func( $form_open, 'exp_delete' ); ?>
						<input type="hidden" name="exp" value="<?php echo esc_attr( $id ); ?>">
						<button class="button-link button-link-delete"><?php esc_html_e( 'Remove from this list', 'fw' ); ?></button>
					</form>
				</div>
			</div>
			<?php
		endforeach;

		self::render_form( $form_open, $goals );
	}

	/**
	 * @param callable $form_open
	 * @param array    $goals
	 */
	private static function render_form( $form_open, array $goals ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing
		if ( ! self::$made_copy && isset( $_GET['exp_b_post'] ) ) {
			self::$made_copy = (int) $_GET['exp_b_post'];
		}
		$post  = isset( $_GET['exp_post'] ) ? (int) $_GET['exp_post'] : ( isset( $_POST['exp_post'] ) ? (int) $_POST['exp_post'] : 0 );
		$type  = ( isset( $_GET['exp_type'] ) && 'page' === $_GET['exp_type'] ) || self::$made_copy || ( isset( $_POST['exp_type'] ) && 'page' === $_POST['exp_type'] ) ? 'page' : 'section';
		// phpcs:enable
		$pages = get_posts( array(
			'post_type'      => 'any',
			'post_status'    => 'publish',
			'posts_per_page' => 200,
			'meta_key'       => self::META_JSON, // phpcs:ignore WordPress.DB.SlowDBQuery
			'orderby'        => 'title',
			'order'          => 'ASC',
		) );
		$drafts = get_posts( array(
			'post_type'      => 'any',
			'post_status'    => array( 'publish', 'draft', 'private', 'pending' ),
			'posts_per_page' => 300,
			'meta_key'       => self::META_JSON, // phpcs:ignore WordPress.DB.SlowDBQuery
			'orderby'        => 'modified',
			'order'          => 'DESC',
		) );
		$secs  = $post ? array_filter( FW_VI_Sections::items_of( $post ), function ( $i ) {
			return $i['section'];
		} ) : array();
		$shares = array( 10, 20, 30, 40, 50, 60, 70, 80, 90 );
		?>
		<div class="fw-vi-card">
			<h2><?php esc_html_e( 'Start an experiment', 'fw' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Test two versions of a section, or two versions of a whole page. A share of the visitors sees B, the rest see A, and the goal decides which works better. When it is clear, keep the winner with one click.', 'fw' ); ?></p>
			<form method="get" class="fw-vi-form">
				<input type="hidden" name="page" value="<?php echo esc_attr( FW_VI_Admin_Page::PAGE_SLUG ); ?>">
				<input type="hidden" name="tab" value="experiments">
				<label><?php esc_html_e( 'Test', 'fw' ); ?>
					<select name="exp_type" onchange="this.form.submit()">
						<option value="section" <?php selected( $type, 'section' ); ?>><?php esc_html_e( 'Two versions of a section', 'fw' ); ?></option>
						<option value="page" <?php selected( $type, 'page' ); ?>><?php esc_html_e( 'Two versions of a page', 'fw' ); ?></option>
					</select>
				</label>
				<label><?php esc_html_e( 'Page', 'fw' ); ?>
					<select name="exp_post" onchange="this.form.submit()">
						<option value=""><?php esc_html_e( 'Choose a page…', 'fw' ); ?></option>
						<?php foreach ( $pages as $p ) : ?>
							<option value="<?php echo (int) $p->ID; ?>" <?php selected( $post, $p->ID ); ?>><?php echo esc_html( get_the_title( $p ) . ' (' . $p->post_type . ')' ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
			</form>
			<?php if ( $post && 'page' === $type ) : ?>
				<p class="description"><?php esc_html_e( 'Version B is another page or draft with the new design: visitors keep the same address, and only the builder content changes (the title, header image and SEO stay this page\'s). No version B yet? Make a copy, change it in the Live Editor, then come back.', 'fw' ); ?></p>
				<form method="post" class="fw-vi-form">
					<?php call_user_func( $form_open, 'exp_copy' ); ?>
					<input type="hidden" name="exp_post" value="<?php echo (int) $post; ?>">
					<input type="hidden" name="exp_type" value="page">
					<button class="button"><?php esc_html_e( 'Make a draft copy as version B', 'fw' ); ?></button>
					<?php if ( self::$made_copy ) : ?>
						<a class="button button-link" href="<?php echo esc_url( self::editor_url( self::$made_copy ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open the copy in the Live Editor', 'fw' ); ?></a>
					<?php endif; ?>
				</form>
			<?php endif; ?>
			<?php if ( $post && ( 'page' === $type || count( $secs ) >= 2 ) ) : ?>
				<form method="post" class="fw-vi-form">
					<?php call_user_func( $form_open, 'exp_add' ); ?>
					<input type="hidden" name="exp_post" value="<?php echo (int) $post; ?>">
					<input type="hidden" name="exp_type" value="<?php echo esc_attr( $type ); ?>">
					<label><?php esc_html_e( 'Name', 'fw' ); ?> <input type="text" name="exp_name" class="regular-text" required placeholder="<?php echo esc_attr( 'page' === $type ? __( 'e.g. New pricing page', 'fw' ) : __( 'e.g. Hero headline', 'fw' ) ); ?>"></label>
					<?php if ( 'page' === $type ) : ?>
						<label><?php esc_html_e( 'Version B (the challenger)', 'fw' ); ?>
							<select name="exp_b_post" required>
								<option value=""><?php esc_html_e( 'Choose a page or draft…', 'fw' ); ?></option>
								<?php foreach ( $drafts as $p ) : if ( (int) $p->ID === $post ) { continue; } ?>
									<option value="<?php echo (int) $p->ID; ?>" <?php selected( self::$made_copy, $p->ID ); ?>><?php echo esc_html( get_the_title( $p ) . ' (' . $p->post_status . ')' ); ?></option>
								<?php endforeach; ?>
							</select>
						</label>
					<?php else : ?>
						<?php foreach ( array( 'a' => __( 'Version A (the current one)', 'fw' ), 'b' => __( 'Version B (the challenger)', 'fw' ) ) as $v => $label ) : ?>
							<label><?php echo esc_html( $label ); ?>
								<select name="exp_<?php echo esc_attr( $v ); ?>" required>
									<?php $i = 0; foreach ( $secs as $sid => $s ) : $i++; ?>
										<option value="<?php echo esc_attr( $sid ); ?>" <?php selected( 'b' === $v && 2 === $i ); ?>><?php echo esc_html( $i . '. ' . ( '' !== $s['label'] ? $s['label'] : __( 'Section', 'fw' ) ) ); ?></option>
									<?php endforeach; ?>
								</select>
							</label>
						<?php endforeach; ?>
					<?php endif; ?>
					<label><?php esc_html_e( 'Show B to', 'fw' ); ?>
						<select name="exp_share">
							<?php foreach ( $shares as $sh ) : ?>
								<option value="<?php echo (int) $sh; ?>" <?php selected( 50, $sh ); ?>><?php echo esc_html( sprintf( __( '%d%% of visitors', 'fw' ), $sh ) ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
					<label><?php esc_html_e( 'Goal', 'fw' ); ?>
						<select name="exp_goal" required>
							<?php foreach ( $goals as $key => $g ) : ?>
								<?php if ( $g['enabled'] ) : ?><option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $g['name'] ); ?></option><?php endif; ?>
							<?php endforeach; ?>
						</select>
					</label>
					<button class="button button-primary"><?php esc_html_e( 'Start', 'fw' ); ?></button>
				</form>
			<?php elseif ( $post ) : ?>
				<p><?php esc_html_e( 'This page needs at least two sections. Build version B of the section under version A first, or test the whole page.', 'fw' ); ?></p>
			<?php endif; ?>
			<?php if ( ! $goals ) : ?>
				<p class="description"><?php esc_html_e( 'You need a goal first — add one on the Goals tab.', 'fw' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}
}
