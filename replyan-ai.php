<?php
/**
 * @wordpress-plugin
 * Plugin Name:       Replyan AI – AI Support Agent for WordPress
 * Plugin URI:        https://github.com/aninostephen/replyan-ai
 * Description:       Adds a configurable AI chatbot to the WordPress frontend with admin settings.
 * Version:           1.0.2
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Stephen Anino
 * Author URI:        https://github.com/aninostephen
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * GitHub Plugin URI: https://github.com/aninostephen/replyan-ai
 * Text Domain:       replyan-ai
 * Domain Path:       /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'REPLYAN_AI_VERSION', '1.0.4' );
define( 'REPLYAN_AI_FILE', __FILE__ );
define( 'REPLYAN_AI_DIR', plugin_dir_path( __FILE__ ) );
define( 'REPLYAN_AI_URL', plugin_dir_url( __FILE__ ) );

require_once REPLYAN_AI_DIR . 'includes/class-replyan-ai-settings.php';
require_once REPLYAN_AI_DIR . 'includes/class-replyan-ai-admin.php';
require_once REPLYAN_AI_DIR . 'includes/class-replyan-ai-frontend.php';
require_once REPLYAN_AI_DIR . 'includes/class-replyan-ai-ajax.php';
require_once REPLYAN_AI_DIR . 'includes/class-replyan-ai-db.php';
require_once REPLYAN_AI_DIR . 'includes/Enums/AIProviderEndpoint.php';
require_once REPLYAN_AI_DIR . 'includes/AI-Models/class-replyan-ai-openai.php';
require_once REPLYAN_AI_DIR . 'includes/AI-Models/class-replyan-ai-anthropic.php';
require_once REPLYAN_AI_DIR . 'includes/AI-Models/class-replyan-ai-gemini.php';
require_once REPLYAN_AI_DIR . 'includes/AI-Models/class-replyan-ai-openrouter.php';
require_once REPLYAN_AI_DIR . 'includes/utils/logs.php';
require_once REPLYAN_AI_DIR . 'includes/class-replyan-ai-plugin.php';

register_activation_hook( __FILE__, 'replyan_ai_activate' );

function replyan_ai_activate(): void {
	Replyan_AI_Settings::activate();
	Replyan_AI_DB::create_tables();

	require_once REPLYAN_AI_DIR . 'includes/premium/index.php';
	replyan_ai_premium_create_tables();
}

// TEMP: Remove before plugin review
require_once REPLYAN_AI_DIR . 'includes/temp/class-replyan-ai-temp-editor.php';

Replyan_AI_Plugin::instance();

