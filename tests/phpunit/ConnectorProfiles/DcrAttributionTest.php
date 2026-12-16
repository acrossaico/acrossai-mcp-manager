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
 * Taking the name out was not enough. `matches_dcr_client()` answers for the
 * redirect_uri SET and says yes when ANY member is vendor-owned, so a
 * registration that listed a real `claude.ai` callback NEXT TO a stranger's
 * was still handed the `claude` slug — and /authorize accepts any member of
 * the registered set as the request's redirect_uri, so the code left for the
 * stranger with Anthropic's icon above the button and the OTHER bucket's
 * mandatory approval never run. The second section below pins the per-URI
 * rule that closes that, and pins it at BOTH ends: the rule has to be the
 * same one at registration and at /authorize, or whichever end still holds
 * the loose copy decides.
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
use AcrossAI_MCP_Manager\Includes\Connectors\ConnectorProfileRegistry;
use WP_UnitTestCase;

/**
 * @covers \AcrossAI_MCP_Manager\Includes\ConnectorProfiles\ChatGPTConnectorProfile
 * @covers \AcrossAI_MCP_Manager\Includes\ConnectorProfiles\ClaudeConnectorProfile
 * @covers \AcrossAI_MCP_Manager\Includes\ConnectorProfiles\CursorConnectorProfile
 * @covers \AcrossAI_MCP_Manager\Includes\ConnectorProfiles\GeminiConnectorProfile
 * @covers \AcrossAI_MCP_Manager\Includes\ConnectorProfiles\GrokConnectorProfile
 * @covers \AcrossAI_MCP_Manager\Includes\Connectors\ConnectorProfileRegistry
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

	// ---------------------------------------------------------------------
	// The bypass that survived taking the name out: one vendor-owned URI in
	// a set is not the set being vendor-owned.
	// ---------------------------------------------------------------------

	/**
	 * The decoy registration. A genuine vendor callback, and next to it a
	 * callback on a host the attacker controls: every profile's
	 * `matches_dcr_client()` says yes to that set, because it matches on ANY
	 * member. Attribution must not.
	 *
	 * /authorize then accepts EITHER member as the request's redirect_uri —
	 * `assert_redirect_uri_or_die()` only asks whether the URI is in the
	 * registered set — so attributing this set is handing the vendor's slug,
	 * its consent branding and its per-server enable flag to a request whose
	 * code goes to the other URI.
	 *
	 * @dataProvider profile_provider
	 *
	 * @param AbstractConnectorProfile $profile  Profile under test.
	 * @param string                   $real_uri The vendor's genuine callback.
	 * @param string                   $name     A client_name naming the vendor.
	 */
	public function test_a_vendor_callback_beside_a_strangers_attributes_nothing( AbstractConnectorProfile $profile, string $real_uri, string $name ): void {
		$this->assertSame(
			'',
			ConnectorProfileRegistry::instance()->attribute_dcr_client( $name, array( $real_uri, self::EVIL_URI ) ),
			sprintf( 'A registration mixing %s\'s callback with a stranger\'s must fall into OTHER.', $profile->get_slug() )
		);
	}

	/**
	 * Order is not a way round it — the stranger's URI first must read the
	 * same as the stranger's URI last.
	 *
	 * @dataProvider profile_provider
	 *
	 * @param AbstractConnectorProfile $profile  Profile under test.
	 * @param string                   $real_uri The vendor's genuine callback.
	 * @param string                   $name     A client_name naming the vendor.
	 */
	public function test_the_strangers_callback_is_seen_whichever_end_it_sits_at( AbstractConnectorProfile $profile, string $real_uri, string $name ): void {
		$this->assertSame(
			'',
			ConnectorProfileRegistry::instance()->attribute_dcr_client( $name, array( self::EVIL_URI, $real_uri ) ),
			sprintf( 'Profile "%s" was claimed by a set whose first URI is foreign.', $profile->get_slug() )
		);
	}

	/**
	 * The other half, again: an honest registration — only the vendor's own
	 * callback — is still attributed to the vendor. Without this the case
	 * above would pass on a registry that attributes nothing at all.
	 *
	 * @dataProvider profile_provider
	 *
	 * @param AbstractConnectorProfile $profile  Profile under test.
	 * @param string                   $real_uri The vendor's genuine callback.
	 * @param string                   $name     A client_name naming the vendor (unused here).
	 */
	public function test_an_honest_registration_is_still_attributed( AbstractConnectorProfile $profile, string $real_uri, string $name ): void {
		unset( $name );

		$this->assertSame(
			$profile->get_slug(),
			ConnectorProfileRegistry::instance()->attribute_dcr_client( 'mcp-client', array( $real_uri ) ),
			sprintf( 'Profile "%s" no longer attributes its own callback.', $profile->get_slug() )
		);
	}

	/**
	 * A vendor that registers several of its own callbacks keeps its slug.
	 * Cursor is the case that proves the per-URI rule is not "one URI only":
	 * its two URIs are claimed by two different checks — `www.cursor.com` by
	 * host, `localhost:8787/callback` by the desktop loopback check — and
	 * both have to pass.
	 */
	public function test_several_callbacks_all_owned_by_one_vendor_still_attribute(): void {
		$registry = ConnectorProfileRegistry::instance();

		$this->assertSame(
			'claude',
			$registry->attribute_dcr_client(
				'Claude',
				array( 'https://claude.ai/api/mcp/auth_callback', 'https://claude.com/api/mcp/auth_callback' )
			)
		);

		$this->assertSame(
			'cursor',
			$registry->attribute_dcr_client(
				'Cursor',
				array( 'https://www.cursor.com/agents/mcp/oauth/callback', 'http://localhost:8787/callback' )
			)
		);
	}

	/**
	 * No callbacks is no evidence, and a blank entry is not a free pass: a
	 * set judged only on the members that parse would be judged on the
	 * attacker's member alone.
	 */
	public function test_an_empty_or_blank_set_attributes_nothing(): void {
		$registry = ConnectorProfileRegistry::instance();

		$this->assertSame( '', $registry->attribute_dcr_client( 'Claude', array() ) );
		$this->assertSame( '', $registry->attribute_dcr_client( 'Claude', array( '', 'https://claude.ai/api/mcp/auth_callback' ) ) );
	}

	// ---------------------------------------------------------------------
	// One rule, asked at both ends. Asserted at source level: the two call
	// sites end in a redirect or an `exit`, which is the same reason the
	// sibling controller tests in tests/phpunit/OAuthUnit read source.
	// ---------------------------------------------------------------------

	/**
	 * Read a plugin source file.
	 *
	 * @param string $relative Path relative to the plugin root.
	 * @return string
	 */
	private function source( string $relative ): string {
		$path = dirname( __DIR__, 3 ) . '/' . $relative;
		$src  = file_get_contents( $path );
		$this->assertIsString( $src, $relative . ' must be readable.' );

		return (string) $src;
	}

	/**
	 * Registration persists the verdict; /authorize re-derives it for rows
	 * that carry none. Both had their own copy of the walk, so tightening
	 * one left the other free to hand the slug back — the decoy would have
	 * been stored as OTHER and then read as `claude` at authorize time.
	 * Neither may hold a private copy of the rule.
	 *
	 * @dataProvider attribution_call_site_provider
	 *
	 * @param string $file Plugin-relative path to a file that attributes DCR clients.
	 */
	public function test_both_attribution_call_sites_use_the_shared_rule( string $file ): void {
		$src = $this->source( $file );

		$this->assertStringContainsString(
			'attribute_dcr_client(',
			$src,
			$file . ' must ask ConnectorProfileRegistry for the attribution.'
		);
		$this->assertStringNotContainsString(
			'matches_dcr_client(',
			$src,
			$file . ' must not keep its own profile walk — one loose copy of the rule is the whole bypass.'
		);
	}

	/**
	 * The two files that decide a client's connector slug.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function attribution_call_site_provider(): array {
		return array(
			'registration' => array( 'includes/OAuth/ClientRegistrationController.php' ),
			'authorize'    => array( 'includes/OAuth/AuthorizationController.php' ),
		);
	}

	// ---------------------------------------------------------------------
	// The consent screen, for a client nothing claimed.
	// ---------------------------------------------------------------------

	/**
	 * With the slug gone the decoy reaches the consent screen unattributed —
	 * and the default heading was built from `client_name`, so it still read
	 * "Claude wants to connect to your site", in the real profile's exact
	 * wording, lacking only an icon. Self-declared text may not be the
	 * subject of that sentence.
	 */
	public function test_an_unattributed_client_does_not_head_the_consent_screen_with_its_own_name(): void {
		$src = $this->source( 'includes/OAuth/AuthorizationController.php' );

		$this->assertStringContainsString(
			"'heading'             => __( 'An application wants to connect to your site'",
			$src,
			'The unattributed heading must be a fixed string, not interpolated from client_name.'
		);
		$this->assertStringNotContainsString(
			"'' !== \$client->client_name ? \$client->client_name :",
			$src,
			'client_name is back in the consent heading.'
		);
	}

	/**
	 * `https://claude.ai@evil.test/cb` reads as claude.ai and resolves to
	 * evil.test. The destination line printed the raw URI, so the one claim
	 * on the page the client cannot forge was still readable as the forgery.
	 * The controller now parses the host out and the template leads with it.
	 */
	public function test_the_consent_screen_names_the_parsed_host(): void {
		$controller = $this->source( 'includes/OAuth/AuthorizationController.php' );
		$template   = $this->source( 'templates/oauth/consent.php' );

		$this->assertStringContainsString(
			'PHP_URL_HOST',
			$controller,
			'render_consent must resolve the redirect_uri host the way an HTTP client would.'
		);
		$this->assertStringContainsString(
			'acrossai-mcp-consent__destination-host',
			$template,
			'The consent screen must give the destination host its own prominent element.'
		);
		$this->assertStringContainsString(
			'$redirect_host',
			$template,
			'The parsed host must be rendered, not merely computed.'
		);
	}
}
