<?php
/**
 * Interface for Knowledge Source Providers.
 *
 * @package Replyan_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface Replyan_AI_Source_Provider_Interface {
	/**
	 * Retrieves documents mapped to the standard Document DTO structure.
	 *
	 * @return array
	 */
	public function getDocuments(): array;
}
