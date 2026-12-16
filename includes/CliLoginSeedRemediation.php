<?php
/**
 * One-time remediation of the CLI device-grant switch the old activator seeded.
 *
 * Until 0.4.10 `Activator::activate()` ran
 * `add_option( 'acrossai_mcp_npm_login_enabled', 1 )`, so every site that ever
 * activated this plugin holds a truthy row. Dropping the seed fixes fresh
 * installs and nothing else: an upgrade does not re-run activation, no code
 * removes the row, and the REST gate added alongside it reads that row — so
 * the entire installed base kept the anonymous
 * `/auth/start` → phish → Application Password path. "The stored default is
 * now the absence of a row" was true only of sites that did not exist yet.
 *
 * ## The honest problem
 *
 * A `1` the old activator wrote and a `1` an operator deliberately saved in
 * Settings → AcrossAI → MCP are the SAME BYTE. `wp_options` keeps no
 * timestamp, no author and no provenance, so the stored value cannot answer
 * which one it is. Deleting it for everyone would silently revoke a feature
 * some operators chose and depend on; leaving it for everyone remediates
 * nobody. Neither is defensible on its own.
 *
 * ## What this does instead
 *
 * It asks the one question the database CAN answer: has this site ever
 * actually completed a CLI grant? `{prefix}acrossai_mcp_cli_auth_logs` holds a
 * row for every approval and every issued credential, and only two writers
 * exist — `Recorder::record_approved()` and `Recorder::record_success()`,
 * both reached only after a logged-in human clicked Approve on the consent
 * page. The retention sweep deletes only rows with `completed_at IS NULL`, so
 * a successful grant's row is permanent.
 *
 *   - NO completed grant → nothing on this site can break. The switch is
 *     deleted, returning the site to the documented default, and the operator
 *     is told in a dismissible notice with a link back to the setting.
 *   - A completed grant → the flow is in live use. The switch is LEFT ALONE —
 *     breaking a working CLI install from a security patch is its own
 *     incident — and the operator gets a notice explaining that the switch was
 *     on by default, what it exposes, and where to turn it off.
 *
 * Both branches end in a loud, dismissible notice, which is the part that
 * actually reaches an operator either way. See
 * `Admin\Partials\Notices::register_shared_notices()`.
 *
 * ## What this deliberately does NOT claim
 *
 * A completed grant is evidence of USE, not proof of INTENT: a phished
 * approval leaves the same row as a legitimate one. That is exactly why the
 * "kept" branch still raises a notice instead of staying quiet. This routine
 * narrows an unattended default; it does not audit a site, and the notice
 * tells the operator to review Users → Profile themselves.
 *
 * ## Shape
 *
 * Done-option-gated one-shot, like
 * {@see \AcrossAI_MCP_Manager\Includes\Database\OAuthDataMigration} and
 * {@see \AcrossAI_MCP_Manager\Includes\Database\Clients\Backfill}, and for the
 * same reason: a BerlinDB `$upgrades` callback never fires on the installs
 * that need it. The recorded outcome IS the done flag — one option, not two —
 * so a site is examined exactly once and an operator who re-enables the switch
 * afterwards is never second-guessed.
 *
 * @package    AcrossAI_MCP_Manager
 * @subpackage Includes
 * @since      0.4.11
 */

declare( strict_types = 1 );

namespace AcrossAI_MCP_Manager\Includes;

defined( 'ABSPATH' ) || exit;

/**
 * Examines the seeded CLI device-grant switch once per site.
 *
 * Constitution: static utility in the `A15` family (stateless, no singleton,
 * no hook registration of its own). Callers wire it; it never wires itself.
 *
 * @since 0.4.11
 */
final class CliLoginSeedRemediation {

	/**
	 * The operator switch this routine examines.
	 *
	 * @since 0.4.11
	 * @var   string
	 */
	public const SWITCH_OPTION = 'acrossai_mcp_npm_login_enabled';

