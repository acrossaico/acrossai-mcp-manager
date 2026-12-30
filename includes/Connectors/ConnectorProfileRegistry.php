<?php
/**
 * Memoized registry for AbstractConnectorProfile subclasses (Feature 021).
 *
 * ONE public filter is the ONLY registration path:
 *   apply_filters( 'acrossai_mcp_manager_connector_profiles', [] )
 *
 * Until F095 this plugin shipped zero profiles and every AI connector lived
 * in the acrossai-pro companion. The five built-ins now ship here, and
 * `register_builtin_profiles()` below is the callback that contributes them.
 * The filter remains the only registration path, so third parties still add
 * (or remove) profiles exactly as before.
 *
 * @package AcrossAI_MCP_Manager
 * @subpackage Includes\Connectors
 */

declare( strict_types = 1 );

namespace AcrossAI_MCP_Manager\Includes\Connectors;

defined( 'ABSPATH' ) || exit;

final class ConnectorProfileRegistry {

	/** @var ConnectorProfileRegistry|null */
	private static $instance = null;

	/**
	 * Memoized profile list (null before first fetch).
	 *
	 * @var array<int, AbstractConnectorProfile>|null
	 */
	private $profiles = null;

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
	 * Fire the filter ONCE per request. Dedupe by slug (later-wins with
	 * `_doing_it_wrong` under WP_DEBUG). Sort by `get_priority()` ascending,
	 * with slug ascending as the tiebreak.
	 *
	 * This ordering is the single source of truth for every surface that
	 * lists connectors — the AI Connectors tab strip, its Settings panel
	 * checkboxes, and (via the Discovery adapter) the free plugin's Quick
	 * Connect wizard.
	 *
	 * @return array<int, AbstractConnectorProfile>
	 */
	public function get_profiles(): array {
		if ( null !== $this->profiles ) {
			return $this->profiles;
		}

		/**
		 * Filters the connector profiles registered on this site.
		 *
		 * F095 dropped the companion's `acrossai_pro_profiles` alias. That was a
		 * BC bridge spanning two plugins, and there is no longer a boundary to
		 * span, so this is the single registration point. Slug-dedup below still
		 * collapses duplicate registrations (later wins).
		 *
		 * @since 0.3.9
		 * @param array<int, AbstractConnectorProfile> $profiles Start empty.
		 */
		$contributed = (array) apply_filters( 'acrossai_mcp_manager_connector_profiles', array() );

		$seen = array();
		foreach ( $contributed as $candidate ) {
			if ( ! ( $candidate instanceof AbstractConnectorProfile ) ) {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					_doing_it_wrong(
						'acrossai_mcp_manager_connector_profiles',
						esc_html__( 'Non-AbstractConnectorProfile entry discarded.', 'acrossai-mcp-manager' ),
						'0.1.0'
					);
				}
				continue;
			}

			$slug = $candidate->get_slug();
			if ( '' === $slug || ! preg_match( '/\A[a-z0-9-]{1,64}\z/', $slug ) ) {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					_doing_it_wrong(
						'acrossai_mcp_manager_connector_profiles',
						sprintf(
							/* translators: %s: rejected slug */
							esc_html__( 'Profile slug %s does not match /[a-z0-9-]{1,64}/ — discarded.', 'acrossai-mcp-manager' ),
							esc_html( $slug )
						),
						'0.1.0'
					);
				}
				continue;
			}

			if ( isset( $seen[ $slug ] ) && ( defined( 'WP_DEBUG' ) && WP_DEBUG ) ) {
				_doing_it_wrong(
					'acrossai_mcp_manager_connector_profiles',
					sprintf(
						/* translators: %s: duplicate slug */
						esc_html__( 'Duplicate connector profile slug %s — later contribution wins.', 'acrossai-mcp-manager' ),
						esc_html( $slug )
					),
					'0.1.0'
				);
			}

