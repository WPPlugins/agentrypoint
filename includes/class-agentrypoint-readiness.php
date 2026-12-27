<?php
/**
 * The readiness check: what this store's own settings and pages give an AI shopping agent.
 *
 * Every request made here goes to this site's own address. Nothing is sent to any outside service.
 * What was found is stored as facts; the sentences are written when they are shown.
 *
 * @package AgentryPoint
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs the readiness check and words its findings.
 */
class AgentryPoint_Readiness {

	const OPTION = 'agentrypoint_readiness';

	/** Seconds one request to this site may take. */
	const TIMEOUT = 10;

	/**
	 * The last check's facts, or null when the store has not been checked.
	 *
	 * @return array|null
	 */
	public static function get() {
		$facts = get_option( self::OPTION );
		return ( is_array( $facts ) && isset( $facts['time'], $facts['robots'] ) ) ? $facts : null;
	}

	// ---------------------------------------------------------------------------------------
	// Fetching from this site.
	// ---------------------------------------------------------------------------------------

	/**
	 * The scheme, host and port this site is served at.
	 *
	 * @return array scheme, host, origin.
	 */
	private static function origin() {
		$parts  = wp_parse_url( home_url( '/' ) );
		$scheme = isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : 'http';
		$host   = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
		$port   = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
		return array(
			'scheme' => $scheme,
			'host'   => $host,
			'origin' => $scheme . '://' . $host . $port,
		);
	}

	/**
	 * The path of one of this site's addresses, with its query string: what a robots.txt rule is matched against.
	 *
	 * @param string $url An address.
	 * @return string|null Null when the address is not on this site's host.
	 */
	private static function path_of( $url ) {
		$origin = self::origin();
		$parts  = wp_parse_url( (string) $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || strtolower( $parts['host'] ) !== $origin['host'] ) {
			return null;
		}
		$path = isset( $parts['path'] ) && '' !== $parts['path'] ? $parts['path'] : '/';
		if ( isset( $parts['query'] ) && '' !== $parts['query'] ) {
			$path .= '?' . $parts['query'];
		}
		return $path;
	}

	/**
	 * Fetch one address of this site, as a visitor who is not signed in. A redirect is followed only
	 * while it stays on this site's own host.
	 *
	 * @param string $url   The address.
	 * @param int    $limit The most bytes to read.
	 * @return array state (answered, unreachable, redirected), status, body, type, cut.
	 */
	private static function fetch( $url, $limit ) {
		$origin = self::origin();
		$failed = array(
			'state'  => 'unreachable',
			'status' => 0,
			'body'   => '',
			'type'   => '',
			'cut'    => false,
		);
		for ( $hop = 0; $hop < 4; $hop++ ) {
			$response = wp_remote_get(
				$url,
				array(
					'timeout'             => self::TIMEOUT,
					'redirection'         => 0,
					'limit_response_size' => $limit,
					'cookies'             => array(),
					// The site's own certificate may be one only this server trusts, as WordPress allows for its own requests to itself.
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- A WordPress core filter.
					'sslverify'           => apply_filters( 'https_local_ssl_verify', false ),
				)
			);
			if ( is_wp_error( $response ) ) {
				return $failed;
			}
			$status = (int) wp_remote_retrieve_response_code( $response );
			if ( in_array( $status, array( 301, 302, 303, 307, 308 ), true ) ) {
				$location = wp_remote_retrieve_header( $response, 'location' );
				if ( is_array( $location ) ) {
					$location = reset( $location );
				}
				$next  = WP_Http::make_absolute_url( (string) $location, $url );
				$parts = wp_parse_url( $next );
				if ( '' === (string) $location || ! is_array( $parts ) || empty( $parts['host'] ) || strtolower( $parts['host'] ) !== $origin['host'] ) {
					$failed['state']  = 'redirected';
					$failed['status'] = $status;
					return $failed;
				}
				$url = $next;
				continue;
			}
			$body = (string) wp_remote_retrieve_body( $response );
			$type = wp_remote_retrieve_header( $response, 'content-type' );
			return array(
				'state'  => 'answered',
				'status' => $status,
				'body'   => $body,
				'type'   => is_array( $type ) ? (string) reset( $type ) : (string) $type,
				'cut'    => strlen( $body ) >= $limit,
			);
		}
		// Redirect after redirect on this same host: the page was never reached.
		return $failed;
	}

	// ---------------------------------------------------------------------------------------
	// Running the check.
	// ---------------------------------------------------------------------------------------

	/**
	 * The pages an agent would open, by what each is.
	 *
	 * @param bool $woo Whether WooCommerce is active.
	 * @return array paths (home, product, basket, checkout: a path or null), product_url, product_name.
	 */
	public static function pages( $woo ) {
		$pages = array(
			'paths'        => array(
				'home'     => self::path_of( home_url( '/' ) ),
				'product'  => null,
				'basket'   => null,
				'checkout' => null,
			),
			'product_url'  => null,
			'product_name' => null,
		);
		if ( null === $pages['paths']['home'] ) {
			$pages['paths']['home'] = '/';
		}
		if ( ! $woo ) {
			return $pages;
		}
		$newest = get_posts(
			array(
				'post_type'        => 'product',
				'post_status'      => 'publish',
				'numberposts'      => 1,
				'orderby'          => 'date',
				'order'            => 'DESC',
				'fields'           => 'ids',
				'has_password'     => false,
				'suppress_filters' => false,
			)
		);
		if ( ! empty( $newest ) ) {
			$link = get_permalink( (int) $newest[0] );
			if ( is_string( $link ) && null !== self::path_of( $link ) ) {
				$pages['paths']['product'] = self::path_of( $link );
				$pages['product_url']      = $link;
				$pages['product_name']     = wp_strip_all_tags( get_the_title( (int) $newest[0] ) );
			}
		}
		if ( function_exists( 'wc_get_page_id' ) && function_exists( 'wc_get_cart_url' ) && wc_get_page_id( 'cart' ) > 0 ) {
			$pages['paths']['basket'] = self::path_of( wc_get_cart_url() );
		}
		if ( function_exists( 'wc_get_page_id' ) && function_exists( 'wc_get_checkout_url' ) && wc_get_page_id( 'checkout' ) > 0 ) {
			$pages['paths']['checkout'] = self::path_of( wc_get_checkout_url() );
		}
		return $pages;
	}

