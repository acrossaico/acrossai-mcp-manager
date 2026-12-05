<?php
/**
 * Site Health self-check for the .well-known OAuth discovery documents.
 *
 * On hosts that provision a physical `.well-known/acme-challenge/` directory
 * for Let's Encrypt auto-SSL (OVH, cPanel/AutoSSL, Plesk, and most managed-WP
 * hosts), the web server can 404 sibling `.well-known/oauth-*` paths before
 * WordPress ever runs. When that happens `parse_request` never fires, so no
 * WordPress-level code can influence the outcome — the interception is at the
 * server, before rewrite rules run. This is Trac #37201 (wontfix). This class
 * is a passive diagnostic: it issues a loopback fetch to both RFC discovery
 * documents and reports one combined Site Health status under Tools → Site
 * Health → Status.
 *
 * Wired from Main::bootstrap_oauth_hooks() (probe-guarded — silent no-op while
 * mcp-manager still owns the OAuth routes). Adapted from wp-media/mcp-oauth's
 * HealthCheck under GPL-3.
 *
 * @package AcrossAI_MCP_Manager
 * @subpackage Includes\OAuth
 */

declare( strict_types = 1 );

namespace AcrossAI_MCP_Manager\Includes\OAuth;

defined( 'ABSPATH' ) || exit;

final class DiscoveryHealthCheck {

	public const TEST_KEY      = 'acrossai_mcp_manager_wellknown_discovery';
	public const TRANSIENT_KEY = 'acrossai_mcp_manager_wellknown_health';
	public const TRANSIENT_TTL = 5 * MINUTE_IN_SECONDS;
	public const FETCH_TIMEOUT = 5;

	/**
	 * Key carrying the foreign-document list inside the cached result.
	 *
	 * @since 0.5.0
	 * @var   string
	 */
	public const RESULT_FOREIGN = 'acrossai_foreign_documents';

	/**
	 * Paths served by OAuthRouter, keyed by short display name.
	 *
	 * @var array<string, string>
	 */
	private const DOCUMENTS = array(
		'oauth-protected-resource'   => '/.well-known/oauth-protected-resource',
		'oauth-authorization-server' => '/.well-known/oauth-authorization-server',
	);

	/**
	 * Status severity used to pick the combined result.
	 *
	 * @var array<string, int>
	 */
	private const STATUS_RANK = array(
		'good'        => 0,
		'recommended' => 1,
		'critical'    => 2,
	);

	/** @var DiscoveryHealthCheck|null */
	private static $instance = null;

	/**
	 * Private constructor — singleton per the Module Contract.
	 */
	private function __construct() {
	}

	/**
	 * Returns the singleton instance.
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
	 * Register as a `direct` Site Health test.
	 *
	 * @param array<string, array<string, array<string, mixed>>> $tests Existing tests, keyed by bucket.
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	public function add_test( array $tests ): array {
		if ( ! isset( $tests['direct'] ) || ! is_array( $tests['direct'] ) ) {
			$tests['direct'] = array();
		}

		$tests['direct'][ self::TEST_KEY ] = array(
			'label' => __( 'MCP OAuth discovery documents', 'acrossai-mcp-manager' ),
			'test'  => array( $this, 'run_self_check' ),
		);

		return $tests;
	}

	/**
	 * Run the combined discovery-document self-check.
	 *
	 * @return array<string, mixed>
	 */
	public function run_self_check(): array {
		if ( '' === (string) get_option( 'permalink_structure' ) ) {
			return $this->build_result(
				'recommended',
				array(),
				__( 'The .well-known OAuth discovery documents are served through a rewrite rule, which requires a pretty permalink structure. Enable one under Settings → Permalinks, then re-check this test.', 'acrossai-mcp-manager' )
			);
		}

		$cached = get_transient( self::TRANSIENT_KEY );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$worst_status = 'good';
		$failing      = array();
		$foreign      = array();

		foreach ( $this->documents() as $name => $url ) {
			$response = wp_safe_remote_get(
				$url,
				array( 'timeout' => self::FETCH_TIMEOUT )
			);

			$status = $this->classify( $response );

			// A 200 with valid JSON is not enough: another plugin bundling its
			// own MCP OAuth server can win the same rewrite rule and serve a
			// perfectly well-formed document that advertises ITS server and no
			// registration endpoint. Verify the document is actually ours.
			//
			// BOTH documents, because the competing library registers a
			// SEPARATE rewrite rule for each — `^\.well-known/oauth-protected-resource$`
			// and `^\.well-known/oauth-authorization-server$` — so it can win
			// one and lose the other. This used to check the
			// authorization-server document alone, which meant a site where it
			// won only the protected-resource route was told both documents
			// were fine while the one naming the MCP endpoint pointed at a
			// server the operator never created.
			//
			// Recorded separately from the other failures, because it needs a
			// different ANSWER. Every other `critical` here is the bare-404
			// acme-challenge fingerprint (see `classify()`), and the advice for
			// that is "edit your Apache or Nginx config; no WordPress-level fix
			// exists". A foreign document is the opposite case — HTTP 200, valid
			// JSON, served by WordPress, just by the wrong plugin — and that
			// advice is actively wrong for it: it sends the operator into server
			// config and denies the existence of the WordPress fix this plugin
			// already ships.
			if ( 'good' === $status && ! $this->document_is_ours( $name, $response ) ) {
				$status    = 'critical';
				$foreign[] = $name;
			}

			if ( self::STATUS_RANK[ $status ] > self::STATUS_RANK[ $worst_status ] ) {
				$worst_status = $status;
			}

			if ( 'good' !== $status ) {
				$failing[] = $name;
			}
		}

		$result = $this->build_result( $worst_status, $failing, '', $foreign );

		set_transient( self::TRANSIENT_KEY, $result, self::TRANSIENT_TTL );

		return $result;
	}

