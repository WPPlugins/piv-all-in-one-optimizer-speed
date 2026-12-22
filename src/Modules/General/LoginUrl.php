<?php
namespace Lumen\Modules\General;

use Lumen\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Custom login URL. Direct requests to wp-login.php, wp-register.php, wp-signup.php and wp-admin (for guests)
 * are blocked according to the chosen behavior; the login form opens at your own slug.
 *
 * Emergency exit (does not change the DB): define( 'LUMEN_LOGIN_URL_DISABLE', true ); in wp-config.php
 * or the file wp-content/lumen-login-reset.txt.
 */
final class LoginUrl {

	private const RESERVED = [
		'wp-admin', 'wp-login', 'wp-content', 'wp-includes', 'wp-json', 'wp-sitemap', 'wp-cron', 'wp', 'login', 'admin',
		'dashboard', 'feed', 'rss', 'atom', 'sitemap', 'robots', 'xmlrpc', 'embed', 'comments', 'trackback', 'page',
		'category', 'tag', 'author', 'search', 'attachment', 'wp-signup', 'wp-register', 'wp-activate',
	];

	private string $slug = '';
	private bool $direct = false;

	/* ---------- Emergency switches and settings ---------- */

	public static function disabled(): bool {
		return ( defined( 'LUMEN_LOGIN_URL_DISABLE' ) && LUMEN_LOGIN_URL_DISABLE )
			|| is_file( WP_CONTENT_DIR . '/lumen-login-reset.txt' );
	}

	public static function slug(): string {
		return (string) Options::get( 'general', 'login_url', '' );
	}

	public static function url( ?string $scheme = null ): string {
		$slug = self::slug();
		return get_option( 'permalink_structure' )
			? trailingslashit( home_url( '/', $scheme ) . $slug )
			: home_url( '/', $scheme ) . '?' . $slug;
	}

	/* ---------- Boot ---------- */

	public function boot(): void {
		$this->slug = self::slug();
		if ( $this->slug === '' || self::disabled() || is_multisite() || defined( 'WP_CLI' ) || ! preg_match( '#^[a-z0-9-]+$#', $this->slug ) ) {
			return;
		}
		$this->detect();

		add_action( 'setup_theme', [ $this, 'guard_customizer' ], 1 ); // the Customizer calls auth_redirect before wp_loaded
		add_action( 'wp_loaded', [ $this, 'wp_loaded' ], 9 );
		add_filter( 'site_url', [ $this, 'filter_site_url' ], 10, 3 );
		add_filter( 'network_site_url', [ $this, 'filter_site_url' ], 10, 3 );
		add_filter( 'wp_redirect', [ $this, 'filter_redirect' ], 10 );
		add_filter( 'site_option_welcome_email', [ $this, 'welcome_email' ] );
	}