	/**
	 * Run the check on this server, store what was found, and return it.
	 *
	 * @return array The facts.
	 */
	public static function run() {
		$origin = self::origin();
		$woo    = class_exists( 'WooCommerce' );
		$pages  = self::pages( $woo );

		// robots.txt, from the first page of the host: that is where a crawler looks for it.
		$robots_fetch = self::fetch( $origin['origin'] . '/robots.txt', AgentryPoint_Json_Ld::PAGE_MAX_BYTES );
		$robots       = array(
			'state'    => 'unreachable',
			'status'   => $robots_fetch['status'],
			'verdicts' => array(),
			'sitemaps' => 0,
		);
		$robots_text  = null;
		if ( 'redirected' === $robots_fetch['state'] ) {
			$robots['state'] = 'redirected';
		} elseif ( 'answered' === $robots_fetch['state'] ) {
			if ( $robots_fetch['status'] >= 200 && $robots_fetch['status'] < 300 ) {
				$robots['state'] = 'read';
				$robots_text     = $robots_fetch['body'];
			} elseif ( $robots_fetch['status'] >= 400 && $robots_fetch['status'] < 500 ) {
				// No file: a crawler that follows the standard then has no rule to keep to.
				$robots['state'] = 'none';
				$robots_text     = '';
			} else {
				$robots['state'] = 'error';
			}
		}
		if ( null !== $robots_text ) {
			$groups             = AgentryPoint_Robots::parse( $robots_text );
			$robots['sitemaps'] = count( AgentryPoint_Robots::sitemaps( $robots_text ) );
			foreach ( AgentryPoint_Robots::agents() as $agent ) {
				foreach ( $pages['paths'] as $page => $path ) {
					if ( null !== $path ) {
						$robots['verdicts'][ $agent['id'] ][ $page ] = AgentryPoint_Robots::verdict( $groups, $agent['token'], $path );
					}
				}
			}
		}

		// A sitemap: named in robots.txt, or the one WordPress publishes.
		$sitemap = array(
			'named' => $robots['sitemaps'] > 0,
			'core'  => 'not_looked',
		);
		if ( ! $sitemap['named'] ) {
			$sitemap_fetch   = self::fetch( home_url( '/wp-sitemap.xml' ), 65536 );
			$sitemap['core'] = 'missing';
			if ( 'answered' !== $sitemap_fetch['state'] ) {
				$sitemap['core'] = 'unknown';
			} elseif ( 200 === $sitemap_fetch['status'] && 1 === preg_match( '/<(sitemapindex|urlset)[\s>]/i', $sitemap_fetch['body'] ) ) {
				$sitemap['core'] = 'found';
			}
		}

		$coming_soon = $woo ? ( 'yes' === get_option( 'woocommerce_coming_soon', 'no' ) ) : null;

		// Product data on the newest published product's page.
		$product = array(
			'state'  => 'no_woocommerce',
			'status' => 0,
			'name'   => $pages['product_name'],
			'page'   => null,
		);
		if ( $woo ) {
			if ( null === $pages['product_url'] ) {
				$product['state'] = 'no_product';
			} elseif ( $coming_soon ) {
				$product['state'] = 'coming_soon';
			} else {
				$product_fetch     = self::fetch( $pages['product_url'], AgentryPoint_Json_Ld::PAGE_MAX_BYTES );
				$product['status'] = $product_fetch['status'];
				if ( 'answered' !== $product_fetch['state'] ) {
					$product['state'] = 'unreachable';
				} elseif ( 200 !== $product_fetch['status'] ) {
					$product['state'] = 'error';
				} else {
					$product['state'] = 'read';
					$page             = AgentryPoint_Json_Ld::read_page( $product_fetch['body'], $product_fetch['cut'] );
					// The blocks' states are kept as a count: the page itself is not stored.
					$page['blocks'] = count( $page['block_states'] );
					unset( $page['block_states'] );
					$product['page'] = $page;
				}
			}
		}

		// WooCommerce's Store API: whether it answers with JSON. For information only.
		$store_api = array(
			'state'  => 'no_woocommerce',
			'status' => 0,
		);
		if ( $woo ) {
			$api_fetch           = self::fetch( add_query_arg( 'per_page', '1', rest_url( 'wc/store/v1/products' ) ), 262144 );
			$store_api['status'] = $api_fetch['status'];
			if ( 'answered' !== $api_fetch['state'] ) {
				$store_api['state'] = 'unreachable';
			} else {
				$decoded            = json_decode( $api_fetch['body'], true );
				$store_api['state'] = ( 200 === $api_fetch['status'] && is_array( $decoded ) && ! $api_fetch['cut'] ) ? 'json' : 'not_json';
			}
		}

		$facts = array(
			'version'        => AGENTRYPOINT_VERSION,
			'time'           => time(),
			'woocommerce'    => $woo,
			'paths'          => $pages['paths'],
			'robots'         => $robots,
			'sitemap'        => $sitemap,
			'product'        => $product,
			'store_api'      => $store_api,
			'discouraged'    => '0' === (string) get_option( 'blog_public' ),
			'coming_soon'    => $coming_soon,
			'guest_checkout' => $woo ? ( 'yes' === get_option( 'woocommerce_enable_guest_checkout', 'yes' ) ) : null,
			'https'          => 'https' === $origin['scheme'],
		);
		update_option( self::OPTION, $facts, false );
		return $facts;
	}

