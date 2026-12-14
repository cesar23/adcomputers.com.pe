<?php
/**
 * Ajustes del plugin y control de acceso.
 *
 * Todos los ajustes se guardan en UNA sola opción de WordPress
 * (`solu_plh_settings`) como array. Esto reemplaza el array `$allowed_emails`
 * que antes estaba escrito directamente en el código.
 *
 * Reglas de acceso (ver user_can_view()):
 *   - Si la lista de correos NO está vacía → solo esos correos entran.
 *   - Si la lista está vacía → entran los usuarios cuyos roles estén marcados.
 *   - En ambos casos el usuario debe poder editar productos (edit_products).
 *
 * @package SoluProductLogHistory
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Solu_PLH_Settings {

	/** Nombre de la opción en wp_options. */
	const OPTION = 'solu_plh_settings';

	/** Caché en memoria para no leer la opción varias veces por petición. */
	private static $cache = null;

	/**
	 * Valores por defecto. Se mezclan con lo guardado, así que si en el futuro
	 * se agrega un ajuste nuevo no hace falta migrar nada.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'allowed_roles'  => array( 'administrator', 'shop_manager' ),
			'allowed_emails' => array(),   // Vacío = se usa allowed_roles.
			'retention_days' => 0,         // 0 = conservar para siempre.
			'ignored_fields' => array(),   // Campos que NO se registran (ej. menu_order).
			'per_page'       => 20,        // Registros por página en la lista.
			'log_system'     => 1,         // Registrar cambios sin usuario (pedidos, cron).
		);
	}

	/**
	 * Devuelve todos los ajustes (guardados + defaults).
	 *
	 * @return array
	 */
	public static function all() {
		if ( null === self::$cache ) {
			$saved       = get_option( self::OPTION, array() );
			self::$cache = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
		}
		return self::$cache;
	}

	/**
	 * Devuelve un ajuste concreto.
	 *
	 * @param string $key Clave del ajuste.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Guarda los ajustes (ya sanitizados) y limpia la caché.
	 *
	 * @param array $values Ajustes.
	 */
	public static function save( array $values ) {
		update_option( self::OPTION, $values, false ); // false = no autoload innecesario.
		self::$cache = null;
	}

	/**
	 * Limpia y valida lo que llega del formulario de ajustes.
	 *
	 * @param array $input Datos crudos de $_POST.
	 * @return array Ajustes seguros para guardar.
	 */
	public static function sanitize( $input ) {
		$out = self::defaults();

		// Roles: solo se aceptan roles que existan en el sitio.
		$valid_roles          = array_keys( wp_roles()->get_names() );
		$roles                = isset( $input['allowed_roles'] ) ? (array) $input['allowed_roles'] : array();
		$out['allowed_roles'] = array_values( array_intersect( array_map( 'sanitize_key', $roles ), $valid_roles ) );

		// Correos: uno por línea o separados por coma.
		$emails_raw = isset( $input['allowed_emails'] ) ? (string) $input['allowed_emails'] : '';
		$emails     = preg_split( '/[\s,;]+/', $emails_raw, -1, PREG_SPLIT_NO_EMPTY );
		$emails     = array_filter( array_map( 'sanitize_email', $emails ), 'is_email' );
		$out['allowed_emails'] = array_values( array_unique( array_map( 'strtolower', $emails ) ) );

		$out['retention_days'] = isset( $input['retention_days'] ) ? max( 0, absint( $input['retention_days'] ) ) : 0;
		$out['per_page']       = isset( $input['per_page'] ) ? min( 200, max( 5, absint( $input['per_page'] ) ) ) : 20;
		$out['log_system']     = empty( $input['log_system'] ) ? 0 : 1;

		// Campos ignorados: solo claves conocidas por el Formatter.
		$known                 = array_keys( Solu_PLH_Formatter::field_labels() );
		$ignored               = isset( $input['ignored_fields'] ) ? (array) $input['ignored_fields'] : array();
		$out['ignored_fields'] = array_values( array_intersect( array_map( 'sanitize_key', $ignored ), $known ) );

		return $out;
	}

	/**
	 * ¿El usuario puede ver el historial?
	 *
	 * Se puede sobrescribir con el filtro `solu_plh_user_can_view`
	 * (útil si alguien se queda sin acceso por error).
	 *
	 * @param WP_User|null $user Usuario (por defecto el actual).
	 * @return bool
	 */
	public static function user_can_view( $user = null ) {
		$user = $user ? $user : wp_get_current_user();
		if ( ! $user || ! $user->exists() ) {
			return false;
		}

		$can = false;
		if ( user_can( $user, 'edit_products' ) ) {
			$emails = (array) self::get( 'allowed_emails' );
			if ( ! empty( $emails ) ) {
				$can = in_array( strtolower( $user->user_email ), $emails, true );
			} else {
				$can = (bool) array_intersect( (array) $user->roles, (array) self::get( 'allowed_roles' ) );
			}
		}

		return (bool) apply_filters( 'solu_plh_user_can_view', $can, $user );
	}

	/* =====================================================================
	 * CONTRASEÑA INTERNA PARA BORRAR
	 * ---------------------------------------------------------------------
	 * El historial es de SOLO LECTURA. Cualquier borrado (un mes, un rango de
	 * meses, todo, o cambiar los días de retención automática) exige:
	 *   1. ser administrador con acceso (user_can_manage), y
	 *   2. escribir la contraseña interna.
	 *
	 * La contraseña NO se guarda en texto plano: se guarda su hash
	 * (wp_hash_password, el mismo sistema que las contraseñas de WordPress)
	 * en la opción `solu_plh_delete_pass`. La inicial es "cesar" y se puede
	 * cambiar en Ajustes (pidiendo la actual).
	 *
	 * Protección contra fuerza bruta: 5 intentos fallidos bloquean al usuario
	 * 15 minutos.
	 * ===================================================================== */

	/** Opción con el hash de la contraseña. */
	const PASS_OPTION = 'solu_plh_delete_pass';

	/** Contraseña inicial (solo se usa para generar el hash la primera vez). */
	const DEFAULT_PASS = 'cesar203';

	/** Intentos fallidos permitidos antes de bloquear. */
	const MAX_ATTEMPTS = 5;

	/** Minutos de bloqueo. */
	const LOCK_MINUTES = 15;

	/**
	 * Guarda el hash de la contraseña inicial si todavía no existe.
	 * Se llama al activar el plugin.
	 */
	public static function maybe_seed_password() {
		if ( ! get_option( self::PASS_OPTION ) ) {
			update_option( self::PASS_OPTION, wp_hash_password( self::DEFAULT_PASS ), false );
		}
	}

	/**
	 * Verifica la contraseña interna.
	 *
	 * @param string $password Lo que escribió el usuario.
	 * @return true|WP_Error true si es correcta; WP_Error 'locked' o 'wrong_password'.
	 */
	public static function verify_password( $password ) {
		$user_id = get_current_user_id();
		$key     = 'solu_plh_pw_fail_' . $user_id;
		$fails   = (int) get_transient( $key );

		if ( $fails >= self::MAX_ATTEMPTS ) {
			return new WP_Error(
				'locked',
				/* translators: %d: minutos */
				sprintf( __( 'Demasiados intentos fallidos. Espera %d minutos.', 'solu-product-log-history' ), self::LOCK_MINUTES )
			);
		}

		self::maybe_seed_password();
		$hash = (string) get_option( self::PASS_OPTION );

		if ( '' !== (string) $password && wp_check_password( (string) $password, $hash ) ) {
			delete_transient( $key );
			return true;
		}

		set_transient( $key, $fails + 1, self::LOCK_MINUTES * MINUTE_IN_SECONDS );
		$left = self::MAX_ATTEMPTS - $fails - 1;
		return new WP_Error(
			'wrong_password',
			/* translators: %d: intentos restantes */
			sprintf( __( 'Contraseña incorrecta. Te quedan %d intentos.', 'solu-product-log-history' ), max( 0, $left ) )
		);
	}

	/**
	 * Cambia la contraseña interna (guarda solo el hash).
	 *
	 * @param string $new_password Contraseña nueva.
	 */
	public static function set_password( $new_password ) {
		update_option( self::PASS_OPTION, wp_hash_password( (string) $new_password ), false );
	}

	/**
	 * ¿El usuario puede cambiar ajustes, vaciar o exportar?
	 * Requiere ver el historial + manage_options (administrador).
	 *
	 * @return bool
	 */
	public static function user_can_manage() {
		return self::user_can_view() && current_user_can( 'manage_options' );
	}
}
