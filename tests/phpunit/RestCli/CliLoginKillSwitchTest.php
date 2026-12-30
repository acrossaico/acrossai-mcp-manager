<?php
/**
 * The `acrossai_mcp_npm_login_enabled` switch has to actually switch the
 * device-grant flow off.
 *
 * Two halves used to be broken at once. `Activator::activate()` seeded the
 * option to `1`, so the "default-OFF" the FrontendAuth consent-surface
 * exception rests on was never the default on any activated site; and the
 * three unauthenticated routes (`/auth/start`, `/auth/status`,
 * `/auth/exchange`) never read the option at all, so an operator who
 * unchecked the box in Settings → AcrossAI → MCP still had an anonymous path
 * to a minted Application Password.
 *
 * These dispatch through `rest_do_request()` rather than calling the handlers
 * directly, which is the whole point: the gate lives in the
 * `permission_callback`, and a handler called by hand never runs one. The
 * sibling tests in this directory call the handlers and therefore cannot see
 * the gate at all — the same blind spot `GenerateAppPasswordRouteTest`
 * documents for the credential-issuance routes.
 *
 * @package AcrossAI_MCP_Manager\Tests\RestCli
 */

namespace AcrossAI_MCP_Manager\Tests\RestCli;

use AcrossAI_MCP_Manager\Includes\REST\CliController;
use WP_REST_Request;
use WP_UnitTestCase;

class CliLoginKillSwitchTest extends WP_UnitTestCase {

	/**
	 * Put the switch in its default-OFF state.
	 *
	 * Deliberately NOT in `setUp()`: `test_activated_site_stores_no_enabled_row`
	 * reads the value the harness's own activation left behind, and a blanket
	 * delete would make that assertion pass no matter what the activator did.
	 */
	private function disable(): void {
		delete_option( 'acrossai_mcp_npm_login_enabled' );
	}

	/**
	 * Dispatch one request through the REST server so permission callbacks run.
	 *
	 * @param  string $method HTTP method.
	 * @param  string $route  Route below the CLI namespace, e.g. `/auth/start`.
	 * @param  array  $params Body or query params.
	 * @return \WP_REST_Response
	 */
	private function dispatch( string $method, string $route, array $params ) {
		$req = new WP_REST_Request( $method, '/' . CliController::REST_NAMESPACE . $route );
		$req->set_header( 'Content-Type', 'application/json' );
		foreach ( $params as $k => $v ) {
			$req->set_param( $k, $v );
		}
		return rest_do_request( $req );
	}

	/**
	 * An unseeded site is a disabled site.
	 *
	 * Activation used to write `1` here, which made every other assertion in
	 * this file unreachable on a real install.
	 */
	public function test_activated_site_stores_no_enabled_row(): void {
		$this->assertFalse(
			get_option( 'acrossai_mcp_npm_login_enabled', false ),
			'Activation must not seed the CLI device-grant switch ON — the consent-surface '
			. 'exception in public/Partials/FrontendAuth.php depends on it being OFF.'
		);
	}

