<?php
/**
 * The monthly count of re-tests after updates, and the line it gives for a monthly report.
 *
 * A re-test is one check this plugin started by itself after an update (AgentryPoint_Tests::run_auto_check()).
 * It is not one update: the check starts two minutes after an update finishes and at most once an
 * hour, so several updates can share one re-test, and WordPress also tells of new installs and of
 * translation updates. A check started by hand is never counted here.
 *
 * The log is kept month by month, the months as the site's own time zone has them, newest first:
 *
 *     array( '2026-11' => array( array( 'id' => a check's id, 'time' => when it was started, 'result' => see below ) ) )
 *
 * A result is what the plugin last read of the check, never a guess: a re-test whose end was not
 * read stays "open".
 *
 * Nothing here reads or writes anything, and the only functions of WordPress it calls are the two
 * that translate a sentence. AgentryPoint_Tests keeps the log in its option.
 *
 * @package AgentryPoint
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Month keys, the log itself, its counts and its sentences.
 */
class AgentryPoint_Auto_Log {

	/** How many calendar months are kept, the current one among them. */
	const KEPT_MONTHS = 13;

	/** The re-test ended, every one of its runs gave a verdict and every verdict was a pass. */
	const PASSED = 'passed';

	/** At least one run of the re-test failed. */
	const FAILED = 'failed';

	/** The re-test ended with no failed run, but not every run gave a verdict (or it was cancelled). */
	const UNCLEAR = 'unclear';

	/** The re-test had not ended when it was last read, or was never read. */
	const OPEN = 'open';

	// ---------------------------------------------------------------------------------------
	// Months.
	// ---------------------------------------------------------------------------------------

	/**
	 * Whether a value is a month's key: a year and a month, such as 2026-11.
	 *
	 * @param mixed $value Any value.
	 * @return bool
	 */
	public static function is_month( $value ) {
		return is_string( $value ) && 1 === preg_match( '/^[0-9]{4}-(0[1-9]|1[0-2])\z/', $value );
	}

	/**
	 * The key of the month a moment falls in, in a time zone.
	 *
	 * @param int          $time A Unix time.
	 * @param DateTimeZone $zone The site's time zone.
	 * @return string
	 */
	public static function month_of( $time, $zone ) {
		$date = new DateTime( '@' . (int) $time );
		$date->setTimezone( $zone );
		return $date->format( 'Y-m' );
	}

	/**
	 * The key of the month before a month.
	 *
	 * @param string $month A month's key.
	 * @return string
	 */
	public static function month_before( $month ) {
		$year   = (int) substr( $month, 0, 4 );
		$number = (int) substr( $month, 5, 2 ) - 1;
		if ( $number < 1 ) {
			$number = 12;
			--$year;
		}
		return sprintf( '%04d-%02d', $year, $number );
	}

	/**
	 * A month and the months before it, newest first.
	 *
	 * @param string $latest The newest month's key.
	 * @param int    $count  How many months.
	 * @return string[]
	 */
	public static function months( $latest, $count ) {
		$months = array();
		$month  = $latest;
		for ( $i = 0; $i < $count; $i++ ) {
			$months[] = $month;
			$month    = self::month_before( $month );
		}
		return $months;
	}

	// ---------------------------------------------------------------------------------------
	// The log.
	// ---------------------------------------------------------------------------------------

	/**
	 * Whether a value is one of the four results.
	 *
	 * @param mixed $value Any value.
	 * @return bool
	 */
	private static function is_result( $value ) {
		return in_array( $value, array( self::PASSED, self::FAILED, self::UNCLEAR, self::OPEN ), true );
	}

	/**
	 * The log as it should be, from whatever was stored: only months, only re-tests with an id, newest month first.
	 *
	 * @param mixed $saved What the option held.
	 * @return array
	 */
	public static function clean( $saved ) {
		$log = array();
		if ( ! is_array( $saved ) ) {
			return $log;
		}
		foreach ( $saved as $month => $entries ) {
			if ( ! self::is_month( $month ) || ! is_array( $entries ) ) {
				continue;
			}
			$kept = array();
			foreach ( $entries as $entry ) {
				if ( ! is_array( $entry ) || ! isset( $entry['id'] ) || ! is_string( $entry['id'] ) || '' === $entry['id'] ) {
					continue;
				}
				$kept[] = array(
					'id'     => $entry['id'],
					'time'   => isset( $entry['time'] ) && is_numeric( $entry['time'] ) ? (int) $entry['time'] : 0,
					'result' => isset( $entry['result'] ) && self::is_result( $entry['result'] ) ? $entry['result'] : self::OPEN,
				);
			}
			if ( count( $kept ) > 0 ) {
				$log[ $month ] = $kept;
			}
		}
		krsort( $log, SORT_STRING );
		return $log;
	}

