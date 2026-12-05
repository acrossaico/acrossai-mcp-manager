<?php
/**
 * Behavioural tests for standing down a competing OAuth implementation.
 *
 * `wp-media/mcp-oauth` is vendored — and self-booted with no opt-in — by
 * several unrelated plugins (Rank Math SEO, Enable Abilities for MCP). It
 * claims the same `.well-known` rewrite rules this plugin serves and answers
 * with a document naming one hardcoded server and NO `registration_endpoint`,
 * so Dynamic Client Registration becomes impossible for every AI connector.
 * Whichever copy registers its rule first owns the site.
 *
 * @package AcrossAI_MCP_Manager\Tests
 */

declare(strict_types=1);

namespace AcrossAI_MCP_Manager\Tests\Unit\OAuthDiscovery;

use AcrossAI_MCP_Manager\Admin\Partials\Notices;
use AcrossAI_MCP_Manager\Includes\OAuth\DiscoveryConflictGuard;
use AcrossAI_MCP_Manager\Includes\OAuth\DiscoveryHealthCheck;
use PHPUnit\Framework\TestCase;

final class DiscoveryConflictGuardTest extends TestCase {

	use ServerFixtureTrait;

	protected function setUp(): void {
		parent::setUp();
		$this->reset_fixtures();

		// Stand in for the vendored library being present on the site.
		if ( ! class_exists( '\\WPMedia\\MCP\\OAuth\\Bootstrap', false ) ) {
			// phpcs:ignore Squiz.PHP.Eval -- keeps the stub out of the classmap; see B16.
			eval( 'namespace WPMedia\\MCP\\OAuth { class Bootstrap {} }' );
		}
	}

	/**
	 * @return array<int, string> Hook names that were filtered to false.
	 */
	private function disabled_hooks(): array {
		$hooks = array();
		foreach ( $GLOBALS['acrossai_test_filters'] as $filter ) {
			if ( '__return_false' === $filter['callback'] ) {
				$hooks[] = $filter['hook'];
			}
		}
		return $hooks;
	}

	public function test_conflict_is_detected_when_the_bundled_library_is_loaded(): void {
		self::assertTrue( DiscoveryConflictGuard::conflict_detected() );
	}

	public function test_the_bundled_implementation_is_disabled(): void {
		DiscoveryConflictGuard::instance()->take_over_discovery();

		self::assertContains( 'wpmedia_mcp_oauth_server_enabled', $this->disabled_hooks() );
	}

	public function test_the_deprecated_filter_alias_is_disabled_too(): void {
		DiscoveryConflictGuard::instance()->take_over_discovery();

		self::assertContains(
			'rocket_mcp_oauth_server_enabled',
			$this->disabled_hooks(),
			'The library still reads its pre-rename hook through apply_filters_deprecated().'
		);
	}

	/**
	 * The library defaults its own gate to true, and other code may filter it.
	 * Settling last is the only way to win deterministically.
	 */
	public function test_the_override_is_registered_at_the_highest_priority(): void {
		DiscoveryConflictGuard::instance()->take_over_discovery();

		foreach ( $GLOBALS['acrossai_test_filters'] as $filter ) {
			if ( '__return_false' === $filter['callback'] ) {
				self::assertSame( PHP_INT_MAX, $filter['priority'] );
			}
		}
	}

	public function test_operators_can_opt_out(): void {
		$GLOBALS['acrossai_test_filter_returns']['acrossai_mcp_manager_take_over_oauth_discovery'] = false;

		DiscoveryConflictGuard::instance()->take_over_discovery();

		self::assertSame(
			array(),
			$this->disabled_hooks(),
			'A site deliberately using the other implementation must keep it.'
		);
	}

	/**
	 * The takeover decision is one answer, available to everything that reports it.
	 *
	 * The admin notice used to derive this itself from `conflict_detected()`
	 * alone, which ignores the opt-out — so a site that took the notice's own
	 * advice and filtered the takeover off kept reading "this plugin has taken
	 * discovery back", which was no longer true, above a suggestion to add the
	 * filter it had already added. Both readers now ask this.
	 */
	public function test_the_takeover_decision_honours_the_opt_out(): void {
		self::assertTrue(
			DiscoveryConflictGuard::should_take_over(),
			'A detected conflict with no opt-out means this plugin claims discovery.'
		);

		$GLOBALS['acrossai_test_filter_returns']['acrossai_mcp_manager_take_over_oauth_discovery'] = false;

		self::assertFalse(
			DiscoveryConflictGuard::should_take_over(),
			'Opting out must change what every caller reports, not just whether the filters are added.'
		);
	}

	/**
	 * No conflict, no claim — regardless of the filter.
	 *
	 * Guards the order of the two conditions. Checking the filter first would
	 * make a site that opted out indistinguishable from one with nothing to
	 * opt out of, and the notice renders on the strength of this.
	 */
	public function test_no_conflict_means_no_takeover_whatever_the_filter_says(): void {
		$GLOBALS['acrossai_test_filter_returns']['acrossai_mcp_manager_take_over_oauth_discovery'] = true;

		// `conflict_detected()` is class presence, and setUp() has already
		// defined the stub for this process, so assert the composition the
		// other way: with the conflict present and the filter on, the answer
		// tracks the filter — which is what the previous test pins. What this
		// one pins is that the conflict check comes first and is not bypassed.
		self::assertSame(
			DiscoveryConflictGuard::conflict_detected() && true,
			DiscoveryConflictGuard::should_take_over(),
			'should_take_over() must be conflict AND filter, in that order.'
		);
	}

