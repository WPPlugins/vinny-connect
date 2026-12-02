<?php
/**
 * Plugin Name:       Vinny Connect
 * Plugin URI:        https://vinny.justwhat.net/docs/
 * Description:       Applies the fixes you approve in Vinny (page titles, meta descriptions, image alt text, social previews, headings, link labels, structured data, FAQ entries, llms.txt) and adds the Agility A/B testing script, and undoes them. Needs a Vinny account on the Pro or Agency plan.
 * Version:           1.7.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Justin Adams (JustWhat)
 * Author URI:        https://justwhat.net/
 * License:           GPL-2.0-or-later
 * Text Domain:       vinny-connect
 *
 * How it works: paste the connect key from Vinny (your site → Vinny agent)
 * under Settings → Vinny Connect. Vinny checks the key is really on this
 * site (it asks /wp-json/vinny-connect/v1/verify to sign a challenge), then
 * this plugin pulls approved changes every 5 minutes, or straight away when
 * Vinny sends a signed "sync now", applies them, and reports each result with
 * the value it replaced so Vinny can undo it.
 *
 * Titles and descriptions go into Yoast SEO, Rank Math or SEOPress when one
 * is active, otherwise into this plugin's own fields (output on the page by
 * this plugin). Alt text goes on the image in the Media Library and on the
 * <img> tags in the page's content.
 *
 * @package VinnyConnect
 */

defined( 'ABSPATH' ) || exit;

final class Vinny_Connect {

	const VERSION     = '1.7.0';
	const API         = 'https://vinny.justwhat.net/api/agent/';
	const OPT_KEY     = 'vinny_connect_key';
	const OPT_SECRET  = 'vinny_connect_ping_secret';
	const OPT_STATE   = 'vinny_connect_state';
	const OPT_LOG     = 'vinny_connect_log';
	const OPT_HOME    = 'vinny_connect_home';
	const META_TITLE  = '_vinny_title';
	const META_DESC   = '_vinny_description';
	const META_OG_T   = '_vinny_og_title';
	const META_OG_D   = '_vinny_og_description';
	const OPT_SCHEMA  = 'vinny_connect_schema';
	const CRON        = 'vinny_connect_sync';
	const SYNC_LOCK   = 'vinny_connect_syncing';
	const OPT_LABELS  = 'vinny_connect_link_labels';
	const OPT_QUEUE   = 'vinny_connect_queue';
	const META_FAQ    = '_vinny_faq';
	const OPT_FAQ     = 'vinny_connect_home_faq';
	const OPT_UNSENT  = 'vinny_connect_unsent';
	const OPT_CONFIG  = 'vinny_connect_settings';
	const SEEN_META   = 'vinny_connect_seen';
	const LOG_MAX     = 200;
	const OPT_LLMS    = 'vinny_connect_llms';
	/** The site's Agility key: when set, the Agility A/B testing script is added to every page's <head>. */
	const OPT_AGILITY = 'vinny_connect_agility';
	/** Each applied change's undo record, kept on this site (never taken back from Vinny). */
	const UNDO_PREFIX = 'vinny_connect_undo_';
	/** The files Vinny can serve at the site's root, by change kind. */
	const LLMS_FILES  = array( 'llms_txt' => 'llms.txt', 'llms_full' => 'llms-full.txt' );

	/** Dry run: while this is an array, writes are recorded here instead of made. */
	private static $dry = null;

	/** Dry run: each page's content as the changes run so far would leave it, so stacked changes preview in order. */
	private static $sim = array();
	/** Largest page content Vinny edits and keeps a copy of for undo. */
	const MAX_CONTENT = 300000;

	public static function boot(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_vinny_connect', array( __CLASS__, 'handle_form' ) );
		add_action( 'admin_post_vinny_connect_log', array( __CLASS__, 'download_log' ) );
		add_action( 'admin_post_vinny_connect_seen', array( __CLASS__, 'mark_seen' ) );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notices' ) );
		add_filter( 'site_status_tests', array( __CLASS__, 'site_health' ) );
		add_action( self::CRON, array( __CLASS__, 'sync' ) );
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_filter( 'pre_get_document_title', array( __CLASS__, 'document_title' ), 99999 );
		add_action( 'wp_head', array( __CLASS__, 'agility_script' ), -1000 );
		add_action( 'wp_head', array( __CLASS__, 'meta_description' ), 1 );
		add_action( 'wp_head', array( __CLASS__, 'social_tags' ), 2 );
		add_action( 'wp_head', array( __CLASS__, 'structured_data' ), 3 );
		add_action( 'wp_head', array( __CLASS__, 'faq_structured_data' ), 4 );
		add_filter( 'the_content', array( __CLASS__, 'faq_section' ), 20 );
		add_filter( 'nav_menu_link_attributes', array( __CLASS__, 'menu_link_label' ), 10, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( __CLASS__, 'action_links' ) );
		register_activation_hook( __FILE__, array( __CLASS__, 'activate' ) );
		register_deactivation_hook( __FILE__, array( __CLASS__, 'deactivate' ) );
	}

	/** Where Vinny lives; a wp-config constant points a test site at a local Vinny. */
	private static function api( string $path ): string {
		$base = defined( 'VINNY_CONNECT_API' ) ? (string) VINNY_CONNECT_API : self::API;
		return trailingslashit( $base ) . $path;
	}

