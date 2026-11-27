<?php
/**
 * Full-Site Structural Crawler & Smart Before/After Verifier.
 *
 * Uses strictly the WordPress HTTP API (wp_safe_remote_get) with TLS verification enabled
 * and strict same-host validation on every request and redirect hop.
 *
 * @package FairshareMaintenanceVisitChecklist
 */

namespace FairshareMaintenanceVisitChecklist;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( __NAMESPACE__ . '\\Crawler' ) ) {
	final class Crawler {

		private const DEFAULT_MAX_PAGES   = 15;
		private const MAX_WALL_SECONDS    = 18;
		private const PER_REQUEST_TIMEOUT = 6;
		private const MAX_REDIRECT_HOPS   = 2;

		public const DEFAULT_MAX_WORD_DIFF = 10;
		public const DEFAULT_MAX_CHAR_DIFF = 60;
		public const DEFAULT_MAX_TEXT_PCT  = 1.0;

		public static function purge_caches(): void {
			if ( function_exists( 'wp_cache_flush' ) ) {
				wp_cache_flush();
			}
			if ( defined( 'LSCWP_V' ) ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Third-party LiteSpeed Cache purge hook.
				do_action( 'litespeed_purge_all' );
			}
			if ( function_exists( 'rocket_clean_domain' ) ) {
				rocket_clean_domain();
			}
			if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
				sg_cachepress_purge_cache();
			}
			if ( function_exists( 'w3tc_flush_all' ) ) {
				w3tc_flush_all();
			}
			if ( function_exists( 'wp_cache_clear_cache' ) ) {
				wp_cache_clear_cache();
			}
		}

		private static function is_same_site_url( string $url ): bool {
			$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
			if ( 'http' !== $scheme && 'https' !== $scheme ) {
				return false;
			}
			$home_host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
			$url_host  = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			return ( '' !== $home_host && $home_host === $url_host );
		}

		public static function discover_urls(): array {
			$max_pages = (int) apply_filters( 'fmvc_crawler_max_pages', self::DEFAULT_MAX_PAGES );
			$max_pages = max( 1, min( 30, $max_pages ) );

			$urls   = array();
			$urls[] = home_url( '/' );

			$menus = wp_get_nav_menus();
			if ( is_array( $menus ) ) {
				foreach ( $menus as $menu ) {
					$items = wp_get_nav_menu_items( $menu->term_id );
					if ( ! is_array( $items ) ) {
						continue;
					}
					foreach ( $items as $item ) {
						if ( ! empty( $item->url ) && self::is_same_site_url( (string) $item->url ) ) {
							$urls[] = (string) $item->url;
						}
					}
				}
			}

			$pages = get_posts(
				array(
					'post_type'      => 'page',
					'post_status'    => 'publish',
					'posts_per_page' => 20,
					'orderby'        => 'menu_order date',
					'order'          => 'ASC',
					'no_found_rows'  => true,
				)
			);
			foreach ( $pages as $p ) {
				$link = get_permalink( $p->ID );
				if ( $link && self::is_same_site_url( $link ) ) {
					$urls[] = $link;
				}
			}

			$posts = get_posts(
				array(
					'post_type'      => 'post',
					'post_status'    => 'publish',
					'posts_per_page' => 6,
					'orderby'        => 'date',
					'order'          => 'DESC',
					'no_found_rows'  => true,
				)
			);
			foreach ( $posts as $p ) {
				$link = get_permalink( $p->ID );
				if ( $link && self::is_same_site_url( $link ) ) {
					$urls[] = $link;
				}
			}

			$unique = array();
			$seen   = array();
			foreach ( $urls as $u ) {
				$norm = strtok( (string) $u, '#' );
				if ( ! $norm || isset( $seen[ $norm ] ) || ! self::is_same_site_url( $norm ) ) {
					continue;
				}
				$seen[ $norm ] = true;
				$unique[]      = $norm;
				if ( count( $unique ) >= $max_pages ) {
					break;
				}
			}

			return $unique;
		}

