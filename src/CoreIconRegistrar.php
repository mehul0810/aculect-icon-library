<?php
/**
 * WordPress core Icon block integration.
 *
 * @package IconLibrary
 */

namespace IconLibrary;

use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers plugin collections through the public WordPress Icon API.
 */
class CoreIconRegistrar {
	const MAX_REQUEST_INDEXES  = 2;
	const MAX_PREWALK_NODES    = 1000;
	const MAX_PREWALK_DEPTH    = 100;
	const MAX_ICON_NAME_LENGTH = 200;

	/**
	 * Collection registry.
	 *
	 * @var CollectionRegistry
	 */
	private $collection_registry;

	/**
	 * Native discovery response filter.
	 *
	 * @var CoreDiscoveryFilter
	 */
	private $discovery_filter;

	/**
	 * Core style collection slugs mapped to their installable library.
	 *
	 * @var string[]
	 */
	private $style_collections = array();

	/**
	 * Legacy namespaces retained for saved blocks but hidden from discovery.
	 *
	 * @var string[]
	 */
	private $legacy_collections = array();

	/**
	 * Variants whose presentation depends on attributes stripped by Core.
	 *
	 * @var array<string,string[]>
	 */
	private $core_incompatible_variants = array();

	/**
	 * Marked stroked SVG content cached for this request.
	 *
	 * @var array<string,string|null>
	 */
	private $stroked_content_cache = array();

	/**
	 * Request-local resolved-name cache, including misses.
	 *
	 * @var array<string,bool>
	 */
	private $resolved_icon_names = array();

	/**
	 * Used manifest variants cached for this registrar request.
	 *
	 * @var array<string,array>
	 */
	private $style_used_variants = array();

	/**
	 * Request-local name indexes keyed by collection slug.
	 *
	 * @var array<string,array<string,array>>
	 */
	private $collection_indexes = array();

	/**
	 * Collections registered during this request.
	 *
	 * @var array<string,bool>
	 */
	private $registered_collections = array();

	/**
	 * Icons registered during this request.
	 *
	 * @var array<string,bool>
	 */
	private $registered_icons = array();

	/**
	 * Core names created by this registrar, excluding preexisting providers.
	 *
	 * @var array<string,array>
	 */
	private $owned_icons = array();

	/**
	 * Core collection slugs created by this registrar.
	 *
	 * @var array<string,array>
	 */
	private $owned_collections = array();

	/** Checks an icon registration against the exact data created by this registrar.
	 *
	 * @param string $name Core icon name.
	 * @param array  $icon Current Core registration.
	 * @return bool
	 */
	public function owns_registered_icon( $name, $icon ) {
		$owned = $this->owned_icons[ $name ] ?? null;
		if ( ! is_array( $owned ) || ! is_array( $icon ) ) {
			return false; }
		foreach ( array( 'label', 'content', 'file_path' ) as $key ) {
			if ( array_key_exists( $key, $owned ) && ( $icon[ $key ] ?? null ) !== $owned[ $key ] ) {
				return false; }
		}
		return true;
	}

	/** Checks a collection registration created by this registrar.
	 *
	 * @param string $slug Core collection slug.
	 * @param array  $collection Current Core registration.
	 * @return bool
	 */
	public function owns_registered_collection( $slug, $collection ) {
		$owned = $this->owned_collections[ $slug ] ?? null;
		if ( ! is_array( $owned ) || ! is_array( $collection ) ) {
			return false; }
		foreach ( $owned as $key => $value ) {
			if ( ( $collection[ $key ] ?? null ) !== $value ) {
				return false; }
		}
		return true;
	}

	/**
	 * Constructor.
	 *
	 * @param CollectionRegistry $collection_registry Collection registry.
	 */
	public function __construct( CollectionRegistry $collection_registry ) {
		$this->collection_registry = $collection_registry;
		$this->discovery_filter    = new CoreDiscoveryFilter( $collection_registry );
		add_action( 'switch_blog', array( $this, 'reset_for_blog_switch' ), 10, 0 );
	}

	/** Clears site-dependent state when entering or restoring a multisite blog. */
	public function reset_for_blog_switch() {
		if ( function_exists( 'wp_unregister_icon' ) ) {
			foreach ( array_keys( $this->owned_icons ) as $name ) {
				if ( $this->owns_registered_icon( $name, \WP_Icons_Registry::get_instance()->get_registered_icon( $name ) ) ) {
					wp_unregister_icon( $name );
				}
			}
		}
		if ( function_exists( 'wp_unregister_icon_collection' ) ) {
			foreach ( array_keys( $this->owned_collections ) as $slug ) {
				if ( $this->owns_registered_collection( $slug, \WP_Icon_Collections_Registry::get_instance()->get_registered( $slug ) ) ) {
					wp_unregister_icon_collection( $slug );
				}
			}
		}
		$this->style_collections          = array();
		$this->legacy_collections         = array();
		$this->core_incompatible_variants = array();
		$this->stroked_content_cache      = array();
		$this->resolved_icon_names        = array();
		$this->style_used_variants        = array();
		$this->collection_indexes         = array();
		$this->registered_collections     = array();
		$this->registered_icons           = array();
		$this->owned_collections          = array();
		$this->owned_icons                = array();
		$this->collection_registry->clear_request_caches();
	}

	/**
	 * Registers bundled icons with the WordPress core icon registry.
	 *
	 * @param string $requested_namespace Optional namespace restriction.
	 * @param bool   $metadata_only Whether to skip icon registration.
	 */
	public function register_icons( $requested_namespace = '', $metadata_only = false ) {
		$this->register_matching_icons( $requested_namespace, $metadata_only, '' );
	}

	/**
	 * Limits registration to the requested Core collection and search.
	 *
	 * @param string $requested_namespace Optional namespace restriction.
	 * @param bool   $metadata_only Whether to skip icon registration.
	 * @param string $search Sanitized Core REST search.
	 */
	private function register_matching_icons( $requested_namespace, $metadata_only, $search ) {
		if ( ! function_exists( 'wp_register_icon_collection' ) || ! function_exists( 'wp_register_icon' ) ) {
			return;
		}

		$enabled = $this->collection_registry->get_enabled_collection_slugs();
		$bulk    = ! $metadata_only && ! $requested_namespace && count( $enabled ) > 1;
		foreach ( $enabled as $collection_slug ) {
			if ( ! is_string( $collection_slug ) || '' === $collection_slug ) {
				continue;
			}
			if ( $requested_namespace && $requested_namespace !== $collection_slug && 0 !== strpos( $requested_namespace, $collection_slug . '-' ) ) {
				continue;
			}
			$this->register_matching_family( $collection_slug, $requested_namespace, $metadata_only, $search );
			if ( $bulk ) {
				// Core retains its sanitized artwork through response serialization.
				$this->stroked_content_cache = array();
				$this->collection_registry->release_scan_data( $collection_slug );
			}
		}
	}

