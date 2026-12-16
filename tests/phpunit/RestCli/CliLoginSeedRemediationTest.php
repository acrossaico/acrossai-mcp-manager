<?php
/**
 * The seeded CLI device-grant switch has to be remediated on sites that
 * already exist, not only on sites that do not exist yet.
 *
 * Dropping `add_option( 'acrossai_mcp_npm_login_enabled', 1 )` from the
 * activator closed the hole for FRESH installs and nothing else: an upgrade
 * never re-runs activation, no code removed the row, and the REST gate added
 * in the same commit reads that row — so every site that activated <= 0.4.10
 * kept the anonymous `/auth/start` → phish → Application Password path. That
 * is the bypass `CliLoginKillSwitchTest` cannot see: its
 * `test_activated_site_stores_no_enabled_row` observes a harness that has only
 * ever run the NEW activator.
 *
 * These tests start from the state an upgraded site is actually in — the
 * seeded `1` present, no examination recorded — and assert what happens to it.
 *
 * @package AcrossAI_MCP_Manager\Tests\RestCli
 */

namespace AcrossAI_MCP_Manager\Tests\RestCli;

use AcrossAI_MCP_Manager\Admin\Partials\Notices;
use AcrossAI_MCP_Manager\Includes\CliLoginSeedRemediation;
use AcrossAI_MCP_Manager\Includes\Database\CliAuthLog\Recorder;
use AcrossAI_MCP_Manager\Includes\REST\CliController;
use WP_REST_Request;
use WP_UnitTestCase;

class CliLoginSeedRemediationTest extends WP_UnitTestCase {

	/**
	 * Put the site in the state a pre-0.4.11 activation left behind.
	 *
	 * `DELETE`, never `TRUNCATE`: MySQL commits implicitly around a TRUNCATE,
	 * which would drop WP_UnitTestCase's per-test transaction and leak this
	 * fixture into every later test in the process.
	 */
	private function become_an_upgraded_site(): void {
		global $wpdb;

		update_option( 'acrossai_mcp_npm_login_enabled', 1 );
		delete_option( CliLoginSeedRemediation::STATE_OPTION );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DELETE FROM `{$wpdb->prefix}acrossai_mcp_cli_auth_logs`" );
	}

	/**
	 * Dispatch through the REST server so the permission callback runs.
	 *
	 * @param  string $route  Route below the CLI namespace.
	 * @param  array  $params Body params.
	 * @return \WP_REST_Response
	 */
	private function dispatch( string $route, array $params ) {
		$req = new WP_REST_Request( 'POST', '/' . CliController::REST_NAMESPACE . $route );
		$req->set_header( 'Content-Type', 'application/json' );
		foreach ( $params as $k => $v ) {
			$req->set_param( $k, $v );
		}
		return rest_do_request( $req );
	}

	/**
	 * The whole point: an upgraded site is remediated, and the anonymous
	 * credential path closes behind it.
	 *
	 * Before this routine existed the assertions below read 1, '' and 200 —
	 * the seeded switch survived the upgrade untouched.
	 */
	public function test_upgraded_site_with_no_completed_grant_is_switched_off(): void {
		$this->become_an_upgraded_site();

		$this->assertSame(
			CliLoginSeedRemediation::STATE_DISABLED,
			CliLoginSeedRemediation::maybe_run()
		);

		$this->assertFalse(
			get_option( 'acrossai_mcp_npm_login_enabled', false ),
			'A seeded switch with no history of use must be removed, not left for the REST gate to honour.'
		);

		$resp = $this->dispatch( '/auth/start', array( 'server_id' => 'srv-upgraded' ) );

		$this->assertSame( 404, $resp->get_status() );
		$this->assertSame( 'rest_no_route', $resp->get_data()['code'] );
	}

