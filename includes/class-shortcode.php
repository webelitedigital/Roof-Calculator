<?php
/**
 * [roof_calculator] shortcode: outputs the widget container and loads its assets.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RoofCalc_Shortcode {

	private static $config_printed = false;

	public static function init() {
		add_shortcode( 'roof_calculator', array( __CLASS__, 'render' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
	}

	public static function register_assets() {
		wp_register_style( 'roofcalc-leaflet', ROOFCALC_URL . 'assets/vendor/leaflet/leaflet.css', array(), '1.9.4' );
		wp_register_script( 'roofcalc-leaflet', ROOFCALC_URL . 'assets/vendor/leaflet/leaflet.js', array(), '1.9.4', true );
		wp_register_style( 'roofcalc', ROOFCALC_URL . 'assets/css/roof-calculator.css', array(), ROOFCALC_VERSION );
		wp_register_script( 'roofcalc', ROOFCALC_URL . 'assets/js/roof-calculator.js', array(), ROOFCALC_VERSION, true );
	}

	public static function render() {
		$s      = RoofCalc_Settings::get();
		$google = RoofCalc_Settings::use_google();
		$auto   = ! $google && RoofCalc_Settings::use_auto();

		// Block themes render shortcodes before wp_enqueue_scripts, so register the assets here if needed.
		if ( ! wp_script_is( 'roofcalc', 'registered' ) ) {
			self::register_assets();
		}

		if ( ! $google ) {
			wp_enqueue_style( 'roofcalc-leaflet' );
			wp_enqueue_script( 'roofcalc-leaflet' );
		}
		wp_enqueue_style( 'roofcalc' );
		wp_enqueue_script( 'roofcalc' );

		if ( ! self::$config_printed ) {
			self::$config_printed = true;

			$materials = array_map(
				static function ( $m ) {
					return array(
						'id'   => $m['id'],
						'name' => $m['name'],
						'roof' => $m['roof'],
						'url'  => $m['url'],
					);
				},
				RoofCalc_Settings::materials()
			);

			$pitches = array();
			foreach ( RoofCalc_Outline::pitches() as $key => $p ) {
				$pitches[] = array(
					'id'    => $key,
					'label' => $p[0],
					'rise'  => $p[1],
				);
			}

			$config = array(
				'provider'    => $google ? 'google' : ( $auto ? 'auto' : 'free' ),
				'assumedPitch' => RoofCalc_Settings::assumed_pitch(),
				'restUrl'     => esc_url_raw( rest_url( RoofCalc_Rest::NS . '/' ) ),
				'mapsKey'     => $google ? $s['browser_key'] : '',
				'tileUrl'     => $s['tile_url'],
				'tileAttr'    => $s['tile_attribution'],
				'searchNear'  => $s['search_near'],
				'countries'   => array_values( array_filter( explode( ',', $s['country'] ) ) ),
				'materials'   => $materials,
				'pitches'     => $pitches,
				'flatMaxRise' => RoofCalc_Settings::FLAT_MAX_RISE,
				'overhang'    => (float) $s['overhang'],
				'garageSqft'  => RoofCalc_Outline::GARAGE_SQFT,
				'currency'    => $s['currency_symbol'],
				'company'     => $s['company_name'],
				'phone'       => $s['company_phone'],
				'ctaLabel'    => $s['cta_label'],
				'ctaUrl'      => $s['cta_url'],
				'contactLabel' => $s['contact_label'],
				'contactUrl'  => $s['contact_url'],
				'consentText' => RoofCalc_Settings::consent_text(),
				'disclaimer'  => $s['disclaimer'],
				'emailCopy'   => ! empty( $s['send_customer_email'] ),
			);
			wp_add_inline_script( 'roofcalc', 'window.RoofCalcConfig = ' . wp_json_encode( $config ) . ';', 'before' );
		}

		$style = sprintf( '--rc-accent:%s;--rc-dark:%s', $s['primary_color'], $s['dark_color'] );
		return '<div class="roofcalc" style="' . esc_attr( $style ) . '"><noscript>Please enable JavaScript to use the roof calculator.</noscript></div>';
	}
}
