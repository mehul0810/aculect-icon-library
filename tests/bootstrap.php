<?php
/**
 * Minimal WordPress-compatible unit test bootstrap.
 *
 * @package IconLibrary
 */

$core_dir = getenv( 'WP_CORE_DIR' ) ?: dirname( __DIR__, 4 );
if ( ! is_file( $core_dir . '/wp-includes/blocks.php' ) ) {
	throw new RuntimeException( 'Set WP_CORE_DIR to a WordPress checkout to run real block serialization tests.' );
}
define( 'ABSPATH', rtrim( $core_dir, '/\\' ) . '/' );
define( 'WPINC', 'wp-includes' );
define( 'ICON_LIBRARY_DIR', dirname( __DIR__ ) . '/' );
define( 'ICON_LIBRARY_URL', 'https://example.test/wp-content/plugins/aculect-icon-library/' );
define( 'ICON_LIBRARY_VERSION', '1.2.0' );

$GLOBALS['icon_library_test_options']      = array();
$GLOBALS['icon_library_test_capabilities'] = array();
$GLOBALS['icon_library_test_registered']   = array(
	'collections' => array(),
	'icons'       => array(),
);
$GLOBALS['icon_library_test_cache']        = array();
$GLOBALS['icon_library_test_filters']      = array();
$GLOBALS['icon_library_test_upload_dir']   = sys_get_temp_dir() . '/icon-library-tests-' . getmypid();
$GLOBALS['icon_library_test_actions']      = array();
$GLOBALS['icon_library_test_abilities']    = array();
$GLOBALS['icon_library_test_categories']   = array();
$GLOBALS['icon_library_test_posts']       = array();
$GLOBALS['icon_library_test_enqueued_styles'] = array();
$GLOBALS['icon_library_test_wp_version']      = '7.1.2';
$GLOBALS['icon_library_test_is_admin']         = false;
$GLOBALS['icon_library_test_blog_id']         = 1;
$GLOBALS['icon_library_test_cron']            = array();

require_once __DIR__ . '/support/OptionDatabase.php';
$GLOBALS['wpdb'] = new IconLibrary_Test_Option_Database();

function wp_next_scheduled( $hook ) {
	return $GLOBALS['icon_library_test_cron'][ $hook ] ?? false;
}

function wp_schedule_single_event( $timestamp, $hook ) {
	$GLOBALS['icon_library_test_cron'][ $hook ] = $timestamp;
	return true;
}

function wp_clear_scheduled_hook( $hook ) {
	unset( $GLOBALS['icon_library_test_cron'][ $hook ] );
	return 1;
}

function get_current_blog_id() {
	return (int) $GLOBALS['icon_library_test_blog_id'];
}

function wp_raise_memory_limit( $context ) {
	$GLOBALS['icon_library_test_memory_raises'][] = $context;
	return '256M';
}

function get_bloginfo( $show = '' ) {
	return 'version' === $show ? $GLOBALS['icon_library_test_wp_version'] : '';
}

class WP_Post {
	public $post_content;

	public function __construct( $content ) {
		$this->post_content = $content;
	}
}

function get_queried_object() {
	return $GLOBALS['icon_library_test_queried_object'] ?? null;
}

function is_admin() {
	return $GLOBALS['icon_library_test_is_admin'];
}

function wp_enqueue_style( $handle, $src = '', $deps = array(), $ver = false ) {
	if ( '' === $src && isset( $GLOBALS['icon_library_test_registered_styles'][ $handle ] ) ) {
		list( $src, $deps, $ver ) = $GLOBALS['icon_library_test_registered_styles'][ $handle ];
	}
	$GLOBALS['icon_library_test_enqueued_styles'][ $handle ] = array( $src, $deps, $ver );
}

function wp_register_style( $handle, $src, $deps = array(), $ver = false ) {
	if ( isset( $GLOBALS['icon_library_test_registered_styles'][ $handle ] ) ) {
		return false;
	}
	$GLOBALS['icon_library_test_registered_styles'][ $handle ] = array( $src, $deps, $ver );
	return true;
}

function wp_add_inline_style( $handle, $css ) {
	$GLOBALS['icon_library_test_inline_styles'][ $handle ][] = $css;
	return true;
}

class WP_REST_Request extends ArrayObject {
	private $method;
	private $route;
	private $params;