	// ---------------------------------------------------------------------------------------
	// The facts in words.
	// ---------------------------------------------------------------------------------------

	/**
	 * The plain label of each agent, by its id.
	 *
	 * @return string[]
	 */
	public static function agent_labels() {
		return array(
			'chatgpt-user'     => __( 'ChatGPT, acting for a person', 'agentrypoint' ),
			'claude-user'      => __( 'Claude, acting for a person', 'agentrypoint' ),
			'perplexity-user'  => __( 'Perplexity, acting for a person', 'agentrypoint' ),
			'oai-searchbot'    => __( 'ChatGPT search', 'agentrypoint' ),
			'claude-searchbot' => __( 'Claude search', 'agentrypoint' ),
			'perplexitybot'    => __( 'Perplexity search', 'agentrypoint' ),
			'gptbot'           => __( 'OpenAI model training', 'agentrypoint' ),
			'claudebot'        => __( 'Anthropic model training', 'agentrypoint' ),
			'google-extended'  => __( 'Google Gemini training', 'agentrypoint' ),
		);
	}

	/**
	 * The name of each page that is looked at, as a sentence uses it.
	 *
	 * @return string[]
	 */
	public static function page_names() {
		return array(
			'home'     => __( 'the home page', 'agentrypoint' ),
			'product'  => __( 'a product page', 'agentrypoint' ),
			'basket'   => __( 'the basket', 'agentrypoint' ),
			'checkout' => __( 'the checkout', 'agentrypoint' ),
		);
	}

	/**
	 * The word for each status, shown beside its icon.
	 *
	 * @return string[]
	 */
	public static function status_words() {
		return array(
			'pass'      => __( 'Passed', 'agentrypoint' ),
			'attention' => __( 'Needs attention', 'agentrypoint' ),
			'problem'   => __( 'Problem', 'agentrypoint' ),
			'info'      => __( 'For information', 'agentrypoint' ),
		);
	}

	/**
	 * "A", "A and B", "A, B and C", as the site's language writes a list.
	 *
	 * @param string[] $items The things listed.
	 * @return string
	 */
	public static function listed( $items ) {
		$items = array_values( $items );
		if ( count( $items ) <= 1 ) {
			return isset( $items[0] ) ? $items[0] : '';
		}
		return wp_sprintf( '%l', $items );
	}

	/**
	 * One finding.
	 *
	 * @param string $code   What it is about.
	 * @param string $status One of pass, attention, problem, info.
	 * @param string $title  What was looked for.
	 * @param string $why    Why an agent cares, in a sentence.
	 * @param string $found  What was found.
	 * @param string $change What to change, or an empty string when there is nothing to.
	 * @return array
	 */
	private static function finding( $code, $status, $title, $why, $found, $change = '' ) {
		return array(
			'code'   => $code,
			'status' => $status,
			'title'  => $title,
			'why'    => $why,
			'found'  => $found,
			'change' => $change,
		);
	}

