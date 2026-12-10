<?php
/**
 * Content module: language switcher widget.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Classic widget with the language switcher, for themes and sidebars without blocks.
 */
class APG_Multisite_Switcher_Widget extends WP_Widget {

	/**
	 * Sets the widget up.
	 */
	public function __construct() {
		parent::__construct(
			'apg_multisite_switcher',
			__( 'Language switcher', 'apg-multisite-suite' ),
			array(
				'classname'             => 'apg-multisite-switcher-widget',
				'description'           => __( 'Links the current page with its translations on the other sites of the network.', 'apg-multisite-suite' ),
				'show_instance_in_rest' => true,
			)
		);
	}

	/**
	 * Default values of the widget settings.
	 *
	 * @return array
	 */
	private function defaults() {
		return array(
			'title' => '',
			'style' => 'dropdown',
			'flags' => 'yes',
			'names' => 'native',
		);
	}

	/**
	 * Outputs the widget.
	 *
	 * @param array $args     Sidebar arguments.
	 * @param array $instance Widget settings.
	 */
	public function widget( $args, $instance ) {
		$instance = wp_parse_args( (array) $instance, $this->defaults() );
		$html     = APG_Multisite_Switcher::instance()->render(
			array(
				'style' => $instance['style'],
				'flags' => 'yes' === $instance['flags'],
				'names' => $instance['names'],
			)
		);

		if ( '' === $html ) {
			return;
		}

		echo wp_kses_post( $args['before_widget'] );
		if ( '' !== $instance['title'] ) {
			echo wp_kses_post( $args['before_title'] ) . esc_html( apply_filters( 'widget_title', $instance['title'], $instance, $this->id_base ) ) . wp_kses_post( $args['after_title'] );
		}
		echo wp_kses( $html, APG_Multisite_Switcher::allowed_html() );
		echo wp_kses_post( $args['after_widget'] );
	}

	/**
	 * Outputs the settings form.
	 *
	 * @param array $instance Widget settings.
	 * @return string
	 */
	public function form( $instance ) {
		$instance = wp_parse_args( (array) $instance, $this->defaults() );
		$selects  = array(
			'style' => array(
				__( 'Style', 'apg-multisite-suite' ),
				APG_Multisite_Switcher::style_choices(),
			),
			'names' => array(
				__( 'Language names', 'apg-multisite-suite' ),
				APG_Multisite_Switcher::name_choices(),
			),
		);
		?>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>"><?php esc_html_e( 'Title:', 'apg-multisite-suite' ); ?></label>
			<input class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'title' ) ); ?>" type="text" value="<?php echo esc_attr( $instance['title'] ); ?>" />
		</p>
		<?php foreach ( $selects as $key => $select ) : ?>
			<p>
				<label for="<?php echo esc_attr( $this->get_field_id( $key ) ); ?>"><?php echo esc_html( $select[0] ); ?></label>
				<select class="widefat" id="<?php echo esc_attr( $this->get_field_id( $key ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( $key ) ); ?>">
					<?php foreach ( $select[1] as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $instance[ $key ], $value ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</p>
		<?php endforeach; ?>
		<p>
			<input type="checkbox" id="<?php echo esc_attr( $this->get_field_id( 'flags' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'flags' ) ); ?>" value="yes" <?php checked( $instance['flags'], 'yes' ); ?> />
			<label for="<?php echo esc_attr( $this->get_field_id( 'flags' ) ); ?>"><?php esc_html_e( 'Show the flags', 'apg-multisite-suite' ); ?></label>
		</p>
		<?php
		return '';
	}

	/**
	 * Validates the settings.
	 *
	 * @param array $new_instance Submitted settings.
	 * @param array $old_instance Previous settings.
	 * @return array
	 */
	public function update( $new_instance, $old_instance ) {
		// Any of the names of the selector, the translated one too, or none.
		$names  = isset( $new_instance['names'] ) ? (string) $new_instance['names'] : '';
		$parsed = APG_Multisite_Switcher::parse_names( $names );
		$names  = 'none' === $names ? 'none' : ( $parsed ? implode( ',', $parsed ) : 'native' );

		return array(
			'title' => isset( $new_instance['title'] ) ? sanitize_text_field( $new_instance['title'] ) : '',
			'style' => isset( $new_instance['style'] ) && isset( APG_Multisite_Switcher::style_choices()[ $new_instance['style'] ] ) ? $new_instance['style'] : 'dropdown',
			'flags' => isset( $new_instance['flags'] ) && 'yes' === $new_instance['flags'] ? 'yes' : 'no',
			'names' => $names,
		);
	}
}