	public function __construct( $method, $route, $params = array() ) {
		parent::__construct( $params );
		$this->method = $method;
		$this->route  = $route;
		$this->params = $params;
	}

	public function get_method() {
		return $this->method;
	}

	public function get_route() {
		return $this->route;
	}

	public function get_param( $key ) {
		return array_key_exists( $key, $this->params ) ? $this->params[ $key ] : null;
	}
}

class WP_REST_Response {
	private $data;

	public function __construct( $data ) {
		$this->data = $data;
	}

	public function get_data() {
		return $this->data;
	}

	public function set_data( $data ) {
		$this->data = $data;
	}
}

class WP_Error {
	private $code;
	private $message;
	private $data;

	public function __construct( $code = '', $message = '', $data = null ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}

	public function get_error_code() {
		return $this->code;
	}

	public function get_error_message() {
		return $this->message;
	}

	public function get_error_data() {
		return $this->data;
	}

	public function add_data( $data ) {
		$this->data = $data;
	}
}

class WP_Icons_Registry {
	private static $instance;
	private $icons = array();
	protected $registered_icons = array();

	private function __construct() {
		$this->registered_icons =& $this->icons;
	}

	public static function get_instance() {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function set_registered_icon( $name, $properties ) {
		$properties['name']       = $name;
		$properties['collection'] = strtok( $name, '/' );
		if ( ! isset( $properties['content'] ) ) {
			$properties['content'] = '<svg><path d="M0 0"/></svg>';
		}
		$this->icons[ $name ] = $properties;
	}

	public function get_registered_icon( $name ) {
		return isset( $this->icons[ $name ] ) ? $this->icons[ $name ] : null;
	}

	public function unregister( $name ) {
		unset( $this->icons[ $name ] );
		return true;
	}

	public function get_registered_icons( $search = '' ) {
		$icons = array_values( $this->icons );
		return '' === $search ? $icons : array_values( array_filter( $icons, static function ( $icon ) use ( $search ) { return false !== stripos( $icon['name'] ?? '', $search ); } ) );
	}
}

class WP_Icon_Collections_Registry {
	public static function get_instance() {
		return new self();
	}

	public function get_registered( $slug ) {
		return $GLOBALS['icon_library_test_registered']['collections'][ $slug ] ?? null;
	}

	public function is_registered( $slug ) {
		return null !== $this->get_registered( $slug );
	}
}

function __( $text ) {
	return $text;
}

function _x( $text, $context ) {
	return $text;
}


function apply_filters( $hook, $value, ...$args ) {
	foreach ( $GLOBALS['icon_library_test_filters'][ $hook ] ?? array() as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['icon_library_test_actions'][ $hook ][] = array( $callback, $priority, $accepted_args );
}

function do_action( $hook, ...$args ) {
	foreach ( $GLOBALS['icon_library_test_actions'][ $hook ] ?? array() as $action ) {
		call_user_func_array( $action[0], array_slice( $args, 0, $action[2] ) );
	}
}

function wp_register_ability_category( $slug, $args ) {
	$GLOBALS['icon_library_test_categories'][ $slug ] = $args;
	return true;
}

function wp_has_ability_category( $slug ) {
	return isset( $GLOBALS['icon_library_test_categories'][ $slug ] );
}

function wp_register_ability( $name, $args ) {
	$GLOBALS['icon_library_test_abilities'][ $name ] = $args;
	return true;
}

function wp_has_ability( $name ) {
	return isset( $GLOBALS['icon_library_test_abilities'][ $name ] );
}

function wp_using_ext_object_cache() {
	return ! empty( $GLOBALS['icon_library_test_external_cache'] );
}

function wp_cache_get( $key, $group = '' ) {
	$cache_key = $group . ':' . $key;
	return array_key_exists( $cache_key, $GLOBALS['icon_library_test_cache'] ) ? $GLOBALS['icon_library_test_cache'][ $cache_key ] : false;
}

function wp_cache_set( $key, $value, $group = '' ) {
	$GLOBALS['icon_library_test_cache'][ $group . ':' . $key ] = $value;
	return true;
}

function wp_cache_delete( $key, $group = '' ) {
	if ( 'options' === $group ) {
		unset( $GLOBALS['icon_library_test_cached_options'][ $key ] );
	}
	$cache_key = $group . ':' . $key;
	if ( array_key_exists( $cache_key, $GLOBALS['icon_library_test_cache'] ) ) {
		unset( $GLOBALS['icon_library_test_cache'][ $cache_key ] );
		return true;
	}
	return false;
}

function maybe_serialize( $value ) {
	return is_array( $value ) || is_object( $value ) ? serialize( $value ) : $value;
}

function maybe_unserialize( $value ) {
	if ( ! is_string( $value ) ) { return $value; }
	$unserialized = @unserialize( $value, array( 'allowed_classes' => false ) );
	return false !== $unserialized || 'b:0;' === $value ? $unserialized : $value;
}

function wp_generate_uuid4() {
	return sprintf( '%04x%04x-%04x-4%03x-%04x-%04x%04x%04x', mt_rand( 0, 65535 ), mt_rand( 0, 65535 ), mt_rand( 0, 65535 ), mt_rand( 0, 4095 ), mt_rand( 0, 16383 ) | 0x8000, mt_rand( 0, 65535 ), mt_rand( 0, 65535 ), mt_rand( 0, 65535 ) );
}

function wp_generate_password( $length = 12, $special_chars = true, $extra_special_chars = false ) {
	unset( $special_chars, $extra_special_chars );
	return substr( bin2hex( random_bytes( (int) ceil( $length / 2 ) ) ), 0, $length );
}

function wp_tempnam( $filename = '' ) {
	unset( $filename );
	return tempnam( sys_get_temp_dir(), 'icon-library-' );
}

function sanitize_file_name( $filename ) {
	return preg_replace( '/[^A-Za-z0-9._-]/', '-', (string) $filename );
}

function untrailingslashit( $value ) {
	return rtrim( (string) $value, '/\\' );
}

function is_wp_error( $value ) {
	return $value instanceof WP_Error;
}

function sanitize_key( $value ) {
	return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) );
}

