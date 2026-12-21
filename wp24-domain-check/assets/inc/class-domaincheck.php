<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit();
}

/**
 * Whois server list.
 */
include_once( 'class-whoisfunctions.php' );
include_once( 'class-whoisservers.php' );

/**
 * Class for performing whois queries.
 */
class WP24_Domain_Check_Domaincheck {

	/**
	 * @var array Domain Check Settings.
	 */
	private $options;

	/**
	 * Constructor.
	 * 
	 * @return void
	 */
	public function __construct( $options ) {
		$this->options = $options;
	}

	/**
	 * Query a whois server.
	 *
	 * @param string $domain
	 * @param string $tld
	 * @param string $whoisserver
	 * @param string $status_free
	 * @return array Whois entry.
	 */
	private function whois( $domain, $tld, $whoisserver, $status_free ) {
		$array_result = array();
		$string = '';

		try {
			// use own error handler to handle also warnings in fsockopen
			set_error_handler( function ( $severity, $message, $file, $line ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- arguments come from PHP's internal error handler, not user input, and are never echoed.
				throw new ErrorException( $message, 0, $severity, $file, $line );
			});
			$fp = fsockopen( $whoisserver, 43, $errno, $errstr, 30 );
			// reset error handler function
			restore_error_handler();
			if ( ! $fp )
				$string = 'whois_query_error' . $errstr .' (' . $errno . ')';
			else {
				if ( 'de' != $tld && ! preg_match( '/^[a-zA-Z0-9-]*$/', $domain ) ) {
					// use idna class to encode idn domain
					require_once( 'class-idna-convert.php' );
					$idn = new idna_convert();
					$domain = $idn->encode( $domain );
				}
				if ( ! preg_match( '/^[a-zA-Z0-9\.]*$/', $tld ) ) {
					// use idna class to encode idn tld
					require_once( 'class-idna-convert.php' );
					$idn = new idna_convert();
					$tld = $idn->encode( $tld );
				}
				$flag = '';
				if ( 'de' == $tld )
					$flag = '-T dn ';
				fwrite( $fp, $flag . $domain . '.' . $tld . "\r\n" );
				while( ! feof( $fp ) )
					$string .= fread( $fp, 128 );
				fclose( $fp );

				$string = trim( $string );
			}
		} catch ( Exception $e ) {
			$string = 'whois_query_error' . $e->getMessage();
		} finally {
			// reset error handler function
			restore_error_handler();
		}

		if ( '' == $string || preg_match( '/whois_query_error/', $string ) ) {
			$array_result['status'] = 'error';
			$array_result['text'] = str_replace( 'whois_query_error', '', $string );
		}
		else {
			// if status free start with "-" do negated match
			if ( '-' != substr($status_free, 0, 1) && preg_match( '/' . $status_free . '/i', preg_replace( '/\s\s+|\t/', ' ', $string ) ) )
				$array_result['status'] = 'available';
			else if ( preg_match( '/' . WP24_Domain_Check_Whoisservers::get_pattern_invalid() . '/i', preg_replace( '/\s\s+|\t/', ' ', $string ) ) )
				$array_result['status'] = 'invalid';
			else if ( preg_match( '/' . WP24_Domain_Check_Whoisservers::get_pattern_limit() . '/i', $string ) || 'limit exceeded' == strtolower( $string ) )
				$array_result['status'] = 'limit';
			else if ( '-' == substr( $status_free, 0, 1 ) && ! preg_match( '/' . substr( $status_free, 1 ) . '/i', preg_replace( '/\s\s+|\t/', ' ', $string ) ) )
				$array_result['status'] = 'available';
			else {
				$array_result['status'] = 'registered';
				$array_result['text'] = $string;
			}
		}

		return $array_result;
	}

	/**
	 * Find an entity with the given role in a rdap entity list.
	 *
	 * @param array|null $entities
	 * @param string $role
	 * @return object|null Entity object or null if there is none.
	 */
	private function rdap_entity( $entities, $role ) {
		if ( ! is_array( $entities ) )
			return null;

		foreach ( $entities as $entity ) {
			if ( ! isset( $entity->roles ) || ! is_array( $entity->roles ) )
				continue;
			if ( in_array( $role, $entity->roles ) )
				return $entity;
		}

		return null;
	}

