<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * The spreadsheet half of Import / Export. FW_VI_Transfer moves everything in
 * one JSON file; this moves one list at a time as CSV, for people to read, edit
 * and load back: goals, funnels and notes, and the daily rows behind traffic,
 * sources and goal completions (which is also the way to bring in history kept
 * by another tool).
 *
 * What is exported imports back unchanged. Columns are found by their heading,
 * so a spreadsheet may reorder them, and the heading row says which list a file
 * holds. The report downloads (FW_VI_Export) are totals for a period, not rows
 * of days, so they are refused rather than guessed at.
 *
 *   admin-post.php?action=fw_vi_transfer_csv&sheet=traffic&days=90&_wpnonce=…
 */
class FW_VI_Transfer_CSV {

	const ACTION = 'fw_vi_transfer_csv';
	const CHUNK  = 5000;
	const BATCH  = 500;

	/** The `page` of a site-wide row: the totals Overview reads. */
	const SITE = '(all pages)';

	/** Sheet => its columns. Longest first where one could match another. */
	const SHEETS = array(
		'traffic'     => array( 'date', 'page', 'device', 'page_views', 'unique_visitors', 'engaged_seconds' ),
		'sources'     => array( 'date', 'page', 'dimension', 'value', 'page_views' ),
		'completions' => array( 'date', 'page', 'device', 'goal', 'completions', 'value' ),
		'funnels'     => array( 'key', 'funnel', 'step', 'type', 'value' ),
		'goals'       => array( 'key', 'name', 'type', 'pattern' ),
		'notes'       => array( 'date', 'note' ),
	);

	/** Daily sheets: table, columns written, columns a replace overwrites. */
	const TABLES = array(
		'traffic'     => array( 'views', array( 'page_id', 'day', 'device', 'views', 'uniques', 'engaged_ms' ), array( 'views', 'uniques', 'engaged_ms' ) ),
		'sources'     => array( 'sources', array( 'page_id', 'day', 'dim', 'val', 'n' ), array( 'n' ) ),
		'completions' => array( 'goals', array( 'page_id', 'day', 'device', 'goal', 'n', 'value' ), array( 'n', 'value' ) ),
	);

	const DEVICES = array( 'd' => 'desktop', 't' => 'tablet', 'm' => 'mobile' );

	const DIMS = array(
		'ch'  => 'channel',
		'ref' => 'referrer',
		'rp'  => 'referring_page',
		'kw'  => 'keyword',
		'us'  => 'utm_source',
		'um'  => 'utm_medium',
		'uc'  => 'utm_campaign',
		'ut'  => 'utm_term',
		'dev' => 'device',
		'br'  => 'browser',
		'os'  => 'os',
		'cc'  => 'country',
		'ci'  => 'city',
		'ge'  => 'map_point',
	);

	public function __construct() {
		add_action( 'admin_post_' . self::ACTION, array( $this, '_action_export' ) );
	}

	/**
	 * @return array sheet => label
	 */
	public static function labels() {
		return array(
			'goals'       => __( 'Goals', 'fw' ),
			'funnels'     => __( 'Funnels', 'fw' ),
			'notes'       => __( 'Chart notes', 'fw' ),
			'traffic'     => __( 'Daily traffic', 'fw' ),
			'sources'     => __( 'Daily sources', 'fw' ),
			'completions' => __( 'Daily goal completions', 'fw' ),
		);
	}

	/**
	 * Guards a cell against being run as a formula. The mark is taken off again
	 * by take(), and a value that already starts with one gets a second, so the
	 * round trip is exact.
	 *
	 * @param mixed $v
	 *
	 * @return string
	 */
	private static function put( $v ) {
		$v = (string) $v;

		return preg_match( '/^\'*[=+\-@\t\r]/', $v ) && ! is_numeric( $v ) ? "'" . $v : $v;
	}

	/**
	 * @param string|null $v
	 *
	 * @return string
	 */
	private static function take( $v ) {
		$v = (string) $v;

		// Spreadsheets that save "CSV" in the system's own encoding.
		if ( ! preg_match( '//u', $v ) ) {
			$v = function_exists( 'mb_convert_encoding' ) ? (string) mb_convert_encoding( $v, 'UTF-8', 'Windows-1252' ) : wp_check_invalid_utf8( $v, true );
		}

		return preg_match( '/^\'+[=+\-@\t\r]/', $v ) ? substr( $v, 1 ) : $v;
	}

