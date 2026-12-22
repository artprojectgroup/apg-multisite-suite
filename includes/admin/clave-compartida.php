<?php
/**
 * Clave de cifrado compartida por los plugins de Art Project Group, guardada fuera de la
 * base de datos.
 *
 * EL PROBLEMA: hasta ahora la clave con la que se cifran los secretos guardados —la
 * contraseña del ERP, el token de actualización— se derivaba de las sales de
 * `wp-config.php`. Rotar esas sales es una operación legítima y frecuente —un barrido de
 * seguridad, un susto, un plugin de seguridad, un cambio por precaución— y dejaba
 * ilegible todo lo cifrado. El 19/12/2026 costó dos días de pedidos sin enviar en cuatro
 * tiendas: el secreto no se corrompe, se tira la cerradura con el secreto dentro.
 *
 * LA SOLUCIÓN: una clave propia, aleatoria, que vive en un fichero de `wp-content` y que
 * NO forma parte de las claves de seguridad de WordPress, así que rotarlas no la toca. Se
 * conserva lo único que este cifrado consigue —que la clave no viaje dentro de un volcado
 * SQL, de modo que un `.sql` olvidado en una carpeta pública sea un bloque inútil— y se
 * deja de perder el secreto en cada rotación. Contra quien ya tiene los ficheros no sirve
 * de nada, igual que antes: tendría el fichero de claves como tendría las sales.
 *
 * EL FICHERO ES COMÚN A TODOS LOS PLUGINS DE APG, a propósito. En un sitio puede haber
 * varios a la vez —artprojectgroup.es tiene tres— y un fichero por plugin multiplicaría
 * los puntos de fallo, las migraciones y las exclusiones de copia. Por eso la ruta, el
 * nombre y el formato son fijos y están documentados: cualquier plugin de la casa lee y
 * escribe el mismo fichero, cada uno con su copia de este código y su prefijo.
 *
 * FORMATO DEL FICHERO (versión 1), en `wp-content/apg-claves/claves.php`:
 *
 *     return array(
 *         'version' => 1,
 *         'actual'  => '<id de 8 hex>',
 *         'claves'  => array( '<id de 8 hex>' => '<base64 de 32 bytes>' ),
 *     );
 *
 * El identificador de cada clave son los 8 primeros caracteres hexadecimales del SHA-256
 * de la propia clave, así que dos claves distintas no pueden compartir id y el sobre
 * siempre sabe con cuál se cifró. `actual` dice con cuál se cifra lo nuevo; las demás se
 * conservan para poder seguir leyendo lo viejo si algún día hay que rotarla.
 *
 * LA REGLA QUE NO SE PUEDE ROMPER: no se cifra JAMÁS con una clave que no se haya
 * conseguido guardar en el fichero. Un secreto cifrado con una clave que sólo existió en
 * memoria es un secreto perdido.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Versión del formato del fichero de claves.
 */
if ( ! defined( 'APG_MULTISITE_CLAVES_VERSION' ) ) {
	define( 'APG_MULTISITE_CLAVES_VERSION', 1 );
}

/**
 * Carpeta del fichero de claves, relativa a `wp-content`. Común a todos los plugins de APG.
 */
if ( ! defined( 'APG_MULTISITE_CLAVES_CARPETA' ) ) {
	define( 'APG_MULTISITE_CLAVES_CARPETA', 'apg-claves' );
}

/**
 * Ruta del fichero de claves.
 *
 * En multisitio es uno para toda la red, que es lo que corresponde: `wp-content` es común
 * y los plugins de red cifran secretos de la red.
 *
 * @return string
 */
function apg_multisite_claves_ruta() {
	return WP_CONTENT_DIR . '/' . APG_MULTISITE_CLAVES_CARPETA . '/claves.php';
}

/**
 * Identificador de una clave: los 8 primeros hexadecimales de su SHA-256.
 *
 * @param string $clave Clave en crudo.
 * @return string
 */
function apg_multisite_claves_id( $clave ) {
	return substr( hash( 'sha256', (string) $clave ), 0, 8 );
}

/**
 * Lee el fichero de claves.
 *
 * Un fichero a medio escribir, vacío o con otro formato se trata como inexistente y nunca
 * como una clave válida: es la diferencia entre no poder cifrar todavía y cifrar con algo
 * que no se va a poder leer luego.
 *
 * @param bool $releer Fuerza releer del disco en lugar de usar lo ya leído.
 * @return array Claves válidas, o array() si no hay fichero utilizable.
 */