	/**
	 * Read a property from the jCard (vcardArray) of a rdap entity.
	 *
	 * A jCard property is an array of name, parameters, type and value, e.g.
	 * array( 'email', array(), 'text', 'abuse@example.com' ).
	 *
	 * @param object|null $entity
	 * @param string $property_name
	 * @return string Property value, empty string if it is missing.
	 */
	private function rdap_vcard( $entity, $property_name ) {
		if ( ! isset( $entity->vcardArray[1] ) || ! is_array( $entity->vcardArray[1] ) )
			return '';

		foreach ( $entity->vcardArray[1] as $property ) {
			if ( ! isset( $property[0] ) || ! isset( $property[3] ) )
				continue;
			if ( $property_name != $property[0] || ! is_string( $property[3] ) )
				continue;

			// phone numbers are uris like "tel:+1.2345678"
			return trim( preg_replace( '/^tel:/', '', $property[3] ) );
		}

		return '';
	}

	/**
	 * Query a rdap server.
	 *
	 * @param string $domain
	 * @param string $tld
	 * @param string $rdapserver
	 * @return array Whois entry.
	 */
	private function rdap( $domain, $tld, $rdapserver ) {
		$array_result = array();

		$request_url = 'https://' . $rdapserver . '/domain/' . rawurlencode( $domain . '.' . $tld );

		$request_args = array(
			'timeout'    => 15,
			'user-agent' => 'WP24 Domain Check/' . WP24_DOMAIN_CHECK_VERSION . '; ' . home_url(),
		);

		// true if the status code was recovered with a head request and no body is available
		$head_only = false;

		// get response and http status code
		$response = wp_remote_get( $request_url, $request_args );

		if ( is_wp_error( $response ) ) {
			/*
			 * Some registries (Verisign for .com, .net and .cc among them) send the
			 * status line of a 404 and then close the TLS connection without
			 * finishing the response body. cURL treats that as a transfer error, so
			 * wp_remote_get() returns a WP_Error and the status code is lost - a
			 * free domain would be reported as an error. A head request has no body
			 * that could be truncated and still returns the correct status code.
			 */
			$head_response = wp_remote_head( $request_url, $request_args );

			if ( is_wp_error( $head_response ) ) {
				$array_result['status'] = 'error';
				$array_result['text'] = $response->get_error_message();
				return $array_result;
			}

			$response = $head_response;
			$head_only = true;
		}

		$http_status_code = wp_remote_retrieve_response_code( $response );

		if ( 200 != $http_status_code ) {
			// request failed
			if ( 400 == $http_status_code ) {
				// bad request
				$array_result['status'] = 'invalid';
			}
			else if ( 404 == $http_status_code ) {
				// not found
				$array_result['status'] = 'available';
			}
			else if ( 429 == $http_status_code ) {
				// too many requests
				$array_result['status'] = 'limit';
			}
			else {
				$array_result['status'] = 'error';
				$array_result['text'] = 'Error ' . $http_status_code;
			}
		}
		else if ( $head_only ) {
			// a head request carries no body to extract whois data from,
			// but the status code already proves the domain is registered
			$array_result['status'] = 'registered';
		}
		else {
			$json = json_decode( wp_remote_retrieve_body( $response ) );
			if ( is_null( $json ) || ! isset( $json->ldhName ) ) {
				$array_result['status'] = 'error';
				$array_result['text'] = 'Error result null';
			}
			else {
				// extract the whois data
				$string = 'Domain: ' . $json->ldhName . PHP_EOL;

				if ( ! empty( $json->handle ) )
					$string .= 'Registry Domain ID: ' . $json->handle . PHP_EOL;

				// a domain can carry several status values, list them all
				if ( isset( $json->status ) && is_array( $json->status ) )
					foreach ( $json->status as $s )
						$string .= 'Status: ' . $s . PHP_EOL;

				$registrar = self::rdap_entity( isset( $json->entities ) ? $json->entities : null, 'registrar' );
				if ( null !== $registrar ) {
					$registrar_name = self::rdap_vcard( $registrar, 'fn' );
					if ( '' != $registrar_name ) {
						$string .= 'Registrar: ' . $registrar_name;
						if ( ! empty( $registrar->handle ) )
							$string .= ' (IANA ID: ' . $registrar->handle . ')';
						$string .= PHP_EOL;
					}

					// the abuse contact is nested inside the registrar entity
					$abuse = self::rdap_entity( isset( $registrar->entities ) ? $registrar->entities : null, 'abuse' );
					if ( null !== $abuse ) {
						$abuse_email = self::rdap_vcard( $abuse, 'email' );
						if ( '' != $abuse_email )
							$string .= 'Registrar Abuse Contact Email: ' . $abuse_email . PHP_EOL;
						$abuse_phone = self::rdap_vcard( $abuse, 'tel' );
						if ( '' != $abuse_phone )
							$string .= 'Registrar Abuse Contact Phone: ' . $abuse_phone . PHP_EOL;
					}
				}

				if ( isset( $json->nameservers ) )
					foreach ( $json->nameservers as $s )
						if ( isset( $s->ldhName ) )
							$string .= ucfirst( $s->objectClassName ) . ': ' . $s->ldhName . PHP_EOL;

				if ( isset( $json->secureDNS->delegationSigned ) )
					$string .= 'DNSSEC: ' . ( $json->secureDNS->delegationSigned ? 'signedDelegation' : 'unsigned' ) . PHP_EOL;

				if ( isset( $json->events ) )
					foreach ( $json->events as $s )
						if ( isset( $s->eventAction ) && isset( $s->eventDate ) )
							$string .= ucfirst( $s->eventAction ) . ': ' . $s->eventDate . PHP_EOL;

				$array_result['status'] = 'registered';
				$array_result['text'] = $string;
			}
		}

		return $array_result;
	}