	/**
	 * Keep the hydrated manifest local to one family, including early returns.
	 *
	 * @param string $collection_slug     Enabled family.
	 * @param string $requested_namespace Optional Core namespace restriction.
	 * @param bool   $metadata_only       Whether to skip icon registration.
	 * @param string $search              Sanitized Core REST search.
	 */
	private function register_matching_family( $collection_slug, $requested_namespace, $metadata_only, $search ) {
		$metadata         = $metadata_only && ! has_filter( 'icon_library_icon_manifest' ) ? $this->collection_registry->get_bundled_metadata( $collection_slug ) : null;
		$manifest         = $metadata ?? $this->collection_registry->get_manifest( $collection_slug );
		$enabled_variants = $this->collection_registry->get_enabled_variants( $collection_slug );
		if ( ! is_array( $enabled_variants ) ) {
			$enabled_variants = array();
		}

		if ( ! $this->manifest_has_enabled_icons( $manifest, $enabled_variants, null !== $metadata ) ) {
			return;
		}

		if ( ! $this->register_collection( $collection_slug, $manifest ) ) {
			return;
		}
		$this->set_core_incompatible_variants( $collection_slug, $manifest );

		$styles = $this->register_style_collections( $collection_slug, $manifest, $enabled_variants );
		if ( $metadata_only ) {
			return;
		}

		foreach ( $manifest['icons'] as $icon ) {
			if ( ! is_array( $icon ) ) {
				continue;
			}
			if ( ! empty( $icon['archived'] ) ) {
				continue;
			}
			$variant = isset( $icon['variant'] ) && is_string( $icon['variant'] ) ? sanitize_key( $icon['variant'] ) : '';
			if ( $variant && ! in_array( $variant, $enabled_variants, true ) ) {
				continue;
			}
			if ( $requested_namespace && $requested_namespace !== $collection_slug && ( $styles[ $variant ] ?? '' ) !== $requested_namespace ) {
				continue;
			}
			$style = $variant ? ( $styles[ $variant ] ?? '' ) : '';
			$this->register_icon( $collection_slug, $icon, $style, $search );
		}
	}

	/**
	 * Enqueues the presentation rules required by Core-sanitized stroked icons.
	 */
	public function enqueue_styles() {
		// This small critical rule must cover even opaque cached SVG output.
		// Inline it once per style registry, avoiding a site-wide asset request.
		if ( wp_register_style( 'icon-library-icons', false, array(), ICON_LIBRARY_VERSION ) ) {
			wp_add_inline_style( 'icon-library-icons', file_get_contents( ICON_LIBRARY_DIR . 'assets/icons.css' ) );
		}
		wp_enqueue_style( 'icon-library-icons' );
	}

	/** Enqueues the stroke workaround only when a rendered Core Icon needs it.
	 *
	 * @param string $block_content Rendered block HTML.
	 * @param array  $block         Parsed block data.
	 * @param object $instance      Block instance.
	 * @return string Unchanged block HTML.
	 */
	public function enqueue_styles_for_rendered_icon( $block_content, $block, $instance ) {
		unset( $instance );
		if ( is_array( $block ) && 'core/icon' === ( $block['blockName'] ?? '' ) && false !== strpos( $block_content, 'icon-library-stroked' ) ) {
			$this->enqueue_styles();
		}
		return $block_content;
	}

	/** Enqueues icon presentation rules in the editor iframe content context. */
	public function enqueue_editor_content_styles() {
		if ( is_admin() ) {
			$this->enqueue_styles();
		}
	}

	/**
	 * Keeps Core's mobile picker controls visible when a saved icon scrolls into view.
	 */
	public function enqueue_editor_picker_compat_styles() {
		if ( version_compare( get_bloginfo( 'version' ), '7.2', '>=' ) ) {
			return;
		}

		wp_enqueue_style(
			'icon-library-picker-compat',
			ICON_LIBRARY_URL . 'assets/picker-compat.css',
			array(),
			ICON_LIBRARY_VERSION
		);
	}

	/** Enqueues bounded discovery while retaining Core's Icon edit component. */
	public function enqueue_bounded_picker() {
		$file    = ICON_LIBRARY_DIR . 'assets/bounded-picker.js';
		$version = ICON_LIBRARY_VERSION . '-' . substr( hash_file( 'sha256', $file ), 0, 12 );
		wp_enqueue_script( 'icon-library-bounded-picker', ICON_LIBRARY_URL . 'assets/bounded-picker.js', array( 'wp-hooks', 'wp-element', 'wp-components', 'wp-compose', 'wp-data', 'wp-api-fetch', 'wp-i18n' ), $version, true );
		wp_enqueue_style( 'icon-library-bounded-picker', ICON_LIBRARY_URL . 'assets/bounded-picker.css', array( 'wp-components' ), $version );
		wp_localize_script(
			'icon-library-bounded-picker',
			'iconLibraryPicker',
			array(
				'path'    => '/' . Plugin::REST_NAMESPACE . '/picker',
				'perPage' => 48,
			)
		);
	}

