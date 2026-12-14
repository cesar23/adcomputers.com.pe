<?php
/**
 * Pantalla "Borrar registros": Historial productos → Borrar registros
 *
 * El historial es de SOLO LECTURA para todos. Esta pantalla es la ÚNICA forma
 * manual de borrar, y exige:
 *   1. Ser administrador con acceso (Solu_PLH_Settings::user_can_manage()).
 *   2. Nonce válido (protección CSRF).
 *   3. La contraseña interna (Solu_PLH_Settings::verify_password()).
 *
 * Modos de borrado:
 *   - month → un mes concreto              (ej. 2026-03)
 *   - range → rango de meses, ambos incluidos (ej. 2026-01 a 2026-06)
 *   - all   → vaciar todo el historial
 *
 * Cada borrado queda anotado en un registro de auditoría (opción
 * `solu_plh_delete_log`, últimos 30) que NO se borra al vaciar la tabla,
 * para saber siempre quién borró qué y cuándo.
 *
 * @package SoluProductLogHistory
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Solu_PLH_Delete_Page {

	/** Slug de la página. */
	const SLUG = 'solu-plh-delete';

	/** Registra hooks. */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 30 );
		add_action( 'admin_post_solu_plh_delete', array( $this, 'handle_delete' ) );
	}

	/** URL de esta pantalla. */
	public static function url() {
		return add_query_arg( 'page', self::SLUG, admin_url( 'admin.php' ) );
	}

	/** Submenú (solo administradores con acceso). */
	public function register_menu() {
		if ( ! Solu_PLH_Settings::user_can_manage() ) {
			return;
		}
		add_submenu_page( SOLU_PLH_SLUG, __( 'Borrar registros', 'solu-product-log-history' ), __( 'Borrar registros', 'solu-product-log-history' ), 'manage_options', self::SLUG, array( $this, 'render' ) );
	}

	/* =====================================================================
	 * Mensajes de resultado (se guardan 1 minuto en un transient por usuario,
	 * así no viajan textos por la URL).
	 * ===================================================================== */

	/**
	 * Guarda un mensaje para mostrarlo después de la redirección.
	 *
	 * @param string $type success|error.
	 * @param string $text Texto.
	 */
	public static function flash( $type, $text ) {
		set_transient( 'solu_plh_msg_' . get_current_user_id(), array( $type, $text ), MINUTE_IN_SECONDS );
	}

	/** Muestra (y borra) el mensaje pendiente. */
	public static function show_flash() {
		$key = 'solu_plh_msg_' . get_current_user_id();
		$msg = get_transient( $key );
		if ( is_array( $msg ) ) {
			delete_transient( $key );
			$class = 'success' === $msg[0] ? 'notice-success' : 'notice-error';
			echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( $msg[1] ) . '</p></div>';
		}
	}

	/**
	 * Nombre legible de un mes: '2026-03' → 'marzo 2026'.
	 *
	 * @param string $ym Mes.
	 * @return string
	 */
	public static function month_label( $ym ) {
		$ts = strtotime( $ym . '-01 12:00:00' );
		return $ts ? date_i18n( 'F Y', $ts ) : $ym;
	}

	/* =====================================================================
	 * Pantalla
	 * ===================================================================== */

	/** Pinta la pantalla. */
	public function render() {
		if ( ! Solu_PLH_Settings::user_can_manage() ) {
			wp_die( esc_html__( 'No tienes permiso.', 'solu-product-log-history' ) );
		}

		$months = Solu_PLH_Repository::months();
		$total  = 0;
		foreach ( $months as $m ) {
			$total += (int) $m->total;
		}
		$audit = (array) get_option( Solu_PLH_Repository::AUDIT_OPTION, array() );
		?>
		<div class="wrap plh-wrap">
			<h1><?php esc_html_e( 'Borrar registros del historial', 'solu-product-log-history' ); ?></h1>
			<?php self::show_flash(); ?>

			<div class="notice notice-warning inline"><p>
				<?php esc_html_e( 'El historial es de solo lectura. Borrar registros es permanente y requiere la contraseña interna. Cada borrado queda anotado en la auditoría de abajo.', 'solu-product-log-history' ); ?>
			</p></div>

			<div class="plh-cards">
				<div class="plh-card"><span><?php esc_html_e( 'Registros totales', 'solu-product-log-history' ); ?></span><strong><?php echo esc_html( number_format_i18n( $total ) ); ?></strong></div>
				<div class="plh-card"><span><?php esc_html_e( 'Meses con registros', 'solu-product-log-history' ); ?></span><strong><?php echo (int) count( $months ); ?></strong></div>
				<div class="plh-card"><span><?php esc_html_e( 'Mes más antiguo', 'solu-product-log-history' ); ?></span><strong><?php echo $months ? esc_html( self::month_label( end( $months )->ym ) ) : '—'; ?></strong></div>
			</div>

			<?php if ( ! $months ) : ?>
				<p><?php esc_html_e( 'El historial está vacío. No hay nada que borrar.', 'solu-product-log-history' ); ?></p>
			<?php else : ?>
				<div class="plh-delete-grid">

					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="plh-delete-form" autocomplete="off">
						<input type="hidden" name="action" value="solu_plh_delete">
						<?php wp_nonce_field( 'solu_plh_delete' ); ?>

						<h2><?php esc_html_e( '¿Qué quieres borrar?', 'solu-product-log-history' ); ?></h2>

						<fieldset class="plh-mode">
							<label class="plh-mode-option">
								<input type="radio" name="mode" value="month" checked>
								<strong><?php esc_html_e( 'Un mes', 'solu-product-log-history' ); ?></strong>
							</label>
							<div class="plh-mode-fields" data-plh-mode="month">
								<label for="plh-month" class="screen-reader-text"><?php esc_html_e( 'Mes', 'solu-product-log-history' ); ?></label>
								<select name="month" id="plh-month"><?php $this->month_options( $months ); ?></select>
							</div>

							<label class="plh-mode-option">
								<input type="radio" name="mode" value="range">
								<strong><?php esc_html_e( 'Rango de meses', 'solu-product-log-history' ); ?></strong>
							</label>
							<div class="plh-mode-fields" data-plh-mode="range">
								<label for="plh-from-month"><?php esc_html_e( 'Desde', 'solu-product-log-history' ); ?></label>
								<select name="from_month" id="plh-from-month"><?php $this->month_options( $months, end( $months )->ym ); ?></select>
								<label for="plh-to-month"><?php esc_html_e( 'hasta', 'solu-product-log-history' ); ?></label>
								<select name="to_month" id="plh-to-month"><?php $this->month_options( $months, reset( $months )->ym ); ?></select>
								<p class="description"><?php esc_html_e( 'Se borran ambos meses y todos los que estén en medio.', 'solu-product-log-history' ); ?></p>
							</div>

							<label class="plh-mode-option">
								<input type="radio" name="mode" value="all">
								<strong><?php esc_html_e( 'Vaciar todo el historial', 'solu-product-log-history' ); ?></strong>
							</label>
							<div class="plh-mode-fields" data-plh-mode="all">
								<p class="description">
									<?php
									/* translators: %s: cantidad */
									printf( esc_html__( 'Se borrarán los %s registros.', 'solu-product-log-history' ), esc_html( number_format_i18n( $total ) ) );
									?>
								</p>
							</div>
						</fieldset>

						<p>
							<label for="plh-password"><strong><?php esc_html_e( 'Contraseña interna', 'solu-product-log-history' ); ?></strong></label><br>
							<input type="password" name="plh_password" id="plh-password" class="regular-text" required autocomplete="new-password">
						</p>

						<p>
							<button type="submit" class="button button-primary button-large plh-btn-danger" data-plh-confirm="<?php esc_attr_e( '¿Seguro? Los registros borrados no se pueden recuperar.', 'solu-product-log-history' ); ?>">
								<?php esc_html_e( 'Borrar registros', 'solu-product-log-history' ); ?>
							</button>
						</p>
					</form>

					<div>
						<h2><?php esc_html_e( 'Registros por mes', 'solu-product-log-history' ); ?></h2>
						<table class="widefat striped plh-months">
							<thead><tr><th><?php esc_html_e( 'Mes', 'solu-product-log-history' ); ?></th><th class="num"><?php esc_html_e( 'Registros', 'solu-product-log-history' ); ?></th></tr></thead>
							<tbody>
								<?php foreach ( $months as $m ) : ?>
									<tr><td><?php echo esc_html( self::month_label( $m->ym ) ); ?></td><td class="num"><?php echo esc_html( number_format_i18n( (int) $m->total ) ); ?></td></tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				</div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Auditoría de borrados', 'solu-product-log-history' ); ?></h2>
			<?php if ( ! $audit ) : ?>
				<p class="plh-muted"><?php esc_html_e( 'Todavía no se ha borrado nada.', 'solu-product-log-history' ); ?></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead><tr>
						<th><?php esc_html_e( 'Fecha', 'solu-product-log-history' ); ?></th>
						<th><?php esc_html_e( 'Usuario', 'solu-product-log-history' ); ?></th>
						<th><?php esc_html_e( 'Qué se borró', 'solu-product-log-history' ); ?></th>
						<th class="num"><?php esc_html_e( 'Registros', 'solu-product-log-history' ); ?></th>
						<th><?php esc_html_e( 'IP', 'solu-product-log-history' ); ?></th>
					</tr></thead>
					<tbody>
						<?php foreach ( $audit as $a ) : ?>
							<tr>
								<td><?php echo esc_html( mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $a['date'] ) ); ?></td>
								<td><?php echo esc_html( $a['user'] ); ?></td>
								<td><?php echo esc_html( $a['what'] ); ?></td>
								<td class="num"><?php echo esc_html( number_format_i18n( (int) $a['count'] ) ); ?></td>
								<td><?php echo esc_html( $a['ip'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Opciones <option> de meses con su cantidad.
	 *
	 * @param array  $months   Meses (Repository::months()).
	 * @param string $selected Mes seleccionado.
	 */
	private function month_options( $months, $selected = '' ) {
		foreach ( $months as $m ) {
			printf(
				'<option value="%1$s" %2$s>%3$s (%4$s)</option>',
				esc_attr( $m->ym ),
				selected( $selected, $m->ym, false ),
				esc_html( self::month_label( $m->ym ) ),
				esc_html( number_format_i18n( (int) $m->total ) )
			);
		}
	}

	/* =====================================================================
	 * Acción de borrado
	 * ===================================================================== */

	/**
	 * Procesa el formulario: permiso → nonce → contraseña → borrar → auditar.
	 */
	public function handle_delete() {
		if ( ! Solu_PLH_Settings::user_can_manage() ) {
			wp_die( esc_html__( 'No tienes permiso.', 'solu-product-log-history' ), 403 );
		}
		check_admin_referer( 'solu_plh_delete' );

		// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- La contraseña no se sanitiza (se compara con el hash tal cual).
		$password = isset( $_POST['plh_password'] ) ? (string) wp_unslash( $_POST['plh_password'] ) : '';
		// phpcs:enable
		$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : '';

		// 1. Contraseña.
		$check = Solu_PLH_Settings::verify_password( $password );
		if ( is_wp_error( $check ) ) {
			self::flash( 'error', $check->get_error_message() );
			self::audit( __( 'Intento de borrado con contraseña incorrecta', 'solu-product-log-history' ), 0 );
			wp_safe_redirect( self::url() );
			exit;
		}

		// 2. Borrar según el modo.
		$deleted = false;
		$what    = '';

		if ( 'all' === $mode ) {
			$deleted = Solu_PLH_Repository::truncate();
			$what    = __( 'Todo el historial', 'solu-product-log-history' );

		} elseif ( 'month' === $mode ) {
			$month   = isset( $_POST['month'] ) ? sanitize_text_field( wp_unslash( $_POST['month'] ) ) : '';
			$deleted = Solu_PLH_Repository::delete_months( $month, $month );
			/* translators: %s: mes */
			$what = sprintf( __( 'Mes: %s', 'solu-product-log-history' ), self::month_label( $month ) );

		} elseif ( 'range' === $mode ) {
			$from = isset( $_POST['from_month'] ) ? sanitize_text_field( wp_unslash( $_POST['from_month'] ) ) : '';
			$to   = isset( $_POST['to_month'] ) ? sanitize_text_field( wp_unslash( $_POST['to_month'] ) ) : '';
			if ( strcmp( $from, $to ) > 0 ) {
				list( $from, $to ) = array( $to, $from );
			}
			$deleted = Solu_PLH_Repository::delete_months( $from, $to );
			/* translators: 1: mes inicial, 2: mes final */
			$what = sprintf( __( 'Rango: %1$s a %2$s', 'solu-product-log-history' ), self::month_label( $from ), self::month_label( $to ) );
		}

		if ( false === $deleted ) {
			self::flash( 'error', __( 'Selección no válida. No se borró nada.', 'solu-product-log-history' ) );
			wp_safe_redirect( self::url() );
			exit;
		}

		// 3. Auditoría + mensaje.
		self::audit( $what, (int) $deleted );
		/* translators: 1: cantidad, 2: descripción */
		self::flash( 'success', sprintf( __( 'Se borraron %1$s registros (%2$s).', 'solu-product-log-history' ), number_format_i18n( (int) $deleted ), $what ) );

		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * Atajo a Solu_PLH_Repository::audit() (la auditoría vive en el repositorio
	 * porque también la usa el cron de retención, que corre fuera del admin).
	 *
	 * @param string $what  Descripción.
	 * @param int    $count Registros borrados.
	 */
	public static function audit( $what, $count ) {
		Solu_PLH_Repository::audit( $what, $count );
	}
}
