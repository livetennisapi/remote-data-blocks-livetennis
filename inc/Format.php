<?php

namespace LiveTennis\RemoteDataBlocks;

/** Display only supplied score values; unknown scores never become zero. */
final class Format {
	public static function format_match( array $match_data, array $snapshot ): array {
		$score = is_array( $match_data['score'] ?? null ) ? $match_data['score'] : [];
		$games = $score['games'] ?? null;
		$sets  = [];
		if ( is_array( $games ) && array_is_list( $games ) && count( $games ) === 2 && is_array( $games[0] ) && is_array( $games[1] ) && array_is_list( $games[0] ) && array_is_list( $games[1] ) ) {
			foreach ( $games[0] as $index => $home ) {
				$away = $games[1][ $index ] ?? null;
				if ( ! is_int( $home ) || ! is_int( $away ) || $home < 0 || $away < 0 ) {
					$sets = [];
					break;
				}
				$sets[] = $home . '–' . $away;
			}
			if ( count( $games[0] ) !== count( $games[1] ) ) {
				$sets = [];
			}
		}
		$points     = $score['points'] ?? [];
		$point_text = 'Points unavailable';
		if ( is_array( $points ) && array_is_list( $points ) && count( $points ) === 2
			&& self::valid_point( $points[0] ) && self::valid_point( $points[1] ) ) {
			$point_text = ( ! empty( $score['is_tiebreak'] ) ? 'Tie-break points: ' : 'Points: ' )
				. $points[0] . '–' . $points[1];
		}
		$server = $score['server'] ?? null;
		return [
			'id'         => (string) $match_data['id'],
			'title'      => $match_data['players']['p1']['name'] . ' vs ' . $match_data['players']['p2']['name'],
			'tournament' => is_string( $match_data['tournament'] ?? null ) ? $match_data['tournament'] : 'Tournament unavailable',
			'score'      => ( $sets ? 'Set scores: ' . implode( ' / ', $sets ) : 'Set scores unavailable' ) . '. ' . $point_text . '.',
			'serving'    => in_array( $server, [ 1, 2 ], true ) ? 'Serving: ' . $match_data['players'][ 'p' . $server ]['name'] : 'Server unavailable',
			'snapshot'   => 'Snapshot fetched ' . gmdate( 'Y-m-d H:i:s', $snapshot['fetched_at'] ) . ' UTC. Refreshes at most every 15 minutes.',
			'status'     => ! empty( $score['stale'] ) ? 'The source marked this score stale.' : 'Periodic snapshot of a match listed as live.',
		];
	}

	private static function valid_point( mixed $value ): bool {
		return ( is_string( $value ) || is_int( $value ) )
			&& 1 === preg_match( '/^(?:[0-9]+|AD)$/D', (string) $value );
	}
}
