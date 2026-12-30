<?php
/**
 * The POST half of /authorize — the gates it skipped, and the nonce it reused.
 *
 * `handle_get` refused a disabled connector, an un-approved user on a server
 * that requires approval, and a user the F015 role rules deny. `handle_post`
 * re-validated the client and the redirect_uri and then minted the auth code
 * without consulting any of the three. The consent screen is rendered here but
 * submitted by the browser, so those gates only ever applied to a client that
 * chose to walk through the form.
 *
 * The nonce made that reachable: `wp_nonce_field()` named one site-wide action,
 * so a token from any consent screen a user had seen was accepted on a POST
 * carrying an entirely different client_id, resource and PKCE challenge — the
 * handler re-reads all three from the body it was given.
 *
 * The nonce binding is asserted behaviourally (it is a pure string derivation).
 * The gates are asserted at source level, the convention the sibling controller
 * tests in this directory use and for the same reason: every refusal path here
 * ends in `redirect_error()` or `MessagePage::render()`, both of which `exit`.
 *
 * @package AcrossAI_MCP_Manager\Tests
 */

declare(strict_types=1);

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ . '/' );
	}
}

namespace AcrossAI_MCP_Manager\Tests\Unit\OAuth {

	use AcrossAI_MCP_Manager\Includes\OAuth\AuthorizationController;
	use PHPUnit\Framework\TestCase;
	use ReflectionMethod;

	final class AuthorizePostConsentGateTest extends TestCase {

		/**
		 * A complete set of sanitized authorize params.
		 *
		 * @param array<string, string> $overrides Fields to replace.
		 * @return array<string, string>
		 */
		private function params( array $overrides = array() ): array {
			return array_merge(
				array(
					'response_type'         => 'code',
					'client_id'             => 'server-1-claude-abcd1234',
					'redirect_uri'          => 'https://claude.ai/api/mcp/auth_callback',
					'code_challenge'        => str_repeat( 'A', 43 ),
					'code_challenge_method' => 'S256',
					'state'                 => 'state-one',
					'scope'                 => 'mcp',
					'resource'              => 'https://example.test/wp-json/mcp/testing-servers',
				),
				$overrides
			);
		}

		/**
		 * The nonce action the consent form is signed with.
		 *
		 * @param array<string, string> $params Sanitized authorize params.
		 * @return string
		 */
		private function nonce_action( array $params ): string {
			$method = new ReflectionMethod( AuthorizationController::class, 'nonce_action' );
			$method->setAccessible( true );

			return (string) $method->invoke( null, $params );
		}

		/**
		 * Read a plugin source file.
		 *
		 * @param string $relative Path relative to the plugin root.
		 * @return string
		 */
		private function source( string $relative ): string {
			$path = dirname( __DIR__, 3 ) . '/' . $relative;
			$src  = file_get_contents( $path );
			self::assertIsString( $src, $relative . ' must be readable.' );

			return (string) $src;
		}

		// -----------------------------------------------------------------
		// The nonce is one request's, not the site's.
		// -----------------------------------------------------------------

		public function test_the_same_request_signs_with_the_same_action(): void {
			self::assertSame(
				$this->nonce_action( $this->params() ),
				$this->nonce_action( $this->params() ),
				'A re-rendered consent screen for one request must accept its own nonce.'
			);
		}

		public function test_the_action_is_not_a_single_site_wide_string(): void {
			self::assertNotSame(
				'acrossai_mcp_manager_oauth_authorize',
				$this->nonce_action( $this->params() ),
				'A bare action makes every consent nonce interchangeable.'
			);
		}

		/**
		 * One nonce, another client. The POST handler takes client_id from the
		 * body, so this is the swap that mattered most.
		 */
		public function test_another_client_cannot_use_this_nonce(): void {
			self::assertNotSame(
				$this->nonce_action( $this->params() ),
				$this->nonce_action( $this->params( array( 'client_id' => 'server-1-other-99887766' ) ) )
			);
		}

		public function test_another_server_cannot_use_this_nonce(): void {
			self::assertNotSame(
				$this->nonce_action( $this->params() ),
				$this->nonce_action( $this->params( array( 'resource' => 'https://example.test/wp-json/mcp/third-server' ) ) )
			);
		}

		public function test_another_callback_cannot_use_this_nonce(): void {
			self::assertNotSame(
				$this->nonce_action( $this->params() ),
				$this->nonce_action( $this->params( array( 'redirect_uri' => 'http://127.0.0.1:7777/callback' ) ) )
			);
		}

		public function test_another_pkce_challenge_cannot_use_this_nonce(): void {
			self::assertNotSame(
				$this->nonce_action( $this->params() ),
				$this->nonce_action( $this->params( array( 'code_challenge' => str_repeat( 'B', 43 ) ) ) )
			);
		}

		public function test_another_state_cannot_use_this_nonce(): void {
			self::assertNotSame(
				$this->nonce_action( $this->params() ),
				$this->nonce_action( $this->params( array( 'state' => 'state-two' ) ) )
			);
		}

