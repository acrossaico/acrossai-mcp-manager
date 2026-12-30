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
 * The second round of cases below covers what that first fix left: it read the
 * path straight off `wp_parse_url()`, which is "/" for every REST route on a
 * PLAIN-permalink site (OAuth became unavailable there outright), still let a
 * SUB-PATH of a server route resolve, normalized no dot segments on either
 * side of the comparison, and never compared a loopback resource's host to the
 * site at all.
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
		$GLOBALS['acrossai_test_home_url'] = 'http://localhost';

		self::assertFalse(
			$this->accepts_resource( 'http://127.0.0.1/wp-json' ),
			'The dev-loopback allowance is about the origin, not about skipping the path check.'
		);
		self::assertTrue(
			$this->accepts_resource( 'http://127.0.0.1/wp-json/mcp/testing-servers' ),
			'A site on loopback keeps the cross-loopback-host latitude the allowance exists for.'
		);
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

	// -----------------------------------------------------------------
	// Availability — the first fix read the path straight off the URL, which
	// is "/" for every REST route on a PLAIN-permalink site. Every server row
	// became unresolvable there, so /authorize answered invalid_target for
	// every request and OAuth was unavailable outright on that configuration.
	// -----------------------------------------------------------------

	public function test_plain_permalinks_do_not_make_every_resource_invalid(): void {
		$GLOBALS['acrossai_test_plain_permalinks'] = true;

		self::assertSame(
			2,
			AuthorizationController::server_id_from_resource( 'https://example.test/?rest_route=/mcp/testing-servers' ),
			'rest_url() returns the ?rest_route= form on plain permalinks; the path component is only "/".'
		);
		self::assertTrue(
			$this->accepts_resource( 'https://example.test/?rest_route=/mcp/testing-servers' ),
			'OAuth must not be unavailable on a site that has not enabled pretty permalinks.'
		);
	}

	public function test_plain_permalinks_still_reject_a_non_server_route(): void {
		$GLOBALS['acrossai_test_plain_permalinks'] = true;

		self::assertFalse( $this->accepts_resource( 'https://example.test/?rest_route=/wp/v2/users' ) );
		self::assertFalse( $this->accepts_resource( 'https://example.test/' ) );
	}

	public function test_a_plain_permalink_grant_reaches_its_own_endpoint(): void {
		self::assertTrue(
			$this->token_reaches(
				'https://example.test/?rest_route=/mcp/testing-servers',
				'https://example.test/?rest_route=/mcp/testing-servers'
			),
			'The grant minted on a plain-permalink site has to authenticate the requests that site receives.'
		);
	}

	public function test_the_invalid_target_description_names_the_path_not_the_host(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 3 ) . '/includes/OAuth/AuthorizationController.php' );

		self::assertStringNotContainsString(
			'The resource parameter must name a URL on this site.',
			$src,
			'The host is not what fails — this sent operators hunting the wrong half of the URL.'
		);
		self::assertStringContainsString(
			'The resource parameter must name an MCP server endpoint on this site.',
			$src
		);
	}

	// -----------------------------------------------------------------
	// Residual bypasses the first fix left standing.
	// -----------------------------------------------------------------

	public function test_a_dot_segment_resource_is_not_consentable(): void {
		self::assertFalse(
			$this->accepts_resource( 'https://example.test/wp-json/mcp/testing-servers/../../../wp-admin/admin-ajax.php' ),
			'This resolved to a server row through the sub-path allowance, so it passed the audience gate.'
		);
		self::assertFalse(
			$this->accepts_resource( 'https://example.test/wp-json/mcp/testing-servers/%2e%2e/%2e%2e/%2e%2e/wp-admin/admin-ajax.php' ),
			'Apache decodes %2e before collapsing the path; REQUEST_URI keeps it encoded.'
		);
		self::assertFalse(
			$this->accepts_resource( 'https://example.test/wp-json/mcp/testing-servers/%2e%2e%2f%2e%2e%2fwp-admin/admin-ajax.php' ),
			'The separator itself can be escaped, so decoding has to happen before the split.'
		);
	}

	public function test_a_sub_path_of_a_server_route_is_not_consentable(): void {
		self::assertFalse(
			$this->accepts_resource( 'https://example.test/wp-json/mcp/testing-servers/messages' ),
			'One route per server — a sub-path names no endpoint and must not widen the audience.'
		);
	}

	public function test_a_dot_segment_grant_does_not_match_a_dot_segment_request(): void {
		self::assertFalse(
			$this->token_reaches(
				'https://example.test/wp-json/mcp/testing-servers/../../../wp-admin/admin-ajax.php',
				'https://example.test/wp-json/mcp/testing-servers/../../../wp-admin/admin-ajax.php'
			),
			'current_request_url() builds from the raw REQUEST_URI, which Apache leaves un-collapsed while serving the collapsed target.'
		);
		self::assertFalse(
			$this->token_reaches(
				'https://example.test/wp-json/mcp/testing-servers/%2e%2e/%2e%2e/%2e%2e/wp-admin/admin-ajax.php',
				'https://example.test/wp-json/mcp/testing-servers/%2e%2e/%2e%2e/%2e%2e/wp-admin/admin-ajax.php'
			)
		);
	}

	public function test_a_rest_route_query_arg_cannot_redirect_the_audience(): void {
		self::assertFalse(
			$this->token_reaches(
				'https://example.test/wp-json/mcp/testing-servers?rest_route=/wp/v2/users',
				'https://example.test/wp-json/mcp/testing-servers'
			),
			'WordPress resolves rest_route from $_GET ahead of the rewrite, so this request serves the CORE route while its path still names the MCP one.'
		);
	}

	public function test_a_loopback_resource_is_not_consentable_on_a_production_site(): void {
		self::assertFalse(
			$this->accepts_resource( 'http://localhost/wp-json/mcp/testing-servers' ),
			'The loopback branch never compared the host to the site, so this named a host that is not this site.'
		);
		self::assertFalse( $this->accepts_resource( 'http://127.0.0.1/wp-json/mcp/testing-servers' ) );
		self::assertFalse( $this->accepts_resource( 'http://[::1]/wp-json/mcp/testing-servers' ) );
	}

	public function test_discovery_and_consent_agree_when_the_server_table_is_absent(): void {
		// The server-table stub is declared for the whole process, so the
		// missing-dependency branch cannot be reached at runtime — the same
		// reason the bootstrap gives. Both halves gate on the identical
		// `server_id_from_resource()` call, so the branches must match: with
		// consent failing closed, discovery vouching for every resource would
		// advertise audiences that can never be consented to.
		$src = (string) file_get_contents( dirname( __DIR__, 3 ) . '/includes/OAuth/DiscoveryController.php' );

		self::assertMatchesRegularExpression(
			'/function is_known_resource\( string \$resource_url \): bool \{\s*if \( ! class_exists\( [^)]*MCPServer[^)]*\) \) \{\s*return false;/',
			$src,
			'is_known_resource() must fail closed, like AuthorizationController::is_valid_resource().'
		);
	}
}