	/**
	 * Every discovery URL this check probes, keyed by short display name.
	 *
	 * The two bare paths, plus the RFC 9728 §3.1 path-inserted form for the
	 * default server — the address `BearerChallengeHeader` actually puts in the
	 * `WWW-Authenticate` header, and therefore the one a connecting client is
	 * most likely to fetch. It was previously unprobed: this check tested the
	 * two addresses a client might guess and skipped the one we tell it to use.
	 *
	 * Computed rather than a constant, because the suffix is the default
	 * server's own route and a constant cannot know it. Built through
	 * `DiscoveryController::site_origin()` so it is anchored to the domain, not
	 * to `home_url()` — the subdirectory trap that method documents.
	 *
	 * Degrades to the two static paths when the resource cannot be resolved
	 * (no server row yet, for instance). Probing a URL assembled from an empty
	 * suffix would fetch the bare path a second time and report it twice.
	 *
	 * @since  0.5.0
	 * @return array<string, string> Display name => absolute URL.
	 */
	private function documents(): array {
		$urls = array();

		foreach ( self::DOCUMENTS as $name => $path ) {
			$urls[ $name ] = home_url( $path );
		}

		$origin = DiscoveryController::site_origin();
		$ours   = DiscoveryController::protected_resource_document();
		$path   = isset( $ours['resource'] ) ? (string) wp_parse_url( (string) $ours['resource'], PHP_URL_PATH ) : '';
		$path   = trim( $path, '/' );

		if ( '' !== $origin && '' !== $path ) {
			$urls['oauth-protected-resource (per server)'] =
				$origin . '/.well-known/oauth-protected-resource/' . $path;
		}

		return $urls;
	}