		public static function crawl( ?array $urls = null ): array {
			$candidates  = $urls ?? self::discover_urls();
			$target_urls = array();
			foreach ( $candidates as $u ) {
				if ( is_string( $u ) && self::is_same_site_url( $u ) ) {
					$target_urls[] = $u;
				}
			}
			if ( empty( $target_urls ) ) {
				$target_urls = array( home_url( '/' ) );
			}

			$pages      = array();
			$crawled    = array();
			$totals     = array(
				'pages'      => 0,
				'okPages'    => 0,
				'sections'   => 0,
				'menuLinks'  => 0,
				'hyperlinks' => 0,
				'images'     => 0,
				'words'      => 0,
				'chars'      => 0,
			);
			$maint      = file_exists( ABSPATH . '.maintenance' );
			$started_at = microtime( true );
			$truncated  = false;

			foreach ( $target_urls as $url ) {
				if ( ! empty( $crawled ) && ( microtime( true ) - $started_at ) >= self::MAX_WALL_SECONDS ) {
					$truncated = true;
					break;
				}

				$metrics           = self::fetch_same_site_url( $url );
				$pages[ $url ]     = $metrics;
				$crawled[]         = $url;
				$totals['pages']  += 1;
				if ( $metrics['ok'] ) {
					$totals['okPages'] += 1;
				}
				$totals['sections']   += $metrics['sections'];
				$totals['menuLinks']  += $metrics['menuLinks'];
				$totals['hyperlinks'] += $metrics['hyperlinks'];
				$totals['images']     += $metrics['images'];
				$totals['words']      += $metrics['words'];
				$totals['chars']      += $metrics['chars'];
			}

			return array(
				'crawledAt'       => current_time( 'mysql', true ),
				'maintenanceMode' => $maint,
				'truncated'       => $truncated,
				'urls'            => $crawled,
				'totals'          => $totals,
				'pages'           => $pages,
			);
		}

		/**
		 * Crawl a small batch of same-site URLs (used by client-driven batched crawling for zero-lag progress).
		 */
		public static function crawl_batch( array $urls ): array {
			$pages = array();
			foreach ( array_slice( $urls, 0, 5 ) as $u ) {
				if ( is_string( $u ) && self::is_same_site_url( $u ) ) {
					$pages[ $u ] = self::fetch_same_site_url( $u );
				}
			}
			return $pages;
		}

		/**
		 * Assemble a complete crawl record from per-URL metrics collected across batches.
		 */
		public static function assemble_crawl( array $pages ): array {
			$totals  = array(
				'pages'      => 0,
				'okPages'    => 0,
				'sections'   => 0,
				'menuLinks'  => 0,
				'hyperlinks' => 0,
				'images'     => 0,
				'words'      => 0,
				'chars'      => 0,
			);
			$crawled = array();
			$clean   = array();

			foreach ( $pages as $url => $metrics ) {
				if ( ! is_string( $url ) || ! self::is_same_site_url( $url ) || ! is_array( $metrics ) ) {
					continue;
				}
				$m = array(
					'ok'         => ! empty( $metrics['ok'] ),
					'http'       => (int) ( $metrics['http'] ?? 0 ),
					'error'      => sanitize_text_field( (string) ( $metrics['error'] ?? '' ) ),
					'sections'   => (int) ( $metrics['sections'] ?? 0 ),
					'menuLinks'  => (int) ( $metrics['menuLinks'] ?? 0 ),
					'hyperlinks' => (int) ( $metrics['hyperlinks'] ?? 0 ),
					'images'     => (int) ( $metrics['images'] ?? 0 ),
					'words'      => (int) ( $metrics['words'] ?? 0 ),
					'chars'      => (int) ( $metrics['chars'] ?? 0 ),
				);
				$clean[ $url ]         = $m;
				$crawled[]             = $url;
				$totals['pages']      += 1;
				if ( $m['ok'] ) {
					$totals['okPages'] += 1;
				}
				$totals['sections']   += $m['sections'];
				$totals['menuLinks']  += $m['menuLinks'];
				$totals['hyperlinks'] += $m['hyperlinks'];
				$totals['images']     += $m['images'];
				$totals['words']      += $m['words'];
				$totals['chars']      += $m['chars'];
			}

			return array(
				'crawledAt'       => current_time( 'mysql', true ),
				'maintenanceMode' => file_exists( ABSPATH . '.maintenance' ),
				'truncated'       => false,
				'urls'            => $crawled,
				'totals'          => $totals,
				'pages'           => $clean,
			);
		}