function sanitize_text_field( $value ) {
	return trim( strip_tags( (string) $value ) );
}

function absint( $value ) {
	return abs( (int) $value );
}

function wp_parse_args( $args, $defaults = array() ) {
	return array_merge( (array) $defaults, (array) $args );
}

function trailingslashit( $value ) {
	return rtrim( $value, '/\\' ) . '/';
}

function wp_list_pluck( $list, $field ) {
	$values = array();
	foreach ( (array) $list as $item ) {
		if ( is_array( $item ) && array_key_exists( $field, $item ) ) {
			$values[] = $item[ $field ];
		}
	}
	return $values;
}

function get_option( $name, $default = false ) {
	if ( array_key_exists( $name, $GLOBALS['icon_library_test_cached_options'] ?? array() ) ) {
		return $GLOBALS['icon_library_test_cached_options'][ $name ];
	}
	return array_key_exists( $name, $GLOBALS['icon_library_test_options'] ) ? $GLOBALS['icon_library_test_options'][ $name ] : $default;
}

function update_option( $name, $value, $autoload = null ) {
	$changed                                        = ! array_key_exists( $name, $GLOBALS['icon_library_test_options'] ) || $GLOBALS['icon_library_test_options'][ $name ] !== $value;
	$GLOBALS['icon_library_test_options'][ $name ]  = $value;
	$GLOBALS['icon_library_test_autoload'][ $name ] = $autoload;
	return $changed;
}

function sanitize_option( $name, $value ) {
	return apply_filters( "sanitize_option_{$name}", $value, $name );
}

function add_option( $name, $value, $deprecated = '', $autoload = true ) {
	unset( $deprecated );
	if ( array_key_exists( $name, $GLOBALS['icon_library_test_options'] ) ) {
		return false;
	}
	// Core's SQL upserts after its cache/absence precheck; races are not exclusive.
	if ( isset( $GLOBALS['icon_library_test_before_add_option'] ) ) {
		call_user_func( $GLOBALS['icon_library_test_before_add_option'], $name, $value );
	}
	$GLOBALS['icon_library_test_options'][ $name ]  = $value;
	$GLOBALS['icon_library_test_autoload'][ $name ] = $autoload;
	return true;
}

function delete_option( $name ) {
	unset( $GLOBALS['icon_library_test_options'][ $name ] );
}

function wp_upload_dir() {
	return array(
		'basedir' => $GLOBALS['icon_library_test_upload_dir'],
		'error'   => false,
	);
}

function wp_mkdir_p( $directory ) {
	return is_dir( $directory ) || mkdir( $directory, 0775, true );
}

