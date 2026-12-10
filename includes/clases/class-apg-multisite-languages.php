<?php
/**
 * Languages of the network sites.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores the language of every site (one site, one language, as in any multisite multilingual
 * network) and the data the switcher and the hreflang tags need: hreflang code, native name and
 * flag.
 */
final class APG_Multisite_Languages {

	/**
	 * Network option with the language settings, keyed by site ID.
	 */
	const OPTION = 'apg_multisite_languages';

	/**
	 * Native names and default flags of the WordPress locales: locale => array( name, flag ).
	 *
	 * Flags are the file names of assets/images/banderas (ISO 3166-1 country codes).
	 */
	const LOCALES = array(
		'af'             => array( 'Afrikaans', 'za' ),
		'ar'             => array( 'العربية', 'sa' ),
		'az'             => array( 'Azərbaycan dili', 'az' ),
		'bel'            => array( 'Беларуская мова', 'by' ),
		'bg_BG'          => array( 'Български', 'bg' ),
		'bn_BD'          => array( 'বাংলা', 'bd' ),
		'bs_BA'          => array( 'Bosanski', 'ba' ),
		'ca'             => array( 'Català', 'es-ct' ),
		'cs_CZ'          => array( 'Čeština', 'cz' ),
		'cy'             => array( 'Cymraeg', 'gb-wls' ),
		'da_DK'          => array( 'Dansk', 'dk' ),
		'de_AT'          => array( 'Deutsch (Österreich)', 'at' ),
		'de_CH'          => array( 'Deutsch (Schweiz)', 'ch' ),
		'de_DE'          => array( 'Deutsch', 'de' ),
		'de_DE_formal'   => array( 'Deutsch (Sie)', 'de' ),
		'el'             => array( 'Ελληνικά', 'gr' ),
		'en_AU'          => array( 'English (Australia)', 'au' ),
		'en_CA'          => array( 'English (Canada)', 'ca' ),
		'en_GB'          => array( 'English (UK)', 'gb' ),
		'en_NZ'          => array( 'English (New Zealand)', 'nz' ),
		'en_US'          => array( 'English', 'us' ),
		'en_ZA'          => array( 'English (South Africa)', 'za' ),
		'eo'             => array( 'Esperanto', 'eu' ),
		'es_AR'          => array( 'Español de Argentina', 'ar' ),
		'es_CL'          => array( 'Español de Chile', 'cl' ),
		'es_CO'          => array( 'Español de Colombia', 'co' ),
		'es_CR'          => array( 'Español de Costa Rica', 'cr' ),
		'es_EC'          => array( 'Español de Ecuador', 'ec' ),
		'es_ES'          => array( 'Español', 'es' ),
		'es_GT'          => array( 'Español de Guatemala', 'gt' ),
		'es_MX'          => array( 'Español de México', 'mx' ),
		'es_PE'          => array( 'Español de Perú', 'pe' ),
		'es_PR'          => array( 'Español de Puerto Rico', 'pr' ),
		'es_UY'          => array( 'Español de Uruguay', 'uy' ),
		'es_VE'          => array( 'Español de Venezuela', 've' ),
		'et'             => array( 'Eesti', 'ee' ),
		'eu'             => array( 'Euskara', 'es' ),
		'fa_IR'          => array( 'فارسی', 'ir' ),
		'fi'             => array( 'Suomi', 'fi' ),
		'fr_BE'          => array( 'Français de Belgique', 'be' ),
		'fr_CA'          => array( 'Français du Canada', 'ca' ),
		'fr_FR'          => array( 'Français', 'fr' ),
		'ga'             => array( 'Gaelige', 'ie' ),
		'gl_ES'          => array( 'Galego', 'es' ),
		'he_IL'          => array( 'עִבְרִית', 'il' ),
		'hi_IN'          => array( 'हिन्दी', 'in' ),
		'hr'             => array( 'Hrvatski', 'hr' ),
		'hu_HU'          => array( 'Magyar', 'hu' ),
		'hy'             => array( 'Հայերեն', 'am' ),
		'id_ID'          => array( 'Bahasa Indonesia', 'id' ),
		'is_IS'          => array( 'Íslenska', 'is' ),
		'it_IT'          => array( 'Italiano', 'it' ),
		'ja'             => array( '日本語', 'jp' ),
		'ka_GE'          => array( 'ქართული', 'ge' ),
		'kk'             => array( 'Қазақ тілі', 'kz' ),
		'ko_KR'          => array( '한국어', 'kr' ),
		'lt_LT'          => array( 'Lietuvių kalba', 'lt' ),
		'lv'             => array( 'Latviešu valoda', 'lv' ),
		'mk_MK'          => array( 'Македонски јазик', 'mk' ),
		'ms_MY'          => array( 'Bahasa Melayu', 'my' ),
		'nb_NO'          => array( 'Norsk bokmål', 'no' ),
		'nl_BE'          => array( 'Nederlands (België)', 'be' ),
		'nl_NL'          => array( 'Nederlands', 'nl' ),
		'nl_NL_formal'   => array( 'Nederlands (Formeel)', 'nl' ),
		'nn_NO'          => array( 'Norsk nynorsk', 'no' ),
		'pl_PL'          => array( 'Polski', 'pl' ),
		'pt_AO'          => array( 'Português de Angola', 'ao' ),
		'pt_BR'          => array( 'Português do Brasil', 'br' ),
		'pt_PT'          => array( 'Português', 'pt' ),
		'pt_PT_ao90'     => array( 'Português (AO90)', 'pt' ),
		'ro_RO'          => array( 'Română', 'ro' ),
		'ru_RU'          => array( 'Русский', 'ru' ),
		'sk_SK'          => array( 'Slovenčina', 'sk' ),
		'sl_SI'          => array( 'Slovenščina', 'si' ),
		'sq'             => array( 'Shqip', 'al' ),
		'sr_RS'          => array( 'Српски језик', 'rs' ),
		'sv_SE'          => array( 'Svenska', 'se' ),
		'th'             => array( 'ไทย', 'th' ),
		'tr_TR'          => array( 'Türkçe', 'tr' ),
		'uk'             => array( 'Українська', 'ua' ),
		'vi'             => array( 'Tiếng Việt', 'vn' ),
		'zh_CN'          => array( '简体中文', 'cn' ),
		'zh_HK'          => array( '香港中文', 'hk' ),
		'zh_TW'          => array( '繁體中文', 'tw' ),
		'de_CH_informal' => array( 'Deutsch (Schweiz, Du)', 'ch' ),
	);

