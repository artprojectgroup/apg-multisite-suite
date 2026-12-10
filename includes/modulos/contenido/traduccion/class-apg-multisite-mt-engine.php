<?php
/**
 * Machine translation: translating the fields of an object.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Translates a set of fields from the language of one site into the language of another: each
 * field is protected and split into units; the units already in the memory are taken from it; the
 * rest are sent to the provider of the target language in as few requests as it accepts, checked
 * and kept in the memory; then every field is put back together.
 *
 * Nothing is half done: if a request fails, the call fails, and what was translated before the
 * failure is kept in the memory, so retrying it does not pay twice.
 */
final class APG_Multisite_MT_Engine {

	/**
	 * Translates some fields.
	 *
	 * @param array $fields      Key => text.
	 * @param array $formats     Key => html|text (plain text, as a title). Default html.
	 * @param int   $source_site Site of the source language.
	 * @param int   $target_site Site of the target language.
	 * @return array|WP_Error Key => translation; data of an error: wait (seconds) when it is
	 *                        worth retrying later.
	 */
	public static function translate( array $fields, array $formats, $source_site, $target_site ) {
		$provider = APG_Multisite_MT::for_site( (int) $target_site );
		if ( ! $provider ) {
			return new WP_Error( 'apg_multisite_mt_none', __( 'No provider is set up to translate into this language.', 'apg-multisite-suite' ) );
		}

		$source  = APG_Multisite_Languages::get( (int) $source_site )['locale'];
		$target  = APG_Multisite_Languages::get( (int) $target_site )['locale'];
		$context = APG_Multisite_MT::context( (int) $source_site, (int) $target_site );
		$caps    = $provider->capabilities();
		// A provider without a glossary of its own gets the terms protected and replaced.
		$own_glossary = ! empty( $caps['glossary'] );
		$protect      = $own_glossary ? array() : $context['glossary'];
		if ( ! $own_glossary ) {
			$context['glossary'] = array();
		}
		$fingerprint = md5( wp_json_encode( array( $context['glossary'], $protect, $context['formality'], ! empty( $caps['llm'] ) ? $context['site'] : '' ) ) );

		$plan    = array();
		$pending = array();
		foreach ( $fields as $key => $text ) {
			$text = (string) $text;
			if ( '' === trim( $text ) ) {
				$plan[ $key ] = null;
				continue;
			}
			$html      = isset( $formats[ $key ] ) && 'text' === $formats[ $key ] ? esc_html( $text ) : $text;
			$protected = APG_Multisite_MT_Text::protect( $html, $protect );
			$held      = APG_Multisite_MT_Text::hold_attributes( $protected['text'] );
			$attrs     = array();
			foreach ( $held['values'] as $marker => $value ) {
				$hash             = APG_Multisite_MT_Memory::hash( $value, $source, $target, $fingerprint );
				$pending[ $hash ] = $value;
				$attrs[ $marker ] = $hash;
			}
			$units = array();
			foreach ( APG_Multisite_MT_Text::split( $held['text'] ) as $unit ) {
				// The spaces around a unit stay where they are, outside the translation.
				preg_match( '/^(\s*)(.*?)(\s*)$/s', $unit, $parts );
				$item = array(
					'before' => $parts[1],
					'text'   => $parts[2],
					'after'  => $parts[3],
					'hash'   => '',
				);
				if ( APG_Multisite_MT_Text::has_words( $parts[2] ) ) {
					$item['hash']             = APG_Multisite_MT_Memory::hash( $parts[2], $source, $target, $fingerprint );
					$pending[ $item['hash'] ] = $parts[2];
				}
				$units[] = $item;
			}
			$plan[ $key ] = array(
				'units' => $units,
				'attrs' => $attrs,
				'map'   => $protected['map'],
			);
		}

		$known = APG_Multisite_MT_Memory::get_many( array_keys( $pending ) );
		$send  = array_diff_key( $pending, $known );

		if ( $send ) {
			// What providers bill: the text, not the tags around it.
			$chars = array_sum( array_map( array( 'APG_Multisite_MT_Text', 'billable' ), $send ) );
			$left  = APG_Multisite_MT::left_this_month();
			if ( $left >= 0 && $chars > $left ) {
				return new WP_Error( 'apg_multisite_mt_cap', __( 'The monthly limit of characters has been reached: the translation waits for the next month, or a higher limit.', 'apg-multisite-suite' ), array( 'wait' => self::seconds_to_next_month() ) );
			}

			$done  = $provider->translate( $send, $source, $target, $context );
			$error = is_wp_error( $done ) ? $done : null;
			if ( $error ) {
				// What the requests before the failure translated was paid: it is kept.
				$data = $error->get_error_data();
				$done = is_array( $data ) && isset( $data['partial'] ) && is_array( $data['partial'] ) ? array_intersect_key( $data['partial'], $send ) : array();
				if ( is_array( $data ) && isset( $data['partial'] ) ) {
					unset( $data['partial'] );
					$error = new WP_Error( $error->get_error_code(), $error->get_error_message(), $data );
				}
			}
			if ( $done ) {
				APG_Multisite_MT::add_usage( $provider->id(), $error ? array_sum( array_map( array( 'APG_Multisite_MT_Text', 'billable' ), array_intersect_key( $send, $done ) ) ) : $chars );
			}

			// Placeholders are checked unit by unit: a unit that lost one is not kept, the others are.
			$broken = false;
			foreach ( $done as $hash => $translation ) {
				if ( ! self::same_placeholders( $send[ $hash ], (string) $translation ) ) {
					unset( $done[ $hash ] );
					$broken = true;
				}
			}
			APG_Multisite_MT_Memory::put_many( $done, $source, $target, $provider->id() );
			if ( $error ) {
				return $error;
			}
			if ( $broken ) {
				return new WP_Error( 'apg_multisite_mt_placeholders', __( 'The translation changed a shortcode, a script or another part that must stay as it is, so it was not saved.', 'apg-multisite-suite' ), array( 'wait' => 300 ) );
			}
			$known = array_merge( $known, $done );
		}

		$out = array();
		foreach ( $plan as $key => $item ) {
			if ( null === $item ) {
				$out[ $key ] = (string) $fields[ $key ];
				continue;
			}
			$html = '';
			foreach ( $item['units'] as $unit ) {
				$html .= $unit['before'] . ( '' !== $unit['hash'] ? $known[ $unit['hash'] ] : $unit['text'] ) . $unit['after'];
			}
			$values = array();
			foreach ( $item['attrs'] as $marker => $hash ) {
				$values[ $marker ] = $known[ $hash ];
			}
			$html = APG_Multisite_MT_Text::restore_attributes( $html, $values );
			$html = APG_Multisite_MT_Text::restore( $html, $item['map'] );
			if ( is_wp_error( $html ) ) {
				return $html;
			}
			if ( isset( $formats[ $key ] ) && 'text' === $formats[ $key ] ) {
				$plain = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				// Encoded tags the original did not have do not come back as tags.
				if ( wp_strip_all_tags( $plain ) !== $plain && wp_strip_all_tags( (string) $fields[ $key ] ) === (string) $fields[ $key ] ) {
					$plain = wp_strip_all_tags( $plain );
				}
				$out[ $key ] = $plain;
			} else {
				$out[ $key ] = $html;
			}
		}

		return $out;
	}

	/**
	 * Whether a translation has exactly the placeholders of its original.
	 *
	 * @param string $original    Original unit.
	 * @param string $translation Translation.
	 * @return bool
	 */
	private static function same_placeholders( $original, $translation ) {
		$read = function ( $text ) {
			preg_match_all( '#<x-apg\s+i\s*=\s*["\']?(\d+)#i', $text, $found );
			$list = array_map( 'intval', $found[1] );
			sort( $list );
			return $list;
		};

		// The tags too: a provider, above all a language model, must not add a tag or an attribute
		// (an onerror, a script) that the author did not write.
		return $read( $original ) === $read( $translation ) && APG_Multisite_MT_Text::attribute_markers( $original ) === APG_Multisite_MT_Text::attribute_markers( $translation ) && APG_Multisite_MT_Text::tag_signature( $original ) === APG_Multisite_MT_Text::tag_signature( $translation );
	}

	/**
	 * Seconds until the first day of the next month (UTC).
	 *
	 * @return int
	 */
	private static function seconds_to_next_month() {
		return max( 60, gmmktime( 0, 0, 0, (int) gmdate( 'n' ) + 1, 1, (int) gmdate( 'Y' ) ) - time() );
	}
}
