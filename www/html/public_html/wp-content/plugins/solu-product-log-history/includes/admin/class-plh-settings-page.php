<?php
/**
 * Página de Ajustes: Historial productos → Ajustes
 *
 * Secciones:
 *   1. Acceso      → correos permitidos o roles permitidos
 *   2. Registro    → campos a ignorar, registrar cambios del sistema, por página
 *   3. Retención   → días a conservar (limpieza diaria por WP-Cron).
 *                    Como borra registros, CAMBIARLA exige la contraseña interna.
 *   4. Contraseña  → cambiar la contraseña interna (pide la actual)
 *
 * Se guarda por admin-post.php con nonce.
 *
 * @package SoluProductLogHistory
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Solu_PLH_Settings_Page {

	/** Slug de la página. */
	const SLUG = 'solu-plh-settings';

	/** Longitud mínima de la contraseña interna. */
	const MIN_PASS_LENGTH = 4;

	/** Registra hooks. */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 20 );
		add_action( 'admin_post_solu_plh_save_settings', array( $this, 'handle_save' ) );
		add_action( 'admin_post_solu_plh_change_password', array( $this, 'handle_change_password' ) );
	}

	/** URL de esta pantalla. */
	private static function url() {
		return add_query_arg( 'page', self::SLUG, admin_url( 'admin.php' ) );
	}

	/** Submenú (solo administradores con acceso). */
	public function register_menu() {
		if ( ! Solu_PLH_Settings::user_can_manage() ) {
			return;
		}
		add_submenu_page( SOLU_PLH_SLUG, __( 'Ajustes del historial', 'solu-product-log-history' ), __( 'Ajustes', 'solu-product-log-history' ), 'manage_options', self::SLUG, array( $this, 'render' ) );
	}

	/** Pinta los formularios. */
	public function render() {
		if ( ! Solu_PLH_Settings::user_can_manage() ) {
			wp_die( esc_html__( 'No tienes permiso.', 'solu-product-log-history' ) );
		}
		$s     = Solu_PLH_Settings::all();
		$roles = wp_roles()->get_names();
		?>
		<div class="wrap plh-wrap">
			<h1><?php esc_html_e( 'Ajustes del historial de productos', 'solu-product-log-history' ); ?></h1>
			<?php Solu_PLH_Delete_Page::show_flash(); ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" autocomplete="off">
				<input type="hidden" name="action" value="solu_plh_save_settings">
				<?php wp_nonce_field( 'solu_plh_save_settings' ); ?>

				<h2><?php esc_html_e( 'Acceso', 'solu-product-log-history' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="plh-emails"><?php esc_html_e( 'Correos permitidos', 'solu-product-log-history' ); ?></label></th>
						<td>
							<textarea id="plh-emails" name="plh[allowed_emails]" rows="5" class="large-text code"><?php echo esc_textarea( implode( "\n", (array) $s['allowed_emails'] ) ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Uno por línea. Si hay al menos un correo, SOLO esos usuarios verán el historial (y se ignoran los roles). Déjalo vacío para usar los roles.', 'solu-product-log-history' ); ?></p>
							<p class="description"><strong><?php esc_html_e( 'Incluye tu propio correo para no quedarte sin acceso.', 'solu-product-log-history' ); ?></strong></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Roles permitidos', 'solu-product-log-history' ); ?></th>
						<td>
							<?php foreach ( $roles as $key => $name ) : ?>
								<label class="plh-check"><input type="checkbox" name="plh[allowed_roles][]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, (array) $s['allowed_roles'], true ) ); ?>> <?php echo esc_html( translate_user_role( $name ) ); ?></label>
							<?php endforeach; ?>
							<p class="description"><?php esc_html_e( 'Se usa solo si la lista de correos está vacía. El usuario además debe poder editar productos.', 'solu-product-log-history' ); ?></p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Registro', 'solu-product-log-history' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Campos a ignorar', 'solu-product-log-history' ); ?></th>
						<td class="plh-columns">
							<?php foreach ( Solu_PLH_Formatter::field_labels() as $key => $label ) : ?>
								<label class="plh-check"><input type="checkbox" name="plh[ignored_fields][]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, (array) $s['ignored_fields'], true ) ); ?>> <?php echo esc_html( $label ); ?></label>
							<?php endforeach; ?>
							<p class="description"><?php esc_html_e( 'Los campos marcados NO se guardarán en el historial.', 'solu-product-log-history' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Cambios del sistema', 'solu-product-log-history' ); ?></th>
						<td>
							<label><input type="checkbox" name="plh[log_system]" value="1" <?php checked( $s['log_system'], 1 ); ?>> <?php esc_html_e( 'Registrar cambios sin usuario (stock por pedidos, tareas programadas, API sin sesión).', 'solu-product-log-history' ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="plh-per-page"><?php esc_html_e( 'Registros por página', 'solu-product-log-history' ); ?></label></th>
						<td><input type="number" min="5" max="200" id="plh-per-page" name="plh[per_page]" value="<?php echo (int) $s['per_page']; ?>" class="small-text"></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Retención automática', 'solu-product-log-history' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="plh-retention"><?php esc_html_e( 'Conservar registros', 'solu-product-log-history' ); ?></label></th>
						<td>
							<input type="number" min="0" id="plh-retention" name="plh[retention_days]" value="<?php echo (int) $s['retention_days']; ?>" class="small-text"> <?php esc_html_e( 'días', 'solu-product-log-history' ); ?>
							<p class="description"><?php esc_html_e( '0 = para siempre. Si pones un número, cada día se borran los registros más antiguos.', 'solu-product-log-history' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="plh-retention-pass"><?php esc_html_e( 'Contraseña interna', 'solu-product-log-history' ); ?></label></th>
						<td>
							<input type="password" id="plh-retention-pass" name="plh_password" class="regular-text" autocomplete="new-password">
							<p class="description"><?php esc_html_e( 'Solo es necesaria si cambias los días de retención (porque implica borrar registros).', 'solu-product-log-history' ); ?></p>
						</td>
					</tr>
				</table>

				<?php submit_button(); ?>
			</form>

			<hr>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" autocomplete="off">
				<input type="hidden" name="action" value="solu_plh_change_password">
				<?php wp_nonce_field( 'solu_plh_change_password' ); ?>

				<h2><?php esc_html_e( 'Contraseña interna para borrar', 'solu-product-log-history' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Se pide para borrar registros y para cambiar la retención. Se guarda cifrada (hash), nunca en texto plano.', 'solu-product-log-history' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="plh-pass-current"><?php esc_html_e( 'Contraseña actual', 'solu-product-log-history' ); ?></label></th>
						<td><input type="password" id="plh-pass-current" name="current_password" class="regular-text" required autocomplete="new-password"></td>
					</tr>
					<tr>
						<th scope="row"><label for="plh-pass-new"><?php esc_html_e( 'Contraseña nueva', 'solu-product-log-history' ); ?></label></th>
						<td><input type="password" id="plh-pass-new" name="new_password" class="regular-text" required minlength="<?php echo (int) self::MIN_PASS_LENGTH; ?>" autocomplete="new-password"></td>
					</tr>
					<tr>
						<th scope="row"><label for="plh-pass-repeat"><?php esc_html_e( 'Repetir contraseña nueva', 'solu-product-log-history' ); ?></label></th>
						<td><input type="password" id="plh-pass-repeat" name="repeat_password" class="regular-text" required minlength="<?php echo (int) self::MIN_PASS_LENGTH; ?>" autocomplete="new-password"></td>
					</tr>
				</table>
				<?php submit_button( __( 'Cambiar contraseña', 'solu-product-log-history' ), 'secondary' ); ?>
			</form>

			<hr>
			<p class="plh-muted">
				<?php esc_html_e( 'Tabla del historial:', 'solu-product-log-history' ); ?> <code><?php echo esc_html( Solu_PLH_Installer::table_name() ); ?></code>
			</p>
		</div>
		<?php
	}

	/**
	 * Guarda los ajustes.
	 * Si cambió "días de retención", exige la contraseña interna; si es
	 * incorrecta se guarda todo lo demás y la retención se queda como estaba.
	 */
	public function handle_save() {
		if ( ! Solu_PLH_Settings::user_can_manage() ) {
			wp_die( esc_html__( 'No tienes permiso.', 'solu-product-log-history' ), 403 );
		}
		check_admin_referer( 'solu_plh_save_settings' );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Se sanitiza en Solu_PLH_Settings::sanitize().
		$input = isset( $_POST['plh'] ) ? (array) wp_unslash( $_POST['plh'] ) : array();
		$new   = Solu_PLH_Settings::sanitize( $input );
		$old   = Solu_PLH_Settings::all();

		$message = array( 'success', __( 'Ajustes guardados.', 'solu-product-log-history' ) );

		if ( (int) $new['retention_days'] !== (int) $old['retention_days'] ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Se compara con el hash tal cual.
			$password = isset( $_POST['plh_password'] ) ? (string) wp_unslash( $_POST['plh_password'] ) : '';
			$check    = Solu_PLH_Settings::verify_password( $password );

			if ( is_wp_error( $check ) ) {
				$new['retention_days'] = (int) $old['retention_days'];
				$message               = array( 'error', __( 'Ajustes guardados, pero la retención NO se cambió:', 'solu-product-log-history' ) . ' ' . $check->get_error_message() );
			} else {
				/* translators: 1: días antes, 2: días después (0 = para siempre) */
				Solu_PLH_Repository::audit( sprintf( __( 'Retención cambiada de %1$d a %2$d días', 'solu-product-log-history' ), $old['retention_days'], $new['retention_days'] ), 0 );
			}
		}

		Solu_PLH_Settings::save( $new );
		Solu_PLH_Delete_Page::flash( $message[0], $message[1] );
		wp_safe_redirect( self::url() );
		exit;
	}

	/** Cambia la contraseña interna (pide la actual). */
	public function handle_change_password() {
		if ( ! Solu_PLH_Settings::user_can_manage() ) {
			wp_die( esc_html__( 'No tienes permiso.', 'solu-product-log-history' ), 403 );
		}
		check_admin_referer( 'solu_plh_change_password' );

		// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- Contraseñas: no se sanitizan.
		$current = isset( $_POST['current_password'] ) ? (string) wp_unslash( $_POST['current_password'] ) : '';
		$new     = isset( $_POST['new_password'] ) ? (string) wp_unslash( $_POST['new_password'] ) : '';
		$repeat  = isset( $_POST['repeat_password'] ) ? (string) wp_unslash( $_POST['repeat_password'] ) : '';
		// phpcs:enable

		$check = Solu_PLH_Settings::verify_password( $current );
		if ( is_wp_error( $check ) ) {
			Solu_PLH_Delete_Page::flash( 'error', $check->get_error_message() );
		} elseif ( strlen( $new ) < self::MIN_PASS_LENGTH ) {
			/* translators: %d: caracteres */
			Solu_PLH_Delete_Page::flash( 'error', sprintf( __( 'La contraseña nueva debe tener al menos %d caracteres.', 'solu-product-log-history' ), self::MIN_PASS_LENGTH ) );
		} elseif ( $new !== $repeat ) {
			Solu_PLH_Delete_Page::flash( 'error', __( 'Las contraseñas nuevas no coinciden.', 'solu-product-log-history' ) );
		} else {
			Solu_PLH_Settings::set_password( $new );
			Solu_PLH_Repository::audit( __( 'Contraseña interna cambiada', 'solu-product-log-history' ), 0 );
			Solu_PLH_Delete_Page::flash( 'success', __( 'Contraseña interna cambiada.', 'solu-product-log-history' ) );
		}

		wp_safe_redirect( self::url() );
		exit;
	}
}