	/**
	 * Get IP by host name.
	 * 
	 * @param string $domain 
	 * @param string $tld 
	 * @return array Availability of the domain.
	 */
	private function ip( $domain, $tld ) {
		$array_result = array();

		if ( ! preg_match( '/^[a-zA-Z0-9-]*$/', $domain ) ) {
			// use idna class to encode idn domain
			require_once( 'class-idna-convert.php' );
			$idn = new idna_convert();
			$domain = $idn->encode( $domain );
		}
		if ( ! preg_match( '/^[a-zA-Z0-9\.]*$/', $tld ) ) {
			// use idna class to encode idn tld
			require_once( 'class-idna-convert.php' );
			$idn = new idna_convert();
			$tld = $idn->encode( $tld );
		}

		if ( gethostbyname( $domain . '.' . $tld . '.' ) != $domain . '.' . $tld . '.' || checkdnsrr( $domain . '.' . $tld, 'NS' ) ) {
			// there is a IPv4 address or a name server delegation for the host name
			$array_result['status'] = 'registered';
		}
		else {
			$array_result['status'] = 'available_probably';
			$webwhois = WP24_Domain_Check_Whoisservers::get_webwhois( $tld );
			if ( $webwhois && $this->options['unsupported']['verify'] )
				$array_result['text'] = $webwhois;
		}

		return $array_result;
	}

