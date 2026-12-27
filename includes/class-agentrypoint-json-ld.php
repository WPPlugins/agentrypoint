<?php
/**
 * Product data on a product page: the product, its price with a currency and its stock state, as
 * the page gives them in JSON-LD.
 *
 * Nothing here fetches and nothing here calls WordPress. The reading is the same as the hosted
 * product's, so both reach the same conclusion about a page.
 *
 * @package AgentryPoint
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Finds the JSON-LD blocks in a page's markup and reads the products they describe.
 */
class AgentryPoint_Json_Ld {

	/** As many blocks as are read from one page. */
	const MAX_BLOCKS = 20;

	/** As long as one block may be, in bytes. */
	const MAX_CHARS = 200000;

	/** As much of a page as is read, in bytes. */
	const PAGE_MAX_BYTES = 524288;

	/** The white space of HTML. */
	const SPACE = "\t\n\f\r ";

	/** What changes how a script's text is read: a comment's start and end, and a script tag inside it. */
	const SCRIPT_MARKS = '/<!--|-->|<\/script(?=[\t\n\f\r \/>])|<script(?=[\t\n\f\r \/>])/i';

	/**
	 * Elements whose content an HTML parser reads as text, so a script tag written inside one is not a script.
	 *
	 * @var string[]
	 */
	private static $text_elements = array( 'style', 'textarea', 'title', 'noscript', 'xmp', 'iframe', 'noembed', 'noframes' );

	/**
	 * Inside svg or math these are skipped whole.
	 *
	 * @var string[]
	 */
	private static $skipped_in_foreign = array( 'style', 'noscript', 'template' );

	/**
	 * The tags that end an svg or a math element left open, as the HTML standard lists them.
	 *
	 * @var string[]
	 */
	private static $ends_foreign = array( 'b', 'big', 'blockquote', 'body', 'br', 'center', 'code', 'dd', 'div', 'dl', 'dt', 'em', 'embed', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'head', 'hr', 'i', 'img', 'li', 'listing', 'menu', 'meta', 'nobr', 'ol', 'p', 'pre', 'ruby', 's', 'small', 'span', 'strong', 'strike', 'sub', 'sup', 'table', 'tt', 'u', 'ul', 'var' );

	/**
	 * Elements of svg and math whose content is read by the rules of HTML again.
	 *
	 * @var string[]
	 */
	private static $html_again = array( 'desc', 'title', 'foreignobject', 'mi', 'mo', 'mn', 'ms', 'mtext' );

	/**
	 * The parts of a table, whose tags end a select that sits in one.
	 *
	 * @var string[]
	 */
	private static $table_parts = array( 'caption', 'table', 'tbody', 'tfoot', 'thead', 'tr', 'td', 'th' );

	/**
	 * Where JSON-LD nests one thing in another.
	 *
	 * @var string[]
	 */
	private static $nested = array( '@graph', 'itemListElement', 'item', 'mainEntity', 'mainEntityOfPage', 'hasVariant' );

	/**
	 * The names a product's identifier goes by.
	 *
	 * @var string[]
	 */
	private static $identifiers = array( 'sku', 'gtin', 'gtin8', 'gtin12', 'gtin13', 'gtin14', 'mpn' );

	// ---------------------------------------------------------------------------------------
	// The JSON-LD blocks of a page.
	// ---------------------------------------------------------------------------------------