	/**
	 * What robots.txt says to the agents of one kind.
	 *
	 * @param array  $facts The facts.
	 * @param string $role  One of shopper, search, training.
	 * @return array A finding.
	 */
	private static function agents_finding( $facts, $role ) {
		$titles = array(
			'shopper'  => __( 'Agents acting for a shopper', 'agentrypoint' ),
			'search'   => __( 'Assistants’ search crawlers', 'agentrypoint' ),
			'training' => __( 'Model training crawlers', 'agentrypoint' ),
		);
		$whys   = array(
			'shopper'  => __( 'When a person asks an assistant to look at a product, the assistant fetches the page under one of these names.', 'agentrypoint' ),
			'search'   => __( 'An assistant recommends what its search index holds. A store the crawler is kept out of is harder to find.', 'agentrypoint' ),
			'training' => __( 'These names decide whether a store’s pages are used to train models. Keeping them out is a choice about that use, and no agent is stopped from shopping by it.', 'agentrypoint' ),
		);
		$code   = $role . '_agents';
		$title  = $titles[ $role ];
		$why    = $whys[ $role ];
		$robots = $facts['robots'];
		$where  = __( 'WordPress writes robots.txt itself unless a file in the site’s root folder or an SEO plugin does, so make the change where yours is written.', 'agentrypoint' );

		if ( 'unreachable' === $robots['state'] ) {
			return self::finding( $code, 'info', $title, $why, __( 'This server could not fetch the store’s own /robots.txt, so its rules are not known.', 'agentrypoint' ) );
		}
		if ( 'redirected' === $robots['state'] ) {
			return self::finding( $code, 'info', $title, $why, __( 'The address /robots.txt redirects to another host, which was not followed, so its rules are not known.', 'agentrypoint' ) );
		}
		if ( 'error' === $robots['state'] ) {
			return self::finding(
				$code,
				'training' === $role ? 'info' : 'attention',
				$title,
				$why,
				sprintf(
					/* translators: %d: an HTTP status code, such as 503. */
					__( 'The address /robots.txt answered with an error (HTTP %d). A crawler that follows the standard then stays out of the whole site until the file answers again.', 'agentrypoint' ),
					(int) $robots['status']
				),
				'training' === $role ? '' : __( 'Find what answers /robots.txt with an error: a file in the site’s root folder, an SEO plugin or a rule of the server.', 'agentrypoint' )
			);
		}

		$tokens = array();
		foreach ( AgentryPoint_Robots::agents() as $agent ) {
			if ( $agent['role'] === $role ) {
				$tokens[ $agent['id'] ] = $agent['token'];
			}
		}
		$names = self::page_names();
		$pages = array();
		foreach ( $facts['paths'] as $page => $path ) {
			if ( null !== $path ) {
				$pages[] = $page;
			}
		}
		$page_list = array();
		foreach ( $pages as $page ) {
			$page_list[] = $names[ $page ];
		}

		if ( 'none' === $robots['state'] ) {
			return self::finding(
				$code,
				'training' === $role ? 'info' : 'pass',
				$title,
				$why,
				sprintf(
					/* translators: 1: an HTTP status code, such as 404. 2: a list of agent names. */
					__( 'The store has no robots.txt (the address answered HTTP %1$d), so nothing asks %2$s to stay out.', 'agentrypoint' ),
					(int) $robots['status'],
					self::listed( $tokens )
				)
			);
		}

		// Which pages each agent is asked to stay out of, and which agents the file has no rule for.
		$out      = array();
		$no_rule  = array();
		$let_in   = array();
		$core_out = false;
		foreach ( $tokens as $id => $token ) {
			$verdicts = isset( $robots['verdicts'][ $id ] ) ? $robots['verdicts'][ $id ] : array();
			$kept     = array();
			foreach ( $pages as $page ) {
				if ( isset( $verdicts[ $page ] ) && 'disallowed' === $verdicts[ $page ] ) {
					$kept[] = $page;
				}
			}
			if ( count( $kept ) > 0 ) {
				$out[ implode( ',', $kept ) ][] = $token;
				if ( in_array( 'home', $kept, true ) || in_array( 'product', $kept, true ) ) {
					$core_out = true;
				}
			} elseif ( isset( $verdicts['home'] ) && 'no_rule' === $verdicts['home'] ) {
				$no_rule[] = $token;
			} else {
				$let_in[] = $token;
			}
		}

		$sentences = array();
		if ( count( $let_in ) > 0 ) {
			$sentences[] = sprintf(
				/* translators: 1: a list of agent names. 2: a list of pages, such as "the home page, a product page, the basket and the checkout". */
				__( 'robots.txt lets %1$s open %2$s.', 'agentrypoint' ),
				self::listed( $let_in ),
				self::listed( $page_list )
			);
		}
		if ( count( $no_rule ) > 0 ) {
			$sentences[] = sprintf(
				/* translators: %s: a list of agent names. */
				__( 'robots.txt has no rule for %s, so nothing asks them to stay out.', 'agentrypoint' ),
				self::listed( $no_rule )
			);
		}
		$out_tokens = array();
		foreach ( $out as $kept => $agents ) {
			$kept_names = array();
			foreach ( explode( ',', $kept ) as $page ) {
				$kept_names[] = $names[ $page ];
			}
			$sentences[] = sprintf(
				/* translators: 1: a list of agent names. 2: a list of pages, such as "the basket and the checkout". */
				__( 'robots.txt asks %1$s to stay out of %2$s.', 'agentrypoint' ),
				self::listed( $agents ),
				self::listed( $kept_names )
			);
			$out_tokens = array_merge( $out_tokens, $agents );
		}

		if ( 'training' === $role ) {
			$sentences[] = count( $out ) > 0
				? __( 'That is a choice about model training; it does not stop an agent shopping.', 'agentrypoint' )
				: __( 'Whether to let them is a choice about model training; it does not change whether an agent can shop.', 'agentrypoint' );
			return self::finding( $code, 'info', $title, $why, implode( ' ', $sentences ) );
		}
		if ( 0 === count( $out ) ) {
			return self::finding( $code, 'pass', $title, $why, implode( ' ', $sentences ) );
		}
		if ( 'shopper' === $role ) {
			return self::finding(
				$code,
				$core_out ? 'problem' : 'attention',
				$title,
				$why,
				implode( ' ', $sentences ),
				sprintf(
					/* translators: %s: a list of agent names. */
					__( 'In robots.txt, add a group that names %s with “Allow: /”. These fetch a page because a person asked for it, and one that keeps to robots.txt tells that person it could not open the page.', 'agentrypoint' ),
					self::listed( $out_tokens )
				) . ' ' . $where
			);
		}
		if ( ! $core_out ) {
			// A search crawler has no need of the basket or the checkout.
			$sentences[] = __( 'A search crawler has no need of those pages.', 'agentrypoint' );
			return self::finding( $code, 'pass', $title, $why, implode( ' ', $sentences ) );
		}
		return self::finding(
			$code,
			'attention',
			$title,
			$why,
			implode( ' ', $sentences ),
			sprintf(
				/* translators: %s: a list of agent names. */
				__( 'In robots.txt, add a group that names %s with “Allow: /”, followed by your rules for private pages such as the basket and the account.', 'agentrypoint' ),
				self::listed( $out_tokens )
			) . ' ' . $where
		);
	}

