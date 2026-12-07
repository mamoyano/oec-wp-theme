<?php
defined( 'ABSPATH' ) || exit;

/* ============================================================
   BUNNY — clases abiertas cargadas a mano (Tema OEC → Clases)

   Bunny Stream no tiene categorías ni tags como Vimeo, así que la lista
   se arma en el admin: por cada clase, el video de Bunny (su ID o el
   link de embed), dónde va (home y/o temáticas), título, descripción y
   link a la formación. [oec-clases] usa esta lista antes que Vimeo y que
   la lista [oec-clase] escrita en la página.

   - Miniatura, duración y fecha: al guardar se leen de la página de
     embed del video (iframe.mediadelivery.net/embed/{biblioteca}/{id}),
     que trae su JSON-LD VideoObject. No hace falta API key ni hostname
     del CDN, y sirve para cualquier biblioteca.
   - La miniatura se copia a uploads/oec-clases/: el CDN de Bunny responde
     403 a quien pide sin Referer (Google al leer el JSON-LD, por ejemplo).
   - Orden: al azar, pero fijo — se sortea con una semilla guardada
     ("Sortear de nuevo" la cambia), así la página cacheada y el JSON-LD
     VideoObject coinciden con lo que se ve (como hacía Vimeo).
   - Home: las clases marcadas "Home"; si no hay ninguna, todas.
   - Al guardar se borra de Cloudflare el home y las landings.
   ============================================================ */

const OEC_BUNNY_OPTION = 'oec_bunny';
// Dominio autorizado en las bibliotecas de Bunny (para leer los datos del video).
const OEC_BUNNY_REFERER = 'https://g-se.com/';

function oec_bunny_opts(): array {
	return wp_parse_args( (array) get_option( OEC_BUNNY_OPTION, [] ), [
		'library' => '',  // ID de biblioteca por defecto (para clases cargadas solo con el ID)
		'seed'    => 1,
		'clases'  => [],
		'updated' => 0,
		'errors'  => [],
	] );
}

/** Lugares donde puede ir una clase: el home y las temáticas de las landings. */
function oec_bunny_lugares(): array {
	$out = [ 'home' => __( 'Home', 'oec-theme' ) ];
	if ( function_exists( 'oec_especiales_registradas' ) ) {
		foreach ( oec_especiales_registradas() as $e ) {
			if ( ! empty( $e['tematica'] ) ) {
				$out[ $e['tematica'] ] = $e['title'];
			}
		}
	}
	return $out;
}

/**
 * "https://iframe.mediadelivery.net/embed/12345/0a1b…" (o /play/, o
 * player.mediadelivery.net, o la URL de video.bunnycdn.com) → [library, guid].
 * Un GUID suelto → [library por defecto, guid].
 */
function oec_bunny_parse( string $v, string $lib_default = '' ): array {
	$v = trim( $v );
	if ( preg_match( '#/(?:embed|play)/(\d+)/([0-9a-f-]{36})#i', $v, $m ) || preg_match( '#library/(\d+)/videos?/([0-9a-f-]{36})#i', $v, $m ) ) {
		return [ $m[1], strtolower( $m[2] ) ];
	}
	if ( preg_match( '#([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})#i', $v, $m ) ) {
		return [ $lib_default, strtolower( $m[1] ) ];
	}
	return [ $lib_default, '' ];
}

/** Una clase limpia (de un form o de un JSON importado). */
function oec_bunny_clean( array $r, array $o, array $prev = [] ): array {
	$lugares = oec_bunny_lugares();
	$lib_in  = preg_replace( '/\D/', '', (string) ( $r['library'] ?? $r['bunny_library_id'] ?? '' ) );
	[ $lib, $guid ] = oec_bunny_parse( (string) ( $r['video'] ?? $r['bunny_video_id'] ?? '' ), $lib_in ?: (string) $o['library'] );
	$donde = array_values( array_intersect( array_map( 'sanitize_key', (array) ( $r['donde'] ?? $r['aparece_en'] ?? [] ) ), array_keys( $lugares ) ) );
	$min   = (float) str_replace( ',', '.', (string) ( $r['minutos'] ?? '' ) );
	$c     = [
		'video'   => $guid,
		'library' => $lib_in ?: $lib,
		'title'   => sanitize_text_field( $r['title'] ?? $r['titulo'] ?? '' ),
		'desc'    => sanitize_textarea_field( $r['desc'] ?? $r['descripcion'] ?? '' ),
		'link'    => esc_url_raw( trim( (string) ( $r['link'] ?? $r['link_formacion'] ?? '' ) ) ),
		'donde'   => $donde,
		'minutos' => $min > 0 ? $min : '',
		'vimeo'   => preg_replace( '/\D/', '', (string) ( $r['vimeo'] ?? $r['vimeo_id'] ?? '' ) ),
		'meta'    => [],
	];
	// Datos traídos de Bunny la vez anterior: se conservan si es el mismo video.
	if ( $guid && ( $prev['video'] ?? '' ) === $guid ) {
		$c['meta'] = (array) ( $prev['meta'] ?? [] );
	}
	return $c;
}

