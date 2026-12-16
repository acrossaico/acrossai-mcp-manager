<?php
/**
 * AuthorizationController — /authorize GET (consent) + POST (approve/deny).
 *
 * FR-004..FR-012 + Q1 audience + Q3 always-consent + RFC 9207 iss + PKCE S256.
 *
 * **Consent-surface exception applicability (Constitution §III, Feature-007 exception)**:
 *
 * The Feature-007 consent-surface exception broadens Principle III's
 * `manage_options` baseline for surfaces where a logged-in user consents on
 * their own behalf to issue a credential scoped to their own capabilities. It
 * requires five conditions be satisfied to invoke.
 *
 * F021's `/authorize` matches conditions (1), (2), (4), and (5): it verifies
 * `is_user_logged_in()` (FR-008), binds the issued token to the consenting
 * user's `user_id` (FR-011), cites this exception in this docblock with the
 * driving FR identifiers, and sources every attacker-controllable consent
 * parameter from the server-side `OAuthClients` row via S9 re-validation
 * (see `handle_post` — never trusts hidden inputs).
 *
 * F021 does NOT invoke condition (3) (operator-gated via default-OFF option).
 * Rationale: unlike Feature-007's CLI device grant, F021 is the plugin's
 * primary product surface. Gating it behind an opt-in option would mean the
 * base plugin ships an unusable OAuth server on a fresh install, and every
 * companion plugin (Claude, ChatGPT, Gemini, Copilot, ...) would have to
 * document "also toggle the base plugin's OAuth switch". F021 relies instead
 * on the F024 Phase 10 per-connector `enabled` toggle (default ON) and
 * per-connector `require_admin_approval` toggle (default OFF, FR-024-015)
 * for operator-controlled bounded blast radius on a per-connector granularity.
 *
 * The `/authorize` endpoint is only reachable when: (a) at least one connector
 * profile is registered via a companion plugin, AND (b) that connector's
 * `enabled` setting is true, AND (c) the user is on the approved list when
 * `require_admin_approval` is on. This combination provides the equivalent
 * default-OFF safety property in a more granular form than a single global
 * kill switch would.
 *
 * @package AcrossAI_MCP_Manager
 * @subpackage Includes\OAuth
 */

declare( strict_types = 1 );

namespace AcrossAI_MCP_Manager\Includes\OAuth;

use AcrossAI_MCP_Manager\Includes\Connectors\ConnectorProfileRegistry;
use AcrossAI_MCP_Manager\Includes\Database\OAuthClients\Row as ClientRow;
use AcrossAI_MCP_Manager\Includes\OAuth\Repositories\AuthCodeRepository;
use AcrossAI_MCP_Manager\Includes\OAuth\Repositories\ClientRepository;
use AcrossAI_MCP_Manager\Includes\OAuth\Security\RateLimiter;
use AcrossAI_MCP_Manager\Includes\Utilities\CacheHeaders;
use AcrossAI_MCP_Manager\Includes\OAuth\CimdRegistry;
use AcrossAI_MCP_Manager\Includes\OAuth\CimdResolver;

defined( 'ABSPATH' ) || exit;

final class AuthorizationController {

	private const NONCE_ACTION = 'acrossai_mcp_manager_oauth_authorize';

	/** @var AuthorizationController|null */
	private static $instance = null;

	/**
	 * Private constructor enforces singleton pattern.
	 */
	private function __construct() {
	}

	/**
	 * Get the singleton instance.
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * GET /authorize — validate params, gate on login, render consent.
	 *
	 * @return void
	 */
	public function handle_get(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce applies to POST; GET has no state-changing effect.
		$params = self::sanitize_authorize_params( $_GET );

		self::apply_rate_limit();

		// Validate client + redirect_uri BEFORE any redirect — if these fail we
		// render an inline error page (S9: never redirect to an untrusted URI).
		$client = self::resolve_client_or_die( $params['client_id'], $params['resource'] );
		self::assert_redirect_uri_or_die( $client, $params['redirect_uri'] );

		// Now safe to use redirect-based error reporting.
		if ( 'code' !== $params['response_type'] ) {
			self::redirect_error( $params['redirect_uri'], 'unsupported_response_type', 'Only response_type=code is supported', $params['state'] );
		}

		if ( ! PKCE::is_s256( $params['code_challenge_method'] ) ) {
			self::redirect_error( $params['redirect_uri'], 'invalid_request', 'PKCE S256 required', $params['state'] );
		}

		if ( '' === $params['code_challenge'] || 43 !== strlen( $params['code_challenge'] ) ) {
			self::redirect_error( $params['redirect_uri'], 'invalid_request', 'PKCE code_challenge (43 chars) required', $params['state'] );
		}

		if ( ! self::is_valid_resource( $params['resource'] ) ) {
			// Naming "a URL on this site" sent every operator hunting the host
			// when the path is what fails: the value has to be one MCP server's
			// endpoint, which is what the WWW-Authenticate challenge and the
			// protected-resource document both advertise.
			self::redirect_error( $params['redirect_uri'], 'invalid_target', 'The resource parameter must name an MCP server endpoint on this site.', $params['state'] );
		}

		if ( ! is_user_logged_in() ) {
			// FR-008 — send to wp-login, come back here on success.
			$current_url = self::current_authorize_url();
			// Anonymous, so a page cache will happily store it — and then
			// bounce an already-signed-in operator back to the login screen
			// on their next attempt. The third bare redirect on this path.
			CacheHeaders::send_no_store();
			wp_safe_redirect( wp_login_url( $current_url ) );
			exit;
		}

		// FR-045 — recommend `state` under WP_DEBUG.
		if ( '' === $params['state'] && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			_doing_it_wrong(
				'/authorize',
				esc_html__( 'Missing state parameter — RECOMMENDED under RFC 9700 §2.1. PKCE still protects code-injection.', 'acrossai-mcp-manager' ),
				'0.1.0'
			);
		}

		// Connector, admin-approval and Access-Control gates. Lifted out of
		// this method so the POST handler enforces exactly the same set — the
		// consent form is not a trust boundary, and a gate that lived only
		// here was skippable by posting straight to /authorize.
		self::assert_authorize_gates_or_die( $client, $params );

		self::render_consent( $client, $params );
		exit;
	}