		/**
		 * `state` is attacker-chosen free text. A naive join would let one
		 * request's parameters serialize as another's by moving the delimiter.
		 */
		public function test_the_binding_survives_a_delimiter_in_state(): void {
			self::assertNotSame(
				$this->nonce_action( $this->params( array( 'client_id' => 'a|b', 'state' => '' ) ) ),
				$this->nonce_action( $this->params( array( 'client_id' => 'a', 'state' => 'b' ) ) )
			);
		}

		// -----------------------------------------------------------------
		// POST applies the gates GET applies.
		// -----------------------------------------------------------------

		public function test_post_verifies_the_nonce_against_the_bound_action(): void {
			$src = $this->source( 'includes/OAuth/AuthorizationController.php' );

			self::assertMatchesRegularExpression(
				'/wp_verify_nonce\([^;]*self::nonce_action\( \$params \)/',
				$src,
				'handle_post() must verify against the action for THIS request.'
			);
			self::assertSame(
				0,
				substr_count( $src, 'wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST[\'_wpnonce\'] ) ), self::NONCE_ACTION )' ),
				'The site-wide action must not be accepted on its own.'
			);
		}

		/**
		 * The hidden inputs are what the nonce now covers, so the params must
		 * be read before the check — and nothing may act on them before it.
		 */
		public function test_post_reads_the_params_only_to_derive_the_action(): void {
			$src  = $this->source( 'includes/OAuth/AuthorizationController.php' );
			$post = strpos( $src, 'public function handle_post(): void' );
			self::assertIsInt( $post );
			$src = substr( $src, $post );

			$sanitize = strpos( $src, '$params = self::sanitize_authorize_params( $_POST );' );
			$verify   = strpos( $src, 'wp_verify_nonce' );
			$resolve  = strpos( $src, 'self::resolve_client_or_die( $params[\'client_id\']' );
			self::assertIsInt( $sanitize );
			self::assertIsInt( $verify );
			self::assertIsInt( $resolve );
			self::assertLessThan( $verify, $sanitize, 'The action is derived from the params.' );
			self::assertLessThan( $resolve, $verify, 'Nothing may act on the params before the nonce passes.' );
		}

		public function test_both_handlers_call_the_same_gate_helper(): void {
			$src = $this->source( 'includes/OAuth/AuthorizationController.php' );

			self::assertSame(
				2,
				substr_count( $src, 'self::assert_authorize_gates_or_die( $client, $params )' ),
				'handle_get() and handle_post() must both run the gates.'
			);
		}

		/**
		 * Each gate must exist exactly once in the file — in the shared helper.
		 * A second copy is a second place to forget.
		 */
		public function test_every_gate_lives_in_the_shared_helper(): void {
			$src    = $this->source( 'includes/OAuth/AuthorizationController.php' );
			$helper = strpos( $src, 'private static function assert_authorize_gates_or_die(' );
			$post   = strpos( $src, 'public function handle_post(): void' );
			self::assertIsInt( $helper );
			self::assertIsInt( $post );
			self::assertLessThan( $post, $helper, 'The helper is declared above handle_post().' );

			foreach ( array(
				'ConnectorSettings::is_slug_enabled_on_server(',
				'ConnectorSettings::is_user_approved_on_server(',
				'NonConnectableServers::is_excluded_id(',
				'$ac->user_has_server_access(',
			) as $gate ) {
				self::assertSame( 1, substr_count( $src, $gate ), $gate . ' must have exactly one call site.' );
				$at = strpos( $src, $gate );
				self::assertIsInt( $at );
				self::assertGreaterThan( $helper, $at, $gate . ' must sit inside the shared helper.' );
				self::assertLessThan( $post, $at, $gate . ' must sit inside the shared helper.' );
			}
		}

		/**
		 * The gates resolve the server row the auth code is stamped with, so
		 * the code cannot be minted for a server they were not evaluated
		 * against.
		 */
		public function test_the_auth_code_is_stamped_with_the_gated_server(): void {
			$src = $this->source( 'includes/OAuth/AuthorizationController.php' );

			self::assertStringContainsString(
				'$server_id_for_auth_code = self::assert_authorize_gates_or_die( $client, $params );',
				$src,
				'The minted code must carry the server id the gates ran against.'
			);

			$gates = strpos( $src, '$server_id_for_auth_code = self::assert_authorize_gates_or_die' );
			$mint  = strpos( $src, 'AuthCodeRepository::create(' );
			self::assertIsInt( $gates );
			self::assertIsInt( $mint );
			self::assertLessThan( $mint, $gates, 'The gates must run before any auth code is issued.' );
		}

		public function test_the_consent_form_does_not_hard_code_the_action(): void {
			$src = $this->source( 'templates/oauth/consent.php' );

			self::assertStringNotContainsString(
				"wp_nonce_field( 'acrossai_mcp_manager_oauth_authorize' )",
				$src,
				'The template must sign with the controller-supplied bound action.'
			);
			self::assertStringContainsString( 'wp_nonce_field( $nonce_action )', $src );
		}
	}
}
