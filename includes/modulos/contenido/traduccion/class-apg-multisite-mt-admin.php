<?php
/**
 * Machine translation: settings section of the Content tab.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Content -> Machine translation: whether it is on, which provider translates into each language,
 * the formality and the glossary of each one, the context of the site, the monthly limit and the
 * settings of every provider. Keys are written, never shown back.
 */
final class APG_Multisite_MT_Admin {

	/**
	 * Name of a field of the section.
	 *
	 * @param string ...$path Keys.
	 * @return string
	 */
	private static function name( ...$path ) {
		return 'apg_multisite_settings[mt][' . implode( '][', array_map( 'strval', $path ) ) . ']';
	}

	/**
	 * Sites that are a language: those with some linked site in the Content module.
	 *
	 * @return int[]
	 */
	public static function language_sites() {
		$sites = array();
		foreach ( APG_Multisite_Network::instance()->get_map( 'content' ) as $key => $linked ) {
			if ( $linked && preg_match( '/^site_(\d+)$/', (string) $key, $match ) && get_site( (int) $match[1] ) ) {
				$sites[] = (int) $match[1];
			}
		}
		usort(
			$sites,
			function ( $a, $b ) {
				$order_a = APG_Multisite_Languages::get( $a )['order'];
				$order_b = APG_Multisite_Languages::get( $b )['order'];
				return $order_a === $order_b ? $a - $b : $order_a - $order_b;
			}
		);

		return $sites;
	}