			$seen[ $slug ] = $candidate;
		}

		// Priority ASC, slug ASC as the tiebreak — third-party profiles
		// inherit the default 100 and land after the built-ins unless they
		// deliberately override `get_priority()`.
		usort(
			$seen,
			static function ( AbstractConnectorProfile $a, AbstractConnectorProfile $b ): int {
				$cmp = $a->get_priority() <=> $b->get_priority();

				return 0 !== $cmp ? $cmp : $a->get_slug() <=> $b->get_slug();
			}
		);

		$this->profiles = array_values( $seen );

		return $this->profiles;
	}

	/**
	 * Look up a single profile by slug.
	 *
	 * @param string $slug Connector slug.
	 * @return AbstractConnectorProfile|null
	 */
	public function get_profile( string $slug ): ?AbstractConnectorProfile {
		if ( '' === $slug ) {
			return null;
		}
		foreach ( $this->get_profiles() as $profile ) {
			if ( $profile->get_slug() === $slug ) {
				return $profile;
			}
		}
		return null;
	}

	/**
	 * Decide which connector profile a Dynamic Client Registration belongs
	 * to, or '' for none.
	 *
	 * The ONE place that answers this question. Both the registration
	 * endpoint (which persists the verdict as `connector_slug`) and
	 * /authorize (which re-derives it for rows that carry no slug) call
	 * here, because a rule applied at only one of them is not applied: a
	 * registration refused a slug and then handed it back at authorize time
	 * would be no refusal at all.
	 *
	 * A profile claims a registration only when it claims EVERY redirect URI
	 * in it. `matches_dcr_client()` answers for a SET, and every shipped
	 * profile answers "yes" when any one member is vendor-owned, so a
	 * registration listing a vendor callback alongside a stranger's was
	 * attributed to the vendor: `{"redirect_uris":["https://claude.ai/api/
	 * mcp/auth_callback","https://attacker.test/cb"]}` became `claude`, and
	 * /authorize then accepted `attacker.test` as the request's
	 * redirect_uri, because it is a member of the registered set. The code
	 * left for the stranger while the consent screen wore Anthropic's icon
	 * and the OTHER bucket's mandatory admin approval never ran.
	 *
	 * Asking per-URI closes that without weakening anything honest: a vendor
	 * registers its own callbacks and nobody else's, so every URI is its
	 * own. One foreign URI anywhere in the set now drops the whole
	 * registration into OTHER, where an administrator signs it off.
	 *
	 * @since 0.4.11
	 *
	 * @param string             $client_name   DCR-submitted client_name.
	 * @param array<int, string> $redirect_uris DCR-submitted redirect_uris.
	 * @return string Slug of the claiming profile, or '' when none claims it.
	 */
	public function attribute_dcr_client( string $client_name, array $redirect_uris ): string {
		foreach ( $this->get_profiles() as $profile ) {
			if ( self::claims_every_redirect_uri( $profile, $client_name, $redirect_uris ) ) {
				return $profile->get_slug();
			}
		}
		return '';
	}

	/**
	 * Whether a profile claims each redirect URI on its own.
	 *
	 * Every URI is put to `matches_dcr_client()` as a one-element set, so a
	 * profile needs no new method to take part. An empty list claims
	 * nothing: no callback is no evidence.
	 *
	 * @since 0.4.11
	 *
	 * @param AbstractConnectorProfile $profile       Profile being asked.
	 * @param string                   $client_name   DCR-submitted client_name.
	 * @param array<int, string>       $redirect_uris DCR-submitted redirect_uris.
	 * @return bool
	 */
	private static function claims_every_redirect_uri( AbstractConnectorProfile $profile, string $client_name, array $redirect_uris ): bool {
		$considered = 0;
		foreach ( $redirect_uris as $uri ) {
			if ( '' === $uri ) {
				// A blank entry carries no host to judge, so it cannot be
				// vendor-owned either. Refuse rather than skip — skipping
				// would judge `["", "https://attacker.test/cb"]` on the
				// members that parse, which is the shape of the hole this
				// method exists to close.
				return false;
			}
			++$considered;
			if ( ! $profile->matches_dcr_client( $client_name, array( $uri ) ) ) {
				return false;
			}
		}
		return $considered > 0;
	}

	/**
	 * Contribute the five built-in profiles. Wired to the registration filter
	 * by `Includes\Main::define_public_hooks()` (A1 — classes never hook
	 * themselves).
	 *
	 * The companion registered these from an inline closure gated on Freemius
	 * `can_use_premium_code()` and a host-dependency probe. F095 dropped both
	 * gates — the connectors are free and there is no sibling to probe — so
	 * this callback is unconditional. It exists as a named static method
	 * rather than a closure because the Loader cannot carry a closure.
	 *
	 * @param mixed $profiles Incoming profiles from earlier callbacks. Anything
	 *                        that is not an array is normalized to [].
	 * @return array<int, AbstractConnectorProfile>
	 */
	public static function register_builtin_profiles( $profiles ): array {
		if ( ! is_array( $profiles ) ) {
			$profiles = array();
		}

		$profiles[] = \AcrossAI_MCP_Manager\Includes\ConnectorProfiles\ClaudeConnectorProfile::instance();
		$profiles[] = \AcrossAI_MCP_Manager\Includes\ConnectorProfiles\GrokConnectorProfile::instance();
		$profiles[] = \AcrossAI_MCP_Manager\Includes\ConnectorProfiles\ChatGPTConnectorProfile::instance();
		$profiles[] = \AcrossAI_MCP_Manager\Includes\ConnectorProfiles\GeminiConnectorProfile::instance();
		$profiles[] = \AcrossAI_MCP_Manager\Includes\ConnectorProfiles\CursorConnectorProfile::instance();

		return $profiles;
	}
}
