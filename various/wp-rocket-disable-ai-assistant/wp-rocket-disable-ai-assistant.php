<?php
/**
 * Plugin Name: WP Rocket | Disable AI Assistant
 * Description: Disable WP Rocket's AI assistance.
 * Version:     1.0.0
 * Author:      WP Rocket Support Team
 * Author URL:  http://wp-rocket.me/
 * License:     GNU General Public License v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires PHP: 7.0
 * 
 * Copyright SAS WP MEDIA 2024
 */

defined( 'ABSPATH' ) || exit;

add_filter( 'rocket_ai_assistant_available', '__return_false' );
