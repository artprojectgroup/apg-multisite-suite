<?php
/**
 * Outputs the admin info box with support, social, and plugin links.
 *
 * @package APG_Multisite_Suite
 */

// You should not access this file directly.
defined( 'ABSPATH' ) || exit;
?>
<div class="informacion">
	<div class="fila">
	<div class="columna">
		<p>Art Project Group:</p>
		<p><a href="https://artprojectgroup.es" title="Art Project Group" target="_blank" rel="noopener"><strong class="artprojectgroup" aria-hidden="true">APG</strong><span class="screen-reader-text">Art Project Group</span></a></p>
	</div>
	</div>
	<div class="columna">
		<p>
		<?php esc_html_e( 'Follow us:', 'apg-multisite-suite' ); ?>
		</p>
		<p><?php
		foreach ( array(
			'Facebook' => array( 'https://www.facebook.com/artprojectgroup', 'genericon-facebook-alt' ),
			'X'        => array( 'https://x.com/artprojectgroup', 'genericon-x-alt' ),
			'LinkedIn' => array( 'https://es.linkedin.com/in/artprojectgroup', 'genericon-linkedin' ),
		) as $apg_multisite_red => $apg_multisite_enlace ) {
			/* translators: %s: social network. */
			$apg_multisite_titulo = sprintf( __( 'Follow us on %s', 'apg-multisite-suite' ), $apg_multisite_red );
			printf(
				'<a href="%1$s" title="%2$s" target="_blank" rel="noopener"><span class="genericon %3$s" aria-hidden="true"></span><span class="screen-reader-text">%4$s</span></a> ',
				esc_url( $apg_multisite_enlace[0] ),
				esc_attr( $apg_multisite_titulo ),
				esc_attr( $apg_multisite_enlace[1] ),
				esc_html( $apg_multisite_titulo )
			);
		}
		?></p>
	</div>
	<div class="fila final">
	<div class="columna">
		<p>
		<?php esc_html_e( 'More plugins:', 'apg-multisite-suite' ); ?>
		</p>
		<p><?php /* translators: %s: WordPress. */ $apg_multisite_titulo = sprintf( __( 'More plugins on %s', 'apg-multisite-suite' ), 'WordPress' ); ?><a href="https://profiles.wordpress.org/artprojectgroup/" title="<?php echo esc_attr( $apg_multisite_titulo ); ?>" target="_blank" rel="noopener"><span class="genericon genericon-wordpress" aria-hidden="true"></span><span class="screen-reader-text"><?php echo esc_html( $apg_multisite_titulo ); ?></span></a></p>
	</div>
	</div>
	<div class="columna">
		<p>
		<?php esc_html_e( 'Contact us:', 'apg-multisite-suite' ); ?>
		</p>
		<p><a href="mailto:info@artprojectgroup.es" title="<?php esc_attr_e( 'Contact us by email', 'apg-multisite-suite' ); ?>"><span class="genericon genericon-mail" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'Contact us by email', 'apg-multisite-suite' ); ?></span></a></p>
	</div>
</div>
