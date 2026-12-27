<?php
/**
 * robots.txt, read the way a crawler that follows the standard (RFC 9309) reads it.
 *
 * Nothing here fetches and nothing here calls WordPress: whoever calls it has the file's text
 * already. The parsing is the same as the hosted product's, so both reach the same verdict.
 *
 * @package AgentryPoint
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads robots.txt groups and decides what they say about one agent and one path.
 */
class AgentryPoint_Robots {

	/**
	 * The AI agents a robots.txt file can speak to, by the name each maker publishes for it.
	 *
	 * Role `shopper` fetches a page because a person asked their assistant to; `search` builds the
	 * index an assistant answers from; `training` gathers text to train models on.
	 *
	 * @return array[] Each entry: id, token, role.
	 */
	public static function agents() {
		return array(
			array(
				'id'    => 'chatgpt-user',
				'token' => 'ChatGPT-User',
				'role'  => 'shopper',
			),
			array(
				'id'    => 'claude-user',
				'token' => 'Claude-User',
				'role'  => 'shopper',
			),
			array(
				'id'    => 'perplexity-user',
				'token' => 'Perplexity-User',
				'role'  => 'shopper',
			),
			array(
				'id'    => 'oai-searchbot',
				'token' => 'OAI-SearchBot',
				'role'  => 'search',
			),
			array(
				'id'    => 'claude-searchbot',
				'token' => 'Claude-SearchBot',
				'role'  => 'search',
			),
			array(
				'id'    => 'perplexitybot',
				'token' => 'PerplexityBot',
				'role'  => 'search',
			),
			array(
				'id'    => 'gptbot',
				'token' => 'GPTBot',
				'role'  => 'training',
			),
			array(
				'id'    => 'claudebot',
				'token' => 'ClaudeBot',
				'role'  => 'training',
			),
			array(
				'id'    => 'google-extended',
				'token' => 'Google-Extended',
				'role'  => 'training',
			),
		);
	}

	/**
	 * Trim the characters a robots.txt line may be padded with.
	 *
	 * @param string $text Text to trim.
	 * @return string
	 */
	private static function trim( $text ) {
		return trim( $text, " \t\n\r\0\x0B\f" );
	}

	/**
	 * Read a robots.txt file into its groups, keeping the line each name and rule came from.
	 *
	 * @param string $text The file's text.
	 * @return array[] Each group: agents (lower-case names), agent_lines, rules (allow, pattern, line).
	 */
	public static function parse_lines( $text ) {
		$text = (string) $text;
		// A byte order mark at the start of the file is not part of its first line.
		if ( 0 === strncmp( $text, "\xEF\xBB\xBF", 3 ) ) {
			$text = substr( $text, 3 );
		}
		$groups        = array();
		$current       = -1;
		$naming_agents = false;
		$lines         = preg_split( '/\r\n|\r|\n/', $text );
		if ( false === $lines ) {
			$lines = array();
		}
		foreach ( $lines as $index => $raw ) {
			$hash  = strpos( $raw, '#' );
			$line  = self::trim( false === $hash ? $raw : substr( $raw, 0, $hash ) );
			$colon = strpos( $line, ':' );
			if ( false === $colon ) {
				continue;
			}
			$field = strtolower( self::trim( substr( $line, 0, $colon ) ) );
			$value = self::trim( (string) substr( $line, $colon + 1 ) );
			if ( 'user-agent' === $field ) {
				// Several user-agent lines in a row share the rules that follow them.
				if ( -1 === $current || ! $naming_agents ) {
					$groups[] = array(
						'agents'      => array(),
						'agent_lines' => array(),
						'rules'       => array(),
					);
					$current  = count( $groups ) - 1;
				}
				// `Name/1.0` addresses `Name`.
				$parts                               = explode( '/', $value );
				$groups[ $current ]['agents'][]      = strtolower( self::trim( $parts[0] ) );
				$groups[ $current ]['agent_lines'][] = $index + 1;
				$naming_agents                       = true;
			} elseif ( 'allow' === $field || 'disallow' === $field ) {
				$naming_agents = false;
				if ( -1 !== $current && '' !== $value ) {
					$groups[ $current ]['rules'][] = array(
						'allow'   => 'allow' === $field,
						'pattern' => $value,
						'line'    => $index + 1,
					);
				}
			} else {
				// Any other line (a sitemap, a crawl delay) ends a run of user-agent lines without starting a group.
				$naming_agents = false;
			}
		}
		return $groups;
	}

	/**
	 * Read a robots.txt file into its groups, without the line numbers.
	 *
	 * @param string $text The file's text.
	 * @return array[] Each group: agents, rules (allow, pattern).
	 */
	public static function parse( $text ) {
		$groups = array();
		foreach ( self::parse_lines( $text ) as $group ) {
			$rules = array();
			foreach ( $group['rules'] as $rule ) {
				$rules[] = array(
					'allow'   => $rule['allow'],
					'pattern' => $rule['pattern'],
				);
			}
			$groups[] = array(
				'agents' => $group['agents'],
				'rules'  => $rules,
			);
		}
		return $groups;
	}

