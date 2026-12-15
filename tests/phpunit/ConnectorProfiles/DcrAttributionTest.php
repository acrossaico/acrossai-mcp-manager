<?php
/**
 * DCR attribution — who a registering client is allowed to claim to be.
 *
 * A Dynamic Client Registration body is written by the client, so the only
 * part of it that carries identity is the redirect_uri: that is the address
 * the authorization code is actually delivered to, and a stranger cannot put
 * `claude.ai` there and receive anything. `client_name` is free text.
 *
 * Attribution used to fall back to a whole-word match on that name, which
 * meant a registration calling itself "Claude" was handed the `claude` slug.
 * Two gates read that slug and both opened: the unknown-client bucket in
 * AuthorizationController (OTHER, where an administrator must approve the
 * user before /authorize completes) was never entered, and the consent screen
 * resolved Anthropic's icon and Anthropic's wording for a client that had
 * nothing to do with Anthropic. These cases pin the name back out of the
 * decision for every profile that ships with the plugin.
 *
 * @package AcrossAI_MCP_Manager
 */

declare(strict_types=1);

namespace AcrossAI_MCP_Manager\Tests\ConnectorProfiles;

use AcrossAI_MCP_Manager\Includes\ConnectorProfiles\ChatGPTConnectorProfile;
use AcrossAI_MCP_Manager\Includes\ConnectorProfiles\ClaudeConnectorProfile;
use AcrossAI_MCP_Manager\Includes\ConnectorProfiles\CursorConnectorProfile;
use AcrossAI_MCP_Manager\Includes\ConnectorProfiles\GeminiConnectorProfile;
use AcrossAI_MCP_Manager\Includes\ConnectorProfiles\GrokConnectorProfile;
use AcrossAI_MCP_Manager\Includes\Connectors\AbstractConnectorProfile;
use WP_UnitTestCase;

/**
 * @covers \AcrossAI_MCP_Manager\Includes\ConnectorProfiles\ChatGPTConnectorProfile
 * @covers \AcrossAI_MCP_Manager\Includes\ConnectorProfiles\ClaudeConnectorProfile
 * @covers \AcrossAI_MCP_Manager\Includes\ConnectorProfiles\CursorConnectorProfile
 * @covers \AcrossAI_MCP_Manager\Includes\ConnectorProfiles\GeminiConnectorProfile
 * @covers \AcrossAI_MCP_Manager\Includes\ConnectorProfiles\GrokConnectorProfile
 */
final class DcrAttributionTest extends WP_UnitTestCase {

	/**
	 * An attacker-controlled callback. Nothing on this host is owned by any
	 * of the vendors below.
	 *
	 * @var string
	 */
	private const EVIL_URI = 'https://evil.example.com/oauth/callback';

	/**
	 * Every shipped profile, keyed by slug, with a callback on a host the
	 * vendor really owns and a client_name that names the vendor.
	 *
	 * @return array<string, array{0: AbstractConnectorProfile, 1: string, 2: string}>
	 */
	public function profile_provider(): array {
		return array(
			'claude'  => array( ClaudeConnectorProfile::instance(), 'https://claude.ai/api/mcp/auth_callback', 'Claude' ),
			'chatgpt' => array( ChatGPTConnectorProfile::instance(), 'https://chatgpt.com/connector_platform_oauth_redirect', 'ChatGPT' ),
			'gemini'  => array( GeminiConnectorProfile::instance(), 'https://gemini.google.com/oauth/callback', 'Gemini' ),
			'grok'    => array( GrokConnectorProfile::instance(), 'https://grok.com/oauth/callback', 'Grok' ),
			'cursor'  => array( CursorConnectorProfile::instance(), 'https://www.cursor.com/agents/mcp/oauth/callback', 'Cursor' ),
		);
	}

	/**
	 * The regression this suite exists for: a self-declared name must not
	 * buy a vendor's slug. With a redirect URI the vendor does not own, the
	 * profile has to decline so the client collapses into the OTHER bucket.
	 *
	 * @dataProvider profile_provider
	 *
	 * @param AbstractConnectorProfile $profile  Profile under test.
	 * @param string                   $real_uri The vendor's genuine callback (unused here).
	 * @param string                   $name     A client_name naming the vendor.
	 */
	public function test_vendor_name_alone_does_not_claim_a_profile( AbstractConnectorProfile $profile, string $real_uri, string $name ): void {
		unset( $real_uri );

		$this->assertFalse(
			$profile->matches_dcr_client( $name, array( self::EVIL_URI ) ),
			sprintf( 'Profile "%s" attributed a client on a foreign host by its name alone.', $profile->get_slug() )
		);
	}

