<?php
/**
 * Machine translation: base of the providers that are language models.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * A language model translates a JSON list of fragments and answers with another of the same
 * length. The instructions ask it to keep every tag, attribute and placeholder; the answer is
 * checked, and a list of another length, or a fragment whose placeholders changed, is an error,
 * never a half translation.
 */
abstract class APG_Multisite_MT_LLM extends APG_Multisite_MT_Provider {

	/**
	 * Sends the instructions and the text, and returns the answer of the model.
	 *
	 * @param string $system Instructions.
	 * @param string $user   Text to translate (a JSON list).
	 * @return string|WP_Error
	 */
	abstract protected function complete( $system, $user );

	/**
	 * {@inheritDoc}
	 */
	public function fields() {
		return array(
			'api_key' => array(
				'label' => __( 'API key', 'apg-multisite-suite' ),
				'type'  => 'secret',
			),
			'model'   => array(
				'label'       => __( 'Model', 'apg-multisite-suite' ),
				'type'        => 'model',
				'description' => __( 'The models of the account are listed once the key is saved.', 'apg-multisite-suite' ),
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
			'models'    => true,
			'llm'       => true,
			'max_items' => 40,
			'max_chars' => 12000,
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_configured() {
		return '' !== (string) $this->setting( 'api_key' ) && '' !== (string) $this->setting( 'model' );
	}

	/**
	 * Name of a language, for the instructions.
	 *
	 * @param string $locale Locale.
	 * @param string $name   Name given by the caller.
	 * @return string
	 */
	private static function language_name( $locale, $name ) {
		return '' !== (string) $name ? $name . ' (' . $locale . ')' : (string) $locale;
	}

	/**
	 * Instructions of a translation.
	 *
	 * @param string $source  Source locale.
	 * @param string $target  Target locale.
	 * @param array  $context Context.
	 * @return string
	 */
	protected function instructions( $source, $target, array $context ) {
		$lines   = array();
		$lines[] = sprintf(
			'You are a professional translator. Translate every item of the JSON array the user sends from %1$s into %2$s.',
			self::language_name( $source, isset( $context['source_name'] ) ? $context['source_name'] : '' ),
			self::language_name( $target, isset( $context['target_name'] ) ? $context['target_name'] : '' )
		);
		$lines[] = 'Items are fragments of a web page and may contain HTML. Keep every HTML tag and attribute exactly as it is, values included, translating only the visible text. Values like apgattr0123456789 are markers and must stay untouched.';
		$lines[] = 'Placeholders like <x-apg i="3"></x-apg> must appear in the translation exactly as in the original, the same number of times, never translated, changed or removed. Never translate URLs, e-mail addresses, code or shortcodes in square brackets.';
		$lines[] = 'Translate naturally for a native reader of the target language, keeping the meaning, the tone and the formatting. Do not add explanations, notes or anything that is not in the original.';

		if ( ! empty( $context['formality'] ) ) {
			$lines[] = 'formal' === $context['formality'] ? 'Address the reader formally (for example, usted in Spanish, Sie in German, vous in French).' : 'Address the reader informally (for example, tú in Spanish, du in German, tu in French).';
		}
		if ( ! empty( $context['glossary'] ) && is_array( $context['glossary'] ) ) {
			$terms = array();
			foreach ( $context['glossary'] as $term => $translation ) {
				$terms[] = '' === (string) $translation ? '"' . $term . '" (keep it untranslated)' : '"' . $term . '" → "' . $translation . '"';
			}
			$lines[] = 'Use this glossary whenever the term appears: ' . implode( '; ', $terms ) . '.';
		}
		if ( ! empty( $context['site'] ) ) {
			$lines[] = 'About the website, for context only: ' . wp_strip_all_tags( (string) $context['site'] );
		}
		$lines[] = 'Answer ONLY with a JSON array of strings, with the same number of items and in the same order as the array received. No other text, no Markdown.';

		return implode( "\n", $lines );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string[] $texts Fragments, keyed.
	 * @param string   $source Source locale.
	 * @param string   $target Target locale.
	 * @param array    $context Context.
	 */
	protected function translate_batch( array $texts, $source, $target, array $context ) {
		$keys   = array_keys( $texts );
		$answer = $this->complete( $this->instructions( $source, $target, $context ), (string) wp_json_encode( array_values( $texts ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}

		$list = self::read_list( (string) $answer );
		if ( ! is_array( $list ) || count( $list ) !== count( $keys ) ) {
			return new WP_Error( 'apg_multisite_mt_format', sprintf( /* translators: %s: provider. */ __( '%s did not answer with the list of translations it was asked for.', 'apg-multisite-suite' ), $this->label() ) );
		}

		$out = array();
		foreach ( $keys as $index => $key ) {
			if ( ! is_string( $list[ $index ] ) ) {
				return new WP_Error( 'apg_multisite_mt_format', sprintf( /* translators: %s: provider. */ __( '%s did not answer with the list of translations it was asked for.', 'apg-multisite-suite' ), $this->label() ) );
			}
			$out[ $key ] = $list[ $index ];
		}

		return $out;
	}

	/**
	 * The JSON list inside an answer, which a model may wrap in a code fence or a sentence.
	 *
	 * @param string $answer Answer.
	 * @return array|null
	 */
	protected static function read_list( $answer ) {
		$answer = trim( $answer );
		$answer = (string) preg_replace( '/^```(?:json)?\s*|\s*```$/i', '', $answer );
		$list   = json_decode( $answer, true );
		if ( is_array( $list ) && array_values( $list ) === $list ) {
			return $list;
		}
		// An object with the list in its only key ({"translations": […]}).
		if ( is_array( $list ) && 1 === count( $list ) && is_array( reset( $list ) ) ) {
			return array_values( reset( $list ) );
		}
		$start = strpos( $answer, '[' );
		$end   = strrpos( $answer, ']' );
		if ( false !== $start && false !== $end && $end > $start ) {
			$list = json_decode( substr( $answer, $start, $end - $start + 1 ), true );
			if ( is_array( $list ) ) {
				return array_values( $list );
			}
		}

		return null;
	}
}
