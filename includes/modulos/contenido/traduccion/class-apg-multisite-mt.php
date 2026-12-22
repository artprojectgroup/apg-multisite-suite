<?php
/**
 * Machine translation: providers, settings, keys and usage.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Everything machine translation needs to know before translating: which providers exist, which
 * one translates into each language, the keys of the customer (kept encrypted, never shown), the
 * glossary, the formality and the context of each language, and the characters used this month
 * against the limit the customer set.
 *
 * The settings live in one network option, apart from the module settings, so that the keys never
 * travel with an export of the configuration.
 */
final class APG_Multisite_MT {

	/**
	 * Network option of the settings.
	 */
	const OPTION = 'apg_multisite_mt';

	/**
	 * Network option of the characters used, by month and provider.
	 */
	const USAGE_OPTION = 'apg_multisite_mt_usage';

	/**
	 * Network transient with the models of each provider.
	 */
	const MODELS_TRANSIENT = 'apg_multisite_mt_models_';

	/**
	 * Network transient with the result of the last save, for its notice.
	 */
	const RESULT_TRANSIENT = 'apg_multisite_mt_result_';

	/**
	 * Prefix of a value encrypted with the key derived from the salts of wp-config.php: the one
	 * written before 2.3.0. Still read, and rewritten with the local key as soon as it opens.
	 */
	const CIPHER_PREFIX = 'apgenc1:';

