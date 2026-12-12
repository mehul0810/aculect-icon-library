<?php
/**
 * Import pinned Lucide artwork with native stroked path geometry.
 *
 * Usage: php scripts/import-lucide.php /path/to/lucide-checkout
 *
 * @package IconLibrary
 */

use IconLibrary\Build\CollectionBuild;

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

require_once __DIR__ . '/lib/CollectionBuild.php';
require_once __DIR__ . '/lib/LucideGeometry.php';

$revision = '3b9ea6d08707edc439f25a4c354cb0d6b8bee973';
$upstream = 'https://github.com/lucide-icons/lucide';
$source   = $argv[1] ?? '';
CollectionBuild::validate_source_checkout( $source, $upstream, 'LICENSE' );
// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec -- CLI importer verifies the source revision.
$head = trim( (string) shell_exec( 'git -C ' . escapeshellarg( $source ) . ' rev-parse HEAD' ) );
if ( $head !== $revision ) {
	throw new RuntimeException( 'Unexpected Lucide revision.' );
}
$source = realpath( $source );
$files  = glob( $source . '/icons/*.svg' );
sort( $files, SORT_STRING );
if ( 1848 !== count( $files ) ) {
	throw new RuntimeException( 'Unexpected Lucide icon count.' );
}
$destination = dirname( __DIR__ ) . '/assets/icons/lucide';
if ( file_exists( $destination ) || is_link( $destination ) ) {
	throw new RuntimeException( 'Refusing to replace an existing collection.' );
}
$target = dirname( __DIR__ ) . '/assets/icons/.lucide-build-' . bin2hex( random_bytes( 8 ) );
if ( ! mkdir( $target, 0755 ) ) {
	throw new RuntimeException( 'Cannot create temporary Lucide collection.' );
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
mkdir( $target . '/outline', 0755 );
copy( CollectionBuild::get_contained_source_file( $source, 'LICENSE' ), $target . '/LICENSE' );
$icons      = array();
$categories = array();
$excluded   = array(
	'airplay'             => 'Third-party AirPlay mark.',
	'app-window-mac'      => 'Third-party platform-specific name.',
	'bluetooth'           => 'Third-party Bluetooth symbol.',
	'bluetooth-connected' => 'Third-party Bluetooth symbol.',
	'bluetooth-off'       => 'Third-party Bluetooth symbol.',
	'bluetooth-searching' => 'Third-party Bluetooth symbol.',
	'cast'                => 'Third-party cast mark.',
	'creative-commons'    => 'Third-party Creative Commons mark.',
	'nfc'                 => 'Contactless symbol pending rights review.',
	'smartphone-nfc'      => 'Contactless symbol pending rights review.',
	'usb'                 => 'USB trident symbol pending rights review.',
);
foreach ( $files as $file ) {
	$slug = basename( $file, '.svg' );
	if ( 1 !== preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug ) ) {
		throw new RuntimeException( 'Invalid Lucide slug: ' . $slug );
	}
	if ( isset( $excluded[ $slug ] ) ) {
		continue;
	}
	$svg_path  = CollectionBuild::get_contained_source_file( $source, 'icons/' . $slug . '.svg' );
	$json_path = CollectionBuild::get_contained_source_file( $source, 'icons/' . $slug . '.json' );
	$metadata  = json_decode( file_get_contents( $json_path ), true, 512, JSON_THROW_ON_ERROR );
	$groups    = $metadata['categories'] ?? null;
	$tags      = $metadata['tags'] ?? null;
	if ( ! is_array( $groups ) || ! is_array( $tags ) || array_filter( $groups, 'is_string' ) !== $groups || array_filter( $tags, 'is_string' ) !== $tags ) {
		throw new RuntimeException( 'Invalid Lucide metadata: ' . $slug );
	}
	foreach ( $groups as $group ) {
		$categories[ $group ] = ( $categories[ $group ] ?? 0 ) + 1;
	}
	$content  = LucideGeometry::convert( file_get_contents( $svg_path ) ) . "\n";
	$relative = 'outline/' . $slug . '.svg';
	file_put_contents( $target . '/' . $relative, $content );
	$icons[] = array(
		'id'           => 'lucide/outline/' . $slug,
		'coreIconName' => 'lucide/' . $slug . '-outline',
		'label'        => ucwords( str_replace( '-', ' ', $slug ) ),
		'variant'      => 'outline',
		'categories'   => $groups,
		'keywords'     => array_values( array_unique( array_merge( explode( '-', $slug ), $tags ) ) ),
		'path'         => $relative,
		'sha256'       => hash( 'sha256', $content ),
	);
}
ksort( $categories, SORT_STRING );
$category_rows = array();
foreach ( $categories as $slug => $count ) {
	$category_rows[] = array(
		'slug'      => $slug,
		'label'     => ucwords( str_replace( '-', ' ', $slug ) ),
		'iconCount' => $count,
	);
}
$manifest = array(
	'schemaVersion' => 2,
	'slug'          => 'lucide',
	'name'          => 'Lucide',
	'description'   => 'Lucide outline icons with native strokes.',
	'version'       => '1.47.0',
	'license'       => array(
		'name' => 'ISC AND MIT',
		'url'  => $upstream . '/blob/' . $revision . '/LICENSE',
	),
	'source'        => array(
		'name'     => 'lucide-icons/lucide',
		'url'      => $upstream,
		'revision' => $revision,
	),
	'variants'      => array(
		array(
			'slug'           => 'outline',
			'label'          => 'Outline',
			'coreCompatible' => false,
			'defaultEnabled' => true,
			'iconCount'      => count( $icons ),
		),
	),
	'categories'    => $category_rows,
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
			'slug'              => 'lucide',
			'version'           => '1.47.0',
			'sourceRevision'    => $revision,
			'includedIconCount' => count( $icons ),
			'excludedIconCount' => count( $exclusions ),
			'exclusions'        => $exclusions,
		),
		JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
	) . "\n"
);
if ( file_exists( $destination ) || is_link( $destination ) || ! rename( $target, $destination ) ) {
	throw new RuntimeException( 'Cannot safely finalize Lucide collection.' );
}
$finalized = true;
printf( "Imported %d Lucide icons.\n", count( $icons ) );
