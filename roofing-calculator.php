<?php
/**
 * Plugin Name:       Roofing Calculator
 * Description:       Instant roof replacement estimates: address lookup, satellite roof measurement, lead capture, and a price range. Free by default (OpenStreetMap + satellite tracing); optional Google Solar API. Use the shortcode [roof_calculator].
 * Version:           1.4.1
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Text Domain:       roofing-calculator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ROOFCALC_VERSION', '1.4.1' );
define( 'ROOFCALC_FILE', __FILE__ );
define( 'ROOFCALC_DIR', plugin_dir_path( __FILE__ ) );
define( 'ROOFCALC_URL', plugin_dir_url( __FILE__ ) );

require_once ROOFCALC_DIR . 'includes/class-settings.php';
require_once ROOFCALC_DIR . 'includes/class-solar.php';
require_once ROOFCALC_DIR . 'includes/class-outline.php';
require_once ROOFCALC_DIR . 'includes/class-pricing.php';
require_once ROOFCALC_DIR . 'includes/class-leads.php';
require_once ROOFCALC_DIR . 'includes/class-rest.php';
require_once ROOFCALC_DIR . 'includes/class-shortcode.php';

add_action(
	'plugins_loaded',
	static function () {
		RoofCalc_Settings::init();
		RoofCalc_Leads::init();
		RoofCalc_Rest::init();
		RoofCalc_Shortcode::init();
	}
);
