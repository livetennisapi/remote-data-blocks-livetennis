<?php

use LiveTennis\RemoteDataBlocks\Format;
use LiveTennis\RemoteDataBlocks\Query;
use LiveTennis\RemoteDataBlocks\Snapshot;
use RemoteDataBlocks\Editor\BlockManagement\BlockRegistration;
use RemoteDataBlocks\Editor\BlockManagement\ConfigStore;

final class IntegrationTest extends WP_UnitTestCase {
	private int $requests;
	private mixed $response;
	private mixed $during_request = null;
	private string|false $previous_key;

	public function set_up(): void {
		parent::set_up();
		$this->previous_key = getenv( 'LIVETENNIS_API_KEY' );
		putenv( 'LIVETENNIS_API_KEY=test-key-' . $this->getName() );
		$this->requests = 0;
		$this->response = $this->http_response( [ 'data' => [ self::match_data() ] ] );
		add_filter( 'pre_http_request', [ $this, 'mock_http' ], 10, 3 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', [ $this, 'mock_http' ], 10 );
		putenv( false === $this->previous_key ? 'LIVETENNIS_API_KEY' : 'LIVETENNIS_API_KEY=' . $this->previous_key );
		parent::tear_down();
	}

	public static function match_data(): array {
		return [
			'id' => 123, 'tournament' => 'Test Open', 'status' => 'live',
			'players' => [ 'p1' => [ 'name' => 'Player One' ], 'p2' => [ 'name' => 'Player Two' ] ],
			'score' => [ 'games' => [ [ 6, 3 ], [ 4, 4 ] ], 'points' => [ '40', 'AD' ], 'server' => 2, 'is_tiebreak' => false ],
		];
	}

	private function http_response( array|string $body, int $status = 200, array $headers = [] ): array {
		return [
			'body' => is_string( $body ) ? $body : wp_json_encode( $body ),
			'response' => [ 'code' => $status, 'message' => '' ],
			'headers' => $headers, 'cookies' => [],
		];
	}

	public function mock_http( mixed $preempt, array $args, string $url ): mixed {
		$this->assertSame( Snapshot::ENDPOINT, $url );
		$this->assertSame( Snapshot::api_key(), $args['headers']['X-API-Key'] );
		$this->assertSame( 0, $args['redirection'] );
		++$this->requests;
		if ( $this->during_request ) {
			( $this->during_request )();
		}
		return $this->response;
	}

	private function gate(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->base_prefix}options WHERE option_name = %s", Snapshot::option_name( 'gate' ) ) );
	}

	private function expire(): void {
		global $wpdb;
		$wpdb->update( $wpdb->base_prefix . 'options', [ 'option_value' => (string) ( time() - 1 ) ], [ 'option_name' => Snapshot::option_name( 'gate' ) ] );
	}

	public function test_selection_render_and_batch_share_one_persistent_snapshot(): void {
		$list = Query::create( true );
		$render = Query::create( false );
		$this->assertNotWPError( $list );
		$this->assertNotWPError( $render );
		$selected = $list->execute( [] );
		$this->assertSame( '123', $selected['results'][0]['result']['id']['value'] );
		wp_cache_flush();
		$result = $render->execute_batch( [ [ 'id' => '123' ], [ 'id' => '123' ] ] );
		$this->assertCount( 2, $result['results'] );
		$this->assertSame( 'Set scores: 6–4 / 3–4. Points: 40–AD.', $result['results'][0]['result']['score']['value'] );
		$this->assertSame( 'Serving: Player Two', $result['results'][0]['result']['serving']['value'] );
		$this->assertSame( 1, $this->requests );
		$this->assertGreaterThanOrEqual( time() + 898, $this->gate() );
	}

	public function test_in_flight_reservation_prevents_a_second_request(): void {
		$this->during_request = function () {
			$this->assertWPError( Snapshot::get() );
			$this->assertSame( 1, $this->requests );
		};
		$this->assertNotWPError( Snapshot::get() );
	}

	public function test_expired_snapshot_can_refresh_once(): void {
		Snapshot::get();
		$this->expire();
		Snapshot::get();
		Snapshot::get();
		$this->assertSame( 2, $this->requests );
	}

