<?php
/**
 * Plugin Name: Live Tennis snapshots for Remote Data Blocks
 * Description: Select tennis matches in the block editor and display periodic score snapshots.
 * Version: 0.1.0
 * Requires at least: 6.7
 * Requires PHP: 8.1
 * Requires Plugins: remote-data-blocks
 * License: GPL-2.0-or-later
 */

namespace LiveTennis\RemoteDataBlocks;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/inc/Snapshot.php';
require_once __DIR__ . '/inc/Format.php';

/** Register only when both the dependency and a server-side key are available. */
function register_block(): void {
	if ( ! function_exists( 'register_remote_data_block' ) || '' === Snapshot::api_key()
		|| ! defined( 'REMOTE_DATA_BLOCKS__PLUGIN_VERSION' )
		|| version_compare( REMOTE_DATA_BLOCKS__PLUGIN_VERSION, '1.8.0', '<' ) ) {
		return;
	}

	require_once __DIR__ . '/inc/Query.php';
	$render = Query::create( false );
	$list   = Query::create( true );
	if ( is_wp_error( $render ) || is_wp_error( $list ) ) {
		return;
	}

	register_remote_data_block(
		[
			'title'             => 'Tennis score snapshot',
			'render_query'      => [ 'query' => $render ],
			'selection_queries' => [
				[
					'display_name' => 'Choose a match from the live snapshot (up to 200)',
					'type'         => 'list',
					'query'        => $list,
				],
			],
		]
	);
}
add_action( 'init', __NAMESPACE__ . '\\register_block' );