	/**
	 * Stored language settings, loaded on first use.
	 *
	 * @var array|null
	 */
	private static $settings = null;

	/**
	 * Languages resolved in this request, keyed by site ID.
	 *
	 * @var array
	 */
	private static $resolved = array();

	/**
	 * Reloads the stored settings.
	 */
	public static function flush() {
		self::$settings = null;
		self::$resolved = array();
	}

	/**
	 * Returns the stored settings: site ID => array( locale, hreflang, name, flag, flag_url ).
	 *
	 * @return array
	 */
	private static function get_settings() {
		if ( null === self::$settings ) {
			$settings       = get_site_option( self::OPTION, array() );
			self::$settings = is_array( $settings ) ? $settings : array();
		}
		return self::$settings;
	}

	/**
	 * Returns the locale WordPress uses on a site.
	 *
	 * @param int $site_id Site ID.
	 * @return string
	 */
	public static function get_site_locale( $site_id ) {
		$locale = (string) get_blog_option( (int) $site_id, 'WPLANG', '' );
		if ( '' === $locale ) {
			$locale = (string) get_site_option( 'WPLANG', '' );
		}
		return '' !== $locale ? $locale : 'en_US';
	}

	/**
	 * Builds the hreflang code of a locale: language in lower case and region in upper case
	 * ("es-ES", "pt-BR"), or the language alone when the locale has no region ("ca", "ja").
	 *
	 * @param string $locale WordPress locale.
	 * @return string
	 */
	public static function locale_to_hreflang( $locale ) {
		$parts = explode( '_', (string) $locale );
		$code  = strtolower( $parts[0] );
		if ( isset( $parts[1] ) && preg_match( '/^[A-Za-z]{2}$/', $parts[1] ) ) {
			$code .= '-' . strtoupper( $parts[1] );
		}
		return $code;
	}

