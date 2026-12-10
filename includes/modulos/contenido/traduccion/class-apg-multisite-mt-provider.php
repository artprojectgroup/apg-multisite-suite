<?php
/**
 * Machine translation: base of a provider.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * A translation service the customer reaches with their own key. Every provider translates a
 * list of HTML fragments from one language into another and gives them back with the same keys;
 * the fragments carry the placeholders of APG_Multisite_MT_Text, which must come back intact.
 *
 * A provider declares what it can do (capabilities()) and the fields of its settings (fields());
 * the plugin keeps the values, with the secrets encrypted, and passes them in config.
 */
abstract class APG_Multisite_MT_Provider {

	/**
	 * Settings of this provider, secrets decrypted.
	 *
	 * @var array
	 */
	protected $config = array();

	/**
	 * Constructor.
	 *
	 * @param array $config Settings of the provider.
	 */
	public function __construct( array $config = array() ) {
		$this->config = $config;
	}

	/**
	 * Slug of the provider.
	 *
	 * @return string
	 */
	abstract public function id();

	/**
	 * Name of the provider.
	 *
	 * @return string
	 */
	abstract public function label();

	/**
	 * Translates some HTML fragments.
	 *
	 * @param string[] $texts   Fragments, keyed.
	 * @param string   $source  Locale of the source (WordPress format, es_ES).
	 * @param string   $target  Locale of the target.
	 * @param array    $context formality (formal|informal|''), glossary (term => translation),
	 *                          site (description of the site), source_name, target_name.
	 * @return string[]|WP_Error The translations with the same keys.
	 */
	abstract protected function translate_batch( array $texts, $source, $target, array $context );

	/**
	 * Fields of the settings: key => label, type (secret|text|url|select|model), choices,
	 * placeholder, description.
	 *
	 * @return array
	 */
	public function fields() {
		return array(
			'api_key' => array(
				'label' => __( 'API key', 'apg-multisite-suite' ),
				'type'  => 'secret',
			),
		);
	}

	/**
	 * What the provider can do.
	 *
	 * @return array formality, glossary (native), models, max_items and max_chars per request,
	 *               llm (a language model that follows instructions).
	 */
	public function capabilities() {
		return array(
			'formality' => false,
			'glossary'  => false,
			'models'    => false,
			'llm'       => false,
			'max_items' => 50,
			'max_chars' => 20000,
		);
	}

	/**
	 * Where to get a key, shown next to the settings.
	 *
	 * @return string URL.
	 */
	public function signup_url() {
		return '';
	}