		/**
		 * Fetch a same-site URL strictly through wp_safe_remote_get() with TLS verification enabled
		 * and manual same-host validation on every redirect hop.
		 */
		private static function fetch_same_site_url( string $url ): array {
			$current = $url;
			$headers = array(
				'User-Agent'             => 'Fairshare-Maintenance-Crawler/' . FMVC_VERSION,
				'X-FMVC-Internal-Crawl'  => '1',
				'Cache-Control'          => 'no-cache, no-store',
			);

			for ( $hop = 0; $hop <= self::MAX_REDIRECT_HOPS; $hop++ ) {
				if ( ! self::is_same_site_url( $current ) ) {
					return self::error_metric( 'Blocked non-same-site redirect.' );
				}

				$resp = wp_safe_remote_get(
					$current,
					array(
						'timeout'            => self::PER_REQUEST_TIMEOUT,
						'redirection'        => 0,
						'sslverify'          => true,
						'reject_unsafe_urls' => true,
						'headers'            => $headers,
					)
				);

				if ( is_wp_error( $resp ) ) {
					return self::error_metric( $resp->get_error_message() );
				}

				$code = (int) wp_remote_retrieve_response_code( $resp );
				if ( in_array( $code, array( 301, 302, 303, 307, 308 ), true ) && $hop < self::MAX_REDIRECT_HOPS ) {
					$loc = (string) wp_remote_retrieve_header( $resp, 'location' );
					if ( '' === $loc ) {
						break;
					}
					if ( '/' === substr( $loc, 0, 1 ) ) {
						$loc = home_url( $loc );
					}
					if ( ! self::is_same_site_url( $loc ) ) {
						return self::error_metric( 'Blocked redirect to external host.' );
					}
					$current = $loc;
					continue;
				}

				return self::evaluate_response( $code, (string) wp_remote_retrieve_body( $resp ) );
			}

			return self::error_metric( 'Too many redirects.' );
		}

		private static function error_metric( string $msg ): array {
			return array(
				'ok'         => false,
				'http'       => 0,
				'error'      => $msg,
				'sections'   => 0,
				'menuLinks'  => 0,
				'hyperlinks' => 0,
				'images'     => 0,
				'words'      => 0,
				'chars'      => 0,
			);
		}

		private static function evaluate_response( int $code, string $html ): array {
			$has_fatal = ( false !== stripos( $html, 'There has been a critical error on this website' )
				|| false !== stripos( $html, 'Fatal error:' )
				|| false !== stripos( $html, 'Parse error:' ) );

			$parsed = self::parse_dom_metrics( $html );
			$ok     = ( $code >= 200 && $code < 400 && ! $has_fatal && $parsed['chars'] > 0 );

			$error = '';
			if ( $has_fatal ) {
				$error = 'PHP fatal/critical error detected in HTML';
			} elseif ( $code < 200 || $code >= 400 ) {
				$error = "HTTP {$code}";
			} elseif ( 0 === $parsed['chars'] ) {
				$error = 'Empty page body';
			}

			return array(
				'ok'         => $ok,
				'http'       => $code,
				'error'      => $error,
				'sections'   => $parsed['sections'],
				'menuLinks'  => $parsed['menuLinks'],
				'hyperlinks' => $parsed['hyperlinks'],
				'images'     => $parsed['images'],
				'words'      => $parsed['words'],
				'chars'      => $parsed['chars'],
			);
		}