	/**
	 * Default data of a locale: native name and flag.
	 *
	 * @param string $locale WordPress locale.
	 * @return array {
	 *     @type string $name Native name.
	 *     @type string $flag Flag file name, without extension.
	 * }
	 */
	public static function locale_defaults( $locale ) {
		if ( isset( self::LOCALES[ $locale ] ) ) {
			return array(
				'name' => self::LOCALES[ $locale ][0],
				'flag' => self::LOCALES[ $locale ][1],
			);
		}

		$parts = explode( '_', (string) $locale );
		$flag  = isset( $parts[1] ) ? strtolower( $parts[1] ) : '';

		return array(
			'name' => (string) $locale,
			'flag' => self::flag_exists( $flag ) ? $flag : '',
		);
	}

	/**
	 * Name of a language written in another one, as WPML shows it in its switchers ("Inglés" for
	 * en_US on a site in Spanish). The region is added only when asked, to tell apart two sites
	 * with the same language. Without the intl extension of PHP there is no such name, and the
	 * native name is used.
	 *
	 * @param string $locale      Locale of the language.
	 * @param string $in_locale   Locale to write it in.
	 * @param bool   $with_region Whether to add the region.
	 * @param string $fallback    Name to use when it cannot be written.
	 * @return string
	 */
	public static function translated_name( $locale, $in_locale, $with_region, $fallback ) {
		if ( ! class_exists( 'Locale' ) || '' === (string) $locale || '' === (string) $in_locale ) {
			return (string) $fallback;
		}

		$name = $with_region ? Locale::getDisplayName( $locale, $in_locale ) : Locale::getDisplayLanguage( $locale, $in_locale );
		if ( ! is_string( $name ) || '' === $name || strtolower( $name ) === strtolower( (string) $locale ) ) {
			return (string) $fallback;
		}

		return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( mb_substr( $name, 0, 1 ) ) . mb_substr( $name, 1 ) : ucfirst( $name );
	}

	/**
	 * Whether a flag file is bundled.
	 *
	 * @param string $flag Flag file name, without extension.
	 * @return bool
	 */
	public static function flag_exists( $flag ) {
		return '' !== $flag && preg_match( '/^[a-z]{2}(-[a-z]{2,3})?$/', $flag ) && file_exists( APG_MULTISITE_PATH . 'assets/images/banderas/' . $flag . '.svg' );
	}

	/**
	 * Returns the bundled flags, as file name => file name.
	 *
	 * @return array
	 */
	public static function get_flags() {
		$flags = array();
		foreach ( (array) glob( APG_MULTISITE_PATH . 'assets/images/banderas/*.svg' ) as $file ) {
			$flag           = basename( (string) $file, '.svg' );
			$flags[ $flag ] = $flag;
		}
		ksort( $flags );
		return $flags;
	}

	/**
	 * Returns the language of a site, stored settings over defaults.
	 *
	 * @param int $site_id Site ID.
	 * @return array {
	 *     @type int    $site_id  Site ID.
	 *     @type string $locale   WordPress locale.
	 *     @type string $hreflang Code for hreflang and the lang attribute.
	 *     @type string $name     Name shown in the switcher.
	 *     @type string $flag     Bundled flag, without extension.
	 *     @type string $flag_url Flag URL: the custom image or the bundled flag.
	 *     @type int    $order    Position in the switcher.
	 * }
	 */
	public static function get( $site_id ) {
		$site_id = (int) $site_id;
		if ( isset( self::$resolved[ $site_id ] ) ) {
			return self::$resolved[ $site_id ];
		}

		$settings = self::get_settings();
		$stored   = isset( $settings[ $site_id ] ) && is_array( $settings[ $site_id ] ) ? $settings[ $site_id ] : array();
		$locale   = ! empty( $stored['locale'] ) ? (string) $stored['locale'] : self::get_site_locale( $site_id );
		$defaults = self::locale_defaults( $locale );

		$language = array(
			'site_id'  => $site_id,
			'locale'   => $locale,
			'hreflang' => ! empty( $stored['hreflang'] ) ? (string) $stored['hreflang'] : self::locale_to_hreflang( $locale ),
			'name'     => ! empty( $stored['name'] ) ? (string) $stored['name'] : $defaults['name'],
			'flag'     => ( isset( $stored['flag'] ) && self::flag_exists( (string) $stored['flag'] ) ) ? (string) $stored['flag'] : $defaults['flag'],
			'flag_url' => ! empty( $stored['flag_url'] ) ? (string) $stored['flag_url'] : '',
			'order'    => isset( $stored['order'] ) ? (int) $stored['order'] : 0,
		);

		if ( '' === $language['flag_url'] && '' !== $language['flag'] ) {
			$language['flag_url'] = APG_MULTISITE_URL . 'assets/images/banderas/' . $language['flag'] . '.svg';
		}

		self::$resolved[ $site_id ] = $language;

		return $language;
	}