	/**
	 * The rest of a tag, from the index after its name: its attributes as an HTML parser reads them.
	 *
	 * A quotation mark opens a value only after an equals sign, and the first `type` is the one that counts.
	 *
	 * @param string $html The page.
	 * @param int    $from The index after the tag's name.
	 * @return array|null end (the index after the closing bracket), type (string or null), self_closing. Null when the tag never ends.
	 */
	private static function read_tag( $html, $from ) {
		$length = strlen( $html );
		$at     = $from;
		$type   = null;
		while ( $at < $length ) {
			$at += strspn( $html, self::SPACE, $at );
			if ( $at >= $length ) {
				return null;
			}
			$char = $html[ $at ];
			if ( '>' === $char ) {
				return array(
					'end'          => $at + 1,
					'type'         => $type,
					'self_closing' => false,
				);
			}
			if ( '/' === $char ) {
				if ( $at + 1 < $length && '>' === $html[ $at + 1 ] ) {
					return array(
						'end'          => $at + 2,
						'type'         => $type,
						'self_closing' => true,
					);
				}
				++$at;
				continue;
			}
			$name_start = $at;
			++$at;
			if ( $at < $length ) {
				$at += strcspn( $html, "\t\n\f\r />=", $at );
			}
			$name = strtolower( substr( $html, $name_start, $at - $name_start ) );
			if ( $at < $length ) {
				$at += strspn( $html, self::SPACE, $at );
			}
			$value = '';
			if ( $at < $length && '=' === $html[ $at ] ) {
				++$at;
				if ( $at < $length ) {
					$at += strspn( $html, self::SPACE, $at );
				}
				if ( $at >= $length ) {
					return null;
				}
				$quote = $html[ $at ];
				if ( '"' === $quote || "'" === $quote ) {
					$close = strpos( $html, $quote, $at + 1 );
					if ( false === $close ) {
						return null;
					}
					$value = substr( $html, $at + 1, $close - $at - 1 );
					$at    = $close + 1;
				} else {
					$value_start = $at;
					$at         += strcspn( $html, "\t\n\f\r >", $at );
					$value       = substr( $html, $value_start, $at - $value_start );
				}
			}
			if ( 'type' === $name && null === $type ) {
				$type = (string) $value;
			}
		}
		return null;
	}

	/**
	 * Where a comment ends, from the index after its opening: the index after its end. -1 if it never ends.
	 *
	 * @param string $html The page.
	 * @param int    $from The index after the comment's opening.
	 * @return int
	 */
	private static function comment_end( $html, $from ) {
		$length = strlen( $html );
		if ( $from >= $length ) {
			return -1;
		}
		if ( '>' === $html[ $from ] ) {
			return $from + 1;
		}
		if ( '->' === substr( $html, $from, 2 ) ) {
			return $from + 2;
		}
		if ( preg_match( '/--!?>/', $html, $found, PREG_OFFSET_CAPTURE, $from ) ) {
			return $found[0][1] + strlen( $found[0][0] );
		}
		return -1;
	}

	/**
	 * Where the end tag of an element whose content is text starts. -1 if there is none.
	 *
	 * @param string $html The page.
	 * @param string $name The element's name.
	 * @param int    $from Where its content starts.
	 * @return int
	 */
	private static function text_end( $html, $name, $from ) {
		if ( $from > strlen( $html ) ) {
			return -1;
		}
		$pattern = '/<\/' . preg_quote( $name, '/' ) . '(?=[\t\n\f\r \/>])/i';
		if ( preg_match( $pattern, $html, $found, PREG_OFFSET_CAPTURE, $from ) ) {
			return $found[0][1];
		}
		return -1;
	}

	/**
	 * Where a script's end tag starts. -1 if the script never ends.
	 *
	 * Inside a script, a comment opening followed by a script tag hides the next end tag until the
	 * comment closes: the HTML standard's rule, kept from the days scripts were written inside comments.
	 *
	 * @param string $html The page.
	 * @param int    $from Where the script's text starts.
	 * @return int
	 */
	private static function script_end( $html, $from ) {
		// 0: script text. 1: after a comment opening. 2: after a comment opening and a script tag.
		$state  = 0;
		$length = strlen( $html );
		$offset = $from;
		while ( $offset <= $length && preg_match( self::SCRIPT_MARKS, $html, $mark, PREG_OFFSET_CAPTURE, $offset ) ) {
			$text   = strtolower( $mark[0][0] );
			$index  = $mark[0][1];
			$offset = $index + strlen( $mark[0][0] );
			if ( '<!--' === $text ) {
				if ( 0 === $state ) {
					$state = 1;
				}
				// The two dashes may also be the start of the closing that ends it.
				$offset = $index + 2;
			} elseif ( '-->' === $text ) {
				$state = 0;
			} elseif ( '<script' === $text ) {
				if ( 1 === $state ) {
					$state = 2;
				}
			} elseif ( 2 === $state ) {
				$state = 1;
			} else {
				return $index;
			}
		}
		return -1;
	}