	/**
	 * Is the fetched document the one this plugin serves?
	 *
	 * Each document needs its own fingerprint, because the two differ in which
	 * field gives the answer away.
	 *
	 * **authorization-server** — `registration_endpoint`, which only this
	 * plugin emits. The competing `wp-media/mcp-oauth` document omits it
	 * entirely, and that omission is precisely why Dynamic Client Registration
	 * fails when the other implementation wins the route.
	 *
	 * **protected-resource** — `resource`, compared against the value this
	 * plugin would serve right now. Nothing else in that document separates
	 * the two implementations: `bearer_methods_supported` and
	 * `scopes_supported` are conventional, and `authorization_servers` is NOT
	 * usable, because the competing library emits the site's own base URL
	 * there too:
	 *
	 *     'resource'              => get_rest_url( null, 'mcp/mcp-oauth-server' ),
	 *     'authorization_servers' => [ $base_url ],
	 *
	 * Worth recording, because `easy-mcp-ai` fingerprints exactly that field
	 * against `home_url()` — which answers "did this document come from this
	 * site at all", catching an edge or CDN interception, but passes a rival
	 * plugin on the same site. `resource` is the field that actually differs:
	 * theirs is hardcoded to `mcp/mcp-oauth-server`, ours names a server the
	 * operator created.
	 *
	 * Compared through `protected_resource_document()` rather than against a
	 * literal, so the two can never drift apart: whatever this plugin would
	 * serve is what the fetched copy has to match.
	 *
	 * @param string                         $name     Short document name from {@see self::DOCUMENTS}.
	 * @param array<string, mixed>|\WP_Error $response Fetched response.
	 * @return bool
	 */
	private function document_is_ours( string $name, $response ): bool {
		if ( is_wp_error( $response ) ) {
			return false;
		}

		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $decoded ) ) {
			return false;
		}

		// Matches both the bare path and the per-server path-inserted form:
		// they serve the same document, so they answer to the same fingerprint.
		if ( 0 === strpos( $name, 'oauth-protected-resource' ) ) {
			if ( empty( $decoded['resource'] ) || ! is_string( $decoded['resource'] ) ) {
				return false;
			}

			$ours = DiscoveryController::protected_resource_document();

			return untrailingslashit( $decoded['resource'] )
				=== untrailingslashit( (string) $ours['resource'] );
		}

		if ( empty( $decoded['registration_endpoint'] ) ) {
			return false;
		}

		return untrailingslashit( (string) $decoded['registration_endpoint'] )
			=== untrailingslashit( rest_url( 'acrossai-mcp-manager/v1/oauth/register' ) );
	}

	/**
	 * Classify a single fetch into a Site Health status.
	 *
	 * The 404 branch distinguishes:
	 *   - WordPress-served 404 (has X-Powered-By or X-Redirect-By: WordPress) → 'recommended'
	 *   - Bare host-level 404 (neither header) → 'critical' — the acme-challenge
	 *     interception fingerprint. Not a proof, just a strong signal.
	 *
	 * @param array<string, mixed>|\WP_Error $response
	 * @return string 'good' | 'recommended' | 'critical'
	 */
	private function classify( $response ): string {
		if ( is_wp_error( $response ) ) {
			return 'recommended';
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );

		if ( in_array( $status_code, array( 401, 403, 407 ), true ) ) {
			return 'recommended';
		}

		if ( 404 === $status_code ) {
			$powered_by  = (string) wp_remote_retrieve_header( $response, 'x-powered-by' );
			$redirect_by = (string) wp_remote_retrieve_header( $response, 'x-redirect-by' );

			if ( '' === $powered_by && false === stripos( $redirect_by, 'WordPress' ) ) {
				return 'critical';
			}

			return 'recommended';
		}

		if ( 200 === $status_code ) {
			$body    = (string) wp_remote_retrieve_body( $response );
			$decoded = json_decode( $body, true );

			if ( is_array( $decoded ) ) {
				return 'good';
			}
		}

		return 'recommended';
	}

	/**
	 * Build the Site Health result payload for a given combined status.
	 *
	 * @param string        $status  'good' | 'recommended' | 'critical'.
	 * @param array<string> $failing Display names of failing documents.
	 * @param string        $summary Optional override for the leading sentence.
	 * @param array<string> $foreign Display names of documents another plugin served.
	 * @return array<string, mixed>
	 */
	private function build_result( string $status, array $failing, string $summary = '', array $foreign = array() ): array {
		$loopback_caveat = __( 'This check runs from the server to itself. A "Good" result here does not guarantee external clients can reach these documents: a CDN, WAF, or reverse proxy in front of the site can still 404 these paths for external traffic while the loopback bypasses it. Verify with an external <code>curl</code> after any server-config change.', 'acrossai-mcp-manager' );

		if ( '' !== $summary ) {
			$description = sprintf( '<p>%s</p>', $summary );
			$actions     = sprintf( '<p>%s</p>', $loopback_caveat );
		} elseif ( 'good' === $status ) {
			$description = sprintf(
				'<p>%s</p>',
				esc_html__( 'Both .well-known OAuth discovery documents (oauth-protected-resource and oauth-authorization-server) responded with HTTP 200 and valid JSON.', 'acrossai-mcp-manager' )
			);
			$actions     = sprintf( '<p>%s</p>', $loopback_caveat );
		} elseif ( array() !== $foreign ) {
			// Another plugin answered. Deliberately handled BEFORE the status
			// branches below, because this failure shares their `critical`
			// ranking and nothing else about them: the response was a healthy
			// 200 of valid JSON, WordPress served it, and no amount of
			// server-config editing will change which plugin wrote it.
			$conflict_source = DiscoveryConflictGuard::conflicting_plugin_name();

			$description = sprintf(
				'<p>%s</p>',
				'' !== $conflict_source
					? sprintf(
						/* translators: 1: comma-separated document list, 2: conflicting plugin name. */
						esc_html__( 'The following .well-known discovery document(s) responded normally but were served by another plugin, not this one: %1$s. %2$s bundles its own MCP OAuth server and claims the same URLs. Its documents name a server you never created and omit the registration endpoint AI assistants need, so connecting fails at the sign-in step.', 'acrossai-mcp-manager' ),
						esc_html( implode( ', ', $foreign ) ),
						esc_html( $conflict_source )
					)
					: sprintf(
						/* translators: %s: comma-separated list of documents served by another plugin. */
						esc_html__( 'The following .well-known discovery document(s) responded normally but were served by another plugin, not this one: %s. That plugin\'s documents name a server you never created, so connecting fails at the sign-in step.', 'acrossai-mcp-manager' ),
						esc_html( implode( ', ', $foreign ) )
					)
			);

			$actions = sprintf(
				'<p>%s</p><p>%s</p>',
				esc_html__( 'This plugin normally takes these URLs back automatically. It has not here, which means either the takeover is switched off on this site (check for the acrossai_mcp_manager_take_over_oauth_discovery filter), or the other plugin no longer responds to it. Deactivating the other plugin, or updating it, resolves it either way.', 'acrossai-mcp-manager' ),
				$loopback_caveat
			);
		} else {
			$document_list = implode( ', ', $failing );

			if ( 'critical' === $status ) {
				$description = sprintf(
					'<p>%s</p>',
					sprintf(
						/* translators: %s: comma-separated list of failing discovery documents. */
						esc_html__( 'The following .well-known discovery document(s) returned a bare 404 with no WordPress-originated response header: %s. This matches the fingerprint of a physical .well-known/acme-challenge/ directory (provisioned by the host for Let\'s Encrypt auto-SSL) intercepting the request before WordPress runs — likely the cause here, but should be confirmed against the on-disk .well-known/ layout before concluding root cause.', 'acrossai-mcp-manager' ),
						esc_html( $document_list )
					)
				);

				$actions = sprintf(
					'<p>%s</p><p>%s</p><p>%s</p>',
					esc_html__( 'The fix is a server-config change: exclude these two specific paths from the .well-known/ interception (Apache: <code>Alias</code> or <code>&lt;Location&gt;</code>; Nginx: a more-specific <code>location</code> block for acme-challenge/ only). No WordPress-level fix exists — this is Trac #37201, wontfix.', 'acrossai-mcp-manager' ),
					esc_html__( 'If a CDN or page cache is in front of the site, purge it after applying the fix — a stale cached 404 can otherwise persist for hours.', 'acrossai-mcp-manager' ),
					$loopback_caveat
				);
			} else {
				$description = sprintf(
					'<p>%s</p>',
					sprintf(
						/* translators: %s: comma-separated list of failing discovery documents. */
						esc_html__( 'The following .well-known discovery document(s) did not respond as expected: %s. This does not match the confirmed .well-known/acme-challenge/ interception fingerprint, so the cause is inconclusive (may be a timeout, an access wall such as HTTP Basic Auth or a WAF, a WordPress-served error, or plain-permalinks fallback).', 'acrossai-mcp-manager' ),
						esc_html( $document_list )
					)
				);

				$actions = sprintf(
					'<p>%s</p><p>%s</p>',
					esc_html__( 'Check your web-server access log for these paths, and rule out an authentication wall (staging Basic Auth, a WAF, bot mitigation) before assuming a routing bug.', 'acrossai-mcp-manager' ),
					$loopback_caveat
				);
			}
		}

		return array(
			'label'              => __( 'MCP OAuth discovery documents', 'acrossai-mcp-manager' ),
			'status'             => $status,
			'badge'              => array(
				'label' => __( 'Configuration', 'acrossai-mcp-manager' ),
				'color' => 'blue',
			),
			'description'        => $description,
			'actions'            => $actions,
			'test'               => self::TEST_KEY,

			// Not part of the Site Health contract — core renders the keys it
			// knows and ignores the rest. Carried here so a reader can tell WHY
			// the status is what it is: `critical` alone cannot distinguish a
			// host intercepting the path from another plugin answering it, and
			// those are opposite problems. Namespaced so it is obviously ours
			// if core ever grows a key of its own.
			self::RESULT_FOREIGN => array_values( $foreign ),
		);
	}

	/**
	 * Which documents another plugin was last measured to be serving.
	 *
	 * Reads the cached Site Health result and never probes. The conflict notice
	 * renders on `admin_notices`, on every admin page load, so it must not
	 * issue HTTP requests — but it also should not keep asserting a takeover
	 * that the last real measurement contradicts.
	 *
	 * An empty array means one of two things, deliberately not distinguished:
	 * the check ran and found nothing foreign, or it has not run recently
	 * enough to have an opinion. Callers treat both as "no evidence against
	 * the takeover", which is the honest reading — absence of a measurement is
	 * not a measurement.
	 *
	 * The answer is therefore up to {@see self::TRANSIENT_TTL} old. That is the
	 * right trade: the alternative is a loopback fetch on every admin page
	 * load, which would cost far more than the staleness.
	 *
	 * @since  0.5.0
	 * @return array<int, string> Display names, empty when there is no evidence.
	 */
	public static function last_known_foreign(): array {
		$cached = get_transient( self::TRANSIENT_KEY );

		if ( ! is_array( $cached ) || empty( $cached[ self::RESULT_FOREIGN ] ) ) {
			return array();
		}

		return array_values( array_filter( array_map( 'strval', (array) $cached[ self::RESULT_FOREIGN ] ) ) );
	}
}
