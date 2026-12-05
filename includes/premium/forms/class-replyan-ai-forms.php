<?php
/**
 * Dynamic Forms handler.
 *
 * @package Replyan_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Replyan_AI_Forms {

	/**
	 * Register hooks.
	 */
	public function register_hooks(): void {
		require_once __DIR__ . '/class-replyan-ai-logic-forms.php';
		( new Replyan_AI_Logic_Forms() )->register_hooks();
	}
}
