<?php
/**
 * Tests for detecting that someone ELSE is answering our discovery URLs.
 *
 * The Site Health check previously accepted any HTTP 200 carrying valid JSON.
 * The competing `wp-media/mcp-oauth` document is well-formed JSON served with
 * a 200, so the check reported "good" on a site where Dynamic Client
 * Registration was impossible — the single most misleading signal in the B18
 * investigation. `registration_endpoint` is the fingerprint that separates the
 * two documents: only this plugin emits it.
 *
 * @package AcrossAI_MCP_Manager\Tests
 */

declare(strict_types=1);

namespace AcrossAI_MCP_Manager\Tests\Unit\OAuthDiscovery;

use AcrossAI_MCP_Manager\Includes\OAuth\DiscoveryHealthCheck;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use WP_Error;

final class DocumentOwnershipTest extends TestCase {

	use ServerFixtureTrait;

	protected function setUp(): void {
		parent::setUp();
		$this->reset_fixtures();
	}

	/**
	 * Ownership of the AUTHORIZATION-SERVER document, which these cases assert.
	 *
	 * The document name became a parameter when the check was extended to cover
	 * the protected-resource document too; every case below predates that and
	 * is about the `registration_endpoint` fingerprint, so they keep asking the
	 * same question they always did.
	 *
	 * @param mixed $response Fake wp_safe_remote_get() return value.
	 */
	private function is_ours( $response ): bool {
		return $this->is_ours_named( 'oauth-authorization-server', $response );
	}

	/**
	 * @param string $name     Short document name.
	 * @param mixed  $response Fake wp_safe_remote_get() return value.
	 */
	private function is_ours_named( string $name, $response ): bool {
		$method = new ReflectionMethod( DiscoveryHealthCheck::class, 'document_is_ours' );
		$method->setAccessible( true );
		return (bool) $method->invoke( DiscoveryHealthCheck::instance(), $name, $response );
	}

	/**
	 * @param array<string, mixed> $body Decoded document.
	 * @return array<string, mixed>
	 */
	private function response( array $body ): array {
		return array( 'body' => (string) wp_json_encode_compat( $body ) );
	}

	public function test_our_own_document_is_recognised(): void {
		self::assertTrue(
			$this->is_ours(
				$this->response(
					array(
						'issuer'                => 'https://example.test',
						'registration_endpoint' => 'https://example.test/wp-json/acrossai-mcp-manager/v1/oauth/register',
					)
				)
			)
		);
	}

	public function test_trailing_slash_difference_is_tolerated(): void {
		self::assertTrue(
			$this->is_ours(
				$this->response(
					array( 'registration_endpoint' => 'https://example.test/wp-json/acrossai-mcp-manager/v1/oauth/register/' )
				)
			)
		);
	}

	/**
	 * The exact document Rank Math's bundled copy serves: valid JSON, HTTP
	 * 200, and no registration endpoint at all.
	 */
	public function test_the_competing_document_is_rejected(): void {
		self::assertFalse(
			$this->is_ours(
				$this->response(
					array(
						'issuer'                                => 'https://example.test',
						'authorization_endpoint'                => 'https://example.test/oauth/authorize',
						'token_endpoint'                        => 'https://example.test/oauth/token',
						'client_id_metadata_document_supported' => true,
					)
				)
			),
			'A well-formed 200 from another plugin must not read as healthy.'
		);
	}

	public function test_a_registration_endpoint_on_another_host_is_rejected(): void {
		self::assertFalse(
			$this->is_ours(
				$this->response(
					array( 'registration_endpoint' => 'https://evil.example/wp-json/acrossai-mcp-manager/v1/oauth/register' )
				)
			)
		);
	}

	/**
	 * The protected-resource document is ownership-checked too.
	 *
	 * This is the gap. The check ran on the authorization-server document
	 * alone, and the competing library registers a SEPARATE rewrite rule for
	 * each — so on a site where it won only the protected-resource route,
	 * Site Health reported both documents fine while the one that names the MCP
	 * endpoint pointed at a server the operator never created.
	 */
	public function test_our_own_protected_resource_document_is_recognised(): void {
		self::assertTrue(
			$this->is_ours_named(
				'oauth-protected-resource',
				$this->response(
					array(
						'resource'              => 'https://example.test/wp-json/mcp/mcp-adapter-default-server',
						'authorization_servers' => array( 'https://example.test' ),
					)
				)
			),
			"The default server's own resource URL is what this plugin serves."
		);
	}

	public function test_the_competing_protected_resource_document_is_rejected(): void {
		self::assertFalse(
			$this->is_ours_named(
				'oauth-protected-resource',
				$this->response(
					array(
						// Verbatim from wp-media/mcp-oauth:
						// 'resource' => get_rest_url( null, 'mcp/mcp-oauth-server' )
						'resource'              => 'https://example.test/wp-json/mcp/mcp-oauth-server',
						'authorization_servers' => array( 'https://example.test' ),
					)
				)
			),
			'A hardcoded server this operator never created is not our document.'
		);
	}

