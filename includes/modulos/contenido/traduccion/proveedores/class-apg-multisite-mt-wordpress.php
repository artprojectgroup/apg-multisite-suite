<?php
/**
 * Machine translation: the AI connectors of WordPress.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * The AI client of WordPress (7.0 and later): it translates with the AI provider already set up
 * in the connectors of WordPress, without a key of its own here. The translations of the queue
 * run on the main site, so they use the connectors of the main site.
 */
class APG_Multisite_MT_WordPress extends APG_Multisite_MT_LLM {

	/**
	 * {@inheritDoc}
	 */
	public function id() {
		return 'wordpress';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return __( 'WordPress (the AI connectors of the site)', 'apg-multisite-suite' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function fields() {
		return array(
			'provider' => array(
				'label'       => __( 'Provider of the connectors', 'apg-multisite-suite' ),
				'type'        => 'text',
				'optional'    => true,
				'description' => __( 'Leave it empty to use the one WordPress chooses, or write the ID of a provider of the connectors (openai, anthropic, google…).', 'apg-multisite-suite' ),
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function capabilities() {
		return array(
			'formality' => true,
			'glossary'  => true,
			'models'    => false,
			'llm'       => true,
			'max_items' => 40,
			'max_chars' => 12000,
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_configured() {
		if ( ! function_exists( 'wp_ai_client_prompt' ) || ( function_exists( 'wp_supports_ai' ) && ! wp_supports_ai() ) ) {
			return false;
		}
		try {
			return (bool) $this->builder( 'test' )->is_supported_for_text_generation();
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * A prompt of the AI client.
	 *
	 * @param string $text Text.
	 * @return object WP_AI_Client_Prompt_Builder.
	 */
	private function builder( $text ) {
		$builder = wp_ai_client_prompt( $text );
		if ( '' !== (string) $this->setting( 'provider' ) ) {
			$builder = $builder->using_provider( (string) $this->setting( 'provider' ) );
		}

		return $builder;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $system Instructions.
	 * @param string $user   Text to translate.
	 */
	protected function complete( $system, $user ) {
		try {
			$text = $this->builder( $user )->using_system_instruction( $system )->generate_text();
		} catch ( Throwable $error ) {
			return new WP_Error( 'apg_multisite_mt_unavailable', $error->getMessage(), array( 'wait' => 300 ) );
		}
		if ( is_wp_error( $text ) ) {
			return new WP_Error( 'apg_multisite_mt_unavailable', $text->get_error_message(), array( 'wait' => 300 ) );
		}

		return (string) $text;
	}
}
