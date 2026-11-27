<?php
/**
 * Plugin Name:       Fairshare Maintenance Visit Checklist
 * Plugin URI:        https://websiteswatch.com/
 * Description:       Guided periodic maintenance checklist with Before/After page crawler, safe 1-by-1 plugin updates, log book, and spreadsheet export.
 * Version:           3.2.1
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Keshav Grover
 * Author URI:        https://fairshare.tech/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       fairshare-maintenance-visit-checklist
 *
 * @package FairshareMaintenanceVisitChecklist
 */

namespace FairshareMaintenanceVisitChecklist;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'FMVC_VERSION' ) ) {
	define( 'FMVC_VERSION', '3.2.1' );
}
if ( ! defined( 'FMVC_PLUGIN_DIR' ) ) {
	define( 'FMVC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
}
if ( ! defined( 'FMVC_PLUGIN_URL' ) ) {
	define( 'FMVC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
}
if ( ! defined( 'FMVC_OPT_STATE' ) ) {
	define( 'FMVC_OPT_STATE', 'fmvc_state' );
}
if ( ! defined( 'FMVC_OPT_BEFORE' ) ) {
	define( 'FMVC_OPT_BEFORE', 'fmvc_before' );
}
if ( ! defined( 'FMVC_OPT_AFTER' ) ) {
	define( 'FMVC_OPT_AFTER', 'fmvc_after' );
}
if ( ! defined( 'FMVC_OPT_LOGBOOK' ) ) {
	define( 'FMVC_OPT_LOGBOOK', 'fmvc_logbook' );
}
if ( ! defined( 'FMVC_LOCK' ) ) {
	define( 'FMVC_LOCK', 'fmvc_lock' );
}

require_once FMVC_PLUGIN_DIR . 'includes/class-crawler.php';

if ( ! class_exists( __NAMESPACE__ . '\\Maintenance_Panel' ) ) {
	final class Maintenance_Panel {

		private const REST_NS             = 'fairshare-maintenance-visit-checklist/v1';
		private const SESSION_TTL_SECONDS = 86400;
		private const LOCK_TTL_SECONDS    = 60;

		public static function init(): void {
			add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
			if ( is_admin() ) {
				add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
				add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
				add_action( 'admin_init', array( __CLASS__, 'register_privacy_policy' ) );
			}
		}

		public static function deactivate(): void {
			delete_transient( FMVC_LOCK );
		}

		public static function register_privacy_policy(): void {
			if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
				return;
			}
			$content = __(
				'Fairshare Maintenance Visit Checklist runs strictly inside your admin area. It sets no front-end cookies, loads no external fonts or scripts, schedules no background cron jobs, collects no visitor personal data, and sends no data to third-party servers. It stores only administrator session checklist statuses, permanent maintenance log book entries, and aggregate Before/After page counts in non-autoloaded local options.',
				'fairshare-maintenance-visit-checklist'
			);
			wp_add_privacy_policy_content( 'Fairshare Maintenance Visit Checklist', wp_kses_post( wpautop( $content, false ) ) );
		}

		public static function register_menu(): void {
			add_menu_page(
				__( 'Fairshare Maintenance Visit Checklist', 'fairshare-maintenance-visit-checklist' ),
				__( 'Maintenance Visit', 'fairshare-maintenance-visit-checklist' ),
				'manage_options',
				'fairshare-maintenance-visit-checklist',
				array( __CLASS__, 'render_page' ),
				'dashicons-yes-alt',
				65
			);
		}

		public static function enqueue_assets( string $hook ): void {
			if ( 'toplevel_page_fairshare-maintenance-visit-checklist' !== $hook ) {
				return;
			}
			$user = wp_get_current_user();
			wp_enqueue_style( 'fairshare-maintenance-visit-checklist-admin', FMVC_PLUGIN_URL . 'assets/admin.css', array(), FMVC_VERSION );
			wp_enqueue_script( 'fairshare-maintenance-visit-checklist-admin', FMVC_PLUGIN_URL . 'assets/admin.js', array(), FMVC_VERSION, true );
			wp_localize_script(
				'fairshare-maintenance-visit-checklist-admin',
				'FMVC_CFG',
				array(
					'restUrl'     => esc_url_raw( rest_url( self::REST_NS ) ),
					'nonce'       => wp_create_nonce( 'wp_rest' ),
					'homeUrl'     => esc_url_raw( home_url( '/' ) ),
					'profileUrl'  => esc_url_raw( admin_url( 'profile.php#password' ) ),
					'today'       => current_time( 'd-m-Y' ),
					'nowDateTime' => current_time( 'Y-m-d\TH:i' ),
					'userName'    => $user && $user->ID ? ( $user->display_name ?: $user->user_login ) : 'Admin',
				)
			);
		}

		private static function acquire_lock(): bool {
			$existing = get_transient( FMVC_LOCK );
			if ( false !== $existing && ( time() - (int) $existing ) < self::LOCK_TTL_SECONDS ) {
				return false;
			}
			set_transient( FMVC_LOCK, time(), self::LOCK_TTL_SECONDS );
			return true;
		}

		private static function release_lock(): void {
			delete_transient( FMVC_LOCK );
		}

		private static function load_active_session(): array {
			$saved = get_option( FMVC_OPT_STATE, array() );
			if ( ! is_array( $saved ) ) {
				$saved = array();
			}
			$started = (int) ( $saved['sessionStartedAt'] ?? 0 );
			$expired = ( $started > 0 && ( time() - $started ) > self::SESSION_TTL_SECONDS );

			if ( $expired ) {
				$keep_tolerance = array_key_exists( 'ignoreMinorText', $saved ) ? (bool) $saved['ignoreMinorText'] : true;
				$fresh          = array(
					'sessionStartedAt' => 0,
					'codeRun'          => '',
					'ignoreMinorText'  => $keep_tolerance,
				);
				update_option( FMVC_OPT_STATE, $fresh, false );
				delete_option( FMVC_OPT_BEFORE );
				delete_option( FMVC_OPT_AFTER );
				return $fresh;
			}

			return $saved;
		}

		private static function ignore_minor_text_enabled(): bool {
			$saved = get_option( FMVC_OPT_STATE, array() );
			if ( is_array( $saved ) && array_key_exists( 'ignoreMinorText', $saved ) ) {
				return (bool) $saved['ignoreMinorText'];
			}
			return true;
		}

		public static function register_routes(): void {
			$admin = static function (): bool {
				return current_user_can( 'manage_options' );
			};

			register_rest_route(
				self::REST_NS,
				'/state',
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'permission_callback' => $admin,
					'callback'            => array( __CLASS__, 'api_get_state' ),
				)
			);

			register_rest_route(
				self::REST_NS,
				'/start-session',
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'permission_callback' => $admin,
					'callback'            => array( __CLASS__, 'api_start_session' ),
				)
			);

			register_rest_route(
				self::REST_NS,
				'/reset-session',
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'permission_callback' => $admin,
					'callback'            => array( __CLASS__, 'api_reset_session' ),
				)
			);

			register_rest_route(
				self::REST_NS,
				'/refresh',
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'permission_callback' => $admin,
					'callback'            => array( __CLASS__, 'api_refresh' ),
				)
			);

			register_rest_route(
				self::REST_NS,
				'/crawl-baseline',
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'permission_callback' => $admin,
					'callback'            => array( __CLASS__, 'api_crawl_baseline' ),
				)
			);

			register_rest_route(
				self::REST_NS,
				'/crawl-verify',
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'permission_callback' => $admin,
					'callback'            => array( __CLASS__, 'api_crawl_verify' ),
				)
			);

			register_rest_route(
				self::REST_NS,
				'/crawl-init',
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'permission_callback' => $admin,
					'args'                => array(
						'mode' => array(
							'required'          => true,
							'type'              => 'string',
							'enum'              => array( 'before', 'after' ),
							'sanitize_callback' => 'sanitize_key',
						),
					),
					'callback'            => array( __CLASS__, 'api_crawl_init' ),
				)
			);

			register_rest_route(
				self::REST_NS,
				'/crawl-step',
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'permission_callback' => $admin,
					'callback'            => array( __CLASS__, 'api_crawl_step' ),
				)
			);

			register_rest_route(
				self::REST_NS,
				'/crawl-finish',
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'permission_callback' => $admin,
					'args'                => array(
						'mode' => array(
							'required'          => true,
							'type'              => 'string',
							'enum'              => array( 'before', 'after' ),
							'sanitize_callback' => 'sanitize_key',
						),
					),
					'callback'            => array( __CLASS__, 'api_crawl_finish' ),
				)
			);

			register_rest_route(
				self::REST_NS,
				'/accept-after-as-baseline',
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'permission_callback' => $admin,
					'callback'            => array( __CLASS__, 'api_accept_after_as_baseline' ),
				)
			);

			register_rest_route(
				self::REST_NS,
				'/update-item',
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'permission_callback' => static function ( \WP_REST_Request $req ): bool {
						if ( ! current_user_can( 'manage_options' ) ) {
							return false;
						}
						$type = sanitize_key( (string) $req->get_param( 'type' ) );
						return 'theme' === $type ? current_user_can( 'update_themes' ) : current_user_can( 'update_plugins' );
					},
					'args'                => array(
						'type'           => array(
							'required'          => true,
							'type'              => 'string',
							'enum'              => array( 'plugin', 'theme' ),
							'sanitize_callback' => 'sanitize_key',
						),
						'target'         => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'allow_inactive' => array(
							'required' => false,
							'type'     => 'boolean',
							'default'  => false,
						),
					),
					'callback'            => array( __CLASS__, 'api_update_item' ),
				)
			);

			register_rest_route(
				self::REST_NS,
				'/toggle-plugin',
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'permission_callback' => static function ( \WP_REST_Request $req ): bool {
						if ( ! current_user_can( 'manage_options' ) ) {
							return false;
						}
						$plugin = sanitize_text_field( (string) $req->get_param( 'plugin' ) );
						$active = (bool) $req->get_param( 'active' );
						if ( '' === $plugin ) {
							return false;
						}
						if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
							require_once ABSPATH . 'wp-admin/includes/plugin.php';
						}
						// Always enforce the target-specific meta capability for every plugin.
						$can_toggle_target = $active
							? current_user_can( 'activate_plugin', $plugin )
							: current_user_can( 'deactivate_plugin', $plugin );
						if ( ! $can_toggle_target ) {
							return false;
						}
						// On multisite, network-only or network-active plugins additionally require manage_network_plugins.
						if ( is_multisite() && ( is_plugin_active_for_network( $plugin ) || is_network_only_plugin( $plugin ) ) ) {
							return current_user_can( 'manage_network_plugins' );
						}
						return true;
					},
					'args'                => array(
						'plugin' => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'active' => array(
							'required' => true,
							'type'     => 'boolean',
						),
					),
					'callback'            => array( __CLASS__, 'api_toggle_plugin' ),
				)
			);

			register_rest_route(
				self::REST_NS,
				'/fix-setting',
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'permission_callback' => $admin,
					'args'                => array(
						'action' => array(
							'required'          => true,
							'type'              => 'string',
							'enum'              => array( 'uncheck_registration', 'update_email' ),
							'sanitize_callback' => 'sanitize_key',
						),
					),
					'callback'            => array( __CLASS__, 'api_fix_setting' ),
				)
			);

			register_rest_route(
				self::REST_NS,
				'/quick-action',
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'permission_callback' => static function ( \WP_REST_Request $req ): bool {
						if ( ! current_user_can( 'manage_options' ) ) {
							return false;
						}
						$action = sanitize_key( (string) $req->get_param( 'action' ) );
						$id     = absint( $req->get_param( 'id' ) );
						if ( $id < 1 ) {
							return false;
						}
						if ( 'trash_post' === $action ) {
							return current_user_can( 'delete_post', $id );
						}
						if ( 'delete_category' === $action ) {
							return current_user_can( 'manage_categories' );
						}
						if ( 'delete_user' === $action ) {
							return current_user_can( 'delete_user', $id );
						}
						return false;
					},
					'args'                => array(
						'action' => array(
							'required'          => true,
							'type'              => 'string',
							'enum'              => array( 'trash_post', 'delete_category', 'delete_user' ),
							'sanitize_callback' => 'sanitize_key',
						),
						'id'     => array(
							'required'          => true,
							'type'              => 'integer',
							'minimum'           => 1,
							'sanitize_callback' => 'absint',
						),
					),
					'callback'            => array( __CLASS__, 'api_quick_action' ),
				)
			);

			register_rest_route(
				self::REST_NS,
				'/checklist',
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'permission_callback' => $admin,
					'callback'            => array( __CLASS__, 'api_save_checklist' ),
				)
			);

			register_rest_route(
				self::REST_NS,
				'/logbook',
				array(
					array(
						'methods'             => \WP_REST_Server::READABLE,
						'permission_callback' => $admin,
						'callback'            => static function () {
							return rest_ensure_response( array( 'ok' => true, 'data' => self::get_logbook() ) );
						},
					),
					array(
						'methods'             => \WP_REST_Server::CREATABLE,
						'permission_callback' => $admin,
						'callback'            => array( __CLASS__, 'api_add_logbook_entry' ),
					),
				)
			);

			register_rest_route(
				self::REST_NS,
				'/logbook/(?P<id>[a-zA-Z0-9_\-]+)',
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'permission_callback' => $admin,
					'callback'            => array( __CLASS__, 'api_delete_logbook_entry' ),
				)
			);
		}

		private static function collect_plugins(): array {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$all     = get_plugins();
			$updates = get_site_transient( 'update_plugins' );
			$resp    = ( is_object( $updates ) && isset( $updates->response ) && is_array( $updates->response ) ) ? $updates->response : array();

			$rows = array();
			foreach ( $all as $file => $data ) {
				$upd     = $resp[ $file ] ?? null;
				$ver     = (string) ( $data['Version'] ?? '' );
				$new_ver = ( $upd && ! empty( $upd->new_version ) ) ? (string) $upd->new_version : null;
				$avail   = ( null !== $new_ver && version_compare( $ver, $new_ver, '<' ) );
				$req_php = ( $upd && ! empty( $upd->requires_php ) ) ? (string) $upd->requires_php : (string) ( $data['RequiresPHP'] ?? '' );
				$req_wp  = ( $upd && ! empty( $upd->requires ) ) ? (string) $upd->requires : (string) ( $data['RequiresWP'] ?? '' );
				$php_ok  = ( '' === $req_php ) || ! function_exists( 'is_php_version_compatible' ) || is_php_version_compatible( $req_php );
				$wp_ok   = ( '' === $req_wp ) || ! function_exists( 'is_wp_version_compatible' ) || is_wp_version_compatible( $req_wp );
				$rows[]  = array(
					'file'            => $file,
					'name'            => (string) ( $data['Name'] ?? $file ),
					'version'         => $ver,
					'latestVersion'   => $new_ver,
					'active'          => is_plugin_active( $file ),
					'networkActive'   => is_multisite() && is_plugin_active_for_network( $file ),
					'updateAvailable' => $avail,
					'requiresPhp'     => $req_php,
					'requiresWp'      => $req_wp,
					'phpCompatible'   => $php_ok,
					'wpCompatible'    => $wp_ok,
				);
			}
			usort( $rows, static fn( $a, $b ) => strcasecmp( $a['name'], $b['name'] ) );
			return $rows;
		}

		private static function collect_themes(): array {
			$active  = wp_get_theme();
			$slug    = $active->get_stylesheet();
			$updates = get_site_transient( 'update_themes' );
			$resp    = ( is_object( $updates ) && isset( $updates->response ) && is_array( $updates->response ) ) ? $updates->response : array();
			$upd     = $resp[ $slug ] ?? null;
			$ver     = (string) $active->get( 'Version' );
			$new_ver = ( is_array( $upd ) && ! empty( $upd['new_version'] ) ) ? (string) $upd['new_version'] : null;

			return array(
				'activeSlug'      => $slug,
				'activeName'      => (string) $active->get( 'Name' ),
				'version'         => $ver,
				'latestVersion'   => $new_ver,
				'updateAvailable' => ( null !== $new_ver && version_compare( $ver, $new_ver, '<' ) ),
			);
		}

		private static function collect_core(): array {
			global $wp_version;
			$updates = get_site_transient( 'update_core' );
			$latest  = $wp_version;
			$avail   = false;
			if ( is_object( $updates ) && ! empty( $updates->updates ) && is_array( $updates->updates ) ) {
				foreach ( $updates->updates as $u ) {
					if ( isset( $u->response ) && 'upgrade' === $u->response && ! empty( $u->current ) ) {
						$latest = (string) $u->current;
						$avail  = version_compare( $wp_version, $latest, '<' );
						break;
					}
				}
			}
			return array(
				'version'         => (string) $wp_version,
				'latestVersion'   => $latest,
				'updateAvailable' => $avail,
			);
		}

		private static function collect_users(): array {
			$wp_users     = get_users( array( 'fields' => array( 'ID', 'user_login', 'user_email', 'user_registered' ) ) );
			$current_id   = get_current_user_id();
			$email_counts = array();
			foreach ( $wp_users as $u ) {
				$e = strtolower( trim( (string) $u->user_email ) );
				if ( '' !== $e ) {
					$email_counts[ $e ] = ( $email_counts[ $e ] ?? 0 ) + 1;
				}
			}

			$out = array();
			foreach ( $wp_users as $u ) {
				$ud    = get_userdata( (int) $u->ID );
				$roles = $ud ? (array) $ud->roles : array();
				$role  = ! empty( $roles ) ? (string) reset( $roles ) : 'none';
				$login = (string) $u->user_login;
				$email = trim( (string) $u->user_email );
				$flags = array();

				if ( 'admin' === strtolower( $login ) ) {
					$flags[] = "Default 'admin' username";
				}
				if ( preg_match( '/^(test|demo|temp|guest)\d*$/i', $login ) ) {
					$flags[] = 'Test/temp username';
				}
				if ( '' === $email || ! is_email( $email ) ) {
					$flags[] = 'Invalid/empty email';
				} elseif ( ( $email_counts[ strtolower( $email ) ] ?? 0 ) > 1 ) {
					$flags[] = 'Duplicate email';
				}

				$out[] = array(
					'id'         => (int) $u->ID,
					'login'      => $login,
					'email'      => $email,
					'role'       => $role,
					'registered' => substr( (string) $u->user_registered, 0, 10 ),
					'isSelf'     => ( (int) $u->ID === $current_id ),
					'isAdmin'    => ( 'administrator' === $role ),
					'flags'      => $flags,
				);
			}
			return $out;
		}

		private static function collect_posts(): array {
			$posts = get_posts(
				array(
					'post_type'      => 'post',
					'post_status'    => array( 'publish', 'draft', 'pending', 'future' ),
					'posts_per_page' => 25,
					'orderby'        => 'date',
					'order'          => 'DESC',
					'no_found_rows'  => true,
				)
			);
			$out = array();
			foreach ( $posts as $p ) {
				$cats  = wp_get_post_categories( $p->ID, array( 'fields' => 'names' ) );
				$out[] = array(
					'id'         => (int) $p->ID,
					'title'      => (string) ( $p->post_title ?: '(no title)' ),
					'status'     => (string) $p->post_status,
					'date'       => substr( (string) $p->post_date, 0, 10 ),
					'author'     => get_the_author_meta( 'user_login', (int) $p->post_author ),
					'categories' => is_array( $cats ) ? implode( ', ', $cats ) : '',
				);
			}
			return $out;
		}

		private static function collect_categories(): array {
			$terms = get_terms( array( 'taxonomy' => 'category', 'hide_empty' => false ) );
			if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
				return array();
			}
			$default_cat = (int) get_option( 'default_category', 1 );
			$out         = array();
			foreach ( $terms as $t ) {
				$out[] = array(
					'id'        => (int) $t->term_id,
					'name'      => (string) $t->name,
					'slug'      => (string) $t->slug,
					'count'     => (int) $t->count,
					'isDefault' => ( (int) $t->term_id === $default_cat ),
				);
			}
			return $out;
		}

		private static function get_logbook(): array {
			$logs = get_option( FMVC_OPT_LOGBOOK, array() );
			return is_array( $logs ) ? $logs : array();
		}

		private static function summarize_crawl( $crawl ): ?array {
			if ( ! is_array( $crawl ) || empty( $crawl['totals'] ) ) {
				return null;
			}
			$pages_list = array();
			foreach ( (array) ( $crawl['pages'] ?? array() ) as $url => $m ) {
				$pages_list[] = array(
					'path'       => wp_parse_url( $url, PHP_URL_PATH ) ?: '/',
					'http'       => (int) ( $m['http'] ?? 0 ),
					'ok'         => ! empty( $m['ok'] ),
					'sections'   => (int) ( $m['sections'] ?? 0 ),
					'menuLinks'  => (int) ( $m['menuLinks'] ?? 0 ),
					'hyperlinks' => (int) ( $m['hyperlinks'] ?? 0 ),
					'images'     => (int) ( $m['images'] ?? 0 ),
					'words'      => (int) ( $m['words'] ?? 0 ),
					'chars'      => (int) ( $m['chars'] ?? 0 ),
				);
			}
			return array(
				'crawledAt' => (string) ( $crawl['crawledAt'] ?? '' ),
				'truncated' => ! empty( $crawl['truncated'] ),
				'totals'    => $crawl['totals'],
				'pages'     => $pages_list,
			);
		}

		public static function api_get_state(): \WP_REST_Response {
			try {
				$saved  = self::load_active_session();
				$before = get_option( FMVC_OPT_BEFORE, null );
				$after  = get_option( FMVC_OPT_AFTER, null );
				$ignore = self::ignore_minor_text_enabled();
				$cmp    = ( is_array( $before ) && is_array( $after ) ) ? Crawler::compare( $before, $after, $ignore ) : null;
				$logs   = self::get_logbook();

				$last_entry = ! empty( $logs ) ? $logs[0] : null;
				$days_since = null;
				if ( $last_entry && ! empty( $last_entry['dateTime'] ) ) {
					$ts = strtotime( (string) $last_entry['dateTime'] );
					if ( $ts ) {
						$days_since = max( 0, (int) floor( ( current_time( 'timestamp' ) - $ts ) / DAY_IN_SECONDS ) );
					}
				}

				return rest_ensure_response(
					array(
						'ok'   => true,
						'data' => array(
							'siteName'         => get_bloginfo( 'name' ),
							'siteUrl'          => home_url( '/' ),
							'phpVersion'       => PHP_VERSION,
							'date'             => current_time( 'd-m-Y' ),
							'isSsl'            => is_ssl(),
							'blogPublic'       => '1' === (string) get_option( 'blog_public', '1' ),
							'core'             => self::collect_core(),
							'theme'            => self::collect_themes(),
							'plugins'          => self::collect_plugins(),
							'adminEmail'       => (string) get_option( 'admin_email', '' ),
							'usersCanRegister' => '1' === (string) get_option( 'users_can_register', '0' ),
							'defaultRole'      => (string) get_option( 'default_role', 'subscriber' ),
							'users'            => self::collect_users(),
							'posts'            => self::collect_posts(),
							'categories'       => self::collect_categories(),
							'saved'            => $saved,
							'beforeCrawl'      => self::summarize_crawl( $before ),
							'afterCrawl'       => self::summarize_crawl( $after ),
							'compare'          => $cmp,
							'logbook'          => $logs,
							'lastMaintenance'  => $last_entry ? array(
								'entry'     => $last_entry,
								'daysSince' => $days_since,
							) : null,
						),
					)
				);
			} catch ( \Throwable $e ) {
				return new \WP_REST_Response( array( 'ok' => false, 'error' => 'Failed to read site state: ' . $e->getMessage() ), 500 );
			}
		}

		public static function api_start_session(): \WP_REST_Response {
			try {
				delete_transient( FMVC_LOCK );
				wp_update_plugins();
				wp_update_themes();
				wp_version_check();

				$saved = get_option( FMVC_OPT_STATE, array() );
				if ( ! is_array( $saved ) ) {
					$saved = array();
				}
				$saved['sessionStartedAt'] = time();
				$saved['codeRun']          = 'Yes';
				$saved['date']             = current_time( 'd-m-Y' );
				$saved['ignoreMinorText']  = array_key_exists( 'ignoreMinorText', $saved ) ? (bool) $saved['ignoreMinorText'] : true;
				update_option( FMVC_OPT_STATE, $saved, false );

				return self::api_get_state();
			} catch ( \Throwable $e ) {
				return new \WP_REST_Response( array( 'ok' => false, 'error' => 'Could not start session: ' . $e->getMessage() ), 500 );
			}
		}

		public static function api_reset_session(): \WP_REST_Response {
			delete_transient( FMVC_LOCK );
			$ignore = self::ignore_minor_text_enabled();
			update_option(
				FMVC_OPT_STATE,
				array(
					'sessionStartedAt' => 0,
					'codeRun'          => '',
					'ignoreMinorText'  => $ignore,
				),
				false
			);
			delete_option( FMVC_OPT_BEFORE );
			delete_option( FMVC_OPT_AFTER );
			return self::api_get_state();
		}

		public static function api_refresh(): \WP_REST_Response {
			try {
				wp_update_plugins();
				wp_update_themes();
				wp_version_check();
				return self::api_get_state();
			} catch ( \Throwable $e ) {
				return new \WP_REST_Response( array( 'ok' => false, 'error' => 'Update refresh failed: ' . $e->getMessage() ), 500 );
			}
		}

		public static function api_crawl_baseline(): \WP_REST_Response {
			if ( ! self::acquire_lock() ) {
				return new \WP_REST_Response( array( 'ok' => false, 'error' => 'Another crawl or update is already running.' ), 409 );
			}
			try {
				Crawler::purge_caches();
				$crawl = Crawler::crawl();
				update_option( FMVC_OPT_BEFORE, $crawl, false );
				delete_option( FMVC_OPT_AFTER );
				return rest_ensure_response(
					array(
						'ok'   => true,
						'data' => array(
							'beforeCrawl' => self::summarize_crawl( $crawl ),
							'afterCrawl'  => null,
							'compare'     => null,
						),
					)
				);
			} catch ( \Throwable $e ) {
				return new \WP_REST_Response( array( 'ok' => false, 'error' => 'Baseline crawl failed: ' . $e->getMessage() ), 500 );
			} finally {
				self::release_lock();
			}
		}

		public static function api_crawl_verify(): \WP_REST_Response {
			if ( ! self::acquire_lock() ) {
				return new \WP_REST_Response( array( 'ok' => false, 'error' => 'Another crawl or update is already running.' ), 409 );
			}
			try {
				Crawler::purge_caches();
				$before = get_option( FMVC_OPT_BEFORE, null );
				if ( ! is_array( $before ) || empty( $before['urls'] ) ) {
					$before = Crawler::crawl();
					update_option( FMVC_OPT_BEFORE, $before, false );
				}
				$after = Crawler::crawl( $before['urls'] );
				update_option( FMVC_OPT_AFTER, $after, false );
				$cmp = Crawler::compare( $before, $after, self::ignore_minor_text_enabled() );
				return rest_ensure_response(
					array(
						'ok'   => true,
						'data' => array(
							'beforeCrawl' => self::summarize_crawl( $before ),
							'afterCrawl'  => self::summarize_crawl( $after ),
							'compare'     => $cmp,
						),
					)
				);
			} catch ( \Throwable $e ) {
				return new \WP_REST_Response( array( 'ok' => false, 'error' => 'Verification crawl failed: ' . $e->getMessage() ), 500 );
			} finally {
				self::release_lock();
			}
		}

		public static function api_crawl_init( \WP_REST_Request $req ): \WP_REST_Response {
			try {
				$mode = (string) $req->get_param( 'mode' );
				Crawler::purge_caches();
				if ( 'after' === $mode ) {
					$before = get_option( FMVC_OPT_BEFORE, null );
					$urls   = ( is_array( $before ) && ! empty( $before['urls'] ) ) ? $before['urls'] : Crawler::discover_urls();
				} else {
					$urls = Crawler::discover_urls();
				}
				return rest_ensure_response( array( 'ok' => true, 'data' => array( 'urls' => array_values( $urls ) ) ) );
			} catch ( \Throwable $e ) {
				return new \WP_REST_Response( array( 'ok' => false, 'error' => 'Could not start crawl: ' . $e->getMessage() ), 500 );
			}
		}

		public static function api_crawl_step( \WP_REST_Request $req ): \WP_REST_Response {
			try {
				$body = (array) $req->get_json_params();
				$urls = isset( $body['urls'] ) && is_array( $body['urls'] ) ? $body['urls'] : array();
				return rest_ensure_response( array( 'ok' => true, 'data' => array( 'pages' => Crawler::crawl_batch( $urls ) ) ) );
			} catch ( \Throwable $e ) {
				return new \WP_REST_Response( array( 'ok' => false, 'error' => 'Crawl batch failed: ' . $e->getMessage() ), 500 );
			}
		}

		public static function api_crawl_finish( \WP_REST_Request $req ): \WP_REST_Response {
			try {
				$mode  = (string) $req->get_param( 'mode' );
				$body  = (array) $req->get_json_params();
				$pages = isset( $body['pages'] ) && is_array( $body['pages'] ) ? $body['pages'] : array();
				$crawl = Crawler::assemble_crawl( $pages );

				if ( 'before' === $mode ) {
					update_option( FMVC_OPT_BEFORE, $crawl, false );
					delete_option( FMVC_OPT_AFTER );
					return rest_ensure_response(
						array(
							'ok'   => true,
							'data' => array(
								'beforeCrawl' => self::summarize_crawl( $crawl ),
								'afterCrawl'  => null,
								'compare'     => null,
							),
						)
					);
				}

				$before = get_option( FMVC_OPT_BEFORE, null );
				if ( ! is_array( $before ) || empty( $before['urls'] ) ) {
					$before = $crawl;
					update_option( FMVC_OPT_BEFORE, $before, false );
				}
				update_option( FMVC_OPT_AFTER, $crawl, false );
				$cmp = Crawler::compare( $before, $crawl, self::ignore_minor_text_enabled() );
				return rest_ensure_response(
					array(
						'ok'   => true,
						'data' => array(
							'beforeCrawl' => self::summarize_crawl( $before ),
							'afterCrawl'  => self::summarize_crawl( $crawl ),
							'compare'     => $cmp,
						),
					)
				);
			} catch ( \Throwable $e ) {
				return new \WP_REST_Response( array( 'ok' => false, 'error' => 'Could not finalize crawl: ' . $e->getMessage() ), 500 );
			}
		}

		public static function api_accept_after_as_baseline(): \WP_REST_Response {
			$after = get_option( FMVC_OPT_AFTER, null );
			if ( ! is_array( $after ) || empty( $after['urls'] ) ) {
				return new \WP_REST_Response( array( 'ok' => false, 'error' => 'No post-update crawl available to accept.' ), 400 );
			}
			update_option( FMVC_OPT_BEFORE, $after, false );
			$cmp = Crawler::compare( $after, $after, self::ignore_minor_text_enabled() );
			return rest_ensure_response(
				array(
					'ok'   => true,
					'data' => array(
						'beforeCrawl' => self::summarize_crawl( $after ),
						'afterCrawl'  => self::summarize_crawl( $after ),
						'compare'     => $cmp,
					),
				)
			);
		}

		public static function api_update_item( \WP_REST_Request $req ): \WP_REST_Response {
			if ( ! self::acquire_lock() ) {
				return new \WP_REST_Response( array( 'ok' => false, 'error' => 'Another update is currently running.' ), 409 );
			}
			$in_update = true;
			$type      = (string) $req->get_param( 'type' );
			$target    = (string) $req->get_param( 'target' );
			$allow_in  = (bool) $req->get_param( 'allow_inactive' );

			// Catch fatal PHP errors (E_COMPILE_ERROR, E_ERROR, E_PARSE) that try/catch cannot trap.
			register_shutdown_function(
				static function () use ( &$in_update, $type, $target ): void {
					if ( ! $in_update ) {
						return;
					}
					$last   = error_get_last();
					$fatals = array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR );
					if ( ! is_array( $last ) || ! in_array( (int) ( $last['type'] ?? 0 ), $fatals, true ) ) {
						return;
					}
					self::release_lock();

					$auto_deactivated = false;
					if ( 'plugin' === $type && '' !== $target ) {
						$active_list = get_option( 'active_plugins', array() );
						if ( is_array( $active_list ) && in_array( $target, $active_list, true ) ) {
							$active_list = array_values( array_diff( $active_list, array( $target ) ) );
							update_option( 'active_plugins', $active_list );
							$auto_deactivated = true;
						}
					}

					if ( ! headers_sent() ) {
						header( 'Content-Type: application/json; charset=utf-8', true, 500 );
					}
					$msg = sprintf(
						'Fatal PHP error during update%s: %s (in %s line %d).',
						$auto_deactivated ? ' (plugin auto-deactivated to keep site online)' : '',
						(string) ( $last['message'] ?? 'Unknown fatal error' ),
						basename( (string) ( $last['file'] ?? '' ) ),
						(int) ( $last['line'] ?? 0 )
					);
					echo wp_json_encode( array( 'ok' => false, 'fatal' => true, 'error' => $msg ) );
				}
			);

			try {
				if ( function_exists( 'wp_raise_memory_limit' ) ) {
					wp_raise_memory_limit( 'admin' );
				}

				require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
				require_once ABSPATH . 'wp-admin/includes/file.php';
				require_once ABSPATH . 'wp-admin/includes/plugin.php';

				if ( 'plugin' === $type && empty( get_site_transient( 'update_plugins' ) ) ) {
					wp_update_plugins();
				} elseif ( 'theme' === $type && empty( get_site_transient( 'update_themes' ) ) ) {
					wp_update_themes();
				}

				$version_before     = '';
				$was_active         = false;
				$was_network_active = false;
				$is_active_after    = false;
				$reactivation_error = '';

				if ( 'plugin' === $type ) {
					$installed = get_plugins();
					if ( ! array_key_exists( $target, $installed ) ) {
						return new \WP_REST_Response( array( 'ok' => false, 'error' => 'Plugin is not installed.' ), 404 );
					}
					$version_before     = (string) ( $installed[ $target ]['Version'] ?? '' );
					$was_active         = is_plugin_active( $target );
					$was_network_active = is_multisite() && is_plugin_active_for_network( $target );

					// Guard 1: Skip deactivated plugins unless explicitly allowed.
					if ( ! $was_active && ! $allow_in ) {
						return rest_ensure_response(
							array(
								'ok'   => true,
								'data' => array(
									'updated'       => false,
									'skipped'       => true,
									'versionBefore' => $version_before,
									'versionAfter'  => $version_before,
									'activeBefore'  => false,
									'activeAfter'   => false,
									'error'         => 'Skipped: plugin is deactivated. Uncheck "Skip deactivated plugins" if you want to update it.',
								),
							)
						);
					}

					// Guard 2: Verify PHP & WordPress version compatibility BEFORE touching any files.
					$up_trans = get_site_transient( 'update_plugins' );
					$upd_info = ( is_object( $up_trans ) && isset( $up_trans->response[ $target ] ) ) ? $up_trans->response[ $target ] : null;
					$req_php  = ( $upd_info && ! empty( $upd_info->requires_php ) ) ? (string) $upd_info->requires_php : '';
					$req_wp   = ( $upd_info && ! empty( $upd_info->requires ) ) ? (string) $upd_info->requires : '';
					if ( '' !== $req_php && function_exists( 'is_php_version_compatible' ) && ! is_php_version_compatible( $req_php ) ) {
						return rest_ensure_response(
							array(
								'ok'   => true,
								'data' => array(
									'updated'       => false,
									'versionBefore' => $version_before,
									'versionAfter'  => $version_before,
									'activeBefore'  => $was_active,
									'activeAfter'   => $was_active,
									'error'         => "Blocked: this update requires PHP {$req_php}+, but this site runs PHP " . PHP_VERSION . '.',
								),
							)
						);
					}
					if ( '' !== $req_wp && function_exists( 'is_wp_version_compatible' ) && ! is_wp_version_compatible( $req_wp ) ) {
						return rest_ensure_response(
							array(
								'ok'   => true,
								'data' => array(
									'updated'       => false,
									'versionBefore' => $version_before,
									'versionAfter'  => $version_before,
									'activeBefore'  => $was_active,
									'activeAfter'   => $was_active,
									'error'         => "Blocked: this update requires WordPress {$req_wp}+.",
								),
							)
						);
					}
				} else {
					$themes = wp_get_themes();
					if ( ! array_key_exists( $target, $themes ) ) {
						return new \WP_REST_Response( array( 'ok' => false, 'error' => 'Theme is not installed.' ), 404 );
					}
					$version_before = (string) $themes[ $target ]->get( 'Version' );
				}

				$skin = new \Automatic_Upgrader_Skin();
				$ok   = false;
				$err  = '';

				if ( 'plugin' === $type ) {
					$up  = new \Plugin_Upgrader( $skin );
					$res = $up->upgrade( $target );
					$ok  = ( true === $res );
					if ( is_wp_error( $res ) ) {
						$err = $res->get_error_message();
					} elseif ( ! $ok ) {
						$msgs = method_exists( $skin, 'get_upgrade_messages' ) ? (array) $skin->get_upgrade_messages() : array();
						$err  = ! empty( $msgs ) ? wp_strip_all_tags( end( $msgs ) ) : 'Upgrader could not update this plugin (premium license or permissions).';
					}

					// Flush PHP file stat cache and OPcache so renamed/new plugin files are resolved cleanly.
					clearstatcache( true );
					if ( function_exists( 'opcache_reset' ) ) {
						@opcache_reset();
					}
					wp_clean_plugins_cache( true );

					// Guarantee deactivated plugins NEVER become active after an update.
					if ( ! $was_active && is_plugin_active( $target ) ) {
						deactivate_plugins( $target, true, $was_network_active );
					}

					// Restore prior active state only when the plugin was already active and its main file exists.
					if ( $was_active && ! is_plugin_active( $target ) ) {
						$plugin_abs_path = WP_PLUGIN_DIR . '/' . $target;
						if ( ! file_exists( $plugin_abs_path ) ) {
							$reactivation_error = 'Main plugin file missing after extraction; kept deactivated to protect site.';
						} else {
							$can_restore = $was_network_active
								? current_user_can( 'manage_network_plugins' )
								: current_user_can( 'activate_plugin', $target );
							if ( $can_restore ) {
								$act = activate_plugin( $target, '', $was_network_active, true );
								if ( is_wp_error( $act ) ) {
									$reactivation_error = $act->get_error_message();
								}
							}
						}
					}

					$is_active_after = is_plugin_active( $target );
					$installed_after = get_plugins();
					$version_after   = (string) ( $installed_after[ $target ]['Version'] ?? $version_before );
				} else {
					$up  = new \Theme_Upgrader( $skin );
					$res = $up->upgrade( $target );
					$ok  = ( true === $res );
					if ( is_wp_error( $res ) ) {
						$err = $res->get_error_message();
					} elseif ( ! $ok ) {
						$msgs = method_exists( $skin, 'get_upgrade_messages' ) ? (array) $skin->get_upgrade_messages() : array();
						$err  = ! empty( $msgs ) ? wp_strip_all_tags( end( $msgs ) ) : 'Theme upgrader could not update this theme.';
					}
					clearstatcache( true );
					if ( function_exists( 'opcache_reset' ) ) {
						@opcache_reset();
					}
					wp_clean_themes_cache( true );
					$t_after         = wp_get_theme( $target );
					$version_after   = $t_after->exists() ? (string) $t_after->get( 'Version' ) : $version_before;
					$is_active_after = true;
				}

				$version_changed = ( '' !== $version_after && version_compare( $version_after, $version_before, '>' ) );
				if ( $ok && ! $version_changed ) {
					$ok  = false;
					$err = "Upgrader finished, but installed version stayed {$version_after}.";
				}
				if ( '' !== $reactivation_error ) {
					$ok  = false;
					$err = "Updated to {$version_after}, but re-activation failed: {$reactivation_error}";
				}

				return rest_ensure_response(
					array(
						'ok'   => true,
						'data' => array(
							'updated'       => $ok && $version_changed,
							'versionBefore' => $version_before,
							'versionAfter'  => $version_after,
							'activeBefore'  => $was_active,
							'activeAfter'   => $is_active_after,
							'error'         => $err,
						),
					)
				);
			} catch ( \Throwable $e ) {
				return new \WP_REST_Response( array( 'ok' => false, 'error' => 'Update error: ' . $e->getMessage() ), 500 );
			} finally {
				$in_update = false;
				self::release_lock();
			}
		}

		public static function api_toggle_plugin( \WP_REST_Request $req ): \WP_REST_Response {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
			$plugin = (string) $req->get_param( 'plugin' );
			$active = (bool) $req->get_param( 'active' );

			$installed = get_plugins();
			if ( ! array_key_exists( $plugin, $installed ) ) {
				return new \WP_REST_Response( array( 'ok' => false, 'error' => 'Plugin is not installed.' ), 404 );
			}
			if ( ! $active && plugin_basename( __FILE__ ) === $plugin ) {
				return new \WP_REST_Response( array( 'ok' => false, 'error' => 'Cannot deactivate Fairshare Maintenance Visit Checklist from inside itself.' ), 400 );
			}

			// Restrict to single-site activation/deactivation; network-active plugins are gated by permission_callback.
			if ( $active ) {
				$res = activate_plugin( $plugin, '', false );
				if ( is_wp_error( $res ) ) {
					return new \WP_REST_Response( array( 'ok' => false, 'error' => $res->get_error_message() ), 500 );
				}
			} else {
				deactivate_plugins( $plugin, false, false );
			}

			return rest_ensure_response(
				array(
					'ok'   => true,
					'data' => array(
						'plugin' => $plugin,
						'active' => is_plugin_active( $plugin ),
					),
				)
			);
		}

		public static function api_fix_setting( \WP_REST_Request $req ): \WP_REST_Response {
			$action = (string) $req->get_param( 'action' );

			if ( 'uncheck_registration' === $action ) {
				update_option( 'users_can_register', 0 );
				if ( 'administrator' === get_option( 'default_role' ) ) {
					update_option( 'default_role', 'subscriber' );
				}
				return rest_ensure_response( array( 'ok' => true, 'data' => array( 'usersCanRegister' => false, 'defaultRole' => get_option( 'default_role' ) ) ) );
			}

			if ( 'update_email' === $action ) {
				$email = sanitize_email( (string) $req->get_param( 'email' ) );
				if ( ! is_email( $email ) ) {
					return new \WP_REST_Response( array( 'ok' => false, 'error' => 'Please enter a valid email address.' ), 422 );
				}
				update_option( 'admin_email', $email );
				delete_option( 'new_admin_email' );
				return rest_ensure_response( array( 'ok' => true, 'data' => array( 'adminEmail' => $email ) ) );
			}

			return new \WP_REST_Response( array( 'ok' => false, 'error' => 'Unknown setting action.' ), 422 );
		}

		public static function api_quick_action( \WP_REST_Request $req ): \WP_REST_Response {
			$action = (string) $req->get_param( 'action' );
			$id     = (int) $req->get_param( 'id' );

			if ( 'trash_post' === $action ) {
				if ( ! current_user_can( 'delete_post', $id ) ) {
					return new \WP_REST_Response( array( 'ok' => false, 'error' => 'No permission to trash this post.' ), 403 );
				}
				wp_trash_post( $id );
				return rest_ensure_response( array( 'ok' => true, 'data' => array( 'trashed' => $id ) ) );
			}

			if ( 'delete_category' === $action ) {
				if ( ! current_user_can( 'manage_categories' ) ) {
					return new \WP_REST_Response( array( 'ok' => false, 'error' => 'No permission to delete categories.' ), 403 );
				}
				if ( $id === (int) get_option( 'default_category', 1 ) ) {
					return new \WP_REST_Response( array( 'ok' => false, 'error' => 'Cannot delete default category.' ), 400 );
				}
				wp_delete_term( $id, 'category' );
				return rest_ensure_response( array( 'ok' => true, 'data' => array( 'deleted' => $id ) ) );
			}

			if ( 'delete_user' === $action ) {
				if ( ! current_user_can( 'delete_users' ) ) {
					return new \WP_REST_Response( array( 'ok' => false, 'error' => 'No permission to delete users.' ), 403 );
				}
				if ( $id === get_current_user_id() ) {
					return new \WP_REST_Response( array( 'ok' => false, 'error' => 'Cannot delete your own account.' ), 400 );
				}
				$target_user = get_userdata( $id );
				if ( ! $target_user ) {
					return new \WP_REST_Response( array( 'ok' => false, 'error' => 'User not found.' ), 404 );
				}
				if ( in_array( 'administrator', (array) $target_user->roles, true ) ) {
					return new \WP_REST_Response( array( 'ok' => false, 'error' => 'Administrator accounts must be removed from the standard Users screen.' ), 403 );
				}
				require_once ABSPATH . 'wp-admin/includes/user.php';
				wp_delete_user( $id, get_current_user_id() );
				return rest_ensure_response( array( 'ok' => true, 'data' => array( 'deleted' => $id ) ) );
			}

			return new \WP_REST_Response( array( 'ok' => false, 'error' => 'Invalid action.' ), 422 );
		}

		public static function api_save_checklist( \WP_REST_Request $req ): \WP_REST_Response {
			$body  = (array) $req->get_json_params();
			$prev  = get_option( FMVC_OPT_STATE, array() );
			$start = is_array( $prev ) && ! empty( $prev['sessionStartedAt'] ) ? (int) $prev['sessionStartedAt'] : time();

			$clean = array(
				'sessionStartedAt' => 'Yes' === (string) ( $body['codeRun'] ?? '' ) ? $start : 0,
				'date'             => sanitize_text_field( (string) ( $body['date'] ?? current_time( 'd-m-Y' ) ) ),
				'codeRun'          => sanitize_text_field( (string) ( $body['codeRun'] ?? '' ) ),
				'ignoreMinorText'  => isset( $body['ignoreMinorText'] ) ? (bool) $body['ignoreMinorText'] : true,
				'coreStatus'       => sanitize_text_field( (string) ( $body['coreStatus'] ?? 'Currently not for updation' ) ),
				'themeStatus'      => sanitize_text_field( (string) ( $body['themeStatus'] ?? 'Currently not for updation' ) ),
				'userCheck'        => sanitize_text_field( (string) ( $body['userCheck'] ?? 'No' ) ),
				'emailUpdated'     => sanitize_text_field( (string) ( $body['emailUpdated'] ?? 'No' ) ),
				'uncheckRegister'  => sanitize_text_field( (string) ( $body['uncheckRegister'] ?? 'No' ) ),
				'postCheck'        => sanitize_text_field( (string) ( $body['postCheck'] ?? 'No' ) ),
				'categoryCheck'    => sanitize_text_field( (string) ( $body['categoryCheck'] ?? 'No' ) ),
				'passwordChange'   => sanitize_text_field( (string) ( $body['passwordChange'] ?? 'No' ) ),
				'comments'         => sanitize_textarea_field( (string) ( $body['comments'] ?? '' ) ),
				'logSavedToday'    => ! empty( $body['logSavedToday'] ),
				'pluginStatuses'   => array(),
			);
			if ( isset( $body['pluginStatuses'] ) && is_array( $body['pluginStatuses'] ) ) {
				foreach ( $body['pluginStatuses'] as $k => $v ) {
					$clean['pluginStatuses'][ sanitize_text_field( (string) $k ) ] = sanitize_text_field( (string) $v );
				}
			}
			update_option( FMVC_OPT_STATE, $clean, false );
			return rest_ensure_response( array( 'ok' => true, 'data' => $clean ) );
		}

		public static function api_add_logbook_entry( \WP_REST_Request $req ): \WP_REST_Response {
			$body   = (array) $req->get_json_params();
			$name   = sanitize_text_field( (string) ( $body['name'] ?? '' ) );
			$dt     = sanitize_text_field( (string) ( $body['dateTime'] ?? current_time( 'Y-m-d H:i' ) ) );
			$timing = sanitize_text_field( (string) ( $body['timing'] ?? 'Updated before client changes' ) );
			$notes  = sanitize_textarea_field( (string) ( $body['notes'] ?? '' ) );

			if ( '' === $name ) {
				return new \WP_REST_Response( array( 'ok' => false, 'error' => 'Please enter your name for the log book entry.' ), 422 );
			}
			$allowed_timings = array( 'Updated before client changes', 'Updated after client changes' );
			if ( ! in_array( $timing, $allowed_timings, true ) ) {
				$timing = 'Updated before client changes';
			}

			$before = get_option( FMVC_OPT_BEFORE, null );
			$after  = get_option( FMVC_OPT_AFTER, null );
			$bt     = is_array( $before ) && isset( $before['totals'] ) ? $before['totals'] : array();
			$at     = is_array( $after ) && isset( $after['totals'] ) ? $after['totals'] : $bt;

			$entry = array(
				'id'       => 'log_' . time() . '_' . wp_generate_password( 4, false, false ),
				'name'     => $name,
				'dateTime' => str_replace( 'T', ' ', $dt ),
				'timing'   => $timing,
				'before'   => array(
					'pages'      => (int) ( $bt['okPages'] ?? 0 ),
					'sections'   => (int) ( $bt['sections'] ?? 0 ),
					'images'     => (int) ( $bt['images'] ?? 0 ),
					'hyperlinks' => (int) ( $bt['hyperlinks'] ?? 0 ),
					'menuLinks'  => (int) ( $bt['menuLinks'] ?? 0 ),
				),
				'after'    => array(
					'pages'      => (int) ( $at['okPages'] ?? 0 ),
					'sections'   => (int) ( $at['sections'] ?? 0 ),
					'images'     => (int) ( $at['images'] ?? 0 ),
					'hyperlinks' => (int) ( $at['hyperlinks'] ?? 0 ),
					'menuLinks'  => (int) ( $at['menuLinks'] ?? 0 ),
				),
				'notes'    => $notes,
			);

			$logs = self::get_logbook();
			array_unshift( $logs, $entry );
			$logs = array_slice( $logs, 0, 200 );
			update_option( FMVC_OPT_LOGBOOK, $logs, false );

			return rest_ensure_response( array( 'ok' => true, 'data' => $logs ) );
		}

		public static function api_delete_logbook_entry( \WP_REST_Request $req ): \WP_REST_Response {
			$id   = sanitize_text_field( (string) $req['id'] );
			$logs = array_values(
				array_filter(
					self::get_logbook(),
					static fn( $row ) => (string) ( $row['id'] ?? '' ) !== $id
				)
			);
			update_option( FMVC_OPT_LOGBOOK, $logs, false );
			return rest_ensure_response( array( 'ok' => true, 'data' => $logs ) );
		}

		public static function render_page(): void {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}
			?>
			<div class="wrap fmvc-root">
				<header class="fmvc-top">
					<div>
						<h1><?php esc_html_e( 'Fairshare Maintenance Visit Checklist', 'fairshare-maintenance-visit-checklist' ); ?></h1>
						<p class="fmvc-sub"><?php esc_html_e( 'Periodic maintenance workflow — zero idle load between visits, fresh session every visit.', 'fairshare-maintenance-visit-checklist' ); ?></p>
					</div>
					<div class="fmvc-btns" id="fmvc-top-actions" hidden>
						<button type="button" class="fmvc-btn" id="fmvc-refresh"><?php esc_html_e( 'Refresh Updates', 'fairshare-maintenance-visit-checklist' ); ?></button>
						<button type="button" class="fmvc-btn" id="fmvc-crawl-btn"><?php esc_html_e( 'Crawl Before Baseline', 'fairshare-maintenance-visit-checklist' ); ?></button>
						<button type="button" class="fmvc-btn fmvc-btn-dark" id="fmvc-run-auto"><?php esc_html_e( 'Auto-Update Plugins 1-by-1', 'fairshare-maintenance-visit-checklist' ); ?></button>
						<button type="button" class="fmvc-btn fmvc-btn-dark" id="fmvc-export-csv"><?php esc_html_e( 'Export Sheet CSV', 'fairshare-maintenance-visit-checklist' ); ?></button>
					</div>
				</header>

				<div id="fmvc-progress" class="fmvc-progress" hidden aria-live="polite">
					<div class="fmvc-inline" style="margin-bottom:8px">
						<span class="fmvc-spinner" aria-hidden="true"></span>
						<span class="fmvc-progress-label" id="fmvc-progress-label" style="margin:0"></span>
					</div>
					<div class="fmvc-progress-track"><div class="fmvc-progress-bar" id="fmvc-progress-bar"></div></div>
				</div>

				<div id="fmvc-banner" class="fmvc-banner" role="status" aria-live="polite" hidden></div>
				<main id="fmvc-app" aria-busy="true"><?php esc_html_e( 'Loading maintenance checklist…', 'fairshare-maintenance-visit-checklist' ); ?></main>
				<footer class="fmvc-muted" style="margin-top:20px;padding-top:12px;border-top:1px solid #e4e4e7;">
					<?php
					echo wp_kses(
						sprintf(
							/* translators: 1: Fair Share IT Services link, 2: WebsitesWatch link */
							__( 'Developed by %1$s · Website monitoring &amp; maintenance by %2$s.', 'fairshare-maintenance-visit-checklist' ),
							'<a href="https://fairshare.tech/" target="_blank" rel="noopener noreferrer">Fair Share IT Services</a>',
							'<a href="https://websiteswatch.com/" target="_blank" rel="noopener noreferrer">WebsitesWatch</a>'
						),
						array(
							'a' => array(
								'href'   => array(),
								'target' => array(),
								'rel'    => array(),
							),
						)
					);
					?>
				</footer>
			</div>
			<?php
		}
	}
}

register_deactivation_hook( __FILE__, array( __NAMESPACE__ . '\\Maintenance_Panel', 'deactivate' ) );
add_action( 'plugins_loaded', array( __NAMESPACE__ . '\\Maintenance_Panel', 'init' ) );
