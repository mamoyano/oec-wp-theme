<?php
/**
 * Tema OEC → Newsletter → "Reenviar confirmación": manda un link de
 * confirmación NUEVO, con una disculpa, a personas que pidieron suscribirse y
 * no pudieron (error del botón, v1.0.165 a v1.0.237).
 *
 * Los links se firman con las claves de ESTE WordPress, por eso se envía desde
 * el admin de producción y no por script. El envío vuelve a revisar cada fila
 * y saltea a quien ya está en la lista, está suprimido en Elastic Email o ya
 * recibió el reenvío.
 *
 * Una fila por newsletter (los créditos son una vez por lista):
 *   email;nombre;apellido;lista
 */
defined( 'ABSPATH' ) || exit;

const OEC_NL_RESEND_HOURS = 168; // el link del reenvío vence en 7 días
const OEC_NL_RESEND_MAX   = 25;  // filas por envío: entra en una sola carga de página

function oec_nl_resend_key( string $email, string $list ): string {
	return 'oec_nl_resent_' . md5( strtolower( $email ) . '|' . $list );
}

function oec_nl_resend_subject(): string {
	return sprintf( 'Tu link para confirmar no funcionaba: acá va el correcto (+%d créditos)', OEC_NL_SUBSCRIBE_CREDITS );
}

function oec_nl_render_resend_email( string $first, string $url, string $list ): string {
	$c      = oec_nl_colors();
	$topic  = oec_nl_confirm_topic( [ $list ] );
	$accent = $topic ? ( sanitize_hex_color( $topic['accent'] ?? '' ) ?: $c['accent'] ) : $c['accent'];
	$dark   = $topic ? ( sanitize_hex_color( $topic['tinte'] ?? '' ) ?: $c['dark'] ) : $c['dark'];
	$to     = oec_nl_lists_phrase( [ $list ], true );
	$p      = 'margin:0 0 16px;font-family:' . OEC_NL_FONT . ';font-size:16px;line-height:25px;color:' . $c['text'] . ';';

	$body = '<tr><td class="nl-px" bgcolor="#ffffff" style="background:#ffffff;padding:32px 32px 16px;">'
		. '<p style="' . $p . '">Hace poco pediste suscribirte ' . esc_html( $to ) . ', pero el botón del email que te mandamos tenía un error y no te llevaba a confirmar. Fue un problema nuestro. ¡Perdón!</p>'
		. '<p style="' . $p . '">Ya lo corregimos. Si todavía querés recibirlo, confirmá desde acá para sumar tus ' . (int) OEC_NL_SUBSCRIBE_CREDITS . ' créditos:</p>'
		. oec_nl_btn( esc_url( $url ), 'Confirmar y obtener mis créditos', $accent, $c['dark'] )
		. '<p style="' . $p . 'margin:16px 0 0;font-size:13px;line-height:19px;color:' . $c['muted'] . ';">El link vence en ' . (int) ( OEC_NL_RESEND_HOURS / 24 ) . ' días. Si ya no te interesa, no hace falta que hagas nada.</p>'
		. '</td></tr>';

	return oec_nl_email_shell( [
		'title'       => oec_nl_resend_subject(),
		'preheader'   => 'Perdón por el error. Con este link sí podés confirmar tu suscripción.',
		'label'       => $topic ? 'Newsletter · ' . $topic['title'] : 'Newsletter semanal',
		'label_color' => $accent,
		'header_bg'   => $dark,
		'heading'     => $first ? 'Perdón, ' . esc_html( $first ) : 'Te debemos una disculpa',
		'body'        => $body,
		'subscribed'  => false,
	] );
}

