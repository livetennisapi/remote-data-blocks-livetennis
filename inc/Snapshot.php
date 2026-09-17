<?php

namespace LiveTennis\RemoteDataBlocks;

use WP_Error;

/** One persistent snapshot and request reservation per key, across a WP network. */
final class Snapshot {
	public const ENDPOINT = 'https://api.livetennisapi.com/api/public/v1/matches?status=live&limit=200';
	// 86400 / 900 = 96 attempts/day, including errors. No per-block polling setting.
	public const INTERVAL = 900;

	public static function api_key(): string {
		$key = defined( 'LIVETENNIS_API_KEY' ) ? LIVETENNIS_API_KEY : getenv( 'LIVETENNIS_API_KEY' );
		return is_string( $key ) ? trim( $key ) : '';
	}

	public static function option_name( string $kind ): string {
		return 'rdb_lta_' . $kind . '_' . hash_hmac( 'sha256', self::api_key(), wp_salt( 'auth' ) );
	}

	/** Atomic SQL is intentional: transients/object caches cannot enforce this budget. */
	public static function get(): array|WP_Error {
		global $wpdb;
		if ( '' === self::api_key() ) {
			return new WP_Error( 'lta_no_key', 'A server-side Live Tennis API key is required.' );
		}
		// The main site's options table is shared by every site in this installation.
		$table = $wpdb->base_prefix . 'options';
		$gate  = self::option_name( 'gate' );
		$now   = time();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO $table (option_name, option_value, autoload) VALUES (%s, '0', 'no')",
				$gate
			)
		);
		if ( false === $inserted ) {
			return new WP_Error( 'lta_storage', 'Snapshot storage is unavailable.' );
		}
		$reserved = $wpdb->query(
			$wpdb->prepare(
				"UPDATE $table SET option_value = %s WHERE option_name = %s AND CAST(option_value AS UNSIGNED) <= %d",
				(string) ( $now + self::INTERVAL ),
				$gate,
				$now
			)
		);
		if ( false === $reserved ) {
			return new WP_Error( 'lta_storage', 'Snapshot storage is unavailable.' );
		}
		if ( 0 === $reserved ) {
			$stored = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT option_value FROM $table WHERE option_name = %s",
					self::option_name( 'snapshot' )
				)
			);
			$cached = is_string( $stored ) ? json_decode( $stored, true ) : null;
			return is_array( $cached ) && isset( $cached['fetched_at'], $cached['data'], $cached['error'] )
				? $cached
				: new WP_Error( 'lta_pending', 'A snapshot is being refreshed. Try again shortly.' );
		}

		// Reserve BEFORE I/O. A crashed request still consumes its 15-minute slot.
		$response = wp_remote_get(
			self::ENDPOINT,
			[
				'headers'             => [
					'X-API-Key' => self::api_key(),
					'Accept'    => 'application/json',
				],
				'timeout'             => 15,
				'redirection'         => 0,
				'limit_response_size' => 2 * MB_IN_BYTES,
			]
		);
		$snapshot = [
			'fetched_at' => $now,
			'data'       => [],
			'error'      => '',
			'has_more'   => false,
		];
		if ( is_wp_error( $response ) ) {
			$snapshot['error'] = 'The score service could not be reached.';
		} else {
			$status = wp_remote_retrieve_response_code( $response );
			if ( 200 !== $status ) {
				$snapshot['error'] = 'The score service returned HTTP ' . (int) $status . '.';
			} else {
				$json  = wp_remote_retrieve_body( $response );
				$shape = json_decode( $json );
				$body  = json_decode( $json, true );
				// Associative decoding alone makes {"data":{}} indistinguishable from [].
				if ( ! is_object( $shape ) || ! is_array( $shape->data ?? null ) || ! self::valid_response( $body ) ) {
					$snapshot['error'] = 'The score service returned an invalid snapshot.';
				} else {
					$snapshot['data']     = $body['data'];
					$snapshot['has_more'] = ! empty( $body['meta']['has_more'] ) || count( $body['data'] ) >= 200;
				}
			}
			if ( 429 === $status || 503 === $status ) {
				$retry = wp_remote_retrieve_header( $response, 'retry-after' );
				$until = is_string( $retry ) && ctype_digit( $retry )
					? $now + min( (int) $retry, PHP_INT_MAX - $now )
					: ( is_string( $retry ) ? strtotime( $retry ) : false );
				if ( false !== $until && $until > $now + self::INTERVAL ) {
					$wpdb->query(
						$wpdb->prepare(
							"UPDATE $table SET option_value = %s WHERE option_name = %s",
							(string) $until,
							$gate
						)
					);
				}
			}
		}
		$saved = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO $table (option_name, option_value, autoload) VALUES (%s, %s, 'no')
			ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
				self::option_name( 'snapshot' ),
				wp_json_encode( $snapshot )
			)
		);
		// phpcs:enable
		return false === $saved ? new WP_Error( 'lta_storage', 'Snapshot storage is unavailable.' ) : $snapshot;
	}

	private static function valid_response( mixed $body ): bool {
		if ( ! is_array( $body ) || ! isset( $body['data'] ) || ! is_array( $body['data'] ) || ! array_is_list( $body['data'] ) ) {
			return false;
		}
		foreach ( $body['data'] as $match ) {
			if ( ! is_array( $match ) || ! is_int( $match['id'] ?? null ) || $match['id'] < 1
				|| 'live' !== ( $match['status'] ?? null )
				|| ! is_string( $match['players']['p1']['name'] ?? null )
				|| ! is_string( $match['players']['p2']['name'] ?? null ) ) {
				return false;
			}
		}
		return true;
	}
}
