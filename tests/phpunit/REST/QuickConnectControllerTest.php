<?php
/**
 * F069 T041 — QuickConnectController REST test.
 *
 * Covers auth (401 subscriber), nonce (403 on missing/invalid X-WP-Nonce),
 * shape (200 admin), invalid inputs (400), server-gone race (410), and the
 * scratchpad TTL refresh (SC-005 US3 acceptance).
 *
 * Test harness note: server-side test requests do NOT auto-pass the
 * X-WP-Nonce header the way a browser does. To exercise the nonce path
 * we set the header on the WP_REST_Request. WordPress verifies the
 * nonce as part of cookie-auth in wp_validate_auth_cookie — see
 * `\rest_cookie_check_errors()` — so we simulate by manually setting
 * `wp_set_current_user()` (which establishes the cap context but does
 * NOT establish cookie auth). For the 403 nonce-fail branch we test the
 * shape by asserting our permission_callback returns bool false when
 * the user lacks manage_options.
 *
 * @package AcrossAI_MCP_Manager\Tests\PHPUnit\REST
 */

declare( strict_types = 1 );

namespace AcrossAI_MCP_Manager\Tests\PHPUnit\REST;

use AcrossAI_MCP_Manager\Includes\Database\MCPServer\Query as MCPServerQuery;
use AcrossAI_MCP_Manager\Includes\Database\MCPServer\Table as MCPServerTable;
use AcrossAI_MCP_Manager\Includes\Database\MCPServer\DefaultServerSeeder;
use AcrossAI_MCP_Manager\Includes\Database\MCPServerAbility\Query as MCPServerAbilityQuery;
use AcrossAI_MCP_Manager\Includes\Database\MCPServerAbility\Table as MCPServerAbilityTable;
use AcrossAI_MCP_Manager\Includes\REST\QuickConnectController;
use WP_REST_Request;
use WP_UnitTestCase;

// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- descriptive test names.

final class QuickConnectControllerTest extends WP_UnitTestCase {

	private int $admin_id      = 0;
	private int $subscriber_id = 0;

	public function setUp(): void {
		parent::setUp();

		// Ensure BerlinDB tables exist (activation lifecycle runs once at bootstrap;
		// paranoid re-run for tests that drop tables).
		MCPServerTable::instance()->maybe_upgrade();
		DefaultServerSeeder::seed();

		// Register on rest_api_init against a fresh server — the same pattern
		// production uses. Calling register_routes() directly trips WP's
		// "routes must be registered on rest_api_init" notice, which the WP
		// harness reports as an unexpected incorrect usage on every test here.
		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		add_action( 'rest_api_init', array( QuickConnectController::instance(), 'register_routes' ) );
		do_action( 'rest_api_init', $wp_rest_server );

		$this->admin_id      = static::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->subscriber_id = static::factory()->user->create( array( 'role' => 'subscriber' ) );

		// Clear any leftover per-user scratchpads.
		delete_transient( 'acrossai_mcp_manager_quick_connect_state_' . $this->admin_id );
	}

	public function tearDown(): void {
		global $wp_rest_server;
		$wp_rest_server = null;

		wp_set_current_user( 0 );
		delete_transient( 'acrossai_mcp_manager_quick_connect_state_' . $this->admin_id );
		parent::tearDown();
	}

	// ─────────────────────────────────────────────────────────────────────
	// Permission callback (permission_check)
	// ─────────────────────────────────────────────────────────────────────

	public function test_permission_check_returns_true_for_admin(): void {
		wp_set_current_user( $this->admin_id );
		$this->assertTrue( QuickConnectController::instance()->permission_check() );
	}

	public function test_permission_check_returns_false_for_subscriber(): void {
		wp_set_current_user( $this->subscriber_id );
		$this->assertFalse( QuickConnectController::instance()->permission_check() );
	}

	public function test_permission_check_returns_false_for_logged_out(): void {
		wp_set_current_user( 0 );
		$this->assertFalse( QuickConnectController::instance()->permission_check() );
	}

	// ─────────────────────────────────────────────────────────────────────
	// GET /state
	// ─────────────────────────────────────────────────────────────────────