	/**
	 * Counts searchable metadata and resolves only one bounded page of artwork.
	 *
	 * @param string $collection Core collection namespace, or empty for All.
	 * @param string $search     Search text.
	 * @param int    $page       Page; zero locates the current selected icon.
	 * @param int    $per_page   Page size, capped at 48.
	 * @param string $selected   Existing selected name.
	 * @return array|\WP_Error Page response or a missing-asset error.
	 */
	public function get_picker_page( $collection = '', $search = '', $page = 0, $per_page = 48, $selected = '' ) {
		if ( ! self::supports_metadata_registry() ) {
			return new \WP_Error( 'icon_library_picker_registry_unsupported', __( 'Icon browsing is unavailable with this WordPress Icon API version.', 'aculect-icon-library' ), array( 'status' => 503 ) );
		}
		$this->register_icons( $collection, true );
		$existing = CoreIconMetadataReader::get_registered_metadata();
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}
		$result = CorePickerPage::select( $this->picker_rows( $collection, $existing ), $search, $page, $per_page, $selected );
		$items  = array();
		foreach ( $result['items'] as $row ) {
			if ( isset( $row['library'] ) ) {
				$this->register_icon( $row['library'], $row['icon'], $row['collection'] ); }
			$icon = \WP_Icons_Registry::get_instance()->get_registered_icon( $row['name'] );
			if ( ! is_array( $icon ) || empty( $icon['content'] ) ) {
				return new \WP_Error( 'icon_library_picker_asset_missing', __( 'An icon could not be loaded. Refresh the library and try again.', 'aculect-icon-library' ), array( 'status' => 503 ) );
			}
			$items[] = array(
				'name'       => $row['name'],
				'label'      => CorePickerPage::label( $row ),
				'collection' => $row['collection'],
				'content'    => $icon['content'],
			);
		}
		$result['items'] = $items;
		return $result;
	}

	/**
	 * Returns only public built-in Core metadata without hydrating artwork.
	 *
	 * @param string $name Optional exact registered name.
	 * @return array|\WP_Error
	 */
	public static function get_public_core_metadata( $name = '' ) {
		if ( ! class_exists( '\\WP_Icons_Registry' ) ) {
			return array();
		}
		if ( ! self::supports_metadata_registry() ) {
			return new \WP_Error( 'icon_library_picker_registry_unsupported', __( 'Icon browsing is unavailable with this WordPress Icon API version.', 'aculect-icon-library' ), array( 'status' => 503 ) );
		}
		if ( ! self::is_collection_visible( 'core' ) ) {
			return array();
		}
		$paths = self::get_builtin_core_paths();
		if ( ! $paths || ( '' !== $name && ! isset( $paths[ $name ] ) ) ) {
			return array();
		}
		$metadata = CoreIconMetadataReader::get_registered_metadata( $name );
		if ( is_wp_error( $metadata ) ) {
			return $metadata;
		}
		return array_filter(
			$metadata,
			static function ( $icon ) use ( $paths ) {
				return 'core' === $icon['collection'] && isset( $paths[ $icon['name'] ], $icon['file_path'] ) && $paths[ $icon['name'] ] === $icon['file_path'];
			}
		);
	}

	/**
	 * Reads static Core provenance once per request, without loading artwork.
	 *
	 * @return array<string,string> Built-in icon names and expected file paths.
	 */
	private static function get_builtin_core_paths() {
		static $cache = array();
		if ( ! defined( 'WPINC' ) ) {
			return array();
		}
		$has_collections = version_compare( get_bloginfo( 'version' ), '7.2-alpha', '>=' );
		$manifest_path   = ABSPATH . WPINC . '/assets/icon-library-manifest.php';
		$cache_key       = $manifest_path . ':' . ( $has_collections ? 'collections' : 'legacy' );
		if ( isset( $cache[ $cache_key ] ) ) {
			return $cache[ $cache_key ];
		}
		$cache[ $cache_key ] = array();
		if ( ! is_readable( $manifest_path ) ) {
			return $cache[ $cache_key ];
		}
		try {
			$manifest = include $manifest_path;
		} catch ( \Throwable $error ) {
			return $cache[ $cache_key ];
		}
		if ( ! is_array( $manifest ) ) {
			return $cache[ $cache_key ];
		}
		foreach ( $manifest as $name => $entry ) {
			if ( ! is_string( $name ) || 1 !== preg_match( '/^[a-z0-9](?:[a-z0-9_-]*[a-z0-9])?$/', $name ) || ! is_array( $entry ) || ! isset( $entry['filePath'] ) || ! is_string( $entry['filePath'] ) || 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]*\.svg$/', $entry['filePath'] ) ) {
				continue;
			}
			if ( $has_collections && ( ! isset( $entry['collections'] ) || ! is_array( $entry['collections'] ) || ! in_array( 'core', $entry['collections'], true ) ) ) {
				continue;
			}
			$cache[ $cache_key ][ 'core/' . $name ] = ABSPATH . WPINC . '/images/icon-library/' . $entry['filePath'];
		}
		return $cache[ $cache_key ];
	}

	/** Checks the Core registry layout before autoloading its metadata subclass. */
	private static function supports_metadata_registry() {
		if ( ! class_exists( '\\WP_Icons_Registry' ) ) {
			return false;
		}
		$registry = new \ReflectionClass( '\\WP_Icons_Registry' );
		return ! $registry->isFinal() && $registry->hasMethod( 'get_instance' ) && $registry->getMethod( 'get_instance' )->isPublic() && $registry->getMethod( 'get_instance' )->isStatic() && $registry->hasProperty( 'registered_icons' ) && $registry->getProperty( 'registered_icons' )->isProtected();
	}

	/**
	 * Applies Core's collection visibility rule on supported releases.
	 *
	 * @param string $slug Collection namespace.
	 * @return bool
	 */
	private static function is_collection_visible( $slug ) {
		if ( version_compare( get_bloginfo( 'version' ), '7.2-alpha', '<' ) ) {
			return true;
		}
		if ( ! is_string( $slug ) || '' === $slug || ! is_callable( array( '\\WP_Icon_Collections_Registry', 'get_instance' ) ) ) {
			return false;
		}
		$registry = \WP_Icon_Collections_Registry::get_instance();
		if ( ! is_object( $registry ) || ! is_callable( array( $registry, 'get_registered' ) ) ) {
			return false;
		}
		$collection = $registry->get_registered( $slug );
		return is_array( $collection ) && ! empty( $collection['public'] );
	}

	/**
	 * Enumerates enabled metadata without reading plugin SVG files.
	 *
	 * @param string $collection Optional Core namespace.
	 * @param array  $existing   Unhydrated Core metadata.
	 * @return \Generator Metadata rows with request-local resolution hints.
	 */
	private function picker_rows( $collection, $existing ) {
		$visible               = $this->filter_core_discovery_response( new WP_REST_Response( $existing ), null, new WP_REST_Request( 'GET', '/wp/v2/icons' ) )->get_data();
		$seen                  = array();
		$collection_visibility = array();
		$is_visible            = static function ( $slug ) use ( &$collection_visibility ) {
			if ( ! is_string( $slug ) || '' === $slug ) {
				return self::is_collection_visible( $slug );
			}
			if ( ! array_key_exists( $slug, $collection_visibility ) ) {
				$collection_visibility[ $slug ] = self::is_collection_visible( $slug );
			}
			return $collection_visibility[ $slug ];
		};
		foreach ( $visible as $icon ) {
			if ( ! is_array( $icon ) || empty( $icon['name'] ) || $this->owns_registered_icon( $icon['name'], $icon ) ) {
				continue; }
			$namespace             = $icon['collection'] ?? strstr( $icon['name'], '/', true );
			$seen[ $icon['name'] ] = true;
			if ( ( ! $collection || $collection === $namespace ) && $is_visible( $namespace ) ) {
				yield array(
					'name'       => $icon['name'],
					'label'      => $icon['label'] ?? $icon['name'],
					'collection' => $namespace,
					'keywords'   => $icon['keywords'] ?? array(),
				);
			}
		}
		unset( $visible, $existing );
		foreach ( $this->collection_registry->get_enabled_collection_slugs() as $library ) {
			if ( $collection && $collection !== $library && 0 !== strpos( $collection, $library . '-' ) ) {
				continue; }
			$picker_rows = $this->collection_registry->get_bundled_picker_rows( $library );
			$manifest    = null === $picker_rows ? $this->collection_registry->get_manifest( $library ) : $this->collection_registry->get_bundled_metadata( $library );
			$variants    = $this->collection_registry->get_enabled_variants( $library );
			if ( ! $this->manifest_has_enabled_icons( $manifest, $variants, null !== $picker_rows ) ) {
				continue; }
			$styles = $this->register_style_collections( $library, $manifest, $variants );
			$icons  = null === $picker_rows ? ( $manifest['icons'] ?? array() ) : $picker_rows;
			foreach ( $icons as $icon ) {
				if ( null !== $picker_rows ) {
					$icon = array(
						'coreIconName' => $icon[0],
						'label'        => $icon[1],
						'variant'      => $icon[2],
						'path'         => $icon[3],
					);
				}
				if ( ! is_array( $icon ) || ! empty( $icon['archived'] ) || ! isset( $icon['coreIconName'], $icon['label'], $icon['path'] ) || ! is_string( $icon['coreIconName'] ) || ! is_string( $icon['label'] ) || ! is_string( $icon['path'] ) || '' === $icon['path'] || 1 !== preg_match( '/^' . preg_quote( $library, '/' ) . '\/[a-z0-9][a-z0-9_-]*$/', $icon['coreIconName'] ) ) {
					continue; }
				$variant = $icon['variant'] ?? '';
				if ( $variant && ! in_array( $variant, $variants, true ) ) {
					continue; }
				$namespace = $styles[ $variant ] ?? $library;
				$name      = $namespace . substr( $icon['coreIconName'], strlen( $library ) );
				if ( isset( $seen[ $name ] ) || ( $collection && $collection !== $namespace ) || ! $is_visible( $namespace ) ) {
					continue; }
				yield array(
					'name'       => $name,
					'label'      => $icon['label'],
					'collection' => $namespace,
					'library'    => $library,
					'icon'       => $icon,
				);
			}
		}
	}

	/**
	 * Registers icons referenced by the queried post before frontend styles print.
	 */
	public function register_queried_post_icons() {
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post || ! is_string( $post->post_content ) || '' === $post->post_content ) {
			return;
		}
		// Accept the parser's flexible whitespace; false positives only cost a parse.
		if ( ! has_filter( 'block_parser_class' ) && false === strpos( $post->post_content, 'wp:icon' ) && false === strpos( $post->post_content, 'wp:core/icon' ) ) {
			return;
		}

		$this->walk_blocks( parse_blocks( $post->post_content ) );
	}

	/**
	 * Hydrates a single Core icon before its REST callback runs.
	 *
	 * This keeps disabled and legacy saved names available to the editor while
	 * leaving collection discovery filtered to enabled choices.
	 *
	 * @param mixed           $result  Pre-dispatch result.
	 * @param mixed           $server  REST server.
	 * @param WP_REST_Request $request REST request.
	 * @return mixed
	 */
	public function prepare_core_icon_request( $result, $server, $request ) {
		unset( $server );
		if ( null !== $result || ! $request instanceof WP_REST_Request || 'GET' !== $request->get_method() || ! $this->can_read_core_icons() ) {
			return $result;
		}

		$route = $request->get_route();
		if ( '/wp/v2/icon-collections' === $route ) {
			$this->register_icons( '', true );
		} elseif ( '/wp/v2/icons' === $route || 1 === preg_match( '#^/wp/v2/icons/([^/]+)$#', $route, $matches ) ) {
			// Native editor browsing returns a complete collection of SVG data.
			// Respect WordPress's existing admin allowance after the read check;
			// public saved-icon rendering keeps the normal frontend limit.
			if ( '/wp/v2/icons' === $route && function_exists( 'wp_raise_memory_limit' ) ) {
				wp_raise_memory_limit( 'admin' );
			}
			$requested_collection = isset( $matches[1] ) ? rawurldecode( $matches[1] ) : $request->get_param( 'collection' );
			$search               = $request->get_param( 'search' );
			$this->register_matching_icons(
				is_string( $requested_collection ) ? $requested_collection : '',
				false,
				is_string( $search ) ? sanitize_text_field( $search ) : ''
			);
		} elseif ( 1 === preg_match( '#^/wp/v2/icons/([^/]+/[^/]+)$#', $route, $matches ) ) {
			$this->register_icon_by_name( rawurldecode( $matches[1] ) );
		}

		return $result;
	}

	/**
	 * Releases owned request data after Core prepares the complete response.
	 *
	 * The response retains its SVG strings. Registry/cache copies can be freed
	 * before JSON output without truncating icons or changing saved names.
	 *
	 * @param array           $data    Prepared response data.
	 * @param WP_REST_Server  $server  REST server.
	 * @param WP_REST_Request $request Current request.
	 * @return array Unchanged response data.
	 */
	public function release_bulk_response_state( $data, $server, $request ) {
		unset( $server );
		if ( ! is_array( $data ) || empty( $this->owned_icons ) || ! $request instanceof WP_REST_Request || 'GET' !== $request->get_method() || '/wp/v2/icons' !== $request->get_route() || ! $this->can_read_core_icons() ) {
			return $data;
		}

		$this->reset_for_blog_switch();
		if ( function_exists( 'gc_mem_caches' ) ) {
			gc_mem_caches();
		}
		return $data;
	}

	/**
	 * Mirrors Core's editor-facing Icon REST permission condition.
	 *
	 * @return bool
	 */
	private function can_read_core_icons() {
		if ( current_user_can( 'edit_posts' ) ) {
			return true;
		}
		foreach ( (array) get_post_types( array( 'show_in_rest' => true ), 'objects' ) as $post_type ) {
			if ( isset( $post_type->cap->edit_posts ) && current_user_can( $post_type->cap->edit_posts ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Lazily registers a saved Icon block without exposing it in discovery.
	 *
	 * @param array $parsed_block Parsed block data.
	 * @return array
	 */
	public function register_icon_block( $parsed_block ) {
		if ( is_array( $parsed_block ) && 'core/icon' === ( $parsed_block['blockName'] ?? '' ) ) {
			$attrs = isset( $parsed_block['attrs'] ) && is_array( $parsed_block['attrs'] ) ? $parsed_block['attrs'] : array();
			$name  = isset( $attrs['icon'] ) && is_string( $attrs['icon'] ) ? sanitize_text_field( $attrs['icon'] ) : '';
			if ( $name ) {
				$this->register_icon_by_name( $name );
			}
		}

		return $parsed_block;
	}

	/**
	 * Processes parsed blocks with defensive depth and count limits.
	 *
	 * @param array[] $blocks Parsed blocks.
	 */
	private function walk_blocks( $blocks ) {
		$stack = array();
		foreach ( array_reverse( (array) $blocks ) as $block ) {
			$stack[] = array( $block, 0 );
		}
		$visited = 0;
		$max     = self::MAX_PREWALK_NODES;
		while ( $stack && $visited < $max ) {
			$current = array_pop( $stack );
			$block   = $current[0];
			$depth   = $current[1];
			++$visited;
			if ( ! is_array( $block ) ) {
				continue;
			}
			$this->register_icon_block( $block );
			if ( $depth >= self::MAX_PREWALK_DEPTH ) {
				continue;
			}
			foreach ( array_reverse( (array) ( $block['innerBlocks'] ?? array() ) ) as $inner_block ) {
				$stack[] = array( $inner_block, $depth + 1 );
			}
		}
	}

	/**
	 * Registers one current, styled, or legacy icon name on demand.
	 *
	 * @param string $requested_name Core icon name.
	 */
	private function register_icon_by_name( $requested_name ) {
		if ( ! is_string( $requested_name ) ) {
			return;
		}
		$requested_name = sanitize_text_field( $requested_name );
		// Older form uploads could create longer names; keep their exact stored IDs usable.
		$legacy_custom = 0 === strpos( $requested_name, CustomIconRepository::COLLECTION_SLUG . '/' ) && strlen( $requested_name ) <= CorePickerEndpoint::MAX_SELECTED_NAME_LENGTH;
		if ( '' === $requested_name || ( self::MAX_ICON_NAME_LENGTH < strlen( $requested_name ) && ! $legacy_custom ) || 1 !== preg_match( '/^[a-z0-9-]+\/[a-z0-9][a-z0-9_-]*$/', $requested_name ) || array_key_exists( $requested_name, $this->resolved_icon_names ) ) {
			return;
		}
		$this->resolved_icon_names[ $requested_name ] = false;
		$entry                                        = $this->find_icon_entry( $requested_name );
		if ( ! is_array( $entry ) || ! isset( $entry['library'], $entry['manifest'], $entry['icon'] ) || ! is_string( $entry['library'] ) || ! is_array( $entry['manifest'] ) || ! is_array( $entry['icon'] ) ) {
			return;
		}
		if ( ! empty( $entry['icon']['archived'] ) ) {
			// Retained package files and tombstones resolve exact saved names only.
			$this->register_collection( $entry['library'], $entry['manifest'] );
			if ( isset( $entry['variant'], $entry['style'] ) && is_string( $entry['variant'] ) && is_string( $entry['style'] ) && $requested_name === $entry['style'] . substr( $entry['icon']['coreIconName'], strlen( $entry['library'] ) ) ) {
				$this->register_archived_style_collection( $entry['library'], $entry['manifest'], $entry['variant'], $entry['style'] );
				$this->register_icon( $entry['library'], $entry['icon'], $entry['style'] );
			} else {
				$this->register_icon( $entry['library'], $entry['icon'] );
			}
		} elseif ( ! empty( $entry['legacy'] ) ) {
			$this->register_collection( $entry['library'], $entry['manifest'] );
			$this->register_heroicons_legacy_name( $entry['library'], $entry['icon'], $requested_name );
		} elseif ( isset( $entry['style'], $entry['variant'] ) && is_string( $entry['style'] ) && is_string( $entry['variant'] ) && '' !== $entry['style'] && '' !== $entry['variant'] ) {
			if ( $this->uses_manifest_collection_namespace( $entry['manifest'] ) ) {
				$this->register_legacy_style_collection( $entry['library'], $entry['manifest'], $entry['variant'] );
			} else {
				$this->register_style_collections( $entry['library'], $entry['manifest'], array( $entry['variant'] ) );
			}
			$this->register_icon( $entry['library'], $entry['icon'], $entry['style'] );
		} else {
			$this->register_collection( $entry['library'], $entry['manifest'] );
			$this->register_icon( $entry['library'], $entry['icon'] );
		}
		$this->resolved_icon_names[ $requested_name ] = true;
	}

	/**
	 * Resolves one icon name without scanning unrelated collections.
	 *
	 * @param string $requested_name Core icon name.
	 * @return array|null
	 */
	private function find_icon_entry( $requested_name ) {
		$separator = strpos( $requested_name, '/' );
		if ( false === $separator ) {
			return null;
		}

		$namespace = substr( $requested_name, 0, $separator );
		foreach ( $this->collection_registry->get_saved_collection_slugs( $namespace ) as $library ) {
			if ( ! is_string( $library ) || '' === $library ) {
				continue;
			}
			if ( $namespace !== $library && 0 !== strpos( $namespace, $library . '-' ) ) {
				continue;
			}
			$bundled = $this->collection_registry->get_bundled_saved_icon( $library, $requested_name );
			if ( null !== $bundled ) {
				if ( ! isset( $this->core_incompatible_variants[ $library ] ) ) {
					$this->set_core_incompatible_variants( $library, $bundled['manifest'] );
				}
				return $bundled;
			}
			$index = $this->get_collection_index( $library );
			if ( isset( $index[ $requested_name ] ) && is_array( $index[ $requested_name ] ) ) {
				return $index[ $requested_name ];
			}
		}
		return null;
	}

	/**
	 * Builds one collection's name index on first use.
	 *
	 * @param string $library Collection slug.
	 * @return array<string,array>
	 */
	private function get_collection_index( $library ) {
		if ( ! is_string( $library ) || '' === $library ) {
			return array();
		}
		if ( isset( $this->collection_indexes[ $library ] ) ) {
			$cached = $this->collection_indexes[ $library ];
			unset( $this->collection_indexes[ $library ] );
			$this->collection_indexes[ $library ] = $cached;
			return $cached;
		}
		// A page may reference many large libraries. Keep only two name indexes;
		// already registered SVGs and saved names remain available after eviction.
		if ( count( $this->collection_indexes ) >= self::MAX_REQUEST_INDEXES ) {
			$expired = array_key_first( $this->collection_indexes );
			unset( $this->collection_indexes[ $expired ] );
			$this->collection_registry->forget_collection_request_cache( $expired );
		}

		$manifest = $this->collection_registry->get_manifest( $library );
		$index    = array();
		if ( ! is_array( $manifest ) || empty( $manifest['icons'] ) || ! is_array( $manifest['icons'] ) ) {
			$this->collection_indexes[ $library ] = $index;
			return $index;
		}

		$this->set_core_incompatible_variants( $library, $manifest );
		$index = IconNameIndex::build( $library, $manifest );

		$this->collection_indexes[ $library ] = $index;
		return $index;
	}

	/**
	 * Checks whether a manifest has any enabled icon rows.
	 *
	 * @param array|null $manifest         Collection manifest.
	 * @param string[]   $enabled_variants Enabled variants.
	 * @param bool       $allow_counts     Whether this is generated bundled metadata.
	 * @return bool
	 */
	private function manifest_has_enabled_icons( $manifest, $enabled_variants, $allow_counts = false ) {
		if ( ! is_array( $manifest ) || ! is_array( $enabled_variants ) ) {
			return false;
		}
		if ( ! is_array( $manifest['icons'] ?? null ) ) {
			if ( ! $allow_counts ) {
				return false;
			}
			$total = (int) ( $manifest['iconCount'] ?? 0 );
			foreach ( (array) ( $manifest['variants'] ?? array() ) as $row ) {
				$count = (int) ( $row['iconCount'] ?? 0 );
				if ( $count > 0 && in_array( $row['slug'] ?? '', $enabled_variants, true ) ) {
					return true;
				}
				$total -= $count;
			}
			return $total > 0;
		}
		foreach ( $manifest['icons'] as $icon ) {
			if ( ! is_array( $icon ) ) {
				continue;
			}
			if ( ! empty( $icon['archived'] ) ) {
				continue;
			}
			$variant = isset( $icon['variant'] ) && is_string( $icon['variant'] ) ? sanitize_key( $icon['variant'] ) : '';
			if ( '' === $variant || in_array( $variant, $enabled_variants, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Caches incompatible variants from one manifest.
	 *
	 * @param string $library  Library slug.
	 * @param array  $manifest Manifest data.
	 */
	private function set_core_incompatible_variants( $library, $manifest ) {
		if ( ! is_string( $library ) || '' === $library || ! is_array( $manifest ) ) {
			return;
		}
		$this->core_incompatible_variants[ $library ] = array_values(
			array_filter(
				array_map(
					static function ( $variant ) {
						return is_array( $variant ) && isset( $variant['slug'] ) && is_string( $variant['slug'] ) && '' !== $variant['slug'] && false === ( $variant['coreCompatible'] ?? true ) ? sanitize_key( $variant['slug'] ) : null;
					},
					(array) ( $manifest['variants'] ?? array() )
				)
			)
		);
	}

	/**
	 * Hides disabled plugin collections from new selections while preserving
	 * individual icon retrieval and server rendering for saved content.
	 *
	 * @param mixed           $response REST response.
	 * @param mixed           $server   REST server.
	 * @param WP_REST_Request $request  REST request.
	 * @return mixed
	 */
	public function filter_core_discovery_response( $response, $server, $request ) {
		return $this->discovery_filter->filter( $response, $server, $request, $this->style_collections, $this->legacy_collections );
	}

	/**
	 * Uses Core's collection filter for style selection without replacing its UI.
	 * Keeps the original namespace registered so existing block names still work.
	 *
	 * @param string $library  Installable library slug.
	 * @param array  $manifest Collection manifest.
	 * @param array  $enabled_variants Variants to expose.
	 * @return string[] Core collection slugs keyed by variant.
	 */
	private function register_style_collections( $library, $manifest, $enabled_variants = array() ) {
		$styles = array();
		if ( ! is_string( $library ) || '' === $library || ! is_array( $manifest ) || ! isset( $manifest['name'] ) || ! is_string( $manifest['name'] ) || '' === trim( $manifest['name'] ) || ! is_array( $enabled_variants ) || empty( $manifest['variants'] ) || ! is_array( $manifest['variants'] ) ) {
			return $styles;
		}
		if ( CustomIconRepository::COLLECTION_SLUG === $library ) {
			// Custom icons are one user-managed set, not a visual style family.
			return $styles;
		}
		if ( $this->uses_manifest_collection_namespace( $manifest ) ) {
			return $styles;
		}

		if ( ! array_key_exists( $library, $this->style_used_variants ) ) {
			$used = array();
			if ( isset( $manifest['icons'] ) ) {
				foreach ( (array) $manifest['icons'] as $icon ) {
					if ( is_array( $icon ) && empty( $icon['archived'] ) && ! empty( $icon['variant'] ) && is_string( $icon['variant'] ) ) {
						$used[] = sanitize_key( $icon['variant'] );
					}
				}
			} else {
				foreach ( $manifest['variants'] as $row ) {
					if ( is_array( $row ) && ! empty( $row['iconCount'] ) && is_string( $row['slug'] ?? null ) ) {
						$used[] = sanitize_key( $row['slug'] );
					}
				}
			}
			$this->style_used_variants[ $library ] = array_values( array_unique( array_filter( $used ) ) );
		}
		$used = $this->style_used_variants[ $library ];
		foreach ( $manifest['variants'] as $variant ) {
			if ( ! is_array( $variant ) || ! isset( $variant['slug'], $variant['label'] ) || ! is_string( $variant['slug'] ) || ! is_string( $variant['label'] ) || '' === $variant['slug'] || 1 !== preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $variant['slug'] ) || '' === $variant['label'] || ! in_array( $variant['slug'], $used, true ) ) {
				continue;
			}
			if ( $enabled_variants && ! in_array( sanitize_key( $variant['slug'] ), $enabled_variants, true ) ) {
				continue;
			}
			$slug = $library . '-' . $variant['slug'];
			if ( $this->register_collection_slug( $slug, array( 'label' => sanitize_text_field( $manifest['name'] . ' - ' . $variant['label'] ) ) ) ) {
				$styles[ $variant['slug'] ]       = $slug;
				$this->style_collections[ $slug ] = $library;
			}
		}

		// Only hide the original group when every enabled variant has a style group.
		$discoverable_variants = $enabled_variants ? array_values( array_intersect( $used, $enabled_variants ) ) : $used;
		if ( $styles && ! array_diff( $discoverable_variants, array_keys( $styles ) ) ) {
			$this->legacy_collections[] = $library;
		}

		return $styles;
	}

	/**
	 * Keeps a sole default variant in its manifest namespace for Core discovery.
	 *
	 * A collection such as Radix has no alternate visual style to select. Its
	 * manifest's `radix/icon-default` names therefore form the Core collection
	 * namespace. Multi-style collections retain their existing style tabs.
	 *
	 * @param array $manifest Collection manifest.
	 * @return bool Whether the manifest namespace should be used directly.
	 */
	private function uses_manifest_collection_namespace( $manifest ) {
		if ( ! is_array( $manifest ) || empty( $manifest['variants'] ) || ! is_array( $manifest['variants'] ) ) {
			return false;
		}

		$variants = array_values(
			array_unique(
				array_filter(
					array_map(
						static function ( $variant ) {
							return is_array( $variant ) && is_string( $variant['slug'] ?? null ) ? sanitize_key( $variant['slug'] ) : '';
						},
						$manifest['variants']
					)
				)
			)
		);

		return array( 'default' ) === $variants;
	}

	/**
	 * Registers the former style namespace only when saved content requires it.
	 *
	 * Default-only collections now use their manifest namespace in picker
	 * discovery. The former style namespace remains lazy and hidden, so existing
	 * blocks continue to render without creating a duplicate picker tab.
	 *
	 * @param string $library Library slug.
	 * @param array  $manifest Collection manifest.
	 * @param string $variant Variant slug.
	 */
	private function register_legacy_style_collection( $library, $manifest, $variant ) {
		if ( ! is_string( $library ) || ! is_array( $manifest ) || ! is_string( $variant ) || ! $this->uses_manifest_collection_namespace( $manifest ) || ! isset( $manifest['name'] ) || ! is_string( $manifest['name'] ) || '' === trim( $manifest['name'] ) ) {
			return;
		}

		$style = $library . '-' . sanitize_key( $variant );
		if ( $this->register_collection_slug( $style, array( 'label' => sanitize_text_field( $manifest['name'] . ' - ' . ucfirst( sanitize_key( $variant ) ) ) ) ) ) {
			$this->legacy_collections[] = $style;
		}
	}

	/**
	 * Registers a style namespace to keep an archived saved icon resolvable.
	 *
	 * @param string $library Owning library identifier.
	 * @param array  $manifest Library manifest.
	 * @param string $variant Original style identifier.
	 * @param string $style Core style namespace.
	 */
	private function register_archived_style_collection( $library, $manifest, $variant, $style ) {
		if ( ! is_string( $style ) || 1 !== preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $style ) || ! isset( $manifest['name'] ) || ! is_string( $manifest['name'] ) ) {
			return; }
		if ( $this->register_collection_slug( $style, array( 'label' => sanitize_text_field( $manifest['name'] . ' - ' . ucfirst( sanitize_key( $variant ) ) ) ) ) ) {
			$this->style_collections[ $style ] = $library;
		}
	}

	/**
	 * Preserves names saved before Heroicons sizes were replaced by style labels.
	 *
	 * The current manifest exposes only style variants. The old size-based files
	 * remain bundled as compatibility sources, but their namespaces are never
	 * added to Core's discovery responses.
	 *
	 * @param string $library Library slug.
	 * @param array  $icon    Manifest icon row.
	 * @param string $requested_name Optional single legacy name.
	 */
	private function register_heroicons_legacy_name( $library, $icon, $requested_name = '' ) {
		if ( 'heroicons' !== $library || ! is_array( $icon ) || ! isset( $icon['variant'], $icon['path'], $icon['coreIconName'] ) || ! is_string( $icon['variant'] ) || ! is_string( $icon['path'] ) || ! is_string( $icon['coreIconName'] ) || 'solid' !== sanitize_key( $icon['variant'] ) ) {
			return;
		}

		$base_name = basename( $icon['path'], '.svg' );
		if ( '' === $base_name || 1 !== preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $base_name ) || false === strpos( $icon['coreIconName'], $library . '/' ) ) {
			return;
		}

		foreach ( array( '24-solid', '20-solid', '16-solid' ) as $legacy_variant ) {
			$legacy_icon                 = $icon;
			$legacy_icon['coreIconName'] = $library . '/' . $base_name . '-' . $legacy_variant;
			if ( $requested_name && $requested_name !== $legacy_icon['coreIconName'] ) {
				continue;
			}
			$legacy_icon['path'] = $legacy_variant . '/' . $base_name . '.svg';
			$this->register_icon( $library, $legacy_icon );
		}
	}

	/**
	 * Registers one collection.
	 *
	 * @param string     $collection_slug Collection slug.
	 * @param array|null $manifest        Collection manifest.
	 * @return bool
	 */
	private function register_collection( $collection_slug, $manifest ) {
		if ( ! is_string( $collection_slug ) || '' === $collection_slug || ! is_array( $manifest ) || ! is_string( $manifest['name'] ?? null ) || '' === trim( $manifest['name'] ) || ( isset( $manifest['icons'] ) ? empty( $manifest['icons'] ) || ! is_array( $manifest['icons'] ) : empty( $manifest['iconCount'] ) ) ) {
			return false;
		}

		$args = array(
			'label' => sanitize_text_field( $manifest['name'] ),
		);

		if ( isset( $manifest['description'] ) && is_string( $manifest['description'] ) && '' !== trim( $manifest['description'] ) ) {
			$args['description'] = sanitize_text_field( $manifest['description'] );
		}

		return $this->register_collection_slug( $collection_slug, $args );
	}

	/**
	 * Registers a Core collection once, tolerating repeated hook invocations.
	 *
	 * @param string $slug Collection slug.
	 * @param array  $args Collection arguments.
	 * @return bool
	 */
	private function register_collection_slug( $slug, $args ) {
		if ( ! is_string( $slug ) || 1 !== preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug ) || ! is_array( $args ) || ! isset( $args['label'] ) || ! is_string( $args['label'] ) || '' === trim( $args['label'] ) ) {
			return false;
		}
		if ( isset( $this->registered_collections[ $slug ] ) ) {
			return $this->registered_collections[ $slug ];
		}

		if ( class_exists( 'WP_Icon_Collections_Registry' ) && method_exists( 'WP_Icon_Collections_Registry', 'get_instance' ) ) {
			$registry = \WP_Icon_Collections_Registry::get_instance();
			if ( method_exists( $registry, 'is_registered' ) && $registry->is_registered( $slug ) ) {
				$this->registered_collections[ $slug ] = true;
				return true;
			}
		}

		$this->registered_collections[ $slug ] = (bool) wp_register_icon_collection( $slug, $args );
		if ( $this->registered_collections[ $slug ] ) {
			$this->owned_collections[ $slug ] = $args;
		}
		return $this->registered_collections[ $slug ];
	}

	/**
	 * Registers one icon row.
	 *
	 * @param string $collection_slug Collection slug.
	 * @param array  $icon            Manifest icon row.
	 * @param string $style_slug      Optional Core style collection namespace.
	 * @param string $search          Sanitized Core REST search.
	 */
	private function register_icon( $collection_slug, $icon, $style_slug = '', $search = '' ) {
		if ( ! is_string( $collection_slug ) || 1 !== preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $collection_slug ) || ! is_array( $icon ) || ! isset( $icon['coreIconName'], $icon['label'], $icon['path'] ) || ! is_string( $icon['coreIconName'] ) || ! is_string( $icon['label'] ) || ! is_string( $icon['path'] ) || '' === trim( $icon['coreIconName'] ) || '' === trim( $icon['label'] ) || '' === trim( $icon['path'] ) || ! is_string( $style_slug ) ) {
			return;
		}
		if ( 1 !== preg_match( '/^' . preg_quote( $collection_slug, '/' ) . '\/[a-z0-9][a-z0-9_-]*$/', $icon['coreIconName'] ) || ( $style_slug && 1 !== preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $style_slug ) ) ) {
			return;
		}

		$core_icon_name = sanitize_text_field( $icon['coreIconName'] );
		if ( 0 !== strpos( $core_icon_name, $collection_slug . '/' ) ) {
			return;
		}

		if ( $style_slug ) {
			$core_icon_name = $style_slug . substr( $core_icon_name, strlen( $collection_slug ) );
		}
		if ( isset( $this->registered_icons[ $core_icon_name ] ) ) {
			return;
		}

		if ( class_exists( 'WP_Icons_Registry' ) && method_exists( 'WP_Icons_Registry', 'get_instance' ) ) {
			$registry = \WP_Icons_Registry::get_instance();
			if ( method_exists( $registry, 'is_registered' ) && $registry->is_registered( $core_icon_name ) ) {
				$this->registered_icons[ $core_icon_name ] = true;
				return;
			}
		}

		$icon_args = array( 'label' => sanitize_text_field( $icon['label'] ) );
		// Core filters before it opens file paths, but sanitizes inline artwork
		// immediately. Our registrations supply name and label, no keywords.
		// Match Core's empty('0') behavior and leave other providers to Core.
		if ( ! empty( $search ) && false === stripos( $core_icon_name, $search ) && false === stripos( $icon_args['label'], $search ) ) {
			return;
		}

		$stroked   = $this->is_core_incompatible_icon( $collection_slug, $icon );
		$file_path = $stroked ? null : $this->collection_registry->get_svg_path( $collection_slug, $icon['path'] );
		if ( null !== $file_path ) {
			$icon_args['file_path'] = $file_path;
		} else {
			$content = $stroked ? $this->get_marked_stroked_content( $collection_slug, $icon['path'] ) : $this->collection_registry->get_svg_content( $collection_slug, $icon['path'] );
			if ( ! is_string( $content ) || '' === trim( $content ) ) {
				return;
			}
			$icon_args['content'] = $content;
		}

		$this->registered_icons[ $core_icon_name ] = (bool) wp_register_icon( $core_icon_name, $icon_args );
		if ( $this->registered_icons[ $core_icon_name ] ) {
			// Core sanitizes inline artwork on registration. Track that exact value
			// for ownership checks on blog switches, without hydrating file paths.
			if ( isset( $icon_args['content'], $registry ) && method_exists( $registry, 'get_registered_icon' ) ) {
				$registered = $registry->get_registered_icon( $core_icon_name );
				// Share Core's array by value (copy-on-write) where possible.
				if ( isset( $registered['content'], $registered['label'] ) && $registered['label'] === $icon_args['label'] && ! array_key_exists( 'file_path', $registered ) ) {
					$icon_args = $registered;
				} else {
					$icon_args['content'] = $registered['content'] ?? $icon_args['content'];
				}
			}
			$this->owned_icons[ $core_icon_name ] = $icon_args;
		}
	}

	/**
	 * Determines whether an icon needs a CSS presentation marker.
	 *
	 * @param string $collection_slug Collection slug.
	 * @param array  $icon            Manifest icon row.
	 * @return bool
	 */
	private function is_core_incompatible_icon( $collection_slug, $icon ) {
		$variant = isset( $icon['variant'] ) && is_string( $icon['variant'] ) ? sanitize_key( $icon['variant'] ) : '';

		return '' !== $variant && in_array( $variant, $this->core_incompatible_variants[ $collection_slug ] ?? array(), true );
	}

	/**
	 * Adds a safe marker class before Core sanitizes stroked SVG attributes.
	 *
	 * Core preserves the root class while removing stroke presentation
	 * attributes. The stylesheet loaded for the editor and frontend restores
	 * those presentation rules without bypassing Core's element allowlist.
	 *
	 * @param string $collection_slug Collection slug.
	 * @param string $relative_path   Manifest-relative SVG path.
	 * @return string|null Marked SVG content, or null when it cannot be parsed.
	 */
	private function get_marked_stroked_content( $collection_slug, $relative_path ) {
		$cache_key = sanitize_key( $collection_slug ) . '|' . ltrim( str_replace( '\\', '/', (string) $relative_path ), '/' );
		if ( array_key_exists( $cache_key, $this->stroked_content_cache ) ) {
			return $this->stroked_content_cache[ $cache_key ];
		}

		$svg = $this->collection_registry->get_svg_content( $collection_slug, $relative_path );
		if ( ! is_string( $svg ) || '' === trim( $svg ) ) {
			$this->stroked_content_cache[ $cache_key ] = null;
			return null;
		}

		$previous = libxml_use_internal_errors( true );
		$document = new \DOMDocument();
		$loaded   = $document->loadXML( $svg, LIBXML_NONET | LIBXML_NOBLANKS );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMDocument exposes this standard property name.
		$root = $document->documentElement;
		if ( ! $loaded || ! $root instanceof \DOMElement ) {
			$this->stroked_content_cache[ $cache_key ] = null;
			return null;
		}
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMElement exposes this standard property name.
		$tag_name = $root->tagName;
		if ( 'svg' !== strtolower( $tag_name ) ) {
			$this->stroked_content_cache[ $cache_key ] = null;
			return null;
		}

		$classes = preg_split( '/\s+/', trim( $root->getAttribute( 'class' ) ), -1, PREG_SPLIT_NO_EMPTY );
		if ( ! in_array( 'icon-library-stroked', $classes, true ) ) {
			$classes[] = 'icon-library-stroked';
		}
		if ( in_array( $collection_slug, array( 'lucide', 'keyline', 'hugeicons' ), true ) ) {
			$classes[] = 'icon-library-stroked-' . $collection_slug;
		}
		$root->setAttribute( 'class', implode( ' ', $classes ) );

		$marked = $document->saveXML( $root );
		if ( ! is_string( $marked ) || '' === trim( $marked ) ) {
			$this->stroked_content_cache[ $cache_key ] = null;
			return null;
		}

		$this->stroked_content_cache[ $cache_key ] = trim( $marked );
		return $this->stroked_content_cache[ $cache_key ];
	}
}