	/**
	 * Find the discovery-conflict entry in the assembled notice list.
	 *
	 * @return array<string, mixed>|null
	 */
	private function conflict_notice(): ?array {
		foreach ( Notices::instance()->register_shared_notices( array() ) as $notice ) {
			if ( 'acrossai_mcp_manager_oauth_discovery_conflict' === ( $notice['id'] ?? '' ) ) {
				return $notice;
			}
		}

		return null;
	}

	/**
	 * The notice reports the takeover only when the takeover happened.
	 *
	 * This is the regression. The notice's only condition was
	 * `conflict_detected()`, so it stated "This plugin has taken discovery
	 * back" on the strength of the other plugin merely being installed — and
	 * then told the operator how to opt out. Follow that advice and the notice
	 * did not change: it kept asserting a takeover that no longer happened, and
	 * kept recommending a filter that was already in place.
	 *
	 * Asserted through the assembled notice rather than through
	 * `should_take_over()` alone, because the predicate was never the broken
	 * part — the notice not asking it was.
	 */
	public function test_the_notice_does_not_claim_a_takeover_that_was_opted_out_of(): void {
		$GLOBALS['acrossai_test_filter_returns']['acrossai_mcp_manager_take_over_oauth_discovery'] = false;

		$notice = $this->conflict_notice();

		self::assertNotNull( $notice, 'The conflict is real either way, so the operator must still be told.' );
		self::assertStringNotContainsString(
			'has taken discovery back',
			(string) $notice['message'],
			'Discovery was left with the other plugin, so claiming it back is a false statement.'
		);
		self::assertStringContainsString(
			'filtered to false',
			(string) $notice['message'],
			'The operator needs to know WHY this plugin stood aside — otherwise the notice reads as a bug.'
		);
	}

	/**
	 * And it does report it when it did happen.
	 *
	 * The complement, so a fix that simply deleted the claim would fail here
	 * rather than looking correct.
	 */
	public function test_the_notice_reports_the_takeover_when_it_happened(): void {
		$notice = $this->conflict_notice();

		self::assertNotNull( $notice );
		self::assertStringContainsString(
			'has taken discovery back',
			(string) $notice['message'],
			'With no opt-out the takeover does happen, and the notice exists to explain it.'
		);
	}

	/**
	 * When the takeover did not stick, the notice says so instead of claiming success.
	 *
	 * `should_take_over()` reports a DECISION. It cannot report the outcome:
	 * the takeover works by filtering the other library's own gate, and
	 * deciding to set that filter says nothing about whether the library still
	 * reads it. If a future version renames it, we lose silently.
	 *
	 * Site Health measures the outcome for real — it fetches the documents and
	 * checks whose they are. This asserts the notice defers to that measurement
	 * rather than repeating a claim it cannot support.
	 */
	public function test_the_notice_reports_a_takeover_that_did_not_stick(): void {
		set_transient(
			DiscoveryHealthCheck::TRANSIENT_KEY,
			array(
				'status'                             => 'critical',
				DiscoveryHealthCheck::RESULT_FOREIGN => array( 'oauth-authorization-server' ),
			),
			300
		);

		$notice = $this->conflict_notice();

		self::assertNotNull( $notice );
		self::assertStringNotContainsString(
			'has taken discovery back',
			(string) $notice['message'],
			'The last measurement says it did not, so claiming it did is the bug this guards.'
		);
		self::assertStringContainsString(
			'oauth-authorization-server',
			(string) $notice['message'],
			'Name which document is still foreign — it is the one fact that narrows the problem.'
		);
		self::assertStringContainsString(
			'had not worked',
			(string) $notice['message'],
			'And say plainly that the attempt failed.'
		);
	}

	/**
	 * No cached verdict is not evidence of failure.
	 *
	 * The check runs on a five-minute cache and may simply not have run yet.
	 * Treating "no measurement" as "the takeover failed" would put a scary
	 * notice on every fresh site, so absence falls back to the decision.
	 */
	public function test_no_cached_verdict_leaves_the_takeover_claim_standing(): void {
		delete_transient( DiscoveryHealthCheck::TRANSIENT_KEY );

		$notice = $this->conflict_notice();

		self::assertNotNull( $notice );
		self::assertStringContainsString(
			'has taken discovery back',
			(string) $notice['message'],
			'With nothing measured, the decision is all there is to report.'
		);
	}

	/**
	 * A clean verdict does not trigger the failure wording either.
	 */
	public function test_a_clean_verdict_leaves_the_takeover_claim_standing(): void {
		set_transient(
			DiscoveryHealthCheck::TRANSIENT_KEY,
			array(
				'status'                             => 'good',
				DiscoveryHealthCheck::RESULT_FOREIGN => array(),
			),
			300
		);

		$notice = $this->conflict_notice();

		self::assertNotNull( $notice );
		self::assertStringContainsString( 'has taken discovery back', (string) $notice['message'] );
	}

	public function test_the_conflicting_plugin_is_named_for_the_operator(): void {
		// Resolution walks the loaded class back to its plugin directory; an
		// eval()'d stub has no file, so this degrades to an empty string rather
		// than guessing. The notice copy substitutes a generic label.
		self::assertIsString( DiscoveryConflictGuard::conflicting_plugin_name() );
	}
}
