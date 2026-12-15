<?php
/**
 * Roof measurement via the Google Solar API (buildingInsights:findClosest).
 *
 * @link https://developers.google.com/maps/documentation/solar/building-insights
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RoofCalc_Solar {

	const ENDPOINT    = 'https://solar.googleapis.com/v1/buildingInsights:findClosest';
	const SQFT_PER_M2 = 10.7639;
	const CACHE_TTL   = 30 * DAY_IN_SECONDS;

	/**
	 * Measure the roof nearest to a point. Results are cached per location to save API calls.
	 *
	 * @return array|WP_Error
	 */
	public static function measure( $lat, $lng ) {
		$key = RoofCalc_Settings::get( 'server_key' );
		if ( ! $key ) {
			$key = RoofCalc_Settings::get( 'browser_key' );
		}
		if ( ! $key ) {
			return new WP_Error( 'roofcalc_no_key', 'Google API key is not configured.' );
		}

		$cache_key = 'roofcalc_bi_' . md5( sprintf( '%.5f,%.5f', $lat, $lng ) );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$url = self::ENDPOINT . '?' . http_build_query(
			array(
				'location.latitude'  => sprintf( '%.7f', $lat ),
				'location.longitude' => sprintf( '%.7f', $lng ),
				'requiredQuality'    => 'LOW', // Accept all imagery qualities for the widest coverage.
				'key'                => $key,
			)
		);

		$res = wp_remote_get( $url, array( 'timeout' => 20 ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = json_decode( wp_remote_retrieve_body( $res ), true );

		if ( 404 === $code ) {
			return new WP_Error( 'roofcalc_no_coverage', 'No satellite roof data is available for this location.' );
		}
		if ( 200 !== $code || ! is_array( $body ) ) {
			$msg = isset( $body['error']['message'] ) ? $body['error']['message'] : 'HTTP ' . $code;
			return new WP_Error( 'roofcalc_api_error', 'Solar API error: ' . $msg );
		}

		$m = self::parse( $body, $lat, $lng );
		if ( ! is_wp_error( $m ) ) {
			set_transient( $cache_key, $m, self::CACHE_TTL );
		}
		return $m;
	}

	/**
	 * @return array|WP_Error
	 */
	public static function parse( array $b, $lat, $lng ) {
		$sp       = isset( $b['solarPotential'] ) ? $b['solarPotential'] : array();
		$segments = array();

		if ( ! empty( $sp['roofSegmentStats'] ) && is_array( $sp['roofSegmentStats'] ) ) {
			foreach ( $sp['roofSegmentStats'] as $seg ) {
				$area = isset( $seg['stats']['areaMeters2'] ) ? (float) $seg['stats']['areaMeters2'] : 0;
				if ( $area <= 0 ) {
					continue;
				}
				$segments[] = array(
					'sqft'  => $area * self::SQFT_PER_M2,
					'pitch' => isset( $seg['pitchDegrees'] ) ? (float) $seg['pitchDegrees'] : 0.0,
				);
			}
		}

		if ( ! $segments && ! empty( $sp['wholeRoofStats']['areaMeters2'] ) ) {
			// No per-face detail: assume a common ~5/12 pitch.
			$segments[] = array(
				'sqft'  => (float) $sp['wholeRoofStats']['areaMeters2'] * self::SQFT_PER_M2,
				'pitch' => 22.6,
			);
		}

		if ( ! $segments ) {
			return new WP_Error( 'roofcalc_no_coverage', 'No roof data is available for this building.' );
		}

		$total    = 0;
		$weighted = 0;
		foreach ( $segments as $seg ) {
			$total    += $seg['sqft'];
			$weighted += $seg['sqft'] * $seg['pitch'];
		}

		$center = null;
		if ( isset( $b['center']['latitude'], $b['center']['longitude'] ) ) {
			$center = array(
				'lat' => (float) $b['center']['latitude'],
				'lng' => (float) $b['center']['longitude'],
			);
		}

		$bbox = null;
		if ( isset( $b['boundingBox']['sw']['latitude'], $b['boundingBox']['ne']['latitude'] ) ) {
			$bbox = array(
				'south' => (float) $b['boundingBox']['sw']['latitude'],
				'west'  => (float) $b['boundingBox']['sw']['longitude'],
				'north' => (float) $b['boundingBox']['ne']['latitude'],
				'east'  => (float) $b['boundingBox']['ne']['longitude'],
			);
		}

		$date = '';
		if ( isset( $b['imageryDate']['year'] ) ) {
			$date = sprintf(
				'%04d-%02d-%02d',
				$b['imageryDate']['year'],
				isset( $b['imageryDate']['month'] ) ? $b['imageryDate']['month'] : 1,
				isset( $b['imageryDate']['day'] ) ? $b['imageryDate']['day'] : 1
			);
		}

		$avg_pitch = $total > 0 ? $weighted / $total : 0;

		return array(
			'area_sqft'     => (int) round( $total ),
			'faces'         => count( $segments ),
			'avg_pitch_deg' => round( $avg_pitch, 1 ),
			'pitch_rise'    => self::pitch_rise( $avg_pitch ),
			'segments'      => $segments,
			'center'        => $center,
			'bbox'          => $bbox,
			'distance_m'    => $center ? (int) round( self::distance_m( $lat, $lng, $center['lat'], $center['lng'] ) ) : null,
			'quality'       => isset( $b['imageryQuality'] ) ? (string) $b['imageryQuality'] : '',
			'imagery_date'  => $date,
			'source'        => 'google_solar',
		);
	}

	/** Degrees → rise per 12" run (e.g. 26.6° → 6). */
	public static function pitch_rise( $deg ) {
		$deg = max( 0, min( 80, (float) $deg ) );
		return (int) round( tan( deg2rad( $deg ) ) * 12 );
	}

	public static function distance_m( $lat1, $lng1, $lat2, $lng2 ) {
		$r    = 6371000;
		$dlat = deg2rad( $lat2 - $lat1 );
		$dlng = deg2rad( $lng2 - $lng1 );
		$a    = sin( $dlat / 2 ) ** 2 + cos( deg2rad( $lat1 ) ) * cos( deg2rad( $lat2 ) ) * sin( $dlng / 2 ) ** 2;
		return 2 * $r * asin( min( 1, sqrt( $a ) ) );
	}
}
