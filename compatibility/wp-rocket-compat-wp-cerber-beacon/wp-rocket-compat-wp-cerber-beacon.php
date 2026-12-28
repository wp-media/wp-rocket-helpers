<?php
/**
 * Plugin Name: WP Rocket | WP Cerber Beacon Compatibility
 * Description: Adds the wpr-saas-no-intercept header to WP Rocket's beacon status request for WP Cerber anti-spam exceptions.
 * Version:     1.0.0
 * Author:      WP Rocket Support Team
 * Author URI:  https://wp-rocket.me/
 * License:     GNU General Public License v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

namespace WP_Rocket\Helpers\compat\wp_cerber_beacon;

defined( 'ABSPATH' ) or die();

/**
 * Install the fetch wrapper immediately before WP Rocket's asynchronous beacon script.
 *
 * @param string $html Page HTML.
 * @return string
 */
function add_beacon_header( $html ) {

	if ( false !== strpos( $html, 'id="wpr-cerber-beacon-header"' ) ) {
		return $html;
	}

	if ( ! preg_match( '/<script\b[^>]*\sdata-name\s*=\s*(["\'])wpr-wpr-beacon\1[^>]*>/i', $html, $matches, PREG_OFFSET_CAPTURE ) ) {
		return $html;
	}

	$script = <<<'HTML'
<script id="wpr-cerber-beacon-header">
(function () {
    const config = window.rocket_beacon_data;

    if (!config || !config.ajax_url || typeof window.fetch !== 'function') {
        return;
    }

    const ajaxUrl = config.ajax_url;

    if (new URL(ajaxUrl, document.baseURI).origin !== window.location.origin) {
        return;
    }

    const originalFetch = window.fetch;

    window.fetch = function (input, options) {
        if (input === ajaxUrl && options && options.method === 'POST' &&
            options.body instanceof FormData && options.body.get('action') === 'rocket_check_beacon' &&
            options.body.get('rocket_beacon_nonce') === config.nonce) {
            const headers = new Headers(options.headers);

            if (!headers.has('wpr-saas-no-intercept')) {
                headers.set('wpr-saas-no-intercept', 'true');
                return originalFetch.call(this, input, Object.assign({}, options, { headers: headers }));
            }
        }

        return originalFetch.apply(this, arguments);
    };
})();
</script>
HTML;

	return substr_replace( $html, $script, $matches[0][1], 0 );
}

// Run after WP Rocket's beacon insertion and JavaScript optimizations.
add_filter( 'rocket_buffer', __NAMESPACE__ . '\add_beacon_header', PHP_INT_MAX );
add_filter( 'rocket_performance_hints_buffer', __NAMESPACE__ . '\add_beacon_header', PHP_INT_MAX );

/**
 * Clear cached pages when the helper is activated or deactivated.
 */
function clear_cache() {
	if ( function_exists( 'rocket_clean_domain' ) ) {
		rocket_clean_domain();
	}
}
register_activation_hook( __FILE__, __NAMESPACE__ . '\clear_cache' );
register_deactivation_hook( __FILE__, __NAMESPACE__ . '\clear_cache' );
