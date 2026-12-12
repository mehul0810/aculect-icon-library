<?php
/**
 * Imports an explicitly pinned 24px Fluent UI Regular/Filled compatible subset.
 *
 * Usage: php scripts/import-fluent-ui.php /path/to/extracted-pinned-source
 *
 * Extract the 24px assets and root LICENSE and NOTICE from the pinned official
 * source archive first. The importer verifies all input bytes as one inventory.
 * It only writes to a new target directory and never replaces existing work.
 *
 * @package IconLibrary
 */

use IconLibrary\Build\CollectionBuild;

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
require_once __DIR__ . '/lib/CollectionBuild.php';

const FLUENT_REVISION  = '9cf8af0f95a555918a60b8147a2f33a6a1248442';
const FLUENT_INVENTORY = 'c92ed0382d1cc2a8412180e5765e831d0245acb97bf166b93c01278932ca25b1';
const FLUENT_LICENSE   = '69bc45dc42b9acb96a69823adbc6ae538374e3c0bde169b855b32c48eaaef52f';
const FLUENT_NOTICE    = '2fb367a84df52c8b6f8401119708014b327f595554d41712d7407151c9ce73ef';

if ( 2 !== $argc || ! is_dir( $argv[1] ) ) {
	fwrite( STDERR, "Usage: php scripts/import-fluent-ui.php /path/to/extracted-pinned-source\n" );
	exit( 1 );
}
$source = realpath( $argv[1] );
$target = dirname( __DIR__ ) . '/assets/icons/fluent-ui';
if ( false === $source || is_link( $argv[1] ) || file_exists( $target ) || is_link( $target ) ) {
	fwrite( STDERR, "Source must be a real directory and the target must not exist.\n" );
	exit( 1 );
}
foreach ( array(
	'LICENSE' => FLUENT_LICENSE,
	'NOTICE'  => FLUENT_NOTICE,
) as $name => $expected ) {
	$file = CollectionBuild::get_contained_source_file( $source, $name );
	if ( ! hash_equals( $expected, hash_file( 'sha256', $file ) ) ) {
		throw new RuntimeException( 'Pinned Fluent license or notice does not match.' );
	}
}
$paths = array_merge( glob( $source . '/assets/*/SVG/*_24_filled.svg' ), glob( $source . '/assets/*/SVG/*_24_regular.svg' ) );
sort( $paths, SORT_STRING );
$inventory = hash_init( 'sha256' );
foreach ( $paths as $path ) {
	$relative = substr( $path, strlen( $source ) + 1 );
	$resolved = CollectionBuild::get_contained_source_file( $source, $relative );
	hash_update( $inventory, $relative . "\0" . hash_file( 'sha256', $resolved ) . "\n" );
}
if ( 4980 !== count( $paths ) || ! hash_equals( FLUENT_INVENTORY, hash_final( $inventory ) ) ) {
	throw new RuntimeException( 'Fluent 24px source inventory differs from the pinned archive.' );
}

/**
 * Drop root fill=none only when its removal cannot alter child fill.
 *
 * @param string $content Pinned source SVG.
 * @return string Normalized monochrome artwork.
 * @throws RuntimeException When a shape or its fill cannot be preserved.
 */