	/**
	 * The log without the months that are too old to keep.
	 *
	 * @param array  $log    The log.
	 * @param string $latest The current month's key: it and the twelve before it are kept.
	 * @return array
	 */
	public static function trim( $log, $latest ) {
		$window = self::months( $latest, self::KEPT_MONTHS );
		$oldest = $window[ self::KEPT_MONTHS - 1 ];
		$kept   = array();
		foreach ( self::clean( $log ) as $month => $entries ) {
			if ( strcmp( $month, $oldest ) >= 0 ) {
				$kept[ $month ] = $entries;
			}
		}
		return $kept;
	}

	/**
	 * The log with one more re-test, just started, under its month. Months too old to keep are dropped.
	 *
	 * @param array  $log      The log.
	 * @param string $month    The key of the month it was started in.
	 * @param string $check_id The check's id.
	 * @param int    $time     When it was started, a Unix time.
	 * @return array
	 */
	public static function record( $log, $month, $check_id, $time ) {
		$log = self::clean( $log );
		if ( ! self::is_month( $month ) || ! is_string( $check_id ) || '' === $check_id ) {
			return $log;
		}
		// One check is one re-test, however often it is told of.
		foreach ( $log as $entries ) {
			foreach ( $entries as $entry ) {
				if ( $entry['id'] === $check_id ) {
					return $log;
				}
			}
		}
		if ( ! isset( $log[ $month ] ) ) {
			$log[ $month ] = array();
		}
		$log[ $month ][] = array(
			'id'     => $check_id,
			'time'   => (int) $time,
			'result' => self::OPEN,
		);
		return self::trim( $log, $month );
	}

	/**
	 * What a check came to, as it was last read from the service.
	 *
	 * @param array $check A kept check: status, completed_runs (those with a verdict), passed_runs,
	 *                     not_completed_runs (those that ended without one) and total_runs.
	 * @return string One of the four results. Open while the check is queued or running.
	 */
	public static function result_of( $check ) {
		$status = is_array( $check ) && isset( $check['status'] ) ? $check['status'] : '';
		if ( 'completed' !== $status && 'cancelled' !== $status ) {
			return self::OPEN;
		}
		$number   = function ( $name ) use ( $check ) {
			return isset( $check[ $name ] ) && is_numeric( $check[ $name ] ) ? max( 0, (int) $check[ $name ] ) : 0;
		};
		$verdicts = $number( 'completed_runs' );
		$passed   = $number( 'passed_runs' );
		$total    = $number( 'total_runs' );
		if ( $verdicts > $passed ) {
			return self::FAILED;
		}
		if ( 'completed' === $status && $verdicts > 0 && 0 === $number( 'not_completed_runs' ) && $verdicts >= $total ) {
			return self::PASSED;
		}
		return self::UNCLEAR;
	}

	/**
	 * The log with the result of one of its re-tests filled in. A check that is not in the log (one
	 * started by hand, or one too old) changes nothing, and a result is never set back to open.
	 *
	 * @param array  $log      The log.
	 * @param string $check_id The check's id.
	 * @param string $result   Passed, failed or unclear.
	 * @return array
	 */
	public static function fill( $log, $check_id, $result ) {
		$log = self::clean( $log );
		if ( self::OPEN === $result || ! self::is_result( $result ) ) {
			return $log;
		}
		foreach ( $log as $month => $entries ) {
			foreach ( $entries as $index => $entry ) {
				if ( $entry['id'] === $check_id ) {
					$log[ $month ][ $index ]['result'] = $result;
				}
			}
		}
		return $log;
	}

	/**
	 * One month's counts.
	 *
	 * @param array  $log   The log.
	 * @param string $month The month's key.
	 * @return int[] started, and how many of those passed, failed, were unclear or are open. The four add up to started.
	 */
	public static function counts( $log, $month ) {
		$counts = array(
			'started'     => 0,
			self::PASSED  => 0,
			self::FAILED  => 0,
			self::UNCLEAR => 0,
			self::OPEN    => 0,
		);
		$log    = self::clean( $log );
		if ( ! isset( $log[ $month ] ) ) {
			return $counts;
		}
		foreach ( $log[ $month ] as $entry ) {
			++$counts['started'];
			++$counts[ $entry['result'] ];
		}
		return $counts;
	}