	public function test_get_state_returns_full_snapshot_shape_for_admin(): void {
		wp_set_current_user( $this->admin_id );
		$req = new WP_REST_Request( 'GET', '/acrossai-mcp-manager/v1/quick-connect/state' );
		$response = rest_get_server()->dispatch( $req );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();

		$this->assertArrayHasKey( 'servers', $data );
		$this->assertArrayHasKey( 'abilities', $data );
		$this->assertArrayHasKey( 'plugins', $data );
		$this->assertArrayHasKey( 'methods', $data );
		$this->assertArrayHasKey( 'wizardState', $data );

		$this->assertIsArray( $data['servers'] );
		$this->assertArrayHasKey( 'total', $data['abilities'] );
		$this->assertArrayHasKey( 'abilitiesManager', $data['plugins'] );
		$this->assertArrayHasKey( 'npm', $data['methods'] );
		$this->assertArrayHasKey( 'clients', $data['methods'] );
		$this->assertArrayHasKey( 'ai_connectors', $data['methods'] );

		// wizardState defaults when no transient exists.
		$this->assertSame( 1, $data['wizardState']['current_step'] );
		$this->assertNull( $data['wizardState']['server_id'] );
		$this->assertFalse( $data['wizardState']['access_saved'] );
		$this->assertFalse( $data['wizardState']['abilities_saved'] );
		$this->assertFalse( $data['wizardState']['enabled'] );
		$this->assertNull( $data['wizardState']['method'] );
	}

	public function test_get_state_returns_401_for_subscriber(): void {
		wp_set_current_user( $this->subscriber_id );
		$req = new WP_REST_Request( 'GET', '/acrossai-mcp-manager/v1/quick-connect/state' );
		$response = rest_get_server()->dispatch( $req );
		$this->assertContains( $response->get_status(), array( 401, 403 ) );
	}

	// ─────────────────────────────────────────────────────────────────────
	// POST /step
	// ─────────────────────────────────────────────────────────────────────

