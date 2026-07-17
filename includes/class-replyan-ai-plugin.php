<?php
/**
 * Main Chatbot AI plugin coordinator.
 *
 * @package Replyan_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Replyan_AI_Plugin {
	private static $instance = null;

	private $admin;
	private $frontend;
	private $ajax;

	public static function instance(): Replyan_AI_Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		$this->admin    = new Replyan_AI_Admin();
		$this->frontend = new Replyan_AI_Frontend();
		$this->ajax     = new Replyan_AI_Ajax();

		$this->register_hooks();
	}

	private function register_hooks(): void {
		$this->admin->register_hooks();
		$this->frontend->register_hooks();
		$this->ajax->register_hooks();

		if ( file_exists( REPLYAN_AI_DIR . 'includes/premium/index.php' ) ) {
			require_once REPLYAN_AI_DIR . 'includes/premium/index.php';
			if ( function_exists( 'replyan_ai_premium_register_hooks' ) ) {
				replyan_ai_premium_register_hooks();
			}
		}

		add_filter( 'script_loader_tag', array( $this, 'add_module_type_to_scripts' ), 10, 3 );
		add_action( 'admin_init', array( $this, 'maybe_create_tables' ) );
	}

	public function maybe_create_tables(): void {
		if ( get_option( 'replyan_ai_db_version', '' ) !== '1.3' ) {
			Replyan_AI_DB::create_tables();
			if ( function_exists( 'replyan_ai_premium_create_tables' ) ) {
				replyan_ai_premium_create_tables();
			}
			update_option( 'replyan_ai_db_version', '1.3', false );
		}
	}

	public function add_module_type_to_scripts( string $tag, string $handle, string $src ): string {
		if ( in_array( $handle, array( 'replyan-ai-frontend', 'replyan-ai-admin' ), true ) ) {
			if ( false === strpos( $tag, 'type="module"' ) ) {
				$tag = str_replace( '<script ', '<script type="module" ', $tag );
			}
		}

		return $tag;
	}
}
