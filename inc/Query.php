<?php

namespace LiveTennis\RemoteDataBlocks;

use RemoteDataBlocks\Config\Query\HttpQuery;
use RemoteDataBlocks\Config\QueryRunner\QueryResponseParser;
use WP_Error;

/** Remote Data Blocks adapter; all selection/render queries share one snapshot. */
final class Query extends HttpQuery {
	public static function create( bool $collection ): self|WP_Error {
		$fields = [];
		foreach ( [ 'id', 'title', 'tournament', 'score', 'serving', 'snapshot', 'status' ] as $field ) {
			$fields[ $field ] = [
				'name' => ucfirst( $field ),
				'type' => in_array( $field, [ 'id', 'title' ], true ) ? $field : 'string',
			];
		}
		return self::from_array(
			[
				'display_name'      => 'Tennis score snapshot',
				'data_source'       => [
					'display_name' => 'Live Tennis API',
					'endpoint'     => Snapshot::ENDPOINT,
				],
				'input_schema'      => $collection ? [] : [
					'id' => [
						'name'     => 'Match ID',
						'type'     => 'id',
						'required' => true,
					],
				],
				'output_schema'     => [
					'is_collection' => $collection,
					'type'          => $fields,
				],
				'pagination_schema' => null,
			]
		);
	}

	public function execute( array $input_variables ): array|WP_Error {
		$collection = $this->get_output_schema()['is_collection'];
		$id         = $input_variables['id'] ?? '';
		if ( ! $collection && ( ! is_scalar( $id ) || ! preg_match( '/^[1-9][0-9]*$/D', (string) $id ) ) ) {
			return new WP_Error( 'lta_match_id', 'Choose a match from the live snapshot.' );
		}
		$snapshot = Snapshot::get();
		$error    = is_wp_error( $snapshot ) ? $snapshot->get_error_message() : $snapshot['error'];
		if ( $collection && '' !== $error ) {
			return new WP_Error( 'lta_unavailable', $error );
		}
		$rows = [];
		if ( '' === $error ) {
			foreach ( $snapshot['data'] as $match ) {
				if ( $collection || (string) $match['id'] === (string) $id ) {
					$rows[] = Format::format_match( $match, $snapshot );
				}
			}
		}
		if ( ! $collection && ! $rows ) {
			$rows[] = [
				'id'         => (string) $id,
				'title'      => 'Tennis match ' . $id,
				'tournament' => '',
				'score'      => 'Score unavailable.',
				'serving'    => '',
				'snapshot'   => is_wp_error( $snapshot ) ? '' : 'Last snapshot attempt ' . gmdate( 'Y-m-d H:i:s', $snapshot['fetched_at'] ) . ' UTC.',
				'status'     => '' !== $error ? $error : 'This match is not in the current live snapshot. It may have ended or be outside the first 200 matches.',
			];
		}
		$parser  = new QueryResponseParser();
		$results = $parser->parse( $collection ? $rows : $rows[0], $this->get_output_schema() );
		return [
			'metadata'     => [],
			'pagination'   => null,
			'query_inputs' => [ $collection ? [] : [ 'id' => (string) $id ] ],
			'results'      => $collection ? $results : [ $results ],
		];
	}

	/** Avoid HttpQuery's default runner, which would bypass the shared reservation. */
	public function execute_batch( array $array_of_input_variables ): array|WP_Error {
		$combined = [
			'metadata'     => [],
			'pagination'   => null,
			'query_inputs' => [],
			'results'      => [],
		];
		foreach ( $array_of_input_variables as $inputs ) {
			$result = $this->execute( $inputs );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$combined['results']      = array_merge( $combined['results'], $result['results'] );
			$combined['query_inputs'] = array_merge( $combined['query_inputs'], $result['query_inputs'] );
		}
		return $combined;
	}
}
