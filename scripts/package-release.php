<?php
/**
 * Builds a deterministic production ZIP.
 *
 * @package IconLibrary
 */

use IconLibrary\Build\CollectionBuild;
use IconLibrary\Build\BundledIndexBuilder;

$root = dirname( __DIR__ );

if ( 'cli' !== PHP_SAPI ) {
	fwrite( STDERR, "This script must run from the command line.\n" );
	exit( 1 );
}

if ( count( $argv ) > 1 ) {
	fwrite( STDERR, "Usage: php scripts/package-release.php\n" );
	exit( 1 );
}

// Load the same guarded artwork format used by the WordPress runtime.
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', $root . '/' );
}
require_once __DIR__ . '/lib/CollectionBuild.php';
require_once $root . '/src/ArtworkPack.php';
require_once __DIR__ . '/lib/ArtworkPackBuilder.php';
require_once $root . '/src/BundledIconIndex.php';
require_once $root . '/src/IconNameIndex.php';
require_once __DIR__ . '/lib/BundledIndexBuilder.php';

if ( ! class_exists( 'ZipArchive' ) ) {
	fwrite( STDERR, "The Zip extension is required.\n" );
	exit( 1 );
}
if ( ! method_exists( 'ZipArchive', 'setMtimeName' ) ) {
	fwrite( STDERR, "Deterministic packaging requires a PHP Zip extension with ZipArchive::setMtimeName(). Use a build PHP with this method.\n" );
	exit( 1 );
}

$plugin_source = file_get_contents( $root . '/aculect-icon-library.php' );
if ( ! preg_match( '/^[ \t*#@]*Version:\s*(\d+\.\d+\.\d+)/mi', $plugin_source, $version_match ) ) {
	fwrite( STDERR, "Plugin version could not be read.\n" );
	exit( 1 );
}
$version = $version_match[1];

$readme = file_get_contents( $root . '/readme.txt' );
if ( ! preg_match( '/^Stable tag:\s*(\S+)/mi', $readme, $stable_match ) || $version !== $stable_match[1] ) {
	fwrite( STDERR, "Plugin version and readme stable tag do not match.\n" );
	exit( 1 );
}

$files           = array(
	'.' => array(
		'aculect-icon-library.php',
		'uninstall.php',
		'readme.txt',
		'LICENSE.md',
		'assets/admin.css',
		'assets/aculect-icon.svg',
		'assets/admin.js',
		'assets/build/custom-icons-dataviews.asset.php',
		'assets/build/custom-icons-dataviews.js',
		'assets/build/uploaded-icons-table.js',
		'assets/src/custom-icons-dataviews.js',
		'assets/icons.css',
		'assets/picker-compat.css',
		'assets/bounded-picker.js',
		'assets/bounded-picker.css',
	),
);
$files['.']      = array_merge(
	$files['.'],
	array_map(
		static function ( $file ) {
			return 'src/' . $file . '.php';
		},
		array(
			'AbilityRegistrar',
			'ArtworkPack',
			'BundledIconIndex',
			'AdminActions',
			'AdminPage',
			'BlockTreeEditor',
			'CollectionRegistry',
			'CoreDiscoveryFilter',
			'CoreIconMetadataReader',
			'CoreIconRegistrar',
			'CorePickerEndpoint',
			'CorePickerPage',
			'CustomIconRepository',
			'IconLabel',
			'CustomIconListing',
			'CustomSvgNormalizer',
			'DatabaseTransaction',
			'IconBlockService',
			'IconNameIndex',
			'InstalledLibraryRepository',
			'LibraryJobStore',
			'LibraryPackagePublisher',
			'ManifestLoader',
			'OptionMutationLock',
			'Plugin',
			'PostContentWriter',
			'RestController',
			'SvgSanitizer',
		)
	)
);
$generated_files = array();
$profile         = array(
	'schema_version' => 1,
	'profile'        => 'bundled',
	'icon_families'  => array(),
);

