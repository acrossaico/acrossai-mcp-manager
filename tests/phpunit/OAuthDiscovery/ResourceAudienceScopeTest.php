<?php
/**
 * Behavioural tests for how wide an OAuth grant's audience is allowed to be.
 *
 * `is_valid_resource()` checked only the scheme and host of `?resource=`, so
 * `https://site/wp-json` was a valid authorization target. The value is stored
 * verbatim on the auth code and copied onto both tokens, and `TokenValidator`
 * then treated the stored path as a PREFIX of the request path — while sitting
 * on `determine_current_user` for every request on the site. The grant was
 * therefore a bearer credential for the whole REST API as the consenting user:
 * `/wp/v2/users`, `/wp/v2/plugins`, everything, with no MCP-layer gate in the
 * path to say otherwise.
 *
 * Both halves are asserted here: the resource must name a server row at
 * consent time, and the runtime audience check must be an exact endpoint
 * match rather than a prefix — the second half is what contains the grants
 * that were already issued.
 *
 * @package AcrossAI_MCP_Manager\Tests
 */

declare(strict_types=1);

namespace AcrossAI_MCP_Manager\Tests\Unit\OAuthDiscovery;

use AcrossAI_MCP_Manager\Includes\OAuth\AuthorizationController;
use AcrossAI_MCP_Manager\Includes\OAuth\TokenValidator;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class ResourceAudienceScopeTest extends TestCase {

	use ServerFixtureTrait;

	protected function setUp(): void {
		parent::setUp();
		$this->reset_fixtures();
	}

	/**
	 * Would /authorize accept this `?resource=` value?
	 *
	 * @param string $resource Candidate resource URL.
	 * @return bool
	 */
	private function accepts_resource( string $resource ): bool {
		$method = new ReflectionMethod( AuthorizationController::class, 'is_valid_resource' );
		$method->setAccessible( true );
		return (bool) $method->invoke( null, $resource );
	}

	/**
	 * Would a token carrying $resource authenticate a request to $request_url?
	 *
	 * @param string $request_url Current request URL.
	 * @param string $resource    Resource stored on the token row.
	 * @return bool
	 */
	private function token_reaches( string $request_url, string $resource ): bool {
		$method = new ReflectionMethod( TokenValidator::class, 'url_matches_resource' );
		$method->setAccessible( true );
		return (bool) $method->invoke( null, $request_url, $resource );
	}

	// -----------------------------------------------------------------
	// Consent time — what may be consented to at all.
	// -----------------------------------------------------------------

	public function test_the_rest_api_root_is_not_a_valid_resource(): void {
		self::assertFalse(
			$this->accepts_resource( 'https://example.test/wp-json' ),
			'Consenting to /wp-json would mint a bearer token for the entire REST API.'
		);
	}

	public function test_the_site_root_is_not_a_valid_resource(): void {
		self::assertFalse( $this->accepts_resource( 'https://example.test/' ) );
	}

	public function test_a_core_rest_route_is_not_a_valid_resource(): void {
		self::assertFalse(
			$this->accepts_resource( 'https://example.test/wp-json/wp/v2/users' ),
			'Only MCP server routes are consentable audiences.'
		);
	}

	public function test_a_route_on_this_site_that_names_no_server_is_rejected(): void {
		self::assertFalse( $this->accepts_resource( 'https://example.test/wp-json/mcp/deleted-server' ) );
	}

	public function test_a_real_server_route_is_still_a_valid_resource(): void {
		self::assertTrue( $this->accepts_resource( 'https://example.test/wp-json/mcp/testing-servers' ) );
	}

	public function test_a_real_server_route_with_a_trailing_slash_is_still_valid(): void {
		self::assertTrue( $this->accepts_resource( 'https://example.test/wp-json/mcp/testing-servers/' ) );
	}

	public function test_a_server_on_a_custom_namespace_is_still_valid(): void {
		self::assertTrue( $this->accepts_resource( 'https://example.test/wp-json/custom-ns/vendor-server' ) );
	}

	public function test_a_loopback_resource_must_still_name_a_server(): void {
		self::assertFalse(
			$this->accepts_resource( 'http://127.0.0.1/wp-json' ),
			'The dev-loopback allowance is about the origin, not about skipping the path check.'
		);
		self::assertTrue( $this->accepts_resource( 'http://127.0.0.1/wp-json/mcp/testing-servers' ) );
	}

	public function test_another_sites_server_route_is_still_rejected(): void {
		self::assertFalse( $this->accepts_resource( 'https://evil.example/wp-json/mcp/testing-servers' ) );
	}

	// -----------------------------------------------------------------
	// Runtime — what an already-issued grant can reach.
	// -----------------------------------------------------------------

	public function test_a_prefix_grant_does_not_reach_the_rest_of_the_rest_api(): void {
		self::assertFalse(
			$this->token_reaches( 'https://example.test/wp-json/wp/v2/users', 'https://example.test/wp-json' ),
			'A token stored with a bare prefix audience must not authenticate core REST routes.'
		);
		self::assertFalse(
			$this->token_reaches( 'https://example.test/wp-json/wp/v2/plugins', 'https://example.test/wp-json' )
		);
		self::assertFalse(
			$this->token_reaches( 'https://example.test/wp-json/mcp/testing-servers', 'https://example.test/wp-json' ),
			'Not even the MCP endpoint — the audience named the site, not a server.'
		);
	}

	public function test_a_server_grant_reaches_its_own_endpoint(): void {
		self::assertTrue(
			$this->token_reaches(
				'https://example.test/wp-json/mcp/testing-servers',
				'https://example.test/wp-json/mcp/testing-servers'
			)
		);
	}

	public function test_a_trailing_slash_on_either_side_is_forgiven(): void {
		self::assertTrue(
			$this->token_reaches(
				'https://example.test/wp-json/mcp/testing-servers/',
				'https://example.test/wp-json/mcp/testing-servers'
			)
		);
		self::assertTrue(
			$this->token_reaches(
				'https://example.test/wp-json/mcp/testing-servers',
				'https://example.test/wp-json/mcp/testing-servers/'
			)
		);
	}

	public function test_query_args_on_the_request_are_ignored(): void {
		self::assertTrue(
			$this->token_reaches(
				'https://example.test/wp-json/mcp/testing-servers?session_id=abc',
				'https://example.test/wp-json/mcp/testing-servers'
			)
		);
	}

	public function test_a_server_grant_does_not_reach_a_sibling_server(): void {
		self::assertFalse(
			$this->token_reaches(
				'https://example.test/wp-json/mcp/third-server',
				'https://example.test/wp-json/mcp/testing-servers'
			)
		);
	}

	public function test_a_server_grant_does_not_reach_a_sub_path_of_its_own_route(): void {
		self::assertFalse(
			$this->token_reaches(
				'https://example.test/wp-json/mcp/testing-servers/anything',
				'https://example.test/wp-json/mcp/testing-servers'
			),
			'The MCP transport registers one route per server; there is no sub-path to reach.'
		);
	}

	public function test_a_route_whose_name_extends_the_audience_is_not_reached(): void {
		self::assertFalse(
			$this->token_reaches(
				'https://example.test/wp-json/mcp/testing-servers-two',
				'https://example.test/wp-json/mcp/testing-servers'
			)
		);
	}
}