	/**
	 * Evaluate whois query result.
	 * 
	 * @param string $domain
	 * @param string $tld
	 * @return array Registration status.
	 */
	private function get_whois_result( $domain, $tld ) {
		$json_result = array();
		$json_result['domain'] = $domain;
		$json_result['tld'] = $tld;

		if ( ! preg_match( '/^[^_\.\/\r\n]{1,}$/', $domain ) )
			$json_result['status'] = 'invalid';
		else {
			// override enabled: check database for whois server first
			if ( $this->options['overrideWhoisservers'] ) {
				// get database object
				global $wpdb;

				// check for custom whois server
				$row = $wpdb->get_row( $wpdb->prepare( "SELECT host, status_free FROM {$wpdb->prefix}wp24_whois_servers WHERE tld = %s", $tld ) );
				if ( null !== $row ) {
					if ( false !== strpos( $row->host, 'rdap' ) ) {
						// use rdap (registration data access protocol)
						$rdap_result = self::rdap( $domain, $tld, $row->host );
						$json_result = array_merge( $json_result, $rdap_result );
					}
					else {
						// use whois (port 43)
						$whois_result = self::whois( $domain, $tld, $row->host, $row->status_free );
						$json_result = array_merge( $json_result, $whois_result );
					}
					return $json_result;
				}
			}

			$whoisserver = WP24_Domain_Check_Whoisservers::get_whoisserver( $tld );
			if ( ! $whoisserver ) {
				// get database object
				global $wpdb;

				// check for custom whois server
				$row = $wpdb->get_row( $wpdb->prepare( "SELECT host, status_free FROM {$wpdb->prefix}wp24_whois_servers WHERE tld = %s", $tld ) );
				if ( null !== $row ) {
					$whois_result = self::whois( $domain, $tld, $row->host, $row->status_free );
					$json_result = array_merge( $json_result, $whois_result );
				}
				else if ( $this->options['unsupported']['enabled'] ) {
					// use ip check
					$ip_result = self::ip( $domain, $tld );
					$json_result = array_merge( $json_result, $ip_result );
				}
				else
					$json_result['status'] = 'whoisserver';
			}
			else {
				if ( isset( $whoisserver['func'] ) ) {
					// use special whois function
					$func = $whoisserver['func'] . '_whois';
					$func_result = WP24_Domain_Check_Whoisfunctions::$func( $domain, $tld );
					$json_result = array_merge( $json_result, $func_result );
				}
				else if ( false !== strpos( $whoisserver['host'], 'rdap' ) ) {
					// use rdap (registration data access protocol)
					$rdap_result = self::rdap( $domain, $tld, $whoisserver['host'] );
					$json_result = array_merge( $json_result, $rdap_result );
				}
				else {
					// use whois (port 43)
					$whois_result = self::whois( $domain, $tld, $whoisserver['host'], $whoisserver['free'] );
					$json_result = array_merge( $json_result, $whois_result );
				}
			}
		}
		return $json_result;
	}

