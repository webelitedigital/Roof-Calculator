<?php
/**
 * Public REST endpoints used by the front-end widget.
 *
 * POST /wp-json/roofcalc/v1/measure  → measure roof, return token + roof summary (no prices)
 * POST /wp-json/roofcalc/v1/lead     → store lead, return price ranges
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RoofCalc_Rest {

	const NS        = 'roofcalc/v1';
	const TOKEN_TTL = 2 * HOUR_IN_SECONDS;

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		$text = array(
			'type'              => 'string',
			'default'           => '',
			'sanitize_callback' => 'sanitize_text_field',
		);

		register_rest_route(
			self::NS,
			'/measure',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'measure' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'lat'     => array(
						'required'          => true,
						'type'              => 'number',
						'minimum'           => -90,
						'maximum'           => 90,
						'validate_callback' => 'rest_validate_request_arg',
					),
					'lng'     => array(
						'required'          => true,
						'type'              => 'number',
						'minimum'           => -180,
						'maximum'           => 180,
						'validate_callback' => 'rest_validate_request_arg',
					),
					'address' => array_merge( $text, array( 'required' => true ) ),
					'zip'     => $text,
					// Free provider: roof outline [[lat,lng],...], steepness key and outline source (osm|traced).
					'outline' => array(
						'type'    => 'array',
						'default' => array(),
					),
					// Open areas inside the outline (light wells, courtyards), subtracted from the roof.
					'holes'   => array(
						'type'    => 'array',
						'default' => array(),
					),
					'pitch'     => $text,
					'source'    => $text,
					// No-map method: home living area, stories, attached garage.
					'home_sqft' => array(
						'type'    => 'number',
						'default' => 0,
					),
					'stories'   => array(
						'type'    => 'integer',
						'default' => 1,
					),
					'garage'    => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/lead',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'lead' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'token'      => array_merge( $text, array( 'required' => true ) ),
					'material'   => $text,
					'name'       => $text,
					'email'      => $text,
					'phone'      => $text,
					'consent'    => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'website'    => $text, // Honeypot.
					'source_url' => $text,
				),
			)
		);
	}

	/* ------------------------------------------------------------------ */

	public static function measure( WP_REST_Request $r ) {
		if ( self::rate_limited( 'measure', 30 ) ) {
			return self::error( 'roofcalc_rate', 'Too many requests. Please try again in a little while.', 429 );
		}

		$lat     = (float) $r['lat'];
		$lng     = (float) $r['lng'];
		$address = mb_substr( (string) $r['address'], 0, 250 );
		$zip     = mb_substr( preg_replace( '/[^A-Za-z0-9 \-]/', '', (string) $r['zip'] ), 0, 12 );

		if ( ! RoofCalc_Settings::zip_allowed( $zip ) ) {
			$company = RoofCalc_Settings::get( 'company_name' );
			return self::error(
				'roofcalc_out_of_area',
				sprintf( 'Sorry, %s is outside the %s service area.', $zip ? $zip : 'this address', $company ),
				422
			);
		}

		// Automatic mode never asks the homeowner for steepness: a fallback outline or home size uses the assumed pitch.
		$auto  = RoofCalc_Settings::use_auto();
		$pitch = $auto ? RoofCalc_Settings::assumed_pitch() : (string) $r['pitch'];

		$outline     = $r['outline'];
		$solar_tried = false;
		if ( is_array( $outline ) && $outline ) {
			// Outline from OpenStreetMap or traced by the homeowner.
			$m = RoofCalc_Outline::measure( $outline, $pitch, $lat, $lng, (string) $r['source'], (array) $r['holes'] );
			if ( is_wp_error( $m ) ) {
				return self::error( $m->get_error_code(), $m->get_error_message(), 422 );
			}
		} elseif ( (float) $r['home_sqft'] > 0 ) {
			// No-map method: estimate from the home's living area.
			$m = RoofCalc_Outline::from_size( $r['home_sqft'], $r['stories'], rest_sanitize_boolean( $r['garage'] ), $pitch, $lat, $lng );
			if ( is_wp_error( $m ) ) {
				return self::error( $m->get_error_code(), $m->get_error_message(), 422 );
			}
		} elseif ( $auto || RoofCalc_Settings::use_google() ) {
			$solar_tried = true;
			$m = RoofCalc_Solar::measure( $lat, $lng );
			if ( is_wp_error( $m ) ) {
				if ( 'roofcalc_no_coverage' !== $m->get_error_code() ) {
					// Config / quota / network problems: log for the site owner, but still let the visitor continue as a lead.
					error_log( '[Roofing Calculator] ' . $m->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
				}
				$m = null;
			}
		} else {
			// Homeowner skipped outlining: still capture the lead for a manual measurement.
			$m = null;
		}

		if ( $m && $auto && 'google_solar' !== $m['source'] ) {
			// Pitch was not measured: tell the widget and flag the lead so the roofer checks it.
			$m['pitch_assumed'] = true;
			unset( $m['pitch_choice'] );
		}

		$token = wp_generate_password( 32, false, false );
		set_transient(
			'roofcalc_t_' . $token,
			array(
				'address'     => $address,
				'zip'         => $zip,
				'lat'         => $lat,
				'lng'         => $lng,
				'measurement' => $m,
			),
			self::TOKEN_TTL
		);

		return rest_ensure_response(
			array(
				'token'    => $token,
				'measured'     => (bool) $m,
				// Automatic mode: Google had no roof data here, so the widget falls back to the map outline.
				'solar_missed' => $solar_tried && ! $m,
				'roof'         => $m ? array(
					'area_sqft'     => (int) ( round( $m['area_sqft'] / 10 ) * 10 ),
					'faces'         => $m['faces'],
					'pitch'         => $m['pitch_rise'] . '/12',
					'pitch_assumed' => ! empty( $m['pitch_assumed'] ),
					'center'        => $m['center'],
					'bbox'          => $m['bbox'],
					'distance_m'    => $m['distance_m'],
					'source'        => $m['source'],
				) : null,
			)
		);
	}

	public static function lead( WP_REST_Request $r ) {
		if ( self::rate_limited( 'lead', 10 ) ) {
			return self::error( 'roofcalc_rate', 'Too many submissions. Please try again later.', 429 );
		}
		if ( '' !== (string) $r['website'] ) {
			return self::error( 'roofcalc_rejected', 'Your request could not be submitted.', 400 );
		}

		$token = preg_replace( '/[^A-Za-z0-9]/', '', (string) $r['token'] );
		$data  = $token ? get_transient( 'roofcalc_t_' . $token ) : false;
		if ( ! is_array( $data ) ) {
			return self::error( 'roofcalc_expired', 'Your session expired. Please enter your address again.', 410 );
		}

		$name   = trim( mb_substr( (string) $r['name'], 0, 100 ) );
		$email  = sanitize_email( (string) $r['email'] );
		$phone  = trim( mb_substr( (string) $r['phone'], 0, 30 ) );
		$digits = preg_replace( '/\D/', '', $phone );

		if ( mb_strlen( $name ) < 2 ) {
			return self::error( 'roofcalc_name', 'Please enter your name.', 422 );
		}
		if ( ! is_email( $email ) ) {
			return self::error( 'roofcalc_email', 'Please enter a valid email address.', 422 );
		}
		if ( strlen( $digits ) < 10 || strlen( $digits ) > 15 ) {
			return self::error( 'roofcalc_phone', 'Please enter a valid phone number.', 422 );
		}
		if ( ! rest_sanitize_boolean( $r['consent'] ) ) {
			return self::error( 'roofcalc_consent', 'Please agree to be contacted so we can send your estimate.', 422 );
		}

		// Offer only roof types that suit the measured roof; an unsuitable pick falls back to the first suitable one.
		$materials = $data['measurement'] ? RoofCalc_Settings::materials_for_rise( $data['measurement']['pitch_rise'] ) : RoofCalc_Settings::materials();
		$material  = $materials ? $materials[0] : array(
			'id'   => '',
			'name' => '',
		);
		foreach ( $materials as $mat ) {
			if ( $mat['id'] === (string) $r['material'] ) {
				$material = $mat;
				break;
			}
		}

		$estimate = $data['measurement'] ? RoofCalc_Pricing::estimate( $data['measurement'] ) : null;

		$lead = array(
			'name'          => $name,
			'email'         => $email,
			'phone'         => $phone,
			'address'       => $data['address'],
			'zip'           => $data['zip'],
			'lat'           => $data['lat'],
			'lng'           => $data['lng'],
			'material_id'   => $material['id'],
			'material_name' => $material['name'],
			'measured'      => (bool) $data['measurement'],
			'measurement'   => $data['measurement'],
			'estimate'      => $estimate,
			'consent'       => true,
			'consent_text'  => RoofCalc_Settings::consent_text(),
			'source_url'    => esc_url_raw( (string) $r['source_url'] ),
			'ip'            => self::ip(),
			'created_at'    => current_time( 'mysql' ),
		);

		$id = RoofCalc_Leads::create( $lead );
		if ( is_wp_error( $id ) ) {
			return self::error( 'roofcalc_save', 'Something went wrong saving your request. Please call us instead.', 500 );
		}
		delete_transient( 'roofcalc_t_' . $token );
		RoofCalc_Leads::deliver( $id, $lead );

		return rest_ensure_response(
			array(
				'measured'  => $lead['measured'],
				'selected'  => $material['id'],
				'estimates' => $estimate ? $estimate['items'] : array(),
			)
		);
	}

	/* ------------------------------------------------------------------ */

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	private static function ip() {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	}

	/** Simple per-IP hourly counter. */
	private static function rate_limited( $bucket, $max ) {
		$key   = 'roofcalc_rl_' . $bucket . '_' . md5( self::ip() );
		$count = (int) get_transient( $key );
		if ( $count >= $max ) {
			return true;
		}
		set_transient( $key, $count + 1, HOUR_IN_SECONDS );
		return false;
	}
}
