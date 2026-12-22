<?php
/**
 * Base class of the modules.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * A module is a feature the network administrator switches on and off from the General tab.
 * Each one owns a tab of the settings page, divided in sections, and its own settings array.
 */
abstract class APG_Multisite_Module {

	/**
	 * Module slug: settings key, tab slug and relationship map key.
	 *
	 * @return string
	 */
	abstract public function get_id();

	/**
	 * Translated module name.
	 *
	 * @return string
	 */
	abstract public function get_name();

	/**
	 * Translated one-line description, shown in the General tab.
	 *
	 * @return string
	 */
	abstract public function get_description();

	/**
	 * Whether the module can work on this network. A module that is not available gets no tab,
	 * and its switch in the General tab is disabled.
	 *
	 * @return bool
	 */
	public function is_available() {
		return true;
	}

	/**
	 * Why the module is not available, when it is not.
	 *
	 * @return string
	 */
	public function get_unavailable_reason() {
		return '';
	}

	/**
	 * Whether the module links sites with each other through its own relationship matrix.
	 *
	 * @return bool
	 */
	public function uses_relationships() {
		return false;
	}

	/**
	 * Explanation shown above the relationship matrix.
	 *
	 * @return string
	 */
	public function get_relationships_help() {
		return '';
	}

	/**
	 * Default values of the module settings.
	 *
	 * @return array
	 */
	public function get_defaults() {
		return array();
	}

	/**
	 * Module settings merged with their defaults.
	 *
	 * @return array
	 */
	public function get_options() {
		return APG_Multisite::get_module_options( $this->get_id(), $this->get_defaults() );
	}

	/**
	 * Sections of the module tab, slug => label. The first one is the default.
	 *
	 * @return array
	 */
	public function get_sections() {
		return array( 'settings' => __( 'Settings', 'apg-multisite-suite' ) );
	}

	/**
	 * Subsections of a section that gathers several tools: each one is shown on its own, under a
	 * third line of links. Empty when the section is one page.
	 *
	 * @param string $section Section slug.
	 * @return array Slug => label.
	 */
	public function get_subsections( $section ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Modules with subsections use it.
		return array();
	}

	/**
	 * Whether a section (or one of its subsections) belongs to the Pro version: without an
	 * active license the settings page warns at its top that it does nothing.
	 *
	 * @param string $section Section slug.
	 * @param string $sub     Subsection slug, '' when the section has none.
	 * @return bool
	 */
	public function is_premium_section( $section, $sub = '' ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Modules with Pro sections use them.
		return false;
	}

	/**
	 * Whether a section holds a form that is saved with the Save Changes button.
	 *
	 * @param string $section Section slug.
	 * @return bool
	 */
	public function section_has_form( $section ) {
		return 'settings' === $section;
	}

	/**
	 * Label of the submit button of a section form, '' when the section prints its own buttons.
	 *
	 * @param string $section Section slug.
	 * @return string
	 */
	public function get_submit_label( $section ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Modules with several forms use it.
		return __( 'Save Changes', 'apg-multisite-suite' );
	}

	/**
	 * Outputs a section of the module tab. The relationship matrix is rendered by the settings
	 * page itself.
	 *
	 * @param string $section Section slug.
	 * @return void
	 */
	public function render_section( $section ) {
	}

	/**
	 * Validates the submitted values of a section and returns the new module settings.
	 *
	 * @param string $section Section slug.
	 * @param array  $input   Submitted values, already unslashed and sanitized as text.
	 * @param array  $options Current module settings.
	 * @return array
	 */
	public function sanitize_section( $section, array $input, array $options ) {
		return $options;
	}

	/**
	 * Loads the scripts and styles of a section of the settings page.
	 *
	 * @param string $section Section slug.
	 * @return void
	 */
	public function enqueue_settings_assets( $section ) {
	}

	/**
	 * Registers the hooks that must exist even when the module is off or unlicensed, such as
	 * the AJAX handlers of its tools (they check the license themselves).
	 *
	 * @return void
	 */
	public function register() {
	}