/**
 * Lee de la página de embed de cada video (en paralelo) título, duración,
 * fecha y miniatura, y copia la miniatura a uploads. Devuelve las clases
 * con 'meta' actualizado y los avisos (uno por video que no se pudo leer;
 * esos conservan los datos de la vez anterior).
 */
function oec_bunny_fetch_meta( array $clases ): array {
	$errors = [];
	$reqs   = [];
	$ref    = home_url( '/' ); // el CDN de Bunny pide Referer
	foreach ( $clases as $i => $c ) {
		if ( $c['video'] && $c['library'] ) {
			$reqs[ $i ] = [
				'url'     => oec_bunny_embed_url( $c ),
				'type'    => 'GET',
				'headers' => [ 'Referer' => $ref ],
				'options' => [ 'timeout' => 12 ],
			];
		}
	}
	if ( ! $reqs ) {
		return [ $clases, $errors ];
	}
	$class = class_exists( '\WpOrg\Requests\Requests' ) ? '\WpOrg\Requests\Requests' : 'Requests';
	try {
		$responses = $class::request_multiple( $reqs );
		// Una biblioteca con "dominios permitidos" responde una página de
		// error (con 200) a cualquier otro dominio: este sitio puede no
		// estar en la lista (una comunidad, el sitio local). Esos se
		// reintentan como si fuera g-se.com, que siempre está.
		$retry = [];
		foreach ( $reqs as $i => $req ) {
			$r = $responses[ $i ] ?? null;
			if ( ! ( $r && ! ( $r instanceof \Throwable ) && ! empty( $r->success ) && oec_bunny_videoobject( (string) $r->body ) ) ) {
				$retry[ $i ] = [ 'headers' => [ 'Referer' => OEC_BUNNY_REFERER ] ] + $req;
			}
		}
		if ( $retry && untrailingslashit( $ref ) !== untrailingslashit( OEC_BUNNY_REFERER ) ) {
			$ref = OEC_BUNNY_REFERER; // las miniaturas, con el mismo
			foreach ( $class::request_multiple( $retry ) as $i => $r ) {
				$responses[ $i ] = $r;
			}
		}
	} catch ( \Throwable $e ) {
		return [ $clases, [ 'Bunny: ' . $e->getMessage() ] ];
	}

	$thumbs = [];
	foreach ( array_keys( $reqs ) as $i ) {
		$r    = $responses[ $i ] ?? null;
		$ok   = $r && ! ( $r instanceof \Throwable ) && ! empty( $r->success );
		$vo   = $ok ? oec_bunny_videoobject( (string) $r->body ) : null;
		$name = $clases[ $i ]['title'] ?: $clases[ $i ]['video'];
		if ( ! $vo ) {
			$code     = ( $r && ! ( $r instanceof \Throwable ) ) ? (int) $r->status_code : 0;
			$errors[] = sprintf( '«%s»: no se pudieron leer los datos del video en Bunny%s. Revisá el ID y la biblioteca.', $name, $code ? " (HTTP $code)" : '' );
			continue;
		}
		$prev                 = (array) $clases[ $i ]['meta'];
		$clases[ $i ]['meta'] = [
			// Bunny guarda el título con el origen de la migración delante: "[vimeo:123] …", "[ev:14939] …".
			'title'        => trim( (string) preg_replace( '/^\s*\[[a-z]+:\d+\]\s*/i', '', html_entity_decode( (string) ( $vo['name'] ?? '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ),
			'duration'     => oec_bunny_iso_duration( (string) ( $vo['duration'] ?? '' ) ),
			'date'         => (string) ( $vo['uploadDate'] ?? '' ),
			'thumb_remote' => esc_url_raw( (string) ( $vo['thumbnailUrl'] ?? '' ) ),
			'thumb'        => (string) ( $prev['thumb'] ?? '' ),
		];
		if ( ! $clases[ $i ]['meta']['duration'] ) {
			$errors[] = sprintf( '«%s»: Bunny todavía no informa la duración (¿se está procesando?).', $name );
		}
		if ( $clases[ $i ]['meta']['thumb_remote'] ) {
			$thumbs[ $i ] = [
				'url'     => $clases[ $i ]['meta']['thumb_remote'],
				'type'    => 'GET',
				'headers' => [ 'Referer' => $ref ],
				'options' => [ 'timeout' => 15 ],
			];
		}
	}

	// Miniaturas a uploads/oec-clases/{id}.jpg (se reemplazan en cada guardado).
	if ( $thumbs ) {
		$up  = wp_upload_dir();
		$dir = trailingslashit( $up['basedir'] ) . 'oec-clases';
		wp_mkdir_p( $dir );
		try {
			$responses = $class::request_multiple( $thumbs );
		} catch ( \Throwable $e ) {
			$responses = [];
		}
		foreach ( array_keys( $thumbs ) as $i ) {
			$r  = $responses[ $i ] ?? null;
			$ok = $r && ! ( $r instanceof \Throwable ) && ! empty( $r->success ) && 0 === strpos( (string) ( $r->headers['content-type'] ?? '' ), 'image/' );
			if ( ! $ok ) {
				$errors[] = sprintf( '«%s»: no se pudo copiar la miniatura; se usa la de Bunny.', $clases[ $i ]['title'] ?: $clases[ $i ]['video'] );
				continue;
			}
			$file = sanitize_file_name( $clases[ $i ]['video'] ) . '.jpg';
			if ( false !== file_put_contents( $dir . '/' . $file, $r->body ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
				// ?v= cambia con la imagen: si en Bunny eligen otra miniatura, no queda la vieja en caché.
				$clases[ $i ]['meta']['thumb'] = trailingslashit( $up['baseurl'] ) . 'oec-clases/' . $file . '?v=' . substr( md5( $r->body ), 0, 8 );
			}
		}
	}
	return [ $clases, $errors ];
}

/** El VideoObject del JSON-LD de la página de embed de Bunny (o null). */
function oec_bunny_videoobject( string $html ): ?array {
	if ( ! preg_match_all( '#<script[^>]+application/ld\+json[^>]*>(.*?)</script>#is', $html, $m ) ) {
		return null;
	}
	foreach ( $m[1] as $json ) {
		$d = json_decode( trim( $json ), true );
		if ( is_array( $d ) && 'VideoObject' === ( $d['@type'] ?? '' ) ) {
			return $d;
		}
	}
	return null;
}

/** "PT1H19M5S" → 4745. */
function oec_bunny_iso_duration( string $d ): int {
	if ( ! preg_match( '/^P(?:\d+D)?T?(?:(\d+)H)?(?:(\d+)M)?(?:([\d.]+)S)?$/i', trim( $d ), $m ) ) {
		return 0;
	}
	return (int) ( $m[1] ?? 0 ) * 3600 + (int) ( $m[2] ?? 0 ) * 60 + (int) round( (float) ( $m[3] ?? 0 ) );
}

function oec_bunny_embed_url( array $c ): string {
	return 'https://iframe.mediadelivery.net/embed/' . rawurlencode( $c['library'] ) . '/' . rawurlencode( $c['video'] );
}

/** Miniatura de una clase: la copia local o, si no hay, la de Bunny. */
function oec_bunny_thumb( array $c ): string {
	return $c['video'] ? (string) ( ( $c['meta']['thumb'] ?? '' ) ?: ( $c['meta']['thumb_remote'] ?? '' ) ) : '';
}

/** Duración en segundos: la cargada a mano manda sobre la de Bunny. */
function oec_bunny_duration( array $c ): int {
	return $c['minutos'] ? (int) round( (float) $c['minutos'] * 60 ) : (int) ( $c['meta']['duration'] ?? 0 );
}

/**
 * Clases listas para [oec-clases] en un lugar ('' o 'home' = el home),
 * en el orden sorteado. Solo las que tienen video, miniatura y duración.
 */
function oec_bunny_videos( string $lugar = '' ): array {
	$o      = oec_bunny_opts();
	$lugar  = '' === $lugar ? 'home' : $lugar;
	$listas = array_values( array_filter( (array) $o['clases'], fn( $c ) => $c['video'] && $c['library'] && oec_bunny_thumb( $c ) && oec_bunny_duration( $c ) ) );
	$aca    = array_values( array_filter( $listas, fn( $c ) => in_array( $lugar, (array) $c['donde'], true ) ) );
	if ( ! $aca && 'home' === $lugar && ! array_filter( $listas, fn( $c ) => in_array( 'home', (array) $c['donde'], true ) ) ) {
		$aca = $listas; // nadie marcó "Home": van todas
	}
	// Orden al azar pero fijo: el mismo para todos hasta "Sortear de nuevo".
	usort( $aca, fn( $a, $b ) => strcmp( md5( $o['seed'] . $a['video'] ), md5( $o['seed'] . $b['video'] ) ) );

	return array_map( function ( $c ) {
		$item = [
			'id'          => $c['video'],
			'embed'       => oec_bunny_embed_url( $c ),
			'title'       => $c['title'] ?: (string) ( $c['meta']['title'] ?? '' ),
			'description' => $c['desc'],
			'more'        => '',
			'thumb'       => oec_bunny_thumb( $c ),
			'duration'    => oec_bunny_duration( $c ),
			'date'        => (string) ( $c['meta']['date'] ?? '' ),
		];
		// Como con Vimeo: el nombre del curso en la descripción va enlazado
		// a su ficha; si no se reconoce, "Ver el curso" con el link cargado.
		$item['desc_html'] = function_exists( 'oec_vimeo_desc_html' )
			? oec_vimeo_desc_html( [ 'description' => $c['desc'], 'more' => $c['link'] ] )
			: esc_html( $c['desc'] ) . ( $c['link'] ? ' <a href="' . esc_url( $c['link'] ) . '">' . esc_html__( 'Ver el curso', 'oec-theme' ) . '</a>' : '' );
		return $item;
	}, $aca );
}

/** Las 10 clases que estaban en uso desde Vimeo (7/12/2026), ya con su video en Bunny, para precargar. */
function oec_bunny_precarga(): array {
	$f = 'https://g-se.com/es/formacion/';
	return [
		[ 'vimeo' => '1112754430', 'library' => '799767', 'video' => 'ede6a01f-e95a-4702-a552-2ebf6cd3c054', 'donde' => [ 'nutricion-deportiva' ], 'title' => 'Clase Introductoria de Francis Holway', 'desc' => 'Clase introductoria de Francis Holway en su Curso de Nutrición Deportiva. En unos minutos puedes saber si esta formación se ajusta a tus necesidades.', 'link' => $f . 'curso-nutricion-deportiva-55-t-Q60b7dc4276ec8' ],
		[ 'vimeo' => '1188973337', 'library' => '799767', 'video' => '06b7d957-858d-4445-9388-6912d77338e4', 'donde' => [ 'nutricion-deportiva' ], 'title' => 'Hidratación deportiva basada en evidencia', 'desc' => 'Clase de la Mtra. Lourdes Mayol, nutrióloga especializada en deporte con maestría en Ciencias del Movimiento Humano y ex asesora científica del Gatorade Sports Science Institute durante 22 años. Pertenece al Posgrado en Hidratación Deportiva Basada en Evidencia.', 'link' => $f . 'posgrado-hidratacion-deportiva-basada-evidencia-t-Z699279195a4fb' ],
		[ 'vimeo' => '1181342812', 'library' => '799767', 'video' => 'c3bd697a-3a93-4c0b-8d57-0ea2070c1c31', 'donde' => [ 'home', 'nutricion-deportiva' ], 'title' => 'Nutrición deportiva en el fútbol', 'desc' => 'Generalidades de la nutrición deportiva aplicada al fútbol. Presentación y primera clase del Curso de Nutrición Aplicada al Fútbol.', 'link' => $f . 'curso-nutricion-aplicada-futbol-t-L67dc5d2017f31' ],
		[ 'vimeo' => '1230154060', 'library' => '799767', 'video' => '54d6072b-7061-4791-b9cd-51e54a2f905b', 'donde' => [ 'home', 'nutricion-deportiva' ], 'title' => '¿Qué suplementos funcionan de verdad y cuáles no?', 'desc' => 'Clase directa y práctica del famoso curso de Salvador Vargas Molina: Curso Intensivo Recomposición Corporal Basada en la Evidencia Científica.', 'link' => $f . 'curso-recomposicion-corporal-basada-evidencia-cientifica-t-L6a4bad8744796' ],
		[ 'vimeo' => '1234505526', 'library' => '799767', 'video' => 'b023d57e-ee2a-453a-b568-989b43fed081', 'donde' => [ 'home', 'nutricion-deportiva', 'fuerza' ], 'title' => 'Nutrición Aplicada al Fisicoculturismo', 'desc' => 'Grasas, carbohidratos, distribución de macronutrientes y construcción de estrategias de planes de alimentación. Clase número 13 de la Certificación de Preparador para Fisicoculturismo y Fitness.', 'link' => $f . 'certificacion-preparador-fisicoculturismo-fitness-85-t-167a64134654b4' ],
		[ 'vimeo' => '1217742682', 'library' => '799767', 'video' => 'dd519438-bb58-4e2d-a9ce-d27c6ee13b64', 'donde' => [ 'home', 'fuerza' ], 'title' => 'Clase magistral de Ariel Couceiro', 'desc' => 'Sentadillas: evaluación biomecánica, técnica y progresión individualizada. Movilidad de cadera y variables antropométricas. Pertenece al genial Certificado en Entrenamiento Inteligente: De la Funcionalidad al Rendimiento.', 'link' => $f . 'certificado-entrenamiento-inteligente-funcionalidad-rendimiento-t-q6a0f83fca4429' ],
		[ 'vimeo' => '1193788608', 'library' => '799767', 'video' => 'f62196bb-b7b7-4f1b-9dcd-c17fc2710a75', 'donde' => [ 'home', 'fuerza' ], 'title' => 'Clase de Horacio Anselmi: Fuerza de la A a la Z', 'desc' => 'El levantamiento de pesas: características técnicas, metodología de la enseñanza y normativas básicas de planificación. Una de las tantas clases del curso: Fuerza de la A a la Z.', 'link' => $f . 'curso-de-fuerza-de-horacio-anselmi-t-a693c64a5591a4' ],
		[ 'vimeo' => '1007096931', 'library' => '799767', 'video' => '45549906-2d99-4149-ba7a-5eb137dd889a', 'donde' => [ 'home', 'fuerza' ], 'title' => 'Clase de Salvador Vargas Molina: Hipertrofia tus Glúteos al Máximo Nivel', 'desc' => '¿Por qué entrenar glúteos? Salud, rendimiento y estética. Clase magistral en el Curso Intensivo: Hipertrofia tus Glúteos al Máximo Nivel.', 'link' => $f . 'curso-gluteos-t-e66842f15c779f' ],
		[ 'vimeo' => '1232118617', 'library' => '799767', 'video' => '894afb9f-87df-431a-96c9-630e36d55c60', 'donde' => [ 'fuerza' ], 'title' => 'Respondedores vs. No Respondedores: ¿Existe el músculo que NO crece?', 'desc' => 'Clase 3.2 - Nivel 3: Programación científica de la hipertrofia. Clase de Víctor García Casas, de Academia de Ciencias del Ejercicio para la Diplomatura en Prescripción de la Hipertrofia.', 'link' => $f . 'diplomatura-prescripcion-hipertrofia-t-66a95ea5168b43' ],
		[ 'vimeo' => '1227065883', 'library' => '805534', 'video' => 'ab4f5280-f772-42b5-a95d-c27f1f9adb4b', 'donde' => [ 'home' ], 'title' => 'Variables de planificación para la intervención desde el ejercicio físico', 'desc' => 'Concretamente, vamos a ver ahora la anamnesis y valoraciones en consulta. Lo que existe se puede medir, lo que se mide, se puede valorar, lo que se valora se puede programar, y lo que se programa, se puede mejorar. Felipe Isidro en Diseño de Programas de Ejercicio Físico en Personas con Patologías.', 'link' => $f . 'prescripcion-ejercicio-fisico-entornos-patologicos-t-66a858474ac9f2' ],
	];
}

/** Cloudflare: el home y las landings muestran las clases. */
function oec_bunny_purge(): void {
	if ( ! function_exists( 'oec_cf_queue' ) ) {
		return;
	}
	$urls = [ home_url( '/' ) ];
	foreach ( function_exists( 'oec_especiales_registradas' ) ? oec_especiales_registradas() : [] as $e ) {
		$urls[] = untrailingslashit( (string) $e['url'] );
		$urls[] = trailingslashit( (string) $e['url'] );
	}
	oec_cf_queue( array_values( array_unique( $urls ) ) );
}

/* ── Guardar ── */
add_action( 'admin_post_oec_bunny_save', function (): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Sin permiso.', 'oec-theme' ) );
	}
	check_admin_referer( 'oec_bunny_save' );
	$o    = oec_bunny_opts();
	$raw  = wp_unslash( $_POST['oec_bunny'] ?? [] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	$what = sanitize_key( $_POST['oec_bunny_do'] ?? 'save' ); // phpcs:ignore WordPress.Security.NonceVerification

	$o['library'] = preg_replace( '/\D/', '', (string) ( $raw['library'] ?? '' ) );

	// Las clases del form, conservando los datos de Bunny ya traídos.
	$prev_by_video = [];
	foreach ( (array) $o['clases'] as $c ) {
		if ( $c['video'] ) {
			$prev_by_video[ $c['video'] ] = $c;
		}
	}
	$clases = [];
	foreach ( (array) ( $raw['clases'] ?? [] ) as $r ) {
		if ( ! is_array( $r ) ) {
			continue;
		}
		[ , $g ] = oec_bunny_parse( (string) ( $r['video'] ?? '' ) );
		$c       = oec_bunny_clean( $r, $o, $prev_by_video[ $g ] ?? [] );
		if ( $c['video'] || $c['title'] || $c['vimeo'] ) {
			$clases[] = $c;
		}
	}

	// Precargar las clases que venían de Vimeo (solo si la lista está vacía).
	if ( 'precargar' === $what && ! $clases ) {
		foreach ( oec_bunny_precarga() as $r ) {
			$clases[] = oec_bunny_clean( $r, $o );
		}
	}

	// Importar un JSON (el listado con los IDs de Bunny completados):
	// se cruza por ID de Vimeo o de Bunny; lo que no está, se agrega.
	$msg = 'saved';
	if ( 'importar' === $what ) {
		$json = json_decode( (string) wp_unslash( $_POST['oec_bunny_json'] ?? '' ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- se limpia campo por campo
		$json = is_array( $json ) && isset( $json['videos'] ) ? $json['videos'] : $json;
		if ( ! is_array( $json ) || ! $json ) {
			$msg = 'json';
		} else {
			foreach ( $json as $r ) {
				if ( ! is_array( $r ) ) {
					continue;
				}
				$n     = oec_bunny_clean( $r, $o );
				$found = false;
				foreach ( $clases as $i => $c ) {
					if ( ( $n['vimeo'] && $n['vimeo'] === $c['vimeo'] ) || ( $n['video'] && $n['video'] === $c['video'] ) ) {
						// Del JSON manda lo que trae; lo vacío no pisa lo cargado.
						foreach ( [ 'video', 'library', 'title', 'desc', 'link', 'minutos' ] as $k ) {
							if ( '' !== $n[ $k ] ) {
								$clases[ $i ][ $k ] = $n[ $k ];
							}
						}
						if ( $n['donde'] ) {
							$clases[ $i ]['donde'] = $n['donde'];
						}
						$found = true;
						break;
					}
				}
				if ( ! $found && ( $n['video'] || $n['title'] ) ) {
					$clases[] = $n;
				}
			}
			$msg = 'imported';
		}
	}

	// Sin biblioteca por defecto: la que más se usa en la lista.
	if ( '' === $o['library'] ) {
		$libs = array_count_values( array_filter( array_column( $clases, 'library' ) ) );
		arsort( $libs );
		$o['library'] = (string) ( array_key_first( $libs ) ?? '' );
	}

	if ( 'sortear' === $what ) {
		$o['seed'] = wp_rand( 2, PHP_INT_MAX );
		$msg       = 'shuffled';
	}

	[ $clases, $errors ] = oec_bunny_fetch_meta( $clases );
	$o['clases']  = $clases;
	$o['errors']  = $errors;
	$o['updated'] = time();
	update_option( OEC_BUNNY_OPTION, $o, false );
	oec_bunny_purge();

	wp_safe_redirect( add_query_arg( [ 'page' => 'oec-clases', 'oec_bunny_msg' => $msg ], admin_url( 'admin.php' ) ) );
	exit;
} );

/* ── Pantalla ── */
function oec_bunny_render_admin(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$o       = oec_bunny_opts();
	$lugares = oec_bunny_lugares();
	$msg     = sanitize_key( $_GET['oec_bunny_msg'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
	$clases  = (array) $o['clases'];
	$notices = [
		'saved'    => 'Clases guardadas. Se borró de Cloudflare la caché del home y las landings.',
		'imported' => 'JSON importado y guardado.',
		'shuffled' => 'Orden sorteado de nuevo y guardado.',
	];
	oec_page_inline_styles();
	?>
	<div class="wrap oec-settings-wrap oec-settings-wrap--wide">
		<h1><?php esc_html_e( 'Clases abiertas (Bunny)', 'oec-theme' ); ?></h1>
		<?php if ( isset( $notices[ $msg ] ) ) : ?><div class="notice notice-success is-dismissible"><p><?php echo esc_html( $notices[ $msg ] ); ?></p></div><?php endif; ?>
		<?php if ( 'json' === $msg ) : ?><div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'No se importó: el texto pegado no es un JSON válido (o está vacío). El resto se guardó.', 'oec-theme' ); ?></p></div><?php endif; ?>
		<?php if ( $o['errors'] ) : ?>
		<div class="notice notice-warning"><p><strong><?php esc_html_e( 'Avisos de Bunny:', 'oec-theme' ); ?></strong></p><ul style="list-style:disc;margin-left:1.5em"><?php foreach ( $o['errors'] as $e ) : ?><li><?php echo esc_html( $e ); ?></li><?php endforeach; ?></ul></div>
		<?php endif; ?>

		<p style="max-width:860px"><?php esc_html_e( 'Las clases del reproductor [oec-clases] del home y de las landings de temática. Cada página muestra hasta 7 de las marcadas para ella, en un orden al azar que queda fijo hasta "Sortear de nuevo". Si nadie está marcada "Home", el home muestra todas. Mientras una página no tenga clases acá, sigue con Vimeo o con la lista escrita en la página.', 'oec-theme' ); ?></p>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="oec-bunny-form">
			<input type="hidden" name="action" value="oec_bunny_save">
			<?php wp_nonce_field( 'oec_bunny_save' ); ?>

			<div class="oec-card" style="max-width:860px">
				<h2 style="margin-top:0"><?php esc_html_e( 'Biblioteca de Bunny Stream por defecto', 'oec-theme' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="oec-bunny-lib"><?php esc_html_e( 'ID de la biblioteca', 'oec-theme' ); ?></label></th>
						<td><input id="oec-bunny-lib" name="oec_bunny[library]" type="text" inputmode="numeric" class="regular-text" value="<?php echo esc_attr( $o['library'] ); ?>" placeholder="123456">
						<p class="description"><?php esc_html_e( 'Se usa para las clases cargadas solo con el ID del video. Una clase de otra biblioteca se carga con su link de embed (iframe.mediadelivery.net/embed/{biblioteca}/{video}). La miniatura, la duración y la fecha se leen solas de Bunny al guardar.', 'oec-theme' ); ?></p></td>
					</tr>
				</table>
			</div>

			<div class="oec-card">
				<h2 style="margin-top:0"><?php echo esc_html( sprintf( 'Clases (%d)', count( $clases ) ) ); ?></h2>
				<?php if ( ! $clases ) : ?>
				<p><?php esc_html_e( 'Todavía no hay clases. Podés precargar las 10 que venían de Vimeo, ya migradas a Bunny, con su título, descripción, link y temáticas.', 'oec-theme' ); ?></p>
				<p><button type="submit" name="oec_bunny_do" value="precargar" class="button"><?php esc_html_e( 'Precargar las 10 clases de Vimeo', 'oec-theme' ); ?></button></p>
				<?php endif; ?>

				<table class="widefat striped oec-bunny-table">
					<thead><tr>
						<th style="width:22%"><?php esc_html_e( 'Video de Bunny', 'oec-theme' ); ?></th>
						<th><?php esc_html_e( 'Título, descripción y link a la formación', 'oec-theme' ); ?></th>
						<th style="width:15%"><?php esc_html_e( 'Dónde va', 'oec-theme' ); ?></th>
						<th style="width:14%"><?php esc_html_e( 'Datos', 'oec-theme' ); ?></th>
						<th style="width:3%"></th>
					</tr></thead>
					<tbody id="oec-bunny-rows">
						<?php
						foreach ( $clases as $i => $c ) {
							oec_bunny_row( (string) $i, $c, $o, $lugares );
						}
						?>
					</tbody>
				</table>
				<template id="oec-bunny-tpl"><?php oec_bunny_row( '__i__', oec_bunny_clean( [], $o ), $o, $lugares ); ?></template>
				<p><button type="button" class="button" id="oec-bunny-add"><?php esc_html_e( '+ Agregar clase', 'oec-theme' ); ?></button></p>

				<p class="submit" style="display:flex;gap:.5rem;flex-wrap:wrap">
					<button type="submit" name="oec_bunny_do" value="save" class="button button-primary"><?php esc_html_e( 'Guardar clases', 'oec-theme' ); ?></button>
					<button type="submit" name="oec_bunny_do" value="sortear" class="button"><?php esc_html_e( 'Guardar y sortear de nuevo el orden', 'oec-theme' ); ?></button>
				</p>
				<?php if ( $o['updated'] ) : ?><p class="description"><?php echo esc_html( 'Último guardado: ' . wp_date( 'j/n/Y H:i', (int) $o['updated'] ) ); ?></p><?php endif; ?>
			</div>

			<div class="oec-card" style="max-width:860px">
				<h2 style="margin-top:0"><?php esc_html_e( 'Importar desde un JSON', 'oec-theme' ); ?></h2>
				<p><?php esc_html_e( 'Pegá el listado (el mismo formato de clases-vimeo-en-uso.json, con bunny_library_id y bunny_video_id completados). Se cruza por el ID de Vimeo o de Bunny: completa las clases que ya están y agrega las nuevas. Lo que venga vacío no pisa lo cargado.', 'oec-theme' ); ?></p>
				<textarea name="oec_bunny_json" rows="6" class="large-text code" placeholder='{"videos":[{"vimeo_id":"1112754430","bunny_library_id":"123456","bunny_video_id":"…"}]}'></textarea>
				<p><button type="submit" name="oec_bunny_do" value="importar" class="button"><?php esc_html_e( 'Importar y guardar', 'oec-theme' ); ?></button></p>
			</div>
		</form>
	</div>
	<style>
		.oec-bunny-table td { vertical-align: top; }
		.oec-bunny-table input[type=text], .oec-bunny-table input[type=url], .oec-bunny-table textarea { width: 100%; margin-bottom: 4px; }
		.oec-bunny-table .oec-bunny-donde label { display: block; margin-bottom: 2px; white-space: nowrap; }
		.oec-bunny-table img { display: block; width: 100%; max-width: 160px; aspect-ratio: 16/9; object-fit: cover; border-radius: 4px; background: #f0f0f1; margin-bottom: 4px; }
		.oec-bunny-table .oec-bunny-falta { color: #b32d2e; }
		.oec-bunny-table .oec-bunny-ok { color: #008a20; }
	</style>
	<script>
	( function () {
		const rows = document.getElementById( 'oec-bunny-rows' );
		const tpl  = document.getElementById( 'oec-bunny-tpl' );
		let n = rows.children.length + 1000;
		document.getElementById( 'oec-bunny-add' ).addEventListener( 'click', () => {
			const html = tpl.innerHTML.replace( /__i__/g, String( n++ ) );
			rows.insertAdjacentHTML( 'beforeend', html );
			rows.lastElementChild.querySelector( 'input' ).focus();
		} );
		rows.addEventListener( 'click', ( e ) => {
			const b = e.target.closest( '[data-bunny-del]' );
			if ( b && window.confirm( '¿Quitar esta clase de la lista? (Se aplica al guardar.)' ) ) b.closest( 'tr' ).remove();
		} );
	} )();
	</script>
	<?php
}

/** Una fila de la tabla de clases. */
function oec_bunny_row( string $i, array $c, array $o, array $lugares ): void {
	$name  = 'oec_bunny[clases][' . $i . ']';
	$thumb = oec_bunny_thumb( $c );
	$dur   = oec_bunny_duration( $c );
	$falta = [];
	if ( ! $c['video'] ) {
		$falta[] = 'falta el video de Bunny';
	} elseif ( ! $c['library'] ) {
		$falta[] = 'falta la biblioteca';
	}
	if ( $c['video'] && ! $thumb ) {
		$falta[] = 'sin miniatura (se lee de Bunny al guardar)';
	}
	if ( $c['video'] && ! $dur ) {
		$falta[] = 'sin duración: no se muestra hasta tenerla (se lee de Bunny al guardar, o cargá los minutos a mano)';
	}
	if ( ! $c['donde'] ) {
		$falta[] = 'no está en ninguna página (salvo el home si nadie marcó Home)';
	}
	$video_val = $c['video'] ? ( $c['library'] && $c['library'] !== $o['library'] ? oec_bunny_embed_url( $c ) : $c['video'] ) : '';
	?>
	<tr>
		<td>
			<input type="text" name="<?php echo esc_attr( $name ); ?>[video]" value="<?php echo esc_attr( $video_val ); ?>" placeholder="<?php esc_attr_e( 'ID del video o link de embed', 'oec-theme' ); ?>" class="code">
			<input type="hidden" name="<?php echo esc_attr( $name ); ?>[library]" value="<?php echo esc_attr( $c['library'] && $c['library'] !== $o['library'] ? $c['library'] : '' ); ?>">
			<input type="hidden" name="<?php echo esc_attr( $name ); ?>[vimeo]" value="<?php echo esc_attr( $c['vimeo'] ); ?>">
			<?php if ( $c['vimeo'] ) : ?><span class="description">Vimeo: <a href="<?php echo esc_url( 'https://vimeo.com/' . $c['vimeo'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $c['vimeo'] ); ?></a></span><?php endif; ?>
		</td>
		<td>
			<input type="text" name="<?php echo esc_attr( $name ); ?>[title]" value="<?php echo esc_attr( $c['title'] ); ?>" placeholder="<?php esc_attr_e( 'Título (vacío = el de Bunny)', 'oec-theme' ); ?>" style="font-weight:600">
			<textarea name="<?php echo esc_attr( $name ); ?>[desc]" rows="3" placeholder="<?php esc_attr_e( 'Descripción: si nombra el curso, ese nombre se enlaza solo a su ficha', 'oec-theme' ); ?>"><?php echo esc_textarea( $c['desc'] ); ?></textarea>
			<input type="url" name="<?php echo esc_attr( $name ); ?>[link]" value="<?php echo esc_attr( $c['link'] ); ?>" placeholder="https://g-se.com/es/formacion/…">
		</td>
		<td class="oec-bunny-donde">
			<?php foreach ( $lugares as $k => $label ) : ?>
			<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[donde][]" value="<?php echo esc_attr( $k ); ?>" <?php checked( in_array( $k, (array) $c['donde'], true ) ); ?>> <?php echo esc_html( $label ); ?></label>
			<?php endforeach; ?>
		</td>
		<td>
			<?php if ( $thumb ) : ?><img src="<?php echo esc_url( $thumb ); ?>" alt="" loading="lazy"><?php endif; ?>
			<?php if ( ! empty( $c['meta']['duration'] ) ) : ?><div><?php echo esc_html( oec_duracion( (int) $c['meta']['duration'] ) ); ?> <span class="description">(Bunny)</span></div><?php endif; ?>
			<label style="display:block"><?php esc_html_e( 'Minutos a mano:', 'oec-theme' ); ?> <input type="text" inputmode="decimal" name="<?php echo esc_attr( $name ); ?>[minutos]" value="<?php echo esc_attr( (string) $c['minutos'] ); ?>" style="width:4.5em"></label>
			<?php if ( $falta ) : ?>
				<div class="oec-bunny-falta"><?php echo esc_html( ucfirst( implode( '; ', $falta ) ) ); ?></div>
			<?php elseif ( $c['video'] ) : ?>
				<div class="oec-bunny-ok"><?php esc_html_e( 'Lista', 'oec-theme' ); ?></div>
			<?php endif; ?>
		</td>
		<td><button type="button" class="button-link button-link-delete" data-bunny-del aria-label="<?php esc_attr_e( 'Quitar clase', 'oec-theme' ); ?>">✕</button></td>
	</tr>
	<?php
}