$icons_root = $root . '/assets/icons';
if ( is_link( $root . '/assets' ) || is_link( $icons_root ) || ! is_dir( $icons_root ) ) {
	fwrite( STDERR, "Invalid bundled artwork root.\n" );
	exit( 1 );
}
foreach ( glob( $icons_root . '/*/manifest.json' ) as $manifest_path ) {
	$collection = basename( dirname( $manifest_path ) );
	$base       = dirname( $manifest_path );
	if ( is_link( $base ) ) {
		fwrite( STDERR, "Invalid bundled family directory.\n" );
		exit( 1 );
	}
	$source_file     = static function ( $path ) use ( $base ) {
		try {
			return CollectionBuild::get_contained_source_file( $base, $path );
		} catch ( RuntimeException $exception ) {
			fwrite( STDERR, sprintf( "Invalid bundled file: %s (%s)\n", $path, $exception->getMessage() ) );
			exit( 1 );
		}
	};
	$manifest        = json_decode( file_get_contents( $source_file( 'manifest.json' ) ), true );
	$manifest_errors = is_array( $manifest ) ? CollectionBuild::validate_manifest( $manifest, $base ) : array( 'Manifest must decode to an object.' );
	if ( ! is_array( $manifest ) || ! empty( $manifest_errors ) || 0 !== strcmp( $collection, $manifest['slug'] ?? '' ) ) {
		fwrite( STDERR, sprintf( "Collection manifest is invalid: %s\n", $collection ) );
		foreach ( $manifest_errors as $manifest_error ) {
			fwrite( STDERR, sprintf( "- %s\n", $manifest_error ) );
		}
		exit( 1 );
	}
	$artwork = array();
	foreach ( $manifest['icons'] as $icon ) {
		if ( empty( $icon['path'] ) || false !== strpos( $icon['path'], '..' ) ) {
			fwrite( STDERR, "Manifest contains an unsafe icon path.\n" );
			exit( 1 );
		}
		$artwork[ $icon['path'] ] = file_get_contents( $source_file( $icon['path'] ) );
	}

	// Keep the old Heroicons size paths available for blocks saved before the
	// collection moved to style-based variants.
	if ( 'heroicons' === $collection ) {
		foreach ( array( '16-solid', '20-solid', '24-solid' ) as $legacy_variant ) {
			foreach ( glob( $root . '/assets/icons/heroicons/' . $legacy_variant . '/*.svg' ) as $legacy_file ) {
				try {
					$resolved = $source_file( $legacy_variant . '/' . basename( $legacy_file ) );
					$artwork[ $legacy_variant . '/' . basename( $legacy_file ) ] = CollectionBuild::normalize_svg( file_get_contents( $resolved ), true ) . "\n";
				} catch ( RuntimeException $exception ) {
					fwrite( STDERR, sprintf( "Legacy SVG is invalid: %s (%s)\n", $legacy_file, $exception->getMessage() ) );
					exit( 1 );
				}
			}
		}
	}
	try {
		list( $catalog, $compact_manifest, $pack ) = BundledIndexBuilder::build( $manifest, $artwork );
	} catch ( RuntimeException $exception ) {
		fwrite( STDERR, $exception->getMessage() . "\n" );
		exit( 1 );
	}
	$generated_files[ 'assets/icons/' . $collection . '/catalog-index.json' ] = $catalog;
	$generated_files[ 'assets/icons/' . $collection . '/artwork.json' ]       = $pack;
	$json_names = array( 'manifest.json', 'metadata.json' );
	if ( file_exists( $base . '/exclusions.json' ) || is_link( $base . '/exclusions.json' ) ) {
		$json_names[] = 'exclusions.json';
	}
	foreach ( $json_names as $json_name ) {
		$json_path = 'assets/icons/' . $collection . '/' . $json_name;
		$decoded   = 'manifest.json' === $json_name ? (object) $compact_manifest : json_decode( file_get_contents( $source_file( $json_name ) ) );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_object( $decoded ) ) {
			fwrite( STDERR, "Invalid bundled JSON: $json_path\n" );
			exit( 1 );
		}
		$compact = json_encode( $decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_string( $compact ) ) {
			fwrite( STDERR, "Invalid bundled JSON: $json_path\n" );
			exit( 1 );
		}
		$generated_files[ $json_path ] = $compact . "\n";
	}
	$files['.'][] = 'assets/icons/' . $collection . '/LICENSE';
	if ( 'fluent-ui' === $collection ) {
		$source_file( 'NOTICE' );
		$files['.'][] = 'assets/icons/fluent-ui/NOTICE';
	}
	$profile['icon_families'][] = $collection;
}