	/**
	 * The activator must not re-acquire the seed.
	 *
	 * Asserted as source for the same reason `ActivationOrderTest` does: under
	 * PHPUnit the activator has already run at bootstrap, so a behavioural
	 * assertion can only observe one activation, not forbid a future one.
	 */
	public function test_activator_source_contains_no_enable_seed(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 3 ) . '/includes/Activator.php' );

		$this->assertStringNotContainsString(
			"add_option( 'acrossai_mcp_npm_login_enabled'",
			$source,
			'Activation must leave the switch at its register_setting() default of false.'
		);
	}

	public function test_auth_start_is_404_when_disabled(): void {
		$this->disable();
		$resp = $this->dispatch( 'POST', '/auth/start', array( 'server_id' => 'srv-off' ) );

		$this->assertSame( 404, $resp->get_status() );
		$this->assertSame( 'rest_no_route', $resp->get_data()['code'] );
	}

	public function test_auth_status_is_404_when_disabled(): void {
		$this->disable();
		$code = 'a1b2c3d4e5f60718293a4b5c6d7e8fa0';
		set_transient(
			CliController::AUTH_TRANSIENT_PREFIX . $code,
			array(
				'server_id'     => 'srv-off',
				'status'        => 'approved',
				'user_id'       => 1,
				'session_token' => 'feedfacefeedfacefeedfacefeedfac0',
				'created_at'    => time(),
			),
			CliController::AUTH_CODE_TTL
		);

		$resp = $this->dispatch( 'GET', '/auth/status', array( 'code' => $code, 'server' => 'srv-off' ) );

		// `rest_no_route`, not `auth_code_not_found` — the handler never ran, so
		// the approved token was never handed out.
		$this->assertSame( 404, $resp->get_status() );
		$this->assertSame( 'rest_no_route', $resp->get_data()['code'] );
	}

	/**
	 * The one that mints a credential.
	 *
	 * The seeded state is a fully approved code for an enabled server — the
	 * exact input the old code turned into an Application Password. With the
	 * switch off, no password may exist afterwards.
	 */
	public function test_auth_exchange_is_404_when_disabled_and_mints_nothing(): void {
		$this->disable();
		\AcrossAI_MCP_Manager\Includes\Database\MCPServer\Query::instance()->add_item(
			array( 'server_name' => 'Off', 'server_slug' => 'srv-killswitch', 'is_enabled' => 1 )
		);
		$user_id = (int) self::factory()->user->create();
		$code    = 'a1b2c3d4e5f60718293a4b5c6d7e8fa1';
		set_transient(
			CliController::AUTH_TRANSIENT_PREFIX . $code,
			array(
				'server_id'     => 'srv-killswitch',
				'status'        => 'approved',
				'user_id'       => $user_id,
				'session_token' => 'feedfacefeedfacefeedfacefeedfac1',
				'created_at'    => time(),
			),
			CliController::AUTH_CODE_TTL
		);

		$resp = $this->dispatch( 'POST', '/auth/exchange', array( 'code' => $code, 'server_id' => 'srv-killswitch' ) );

		$this->assertSame( 404, $resp->get_status() );
		$this->assertSame( 'rest_no_route', $resp->get_data()['code'] );
		$this->assertSame(
			array(),
			\WP_Application_Passwords::get_user_application_passwords( $user_id ),
			'A disabled device grant must not mint an Application Password.'
		);
	}

	/**
	 * The gate is a gate, not a wall — an operator who turns it on gets the
	 * flow back.
	 */
	public function test_auth_start_works_when_enabled(): void {
		update_option( 'acrossai_mcp_npm_login_enabled', 1 );

		$resp = $this->dispatch( 'POST', '/auth/start', array( 'server_id' => 'srv-on' ) );

		$this->assertSame( 200, $resp->get_status() );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $resp->get_data()['auth_code'] );
	}

	/**
	 * `expires_in` stays on the exchange envelope.
	 *
	 * It was briefly dropped as "honest" — nothing enforces it, WP-core
	 * Application Passwords never expire, and only a manual revoke ends one.
	 * But it is a PUBLISHED response field: `contracts/auth-exchange.md`
	 * documents it and the external `@acrossai/mcp-manager` npm package reads
	 * it, neither of which this plugin can update in lockstep. Removing a
	 * field from a shipped contract is a break, not a fix; the fix was to
	 * document it as a rotation hint. The doc assertion below is the half that
	 * keeps the two from drifting apart again, in either direction.
	 */
	public function test_exchange_response_keeps_the_published_expires_in(): void {
		update_option( 'acrossai_mcp_npm_login_enabled', 1 );
		\AcrossAI_MCP_Manager\Includes\Database\MCPServer\Query::instance()->add_item(
			array( 'server_name' => 'Honest', 'server_slug' => 'srv-honest', 'is_enabled' => 1 )
		);
		$user_id = (int) self::factory()->user->create();
		$code    = 'a1b2c3d4e5f60718293a4b5c6d7e8fa2';
		set_transient(
			CliController::AUTH_TRANSIENT_PREFIX . $code,
			array(
				'server_id'     => 'srv-honest',
				'status'        => 'approved',
				'user_id'       => $user_id,
				'session_token' => 'feedfacefeedfacefeedfacefeedfac2',
				'created_at'    => time(),
			),
			CliController::AUTH_CODE_TTL
		);

		$resp = $this->dispatch( 'POST', '/auth/exchange', array( 'code' => $code, 'server_id' => 'srv-honest' ) );

		$this->assertSame( 200, $resp->get_status() );
		$this->assertSame( CliController::APP_PASSWORD_TTL_INFO, $resp->get_data()['expires_in'] );

		$contract = (string) file_get_contents(
			dirname( __DIR__, 3 ) . '/specs/006-rest-cli-auth/contracts/auth-exchange.md'
		);

		$this->assertStringContainsString(
			'"expires_in": ' . CliController::APP_PASSWORD_TTL_INFO,
			$contract,
			'The published contract and the response envelope must agree on expires_in.'
		);

		$this->assertStringContainsString(
			'Informational only',
			$contract,
			'The contract must not promise an expiry nothing enforces.'
		);
	}
}
