<?php
/**
 * Free measurement provider: roof area from a building outline (OpenStreetMap footprint
 * or traced by the homeowner on satellite imagery) plus the roof steepness they choose.
 *
 * roof sq ft = footprint sq ft × (1 + overhang%) × slope factor, where slope factor = 1 / cos(pitch)
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RoofCalc_Outline {

	const SQFT_PER_M2   = 10.7639;
	const MIN_FOOTPRINT = 150;    // sq ft (a shed is smaller; reject accidental taps).
	const MAX_FOOTPRINT = 30000;  // sq ft (residential ceiling; protects against huge traced areas).
	const MAX_DISTANCE  = 400;    // metres from the searched address.

	/** Steepness choices shown to the homeowner: key => [label, representative rise per 12"]. */
	public static function pitches() {
		return array(
			'flat'       => array( 'Flat or almost flat', 1 ),
			'low'        => array( 'Low slope (easy to walk on)', 4 ),
			'medium'     => array( 'Medium slope (most homes)', 6 ),
			'steep'      => array( 'Steep (hard to walk on)', 9 ),
			'very_steep' => array( 'Very steep (A-frame, Victorian)', 14 ),
		);
	}

	/**
	 * @param array  $points [[lat, lng], ...]
	 * @param string $pitch  Key from pitches().
	 * @param float  $lat    Searched address latitude.
	 * @param float  $lng    Searched address longitude.
	 * @param string $source 'osm' or 'traced'.
	 * @return array|WP_Error
	 */
	public static function measure( $points, $pitch, $lat, $lng, $source, $holes = array() ) {
		if ( ! is_array( $points ) || count( $points ) < 3 || count( $points ) > 300 ) {
			return new WP_Error( 'roofcalc_outline', 'Please outline your roof with at least 3 corners.' );
		}

		$pitches = self::pitches();
		if ( ! isset( $pitches[ $pitch ] ) ) {
			$pitch = 'medium';
		}

		$pts = array();
		foreach ( $points as $p ) {
			if ( ! is_array( $p ) || count( $p ) < 2 || ! is_numeric( $p[0] ) || ! is_numeric( $p[1] ) ) {
				return new WP_Error( 'roofcalc_outline', 'The roof outline is invalid. Please trace it again.' );
			}
			$plat = (float) $p[0];
			$plng = (float) $p[1];
			if ( RoofCalc_Solar::distance_m( $lat, $lng, $plat, $plng ) > self::MAX_DISTANCE ) {
				return new WP_Error( 'roofcalc_outline', 'The outlined roof is too far from the address you entered.' );
			}
			$pts[] = array( $plat, $plng );
		}

		$footprint_sqft = self::area_m2( $pts ) * self::SQFT_PER_M2;

		// Subtract holes (light wells, courtyards). Only building outlines from map data carry them.
		if ( 'osm' === $source && is_array( $holes ) && count( $holes ) <= 50 ) {
			$cut = 0;
			foreach ( $holes as $hole ) {
				if ( ! is_array( $hole ) || count( $hole ) < 3 || count( $hole ) > 300 ) {
					continue;
				}
				$ring = array();
				foreach ( $hole as $p ) {
					if ( ! is_array( $p ) || count( $p ) < 2 || ! is_numeric( $p[0] ) || ! is_numeric( $p[1] ) ) {
						continue 2;
					}
					if ( RoofCalc_Solar::distance_m( $lat, $lng, (float) $p[0], (float) $p[1] ) > self::MAX_DISTANCE ) {
						continue 2;
					}
					$ring[] = array( (float) $p[0], (float) $p[1] );
				}
				$cut += self::area_m2( $ring ) * self::SQFT_PER_M2;
			}
			// Sanity cap: holes never remove more than 60% of a building.
			if ( $cut > 0 && $cut <= 0.6 * $footprint_sqft ) {
				$footprint_sqft -= $cut;
			}
		}
		if ( $footprint_sqft < self::MIN_FOOTPRINT ) {
			return new WP_Error( 'roofcalc_outline', 'That outline is too small to be a roof. Please trace the whole roof.' );
		}
		if ( $footprint_sqft > self::MAX_FOOTPRINT ) {
			return new WP_Error( 'roofcalc_outline', 'That outline is larger than a typical home. Please trace just your roof, or enter your home size instead.' );
		}

		$lats = array_column( $pts, 0 );
		$lngs = array_column( $pts, 1 );

		return array_merge(
			self::roof_from_footprint( $footprint_sqft, $pitch ),
			array(
				'center'  => array(
					'lat' => array_sum( $lats ) / count( $lats ),
					'lng' => array_sum( $lngs ) / count( $lngs ),
				),
				'bbox'    => array(
					'south' => min( $lats ),
					'west'  => min( $lngs ),
					'north' => max( $lats ),
					'east'  => max( $lngs ),
				),
				'outline' => $pts,
				'source'  => 'osm' === $source ? 'osm' : 'traced',
			)
		);
	}

	const GARAGE_SQFT = 440; // Typical attached 2-car garage (20' × 22').

	/**
	 * No-map method: estimate the footprint from the home's living area.
	 * footprint = living sq ft / stories (+ attached garage)
	 *
	 * @return array|WP_Error
	 */
	public static function from_size( $home_sqft, $stories, $garage, $pitch, $lat, $lng ) {
		$home_sqft = (float) $home_sqft;
		if ( $home_sqft < 400 || $home_sqft > 15000 ) {
			return new WP_Error( 'roofcalc_size', 'Please enter your home’s living area in square feet (between 400 and 15,000).' );
		}
		$stories   = max( 1, min( 3, (int) $stories ) );
		$footprint = $home_sqft / $stories + ( $garage ? self::GARAGE_SQFT : 0 );

		return array_merge(
			self::roof_from_footprint( $footprint, $pitch ),
			array(
				'center'    => array(
					'lat' => (float) $lat,
					'lng' => (float) $lng,
				),
				'bbox'      => null,
				'outline'   => null,
				'source'    => 'size',
				'home_sqft' => (int) round( $home_sqft ),
				'stories'   => $stories,
				'garage'    => (bool) $garage,
			)
		);
	}

	/** Shared roof calculation: footprint × overhang × slope factor for the chosen steepness. */
	private static function roof_from_footprint( $footprint_sqft, $pitch ) {
		$pitches = self::pitches();
		if ( ! isset( $pitches[ $pitch ] ) ) {
			$pitch = 'medium';
		}
		list( $pitch_label, $rise ) = $pitches[ $pitch ];

		$deg      = rad2deg( atan( $rise / 12 ) );
		$slope    = 1 / cos( deg2rad( $deg ) );
		// Flat roofs end at a parapet or flush edge, so no eave overhang is added.
		$overhang = $rise <= RoofCalc_Settings::FLAT_MAX_RISE ? 1 : 1 + (float) RoofCalc_Settings::get( 'overhang' ) / 100;
		$roof     = $footprint_sqft * $overhang * $slope;

		return array(
			'area_sqft'      => (int) round( $roof ),
			'footprint_sqft' => (int) round( $footprint_sqft ),
			'faces'          => null,
			'avg_pitch_deg'  => round( $deg, 1 ),
			'pitch_rise'     => (int) $rise,
			'pitch_choice'   => $pitch_label,
			'segments'       => array(
				array(
					'sqft'  => $roof,
					'pitch' => $deg,
				),
			),
			'distance_m'     => 0,
			'quality'        => '',
			'imagery_date'   => '',
		);
	}

	/** Polygon area in m² (local equirectangular projection; accurate at house scale). */
	public static function area_m2( array $pts ) {
		$n    = count( $pts );
		$lat0 = array_sum( array_column( $pts, 0 ) ) / $n;
		$lng0 = array_sum( array_column( $pts, 1 ) ) / $n;
		$kx   = 111320 * cos( deg2rad( $lat0 ) );
		$ky   = 110540;
		$xy   = array();
		foreach ( $pts as $p ) {
			$xy[] = array( ( $p[1] - $lng0 ) * $kx, ( $p[0] - $lat0 ) * $ky );
		}
		$sum = 0;
		for ( $i = 0; $i < $n; $i++ ) {
			$j    = ( $i + 1 ) % $n;
			$sum += $xy[ $i ][0] * $xy[ $j ][1] - $xy[ $j ][0] * $xy[ $i ][1];
		}
		return abs( $sum ) / 2;
	}
}