	/**
	 * Why `resource` and not `authorization_servers`.
	 *
	 * `easy-mcp-ai` fingerprints the protected-resource document by checking
	 * `authorization_servers[0]` against `home_url()`. That answers "did this
	 * come from this site at all" — useful against an edge or CDN
	 * interception — but the competing library emits the site's own base URL
	 * there as well, so the test passes for a rival plugin on the same site.
	 *
	 * Pinned as a test rather than left in a comment, because it is the reason
	 * the obvious-looking field is the wrong one, and a future reader
	 * simplifying this check would otherwise reach for it.
	 */
	public function test_the_authorization_servers_field_cannot_settle_ownership(): void {
		$rival = array(
			'resource'              => 'https://example.test/wp-json/mcp/mcp-oauth-server',
			'authorization_servers' => array( 'https://example.test' ),
		);

		self::assertSame(
			home_url(),
			$rival['authorization_servers'][0],
			'The competing document names this very site as its authorization server.'
		);

		self::assertFalse(
			$this->is_ours_named( 'oauth-protected-resource', $this->response( $rival ) ),
			'So ownership must be decided on `resource`, which is the field that differs.'
		);
	}

	public function test_a_protected_resource_document_without_a_resource_is_not_ownership(): void {
		self::assertFalse(
			$this->is_ours_named( 'oauth-protected-resource', $this->response( array( 'authorization_servers' => array( 'https://example.test' ) ) ) )
		);
	}

	/**
	 * Build the Site Health result for a given failure shape.
	 *
	 * @param array<string> $failing Display names of failing documents.
	 * @param array<string> $foreign Display names another plugin served.
	 * @return array<string, mixed>
	 */
	private function result( array $failing, array $foreign = array() ): array {
		$method = new ReflectionMethod( DiscoveryHealthCheck::class, 'build_result' );
		$method->setAccessible( true );

		/** @var array<string, mixed> $out */
		$out = $method->invoke( DiscoveryHealthCheck::instance(), 'critical', $failing, '', $foreign );

		return $out;
	}

	/**
	 * A rival plugin's document must not be reported as a hosting problem.
	 *
	 * `classify()` returns `critical` for exactly one thing: a bare 404 with no
	 * WordPress header, the fingerprint of a `.well-known/acme-challenge/`
	 * directory intercepting the path before WordPress runs. The advice for
	 * that is "edit Apache or Nginx; no WordPress-level fix exists".
	 *
	 * The ownership check also raises `critical`, for the opposite situation —
	 * HTTP 200, valid JSON, served by WordPress, just by the wrong plugin. With
	 * both sharing one status, the operator was handed server-config
	 * instructions for a plugin conflict, and told no WordPress fix existed
	 * while the fix is a filter this plugin ships.
	 */
	public function test_a_foreign_document_is_not_blamed_on_the_host(): void {
		$result = $this->result( array( 'oauth-protected-resource' ), array( 'oauth-protected-resource' ) );

		self::assertStringNotContainsString(
			'acme-challenge',
			(string) $result['description'],
			'A 200 of valid JSON is not a host intercepting the path before WordPress runs.'
		);
		self::assertStringNotContainsString(
			'No WordPress-level fix exists',
			(string) $result['actions'],
			'One does exist, and this plugin ships it.'
		);
		self::assertStringContainsString(
			'served by another plugin',
			(string) $result['description'],
			'The operator needs to know a different plugin answered.'
		);
		self::assertStringContainsString(
			'take_over_oauth_discovery',
			(string) $result['actions'],
			'And where to look, since the takeover is what should have prevented this.'
		);
	}

	/**
	 * The host-interception advice survives for the case it was written for.
	 *
	 * The complement, so separating the two reasons cannot quietly delete the
	 * original diagnosis.
	 */
	public function test_a_bare_404_still_reports_the_host_interception(): void {
		$result = $this->result( array( 'oauth-protected-resource' ) );

		self::assertStringContainsString(
			'acme-challenge',
			(string) $result['description'],
			'With nothing foreign, critical still means the host answered before WordPress.'
		);
	}

	/**
	 * The per-server address is probed, because it is the one clients are told to use.
	 *
	 * `BearerChallengeHeader` puts this URL in the `WWW-Authenticate` header of
	 * every 401, so a connecting assistant fetches it in the normal course of
	 * signing in. The check tested the two addresses a client might guess and
	 * skipped the one we hand it.
	 */
	public function test_the_per_server_address_is_probed(): void {
		$method = new ReflectionMethod( DiscoveryHealthCheck::class, 'documents' );
		$method->setAccessible( true );

		/** @var array<string, string> $urls */
		$urls = $method->invoke( DiscoveryHealthCheck::instance() );

		self::assertArrayHasKey( 'oauth-protected-resource (per server)', $urls );
		self::assertSame(
			'https://example.test/.well-known/oauth-protected-resource/wp-json/mcp/mcp-adapter-default-server',
			$urls['oauth-protected-resource (per server)'],
			'Anchored to the domain, with the resource path as the suffix.'
		);
	}

	public function test_transport_error_is_not_ownership(): void {
		self::assertFalse( $this->is_ours( new WP_Error( 'http_request_failed' ) ) );
	}

	public function test_non_json_body_is_not_ownership(): void {
		self::assertFalse( $this->is_ours( array( 'body' => '<!DOCTYPE html><html>404</html>' ) ) );
	}

	public function test_empty_registration_endpoint_is_not_ownership(): void {
		self::assertFalse( $this->is_ours( $this->response( array( 'registration_endpoint' => '' ) ) ) );
	}
}

/**
 * json_encode wrapper — the suite does not load WordPress's wp_json_encode.
 *
 * @param array<string, mixed> $data Payload.
 * @return string
 */
function wp_json_encode_compat( array $data ): string {
	return (string) json_encode( $data );
}