	/**
	 * Prefix of a value encrypted with the key shared by the APG plugins
	 * (includes/admin/clave-compartida.php), followed by the id of the key: `apgenc2|<id>|<base64>`.
	 */
	const LOCAL_PREFIX = 'apgenc2|';

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'enabled'   => 'no',
			'default'   => '',
			'languages' => array(),
			'formality' => array(),
			'glossary'  => array(),
			'context'   => '',
			'cap'       => 0,
			'auto'      => 'yes',
			'providers' => array(),
		);
	}

	/**
	 * Settings.
	 *
	 * @return array
	 */
	public static function settings() {
		$stored = get_site_option( self::OPTION, array() );

		return wp_parse_args( is_array( $stored ) ? $stored : array(), self::defaults() );
	}

	/**
	 * Whether machine translation is on and some provider can translate.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		$settings = self::settings();
		if ( 'yes' !== $settings['enabled'] ) {
			return false;
		}
		foreach ( array_keys( self::providers() ) as $id ) {
			$provider = self::get( $id );
			if ( $provider && $provider->is_configured() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Providers: slug => class.
	 *
	 * @return array
	 */
	public static function providers() {
		// The AI connectors of WordPress translate in every version; the other services are Pro.
		$providers = array( 'wordpress' => 'APG_Multisite_MT_WordPress' );

		/**
		 * Filters the machine translation providers. A provider is a class that extends
		 * APG_Multisite_MT_Provider (or APG_Multisite_MT_LLM for a language model).
		 *
		 * @since 1.3.0
		 *
		 * @param array $providers Slug => class name.
		 */
		$providers = (array) apply_filters( 'apg_multisite_mt_providers', $providers );

		return array_filter(
			$providers,
			function ( $name ) {
				return is_string( $name ) && class_exists( $name ) && is_subclass_of( $name, 'APG_Multisite_MT_Provider' );
			}
		);
	}

	/**
	 * A provider with its settings, or null.
	 *
	 * @param string $id     Slug.
	 * @param array  $config Settings to use instead of the stored ones (to test them).
	 * @return APG_Multisite_MT_Provider|null
	 */
	public static function get( $id, $config = null ) {
		$providers = self::providers();
		if ( ! isset( $providers[ $id ] ) ) {
			return null;
		}
		$class = $providers[ $id ];

		return new $class( null === $config ? self::config( $id ) : $config );
	}

	/**
	 * Stored settings of a provider, secrets decrypted, and the constants of wp-config.php on top
	 * (APG_MULTISITE_MT_DEEPL_API_KEY, APG_MULTISITE_MT_AMAZON_SECRET…).
	 *
	 * @param string $id Slug.
	 * @return array
	 */
	public static function config( $id ) {
		$settings = self::settings();
		$stored   = isset( $settings['providers'][ $id ] ) && is_array( $settings['providers'][ $id ] ) ? $settings['providers'][ $id ] : array();
		$config   = array();
		foreach ( $stored as $key => $value ) {
			$config[ $key ] = self::decrypt( (string) $value );
		}
		foreach ( array_keys( self::fields_of( $id ) ) as $key ) {
			$constant = self::constant_name( $id, $key );
			if ( defined( $constant ) ) {
				$config[ $key ] = (string) constant( $constant );
			}
		}

		return $config;
	}

	/**
	 * Name of the constant that sets a field of a provider in wp-config.php.
	 *
	 * @param string $id  Provider.
	 * @param string $key Field.
	 * @return string
	 */
	public static function constant_name( $id, $key ) {
		return strtoupper( 'APG_MULTISITE_MT_' . preg_replace( '/[^a-z0-9]/i', '_', $id ) . '_' . preg_replace( '/[^a-z0-9]/i', '_', $key ) );
	}

	/**
	 * Fields of a provider.
	 *
	 * @param string $id Slug.
	 * @return array
	 */
	private static function fields_of( $id ) {
		$providers = self::providers();
		if ( ! isset( $providers[ $id ] ) ) {
			return array();
		}
		$class = $providers[ $id ];

		return ( new $class( array() ) )->fields();
	}

	/**
	 * The provider that translates into a site, or null when none can.
	 *
	 * @param int $site_id Target site.
	 * @return APG_Multisite_MT_Provider|null
	 */
	public static function for_site( $site_id ) {
		$settings = self::settings();
		$id       = isset( $settings['languages'][ $site_id ] ) && '' !== $settings['languages'][ $site_id ] ? (string) $settings['languages'][ $site_id ] : (string) $settings['default'];
		$provider = '' !== $id ? self::get( $id ) : null;

		return $provider && $provider->is_configured() ? $provider : null;
	}

	/**
	 * Context of a translation from one site into another: formality, glossary, description of
	 * the site and the names of both languages.
	 *
	 * @param int $source_site Source site.
	 * @param int $target_site Target site.
	 * @return array
	 */
	public static function context( $source_site, $target_site ) {
		$settings = self::settings();
		$source   = APG_Multisite_Languages::get( (int) $source_site );
		$target   = APG_Multisite_Languages::get( (int) $target_site );

		return array(
			'formality'   => isset( $settings['formality'][ $target_site ] ) ? (string) $settings['formality'][ $target_site ] : '',
			'glossary'    => self::parse_glossary( isset( $settings['glossary'][ $target_site ] ) ? (string) $settings['glossary'][ $target_site ] : '' ),
			'site'        => (string) $settings['context'],
			'source_name' => (string) $source['name'],
			'target_name' => (string) $target['name'],
		);
	}

	/**
	 * Reads a glossary: one term per line, «term = translation», or just «term» for a term that
	 * is never translated (a brand, a product).
	 *
	 * @param string $text Glossary.
	 * @return array Term => translation ('' keeps it as it is).
	 */
	public static function parse_glossary( $text ) {
		$glossary = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $line ) {
			$line = trim( $line );
			if ( '' === $line || '#' === $line[0] ) {
				continue;
			}
			$parts = array_map( 'trim', explode( '=', $line, 2 ) );
			if ( '' !== $parts[0] ) {
				$glossary[ $parts[0] ] = isset( $parts[1] ) ? $parts[1] : '';
			}
		}

		return $glossary;
	}

	/**
	 * Characters sent this month.
	 *
	 * @return int
	 */
	public static function used_this_month() {
		$usage = get_site_option( self::USAGE_OPTION, array() );
		$month = gmdate( 'Y-m' );

		return isset( $usage[ $month ]['total'] ) ? (int) $usage[ $month ]['total'] : 0;
	}

	/**
	 * Characters left this month under the limit of the customer, or -1 without a limit.
	 *
	 * @return int
	 */
	public static function left_this_month() {
		$cap = (int) self::settings()['cap'];

		return $cap > 0 ? max( 0, $cap - self::used_this_month() ) : -1;
	}

	/**
	 * Adds the characters of a request to the month.
	 *
	 * @param string $provider Provider.
	 * @param int    $chars    Characters.
	 */
	public static function add_usage( $provider, $chars ) {
		$usage = get_site_option( self::USAGE_OPTION, array() );
		$usage = is_array( $usage ) ? $usage : array();
		$month = gmdate( 'Y-m' );
		if ( ! isset( $usage[ $month ] ) ) {
			$usage[ $month ] = array( 'total' => 0 );
		}
		$usage[ $month ]['total']     = (int) $usage[ $month ]['total'] + (int) $chars;
		$usage[ $month ][ $provider ] = ( isset( $usage[ $month ][ $provider ] ) ? (int) $usage[ $month ][ $provider ] : 0 ) + (int) $chars;
		// Twelve months are enough to see the trend.
		krsort( $usage );
		update_site_option( self::USAGE_OPTION, array_slice( $usage, 0, 12, true ) );
	}

	/**
	 * Key of the old cipher, from the salts of WordPress (the same on every site of the network).
	 * Only to read what was written before 2.3.0, and to write when the local key cannot be kept.
	 *
	 * @return string
	 */
	private static function cipher_key() {
		return hash( 'sha256', wp_salt( 'auth' ) . '|apg-multisite-mt', true );
	}

	/**
	 * Encrypts a secret.
	 *
	 * First with the key shared by the APG plugins, kept in wp-content/apg-claves/: rotating the
	 * salts of wp-config.php (a security sweep, a scare) does not touch it. With the old key,
	 * derived from the salts, that made every saved key unreadable and machine translation
	 * stopped without a word. The salts are still used when the local key could not be written
	 * to disk (read-only wp-content): never with a key that only lived in memory. When it
	 * cannot be encrypted at all (PHP without OpenSSL) it returns '' and the key is NOT
	 * saved: a key kept in clear in the database is readable by anyone who gets a copy of it.
	 * The way out is the constant of wp-config.php, which is never stored.
	 *
	 * @param string $value Secret.
	 * @return string Encrypted value, or '' when it could not be encrypted.
	 */
	public static function encrypt( $value ) {
		$value = (string) $value;
		if ( '' === $value || ! function_exists( 'openssl_encrypt' ) ) {
			return '';
		}
		$local = apg_multisite_clave_local( true );
		if ( ! empty( $local ) ) {
			$sealed = self::seal( $value, $local['clave'] );
			if ( '' !== $sealed ) {
				return self::LOCAL_PREFIX . $local['id'] . '|' . $sealed;
			}
		}
		$sealed = self::seal( $value, self::cipher_key() );

		return '' === $sealed ? '' : self::CIPHER_PREFIX . $sealed;
	}

	/**
	 * Encrypts a value with a key.
	 *
	 * @param string $value Value.
	 * @param string $key   Raw key of 32 bytes.
	 * @return string Base64 of iv|tag|cipher text, or '' when it could not be encrypted.
	 */
	private static function seal( $value, $key ) {
		$iv     = random_bytes( 12 );
		$tag    = '';
		$cipher = openssl_encrypt( (string) $value, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
		if ( false === $cipher ) {
			return '';
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary cipher text stored in an option.
		return base64_encode( $iv . $tag . $cipher );
	}

	/**
	 * Opens a value sealed by seal().
	 *
	 * @param string $sealed Base64 of iv|tag|cipher text.
	 * @param string $key    Raw key.
	 * @return string|false The value, or false when it does not open.
	 */
	private static function unseal( $sealed, $key ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary cipher text stored in an option.
		$raw = base64_decode( (string) $sealed, true );
		if ( false === $raw || strlen( $raw ) <= 28 ) {
			return false;
		}

		return openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
	}

	/**
	 * Decrypts a secret: its value, or '' when there is none or it cannot be read. To tell those
	 * two apart, open().
	 *
	 * @param string $value Stored value.
	 * @return string
	 */
	public static function decrypt( $value ) {
		$opened = self::open( $value );

		return $opened['value'];
	}

	/**
	 * Opens a stored secret saying how it went, not only what came out: answering '' both for
	 * "nothing saved" and for "saved, but it cannot be read" is what left machine translation
	 * silently off after a rotation of the salts.
	 *
	 * States:
	 *   empty      Nothing saved.
	 *   plain      Saved without encryption (a server without OpenSSL).
	 *   local      Opened with the key shared by the APG plugins.
	 *   salts      Opened with the old key, from the salts: to be rewritten with the local one.
	 *   unreadable There is a sealed value and it does not open: the salts changed, or the file
	 *              of keys is gone. It is NEVER overwritten by the plugin: if the file comes
	 *              back, the key comes back with it.
	 *
	 * @param string $value Stored value.
	 * @return array array( 'state' => string, 'value' => string )
	 */
	public static function open( $value ) {
		$value      = (string) $value;
		$unreadable = array(
			'state' => 'unreadable',
			'value' => '',
		);
		if ( '' === $value ) {
			return array(
				'state' => 'empty',
				'value' => '',
			);
		}
		$local = 0 === strpos( $value, self::LOCAL_PREFIX );
		if ( ! $local && 0 !== strpos( $value, self::CIPHER_PREFIX ) ) {
			return array(
				'state' => 'plain',
				'value' => $value,
			);
		}
		if ( ! function_exists( 'openssl_decrypt' ) ) {
			return $unreadable;
		}
		if ( $local ) {
			$parts = explode( '|', substr( $value, strlen( self::LOCAL_PREFIX ) ), 2 );
			$key   = 2 === count( $parts ) && '' !== $parts[0] ? apg_multisite_clave_local_por_id( $parts[0] ) : '';
			$plain = '' !== $key ? self::unseal( $parts[1], $key ) : false;

			return is_string( $plain ) ? array(
				'state' => 'local',
				'value' => $plain,
			) : $unreadable;
		}
		$plain = self::unseal( substr( $value, strlen( self::CIPHER_PREFIX ) ), self::cipher_key() );

		return is_string( $plain ) ? array(
			'state' => 'salts',
			'value' => $plain,
		) : $unreadable;
	}

	/**
	 * Saved keys that cannot be read, as provider label => field labels. The fields set with a
	 * constant in wp-config.php are left out: those are the ones used.
	 *
	 * @return array
	 */
	public static function unreadable_secrets() {
		$settings = self::settings();
		$found    = array();
		foreach ( (array) $settings['providers'] as $id => $stored ) {
			$provider = self::get( (string) $id, array() );
			if ( ! $provider || ! is_array( $stored ) ) {
				continue;
			}
			foreach ( $provider->fields() as $key => $field ) {
				if ( isset( $field['type'] ) && 'secret' === $field['type'] && isset( $stored[ $key ] ) && ! defined( self::constant_name( (string) $id, $key ) )
					&& 'unreadable' === self::open( (string) $stored[ $key ] )['state'] ) {
					$found[ $provider->label() ][] = $field['label'];
				}
			}
		}

		return $found;
	}

	/**
	 * Rewrites with the local key the secrets that still open with the salts (or were saved
	 * without encryption), as soon as somebody enters the dashboard. This is the move that has to
	 * happen BEFORE the next rotation of the salts: after it there is nothing left to read.
	 * Nothing is written when the local key cannot be kept, and an unreadable secret is left as
	 * it is.
	 */
	public static function migrate_secrets() {
		// admin_init also runs for admin-ajax.php and admin-post.php without a session: the move
		// waits for somebody who manages the network, so a visitor can never set it off.
		if ( wp_doing_ajax() || ! current_user_can( is_multisite() ? 'manage_network_options' : 'manage_options' ) ) {
			return;
		}
		$stored = get_site_option( self::OPTION, array() );
		if ( ! is_array( $stored ) || empty( $stored['providers'] ) || ! is_array( $stored['providers'] ) || ! function_exists( 'openssl_encrypt' ) ) {
			return;
		}
		$changed = false;
		foreach ( $stored['providers'] as $id => $values ) {
			$provider = is_array( $values ) ? self::get( (string) $id, array() ) : null;
			if ( ! $provider ) {
				continue;
			}
			foreach ( $provider->fields() as $key => $field ) {
				if ( ! isset( $field['type'], $values[ $key ] ) || 'secret' !== $field['type'] ) {
					continue;
				}
				$opened = self::open( (string) $values[ $key ] );
				if ( ! in_array( $opened['state'], array( 'salts', 'plain' ), true ) ) {
					continue;
				}
				// Only with a local key that is on disk: re-encrypting with the salts again
				// would change nothing.
				$local = apg_multisite_clave_local( true );
				if ( empty( $local ) ) {
					return;
				}
				$again = self::encrypt( $opened['value'] );
				if ( 0 === strpos( $again, self::LOCAL_PREFIX ) ) {
					$stored['providers'][ $id ][ $key ] = $again;
					$changed                            = true;
				}
			}
		}
		if ( $changed ) {
			update_site_option( self::OPTION, $stored );
		}
	}

	/**
	 * Notice in the network admin when a saved key cannot be read: machine translation does not
	 * translate with that provider, and before this it said nothing.
	 */
	public static function unreadable_notice() {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			return;
		}
		if ( apg_multisite_claves_fichero_ilegible() ) {
			wp_admin_notice(
				sprintf(
					/* translators: %s: path of the file of keys. */
					__( 'APG Multisite Suite cannot read the file of keys shared by the APG plugins, %s. It is not replaced, so that the other APG plugins do not lose their keys: check its permissions. Until it can be read, the keys of machine translation are encrypted with the security keys of wp-config.php, and changing those keys would make them unreadable.', 'apg-multisite-suite' ),
					'<code>' . esc_html( str_replace( ABSPATH, '', apg_multisite_claves_ruta() ) ) . '</code>'
				),
				array(
					'type'           => 'warning',
					'paragraph_wrap' => true,
				)
			);
		}
		$found = self::unreadable_secrets();
		if ( ! $found ) {
			return;
		}
		$lines = array();
		foreach ( $found as $provider => $fields ) {
			$lines[] = $provider . ' (' . implode( ', ', $fields ) . ')';
		}
		wp_admin_notice(
			sprintf(
				/* translators: 1: providers and their fields, 2: link to the settings. */
				__( 'APG Multisite Suite cannot read the saved keys of machine translation: %1$s. The security keys of wp-config.php have probably changed, and those providers do not translate until the keys are written again in %2$s.', 'apg-multisite-suite' ),
				esc_html( implode( '; ', $lines ) ),
				'<a href="' . esc_url( APG_Multisite_Settings::get_page_url( 'content', 'machine' ) ) . '">' . esc_html__( 'Machine translation', 'apg-multisite-suite' ) . '</a>'
			),
			array(
				'type'           => 'error',
				'paragraph_wrap' => true,
			)
		);
	}

	/**
	 * Models of a provider, from its API, kept for a day.
	 *
	 * @param string $id      Provider.
	 * @param bool   $refresh Whether to ask the API again.
	 * @return array ID => label.
	 */
	public static function models( $id, $refresh = false ) {
		$cached = get_site_transient( self::MODELS_TRANSIENT . $id );
		if ( ! $refresh && is_array( $cached ) ) {
			return $cached;
		}
		$provider = self::get( $id );
		if ( ! $provider || empty( $provider->capabilities()['models'] ) ) {
			return array();
		}
		$models = $provider->models();
		if ( is_wp_error( $models ) ) {
			return is_array( $cached ) ? $cached : array();
		}
		set_site_transient( self::MODELS_TRANSIENT . $id, $models, DAY_IN_SECONDS );

		return $models;
	}

	/**
	 * Saves the settings of the section, from the submitted form. A provider whose settings
	 * changed is tested first with a real translation, and if it fails its new settings are not
	 * kept: the notice says why.
	 *
	 * @param array $input Submitted values (apg_multisite_settings[mt]), already unslashed.
	 * @return string Notice slug.
	 */
	public static function save( array $input ) {
		$settings  = self::settings();
		$site_ids  = APG_Multisite_Network::instance()->get_site_ids();
		$providers = self::providers();
		$failed    = array();

		$settings['enabled'] = isset( $input['enabled'] ) && 'yes' === $input['enabled'] ? 'yes' : 'no';
		$settings['context'] = isset( $input['context'] ) ? sanitize_textarea_field( (string) $input['context'] ) : '';
		$settings['cap']     = isset( $input['cap'] ) ? absint( $input['cap'] ) : 0;
		// A provider that is not available now (a Pro one while the license does not work) is not
		// in the form, so it cannot be chosen again: it is kept until another one is chosen.
		$kept                = '' !== (string) $settings['default'] && ! isset( $providers[ $settings['default'] ] ) ? (string) $settings['default'] : '';
		$settings['default'] = isset( $input['default'], $providers[ $input['default'] ] ) ? (string) $input['default'] : $kept;
		$before              = (array) $settings['languages'];

		foreach ( array( 'languages', 'formality', 'glossary' ) as $key ) {
			$settings[ $key ] = array();
		}
		foreach ( $site_ids as $site_id ) {
			$provider = isset( $input['languages'][ $site_id ] ) ? (string) $input['languages'][ $site_id ] : '';
			if ( isset( $providers[ $provider ] ) ) {
				$settings['languages'][ $site_id ] = $provider;
			} elseif ( '' === $provider && isset( $before[ $site_id ] ) && ! isset( $providers[ $before[ $site_id ] ] ) ) {
				$settings['languages'][ $site_id ] = (string) $before[ $site_id ];
			}
			$formality = isset( $input['formality'][ $site_id ] ) ? (string) $input['formality'][ $site_id ] : '';
			if ( in_array( $formality, array( 'formal', 'informal' ), true ) ) {
				$settings['formality'][ $site_id ] = $formality;
			}
			$glossary = isset( $input['glossary'][ $site_id ] ) ? sanitize_textarea_field( (string) $input['glossary'][ $site_id ] ) : '';
			if ( '' !== trim( $glossary ) ) {
				$settings['glossary'][ $site_id ] = $glossary;
			}
		}

		foreach ( $providers as $id => $class ) {
			$stored  = isset( $settings['providers'][ $id ] ) && is_array( $settings['providers'][ $id ] ) ? $settings['providers'][ $id ] : array();
			$fields  = ( new $class( array() ) )->fields();
			$sent    = isset( $input['providers'][ $id ] ) && is_array( $input['providers'][ $id ] ) ? $input['providers'][ $id ] : array();
			$next    = $stored;
			$changed = false;
			$moved   = false;
			$resent  = array();
			foreach ( $fields as $key => $field ) {
				$type = isset( $field['type'] ) ? $field['type'] : 'text';
				if ( 'secret' === $type ) {
					// An empty secret keeps the one stored; the box below it removes it.
					if ( ! empty( $sent[ $key . '_remove' ] ) ) {
						unset( $next[ $key ] );
						$changed = true;
					} elseif ( isset( $sent[ $key ] ) && '' !== trim( (string) $sent[ $key ] ) ) {
						$sealed = self::encrypt( trim( sanitize_text_field( (string) $sent[ $key ] ) ) );
						if ( '' === $sealed ) {
							// Never in clear: the provider keeps what it had and the notice says
							// how to set the key without saving it.
							$failed[ $id ] = sprintf(
								/* translators: %s: constant of wp-config.php. */
								__( 'this server cannot encrypt keys (PHP without OpenSSL), so the key has not been saved. Set it in wp-config.php with the constant %s, or ask your hosting to enable OpenSSL.', 'apg-multisite-suite' ),
								self::constant_name( $id, $key )
							);
							continue 2;
						}
						$next[ $key ]   = $sealed;
						$changed        = true;
						$resent[ $key ] = true;
					}
					continue;
				}
				$value = isset( $sent[ $key ] ) ? trim( sanitize_text_field( (string) $sent[ $key ] ) ) : '';
				if ( 'url' === $type && '' !== $value ) {
					$value = esc_url_raw( $value, array( 'http', 'https' ) );
				}
				if ( (string) ( isset( $stored[ $key ] ) ? $stored[ $key ] : '' ) !== $value ) {
					$changed = true;
					$moved   = $moved || 'url' === $type;
				}
				if ( '' === $value ) {
					unset( $next[ $key ] );
				} else {
					$next[ $key ] = $value;
				}
			}
			// A stored key never goes to an address it was not given for: a new address needs
			// the key written again.
			if ( $moved ) {
				foreach ( $fields as $key => $field ) {
					if ( isset( $field['type'] ) && 'secret' === $field['type'] && empty( $resent[ $key ] ) ) {
						unset( $next[ $key ] );
					}
				}
			}
			if ( ! $changed ) {
				continue;
			}

			$config = array();
			foreach ( $next as $key => $value ) {
				$config[ $key ] = self::decrypt( (string) $value );
			}
			$provider = new $class( $config );
			// A language model without a model yet: the first one of the account, to test it.
			if ( ! empty( $provider->capabilities()['models'] ) && empty( $config['model'] ) && ( '' !== (string) ( isset( $config['api_key'] ) ? $config['api_key'] : '' ) || isset( $config['url'] ) ) ) {
				$models = $provider->models();
				if ( is_array( $models ) && $models ) {
					$next['model']   = (string) key( $models );
					$config['model'] = $next['model'];
					$provider        = new $class( $config );
				}
			}

			if ( $provider->is_configured() ) {
				$test = $provider->test();
				if ( is_wp_error( $test ) ) {
					$failed[ $id ] = $test->get_error_message();
					continue;
				}
			}
			if ( $next ) {
				$settings['providers'][ $id ] = $next;
			} else {
				unset( $settings['providers'][ $id ] );
			}
			delete_site_transient( self::MODELS_TRANSIENT . $id );
		}

		update_site_option( self::OPTION, $settings );
		set_site_transient( self::RESULT_TRANSIENT . get_current_user_id(), $failed, MINUTE_IN_SECONDS );

		return $failed ? 'mt_failed' : 'mt_saved';
	}

	/**
	 * Notices of the section.
	 *
	 * @param array $messages Slug => message.
	 * @return array
	 */
	public static function notices( $messages ) {
		$messages['mt_saved'] = __( 'Machine translation settings saved.', 'apg-multisite-suite' );
		$failed               = get_site_transient( self::RESULT_TRANSIENT . get_current_user_id() );
		$lines                = array();
		foreach ( is_array( $failed ) ? $failed : array() as $id => $why ) {
			$provider = self::get( $id );
			$lines[]  = ( $provider ? $provider->label() : $id ) . ': ' . $why;
		}
		$messages['mt_failed'] = __( 'The settings were saved, except those of these providers, which did not work and kept what they had:', 'apg-multisite-suite' ) . ' ' . implode( ' ', $lines );

		return $messages;
	}
}

add_action( 'admin_init', array( 'APG_Multisite_MT', 'migrate_secrets' ) );
add_action( 'network_admin_notices', array( 'APG_Multisite_MT', 'unreadable_notice' ) );
