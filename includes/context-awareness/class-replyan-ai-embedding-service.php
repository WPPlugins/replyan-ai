<?php
/**
 * Provider-Agnostic Embedding Service.
 *
 * @package Replyan_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Replyan_AI_Embedding_Service {

	/** Gemini embedding model. text-embedding-004 and embedding-001 are shut down. */
	public const GEMINI_MODEL = 'gemini-embedding-001';

	/**
	 * Vector size requested from Gemini. Its default, 3072, makes each stored vector four
	 * times larger than needed and slows the in-PHP search.
	 */
	public const GEMINI_DIMENSIONS = 768;

	/** Retired or prefixed Gemini model IDs that may still be saved in settings. */
	private const GEMINI_RETIRED_MODELS = array( 'text-embedding-004', 'embedding-001', 'embedding-gecko-001' );

	private string $provider;
	private string $model;
	private array  $settings;

	public function __construct( ?array $settings = null ) {
		$this->settings = $settings ?? Replyan_AI_Settings::get();
		$this->provider = $this->settings['embedding_provider'] ?? '';
		$this->model    = $this->settings['embedding_model'] ?? '';

		// Auto-detect embedding provider and model if not explicitly set
		if ( empty( $this->provider ) ) {
			if ( ! empty( $this->settings['api_key'] ) ) {
				$this->provider = 'openai';
				if ( empty( $this->model ) ) {
					$this->model = 'text-embedding-3-small';
				}
			} elseif ( ! empty( $this->settings['openrouter_api_key'] ) ) {
				$this->provider = 'openrouter';
				if ( empty( $this->model ) ) {
					$this->model = 'openai/text-embedding-3-small';
				}
			} elseif ( ! empty( $this->settings['gemini_api_key'] ) ) {
				$this->provider = 'gemini';
			}
		}

		if ( 'gemini' === $this->provider ) {
			$this->model = self::normalize_gemini_model( $this->model );
		}
	}

	/**
	 * Maps a saved Gemini embedding model to one the API still serves.
	 *
	 * @param string $model Saved model ID, possibly with a "google/" or "models/" prefix.
	 * @return string
	 */
	public static function normalize_gemini_model( string $model ): string {
		$model = str_replace( array( 'google/', 'models/' ), '', trim( $model ) );
		if ( '' === $model || in_array( $model, self::GEMINI_RETIRED_MODELS, true ) ) {
			return self::GEMINI_MODEL;
		}
		return $model;
	}

	/**
	 * Identifies the model that produces this service's vectors. Stored with every chunk:
	 * vectors from different models can't be compared, so search only uses chunks with
	 * the current key, and a sync re-embeds chunks with any other key.
	 *
	 * @return string Empty when no embedding provider is available.
	 */
	public function get_model_key(): string {
		if ( '' === $this->provider || '' === $this->model ) {
			return '';
		}
		$key = $this->provider . ':' . $this->model;
		if ( 'gemini' === $this->provider ) {
			$key .= '@' . self::GEMINI_DIMENSIONS;
		}
		return $key;
	}

	/**
	 * Generates an embedding for the given text.
	 *
	 * @param string $text The text to embed.
	 * @return array Array of floats, scaled to unit length.
	 * @throws Exception If generation fails.
	 */
	public function generate( string $text ): array {
		if ( empty( trim( $text ) ) ) {
			return array();
		}

		switch ( $this->provider ) {
			case 'openai':
				$vector = $this->generateOpenAI( $text );
				break;
			case 'openrouter':
				$vector = $this->generateOpenRouter( $text );
				break;
			case 'gemini':
				$vector = $this->generateGemini( $text );
				break;
			case 'anthropic':
				$vector = $this->generateAnthropic( $text ); // e.g. Voyage AI
				break;
			default:
				return array();
		}

		return self::normalize( $vector );
	}

	/**
	 * Embeds every text, or none: throws on the first failure, so callers can keep the
	 * chunks they already have instead of saving part of a document.
	 *
	 * @param string[] $texts Texts to embed.
	 * @return array[] One vector per text, with the same keys.
	 * @throws Exception If any embedding fails or comes back empty.
	 */
	public function generate_all( array $texts ): array {
		$vectors = array();
		foreach ( $texts as $key => $text ) {
			$vector = $this->generate( (string) $text );
			if ( empty( $vector ) ) {
				throw new Exception( 'The embedding provider returned no vector. Check the embedding provider and model settings.' );
			}
			$vectors[ $key ] = $vector;
		}
		return $vectors;
	}

	/**
	 * Scales a vector to unit length. Search ranks by dot product, which equals cosine
	 * similarity only for unit vectors, and Gemini returns unit vectors only at full size.
	 *
	 * @param array $vector Raw vector.
	 * @return array
	 */
	public static function normalize( array $vector ): array {
		$sum = 0.0;
		foreach ( $vector as $value ) {
			$sum += (float) $value * (float) $value;
		}
		if ( $sum <= 0.0 ) {
			return $vector;
		}
		$length = sqrt( $sum );
		foreach ( $vector as $i => $value ) {
			$vector[ $i ] = (float) $value / $length;
		}
		return $vector;
	}

	/**
	 * Generate Batch Embeddings (For Future Support)
	 * 
	 * @param array $texts Array of strings.
	 * @return array Array of embedding arrays.
	 */
	public function generateBatch( array $texts ): array {
		// Future implementation
		throw new Exception( 'Batch embeddings not yet implemented.' );
	}

	private function generateOpenAI( string $text ): array {
		$api_key = $this->settings['api_key'] ?? '';
		if ( empty( $api_key ) ) {
			throw new Exception( 'OpenAI API key is missing.' );
		}

		$response = wp_remote_post( 'https://api.openai.com/v1/embeddings', array(
			'timeout'   => 30,
			'sslverify' => apply_filters( 'https_ssl_verify', false ),
			'headers'   => array(
				'Authorization' => 'Bearer ' . $api_key,
				'Content-Type'  => 'application/json',
			),
			'body'    => wp_json_encode( array(
				'model' => $this->model,
				'input' => $text,
			) ),
		) );

		if ( is_wp_error( $response ) ) {
			throw new Exception( esc_html( 'Network error: ' . $response->get_error_message() ) );
		}

		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( isset( $data['error'] ) ) {
			throw new Exception( esc_html( 'OpenAI API Error: ' . ( $data['error']['message'] ?? 'Unknown error' ) ) );
		}

		if ( isset( $data['data'][0]['embedding'] ) ) {
			return $data['data'][0]['embedding'];
		}

		throw new Exception( 'Unexpected response format from OpenAI.' );
	}

	private function generateOpenRouter( string $text ): array {
		$api_key = $this->settings['openrouter_api_key'] ?? '';
		if ( empty( $api_key ) ) {
			throw new Exception( 'OpenRouter API key is missing.' );
		}

		$response = wp_remote_post( 'https://openrouter.ai/api/v1/embeddings', array(
			'timeout'   => 30,
			'sslverify' => apply_filters( 'https_ssl_verify', false ),
			'headers'   => array(
				'Authorization' => 'Bearer ' . $api_key,
				'Content-Type'  => 'application/json',
			),
			'body'    => wp_json_encode( array(
				'model' => $this->model,
				'input' => $text,
			) ),
		) );

		if ( is_wp_error( $response ) ) {
			throw new Exception( esc_html( 'Network error: ' . $response->get_error_message() ) );
		}

		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( isset( $data['error'] ) ) {
			throw new Exception( esc_html( 'OpenRouter API Error: ' . ( $data['error']['message'] ?? 'Unknown error' ) ) );
		}

		if ( isset( $data['data'][0]['embedding'] ) ) {
			return $data['data'][0]['embedding'];
		}

		throw new Exception( 'Unexpected response format from OpenRouter.' );
	}

	private function generateGemini( string $text ): array {
		$api_key = $this->settings['gemini_api_key'] ?? '';
		if ( empty( $api_key ) ) {
			throw new Exception( 'Gemini API key is missing.' );
		}

		$model = $this->model; // Normalized in the constructor.
		$url   = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:embedContent";

		$response = wp_remote_post( $url, array(
			'timeout'   => 30,
			'sslverify' => apply_filters( 'https_ssl_verify', false ),
			'headers'   => array(
				'Content-Type'   => 'application/json',
				// In a header rather than ?key=, so the key stays out of proxy and server logs.
				'x-goog-api-key' => $api_key,
			),
			'body'    => wp_json_encode( array(
				'model'                => "models/{$model}",
				'content'              => array(
					'parts' => array(
						array( 'text' => $text ),
					),
				),
				'outputDimensionality' => self::GEMINI_DIMENSIONS,
			) ),
		) );

		if ( is_wp_error( $response ) ) {
			throw new Exception( esc_html( 'Network error: ' . $response->get_error_message() ) );
		}

		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( isset( $data['error'] ) ) {
			throw new Exception( esc_html( 'Gemini API Error: ' . ( $data['error']['message'] ?? 'Unknown error' ) ) );
		}

		if ( isset( $data['embedding']['values'] ) ) {
			return $data['embedding']['values'];
		}

		throw new Exception( 'Unexpected response format from Gemini.' );
	}

	private function generateAnthropic( string $text ): array {
		throw new Exception( 'Anthropic embedding not yet implemented.' );
	}
}
