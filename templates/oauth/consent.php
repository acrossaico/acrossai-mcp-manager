<?php
/**
 * OAuth 2.1 consent screen (Feature 021).
 *
 * Rendered by AuthorizationController::handle_get. Self-contained HTML —
 * NO admin frame, NO theme header, NO admin bar. Analogous to wp-login.php.
 *
 * Available variables (set by the controller):
 *   - $params            Sanitized authorize params.
 *   - $client_name       The name the client calls ITSELF. Empty unless the
 *                        client is unattributed — self-declared text, so it
 *                        is rendered as a quoted claim and never as a heading.
 *   - $branding          Result of $profile->get_consent_branding() OR default.
 *   - $current_user      Logged-in WP_User.
 *   - $post_url          URL to POST approve/deny to.
 *   - $connector_icon    Icon URL (may be empty for non-connector-profile clients).
 *   - $redirect_host     Host parsed out of the redirect_uri — the destination.
 *   - $nonce_action      Nonce action bound to THIS authorization request.
 *
 * @package AcrossAI_MCP_Manager
 * @subpackage templates/oauth
 */

defined( 'ABSPATH' ) || exit;

/** @var array<string, string> $params */
/** @var string $client_name */
/** @var array{heading: string, subtitle: string, permissions_bullets: array<int, string>} $branding */
/** @var \WP_User $current_user */
/** @var string $post_url */
/** @var string $connector_icon */
/** @var string $redirect_host */
/** @var string $nonce_action */

nocache_headers();

?><!DOCTYPE html>
<html lang="<?php echo esc_attr( get_locale() ); ?>">
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex, nofollow">
	<title><?php echo esc_html( $branding['heading'] ); ?></title>
	<style>
		body {
			font: 14px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
			background: #f0f0f1;
			margin: 0;
			padding: 40px 20px;
			color: #1d2327;
		}
		.acrossai-mcp-consent {
			max-width: 480px;
			margin: 40px auto;
			background: #fff;
			border: 1px solid #dcdcde;
			border-radius: 4px;
			padding: 32px;
			box-shadow: 0 1px 3px rgba( 0, 0, 0, .04 );
		}
		.acrossai-mcp-consent__icon {
			display: block;
			margin: 0 auto 16px;
			width: 64px;
			height: 64px;
		}
		.acrossai-mcp-consent__heading {
			font-size: 20px;
			text-align: center;
			margin: 0 0 8px;
			line-height: 1.3;
		}
		.acrossai-mcp-consent__subtitle {
			text-align: center;
			color: #50575e;
			margin: 0 0 24px;
		}
		.acrossai-mcp-consent__site {
			background: #f6f7f7;
			border-radius: 4px;
			padding: 12px;
			text-align: center;
			margin: 0 0 24px;
			font-size: 13px;
			color: #50575e;
		}
		.acrossai-mcp-consent__site strong {
			display: block;
			color: #1d2327;
			font-size: 15px;
			margin-bottom: 4px;
		}
		.acrossai-mcp-consent__selfname {
			text-align: center;
			color: #50575e;
			font-size: 13px;
			margin: -16px 0 24px;
			overflow-wrap: anywhere;
		}
		.acrossai-mcp-consent__destination {
			background: #f6f7f7;
			border: 1px solid #dcdcde;
			border-radius: 4px;
			padding: 12px;
			text-align: center;
			margin: 0 0 24px;
			font-size: 13px;
			color: #50575e;
		}
		.acrossai-mcp-consent__destination-host {
			display: block;
			color: #1d2327;
			font-size: 18px;
			font-weight: 600;
			margin: 4px 0;
			overflow-wrap: anywhere;
		}
		.acrossai-mcp-consent__destination-uri {
			display: block;
			font-size: 12px;
			overflow-wrap: anywhere;
		}
		.acrossai-mcp-consent__bullets {
			margin: 0 0 24px;
			padding: 0 0 0 20px;
		}
		.acrossai-mcp-consent__bullets li {
			margin-bottom: 6px;
		}
		.acrossai-mcp-consent__buttons {
			display: flex;
			gap: 8px;
			margin-top: 24px;
		}
		.acrossai-mcp-consent__button {
			flex: 1;
			padding: 10px;
			font-size: 14px;
			border: 1px solid #2271b1;
			background: #2271b1;
			color: #fff;
			border-radius: 3px;
			cursor: pointer;
		}
		.acrossai-mcp-consent__button--deny {
			background: #fff;
			color: #2271b1;
		}
	</style>