	/**
	 * Returns what is stored for a site, without defaults: empty values mean "use the default".
	 *
	 * @param int $site_id Site ID.
	 * @return array
	 */
	public static function get_stored( $site_id ) {
		$settings = self::get_settings();
		$stored   = isset( $settings[ (int) $site_id ] ) && is_array( $settings[ (int) $site_id ] ) ? $settings[ (int) $site_id ] : array();

		return wp_parse_args(
			$stored,
			array(
				'locale'   => '',
				'hreflang' => '',
				'name'     => '',
				'flag'     => '',
				'flag_url' => '',
				'order'    => 0,
			)
		);
	}

	/**
	 * Forgets the language of a deleted site.
	 *
	 * @param int $site_id Site ID.
	 */
	public static function forget_site( $site_id ) {
		$stored = get_site_option( self::OPTION, array() );
		if ( is_array( $stored ) && isset( $stored[ (int) $site_id ] ) ) {
			unset( $stored[ (int) $site_id ] );
			update_site_option( self::OPTION, $stored );
			self::flush();
		}
	}

	/**
	 * Saves the language settings of the sites.
	 *
	 * @param array $languages Site ID => submitted values.
	 */
	public static function save( array $languages ) {
		$network = APG_Multisite_Network::instance();
		$clean   = array();

		foreach ( $languages as $site_id => $values ) {
			$site_id = (int) $site_id;
			if ( ! $network->site_exists( $site_id ) || ! is_array( $values ) ) {
				continue;
			}

			$locale   = isset( $values['locale'] ) ? (string) $values['locale'] : '';
			$hreflang = isset( $values['hreflang'] ) ? strtolower( (string) $values['hreflang'] ) : '';
			$flag     = isset( $values['flag'] ) ? (string) $values['flag'] : '';

			$clean[ $site_id ] = array(
				'locale'   => preg_match( '/^[a-z]{2,3}(_[A-Za-z0-9]{2,})*$/', $locale ) ? $locale : '',
				// A language code, optionally followed by a script and/or region. Not x-default: that
				// is no language, and the Default language setting already prints it.
				'hreflang' => preg_match( '/^[a-z]{2,3}(-[a-z0-9]{2,4}){0,2}$/', $hreflang ) ? self::normalize_hreflang( $hreflang ) : '',
				'name'     => isset( $values['name'] ) ? sanitize_text_field( (string) $values['name'] ) : '',
				'flag'     => self::flag_exists( $flag ) ? $flag : '',
				'flag_url' => isset( $values['flag_url'] ) ? esc_url_raw( (string) $values['flag_url'] ) : '',
				'order'    => isset( $values['order'] ) ? absint( $values['order'] ) : 0,
			);
		}

		update_site_option( self::OPTION, $clean );
		self::flush();
	}

	/**
	 * Normalises an hreflang code: region in upper case, script capitalised.
	 *
	 * @param string $code Code in lower case.
	 * @return string
	 */
	private static function normalize_hreflang( $code ) {
		$parts = explode( '-', $code );
		foreach ( $parts as $i => $part ) {
			if ( 0 === $i ) {
				continue;
			}
			$parts[ $i ] = 4 === strlen( $part ) ? ucfirst( $part ) : strtoupper( $part );
		}
		return implode( '-', $parts );
	}

	/**
	 * Returns the locales offered in the settings: the bundled list plus the locales installed on
	 * the network, as locale => label.
	 *
	 * @return array
	 */
	public static function get_locale_choices() {
		$choices = array();
		foreach ( self::LOCALES as $locale => $data ) {
			$choices[ $locale ] = $data[0] . ' (' . $locale . ')';
		}
		foreach ( get_available_languages() as $locale ) {
			if ( ! isset( $choices[ $locale ] ) ) {
				$choices[ $locale ] = $locale;
			}
		}
		asort( $choices );
		return $choices;
	}
}