	/**
	 * What the newest product's page gives as data.
	 *
	 * @param array $facts The facts.
	 * @return array A finding.
	 */
	private static function product_finding( $facts ) {
		$code    = 'product_data';
		$title   = __( 'Product data on a product page', 'agentrypoint' );
		$why     = __( 'A price, a currency and a stock state written as data (JSON-LD) can be read exactly. Without it an agent reads them off the page as a person would, and can read them wrong.', 'agentrypoint' );
		$product = $facts['product'];
		$name    = null === $product['name'] || '' === $product['name'] ? __( 'the newest product', 'agentrypoint' ) : sprintf(
			/* translators: %s: a product's name. */
			__( '“%s”', 'agentrypoint' ),
			$product['name']
		);

		switch ( $product['state'] ) {
			case 'no_woocommerce':
				return self::finding( $code, 'info', $title, $why, __( 'Skipped: WooCommerce is not active, so there is no product page to read.', 'agentrypoint' ) );
			case 'no_product':
				return self::finding( $code, 'info', $title, $why, __( 'Skipped: the store has no published product yet.', 'agentrypoint' ) );
			case 'coming_soon':
				return self::finding( $code, 'info', $title, $why, __( 'Not read: the store is in coming-soon mode, so a request for a product page gets the coming-soon page.', 'agentrypoint' ) );
			case 'unreachable':
				return self::finding(
					$code,
					'info',
					$title,
					$why,
					sprintf(
						/* translators: %s: a product's name in quotation marks. */
						__( 'This server could not fetch the page of %s, so its data was not read.', 'agentrypoint' ),
						$name
					)
				);
			case 'error':
				return self::finding(
					$code,
					'attention',
					$title,
					$why,
					sprintf(
						/* translators: 1: a product's name in quotation marks. 2: an HTTP status code, such as 500. */
						__( 'The page of %1$s answered this server with HTTP %2$d, so its data was not read.', 'agentrypoint' ),
						$name,
						(int) $product['status']
					),
					__( 'Open the product page in a private browser window to see what a visitor who is not signed in gets.', 'agentrypoint' )
				);
		}

		$page = $product['page'];
		if ( 'unknown' === $page['verdict'] ) {
			return self::finding(
				$code,
				'info',
				$title,
				$why,
				sprintf(
					/* translators: %s: a product's name in quotation marks. */
					__( 'The page of %s is longer than the 512 KB that is read, or stops part-way through, and no product data is in the part that was read.', 'agentrypoint' ),
					$name
				)
			);
		}
		if ( 'missing' === $page['verdict'] ) {
			$found = 0 === $page['blocks']
				? sprintf(
					/* translators: %s: a product's name in quotation marks. */
					__( 'The page of %s has no JSON-LD, so it gives no product, price or stock state as data.', 'agentrypoint' ),
					$name
				)
				: sprintf(
					/* translators: %s: a product's name in quotation marks. */
					__( 'The page of %s describes no product in JSON-LD.', 'agentrypoint' ),
					$name
				);
			if ( count( $page['broken_blocks'] ) > 0 ) {
				$found .= ' ' . sprintf(
					/* translators: %s: one or more numbers, such as "1" or "1 and 3". */
					__( 'Block %s of its JSON-LD is not valid JSON, so nothing reads it. If the product is described there, that is why none is found.', 'agentrypoint' ),
					self::listed( array_map( 'strval', $page['broken_blocks'] ) )
				);
			}
			if ( $page['microdata'] ) {
				$found .= ' ' . __( 'The page does describe a product in microdata, in the markup itself. This check reads JSON-LD only.', 'agentrypoint' );
			}
			return self::finding(
				$code,
				'problem',
				$title,
				$why,
				$found,
				__( 'Add a schema.org Product to each product page as JSON-LD, with its name and an offer holding the price, the currency and the availability. WooCommerce writes this itself, so look first for a theme or a plugin that removes it.', 'agentrypoint' )
			);
		}
		if ( 'partial' === $page['verdict'] ) {
			$lacks = array();
			if ( 'found' !== $page['price']['state'] ) {
				$lacks[] = __( 'a price with its currency', 'agentrypoint' );
			}
			if ( 'found' !== $page['stock']['state'] ) {
				$lacks[] = __( 'a stock state', 'agentrypoint' );
			}
			return self::finding(
				$code,
				'problem',
				$title,
				$why,
				sprintf(
					/* translators: 1: a product's name in quotation marks. 2: what is missing, such as "a price with its currency and a stock state". */
					__( 'The page of %1$s describes its product in JSON-LD, without %2$s.', 'agentrypoint' ),
					$name,
					self::listed( $lacks )
				),
				sprintf(
					/* translators: %s: what is missing, such as "a price with its currency and a stock state". */
					__( 'Add %s to the product’s “offers” in its JSON-LD, on every product page. WooCommerce writes the offer only for a product that has a price, so check the price in the product’s edit screen first.', 'agentrypoint' ),
					self::listed( $lacks )
				)
			);
		}

		// The product, its price and its stock state are all given. The rest is worth having.
		$lacks = array();
		if ( null === $page['name'] ) {
			$lacks[] = __( 'a name', 'agentrypoint' );
		}
		if ( ! $page['image'] ) {
			$lacks[] = __( 'a picture', 'agentrypoint' );
		}
		if ( null === $page['identifier'] ) {
			$lacks[] = __( 'an identifier (SKU, GTIN or MPN)', 'agentrypoint' );
		}
		if ( ! $page['description'] ) {
			$lacks[] = __( 'a description', 'agentrypoint' );
		}
		$found = sprintf(
			/* translators: %s: a product's name in quotation marks. */
			__( 'The page of %s gives its product, a price with its currency and a stock state as data.', 'agentrypoint' ),
			$name
		);
		if ( 0 === count( $lacks ) ) {
			return self::finding( $code, 'pass', $title, $why, $found . ' ' . __( 'It also gives a picture, an identifier and a description.', 'agentrypoint' ) );
		}
		return self::finding(
			$code,
			'attention',
			$title,
			$why,
			$found . ' ' . sprintf(
				/* translators: %s: what is missing, such as "a picture and a description". */
				__( 'It does not give %s.', 'agentrypoint' ),
				self::listed( $lacks )
			),
			sprintf(
				/* translators: %s: what is missing, such as "a picture and a description". */
				__( 'Give the product %s in its edit screen, under Products: WooCommerce writes each into the page’s data when the product has it.', 'agentrypoint' ),
				self::listed( $lacks )
			)
		);
	}

