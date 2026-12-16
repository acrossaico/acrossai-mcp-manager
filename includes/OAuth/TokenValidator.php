<?php
/**
 * Bearer-token authenticator on `determine_current_user @ 20` (Feature 021).
 *
 * FR-024/FR-025/FR-026 + Q1 audience-binding + SC-011 short-circuit.
 *
 * @package AcrossAI_MCP_Manager
 * @subpackage Includes\OAuth
 */

declare( strict_types = 1 );

namespace AcrossAI_MCP_Manager\Includes\OAuth;

use AcrossAI_MCP_Manager\Includes\Connectors\ConnectorSettings;
use AcrossAI_MCP_Manager\Includes\Connectors\ConnectorSlugDisplay;
use AcrossAI_MCP_Manager\Includes\Database\OAuthTokens\Row as TokenRow;
use AcrossAI_MCP_Manager\Includes\OAuth\Repositories\AccessTokenRepository;
use AcrossAI_MCP_Manager\Includes\OAuth\Repositories\ClientRepository;
use AcrossAI_MCP_Manager\Includes\OAuth\Security\SecretsVault;
use AcrossAI_MCP_Manager\Includes\Utilities\ActivityLogConstants;

defined( 'ABSPATH' ) || exit;

final class TokenValidator {

	/** @var TokenValidator|null */
	private static $instance = null;

	/**
	 * FR-025 static recursion guard. A downstream `current_user_can` call
	 * mid-lookup MUST NOT re-trigger the filter.
	 *
	 * @var bool
	 */
	private static $resolving = false;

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
	 * `determine_current_user @ 20` callback.
	 *
	 * On any failure path returns `$user_id` unchanged (never partial auth,
	 * never fake-authenticate). Short-circuits before any DB call when no
	 * bearer header is present (SC-011).
	 *
	 * @param int|false|null $user_id Value from prior filters.
	 * @return int|false|null
	 */
	public function authenticate( $user_id ) {
		if ( self::$resolving ) {
			return $user_id;
		}

		if ( is_int( $user_id ) && $user_id > 0 ) {
			// Already authenticated (cookies, application password). Skip.
			return $user_id;
		}

		$raw_token = self::read_bearer_token();
		if ( null === $raw_token ) {
			return $user_id;
		}

		self::$resolving = true;
		try {
			$row = AccessTokenRepository::find_by_hash( SecretsVault::hash( $raw_token ) );
			if ( null === $row ) {
				return $user_id;
			}

			if ( 'access' !== $row->token_type ) {
				// Refresh tokens are NOT bearer credentials.
				return $user_id;
			}

			if ( ! $row->is_active( gmdate( 'Y-m-d H:i:s' ) ) ) {
				return $user_id;
			}

			if ( ! self::audience_matches_request( $row ) ) {
				// Q1 audience-binding — cross-server invocation = anonymous.
				return $user_id;
			}

			if ( ! self::connector_enabled_for_token( $row ) ) {
				// FR-006 / mcp-manager FR-024-017 — defensive layer. Disabling a
				// connector already mass-revokes its tokens in the same request
				// (ConnectorAdminController::handle_save_server_settings), so a
				// live token for a disabled connector should not exist. This
				// catches the races that revocation cannot: a token minted
				// between the settings read and the revoke sweep, a request
				// already in flight when the sweep ran, or a row the sweep
				// missed because its client was attributed to the connector
				// after the fact. Specified in 024-connectors-nested-tabs and
				// never implemented until Feature 024.
				return $user_id;
			}

			$resolved = (int) $row->user_id;

			/**
			 * Fires after a bearer token has been validated successfully.
			 *
			 * Fire-and-forget (D19): the return value is ignored and listeners
			 * must not throw — this method's own flow has to complete whatever
			 * happens downstream.
			 *
			 * Exists so the activity log can record HOW a client authenticated.
			 * This method resolves the client row and then discards it, so by
			 * the time the adapter's observability handler runs, nothing else
			 * can tell an AI connector from a bare DCR client. An action rather
			 * than a direct call into Observability keeps this module unaware
			 * of that one (Constitution Principle V); the listener is wired in
			 * Main.php per A1.
			 *
			 * @since 0.4.4
			 *
			 * The third parameter was added in 0.4.8 for the clients registry
			 * (F104), which needs an identity that survives both a renamed
			 * client and a changed user agent. The slug and name cannot
			 * supply one: a bare DCR client has no slug, and two clients may
			 * share a name. Appended rather than inserted, so a listener
			 * registered for two arguments keeps working untouched.
			 *
			 * @param string $connector_slug Connector slug, or '' for a bare client.
			 * @param string $client_name    Client display name, or ''.
			 * @param string $client_id      OAuth client id from the token row.
			 */
			do_action(
				ActivityLogConstants::ACTION_OAUTH_TOKEN_VALIDATED,
				isset( $row->connector_slug ) ? (string) $row->connector_slug : '',
				isset( $row->client_name ) ? (string) $row->client_name : '',
				(string) $row->client_id
			);

			return $resolved > 0 ? $resolved : $user_id;
		} finally {
			self::$resolving = false;
		}
	}