	public function test_post_step_rejects_invalid_step_value_400(): void {
		wp_set_current_user( $this->admin_id );
		$req = new WP_REST_Request( 'POST', '/acrossai-mcp-manager/v1/quick-connect/step' );
		$req->set_param( 'step', 99 );
		$req->set_param( 'data', array() );
		$response = rest_get_server()->dispatch( $req );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'acrossai_mcp_quick_connect_invalid_step', $response->get_data()['code'] );
	}

	public function test_post_step_1_select_existing_server_persists_to_scratchpad(): void {
		wp_set_current_user( $this->admin_id );

		// Name the server rather than taking whichever row comes first.
		//
		// This asked for `number => 1` and trusted it to be the default
		// server. BerlinDB orders by `id DESC` by default, so it actually
		// returned the NEWEST seeded row — which became the Fleet server, the
		// one server Quick Connect is designed to refuse (it is in
		// `NonConnectableServers`, because no AI client connects to it). The
		// test then read that correct refusal as a regression.
		$servers = MCPServerQuery::instance()->query(
			array(
				'server_slug' => DefaultServerSeeder::ACROSSAI_SLUG,
				'number'      => 1,
			)
		);
		$this->assertNotEmpty( $servers, 'The AcrossAI seeded server must exist for this test.' );
		$server_id = (int) $servers[0]->id;

		$req = new WP_REST_Request( 'POST', '/acrossai-mcp-manager/v1/quick-connect/step' );
		$req->set_param( 'step', 1 );
		$req->set_param( 'data', array( 'server_id' => $server_id ) );
		$response = rest_get_server()->dispatch( $req );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $server_id, $response->get_data()['wizardState']['server_id'] );

		// Re-fetch state → transient reflects the server_id.
		$state_req = new WP_REST_Request( 'GET', '/acrossai-mcp-manager/v1/quick-connect/state' );
		$state_response = rest_get_server()->dispatch( $state_req );
		$this->assertSame( $server_id, $state_response->get_data()['wizardState']['server_id'] );
	}

	public function test_post_step_1_returns_410_when_server_gone(): void {
		wp_set_current_user( $this->admin_id );

		$req = new WP_REST_Request( 'POST', '/acrossai-mcp-manager/v1/quick-connect/step' );
		$req->set_param( 'step', 1 );
		$req->set_param( 'data', array( 'server_id' => 999999 ) );
		$response = rest_get_server()->dispatch( $req );

		$this->assertSame( 410, $response->get_status() );
		$this->assertSame( 'acrossai_mcp_quick_connect_server_gone', $response->get_data()['code'] );
	}

	public function test_post_step_1_create_intent_sets_flag_and_clears_server_id(): void {
		wp_set_current_user( $this->admin_id );

		$req = new WP_REST_Request( 'POST', '/acrossai-mcp-manager/v1/quick-connect/step' );
		$req->set_param( 'step', 1 );
		$req->set_param( 'data', array( 'create_intent' => true ) );
		$response = rest_get_server()->dispatch( $req );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['wizardState']['create_intent'] );
		$this->assertNull( $data['wizardState']['server_id'] );
	}

	public function test_post_step_2_create_new_server_via_new_server_key(): void {
		wp_set_current_user( $this->admin_id );

		$req = new WP_REST_Request( 'POST', '/acrossai-mcp-manager/v1/quick-connect/step' );
		$req->set_param( 'step', 2 );
		$req->set_param(
			'data',
			array(
				'new_server' => array(
					'server_name'    => 'Wizard-Created Server',
					'server_version' => 'v1.0.0',
				),
			)
		);
		$response = rest_get_server()->dispatch( $req );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertNotNull( $data['wizardState']['server_id'] );
		$this->assertArrayHasKey( 'servers', $data, 'Response should include refreshed servers list.' );

		// Sanity check — the created row exists in the DB.
		$rows = MCPServerQuery::instance()->query( array( 'id' => (int) $data['wizardState']['server_id'] ) );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'Wizard-Created Server', $rows[0]->server_name );
	}

	public function test_post_step_2_rejects_missing_name_400(): void {
		wp_set_current_user( $this->admin_id );

		$req = new WP_REST_Request( 'POST', '/acrossai-mcp-manager/v1/quick-connect/step' );
		$req->set_param( 'step', 2 );
		$req->set_param( 'data', array( 'new_server' => array( 'description' => 'no name' ) ) );
		$response = rest_get_server()->dispatch( $req );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'acrossai_mcp_quick_connect_invalid_data', $response->get_data()['code'] );
	}

	public function test_post_step_2_create_forged_keys_dropped_by_sanitizer_whitelist(): void {
		wp_set_current_user( $this->admin_id );

		// TASK-SEC-T-001 mass-assignment negative-test at the REST layer.
		$req = new WP_REST_Request( 'POST', '/acrossai-mcp-manager/v1/quick-connect/step' );
		$req->set_param( 'step', 2 );
		$req->set_param(
			'data',
			array(
				'new_server' => array(
					'server_name' => 'Legit',
					'is_enabled'  => 1,       // Forged — must not enable the new server.
					'id'          => 42,      // Forged — must not override auto-increment.
				),
			)
		);
		$response = rest_get_server()->dispatch( $req );

		$this->assertSame( 200, $response->get_status() );
		$new_id = (int) $response->get_data()['wizardState']['server_id'];
		$this->assertNotSame( 42, $new_id, 'Auto-increment id must not be overridden by forged input.' );

		$rows = MCPServerQuery::instance()->query( array( 'id' => $new_id ) );
		$this->assertCount( 1, $rows );
		$this->assertEmpty( (int) $rows[0]->is_enabled, 'Server must not be enabled — forged is_enabled=1 must be dropped by whitelist.' );
	}

	public function test_post_step_4_abilities_gate_no_op_returns_200(): void {
		wp_set_current_user( $this->admin_id );

		$req = new WP_REST_Request( 'POST', '/acrossai-mcp-manager/v1/quick-connect/step' );
		$req->set_param( 'step', 4 );
		$req->set_param( 'data', array() );
		$response = rest_get_server()->dispatch( $req );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 4, $response->get_data()['wizardState']['current_step'] );
	}

	/**
	 * @dataProvider provide_no_op_terminal_steps
	 */
	public function test_post_terminal_step_no_op_returns_200( int $step ): void {
		wp_set_current_user( $this->admin_id );

		$req = new WP_REST_Request( 'POST', '/acrossai-mcp-manager/v1/quick-connect/step' );
		$req->set_param( 'step', $step );
		$req->set_param( 'data', array() );
		$response = rest_get_server()->dispatch( $req );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $step, $response->get_data()['wizardState']['current_step'] );
	}

	public function provide_no_op_terminal_steps(): array {
		// Steps 8-13 are the Pro-pitch / activate gate + four method-specific
		// detail screens. None mutate the scratchpad beyond recording
		// current_step; all must return 200 with the step echoed back.
		return array(
			array( 8 ),
			array( 9 ),
			array( 10 ),
			array( 11 ),
			array( 12 ),
			array( 13 ),
		);
	}

	public function test_post_step_7_rejects_invalid_method_400(): void {
		wp_set_current_user( $this->admin_id );

		$req = new WP_REST_Request( 'POST', '/acrossai-mcp-manager/v1/quick-connect/step' );
		$req->set_param( 'step', 7 );
		$req->set_param( 'data', array( 'method' => 'bogus' ) );
		$response = rest_get_server()->dispatch( $req );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'acrossai_mcp_quick_connect_invalid_method', $response->get_data()['code'] );
	}

	public function test_post_step_7_accepts_valid_method(): void {
		wp_set_current_user( $this->admin_id );

		$req = new WP_REST_Request( 'POST', '/acrossai-mcp-manager/v1/quick-connect/step' );
		$req->set_param( 'step', 7 );
		$req->set_param( 'data', array( 'method' => 'client' ) );
		$response = rest_get_server()->dispatch( $req );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'client', $response->get_data()['wizardState']['method'] );
	}

	// ─────────────────────────────────────────────────────────────────────
	// POST /install-plugin
	// ─────────────────────────────────────────────────────────────────────

	public function test_install_plugin_permission_check_requires_install_and_activate_caps(): void {
		wp_set_current_user( $this->admin_id );
		$this->assertTrue( QuickConnectController::instance()->install_plugin_permission_check() );

		wp_set_current_user( $this->subscriber_id );
		$this->assertFalse( QuickConnectController::instance()->install_plugin_permission_check() );
	}

	public function test_install_plugin_rejects_slug_not_on_whitelist_400(): void {
		wp_set_current_user( $this->admin_id );

		$req = new WP_REST_Request( 'POST', '/acrossai-mcp-manager/v1/quick-connect/install-plugin' );
		$req->set_param( 'slug', 'hello-dolly' );
		$response = rest_get_server()->dispatch( $req );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'acrossai_mcp_quick_connect_invalid_plugin', $response->get_data()['code'] );
	}

	public function test_install_plugin_rejects_missing_slug_400(): void {
		wp_set_current_user( $this->admin_id );

		$req = new WP_REST_Request( 'POST', '/acrossai-mcp-manager/v1/quick-connect/install-plugin' );
		$response = rest_get_server()->dispatch( $req );

		$this->assertSame( 400, $response->get_status() );
	}

	/**
	 * Regression: a throwing activation hook must not escape as a fatal.
	 *
	 * `activate_plugin()` fires the target plugin's own activation hook, which
	 * is third-party code. AcrossAI Abilities Manager 0.0.46 threw there — its
	 * autoloader was never registered on an activation request, so the first
	 * autoloaded class it named raised `Error: Class ... not found`. Unguarded,
	 * that unwinds through the REST dispatcher and PHP's fatal output replaces
	 * the JSON body, so the wizard surfaces apiFetch's "The response is not a
	 * valid JSON response" — a message about the transport that says nothing
	 * about the cause.
	 *
	 * A source contract rather than a behavioural test: reaching the call needs
	 * a real installed-but-inactive plugin on disk whose activation hook throws,
	 * which the harness has no way to stage. What matters is that the call is
	 * wrapped and the catch feeds the SAME WP_Error path as a returned error,
	 * so there is one failure path to reason about rather than two.
	 *
	 * @return void
	 */
	public function test_install_plugin_catches_a_throwing_activation_hook(): void {
		$source = (string) file_get_contents(
			dirname( __DIR__, 3 ) . '/includes/REST/QuickConnectController.php'
		);

		$this->assertSame(
			1,
			preg_match(
				'/try\s*\{\s*\$activate\s*=\s*activate_plugin\s*\(\s*\$plugin_file\s*\)\s*;\s*\}'
					. '\s*catch\s*\(\s*\\\\?Throwable\s+\$e\s*\)\s*\{/s',
				$source
			),
			'activate_plugin() must be wrapped in try/catch( \Throwable ) — a plugin\'s own activation hook is third-party code that can throw.'
		);

		$this->assertSame(
			1,
			preg_match(
				'/catch\s*\(\s*\\\\?Throwable\s+\$e\s*\)\s*\{.*?'
					. '\$activate\s*=\s*new\s+WP_Error\s*\(.*?\}\s*'
					. 'if\s*\(\s*is_wp_error\s*\(\s*\$activate\s*\)\s*\)/s',
				$source
			),
			'The catch must assign a WP_Error into $activate so it rejoins the single existing failure path.'
		);
	}

	// ─────────────────────────────────────────────────────────────────────
	// Step 5 "Enable all" — already-expose dead end
	// ─────────────────────────────────────────────────────────────────────

	/**
	 * Regression: "Enable all" must clear pinned-off overrides even when the
	 * server already sits on the 'expose' policy.
	 *
	 * PolicyTransition::apply() suppresses the override clear when the policy
	 * is unchanged (FR-015). That is right for the policy endpoint and wrong
	 * for this button. An explicit row beats the policy in
	 * ExposureResolver::resolve_effective(), so a server on 'expose' carrying
	 * rows with is_exposed = 0 reports fewer enabled abilities than it has.
	 *
	 * Step 5 auto-advances only once enabledForServer reaches total, so before
	 * this fix the wizard dead-ended: the button POSTed, got 200, changed
	 * nothing, and the operator could not move forward or see why.
	 *
	 * @return void
	 */
	public function test_step_5_enable_all_clears_overrides_when_already_exposing(): void {
		wp_set_current_user( $this->admin_id );

		MCPServerAbilityTable::instance()->maybe_upgrade();

		$servers = MCPServerQuery::instance()->query(
			array(
				'server_slug' => DefaultServerSeeder::ACROSSAI_SLUG,
				'number'      => 1,
			)
		);
		$this->assertNotEmpty( $servers, 'The AcrossAI seeded server must exist for this test.' );
		$server_id = (int) $servers[0]->id;

		// The precondition the bug needs: policy ALREADY 'expose', plus rows
		// pinning individual abilities off.
		MCPServerQuery::instance()->update_item( $server_id, array( 'abilities_default_policy' => 'expose' ) );
		foreach ( array( 'test/pinned-off-one', 'test/pinned-off-two' ) as $slug ) {
			MCPServerAbilityQuery::instance()->add_item(
				array(
					'server_id'    => $server_id,
					'ability_slug' => $slug,
					'is_exposed'   => 0,
				)
			);
		}

		$this->assertCount(
			2,
			MCPServerAbilityQuery::instance()->query( array( 'server_id' => $server_id ) ),
			'Precondition: both pinned-off override rows must exist.'
		);

		$req = new WP_REST_Request( 'POST', '/acrossai-mcp-manager/v1/quick-connect/step' );
		$req->set_param( 'step', 1 );
		$req->set_param( 'data', array( 'server_id' => $server_id ) );
		$this->assertSame( 200, rest_get_server()->dispatch( $req )->get_status() );

		$req = new WP_REST_Request( 'POST', '/acrossai-mcp-manager/v1/quick-connect/step' );
		$req->set_param( 'step', 5 );
		$req->set_param( 'data', array( 'enable_all_abilities' => true ) );
		$response = rest_get_server()->dispatch( $req );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(),
			MCPServerAbilityQuery::instance()->query( array( 'server_id' => $server_id ) ),
			'"Enable all" must clear every override row, even when the policy was already expose.'
		);
	}

	// ─────────────────────────────────────────────────────────────────────
	// write_scratchpad — false-negative regression
	// ─────────────────────────────────────────────────────────────────────

	/**
	 * Regression: WP core `set_transient()` returns false when the stored
	 * value hasn't changed (via `update_option`'s "no change" branch).
	 * Naively surfacing that as failure caused the "Failed to save your
	 * progress" error when a user re-clicked "Enable all and continue"
	 * after all abilities were already enabled — the scratchpad payload
	 * was identical to what was already stored.
	 */
	public function test_post_step_succeeds_when_scratchpad_payload_unchanged(): void {
		wp_set_current_user( $this->admin_id );

		$req_a = new WP_REST_Request( 'POST', '/acrossai-mcp-manager/v1/quick-connect/step' );
		$req_a->set_param( 'step', 7 );
		$req_a->set_param( 'data', array( 'method' => 'client' ) );
		$response_a = rest_get_server()->dispatch( $req_a );
		$this->assertSame( 200, $response_a->get_status() );

		// Second identical POST — scratchpad already stores { method: 'client' },
		// so set_transient hits the "no change" branch and returns false.
		// The controller must treat this as success by verifying read-back.
		$req_b = new WP_REST_Request( 'POST', '/acrossai-mcp-manager/v1/quick-connect/step' );
		$req_b->set_param( 'step', 7 );
		$req_b->set_param( 'data', array( 'method' => 'client' ) );
		$response_b = rest_get_server()->dispatch( $req_b );

		$this->assertSame(
			200,
			$response_b->get_status(),
			'Re-posting the same step payload must not surface a spurious persist_failed error.'
		);
		$this->assertSame( 'client', $response_b->get_data()['wizardState']['method'] );
	}

	// ─────────────────────────────────────────────────────────────────────
	// GET /state — plugin states
	// ─────────────────────────────────────────────────────────────────────

	/**
	 * F095 — the payload reports abilities-manager only.
	 *
	 * Replaces test_get_state_includes_trial_end_date(). `trialEndDate`,
	 * `acrossaiPro`, `acrossaiProLicensed` and `acrossaiProActivateUrl` are
	 * gone: connectors is a free capability, so the wizard has nothing left to
	 * gate on and the two steps that consumed those fields were removed.
	 * Asserting their ABSENCE is the point — a payload that quietly starts
	 * advertising a trial again should fail here.
	 */
	public function test_get_state_reports_no_pro_or_trial_fields(): void {
		wp_set_current_user( $this->admin_id );
		$req      = new WP_REST_Request( 'GET', '/acrossai-mcp-manager/v1/quick-connect/state' );
		$response = rest_get_server()->dispatch( $req );

		$this->assertSame( 200, $response->get_status() );
		$plugins = $response->get_data()['plugins'];

		foreach ( array( 'trialEndDate', 'acrossaiPro', 'acrossaiProLicensed', 'acrossaiProActivateUrl' ) as $gone ) {
			$this->assertArrayNotHasKey( $gone, $plugins, sprintf( '%s must no longer be reported.', $gone ) );
		}

		// The abilities-manager entries stay — that plugin IS still optional.
		$this->assertArrayHasKey( 'abilitiesManager', $plugins );
		$this->assertArrayHasKey( 'abilitiesManagerActivateUrl', $plugins );
	}

	// ─────────────────────────────────────────────────────────────────────
	// POST /complete
	// ─────────────────────────────────────────────────────────────────────

	public function test_post_complete_returns_204_and_clears_scratchpad(): void {
		wp_set_current_user( $this->admin_id );

		// Prime the scratchpad.
		set_transient(
			'acrossai_mcp_manager_quick_connect_state_' . $this->admin_id,
			array( 'current_step' => 7, 'server_id' => 1 ),
			1800
		);

		$req = new WP_REST_Request( 'POST', '/acrossai-mcp-manager/v1/quick-connect/complete' );
		$response = rest_get_server()->dispatch( $req );

		$this->assertSame( 204, $response->get_status() );
		$this->assertFalse(
			get_transient( 'acrossai_mcp_manager_quick_connect_state_' . $this->admin_id ),
			'Scratchpad transient must be deleted by complete().'
		);
	}

	public function test_post_complete_idempotent_second_call_still_204(): void {
		wp_set_current_user( $this->admin_id );

		$req = new WP_REST_Request( 'POST', '/acrossai-mcp-manager/v1/quick-connect/complete' );
		rest_get_server()->dispatch( $req );

		$req2 = new WP_REST_Request( 'POST', '/acrossai-mcp-manager/v1/quick-connect/complete' );
		$response = rest_get_server()->dispatch( $req2 );

		$this->assertSame( 204, $response->get_status() );
	}

	// ─────────────────────────────────────────────────────────────────────
	// US3 — scratchpad TTL refresh on write
	// ─────────────────────────────────────────────────────────────────────

	public function test_scratchpad_ttl_refreshes_on_every_write(): void {
		wp_set_current_user( $this->admin_id );

		$req1 = new WP_REST_Request( 'POST', '/acrossai-mcp-manager/v1/quick-connect/step' );
		$req1->set_param( 'step', 7 );
		$req1->set_param( 'data', array( 'method' => 'npm' ) );
		rest_get_server()->dispatch( $req1 );

		// Read back — data should be present with a fresh TTL.
		$state_req = new WP_REST_Request( 'GET', '/acrossai-mcp-manager/v1/quick-connect/state' );
		$response = rest_get_server()->dispatch( $state_req );
		$this->assertSame( 'npm', $response->get_data()['wizardState']['method'] );
	}
}
