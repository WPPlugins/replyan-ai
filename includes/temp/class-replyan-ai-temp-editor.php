<?php
/**
 * Temporary Frontend Agent Instruction Editor
 * 
 * TODO: Delete this file and remove its require_once before submitting to plugin review.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Replyan_AI_Temp_Editor {

	public function __construct() {
		add_shortcode( 'replyan_ai_instruction_editor', array( $this, 'render_shortcode' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_route' ) );
	}

	public function render_shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'agent' => 0,
			),
			$atts,
			'replyan_ai_instruction_editor'
		);

		$agent_id = (int) $atts['agent'];
		if ( ! $agent_id ) {
			return '<p>Error: Please provide an agent ID, e.g. [replyan_ai_instruction_editor agent="1"]</p>';
		}

		global $wpdb;
		$table = $wpdb->prefix . 'replyan_ai_agents';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$agent = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $agent_id ) );

		if ( ! $agent ) {
			return '<p>Error: Agent not found.</p>';
		}

		$nonce = wp_create_nonce( 'replyan_temp_edit_' . $agent_id );
		$rest_url = esc_url_raw( rest_url( 'replyan/v1/temp-update-instruction' ) );

		ob_start();
		?>
		<div id="replyan-temp-editor-<?php echo esc_attr( $agent_id ); ?>" style="max-width: 800px; margin: 20px auto; font-family: sans-serif;">
			<h3 style="margin-bottom: 10px;">Edit Instruction: <?php echo esc_html( $agent->agent_name ); ?></h3>
			<textarea 
				id="replyan-temp-instruction-<?php echo esc_attr( $agent_id ); ?>" 
				style="width: 100%; min-height: 400px; padding: 15px; border: 1px solid #ccc; border-radius: 8px; font-size: 14px; line-height: 1.5; resize: vertical;"
				maxlength="15000"><?php echo esc_textarea( $agent->instruction ); ?></textarea>
			
			<div style="display: flex; justify-content: space-between; align-items: center; margin-top: 10px;">
				<span id="replyan-temp-status-<?php echo esc_attr( $agent_id ); ?>" style="font-size: 14px; color: #666;"></span>
				<button 
					onclick="replyanTempSaveInstruction(<?php echo esc_js( $agent_id ); ?>, '<?php echo esc_js( $nonce ); ?>', '<?php echo esc_js( $rest_url ); ?>')"
					style="background: #2563eb; color: white; border: none; padding: 10px 20px; border-radius: 6px; cursor: pointer; font-weight: bold;">
					Save Instruction
				</button>
			</div>
		</div>

		<script>
		if (typeof window.replyanTempSaveInstruction !== 'function') {
			window.replyanTempSaveInstruction = function(agentId, nonce, restUrl) {
				var statusEl = document.getElementById('replyan-temp-status-' + agentId);
				var textarea = document.getElementById('replyan-temp-instruction-' + agentId);
				
				statusEl.textContent = 'Saving...';
				statusEl.style.color = '#666';

				fetch(restUrl, {
					method: 'POST',
					headers: {
						'Content-Type': 'application/json'
					},
					body: JSON.stringify({
						nonce: nonce,
						agent_id: agentId,
						instruction: textarea.value
					})
				})
				.then(function(response) {
					return response.json();
				})
				.then(function(data) {
					if (data.success) {
						statusEl.textContent = 'Saved successfully!';
						statusEl.style.color = '#16a34a';
						setTimeout(function() { statusEl.textContent = ''; }, 3000);
					} else {
						statusEl.textContent = 'Error: ' + (data.message || 'Unknown error');
						statusEl.style.color = '#dc2626';
					}
				})
				.catch(function(err) {
					statusEl.textContent = 'Error: Network request failed';
					statusEl.style.color = '#dc2626';
				});
			};
		}
		</script>
		<?php
		return ob_get_clean();
	}

	public function register_rest_route() {
		register_rest_route(
			'replyan/v1',
			'/temp-update-instruction',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_update' ),
				'permission_callback' => '__return_true', // Relying on nonce for security
			)
		);
	}

	public function handle_update( WP_REST_Request $request ) {
		$agent_id = (int) $request->get_param( 'agent_id' );
		$nonce    = $request->get_param( 'nonce' );

		if ( ! wp_verify_nonce( $nonce, 'replyan_temp_edit_' . $agent_id ) ) {
			return new WP_Error( 'rest_forbidden', 'Invalid nonce or session expired.', array( 'status' => 403 ) );
		}

		$instruction = wp_kses_post( $request->get_param( 'instruction' ) ?? '' );

		global $wpdb;
		$table = $wpdb->prefix . 'replyan_ai_agents';

		$updated = $wpdb->update(
			$table,
			array( 'instruction' => $instruction ),
			array( 'id' => $agent_id ),
			array( '%s' ),
			array( '%d' )
		);

		if ( $updated === false ) {
			return new WP_Error( 'db_error', 'Failed to update database.', array( 'status' => 500 ) );
		}

		return rest_ensure_response( array(
			'success' => true,
			'message' => 'Instruction updated.',
		) );
	}
}

new Replyan_AI_Temp_Editor();
