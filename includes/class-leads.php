<?php
/**
 * Lead storage (private custom post type), admin list, CSV export, email + webhook delivery.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RoofCalc_Leads {

	const CPT  = 'roofcalc_lead';
	const META = '_roofcalc_lead';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_cpt' ) );
		add_action( 'add_meta_boxes_' . self::CPT, array( __CLASS__, 'meta_box' ) );
		add_filter( 'manage_' . self::CPT . '_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_' . self::CPT . '_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
		add_action( 'restrict_manage_posts', array( __CLASS__, 'export_button' ) );
		add_action( 'admin_post_roofcalc_export', array( __CLASS__, 'export_csv' ) );
	}

	public static function register_cpt() {
		$cap = 'manage_options';
		register_post_type(
			self::CPT,
			array(
				'labels'       => array(
					'name'          => 'Leads',
					'singular_name' => 'Lead',
					'all_items'     => 'Leads',
					'edit_item'     => 'Lead',
					'search_items'  => 'Search leads',
					'not_found'     => 'No leads yet.',
				),
				'public'       => false,
				'show_ui'      => true,
				'show_in_menu' => RoofCalc_Settings::PAGE,
				'show_in_rest' => false,
				'supports'     => array( 'title' ),
				'map_meta_cap' => false,
				'capabilities' => array(
					'create_posts'       => 'do_not_allow',
					'edit_post'          => $cap,
					'read_post'          => $cap,
					'delete_post'        => $cap,
					'edit_posts'         => $cap,
					'edit_others_posts'  => $cap,
					'delete_posts'       => $cap,
					'publish_posts'      => $cap,
					'read_private_posts' => $cap,
				),
			)
		);
	}

	/**
	 * @return int|WP_Error Post ID.
	 */
	public static function create( array $lead ) {
		$id = wp_insert_post(
			array(
				'post_type'   => self::CPT,
				'post_status' => 'publish',
				'post_title'  => $lead['name'] . ' – ' . $lead['address'],
			),
			true
		);
		if ( ! is_wp_error( $id ) ) {
			update_post_meta( $id, self::META, $lead );
		}
		return $id;
	}

	public static function get( $post_id ) {
		$lead = get_post_meta( $post_id, self::META, true );
		return is_array( $lead ) ? $lead : array();
	}

	/** Range for the material the homeowner picked. */
	public static function selected_estimate( array $lead ) {
		if ( empty( $lead['estimate']['items'] ) ) {
			return null;
		}
		foreach ( $lead['estimate']['items'] as $item ) {
			if ( $item['id'] === $lead['material_id'] ) {
				return $item;
			}
		}
		return $lead['estimate']['items'][0];
	}

	/* ------------------------------------------------------------------ */
	/* Delivery                                                            */
	/* ------------------------------------------------------------------ */

	public static function deliver( $post_id, array $lead ) {
		$s       = RoofCalc_Settings::get();
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );

		$to = array_values( array_filter( array_map( 'trim', explode( ',', (string) $s['notify_emails'] ) ), 'is_email' ) );
		if ( $to ) {
			$reply_name = str_replace( array( '<', '>', ',', '"', "\r", "\n" ), '', $lead['name'] );
			wp_mail(
				$to,
				sprintf( 'New roof estimate lead: %s (%s)', $lead['name'], $lead['address'] ),
				self::admin_email( $post_id, $lead ),
				array_merge( $headers, array( sprintf( 'Reply-To: %s <%s>', $reply_name, $lead['email'] ) ) )
			);
		}

		if ( ! empty( $s['send_customer_email'] ) ) {
			wp_mail(
				$lead['email'],
				sprintf( 'Your roof estimate from %s', $s['company_name'] ),
				self::customer_email( $lead ),
				$headers
			);
		}

		if ( ! empty( $s['webhook_url'] ) ) {
			wp_remote_post(
				$s['webhook_url'],
				array(
					'timeout'  => 5,
					'blocking' => false,
					'headers'  => array( 'Content-Type' => 'application/json' ),
					'body'     => wp_json_encode( self::webhook_payload( $post_id, $lead ) ),
				)
			);
		}

		/**
		 * Fires after a lead is stored and delivered. Hook here for custom CRM integrations.
		 *
		 * @param int   $post_id Lead post ID.
		 * @param array $lead    Lead data.
		 */
		do_action( 'roofcalc_lead_created', $post_id, $lead );
	}

	public static function webhook_payload( $post_id, array $lead ) {
		$sel                  = self::selected_estimate( $lead );
		$m                    = $lead['measured'] ? $lead['measurement'] : null;
		list( $first, $last ) = array_pad( explode( ' ', $lead['name'], 2 ), 2, '' );
		return array(
			'lead_id'        => $post_id,
			'created_at'     => $lead['created_at'],
			'first_name'     => $first,
			'last_name'      => $last,
			'name'           => $lead['name'],
			'email'          => $lead['email'],
			'phone'          => $lead['phone'],
			'address'        => $lead['address'],
			'zip'            => $lead['zip'],
			'latitude'       => $lead['lat'],
			'longitude'      => $lead['lng'],
			'material'       => $lead['material_name'],
			'measured'       => (bool) $lead['measured'],
			'roof_area_sqft' => $m ? $m['area_sqft'] : null,
			'roof_faces'     => $m ? $m['faces'] : null,
			'roof_pitch'     => $m ? $m['pitch_rise'] . '/12' : null,
			'pitch_assumed'  => $m ? ! empty( $m['pitch_assumed'] ) : null,
			'measured_by'    => $m ? self::source_label( $m ) : 'Not measured',
			'estimate_low'   => $sel ? $sel['low'] : null,
			'estimate_high'  => $sel ? $sel['high'] : null,
			'all_estimates'  => $lead['estimate'] ? $lead['estimate']['items'] : array(),
			'consent'        => (bool) $lead['consent'],
			'consent_text'   => $lead['consent_text'],
			'source_url'     => $lead['source_url'],
			'admin_url'      => admin_url( 'post.php?post=' . $post_id . '&action=edit' ),
		);
	}

	public static function source_label( $m ) {
		$labels = array(
			'google_solar' => 'Google Solar API (automatic)',
			'osm'          => 'OpenStreetMap building outline, confirmed by homeowner',
			'traced'       => 'Roof outline traced by homeowner',
			'size'         => 'Estimated from home size entered by homeowner',
		);
		$label = isset( $m['source'], $labels[ $m['source'] ] ) ? $labels[ $m['source'] ] : 'Unknown';
		if ( isset( $m['source'] ) && 'size' === $m['source'] ) {
			$label .= sprintf(
				' (%s sq ft living area, %d %s%s)',
				number_format( (float) $m['home_sqft'] ),
				(int) $m['stories'],
				1 === (int) $m['stories'] ? 'story' : 'stories',
				! empty( $m['garage'] ) ? ', attached garage' : ''
			);
		}
		return $label;
	}

	/** Label => already-escaped HTML. */
	private static function rows( array $lead ) {
		$sel  = self::selected_estimate( $lead );
		$m    = $lead['measured'] ? $lead['measurement'] : null;
		$rows = array(
			'Name'     => esc_html( $lead['name'] ),
			'Phone'    => '<a href="tel:' . esc_attr( $lead['phone'] ) . '">' . esc_html( $lead['phone'] ) . '</a>',
			'Email'    => '<a href="mailto:' . esc_attr( $lead['email'] ) . '">' . esc_html( $lead['email'] ) . '</a>',
			'Address'  => '<a href="' . esc_url( 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( $lead['address'] ) ) . '">' . esc_html( $lead['address'] ) . '</a>',
			'Material' => esc_html( $lead['material_name'] ),
		);
		if ( $m ) {
			$squares                = $lead['estimate'] ? ' (' . $lead['estimate']['squares'] . ' squares incl. waste)' : '';
			$rows['Roof area']      = esc_html( number_format( $m['area_sqft'] ) . ' sq ft' . $squares );
			$rows['Measured by']    = esc_html( self::source_label( $m ) );
			if ( ! empty( $m['footprint_sqft'] ) ) {
				$rows['Footprint'] = esc_html( number_format( $m['footprint_sqft'] ) . ' sq ft (before overhang & slope)' );
			}
			if ( null !== $m['faces'] ) {
				$rows['Roof faces'] = esc_html( $m['faces'] );
			}
			$rows['Pitch'] = ! empty( $m['pitch_assumed'] )
				? '<strong>' . esc_html( $m['pitch_rise'] . '/12 ASSUMED (no satellite pitch data for this home). Please verify.' ) . '</strong>'
				: esc_html( $m['pitch_rise'] . '/12' . ( ! empty( $m['pitch_choice'] ) ? ' (homeowner chose: ' . $m['pitch_choice'] . ')' : '' ) );
			if ( ! empty( $m['quality'] ) ) {
				$rows['Imagery'] = esc_html( trim( $m['quality'] . ' ' . $m['imagery_date'] ) );
			}
		} else {
			$rows['Roof area'] = '<strong>Not measured automatically. Manual measurement needed.</strong>';
		}
		if ( $sel ) {
			$rows['Estimate'] = '<strong>' . esc_html( RoofCalc_Pricing::money( $sel['low'] ) . ' – ' . RoofCalc_Pricing::money( $sel['high'] ) ) . '</strong>';
		}
		$rows['Consent'] = $lead['consent'] ? 'Yes' : 'No';
		$rows['Source']  = esc_html( $lead['source_url'] );
		$rows['Date']    = esc_html( $lead['created_at'] );
		return $rows;
	}

	private static function table( array $rows ) {
		$html = '<table cellpadding="6" cellspacing="0" style="border-collapse:collapse;font-family:Arial,sans-serif;font-size:14px">';
		foreach ( $rows as $label => $value ) {
			$html .= '<tr><td style="border-bottom:1px solid #eee;color:#666;white-space:nowrap;vertical-align:top"><strong>' . esc_html( $label ) . '</strong></td><td style="border-bottom:1px solid #eee">' . $value . '</td></tr>';
		}
		return $html . '</table>';
	}

	private static function admin_email( $post_id, array $lead ) {
		return '<h2 style="font-family:Arial,sans-serif">New roof estimate lead</h2>'
			. self::table( self::rows( $lead ) )
			. '<p style="font-family:Arial,sans-serif"><a href="' . esc_url( admin_url( 'post.php?post=' . $post_id . '&action=edit' ) ) . '">View in WordPress</a></p>';
	}

	private static function customer_email( array $lead ) {
		$s     = RoofCalc_Settings::get();
		$first = strtok( $lead['name'], ' ' );
		$html  = '<div style="font-family:Arial,sans-serif;font-size:15px;color:#222;max-width:560px">';
		$html .= '<p>Hi ' . esc_html( $first ) . ',</p>';
		$html .= '<p>Thanks for using our roof estimator for <strong>' . esc_html( $lead['address'] ) . '</strong>.</p>';

		if ( $lead['estimate'] ) {
			$m     = $lead['measurement'];
			$faces = null !== $m['faces'] ? ' with ' . esc_html( $m['faces'] ) . ' roof faces' : '';
			$html .= '<p>Your roof measures about <strong>' . esc_html( number_format( $m['area_sqft'] ) ) . ' sq ft</strong>' . $faces . ( empty( $m['pitch_assumed'] ) ? ' and a pitch of about ' . esc_html( $m['pitch_rise'] ) . '/12' : '' ) . '.</p>';
			$html .= '<table cellpadding="8" cellspacing="0" style="border-collapse:collapse;width:100%">';
			foreach ( $lead['estimate']['items'] as $item ) {
				$hl    = $item['id'] === $lead['material_id'] ? 'font-weight:bold;background:#f7f0e3;' : '';
				$html .= '<tr style="' . $hl . '"><td style="border-bottom:1px solid #eee">' . esc_html( $item['name'] ) . '</td><td style="border-bottom:1px solid #eee;text-align:right">' . esc_html( RoofCalc_Pricing::money( $item['low'] ) . ' – ' . RoofCalc_Pricing::money( $item['high'] ) ) . '</td></tr>';
			}
			$html .= '</table>';
		} else {
			$html .= '<p>We couldn\'t measure your roof automatically from satellite imagery, so a member of our team will measure it and contact you shortly with an accurate estimate.</p>';
		}

		$html .= '<p style="color:#666;font-size:13px">' . esc_html( $s['disclaimer'] ) . '</p>';
		if ( $s['cta_url'] ) {
			$html .= '<p><a href="' . esc_url( $s['cta_url'] ) . '" style="display:inline-block;background:' . esc_attr( $s['primary_color'] ) . ';color:#232323;font-weight:bold;padding:14px 24px;text-decoration:none;text-transform:uppercase;letter-spacing:.5px">' . esc_html( $s['cta_label'] ) . '</a></p>';
		}
		$html .= '<p>' . esc_html( $s['company_name'] ) . ( $s['company_phone'] ? '<br>' . esc_html( $s['company_phone'] ) : '' ) . '</p></div>';
		return $html;
	}

	/* ------------------------------------------------------------------ */
	/* Admin screens                                                       */
	/* ------------------------------------------------------------------ */

	public static function meta_box() {
		add_meta_box(
			'roofcalc_lead',
			'Lead details',
			static function ( $post ) {
				$lead = self::get( $post->ID );
				echo $lead ? self::table( self::rows( $lead ) ) : '<p>No data.</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- values escaped in rows().
			},
			self::CPT,
			'normal',
			'high'
		);
	}

	public static function columns( $cols ) {
		return array(
			'cb'       => isset( $cols['cb'] ) ? $cols['cb'] : '',
			'title'    => 'Lead',
			'rc_phone' => 'Phone',
			'rc_email' => 'Email',
			'rc_roof'  => 'Roof',
			'rc_est'   => 'Estimate',
			'date'     => 'Date',
		);
	}

	public static function column( $col, $post_id ) {
		$lead = self::get( $post_id );
		if ( ! $lead ) {
			return;
		}
		switch ( $col ) {
			case 'rc_phone':
				echo '<a href="tel:' . esc_attr( $lead['phone'] ) . '">' . esc_html( $lead['phone'] ) . '</a>';
				break;
			case 'rc_email':
				echo '<a href="mailto:' . esc_attr( $lead['email'] ) . '">' . esc_html( $lead['email'] ) . '</a>';
				break;
			case 'rc_roof':
				echo $lead['measured']
					? esc_html( number_format( $lead['measurement']['area_sqft'] ) . ' sq ft · ' . $lead['measurement']['pitch_rise'] . '/12' )
					: '<em>Needs manual measure</em>';
				break;
			case 'rc_est':
				$sel = self::selected_estimate( $lead );
				echo $sel ? esc_html( RoofCalc_Pricing::money( $sel['low'] ) . ' – ' . RoofCalc_Pricing::money( $sel['high'] ) ) : '—';
				echo '<br><small>' . esc_html( $lead['material_name'] ) . '</small>';
				break;
		}
	}

	public static function export_button( $post_type ) {
		if ( self::CPT !== $post_type ) {
			return;
		}
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=roofcalc_export' ), 'roofcalc_export' );
		echo '<a href="' . esc_url( $url ) . '" class="button" style="margin-left:6px">Export CSV</a>';
	}

	public static function export_csv() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'roofcalc_export' );

		$ids = get_posts(
			array(
				'post_type'      => self::CPT,
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=roof-leads-' . gmdate( 'Y-m-d' ) . '.csv' );

		$out            = fopen( 'php://output', 'w' );
		$header_written = false;
		foreach ( $ids as $id ) {
			$lead = self::get( $id );
			if ( ! $lead ) {
				continue;
			}
			$row = self::webhook_payload( $id, $lead );
			unset( $row['all_estimates'], $row['admin_url'], $row['consent_text'] );
			$row = array_map(
				static function ( $v ) {
					$v = is_bool( $v ) ? ( $v ? 'yes' : 'no' ) : (string) $v;
					// Prevent spreadsheet formula injection.
					return preg_match( '/^[=+\-@]/', $v ) ? "'" . $v : $v;
				},
				$row
			);
			if ( ! $header_written ) {
				fputcsv( $out, array_keys( $row ) );
				$header_written = true;
			}
			fputcsv( $out, array_values( $row ) );
		}
		fclose( $out );
		exit;
	}
}