	/**
	 * Note one JSON-LD block of the page: read, or the reason it was not.
	 *
	 * @param array  $read   The reading so far, changed in place.
	 * @param string $body   The block's text.
	 * @param bool   $closed Whether the block's end tag was found.
	 */
	private static function note_block( &$read, $body, $closed ) {
		if ( ! $closed ) {
			$read['unclosed'] = true;
		}
		if ( strlen( $body ) > self::MAX_CHARS ) {
			$read['states'][] = 'too_long';
			return;
		}
		if ( count( $read['blocks'] ) >= self::MAX_BLOCKS ) {
			$read['states'][] = 'not_read';
			return;
		}
		$flags = defined( 'JSON_INVALID_UTF8_SUBSTITUTE' ) ? JSON_INVALID_UTF8_SUBSTITUTE : 0;
		$value = json_decode( $body, false, 512, $flags );
		if ( null === $value && JSON_ERROR_NONE !== json_last_error() ) {
			$read['states'][] = 'not_json';
			return;
		}
		$read['blocks'][] = $value;
		$read['states'][] = 'read';
	}

	/**
	 * The JSON-LD blocks in a page's markup: every script of type application/ld+json that an HTML
	 * parser reads as one. A block in a comment, in an attribute's value, in an element whose content
	 * is text or in a template is not one. The page is passed over once, whatever it holds.
	 *
	 * @param string $html The page's markup.
	 * @return array blocks (each block that parsed as JSON, in the page's order), states (one of read,
	 *               not_json, too_long, not_read for every block the page has), unclosed (whether the
	 *               page stops inside a tag or inside a block).
	 */
	public static function blocks( $html ) {
		$html = (string) $html;
		$read = array(
			'blocks'   => array(),
			'states'   => array(),
			'unclosed' => false,
		);
		// How many templates are open: their content is not part of the page.
		$templates = 0;
		// How many svg and math elements are open: inside them a title or a textarea holds markup, not text.
		$foreign = 0;
		// Whether a select is open: inside one, every tag but a few is dropped.
		$in_select = false;
		// How many tables are open: a table's own tags end a select that sits in one.
		$tables = 0;
		// The elements of a picture or a formula that are open and read as HTML, each with the depth to go back to.
		$html_again = array();

		$length = strlen( $html );
		$at     = 0;
		while ( $at < $length ) {
			$open = strpos( $html, '<', $at );
			if ( false === $open ) {
				break;
			}
			$next = $open + 1 < $length ? $html[ $open + 1 ] : '';
			if ( '!' === $next || '?' === $next ) {
				// A comment, or else a doctype or a stray declaration, which ends at the next closing bracket.
				if ( '--' === substr( $html, $open + 2, 2 ) ) {
					$end = self::comment_end( $html, $open + 4 );
				} else {
					$bracket = $open + 2 <= $length ? strpos( $html, '>', $open + 2 ) : false;
					$end     = false === $bracket ? 0 : $bracket + 1;
				}
				if ( $end <= 0 ) {
					break;
				}
				$at = $end;
				continue;
			}
			$closing    = '/' === $next;
			$name_at    = $open + ( $closing ? 2 : 1 );
			$name       = null;
			$after_name = $name_at;
			if ( $name_at < $length && preg_match( '/\G[a-z][^\t\n\f\r \/>]*/i', $html, $found, 0, $name_at ) ) {
				$name       = strtolower( $found[0] );
				$after_name = $name_at + strlen( $found[0] );
			}
			if ( null === $name ) {
				if ( ! $closing || ( $open + 2 < $length && '>' === $html[ $open + 2 ] ) ) {
					// A bracket that starts no tag is text, and an empty end tag is nothing.
					$at = $open + ( $closing ? 3 : 1 );
					continue;
				}
				// An end tag that starts with anything but a letter is read as a comment, to the next closing bracket.
				$bracket = $open + 2 <= $length ? strpos( $html, '>', $open + 2 ) : false;
				if ( false === $bracket ) {
					break;
				}
				$at = $bracket + 1;
				continue;
			}
			$tag = self::read_tag( $html, $after_name );
			if ( null === $tag ) {
				$read['unclosed'] = true;
				break;
			}
			$at = $tag['end'];
			if ( $closing ) {
				if ( 'select' === $name ) {
					$in_select = false;
				}
				if ( 'table' === $name && $tables > 0 ) {
					--$tables;
				}
				if ( 'template' === $name && $templates > 0 && 0 === $foreign ) {
					--$templates;
				}
				if ( ( 'svg' === $name || 'math' === $name ) && $foreign > 0 ) {
					--$foreign;
				} elseif ( 0 === $foreign && count( $html_again ) > 0 && $html_again[ count( $html_again ) - 1 ]['name'] === $name ) {
					$back    = array_pop( $html_again );
					$foreign = $back['foreign'];
				}
				continue;
			}
			if ( $in_select ) {
				// A second select ends the first, and a field that cannot sit in one ends it too.
				if ( 'select' === $name ) {
					$in_select = false;
					continue;
				}
				if ( 'textarea' === $name || 'input' === $name || 'keygen' === $name ) {
					$in_select = false;
				} elseif ( $tables > 0 && in_array( $name, self::$table_parts, true ) ) {
					$in_select = false;
				} elseif ( 'script' !== $name && 'template' !== $name ) {
					continue;
				}
			} elseif ( 'select' === $name && 0 === $foreign ) {
				$in_select = true;
				continue;
			}
			if ( 'table' === $name && 0 === $foreign ) {
				++$tables;
			}
			if ( $foreign > 0 && in_array( $name, self::$ends_foreign, true ) ) {
				$foreign    = 0;
				$html_again = array();
			}
			if ( $foreign > 0 && in_array( $name, self::$html_again, true ) ) {
				if ( ! $tag['self_closing'] ) {
					$html_again[] = array(
						'name'    => $name,
						'foreign' => $foreign,
					);
					$foreign      = 0;
				}
				continue;
			}
			if ( 'svg' === $name || 'math' === $name ) {
				if ( ! $tag['self_closing'] ) {
					++$foreign;
				}
				continue;
			}
			$in_foreign = $foreign > 0;
			if ( 'script' === $name ) {
				$type   = null === $tag['type'] ? '' : $tag['type'];
				$wanted = 0 === $templates && 'application/ld+json' === strtolower( trim( $type ) );
				if ( $in_foreign ) {
					// Inside a picture or a formula a script holds markup like any other element: its text
					// runs to the next tag, and the tags after it are read as tags.
					if ( $tag['self_closing'] ) {
						continue;
					}
					$end = $tag['end'] <= $length ? strpos( $html, '<', $tag['end'] ) : false;
					if ( $wanted ) {
						self::note_block( $read, false === $end ? (string) substr( $html, $tag['end'] ) : substr( $html, $tag['end'], $end - $tag['end'] ), false !== $end );
					}
					if ( false === $end ) {
						break;
					}
					$at = $end;
					continue;
				}
				$end = self::script_end( $html, $tag['end'] );
				if ( $wanted ) {
					self::note_block( $read, $end < 0 ? (string) substr( $html, $tag['end'] ) : substr( $html, $tag['end'], $end - $tag['end'] ), $end >= 0 );
				}
				if ( $end < 0 ) {
					break;
				}
				$after = self::read_tag( $html, $end + 8 );
				if ( null === $after ) {
					break;
				}
				$at = $after['end'];
				continue;
			}
			if ( $in_foreign ? in_array( $name, self::$skipped_in_foreign, true ) : in_array( $name, self::$text_elements, true ) ) {
				if ( $tag['self_closing'] && $in_foreign ) {
					continue;
				}
				$end = self::text_end( $html, $name, $tag['end'] );
				if ( $end < 0 ) {
					break;
				}
				$after = self::read_tag( $html, $end + strlen( $name ) + 2 );
				if ( null === $after ) {
					break;
				}
				$at = $after['end'];
				continue;
			}
			// After a plaintext tag the rest of the page is text.
			if ( 'plaintext' === $name && ! $in_foreign ) {
				break;
			}
			if ( 'template' === $name && ! $in_foreign ) {
				++$templates;
			}
		}
		return $read;
	}