	/**
	 * Outputs the section.
	 */
	public static function render() {
		$settings  = APG_Multisite_MT::settings();
		$providers = array();
		foreach ( array_keys( APG_Multisite_MT::providers() ) as $id ) {
			$providers[ $id ] = APG_Multisite_MT::get( $id );
		}
		$choices = array( '' => __( 'None', 'apg-multisite-suite' ) );
		foreach ( $providers as $id => $provider ) {
			$choices[ $id ] = $provider->label() . ( $provider->is_configured() ? '' : ' ' . __( '(not set up)', 'apg-multisite-suite' ) );
		}
		$used = APG_Multisite_MT::used_this_month();
		// The providers chosen, by default or for a language: their settings open by themselves while
		// they are not set up, so their key is in sight.
		$chosen = array_filter( array_merge( array( $settings['default'] ), array_values( (array) $settings['languages'] ) ) );
		$ready  = array_filter(
			$providers,
			function ( $provider ) {
				return $provider->is_configured();
			}
		);
		?>
		<h2><?php esc_html_e( 'Machine translation', 'apg-multisite-suite' ); ?></h2>
		<?php
		$intro = __( 'Translates the content duplicated to another language with the AI connectors of WordPress. The translation is done in the background and saved as the content of each site, with the status of the duplicates.', 'apg-multisite-suite' );
		?>
		<p><?php echo esc_html( $intro ); ?></p>
		<?php
		wp_admin_notice(
			esc_html__( 'The texts to translate are sent to the provider you choose, under its own terms and privacy policy. Mention it in the privacy policy of the websites if it applies.', 'apg-multisite-suite' ),
			array(
				'type'               => 'info',
				'additional_classes' => array( 'inline' ),
			)
		);
		?>

		<h3 id="apg-multisite-mt-providers"><?php esc_html_e( 'Providers', 'apg-multisite-suite' ); ?></h3>
		<p><?php esc_html_e( 'Set up the providers you want to use. The keys are kept encrypted and never shown again; leave a key empty to keep the one saved. When the settings of a provider change, they are checked with a real translation before being kept. A field can also be set in wp-config.php with the constant shown under it.', 'apg-multisite-suite' ); ?></p>
		<?php if ( ! $ready ) : ?>
			<?php
			wp_admin_notice(
				esc_html__( 'No provider is set up yet. Open the one you want to use, enter its key and save, and then choose it in “Default provider”.', 'apg-multisite-suite' ),
				array(
					'type'               => 'warning',
					'additional_classes' => array( 'inline' ),
				)
			);
			?>
		<?php endif; ?>
		<?php foreach ( $providers as $id => $provider ) : ?>
			<?php
			$config = APG_Multisite_MT::config( $id );
			$caps   = $provider->capabilities();
			?>
			<details class="apg-multisite-mt-provider" id="<?php echo esc_attr( 'apg-multisite-mt-provider-' . $id ); ?>" data-provider="<?php echo esc_attr( $id ); ?>" data-configured="<?php echo $provider->is_configured() ? 'yes' : 'no'; ?>" <?php echo in_array( $id, $chosen, true ) && ! $provider->is_configured() ? 'open data-opened-by-choice="1"' : ''; ?>>
				<summary>
					<strong><?php echo esc_html( $provider->label() ); ?></strong>
					<span class="description">
						<?php echo $provider->is_configured() ? esc_html__( 'Set up', 'apg-multisite-suite' ) : esc_html__( 'Not set up', 'apg-multisite-suite' ); ?>
					</span>
				</summary>
				<table class="form-table apg-multisite-table" role="presentation">
					<?php foreach ( $provider->fields() as $key => $field ) : ?>
						<?php
						$field_id = 'apg-multisite-mt-' . $id . '-' . $key;
						$type     = isset( $field['type'] ) ? $field['type'] : 'text';
						$constant = APG_Multisite_MT::constant_name( $id, $key );
						$fixed    = defined( $constant );
						?>
						<tr>
							<th scope="row"><label for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $field['label'] ); ?></label></th>
							<td>
								<?php if ( $fixed ) : ?>
									<p><em><?php echo esc_html( sprintf( /* translators: %s: constant. */ __( 'Set in wp-config.php (%s).', 'apg-multisite-suite' ), $constant ) ); ?></em></p>
								<?php elseif ( 'secret' === $type ) : ?>
									<?php
									$raw        = APG_Multisite_MT::settings()['providers'][ $id ][ $key ] ?? '';
									$unreadable = 'unreadable' === APG_Multisite_MT::open( (string) $raw )['state'];
									$saved      = $unreadable || ( isset( $config[ $key ] ) && '' !== $config[ $key ] );
									?>
									<input type="password" autocomplete="new-password" class="regular-text" id="<?php echo esc_attr( $field_id ); ?>" name="<?php echo esc_attr( self::name( 'providers', $id, $key ) ); ?>" value="" placeholder="<?php echo $saved && ! $unreadable ? esc_attr__( 'Saved: leave it empty to keep it', 'apg-multisite-suite' ) : ''; ?>"<?php echo $unreadable ? ' aria-describedby="' . esc_attr( $field_id . '-unreadable' ) . '"' : ''; ?> />
									<?php if ( $saved ) : ?>
										<label><input type="checkbox" name="<?php echo esc_attr( self::name( 'providers', $id, $key . '_remove' ) ); ?>" value="1" /> <?php esc_html_e( 'Remove it', 'apg-multisite-suite' ); ?></label>
									<?php endif; ?>
									<?php if ( $unreadable ) : ?>
										<?php
										wp_admin_notice(
											esc_html__( 'There is a saved key, but it cannot be read: the security keys of wp-config.php have probably changed. Write it again; until then this provider does not translate.', 'apg-multisite-suite' ),
											array(
												'type'               => 'error',
												'id'                 => $field_id . '-unreadable',
												'additional_classes' => array( 'inline' ),
											)
										);
										?>
									<?php endif; ?>
								<?php elseif ( 'model' === $type ) : ?>
									<?php $models = APG_Multisite_MT::models( $id ); ?>
									<input type="text" class="regular-text" list="<?php echo esc_attr( $field_id . '-list' ); ?>" id="<?php echo esc_attr( $field_id ); ?>" name="<?php echo esc_attr( self::name( 'providers', $id, $key ) ); ?>" value="<?php echo esc_attr( isset( $config[ $key ] ) ? $config[ $key ] : '' ); ?>" />
									<datalist id="<?php echo esc_attr( $field_id . '-list' ); ?>">
										<?php foreach ( $models as $model => $label ) : ?>
											<option value="<?php echo esc_attr( $model ); ?>"><?php echo esc_html( $label ); ?></option>
										<?php endforeach; ?>
									</datalist>
								<?php else : ?>
									<input type="<?php echo 'url' === $type ? 'url' : 'text'; ?>" class="regular-text" id="<?php echo esc_attr( $field_id ); ?>" name="<?php echo esc_attr( self::name( 'providers', $id, $key ) ); ?>" value="<?php echo esc_attr( isset( $config[ $key ] ) ? $config[ $key ] : '' ); ?>" placeholder="<?php echo esc_attr( isset( $field['placeholder'] ) ? $field['placeholder'] : '' ); ?>" />
								<?php endif; ?>
								<?php if ( ! empty( $field['description'] ) ) : ?>
									<p class="description"><?php echo esc_html( $field['description'] ); ?></p>
								<?php endif; ?>
								<?php if ( ! $fixed ) : ?>
									<p class="description"><code><?php echo esc_html( $constant ); ?></code></p>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Can do', 'apg-multisite-suite' ); ?></th>
						<td>
							<?php
							$can = array();
							if ( ! empty( $caps['formality'] ) ) {
								$can[] = __( 'formality', 'apg-multisite-suite' );
							}
							$can[] = ! empty( $caps['glossary'] ) ? __( 'glossary', 'apg-multisite-suite' ) : __( 'glossary (the terms are protected before sending and replaced afterwards)', 'apg-multisite-suite' );
							if ( ! empty( $caps['llm'] ) ) {
								$can[] = __( 'context of the website', 'apg-multisite-suite' );
							}
							echo esc_html( implode( ', ', $can ) . '.' );
							if ( '' !== $provider->signup_url() ) {
								echo ' <a href="' . esc_url( $provider->signup_url() ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Get a key', 'apg-multisite-suite' ) . '</a>';
							}
							?>
						</td>
					</tr>
				</table>
			</details>
		<?php endforeach; ?>

		<h3><?php esc_html_e( 'Settings', 'apg-multisite-suite' ); ?></h3>
		<table class="form-table apg-multisite-table" role="presentation">
			<tr>
				<th scope="row"><label for="apg-multisite-mt-enabled"><?php esc_html_e( 'Machine translation', 'apg-multisite-suite' ); ?></label></th>
				<td>
					<input type="checkbox" id="apg-multisite-mt-enabled" name="<?php echo esc_attr( self::name( 'enabled' ) ); ?>" value="yes" <?php checked( $settings['enabled'], 'yes' ); ?> />
					<?php
					$text = __( 'Adds Duplicate and translate to the Translations box.', 'apg-multisite-suite' );
					?>
					<p class="description"><?php echo esc_html( $text ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="apg-multisite-mt-default"><?php esc_html_e( 'Default provider', 'apg-multisite-suite' ); ?></label></th>
				<td>
					<select id="apg-multisite-mt-default" class="apg-multisite-select apg-multisite-mt-choose" name="<?php echo esc_attr( self::name( 'default' ) ); ?>">
						<?php foreach ( $choices as $id => $label ) : ?>
							<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $settings['default'], $id ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'It translates into every language that has no provider of its own below. Only the providers set up above can translate.', 'apg-multisite-suite' ); ?></p>
				</td>
			</tr>
			<?php
			?>
			<tr>
				<th scope="row"><label for="apg-multisite-mt-cap"><?php esc_html_e( 'Monthly limit of characters', 'apg-multisite-suite' ); ?></label></th>
				<td>
					<input type="number" min="0" step="1000" class="regular-text" id="apg-multisite-mt-cap" name="<?php echo esc_attr( self::name( 'cap' ) ); ?>" value="<?php echo esc_attr( (string) $settings['cap'] ); ?>" />
					<p class="description">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: characters. */
								__( '0 means no limit. When it is reached, translations wait for the next month. Sent this month: %s characters.', 'apg-multisite-suite' ),
								number_format_i18n( $used )
							)
						);
						?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="apg-multisite-mt-context"><?php esc_html_e( 'About the website', 'apg-multisite-suite' ); ?></label></th>
				<td>
					<textarea id="apg-multisite-mt-context" class="large-text" rows="3" name="<?php echo esc_attr( self::name( 'context' ) ); ?>"><?php echo esc_textarea( $settings['context'] ); ?></textarea>
					<?php
					$context_help = __( 'A sentence or two about the website and its tone, sent to the language models as context: “Shop of motorbike spare parts, friendly tone”.', 'apg-multisite-suite' );
					?>
					<p class="description"><?php echo esc_html( $context_help ); ?></p>
				</td>
			</tr>
		</table>

		<h3><?php esc_html_e( 'Languages', 'apg-multisite-suite' ); ?></h3>
		<p><?php esc_html_e( 'Each language can have its own provider, formality and glossary. In the glossary, one term per line: «term = translation», or just the term to keep it untranslated (a brand, a product).', 'apg-multisite-suite' ); ?></p>
		<?php $sites = self::language_sites(); ?>
		<?php if ( ! $sites ) : ?>
			<p><em><?php esc_html_e( 'Link the sites of each language in Site relationships first.', 'apg-multisite-suite' ); ?></em></p>
		<?php else : ?>
			<table class="widefat striped apg-multisite-mt-languages">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Language', 'apg-multisite-suite' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Provider', 'apg-multisite-suite' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Formality', 'apg-multisite-suite' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Glossary', 'apg-multisite-suite' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $sites as $site_id ) : ?>
						<?php $language = APG_Multisite_Languages::get( $site_id ); ?>
						<tr>
							<td>
								<?php echo wp_kses_post( APG_Multisite_Content_Admin::instance()->flag( $site_id ) ); ?>
								<strong><?php echo esc_html( $language['name'] ); ?></strong><br />
								<span class="description"><?php echo esc_html( APG_Multisite_Network::instance()->get_site_label( $site_id ) ); ?></span>
							</td>
							<td>
								<select class="apg-multisite-select apg-multisite-mt-choose" name="<?php echo esc_attr( self::name( 'languages', $site_id ) ); ?>" aria-label="<?php esc_attr_e( 'Provider', 'apg-multisite-suite' ); ?>">
									<option value=""><?php esc_html_e( 'The default one', 'apg-multisite-suite' ); ?></option>
									<?php foreach ( $providers as $id => $provider ) : ?>
										<option value="<?php echo esc_attr( $id ); ?>" <?php selected( isset( $settings['languages'][ $site_id ] ) ? $settings['languages'][ $site_id ] : '', $id ); ?>><?php echo esc_html( $choices[ $id ] ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
							<td>
								<select class="apg-multisite-select" name="<?php echo esc_attr( self::name( 'formality', $site_id ) ); ?>" aria-label="<?php esc_attr_e( 'Formality', 'apg-multisite-suite' ); ?>">
									<?php
									$formality = isset( $settings['formality'][ $site_id ] ) ? $settings['formality'][ $site_id ] : '';
									foreach (
										array(
											''         => __( 'As the provider decides', 'apg-multisite-suite' ),
											'formal'   => __( 'Formal', 'apg-multisite-suite' ),
											'informal' => __( 'Informal', 'apg-multisite-suite' ),
										) as $value => $label
									) :
										?>
										<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $formality, $value ); ?>><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
							<td>
								<textarea class="large-text code" rows="3" name="<?php echo esc_attr( self::name( 'glossary', $site_id ) ); ?>" aria-label="<?php esc_attr_e( 'Glossary', 'apg-multisite-suite' ); ?>"><?php echo esc_textarea( isset( $settings['glossary'][ $site_id ] ) ? $settings['glossary'][ $site_id ] : '' ); ?></textarea>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>

		<?php
	}
}
