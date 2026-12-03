<?php
/**
 * Automatic updates from GitHub (YMLK Technologies).
 *
 * WordPress checks for plugin updates about twice a day. This reads update.json (version + download
 * link) from the plugin's GitHub repository. When a newer version is there, it shows on the Plugins
 * page like any other update, and WordPress's "Enable auto-updates" works too.
 *
 * Private repositories: define YMLK_POG_GITHUB_TOKEN in wp-config.php with a read-only GitHub token.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class YMLK_POG_GH_Updater {

	const REPO  = 'kofiboy360/ymlk-paystack-order-guard';
	const SLUG  = 'ymlk-paystack-order-guard';
	const NAME  = 'YMLK Paystack Order Guard';
	const CACHE = 'ymlk-paystack-order-guard_gh_update';

	private static $file;
	private static $version;

	public static function init( $file, $version ) {
		if ( self::$file ) {
			return;
		}
		self::$file    = $file;
		self::$version = $version;
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'check' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'details' ), 10, 3 );
		add_filter( 'http_request_args', array( __CLASS__, 'auth' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'clear' ), 10, 0 );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
		add_action( 'admin_init', array( __CLASS__, 'manual_check' ) );
	}

	private static function token() {
		return defined( 'YMLK_POG_GITHUB_TOKEN' ) ? (string) constant( 'YMLK_POG_GITHUB_TOKEN' ) : '';
	}

	private static function is_private() {
		return false;
	}

	/** URL of a file in the repository (raw for public repos, API for private ones). */
	private static function file_url( $path ) {
		if ( self::is_private() ) {
			return 'https://api.github.com/repos/' . self::REPO . '/contents/' . $path . '?ref=main';
		}
		return 'https://raw.githubusercontent.com/' . self::REPO . '/main/' . $path;
	}

	/** Adds the token to requests for this private repository only. */
	public static function auth( $args, $url ) {
		if ( self::is_private() && self::token() && 0 === strpos( $url, 'https://api.github.com/repos/' . self::REPO . '/' ) ) {
			$args['headers']                  = isset( $args['headers'] ) ? (array) $args['headers'] : array();
			$args['headers']['Authorization'] = 'Bearer ' . self::token();
			$args['headers']['Accept']        = 'application/vnd.github.raw';
		}
		return $args;
	}

	private static function basename() {
		return plugin_basename( self::$file );
	}

	/** Reads update.json (cached for 6 hours so it never slows the admin down). */
	public static function info( $force = false ) {
		if ( self::is_private() && ! self::token() ) {
			return null;
		}
		$info = $force ? false : get_site_transient( self::CACHE );
		if ( false !== $info ) {
			return $info ? $info : null;
		}
		$res  = wp_remote_get( self::file_url( 'update.json' ), array( 'timeout' => 8 ) );
		$data = null;
		if ( ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) ) {
			$json = json_decode( wp_remote_retrieve_body( $res ), true );
			if ( is_array( $json ) && ! empty( $json['version'] ) && ! empty( $json['package'] ) ) {
				$json['download_url'] = self::file_url( ltrim( $json['package'], '/' ) );
				$data                 = $json;
			}
		}
		set_site_transient( self::CACHE, $data ? $data : 0, $data ? 6 * HOUR_IN_SECONDS : HOUR_IN_SECONDS );
		return $data;
	}

	public static function check( $transient ) {
		if ( ! is_object( $transient ) ) {
			$transient = new stdClass();
		}
		$info = self::info();
		if ( ! $info ) {
			return $transient;
		}
		$item = (object) array(
			'id'           => self::REPO,
			'slug'         => self::SLUG,
			'plugin'       => self::basename(),
			'new_version'  => $info['version'],
			'url'          => 'https://ymlktechnologies.com',
			'package'      => $info['download_url'],
			'requires'     => $info['requires'] ?? '',
			'tested'       => $info['tested'] ?? '',
			'requires_php' => $info['requires_php'] ?? '',
			'icons'        => array(),
		);
		if ( version_compare( $info['version'], self::$version, '>' ) ) {
			$transient->response[ self::basename() ] = $item;
		} else {
			$transient->no_update[ self::basename() ] = $item;
		}
		return $transient;
	}

	public static function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || self::SLUG !== $args->slug ) {
			return $result;
		}
		$info = self::info();
		if ( ! $info ) {
			return $result;
		}
		return (object) array(
			'name'          => self::NAME,
			'slug'          => self::SLUG,
			'version'       => $info['version'],
			'author'        => '<a href="https://ymlktechnologies.com">YMLK Technologies</a>',
			'homepage'      => 'https://ymlktechnologies.com',
			'requires'      => $info['requires'] ?? '',
			'tested'        => $info['tested'] ?? '',
			'requires_php'  => $info['requires_php'] ?? '',
			'download_link' => $info['download_url'],
			'last_updated'  => $info['released'] ?? '',
			'sections'      => array(
				'description' => esc_html( $info['description'] ?? self::NAME ),
				'changelog'   => wp_kses_post( $info['changelog'] ?? '' ),
			),
		);
	}

	public static function clear() {
		delete_site_transient( self::CACHE );
	}

	public static function row_meta( $links, $file ) {
		if ( $file === self::basename() && current_user_can( 'update_plugins' ) ) {
			$links[] = '<a href="' . esc_url( wp_nonce_url( admin_url( 'plugins.php?' . self::SLUG . '_check=1' ), self::SLUG . '_check' ) ) . '">Check for updates</a>';
		}
		return $links;
	}

	public static function manual_check() {
		if ( empty( $_GET[ self::SLUG . '_check' ] ) || ! current_user_can( 'update_plugins' ) ) { // phpcs:ignore
			return;
		}
		check_admin_referer( self::SLUG . '_check' );
		self::info( true );
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();
		wp_safe_redirect( admin_url( 'plugins.php' ) );
		exit;
	}
}