	/* ---------------------------------------------------------------------- *
	 * Export
	 * ---------------------------------------------------------------------- */

	/**
	 * @internal
	 */
	public function _action_export() {
		check_admin_referer( self::ACTION );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to export Visitor Insights.', 'fw' ), 403 );
		}

		$sheet = isset( $_GET['sheet'] ) ? sanitize_key( wp_unslash( $_GET['sheet'] ) ) : '';
		$sheet = isset( self::SHEETS[ $sheet ] ) ? $sheet : 'goals';
		$days  = isset( $_GET['days'] ) ? max( 0, min( 3650, (int) $_GET['days'] ) ) : 0;

		FW_VI_Rollup::run();

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="visitor-insights-' . $sheet . '-' . sanitize_title( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) . '-' . wp_date( 'Y-m-d' ) . '.csv"' );

		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		self::write( $out, $sheet, $days );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	/**
	 * @param resource $out
	 * @param string   $sheet
	 * @param int      $days 0 = everything; daily sheets only
	 */
	public static function write( $out, $sheet, $days = 0 ) {
		$row = function ( array $r ) use ( $out ) {
			fputcsv( $out, array_map( array( __CLASS__, 'put' ), $r ), ',', '"', '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		};

		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- BOM, so spreadsheet apps read UTF-8
		fputcsv( $out, self::SHEETS[ $sheet ], ',', '"', '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		switch ( $sheet ) {
			case 'goals':
				foreach ( (array) get_option( FW_VI_Goals::OPT_GOALS, array() ) as $key => $g ) {
					$row( array( $key, $g['name'], $g['type'], $g['pattern'] ?? '' ) );
				}
				break;

			case 'funnels':
				foreach ( FW_VI_Funnels::all() as $fid => $f ) {
					foreach ( array_values( (array) $f['steps'] ) as $i => $step ) {
						$row( array( $fid, $f['name'], $i + 1, $step[0], $step[1] ) );
					}
				}
				break;

			case 'notes':
				foreach ( FW_VI_Annotations::all() as $a ) {
					$row( array( $a['date'], $a['note'] ) );
				}
				break;

			default:
				self::write_days( $sheet, $days, $row );
		}
	}

	/**
	 * @param string   $sheet
	 * @param int      $days
	 * @param callable $row
	 */
	private static function write_days( $sheet, $days, $row ) {
		global $wpdb;

		$t     = FW_VI_Installer::table( self::TABLES[ $sheet ][0] );
		$pages = FW_VI_Installer::table( 'pages' );
		$since = $days ? $wpdb->prepare( ' AND r.day >= %s', wp_date( 'Y-m-d', time() - ( $days - 1 ) * DAY_IN_SECONDS ) ) : '';
		$order = array(
			'traffic'     => 'r.day, p.path, r.device',
			'sources'     => 'r.day, p.path, r.dim, r.val',
			'completions' => 'r.day, p.path, r.device, r.goal',
		);
		$sql   = "SELECT r.*, p.path FROM {$t} r LEFT JOIN {$pages} p ON p.id = r.page_id WHERE ( r.page_id = 0 OR p.id IS NOT NULL ){$since} ORDER BY {$order[ $sheet ]}";

		$offset = 0;
		do {
			$rows = $wpdb->get_results( $sql . " LIMIT {$offset}, " . self::CHUNK ); // phpcs:ignore WordPress.DB
			foreach ( (array) $rows as $r ) {
				$page = $r->page_id ? FW_VI_Transfer::relative( $r->path ) : self::SITE;

				switch ( $sheet ) {
					case 'traffic':
						$row( array( $r->day, $page, self::DEVICES[ $r->device ] ?? $r->device, $r->views, $r->uniques, number_format( $r->engaged_ms / 1000, 3, '.', '' ) ) );
						break;
					case 'sources':
						$row( array( $r->day, $page, self::DIMS[ $r->dim ] ?? $r->dim, $r->val, $r->n ) );
						break;
					default:
						$row( array( $r->day, $page, self::DEVICES[ $r->device ] ?? $r->device, $r->goal, $r->n, number_format( $r->value / 100, 2, '.', '' ) ) );
				}
			}
			$offset += self::CHUNK;
		} while ( $rows && count( $rows ) === self::CHUNK );
	}

	/* ---------------------------------------------------------------------- *
	 * Import
	 * ---------------------------------------------------------------------- */

	/**
	 * @param string $file path of the uploaded file
	 * @param string $mode merge: what is here wins; replace: the file wins.
	 *
	 * @return array [ type, message ]
	 */
	public static function import( $file, $mode ) {
		$fh = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		if ( ! $fh ) {
			return array( 'error', __( 'That file could not be read.', 'fw' ) );
		}

		// Some locales save with semicolons, and some tools with tabs.
		$line = (string) fgets( $fh );
		$bom  = 0 === strpos( $line, "\xEF\xBB\xBF" );
		$seps = array( ',' => substr_count( $line, ',' ), ';' => substr_count( $line, ';' ), "\t" => substr_count( $line, "\t" ) );
		arsort( $seps );
		$sep = (string) key( $seps );

		fseek( $fh, $bom ? 3 : 0 );
		$head = array_map( function ( $h ) {
			return strtolower( trim( (string) $h ) );
		}, (array) fgetcsv( $fh, 0, $sep, '"', '' ) );

		$sheet = self::detect( $head );

		if ( ! $sheet ) {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions

			return array(
				'error',
				array_intersect( $head, array( 'page_views', 'goal_key', 'completions' ) )
					? __( 'That is a report download: totals for a period, which cannot be turned back into days. Use a spreadsheet from the Import / Export screen instead.', 'fw' )
					: __( 'That spreadsheet\'s heading row does not match any list Visitor Insights can import. Export the list you want first, and keep its headings.', 'fw' ),
			);
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}

		$rows = self::rows( $fh, $sep, $head, $sheet );

		if ( 'goals' === $sheet ) {
			$res = self::import_goals( $rows, $mode );
		} elseif ( 'funnels' === $sheet ) {
			$res = self::import_funnels( $rows, $mode );
		} elseif ( 'notes' === $sheet ) {
			$res = self::import_notes( $rows, $mode );
		} else {
			$res = self::import_days( $sheet, $rows, $mode );
		}

		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		if ( ! isset( self::TABLES[ $sheet ] ) && $res['valid'] ) {
			FW_VI_Collector::maybe_write_config( true );
			FW_VI_Cache::purge(); // goals show in cached pages
		}

		return self::report( $sheet, $res );
	}

	/**
	 * @param string[] $head
	 *
	 * @return string|null
	 */
	private static function detect( array $head ) {
		foreach ( self::SHEETS as $sheet => $cols ) {
			if ( ! array_diff( $cols, $head ) ) {
				return $sheet;
			}
		}

		return null;
	}

	/**
	 * Rows by column name, a line at a time so a long history never sits in
	 * memory as a whole. Columns the sheet does not use are ignored.
	 *
	 * @param resource $fh
	 * @param string   $sep
	 * @param string[] $head
	 * @param string   $sheet
	 *
	 * @return Generator line number => { column: value }
	 */
	private static function rows( $fh, $sep, array $head, $sheet ) {
		$idx  = array_flip( $head );
		$line = 1;

		while ( false !== ( $r = fgetcsv( $fh, 0, $sep, '"', '' ) ) ) {
			$line++;

			if ( array( null ) === $r ) {
				continue; // a blank line
			}

			$out = array();
			foreach ( self::SHEETS[ $sheet ] as $col ) {
				$out[ $col ] = self::take( $r[ $idx[ $col ] ] ?? '' );
			}

			yield $line => $out;
		}
	}

	/**
	 * @return array { valid, written, skipped, why, notes: string[] }
	 */
	private static function result() {
		return array( 'valid' => 0, 'written' => 0, 'skipped' => 0, 'why' => '', 'notes' => array() );
	}

	/**
	 * @param array  $res
	 * @param int    $line
	 * @param string $why
	 */
	private static function skip( array &$res, $line, $why ) {
		$res['skipped']++;

		if ( '' === $res['why'] ) {
			/* translators: 1: line number of the spreadsheet, 2: what is wrong with it */
			$res['why'] = sprintf( __( 'line %1$d: %2$s', 'fw' ), $line, $why );
		}
	}

	/**
	 * @param string $sheet
	 * @param array  $res
	 *
	 * @return array [ type, message ]
	 */
	private static function report( $sheet, array $res ) {
		$label = self::labels()[ $sheet ];

		if ( ! $res['valid'] ) {
			/* translators: 1: list name, 2: "line 2: the date must be written YYYY-MM-DD" */
			return array( 'error', '' !== $res['why'] ? sprintf( __( 'Nothing imported from %1$s, and nothing here was changed. First problem, %2$s.', 'fw' ), $label, $res['why'] ) : sprintf( __( 'Nothing imported: %s has no rows.', 'fw' ), $label ) );
		}

		$count = 'funnels' === $sheet ? _n( '%s funnel', '%s funnels', $res['written'], 'fw' ) : _n( '%s row', '%s rows', $res['written'], 'fw' );
		/* translators: 1: list name, 2: "12 rows" */
		$msg = sprintf( __( '%1$s: %2$s imported.', 'fw' ), $label, sprintf( $count, number_format_i18n( $res['written'] ) ) );

		if ( $res['valid'] > $res['written'] ) {
			$kept = $res['valid'] - $res['written'];
			/* translators: %s: a number */
			$msg .= ' ' . sprintf( _n( '%s was already here and was kept.', '%s were already here and were kept.', $kept, 'fw' ), number_format_i18n( $kept ) );
		}

		if ( $res['skipped'] ) {
			/* translators: 1: a number, 2: "line 2: the date must be written YYYY-MM-DD" */
			$msg .= ' ' . sprintf( _n( '%1$s row was skipped (%2$s).', '%1$s rows were skipped (first, %2$s).', $res['skipped'], 'fw' ), number_format_i18n( $res['skipped'] ), $res['why'] );
		}

		if ( $res['notes'] ) {
			$msg .= ' ' . implode( ' ', $res['notes'] );
		}

		return array( $res['skipped'] || $res['notes'] ? 'warning' : 'success', $msg );
	}

	/**
	 * @param iterable $rows
	 * @param string   $mode
	 *
	 * @return array
	 */
	private static function import_goals( $rows, $mode ) {
		$res  = self::result();
		$file = array();

		foreach ( $rows as $line => $r ) {
			$name = sanitize_text_field( $r['name'] );
			$type = strtolower( trim( $r['type'] ) );
			$key  = FW_VI_Goals::key( '' !== trim( $r['key'] ) ? $r['key'] : $name );

			if ( '' === $name || '' === $key ) {
				self::skip( $res, $line, __( 'a goal needs a name', 'fw' ) );
			} elseif ( ! in_array( $type, array( 'page', 'event' ), true ) ) {
				self::skip( $res, $line, __( 'the type must be page or event', 'fw' ) );
			} elseif ( 'page' === $type && '' === trim( $r['pattern'] ) ) {
				self::skip( $res, $line, __( 'a page goal needs an address', 'fw' ) );
			} else {
				$file[ $key ] = array( 'name' => $name, 'type' => $type, 'pattern' => 'page' === $type ? FW_VI_Goals::clean_pattern( sanitize_text_field( $r['pattern'] ) ) : '' );
			}
		}

		$res['valid'] = count( $file );

		if ( $file ) {
			$here           = (array) get_option( FW_VI_Goals::OPT_GOALS, array() );
			$value          = 'replace' === $mode ? $file : $here + $file;
			$res['written'] = 'replace' === $mode ? count( $file ) : count( $value ) - count( $here );
			update_option( FW_VI_Goals::OPT_GOALS, $value, false );
		}

		return $res;
	}

	/**
	 * @param iterable $rows
	 * @param string   $mode
	 *
	 * @return array
	 */
	private static function import_funnels( $rows, $mode ) {
		$res    = self::result();
		$here   = FW_VI_Funnels::all();
		$groups = array();

		foreach ( $rows as $line => $r ) {
			$name = sanitize_text_field( $r['funnel'] );
			$key  = substr( preg_replace( '/[^a-z0-9_-]+/', '', strtolower( trim( $r['key'] ) ) ), 0, 20 );
			$type = strtolower( trim( $r['type'] ) );
			$step = trim( $r['step'] );
			$val  = trim( sanitize_text_field( $r['value'] ) );

			// A funnel typed in by hand has no key yet: its name finds the one
			// already here, so its history stays with it.
			if ( '' === $key ) {
				foreach ( $here as $fid => $f ) {
					if ( $f['name'] === $name ) {
						$key = $fid;
					}
				}
			}

			$group = '' !== $key ? $key : 'name:' . $name;

			if ( '' === $name ) {
				self::skip( $res, $line, __( 'a funnel needs a name', 'fw' ) );
			} elseif ( ! ctype_digit( $step ) || ! in_array( $type, array( 'page', 'goal' ), true ) || '' === $val ) {
				self::skip( $res, $line, __( 'a step needs a number, the type page or goal, and a value', 'fw' ) );
			} else {
				$groups[ $group ]['key']              = $key;
				$groups[ $group ]['name']             = $groups[ $group ]['name'] ?? $name;
				$groups[ $group ]['line']             = $groups[ $group ]['line'] ?? $line;
				$groups[ $group ]['steps'][ (int) $step ] = FW_VI_Funnels::clean_step( $type, $val );
			}
		}

		$file = array();
		foreach ( $groups as $g ) {
			ksort( $g['steps'] );

			if ( count( $g['steps'] ) < 2 ) {
				self::skip( $res, $g['line'], __( 'a funnel needs at least two steps', 'fw' ) );
				continue;
			}

			$fid          = '' !== $g['key'] ? $g['key'] : FW_VI_Funnels::new_id( $g['name'] );
			$file[ $fid ] = array( 'name' => $g['name'], 'steps' => array_slice( array_values( $g['steps'] ), 0, FW_VI_Funnels::MAX_STEPS ) );
		}

		$res['valid'] = count( $file );

		if ( $file ) {
			$value = array_slice( 'replace' === $mode ? $file : $here + $file, 0, FW_VI_Funnels::MAX, true );

			if ( count( array_diff_key( $file, $value ) ) ) {
				/* translators: %d: the most funnels a site can have */
				$res['notes'][] = sprintf( __( 'A site keeps up to %d funnels, so the rest were left out.', 'fw' ), FW_VI_Funnels::MAX );
			}

			$res['written'] = count( array_intersect_key( $file, 'replace' === $mode ? $value : array_diff_key( $value, $here ) ) );
			update_option( FW_VI_Funnels::OPT, $value, false );
		}

		return $res;
	}

	/**
	 * @param iterable $rows
	 * @param string   $mode
	 *
	 * @return array
	 */
	private static function import_notes( $rows, $mode ) {
		$res  = self::result();
		$here = array();

		foreach ( (array) get_option( FW_VI_Annotations::OPT, array() ) as $a ) {
			$here[ $a['date'] . '|' . $a['note'] ] = $a;
		}

		$file = array();
		foreach ( $rows as $line => $r ) {
			$date = trim( $r['date'] );
			$note = mb_substr( sanitize_text_field( $r['note'] ), 0, 140 );

			if ( ! self::is_date( $date ) ) {
				self::skip( $res, $line, __( 'the date must be written YYYY-MM-DD', 'fw' ) );
			} elseif ( '' === $note ) {
				self::skip( $res, $line, __( 'a note needs some text', 'fw' ) );
			} else {
				$file[ $date . '|' . $note ] = array(
					'id'   => strtolower( wp_generate_password( 8, false, false ) ),
					'date' => $date,
					'note' => $note,
					'user' => get_current_user_id(),
				);
			}
		}

		$res['valid'] = count( $file );

		if ( $file ) {
			// A note already here keeps its id and author either way.
			$value          = 'replace' === $mode ? array_merge( $file, array_intersect_key( $here, $file ) ) : array_merge( $here, array_diff_key( $file, $here ) );
			$res['written'] = 'replace' === $mode ? count( $file ) : count( array_diff_key( $file, $here ) );
			$value          = array_values( $value );

			usort( $value, function ( $a, $b ) {
				return strcmp( $b['date'], $a['date'] );
			} );

			update_option( FW_VI_Annotations::OPT, array_slice( $value, 0, FW_VI_Annotations::MAX ), false );
		}

		return $res;
	}

	/**
	 * @param string   $sheet
	 * @param iterable $rows
	 * @param string   $mode merge: rows already here are kept; replace: the same
	 *                       rows are overwritten. Days and pages the file does not
	 *                       list stay as they are in both.
	 *
	 * @return array
	 */
	private static function import_days( $sheet, $rows, $mode ) {
		global $wpdb;

		list( $table, $cols, $update ) = self::TABLES[ $sheet ];

		$res    = self::result();
		$map    = array();
		$values = array();
		$site   = false;
		$old    = 0;
		$keep   = max( 30, (int) FW_VI_Settings::get()['retention_days'] );
		$cutoff = wp_date( 'Y-m-d', time() - $keep * DAY_IN_SECONDS );
		$ph     = '(' . implode( ',', array_fill( 0, count( $cols ), '%s' ) ) . ')';
		$sql    = 'INSERT' . ( 'replace' === $mode ? '' : ' IGNORE' ) . ' INTO ' . FW_VI_Installer::table( $table ) . ' (`' . implode( '`,`', $cols ) . '`) VALUES ';
		$tail   = 'replace' === $mode ? ' ON DUPLICATE KEY UPDATE ' . implode( ',', array_map( function ( $c ) {
			return "`{$c}` = VALUES(`{$c}`)";
		}, $update ) ) : '';

		$flush = function () use ( &$values, &$res, $wpdb, $sql, $tail, $mode ) {
			if ( $values ) {
				$wpdb->query( $sql . implode( ',', $values ) . $tail ); // phpcs:ignore WordPress.DB
				$res['written'] += 'replace' === $mode ? count( $values ) : max( 0, (int) $wpdb->rows_affected );
				$values          = array();
			}
		};

		FW_VI_Rollup::forget_pages();

		foreach ( $rows as $line => $r ) {
			$row = self::day_row( $sheet, $r );

			if ( is_string( $row ) ) {
				self::skip( $res, $line, $row );
				continue;
			}

			$page = trim( $r['page'] );
			if ( ! isset( $map[ $page ] ) ) {
				$map[ $page ] = self::page_id( $page );
			}
			if ( false === $map[ $page ] ) {
				self::skip( $res, $line, __( 'the page address is too long', 'fw' ) );
				continue;
			}

			$row[0]   = $map[ $page ];
			$site     = $site || 0 === $row[0];
			$old     += $row[1] < $cutoff ? 1 : 0;
			$values[] = $wpdb->prepare( $ph, $row ); // phpcs:ignore WordPress.DB.PreparedSQL
			$res['valid']++;

			if ( count( $values ) >= self::BATCH ) {
				$flush();
			}
		}

		$flush();

		if ( 'traffic' === $sheet && $res['valid'] && ! $site ) {
			/* translators: %s: the text that marks a site-wide row */
			$res['notes'][] = sprintf( __( 'The file has no %s rows, so these days show on each page but not in the site totals on Overview.', 'fw' ), self::SITE );
		}

		if ( $old ) {
			/* translators: 1: a number, 2: number of days */
			$res['notes'][] = sprintf( _n( '%1$s row is older than the %2$d days this site keeps, and the nightly clean-up will remove it. Raise the retention setting to keep it.', '%1$s rows are older than the %2$d days this site keeps, and the nightly clean-up will remove them. Raise the retention setting to keep them.', $old, 'fw' ), number_format_i18n( $old ), $keep );
		}

		return $res;
	}

	/**
	 * @param string $sheet
	 * @param array  $r
	 *
	 * @return array|string the row in table order, page_id still 0, or why not
	 */
	private static function day_row( $sheet, array $r ) {
		$date = trim( $r['date'] );

		if ( ! self::is_date( $date ) ) {
			return __( 'the date must be written YYYY-MM-DD', 'fw' );
		}

		if ( 'sources' === $sheet ) {
			$n   = trim( $r['page_views'] );
			$dim = strtolower( trim( $r['dimension'] ) );
			$dim = (string) ( array_flip( self::DIMS )[ $dim ] ?? $dim );

			if ( ! preg_match( '/^[a-z0-9_]{1,8}$/', $dim ) ) {
				return __( 'the dimension is not one Visitor Insights knows', 'fw' );
			}
			if ( ! ctype_digit( $n ) ) {
				return __( 'page views must be a whole number', 'fw' );
			}

			return array( 0, $date, $dim, mb_substr( $r['value'], 0, 150 ), $n );
		}

		$device = strtolower( trim( $r['device'] ) );
		$device = (string) ( array_flip( self::DEVICES )[ $device ] ?? $device );

		if ( 1 !== strlen( $device ) ) {
			return __( 'the device must be desktop, tablet or mobile', 'fw' );
		}

		if ( 'traffic' === $sheet ) {
			$views = trim( $r['page_views'] );
			$uniq  = trim( $r['unique_visitors'] );
			$secs  = trim( $r['engaged_seconds'] );

			if ( ! ctype_digit( $views ) || ! ctype_digit( $uniq ) ) {
				return __( 'page views and unique visitors must be whole numbers', 'fw' );
			}
			if ( ! is_numeric( $secs ) || $secs < 0 ) {
				return __( 'engaged seconds must be a number', 'fw' );
			}

			return array( 0, $date, $device, $views, $uniq, (string) round( $secs * 1000 ) );
		}

		$goal  = substr( sanitize_text_field( $r['goal'] ), 0, 40 );
		$n     = trim( $r['completions'] );
		$value = trim( $r['value'] );

		if ( '' === $goal ) {
			return __( 'a completion needs a goal', 'fw' );
		}
		if ( ! ctype_digit( $n ) ) {
			return __( 'completions must be a whole number', 'fw' );
		}
		if ( ! is_numeric( $value ) || $value < 0 ) {
			return __( 'the value must be a number', 'fw' );
		}

		return array( 0, $date, $device, $goal, $n, (string) round( $value * 100 ) );
	}

	/**
	 * @param string $date
	 *
	 * @return bool
	 */
	private static function is_date( $date ) {
		return (bool) preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/**
	 * @param string $page a path relative to home, a full address, or SITE
	 *
	 * @return int|false 0 for a site-wide row
	 */
	private static function page_id( $page ) {
		if ( '' === $page || self::SITE === $page ) {
			return 0;
		}

		if ( false !== strpos( $page, '://' ) ) {
			$query = (string) wp_parse_url( $page, PHP_URL_QUERY );
			$page  = FW_VI_Transfer::relative( (string) wp_parse_url( $page, PHP_URL_PATH ) ) . ( '' !== $query ? '?' . $query : '' );
		}

		$path = FW_VI_Transfer::absolute( $page );

		if ( strlen( $path ) > 191 ) {
			return false;
		}

		return FW_VI_Rollup::page_id( false === strpos( $path, '?' ) ? (int) url_to_postid( home_url( FW_VI_Transfer::relative( $path ) ) ) : 0, $path );
	}

	/* ---------------------------------------------------------------------- *
	 * View
	 * ---------------------------------------------------------------------- */

	public static function render() {
		?>
		<div class="fw-vi-card">
			<h2><?php esc_html_e( 'Spreadsheets (CSV)', 'fw' ); ?></h2>
			<p><?php esc_html_e( 'Download one list to read or edit in a spreadsheet, then load it back with Import below. Keep the heading row: it tells Visitor Insights which list a file holds. Settings and A/B tests only travel in the export file above.', 'fw' ); ?></p>
			<form method="get" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
				<?php wp_nonce_field( self::ACTION, '_wpnonce', false ); ?>
				<p>
					<label for="fw-vi-csheet"><?php esc_html_e( 'List', 'fw' ); ?></label>
					<select name="sheet" id="fw-vi-csheet">
						<?php foreach ( self::labels() as $sheet => $label ) : ?>
							<option value="<?php echo esc_attr( $sheet ); ?>"><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					&nbsp; <label for="fw-vi-cdays"><?php esc_html_e( 'Daily lists from', 'fw' ); ?></label>
					<select name="days" id="fw-vi-cdays">
						<option value="0"><?php esc_html_e( 'All time', 'fw' ); ?></option>
						<option value="365"><?php esc_html_e( 'The last 12 months', 'fw' ); ?></option>
						<option value="90"><?php esc_html_e( 'The last 90 days', 'fw' ); ?></option>
						<option value="30"><?php esc_html_e( 'The last 30 days', 'fw' ); ?></option>
					</select>
				</p>
				<p><button type="submit" class="button"><span class="dashicons dashicons-download" style="vertical-align:-4px"></span> <?php esc_html_e( 'Download CSV', 'fw' ); ?></button></p>
			</form>
		</div>
		<?php
	}
}