	/** Detects the request type before WordPress parses the URL (like plugins_loaded in the classic approach). */
	private function detect(): void {
		global $pagenow;
		$uri     = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$parsed  = wp_parse_url( $uri );
		$path    = isset( $parsed['path'] ) ? untrailingslashit( rawurldecode( $parsed['path'] ) ) : '';
		$is_file = static fn( string $name ) => substr( $path, -strlen( $name ) ) === $name;

		if ( ! is_admin() && ( $is_file( 'wp-login.php' ) || $is_file( 'wp-register.php' ) || $is_file( 'wp-signup.php' ) || $path === untrailingslashit( (string) site_url( 'wp-login', 'relative' ) ) ) ) {
			$this->direct         = true;
			$_SERVER['REQUEST_URI'] = trailingslashit( '/' . str_repeat( '-/', 10 ) );
			$pagenow              = 'index.php';
		} elseif ( $path === untrailingslashit( (string) home_url( $this->slug, 'relative' ) ) || ( ! get_option( 'permalink_structure' ) && isset( $_GET[ $this->slug ] ) && empty( $_GET[ $this->slug ] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$pagenow = 'wp-login.php';
		}
	}

	public function wp_loaded(): void {
		if ( ! apply_filters( 'lumen_login_url_active', true ) ) {
			return;
		}
		global $pagenow;
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path = (string) ( wp_parse_url( $uri, PHP_URL_PATH ) ?? '' );

		if ( is_admin() && ! is_user_logged_in() && ! defined( 'DOING_AJAX' ) && ! defined( 'DOING_CRON' ) && ! defined( 'WP_INSTALLING' )
			&& ! in_array( $pagenow, [ 'admin-post.php', 'upgrade.php', 'install.php' ], true )
			&& ! ( ! empty( $_GET['adminhash'] ) && substr( $path, -19 ) === '/wp-admin/options.php' ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$this->block( true );
		}
		if ( ! is_user_logged_in() && $pagenow === 'customize.php' ) {
			$this->block( true );
		}

		if ( $pagenow === 'wp-login.php' && $path !== trailingslashit( $path ) && get_option( 'permalink_structure' ) ) {
			$query = ! empty( $_SERVER['QUERY_STRING'] ) ? '?' . sanitize_text_field( wp_unslash( $_SERVER['QUERY_STRING'] ) ) : '';
			wp_safe_redirect( trailingslashit( self::url() ) . $query );
			exit;
		}
		if ( $this->direct ) {
			$this->block( false );
		}
		if ( $pagenow === 'wp-login.php' ) {
			global $error, $interim_login, $action, $user_login;
			if ( is_user_logged_in() && ! isset( $_REQUEST['action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
				wp_safe_redirect( admin_url() );
				exit;
			}
			require_once ABSPATH . 'wp-login.php';
			exit;
		}
	}

	/* ---------- URL rewriting ---------- */

	public function filter_site_url( $url, $path = '', $scheme = null ) {
		return $this->rewrite( $url, $scheme );
	}

	public function guard_customizer(): void {
		global $pagenow;
		if ( ! is_user_logged_in() && $pagenow === 'customize.php' ) {
			$this->block( true );
		}
	}

	public function filter_redirect( $location ) {
		// Redirecting a guest to the login form with reauth must not reveal the login address.
		if ( is_string( $location ) && strpos( $location, 'wp-login.php' ) !== false && strpos( $location, 'reauth' ) !== false && ! is_user_logged_in() ) {
			$query = [];
			wp_parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $query );
			if ( ! empty( $query['redirect_to'] ) && ! empty( $query['reauth'] ) ) {
				$inner = [];
				wp_parse_str( (string) wp_parse_url( (string) $query['redirect_to'], PHP_URL_QUERY ), $inner );
				if ( ! isset( $inner['newuseremail'] ) ) {
					$this->block( is_admin() );
				}
			}
		}
		return $this->rewrite( $location );
	}

	private function rewrite( $url, $scheme = null ) {
		if ( ! is_string( $url ) || strpos( $url, 'wp-login.php' ) === false ) {
			return $url;
		}
		$scheme = is_ssl() ? 'https' : $scheme;
		$parts  = explode( '?', $url, 2 );
		if ( isset( $parts[1] ) ) {
			parse_str( $parts[1], $query );
			if ( isset( $query['login'] ) ) {
				$query['login'] = rawurlencode( (string) $query['login'] );
			}
			return add_query_arg( $query, self::url( $scheme ) );
		}
		return self::url( $scheme );
	}

	public function welcome_email( $value ) {
		return is_string( $value ) ? str_replace( [ 'wp-login.php', 'wp-admin' ], trailingslashit( $this->slug ), $value ) : $value;
	}

	/* ---------- Blocking ---------- */

	/** @param bool $admin_context true if the request goes through wp-admin (the theme is not loaded there) */
	private function block( bool $admin_context ): void {
		$behavior = (string) Options::get( 'general', 'login_url_behavior', '' );

		if ( $behavior === 'home' ) {
			wp_safe_redirect( home_url( '/' ) );
			exit;
		}
		if ( $behavior === 'redirect' ) {
			$target = (string) Options::get( 'general', 'login_url_redirect', '' );
			wp_safe_redirect( $target !== '' ? home_url( '/' . ltrim( $target, '/' ) ) : home_url( '/' ) );
			exit;
		}
		if ( $behavior === '404' ) {
			$this->render_404( $admin_context );
		}
		$message = (string) Options::get( 'general', 'login_url_message', '' );
		wp_die( esc_html( $message !== '' ? $message : __( 'This is disabled.', 'piv-all-in-one-optimizer-speed' ) ), '', [ 'response' => 403 ] );
	}

	private function render_404( bool $admin_context ): void {
		nocache_headers();
		if ( ! $admin_context ) {
			// A normal 404 in the theme template (works for block themes too): the URL has already been replaced with a non-existent one.
			global $wp, $wp_query, $wp_the_query, $wp_rewrite, $wpdb, $post, $posts;
			wp();
			if ( $wp_query instanceof \WP_Query ) {
				$wp_query->set_404();
			}
			status_header( 404 );
			// The same steps core takes before it includes a template: the theme's 404 template (classic or block theme),
			// the template_include filter, and the wp_before_include_template action.
			$template = apply_filters( 'template_include', get_404_template() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
			if ( is_string( $template ) && '' !== $template && is_readable( $template ) ) {
				do_action( 'wp_before_include_template', $template ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
				include $template;
				exit;
			}
		}
		wp_die( esc_html__( 'Page not found.', 'piv-all-in-one-optimizer-speed' ), '', [ 'response' => 404 ] );
	}

	/* ---------- Validation on save (admin) ---------- */

	/**
	 * @param true|\WP_Error $result
	 * @return true|\WP_Error
	 */
	public static function validate( $result, string $tab, array $clean, array $old ) {
		if ( $tab !== 'general' || is_wp_error( $result ) ) {
			return $result;
		}
		$slug = (string) ( $clean['login_url'] ?? '' );
		if ( $slug === '' ) {
			return $result;
		}
		if ( strlen( $slug ) < 3 || strlen( $slug ) > 60 ) {
			return new \WP_Error( 'lumen_login', __( 'The login address must be 3 to 60 characters long (a-z, 0-9, hyphen).', 'piv-all-in-one-optimizer-speed' ) );
		}
		if ( in_array( $slug, self::RESERVED, true ) ) {
			return new \WP_Error( 'lumen_login', __( 'This address is reserved by WordPress. Choose another one.', 'piv-all-in-one-optimizer-speed' ) );
		}
		if ( get_page_by_path( $slug, OBJECT, array_values( get_post_types( [ 'public' => true ] ) ) ) ) {
			return new \WP_Error( 'lumen_login', __( 'A post or page with this address already exists. Choose another one.', 'piv-all-in-one-optimizer-speed' ) );
		}
		$redirect = trim( (string) ( $clean['login_url_redirect'] ?? '' ), '/' );
		if ( ( $clean['login_url_behavior'] ?? '' ) === 'redirect' && $redirect === $slug ) {
			return new \WP_Error( 'lumen_login', __( 'The redirect address cannot be the same as the login address.', 'piv-all-in-one-optimizer-speed' ) );
		}
		return $result;
	}

	/** Appends the new login address to the save message. */
	public static function saved_message( string $message, string $tab, array $clean, array $old ): string {
		if ( $tab !== 'general' || empty( $clean['login_url'] ) || ( $old['login_url'] ?? '' ) === $clean['login_url'] ) {
			return $message;
		}
		$url = get_option( 'permalink_structure' ) ? trailingslashit( home_url( '/' . $clean['login_url'] ) ) : home_url( '/?' . $clean['login_url'] );
		/* translators: %s: login URL */
		return $message . '. ' . sprintf( __( 'New login address: %s', 'piv-all-in-one-optimizer-speed' ), $url );
	}
}
