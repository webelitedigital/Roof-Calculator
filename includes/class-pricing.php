<?php
/**
 * Turns roof measurements into a price range per material.
 *
 * squares   = roof sq ft / 100 × (1 + waste%)
 * estimate  = squares × (material $/sq + tear-off $/sq) × pitch factor × complexity factor
 * range     = estimate × (1 − low%) … estimate × (1 + high%), floored at the minimum job price
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RoofCalc_Pricing {

	public static function pitch_multiplier( $deg ) {
		$s    = RoofCalc_Settings::get();
		$rise = tan( deg2rad( max( 0, min( 80, (float) $deg ) ) ) ) * 12;
		if ( $rise <= 6.5 ) {
			return (float) $s['pitch_mult_low'];
		}
		if ( $rise <= 9.5 ) {
			return (float) $s['pitch_mult_mid'];
		}
		if ( $rise <= 12.5 ) {
			return (float) $s['pitch_mult_high'];
		}
		return (float) $s['pitch_mult_steep'];
	}

	/**
	 * @param array $m Measurement from RoofCalc_Solar::measure().
	 * @return array|null
	 */
	public static function estimate( array $m ) {
		$s    = RoofCalc_Settings::get();
		$sqft = isset( $m['area_sqft'] ) ? (float) $m['area_sqft'] : 0;
		if ( $sqft <= 0 ) {
			return null;
		}

		// Area-weighted pitch factor, so a steep dormer doesn't reprice the whole roof.
		$seg_total = 0;
		$weighted  = 0;
		foreach ( (array) $m['segments'] as $seg ) {
			$seg_total += $seg['sqft'];
			$weighted  += $seg['sqft'] * self::pitch_multiplier( $seg['pitch'] );
		}
		$pitch_factor = $seg_total > 0 ? $weighted / $seg_total : 1.0;

		$complex_faces  = (int) $s['complex_faces'];
		$complex_factor = ( $complex_faces > 0 && (int) $m['faces'] >= $complex_faces ) ? (float) $s['complex_mult'] : 1.0;

		$squares = $sqft / 100 * ( 1 + (float) $s['waste'] / 100 );
		$factor  = $pitch_factor * $complex_factor;

		$items = array();
		// Only quote roof types that suit this roof (flat systems for flat roofs, the rest for sloped).
		foreach ( RoofCalc_Settings::materials_for_rise( isset( $m['pitch_rise'] ) ? $m['pitch_rise'] : 6 ) as $mat ) {
			$tearoff = ! empty( $mat['tearoff'] ) ? (float) $s['tearoff'] : 0.0;
			$base    = $squares * ( $mat['price'] + $tearoff ) * $factor;
			$low     = max( (float) $s['min_job'], $base * ( 1 - (float) $s['range_low'] / 100 ) );
			$high    = max( $low, (float) $s['min_job'], $base * ( 1 + (float) $s['range_high'] / 100 ) );
			$items[] = array(
				'id'   => $mat['id'],
				'name' => $mat['name'],
				'low'  => self::round_to( $low ),
				'high' => self::round_to( $high ),
				'url'  => $mat['url'],
			);
		}

		return array(
			'squares'           => round( $squares, 1 ),
			'pitch_factor'      => round( $pitch_factor, 2 ),
			'complexity_factor' => $complex_factor,
			'items'             => $items,
		);
	}

	public static function round_to( $n, $step = 100 ) {
		return (int) ( round( $n / $step ) * $step );
	}

	public static function money( $n ) {
		return RoofCalc_Settings::get( 'currency_symbol' ) . number_format( (float) $n );
	}
}