	/**
	 * Outcome of the one and only examination. Presence IS the done flag.
	 *
	 * Deleting it re-examines the site, which is the documented recovery
	 * action — and the reason the examination must never run twice on its own:
	 * once an operator has seen the notice, a later `1` is THEIR `1`.
	 *
	 * @since 0.4.11
	 * @var   string
	 */
	public const STATE_OPTION = 'acrossai_mcp_cli_login_seed_audit';

	/**
	 * Nothing to remediate — the switch was already off or absent.
	 *
	 * @since 0.4.11
	 * @var   string
	 */
	public const STATE_NOTHING_TO_DO = 'none';

	/**
	 * The switch was on, no grant was ever completed, the row was deleted.
	 *
	 * @since 0.4.11
	 * @var   string
	 */
	public const STATE_DISABLED = 'disabled';

	/**
	 * The switch was on and the flow is in live use, so it was left on.
	 *
	 * @since 0.4.11
	 * @var   string
	 */
	public const STATE_KEPT = 'kept';

	/**
	 * Examine this site once and record what was decided.
	 *
	 * Best-effort on the evidence query only: this runs on `admin_init` and a
	 * database hiccup must not break wp-admin. A failed count is NOT treated
	 * as "no evidence" — an unreadable log is not an unused one, and deleting
	 * an operator's switch on the strength of a failed query is the one
	 * outcome that cannot be undone from a notice.
	 *
	 * @since  0.4.11
	 * @return string One of the STATE_* constants.
	 */
	public static function maybe_run(): string {
		$recorded = (string) get_option( self::STATE_OPTION, '' );
		if ( '' !== $recorded ) {
			return $recorded;
		}

		if ( ! (bool) get_option( self::SWITCH_OPTION, false ) ) {
			return self::record( self::STATE_NOTHING_TO_DO );
		}

		if ( self::has_completed_grant() ) {
			return self::record( self::STATE_KEPT );
		}

		// Deleted rather than set to `0`: the documented default is the absence
		// of a row, and a stored `0` would read as a choice the operator never
		// made.
		delete_option( self::SWITCH_OPTION );

		return self::record( self::STATE_DISABLED );
	}

	/**
	 * What the one examination decided, or `''` before it has run.
	 *
	 * @since  0.4.11
	 * @return string One of the STATE_* constants, or `''`.
	 */
	public static function state(): string {
		return (string) get_option( self::STATE_OPTION, '' );
	}

	/**
	 * Has a CLI grant ever been carried through to a credential here?
	 *
	 * `completed_at IS NOT NULL` is the durable half of the log: the retention
	 * sweep in `CliAuthLog\Query::delete_expired_oauth_codes()` deletes only
	 * rows that never completed, so a site that issued a credential years ago
	 * still answers yes.
	 *
	 * Raw SQL rather than the BerlinDB Query for the reason
	 * `Clients\Backfill` uses it: this may run before the table exists on a
	 * drifted install, and a missing table must answer "unknown", never
	 * "none".
	 *
	 * @since  0.4.11
	 * @return bool True when a completed grant exists, or when the log cannot
	 *              be read (fail-safe: never destroy state on a failed read).
	 */
	private static function has_completed_grant(): bool {
		global $wpdb;

		$table = $wpdb->prefix . 'acrossai_mcp_cli_auth_logs';

		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$exists = (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );

			if ( '' === $exists ) {
				// No table means no history to lose, so this is the one
				// "cannot read" case that is safe to treat as "no grant".
				return false;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$count = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE completed_at IS NOT NULL',
					$table
				)
			);
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Runs on admin_init and must not break wp-admin.
			error_log( '[acrossai-mcp] CliLoginSeedRemediation evidence query failed: ' . $e->getMessage() );
			return true;
		}

		if ( null === $count ) {
			// Query failed. Keep the switch; the notice still fires.
			return true;
		}

		return (int) $count > 0;
	}

	/**
	 * Persist the outcome and hand it back.
	 *
	 * Not autoloaded: read by one `admin_init` one-shot and by the notice
	 * builder, both admin-side.
	 *
	 * @since  0.4.11
	 * @param  string $state One of the STATE_* constants.
	 * @return string The same state.
	 */
	private static function record( string $state ): string {
		update_option( self::STATE_OPTION, $state, false );

		return $state;
	}
}