	/**
	 * The parts of the product data, one line each, for the list under the finding.
	 *
	 * @param array $facts The facts.
	 * @return array[] Each: state (found, missing, unknown, none), title, value (string or null), sentence. Empty when no page was read.
	 */
	public static function product_parts( $facts ) {
		$product = $facts['product'];
		if ( 'read' !== $product['state'] || ! is_array( $product['page'] ) ) {
			return array();
		}
		$page  = $product['page'];
		$parts = array();
		$given = function ( $part ) {
			if ( null === $part['given_by'] ) {
				return '';
			}
			$by = '' === $part['given_by'] ? __( 'a product with no name', 'agentrypoint' ) : sprintf(
				/* translators: %s: a product's name. */
				__( '“%s”', 'agentrypoint' ),
				$part['given_by']
			);
			/* translators: %s: a product's name in quotation marks, or "a product with no name". */
			return ' ' . sprintf( __( 'Given by %s.', 'agentrypoint' ), $by );
		};

		// A product.
		if ( 'found' === $page['product'] ) {
			$sentence = 1 === (int) $page['products']
				? __( 'The page describes one product in JSON-LD.', 'agentrypoint' )
				: sprintf(
					/* translators: %d: how many products, 2 or more. */
					__( 'The page describes %d products in JSON-LD. A product group and each of its variants count, and so do products the page lists beside its own.', 'agentrypoint' ),
					(int) $page['products']
				);
			if ( null === $page['name'] ) {
				$sentence .= ' ' . __( 'It gives the product no name, so an agent cannot match it to what the person asked for.', 'agentrypoint' );
			}
			$parts[] = array(
				'state'    => null === $page['name'] ? 'missing' : 'found',
				'title'    => __( 'A product, with its name', 'agentrypoint' ),
				'value'    => null === $page['name'] ? __( 'A product with no name', 'agentrypoint' ) : $page['name'],
				'sentence' => $sentence,
			);
		} else {
			$parts[] = array(
				'state'    => $page['product'],
				'title'    => __( 'A product, with its name', 'agentrypoint' ),
				'value'    => null,
				'sentence' => 'unknown' === $page['product']
					? __( 'None is described in the part of the page that was read.', 'agentrypoint' )
					: __( 'No JSON-LD block on the page describes a product.', 'agentrypoint' ),
			);
		}

		// A price with its currency.
		$price = $page['price'];
		if ( 'found' === $price['state'] ) {
			$sentence = __( 'An amount and the three letters of its currency, which can be read exactly.', 'agentrypoint' ) . $given( $price );
		} elseif ( 'missing' === $price['state'] ) {
			$sentence = null !== $price['value']
				? __( 'An amount is given without the three letters of its currency, so what it costs cannot be read exactly.', 'agentrypoint' )
				: __( 'No offer on the page gives an amount together with a currency.', 'agentrypoint' );
		} else {
			$sentence = __( 'With no product described, there is no price to read as data.', 'agentrypoint' );
		}
		$parts[] = array(
			'state'    => $price['state'],
			'title'    => __( 'A price with its currency', 'agentrypoint' ),
			'value'    => $price['value'],
			'sentence' => $sentence,
		);

		// A stock state.
		$stock = $page['stock'];
		if ( 'found' === $stock['state'] ) {
			$sentence = __( 'Whether it can be bought now, in the offer’s “availability”.', 'agentrypoint' ) . $given( $stock );
		} elseif ( 'missing' === $stock['state'] ) {
			$sentence = __( 'No offer on the page gives an “availability”, so it does not say whether the product is in stock.', 'agentrypoint' );
		} else {
			$sentence = __( 'With no product described, there is no stock state to read as data.', 'agentrypoint' );
		}
		$parts[] = array(
			'state'    => $stock['state'],
			'title'    => __( 'A stock state', 'agentrypoint' ),
			'value'    => $stock['value'],
			'sentence' => $sentence,
		);

		if ( 'found' !== $page['product'] ) {
			return $parts;
		}

		$parts[] = array(
			'state'    => $page['image'] ? 'found' : 'missing',
			'title'    => __( 'A picture', 'agentrypoint' ),
			'value'    => null,
			'sentence' => $page['image']
				? __( 'The address of a picture of the product, which an agent can show the person it is shopping for.', 'agentrypoint' )
				: __( 'The product’s data names no picture, so an agent has none to show the person it is shopping for.', 'agentrypoint' ),
		);
		$parts[] = array(
			'state'    => null !== $page['identifier'] ? 'found' : 'missing',
			'title'    => __( 'An identifier', 'agentrypoint' ),
			'value'    => null !== $page['identifier'] ? strtoupper( $page['identifier']['kind'] ) . ' ' . $page['identifier']['value'] : null,
			'sentence' => null !== $page['identifier']
				? __( 'A SKU, GTIN or MPN, which tells this product apart from others with a similar name.', 'agentrypoint' )
				: __( 'The product’s data gives no SKU, GTIN or MPN, so an agent has only the name to tell it apart from similar products.', 'agentrypoint' ),
		);
		$parts[] = array(
			'state'    => $page['description'] ? 'found' : 'missing',
			'title'    => __( 'A description', 'agentrypoint' ),
			'value'    => null,
			'sentence' => $page['description']
				? __( 'What the product is, in words an agent can read without working out the page’s layout.', 'agentrypoint' )
				: __( 'The product’s data has no description, so an agent has to find one in the page itself.', 'agentrypoint' ),
		);
		return $parts;
	}