	/**
	 * Apply the connector, admin-approval and Access-Control gates, OR
	 * redirect/render a refusal and exit.
	 *
	 * Shared by GET and POST. The consent screen is rendered by this plugin
	 * but submitted by the browser, so a gate enforced only on the GET path
	 * is enforced only against clients that choose to walk through it: a POST
	 * straight to `/authorize` reached the auth-code mint without ever
	 * consulting the connector toggle, the admin-approval list or the F015
	 * role rules. Both handlers call this before anything is issued.
	 *
	 * @param ClientRow             $client The client row resolved from the request.
	 * @param array<string, string> $params Sanitized authorize params.
	 * @return int The MCP server row id the request resolved to, or 0.
	 */
	private static function assert_authorize_gates_or_die( ClientRow $client, array $params ): int {
		// Server-wide connector gate. Prior to the Settings consolidation this
		// block was per-slug and guarded by `'' !== $slug_for_settings`, which
		// meant DCR clients that didn't match Claude/ChatGPT/Grok (e.g. Gemini)
		// bypassed enforcement entirely — a stored client with
		// `connector_slug = ''` reached this branch, failed inference, and
		// then skipped both the enable gate and the admin-approval gate.
		//
		// New model: an empty (or uninferable) slug collapses to the OTHER
		// bucket and rides on the server-wide `allow_other` toggle exposed in
		// the Settings panel as "Any other OAuth-compliant MCP client".
		// Default OFF means Gemini can register via DCR but cannot complete
		// authorize until an admin opts in. Admin approval is likewise
		// server-wide (one toggle applies to every connector on the server).
		$server_id_for_settings = self::server_id_from_client_and_resource( $client, $params['resource'] );
		$slug_for_settings      = (string) $client->connector_slug;
		if ( '' === $slug_for_settings ) {
			$slug_for_settings = self::infer_slug_from_dcr_client( $client );
		}
		$effective_slug = \AcrossAI_MCP_Manager\Includes\Connectors\ConnectorSlugDisplay::bucket( $slug_for_settings );

		// Feature 024 review (T018): the `> 0` condition is a fail-open, and is
		// being kept deliberately rather than tightened. Reviewed, not overlooked.
		//
		// `server_id_from_client_and_resource()` returns 0 only when all three
		// of its paths miss: the `resource` resolves to no server, the client
		// row's `server_id` is 0, and the client_id carries no `server-{id}-`
		// prefix. Post-F032 `server_id` is NOT NULL on every client row, so in
		// practice this is reachable only for a pre-F032 row on an install where
		// the resource also fails to resolve — e.g. the companion plugin absent
		// or below its floor.
		//
		// Failing closed there would deny every legacy connection on exactly the
		// installs least able to diagnose it, to defend a setting those installs
		// have no UI to have changed. Failing open keeps them working; the
		// audience check at TokenValidator still constrains what the resulting
		// token can reach. Revisit if the F032 migration is ever declared
		// complete and the legacy paths are removed — at that point 0 means a
		// genuine resolution bug and should be refused.
		if ( $server_id_for_settings > 0 ) {
			// Some servers are not for AI clients at all — the Fleet server
			// answers only to paired WordPress sites presenting a signature,
			// so a token minted for it here could never be used. Refused
			// before any of the connector gates below, because "this
			// connector is not enabled" would send an operator to a setting
			// that would not have helped.
			if ( \AcrossAI_MCP_Manager\Includes\Database\MCPServer\NonConnectableServers::is_excluded_id( $server_id_for_settings ) ) {
				self::redirect_error( $params['redirect_uri'], 'access_denied', \AcrossAI_MCP_Manager\Includes\Database\MCPServer\NonConnectableServers::refusal_message(), $params['state'] );
			}

			if ( ! \AcrossAI_MCP_Manager\Includes\Connectors\ConnectorSettings::is_slug_enabled_on_server( $server_id_for_settings, $effective_slug ) ) {
				self::redirect_error( $params['redirect_uri'], 'access_denied', 'This connector is not enabled on this server.', $params['state'] );
			}

			// FR-051 admin bypass preserved from the per-slug model — admins
			// with `manage_options` auto-approve themselves and land in the
			// approved list. Fires `acrossai_mcp_connector_admin_self_bypassed`
			// so forensic reviewers can differentiate self-service bypass rows
			// from explicit-reviewer approvals (SEC-L1 remediation, still
			// applicable under the server-wide storage — approved_by = user_id
			// remains the audit signal).
			//
			// Unknown clients (OTHER bucket) ALWAYS require admin approval,
			// regardless of the server-wide `require_admin_approval` toggle:
			// enabling "Any other OAuth-compliant MCP client" opts the server
			// into accepting unrecognized DCR clients at all, but each such
			// user still needs individual admin sign-off before /authorize
			// completes. Higher-risk category → hard requirement, not opt-in.
			$user_id           = get_current_user_id();
			$requires_approval = \AcrossAI_MCP_Manager\Includes\Connectors\ConnectorSlugDisplay::OTHER_SLUG === $effective_slug
				|| \AcrossAI_MCP_Manager\Includes\Connectors\ConnectorSettings::is_admin_approval_required( $server_id_for_settings );
			if ( $requires_approval
				&& ! \AcrossAI_MCP_Manager\Includes\Connectors\ConnectorSettings::is_user_approved_on_server( $server_id_for_settings, $user_id )
			) {
				if ( user_can( $user_id, 'manage_options' ) ) {
					\AcrossAI_MCP_Manager\Includes\Connectors\ConnectorSettings::add_server_approved_user( $server_id_for_settings, $user_id );

					/**
					 * Fires when an admin self-bypasses the approval gate.
					 * The slug argument is the effective bucket for the client
					 * (real profile slug, or 'other' for unrecognized DCR).
					 *
					 * @param int    $server_id      MCP server row id.
					 * @param string $connector_slug Effective connector slug.
					 * @param int    $user_id        Admin user_id (also approved_by).
					 * @param int    $timestamp      UNIX timestamp.
					 */
					do_action(
						'acrossai_mcp_connector_admin_self_bypassed',
						(int) $server_id_for_settings,
						(string) $effective_slug,
						(int) $user_id,
						time()
					);
				} else {
					\AcrossAI_MCP_Manager\Includes\Connectors\ConnectorSettings::add_server_pending_user( $server_id_for_settings, $user_id );
					self::render_pending_approval( $client, $params );
				}
			}
		}

		// F032 (F015 amendment) — Access Control connection-time gate.
		// Blocks the OAuth authorize flow for users whose roles are not in the
		// F015 allow-list. Prevents the UX pitfall where Claude/etc. show
		// "connected" but every subsequent tool call 403s (invisible to
		// operators). Fires the same observability action as the tool-call
		// gate, but with context = 'oauth_authorize' so operators can differentiate.
		// Fail-open per D19 via `user_has_server_access()` — degrades gracefully
		// if the AC package is absent, server row missing, or manager null.
		if (
			$server_id_for_settings > 0
			// Fail-open per D19: if the mcp-manager AccessControl package is absent
			// (add-on installed without base plugin, or base plugin deactivated),
			// skip the gate rather than PHP-fatal. Matches the comment above.
			&& class_exists( '\\AcrossAI_MCP_Manager\\Includes\\AccessControl\\AcrossAI_MCP_Access_Control' )
		) {
			$authorize_user_id = get_current_user_id();
			$ac                = \AcrossAI_MCP_Manager\Includes\AccessControl\AcrossAI_MCP_Access_Control::instance();
			if ( ! $ac->user_has_server_access( $authorize_user_id, $server_id_for_settings ) ) {
				do_action(
					'acrossai_mcp_access_control_denied',
					$authorize_user_id,
					(string) $server_id_for_settings,
					null,
					'oauth_authorize'
				);
				self::redirect_error(
					$params['redirect_uri'],
					'access_denied',
					'Your account does not have permission to connect to this MCP server. Contact a site administrator to request access.',
					$params['state']
				);
			}
		}

		return $server_id_for_settings;
	}