	/**
	 * Whether a page's markup describes a product in microdata.
	 *
	 * @param string $html The page's markup.
	 * @return bool
	 */
	public static function has_product_microdata( $html ) {
		return 1 === preg_match( '/itemtype\s*=\s*["\']?https?:\/\/schema\.org\/Product(?:Group)?["\'\s>]/i', (string) $html );
	}

	// ---------------------------------------------------------------------------------------
	// What the blocks say.
	// ---------------------------------------------------------------------------------------

	/**
	 * A JSON object, or null for anything else.
	 *
	 * @param mixed $value A decoded JSON value.
	 * @return stdClass|null
	 */
	private static function obj( $value ) {
		return $value instanceof stdClass ? $value : null;
	}

	/**
	 * One member of a JSON object, or null when it has none by that name.
	 *
	 * @param stdClass|null $item The object.
	 * @param string        $key  The member's name.
	 * @return mixed
	 */
	private static function prop( $item, $key ) {
		return ( null !== $item && property_exists( $item, $key ) ) ? $item->{$key} : null;
	}

	/**
	 * Product or ProductGroup when the thing says it is one, else null.
	 *
	 * @param stdClass $item A JSON object.
	 * @return string|null
	 */
	private static function product_type( $item ) {
		$type = self::prop( $item, '@type' );
		foreach ( array( 'Product', 'ProductGroup' ) as $name ) {
			if ( $type === $name || ( is_array( $type ) && in_array( $name, $type, true ) ) ) {
				return $name;
			}
		}
		return null;
	}