	/**
	 * Whether the settings needed to translate are there.
	 *
	 * @return bool
	 */
	public function is_configured() {
		foreach ( $this->fields() as $key => $field ) {
			if ( ! empty( $field['required'] ) || 'api_key' === $key ) {
				if ( empty( $field['optional'] ) && '' === (string) $this->setting( $key ) ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * A setting of the provider.
	 *
	 * @param string $key      Key.
	 * @param mixed  $fallback Value when it is not set.
	 * @return mixed
	 */
	protected function setting( $key, $fallback = '' ) {
		return isset( $this->config[ $key ] ) && '' !== $this->config[ $key ] ? $this->config[ $key ] : $fallback;
	}

	/**
	 * Translates any number of fragments, in requests the provider accepts. A fragment longer than
	 * one request is sent alone. The first error stops it, and carries in its data, as partial, what
	 * the requests before it translated: it was paid, and the caller keeps it in its memory so
	 * the retry does not send it again.
	 *
	 * @param string[] $texts   Fragments, keyed.
	 * @param string   $source  Locale of the source.
	 * @param string   $target  Locale of the target.
	 * @param array    $context Context, see translate_batch().
	 * @return string[]|WP_Error
	 */
	public function translate( array $texts, $source, $target, array $context = array() ) {
		$caps  = $this->capabilities();
		$out   = array();
		$batch = array();
		$size  = 0;
		$flush = function () use ( &$batch, &$size, &$out, $source, $target, $context ) {
			if ( ! $batch ) {
				return true;
			}
			$done = $this->translate_batch( $batch, $source, $target, $context );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
			foreach ( array_keys( $batch ) as $key ) {
				if ( ! isset( $done[ $key ] ) || ! is_string( $done[ $key ] ) ) {
					return new WP_Error( 'apg_multisite_mt_incomplete', __( 'The provider did not translate every text.', 'apg-multisite-suite' ) );
				}
				$out[ $key ] = $done[ $key ];
			}
			$batch = array();
			$size  = 0;
			return true;
		};

		foreach ( $texts as $key => $text ) {
			$text   = (string) $text;
			$length = strlen( $text );
			if ( $batch && ( count( $batch ) >= (int) $caps['max_items'] || $size + $length > (int) $caps['max_chars'] ) ) {
				$result = $flush();
				if ( is_wp_error( $result ) ) {
					return self::with_partial( $result, $out );
				}
			}
			$batch[ $key ] = $text;
			$size         += $length;
		}
		$result = $flush();

		return is_wp_error( $result ) ? self::with_partial( $result, $out ) : $out;
	}

	/**
	 * An error with what was translated before it.
	 *
	 * @param WP_Error $error   Error.
	 * @param string[] $partial Translations done before it.
	 * @return WP_Error
	 */
	private static function with_partial( WP_Error $error, array $partial ) {
		if ( $partial ) {
			$data            = $error->get_error_data();
			$data            = is_array( $data ) ? $data : array();
			$data['partial'] = $partial;
			$error->add_data( $data );
		}

		return $error;
	}

	/**
	 * Checks the settings with a real translation.
	 *
	 * @return true|WP_Error
	 */
	public function test() {
		if ( ! $this->is_configured() ) {
			return new WP_Error( 'apg_multisite_mt_settings', __( 'Fill in the settings of the provider.', 'apg-multisite-suite' ) );
		}
		$result = $this->translate( array( 'test' => 'Good morning, how are you?' ), 'en_US', 'es_ES' );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return '' !== trim( wp_strip_all_tags( (string) $result['test'] ) ) ? true : new WP_Error( 'apg_multisite_mt_empty', __( 'The provider answered with an empty translation.', 'apg-multisite-suite' ) );
	}

	/**
	 * Models the account can use, for the providers that have several.
	 *
	 * @return string[]|WP_Error ID => label.
	 */
	public function models() {
		return array();
	}

	/**
	 * Characters used and allowed this period, for the providers that tell.
	 *
	 * @return array|null used, limit (0: no limit) or null.
	 */
	public function usage() {
		return null;
	}

	/**
	 * Code of a WordPress locale for this provider.
	 *
	 * @param string $locale Locale (es_ES, pt_BR, zh_TW, de_DE_formal…).
	 * @param string $role   source|target.
	 * @return string
	 */
	public function language_code( $locale, $role = 'target' ) {
		unset( $role );
		$locale = (string) preg_replace( '/_(formal|informal)$/', '', (string) $locale );
		$parts  = explode( '_', $locale );

		return strtolower( $parts[0] );
	}

	/**
	 * Sends a request and decodes its JSON answer, with the errors every provider shares put in
	 * plain words: a wrong key, too many requests (with the seconds to wait), no characters left,
	 * a service that does not answer.
	 *
	 * @param string $method  GET|POST.
	 * @param string $url     URL.
	 * @param array  $headers Headers.
	 * @param mixed  $body    Body: an array is sent as JSON; a string as it is.
	 * @param int    $timeout Seconds.
	 * @return array|WP_Error Decoded answer.
	 */
	protected function request( $method, $url, array $headers = array(), $body = null, $timeout = 60 ) {
		$args = array(
			'method'  => $method,
			'timeout' => $timeout,
			'headers' => $headers,
		);
		if ( null !== $body ) {
			$args['body'] = is_array( $body ) ? wp_json_encode( $body ) : (string) $body;
			if ( is_array( $body ) && ! isset( $args['headers']['Content-Type'] ) ) {
				$args['headers']['Content-Type'] = 'application/json';
			}
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'apg_multisite_mt_unavailable', sprintf( /* translators: 1: provider, 2: error. */ __( '%1$s did not answer: %2$s', 'apg-multisite-suite' ), $this->label(), $response->get_error_message() ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $raw, true );

		if ( $code >= 200 && $code < 300 ) {
			return is_array( $data ) ? $data : array( '_raw' => $raw );
		}

		return $this->http_error( $code, is_array( $data ) ? $data : array(), $raw, (string) wp_remote_retrieve_header( $response, 'retry-after' ) );
	}

	/**
	 * The error of an answer that is not a success.
	 *
	 * @param int    $code        HTTP code.
	 * @param array  $data        Decoded answer.
	 * @param string $raw         Raw answer.
	 * @param string $retry_after Retry-After header.
	 * @return WP_Error
	 */
	protected function http_error( $code, array $data, $raw, $retry_after = '' ) {
		$detail = $this->error_detail( $data, $raw );

		if ( 401 === $code || 403 === $code ) {
			return new WP_Error( 'apg_multisite_mt_key', sprintf( /* translators: 1: provider, 2: detail. */ __( '%1$s refused the key: %2$s', 'apg-multisite-suite' ), $this->label(), $detail ) );
		}
		if ( 429 === $code ) {
			$wait = is_numeric( $retry_after ) ? max( 1, (int) $retry_after ) : 30;
			return new WP_Error( 'apg_multisite_mt_rate', sprintf( /* translators: 1: provider, 2: detail. */ __( '%1$s asks to wait before sending more: %2$s', 'apg-multisite-suite' ), $this->label(), $detail ), array( 'wait' => $wait ) );
		}
		if ( 456 === $code || 402 === $code ) {
			return new WP_Error( 'apg_multisite_mt_quota', sprintf( /* translators: 1: provider, 2: detail. */ __( '%1$s has no characters left on this account: %2$s', 'apg-multisite-suite' ), $this->label(), $detail ) );
		}
		if ( $code >= 500 ) {
			return new WP_Error( 'apg_multisite_mt_unavailable', sprintf( /* translators: 1: provider, 2: HTTP code, 3: detail. */ __( '%1$s is not available now (%2$d): %3$s', 'apg-multisite-suite' ), $this->label(), $code, $detail ), array( 'wait' => 60 ) );
		}

		return new WP_Error( 'apg_multisite_mt_refused', sprintf( /* translators: 1: provider, 2: HTTP code, 3: detail. */ __( '%1$s refused the request (%2$d): %3$s', 'apg-multisite-suite' ), $this->label(), $code, $detail ) );
	}

	/**
	 * The message of an error answer, whatever its shape.
	 *
	 * @param array  $data Decoded answer.
	 * @param string $raw  Raw answer.
	 * @return string
	 */
	protected function error_detail( array $data, $raw ) {
		foreach ( array( array( 'error', 'message' ), array( 'message' ), array( 'error' ), array( 'detail' ), array( 'Message' ), array( 'error', 'type' ) ) as $path ) {
			$value = $data;
			foreach ( $path as $step ) {
				$value = is_array( $value ) && isset( $value[ $step ] ) ? $value[ $step ] : null;
			}
			if ( is_string( $value ) && '' !== $value ) {
				return wp_strip_all_tags( $value );
			}
		}

		return '' !== $raw ? wp_html_excerpt( wp_strip_all_tags( $raw ), 200, '…' ) : __( 'no details', 'apg-multisite-suite' );
	}
}