	/**
	 * The addresses of the sitemaps a robots.txt file names.
	 *
	 * @param string $text The file's text.
	 * @return string[]
	 */
	public static function sitemaps( $text ) {
		$found = array();
		$lines = preg_split( '/\r\n|\r|\n/', (string) $text );
		if ( false === $lines ) {
			return $found;
		}
		foreach ( $lines as $raw ) {
			$hash  = strpos( $raw, '#' );
			$line  = self::trim( false === $hash ? $raw : substr( $raw, 0, $hash ) );
			$colon = strpos( $line, ':' );
			if ( false === $colon ) {
				continue;
			}
			if ( 'sitemap' === strtolower( self::trim( substr( $line, 0, $colon ) ) ) ) {
				$value = self::trim( (string) substr( $line, $colon + 1 ) );
				if ( '' !== $value ) {
					$found[] = $value;
				}
			}
		}
		return $found;
	}

	/**
	 * True when a robots pattern matches a path. `*` is any run of characters; a final `$` is the end of the path.
	 *
	 * @param string $pattern The rule's pattern.
	 * @param string $path    The path, with its query string when it has one.
	 * @return bool
	 */
	public static function pattern_matches( $pattern, $path ) {
		$pattern     = (string) $pattern;
		$path        = (string) $path;
		$anchored    = '' !== $pattern && '$' === substr( $pattern, -1 );
		$parts       = explode( '*', $anchored ? (string) substr( $pattern, 0, -1 ) : $pattern );
		$count       = count( $parts );
		$path_length = strlen( $path );
		$at          = 0;
		foreach ( $parts as $index => $part ) {
			$part_length = strlen( $part );
			if ( 0 === $index ) {
				if ( 0 !== strncmp( $path, $part, $part_length ) ) {
					return false;
				}
				$at = $part_length;
				continue;
			}
			$last = $index === $count - 1;
			if ( $last && $anchored ) {
				if ( $path_length - $part_length < $at ) {
					return false;
				}
				return 0 === $part_length || substr( $path, -$part_length ) === $part;
			}
			if ( 0 === $part_length ) {
				$found = $at;
			} else {
				$found = $at > $path_length ? false : strpos( $path, $part, $at );
			}
			if ( false === $found ) {
				return false;
			}
			$at = $found + $part_length;
		}
		return $anchored ? $at === $path_length : true;
	}

	/**
	 * What a robots.txt file says about one agent fetching one path, and the rule that says it.
	 *
	 * The groups that name the agent are used, or failing that the groups for every agent (`*`); with
	 * neither there is no rule. Within those groups the longest matching pattern decides, and `Allow`
	 * wins a tie.
	 *
	 * @param array[] $groups Groups from parse() or parse_lines().
	 * @param string  $token  The agent's name in robots.txt.
	 * @param string  $path   The path asked about.
	 * @return array verdict (allowed, disallowed, no_rule), scope (named, every, none), rule (array or null).
	 */
	public static function decision( $groups, $token, $path = '/' ) {
		$name     = strtolower( (string) $token );
		$scope    = 'named';
		$applying = array();
		foreach ( $groups as $group ) {
			if ( in_array( $name, $group['agents'], true ) ) {
				$applying[] = $group;
			}
		}
		if ( 0 === count( $applying ) ) {
			$scope = 'every';
			foreach ( $groups as $group ) {
				if ( in_array( '*', $group['agents'], true ) ) {
					$applying[] = $group;
				}
			}
		}
		if ( 0 === count( $applying ) ) {
			return array(
				'verdict' => 'no_rule',
				'scope'   => 'none',
				'rule'    => null,
			);
		}
		$best = null;
		foreach ( $applying as $group ) {
			foreach ( $group['rules'] as $rule ) {
				$first = substr( $rule['pattern'], 0, 1 );
				if ( '/' !== $first && '*' !== $first ) {
					continue;
				}
				if ( ! self::pattern_matches( $rule['pattern'], $path ) ) {
					continue;
				}
				$longer        = null === $best || strlen( $rule['pattern'] ) > strlen( $best['pattern'] );
				$tie_for_allow = null !== $best && strlen( $rule['pattern'] ) === strlen( $best['pattern'] ) && $rule['allow'] && ! $best['allow'];
				if ( $longer || $tie_for_allow ) {
					$best = $rule;
				}
			}
		}
		// A group that says nothing about this path allows it.
		return array(
			'verdict' => ( null === $best || $best['allow'] ) ? 'allowed' : 'disallowed',
			'scope'   => $scope,
			'rule'    => $best,
		);
	}

	/**
	 * What a robots.txt file says about one agent fetching one path.
	 *
	 * @param array[] $groups Groups from parse() or parse_lines().
	 * @param string  $token  The agent's name in robots.txt.
	 * @param string  $path   The path asked about.
	 * @return string allowed, disallowed or no_rule.
	 */
	public static function verdict( $groups, $token, $path = '/' ) {
		$decision = self::decision( $groups, $token, $path );
		return $decision['verdict'];
	}
}