	/**
	 * A site that genuinely uses the flow keeps it.
	 *
	 * A value the old activator wrote and a value an operator saved are the
	 * same byte, so intent cannot be read back. What CAN be read back is
	 * whether a grant was ever carried through to a credential — and breaking
	 * a working CLI install from a security patch is its own incident.
	 */
	public function test_upgraded_site_with_a_completed_grant_keeps_the_switch(): void {
		$this->become_an_upgraded_site();

		$user_id = (int) self::factory()->user->create();
		Recorder::record_success( $user_id, 'srv-in-use', hash( 'sha256', 'used' ), 'uuid-in-use' );

		$this->assertSame(
			CliLoginSeedRemediation::STATE_KEPT,
			CliLoginSeedRemediation::maybe_run()
		);

		$this->assertTrue(
			(bool) get_option( 'acrossai_mcp_npm_login_enabled', false ),
			'A live CLI install must not be cut off by an upgrade.'
		);

		$resp = $this->dispatch( '/auth/start', array( 'server_id' => 'srv-in-use' ) );

		$this->assertSame( 200, $resp->get_status() );
	}

	/**
	 * Examined once, then never again.
	 *
	 * Once the operator has been told, a later `1` is THEIR `1` — a second
	 * pass would silently undo a deliberate choice, which is the one outcome
	 * no notice can make right.
	 */
	public function test_the_examination_never_second_guesses_the_operator(): void {
		$this->become_an_upgraded_site();

		$this->assertSame( CliLoginSeedRemediation::STATE_DISABLED, CliLoginSeedRemediation::maybe_run() );

		// The operator reads the notice and turns it back on.
		update_option( 'acrossai_mcp_npm_login_enabled', 1 );

		$this->assertSame(
			CliLoginSeedRemediation::STATE_DISABLED,
			CliLoginSeedRemediation::maybe_run(),
			'The recorded outcome IS the done flag — re-running must be a no-op.'
		);
		$this->assertTrue( (bool) get_option( 'acrossai_mcp_npm_login_enabled', false ) );
	}

	/**
	 * A fresh install has nothing to remediate and must not be reported as if
	 * it had.
	 */
	public function test_fresh_install_records_nothing_to_do(): void {
		delete_option( 'acrossai_mcp_npm_login_enabled' );
		delete_option( CliLoginSeedRemediation::STATE_OPTION );

		$this->assertSame( CliLoginSeedRemediation::STATE_NOTHING_TO_DO, CliLoginSeedRemediation::maybe_run() );
		$this->assertFalse( get_option( 'acrossai_mcp_npm_login_enabled', false ) );
	}

	/**
	 * Both outcomes reach the operator.
	 *
	 * A setting that changes under an operator with no explanation is an
	 * unexplained regression, and a setting left on because it is in use is
	 * still a risk the operator has never been told about. Neither branch is
	 * allowed to be silent.
	 */
	public function test_each_outcome_raises_its_own_admin_notice(): void {
		$this->become_an_upgraded_site();
		CliLoginSeedRemediation::maybe_run();

		$ids = wp_list_pluck( Notices::instance()->register_shared_notices( array() ), 'id' );
		$this->assertContains( 'acrossai_mcp_manager_cli_login_switched_off', $ids );

		$this->become_an_upgraded_site();
		Recorder::record_success(
			(int) self::factory()->user->create(),
			'srv-in-use',
			hash( 'sha256', 'used-notice' ),
			'uuid-in-use-notice'
		);
		CliLoginSeedRemediation::maybe_run();

		$ids = wp_list_pluck( Notices::instance()->register_shared_notices( array() ), 'id' );
		$this->assertContains( 'acrossai_mcp_manager_cli_login_seeded_on', $ids );
	}

	/**
	 * The routine has to be WIRED, not merely written.
	 *
	 * Asserted as source for the reason `CliLoginKillSwitchTest` gives for its
	 * own activator assertion: activation already ran at bootstrap and
	 * `admin_init` never fires under PHPUnit, so no behavioural assertion can
	 * observe either call site. An unwired one-shot remediates exactly as many
	 * sites as no one-shot at all.
	 */
	public function test_both_upgrade_paths_run_the_remediation(): void {
		$root = dirname( __DIR__, 3 );

		$this->assertStringContainsString(
			'CliLoginSeedRemediation::maybe_run()',
			(string) file_get_contents( $root . '/includes/Activator.php' ),
			'Reactivation must remediate the seeded switch.'
		);

		$this->assertStringContainsString(
			'CliLoginSeedRemediation::maybe_run()',
			(string) file_get_contents( $root . '/includes/Main.php' ),
			'An in-place update never fires activation hooks — admin_init is the only path left.'
		);
	}
}
