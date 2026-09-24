<?php
/**
 * Dashboard APIs for Chatbot AI.
 *
 * @package Replyan_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Replyan_AI_Dashboard {
	public function register_hooks(): void {
		add_action( 'wp_ajax_replyan_ai_get_dashboard_metrics', array( $this, 'get_dashboard_metrics' ) );
	}

	public function get_dashboard_metrics(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized.' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'replyan_ai_admin_settings' ) ) {
			wp_send_json_error( array( 'message' => 'Invalid nonce.' ), 403 );
		}

		global $wpdb;
		$sessions_table = $wpdb->prefix . 'replyan_ai_sessions';
		$leads_table    = $wpdb->prefix . 'replyan_ai_leads';
		$forms_sub_tbl  = $wpdb->prefix . 'replyan_form_submissions';
		$agents_table   = $wpdb->prefix . 'replyan_ai_agents';
		$forms_table    = $wpdb->prefix . 'replyan_forms';
		$messages_table = $wpdb->prefix . 'replyan_ai_messages';

		// Top Section Metrics
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$total_conversations = (int) $wpdb->get_var( "SELECT COUNT(id) FROM {$sessions_table}" );
		$total_leads         = (int) $wpdb->get_var( "SELECT COUNT(id) FROM {$leads_table}" );
		$unread_messages     = (int) $wpdb->get_var( "SELECT SUM(unread_count_admin) FROM {$sessions_table}" );
		$human_takeover      = (int) $wpdb->get_var( "SELECT COUNT(id) FROM {$sessions_table} WHERE is_manual_mode = 1" );
		$forms_submitted     = (int) $wpdb->get_var( "SELECT COUNT(id) FROM {$forms_sub_tbl}" );
		$total_agents        = (int) $wpdb->get_var( "SELECT COUNT(id) FROM {$agents_table}" );

		// Recent Conversations
		$recent_conversations = $wpdb->get_results( "
			SELECT s.*, a.agent_name 
			FROM {$sessions_table} s 
			LEFT JOIN {$agents_table} a ON s.agent_id = a.id 
			ORDER BY s.last_message_at DESC LIMIT 5
		", ARRAY_A );

		if ( $recent_conversations ) {
			foreach ( $recent_conversations as &$conv ) {
				$last_msg = $wpdb->get_row( $wpdb->prepare( "SELECT content, role FROM {$messages_table} WHERE session_id = %s ORDER BY created_at DESC LIMIT 1", $conv['session_id'] ), ARRAY_A );
				$conv['last_message'] = $last_msg ? $last_msg['content'] : '';
				$conv['last_message_role'] = $last_msg ? $last_msg['role'] : '';
			}
		}

		// Recent Leads
		// Check if replyan_form_submissions and replyan_forms exist
		$recent_leads = array();
		$form_performance = array();
		$forms_exist = $wpdb->get_var("SHOW TABLES LIKE '{$forms_table}'") === $forms_table;

		if ($forms_exist) {
			$recent_leads = $wpdb->get_results( "
				SELECT l.*, f.name as form_name 
				FROM {$leads_table} l 
				LEFT JOIN {$forms_sub_tbl} s ON l.session_id = s.session_id 
				LEFT JOIN {$forms_table} f ON s.form_id = f.id 
				ORDER BY l.created_at DESC LIMIT 5
			", ARRAY_A );

			// Form Performance
			$form_performance = $wpdb->get_results( "
				SELECT f.name, COUNT(s.id) as total_submissions 
				FROM {$forms_table} f 
				LEFT JOIN {$forms_sub_tbl} s ON f.id = s.form_id 
				GROUP BY f.id
			", ARRAY_A );
		} else {
			$recent_leads = $wpdb->get_results( "SELECT * FROM {$leads_table} ORDER BY created_at DESC LIMIT 5", ARRAY_A );
		}

		// Agent Performance
		$agent_performance = $wpdb->get_results( "
			SELECT 
				a.id,
				a.agent_name, 
				COUNT(s.id) as total_conversations, 
				SUM(CASE WHEN s.is_manual_mode = 1 THEN 1 ELSE 0 END) as manual_takeovers 
			FROM {$agents_table} a 
			LEFT JOIN {$sessions_table} s ON a.id = s.agent_id 
			GROUP BY a.id, a.agent_name
		", ARRAY_A );

		if ( $agent_performance ) {
			foreach ( $agent_performance as &$ap ) {
				// Leads per agent
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$ap['leads_captured'] = (int) $wpdb->get_var( $wpdb->prepare( "
					SELECT COUNT(l.id) 
					FROM {$leads_table} l 
					INNER JOIN {$sessions_table} s ON l.session_id = s.session_id 
					WHERE s.agent_id = %d
				", $ap['id'] ) );

				if ($forms_exist) {
					// Forms per agent
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$ap['form_submissions'] = (int) $wpdb->get_var( $wpdb->prepare( "
						SELECT COUNT(fs.id) 
						FROM {$forms_sub_tbl} fs 
						INNER JOIN {$sessions_table} s ON fs.session_id = s.session_id 
						WHERE s.agent_id = %d
					", $ap['id'] ) );
				} else {
					$ap['form_submissions'] = 0;
				}
			}
		}

		// AI Category Performance / Distribution (PRO Feature)
		$category_distribution = array();
		$sentiment_metrics     = array();
		$is_pro                = class_exists( 'Replyan_AI_License' ) && Replyan_AI_License::isPro();

		if ( $is_pro ) {
			$insights_table = $wpdb->prefix . 'replyan_ai_conversation_insights';
			$insights_exist = $wpdb->get_var( "SHOW TABLES LIKE '{$insights_table}'" ) === $insights_table;

			if ( $insights_exist ) {
				$configured_categories = class_exists( 'Replyan_Conversation_Insights' ) ? Replyan_Conversation_Insights::get_categories() : array();
				$color_map             = array();
				foreach ( $configured_categories as $cat ) {
					if ( ! empty( $cat['name'] ) ) {
						$key               = strtolower( trim( $cat['name'] ) );
						$color_map[ $key ] = $cat['badge_color'] ?? '#6366f1';
					}
				}

				$cat_counts = $wpdb->get_results( "
					SELECT category, COUNT(id) as total_count 
					FROM {$insights_table} 
					WHERE category IS NOT NULL AND category != '' 
					GROUP BY category 
					ORDER BY total_count DESC
				", ARRAY_A );

				$seen_keys = array();
				if ( ! empty( $cat_counts ) ) {
					foreach ( $cat_counts as $row ) {
						$cat_name              = trim( $row['category'] );
						$cat_key               = strtolower( $cat_name );
						$seen_keys[ $cat_key ] = true;

						$category_distribution[] = array(
							'name'  => $cat_name,
							'count' => (int) $row['total_count'],
							'color' => $color_map[ $cat_key ] ?? '#6366f1',
						);
					}
				}

				// Include enabled categories with 0 count so all active categories are represented
				foreach ( $configured_categories as $cat ) {
					if ( empty( $cat['enabled'] ) || empty( $cat['name'] ) ) {
						continue;
					}
					$cat_key = strtolower( trim( $cat['name'] ) );
					if ( empty( $seen_keys[ $cat_key ] ) ) {
						$category_distribution[] = array(
							'name'  => $cat['name'],
							'count' => 0,
							'color' => $cat['badge_color'] ?? '#6366f1',
						);
					}
				}

				// Sentiment Distribution & Emotions
				$sentiment_colors = array(
					'positive' => '#10b981',
					'neutral'  => '#64748b',
					'negative' => '#ef4444',
					'mixed'    => '#8b5cf6',
				);

				$sentiment_labels = array(
					'positive' => 'Positive',
					'neutral'  => 'Neutral',
					'negative' => 'Negative',
					'mixed'    => 'Mixed',
				);

				$sentiment_counts = $wpdb->get_results( "
					SELECT sentiment, COUNT(id) as total_count 
					FROM {$insights_table} 
					WHERE sentiment IS NOT NULL AND sentiment != '' 
					GROUP BY sentiment 
					ORDER BY total_count DESC
				", ARRAY_A );

				$total_sentiment_count = 0;
				$positive_count        = 0;
				$sentiment_dist        = array();

				if ( ! empty( $sentiment_counts ) ) {
					foreach ( $sentiment_counts as $row ) {
						$s_key = strtolower( trim( $row['sentiment'] ) );
						$count = (int) $row['total_count'];
						$total_sentiment_count += $count;

						if ( 'positive' === $s_key ) {
							$positive_count = $count;
						}

						$sentiment_dist[] = array(
							'name'  => $sentiment_labels[ $s_key ] ?? ucfirst( $s_key ),
							'value' => $count,
							'color' => $sentiment_colors[ $s_key ] ?? '#3b82f6',
						);
					}
				}

				// Top Emotions
				$top_emotions   = array();
				$emotion_counts = $wpdb->get_results( "
					SELECT emotion, COUNT(id) as total_count 
					FROM {$insights_table} 
					WHERE emotion IS NOT NULL AND emotion != '' 
					GROUP BY emotion 
					ORDER BY total_count DESC 
					LIMIT 5
				", ARRAY_A );

				if ( ! empty( $emotion_counts ) ) {
					foreach ( $emotion_counts as $erow ) {
						$top_emotions[] = array(
							'name'  => ucfirst( trim( $erow['emotion'] ) ),
							'count' => (int) $erow['total_count'],
						);
					}
				}

				$sentiment_metrics = array(
					'distribution'  => $sentiment_dist,
					'total'         => $total_sentiment_count,
					'positive_rate' => $total_sentiment_count > 0 ? (int) round( ( $positive_count / $total_sentiment_count ) * 100 ) : 0,
					'top_emotions'  => $top_emotions,
				);
			}
		}

		// phpcs:enable

		wp_send_json_success( array(
			'top_metrics'           => array(
				'total_conversations' => $total_conversations,
				'total_leads'         => $total_leads,
				'unread_messages'     => $unread_messages,
				'human_takeover'      => $human_takeover,
				'forms_submitted'     => $forms_submitted,
				'total_agents'        => $total_agents,
			),
			'recent_conversations'  => $recent_conversations,
			'recent_leads'          => $recent_leads,
			'form_performance'      => $form_performance,
			'agent_performance'     => $agent_performance,
			'category_distribution' => $category_distribution,
			'sentiment_metrics'     => $sentiment_metrics,
		) );
	}
}