	/**
	 * The word for the state of one part of the product data.
	 *
	 * @return string[]
	 */
	public static function part_words() {
		return array(
			'found'   => __( 'Found', 'agentrypoint' ),
			'missing' => __( 'Missing', 'agentrypoint' ),
			'unknown' => __( 'Not known', 'agentrypoint' ),
			'none'    => __( 'Nothing to read', 'agentrypoint' ),
		);
	}

	/**
	 * The facts as findings, in the groups they are shown in.
	 *
	 * @param array $facts The facts of one check.
	 * @return array[] Each group: id, title, about, findings.
	 */
	public static function groups( $facts ) {
		$woo     = ! empty( $facts['woocommerce'] );
		$skipped = __( 'Skipped: WooCommerce is not active.', 'agentrypoint' );

		// Getting in.
		$access = array(
			self::agents_finding( $facts, 'shopper' ),
			self::agents_finding( $facts, 'search' ),
			self::agents_finding( $facts, 'training' ),
		);

		// Reading the store.
		$reading = array( self::product_finding( $facts ) );

		$api_title = __( 'WooCommerce Store API', 'agentrypoint' );
		$api_why   = __( 'WooCommerce’s own interface for listing products and filling a basket. An agent that drives the store’s pages does not need it.', 'agentrypoint' );
		$api       = $facts['store_api'];
		if ( 'no_woocommerce' === $api['state'] ) {
			$reading[] = self::finding( 'store_api', 'info', $api_title, $api_why, $skipped );
		} elseif ( 'json' === $api['state'] ) {
			$reading[] = self::finding( 'store_api', 'info', $api_title, $api_why, __( 'The address /wp-json/wc/store/v1/products answered this server with JSON.', 'agentrypoint' ) );
		} elseif ( 'unreachable' === $api['state'] ) {
			$reading[] = self::finding( 'store_api', 'info', $api_title, $api_why, __( 'This server could not fetch /wp-json/wc/store/v1/products, so it is not known whether it answers.', 'agentrypoint' ) );
		} else {
			$reading[] = self::finding(
				'store_api',
				'info',
				$api_title,
				$api_why,
				sprintf(
					/* translators: %d: an HTTP status code, such as 404. */
					__( 'The address /wp-json/wc/store/v1/products did not answer this server with JSON (HTTP %d).', 'agentrypoint' ),
					(int) $api['status']
				)
			);
		}

		$map_title = __( 'Sitemap', 'agentrypoint' );
		$map_why   = __( 'A sitemap lists the store’s pages, so a crawler does not have to find them link by link. It is looked for in robots.txt and at /wp-sitemap.xml.', 'agentrypoint' );
		$sitemap   = $facts['sitemap'];
		if ( ! empty( $sitemap['named'] ) ) {
			$reading[] = self::finding( 'sitemap', 'pass', $map_title, $map_why, __( 'A sitemap is named in robots.txt.', 'agentrypoint' ) );
		} elseif ( 'found' === $sitemap['core'] ) {
			$reading[] = self::finding( 'sitemap', 'pass', $map_title, $map_why, __( 'robots.txt names no sitemap, and there is one at /wp-sitemap.xml.', 'agentrypoint' ) );
		} elseif ( 'unknown' === $sitemap['core'] ) {
			$reading[] = self::finding( 'sitemap', 'info', $map_title, $map_why, __( 'robots.txt names no sitemap, and this server could not fetch /wp-sitemap.xml to see whether one is there.', 'agentrypoint' ) );
		} else {
			$reading[] = self::finding(
				'sitemap',
				'attention',
				$map_title,
				$map_why,
				__( 'No sitemap was found: robots.txt names none and there is none at /wp-sitemap.xml.', 'agentrypoint' ),
				__( 'Publish a sitemap that lists the product and category pages, and name it in robots.txt with a “Sitemap:” line. WordPress publishes one itself unless search engines are discouraged or a plugin has switched it off.', 'agentrypoint' )
			);
		}

		// Store settings.
		$settings = array();

		$settings[] = ! empty( $facts['discouraged'] )
			? self::finding(
				'search_visibility',
				'attention',
				__( 'Search engine visibility', 'agentrypoint' ),
				__( 'A site that asks search engines not to index it asks the same of the crawlers assistants search with.', 'agentrypoint' ),
				__( 'WordPress is set to discourage search engines from indexing this site.', 'agentrypoint' ),
				__( 'Untick “Discourage search engines from indexing this site” in Settings, under Reading.', 'agentrypoint' )
			)
			: self::finding(
				'search_visibility',
				'pass',
				__( 'Search engine visibility', 'agentrypoint' ),
				__( 'A site that asks search engines not to index it asks the same of the crawlers assistants search with.', 'agentrypoint' ),
				__( 'WordPress is not asking search engines to stay away from this site.', 'agentrypoint' )
			);

		$soon_title = __( 'Coming-soon mode', 'agentrypoint' );
		$soon_why   = __( 'While a store is in coming-soon mode, a visitor who is not signed in gets a holding page in place of the store.', 'agentrypoint' );
		if ( ! $woo ) {
			$settings[] = self::finding( 'coming_soon', 'info', $soon_title, $soon_why, $skipped );
		} elseif ( ! empty( $facts['coming_soon'] ) ) {
			$settings[] = self::finding(
				'coming_soon',
				'attention',
				$soon_title,
				$soon_why,
				__( 'WooCommerce’s coming-soon mode is on, so an agent gets the coming-soon page.', 'agentrypoint' ),
				__( 'Set the store to Live in WooCommerce, under Settings, in Site visibility.', 'agentrypoint' )
			);
		} else {
			$settings[] = self::finding( 'coming_soon', 'pass', $soon_title, $soon_why, __( 'WooCommerce’s coming-soon mode is off: the store is live.', 'agentrypoint' ) );
		}

		$guest_title = __( 'Guest checkout', 'agentrypoint' );
		$guest_why   = __( 'An agent shopping for a person usually has no account on the store.', 'agentrypoint' );
		if ( ! $woo ) {
			$settings[] = self::finding( 'guest_checkout', 'info', $guest_title, $guest_why, $skipped );
		} elseif ( empty( $facts['guest_checkout'] ) ) {
			$settings[] = self::finding(
				'guest_checkout',
				'attention',
				$guest_title,
				$guest_why,
				__( 'Guest checkout is off, so an agent with no account cannot finish an order.', 'agentrypoint' ),
				__( 'Allow orders without an account in WooCommerce, under Settings, in Accounts & Privacy.', 'agentrypoint' )
			);
		} else {
			$settings[] = self::finding( 'guest_checkout', 'pass', $guest_title, $guest_why, __( 'A customer can place an order without an account.', 'agentrypoint' ) );
		}

		$https_title = __( 'HTTPS', 'agentrypoint' );
		$https_why   = __( 'Over https, what a shopper or an agent sends to the store is encrypted on the way.', 'agentrypoint' );
		$settings[]  = empty( $facts['https'] )
			? self::finding(
				'https',
				'attention',
				$https_title,
				$https_why,
				__( 'The store’s address starts with http, so what is sent to its checkout is not encrypted.', 'agentrypoint' ),
				__( 'Ask your host for a certificate, then change both addresses to https in Settings, under General.', 'agentrypoint' )
			)
			: self::finding( 'https', 'pass', $https_title, $https_why, __( 'The store’s address starts with https.', 'agentrypoint' ) );

		return array(
			array(
				'id'       => 'access',
				'title'    => __( 'Getting in', 'agentrypoint' ),
				'about'    => __( 'What the store’s robots.txt says to the AI agents that fetch pages.', 'agentrypoint' ),
				'findings' => $access,
			),
			array(
				'id'       => 'reading',
				'title'    => __( 'Reading the store', 'agentrypoint' ),
				'about'    => __( 'What an agent can read as data, without working out the page.', 'agentrypoint' ),
				'findings' => $reading,
			),
			array(
				'id'       => 'settings',
				'title'    => __( 'Store settings', 'agentrypoint' ),
				'about'    => __( 'Settings of WordPress and WooCommerce that decide whether an agent can reach the store and finish an order.', 'agentrypoint' ),
				'findings' => $settings,
			),
		);
	}

	/**
	 * How many checks passed, of those that count. A finding marked "For information" is not counted.
	 *
	 * @param array $facts The facts of one check.
	 * @return array passed, total.
	 */
	public static function count( $facts ) {
		$passed = 0;
		$total  = 0;
		foreach ( self::groups( $facts ) as $group ) {
			foreach ( $group['findings'] as $finding ) {
				if ( 'info' === $finding['status'] ) {
					continue;
				}
				++$total;
				if ( 'pass' === $finding['status'] ) {
					++$passed;
				}
			}
		}
		return array(
			'passed' => $passed,
			'total'  => $total,
		);
	}

	/**
	 * "6 of 8 checks passed".
	 *
	 * @param array $facts The facts of one check.
	 * @return string
	 */
	public static function headline( $facts ) {
		$count = self::count( $facts );
		return sprintf(
			/* translators: 1: how many checks passed. 2: how many checks were counted. */
			_n( '%1$d of %2$d check passed', '%1$d of %2$d checks passed', $count['total'], 'agentrypoint' ),
			$count['passed'],
			$count['total']
		);
	}
}