/** @return true|WP_Error */
function oec_nl_send_resend( array $row, string $prefix = '' ) {
	$url = oec_nl_confirm_url( $row['email'], $row['first'], $row['last'], [ $row['list'] ], OEC_NL_RESEND_HOURS );
	$res = oec_nl_api( 'POST', '/emails/transactional', [
		'Recipients' => [ 'To' => [ $row['email'] ] ],
		'Content'    => [
			'From'    => OEC_NL_FROM,
			'Subject' => $prefix . oec_nl_resend_subject(),
			'Body'    => [ [ 'ContentType' => 'HTML', 'Content' => oec_nl_render_resend_email( $row['first'], $url, $row['list'] ), 'Charset' => 'utf-8' ] ],
		],
	] );
	return is_wp_error( $res ) ? $res : true;
}

/** Filas del texto pegado; las que tienen un problema de formato traen "error". */
function oec_nl_resend_parse( string $text ): array {
	$rows = [];
	foreach ( preg_split( '/\R/', $text ) as $line ) {
		if ( '' === trim( $line ) ) {
			continue;
		}
		$f   = array_map( 'trim', explode( ';', $line ) );
		$row = [
			'email' => sanitize_email( $f[0] ),
			'first' => mb_substr( sanitize_text_field( $f[1] ?? '' ), 0, 60 ),
			'last'  => mb_substr( sanitize_text_field( $f[2] ?? '' ), 0, 60 ),
			'list'  => sanitize_text_field( $f[3] ?? '' ),
			'error' => '',
		];
		if ( 4 !== count( $f ) || ! is_email( $row['email'] ) || strtolower( $row['email'] ) !== strtolower( $f[0] ) ) {
			$row['email'] = $row['email'] ?: sanitize_text_field( $f[0] );
			$row['error'] = __( 'Formato inválido', 'oec-theme' );
		} elseif ( ! in_array( $row['list'], oec_nl_subscribable_lists(), true ) ) {
			$row['error'] = __( 'Esa lista no existe', 'oec-theme' );
		}
		$rows[ strtolower( $row['email'] ) . '|' . $row['list'] ] = $row; // sin duplicados
	}
	return array_values( $rows );
}

/** Motivo para NO enviarle a esta fila, o '' si corresponde. Consulta Elastic Email sin caché. */
function oec_nl_resend_skip_reason( array $row ): string {
	if ( $row['error'] ) {
		return $row['error'];
	}
	if ( get_transient( oec_nl_resend_key( $row['email'], $row['list'] ) ) ) {
		return __( 'Ya se le reenvió', 'oec-theme' );
	}
	$sup = oec_nl_suppression( $row['email'] );
	if ( is_wp_error( $sup ) ) {
		return __( 'No se pudo consultar Elastic Email', 'oec-theme' );
	}
	if ( $sup ) {
		return sprintf( __( 'Suprimido (%s)', 'oec-theme' ), $sup['status'] );
	}
	oec_nl_forget_member( $row['email'] );
	$member = oec_nl_is_subscribed( $row['email'], [ $row['list'] ] );
	if ( is_wp_error( $member ) ) {
		return __( 'No se pudo consultar Elastic Email', 'oec-theme' );
	}
	return $member ? __( 'Ya está en la lista', 'oec-theme' ) : '';
}