sort( $profile['icon_families'] );
$reviewed_families = array( 'bootstrap-icons', 'fluent-ui', 'font-awesome', 'heroicons', 'hugeicons', 'iconoir', 'ionicons', 'keyline', 'lucide', 'material-icons', 'phosphor', 'radix', 'rune', 'tabler-icons' );
if ( $profile['icon_families'] !== $reviewed_families ) {
	fwrite( STDERR, "Bundled families differ from the reviewed package inventory.\n" );
	exit( 1 );
}

// The new importers pin their sources. Do not silently omit or replace notices on repack.
$notices = array(
	'fluent-ui/LICENSE' => '69bc45dc42b9acb96a69823adbc6ae538374e3c0bde169b855b32c48eaaef52f',
	'fluent-ui/NOTICE'  => '2fb367a84df52c8b6f8401119708014b327f595554d41712d7407151c9ce73ef',
	'hugeicons/LICENSE' => '1658d8213209df7b9b86dfc05d724ede48d00dbc27abc15976ec7adec9601cde',
	'keyline/LICENSE'   => 'c9eaf07fee7f7eed72daec177408132b0a48eca8db0c831e1f7bf28e3b1ccefc',
	'lucide/LICENSE'    => 'b495047bd93a9b06913511076f504daba17d5bbeb3e0650f3bb53a4220329c57',
);
foreach ( $notices as $name => $expected ) {
	$notice = CollectionBuild::get_contained_source_file( $icons_root, $name );
	if ( ! hash_equals( $expected, hash_file( 'sha256', $notice ) ) ) {
		fwrite( STDERR, "Review the changed upstream notice before packaging: $name\n" );
		exit( 1 );
	}
}

