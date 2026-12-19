<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * Keeps the site team's own browsers out of the statistics, also after they
 * log out.
 *
 * "Logged-in users" leaves editors out while they are logged in. The same
 * person on the same computer became a visitor the moment they logged out, so
 * every check of the public site, and every test of a form, counted. Now a
 * browser used by someone who can edit content is remembered in a cookie, and
 * its visits are not counted from then on. Settings shows the state of the
 * browser in use and turns it on or off; that choice is kept.
 *
 * A cookie, not localStorage like the visitor's opt-out, because server-side
 * counts (a sent form, an order, a 404, a search) must see it too. Visitors
 * never get it: it is set only for people who can edit content.
 *
 * The cookie must never change the HTML of a page. A page cache may keep the
 * copy made for this browser and serve it to everyone, so the page always
 * carries the tracker and vi-core.js reads the cookie.
 */
class FW_VI_Own_Browser {

	const COOKIE = 'upvi_own'; // '1' = left out, '0' = counted on purpose

	public function __construct() {
		add_action( 'admin_init', array( $this, '_action_admin_init' ) );
		add_action( 'wp_login', array( $this, '_action_login' ), 10, 2 );
	}

	/**
	 * Off when the site counts everyone, editors included.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return 'all' !== FW_VI_Settings::get()['logged_in'];
	}

	/**
	 * Whether this request comes from a browser that is left out. For
	 * server-side counts only, never to decide what a page contains.
	 *
	 * @return bool
	 */
	public static function is_own() {
		return self::enabled() && isset( $_COOKIE[ self::COOKIE ] ) && '1' === $_COOKIE[ self::COOKIE ];
	}

	/**
	 * @internal
	 */
	public function _action_admin_init() {
		if ( ! wp_doing_ajax() && current_user_can( 'edit_posts' ) ) {
			self::remember();
		}
	}

	/**
	 * A login that goes straight to the public site never opens the admin.
	 *
	 * @internal
	 *
	 * @param string  $login
	 * @param WP_User $user
	 */
	public function _action_login( $login, $user = null ) {
		if ( $user instanceof WP_User && user_can( $user, 'edit_posts' ) ) {
			self::remember();
		}
	}

	/**
	 * Leave this browser out, unless someone already chose for it.
	 */
	private static function remember() {
		if ( self::enabled() && ! isset( $_COOKIE[ self::COOKIE ] ) ) {
			self::set( true );
		}
	}

	/**
	 * @param bool $own true = do not count this browser
	 */
	public static function set( $own ) {
		$value                    = $own ? '1' : '0';
		$_COOKIE[ self::COOKIE ] = $value;

		if ( headers_sent() ) {
			return;
		}

		// WordPress in its own folder: the admin and the public site have different paths.
		foreach ( array_unique( array( COOKIEPATH, SITECOOKIEPATH ) ) as $path ) {
			setcookie( self::COOKIE, $value, array(
				'expires'  => time() + 400 * DAY_IN_SECONDS, // the longest browsers keep one
				'path'     => $path ? $path : '/',
				'domain'   => (string) COOKIE_DOMAIN,
				'secure'   => is_ssl() && 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ),
				'httponly' => false, // vi-core.js reads it
				'samesite' => 'Lax',
			) );
		}
	}

	/**
	 * The buttons on the Settings screen.
	 *
	 * @param string $action
	 *
	 * @return string|null the notice, null when the action is not ours
	 */
	public static function handle( $action ) {
		if ( 'own_on' === $action ) {
			self::set( true );

			return __( 'Visits from this browser are no longer counted.', 'fw' );
		}

		if ( 'own_off' === $action ) {
			self::set( false );

			return __( 'Visits from this browser are counted from now on, while you are logged out.', 'fw' );
		}

		return null;
	}

	/**
	 * The "Your own visits" card on the Settings screen.
	 *
	 * @param string $url   form target
	 * @param string $nonce nonce action
	 */
	public static function render( $url, $nonce ) {
		$own = self::is_own();
		?>
		<div class="fw-vi-card fw-vi-status">
			<h2><?php esc_html_e( 'Your own visits', 'fw' ); ?></h2>
			<?php if ( ! self::enabled() ) : ?>
				<p><span class="dashicons dashicons-info"></span> <?php esc_html_e( 'Everyone is counted, you included, because "Logged-in users" below is set to track everyone.', 'fw' ); ?></p>
			<?php else : ?>
				<p><?php echo $own
					? '<span class="dashicons dashicons-yes-alt"></span> <strong>' . esc_html__( 'Visits from this browser are not counted,', 'fw' ) . '</strong> ' . esc_html__( 'logged in or not.', 'fw' )
					: '<span class="dashicons dashicons-warning" style="color:#d63638"></span> <strong>' . esc_html__( 'Visits from this browser are counted', 'fw' ) . '</strong> ' . esc_html__( 'while you are logged out.', 'fw' ); ?></p>
				<p class="description"><?php esc_html_e( 'Any browser used to log in as someone who can edit content is left out by itself. To leave out your phone or another browser, log in there once. A private window is always counted, so use one to test the statistics.', 'fw' ); ?></p>
				<form method="post" action="<?php echo esc_url( $url ); ?>">
					<?php wp_nonce_field( $nonce ); ?>
					<input type="hidden" name="fw_vi_action" value="<?php echo $own ? 'own_off' : 'own_on'; ?>" />
					<button type="submit" class="button button-small"><?php echo $own ? esc_html__( 'Count visits from this browser', 'fw' ) : esc_html__( 'Do not count this browser', 'fw' ); ?></button>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}
}