	/**
	 * The same spoof, dressed up the way a real registration would be — the
	 * vendor's name plus a plausible suffix, which is exactly what the old
	 * whole-word regex was written to accept.
	 *
	 * @dataProvider profile_provider
	 *
	 * @param AbstractConnectorProfile $profile  Profile under test.
	 * @param string                   $real_uri The vendor's genuine callback (unused here).
	 * @param string                   $name     A client_name naming the vendor.
	 */
	public function test_vendor_name_in_a_longer_string_does_not_claim_a_profile( AbstractConnectorProfile $profile, string $real_uri, string $name ): void {
		unset( $real_uri );

		$this->assertFalse(
			$profile->matches_dcr_client( $name . ' Desktop Connector', array( self::EVIL_URI ) ),
			sprintf( 'Profile "%s" attributed a client on a foreign host by its name alone.', $profile->get_slug() )
		);
	}

	/**
	 * No redirect URI at all is no evidence at all, however the client
	 * describes itself.
	 *
	 * @dataProvider profile_provider
	 *
	 * @param AbstractConnectorProfile $profile  Profile under test.
	 * @param string                   $real_uri The vendor's genuine callback (unused here).
	 * @param string                   $name     A client_name naming the vendor.
	 */
	public function test_a_name_with_no_redirect_uris_claims_nothing( AbstractConnectorProfile $profile, string $real_uri, string $name ): void {
		unset( $real_uri );

		$this->assertFalse(
			$profile->matches_dcr_client( $name, array() ),
			sprintf( 'Profile "%s" attributed a client that offered no redirect URI.', $profile->get_slug() )
		);
	}

	/**
	 * The other half of the contract: a callback on a host the vendor owns
	 * is still attributed, and is attributed on the host alone — the
	 * client_name here is deliberately useless.
	 *
	 * @dataProvider profile_provider
	 *
	 * @param AbstractConnectorProfile $profile  Profile under test.
	 * @param string                   $real_uri The vendor's genuine callback.
	 * @param string                   $name     A client_name naming the vendor (unused here).
	 */
	public function test_a_vendor_owned_callback_still_claims_the_profile( AbstractConnectorProfile $profile, string $real_uri, string $name ): void {
		unset( $name );

		$this->assertTrue(
			$profile->matches_dcr_client( 'mcp-client', array( $real_uri ) ),
			sprintf( 'Profile "%s" no longer attributes its own callback host.', $profile->get_slug() )
		);
	}

	/**
	 * Impersonating one vendor to a different vendor's profile must not
	 * work either — the hosts are per-profile, not a shared allowlist.
	 */
	public function test_profiles_do_not_claim_each_other(): void {
		$claude = ClaudeConnectorProfile::instance();
		$grok   = GrokConnectorProfile::instance();

		$this->assertFalse( $claude->matches_dcr_client( 'Grok', array( 'https://grok.com/oauth/callback' ) ) );
		$this->assertFalse( $grok->matches_dcr_client( 'Claude', array( 'https://claude.ai/api/mcp/auth_callback' ) ) );
	}

	/**
	 * Cursor keeps its desktop loopback check, which is narrower than a host
	 * match (loopback host AND port 8787 AND `/callback`) and is still a
	 * property of the callback rather than of the name. Pinned so dropping
	 * the name fallback is not read as dropping this too.
	 */
	public function test_cursor_still_attributes_its_desktop_loopback(): void {
		$cursor = CursorConnectorProfile::instance();

		$this->assertTrue( $cursor->matches_dcr_client( 'mcp-client', array( 'http://127.0.0.1:8787/callback' ) ) );
		$this->assertFalse( $cursor->matches_dcr_client( 'Cursor', array( 'http://127.0.0.1:9999/callback' ) ) );
	}

	/**
	 * Claude Code registers from an ephemeral loopback port, which no
	 * profile owns. It therefore lands in OTHER now — recorded here because
	 * it is the deliberate cost of the fix, not an oversight: the gate the
	 * OTHER bucket applies is an admin approving a named user once.
	 */
	public function test_an_ephemeral_loopback_client_is_unattributed(): void {
		foreach ( $this->profile_provider() as $case ) {
			$profile = $case[0];
			$this->assertFalse(
				$profile->matches_dcr_client( 'claude-code', array( 'http://127.0.0.1:54321/callback' ) ),
				sprintf( 'Profile "%s" claimed an ephemeral loopback client.', $profile->get_slug() )
			);
		}
	}
}
