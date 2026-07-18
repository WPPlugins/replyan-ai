<?php
/**
 * Dynamic Forms Logic handler.
 *
 * @package Replyan_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Replyan_AI_Logic_Forms {

	/**
	 * Register hooks.
	 */
	public function register_hooks(): void {
		// Standalone Forms
		add_action( 'init', array( $this, 'add_rewrite_rules' ) );
		add_filter( 'query_vars', array( $this, 'add_query_vars' ) );
		add_action( 'template_redirect', array( $this, 'render_standalone_form' ) );

		// Forms CRUD
		add_action( 'wp_ajax_replyan_ai_get_forms', array( $this, 'get_forms' ) );
		add_action( 'wp_ajax_replyan_ai_save_form', array( $this, 'save_form' ) );
		add_action( 'wp_ajax_replyan_ai_delete_form', array( $this, 'delete_form' ) );

		// Form Fields CRUD
		add_action( 'wp_ajax_replyan_ai_get_form_fields', array( $this, 'get_form_fields' ) );
		add_action( 'wp_ajax_replyan_ai_save_form_fields', array( $this, 'save_form_fields' ) );

		// Submissions
		add_action( 'wp_ajax_replyan_ai_get_form_submissions', array( $this, 'get_form_submissions' ) );
		add_action( 'wp_ajax_replyan_ai_export_form_submissions', array( $this, 'export_form_submissions' ) );

		// Agent Forms Mapping
		add_action( 'wp_ajax_replyan_ai_get_agent_forms', array( $this, 'get_agent_forms' ) );
		add_action( 'wp_ajax_replyan_ai_save_agent_forms', array( $this, 'save_agent_forms' ) );

		// Frontend Fetch & Submission
		add_action( 'wp_ajax_replyan_ai_get_dynamic_form', array( $this, 'get_dynamic_form' ) );
		add_action( 'wp_ajax_nopriv_replyan_ai_get_dynamic_form', array( $this, 'get_dynamic_form' ) );
		add_action( 'wp_ajax_replyan_ai_submit_dynamic_form', array( $this, 'submit_dynamic_form' ) );
		add_action( 'wp_ajax_nopriv_replyan_ai_submit_dynamic_form', array( $this, 'submit_dynamic_form' ) );

		// System Prompt Injection
		add_filter( 'replyan_ai_system_prompt', array( $this, 'inject_forms_into_system_prompt' ), 10, 3 );
	}

	/**
	 * Inject dynamic forms capability into system prompt.
	 */
	public function inject_forms_into_system_prompt( string $prompt, string $session_id, int $agent_id ): string {
		if ( ! $agent_id ) {
			return $prompt;
		}

		global $wpdb;
		$forms_table       = $wpdb->prefix . 'replyan_forms';
		$agent_forms_table = $wpdb->prefix . 'replyan_agent_forms';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$forms = $wpdb->get_results( $wpdb->prepare( "
			SELECT f.name, f.slug, f.ai_instruction, f.description 
			FROM {$forms_table} f
			INNER JOIN {$agent_forms_table} af ON f.id = af.form_id
			WHERE af.agent_id = %d AND f.status = 'active'
		", $agent_id ) );
		// phpcs:enable

		if ( empty( $forms ) ) {
			return $prompt;
		}

		$form_instructions = "\n\n=== DYNAMIC FORMS CAPABILITY ===\n";
		$form_instructions .= "You have the ability to show specific forms to the user to capture structured data. ";
		$form_instructions .= "If the user's request matches the criteria for a form, you MUST output ONLY the following JSON payload and absolutely NO other text:\n";
		$form_instructions .= '{"reply": "Conversational text here (optional, use for mixed intent or greetings before showing the form)", "action": "show_form", "form_id": "slug-of-the-form", "form_name": "Name of the form", "internal_description": "Short description to show above the form"}' . "\n\n";
		$form_instructions .= "Available Forms:\n";

		foreach ( $forms as $form ) {
			$form_instructions .= "- Name: {$form->name}\n";
			$form_instructions .= "  Slug (form_id): {$form->slug}\n";
			$form_instructions .= "  When to trigger this form: {$form->ai_instruction}\n";
			$form_instructions .= "  Internal Description: " . ( $form->description ?: 'Please fill out this form.' ) . "\n\n";
		}

		$form_instructions .= "Remember: When triggering a form, output ONLY the JSON string. Do not wrap it in markdown. Do not include conversational text outside the JSON object. Put any conversational text inside the 'reply' key.";

		return $prompt . $form_instructions;
	}

	/**
	 * Verify nonce and admin capability.
	 */
	private function verify_admin_ajax(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
		$nonce = isset( $_REQUEST['nonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['nonce'] ) ) : '';
		if ( empty( $nonce ) || ! wp_verify_nonce( $nonce, 'replyan_ai_admin_settings' ) ) {
			wp_send_json_error( array( 'message' => 'Invalid nonce.' ), 403 );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
		}
	}

	/**
	 * Get forms list.
	 */
	public function get_forms(): void {
		$this->verify_admin_ajax();

		global $wpdb;
		$table = $wpdb->prefix . 'replyan_forms';

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$page     = isset( $_POST['page'] ) ? max( 1, intval( $_POST['page'] ) ) : 1;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$per_page = isset( $_POST['per_page'] ) ? max( 1, intval( $_POST['per_page'] ) ) : 20;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$search   = isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '';

		$offset = ( $page - 1 ) * $per_page;
		$where  = 'WHERE 1=1';
		$args   = array();

		if ( ! empty( $search ) ) {
			$where .= ' AND (name LIKE %s OR slug LIKE %s)';
			$search_like = '%' . $wpdb->esc_like( $search ) . '%';
			$args[]      = $search_like;
			$args[]      = $search_like;
		}

		$query       = "SELECT * FROM {$table} {$where} ORDER BY created_at DESC LIMIT %d OFFSET %d";
		$count_query = "SELECT COUNT(*) FROM {$table} {$where}";

		$args[] = $per_page;
		$args[] = $offset;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$total = $wpdb->get_var( $args ? $wpdb->prepare( $count_query, array_slice( $args, 0, -2 ) ) : $count_query );
		$forms = $wpdb->get_results( $wpdb->prepare( $query, $args ), ARRAY_A );
		// phpcs:enable

		wp_send_json_success( array(
			'forms' => $forms,
			'total' => (int) $total,
			'page'  => $page,
		) );
	}

	/**
	 * Save form.
	 */
	public function save_form(): void {
		$this->verify_admin_ajax();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$data = isset( $_POST['data'] ) ? json_decode( wp_unslash( $_POST['data'] ), true ) : array();
		if ( empty( $data['name'] ) || empty( $data['slug'] ) ) {
			wp_send_json_error( array( 'message' => 'Name and slug are required.' ) );
		}

		global $wpdb;
		$table = $wpdb->prefix . 'replyan_forms';

		$form_id         = ! empty( $data['id'] ) ? intval( $data['id'] ) : 0;
		$name            = sanitize_text_field( $data['name'] );
		$slug            = sanitize_title( $data['slug'] );
		$description     = sanitize_textarea_field( $data['description'] ?? '' );
		$ai_instruction  = sanitize_textarea_field( $data['ai_instruction'] ?? '' );
		$button_text     = sanitize_text_field( $data['button_text'] ?? '' );
		$success_message = sanitize_textarea_field( $data['success_message'] ?? '' );
		$status          = sanitize_text_field( $data['status'] ?? 'active' );

		// Check if slug exists
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE slug = %s AND id != %d", $slug, $form_id ) );
		if ( $existing ) {
			wp_send_json_error( array( 'message' => 'A form with this slug already exists.' ) );
		}

		$form_data = array(
			'name'            => $name,
			'slug'            => $slug,
			'description'     => $description,
			'ai_instruction'  => $ai_instruction,
			'button_text'     => $button_text,
			'success_message' => $success_message,
			'status'          => $status,
			'updated_at'      => current_time( 'mysql' ),
		);

		if ( $form_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update( $table, $form_data, array( 'id' => $form_id ) );
			wp_send_json_success( array( 'id' => $form_id ) );
		} else {
			$form_data['created_at'] = current_time( 'mysql' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->insert( $table, $form_data );
			wp_send_json_success( array( 'id' => $wpdb->insert_id ) );
		}
	}

	/**
	 * Delete form.
	 */
	public function delete_form(): void {
		$this->verify_admin_ajax();
		
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$form_id = isset( $_POST['id'] ) ? intval( $_POST['id'] ) : 0;
		if ( ! $form_id ) {
			wp_send_json_error( array( 'message' => 'Invalid ID.' ) );
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->prefix . 'replyan_forms', array( 'id' => $form_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->prefix . 'replyan_form_fields', array( 'form_id' => $form_id ) );
		
		wp_send_json_success();
	}

	/**
	 * Get form fields.
	 */
	public function get_form_fields(): void {
		$this->verify_admin_ajax();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$form_id = isset( $_POST['form_id'] ) ? intval( $_POST['form_id'] ) : 0;

		global $wpdb;
		$table = $wpdb->prefix . 'replyan_form_fields';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$fields = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE form_id = %d ORDER BY sort_order ASC", $form_id ), ARRAY_A );

		// Decode options back to array for frontend
		if ( $fields ) {
			foreach ( $fields as &$field ) {
				if ( ! empty( $field['options'] ) ) {
					$field['options'] = json_decode( $field['options'], true );
				}
			}
		}

		wp_send_json_success( array( 'fields' => $fields ) );
	}

	/**
	 * Save form fields.
	 */
	public function save_form_fields(): void {
		$this->verify_admin_ajax();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$form_id = isset( $_POST['form_id'] ) ? intval( $_POST['form_id'] ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$fields  = isset( $_POST['fields'] ) ? json_decode( wp_unslash( $_POST['fields'] ), true ) : array();

		if ( ! $form_id ) {
			wp_send_json_error( array( 'message' => 'Form ID required.' ) );
		}

		global $wpdb;
		$table = $wpdb->prefix . 'replyan_form_fields';

		// Overwrite all fields for simplicity of sync
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $table, array( 'form_id' => $form_id ) );

		if ( ! empty( $fields ) && is_array( $fields ) ) {
			$sort_order = 0;
			foreach ( $fields as $field ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->insert( $table, array(
					'form_id'     => $form_id,
					'label'       => sanitize_text_field( $field['label'] ?? '' ),
					'field_key'   => sanitize_title( $field['field_key'] ?? '' ),
					'type'        => sanitize_text_field( $field['type'] ?? 'text' ),
					'placeholder' => sanitize_text_field( $field['placeholder'] ?? '' ),
					'help_text'   => sanitize_textarea_field( $field['help_text'] ?? '' ),
					'options'     => isset( $field['options'] ) ? wp_json_encode( $field['options'] ) : null,
					'is_required' => ! empty( $field['is_required'] ) ? 1 : 0,
					'sort_order'  => $sort_order++,
					'updated_at'  => current_time( 'mysql' ),
					'created_at'  => current_time( 'mysql' ),
				) );
			}
		}

		wp_send_json_success();
	}

	/**
	 * Get form submissions.
	 */
	public function get_form_submissions(): void {
		$this->verify_admin_ajax();

		global $wpdb;
		$table = $wpdb->prefix . 'replyan_form_submissions';

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$page     = isset( $_POST['page'] ) ? max( 1, intval( $_POST['page'] ) ) : 1;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$per_page = isset( $_POST['per_page'] ) ? max( 1, intval( $_POST['per_page'] ) ) : 20;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$form_id  = isset( $_POST['form_id'] ) ? intval( $_POST['form_id'] ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$search   = isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '';

		$offset = ( $page - 1 ) * $per_page;
		$where  = 'WHERE 1=1';
		$args   = array();

		if ( $form_id ) {
			$where .= ' AND form_id = %d';
			$args[] = $form_id;
		}

		if ( $search ) {
			$where .= ' AND values LIKE %s';
			$args[] = '%' . $wpdb->esc_like( $search ) . '%';
		}

		$query       = "SELECT * FROM {$table} {$where} ORDER BY created_at DESC LIMIT %d OFFSET %d";
		$count_query = "SELECT COUNT(*) FROM {$table} {$where}";

		$args[] = $per_page;
		$args[] = $offset;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$total       = $wpdb->get_var( $args ? $wpdb->prepare( $count_query, array_slice( $args, 0, -2 ) ) : $count_query );
		$submissions = $wpdb->get_results( $wpdb->prepare( $query, $args ), ARRAY_A );
		// phpcs:enable

		if ( $submissions ) {
			foreach ( $submissions as &$sub ) {
				$sub['values'] = json_decode( $sub['values'], true );
			}
		}

		$fields_table = $wpdb->prefix . 'replyan_form_fields';
		$fields       = array();
		if ( $form_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$fields = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$fields_table} WHERE form_id = %d ORDER BY sort_order ASC", $form_id ), ARRAY_A );
		}

		wp_send_json_success( array(
			'submissions' => $submissions,
			'total'       => (int) $total,
			'page'        => $page,
			'fields'      => $fields,
		) );
	}

	/**
	 * Export form submissions as CSV.
	 */
	public function export_form_submissions(): void {
		$this->verify_admin_ajax();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$form_id = isset( $_GET['form_id'] ) ? intval( $_GET['form_id'] ) : 0;
		if ( ! $form_id ) {
			wp_die( 'Invalid form' );
		}

		global $wpdb;
		$table = $wpdb->prefix . 'replyan_form_submissions';
		
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$submissions = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE form_id = %d ORDER BY created_at DESC", $form_id ), ARRAY_A );
		
		$fields_table = $wpdb->prefix . 'replyan_form_fields';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$fields = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$fields_table} WHERE form_id = %d ORDER BY sort_order ASC", $form_id ), ARRAY_A );
		
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="submissions-' . $form_id . '-' . gmdate( 'Y-m-d' ) . '.csv"' );

		$output = fopen( 'php://output', 'w' );
		
		if ( $submissions ) {
			$headers = array();
			
			// Add ordered fields first
			if ( $fields ) {
				foreach ( $fields as $field ) {
					$headers[$field['field_key']] = $field['label'];
				}
			}

			// Add any extra dynamic fields
			foreach ( $submissions as $sub ) {
				$values = json_decode( $sub['values'], true );
				if ( is_array( $values ) ) {
					foreach ( array_keys( $values ) as $k ) {
						if ( ! isset( $headers[$k] ) ) {
							$headers[$k] = ucwords( str_replace( '_', ' ', $k ) );
						}
					}
				}
			}

			$csv_headers = array_merge( array_values( $headers ), array( 'Date' ) );
			
			fputcsv( $output, $csv_headers );
			
			$header_keys = array_keys( $headers );
			foreach ( $submissions as $sub ) {
				$row = array();
				$values = json_decode( $sub['values'], true );
				foreach ( $header_keys as $hk ) {
					$row[] = isset( $values[$hk] ) ? (string) $values[$hk] : '';
				}
				$row[] = $sub['created_at'];
				fputcsv( $output, $row );
			}
		} else {
			fputcsv( $output, array( 'No submissions found' ) );
		}
		
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $output );
		exit;
	}

	/**
	 * Submit form from frontend.
	 */
	/**
	 * Get a dynamic form for the frontend by its slug
	 */
	public function get_dynamic_form(): void {
		// Nonce check can be skipped for public fetching, or we can use the general chat nonce
		// Let's use the chat nonce for security if possible, though a public form might not strict need it.
		// For now, no strict nonce is needed to just view a form template, but we can verify it exists.

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$slug = sanitize_text_field( wp_unslash( $_POST['slug'] ?? '' ) );
		if ( ! $slug ) {
			wp_send_json_error( array( 'message' => 'Slug is required.' ), 400 );
		}

		global $wpdb;
		$forms_table  = $wpdb->prefix . 'replyan_forms';
		$fields_table = $wpdb->prefix . 'replyan_form_fields';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$form = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$forms_table} WHERE slug = %s AND status = 'active'", $slug ), ARRAY_A );

		if ( ! $form ) {
			wp_send_json_error( array( 'message' => 'Form not found or inactive.' ), 404 );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$fields = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$fields_table} WHERE form_id = %d ORDER BY sort_order ASC", $form['id'] ), ARRAY_A );

		wp_send_json_success( array(
			'form'   => $form,
			'fields' => $fields,
		) );
	}

	public function submit_dynamic_form(): void {
		// Verify frontend nonce
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( empty( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'replyan_ai_chat' ) ) {
			wp_send_json_error( array( 'message' => 'Session expired. Please refresh the page.' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$form_id    = isset( $_POST['form_id'] ) ? intval( $_POST['form_id'] ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$session_id = isset( $_POST['session_id'] ) ? sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$values     = isset( $_POST['values'] ) ? wp_unslash( $_POST['values'] ) : '{}';

		if ( ! $form_id ) {
			wp_send_json_error( array( 'message' => 'Invalid form.' ) );
		}

		global $wpdb;
		$table = $wpdb->prefix . 'replyan_form_submissions';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert( $table, array(
			'form_id'    => $form_id,
			'session_id' => $session_id,
			'user_id'    => get_current_user_id() ?: null,
			'values'     => $values,
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			'ip_address' => isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '',
			'user_agent' => sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ?? '' ) ),
			'created_at' => current_time( 'mysql' ),
			'updated_at' => current_time( 'mysql' ),
		) );

		// Return the configured success message
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$form = $wpdb->get_row( $wpdb->prepare( "SELECT success_message FROM {$wpdb->prefix}replyan_forms WHERE id = %d", $form_id ) );
		$msg  = ! empty( $form->success_message ) ? $form->success_message : 'Form submitted successfully.';

		wp_send_json_success( array( 'message' => $msg ) );
	}

	/**
	 * Get assigned forms for an agent.
	 */
	public function get_agent_forms(): void {
		$this->verify_admin_ajax();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$agent_id = isset( $_POST['agent_id'] ) ? intval( $_POST['agent_id'] ) : 0;

		global $wpdb;
		$table = $wpdb->prefix . 'replyan_agent_forms';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$forms = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE agent_id = %d ORDER BY sort_order ASC", $agent_id ), ARRAY_A );

		wp_send_json_success( array( 'forms' => $forms ) );
	}

	/**
	 * Save assigned forms for an agent.
	 */
	public function save_agent_forms(): void {
		$this->verify_admin_ajax();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$agent_id = isset( $_POST['agent_id'] ) ? intval( $_POST['agent_id'] ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$forms    = isset( $_POST['forms'] ) ? json_decode( wp_unslash( $_POST['forms'] ), true ) : array();

		if ( ! $agent_id ) {
			wp_send_json_error( array( 'message' => 'Agent ID required.' ) );
		}

		global $wpdb;
		$table = $wpdb->prefix . 'replyan_agent_forms';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $table, array( 'agent_id' => $agent_id ) );

		if ( ! empty( $forms ) && is_array( $forms ) ) {
			$sort_order = 0;
			foreach ( $forms as $form ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->insert( $table, array(
					'agent_id'   => $agent_id,
					'form_id'    => intval( $form['form_id'] ?? 0 ),
					'is_default' => ! empty( $form['is_default'] ) ? 1 : 0,
					'sort_order' => $sort_order++,
					'created_at' => current_time( 'mysql' ),
				) );
			}
		}

		wp_send_json_success();
	}

	public function add_rewrite_rules(): void {
		add_rewrite_rule( '^rai/([^/]+)/([^/]+)/?', 'index.php?replyan_ai_form=$matches[1]&replyan_ai_session=$matches[2]', 'top' );
	}

	public function add_query_vars( array $vars ): array {
		$vars[] = 'replyan_ai_form';
		$vars[] = 'replyan_ai_session';
		return $vars;
	}

	public function render_standalone_form(): void {
		$form_slug  = get_query_var( 'replyan_ai_form' );
		$session_id = get_query_var( 'replyan_ai_session' );

		if ( $form_slug ) {
			$settings = Replyan_AI_Settings::get();
			?>
			<!DOCTYPE html>
			<html <?php language_attributes(); ?>>
			<head>
				<meta charset="<?php bloginfo( 'charset' ); ?>">
				<meta name="viewport" content="width=device-width, initial-scale=1">
				<title><?php esc_html_e( 'Form', 'replyan-ai' ); ?></title>
				<?php wp_head(); ?>
				<style>
					body { margin: 0; padding: 0; background-color: #f8fafc; min-height: 100vh; display: flex; align-items: center; justify-content: center; }
					#replyan-ai-standalone-form { width: 100%; max-width: 600px; padding: 20px; }
				</style>
			</head>
			<body>
				<div id="replyan-ai-standalone-form" style="--replyan-ai-primary: <?php echo esc_attr( $settings['primary_color'] ); ?>;" data-form="<?php echo esc_attr( $form_slug ); ?>" data-session="<?php echo esc_attr( $session_id ); ?>"></div>
				<?php wp_footer(); ?>
			</body>
			</html>
			<?php
			exit;
		}
	}
}