		public static function parse_dom_metrics( string $html ): array {
			if ( '' === trim( $html ) ) {
				return array( 'sections' => 0, 'menuLinks' => 0, 'hyperlinks' => 0, 'images' => 0, 'words' => 0, 'chars' => 0 );
			}

			if ( ! class_exists( '\\DOMDocument' ) ) {
				$clean = preg_replace( '/<(script|style|noscript|svg|template)\b[^>]*>[\s\S]*?<\/\1>/i', ' ', $html );
				$text  = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $clean ) ) );
				return array(
					'sections'   => (int) preg_match_all( '/<(section|header|main|footer|article)\b/i', $html ),
					'menuLinks'  => (int) preg_match_all( '/<nav\b[^>]*>[\s\S]*?<\/nav>/i', $html ),
					'hyperlinks' => (int) preg_match_all( '/<a\b[^>]+href=/i', $html ),
					'images'     => (int) preg_match_all( '/<img\b/i', $html ),
					'words'      => '' === $text ? 0 : (int) preg_match_all( '/[\p{L}\p{N}]+(?:[\'\-][\p{L}\p{N}]+)*/u', $text ),
					'chars'      => function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text ),
				);
			}

			$prev = libxml_use_internal_errors( true );
			$dom  = new \DOMDocument();
			$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_NONET );
			libxml_clear_errors();
			libxml_use_internal_errors( $prev );

			$xpath = new \DOMXPath( $dom );

			$sections   = $xpath->query( '//section | //header | //main | //footer | //article | //*[contains(@class,"elementor-section") or contains(@class,"et_pb_section")]' );
			$menu_links = $xpath->query( '//nav//a[@href] | //*[contains(@class,"menu")]/li/a[@href]' );
			$links      = $xpath->query( '//a[@href]' );
			$imgs       = $xpath->query( '//img' );

			$sec_n  = $sections ? $sections->length : 0;
			$menu_n = $menu_links ? $menu_links->length : 0;
			$link_n = $links ? $links->length : 0;
			$img_n  = $imgs ? $imgs->length : 0;

			$junk = $xpath->query(
				'//script | //style | //noscript | //svg | //template | //textarea | //select | //iframe | //*[@hidden] | //*[contains(@class,"grecaptcha-badge")] | //*[contains(@class,"g-recaptcha")] | //*[contains(@class,"wpforms-field-captcha")] | //*[contains(@class,"screen-reader-text")]'
			);
			if ( $junk ) {
				foreach ( $junk as $node ) {
					if ( $node->parentNode ) {
						$node->parentNode->removeChild( $node );
					}
				}
			}

			$body_nodes = $dom->getElementsByTagName( 'body' );
			$raw_text   = $body_nodes->length > 0 ? (string) $body_nodes->item( 0 )->textContent : (string) $dom->textContent;
			$norm_text  = trim( preg_replace( '/[\s\x{00A0}]+/u', ' ', html_entity_decode( $raw_text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );

			$words = '' === $norm_text ? 0 : (int) preg_match_all( "/[\p{L}\p{N}]+(?:['’\-][\p{L}\p{N}]+)*/u", $norm_text );
			$chars = function_exists( 'mb_strlen' ) ? mb_strlen( $norm_text, 'UTF-8' ) : strlen( $norm_text );

			return array(
				'sections'   => $sec_n,
				'menuLinks'  => $menu_n,
				'hyperlinks' => $link_n,
				'images'     => $img_n,
				'words'      => $words,
				'chars'      => $chars,
			);
		}

		public static function compare( array $before, array $after, bool $ignore_minor_text = true ): array {
			$diffs       = array();
			$minor_notes = array();
			$page_diff   = array();

			if ( ! empty( $after['maintenanceMode'] ) ) {
				$diffs[] = 'Site is stuck in maintenance mode';
			}

			$strict_metrics = array(
				'okPages'    => 'Reachable pages',
				'sections'   => 'Sections',
				'menuLinks'  => 'Menu links',
				'hyperlinks' => 'Hyperlinks',
				'images'     => 'Images',
			);
			foreach ( $strict_metrics as $key => $label ) {
				$b = (int) ( $before['totals'][ $key ] ?? 0 );
				$a = (int) ( $after['totals'][ $key ] ?? 0 );
				if ( $b !== $a ) {
					$delta   = $a - $b;
					$sign    = $delta > 0 ? '+' : '';
					$diffs[] = "{$label}: {$b} → {$a} ({$sign}{$delta})";
				}
			}

			$b_words = (int) ( $before['totals']['words'] ?? 0 );
			$a_words = (int) ( $after['totals']['words'] ?? 0 );
			$d_words = abs( $a_words - $b_words );
			$w_limit = $ignore_minor_text ? max( self::DEFAULT_MAX_WORD_DIFF, (int) ceil( $b_words * ( self::DEFAULT_MAX_TEXT_PCT / 100 ) ) ) : 0;

			if ( $d_words > 0 ) {
				$sign = ( $a_words - $b_words ) > 0 ? '+' : '';
				$msg  = sprintf( 'Words: %d → %d (%s%d)', $b_words, $a_words, $sign, $a_words - $b_words );
				if ( $d_words > $w_limit ) {
					$diffs[] = $msg;
				} else {
					$minor_notes[] = $msg . ' (ignored within tolerance)';
				}
			}

			$b_chars = (int) ( $before['totals']['chars'] ?? 0 );
			$a_chars = (int) ( $after['totals']['chars'] ?? 0 );
			$d_chars = abs( $a_chars - $b_chars );
			$c_limit = $ignore_minor_text ? max( self::DEFAULT_MAX_CHAR_DIFF, (int) ceil( $b_chars * ( self::DEFAULT_MAX_TEXT_PCT / 100 ) ) ) : 0;

			if ( $d_chars > 0 ) {
				$sign = ( $a_chars - $b_chars ) > 0 ? '+' : '';
				$msg  = sprintf( 'Characters: %d → %d (%s%d)', $b_chars, $a_chars, $sign, $a_chars - $b_chars );
				if ( $d_chars > $c_limit ) {
					$diffs[] = $msg;
				} else {
					$minor_notes[] = $msg . ' (ignored within tolerance)';
				}
			}

			$before_pages = (array) ( $before['pages'] ?? array() );
			$after_pages  = (array) ( $after['pages'] ?? array() );
			foreach ( $after_pages as $url => $ap ) {
				$bp   = $before_pages[ $url ] ?? null;
				$path = wp_parse_url( $url, PHP_URL_PATH ) ?: '/';
				if ( empty( $ap['ok'] ) ) {
					$page_diff[] = "{$path}: failed (" . ( $ap['error'] ?: 'HTTP ' . $ap['http'] ) . ')';
					continue;
				}
				if ( ! is_array( $bp ) ) {
					continue;
				}
				$p_changes = array();
				foreach ( array( 'sections', 'menuLinks', 'hyperlinks', 'images' ) as $k ) {
					if ( (int) ( $bp[ $k ] ?? 0 ) !== (int) ( $ap[ $k ] ?? 0 ) ) {
						$p_changes[] = "{$k} {$bp[$k]}→{$ap[$k]}";
					}
				}
				if ( ! empty( $p_changes ) ) {
					$page_diff[] = "{$path}: " . implode( ', ', $p_changes );
				}
			}

			$equal = empty( $diffs ) && empty( $page_diff );
			$note  = ! empty( $minor_notes ) ? ' · Minor text jitter ignored: ' . implode( '; ', $minor_notes ) : '';

			return array(
				'equal'      => $equal,
				'diffs'      => $diffs,
				'minorNotes' => $minor_notes,
				'pageDiffs'  => $page_diff,
				'limits'     => array( 'words' => $w_limit, 'chars' => $c_limit ),
				'summary'    => $equal
					? sprintf(
						'Verified OK (%d pages, %d sections, %d menu links, %d links, %d images)%s',
						(int) $after['totals']['okPages'],
						(int) $after['totals']['sections'],
						(int) $after['totals']['menuLinks'],
						(int) $after['totals']['hyperlinks'],
						(int) $after['totals']['images'],
						$note
					)
					: 'Mismatch: ' . implode( '; ', array_slice( $diffs, 0, 5 ) ) . ( ! empty( $page_diff ) ? ' [' . implode( ' | ', array_slice( $page_diff, 0, 2 ) ) . ']' : '' ),
			);
		}
	}
}
