<?php
/**
 * OpenAI Enums for Replyan AI.
 *
 * @package Replyan_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

enum Replyan_AI_Endpoints: string {
	case OPENAI_CHAT_COMPLETIONS = 'https://api.openai.com/v1/chat/completions';
	case ANTHROPIC_MESSAGES = 'https://api.anthropic.com/v1/messages';
	case GEMINI_BASE = 'https://generativelanguage.googleapis.com/v1beta';
	case OPENROUTER_CHAT_COMPLETIONS = 'https://openrouter.ai/api/v1/chat/completions';
}