function wp_delete_file( $file ) {
	$file = apply_filters( 'wp_delete_file', $file );
	return file_exists( $file ) ? unlink( $file ) : true;
}

function get_post( $post_id = null ) {
	$post_id = (int) $post_id;
	return isset( $GLOBALS['icon_library_test_posts'][ $post_id ] ) ? $GLOBALS['icon_library_test_posts'][ $post_id ] : null;
}

function clean_post_cache( $post_id ) {
	$GLOBALS['icon_library_test_cleaned_posts'][] = (int) $post_id;
}

function wp_is_file_mod_allowed( $context ) {
	unset( $context );
	return ! empty( $GLOBALS['icon_library_test_file_mods'] );
}

function wp_update_post( $postarr, $wp_error = false ) {
	unset( $wp_error );
	$post_id = isset( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;
	if ( ! $post_id || ! isset( $GLOBALS['icon_library_test_posts'][ $post_id ] ) ) {
		return 0;
	}
	if ( isset( $postarr['post_content'] ) ) {
		$GLOBALS['icon_library_test_posts'][ $post_id ]->post_content = $postarr['post_content'];
	}
	return $post_id;
}

// Core's block helpers rely on its PHP compatibility functions on PHP 7.4.
require_once $core_dir . '/wp-includes/compat.php';
require_once $core_dir . '/wp-includes/class-wp-block-parser.php';
require_once $core_dir . '/wp-includes/class-wp-block-processor.php';
require_once $core_dir . '/wp-includes/blocks.php';
function wp_allowed_protocols() { return array( 'http', 'https', 'mailto', 'tel' ); }
require_once $core_dir . '/wp-includes/class-wp-token-map.php';
foreach ( array( 'html5-named-character-references.php', 'class-wp-html-attribute-token.php', 'class-wp-html-span.php', 'class-wp-html-doctype-info.php', 'class-wp-html-text-replacement.php', 'class-wp-html-decoder.php', 'class-wp-html-tag-processor.php', 'class-wp-html-unsupported-exception.php', 'class-wp-html-active-formatting-elements.php', 'class-wp-html-open-elements.php', 'class-wp-html-token.php', 'class-wp-html-stack-event.php', 'class-wp-html-processor-state.php', 'class-wp-html-processor.php' ) as $html_api_file ) {
	require_once $core_dir . '/wp-includes/html-api/' . $html_api_file;
}
require_once $core_dir . '/wp-includes/kses.php';

function wp_json_encode( $value, $flags = 0, $depth = 512 ) {
	return json_encode( $value, $flags, $depth );
}

function has_filter( $hook ) {
	return ! empty( $GLOBALS['icon_library_test_filters'][ $hook ] );
}

function wp_slash( $value ) {
	return $value;
}

function get_post_types( $args = array(), $output = 'names' ) {
	unset( $args, $output );
	return array();
}

function current_user_can( $capability ) {
	return ! empty( $GLOBALS['icon_library_test_capabilities'][ $capability ] );
}

function rest_authorization_required_code() {
	return 401;
}

function wp_register_icon_collection( $slug, $args ) {
	if ( version_compare( get_bloginfo( 'version' ), '7.2-alpha', '>=' ) ) {
		$args += array( 'public' => true );
	}
	$GLOBALS['icon_library_test_registered']['collections'][ $slug ] = $args;
	return true;
}

function wp_register_icon( $name, $args ) {
	$GLOBALS['icon_library_test_registered']['icons'][ $name ] = $args;
	WP_Icons_Registry::get_instance()->set_registered_icon( $name, $args );
	return true;
}

function wp_unregister_icon( $name ) {
	unset( $GLOBALS['icon_library_test_registered']['icons'][ $name ] );
	return WP_Icons_Registry::get_instance()->unregister( $name );
}

function wp_unregister_icon_collection( $slug ) {
	unset( $GLOBALS['icon_library_test_registered']['collections'][ $slug ] );
	return true;
}

function rest_is_field_included( $field, $fields ) {
	return in_array( $field, $fields, true ) || in_array( '*', $fields, true );
}

function rest_ensure_response( $value ) {
	return $value instanceof WP_REST_Response ? $value : new WP_REST_Response( $value );
}

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = 'IconLibrary\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$file = ICON_LIBRARY_DIR . 'src/' . substr( $class_name, strlen( $prefix ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);