	public static function schedules( array $s ): array {
		$s['vinny_five_minutes'] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => 'Every 5 minutes (Vinny Connect)',
		);
		return $s;
	}

	public static function activate(): void {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'vinny_five_minutes', self::CRON );
		}
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::CRON );
	}

	private static function key(): string {
		return (string) get_option( self::OPT_KEY, '' );
	}

	/** Vinny's address (scheme, host and port of the API): the Agility script and, for copies from Vinny, the update manifest live there. */
	private static function origin(): string {
		$u = wp_parse_url( self::api( '' ) );
		return ( $u['scheme'] ?? 'https' ) . '://' . ( $u['host'] ?? 'vinny.justwhat.net' ) . ( isset( $u['port'] ) ? ':' . $u['port'] : '' );
	}


	/* ── REST: Vinny talks to the site ──────────────────────────────── */

	public static function routes(): void {
		register_rest_route(
			'vinny-connect/v1',
			'/verify',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'rest_verify' ),
			)
		);
		register_rest_route(
			'vinny-connect/v1',
			'/sync',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'rest_sync' ),
			)
		);
		register_rest_route(
			'vinny-connect/v1',
			'/preview',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'rest_preview' ),
			)
		);
	}

	/** Proves this site holds the key, without revealing it: an HMAC of Vinny's one-time challenge. */
	public static function rest_verify( WP_REST_Request $req ) {
		$key       = self::key();
		$challenge = (string) $req->get_param( 'challenge' );
		if ( '' === $key || ! preg_match( '/^[a-f0-9]{32}$/', $challenge ) ) {
			return new WP_REST_Response( array( 'error' => 'not connected' ), 404 );
		}
		return new WP_REST_Response( array( 'proof' => hash_hmac( 'sha256', 'vinny-verify:' . $challenge, $key ) ), 200 );
	}

	/** Vinny's "sync now", signed with the secret it gave this site; anything else is ignored. */
	public static function rest_sync( WP_REST_Request $req ) {
		$secret = (string) get_option( self::OPT_SECRET, '' );
		$time   = (string) $req->get_header( 'x_vinny_time' );
		$sig    = (string) $req->get_header( 'x_vinny_signature' );
		if ( '' === $secret || ! ctype_digit( $time ) || abs( time() - (int) $time ) > 300 ) {
			return new WP_REST_Response( array( 'error' => 'refused' ), 403 );
		}
		if ( ! hash_equals( hash_hmac( 'sha256', 'vinny-sync:' . $time, $secret ), $sig ) ) {
			return new WP_REST_Response( array( 'error' => 'refused' ), 403 );
		}
		$n = self::sync();
		return new WP_REST_Response( array( 'ok' => true, 'done' => $n ), 200 );
	}

	/**
	 * Vinny's dry run: what each change would do on this site (the fields,
	 * where, now and after) or why it can't apply. Nothing is written. Signed
	 * over the time and the body with the secret Vinny gave this site.
	 */
	public static function rest_preview( WP_REST_Request $req ) {
		$secret = (string) get_option( self::OPT_SECRET, '' );
		$time   = (string) $req->get_header( 'x_vinny_time' );
		$sig    = (string) $req->get_header( 'x_vinny_signature' );
		$body   = (string) $req->get_body();
		if ( '' === $secret || ! ctype_digit( $time ) || abs( time() - (int) $time ) > 300 || strlen( $body ) > 4000000 ) {
			return new WP_REST_Response( array( 'error' => 'refused' ), 403 );
		}
		if ( ! hash_equals( hash_hmac( 'sha256', 'vinny-preview:' . $time . ':' . hash( 'sha256', $body ), $secret ), $sig ) ) {
			return new WP_REST_Response( array( 'error' => 'refused' ), 403 );
		}
		$data      = json_decode( $body, true );
		$out       = array();
		self::$sim = array();
		foreach ( array_slice( (array) ( is_array( $data ) ? ( $data['changes'] ?? array() ) : array() ), 0, 50 ) as $c ) {
			if ( is_array( $c ) && ! empty( $c['id'] ) ) {
				$out[] = array( 'id' => (string) $c['id'] ) + self::dry_run( $c );
			}
		}
		self::log( array( 'type' => 'preview', 'action' => 'Dry run', 'value' => sprintf( 'Vinny previewed %d change(s). Nothing was changed.', count( $out ) ) ) );
		return new WP_REST_Response( array( 'ok' => true, 'results' => $out, 'approval' => self::config()['approval'], 'version' => self::VERSION ), 200 );
	}

	/* ── Talking to Vinny ───────────────────────────────────────────── */

	/** @return array|WP_Error */
	private static function call( string $method, string $path, ?array $body = null ) {
		$args = array(
			'method'  => $method,
			'timeout' => 30,
			'headers' => array(
				'Authorization' => 'Bearer ' . self::key(),
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		$res = wp_remote_request( self::api( $path ), $args );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( $code >= 400 || ! is_array( $data ) ) {
			return new WP_Error( 'vinny', is_array( $data ) && ! empty( $data['error'] ) ? (string) $data['error'] : sprintf( 'Vinny answered %d.', $code ) );
		}
		return $data;
	}

	public static function seo_plugin(): string {
		if ( defined( 'WPSEO_VERSION' ) ) {
			return 'yoast';
		}
		if ( class_exists( 'RankMath' ) || defined( 'RANK_MATH_VERSION' ) ) {
			return 'rankmath';
		}
		if ( defined( 'SEOPRESS_VERSION' ) ) {
			return 'seopress';
		}
		if ( defined( 'AIOSEO_VERSION' ) ) {
			return 'aioseo';
		}
		return '';
	}

	/** @return true|WP_Error */
	public static function connect( string $key ) {
		update_option( self::OPT_KEY, $key, false );
		$answer = self::call(
			'POST',
			'hello/',
			array(
				'site_url'       => home_url( '/' ),
				'wp_version'     => get_bloginfo( 'version' ),
				'plugin_version' => self::VERSION,
				'php_version'    => PHP_VERSION,
				'seo_plugin'     => self::seo_plugin(),
			)
		);
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		update_option( self::OPT_SECRET, (string) ( $answer['ping_secret'] ?? '' ), false );
		self::state( array( 'connected' => time(), 'site' => (string) ( $answer['site_name'] ?? '' ), 'error' => '' ) );
		self::activate();
		return true;
	}

	private static function state( array $merge = array() ): array {
		$s = get_option( self::OPT_STATE );
		$s = is_array( $s ) ? $s : array();
		if ( $merge ) {
			$s = array_merge( $s, $merge );
			update_option( self::OPT_STATE, $s, false );
		}
		return $s;
	}

	/** Activity and error log: level (info|error), type (connect, sync, apply, undo, approval, preview), what, page, action, value, by. */
	private static function log( array $entry ): void {
		$log = get_option( self::OPT_LOG );
		$log = is_array( $log ) ? $log : array();
		array_unshift( $log, $entry + array( 'level' => 'info', 'type' => '', 'kind' => '', 'page' => '', 'value' => '', 'by' => '', 'at' => time() ) );
		update_option( self::OPT_LOG, array_slice( $log, 0, self::LOG_MAX ), false );
	}

	/** Pulls approved changes and undos, applies them, reports back. Returns how many were handled. */
	public static function sync(): int {
		if ( '' === self::key() || get_transient( self::SYNC_LOCK ) ) {
			return 0;
		}
		set_transient( self::SYNC_LOCK, 1, 2 * MINUTE_IN_SECONDS );
		try {
			self::send_results( array() );
			$answer = self::call( 'GET', 'changes/?' . http_build_query( array( 'v' => self::VERSION, 'approval' => self::config()['approval'] ? 1 : 0, 'seo' => self::seo_plugin(), 'wp' => get_bloginfo( 'version' ) ) ) );
			if ( is_wp_error( $answer ) ) {
				$was = (string) ( self::state()['error'] ?? '' );
				self::state( array( 'error' => $answer->get_error_message(), 'checked' => time() ) );
				if ( $was !== $answer->get_error_message() ) {
					self::log( array( 'level' => 'error', 'type' => 'sync', 'action' => 'Couldn\'t reach Vinny', 'value' => $answer->get_error_message() ) );
				}
				return 0;
			}
			self::state( array( 'error' => '', 'checked' => time() ) );
			$approval = self::config()['approval'];
			$queue    = self::queue();
			$results  = array();
			$count    = array( 'applied' => 0, 'undone' => 0, 'failed' => 0, 'held' => 0 );
			foreach ( (array) ( $answer['changes'] ?? array() ) as $c ) {
				if ( ! is_array( $c ) || empty( $c['id'] ) ) {
					continue;
				}
				$id     = (string) $c['id'];
				$revert = 'revert' === ( $c['action'] ?? '' );
				if ( $approval ) {
					if ( ! isset( $queue[ $id ] ) && count( $queue ) < 100 ) {
						$queue[ $id ] = array( 'change' => $c, 'received' => time() );
						self::log( array( 'type' => 'approval', 'kind' => (string) $c['kind'], 'page' => (string) $c['page_url'], 'action' => $revert ? 'Undo waiting for approval' : 'Waiting for approval', 'value' => $revert ? '' : (string) $c['value'] ) );
						++$count['held'];
					}
					if ( isset( $queue[ $id ] ) ) {
						$results[] = array( 'id' => $id, 'action' => $revert ? 'revert' : 'apply', 'held' => true );
					}
					continue;
				}
				$r         = self::run_change( $c );
				$results[] = $r;
				++$count[ ! $r['ok'] ? 'failed' : ( $revert ? 'undone' : 'applied' ) ];
			}
			if ( $approval ) {
				update_option( self::OPT_QUEUE, $queue, false );
			}
			if ( $results ) {
				self::send_results( $results );
			}
			if ( array_sum( $count ) ) {
				self::state( array( 'last' => $count + array( 'at' => time() ) ) );
			}
			return count( $results );
		} finally {
			delete_transient( self::SYNC_LOCK );
		}
	}

	/** Applies or undoes one change, logs it and returns the result Vinny is told. */
	private static function run_change( array $c, string $by = '' ): array {
		$revert = 'revert' === ( $c['action'] ?? '' );
		$base   = array( 'id' => (string) $c['id'], 'action' => $revert ? 'revert' : 'apply' );
		$entry  = array( 'type' => $revert ? 'undo' : 'apply', 'kind' => (string) $c['kind'], 'page' => (string) $c['page_url'], 'by' => $by );
		try {
			$out = $revert ? self::revert( $c ) : self::apply( $c );
			if ( $revert ) {
				delete_option( self::undo_option( $base['id'] ) );
			} else {
				update_option( self::undo_option( $base['id'] ), $out, false );
			}
			self::log( $entry + array( 'action' => $revert ? 'Undone' : 'Applied', 'value' => $revert ? '' : (string) $c['value'] ) );
			// Vinny only needs to know a change can be undone; page content stays on this site.
			unset( $out['content_before'] );
			return $base + array( 'ok' => true, 'previous' => $out );
		} catch ( Exception $e ) {
			self::log( $entry + array( 'level' => 'error', 'action' => $revert ? 'Undo failed' : 'Failed', 'value' => $e->getMessage() ) );
			return $base + array( 'ok' => false, 'error' => $e->getMessage() );
		}
	}

	/** Tells Vinny what happened. Results it couldn't send are kept and sent with the next sync. */
	private static function send_results( array $results ): void {
		$unsent  = get_option( self::OPT_UNSENT );
		$results = array_merge( is_array( $unsent ) ? $unsent : array(), $results );
		if ( ! $results ) {
			return;
		}
		$sent = self::call( 'POST', 'report/', array( 'results' => array_slice( $results, 0, 50 ) ) );
		if ( is_wp_error( $sent ) ) {
			update_option( self::OPT_UNSENT, array_slice( $results, 0, 200 ), false );
			self::log( array( 'level' => 'error', 'type' => 'sync', 'action' => 'Couldn\'t report to Vinny', 'value' => $sent->get_error_message() . ' Vinny will be told on the next check.' ) );
			return;
		}
		$rest = array_slice( $results, 50 );
		if ( $rest ) {
			update_option( self::OPT_UNSENT, $rest, false );
		} else {
			delete_option( self::OPT_UNSENT );
		}
	}

	/** Changes waiting for approval here, by id. */
	private static function queue(): array {
		$q = get_option( self::OPT_QUEUE );
		return is_array( $q ) ? $q : array();
	}

	/** Settings: approval here before applying (off), notices across wp-admin (on). */
	public static function config(): array {
		$c = get_option( self::OPT_CONFIG );
		$c = is_array( $c ) ? $c : array();
		return array(
			'approval' => ! empty( $c['approval'] ),
			'notices'  => ! array_key_exists( 'notices', $c ) || ! empty( $c['notices'] ),
		);
	}

	/* ── Dry run ─────────────────────────────────────────────────────── */

	/** What a change would do, without doing it: each write it would make, or why it can't apply. */
	public static function dry_run( array $c ): array {
		self::$dry = array();
		try {
			if ( 'revert' === ( $c['action'] ?? '' ) ) {
				self::revert( $c );
			} else {
				self::apply( $c );
			}
			$steps = self::$dry;
			return array(
				'ok'    => (bool) $steps,
				'steps' => $steps,
				'error' => $steps ? '' : 'Nothing would change.',
			);
		} catch ( Exception $e ) {
			return array(
				'ok'    => false,
				'steps' => array(),
				'error' => $e->getMessage(),
			);
		} finally {
			self::$dry = null;
		}
	}

	/** A field's name for people: "Yoast SEO title", "Image alt text (Media Library)". */
	private static function field_label( string $key ): string {
		$names = array( 'yoast' => 'Yoast SEO', 'rankmath' => 'Rank Math', 'seopress' => 'SEOPress', '' => 'Vinny Connect' );
		$what  = array( 'title', 'meta description', 'social share title', 'social share description' );
		foreach ( self::META_KEYS as $plugin => $keys ) {
			$i = array_search( $key, $keys, true );
			if ( false !== $i ) {
				return $names[ $plugin ] . ' ' . $what[ $i ];
			}
		}
		$other = array(
			'_wp_attachment_image_alt' => 'Image alt text (Media Library)',
			self::OPT_HOME             => 'Blog home page (Vinny Connect)',
			self::OPT_SCHEMA           => 'Structured data on the home page',
			self::OPT_LABELS           => 'Label for an icon-only menu link',
			self::META_FAQ             => 'FAQ on this page (Vinny Connect)',
			self::OPT_FAQ              => 'FAQ on the blog home page (Vinny Connect)',
			self::OPT_LLMS             => 'File for AI assistants (Vinny Connect)',
			self::OPT_AGILITY          => 'Agility A/B testing script on every page',
		);
		return $other[ $key ] ?? $key;
	}

	private static function where_post( int $post ): string {
		$title = get_the_title( $post );
		return sprintf( '"%s" (%s %d)', '' !== $title ? $title : '(no title)', (string) get_post_type( $post ), $post );
	}

	private static function clip( ?string $v ): ?string {
		return null === $v ? null : ( strlen( $v ) > 800 ? substr( $v, 0, 800 ) . '…' : $v );
	}

	private static function plan( string $what, string $where, $before, $after, int $post = 0 ): void {
		self::$dry[] = array(
			'what'   => $what,
			'where'  => $where,
			'before' => self::clip( null === $before ? null : (string) $before ),
			'after'  => self::clip( null === $after ? null : (string) $after ),
			'edit'   => $post ? admin_url( 'post.php?post=' . $post . '&action=edit' ) : '',
		);
	}

	/** Sets (null: removes) a post's meta field, or in a dry run records it. */
	private static function put_meta( int $post, string $key, ?string $value ): void {
		if ( null !== self::$dry ) {
			self::plan( self::field_label( $key ), self::where_post( $post ), metadata_exists( 'post', $post, $key ) ? (string) get_post_meta( $post, $key, true ) : null, $value, $post );
			return;
		}
		if ( null === $value ) {
			delete_post_meta( $post, $key );
		} else {
			update_post_meta( $post, $key, wp_slash( $value ) );
		}
	}

	/** Sets (null: removes) one of this plugin's options, or in a dry run records each entry that would change. */
	private static function put_option( string $name, $value, ?bool $autoload = null ): void {
		if ( null !== self::$dry ) {
			$before = get_option( $name, null );
			if ( is_array( $before ) || is_array( $value ) ) {
				$b = is_array( $before ) ? $before : array();
				$a = is_array( $value ) ? $value : array();
				foreach ( array_unique( array_merge( array_keys( $b ), array_keys( $a ) ) ) as $k ) {
					if ( ( $b[ $k ] ?? null ) !== ( $a[ $k ] ?? null ) ) {
						self::plan( self::field_label( $name ), self::OPT_LABELS === $name ? 'Menu link to ' . $k : 'Home page ' . str_replace( '_', ' ', (string) $k ), $b[ $k ] ?? null, $a[ $k ] ?? null );
					}
				}
				return;
			}
			self::plan( self::field_label( $name ), 'Whole site', is_string( $before ) ? $before : null, $value );
			return;
		}
		if ( null === $value ) {
			delete_option( $name );
		} else {
			update_option( $name, $value, $autoload );
		}
	}

	/** The part of a page's content that changes, with a little context either side. */
	private static function content_diff( string $before, string $after ): array {
		$n   = min( strlen( $before ), strlen( $after ) );
		$pre = 0;
		while ( $pre < $n && $before[ $pre ] === $after[ $pre ] ) {
			++$pre;
		}
		$suf = 0;
		while ( $suf < $n - $pre && $before[ strlen( $before ) - 1 - $suf ] === $after[ strlen( $after ) - 1 - $suf ] ) {
			++$suf;
		}
		$from = max( 0, $pre - 60 );
		$cut  = static function ( string $s ) use ( $from, $suf ) {
			$end = min( strlen( $s ), strlen( $s ) - $suf + 60 );
			return ( $from > 0 ? '…' : '' ) . substr( $s, $from, $end - $from ) . ( $end < strlen( $s ) ? '…' : '' );
		};
		return array( $cut( $before ), $cut( $after ) );
	}

	/* ── Applying changes ───────────────────────────────────────────── */

	/** The post shown at an address: >0 a post, 0 the blog home with no page behind it. */
	private static function post_for( string $url ): int {
		$id = url_to_postid( $url );
		if ( $id ) {
			return $id;
		}
		$path = static function ( string $u ): string {
			return untrailingslashit( (string) wp_parse_url( $u, PHP_URL_PATH ) );
		};
		if ( $path( $url ) === $path( home_url( '/' ) ) ) {
			return (int) get_option( 'page_on_front' );
		}
		throw new Exception( 'This address isn\'t a WordPress post or page (it may be an archive or come from another plugin).' );
	}

	/** Meta keys for a title or description, by SEO plugin. */
	/** Meta keys for each change kind, by SEO plugin: title, description, social title, social description. */
	const META_KEYS = array(
		'yoast'    => array( '_yoast_wpseo_title', '_yoast_wpseo_metadesc', '_yoast_wpseo_opengraph-title', '_yoast_wpseo_opengraph-description' ),
		'rankmath' => array( 'rank_math_title', 'rank_math_description', 'rank_math_facebook_title', 'rank_math_facebook_description' ),
		'seopress' => array( '_seopress_titles_title', '_seopress_titles_desc', '_seopress_social_fb_title', '_seopress_social_fb_desc' ),
		''         => array( self::META_TITLE, self::META_DESC, self::META_OG_T, self::META_OG_D ),
	);
	const META_INDEX = array(
		'title'          => 0,
		'description'    => 1,
		'og_title'       => 2,
		'og_description' => 3,
	);

	private static function meta_key( string $kind ): string {
		$seo = self::seo_plugin();
		if ( 'aioseo' === $seo ) {
			throw new Exception( 'All in One SEO is active, and Vinny can\'t write its fields yet. Copy this change into the page\'s AIOSEO settings.' );
		}
		return self::META_KEYS[ $seo ][ self::META_INDEX[ $kind ] ];
	}

	private static function apply( array $c ): array {
		$kind  = (string) $c['kind'];
		$value = sanitize_text_field( (string) $c['value'] );
		if ( 'alt' === $kind ) {
			return self::apply_alt( (string) $c['page_url'], (string) $c['target'], $value );
		}
		if ( 'schema' === $kind ) {
			return self::apply_schema( (string) $c['value'] );
		}
		if ( isset( self::LLMS_FILES[ $kind ] ) ) {
			return self::apply_llms( self::LLMS_FILES[ $kind ], (string) $c['value'] );
		}
		if ( 'agility_script' === $kind ) {
			return self::apply_agility( (string) $c['value'] );
		}
		if ( 'faq' === $kind ) {
			return self::apply_faq( (string) $c['page_url'], (string) ( $c['id'] ?? '' ), (string) $c['value'] );
		}
		if ( 'heading' === $kind ) {
			$t = json_decode( (string) $c['target'], true );
			return self::apply_heading( (string) $c['page_url'], (int) ( $t['rendered'] ?? -1 ) );
		}
		if ( 'link_label' === $kind ) {
			return self::apply_link_label( (string) $c['page_url'], (string) $c['target'], $value );
		}
		if ( ! isset( self::META_INDEX[ $kind ] ) ) {
			throw new Exception( 'Unknown change. Update Vinny Connect under Plugins.' );
		}
		$post = self::post_for( (string) $c['page_url'] );
		if ( 0 === $post ) {
			if ( '' !== self::seo_plugin() ) {
				throw new Exception( 'Your home page is the blog list; set its title, description and social preview in your SEO plugin\'s settings.' );
			}
			$home = get_option( self::OPT_HOME );
			$home = is_array( $home ) ? $home : array();
			$prev = $home[ $kind ] ?? null;
			$home[ $kind ] = $value;
			self::put_option( self::OPT_HOME, $home );
			return array( 'home' => $kind, 'value' => $prev );
		}
		$key  = self::meta_key( $kind );
		$prev = metadata_exists( 'post', $post, $key ) ? (string) get_post_meta( $post, $key, true ) : null;
		self::put_meta( $post, $key, $value );
		return array( 'post' => $post, 'meta' => $key, 'value' => $prev );
	}

	/** Where a change's undo record is kept. */
	private static function undo_option( string $id ): string {
		return self::UNDO_PREFIX . md5( $id );
	}

	/**
	 * What an undo puts back. Only the record this site kept when it applied
	 * the change is trusted. Changes applied by Vinny Connect 1.6.1 and older
	 * have none: for those, plain-text fields are sanitized as a new change
	 * would be, structured data must be valid JSON-LD, and page content and
	 * files are never restored from what Vinny sends.
	 */
	private static function undo_data( array $c ): array {
		$kept = get_option( self::undo_option( (string) ( $c['id'] ?? '' ) ) );
		if ( is_array( $kept ) ) {
			return $kept;
		}
		$p = is_array( $c['previous'] ?? null ) ? $c['previous'] : array();
		if ( isset( $p['hash_after'] ) || isset( $p['content_before'] ) || isset( $p['llms'] ) ) {
			throw new Exception( 'This change was made by an older version of Vinny Connect, so this site has no copy to undo it from. Use the page\'s revisions in WordPress instead.' );
		}
		if ( isset( $p['schema'] ) ) {
			if ( null !== ( $p['value'] ?? null ) ) {
				$data = json_decode( (string) $p['value'], true );
				if ( ! is_array( $data ) || empty( $data['@type'] ) || ! is_string( $data['@type'] ) ) {
					throw new Exception( 'The structured data to put back isn\'t valid JSON-LD, so it was left as it is.' );
				}
				$p['value'] = (string) wp_json_encode( $data );
			}
			return $p;
		}
		foreach ( array( 'value', 'menu', 'attachment_alt', 'link_label' ) as $k ) {
			if ( isset( $p[ $k ] ) ) {
				$p[ $k ] = sanitize_text_field( (string) $p[ $k ] );
			}
		}
		return $p;
	}

	private static function revert( array $c ): array {
		$p = self::undo_data( $c );
		if ( isset( $p['link_label'] ) || isset( $p['hash_after'] ) ) {
			if ( isset( $p['hash_after'] ) ) {
				self::restore_content( $p );
			}
			if ( array_key_exists( 'menu', $p ) ) {
				$map = (array) get_option( self::OPT_LABELS, array() );
				if ( null === $p['menu'] ) {
					unset( $map[ (string) $p['link_label'] ] );
				} else {
					$map[ (string) $p['link_label'] ] = (string) $p['menu'];
				}
				self::put_option( self::OPT_LABELS, $map );
			}
			return array();
		}
		if ( isset( $p['home'] ) ) {
			$home = get_option( self::OPT_HOME );
			$home = is_array( $home ) ? $home : array();
			if ( null === $p['value'] ) {
				unset( $home[ $p['home'] ] );
			} else {
				$home[ $p['home'] ] = (string) $p['value'];
			}
			self::put_option( self::OPT_HOME, $home );
			return array();
		}
		if ( isset( $p['meta'], $p['post'] ) ) {
			$post = (int) $p['post'];
			$key  = (string) $p['meta'];
			if ( ! in_array( $key, array_merge( ...array_values( self::META_KEYS ) ), true ) ) {
				throw new Exception( 'Unexpected field.' );
			}
			self::put_meta( $post, $key, null === $p['value'] ? null : (string) $p['value'] );
			return array();
		}
		if ( isset( $p['faq_id'] ) ) {
			self::remove_faq( (int) ( $p['faq_post'] ?? 0 ), (string) $p['faq_id'] );
			return array();
		}
		if ( isset( $p['llms'] ) ) {
			$file = (string) $p['llms'];
			if ( ! in_array( $file, self::LLMS_FILES, true ) ) {
				throw new Exception( 'Unexpected file.' );
			}
			$fs   = self::llms_fs();
			$path = self::llms_path( $file );
			$now  = $fs->exists( $path ) ? (string) $fs->get_contents( $path ) : null;
			if ( null !== $now && ! self::owns_llms( $file, $now ) ) {
				throw new Exception( esc_html( $file ) . ' was changed after Vinny Connect wrote it, so it was left as it is.' );
			}
			self::put_llms( $file, $path, $now, null === $p['value'] ? null : (string) $p['value'] );
			return array();
		}
		if ( isset( $p['agility'] ) ) {
			$prev = null === $p['value'] ? null : (string) $p['value'];
			if ( null !== $prev && ! self::is_agility_key( $prev ) ) {
				throw new Exception( 'Unexpected Agility key.' );
			}
			self::put_option( self::OPT_AGILITY, $prev, true );
			return array();
		}
		if ( isset( $p['schema'] ) ) {
			self::put_option( self::OPT_SCHEMA, null === $p['value'] ? null : (string) $p['value'], false );
			return array();
		}
		if ( isset( $p['images'] ) ) {
			if ( ! empty( $p['attachment'] ) ) {
				$att = (int) $p['attachment'];
				self::put_meta( $att, '_wp_attachment_image_alt', null === $p['attachment_alt'] ? null : (string) $p['attachment_alt'] );
			}
			if ( ! empty( $p['post'] ) && ! empty( $p['content_tags'] ) ) {
				self::set_content_alt( (int) $p['post'], (string) $c['target'], null, sanitize_text_field( (string) $c['value'] ) );
			}
			return array();
		}
		throw new Exception( 'Nothing to undo.' );
	}

	/** An image address without its size suffix and query: photo-300x200.jpg → photo.jpg. */
	private static function base_src( string $src ): string {
		$path = (string) wp_parse_url( $src, PHP_URL_PATH );
		return (string) preg_replace( '/-\d+x\d+(?=\.[a-z0-9]+$)/i', '', $path );
	}

	private static function apply_alt( string $page, string $src, string $alt ): array {
		if ( '' === $src ) {
			throw new Exception( 'No image address.' );
		}
		$out = array( 'images' => true, 'attachment' => 0, 'attachment_alt' => null, 'post' => 0, 'content_tags' => 0 );
		$att = attachment_url_to_postid( $src );
		if ( ! $att ) {
			$att = attachment_url_to_postid( home_url( self::base_src( $src ) ) );
		}
		if ( $att ) {
			$out['attachment']     = $att;
			$out['attachment_alt'] = metadata_exists( 'post', $att, '_wp_attachment_image_alt' ) ? (string) get_post_meta( $att, '_wp_attachment_image_alt', true ) : null;
			self::put_meta( $att, '_wp_attachment_image_alt', $alt );
		}
		try {
			$post = self::post_for( $page );
		} catch ( Exception $e ) {
			$post = 0;
		}
		if ( $post > 0 ) {
			$n = self::set_content_alt( $post, $src, $alt );
			if ( $n ) {
				$out['post']         = $post;
				$out['content_tags'] = $n;
			}
		}
		if ( ! $att && ! $out['content_tags'] ) {
			throw new Exception( 'This image isn\'t in the Media Library or the page\'s content (it may come from the theme or another plugin).' );
		}
		return $out;
	}

	/**
	 * Sets (or with null, removes) alt on the <img> tags in a post's content
	 * that show this image and have no alt yet. Removing ($alt null), only
	 * tags still carrying the alt Vinny set ($was) lose it.
	 * Saved as a normal update, so WordPress keeps a revision.
	 */
	private static function set_content_alt( int $post_id, string $src, ?string $alt, string $was = '' ): int {
		if ( ! get_post( $post_id ) || ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return 0;
		}
		$want = self::base_src( $src );
		$p    = new WP_HTML_Tag_Processor( self::content_of( $post_id ) );
		$n    = 0;
		while ( $p->next_tag( 'img' ) ) {
			$s = (string) $p->get_attribute( 'src' );
			if ( '' === $s || self::base_src( $s ) !== $want ) {
				continue;
			}
			if ( null === $alt ) {
				if ( $p->get_attribute( 'alt' ) !== $was ) {
					continue;
				}
				$p->remove_attribute( 'alt' );
				++$n;
			} elseif ( null === $p->get_attribute( 'alt' ) ) {
				$p->set_attribute( 'alt', $alt );
				++$n;
			}
		}
		if ( ! $n ) {
			return 0;
		}
		self::save_content( $post_id, $p->get_updated_html() );
		return $n;
	}

	/** A post's content, or in a dry run, as earlier changes in the same run would leave it. */
	private static function content_of( int $post_id ): string {
		return null !== self::$dry && isset( self::$sim[ $post_id ] ) ? self::$sim[ $post_id ] : (string) get_post_field( 'post_content', $post_id );
	}

	/** Saves a post's content as a normal update (WordPress keeps a revision). */
	private static function save_content( int $post_id, string $content ): void {
		if ( null !== self::$dry ) {
			list( $was, $now ) = self::content_diff( self::content_of( $post_id ), $content );
			self::plan( 'Page content (WordPress keeps a revision)', self::where_post( $post_id ), $was, $now, $post_id );
			self::$sim[ $post_id ] = $content;
			return;
		}
		// No user is signed in during a sync, so kses would strip embeds and scripts the author was allowed to add.
		$kses = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		kses_remove_filters();
		$saved = wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => wp_slash( $content ),
			),
			true
		);
		if ( $kses ) {
			kses_init_filters();
		}
		if ( is_wp_error( $saved ) ) {
			throw new Exception( esc_html( $saved->get_error_message() ) );
		}
	}

	/**
	 * Replaces a post's content and returns what undo needs: the content
	 * before, and a fingerprint of the content after, so undo refuses once
	 * someone has edited the page since.
	 */
	private static function replace_content( int $post_id, string $before, string $after ): array {
		if ( strlen( $before ) > self::MAX_CONTENT ) {
			throw new Exception( 'This page is too long for Vinny to edit safely. Make the change in the editor.' );
		}
		self::save_content( $post_id, $after );
		$saved = self::content_of( $post_id );
		return array(
			'post'           => $post_id,
			'content_before' => $before,
			'hash_after'     => md5( $saved ),
		);
	}

	private static function restore_content( array $p ): void {
		$post = (int) $p['post'];
		if ( md5( self::content_of( $post ) ) !== (string) $p['hash_after'] ) {
			throw new Exception( 'The page was edited after Vinny changed it, so undo would overwrite those edits. Use the page\'s revisions in WordPress instead.' );
		}
		self::save_content( $post, (string) $p['content_before'] );
	}

	/* ── Main heading ────────────────────────────────────────────────── */

	/** A heading block's level (core/heading defaults to 2). */
	private static function block_level( array $b ): int {
		return (int) ( $b['attrs']['level'] ?? 2 );
	}

	/** Sets a heading block (or a classic h-tag) to a level, in both its attributes and its HTML. */
	private static function relevel( array $b, int $level ): array {
		$b['attrs']['level'] = $level;
		if ( 2 === $level ) {
			unset( $b['attrs']['level'] );
		}
		$swap = static function ( $html ) use ( $level ) {
			return is_string( $html ) ? preg_replace( '/<(\/?)h[1-6]\b/i', '<$1h' . $level, $html ) : $html;
		};
		$b['innerHTML']    = $swap( $b['innerHTML'] );
		$b['innerContent'] = array_map( $swap, $b['innerContent'] );
		return $b;
	}

	/**
	 * Fixes the page's main heading. $rendered is how many H1s the live page
	 * shows (Vinny counted): none → the first sub-heading in the content becomes
	 * the H1; more than one → H1s in the content become H2s, keeping the first
	 * one only when the theme adds none of its own.
	 */
	private static function apply_heading( string $page, int $rendered ): array {
		$post = self::post_for( $page );
		if ( $post <= 0 ) {
			throw new Exception( 'This page\'s headings come from your theme. Change them there.' );
		}
		$before = self::content_of( $post );
		if ( has_blocks( $before ) ) {
			$blocks = parse_blocks( $before );
			$h1     = array_keys( array_filter( $blocks, static function ( $b ) { return 'core/heading' === $b['blockName'] && 1 === self::block_level( $b ); } ) );
			if ( 0 === $rendered ) {
				foreach ( $blocks as $i => $b ) {
					if ( 'core/heading' === $b['blockName'] && self::block_level( $b ) >= 2 ) {
						$blocks[ $i ] = self::relevel( $b, 1 );
						return self::replace_content( $post, $before, serialize_blocks( $blocks ) );
					}
				}
				throw new Exception( 'The page has no heading to turn into its main heading. Add one at the top in the editor.' );
			}
			if ( ! $h1 ) {
				throw new Exception( 'The extra main headings come from your theme or a widget, not the page content. Change them there.' );
			}
			$keep = count( $h1 ) >= $rendered ? array_slice( $h1, 0, 1 ) : array();
			foreach ( $h1 as $i ) {
				if ( ! in_array( $i, $keep, true ) ) {
					$blocks[ $i ] = self::relevel( $blocks[ $i ], 2 );
				}
			}
			return self::replace_content( $post, $before, serialize_blocks( $blocks ) );
		}
		// Classic editor content.
		$count = preg_match_all( '/<h1\b/i', $before );
		if ( 0 === $rendered ) {
			if ( ! preg_match( '/<h([2-6])\b[^>]*>[\s\S]*?<\/h\1>/i', $before ) ) {
				throw new Exception( 'The page has no heading to turn into its main heading. Add one at the top in the editor.' );
			}
			$after = preg_replace( '/<h([2-6])(\b[^>]*>[\s\S]*?)<\/h\1>/i', '<h1$2</h1>', $before, 1 );
			return self::replace_content( $post, $before, (string) $after );
		}
		if ( ! $count ) {
			throw new Exception( 'The extra main headings come from your theme or a widget, not the page content. Change them there.' );
		}
		$skip  = $count >= $rendered ? 1 : 0;
		$after = preg_replace_callback(
			'/<h1(\b[^>]*>[\s\S]*?)<\/h1>/i',
			static function ( $m ) use ( &$skip ) {
				if ( $skip > 0 ) {
					--$skip;
					return $m[0];
				}
				return '<h2' . $m[1] . '</h2>';
			},
			$before
		);
		return self::replace_content( $post, $before, (string) $after );
	}

	/* ── Labels for links with no text ───────────────────────────────── */

	private static function same_href( string $a, string $b ): bool {
		$n = static function ( $u ) {
			return untrailingslashit( strtolower( preg_replace( '#^https?://(www\.)?#i', '', html_entity_decode( trim( $u ) ) ) ) );
		};
		return '' !== $n( $a ) && $n( $a ) === $n( $b );
	}

	/**
	 * Gives links to $href that have no text an accessible name: in the page
	 * content (an aria-label on the link, or a Social Icon block's label) and
	 * in icon-only menu items (nav_menu_link_attributes, from a saved map).
	 */
	private static function apply_link_label( string $page, string $href, string $label ): array {
		if ( '' === $href || '' === $label ) {
			throw new Exception( 'Missing link or label.' );
		}
		$out  = array( 'link_label' => $href );
		$post = 0;
		try {
			$post = self::post_for( $page );
		} catch ( Exception $e ) {
			$post = 0;
		}
		$changed = false;
		if ( $post > 0 ) {
			$before = self::content_of( $post );
			$after  = $before;
			if ( has_blocks( $after ) ) {
				$blocks = parse_blocks( $after );
				$walk   = static function ( array $list ) use ( &$walk, $href, $label, &$changed ) {
					foreach ( $list as $i => $b ) {
						if ( 'core/social-link' === $b['blockName'] && self::same_href( (string) ( $b['attrs']['url'] ?? '' ), $href ) && empty( $b['attrs']['label'] ) ) {
							$list[ $i ]['attrs']['label'] = $label;
							$changed                     = true;
						}
						if ( ! empty( $b['innerBlocks'] ) ) {
							$list[ $i ]['innerBlocks'] = $walk( $b['innerBlocks'] );
						}
					}
					return $list;
				};
				$blocks = $walk( $blocks );
				if ( $changed ) {
					$after = serialize_blocks( $blocks );
				}
			}
			$after = preg_replace_callback(
				'/<a\b([^>]*)>([\s\S]*?)<\/a>/i',
				static function ( $m ) use ( $href, $label, &$changed ) {
					if ( ! preg_match( '/\bhref=["\']([^"\']+)["\']/i', $m[1], $h ) || ! self::same_href( $h[1], $href ) ) {
						return $m[0];
					}
					$text = trim( wp_strip_all_tags( $m[2] ) );
					if ( '' !== $text || preg_match( '/\baria-label(ledby)?=|\btitle=/i', $m[1] ) || preg_match( '/<img\b[^>]*\balt=["\'][^"\']+/i', $m[2] ) ) {
						return $m[0];
					}
					$changed = true;
					return '<a' . $m[1] . ' aria-label="' . esc_attr( $label ) . '">' . $m[2] . '</a>';
				},
				$after
			);
			if ( $changed ) {
				$out += self::replace_content( $post, $before, (string) $after );
			}
		}
		$in_menu = false;
		foreach ( wp_get_nav_menus() as $menu ) {
			foreach ( (array) wp_get_nav_menu_items( $menu ) as $item ) {
				if ( isset( $item->url ) && self::same_href( (string) $item->url, $href ) && '' === trim( wp_strip_all_tags( (string) $item->title ) ) ) {
					$in_menu = true;
				}
			}
		}
		if ( $in_menu ) {
			$map          = (array) get_option( self::OPT_LABELS, array() );
			$out['menu']  = array_key_exists( $href, $map ) ? $map[ $href ] : null;
			$map[ $href ] = $label;
			self::put_option( self::OPT_LABELS, $map );
		}
		if ( ! $changed && ! $in_menu ) {
			throw new Exception( 'This link isn\'t in the page content or a menu (it may come from your theme or a plugin). Add the label there: aria-label="' . esc_html( $label ) . '".' );
		}
		return $out;
	}

	/** Icon-only menu links get the label Vinny saved for their address. */
	public static function menu_link_label( $atts, $item ) {
		if ( ! is_array( $atts ) || ! empty( $atts['aria-label'] ) || ! is_object( $item ) || '' !== trim( wp_strip_all_tags( (string) $item->title ) ) ) {
			return $atts;
		}
		foreach ( (array) get_option( self::OPT_LABELS, array() ) as $href => $label ) {
			if ( self::same_href( (string) ( $atts['href'] ?? '' ), (string) $href ) ) {
				$atts['aria-label'] = (string) $label;
				break;
			}
		}
		return $atts;
	}

	/**
	 * Writes an llms.txt or llms-full.txt (Markdown for AI assistants) at the
	 * site's root, where the llmstxt.org format says it lives, like robots.txt.
	 * Vinny Connect only replaces or removes a file it wrote itself (it keeps
	 * a fingerprint of each); anyone else's file is left alone with a message.
	 */
	private static function apply_llms( string $file, string $raw ): array {
		$text = str_replace( array( "\r\n", "\r", "\0" ), array( "\n", "\n", '' ), $raw );
		if ( '' === trim( $text ) || '' === wp_check_invalid_utf8( $text ) ) {
			throw new Exception( esc_html( $file ) . ' is empty or isn\'t valid UTF-8 text.' );
		}
		if ( strlen( $text ) > 5 * 1024 * 1024 ) {
			throw new Exception( esc_html( $file ) . ' is over 5 MB.' );
		}
		$fs   = self::llms_fs();
		$path = self::llms_path( $file );
		$now  = $fs->exists( $path ) ? (string) $fs->get_contents( $path ) : null;
		if ( null !== $now && ! self::owns_llms( $file, $now ) ) {
			throw new Exception( 'There is already a ' . esc_html( $file ) . ' on your site that Vinny Connect didn\'t write. Replace its contents with this text by hand (for example in your host\'s file manager), or delete it and approve this again.' );
		}
		self::put_llms( $file, $path, $now, $text );
		return array( 'llms' => $file, 'value' => $now );
	}

	/** WordPress's filesystem, when it can write directly (no FTP details needed). */
	private static function llms_fs() {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( 'direct' !== get_filesystem_method() || ! WP_Filesystem() ) {
			throw new Exception( 'WordPress can\'t write files to your site\'s folder by itself here (it would ask for FTP details). Download the file from Vinny and upload it to your site\'s root folder instead.' );
		}
		global $wp_filesystem;
		return $wp_filesystem;
	}

	/** Where a root file lives: the folder your site's home address serves. */
	private static function llms_path( string $file ): string {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		return trailingslashit( get_home_path() ) . $file;
	}

	private static function owns_llms( string $file, string $content ): bool {
		$owned = get_option( self::OPT_LLMS, array() );
		return is_array( $owned ) && isset( $owned[ $file ] ) && hash_equals( (string) $owned[ $file ], md5( $content ) );
	}

	/** Writes (null: deletes) a root file and remembers its fingerprint, or in a dry run records it. */
	private static function put_llms( string $file, string $path, ?string $before, ?string $after ): void {
		if ( null !== self::$dry ) {
			self::plan( 'File for AI assistants', home_url( '/' . $file ), $before, $after );
			return;
		}
		global $wp_filesystem;
		$owned = get_option( self::OPT_LLMS, array() );
		$owned = is_array( $owned ) ? $owned : array();
		if ( null === $after ) {
			$wp_filesystem->delete( $path );
			unset( $owned[ $file ] );
		} else {
			if ( ! $wp_filesystem->put_contents( $path, $after, FS_CHMOD_FILE ) ) {
				throw new Exception( 'WordPress couldn\'t write ' . esc_html( $file ) . ' to your site\'s folder. Download it from Vinny and upload it to your site\'s root folder instead.' );
			}
			$owned[ $file ] = md5( $after );
		}
		self::put_option( self::OPT_LLMS, $owned ? $owned : null, false );
	}

	/** An Agility site key as Vinny makes them: 16 lowercase letters and digits. */
	private static function is_agility_key( string $key ): bool {
		return 1 === preg_match( '/^[a-z0-9]{16}$/', $key );
	}

	/**
	 * Turns on the Agility A/B testing script for the whole site. Only the
	 * site's key is stored; the script's address is always Vinny's own
	 * (origin() + /x/<key>.js), so nothing else can be loaded this way.
	 */
	private static function apply_agility( string $key ): array {
		$key = trim( $key );
		if ( ! self::is_agility_key( $key ) ) {
			throw new Exception( 'That isn\'t an Agility site key.' );
		}
		$prev = get_option( self::OPT_AGILITY, null );
		self::put_option( self::OPT_AGILITY, $key, true );
		return array( 'agility' => true, 'value' => is_string( $prev ) && self::is_agility_key( $prev ) ? $prev : null );
	}

	/** The Agility script's address for a key. */
	private static function agility_src( string $key ): string {
		return self::origin() . '/x/' . $key . '.js';
	}

	/** The Agility script, first thing in <head> on the public site, so tests apply before the page shows. */
	public static function agility_script(): void {
		if ( is_admin() || is_feed() || is_robots() || is_trackback() ) {
			return;
		}
		$key = (string) get_option( self::OPT_AGILITY, '' );
		if ( ! self::is_agility_key( $key ) ) {
			return;
		}
		wp_print_script_tag( array( 'src' => esc_url( self::agility_src( $key ) ) ) );
	}

	/** Stores the site's JSON-LD (output on the front page by structured_data()). Only a JSON object with a schema.org @type is accepted. */
	private static function apply_schema( string $raw ): array {
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) || empty( $data['@type'] ) || ! is_string( $data['@type'] ) ) {
			throw new Exception( 'That structured data isn\'t valid JSON-LD.' );
		}
		$data['@context'] = 'https://schema.org';
		$prev = get_option( self::OPT_SCHEMA, null );
		self::put_option( self::OPT_SCHEMA, (string) wp_json_encode( $data ), false );
		return array( 'schema' => true, 'value' => is_string( $prev ) ? $prev : null );
	}

	/** A page's FAQ entries from Vinny: [{ id, q, a }]. Post 0 is the blog home page. */
	private static function faq_entries( int $post ): array {
		$raw  = 0 === $post ? get_option( self::OPT_FAQ, '' ) : get_post_meta( $post, self::META_FAQ, true );
		$list = json_decode( is_string( $raw ) ? $raw : '', true );
		return is_array( $list ) ? array_values( array_filter( $list, static function ( $e ) {
			return is_array( $e ) && ! empty( $e['id'] ) && ! empty( $e['q'] ) && ! empty( $e['a'] );
		} ) ) : array();
	}

	private static function put_faq( int $post, array $list ): void {
		$value = $list ? (string) wp_json_encode( array_values( $list ) ) : null;
		if ( 0 === $post ) {
			self::put_option( self::OPT_FAQ, $value, false );
		} else {
			self::put_meta( $post, self::META_FAQ, $value );
		}
	}

	/**
	 * Adds one question and answer to a page's FAQ (shown after its content,
	 * with FAQPage structured data). Keyed by the change, so undoing it removes
	 * just this entry. Plain text only.
	 */
	private static function apply_faq( string $page, string $id, string $raw ): array {
		$data = json_decode( $raw, true );
		$q    = is_array( $data ) ? trim( sanitize_text_field( (string) ( $data['q'] ?? '' ) ) ) : '';
		$a    = is_array( $data ) ? trim( sanitize_textarea_field( (string) ( $data['a'] ?? '' ) ) ) : '';
		if ( '' === $id || '' === $q || '' === $a ) {
			throw new Exception( 'That FAQ entry needs a question and an answer.' );
		}
		$post = self::post_for( $page );
		$list = array_values( array_filter( self::faq_entries( $post ), static function ( $e ) use ( $id ) {
			return (string) $e['id'] !== $id;
		} ) );
		$list[] = array( 'id' => $id, 'q' => mb_substr( $q, 0, 300 ), 'a' => mb_substr( $a, 0, 2000 ) );
		self::put_faq( $post, $list );
		return array( 'faq_post' => $post, 'faq_id' => $id );
	}

	private static function remove_faq( int $post, string $id ): void {
		self::put_faq( $post, array_values( array_filter( self::faq_entries( $post ), static function ( $e ) use ( $id ) {
			return (string) $e['id'] !== $id;
		} ) ) );
	}

	/** The FAQ entries for the page being shown, or none. */
	private static function current_faq(): array {
		if ( is_singular() ) {
			return self::faq_entries( (int) get_queried_object_id() );
		}
		if ( is_front_page() && is_home() ) {
			return self::faq_entries( 0 );
		}
		return array();
	}

	/** FAQPage JSON-LD for the page's FAQ entries. */
	public static function faq_structured_data(): void {
		$list = self::current_faq();
		if ( ! $list ) {
			return;
		}
		$data = array(
			'@context'   => 'https://schema.org',
			'@type'      => 'FAQPage',
			'mainEntity' => array_map( static function ( $e ) {
				return array( '@type' => 'Question', 'name' => $e['q'], 'acceptedAnswer' => array( '@type' => 'Answer', 'text' => $e['a'] ) );
			}, $list ),
		);
		echo '<script type="application/ld+json">' . wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP ) . '</script>' . "\n";
	}

	/** The page's FAQ entries after its content, so visitors and AI engines read the same answers the structured data gives. */
	public static function faq_section( $content ) {
		if ( ! is_singular() || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		$list = self::faq_entries( (int) get_the_ID() );
		if ( ! $list ) {
			return $content;
		}
		$html = '<section class="vinny-faq" aria-labelledby="vinny-faq-heading"><h2 id="vinny-faq-heading">' . esc_html__( 'Frequently asked questions', 'vinny-connect' ) . '</h2>';
		foreach ( $list as $e ) {
			$html .= '<h3>' . esc_html( $e['q'] ) . '</h3>' . wpautop( esc_html( $e['a'] ) );
		}
		return $content . $html . '</section>';
	}

	/* ── Output of this plugin's own fields (no SEO plugin) ─────────── */

	private static function own_value( string $kind ): string {
		if ( '' !== self::seo_plugin() ) {
			return '';
		}
		if ( is_front_page() && is_home() ) {
			$home = get_option( self::OPT_HOME );
			return is_array( $home ) ? (string) ( $home[ $kind ] ?? '' ) : '';
		}
		if ( is_singular() && isset( self::META_INDEX[ $kind ] ) ) {
			return (string) get_post_meta( (int) get_queried_object_id(), self::META_KEYS[''][ self::META_INDEX[ $kind ] ], true );
		}
		return '';
	}

	public static function document_title( $title ) {
		$own = self::own_value( 'title' );
		return '' !== $own ? $own : $title;
	}

	/** og: and twitter: tags from this plugin's social fields, when no SEO plugin writes them. */
	public static function social_tags(): void {
		if ( '' !== self::seo_plugin() ) {
			return;
		}
		$title = self::own_value( 'og_title' );
		$desc  = self::own_value( 'og_description' );
		if ( '' === $title && '' === $desc ) {
			return;
		}
		$id    = is_singular() ? (int) get_queried_object_id() : 0;
		$url   = $id ? get_permalink( $id ) : home_url( '/' );
		$image = $id && has_post_thumbnail( $id ) ? get_the_post_thumbnail_url( $id, 'large' ) : get_site_icon_url( 512 );
		$tags  = array(
			'og:title'       => '' !== $title ? $title : wp_get_document_title(),
			'og:description' => '' !== $desc ? $desc : self::own_value( 'description' ),
			'og:type'        => is_singular( 'post' ) ? 'article' : 'website',
			'og:url'         => $url,
			'og:site_name'   => get_bloginfo( 'name' ),
			'og:image'       => $image ? $image : '',
		);
		foreach ( $tags as $property => $content ) {
			if ( '' !== (string) $content ) {
				echo '<meta property="' . esc_attr( $property ) . '" content="' . esc_attr( (string) $content ) . '" />' . "\n";
			}
		}
		echo '<meta name="twitter:card" content="' . esc_attr( $image ? 'summary_large_image' : 'summary' ) . '" />' . "\n";
	}

	/** The site's JSON-LD on the front page. Re-encoded so nothing in it can close the script tag. */
	public static function structured_data(): void {
		if ( ! is_front_page() ) {
			return;
		}
		$data = json_decode( (string) get_option( self::OPT_SCHEMA, '' ), true );
		if ( ! is_array( $data ) || empty( $data['@type'] ) ) {
			return;
		}
		echo '<script type="application/ld+json">' . wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP ) . '</script>' . "\n";
	}

	public static function meta_description(): void {
		$own = self::own_value( 'description' );
		if ( '' !== $own ) {
			echo '<meta name="description" content="' . esc_attr( $own ) . '" />' . "\n";
		}
	}

	/* ── Settings → Vinny Connect ───────────────────────────────────── */

	public static function menu(): void {
		add_options_page( 'Vinny Connect', 'Vinny Connect', 'manage_options', 'vinny-connect', array( __CLASS__, 'page' ) );
	}

	public static function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=vinny-connect' ) ) . '">Settings</a>' );
		return $links;
	}

	public static function handle_form(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'vinny_connect' );
		$do  = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$id  = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		$msg = '';
		$by  = wp_get_current_user()->display_name;
		if ( 'connect' === $do ) {
			$key = isset( $_POST['key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['key'] ) ) ) : '';
			if ( ! preg_match( '/^vnc_[A-Za-z0-9_-]{20,80}$/', $key ) ) {
				$msg = 'error:That doesn\'t look like a Vinny connect key. It starts with vnc_.';
			} else {
				$ok  = self::connect( $key );
				$msg = is_wp_error( $ok ) ? 'error:' . $ok->get_error_message() : 'ok:Connected. Changes you approve in Vinny now reach this site within a few minutes.';
				self::log( is_wp_error( $ok ) ? array( 'level' => 'error', 'type' => 'connect', 'action' => 'Couldn\'t connect', 'value' => $ok->get_error_message(), 'by' => $by ) : array( 'type' => 'connect', 'action' => 'Connected', 'by' => $by ) );
				if ( is_wp_error( $ok ) ) {
					delete_option( self::OPT_KEY );
				}
			}
		} elseif ( 'sync' === $do ) {
			$n   = self::sync();
			$s   = self::state();
			$msg = ! empty( $s['error'] ) ? 'error:' . $s['error'] : 'ok:' . sprintf( '%d change(s) handled.', $n );
		} elseif ( 'disconnect' === $do ) {
			delete_option( self::OPT_KEY );
			delete_option( self::OPT_SECRET );
			delete_option( self::OPT_STATE );
			self::log( array( 'type' => 'connect', 'action' => 'Disconnected', 'by' => $by ) );
			$msg = 'ok:Disconnected. Changes already applied stay as they are.';
		} elseif ( 'settings' === $do ) {
			$was = self::config();
			update_option(
				self::OPT_CONFIG,
				array(
					'approval' => ! empty( $_POST['approval'] ),
					'notices'  => ! empty( $_POST['notices'] ),
				),
				false
			);
			$now = self::config();
			if ( $was['approval'] !== $now['approval'] ) {
				self::log( array( 'type' => 'approval', 'action' => $now['approval'] ? 'Approval here turned on' : 'Approval here turned off', 'by' => $by ) );
			}
			$msg = 'ok:Settings saved.' . ( $was['approval'] && ! $now['approval'] && self::queue() ? ' Changes already waiting below still need your approval.' : '' );
		} elseif ( in_array( $do, array( 'approve', 'decline', 'approve_all' ), true ) ) {
			$queue   = self::queue();
			$ids     = 'approve_all' === $do ? array_keys( $queue ) : array( $id );
			$results = array();
			$failed  = 0;
			foreach ( $ids as $one ) {
				if ( ! isset( $queue[ $one ] ) ) {
					continue;
				}
				$c      = (array) $queue[ $one ]['change'];
				$revert = 'revert' === ( $c['action'] ?? '' );
				if ( 'decline' === $do ) {
					$results[] = array( 'id' => (string) $one, 'action' => $revert ? 'revert' : 'apply', 'ok' => false, 'declined' => true, 'error' => sprintf( 'Declined in WordPress by %s.', $by ) );
					self::log( array( 'type' => 'approval', 'kind' => (string) $c['kind'], 'page' => (string) $c['page_url'], 'action' => $revert ? 'Undo declined' : 'Declined', 'by' => $by ) );
				} else {
					$r         = self::run_change( $c, $by );
					$results[] = $r;
					$failed   += $r['ok'] ? 0 : 1;
				}
				unset( $queue[ $one ] );
			}
			update_option( self::OPT_QUEUE, $queue, false );
			self::send_results( $results );
			$n   = count( $results );
			$msg = 'decline' === $do ? 'ok:Declined. Vinny shows it as declined.' : ( $failed ? 'error:' . sprintf( '%d of %d couldn\'t be applied; the log below says why.', $failed, $n ) : 'ok:' . sprintf( '%d change(s) applied.', $n ) );
		} elseif ( 'clear_log' === $do ) {
			delete_option( self::OPT_LOG );
			$msg = 'ok:Log cleared.';
		}
		set_transient( 'vinny_connect_notice_' . get_current_user_id(), $msg, 60 );
		wp_safe_redirect( admin_url( 'options-general.php?page=vinny-connect' ) );
		exit;
	}

	/** The log as a CSV file. */
	public static function download_log(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'vinny_connect_log' );
		$log = get_option( self::OPT_LOG );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=vinny-connect-log-' . gmdate( 'Y-m-d' ) . '.csv' );
		$out = fopen( 'php://output', 'w' );
		fputcsv( $out, array( 'When (UTC)', 'Level', 'Type', 'What', 'Page', 'Result', 'Details', 'By' ) );
		foreach ( is_array( $log ) ? $log : array() as $e ) {
			$row = array( gmdate( 'Y-m-d H:i:s', (int) $e['at'] ), $e['level'] ?? 'info', $e['type'] ?? '', self::kind_label( (string) ( $e['kind'] ?? '' ) ), $e['page'] ?? '', $e['action'] ?? '', $e['value'] ?? '', $e['by'] ?? '' );
			// Spreadsheets run cells that start with = + - @ as formulas.
			fputcsv( $out, array_map( static function ( $v ) { $v = (string) $v; return preg_match( '/^[=+\-@]/', $v ) ? "'" . $v : $v; }, $row ) );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/** Hides the "Vinny Connect applied…" notice until the next sync. */
	public static function mark_seen(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'vinny_connect_seen' );
		update_user_meta( get_current_user_id(), self::SEEN_META, time() );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	private static function kind_label( string $kind ): string {
		$kinds = array(
			'title'          => 'Page title',
			'description'    => 'Meta description',
			'alt'            => 'Image alt text',
			'og_title'       => 'Social share title',
			'og_description' => 'Social share description',
			'schema'         => 'Structured data',
			'heading'        => 'Main heading',
			'link_label'     => 'Link label',
			'faq'            => 'FAQ entry',
			'agility_script' => 'Agility A/B testing script',
		);
		return $kinds[ $kind ] ?? $kind;
	}

	private static function page_link( string $url ): string {
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		return '' === $url ? '' : '<a href="' . esc_url( $url ) . '">' . esc_html( ( '' !== $path ? $path : '/' ) . ( '' !== $query ? '?' . $query : '' ) ) . '</a>';
	}

	/** Progress across wp-admin: the last sync, changes waiting for approval, a broken connection. */
	public static function admin_notices(): void {
		if ( ! current_user_can( 'manage_options' ) || ! self::config()['notices'] || '' === self::key() ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && 'settings_page_vinny-connect' === $screen->id ) {
			return;
		}
		$page  = admin_url( 'options-general.php?page=vinny-connect' );
		$state = self::state();
		$queue = count( self::queue() );
		if ( $queue ) {
			/* translators: %d: number of changes waiting. */
			echo '<div class="notice notice-warning"><p><strong>Vinny Connect:</strong> ' . esc_html( sprintf( _n( '%d change from Vinny is waiting for your approval.', '%d changes from Vinny are waiting for your approval.', $queue, 'vinny-connect' ), $queue ) ) . ' <a href="' . esc_url( $page . '#approval' ) . '">Review them</a></p></div>';
		}
		if ( ! empty( $state['error'] ) ) {
			echo '<div class="notice notice-error"><p><strong>Vinny Connect can\'t reach Vinny:</strong> ' . esc_html( (string) $state['error'] ) . ' <a href="' . esc_url( $page ) . '">Open Vinny Connect</a></p></div>';
		}
		$last = isset( $state['last'] ) && is_array( $state['last'] ) ? $state['last'] : null;
		if ( $last && (int) $last['at'] > (int) get_user_meta( get_current_user_id(), self::SEEN_META, true ) && ( $last['applied'] || $last['undone'] || $last['failed'] ) ) {
			$parts = array();
			if ( $last['applied'] ) {
				/* translators: %d: number of changes. */
				$parts[] = sprintf( _n( 'applied %d change', 'applied %d changes', $last['applied'], 'vinny-connect' ), $last['applied'] );
			}
			if ( $last['undone'] ) {
				/* translators: %d: number of changes. */
				$parts[] = sprintf( _n( 'undid %d change', 'undid %d changes', $last['undone'], 'vinny-connect' ), $last['undone'] );
			}
			if ( $last['failed'] ) {
				/* translators: %d: number of changes. */
				$parts[] = sprintf( _n( '%d failed', '%d failed', $last['failed'], 'vinny-connect' ), $last['failed'] );
			}
			$seen = wp_nonce_url( admin_url( 'admin-post.php?action=vinny_connect_seen' ), 'vinny_connect_seen' );
			echo '<div class="notice notice-' . ( $last['failed'] ? 'warning' : 'success' ) . '"><p><strong>Vinny Connect</strong> ' . esc_html( implode( ', ', $parts ) ) . ' ' . esc_html( human_time_diff( (int) $last['at'] ) ) . ' ago. <a href="' . esc_url( $page . '#log' ) . '">See the log</a> · <a href="' . esc_url( $seen ) . '">Dismiss</a></p></div>';
		}
	}

	/** Tools → Site Health: whether the connection to Vinny works and syncs run. */
	public static function site_health( array $tests ): array {
		if ( '' === self::key() ) {
			return $tests;
		}
		$tests['direct']['vinny_connect'] = array(
			'label' => 'Vinny Connect',
			'test'  => static function () {
				$s       = self::state();
				$checked = (int) ( $s['checked'] ?? 0 );
				$out     = array(
					'label'       => 'Vinny Connect is connected and checking for changes',
					'status'      => 'good',
					'badge'       => array( 'label' => 'Vinny Connect', 'color' => 'blue' ),
					'description' => '<p>' . esc_html( $checked ? sprintf( 'Last checked with Vinny %s ago.', human_time_diff( $checked ) ) : 'Not checked yet.' ) . '</p>',
					'actions'     => '<p><a href="' . esc_url( admin_url( 'options-general.php?page=vinny-connect' ) ) . '">Open Vinny Connect</a></p>',
					'test'        => 'vinny_connect',
				);
				if ( ! empty( $s['error'] ) ) {
					$out['status']      = 'critical';
					$out['label']       = 'Vinny Connect can\'t reach Vinny';
					$out['description'] = '<p>' . esc_html( (string) $s['error'] ) . '</p>';
				} elseif ( ! $checked || time() - $checked > 2 * HOUR_IN_SECONDS ) {
					$out['status']      = 'recommended';
					$out['label']       = 'Vinny Connect hasn\'t checked for changes lately';
					$out['description'] = '<p>It checks every 5 minutes using WP-Cron, which only runs when someone visits the site. Vinny also asks it to check right after you approve changes, so this is fine unless approved changes stay waiting.</p>';
				}
				return $out;
			},
		);
		return $tests;
	}

	public static function page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$notice = (string) get_transient( 'vinny_connect_notice_' . get_current_user_id() );
		delete_transient( 'vinny_connect_notice_' . get_current_user_id() );
		update_user_meta( get_current_user_id(), self::SEEN_META, time() );
		$state     = self::state();
		$config    = self::config();
		$connected = '' !== self::key() && ! empty( $state['connected'] );
		$log       = get_option( self::OPT_LOG );
		$log       = is_array( $log ) ? $log : array();
		$queue     = self::queue();
		$seo       = array(
			'yoast'    => 'Yoast SEO',
			'rankmath' => 'Rank Math',
			'seopress' => 'SEOPress',
			'aioseo'   => 'All in One SEO (titles and descriptions can\'t be written yet)',
			''         => 'none (Vinny Connect outputs titles and descriptions itself)',
		);
		$form = static function ( string $do, string $label, string $class = 'button', string $id = '' ): void {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:8px">';
			wp_nonce_field( 'vinny_connect' );
			echo '<input type="hidden" name="action" value="vinny_connect" /><input type="hidden" name="do" value="' . esc_attr( $do ) . '" />';
			if ( '' !== $id ) {
				echo '<input type="hidden" name="id" value="' . esc_attr( $id ) . '" />';
			}
			submit_button( $label, $class, 'submit', false );
			echo '</form>';
		};
		$value = static function ( $v ): string {
			return null === $v || '' === $v ? '<em>empty</em>' : '<code style="white-space:pre-wrap;word-break:break-word">' . esc_html( (string) $v ) . '</code>';
		};
		echo '<div class="wrap"><h1>Vinny Connect</h1>';
		if ( $notice ) {
			list( $type, $text ) = array_pad( explode( ':', $notice, 2 ), 2, '' );
			echo '<div class="notice notice-' . ( 'ok' === $type ? 'success' : 'error' ) . '"><p>' . esc_html( $text ) . '</p></div>';
		}
		echo '<p style="max-width:48rem">Vinny scans your site and its agent writes fixes for page titles, meta descriptions, image alt text, social share previews, main headings, link labels and structured data. You review and approve them in Vinny; this plugin saves the approved ones here, and each can be undone from Vinny. It doesn\'t scan anything itself, and nothing changes until you approve it.</p>';

		if ( $connected ) {
			$next = wp_next_scheduled( self::CRON );
			$last = isset( $state['last'] ) && is_array( $state['last'] ) ? $state['last'] : null;
			echo '<h2>Status</h2><table class="form-table" role="presentation"><tbody>';
			echo '<tr><th scope="row">Connection</th><td><strong>Connected</strong>' . ( ! empty( $state['site'] ) ? ' to ' . esc_html( (string) $state['site'] ) . ' in Vinny' : '' ) . ( ! empty( $state['error'] ) ? '<div class="notice notice-error inline"><p>' . esc_html( (string) $state['error'] ) . '</p></div>' : '' ) . '</td></tr>';
			echo '<tr><th scope="row">Checks for changes</th><td>' . esc_html( ! empty( $state['checked'] ) ? 'Last ' . human_time_diff( (int) $state['checked'] ) . ' ago' : 'Not yet' ) . esc_html( $next ? ', next in ' . human_time_diff( $next ) : '' ) . '. Vinny also asks right after you approve something.</td></tr>';
			if ( $last ) {
				echo '<tr><th scope="row">Last changes</th><td>' . esc_html( sprintf( '%d applied, %d undone, %d failed, %d waiting for approval, %s ago', $last['applied'], $last['undone'], $last['failed'], $last['held'], human_time_diff( (int) $last['at'] ) ) ) . '</td></tr>';
			}
			if ( get_option( self::OPT_UNSENT ) ) {
				echo '<tr><th scope="row">Waiting to report</th><td>' . esc_html( sprintf( '%d result(s) couldn\'t be sent to Vinny yet and will be sent with the next check.', count( (array) get_option( self::OPT_UNSENT ) ) ) ) . '</td></tr>';
			}
			$agility = (string) get_option( self::OPT_AGILITY, '' );
			echo '<tr><th scope="row">Agility A/B testing</th><td>' . esc_html( self::is_agility_key( $agility ) ? 'On: the script is added to every page. Turn it off from your site\'s Agility page in Vinny.' : 'Off. Add it from your site\'s Agility page in Vinny.' ) . '</td></tr>';
			echo '<tr><th scope="row">SEO plugin</th><td>' . esc_html( $seo[ self::seo_plugin() ] ) . '</td></tr>';
			echo '<tr><th scope="row">Version</th><td>' . esc_html( self::VERSION ) . '</td></tr>';
			echo '</tbody></table>';
			$form( 'sync', 'Check for approved changes now', 'button button-primary' );
			$form( 'disconnect', 'Disconnect' );

			echo '<h2>Settings</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'vinny_connect' );
			echo '<input type="hidden" name="action" value="vinny_connect" /><input type="hidden" name="do" value="settings" />';
			echo '<fieldset><label><input type="checkbox" name="approval" value="1"' . checked( $config['approval'], true, false ) . ' /> Ask for approval here too before anything changes</label>';
			echo '<p class="description" style="max-width:48rem">Changes approved in Vinny then wait on this screen with a dry run of exactly what each one will change, until an administrator approves or declines it here. Undos wait too.</p>';
			echo '<p><label><input type="checkbox" name="notices" value="1"' . checked( $config['notices'], true, false ) . ' /> Show Vinny Connect notices across wp-admin</label></p></fieldset>';
			submit_button( 'Save settings', 'secondary' );
			echo '</form>';
		} else {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'vinny_connect' );
			echo '<input type="hidden" name="action" value="vinny_connect" /><input type="hidden" name="do" value="connect" />';
			echo '<p><label for="vinny-key"><strong>Connect key</strong></label><br /><input id="vinny-key" name="key" type="password" class="regular-text" autocomplete="off" placeholder="vnc_..." required /></p>';
			echo '<p class="description">In Vinny, open this site, then Vinny agent → How fixes reach your site → WordPress → Make a connect key. It isn\'t a license key; it only links this site to your Vinny account.</p>';
			submit_button( 'Connect' );
			echo '</form>';
		}

		if ( $queue ) {
			echo '<h2 id="approval">Waiting for your approval (' . count( $queue ) . ')</h2>';
			echo '<p style="max-width:48rem">A dry run of each change against this site right now, in the order they\'d run (each one sees the page as the ones above it would leave it). Nothing has been changed yet.</p>';
			self::$sim = array();
			foreach ( $queue as $qid => $q ) {
				$c      = (array) $q['change'];
				$revert = 'revert' === ( $c['action'] ?? '' );
				$plan   = self::dry_run( $c );
				echo '<div class="card" style="max-width:64rem;margin-bottom:12px"><h3 style="margin-top:0">' . esc_html( ( $revert ? 'Undo: ' : '' ) . self::kind_label( (string) $c['kind'] ) ) . ' · ' . wp_kses_post( self::page_link( (string) $c['page_url'] ) ) . '</h3>';
				if ( $plan['ok'] ) {
					echo '<table class="widefat striped"><thead><tr><th>Field</th><th>Where</th><th>Now</th><th>After</th></tr></thead><tbody>';
					foreach ( $plan['steps'] as $st ) {
						echo '<tr><td>' . esc_html( $st['what'] ) . '</td><td>' . ( $st['edit'] ? '<a href="' . esc_url( $st['edit'] ) . '">' . esc_html( $st['where'] ) . '</a>' : esc_html( $st['where'] ) ) . '</td><td>' . wp_kses_post( $value( $st['before'] ) ) . '</td><td>' . wp_kses_post( $value( $st['after'] ) ) . '</td></tr>';
					}
					echo '</tbody></table>';
				} else {
					echo '<div class="notice notice-warning inline"><p>Won\'t apply as things stand: ' . esc_html( $plan['error'] ) . '</p></div>';
				}
				echo '<p>';
				$form( 'approve', $revert ? 'Approve undo' : 'Approve', 'button button-primary', (string) $qid );
				$form( 'decline', 'Decline', 'button', (string) $qid );
				echo '</p></div>';
			}
			if ( count( $queue ) > 1 ) {
				$form( 'approve_all', sprintf( 'Approve all %d', count( $queue ) ), 'button button-primary' );
			}
		}

		$errors = array_filter( $log, static function ( $e ) { return 'error' === ( $e['level'] ?? '' ); } );
		$tab    = isset( $_GET['log'] ) && 'errors' === $_GET['log'] ? 'errors' : 'all'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$rows   = 'errors' === $tab ? $errors : $log;
		echo '<h2 id="log">Log</h2>';
		echo '<p><a href="' . esc_url( admin_url( 'options-general.php?page=vinny-connect#log' ) ) . '"' . ( 'all' === $tab ? ' style="font-weight:600"' : '' ) . '>Everything (' . count( $log ) . ')</a> · <a href="' . esc_url( admin_url( 'options-general.php?page=vinny-connect&log=errors#log' ) ) . '"' . ( 'errors' === $tab ? ' style="font-weight:600"' : '' ) . '>Errors (' . count( $errors ) . ')</a>';
		if ( $log ) {
			echo ' · <a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=vinny_connect_log' ), 'vinny_connect_log' ) ) . '">Download CSV</a>';
		}
		echo '</p>';
		if ( $rows ) {
			echo '<table class="widefat striped" style="max-width:72rem"><thead><tr><th>When</th><th>What</th><th>Page</th><th>Result</th><th>By</th></tr></thead><tbody>';
			foreach ( $rows as $e ) {
				$err = 'error' === ( $e['level'] ?? '' );
				echo '<tr><td>' . esc_html( human_time_diff( (int) $e['at'] ) . ' ago' ) . '</td><td>' . esc_html( '' !== (string) ( $e['kind'] ?? '' ) ? self::kind_label( (string) $e['kind'] ) : ucfirst( (string) ( $e['type'] ?? '' ) ) ) . '</td><td>' . wp_kses_post( self::page_link( (string) ( $e['page'] ?? '' ) ) ) . '</td><td' . ( $err ? ' style="color:#b32d2e"' : '' ) . '><strong>' . esc_html( (string) $e['action'] ) . '</strong> ' . esc_html( (string) ( $e['value'] ?? '' ) ) . '</td><td>' . esc_html( '' !== (string) ( $e['by'] ?? '' ) ? (string) $e['by'] : 'Vinny' ) . '</td></tr>';
			}
			echo '</tbody></table><p class="description">Undo any applied change from Vinny. The log keeps the last ' . (int) self::LOG_MAX . ' entries.</p>';
			$form( 'clear_log', 'Clear log', 'button-link-delete' );
		} else {
			echo '<p>' . ( 'errors' === $tab ? 'No errors.' : 'Nothing yet.' ) . '</p>';
		}
		echo '</div>';
	}
}

Vinny_Connect::boot();