function oec_nl_render_admin_resend(): void {
	$key    = 'oec_nl_resend_' . get_current_user_id();
	$saved  = get_transient( $key );
	$text   = (string) ( $saved['text'] ?? '' );
	$rows   = (array) ( $saved['rows'] ?? [] );
	$ready  = count( array_filter( $rows, fn( $r ) => '' === $r['skip'] ) );
	$action = admin_url( 'admin-post.php' );
	?>
	<div class="oec-card">
		<div class="oec-card__header">
			<h2><?php esc_html_e( 'Reenviar el link de confirmación, con una disculpa', 'oec-theme' ); ?></h2>
			<p><?php esc_html_e( 'Solo para quienes pidieron suscribirse y no pudieron confirmar. Nadie queda suscripto ni recibe créditos hasta que toca el botón.', 'oec-theme' ); ?></p>
		</div>
		<div class="oec-card__body">
			<form method="post" action="<?php echo esc_url( $action ); ?>">
				<input type="hidden" name="action" value="oec_nl_resend">
				<?php wp_nonce_field( 'oec_nl_resend' ); ?>
				<p><label for="oec-nl-r-rows"><?php printf( esc_html__( 'Una fila por newsletter, hasta %d:', 'oec-theme' ), (int) OEC_NL_RESEND_MAX ); ?> <code>email;nombre;apellido;lista</code></label></p>
				<textarea id="oec-nl-r-rows" name="rows" rows="10" class="large-text code"><?php echo esc_textarea( $text ); ?></textarea>
				<p class="oec-nl-actions">
					<button type="submit" name="do" value="review" class="button button-primary"><?php esc_html_e( '1. Revisar (no envía nada)', 'oec-theme' ); ?></button>
					<button type="submit" name="do" value="preview" class="button" formtarget="_blank"><?php esc_html_e( 'Ver el email', 'oec-theme' ); ?></button>
					<button type="submit" name="do" value="test" class="button"><?php printf( esc_html__( 'Enviarme una prueba (%s)', 'oec-theme' ), esc_html( wp_get_current_user()->user_email ) ); ?></button>
				</p>
				<p class="description"><?php esc_html_e( 'La prueba trae un link real: si lo confirmás, te suscribe a la lista general y acredita los créditos si todavía no los recibiste.', 'oec-theme' ); ?></p>
			</form>

			<?php if ( $rows ) : ?>
			<hr>
			<table class="oec-nl-lists">
				<thead><tr><th><?php esc_html_e( 'Email', 'oec-theme' ); ?></th><th><?php esc_html_e( 'Nombre', 'oec-theme' ); ?></th><th><?php esc_html_e( 'Lista', 'oec-theme' ); ?></th><th><?php esc_html_e( 'Resultado de la revisión', 'oec-theme' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( $rows as $r ) : ?>
					<tr>
						<td><?php echo esc_html( $r['email'] ); ?></td>
						<td><?php echo esc_html( trim( $r['first'] . ' ' . $r['last'] ) ); ?></td>
						<td><?php echo esc_html( $r['list'] ); ?></td>
						<td><?php echo '' === $r['skip'] ? '<strong>' . esc_html__( 'Se envía', 'oec-theme' ) . '</strong>' : esc_html( sprintf( __( 'No se envía: %s', 'oec-theme' ), $r['skip'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php if ( $ready ) : ?>
			<?php // Formulario aparte: envía lo REVISADO, no lo que haya ahora en el cuadro de texto. ?>
			<form method="post" action="<?php echo esc_url( $action ); ?>">
				<input type="hidden" name="action" value="oec_nl_resend">
				<input type="hidden" name="batch" value="<?php echo esc_attr( $saved['batch'] ); ?>">
				<?php wp_nonce_field( 'oec_nl_resend' ); ?>
				<p><label><input type="checkbox" name="confirm" value="1" required> <?php printf( esc_html__( 'Revisé la lista y quiero enviar %d emails. No se puede deshacer.', 'oec-theme' ), (int) $ready ); ?></label></p>
				<p><button type="submit" name="do" value="send" class="button button-primary"><?php printf( esc_html__( '2. Enviar %d emails', 'oec-theme' ), (int) $ready ); ?></button></p>
			</form>
			<?php endif; ?>
			<?php endif; ?>
		</div>
	</div>
	<?php
}

add_action( 'admin_post_oec_nl_resend', function () {
	if ( ! current_user_can( 'manage_options' ) || ! oec_is_config_site() ) {
		wp_die( esc_html__( 'Sin permisos.', 'oec-theme' ) );
	}
	check_admin_referer( 'oec_nl_resend' );

	$in   = wp_unslash( $_POST );
	$do   = sanitize_key( $in['do'] ?? '' );
	$user = wp_get_current_user();
	$key  = 'oec_nl_resend_' . $user->ID;
	$me   = [ 'email' => $user->user_email, 'first' => $user->first_name ?: $user->display_name, 'last' => $user->last_name, 'list' => OEC_NL_GENERAL_LIST ];

	if ( 'preview' === $do ) {
		header( 'Content-Type: text/html; charset=utf-8' );
		echo oec_nl_render_resend_email( $me['first'], '#', $me['list'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- botón sin link real
		exit;
	}

	if ( 'test' === $do ) {
		$res = oec_nl_send_resend( $me, '[PRUEBA] ' );
		is_wp_error( $res )
			? oec_nl_redirect_notice( 'error', $res->get_error_message(), 'reenviar' )
			: oec_nl_redirect_notice( 'success', sprintf( __( 'Prueba enviada a %s.', 'oec-theme' ), $me['email'] ), 'reenviar' );
	}

	set_time_limit( 300 );

	if ( 'review' === $do ) {
		$text = sanitize_textarea_field( $in['rows'] ?? '' );
		$rows = oec_nl_resend_parse( $text );
		if ( ! $rows || count( $rows ) > OEC_NL_RESEND_MAX ) {
			delete_transient( $key ); // que no quede para enviar una revisión anterior
			oec_nl_redirect_notice( 'error', sprintf( __( 'Pegá entre 1 y %d filas.', 'oec-theme' ), OEC_NL_RESEND_MAX ), 'reenviar' );
		}
		foreach ( $rows as &$row ) {
			$row['skip'] = oec_nl_resend_skip_reason( $row );
		}
		unset( $row );
		set_transient( $key, [ 'text' => $text, 'rows' => $rows, 'batch' => wp_generate_password( 20, false ) ], HOUR_IN_SECONDS );
		oec_nl_redirect_notice( 'info', __( 'Revisión lista. Todavía no se envió nada.', 'oec-theme' ), 'reenviar' );
	}

	if ( 'send' === $do ) {
		$saved = get_transient( $key );
		if ( ! $saved || empty( $in['confirm'] ) || ! hash_equals( $saved['batch'], (string) ( $in['batch'] ?? '' ) ) ) {
			oec_nl_redirect_notice( 'error', __( 'La revisión venció o cambió. Volvé a revisar la lista antes de enviar.', 'oec-theme' ), 'reenviar' );
		}
		delete_transient( $key ); // un solo envío por revisión (doble clic, recargar)

		$sent = $skipped = $failed = 0;
		foreach ( $saved['rows'] as $row ) {
			if ( '' !== $row['skip'] || '' !== oec_nl_resend_skip_reason( $row ) ) {
				$skipped++;
				continue;
			}
			// Se marca ANTES de enviar: si se corta la conexión, mejor no enviar dos veces.
			$mark = oec_nl_resend_key( $row['email'], $row['list'] );
			set_transient( $mark, 1, 30 * DAY_IN_SECONDS );
			$res = oec_nl_send_resend( $row );
			if ( is_wp_error( $res ) ) {
				$failed++;
				if ( 0 === strpos( (string) $res->get_error_code(), 'oec_nl_http_4' ) ) {
					delete_transient( $mark ); // rechazado con seguridad: se puede reintentar
				}
				oec_nl_log( 'error', 'Reenvío de confirmación: ' . $res->get_error_message() );
				continue;
			}
			$sent++;
		}
		$summary = sprintf( __( 'Reenvío de confirmación: %1$d enviados, %2$d salteados, %3$d con error.', 'oec-theme' ), $sent, $skipped, $failed );
		oec_nl_log( $failed ? 'error' : 'success', $summary );
		oec_nl_redirect_notice( $failed ? 'error' : 'success', $summary, 'reenviar' );
	}

	oec_nl_redirect_notice( 'error', __( 'Acción desconocida.', 'oec-theme' ), 'reenviar' );
} );