	/**
	 * Registers the hooks of an enabled module.
	 *
	 * @param bool $licensed Whether the license is operational. Without it the module must keep
	 *                       serving what already exists, but must not create anything new.
	 * @return void
	 */
	public function boot( $licensed ) {
	}

	/**
	 * Helpers for the module settings forms.
	 */

	/**
	 * Name attribute of a module setting.
	 *
	 * @param string $key Setting key.
	 * @return string
	 */
	protected function field_name( $key ) {
		return 'apg_multisite_settings[' . $key . ']';
	}

	/**
	 * ID attribute of a module setting.
	 *
	 * @param string $key Setting key.
	 * @return string
	 */
	protected function field_id( $key ) {
		return 'apg_multisite_' . $this->get_id() . '_' . $key;
	}

	/**
	 * Outputs a yes/no checkbox row of a form table.
	 *
	 * @param string $key         Setting key.
	 * @param string $label       Field label.
	 * @param string $description Help text.
	 * @return void
	 */
	protected function render_checkbox_row( $key, $label, $description = '' ) {
		$options = $this->get_options();
		$value   = isset( $options[ $key ] ) ? $options[ $key ] : 'no';
		?>
		<tr>
			<th scope="row"><label for="<?php echo esc_attr( $this->field_id( $key ) ); ?>"><?php echo esc_html( $label ); ?></label></th>
			<td>
				<input type="checkbox" id="<?php echo esc_attr( $this->field_id( $key ) ); ?>" name="<?php echo esc_attr( $this->field_name( $key ) ); ?>" value="yes" <?php checked( $value, 'yes' ); ?><?php $this->describedby( $key, $description ); ?> />
				<?php $this->render_description( $key, $description ); ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Outputs a select row of a form table.
	 *
	 * @param string $key         Setting key.
	 * @param string $label       Field label.
	 * @param array  $choices     Value => label.
	 * @param string $description Help text.
	 * @return void
	 */
	protected function render_select_row( $key, $label, array $choices, $description = '' ) {
		$options = $this->get_options();
		$value   = isset( $options[ $key ] ) ? (string) $options[ $key ] : '';
		?>
		<tr>
			<th scope="row"><label for="<?php echo esc_attr( $this->field_id( $key ) ); ?>"><?php echo esc_html( $label ); ?></label></th>
			<td>
				<select id="<?php echo esc_attr( $this->field_id( $key ) ); ?>" name="<?php echo esc_attr( $this->field_name( $key ) ); ?>" class="apg-multisite-select"<?php $this->describedby( $key, $description ); ?>>
					<?php foreach ( $choices as $choice => $choice_label ) : ?>
						<option value="<?php echo esc_attr( $choice ); ?>" <?php selected( $value, (string) $choice ); ?>><?php echo esc_html( $choice_label ); ?></option>
					<?php endforeach; ?>
				</select>
				<?php $this->render_description( $key, $description ); ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Outputs a searchable multiple selector (SelectWoo) that stores a list of values, like
	 * render_checklist_row() but for lists that can grow long.
	 *
	 * @param string $key         Setting key.
	 * @param string $label       Field label.
	 * @param array  $choices     Value => label, or group label => ( value => label ) to show the
	 *                            choices in groups.
	 * @param string $description Help text.
	 * @param string $placeholder Text shown while nothing is selected.
	 * @param array  $attributes  More attributes of the select (data-ajax-action, data-tags…).
	 * @return void
	 */
	protected function render_multiselect_row( $key, $label, array $choices, $description = '', $placeholder = '', array $attributes = array() ) {
		$options  = $this->get_options();
		$selected = isset( $options[ $key ] ) ? array_map( 'strval', (array) $options[ $key ] ) : array();
		$field_id = $this->field_id( $key );
		// Stored values that are not offered right now (a role or a post type of a deactivated plugin)
		// are shown, selected, as "(not available now)": hidden, they could not be removed, and in a
		// list that grants access (who enters the test environment) that would be a grant nobody sees.
		$offered = array();
		foreach ( $choices as $choice => $choice_label ) {
			$offered = array_merge( $offered, is_array( $choice_label ) ? array_map( 'strval', array_keys( $choice_label ) ) : array( (string) $choice ) );
		}
		foreach ( array_diff( $selected, $offered, array( '' ) ) as $stale ) {
			/* translators: %s: stored value, such as a role of a deactivated plugin. */
			$choices[ $stale ] = sprintf( __( '%s (not available now)', 'apg-multisite-suite' ), $stale );
		}
		?>
		<tr>
			<th scope="row"><label for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $label ); ?></label></th>
			<td>
				<?php // The empty value keeps the field in the request when nothing is selected. ?>
				<input type="hidden" name="<?php echo esc_attr( $this->field_name( $key ) . '[]' ); ?>" value="" />
				<select multiple="multiple" id="<?php echo esc_attr( $field_id ); ?>" class="apg-multisite-select" name="<?php echo esc_attr( $this->field_name( $key ) . '[]' ); ?>" data-placeholder="<?php echo esc_attr( $placeholder ); ?>"
					<?php
					$this->describedby( $key, $description );
					foreach ( $attributes as $attribute => $value ) {
						echo ' ' . esc_attr( $attribute ) . '="' . esc_attr( $value ) . '"';
					}
					?>
				>
					<?php foreach ( $choices as $choice => $choice_label ) : ?>
						<?php if ( is_array( $choice_label ) ) : ?>
							<optgroup label="<?php echo esc_attr( $choice ); ?>">
								<?php foreach ( $choice_label as $value => $value_label ) : ?>
									<option value="<?php echo esc_attr( $value ); ?>" <?php selected( in_array( (string) $value, $selected, true ) ); ?>><?php echo esc_html( $value_label ); ?></option>
								<?php endforeach; ?>
							</optgroup>
						<?php else : ?>
							<option value="<?php echo esc_attr( $choice ); ?>" <?php selected( in_array( (string) $choice, $selected, true ) ); ?>><?php echo esc_html( $choice_label ); ?></option>
						<?php endif; ?>
					<?php endforeach; ?>
				</select>
				<?php $this->render_description( $key, $description ); ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Prints the aria-describedby attribute of a field that has an explanation.
	 *
	 * @param string $key         Setting key.
	 * @param string $description Help text.
	 * @return void
	 */
	protected function describedby( $key, $description ) {
		if ( '' !== $description ) {
			echo ' aria-describedby="' . esc_attr( $this->field_id( $key ) . '-description' ) . '"';
		}
	}

	/**
	 * Outputs the explanation of a field, with the ID its aria-describedby points at.
	 *
	 * @param string $key         Setting key.
	 * @param string $description Help text.
	 * @return void
	 */
	protected function render_description( $key, $description ) {
		if ( '' !== $description ) {
			echo '<p class="description" id="' . esc_attr( $this->field_id( $key ) . '-description' ) . '">' . esc_html( $description ) . '</p>';
		}
	}

	/**
	 * Outputs a settings row to choose several values. It used to be one checkbox per choice;
	 * every list is now a searchable multiple selector, the same control everywhere.
	 *
	 * @param string $key         Option key.
	 * @param string $label       Row label.
	 * @param array  $choices     Value => label.
	 * @param string $description Help text.
	 */
	protected function render_checklist_row( $key, $label, array $choices, $description = '' ) {
		$this->render_multiselect_row( $key, $label, $choices, $description, __( 'Choose…', 'apg-multisite-suite' ) );
	}

	/**
	 * Reads a yes/no value from the submitted input.
	 *
	 * @param array  $input Submitted values.
	 * @param string $key   Setting key.
	 * @return string
	 */
	protected function input_yes_no( array $input, $key ) {
		return ( isset( $input[ $key ] ) && 'yes' === $input[ $key ] ) ? 'yes' : 'no';
	}

	/**
	 * Reads a value from the submitted input, accepted only if it is one of the choices.
	 *
	 * @param array  $input   Submitted values.
	 * @param string $key     Setting key.
	 * @param array  $choices Allowed values.
	 * @param string $fallback Value when the submitted one is not allowed.
	 * @return string
	 */
	protected function input_choice( array $input, $key, array $choices, $fallback ) {
		$value = isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? (string) $input[ $key ] : '';
		return in_array( $value, array_map( 'strval', $choices ), true ) ? $value : $fallback;
	}

	/**
	 * Reads a list of values from the submitted input, keeping only the allowed ones.
	 *
	 * @param array  $input   Submitted values.
	 * @param string $key     Setting key.
	 * @param array  $choices Allowed values.
	 * @return array
	 */
	protected function input_list( array $input, $key, array $choices ) {
		$values = isset( $input[ $key ] ) && is_array( $input[ $key ] ) ? array_map( 'strval', $input[ $key ] ) : array();
		return array_values( array_intersect( $values, array_map( 'strval', $choices ) ) );
	}

	/**
	 * Like input_list(), but keeps the stored values that are not offered right now.
	 *
	 * The choices of these lists come from what exists at the moment: post types and roles of
	 * active plugins, menu locations of the themes, stores with WooCommerce. A value that is not
	 * offered had no option, so it never arrived in the request: saving the form while a plugin is
	 * deactivated or a theme is switched erased it without anybody removing it. Now
	 * render_multiselect_row() shows those values as "(not available now)", so the request says
	 * what to keep: a stored value is accepted when it comes back and removed when it does not,
	 * like any other. A list that is not in the request at all was not on the screen, and is
	 * left as it was. Whoever reads the list still checks it against what exists.
	 *
	 * @param array  $input   Submitted values.
	 * @param string $key     Setting key.
	 * @param array  $choices Allowed values.
	 * @param array  $options Current module settings.
	 * @return array
	 */
	protected function input_list_keeping( array $input, $key, array $choices, array $options ) {
		$choices = array_map( 'strval', $choices );
		$stored  = isset( $options[ $key ] ) && is_array( $options[ $key ] ) ? array_map( 'strval', $options[ $key ] ) : array();

		if ( ! isset( $input[ $key ] ) ) {
			return $stored;
		}

		return array_values( array_unique( $this->input_list( $input, $key, array_merge( $choices, $stored ) ) ) );
	}

	/**
	 * Choices of a selector plus the stored value when it is not offered right now.
	 *
	 * A selector always sends something: without its stored option the browser would send the
	 * first one, and saving would replace a role of a deactivated plugin without anybody choosing
	 * another. Shown as "(not available now)", it travels back unchanged. Goes with
	 * input_choice_keeping().
	 *
	 * @param array  $choices Value => label.
	 * @param string $stored  Stored value.
	 * @return array
	 */
	protected static function choices_keeping( array $choices, $stored ) {
		$stored = (string) $stored;
		if ( '' !== $stored && ! array_key_exists( $stored, $choices ) ) {
			/* translators: %s: stored value, such as a role of a deactivated plugin. */
			$choices[ $stored ] = sprintf( __( '%s (not available now)', 'apg-multisite-suite' ), $stored );
		}
		return $choices;
	}

	/**
	 * Like input_choice(), but also accepts the stored value, which choices_keeping() keeps on
	 * the selector while it is not offered.
	 *
	 * @param array  $input    Submitted values.
	 * @param string $key      Setting key.
	 * @param array  $choices  Allowed values.
	 * @param string $fallback Value when the submitted one is not allowed.
	 * @param string $stored   Stored value.
	 * @return string
	 */
	protected function input_choice_keeping( array $input, $key, array $choices, $fallback, $stored ) {
		$stored = (string) $stored;
		return $this->input_choice( $input, $key, '' !== $stored ? array_merge( $choices, array( $stored ) ) : $choices, $fallback );
	}
}