	/**
	 * An offer, and the offers inside it when it is a range of them.
	 *
	 * @param mixed $value The value of an "offers" member.
	 * @param int   $depth How deep in a range this is.
	 * @return stdClass[]
	 */
	private static function offers_of( $value, $depth = 0 ) {
		$out     = array();
		$entries = is_array( $value ) ? array_slice( $value, 0, 100 ) : array( $value );
		foreach ( $entries as $entry ) {
			$offer = self::obj( $entry );
			if ( null === $offer ) {
				continue;
			}
			$out[] = $offer;
			if ( $depth < 2 && property_exists( $offer, 'offers' ) ) {
				foreach ( self::offers_of( $offer->offers, $depth + 1 ) as $inner ) {
					$out[] = $inner;
				}
			}
		}
		return $out;
	}

	/**
	 * Whether a value is an amount: a number, or digits with the marks a price is written with.
	 *
	 * @param mixed $value A decoded JSON value.
	 * @return bool
	 */
	private static function is_amount( $value ) {
		if ( is_int( $value ) ) {
			return true;
		}
		if ( is_float( $value ) ) {
			return is_finite( $value );
		}
		return is_string( $value ) && 1 === preg_match( '/^\s*\d[\d.,\s]{0,20}\z/', $value );
	}

	/**
	 * Whether a value is the three letters of a currency.
	 *
	 * @param mixed $value A decoded JSON value.
	 * @return bool
	 */
	private static function is_currency( $value ) {
		return is_string( $value ) && 1 === preg_match( '/^[A-Za-z]{3}\z/', trim( $value ) );
	}

	/**
	 * A number or a string as it is shown.
	 *
	 * @param mixed $value An amount.
	 * @return string
	 */
	private static function amount_text( $value ) {
		if ( is_float( $value ) ) {
			if ( floor( $value ) === $value && abs( $value ) < 1e15 ) {
				return sprintf( '%.0F', $value );
			}
			return rtrim( rtrim( sprintf( '%.10F', $value ), '0' ), '.' );
		}
		return trim( (string) $value );
	}