	/**
	 * Read the raw bearer token from the request. Tries 4 header source
	 * fallbacks so proxied SAPI setups don't lose the header.
	 *
	 * @return string|null
	 */
	private static function read_bearer_token(): ?string {
		$candidates = array();

		if ( isset( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
			$candidates[] = (string) $_SERVER['HTTP_AUTHORIZATION'];
		}
		if ( isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
			$candidates[] = (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
		}
		if ( function_exists( 'apache_request_headers' ) ) {
			$apache = apache_request_headers();
			if ( is_array( $apache ) && isset( $apache['Authorization'] ) ) {
				$candidates[] = (string) $apache['Authorization'];
			}
		}
		if ( function_exists( 'getallheaders' ) ) {
			$all = getallheaders();
			if ( is_array( $all ) && isset( $all['Authorization'] ) ) {
				$candidates[] = (string) $all['Authorization'];
			}
		}

		foreach ( $candidates as $candidate ) {
			$candidate = trim( $candidate );
			if ( '' === $candidate ) {
				continue;
			}
			// Case-insensitive "Bearer " prefix.
			if ( 0 === stripos( $candidate, 'Bearer ' ) ) {
				$token = trim( substr( $candidate, 7 ) );
				if ( '' !== $token ) {
					return $token;
				}
			}
		}

		return null;
	}

	/**
	 * Q1 RFC 8707 audience-binding check.
	 *
	 * Token is only valid against a specific MCP endpoint URL. Callers that
	 * present a token for one server against a different server URL on the
	 * same site must be rejected (returns false → callback returns
	 * `$user_id` unchanged → mcp-adapter denies at `current_user_can`).
	 *
	 * @param TokenRow $row Token row.
	 * @return bool
	 */
	private static function audience_matches_request( TokenRow $row ): bool {
		if ( '' === $row->resource ) {
			// Legacy row from before audience-binding was enforced — reject.
			return false;
		}

		$request_url = self::current_request_url();
		if ( '' === $request_url ) {
			return false;
		}

		return self::url_matches_resource( $request_url, (string) $row->resource );
	}

	/**
	 * Whether the connector this token belongs to is still enabled on the
	 * server the token was issued for (FR-006, mcp-manager FR-024-017).
	 *
	 * Resolves the connector through the token's client row, because
	 * `connector_slug` lives on the client, not the token. Three fail-open
	 * cases, each deliberate:
	 *
	 *  - `server_id <= 0` — a pre-F032 row with no server binding. There is no
	 *    per-server setting to consult, so this check abstains; the audience
	 *    check above has already constrained which endpoint the token works on.
	 *  - client row missing — cannot attribute the token to any connector, so
	 *    there is nothing to disable. Not a silent pass for a disabled
	 *    connector; it is a pass for an unattributable one.
	 *  - empty `connector_slug` — a DCR client no profile claimed. These ride on
	 *    the server's `allow_other` toggle, which `is_slug_enabled_on_server()`
	 *    resolves via ConnectorSlugDisplay::bucket(), so it IS checked.
	 *
	 * @param TokenRow $row Token row.
	 * @return bool
	 */
	private static function connector_enabled_for_token( TokenRow $row ): bool {
		$server_id = (int) $row->server_id;
		if ( $server_id <= 0 ) {
			return true;
		}

		$client = ClientRepository::find_by_id( (string) $row->client_id );
		if ( null === $client ) {
			return true;
		}

		$slug = ConnectorSlugDisplay::bucket( (string) $client->connector_slug );

		return ConnectorSettings::is_slug_enabled_on_server( $server_id, $slug );
	}

	/**
	 * Reconstruct the target request URL as-seen by the client.
	 *
	 * @return string
	 */
	private static function current_request_url(): string {
		if ( ! isset( $_SERVER['REQUEST_URI'] ) ) {
			return '';
		}

		$request_uri = (string) $_SERVER['REQUEST_URI'];

		// Build against the site URL. home_url() honours the site's canonical scheme.
		return home_url( $request_uri );
	}

	/**
	 * True iff the request URL IS the token's resource.
	 *
	 * Scheme, host, port and path must all match; only a trailing slash is
	 * forgiven on either side. Query strings are ignored; the same MCP
	 * endpoint may be called with different query args.
	 *
	 * The path used to be matched as a PREFIX of the request path, which made
	 * the audience as wide as whatever prefix the client had asked to be
	 * consented to — a token stored with `https://site/wp-json` authenticated
	 * its user on every REST route beneath it, this filter being hooked on
	 * `determine_current_user` for the whole site. There is no legitimate
	 * sub-path to reach: the MCP HTTP transport registers exactly one route
	 * per server, so an exact comparison costs nothing and the audience stays
	 * the one endpoint it names.
	 *
	 * Both paths go through `AuthorizationController::rest_route_path()` rather
	 * than being read off `wp_parse_url()` directly. Two reasons, and the same
	 * two on either side of the comparison: `?rest_route=` is how a REST route
	 * is addressed on a plain-permalink site (and WordPress honours it over the
	 * rewrite even on a pretty one, so the raw path can name a different route
	 * than the one actually served), and `current_request_url()` builds from the
	 * raw `REQUEST_URI`, whose dot segments Apache leaves un-collapsed while
	 * serving the collapsed target. The helper returns '' for either hazard and
	 * the comparison then fails closed.
	 *
	 * @param string $request_url  Current request URL.
	 * @param string $resource_url Token's stored resource URL.
	 * @return bool
	 */
	private static function url_matches_resource( string $request_url, string $resource_url ): bool {
		$request_parts  = wp_parse_url( $request_url );
		$resource_parts = wp_parse_url( $resource_url );

		if ( ! is_array( $request_parts ) || ! is_array( $resource_parts ) ) {
			return false;
		}

		// Scheme + host must byte-match (case-insensitive on host per RFC 3986).
		$request_host  = isset( $request_parts['host'] ) ? strtolower( (string) $request_parts['host'] ) : '';
		$resource_host = isset( $resource_parts['host'] ) ? strtolower( (string) $resource_parts['host'] ) : '';
		if ( ! hash_equals( $resource_host, $request_host ) ) {
			return false;
		}

		$request_scheme  = isset( $request_parts['scheme'] ) ? strtolower( (string) $request_parts['scheme'] ) : '';
		$resource_scheme = isset( $resource_parts['scheme'] ) ? strtolower( (string) $resource_parts['scheme'] ) : '';
		if ( ! hash_equals( $resource_scheme, $request_scheme ) ) {
			return false;
		}

		// Port must match — default to scheme-default when omitted.
		$request_port  = isset( $request_parts['port'] ) ? (int) $request_parts['port'] : self::default_port( $request_scheme );
		$resource_port = isset( $resource_parts['port'] ) ? (int) $resource_parts['port'] : self::default_port( $resource_scheme );
		if ( $request_port !== $resource_port ) {
			return false;
		}

		// Path must match the request path exactly, trailing slash aside.
		$resource_path = AuthorizationController::rest_route_path( $resource_url );
		$request_path  = AuthorizationController::rest_route_path( $request_url );

		if ( '' === $resource_path || '' === $request_path ) {
			// Neither the whole site nor an uncomparable path is a valid audience.
			return false;
		}

		return hash_equals( $resource_path, $request_path );
	}

	/**
	 * Default port for a URL scheme.
	 *
	 * @param string $scheme
	 * @return int
	 */
	private static function default_port( string $scheme ): int {
		if ( 'https' === $scheme ) {
			return 443;
		}
		if ( 'http' === $scheme ) {
			return 80;
		}
		return 0;
	}
}