function fluent_normalize( $content ) {
	if ( false !== stripos( $content, '<!doctype' ) || false !== stripos( $content, '<!entity' ) ) {
		throw new RuntimeException( 'Document declarations rejected.' );
	}
	$prior = libxml_use_internal_errors( true );
	$doc   = new DOMDocument();
	$ok    = $doc->loadXML( $content, LIBXML_NONET | LIBXML_NOBLANKS );
	libxml_clear_errors();
	libxml_use_internal_errors( $prior );
	// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Native DOMDocument property.
	$root = $doc->documentElement;
	if ( ! $ok || ! $root instanceof DOMElement ) {
		throw new RuntimeException( 'Invalid SVG.' );
	}
	if ( 'none' === $root->getAttribute( 'fill' ) ) {
		foreach ( $doc->getElementsByTagName( '*' ) as $node ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Native DOMElement property.
			if ( ! in_array( strtolower( $node->tagName ), array( 'path', 'circle', 'ellipse', 'rect', 'polygon', 'polyline', 'line' ), true ) ) {
				continue;
			}
			$parent = $node;
			while ( $parent instanceof DOMElement && $parent !== $root && ! $parent->hasAttribute( 'fill' ) ) {
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Native DOMNode property.
				$parent = $parent->parentNode;
			}
			if ( $parent === $root || ! $parent instanceof DOMElement ) {
				throw new RuntimeException( 'Root fill inheritance cannot be preserved.' );
			}
		}
		$root->removeAttribute( 'fill' );
	}
	// Even two supported grays in the same drawing would lose their contrast.
	$color = null;
	foreach ( $doc->getElementsByTagName( '*' ) as $node ) {
		if ( ! $node->hasAttribute( 'fill' ) ) {
			continue;
		}
		$fill = strtolower( $node->getAttribute( 'fill' ) );
		if ( 'none' === $fill ) {
			continue;
		}
		if ( null !== $color && $color !== $fill ) {
			throw new RuntimeException( 'Multiple source colors cannot be preserved.' );
		}
		$color = $fill;
		if ( in_array( $fill, array( '#212121', '#242424' ), true ) ) {
			$node->setAttribute( 'fill', 'currentColor' );
		} elseif ( 'currentcolor' !== $fill ) {
			throw new RuntimeException( 'Unsupported or multitone fill: ' . $fill );
		}
	}
	return CollectionBuild::normalize_svg( $doc->saveXML( $root ) ) . "\n";
}

