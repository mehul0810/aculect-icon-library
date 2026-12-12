<?php
/**
 * Import pinned Keyline rounded Stroke icons.
 *
 * Usage: php scripts/import-keyline.php /path/to/keyline-checkout
 *
 * @package IconLibrary
 */

use IconLibrary\Build\CollectionBuild;

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
require_once __DIR__ . '/lib/CollectionBuild.php';
require_once __DIR__ . '/lib/KeylineGeometry.php';

$revision = '0a4385b467690653498a67917e554d1de6a6bfd1';
$upstream = 'https://github.com/keyline-icons/keyline-icons';
$source   = $argv[1] ?? '';
CollectionBuild::validate_source_checkout( $source, $upstream, 'LICENSE' );
// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec -- Build-only revision verification.
$head = trim( (string) shell_exec( 'git -C ' . escapeshellarg( $source ) . ' rev-parse HEAD' ) );
if ( $head !== $revision ) {
	throw new RuntimeException( 'Unexpected Keyline revision.' );
}
$source = realpath( $source );
$files  = glob( $source . '/icons/stroke/*.svg' );
sort( $files, SORT_STRING );
if ( 1000 !== count( $files ) ) {
	throw new RuntimeException( 'Unexpected Keyline Stroke icon count.' );
}
$destination = dirname( __DIR__ ) . '/assets/icons/keyline';
if ( file_exists( $destination ) || is_link( $destination ) ) {
	throw new RuntimeException( 'Refusing to replace an existing collection.' );
}
$target = dirname( __DIR__ ) . '/assets/icons/.keyline-build-' . bin2hex( random_bytes( 8 ) );
if ( ! mkdir( $target, 0755 ) ) {
	throw new RuntimeException( 'Cannot create temporary Keyline collection.' );
}
$finalized = false;
CollectionBuild::register_shutdown_cleanup(
	$finalized,
	$target,
	static function ( $path ) {
		$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $iterator as $item ) {
			if ( $item->isDir() && ! $item->isLink() ) {
				rmdir( $item->getPathname() );
			} else {
				unlink( $item->getPathname() );
			}
		}
		rmdir( $path );
	}
);
mkdir( $target . '/stroke', 0755 );
copy( CollectionBuild::get_contained_source_file( $source, 'LICENSE' ), $target . '/LICENSE' );
$keywords_data = json_decode( file_get_contents( CollectionBuild::get_contained_source_file( $source, 'lib/icon-keywords.json' ) ), true, 512, JSON_THROW_ON_ERROR );
$keyword_map   = $keywords_data['keywords'] ?? null;
if ( ! is_array( $keyword_map ) ) {
	throw new RuntimeException( 'Invalid upstream keyword map.' );
}
$excluded = array(
	'airplay'         => 'Third-party AirPlay mark.',
	'airpods'         => 'Third-party product-specific imagery.',
	'airpods-open'    => 'Third-party product-specific imagery.',
	'bluetooth'       => 'Third-party Bluetooth mark.',
	'cast'            => 'Third-party cast mark.',
	'smartphone-cast' => 'Third-party cast mark.',
	'usb'             => 'USB trident symbol pending rights review.',
	'vision-pro'      => 'Third-party product-specific imagery.',
);
$icons    = array();
foreach ( $files as $file ) {
	$slug = basename( $file, '.svg' );
	if ( 1 !== preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug ) ) {
		throw new RuntimeException( 'Invalid icon slug: ' . $slug );
	}
	if ( isset( $excluded[ $slug ] ) ) {
		continue;
	}
	$tags = $keyword_map[ $slug ] ?? array();
	if ( ! is_array( $tags ) || array_filter( $tags, 'is_string' ) !== $tags ) {
		throw new RuntimeException( 'Invalid icon keywords: ' . $slug );
	}
	$svg_path = CollectionBuild::get_contained_source_file( $source, 'icons/stroke/' . $slug . '.svg' );
	$content  = KeylineGeometry::normalize( file_get_contents( $svg_path ) ) . "\n";
	$relative = 'stroke/' . $slug . '.svg';
	file_put_contents( $target . '/' . $relative, $content );
	$icons[] = array(
		'id'           => 'keyline/stroke/' . $slug,
		'coreIconName' => 'keyline/' . $slug . '-stroke',
		'label'        => ucwords( str_replace( '-', ' ', $slug ) ),
		'variant'      => 'stroke',
		'categories'   => array( 'general' ),
		'keywords'     => array_values( array_unique( array_merge( explode( '-', $slug ), $tags ) ) ),
		'path'         => $relative,
		'sha256'       => hash( 'sha256', $content ),
	);
}
$manifest = array(
	'schemaVersion' => 2,
	'slug'          => 'keyline',
	'name'          => 'Keyline Icons',
	'description'   => 'Selected rounded Stroke icons from Keyline Icons.',
	'version'       => 'commit 0a4385b',
	'license'       => array(
		'name' => 'MIT',
		'url'  => $upstream . '/blob/' . $revision . '/LICENSE',
	),
	'source'        => array(
		'name'     => 'keyline-icons/keyline-icons',
		'url'      => $upstream,
		'revision' => $revision,
	),
	'variants'      => array(
		array(
			'slug'           => 'stroke',
			'label'          => 'Stroke',
			'coreCompatible' => false,
			'defaultEnabled' => true,
			'iconCount'      => count( $icons ),
		),
	),
	'categories'    => array(
		array(
			'slug'      => 'general',
			'label'     => 'General',
			'iconCount' => count( $icons ),
		),
	),
	'icons'         => $icons,
);
$errors   = CollectionBuild::validate_manifest( $manifest, $target );
if ( $errors ) {
	throw new RuntimeException( implode( "\n", $errors ) );
}
file_put_contents( $target . '/manifest.json', json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n" );
$exclusions = array();
foreach ( $excluded as $name => $reason ) {
	$exclusions[] = array(
		'name'   => $name,
		'reason' => $reason,
	);
}
file_put_contents(
	$target . '/exclusions.json',
	json_encode(
		array(
			'schemaVersion'     => 1,
			'slug'              => 'keyline',
			'sourceRevision'    => $revision,
			'includedIconCount' => count( $icons ),
			'excludedIconCount' => count( $exclusions ),
			'exclusions'        => $exclusions,
		),
		JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
	) . "\n"
);
if ( file_exists( $destination ) || is_link( $destination ) || ! rename( $target, $destination ) ) {
	throw new RuntimeException( 'Cannot safely finalize Keyline collection.' );
}
$finalized = true;
printf( "Imported %d Keyline Stroke icons.\n", count( $icons ) );
