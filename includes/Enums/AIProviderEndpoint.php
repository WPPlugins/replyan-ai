<?php
/**
 * OpenAI Enums for Replyan AI.
 *
 * @package Replyan_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Replyan_AI_Endpoints {
	public const OPENAI_CHAT_COMPLETIONS     = 'https://api.openai.com/v1/chat/completions';
	public const ANTHROPIC_MESSAGES          = 'https://api.anthropic.com/v1/messages';
	public const GEMINI_BASE                 = 'https://generativelanguage.googleapis.com/v1beta';
	public const OPENROUTER_CHAT_COMPLETIONS = 'https://openrouter.ai/api/v1/chat/completions';
}
