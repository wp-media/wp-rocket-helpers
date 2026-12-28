# WP Rocket | WP Cerber Beacon Compatibility

Adds the `wpr-saas-no-intercept: true` header to WP Rocket's `rocket_check_beacon` AJAX request, allowing WP Cerber to recognize the request using its header-based anti-spam exception.

## Installation

1. Upload the helper ZIP through Plugins → Add New Plugin → Upload Plugin and activate it.
2. In WP Cerber's Anti-spam settings, configure an HTTP header exception for `wpr-saas-no-intercept` with value `true` if it is not already configured.
3. Clear any additional page caches (e.g. hosting or CDN cache). The helper clears WP Rocket's page cache on activation and deactivation.
4. Visit a cached page that still requires performance hints data as a logged-out visitor and check the browser's Network panel. The `rocket_check_beacon` POST request to `admin-ajax.php` should include `wpr-saas-no-intercept: true` and return a successful JSON response.

Deactivate and remove the helper when WP Rocket includes the required header natively. Clear any additional page caches after removal.

Documentation:
* [Configuring exceptions for the anti-spam engine](https://wpcerber.com/antispam-exception-for-specific-http-request/)

Simulated request tests passed with the minified and unminified beacon scripts from WP Rocket 3.24.1 and 3.24.3-alpha2. Live integration testing with WP Rocket 3.24.4 and WP Cerber 10.3 is pending.