$accepted = array();
$excluded = array();
foreach ( $paths as $path ) {
	$filename = basename( $path );
	if ( 1 !== preg_match( '/^ic_fluent_([a-z0-9_]+)_24_(filled|regular)\.svg$/D', $filename, $match ) ) {
		throw new RuntimeException( 'Unexpected Fluent source path: ' . $filename );
	}
	$stem = str_replace( '_', '-', $match[1] ) . '-24';
	if ( isset( $accepted[ $stem ][ $match[2] ] ) ) {
		throw new RuntimeException( 'Duplicate Fluent source name: ' . $filename );
	}
	try {
		$accepted[ $stem ][ $match[2] ] = fluent_normalize( file_get_contents( $path ) );
	} catch ( RuntimeException $error ) {
		$excluded[ $filename ] = $error->getMessage();
	}
}
ksort( $accepted, SORT_STRING );
$pairs   = array();
$branded = array(
	'app-store-24',
	'approvals-app-24',
	'bluetooth-24',
	'bluetooth-connected-24',
	'bluetooth-disabled-24',
	'bluetooth-searching-24',
	'cast-24',
	'cast-multiple-24',
	'desktop-mac-24',
	'document-javascript-24',
	'document-pdf-24',
	'document-word-24',
	'fluent-24',
	'ios-arrow-24',
	'ios-arrow-ltr-24',
	'ios-arrow-rtl-24',
	'javascript-24',
	'phone-link-setup-24',
	'share-android-24',
	'share-ios-24',
	'speaker-bluetooth-24',
	'speaker-usb-24',
	'store-microsoft-24',
	'surface-earbuds-24',
	'surface-hub-24',
	'tv-usb-24',
	'usb-24',
	'usb-off-24',
	'usb-plug-24',
	'usb-stick-24',
	'video-bluetooth-24',
	'video-usb-24',
	'xbox-console-24',
	'xbox-controller-24',
	'xbox-controller-error-24',
);
foreach ( $accepted as $stem => $variants ) {
	if ( in_array( $stem, $branded, true ) ) {
		foreach ( array_keys( $variants ) as $variant ) {
			$excluded[ 'ic_fluent_' . str_replace( '-', '_', substr( $stem, 0, -3 ) ) . '_24_' . $variant . '.svg' ] = 'Platform or product-specific name excluded pending trademark review.';
		}
		continue;
	}
	if ( isset( $variants['regular'], $variants['filled'] ) ) {
		$pairs[ $stem ] = $variants;
	} else {
		foreach ( array_keys( $variants ) as $variant ) {
			$excluded[ 'ic_fluent_' . str_replace( '-', '_', substr( $stem, 0, -3 ) ) . '_24_' . $variant . '.svg' ] = 'Matching 24px style is absent or unsupported.';
		}
	}
}
ksort( $excluded, SORT_STRING );
if ( 2428 !== count( $pairs ) || 124 !== count( $excluded ) ) {
	throw new RuntimeException( 'Pinned Fluent subset counts changed.' );
}
if ( ! mkdir( $target, 0755, true ) || ! mkdir( $target . '/filled' ) || ! mkdir( $target . '/regular' ) ) {
	throw new RuntimeException( 'Cannot create Fluent output directory.' );
}
$icons = array();
foreach ( array( 'filled', 'regular' ) as $variant ) {
	foreach ( $pairs as $stem => $styles ) {
		$path  = $variant . '/' . $stem . '.svg';
		$label = ucwords( str_replace( '-', ' ', substr( $stem, 0, -3 ) ) );
		$svg   = $styles[ $variant ];
		if ( false === file_put_contents( $target . '/' . $path, $svg ) ) {
			throw new RuntimeException( 'Unable to write Fluent SVG.' );
		}
		$icons[] = array(
			'id'           => 'fluent-ui/' . $variant . '/' . $stem,
			'coreIconName' => 'fluent-ui/' . $stem . '-' . $variant,
			'label'        => $label,
			'variant'      => $variant,
			'categories'   => array( 'general' ),
			'keywords'     => explode( '-', $stem ),
			'path'         => $path,
			'sha256'       => hash( 'sha256', $svg ),
		);
	}
}
$manifest = array(
	'schemaVersion' => 2,
	'slug'          => 'fluent-ui',
	'name'          => 'Fluent UI System Icons',
	'description'   => 'Compatible 24px Filled and Regular Fluent UI System Icons.',
	'version'       => '1.1.341',
	'license'       => array(
		'name' => 'MIT',
		'url'  => 'https://github.com/microsoft/fluentui-system-icons/blob/' . FLUENT_REVISION . '/LICENSE',
	),
	'source'        => array(
		'name'     => 'microsoft/fluentui-system-icons',
		'url'      => 'https://github.com/microsoft/fluentui-system-icons',
		'revision' => FLUENT_REVISION,
	),
	'variants'      => array(
		array(
			'slug'           => 'filled',
			'label'          => 'Filled',
			'coreCompatible' => true,
			'defaultEnabled' => false,
		),
		array(
			'slug'           => 'regular',
			'label'          => 'Regular',
			'coreCompatible' => true,
			'defaultEnabled' => true,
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
$report = array(
	'source'                   => 'microsoft/fluentui-system-icons@' . FLUENT_REVISION,
	'scope'                    => '24px complete Filled and Regular pairs only; incompatible, unpaired and identified platform/product-specific records excluded.',
	'source_total_all_sizes'   => 19633,
	'source_total_24px'        => 4980,
	'out_of_scope_other_sizes' => 14653,
	'included_24px'            => count( $icons ),
	'normalization'            => 'Single-color #212121 or #242424 is replaced with currentColor for Icon block color controls; unsafe inherited root fill and multitone artwork are excluded.',
	'excluded_24px'            => $excluded,
);
foreach ( array(
	'manifest.json'   => $manifest,
	'exclusions.json' => $report,
) as $file => $data ) {
	$json = json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	if ( ! is_string( $json ) || false === file_put_contents( $target . '/' . $file, $json . "\n" ) ) {
		throw new RuntimeException( 'Unable to write Fluent metadata.' );
	}
}
foreach ( array( 'LICENSE', 'NOTICE' ) as $file ) {
	if ( ! copy( $source . '/' . $file, $target . '/' . $file ) ) {
		throw new RuntimeException( 'Unable to preserve Fluent license or notice.' );
	}
}
echo 'Imported ' . count( $icons ) . ' Fluent icons in ' . count( $pairs ) . " complete pairs.\n";
