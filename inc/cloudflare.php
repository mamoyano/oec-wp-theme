<?php
defined( 'ABSPATH' ) || exit;

/* ============================================================
   CACHÉ EN CLOUDFLARE
   Cloudflare guarda las páginas mucho tiempo y el tema borra lo que
   corresponde cuando algo cambia. Los navegadores guardan solo 5 min:
   a Cloudflare se le puede borrar la caché, a un navegador no.

   1. Tiempo en el borde (s-maxage) según el tipo de página:
      posts y páginas fijas 30 días; home, landings, listados y ficha de
      formación 1 día; búsquedas/filtros 1 h; 404 1 min. Más
      stale-while-revalidate y stale-if-error (si el servidor se cae,
      Cloudflare sigue mostrando la copia). Lo aplica una Cache Rule de
      Cloudflare con "Edge TTL: usar el Cache-Control del origen".
   2. Borrado automático: al publicar/editar/despublicar un post o una
      página, al terminar la sincronización del catálogo, y todas las páginas
      al actualizar el tema o el plugin, guardar Ajustes OEC o cambiar un menú.
      "Todas las páginas" es todo lo que arma WordPress (etiqueta OEC_CF_TAG):
      las imágenes de uploads quedan en Cloudflare. Al actualizar se borra
      además la carpeta del tema o del plugin.
   3. Barra de administración: "Caché → Borrar esta página / todas las
      páginas / todo (también las imágenes)".
   4. /purge-cache.php?url=…: el enlace que usan los cargadores desde el
      campus (reemplaza al script del sitio viejo, misma URL). Borra la
      página en Cloudflare y, si es una ficha, los datos de la API que el
      plugin guarda un día.
   5. Precalentado: pasada la medianoche y después de sincronizar o de borrar todo,
      el sitio vuelve a pedir la home, los listados y las fichas abiertas
      (sección 8).

   Credenciales en wp-config.php (nunca en el repo, que es público):
     define( 'OEC_CF_API_TOKEN', '…' ); // token con permiso Zone → Cache Purge
     define( 'OEC_CF_ZONE_ID', '…' );
   ============================================================ */

const OEC_CF_HOUR  = HOUR_IN_SECONDS;
const OEC_CF_DAY   = DAY_IN_SECONDS;
const OEC_CF_MONTH = 30 * DAY_IN_SECONDS;

/**
 * Etiqueta de todo lo que arma WordPress (páginas, sitemaps, REST,
 * redirecciones). Cloudflare la usa para borrar y no se la manda al
 * navegador. Los archivos (uploads, CSS, JS) los entrega el servidor web sin
 * pasar por acá, así que no la llevan: el 1/12/2026, al borrar toda la zona,
 * las imágenes se volvieron a pedir juntas y Cloudflare guardó un desafío
 * antibots del servidor en lugar de varias.
 * Se manda directo, sin hook, para que la lleven también las respuestas que
 * cortan la ejecución temprano (sitemaps, redirecciones, /.well-known/).
 */
const OEC_CF_TAG = 'oec-paginas';
if ( ! headers_sent() ) {
	header( 'Cache-Tag: ' . OEC_CF_TAG, false );
}

/** Páginas (por slug) que muestran datos del catálogo o listas: 1 día. */
const OEC_CF_LISTADOS = [ 'formaciones', 'formacion', 'docentes', 'docente', 'organizaciones', 'organizacion', 'articulos', 'especiales', 'links' ];

/** Parámetros que no cambian el contenido (no bajan el tiempo a 1 h). */
const OEC_CF_PARAMS_NEUTROS = [ 'slug', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'fbclid', 'gclid', 'trackers' ];

/* ── 1. Tiempo en Cloudflare según el tipo de página ─────────── */