	/**
	 * POST /authorize — verify nonce, re-validate every param from DB,
	 * approve → auth code + redirect with code+state+iss; deny → redirect
	 * with access_denied+state+iss.
	 *
	 * @return void
	 */
	public function handle_post(): void {
		self::apply_rate_limit();

		// The nonce action is derived from the submitted request, so the params
		// have to be read before the nonce can be checked. Reading is not
		// acting — nothing below the check runs until it passes.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified immediately below.
		$params = self::sanitize_authorize_params( $_POST );

		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST['_wpnonce'] ) ), self::nonce_action( $params ) ) ) {
			MessagePage::render(
				403,
				__( 'Session expired', 'acrossai-mcp-manager' ),
				array(
					__( 'Your session expired before the connection could be completed. Please start the connection again from your AI app.', 'acrossai-mcp-manager' ),
				)
			);
		}

		// S9 — re-validate every param from DB, DO NOT trust hidden inputs alone.
		$client = self::resolve_client_or_die( $params['client_id'], $params['resource'] );
		self::assert_redirect_uri_or_die( $client, $params['redirect_uri'] );

		if ( ! PKCE::is_s256( $params['code_challenge_method'] ) || 43 !== strlen( $params['code_challenge'] ) ) {
			self::redirect_error( $params['redirect_uri'], 'invalid_request', 'PKCE S256 required', $params['state'] );
		}
		if ( ! self::is_valid_resource( $params['resource'] ) ) {
			self::redirect_error( $params['redirect_uri'], 'invalid_target', 'The resource parameter must name an MCP server endpoint on this site.', $params['state'] );
		}
		if ( ! is_user_logged_in() ) {
			// Unlike GET (which bounces to wp-login and resumes), a POST's
			// form params are gone — a login link could not resume the flow,
			// so render a plain styled page instead.
			MessagePage::render(
				403,
				__( 'Sign-in required', 'acrossai-mcp-manager' ),
				array(
					__( 'You were signed out before the connection could be completed. Please sign in to WordPress, then start the connection again from your AI app.', 'acrossai-mcp-manager' ),
				)
			);
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified above.
		$action = isset( $_POST['authorize_action'] ) ? sanitize_key( (string) wp_unslash( $_POST['authorize_action'] ) ) : '';

		if ( 'deny' === $action ) {
			/**
			 * Action: acrossai_mcp_manager_oauth_authorization_denied
			 */
			do_action( 'acrossai_mcp_manager_oauth_authorization_denied', $params['client_id'], $params['redirect_uri'], 'user_denied' );

			self::redirect_error( $params['redirect_uri'], 'access_denied', 'User denied the authorization request.', $params['state'] );
		}

		if ( 'approve' !== $action ) {
			self::redirect_error( $params['redirect_uri'], 'invalid_request', 'Missing or invalid authorize_action', $params['state'] );
		}

		// The same connector, admin-approval and Access-Control gates the GET
		// path applies. They used to run only before the consent screen, which
		// made them advisory: a POST carrying its own params reached the mint
		// below with none of them consulted.
		//
		// F032 (T038) — the gates resolve server_id from the RFC 8707 `resource`
		// param at authorize time (the same route-matching walk the
		// connector-settings gate needs), so the auth code is stamped with what
		// they were evaluated against. TokenController inherits it at
		// code-exchange without re-parsing the resource URL.
		$server_id_for_auth_code = self::assert_authorize_gates_or_die( $client, $params );

		// Approve — mint an auth code, redirect with code + state + iss.
		$issued = AuthCodeRepository::create(
			array(
				'client_id'             => $params['client_id'],
				// F032 (T038) — server binding captured at authorize time (FR-011).
				'server_id'             => $server_id_for_auth_code,
				'user_id'               => get_current_user_id(),
				'redirect_uri'          => $params['redirect_uri'],
				'code_challenge'        => $params['code_challenge'],
				'code_challenge_method' => 'S256',
				'scope'                 => 'mcp',
				'resource'              => $params['resource'],
			)
		);

		$callback = add_query_arg(
			array(
				'code'  => rawurlencode( $issued['raw'] ),
				'state' => rawurlencode( $params['state'] ),
				'iss'   => rawurlencode( DiscoveryController::issuer() ),
			),
			$params['redirect_uri']
		);

		// This 302 carries `code=<authorization code>` in its Location. Every
		// other OAuth response path sends no-store; these two redirects went
		// out bare because wp_redirect() sends no cache headers of its own.
		// Codes are single-use and PKCE-bound and most page caches skip
		// logged-in requests, so this is hardening rather than a live hole —
		// but an aggressive edge cache is exactly the environment the rest of
		// this module is written for.
		CacheHeaders::send_no_store();
		wp_redirect( $callback ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Redirect target byte-validated against client's registered URIs.
		exit;
	}

	/**
	 * The consent nonce action for ONE authorization request.
	 *
	 * `NONCE_ACTION` on its own is a single action for the whole site, valid
	 * for a user for as long as the tick lasts and against any request body.
	 * `handle_post` re-reads client_id, resource and redirect_uri from that
	 * body, so one token minted on one consent screen approved whatever
	 * request a later POST happened to carry — a different client, a
	 * different server, a different PKCE challenge.
	 *
	 * Binding the action to the request's own parameters makes the token
	 * usable only for the consent it was rendered with. The parts are
	 * length-prefixed so a `|` inside `state` cannot make one request's
	 * parameters serialize as another's.
	 *
	 * @param array<string, string> $params Sanitized authorize params.
	 * @return string
	 */
	private static function nonce_action( array $params ): string {
		$bound = '';
		foreach ( array( 'client_id', 'resource', 'redirect_uri', 'code_challenge', 'state' ) as $key ) {
			$value  = (string) ( $params[ $key ] ?? '' );
			$bound .= strlen( $value ) . ':' . $value . '|';
		}

		return self::NONCE_ACTION . '_' . hash( 'sha256', $bound );
	}

	/**
	 * @param array<string, mixed> $raw Raw input array ($_GET or $_POST).
	 * @return array<string, string>
	 */
	private static function sanitize_authorize_params( array $raw ): array {
		$string_field = static function ( $v ): string {
			return is_scalar( $v ) ? (string) $v : '';
		};

		return array(
			'response_type'         => $string_field( $raw['response_type'] ?? '' ),
			'client_id'             => $string_field( $raw['client_id'] ?? '' ),
			'redirect_uri'          => $string_field( $raw['redirect_uri'] ?? '' ),
			'code_challenge'        => $string_field( $raw['code_challenge'] ?? '' ),
			'code_challenge_method' => $string_field( $raw['code_challenge_method'] ?? '' ),
			'state'                 => $string_field( $raw['state'] ?? '' ),
			'scope'                 => $string_field( $raw['scope'] ?? '' ),
			'resource'              => $string_field( $raw['resource'] ?? '' ),
		);
	}

	/**
	 * Look up the client OR render an inline error page and exit.
	 *
	 * When the CIMD kill switch is ON (filter `acrossai_mcp_manager_cimd_enabled`
	 * returns true — default false), URL-shaped client_ids are routed through
	 * CimdResolver first. Any CIMD failure (untrusted host, fetch error, doc
	 * validation) falls through to the standard DCR lookup below, so this
	 * path is strictly additive and cannot break existing DCR clients.
	 *
	 * Security posture (Feature 007):
	 *   - Kill switch defaults OFF — no behavior change on upgrade.
	 *   - CIMD only ever fetches allowlisted publisher hosts (SSRF gate in
	 *     CimdRegistry).
	 *   - Persisted CIMD clients have `token_endpoint_auth_method='none'`
	 *     enforced at persist time (defense in depth against a compromised
	 *     publisher document flipping to `client_secret_post`).
	 *   - CIMD-persisted clients still hit the Feature-024 per-connector
	 *     `require_admin_approval` gate — CIMD verification is publisher-level,
	 *     not per-user, so operator admin-approval remains the per-user
	 *     authorization boundary.
	 *
	 * @param string $client_id    The client_id from the authorize request.
	 * @param string $resource_url The `?resource=` param (already validated by is_valid_resource).
	 * @return ClientRow
	 * @since 0.5.2 CIMD path added behind acrossai_mcp_manager_cimd_enabled filter.
	 */
	private static function resolve_client_or_die( string $client_id, string $resource_url = '' ): ClientRow {
		/**
		 * Kill switch for the CIMD client-trust path. Defaults false —
		 * operators must explicitly opt in via:
		 *     add_filter( 'acrossai_mcp_manager_cimd_enabled', '__return_true' );
		 *
		 * Rationale: CIMD is a new client-registration model; keeping it
		 * off by default means the upgrade to 0.5.2 changes NO runtime
		 * behavior. Once an operator has reviewed the trusted-publisher
		 * list (`acrossai_mcp_manager_cimd_trusted_publishers`) and is
		 * comfortable with the SSRF gate, they flip this on.
		 *
		 * @param bool   $enabled   Whether CIMD resolution is active.
		 * @param string $client_id The client_id being resolved (informational).
		 * @return bool
		 * @since 0.5.2
		 */
		$cimd_on = (bool) apply_filters( 'acrossai_mcp_manager_cimd_enabled', false, $client_id );

		if ( $cimd_on && CimdRegistry::looks_like_cimd_url( $client_id ) ) {
			$server_id = self::server_id_from_resource( $resource_url );
			$resolved  = CimdResolver::instance()->resolve( $client_id, $server_id );
			if ( null !== $resolved ) {
				return $resolved;
			}
			// CIMD returned null → fall through to standard DCR lookup below.
			// A URL-shaped client_id may also exist as a DCR row (a client that
			// registered its metadata URL via /oauth/register); this preserves
			// that path.
		}

		$client = ClientRepository::find_by_id( $client_id );
		if ( null === $client ) {
			self::render_inline_error(
				400,
				__( 'Invalid client_id.', 'acrossai-mcp-manager' )
			);
		}
		return $client;
	}

	/**
	 * Assert the redirect_uri matches the client's registered set OR
	 * render an inline error page (S9).
	 *
	 * Matching rules:
	 *   1. Exact byte-match (default — HTTPS and every non-loopback URI).
	 *   2. RFC 8252 §7.3 exception for LOOPBACK redirect URIs: the
	 *      authorization server MUST accept any port at request time,
	 *      because native apps (Claude Code CLI, Codex, etc.) obtain an
	 *      ephemeral port from the OS at connection time — the port they
	 *      registered with won't necessarily be the port they call back on.
	 *      Applies only when BOTH the registered and incoming URIs resolve
	 *      to a loopback host (127.0.0.1, ::1, or localhost). Scheme, host,
	 *      path, query, and fragment must still all match exactly.
	 *
	 * Security note: loopback URIs are RFC 8252's designated safe form for
	 * native apps precisely because a callback to `http://127.0.0.1:{port}`
	 * can only reach the process that bound that port on the user's own
	 * machine — port variance doesn't widen the attack surface.
	 *
	 * @param ClientRow $client
	 * @param string    $redirect_uri
	 */
	private static function assert_redirect_uri_or_die( ClientRow $client, string $redirect_uri ): void {
		$registered = $client->decoded_redirect_uris();
		foreach ( $registered as $known ) {
			if ( hash_equals( (string) $known, $redirect_uri ) ) {
				return;
			}
			if ( self::loopback_uris_match_ignoring_port( (string) $known, $redirect_uri ) ) {
				return;
			}
		}
		self::render_inline_error(
			400,
			__( 'Invalid redirect_uri for this client.', 'acrossai-mcp-manager' )
		);
	}

	/**
	 * RFC 8252 §7.3 helper — return true iff both URIs are loopback and
	 * differ ONLY in port (scheme + host + path + query + fragment all
	 * match). Callers use this as a fallback comparison after the strict
	 * byte-match fails.
	 *
	 * Loopback hosts recognized (per RFC 8252 §7.3): `127.0.0.1`, `::1`,
	 * and the string literal `localhost`. Host comparison is
	 * case-insensitive (DNS); scheme comparison is case-insensitive per
	 * RFC 3986; path/query/fragment comparison is byte-exact.
	 *
	 * A non-loopback URI on either side short-circuits to false — the
	 * exception is strictly scoped so a badly-configured whitelist can't
	 * accidentally loosen matching for HTTPS callbacks.
	 *
	 * @param string $known    URI as registered.
	 * @param string $incoming URI from the current /authorize request.
	 * @return bool
	 */
	private static function loopback_uris_match_ignoring_port( string $known, string $incoming ): bool {
		$loopback_hosts = array( '127.0.0.1', '::1', 'localhost' );

		$pa = wp_parse_url( $known );
		$pb = wp_parse_url( $incoming );
		if ( ! is_array( $pa ) || ! is_array( $pb ) ) {
			return false;
		}

		// wp_parse_url() returns IPv6 hosts wrapped in brackets (`[::1]`).
		// Strip them so the comparison matches the bare RFC 4291 form.
		$normalize_host = static function ( string $h ): string {
			$h = strtolower( $h );
			if ( '' !== $h && '[' === $h[0] && ']' === substr( $h, -1 ) ) {
				$h = substr( $h, 1, -1 );
			}
			return $h;
		};
		$ha             = $normalize_host( (string) ( $pa['host'] ?? '' ) );
		$hb             = $normalize_host( (string) ( $pb['host'] ?? '' ) );
		if ( '' === $ha || $ha !== $hb ) {
			return false;
		}
		if ( ! in_array( $ha, $loopback_hosts, true ) ) {
			return false;
		}

		if ( strtolower( (string) ( $pa['scheme'] ?? '' ) ) !== strtolower( (string) ( $pb['scheme'] ?? '' ) ) ) {
			return false;
		}
		if ( ! hash_equals( (string) ( $pa['path'] ?? '' ), (string) ( $pb['path'] ?? '' ) ) ) {
			return false;
		}
		if ( ! hash_equals( (string) ( $pa['query'] ?? '' ), (string) ( $pb['query'] ?? '' ) ) ) {
			return false;
		}
		if ( ! hash_equals( (string) ( $pa['fragment'] ?? '' ), (string) ( $pb['fragment'] ?? '' ) ) ) {
			return false;
		}
		return true;
	}

	/**
	 * True iff $resource_url names an MCP server endpoint on this site (or on
	 * loopback for dev).
	 *
	 * Scheme and host alone are NOT enough. This method used to stop there, so
	 * `?resource=https://site/wp-json` validated — and the value rides verbatim
	 * onto the auth code and both tokens, where `TokenValidator` treated the
	 * stored path as the audience. A grant for a bare prefix was therefore a
	 * bearer credential for every REST route beneath it (`/wp/v2/users`,
	 * `/wp/v2/plugins`) as the consenting user, with every MCP-layer gate
	 * bypassed because the request never reached an MCP route. The path has to
	 * resolve to one server row for the audience to mean anything.
	 *
	 * The loopback allowance is likewise scoped to a site that is ITSELF on
	 * loopback. It never compared the host to the site at all, so
	 * `http://localhost/wp-json/<ns>/<route>` was a consentable audience on a
	 * production site — inert, because no request to that production site ever
	 * carries a loopback host, but still a grant naming a host that is not this
	 * site. A developer whose `home_url()` is `http://localhost:8080` keeps the
	 * cross-loopback-host latitude the allowance was added for.
	 *
	 * @param string $resource_url Candidate resource URL from `?resource=` param.
	 * @return bool
	 */
	private static function is_valid_resource( string $resource_url ): bool {
		if ( '' === $resource_url ) {
			return false;
		}

		$parts = wp_parse_url( $resource_url );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) ) {
			return false;
		}

		$scheme = strtolower( (string) $parts['scheme'] );
		$host   = strtolower( (string) $parts['host'] );

		$loopback_hosts = array( '127.0.0.1', 'localhost', '::1' );
		$site_host      = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

		if ( in_array( $host, $loopback_hosts, true ) ) {
			if ( ! in_array( $site_host, $loopback_hosts, true ) ) {
				return false;
			}
			if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
				return false;
			}
		} else {
			if ( 'https' !== $scheme ) {
				// Allow http for local dev where home_url() may be http.
				$site_parts = wp_parse_url( home_url() );
				if ( ! is_array( $site_parts ) || strtolower( (string) ( $site_parts['scheme'] ?? '' ) ) !== $scheme ) {
					return false;
				}
			}

			if ( ! hash_equals( $site_host, $host ) ) {
				return false;
			}
		}

		// The path must name a server row. `DiscoveryController::is_known_resource()`
		// already gates the protected-resource document on the same test, so a
		// resource that fails here never had metadata to be discovered through.
		return self::server_id_from_resource( $resource_url ) > 0;
	}

	/**
	 * Redirect back to the client with an OAuth error.
	 *
	 * @param string $redirect_uri
	 * @param string $error
	 * @param string $description
	 * @param string $state
	 * @return void
	 */
	private static function redirect_error( string $redirect_uri, string $error, string $description, string $state ): void {
		$args = array(
			'error'             => rawurlencode( $error ),
			'error_description' => rawurlencode( $description ),
			'iss'               => rawurlencode( DiscoveryController::issuer() ),
		);
		if ( '' !== $state ) {
			$args['state'] = rawurlencode( $state );
		}

		// Matches the success redirect above and every sibling OAuth path.
		CacheHeaders::send_no_store();
		wp_redirect( add_query_arg( $args, $redirect_uri ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- URI already byte-validated against client's registered set.
		exit;
	}

	/**
	 * Render an inline error page and exit — used ONLY when we cannot trust
	 * the redirect_uri (unknown client or mismatched URI). Routes through
	 * the shared styled MessagePage template; still strictly inline (S9 —
	 * never redirects to an unvalidated URI).
	 *
	 * @param int    $status
	 * @param string $message
	 * @return never
	 */
	private static function render_inline_error( int $status, string $message ): void {
		MessagePage::render(
			$status,
			__( 'Connection problem', 'acrossai-mcp-manager' ),
			array(
				$message,
				__( 'The AI application sent an invalid connection request. Please try connecting again from your AI app.', 'acrossai-mcp-manager' ),
			)
		);
	}

	/**
	 * Q3 — render consent template on every request. No memoization.
	 *
	 * @param ClientRow             $client
	 * @param array<string, string> $params Sanitized authorize params. Consumed by the required template.
	 * @return void
	 */
	private static function render_consent( ClientRow $client, array $params ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- $params consumed by required template via `require`.
		$profile = '' !== $client->connector_slug
			? ConnectorProfileRegistry::instance()->get_profile( $client->connector_slug )
			: null;

		// An unattributed client gets a FIXED heading. It used to be built
		// from `client_name`, so a registration that called itself "Claude"
		// still headed this page with "Claude wants to connect to your
		// site" — the same sentence the real profile renders, in the
		// identical wording, missing only an icon nobody is looking for.
		// Self-declared text is not allowed to be the subject of our
		// sentence; it is shown below as what the client calls itself,
		// labelled, where no claim of ours stands behind it.
		$branding = null !== $profile
			? $profile->get_consent_branding()
			: array(
				'heading'             => __( 'An application wants to connect to your site', 'acrossai-mcp-manager' ),
				'subtitle'            => __( 'This will allow the application to access the MCP tools you have exposed on this server.', 'acrossai-mcp-manager' ),
				'permissions_bullets' => array(),
			);

		$connector_icon = null !== $profile ? $profile->get_icon_url() : '';
		// Rendered only for an unattributed client, and only as a quoted,
		// labelled claim — never as the heading.
		$client_name = null === $profile ? $client->client_name : '';

		// The host the authorization code actually leaves to. Naming the raw
		// redirect_uri was not enough: a reader scanning
		// `https://claude.ai@evil.test/cb` sees `claude.ai`, while the
		// userinfo delimiter makes the host `evil.test` — which is where the
		// code goes. `wp_parse_url()` answers the same question the HTTP
		// client will, so the template leads with its answer. Empty only for
		// a URI with no authority at all, where the template falls back to
		// the full string.
		$redirect_host = '';
		if ( '' !== ( $params['redirect_uri'] ?? '' ) ) {
			$redirect_host = (string) wp_parse_url( (string) $params['redirect_uri'], PHP_URL_HOST );
		}

		$current_user = wp_get_current_user();
		$post_url     = home_url( '/authorize' );
		$nonce_action = self::nonce_action( $params );

		CacheHeaders::send_no_store();
		header( 'Content-Type: text/html; charset=utf-8' );

		$template = plugin_dir_path( __DIR__ ) . '../templates/oauth/consent.php';
		if ( ! file_exists( $template ) ) {
			// Fallback path relative to includes/OAuth/.
			$template = dirname( __DIR__, 2 ) . '/templates/oauth/consent.php';
		}
		require $template;
	}

	/**
	 * Reconstruct the current /authorize URL for wp_login redirect_to.
	 *
	 * @return string
	 */
	private static function current_authorize_url(): string {
		$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '/authorize';
		return home_url( $path );
	}

	/**
	 * Apply the 60/IP/60s rate-limit shared by /authorize and /token.
	 *
	 * @return void
	 */
	private static function apply_rate_limit(): void {
		$check = RateLimiter::check( 'authorize', RateLimiter::client_ip(), 60, 60 );
		if ( $check instanceof \WP_Error ) {
			// /authorize is a browser surface — render the styled HTML page
			// (the /token endpoint keeps its own JSON 429). Retry-After and
			// the 429 status are preserved verbatim.
			MessagePage::render(
				429,
				__( 'Too many attempts', 'acrossai-mcp-manager' ),
				array(
					__( 'You have made too many authorization attempts. Please wait 60 seconds and try again from your AI app.', 'acrossai-mcp-manager' ),
				),
				array( 'headers' => array( 'Retry-After: 60' ) )
			);
		}
	}

	/**
	 * F024 helper — figure out which MCP server row a client + resource belong to.
	 *
	 * Two paths:
	 *   1. Admin-generated client: parse `server-{id}` prefix from client_id.
	 *      This is the Q2 client_id format (`server-{server_id}-{slug}-{rand8}`)
	 *      shipped in F021 Phase 3.
	 *   2. DCR-registered client (or any client with no server prefix):
	 *      compare the resource URL's path against the `server_route_namespace +
	 *      server_route` of every enabled server row until we find a match.
	 *
	 * Returns 0 if we can't resolve, in which case the ConnectorSettings gate
	 * falls back to "no enforcement" and lets the request proceed.
	 *
	 * @param ClientRow $client      The OAuth client row.
	 * @param string    $resource_url The resource URL from the authorize params.
	 * @return int
	 */
	private static function server_id_from_client_and_resource( ClientRow $client, string $resource_url ): int {
		// Path 0 (F032, canonical): `server_id` is a first-class NOT NULL column on the client row.
		// This is the authoritative source of truth post-F032. The two legacy fallback paths below
		// exist only as defense-in-depth for the theoretical case of a row created between F032
		// deployment and its migration completing (should not happen — FR-028 gate blocks that).
		// Historical: pre-F032 this method parsed the `server-{id}-` prefix from client_id which
		// broke silently for DCR clients (random hex client_id) — see the git log at
		// AuthorizationController.php:459.
		// Path 0 (RFC 8707): the `resource` the client is asking to be authorized
		// FOR wins over the server it happened to REGISTER against. Authorize
		// already requires a valid `resource` (is_valid_resource rejects empty),
		// and a single MCP host may hold connectors to several servers on this
		// site. Deferring to $client->server_id here meant the connector-enabled,
		// admin-approval and Access-Control gates below were all evaluated
		// against the wrong server row, and the auth code was stamped with it —
		// so a second connector could never authenticate against its own server.
		$resource_server_id = self::server_id_from_resource( $resource_url );
		if ( $resource_server_id > 0 ) {
			return $resource_server_id;
		}

		// Path 1 (F032): `server_id` is a first-class NOT NULL column on the
		// client row — the registration binding, used when the resource does not
		// resolve (e.g. mcp-manager absent).
		if ( (int) $client->server_id > 0 ) {
			return (int) $client->server_id;
		}

		// Path 2 (legacy fallback): parse from admin-generated client_id.
		if ( preg_match( '/\Aserver-(\d+)-/', (string) $client->client_id, $m ) ) {
			return (int) $m[1];
		}

		return 0;
	}

	/**
	 * Resolve `?resource=` URL → MCP server row id, without needing a
	 * ClientRow. Extracted from Path 2 above so CIMD (which resolves the
	 * client BEFORE it has a Row) can share the mapping.
	 *
	 * Add-on dependency guard: requires mcp-manager's MCPServer\Query. When
	 * absent (base plugin missing or pre-Feature-021), returns 0 so callers
	 * can degrade cleanly instead of PHP-fatal.
	 *
	 * Matches the server route EXACTLY (trailing slash aside). A sub-path used
	 * to resolve too, on the assumption that an MCP transport may address one.
	 * It may not: `HttpTransport::register_routes()` registers a single route
	 * per server. The allowance instead handed `is_valid_resource()` a whole
	 * subtree of consentable audiences — and since neither side of the audience
	 * comparison normalizes dot segments, `…/<route>/../../../wp-admin/admin-ajax.php`
	 * resolved to a server row here and then byte-matched a request whose raw
	 * `REQUEST_URI` carried the same segments, which Apache leaves un-collapsed
	 * while serving the collapsed target. `rest_route_path()` closes that half;
	 * this one removes the subtree it was reached through.
	 *
	 * @param string $resource_url The `?resource=` query parameter (already validated by is_valid_resource).
	 * @return int Server row id, or 0 if not resolvable.
	 * @since 0.5.2 (F007)
	 */
	public static function server_id_from_resource( string $resource_url ): int {
		$resource_path = self::rest_route_path( $resource_url );
		if ( '' === $resource_path ) {
			return 0;
		}

		if ( ! class_exists( '\\AcrossAI_MCP_Manager\\Includes\\Database\\MCPServer\\Query' ) ) {
			return 0;
		}

		$servers = \AcrossAI_MCP_Manager\Includes\Database\MCPServer\Query::instance()->query( array( 'number' => 100 ) );
		if ( empty( $servers ) ) {
			return 0;
		}

		foreach ( $servers as $server_row ) {
			$namespace = '' !== $server_row->server_route_namespace ? (string) $server_row->server_route_namespace : 'mcp';
			$route     = (string) $server_row->server_route;
			if ( '' === $route ) {
				continue;
			}
			$server_path = self::rest_route_path( rest_url( trailingslashit( $namespace ) . $route ) );
			if ( '' === $server_path ) {
				continue;
			}
			if ( hash_equals( $server_path, $resource_path ) ) {
				return (int) $server_row->id;
			}
		}
		return 0;
	}

	/**
	 * The REST route path a URL identifies, in the one form both sides of an
	 * audience comparison can be byte-compared in — or '' when the URL cannot
	 * be compared safely at all.
	 *
	 * Two things the raw `path` component gets wrong:
	 *
	 *  - Plain permalinks. `rest_url()` returns
	 *    `https://site/?rest_route=/<ns>/<route>`, whose path is just `/`. Read
	 *    the path alone and every server row became unresolvable on that
	 *    configuration, so `/authorize` answered `invalid_target` for every
	 *    request and OAuth was unavailable outright. WordPress itself resolves
	 *    `rest_route` from `$_GET` ahead of the rewrite's own query var, so it
	 *    is read first here too: on a pretty-permalink site
	 *    `/wp-json/<ns>/<route>?rest_route=/wp/v2/users` serves the CORE route,
	 *    and the path alone would have named the MCP one.
	 *  - Dot segments. `TokenValidator::current_request_url()` builds from the
	 *    raw `REQUEST_URI`, which Apache leaves un-collapsed while serving the
	 *    collapsed target, so `…/<route>/../../../wp-admin/admin-ajax.php` could
	 *    byte-match a stored resource carrying the same segments. Nothing
	 *    legitimate sends them, so a `.` or `..` segment makes the URL
	 *    incomparable rather than something to collapse and then trust.
	 *
	 * @param string $url Absolute or root-relative URL.
	 * @return string Route path without a trailing slash, or '' when unusable.
	 * @since 0.4.11
	 */
	public static function rest_route_path( string $url ): string {
		if ( '' === $url ) {
			return '';
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return '';
		}

		$path = isset( $parts['path'] ) ? (string) $parts['path'] : '';

		if ( ! empty( $parts['query'] ) ) {
			$query = array();
			wp_parse_str( (string) $parts['query'], $query );
			if ( isset( $query['rest_route'] ) && is_string( $query['rest_route'] ) && '' !== $query['rest_route'] ) {
				$path = '/' . ltrim( $query['rest_route'], '/' );
			}
		}

		$path = rtrim( $path, '/' );
		if ( '' === $path ) {
			return '';
		}

		// Decode BEFORE splitting, not per segment: the server decodes before it
		// collapses the path while `REQUEST_URI` keeps the escapes, so both
		// `%2e%2e` and a separator smuggled in as `%2f` have to be seen.
		foreach ( explode( '/', rawurldecode( $path ) ) as $segment ) {
			if ( '.' === $segment || '..' === $segment ) {
				return '';
			}
		}

		return $path;
	}

	/**
	 * F024 helper — for a DCR-registered client (connector_slug empty), ask
	 * the registry which profile the registration belongs to.
	 *
	 * This used to walk the profiles here with its own copy of the rule,
	 * taking the first that claimed the redirect_uri SET. That is the same
	 * any-member match the registration endpoint used, so a registration
	 * carrying a vendor callback and a stranger's was read as the vendor's
	 * at BOTH ends — and tightening only the endpoint would have left this
	 * one handing the slug straight back. One rule, in
	 * `ConnectorProfileRegistry::attribute_dcr_client()`, asked from both.
	 *
	 * @param ClientRow $client The client row being consulted.
	 * @return string
	 */
	private static function infer_slug_from_dcr_client( ClientRow $client ): string {
		return ConnectorProfileRegistry::instance()->attribute_dcr_client(
			(string) $client->client_name,
			$client->decoded_redirect_uris()
		);
	}

	/**
	 * F024 FR-024-015 — render a lightweight "pending admin approval"
	 * page instead of the consent screen. No form, no nonce (nothing to
	 * submit). The user just closes this and waits for the admin. Routed
	 * through the shared MessagePage template; shows the connector's icon
	 * when the client resolves to a registered profile.
	 *
	 * @param ClientRow             $client Client row.
	 * @param array<string, string> $params Sanitized authorize params.
	 * @return never
	 */
	private static function render_pending_approval( ClientRow $client, array $params ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- $params reserved for a richer template later.
		$profile = '' !== $client->connector_slug
			? ConnectorProfileRegistry::instance()->get_profile( $client->connector_slug )
			: null;

		$extra = array();
		if ( null !== $profile && '' !== $profile->get_icon_url() ) {
			$extra['icon_url'] = $profile->get_icon_url();
		}

		MessagePage::render(
			200,
			__( 'Waiting for admin approval', 'acrossai-mcp-manager' ),
			array(
				__( 'This connector requires an administrator to approve your access before you can complete the connection.', 'acrossai-mcp-manager' ),
				__( 'Your request has been recorded. You can close this window — the administrator will notify you when access is granted, and you can retry the connection from your AI client at that point.', 'acrossai-mcp-manager' ),
			),
			$extra
		);
	}
}