	/**
	 * Perform whois query and output result as json.
	 * 
	 * @return void
	 */
	public function whois_query() {
		$post_domain = sanitize_text_field( $_POST['domain'] ?? $_GET['domain'] );
		$post_tld = sanitize_text_field( $_POST['tld'] ?? $_GET['tld'] );

		// verify ajax request
		if ( $this->options['useNonces'] && ! check_ajax_referer( 'domain_check', 'n', false ) ) {
			wp_send_json( array(
				'domain'	=> $post_domain,
				'tld'		=> $post_tld,
				'status'	=> 'unauthorized',
			) );
			wp_die();
		}

		// get database object
		global $wpdb;

		/*
		 * recaptcha
		 */
		if ( 'none' != $this->options['recaptcha']['type'] ) {
			$recaptcha = sanitize_text_field( $_POST['recaptcha'] ?? $_GET['recaptcha'] );
			$recaptcha_error = false;
			if ( ! isset( $recaptcha ) || empty( $recaptcha ) )
				$recaptcha_error = true;
			else if ( in_array( $this->options['recaptcha']['type'], array( 'v2_check', 'v2_badge', 'v3' ) ) ) {
				// Google reCAPTCHA
				$response = wp_remote_get( 'https://www.google.com/recaptcha/api/siteverify?secret=' . rawurlencode( $this->options['recaptcha']['secretKey'] ) . '&response=' . rawurlencode( $recaptcha ) );
				$response_json = json_decode( wp_remote_retrieve_body( $response ), true );

				if ( ! $response_json['success'] )
					$recaptcha_error = true;

				if (
					'v3' == $this->options['recaptcha']['type'] &&
					(
						empty( $response_json['action'] ) ||
						'wp24_domaincheck' != $response_json['action'] ||
						$response_json['score'] < $this->options['recaptcha']['score']
					)
				)
					$recaptcha_error = true;

				// allow timeout-or-duplicate error on check all
				if (
					$this->options['checkAll'] && ! empty( $response_json['error-codes'] ) &&
					in_array( 'timeout-or-duplicate', $response_json['error-codes'] )
				)
					$recaptcha_error = false;
			}
			else {
				// Cloudflare Turnstile
				$response = wp_remote_post( 'https://challenges.cloudflare.com/turnstile/v0/siteverify', array(
					'headers' => array(
						'Content-Type' => 'application/json',
					),
					'body' => json_encode( array(
						'secret' => $this->options['recaptcha']['secretKey'],
						'response' => $recaptcha
					) ),
				) );
				$response_json = json_decode( wp_remote_retrieve_body( $response ), true );

				if ( ! $response_json['success'] )
					$recaptcha_error = true;
			}

			if ( $recaptcha_error ) {
				wp_send_json( array(
					'domain'	=> $post_domain,
					'tld'		=> $post_tld,
					'status'	=> 'recaptcha',
				) );
				wp_die();
			}
		}

		/*
		 * rate limited whois services
		 */
		$whoisserver = WP24_Domain_Check_Whoisservers::get_whoisserver( $post_tld );
		if ( isset( $whoisserver['limit_group'] ) ) {
			// if no whois information should be shown, do a quick check
			if ( ! $this->options['showWhois'] && gethostbyname( $post_domain . '.' . $post_tld . '.' ) != $post_domain . '.' . $post_tld . '.' ) {
				// there is a IPv4 address corresponding to the host name
				$json_result = array();
				$json_result['domain'] = $post_domain;
				$json_result['tld'] = $post_tld;
				$json_result['status'] = 'registered';
				
				wp_send_json( $json_result );
				wp_die();
			}

			if ( ! isset( $this->options['query_limits'] ) ) {
				// if query limits option is missing add it
				$this->options['query_limits'] = array(
					'centralnic' => 60,
				);
			}

			// set default query limit to 60 queries per hour
			if ( ! isset( $this->options['query_limits'][ $whoisserver['limit_group'] ] ) )
				$this->options['query_limits'][ $whoisserver['limit_group'] ] = 60;

			// delete expired entries and get query count
			$wpdb->query( "DELETE FROM {$wpdb->prefix}wp24_whois_queries WHERE query_time < (CURRENT_TIMESTAMP - INTERVAL 60 MINUTE)" );
			$query_count = $wpdb->get_var( "SELECT COALESCE(SUM(query_count), 0) FROM {$wpdb->prefix}wp24_whois_queries" );

			if ( $query_count >= $this->options['query_limits'][ $whoisserver['limit_group'] ] ) {
				// query limit reached
				$json_result = array();
				$json_result['domain'] = $post_domain;
				$json_result['tld'] = $post_tld;
				$json_result['status'] = 'limit';

				wp_send_json( $json_result );
				wp_die();
			}
		}

		$json_data = WP24_Domain_Check_Domaincheck::get_whois_result( $post_domain, $post_tld );

		if ( isset( $whoisserver['limit_group'] ) ) {
			if ( 'limit' == $json_data['status'] ) {
				// query limit exceeded, increment query count to maximum
				$wpdb->insert( $wpdb->prefix . 'wp24_whois_queries', array(
					'limit_group' => $whoisserver['limit_group'],
					'query_count' => $this->options['query_limits'][ $whoisserver['limit_group'] ] - $query_count
				) );
			}
			else {
				// increment query count by one
				$wpdb->insert( $wpdb->prefix . 'wp24_whois_queries', array( 'limit_group' => $whoisserver['limit_group'] ) );
			}
		}

		if ( in_array( $json_data['status'], array( 'available', 'available_probably' ) ) ) {
			if ( $this->options['woocommerce']['enabled'] ) {
				$row = $wpdb->get_row( $wpdb->prepare( "SELECT product_id_purchase FROM {$wpdb->prefix}wp24_tld_woocommerce WHERE tld = %s", $json_data['tld'] ) );
				$product_id = empty( $row->product_id_purchase ) ? $this->options['woocommerce']['productidPurchase'] : $row->product_id_purchase;
				if ( 0 != $product_id ) {
					$product = wc_get_product( $product_id );
					$json_data['price'] = $product->get_price_html();
					if ( $this->options['woocommerce']['addToCartBehaviour'] == 0 ) {
						$json_data['link'] = wc_get_cart_url() . '?add-to-cart=' . $product_id . '&domain=' . $json_data['domain'] . '.' . $json_data['tld'];
						if ( $product->is_type( 'grouped' ) ) {
							$children = $product->get_children();
							foreach ( $children as $child )
								$json_data['link'] .= '&quantity[' . $child . ']=1';
						}
					}
					else
						$json_data['link'] = $product_id;
				}
			}
			else if ( $this->options['priceEnabled'] || $this->options['linkEnabled'] ) {
				$row = $wpdb->get_row( $wpdb->prepare( "SELECT price, link FROM {$wpdb->prefix}wp24_tld_prices_links WHERE tld = %s", $json_data['tld'] ) );
				if ( $this->options['priceEnabled'] )
					$json_data['price'] = empty( $row->price ) ? $this->options['priceDefault'] : $row->price;
				if ( $this->options['linkEnabled'] )
					$json_data['link'] = empty( $row->link ) ? $this->options['linkDefault'] : $row->link;
			}
		}
		else if ( in_array( $json_data['status'], array( 'registered' ) ) ) {
			if ( $this->options['woocommerce']['enabled'] ) {
				if ( $this->options['woocommerce']['transferEnabled'] ) {
					$row = $wpdb->get_row( $wpdb->prepare( "SELECT product_id_transfer FROM {$wpdb->prefix}wp24_tld_woocommerce WHERE tld = %s", $json_data['tld'] ) );
					$product_id = empty( $row->product_id_transfer ) ? $this->options['woocommerce']['productidTransfer'] : $row->product_id_transfer;
					if ( 0 != $product_id ) {
						$product = wc_get_product( $product_id );
						$json_data['price'] = $product->get_price_html();
						if ( $this->options['woocommerce']['addToCartBehaviour'] == 0 ) {
							$json_data['link'] = wc_get_cart_url() . '?add-to-cart=' . $product_id . '&domain=' . $json_data['domain'] . '.' . $json_data['tld'] . '&transfer';
							if ( $product->is_type( 'grouped' ) ) {
								$children = $product->get_children();
								foreach ( $children as $child )
									$json_data['link'] .= '&quantity[' . $child . ']=1';
							}
						}
						else
							$json_data['link'] = $product_id;
					}
				}
			}
			else if ( $this->options['priceTransferEnabled'] || $this->options['linkTransferEnabled'] ) {
				$row = $wpdb->get_row( $wpdb->prepare( "SELECT price_transfer, link_transfer FROM {$wpdb->prefix}wp24_tld_prices_links WHERE tld = %s", $json_data['tld'] ) );
				if ( $this->options['priceTransferEnabled'] )
					$json_data['price'] = empty( $row->price_transfer ) ? $this->options['priceTransferDefault'] : $row->price_transfer;
				if (  $this->options['linkTransferEnabled'] )
					$json_data['link'] = empty( $row->link_transfer ) ? $this->options['linkTransferDefault'] : $row->link_transfer;
			}
		}

		if ( $this->options['hooksEnabled'] )
			$json_data = apply_filters( 'wp24_domaincheck_whois_result', $json_data );

		if ( $this->options['removeWhoisComments'] && isset( $json_data['text'] ) )
			$json_data['text'] = preg_replace( '/%.*\n*/', '', $json_data['text'] );

		if ( version_compare( PHP_VERSION, '7.2.0', '<' ) ) {
			// JSON_INVALID_UTF8_IGNORE needs PHP >= 7.2
			if ( isset( $json_data['text'] ) )
				$json_data['text'] = iconv( 'UTF-8', 'UTF-8//IGNORE', $json_data['text'] );
			wp_send_json( $json_data );
		}
		else
			wp_send_json( $json_data, null, JSON_INVALID_UTF8_IGNORE );
		
		wp_die();
	}

}