$profile_json = json_encode( $profile, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
if ( ! is_string( $profile_json ) ) {
	fwrite( STDERR, "Package profile could not be encoded.\n" );
	exit( 1 );
}
$generated_files['data/package-profile.json'] = $profile_json . "\n";

$files = array_values( array_unique( $files['.'] ) );
sort( $files );

foreach ( $files as $relative_path ) {
	$source_path = $root . '/' . $relative_path;
	$resolved    = realpath( $source_path );
	if ( false === $resolved || is_link( $source_path ) || 0 !== strpos( $resolved, $root . DIRECTORY_SEPARATOR ) || ! is_file( $resolved ) || ! is_readable( $resolved ) ) {
		fwrite( STDERR, sprintf( "Package file is unreadable: %s\n", $relative_path ) );
		exit( 1 );
	}
}

$build_dir = $root . '/build';
if ( ! is_dir( $build_dir ) && ! mkdir( $build_dir, 0775, true ) ) {
	fwrite( STDERR, "Build directory could not be created.\n" );
	exit( 1 );
}

$suffix      = '.' . $version;
$destination = $build_dir . '/aculect-icon-library' . $suffix . '.zip';
$temporary   = $destination . '.tmp';
if ( file_exists( $temporary ) ) {
	unlink( $temporary );
}

$zip = new ZipArchive();
if ( true !== $zip->open( $temporary, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
	fwrite( STDERR, "Release ZIP could not be created.\n" );
	exit( 1 );
}

$timestamp = 946684800;
foreach ( $files as $relative_path ) {
	$archive_path = 'aculect-icon-library/' . $relative_path;
	$added        = $zip->addFile( $root . '/' . $relative_path, $archive_path );
	if ( ! $added || ! $zip->setMtimeName( $archive_path, $timestamp ) || ! $zip->setCompressionName( $archive_path, ZipArchive::CM_DEFLATE, 9 ) ) {
		$zip->close();
		fwrite( STDERR, sprintf( "Could not add package file: %s\n", $relative_path ) );
		exit( 1 );
	}
}
foreach ( $generated_files as $relative_path => $content ) {
	$archive_path = 'aculect-icon-library/' . $relative_path;
	$added        = $zip->addFromString( $archive_path, $content );
	if ( ! $added || ! $zip->setMtimeName( $archive_path, $timestamp ) || ! $zip->setCompressionName( $archive_path, ZipArchive::CM_DEFLATE, 9 ) ) {
		$zip->close();
		fwrite( STDERR, sprintf( "Could not add package file: %s\n", $relative_path ) );
		exit( 1 );
	}
}
if ( ! $zip->close() ) {
	fwrite( STDERR, "Release ZIP could not be closed.\n" );
	exit( 1 );
}

if ( filesize( $temporary ) >= 10000000 ) {
	unlink( $temporary );
	fwrite( STDERR, "Release ZIP must be under 10,000,000 bytes for WordPress.org submission.\n" );
	exit( 1 );
}

if ( ! rename( $temporary, $destination ) ) {
	fwrite( STDERR, "Release ZIP could not be finalized.\n" );
	exit( 1 );
}

$verification = new ZipArchive();
$opened       = $verification->open( $destination );
// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive exposes this standard property name.
$entry_count = true === $opened ? $verification->numFiles : 0;
if ( true !== $opened || count( $files ) + count( $generated_files ) !== $entry_count ) {
	if ( true === $opened ) {
		$verification->close();
	}
	fwrite( STDERR, "Release ZIP verification failed.\n" );
	exit( 1 );
}
$profile_entry    = $verification->getFromName( 'aculect-icon-library/data/package-profile.json' );
$verified_profile = is_string( $profile_entry ) ? json_decode( $profile_entry, true ) : null;
$profile_schema   = is_array( $verified_profile ) ? ( $verified_profile['schema_version'] ?? null ) : null;
$profile_name     = is_array( $verified_profile ) ? ( $verified_profile['profile'] ?? null ) : null;
$profile_families = is_array( $verified_profile ) ? ( $verified_profile['icon_families'] ?? null ) : null;
if ( ! is_array( $verified_profile ) || 1 !== $profile_schema || 'bundled' !== $profile_name || $profile['icon_families'] !== $profile_families ) {
	$verification->close();
	fwrite( STDERR, "Package profile verification failed.\n" );
	exit( 1 );
}
$allowed_files = array_fill_keys( array_merge( $files, array_keys( $generated_files ) ), true );
for ( $index = 0; $index < $entry_count; ++$index ) {
	$name = $verification->getNameIndex( $index );
	if ( ! is_string( $name ) ) {
		continue;
	}
	if ( CollectionBuild::is_unexpected_bundled_path( $name, $allowed_files ) ) {
		$verification->close();
		fwrite( STDERR, "Package contains an unexpected bundled-library path.\n" );
		exit( 1 );
	}
	if ( preg_match( '#^aculect-icon-library/(src/(LibraryInstaller|LibraryAdminController|LibraryPackageValidator|TrustedLibraryCatalog|LibraryDiscoveryCatalog|LibraryDiscoveryController|LegacyAssetStore|LegacyMigration)\.php|assets/library-installer\.js|data/library-catalog\.json)$#', $name ) ) {
		$verification->close();
		fwrite( STDERR, "Package contains deferred runtime installation or migration code.\n" );
		exit( 1 );
	}
}
$verification->close();

printf(
	"Built %s (%d files, sha256 %s).\n",
	$destination,
	count( $files ) + count( $generated_files ),
	hash_file( 'sha256', $destination )
);