function oec_cf_ttl(): int {
	$con_fechas = oec_cf_con_fechas();
	if ( array_diff_key( $_GET, array_flip( OEC_CF_PARAMS_NEUTROS ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification
		return $con_fechas ? min( OEC_CF_HOUR, oec_cf_day() ) : OEC_CF_HOUR; // búsquedas y filtros: infinitas combinaciones
	}
	if ( is_singular( 'post' ) ) {
		return OEC_CF_MONTH;
	}
	if ( $con_fechas ) {
		return oec_cf_day();
	}
	return is_page() ? OEC_CF_MONTH : OEC_CF_DAY; // categorías, etiquetas, autores y el resto: 1 día
}

/**
 * Home, listados y fichas: dicen "inscripción abierta / cerrada", "cierra
 * hoy" o "quedan N días" según el día en que se armaron.
 */
function oec_cf_con_fechas(): bool {
	if ( is_front_page() ) {
		return true;
	}
	if ( ! is_page() ) {
		return false;
	}
	$page   = get_queried_object();
	$parent = $page instanceof WP_Post && $page->post_parent ? get_post( $page->post_parent ) : null;
	return (bool) array_intersect( array_filter( [ $page->post_name ?? '', $parent->post_name ?? '' ] ), OEC_CF_LISTADOS );
}

/**
 * Un día, pero nunca más allá de la medianoche del sitio: una inscripción
 * "hasta el 13" cierra al terminar el 13, y la página guardada ese día no
 * puede seguir mostrándola abierta el 14.
 */
function oec_cf_day(): int {
	$medianoche = ( new DateTimeImmutable( 'tomorrow', wp_timezone() ) )->getTimestamp();
	return max( 60, min( OEC_CF_DAY, $medianoche - time() ) );
}

/** Cache-Control de las páginas públicas (lo llama inc/performance.php). */
function oec_cf_cache_control(): string {
	if ( is_404() ) {
		return 'public, max-age=60';
	}
	$ttl = oec_cf_ttl();
	// Las que vencen a medianoche no se sirven vencidas mientras se regeneran.
	$swr = oec_cf_con_fechas() ? 0 : min( $ttl, OEC_CF_DAY );
	return sprintf( 'public, max-age=300, s-maxage=%d, stale-while-revalidate=%d, stale-if-error=604800', $ttl, $swr );
}

/* ── 2. API de Cloudflare ────────────────────────────────────── */

function oec_cf_configured(): bool {
	return defined( 'OEC_CF_API_TOKEN' ) && defined( 'OEC_CF_ZONE_ID' ) && OEC_CF_API_TOKEN && OEC_CF_ZONE_ID;
}

/** Un pedido de borrado. true, o WP_Error con el motivo. Queda registrado para la barra de admin. */
function oec_cf_request( array $body, string $detalle ) {
	if ( ! oec_cf_configured() ) {
		$result = new WP_Error( 'oec_cf', __( 'Falta configurar OEC_CF_API_TOKEN y OEC_CF_ZONE_ID en wp-config.php.', 'oec-theme' ) );
	} else {
		$res  = wp_remote_post( 'https://api.cloudflare.com/client/v4/zones/' . rawurlencode( OEC_CF_ZONE_ID ) . '/purge_cache', [
			'timeout' => 15,
			'headers' => [ 'Authorization' => 'Bearer ' . OEC_CF_API_TOKEN, 'Content-Type' => 'application/json' ],
			'body'    => wp_json_encode( $body ),
		] );
		$data = is_wp_error( $res ) ? null : json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! empty( $data['success'] ) ) {
			$result = true;
		} else {
			$msg    = is_wp_error( $res ) ? $res->get_error_message() : implode( '; ', array_column( (array) ( $data['errors'] ?? [] ), 'message' ) );
			$result = new WP_Error( 'oec_cf', $msg ?: 'HTTP ' . wp_remote_retrieve_response_code( $res ) );
		}
	}
	update_site_option( 'oec_cf_last', [
		'time'    => time(),
		'detalle' => $detalle,
		'ok'      => true === $result,
		'error'   => is_wp_error( $result ) ? $result->get_error_message() : '',
	] );
	if ( is_wp_error( $result ) ) {
		error_log( '[OEC Cloudflare] ' . $detalle . ': ' . $result->get_error_message() );
	}
	return $result;
}

/** Borra URLs puntuales (Cloudflare acepta 30 por pedido). */
function oec_cf_purge_urls( array $urls ) {
	$urls = array_values( array_unique( array_filter( array_map( fn( $u ) => strtok( (string) $u, '#' ), $urls ) ) ) );
	if ( ! $urls ) {
		return true;
	}
	$result = true;
	foreach ( array_chunk( $urls, 30 ) as $lote ) {
		$r = oec_cf_request( [ 'files' => $lote ], count( $urls ) === 1 ? $urls[0] : sprintf( '%d URLs', count( $urls ) ) );
		if ( is_wp_error( $r ) ) {
			$result = $r;
		}
	}
	return $result;
}

/**
 * Borra todas las páginas (por etiqueta) y deja las imágenes. $carpetas:
 * carpetas de archivos que también cambiaron, p. ej. 'wp-content/themes/x'
 * (hay imágenes del tema sin ?ver=, que si no quedarían viejas).
 */
function oec_cf_purge_pages( array $carpetas = [] ) {
	// Primero los archivos: las páginas nuevas ya los piden actualizados. Van
	// en pedidos separados: la API acepta un solo tipo de borrado por pedido.
	$archivos = true;
	foreach ( array_chunk( oec_cf_prefixes( $carpetas ), 100 ) as $lote ) {
		$r = oec_cf_request( [ 'prefixes' => $lote ], __( 'archivos del tema o del plugin', 'oec-theme' ) );
		if ( is_wp_error( $r ) ) {
			$archivos = $r;
		}
	}
	$paginas = oec_cf_request( [ 'tags' => [ OEC_CF_TAG ] ], __( 'todas las páginas', 'oec-theme' ) );
	if ( true === $paginas ) {
		oec_cf_warm_soon( 'todo' );
	}
	return is_wp_error( $paginas ) ? $paginas : $archivos;
}

/**
 * Prefijos de Cloudflare (sin https://) de cada carpeta en todos los sitios
 * de la red: el mismo archivo se pide como /wp-content/… y /es/wp-content/….
 */
function oec_cf_prefixes( array $carpetas ): array {
	if ( ! $carpetas ) {
		return [];
	}
	if ( is_multisite() ) {
		$bases = array_map( fn( $s ) => $s->domain . $s->path, get_sites( [ 'number' => 100 ] ) );
	} else {
		$bases = [ (string) preg_replace( '#^https?://#', '', site_url( '/' ) ) ];
	}
	$prefijos = [];
	foreach ( $bases as $base ) {
		foreach ( $carpetas as $carpeta ) {
			$prefijos[] = trailingslashit( $base ) . trim( $carpeta, '/' );
		}
	}
	return array_values( array_unique( $prefijos ) );
}

/**
 * Borra TODO, también las imágenes: hay que volver a pedirlas todas al
 * servidor. Solo a mano, desde la barra de administración.
 */
function oec_cf_purge_everything() {
	$result = oec_cf_request( [ 'purge_everything' => true ], __( 'todo, también las imágenes', 'oec-theme' ) );
	if ( true === $result ) {
		oec_cf_warm_soon( 'todo' );
	}
	return $result;
}

/* ── 3. Cola: los borrados automáticos se mandan al final del pedido ── */

/** $todo: todas las páginas; $carpetas: además, esas carpetas (ver oec_cf_purge_pages()). */
function oec_cf_queue( array $urls = [], bool $todo = false, array $carpetas = [] ): void {
	static $registered = false;
	$GLOBALS['oec_cf_queue']['urls'] = array_merge( $GLOBALS['oec_cf_queue']['urls'] ?? [], $urls );
	$GLOBALS['oec_cf_queue']['all']  = ( $GLOBALS['oec_cf_queue']['all'] ?? false ) || $todo;
	$GLOBALS['oec_cf_queue']['dirs'] = array_merge( $GLOBALS['oec_cf_queue']['dirs'] ?? [], $carpetas );
	if ( ! $registered ) {
		$registered = true;
		add_action( 'shutdown', 'oec_cf_flush_queue' );
	}
}

function oec_cf_flush_queue(): void {
	$q = $GLOBALS['oec_cf_queue'] ?? [];
	$GLOBALS['oec_cf_queue'] = [];
	if ( empty( $q['all'] ) && empty( $q['urls'] ) ) {
		return;
	}
	if ( ! oec_cf_configured() ) {
		return; // sin credenciales (p. ej. en local) no se registra nada
	}
	// La respuesta ya salió: el borrado no demora a quien guardó el post.
	if ( function_exists( 'fastcgi_finish_request' ) && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
		fastcgi_finish_request();
	}
	! empty( $q['all'] ) ? oec_cf_purge_pages( $q['dirs'] ?? [] ) : oec_cf_purge_urls( $q['urls'] );
}

/* ── 4. Qué borrar cuando cambia algo ────────────────────────── */

/** URLs que muestran un post o una página. */
function oec_cf_urls_for_post( WP_Post $post ): array {
	$urls = [ get_permalink( $post ) ];
	if ( 'post' === $post->post_type ) {
		$urls[] = home_url( '/' );
		$urls[] = oec_articulos_url( [] );
		foreach ( wp_get_post_terms( $post->ID, [ 'category', 'post_tag' ] ) as $term ) {
			$urls[] = get_term_link( $term );
		}
		$urls[] = get_author_posts_url( (int) $post->post_author );
		if ( function_exists( 'oec_sitemap_url' ) ) {
			$urls[] = oec_sitemap_url( 'articulos' );
		}
	} elseif ( $post->post_parent ) {
		$urls[] = get_permalink( $post->post_parent );
	}
	if ( (int) get_option( 'page_on_front' ) === $post->ID ) {
		$urls[] = home_url( '/' );
	}
	return array_filter( $urls, 'is_string' );
}

add_action( 'transition_post_status', function ( string $new, string $old, WP_Post $post ): void {
	if ( in_array( $post->post_type, [ 'post', 'page' ], true ) && ( 'publish' === $new || 'publish' === $old ) && ! wp_is_post_revision( $post ) ) {
		oec_cf_queue( oec_cf_urls_for_post( $post ) );
	}
}, 10, 3 );

// Cambio de slug: también la URL vieja.
add_action( 'post_updated', function ( int $id, WP_Post $after, WP_Post $before ): void {
	if ( 'publish' === $before->post_status && $before->post_name !== $after->post_name ) {
		oec_cf_queue( [ str_replace( '/' . $after->post_name, '/' . $before->post_name, (string) get_permalink( $after ) ) ] );
	}
}, 10, 3 );

// Catálogo sincronizado: home, listados y landings.
add_action( 'oec_ai_catalog_synced', function (): void {
	$urls = [ home_url( '/' ) ];
	foreach ( [ 'formaciones', 'docentes', 'organizaciones', 'especiales', 'links' ] as $slug ) {
		$page = get_page_by_path( $slug );
		if ( $page ) {
			$urls[] = get_permalink( $page );
			foreach ( get_pages( [ 'child_of' => $page->ID ] ) as $child ) {
				$urls[] = get_permalink( $child );
			}
		}
	}
	oec_cf_queue( $urls );
} );

// Cambios que tocan todas las páginas. Al actualizar, también los archivos
// de lo que se actualizó.
add_action( 'upgrader_process_complete', function ( $upgrader, array $options ): void {
	$temas   = (array) ( $options['themes'] ?? ( isset( $options['theme'] ) ? [ $options['theme'] ] : [] ) );
	$plugins = (array) ( $options['plugins'] ?? ( isset( $options['plugin'] ) ? [ $options['plugin'] ] : [] ) );
	$carpetas = [];
	if ( in_array( get_template(), $temas, true ) ) {
		$carpetas[] = 'wp-content/themes/' . get_template();
	}
	if ( in_array( 'oec-wordpress-plugin/oec-main.php', $plugins, true ) ) {
		$carpetas[] = 'wp-content/plugins/oec-wordpress-plugin';
	}
	if ( $carpetas ) {
		oec_cf_queue( [], true, $carpetas );
	}
}, 10, 2 );
foreach ( [ 'update_option_' . OEC_OPTION, 'wp_update_nav_menu', 'customize_save_after', 'switch_theme' ] as $oec_cf_hook ) {
	add_action( $oec_cf_hook, fn() => oec_cf_queue( [], true ) );
}
unset( $oec_cf_hook );

/* ── 5. Ficha de formación: datos de la API guardados por el plugin ── */

/**
 * El plugin guarda un día los datos de cada ficha (wp_options "oec_cache_…",
 * ver oec-wordpress-plugin/oec-main.php). Si en el campus cambian algo y solo
 * se borra Cloudflare, la página se regenera con esos datos viejos.
 */
function oec_cf_purge_formacion_data( string $url ): bool {
	if ( ! preg_match( '/t-[a-zA-Z0-9]{14}/', $url, $m ) ) {
		return false;
	}
	$id = $m[0];
	foreach ( [
		"trainings/{$id}",
		"https://api.g-se.com/v2/content/trainings/{$id}/reviews?page=1",
		"https://oas-api.onlineeducation.center/api-oas/v1/trainings/{$id}/reviews/summary",
		"trainings/{$id}/parents",
	] as $endpoint ) {
		delete_option( 'oec_cache_' . md5( $endpoint ) );
	}
	return true;
}

/** Borra una URL del sitio en Cloudflare (y los datos de la ficha si es una formación). */
function oec_cf_purge_page( string $url ) {
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	$site = get_site_by_path( get_network()->domain, $path );
	if ( $site && is_multisite() ) {
		switch_to_blog( (int) $site->blog_id );
		oec_cf_purge_formacion_data( $url );
		restore_current_blog();
	} else {
		oec_cf_purge_formacion_data( $url );
	}
	$alt = str_ends_with( $url, '/' ) ? rtrim( $url, '/' ) : $url . '/';
	return oec_cf_purge_urls( [ $url, $alt ] );
}

/* ── 6. Barra de administración ──────────────────────────────── */

add_action( 'admin_bar_menu', function ( WP_Admin_Bar $bar ): void {
	if ( ! current_user_can( 'edit_posts' ) ) {
		return;
	}
	$last  = get_site_option( 'oec_cf_last' );
	$back  = rawurlencode( remove_query_arg( [ 'oec_cf', 'oec_cf_msg' ], ( is_ssl() ? 'https://' : 'http://' ) . ( $_SERVER['HTTP_HOST'] ?? '' ) . ( $_SERVER['REQUEST_URI'] ?? '/' ) ) );
	$link  = fn( string $scope, string $url = '' ) => wp_nonce_url( admin_url( 'admin-post.php?action=oec_cf_purge&scope=' . $scope . '&back=' . $back . ( $url ? '&url=' . rawurlencode( $url ) : '' ) ), 'oec_cf_purge' );

	$bar->add_node( [ 'id' => 'oec-cf', 'title' => '⚡ ' . __( 'Caché', 'oec-theme' ), 'href' => false ] );
	if ( ! is_admin() ) {
		$bar->add_node( [ 'parent' => 'oec-cf', 'id' => 'oec-cf-page', 'title' => __( 'Borrar esta página', 'oec-theme' ), 'href' => $link( 'page', rawurldecode( $back ) ) ] );
	}
	if ( current_user_can( 'manage_options' ) ) {
		$bar->add_node( [
			'parent' => 'oec-cf',
			'id'     => 'oec-cf-all',
			'title'  => __( 'Borrar todas las páginas', 'oec-theme' ),
			'href'   => $link( 'all' ),
			'meta'   => [ 'onclick' => "return confirm('" . esc_js( __( '¿Borrar la caché de todas las páginas? Las imágenes no se borran. Las próximas visitas van a cargar un poco más lento hasta que se vuelva a llenar.', 'oec-theme' ) ) . "');" ],
		] );
		$bar->add_node( [
			'parent' => 'oec-cf',
			'id'     => 'oec-cf-everything',
			'title'  => __( 'Borrar todo (también las imágenes)', 'oec-theme' ),
			'href'   => $link( 'everything' ),
			'meta'   => [ 'onclick' => "return confirm('" . esc_js( __( '¿Borrar TODO, también las imágenes? El servidor va a tener que entregar de nuevo todas las imágenes y puede sobrecargarse. Casi siempre alcanza con «Borrar todas las páginas».', 'oec-theme' ) ) . "');" ],
		] );
	}
	$estado = ! oec_cf_configured()
		? __( 'Sin configurar (wp-config.php)', 'oec-theme' )
		: ( $last ? sprintf( '%s %s · %s', $last['ok'] ? '✓' : '✗', sprintf( __( 'hace %s', 'oec-theme' ), human_time_diff( $last['time'] ) ), $last['detalle'] ) : __( 'Sin borrados todavía', 'oec-theme' ) );
	$bar->add_node( [ 'parent' => 'oec-cf', 'id' => 'oec-cf-last', 'title' => esc_html( $estado ), 'href' => false ] );
}, 90 );

add_action( 'admin_post_oec_cf_purge', function (): void {
	check_admin_referer( 'oec_cf_purge' );
	$scope = sanitize_key( $_GET['scope'] ?? '' );
	if ( ! current_user_can( in_array( $scope, [ 'all', 'everything' ], true ) ? 'manage_options' : 'edit_posts' ) ) {
		wp_die( esc_html__( 'No tenés permiso para borrar la caché.', 'oec-theme' ), 403 );
	}
	$url    = esc_url_raw( wp_unslash( $_GET['url'] ?? '' ) );
	$result = match ( $scope ) {
		'all'        => oec_cf_purge_pages(),
		'everything' => oec_cf_purge_everything(),
		default      => oec_cf_purge_page( $url ),
	};
	$back   = wp_validate_redirect( esc_url_raw( wp_unslash( $_GET['back'] ?? '' ) ), admin_url() );
	// El detalle del error no viaja en la URL: textos como "wp-config.php"
	// en la query disparan el firewall de Cloudflare ("you have been
	// blocked"). Se guarda un minuto para el usuario y la URL lleva solo el estado.
	if ( is_wp_error( $result ) ) {
		set_transient( 'oec_cf_msg_' . get_current_user_id(), $result->get_error_message(), MINUTE_IN_SECONDS );
	}
	wp_safe_redirect( add_query_arg( 'oec_cf', true === $result ? 'ok' : 'error', $back ) );
	exit;
} );

// Aviso del resultado (solo usuarios logueados: esas páginas no se cachean).
$oec_cf_notice = function (): void {
	$estado = sanitize_key( $_GET['oec_cf'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
	if ( ! $estado || ! is_user_logged_in() ) {
		return;
	}
	$msg = 'ok' === $estado
		? __( 'Caché borrada en Cloudflare. Los cambios ya se ven (en tu navegador puede tardar hasta 5 minutos: recargá con Ctrl+F5 / Cmd+Shift+R).', 'oec-theme' )
		: __( 'No se pudo borrar la caché: ', 'oec-theme' ) . (string) get_transient( 'oec_cf_msg_' . get_current_user_id() );
	printf(
		'<div class="notice notice-%1$s is-dismissible oec-cf-notice" style="%2$s"><p>%3$s</p></div>',
		'ok' === $estado ? 'success' : 'error',
		is_admin() ? '' : 'position:fixed;bottom:16px;left:16px;right:16px;max-width:560px;z-index:99999;padding:12px 16px;border-radius:8px;background:' . ( 'ok' === $estado ? '#ecfdf5;color:#065f46' : '#fef2f2;color:#991b1b' ) . ';box-shadow:0 8px 24px rgba(0,0,0,.15);font:14px/1.4 system-ui,sans-serif',
		esc_html( $msg )
	);
};
add_action( 'admin_notices', $oec_cf_notice );
add_action( 'wp_footer', $oec_cf_notice );
unset( $oec_cf_notice );

/* ── 7. /purge-cache.php?url=… (botón de los cargadores en el campus) ── */

/**
 * Misma URL que el script del sitio viejo, así el botón del campus sigue
 * funcionando sin cambios. No pide usuario (como antes), pero solo acepta
 * URLs de este sitio y tiene límites: la misma URL una vez cada 15 s y
 * 60 pedidos por hora por IP.
 *
 * Nginx/Apache responden 404 a un .php que no existe antes de llegar a
 * WordPress, así que en la raíz del sitio va tools/purge-cache.php (dos
 * líneas que cargan WordPress y llaman a esta función):
 *   cp wp-content/themes/oec-wp-theme/tools/purge-cache.php ./purge-cache.php
 */
function oec_cf_purge_endpoint(): void {
	nocache_headers();
	header( 'Content-Type: text/html; charset=UTF-8' );
	header( 'X-Robots-Tag: noindex' );

	$lineas = [];
	$valida = false;
	$url    = esc_url_raw( wp_unslash( $_GET['url'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
	$parts  = wp_parse_url( $url );
	$host   = get_network()->domain;
	$ip     = preg_replace( '/[^0-9a-f:.]/i', '', (string) ( $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '' ) );

	if ( ! $url || empty( $parts['host'] ) || ! in_array( $parts['host'], array_unique( [ $host, 'g-se.com', 'nuevo.g-se.com' ] ), true ) ) {
		$lineas[] = '❌ ' . esc_html__( 'Indicá una URL de este sitio con el parámetro ?url=', 'oec-theme' );
	} else {
		$valida = true;
		$url    = 'https://' . $host . ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
		$ip_key  = 'oec_cf_ip_' . md5( $ip );
		$url_key = 'oec_cf_url_' . md5( $url );
		$hits    = (int) get_site_transient( $ip_key );
		if ( $hits >= 60 ) {
			$lineas[] = '❌ ' . esc_html__( 'Demasiados pedidos. Probá de nuevo en un rato.', 'oec-theme' );
		} elseif ( get_site_transient( $url_key ) ) {
			$lineas[] = '✅ ' . esc_html__( 'Esta página se acaba de borrar hace unos segundos.', 'oec-theme' );
		} else {
			set_site_transient( $ip_key, $hits + 1, HOUR_IN_SECONDS );
			set_site_transient( $url_key, 1, 15 );
			$es_ficha = (bool) preg_match( '/t-[a-zA-Z0-9]{14}/', $url );
			$result   = oec_cf_purge_page( $url );
			if ( $es_ficha ) {
				$lineas[] = '✅ ' . esc_html__( 'Datos de la formación (se vuelven a pedir a la API)', 'oec-theme' );
			}
			$lineas[] = true === $result
				? '✅ Cloudflare'
				: '❌ Cloudflare: ' . esc_html( $result->get_error_message() );
		}
	}

	printf(
		'<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>%1$s</title><body style="font:16px/1.6 system-ui,sans-serif;max-width:640px;margin:40px auto;padding:0 18px"><h1 style="font-size:20px">%1$s</h1><p>%2$s</p>%3$s</body>',
		esc_html__( 'Borrar caché', 'oec-theme' ),
		implode( '<br>', $lineas ),
		$valida ? '<p><b>' . esc_html__( 'Revisar cambios:', 'oec-theme' ) . '</b> <a href="' . esc_url( $url ) . '">' . esc_html( $url ) . '</a></p>' : ''
	);
	exit;
}

/* ── 8. Precalentado: volver a llenar Cloudflare antes que las visitas ──
   La home, los listados y las fichas vencen a medianoche y no se sirven
   vencidas (ver oec_cf_cache_control()): la primera visita de cada una
   esperaba que el servidor la armara (~1,5 s una ficha, contra ~0,1 s
   desde Cloudflare). Pasada la medianoche (cada dominio a su minuto, entre
   las 00:02 y las 00:31), después de sincronizar el catálogo y después de
   borrar todas las páginas, el sitio se pide a sí mismo esas páginas a través
   de Cloudflare, de a una (las fichas consultan la API), con una pausa
   igual a lo que tardó cada una y en tandas de ~50 s por pasada del cron. Solo en producción, en el sitio
   de configuración (/es) y con Cloudflare configurado.
   Con "Tiered Cache" activado en Cloudflare, lo que se llena desde acá
   sirve para todos sus centros de datos, no solo para el más cercano. */

const OEC_CF_WARM_OPTION = 'oec_cf_warm';

/** Páginas con listados y landings (las mismas que borra la sincronización, más artículos). */
const OEC_CF_WARM_PAGES = [ 'formaciones', 'docentes', 'organizaciones', 'articulos', 'especiales', 'links' ];

function oec_cf_warm_enabled(): bool {
	return oec_cf_configured() && 'production' === wp_get_environment_type() && oec_is_config_site();
}

/** Home, listados, landings y fichas abiertas de este sitio. */
function oec_cf_warm_urls(): array {
	$urls = [ home_url( '/' ) ];
	foreach ( OEC_CF_WARM_PAGES as $slug ) {
		$page = get_page_by_path( $slug );
		if ( $page ) {
			$urls[] = get_permalink( $page );
			foreach ( get_pages( [ 'child_of' => $page->ID ] ) as $child ) {
				$urls[] = get_permalink( $child );
			}
		}
	}
	if ( class_exists( 'OEC_AI_Catalog' ) ) {
		foreach ( OEC_AI_Catalog::get_listing() as $r ) {
			if ( ! empty( $r['open'] ) && ! oec_formation_is_external( $r ) ) {
				$urls[] = oec_formation_url( $r );
			}
		}
	}
	return array_values( array_unique( array_filter( $urls, 'is_string' ) ) );
}

/** Precalentar en un par de minutos (después de que salga el borrado de este pedido). */
function oec_cf_warm_soon( string $motivo ): void {
	// El tema y el plugin se actualizan desde la administración de la red, que
	// corre como el sitio raíz: el borrado sale igual (es toda la zona), y el
	// precalentado se agenda en el sitio de configuración, que es el que lo corre.
	$cambia = is_multisite() && ! oec_is_config_site();
	if ( $cambia ) {
		switch_to_blog( oec_config_blog_id() );
	}
	if ( oec_cf_warm_enabled() && ! wp_next_scheduled( 'oec_cf_warm_start', [ $motivo ] ) ) {
		wp_schedule_single_event( time() + 2 * MINUTE_IN_SECONDS, 'oec_cf_warm_start', [ $motivo ] );
	}
	if ( $cambia ) {
		restore_current_blog();
	}
}

// Todas las noches entre las 00:02 y las 00:31 (hora del sitio): cada dominio
// a su minuto, para que G-SE y las comunidades, que comparten servidor, no
// precalienten a la vez.
add_action( 'init', function (): void {
	if ( ! oec_cf_warm_enabled() ) {
		return;
	}
	$minuto = ( 2 + crc32( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) % 30 ) * MINUTE_IN_SECONDS;
	$hoy    = ( new DateTimeImmutable( 'today', wp_timezone() ) )->getTimestamp() + $minuto;
	$manana = ( new DateTimeImmutable( 'tomorrow', wp_timezone() ) )->getTimestamp() + $minuto;
	$next   = wp_next_scheduled( 'oec_cf_warm_start', [ 'noche' ] );
	if ( $next && $next !== $hoy && $next !== $manana ) { // agendado a otra hora (versión anterior: 00:02)
		wp_unschedule_event( $next, 'oec_cf_warm_start', [ 'noche' ] );
		$next = false;
	}
	if ( ! $next ) {
		wp_schedule_single_event( $hoy > time() ? $hoy : $manana, 'oec_cf_warm_start', [ 'noche' ] );
	}
} );
add_action( 'oec_ai_catalog_synced', fn() => oec_cf_warm_soon( 'catalogo' ) );

add_action( 'oec_cf_warm_start', function ( string $motivo = '' ): void {
	if ( ! oec_cf_warm_enabled() ) {
		return;
	}
	update_option( OEC_CF_WARM_OPTION, [
		'motivo'   => $motivo,
		'inicio'   => time(),
		'fin'      => 0,
		'pending'  => oec_cf_warm_urls(),
		'llenadas' => 0,
		'estaban'  => 0,
		'errores'  => [],
	], false );
	wp_clear_scheduled_hook( 'oec_cf_warm_batch' );
	do_action( 'oec_cf_warm_batch' );
} );

add_action( 'oec_cf_warm_batch', function (): void {
	$s = get_option( OEC_CF_WARM_OPTION );
	if ( ! is_array( $s ) || empty( $s['pending'] ) ) {
		return;
	}
	$hasta = time() + 50;
	while ( $s['pending'] && time() < $hasta ) {
		$url = array_shift( $s['pending'] );
		$t0  = microtime( true );
		$res = wp_remote_get( $url, [
			'timeout'     => 30,
			'redirection' => 0,
			'user-agent'  => 'Mozilla/5.0 (compatible; OEC-Cache-Warmer/1.0; +' . home_url( '/' ) . ')',
		] );
		$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
		if ( 200 === $code ) {
			'HIT' === strtoupper( (string) wp_remote_retrieve_header( $res, 'cf-cache-status' ) ) ? $s['estaban']++ : $s['llenadas']++;
		} elseif ( count( $s['errores'] ) < 20 ) {
			$s['errores'][] = ( $code ?: $res->get_error_message() ) . ' ' . $url;
		}
		// Pausa igual a lo que tardó (mín. 1 s): el servidor arma como mucho una
		// página cada dos tiempos y le deja lugar a las visitas y a los otros sitios.
		usleep( (int) ( 1e6 * min( 10, max( 1, microtime( true ) - $t0 ) ) ) );
	}
	$s['fin'] = $s['pending'] ? 0 : time();
	update_option( OEC_CF_WARM_OPTION, $s, false );
	if ( $s['pending'] ) {
		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'oec_cf_warm_batch' );
	}
} );

// Estado en la barra de administración, debajo del último borrado.
add_action( 'admin_bar_menu', function ( WP_Admin_Bar $bar ): void {
	if ( ! current_user_can( 'edit_posts' ) || ! oec_cf_warm_enabled() || ! $bar->get_node( 'oec-cf' ) ) {
		return;
	}
	$s = get_option( OEC_CF_WARM_OPTION );
	if ( ! is_array( $s ) ) {
		$txt = __( 'Precalentado: todavía no corrió', 'oec-theme' );
	} elseif ( ! $s['fin'] ) {
		$txt = sprintf( __( 'Precalentado en curso: faltan %d páginas', 'oec-theme' ), count( $s['pending'] ) );
	} else {
		$txt = sprintf(
			__( 'Precalentado hace %1$s: %2$d páginas (%3$d ya estaban), %4$d errores', 'oec-theme' ),
			human_time_diff( $s['fin'] ),
			$s['llenadas'] + $s['estaban'],
			$s['estaban'],
			count( $s['errores'] )
		);
	}
	$bar->add_node( [ 'parent' => 'oec-cf', 'id' => 'oec-cf-warm', 'title' => esc_html( $txt ), 'href' => false, 'meta' => [ 'title' => implode( "\n", (array) ( $s['errores'] ?? [] ) ) ] ] );
}, 91 );

// Por si el servidor sí deja pasar /purge-cache.php a WordPress.
add_action( 'parse_request', function (): void {
	if ( '/purge-cache.php' === (string) wp_parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH ) ) {
		oec_cf_purge_endpoint();
	}
}, 0 );

/* ── Rutas REST públicas del tema: sin nonce ─────────────────────
   Las páginas guardadas en Cloudflare llevan incrustado el nonce de
   WordPress, que vence a las 12–24 h y además depende del usuario: una
   copia vieja (o un visitante con sesión iniciada viendo la copia
   anónima) manda un nonce inválido y la REST API responde 403
   "rest_cookie_invalid_nonce" — el chat IA mostraba "error de conexión"
   y el widget de créditos fallaba. Todas las rutas oec/v1 son públicas
   (permission_callback __return_true) y no usan al usuario logueado:
   se atienden como visitante anónimo, sin mirar el nonce. Va antes del
   chequeo de cookies del núcleo (prioridad 100). */
add_filter( 'rest_authentication_errors', function ( $result ) {
	if ( ! empty( $result ) ) {
		return $result;
	}
	$route = (string) ( $GLOBALS['wp']->query_vars['rest_route'] ?? '' );
	if ( str_starts_with( $route, '/oec/v1/' ) ) {
		wp_set_current_user( 0 );
		return true;
	}
	return $result;
}, 90 );