	/**
	 * The months a table of the count shows, newest first: the latest month and the one before it,
	 * then the months before those as far back as the oldest that has a re-test in it.
	 *
	 * @param array  $log    The log.
	 * @param string $latest The current month's key.
	 * @param int    $most   The most months to show: two at least.
	 * @return string[]
	 */
	public static function shown_months( $log, $latest, $most ) {
		$log    = self::clean( $log );
		$months = self::months( $latest, max( 2, (int) $most ) );
		$shown  = 2;
		foreach ( $months as $index => $month ) {
			if ( isset( $log[ $month ] ) ) {
				$shown = max( $shown, $index + 1 );
			}
		}
		return array_slice( $months, 0, $shown );
	}

	/**
	 * Whether the log holds any re-test at all.
	 *
	 * @param array $log The log.
	 * @return bool
	 */
	public static function has_any( $log ) {
		return count( self::clean( $log ) ) > 0;
	}

	// ---------------------------------------------------------------------------------------
	// The line for a report.
	// ---------------------------------------------------------------------------------------

	/**
	 * One month's counts as a line to paste into a report: how often the store was re-tested after
	 * updates, then one short sentence for each result that has a count. It says what was counted and
	 * what the re-tests found when they ran, and nothing about the store beyond that.
	 *
	 * @param string $label   The month as it is written, such as "November 2026".
	 * @param int[]  $counts  What counts() returned for the month.
	 * @param bool   $current Whether the month is still going.
	 * @return string
	 */
	public static function sentence( $label, $counts, $current ) {
		$count   = function ( $name ) use ( $counts ) {
			return isset( $counts[ $name ] ) ? max( 0, (int) $counts[ $name ] ) : 0;
		};
		$started = $count( 'started' );

		if ( 0 === $started ) {
			if ( $current ) {
				/* translators: %s: a month and its year, such as "December 2026". */
				return sprintf( __( 'So far in %s no re-test of the store with an AI shopping agent has been started after updates.', 'agentrypoint' ), $label );
			}
			/* translators: %s: a month and its year, such as "November 2026". */
			return sprintf( __( 'In %s no re-test of the store with an AI shopping agent was started after updates.', 'agentrypoint' ), $label );
		}

		if ( $current ) {
			/* translators: 1: a month and its year, such as "December 2026". 2: how many times. */
			$parts = array( sprintf( _n( 'So far in %1$s the store has been re-tested with an AI shopping agent after updates %2$d time.', 'So far in %1$s the store has been re-tested with an AI shopping agent after updates %2$d times.', $started, 'agentrypoint' ), $label, $started ) );
		} else {
			/* translators: 1: a month and its year, such as "November 2026". 2: how many times. */
			$parts = array( sprintf( _n( 'In %1$s the store was re-tested with an AI shopping agent after updates %2$d time.', 'In %1$s the store was re-tested with an AI shopping agent after updates %2$d times.', $started, 'agentrypoint' ), $label, $started ) );
		}

		$passed = $count( self::PASSED );
		if ( $passed > 0 ) {
			/* translators: %d: how many re-tests. */
			$parts[] = sprintf( _n( '%d re-test passed every run.', '%d re-tests passed every run.', $passed, 'agentrypoint' ), $passed );
		}
		$failed = $count( self::FAILED );
		if ( $failed > 0 ) {
			/* translators: %d: how many re-tests. */
			$parts[] = sprintf( _n( '%d re-test found a failure.', '%d re-tests found a failure.', $failed, 'agentrypoint' ), $failed );
		}
		$unclear = $count( self::UNCLEAR );
		if ( $unclear > 0 ) {
			/* translators: %d: how many re-tests. */
			$parts[] = sprintf( _n( '%d re-test ended without a full result.', '%d re-tests ended without a full result.', $unclear, 'agentrypoint' ), $unclear );
		}
		$open = $count( self::OPEN );
		if ( $open > 0 && $current ) {
			/* translators: %d: how many re-tests. */
			$parts[] = sprintf( _n( 'The result of %d re-test has not been read yet.', 'The results of %d re-tests have not been read yet.', $open, 'agentrypoint' ), $open );
		} elseif ( $open > 0 ) {
			/* translators: %d: how many re-tests. */
			$parts[] = sprintf( _n( 'The result of %d re-test was not read.', 'The results of %d re-tests were not read.', $open, 'agentrypoint' ), $open );
		}

		return implode( ' ', $parts );
	}
}