function apg_multisite_claves_lee( $releer = false ) {
	static $cache = null;

	if ( null !== $cache && ! $releer ) {
		return $cache;
	}

	$ruta = apg_multisite_claves_ruta();

	if ( $releer ) {
		clearstatcache( true, $ruta );
	}

	if ( ! is_readable( $ruta ) ) {
		$cache = array();

		return $cache;
	}

	$datos = include $ruta;

	if ( ! is_array( $datos ) || empty( $datos['claves'] ) || ! is_array( $datos['claves'] ) ) {
		$cache = array();

		return $cache;
	}

	// Las claves viajan en base64 dentro del fichero; aquí se devuelven en crudo, que es
	// como las quiere openssl. Una entrada que no decodifique a 32 bytes se descarta en
	// lugar de romper el cifrado entero.
	$claves = array();
	foreach ( $datos['claves'] as $id => $base64 ) {
		// Una entrada que no es texto (el formato de una versión más nueva) no es una clave
		// de este formato: se salta sin pasarla a texto, que sólo daría un aviso de PHP.
		if ( ! is_string( $base64 ) ) {
			continue;
		}

		$cruda = base64_decode( $base64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Clave binaria, no ofuscación de código.

		if ( false === $cruda || 32 !== strlen( $cruda ) ) {
			continue;
		}

		$claves[ (string) $id ] = $cruda;
	}

	if ( empty( $claves ) ) {
		$cache = array();

		return $cache;
	}

	$actual = isset( $datos['actual'] ) ? (string) $datos['actual'] : '';
	if ( '' === $actual || ! isset( $claves[ $actual ] ) ) {
		// Sin `actual` utilizable se usa la primera: se puede seguir leyendo y escribiendo
		// en lugar de dejar el sitio sin cifrado por un fichero a medio editar.
		$ids    = array_keys( $claves );
		$actual = (string) $ids[0];
	}

	$cache = array(
		'actual' => $actual,
		'claves' => $claves,
	);

	return $cache;
}

/**
 * Contenido del fichero de claves.
 *
 * @param array $claves Pares id => clave en crudo.
 * @param string $actual Id de la clave con la que se cifra.
 * @return string
 */
function apg_multisite_claves_contenido( $claves, $actual ) {
	$lineas = array(
		'<?php',
		'/**',
		' * Claves de cifrado de los plugins de Art Project Group.',
		' *',
		' * NO BORRAR Y NO TOCAR. Sin este fichero no se pueden leer los secretos que los',
		' * plugins de Art Project Group guardan cifrados en la base de datos de este sitio:',
		' * contraseñas de ERP, tokens y claves de API. Guárdalo en las copias de seguridad',
		' * junto con la base de datos, y no lo publiques.',
		' *',
		' * Lo crean y lo comparten todos los plugins de la casa. Desinstalar uno de ellos no',
		' * lo borra, porque los demás lo siguen necesitando.',
		' */',
		'',
		"defined( 'ABSPATH' ) || exit;",
		'',
		'return array(',
		"\t'version' => " . (int) APG_MULTISITE_CLAVES_VERSION . ',',
		"\t'actual'  => '" . $actual . "',",
		"\t'claves'  => array(",
	);

	foreach ( $claves as $id => $cruda ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Clave binaria, no ofuscación de código.
		$lineas[] = "\t\t'" . $id . "' => '" . base64_encode( $cruda ) . "',";
	}

	$lineas[] = "\t),";
	$lineas[] = ');';
	$lineas[] = '';

	return implode( "\n", $lineas );
}

/**
 * Protege la carpeta de las claves de las miradas por web.
 *
 * El fichero ya es un `.php` que sale por `exit` sin imprimir nada, así que pedirlo por
 * HTTP no devuelve la clave. Esto es el cinturón además de los tirantes, por si algún día
 * el servidor sirve `.php` como texto.
 *
 * @param string $carpeta Carpeta de las claves.
 * @return void
 */
function apg_multisite_claves_protege( $carpeta ) {
	$indice = $carpeta . '/index.php';
	if ( ! file_exists( $indice ) ) {
		file_put_contents( $indice, "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Fichero propio fuera de uploads, sin WP_Filesystem disponible en este punto.
	}

	$htaccess = $carpeta . '/.htaccess';
	if ( ! file_exists( $htaccess ) ) {
		file_put_contents( $htaccess, "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Fichero propio fuera de uploads, sin WP_Filesystem disponible en este punto.
	}
}

/**
 * Crea el fichero de claves si todavía no existe, y devuelve lo que haya quedado.
 *
 * Varios plugins de APG pueden llegar aquí a la vez en la misma petición o en peticiones
 * simultáneas, y dos claves distintas escritas a la vez dejarían ilegible lo que cifró la
 * perdedora. Por eso: cerrojo con `flock`, segunda comprobación con el cerrojo ya en la
 * mano —porque lo normal es que quien esperaba se encuentre el fichero ya hecho— y
 * escritura por fichero temporal más `rename()`, que es atómico dentro del mismo sistema
 * de ficheros y no deja ver nunca un fichero a medias.
 *
 * @return array Lo mismo que apg_multisite_claves_lee().
 */
function apg_multisite_claves_crea() {
	$existentes = apg_multisite_claves_lee();
	if ( ! empty( $existentes ) ) {
		return $existentes;
	}

	// Un fichero que existe y no se puede leer (otros permisos, otro formato de un plugin más
	// nuevo, un fallo momentáneo) NUNCA se sustituye: guarda las claves de todos los plugins de
	// APG, y una clave nueva encima dejaría ilegibles sus secretos. Sin clave se avisa y no se
	// cifra; quien la arregla es una persona.
	if ( file_exists( apg_multisite_claves_ruta() ) ) {
		return array();
	}

	if ( ! function_exists( 'random_bytes' ) ) {
		return array();
	}

	$carpeta = dirname( apg_multisite_claves_ruta() );

	if ( ! is_dir( $carpeta ) && ! wp_mkdir_p( $carpeta ) ) {
		return array();
	}

	apg_multisite_claves_protege( $carpeta );

	$cerrojo = @fopen( $carpeta . '/.candado', 'cb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Cerrojo propio; si no se puede abrir se sigue sin él.

	if ( false !== $cerrojo ) {
		flock( $cerrojo, LOCK_EX );

		// Con el cerrojo ya cogido: lo más probable es que otro plugin lo haya creado
		// mientras esperábamos.
		$existentes = apg_multisite_claves_lee( true );
		if ( ! empty( $existentes ) || file_exists( apg_multisite_claves_ruta() ) ) {
			flock( $cerrojo, LOCK_UN );
			fclose( $cerrojo ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Cerrojo propio.

			return $existentes;
		}
	}

	$clave = random_bytes( 32 );
	$id    = apg_multisite_claves_id( $clave );

	$temporal = $carpeta . '/claves-' . bin2hex( random_bytes( 6 ) ) . '.tmp';
	$escrito  = file_put_contents( $temporal, apg_multisite_claves_contenido( array( $id => $clave ), $id ), LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Fichero propio fuera de uploads, sin WP_Filesystem disponible en este punto.

	$listo = false;
	if ( false !== $escrito ) {
		@chmod( $temporal, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Si el hosting no deja cambiar permisos, el fichero sigue valiendo.
		$listo = @rename( $temporal, apg_multisite_claves_ruta() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- Atómico: WP_Filesystem no garantiza un reemplazo atómico; se comprueba el resultado justo debajo.
	}

	if ( ! $listo && file_exists( $temporal ) ) {
		wp_delete_file( $temporal );
	}

	if ( false !== $cerrojo ) {
		flock( $cerrojo, LOCK_UN );
		fclose( $cerrojo ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Cerrojo propio.
	}

	// Si no se ha podido guardar, se devuelve vacío y NO la clave recién generada: cifrar
	// con una clave que sólo existe en memoria es perder el secreto en la próxima petición.
	return $listo ? apg_multisite_claves_lee( true ) : array();
}

/**
 * Clave con la que cifrar lo nuevo, y su identificador.
 *
 * @param bool $crear Si se puede crear el fichero cuando todavía no existe.
 * @return array array( 'id' => string, 'clave' => string ) o array() si no hay clave local.
 */
function apg_multisite_clave_local( $crear = true ) {
	$claves = apg_multisite_claves_lee();

	if ( empty( $claves ) && $crear ) {
		$claves = apg_multisite_claves_crea();
	}

	if ( empty( $claves ) ) {
		return array();
	}

	return array(
		'id'    => $claves['actual'],
		'clave' => $claves['claves'][ $claves['actual'] ],
	);
}

/**
 * Clave local con un identificador concreto, para leer un sobre ya guardado.
 *
 * @param string $id Identificador que viene en el sobre.
 * @return string Clave en crudo, o '' si este sitio no la tiene.
 */
function apg_multisite_clave_local_por_id( $id ) {
	$claves = apg_multisite_claves_lee();

	if ( empty( $claves ) || ! isset( $claves['claves'][ (string) $id ] ) ) {
		// Puede que otro plugin haya creado el fichero después de que lo leyéramos en esta
		// misma petición.
		$claves = apg_multisite_claves_lee( true );
	}

	return isset( $claves['claves'][ (string) $id ] ) ? $claves['claves'][ (string) $id ] : '';
}

/**
 * Si el fichero de claves existe pero no da ninguna clave utilizable (permisos, formato de un
 * plugin más nuevo). En ese caso no se sustituye nunca, y quien lo arregla es una persona: hay
 * que avisarla.
 *
 * @return bool
 */
function apg_multisite_claves_fichero_ilegible() {
	return file_exists( apg_multisite_claves_ruta() ) && empty( apg_multisite_claves_lee() );
}
