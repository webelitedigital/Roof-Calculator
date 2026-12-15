<?php
/**
 * Admin settings: API keys, pricing, lead routing, display.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RoofCalc_Settings {

	const OPTION = 'roofcalc_settings';
	const PAGE   = 'roofcalc';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_upgrade' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( ROOFCALC_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function defaults() {
		return array(
			// Measurement.
			'provider'            => 'free',
			'country'             => 'us',
			'search_near'         => '37.55,-122.15', // San Francisco Bay Area.
			'tile_url'            => 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',
			'tile_attribution'    => 'Imagery © Esri, Maxar, Earthstar Geographics | Addresses & buildings © OpenStreetMap contributors',
			'overhang'            => 8,
			'assumed_pitch'       => 'medium',
			// Google (optional).
			'browser_key'         => '',
			'server_key'          => '',
			// Pricing.
			'materials'           => self::default_materials(),
			'tearoff'             => 100,
			'waste'               => 12,
			'min_job'             => 5000,
			'range_low'           => 10,
			'range_high'          => 15,
			'pitch_mult_low'      => 1.00,
			'pitch_mult_mid'      => 1.15,
			'pitch_mult_high'     => 1.30,
			'pitch_mult_steep'    => 1.50,
			'complex_faces'       => 12,
			'complex_mult'        => 1.10,
			'currency_symbol'     => '$',
			'service_zips'        => '',
			// Leads.
			'notify_emails'       => get_option( 'admin_email' ),
			'send_customer_email' => 1,
			'webhook_url'         => '',
			// Display.
			'company_name'        => 'Imperia Roofing & Exteriors',
			'company_phone'       => '(650) 200-6968',
			'cta_label'           => 'Schedule an Appointment',
			'cta_url'             => home_url( '/schedule-an-appointment/' ),
			'contact_label'       => 'Contact Us',
			'contact_url'         => home_url( '/contact-us/' ),
			'primary_color'       => '#c39c57',
			'dark_color'          => '#17224d',
			'consent_text'        => 'By submitting, I agree that {company} may contact me by phone, text message and email about my roofing project, including with automated technology. Consent is not a condition of purchase. Msg & data rates may apply. Reply STOP to opt out.',
			'disclaimer'          => 'This is an estimate based on satellite imagery and typical project costs. It is not a final quote. Final pricing is confirmed after a free on-site inspection.',
		);
	}

	/**
	 * Every roof system Imperia lists on its Roofing, Residential and Commercial Roofing pages.
	 * Prices per square are typical US installed prices (the site lists none): the client should adjust them.
	 * Format: Name|price per square|pitched, flat or any|page URL|no-tearoff (optional)
	 */
	public static function default_materials() {
		return implode(
			"\n",
			array(
				'Asphalt & Architectural Shingles|500|pitched|' . home_url( '/asphalt-architectural-shingles/' ),
				'Metal Roofing|1000|pitched|' . home_url( '/metal-roofing/' ),
				'Concrete Tile Roofing|900|pitched|' . home_url( '/tile-roofing/' ),
				'Clay Tile Roofing|1300|pitched|' . home_url( '/tile-roofing/' ),
				'Composite (Synthetic) Tile Roofing|850|pitched|' . home_url( '/tile-roofing/' ),
				'Slate Roofing|1800|pitched|' . home_url( '/slate-roofing/' ),
				'Modified Bitumen Roofing|600|flat|' . home_url( '/modified-bitumen-roofing/' ),
				'TPO Roofing|650|flat|' . home_url( '/tpo/' ),
				'PVC Roofing|750|flat|' . home_url( '/pvc-roofing/' ),
				'Roof Coating & Sealing|300|flat|' . home_url( '/roof-coating-sealing/' ) . '|no-tearoff',
			)
		);
	}

	/** Version 1.0 default list: replaced automatically on upgrade unless the client edited it. */
	private static function v1_default_materials() {
		return implode(
			"\n",
			array(
				'Asphalt & Architectural Shingles|700|pitched|' . home_url( '/asphalt-architectural-shingles/' ),
				'Metal Roofing|1400|pitched|' . home_url( '/metal-roofing/' ),
				'Tile Roofing|1600|pitched|' . home_url( '/tile-roofing/' ),
				'Slate Roofing|2800|pitched|' . home_url( '/slate-roofing/' ),
				'Modified Bitumen Roofing|900|flat|' . home_url( '/modified-bitumen-roofing/' ),
				'TPO Roofing|950|flat|' . home_url( '/tpo/' ),
				'PVC Roofing|1100|flat|' . home_url( '/pvc-roofing/' ),
			)
		);
	}

	/** One-time upgrade: bring untouched 1.0 material lists up to the full company list. */
	public static function maybe_upgrade() {
		if ( get_option( 'roofcalc_version' ) === ROOFCALC_VERSION ) {
			return;
		}
		$opts = get_option( self::OPTION );
		if ( is_array( $opts ) && isset( $opts['materials'] ) ) {
			$normalize = static function ( $s ) {
				return trim( str_replace( "\r", '', (string) $s ) );
			};
			if ( $normalize( $opts['materials'] ) === $normalize( self::v1_default_materials() ) ) {
				$opts['materials'] = self::default_materials();
				update_option( self::OPTION, $opts );
			}
		}
		// 1.3.3: repair a tile URL whose {z}/{y}/{x} placeholders were stripped by an earlier settings save.
		$opts = get_option( self::OPTION );
		if ( is_array( $opts ) && ! empty( $opts['tile_url'] ) && false === strpos( $opts['tile_url'], '{z}' ) && preg_match( '#/z/y/x$#', $opts['tile_url'] ) ) {
			$opts['tile_url'] = preg_replace( '#/z/y/x$#', '/{z}/{y}/{x}', $opts['tile_url'] );
			update_option( self::OPTION, $opts );
		}
		// 1.3.3: use the services menu's names for two roof systems.
		$opts = get_option( self::OPTION );
		if ( is_array( $opts ) && isset( $opts['materials'] ) ) {
			$renamed = str_replace(
				array( 'Modified Bitumen (Torch-Down) Roofing|', 'Roof Coating & Restoration|' ),
				array( 'Modified Bitumen Roofing|', 'Roof Coating & Sealing|' ),
				$opts['materials']
			);
			if ( $renamed !== $opts['materials'] ) {
				$opts['materials'] = $renamed;
				update_option( self::OPTION, $opts );
			}
		}
		// 1.3.2: the results buttons became "Schedule an Appointment" + "Contact Us" (replace the old untouched default).
		$opts = get_option( self::OPTION );
		if ( is_array( $opts ) && isset( $opts['cta_label'] ) && 'Get My Free Inspection' === $opts['cta_label'] ) {
			$opts['cta_label'] = 'Schedule an Appointment';
			$opts['cta_url']   = home_url( '/schedule-an-appointment/' );
			update_option( self::OPTION, $opts );
		}
		update_option( 'roofcalc_version', ROOFCALC_VERSION );
	}

	public static function get( $key = null ) {
		$opts = wp_parse_args( (array) get_option( self::OPTION, array() ), self::defaults() );
		if ( null === $key ) {
			return $opts;
		}
		return isset( $opts[ $key ] ) ? $opts[ $key ] : null;
	}

	/** Roofs at or below this rise (per 12") count as flat, so flat-roof systems are offered. */
	const FLAT_MAX_RISE = 2;

	/**
	 * Materials configured as "Name|price per square|pitched,flat or any|optional page URL" lines.
	 *
	 * @return array<int, array{id:string,name:string,price:float,roof:string,url:string}>
	 */
	public static function materials() {
		$out  = array();
		$seen = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) self::get( 'materials' ) ) as $line ) {
			$parts = array_map( 'trim', explode( '|', $line ) );
			if ( count( $parts ) < 2 || '' === $parts[0] ) {
				continue;
			}
			$price = (float) preg_replace( '/[^0-9.]/', '', $parts[1] );
			$id    = sanitize_title( $parts[0] );
			if ( $price <= 0 || isset( $seen[ $id ] ) ) {
				continue;
			}
			$roof        = isset( $parts[2] ) ? strtolower( $parts[2] ) : 'any';
			$seen[ $id ] = true;
			$out[]       = array(
				'id'    => $id,
				'name'  => $parts[0],
				'price' => $price,
				'roof'  => in_array( $roof, array( 'pitched', 'flat' ), true ) ? $roof : 'any',
				'url'     => isset( $parts[3] ) ? esc_url_raw( $parts[3] ) : '',
				// Coatings and overlays go over the existing roof, so no tear-off is charged.
				'tearoff' => ! ( isset( $parts[4] ) && 'no-tearoff' === strtolower( $parts[4] ) ),
			);
		}
		return $out;
	}

	/** Materials suited to a roof of the given rise (per 12"). Falls back to all if none match. */
	public static function materials_for_rise( $rise ) {
		// Every roof system the company offers is always quoted (client request, 1.3.3);
		// the widget only uses the flat/pitched tag to preselect a suitable one.
		unset( $rise );
		return self::materials();
	}

	/**
	 * Service-area check. Empty list = everywhere. Supports a trailing * wildcard (e.g. 752*).
	 */
	public static function zip_allowed( $zip ) {
		$list = trim( (string) self::get( 'service_zips' ) );
		$zip  = strtoupper( trim( (string) $zip ) );
		if ( '' === $list || '' === $zip ) {
			return true;
		}
		foreach ( preg_split( '/[\s,]+/', $list ) as $pattern ) {
			$pattern = strtoupper( trim( $pattern ) );
			if ( '' === $pattern ) {
				continue;
			}
			if ( '*' === substr( $pattern, -1 ) ) {
				if ( 0 === strpos( $zip, rtrim( $pattern, '*' ) ) ) {
					return true;
				}
			} elseif ( $pattern === $zip ) {
				return true;
			}
		}
		return false;
	}

	public static function consent_text() {
		return str_replace( '{company}', (string) self::get( 'company_name' ), (string) self::get( 'consent_text' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Admin UI                                                            */
	/* ------------------------------------------------------------------ */

	private static function sections() {
		return array(
			'measure' => array(
				'title'  => 'Roof measurement',
				'fields' => array(
					'provider'         => array(
						'Measurement provider',
						'select',
						'<strong>Automatic (recommended):</strong> the homeowner only enters an address. Roof area, pitch and faces come from the Google Solar API, so the homeowner is never asked how steep the roof is. Address search and the map stay free (OpenStreetMap). It needs only the <em>Server API key</em> below. Google bills Solar API "Building Insights" calls beyond a monthly free allowance; check Google\'s current pricing. If Google has no data for a home, the free building outline is used with the assumed pitch below, and the lead is flagged so you can check it.<br><strong>Free:</strong> no API keys and no cost. It uses OpenStreetMap for address search and building outlines, plus satellite map tiles. The homeowner confirms or traces the roof outline and picks the roof steepness.<br><strong>Google Solar API (all Google):</strong> like Automatic, but address search and the map also use Google (Places + Maps JavaScript), which needs the browser key too and costs more. If no browser key is entered, the calculator falls back to Free.',
						array(
							'auto'   => 'Automatic: free map + Google Solar roof measurement (no steepness question)',
							'free'   => 'Free (OpenStreetMap + satellite tracing, asks steepness)',
							'google' => 'Google Solar API, all Google (Places + Maps + Solar)',
						),
					),
					'assumed_pitch'    => array(
						'Assumed pitch (Automatic mode)',
						'select',
						'Used only when Google has no roof data for a home, because Automatic mode never asks the homeowner. The lead is marked "pitch assumed" so you can verify it.',
						array_map(
							static function ( $p ) {
								return $p[0] . ' (' . $p[1] . '/12)';
							},
							RoofCalc_Outline::pitches()
						),
					),
					'country'          => array( 'Country code(s)', 'text', 'Limits address suggestions. Comma-separated ISO codes, e.g. <code>us</code> or <code>us,ca</code>.' ),
					'search_near'      => array( 'Prefer addresses near', 'text', 'Latitude,longitude of your service area, e.g. <code>37.55,-122.15</code> for the San Francisco Bay Area. Address suggestions near it are shown first (others still appear). Leave empty for no preference.' ),
					'overhang'         => array( 'Eave overhang allowance (%)', 'number', 'Free mode, and Automatic mode when Google has no data. Building outlines trace the walls, so this % is added for eave overhangs on sloped roofs (typically 5 to 10). Flat roofs get none.' ),
					'tile_url'         => array( 'Satellite tile URL', 'url', 'Free mode map imagery. The default is Esri World Imagery. Review the imagery provider\'s terms for commercial use, or swap in another provider.' ),
					'tile_attribution' => array( 'Map attribution', 'text', 'Credit line shown on the map, as the imagery and OpenStreetMap licences require.' ),
				),
			),
			'google'  => array(
				'title'  => 'Google API keys (needed for Automatic and Google Solar modes)',
				'fields' => array(
					'browser_key' => array( 'Browser API key', 'text', 'Used in the visitor\'s browser for <strong>Maps JavaScript API</strong> and <strong>Places API (New)</strong>. Restrict it by HTTP referrer to your domain (e.g. <code>https://yourdomain.com/*</code>).' ),
					'server_key'  => array( 'Server API key', 'password', 'Used only by your server to call the <strong>Solar API</strong>. This is the only key Automatic mode needs. Restrict it to the Solar API (and your server IP if it is fixed). Leave blank to reuse the browser key. That only works if the browser key has <em>no</em> referrer restriction.' ),
				),
			),
			'pricing' => array(
				'title'  => 'Pricing',
				'fields' => array(
					'materials'        => array( 'Roof types & price per square', 'textarea', 'One per line: <code>Name|installed price per square|pitched, flat or any|page URL (optional)|no-tearoff (optional)</code>. 1 square = 100 sq ft. Add <code>no-tearoff</code> to options that go over the existing roof (e.g. coatings). <strong>pitched</strong> types are offered for sloped roofs, and <strong>flat</strong> types (Mod Bit, TPO, PVC) for flat roofs (2/12 or less). The URL adds a "Learn more" link on the results screen.' ),
					'tearoff'          => array( 'Tear-off & disposal per square', 'number', 'Added to every material.' ),
					'waste'            => array( 'Waste factor (%)', 'number', 'Typically 10 to 15.' ),
					'min_job'          => array( 'Minimum job price', 'number', '' ),
					'range_low'        => array( 'Range: low side (−%)', 'number', 'Shown price = estimate minus this %…' ),
					'range_high'       => array( 'Range: high side (+%)', 'number', '…to estimate plus this %.' ),
					'pitch_mult_low'   => array( 'Pitch multiplier: up to 6/12', 'number', 'Walkable roofs.' ),
					'pitch_mult_mid'   => array( 'Pitch multiplier: 7/12 to 9/12', 'number', '' ),
					'pitch_mult_high'  => array( 'Pitch multiplier: 10/12 to 12/12', 'number', '' ),
					'pitch_mult_steep' => array( 'Pitch multiplier: over 12/12', 'number', '' ),
					'complex_faces'    => array( 'Complex roof: number of faces', 'number', 'Roofs with at least this many faces get the complexity multiplier. 0 = off.' ),
					'complex_mult'     => array( 'Complexity multiplier', 'number', '' ),
					'currency_symbol'  => array( 'Currency symbol', 'text', '' ),
					'service_zips'     => array( 'Service area ZIP codes', 'textarea', 'Optional. Comma or newline separated. A trailing * matches a prefix (e.g. <code>752*</code>). Leave empty to accept all addresses.' ),
				),
			),
			'leads'   => array(
				'title'  => 'Leads',
				'fields' => array(
					'notify_emails'       => array( 'Notify these emails', 'text', 'Comma-separated. Each new lead is emailed here.' ),
					'send_customer_email' => array( 'Email the homeowner a copy', 'checkbox', '' ),
					'webhook_url'         => array( 'CRM webhook URL', 'url', 'Optional. Each lead is POSTed here as JSON (works with GoHighLevel, Zapier, Make, HubSpot workflows, JobNimbus via Zapier, etc.).' ),
				),
			),
			'display' => array(
				'title'  => 'Display & legal',
				'fields' => array(
					'company_name'  => array( 'Company name', 'text', '' ),
					'company_phone' => array( 'Company phone', 'text', 'Shown on the results screen.' ),
					'cta_label'     => array( 'Main results button label', 'text', '' ),
					'cta_url'       => array( 'Main results button link', 'url', 'e.g. your booking page. Leave empty to hide the button.' ),
					'contact_label' => array( 'Second results button label', 'text', '' ),
					'contact_url'   => array( 'Second results button link', 'url', 'e.g. your contact page. Leave empty to hide the button.' ),
					'primary_color' => array( 'Accent color (buttons)', 'color', 'Default matches the site\'s gold.' ),
					'dark_color'    => array( 'Dark color (headings, panels)', 'color', 'Default matches the site\'s navy.' ),
					'consent_text'  => array( 'Contact consent text (TCPA)', 'textarea', '<code>{company}</code> is replaced with your company name. Have the client\'s legal advisor approve this wording.' ),
					'disclaimer'    => array( 'Estimate disclaimer', 'textarea', '' ),
				),
			),
		);
	}

	private static function all_fields() {
		$fields = array();
		foreach ( self::sections() as $section ) {
			$fields += $section['fields'];
		}
		return $fields;
	}

	/** True when the Google Solar provider is selected and configured; otherwise the free provider is used. */
	public static function use_google() {
		return 'google' === self::get( 'provider' ) && '' !== (string) self::get( 'browser_key' );
	}

	/**
	 * True in Automatic mode with a usable key: free address search and map, roof area and pitch
	 * measured on the server by the Google Solar API (no steepness question).
	 */
	public static function use_auto() {
		return 'auto' === self::get( 'provider' ) && ( '' !== (string) self::get( 'server_key' ) || '' !== (string) self::get( 'browser_key' ) );
	}

	/** Pitch key used in Automatic mode when Google has no roof data. */
	public static function assumed_pitch() {
		$key = (string) self::get( 'assumed_pitch' );
		return array_key_exists( $key, RoofCalc_Outline::pitches() ) ? $key : 'medium';
	}

	public static function menu() {
		add_menu_page( 'Roof Calculator', 'Roof Calculator', 'manage_options', self::PAGE, array( __CLASS__, 'render' ), 'dashicons-admin-home', 58 );
		add_submenu_page( self::PAGE, 'Roof Calculator Settings', 'Settings', 'manage_options', self::PAGE, array( __CLASS__, 'render' ) );
	}

	public static function register() {
		register_setting(
			self::PAGE,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
			)
		);
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ) . '">Settings</a>' );
		return $links;
	}

	public static function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		$out   = array();
		foreach ( self::all_fields() as $key => $field ) {
			$type = $field[1];
			$val  = isset( $input[ $key ] ) ? wp_unslash( $input[ $key ] ) : '';
			switch ( $type ) {
				case 'select':
					$out[ $key ] = isset( $field[3][ $val ] ) ? $val : self::defaults()[ $key ];
					break;
				case 'number':
					$out[ $key ] = max( 0, (float) $val );
					break;
				case 'checkbox':
					$out[ $key ] = empty( $val ) ? 0 : 1;
					break;
				case 'textarea':
					$out[ $key ] = sanitize_textarea_field( $val );
					break;
				case 'url':
					// esc_url_raw() strips { and }, which would break map tile templates like .../{z}/{y}/{x}.
					$marks       = array( '{z}', '{x}', '{y}', '{s}', '{r}' );
					$safe        = array( 'RCZTPL', 'RCXTPL', 'RCYTPL', 'RCSTPL', 'RCRTPL' );
					$out[ $key ] = str_replace( $safe, $marks, esc_url_raw( str_replace( $marks, $safe, trim( $val ) ) ) );
					break;
				case 'color':
					$color       = sanitize_hex_color( $val );
					$out[ $key ] = $color ? $color : self::defaults()[ $key ];
					break;
				default:
					$out[ $key ] = sanitize_text_field( $val );
			}
		}
		$out['country'] = strtolower( preg_replace( '/[^a-zA-Z,]/', '', $out['country'] ) );
		$near           = array_map( 'trim', explode( ',', $out['search_near'] ) );
		$out['search_near'] = ( 2 === count( $near ) && is_numeric( $near[0] ) && is_numeric( $near[1] ) && abs( (float) $near[0] ) <= 90 && abs( (float) $near[1] ) <= 180 ) ? (float) $near[0] . ',' . (float) $near[1] : '';
		return $out;
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$opts = self::get();
		?>
		<div class="wrap">
			<h1>Roof Calculator</h1>

			<div class="notice notice-info inline" style="padding:12px 16px;">
				<p style="margin-top:0"><strong>How to use:</strong> add the shortcode <code>[roof_calculator]</code> to any page or post.</p>
				<p style="margin-bottom:0">The <strong>Free</strong> provider works without any API keys. Automatic mode needs a Server API key with the <em>Solar API</em> enabled in a Google Cloud project with billing. The all-Google mode also needs <em>Maps JavaScript API</em> and <em>Places API (New)</em> on a browser key. Leads are listed under <a href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . RoofCalc_Leads::CPT ) ); ?>">Roof Calculator → Leads</a>.</p>
			</div>

			<form method="post" action="options.php">
				<?php settings_fields( self::PAGE ); ?>
				<?php foreach ( self::sections() as $section ) : ?>
					<h2 class="title"><?php echo esc_html( $section['title'] ); ?></h2>
					<table class="form-table" role="presentation">
						<?php
						foreach ( $section['fields'] as $key => $field ) :
							list( $label, $type, $desc ) = $field;
							$name                        = self::OPTION . '[' . $key . ']';
							$id                          = 'roofcalc-' . $key;
							$val                         = $opts[ $key ];
							?>
							<tr>
								<th scope="row"><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label></th>
								<td>
									<?php if ( 'select' === $type ) : ?>
										<select id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>">
											<?php foreach ( $field[3] as $opt_val => $opt_label ) : ?>
												<option value="<?php echo esc_attr( $opt_val ); ?>" <?php selected( $val, $opt_val ); ?>><?php echo esc_html( $opt_label ); ?></option>
											<?php endforeach; ?>
										</select>
									<?php elseif ( 'textarea' === $type ) : ?>
										<textarea id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" rows="4" class="large-text"><?php echo esc_textarea( $val ); ?></textarea>
									<?php elseif ( 'checkbox' === $type ) : ?>
										<input type="checkbox" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" value="1" <?php checked( 1, (int) $val ); ?>>
									<?php elseif ( 'number' === $type ) : ?>
										<input type="number" step="any" min="0" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $val ); ?>" class="small-text">
									<?php elseif ( 'color' === $type ) : ?>
										<input type="color" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $val ); ?>">
									<?php else : ?>
										<input type="<?php echo 'password' === $type ? 'password' : ( 'url' === $type ? 'url' : 'text' ); ?>" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $val ); ?>" class="regular-text" autocomplete="off">
									<?php endif; ?>
									<?php if ( $desc ) : ?>
										<p class="description"><?php echo wp_kses( $desc, array( 'strong' => array(), 'em' => array(), 'code' => array(), 'br' => array() ) ); ?></p>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</table>
				<?php endforeach; ?>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