	/**
	 * The first characters of a text.
	 *
	 * @param string $text  The text.
	 * @param int    $limit How many characters to keep.
	 * @return string
	 */
	private static function cut( $text, $limit ) {
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $text, 0, $limit, 'UTF-8' );
		}
		return substr( $text, 0, $limit );
	}

	/**
	 * An offer's price and currency as written, each null when it is not given in a form that can be read.
	 *
	 * @param stdClass $offer The offer.
	 * @return array amount (string or null), currency (string or null).
	 */
	private static function price_of( $offer ) {
		$spec_value = self::prop( $offer, 'priceSpecification' );
		if ( is_array( $spec_value ) ) {
			$spec_value = isset( $spec_value[0] ) ? $spec_value[0] : null;
		}
		$spec     = self::obj( $spec_value );
		$amount   = null;
		$currency = null;
		foreach ( array( self::prop( $offer, 'price' ), self::prop( $offer, 'lowPrice' ), self::prop( $spec, 'price' ) ) as $candidate ) {
			if ( self::is_amount( $candidate ) ) {
				$amount = self::amount_text( $candidate );
				break;
			}
		}
		foreach ( array( self::prop( $offer, 'priceCurrency' ), self::prop( $spec, 'priceCurrency' ) ) as $candidate ) {
			if ( self::is_currency( $candidate ) ) {
				$currency = strtoupper( trim( $candidate ) );
				break;
			}
		}
		return array(
			'amount'   => $amount,
			'currency' => $currency,
		);
	}

	/**
	 * Whether a product gives a picture: an address, or an image object that holds one.
	 *
	 * @param mixed $value The value of an "image" member.
	 * @return bool
	 */
	private static function has_image( $value ) {
		$entries = is_array( $value ) ? array_slice( $value, 0, 20 ) : array( $value );
		foreach ( $entries as $entry ) {
			if ( is_string( $entry ) && '' !== trim( $entry ) ) {
				return true;
			}
			$image = self::obj( $entry );
			if ( null === $image ) {
				continue;
			}
			foreach ( array( 'url', 'contentUrl', '@id' ) as $key ) {
				$address = self::prop( $image, $key );
				if ( is_string( $address ) && '' !== trim( $address ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * One product as it is read.
	 *
	 * @param stdClass $item  The product's JSON object.
	 * @param string   $kind  Product or ProductGroup.
	 * @param int      $depth How deep in the JSON-LD it sits.
	 * @return array kind, name, offers, price, bare_amount, availability, depth, image, identifier, description.
	 */
	private static function read_product( $item, $kind, $depth ) {
		$offers       = self::offers_of( self::prop( $item, 'offers' ) );
		$price        = null;
		$bare_amount  = null;
		$availability = null;
		foreach ( $offers as $offer ) {
			$given = self::price_of( $offer );
			if ( null === $price && null !== $given['amount'] && null !== $given['currency'] ) {
				$price = array(
					'amount'   => $given['amount'],
					'currency' => $given['currency'],
				);
			}
			if ( null === $bare_amount && null !== $given['amount'] && null === $given['currency'] ) {
				$bare_amount = $given['amount'];
			}
			$stock = self::prop( $offer, 'availability' );
			if ( null === $availability && is_string( $stock ) && '' !== trim( $stock ) ) {
				$availability = self::cut( trim( $stock ), 120 );
			}
		}
		$name_value = self::prop( $item, 'name' );
		$name       = ( is_string( $name_value ) && '' !== trim( $name_value ) ) ? self::cut( trim( $name_value ), 120 ) : null;

		$identifier = null;
		foreach ( self::$identifiers as $key ) {
			$value = self::prop( $item, $key );
			if ( is_int( $value ) || is_float( $value ) ) {
				$value = self::amount_text( $value );
			}
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				$identifier = array(
					'kind'  => $key,
					'value' => self::cut( trim( $value ), 60 ),
				);
				break;
			}
		}
		$description = self::prop( $item, 'description' );

		return array(
			'kind'         => $kind,
			'name'         => $name,
			'offers'       => count( $offers ),
			'price'        => $price,
			'bare_amount'  => null === $price ? $bare_amount : null,
			'availability' => $availability,
			'depth'        => $depth,
			'image'        => self::has_image( self::prop( $item, 'image' ) ),
			'identifier'   => $identifier,
			'description'  => is_string( $description ) && '' !== trim( $description ),
		);
	}

	/**
	 * Every product the blocks describe, in the order the walk meets them, which is not the page's.
	 *
	 * @param array $blocks Decoded JSON-LD blocks.
	 * @return array[]
	 */
	private static function walk_products( $blocks ) {
		$products = array();
		$stack    = array();
		foreach ( $blocks as $block ) {
			$stack[] = array( $block, 0 );
		}
		for ( $seen = 0; count( $stack ) > 0 && $seen < 2000; $seen++ ) {
			$top   = array_pop( $stack );
			$value = $top[0];
			$depth = $top[1];
			if ( is_array( $value ) ) {
				foreach ( array_slice( $value, 0, 200 ) as $entry ) {
					$stack[] = array( $entry, $depth );
				}
				continue;
			}
			$item = self::obj( $value );
			if ( null === $item ) {
				continue;
			}
			$kind = self::product_type( $item );
			if ( null !== $kind ) {
				$products[] = self::read_product( $item, $kind, $depth );
			}
			foreach ( self::$nested as $key ) {
				if ( property_exists( $item, $key ) ) {
					$stack[] = array( $item->{$key}, null !== $kind ? $depth + 1 : $depth );
				}
			}
		}
		return $products;
	}

	/**
	 * The products a page describes in JSON-LD: a block's own product first, then its variants and
	 * the products it lists, each group in the page's order.
	 *
	 * @param array $blocks Decoded JSON-LD blocks.
	 * @return array[]
	 */
	public static function products( $blocks ) {
		// The walk takes the last thing first; turned round, things of one depth are in the page's order.
		$walked = array_reverse( self::walk_products( $blocks ) );
		// Sorted by depth, keeping the order of those of one depth (usort does not promise to before PHP 8).
		$by_depth = array();
		foreach ( $walked as $product ) {
			$by_depth[ $product['depth'] ][] = $product;
		}
		ksort( $by_depth );
		$sorted = array();
		foreach ( $by_depth as $group ) {
			foreach ( $group as $product ) {
				$sorted[] = $product;
			}
		}
		return $sorted;
	}

	/**
	 * Product data on one product page, from every block of JSON-LD on it.
	 *
	 * A page often describes its product more than once (a product group and its variants, the
	 * product beside a list of related ones), so this asks whether any product on the page gives a
	 * price with its currency, and whether any gives a stock state.
	 *
	 * @param array|null $blocks Decoded JSON-LD blocks, or null when no product page was read.
	 * @return array state (found, partial, missing or null), price (bool or null), availability (bool or null).
	 */
	public static function product_data( $blocks ) {
		if ( null === $blocks ) {
			return array(
				'state'        => null,
				'price'        => null,
				'availability' => null,
			);
		}
		$products = self::walk_products( $blocks );
		if ( 0 === count( $products ) ) {
			return array(
				'state'        => 'missing',
				'price'        => null,
				'availability' => null,
			);
		}
		$price        = false;
		$availability = false;
		foreach ( $products as $product ) {
			if ( null !== $product['price'] ) {
				$price = true;
			}
			if ( null !== $product['availability'] ) {
				$availability = true;
			}
		}
		return array(
			'state'        => ( $price && $availability ) ? 'found' : 'partial',
			'price'        => $price,
			'availability' => $availability,
		);
	}

	/**
	 * The stock state as it is shown: the word the page gives, without the vocabulary's address in front.
	 *
	 * @param string $availability The availability as written.
	 * @return string
	 */
	public static function stock_word( $availability ) {
		$word = trim( (string) preg_replace( '/^https?:\/\/schema\.org\//i', '', (string) $availability ) );
		return '' === $word ? (string) $availability : $word;
	}

	/**
	 * Read one product page: what it gives an agent as data, with no wording.
	 *
	 * @param string $html The page's markup.
	 * @param bool   $cut  Whether the markup is only the first part of the page.
	 * @return array verdict (found, partial, missing, unknown), products (count), name, price, stock,
	 *               image, identifier, description, block_states, broken_blocks, unclosed, microdata.
	 */
	public static function read_page( $html, $cut = false ) {
		$html     = (string) $html;
		$read     = self::blocks( $html );
		$products = self::products( $read['blocks'] );
		$data     = self::product_data( $read['blocks'] );
		// What was read stops short: a block opens and never closes, or the page is longer than is read.
		$stopped = $read['unclosed'] || $cut;
		$verdict = ( 'missing' === $data['state'] && $stopped ) ? 'unknown' : $data['state'];

		$main    = isset( $products[0] ) ? $products[0] : null;
		$priced  = null;
		$stocked = null;
		$bare    = null;
		$extras  = array(
			'image'       => false,
			'identifier'  => null,
			'description' => false,
		);
		$priced_at  = -1;
		$stocked_at = -1;
		foreach ( $products as $index => $product ) {
			if ( null === $priced && null !== $product['price'] ) {
				$priced    = $product;
				$priced_at = $index;
			}
			if ( null === $stocked && null !== $product['availability'] ) {
				$stocked    = $product;
				$stocked_at = $index;
			}
			if ( null === $bare && null !== $product['bare_amount'] ) {
				$bare = $product['bare_amount'];
			}
			if ( $product['image'] ) {
				$extras['image'] = true;
			}
			if ( null === $extras['identifier'] && null !== $product['identifier'] ) {
				$extras['identifier'] = $product['identifier'];
			}
			if ( $product['description'] ) {
				$extras['description'] = true;
			}
		}
		$none = 'unknown' === $verdict ? 'unknown' : 'none';

		if ( null === $main ) {
			$price = array(
				'state'    => $none,
				'value'    => null,
				'given_by' => null,
			);
			$stock = $price;
		} else {
			$price = null !== $priced
				? array(
					'state'    => 'found',
					'value'    => $priced['price']['amount'] . ' ' . $priced['price']['currency'],
					'given_by' => 0 === $priced_at ? null : ( null === $priced['name'] ? '' : $priced['name'] ),
				)
				: array(
					'state'    => 'missing',
					'value'    => $bare,
					'given_by' => null,
				);
			$stock = null !== $stocked
				? array(
					'state'    => 'found',
					'value'    => self::stock_word( $stocked['availability'] ),
					'given_by' => 0 === $stocked_at ? null : ( null === $stocked['name'] ? '' : $stocked['name'] ),
				)
				: array(
					'state'    => 'missing',
					'value'    => null,
					'given_by' => null,
				);
		}

		// A block that is not JSON, other than the one the page was cut off in.
		$broken = array();
		$count  = count( $read['states'] );
		foreach ( $read['states'] as $index => $state ) {
			if ( 'not_json' === $state && ! ( $read['unclosed'] && $index === $count - 1 ) ) {
				$broken[] = $index + 1;
			}
		}

		return array(
			'verdict'       => $verdict,
			'products'      => count( $products ),
			'product'       => null === $main ? ( 'unknown' === $verdict ? 'unknown' : 'missing' ) : 'found',
			'name'          => null === $main ? null : $main['name'],
			'price'         => $price,
			'stock'         => $stock,
			'image'         => null === $main ? null : $extras['image'],
			'identifier'    => null === $main ? null : $extras['identifier'],
			'description'   => null === $main ? null : $extras['description'],
			'block_states'  => $read['states'],
			'broken_blocks' => $broken,
			'unclosed'      => $read['unclosed'],
			'cut'           => (bool) $cut,
			'microdata'     => null === $main && self::has_product_microdata( $html ),
		);
	}
}