</head>
<body>
	<div class="acrossai-mcp-consent">
		<?php if ( '' !== $connector_icon ) : ?>
			<img class="acrossai-mcp-consent__icon" src="<?php echo esc_url( $connector_icon ); ?>" alt="">
		<?php endif; ?>

		<h1 class="acrossai-mcp-consent__heading"><?php echo esc_html( $branding['heading'] ); ?></h1>
		<p class="acrossai-mcp-consent__subtitle"><?php echo esc_html( $branding['subtitle'] ); ?></p>

		<?php
		// The client's own name for itself, set by the controller only when
		// no connector profile claimed this client. Quoted and attributed to
		// the application, because it is a claim the application made and
		// nothing on this site has checked it.
		if ( '' !== $client_name ) :
			?>
			<p class="acrossai-mcp-consent__selfname">
				<?php
				printf(
					/* translators: %s: the name the OAuth client submitted for itself. */
					esc_html__( 'It calls itself %s. This site has not verified that name.', 'acrossai-mcp-manager' ),
					'“' . esc_html( $client_name ) . '”'
				);
				?>
			</p>
		<?php endif; ?>

		<div class="acrossai-mcp-consent__site">
			<strong><?php echo esc_html( get_bloginfo( 'name' ) ); ?></strong>
			<?php
			printf(
				/* translators: %s: user display name */
				esc_html__( 'Signed in as %s', 'acrossai-mcp-manager' ),
				esc_html( $current_user->display_name )
			);
			?>
		</div>

		<?php
		// Name the destination, not just the client. The heading above is
		// branding the client asked for; this is where approving actually
		// sends the authorization code — the one claim on this page the
		// client cannot choose, because the controller has already checked
		// it against the URIs registered for this client_id.
		//
		// The HOST leads, at the same weight as the site name above, because
		// the full URI alone could still be read wrong: `claude.ai` in
		// `https://claude.ai@evil.test/cb` is userinfo, and the code lands at
		// `evil.test`. $redirect_host is what wp_parse_url() — and the HTTP
		// client — resolves. The full URI stays below it for the path and
		// query, now as supporting detail rather than the only answer.
		if ( '' !== ( $params['redirect_uri'] ?? '' ) ) :
			?>
			<div class="acrossai-mcp-consent__destination">
				<?php esc_html_e( 'Approving sends your authorization to', 'acrossai-mcp-manager' ); ?>
				<strong class="acrossai-mcp-consent__destination-host">
					<?php
					// A URI with no authority component (no host to parse)
					// falls back to the whole string — never to nothing.
					echo esc_html( '' !== $redirect_host ? $redirect_host : $params['redirect_uri'] );
					?>
				</strong>
				<?php if ( '' !== $redirect_host ) : ?>
					<code class="acrossai-mcp-consent__destination-uri"><?php echo esc_html( $params['redirect_uri'] ); ?></code>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<?php if ( ! empty( $branding['permissions_bullets'] ) ) : ?>
			<p><strong><?php esc_html_e( 'This will allow:', 'acrossai-mcp-manager' ); ?></strong></p>
			<ul class="acrossai-mcp-consent__bullets">
				<?php foreach ( $branding['permissions_bullets'] as $bullet ) : ?>
					<li><?php echo esc_html( $bullet ); ?></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>

		<form method="post" action="<?php echo esc_url( $post_url ); ?>">
			<?php
			// Bound by the controller to this client_id, resource,
			// redirect_uri, code_challenge and state — a token minted for one
			// consent screen cannot approve a different request.
			wp_nonce_field( $nonce_action );
			?>
			<?php foreach ( $params as $key => $value ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $value ); ?>">
			<?php endforeach; ?>

			<div class="acrossai-mcp-consent__buttons">
				<button type="submit" name="authorize_action" value="deny" class="acrossai-mcp-consent__button acrossai-mcp-consent__button--deny">
					<?php esc_html_e( 'Deny', 'acrossai-mcp-manager' ); ?>
				</button>
				<button type="submit" name="authorize_action" value="approve" class="acrossai-mcp-consent__button">
					<?php esc_html_e( 'Approve', 'acrossai-mcp-manager' ); ?>
				</button>
			</div>
		</form>
	</div>
</body>
</html>