	public function test_multisite_shares_the_request_reservation(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Exercised by the multisite test command.' );
		}
		$first = Snapshot::get();
		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		try {
			wp_cache_flush();
			$this->assertSame( $first, Snapshot::get() );
			$this->assertSame( 1, $this->requests );
		} finally {
			restore_current_blog();
		}
	}

	/** @dataProvider failures */
	public function test_errors_consume_the_same_budget( string $kind ): void {
		$this->response = match ( $kind ) {
			'transport' => new WP_Error( 'network', 'Sensitive transport details must not be displayed' ),
			'http' => $this->http_response( 'not authorized', 401 ),
			'json' => $this->http_response( 'not json' ),
			'object' => $this->http_response( '{"data":{}}' ),
			'row' => $this->http_response( [ 'data' => [ [ 'id' => 123 ] ] ] ),
		};
		$query = Query::create( true );
		$this->assertWPError( $query->execute( [] ) );
		$this->assertWPError( $query->execute( [] ) );
		$rendered = Query::create( false )->execute( [ 'id' => '123' ] );
		$this->assertSame( 'Score unavailable.', $rendered['results'][0]['result']['score']['value'] );
		$this->assertSame( 1, $this->requests );
		$this->assertStringNotContainsString( 'Sensitive', wp_json_encode( $rendered ) );
	}

	public static function failures(): array {
		return array_map( fn( $kind ) => [ $kind ], [ 'transport', 'http', 'json', 'object', 'row' ] );
	}

	/** @dataProvider retry_headers */
	public function test_retry_after_can_extend_but_not_shorten_the_interval( string $header, int $minimum ): void {
		if ( 'date' === $header ) {
			$header = gmdate( 'D, d M Y H:i:s', time() + 7200 ) . ' GMT';
		}
		$this->response = $this->http_response( '{}', 429, [ 'retry-after' => $header ] );
		Snapshot::get();
		Snapshot::get();
		$this->assertGreaterThanOrEqual( time() + $minimum - 2, $this->gate() );
		$this->assertSame( 1, $this->requests );
	}

	public static function retry_headers(): array {
		return [ [ '1', 900 ], [ '3600', 3600 ], [ 'date', 7200 ], [ 'invalid', 900 ] ];
	}

	public function test_keys_have_separate_snapshots_without_storing_the_key(): void {
		$first = Snapshot::get();
		$key = Snapshot::api_key();
		putenv( 'LIVETENNIS_API_KEY=different-test-key' );
		$this->response = $this->http_response( [ 'data' => [] ] );
		$this->assertSame( [], Snapshot::get()['data'] );
		putenv( 'LIVETENNIS_API_KEY=' . $key );
		$this->assertSame( $first, Snapshot::get() );
		$this->assertSame( 2, $this->requests );
		$this->assertStringNotContainsString( $key, Snapshot::option_name( 'gate' ) );
		$this->assertStringNotContainsString( $key, wp_json_encode( Query::create( false )->to_array() ) );
	}

	public function test_no_key_registers_nothing_and_makes_no_request(): void {
		ConfigStore::init();
		putenv( 'LIVETENNIS_API_KEY' );
		LiveTennis\RemoteDataBlocks\register_block();
		$this->assertFalse( ConfigStore::is_registered_block( 'remote-data-blocks/tennis-score-snapshot' ) );
		$this->assertWPError( Snapshot::get() );
		$this->assertSame( 0, $this->requests );
	}

	public function test_missing_database_fails_closed(): void {
		global $wpdb;
		$prefix = $wpdb->base_prefix;
		$previous = $wpdb->suppress_errors( true );
		try {
			$wpdb->base_prefix = 'nonexistent_test_';
			$this->assertWPError( Snapshot::get() );
			$this->assertSame( 0, $this->requests );
		} finally {
			$wpdb->base_prefix = $prefix;
			$wpdb->suppress_errors( $previous );
		}
	}

	public function test_empty_live_list_and_departed_match_are_not_final_results(): void {
		$this->response = $this->http_response( [ 'data' => [] ] );
		$this->assertSame( [], Query::create( true )->execute( [] )['results'] );
		$row = Query::create( false )->execute( [ 'id' => '123' ] )['results'][0]['result'];
		$this->assertSame( 'Score unavailable.', $row['score']['value'] );
		$this->assertStringContainsString( 'not in the current live snapshot', $row['status']['value'] );
		$this->assertSame( 1, $this->requests );
	}

	public function test_null_scores_and_points_are_never_zero(): void {
		$match = self::match_data();
		$match['score'] = null;
		$row = Format::format_match( $match, [ 'fetched_at' => time() ] );
		$this->assertSame( 'Set scores unavailable. Points unavailable.', $row['score'] );
		$this->assertSame( 'Server unavailable', $row['serving'] );
		$match['score'] = [ 'games' => [], 'points' => [ null, null ] ];
		$this->assertSame( $row['score'], Format::format_match( $match, [ 'fetched_at' => time() ] )['score'] );
	}

	public function test_tiebreak_and_zero_values_remain_visible(): void {
		$match = self::match_data();
		$match['score'] = [ 'games' => [ [ 6 ], [ 6 ] ], 'points' => [ '0', '7' ], 'is_tiebreak' => true, 'stale' => true ];
		$row = Format::format_match( $match, [ 'fetched_at' => time() ] );
		$this->assertSame( 'Set scores: 6–6. Tie-break points: 0–7.', $row['score'] );
		$this->assertStringContainsString( 'stale', $row['status'] );
	}

	public function test_invalid_selection_does_not_spend_a_request(): void {
		$this->assertWPError( Query::create( false )->execute( [ 'id' => '../anything' ] ) );
		$this->assertWPError( Query::create( false )->execute( [] ) );
		$this->assertSame( 0, $this->requests );
	}

	public function test_a_failed_refresh_does_not_reuse_an_old_score(): void {
		Snapshot::get();
		$this->expire();
		$this->response = $this->http_response( '{}', 500 );
		$result = Query::create( false )->execute( [ 'id' => '123' ] );
		$this->assertSame( 'Score unavailable.', $result['results'][0]['result']['score']['value'] );
		$this->assertStringNotContainsString( '6–4', wp_json_encode( $result ) );
		$this->assertSame( 2, $this->requests );
	}

	/** @dataProvider malformed_scores */
	public function test_malformed_score_lists_do_not_produce_zero_or_crash( array $score ): void {
		$match = self::match_data();
		$match['score'] = $score;
		$row = Format::format_match( $match, [ 'fetched_at' => time() ] );
		$this->assertSame( 'Set scores unavailable. Points unavailable.', $row['score'] );
	}

	public static function malformed_scores(): array {
		return [
			[ [ 'games' => [ 'a' => [], 'b' => [] ], 'points' => [ 'a' => '0', 'b' => '0' ] ] ],
			[ [ 'games' => [ [ 6 ], [] ], 'points' => null ] ],
			[ [ 'games' => null, 'points' => [ null, null ] ] ],
			[ [ 'games' => [], 'points' => [ false, true ] ] ],
			[ [ 'games' => [], 'points' => [ 'invalid', '30' ] ] ],
		];
	}

	public function test_registered_block_renders_saved_content_without_leaking_credentials(): void {
		ConfigStore::init();
		LiveTennis\RemoteDataBlocks\register_block();
		$config = ConfigStore::get_block_configuration( 'remote-data-blocks/tennis-score-snapshot' );
		$this->assertIsArray( $config );
		BlockRegistration::register_block_configuration( $config );
		$html = do_blocks( file_get_contents( __DIR__ . '/fixtures/block.html' ) );
		$this->assertStringContainsString( 'Player One vs Player Two', $html );
		$this->assertStringContainsString( '6–4 / 3–4', $html );
		$this->assertStringContainsString( 'Snapshot fetched', $html );
		$this->assertStringNotContainsString( Snapshot::api_key(), $html );
		$this->assertSame( 1, $this->requests );
		unregister_block_type( 'remote-data-blocks/tennis-score-snapshot' );
	}
}
