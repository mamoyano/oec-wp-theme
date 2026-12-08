<?php
defined( 'ABSPATH' ) || exit;

class OEC_AI_Chat {

	const NAMESPACE    = 'oec/v1';
	const ROUTE        = '/chat';
	const MAX_RESULTS  = 8;
	const RATE_LIMIT   = 20; // requests per minute per IP

	// Stream detrás de proxies que bufferizan (Cloudways: Nginx → Apache → FPM):
	// cada envío se rellena con un comentario SSE de este tamaño para llenar el
	// buffer del proxy y obligarlo a soltar la respuesta, y el texto se agrupa en
	// tandas para no mandar el relleno por cada token (el tipeo lo hace el JS).
	// Si el servidor deja de bufferizar: 0 y 0 vuelve al stream normal.
	const SSE_PAD_BYTES = 8192;

	// Línea oculta al final de cada respuesta con los ID de las formaciones que
	// nombró la IA (ver system_prompt()): arma las tarjetas sin depender de
	// cómo escribió cada título. El servidor la corta antes de enviar el texto.
	const IDS_OPEN = '<<IDS:';
	const SSE_BATCH_SEC = 0.3;

	// Relleno de esta respuesta. ?nopad=1 lo desactiva solo en esa consulta,
	// para comprobar si el servidor ya transmite sin buffer.
	private static int $sse_pad = self::SSE_PAD_BYTES;

	// Para el registro: momento del primer texto enviado y si se amplió la consulta con IA.
	private static float $t_first   = 0;
	private static bool $did_expand = false;
	private static string $stop_reason = ''; // 'refusal' si el modelo rechazó la consulta

	/**
	 * Modelos que se pueden elegir en Ajustes → Chat IA (opción oec_ai_model).
	 * Haiku 5.5 razona antes de responder por defecto y eso demora el primer
	 * texto varios segundos: para el chat va con el razonamiento apagado (medido
	 * en local: primer texto como 4.5, respuesta completa en la mitad de tiempo
	 * y ~9 veces más barato). El registro guarda qué modelo respondió cada consulta.
	 */
	const MODELS = [
		'haiku-4-5' => [
			'label'  => 'Claude Haiku 4.5',
			'id'     => 'claude-haiku-4-5-20251001',
			'params' => [],
		],
		'haiku-5-5' => [
			'label'  => 'Claude Haiku 5.5',
			'id'     => 'claude-haiku-5-5',
			'params' => [ 'thinking' => [ 'type' => 'disabled' ], 'output_config' => [ 'effort' => 'low' ] ],
		],
	];
	const DEFAULT_MODEL = 'haiku-4-5';

	public static function model_key(): string {
		$key = (string) ( oec_get_options()['oec_ai_model'] ?? '' );
		return isset( self::MODELS[ $key ] ) ? $key : self::DEFAULT_MODEL;
	}

	/** Cuerpo del pedido a la API: modelo elegido + sus parámetros + lo propio de la llamada. */
	public static function request_body( array $body ): array {
		$m = self::MODELS[ self::model_key() ];
		return array_merge( [ 'model' => $m['id'] ], $m['params'], $body );
	}

	/** Texto de una respuesta no-streaming: los bloques de tipo "text" (el primero puede ser de razonamiento). */
	private static function response_text( $data ): string {
		$text = '';
		foreach ( (array) ( $data['content'] ?? [] ) as $block ) {
			if ( 'text' === ( $block['type'] ?? '' ) ) {
				$text .= $block['text'] ?? '';
			}
		}
		return $text;
	}

	/* ── Bootstrap ─────────────────────────────────────────── */

	public static function init(): void {
		add_action( 'rest_api_init', [ __CLASS__, 'register_route' ] );
	}

	public static function register_route(): void {
		$args = [
			'message'      => [ 'required' => true,  'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
			'history'      => [ 'required' => false, 'type' => 'array',  'default' => [] ],
			'country'      => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ],
			'currency'     => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ],
			'mentioned_ids'=> [ 'required' => false, 'type' => 'array',  'default' => [] ],
			// Para el registro (inc/ai-chat-log.php): conversación anónima, nº de consulta y página.
			'cid'          => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ],
			'turn'         => [ 'required' => false, 'type' => 'integer', 'default' => 0 ],
			'page'         => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ],
			// Página desde donde se chatea (ficha / landing de temática): ver page_context()
			'context'      => [ 'required' => false, 'type' => 'object', 'default' => [] ],
		];

		register_rest_route( self::NAMESPACE, self::ROUTE, [
			'methods'             => 'POST',
			'callback'            => [ __CLASS__, 'handle' ],
			'permission_callback' => '__return_true',
			'args'                => $args,
		] );

		// Datos del sitio para el chat de journey.oe.center (migración del chat, docs del Lead Journey):
		// conocimiento de ventas, redes, WhatsApp, LIVE y campaña. Solo con el token de Lead Journey.
		register_rest_route( self::NAMESPACE, '/chat-site', [
			'methods'             => 'GET',
			'callback'            => static fn() => new WP_REST_Response( self::site_payload() ),
			'permission_callback' => static function ( WP_REST_Request $r ): bool {
				$token = self::journey_token();
				$auth  = (string) $r->get_header( 'authorization' );
				return '' !== $token && hash_equals( 'Bearer ' . $token, $auth );
			},
		] );

		register_rest_route( self::NAMESPACE, '/chat-stream', [
			'methods'             => 'POST',
			'callback'            => [ __CLASS__, 'handle_stream' ],
			'permission_callback' => '__return_true',
			'args'                => $args,
		] );
	}

	/* ── Main handler ───────────────────────────────────────── */

	public static function handle( WP_REST_Request $request ): WP_REST_Response {
		$opts    = oec_get_options();
		$api_key = $opts['oec_anthropic_key'] ?? '';

		if ( ! $api_key ) {
			return new WP_REST_Response( [ 'error' => 'Asistente no configurado.' ], 503 );
		}

		// Rate limit: 20 req/min per IP
		$ip    = sanitize_text_field( $_SERVER['REMOTE_ADDR'] ?? '0' );
		$r_key = 'oec_chat_rate_' . md5( $ip );
		$count = (int) get_transient( $r_key );
		if ( $count >= self::RATE_LIMIT ) {
			return new WP_REST_Response( [ 'error' => 'Demasiadas consultas. Esperá un momento.' ], 429 );
		}
		set_transient( $r_key, $count + 1, MINUTE_IN_SECONDS );

		$message       = $request->get_param( 'message' );
		$history       = $request->get_param( 'history' );
		$country       = strtoupper( $request->get_param( 'country' ) );
		$currency      = strtoupper( $request->get_param( 'currency' ) );
		$mentioned_ids = $request->get_param( 'mentioned_ids' );

		// Prefilter on current message only; continuity handled by merge_mentioned
		$formations = self::prefilter( $message );
		$formations = self::merge_mentioned( $formations, $mentioned_ids );
		$closed     = self::prefilter_closed( $message, $formations );

		// Fetch real prices if we have location data
		$prices = [];
		if ( $country && $currency && ! empty( $formations ) ) {
			$prices = self::fetch_prices( array_column( $formations, 'id' ), $country, $currency );
		}

		// Build Claude messages
		$total            = count( OEC_AI_Catalog::get_index( true ) );
		$detailed_modules = self::asks_about_content( $message );
		$context          = self::build_context( $formations, $prices, $detailed_modules, $closed );
		$messages         = self::build_messages( $history, $message );

		// Call Anthropic
		$reply = self::call_anthropic( $api_key, $context, $messages, $total );
		if ( is_wp_error( $reply ) ) {
			return new WP_REST_Response( [ 'error' => 'Error del servicio de IA. Intenta de nuevo.' ], 500 );
		}

		// Return reply + formation cards for the UI
		$cards = array_map( [ __CLASS__, 'card' ], $formations );

		return new WP_REST_Response( [
			'reply'      => $reply,
			'formations' => $cards,
		] );
	}

	/* ── Relevance pre-filter ───────────────────────────────── */

	/* Token principal + secundarios: el chat también recomienda las de otras
	 * comunidades (swimming.science, fisio.one…), con link a su sitio. */
	private static function prefilter( string $query, string $extra = '' ): array {
		$index = OEC_AI_Catalog::get_index( true );
		if ( empty( $index ) ) {
			return [];
		}
		// Sin coincidencias (un saludo, un tema que no está en el catálogo): no
		// se manda ninguna ficha. Antes iban de relleno las 10 con cierre más
		// cercano (~18.000 tokens por un "Hola"); ahora build_context() pone en
		// su lugar un resumen de las áreas del catálogo (catalog_overview()).
		return self::load_formations( self::rank( $index, $query, $extra, self::MAX_RESULTS ) );
	}

	/** Áreas del catálogo abierto con su cantidad de formaciones, en una línea. */
	private static function catalog_overview(): string {
		$labels = [
			'nutricion-deportiva' => 'Nutrición Deportiva',
			'fuerza'              => 'Entrenamiento de la Fuerza',
			'fisiologia'          => 'Fisiología del Ejercicio',
			'salud-ejercicio'     => 'Salud y Ejercicio',
			'deportes'            => 'Deportes',
			'futbol'              => 'Fútbol',
			'endurance'           => 'Endurance',
		];
		$counts = array_fill_keys( array_keys( $labels ), 0 );
		foreach ( OEC_AI_Catalog::get_index() ?: OEC_AI_Catalog::get_index( true ) as $e ) {
			foreach ( array_intersect( $e['tags'] ?? [], array_keys( $labels ) ) as $slug ) {
				$counts[ $slug ]++;
			}
		}
		$areas = [];
		foreach ( array_filter( $counts ) as $slug => $n ) {
			$areas[] = "{$labels[ $slug ]} ({$n})";
		}
		return "NINGUNA FORMACIÓN SELECCIONADA para esta consulta (es un saludo o no hubo coincidencias en el catálogo).\n"
			. ( $areas ? 'Áreas con formaciones abiertas: ' . implode( ', ', $areas ) . ".\n" : '' )
			. 'No nombres formaciones puntuales: preguntá qué busca la persona (tema, nivel, objetivo) o sugerí estas áreas. '
			. 'Si pidió un tema que no está entre ellas, decilo con honestidad y ofrecé la más cercana.';
	}

	/* ── Closed-formation lookup against historical index ───── */

	private static function prefilter_closed( string $query, array $open_formations, string $extra = '' ): array {
		$open_ids = array_flip( array_column( $open_formations, 'id' ) );
		$history  = array_values( array_filter(
			OEC_AI_Catalog::get_history_index( true ),
			static fn( $e ) => ! isset( $open_ids[ $e['id'] ] )
		) );
		return $history ? self::rank( $history, $query, $extra, 4 ) : [];
	}

	/** Palabras que no ayudan a encontrar una formación. */
	const SEARCH_STOPWORDS = [
		'que', 'hay', 'uno', 'una', 'unos', 'unas', 'los', 'las', 'del', 'con', 'sin', 'para', 'por', 'sobre',
		'algo', 'alguno', 'alguna', 'algun', 'como', 'cual', 'cuales', 'donde', 'cuando', 'tiene', 'tienen',
		'tenes', 'tengo', 'quiero', 'queria', 'busco', 'buscando', 'necesito', 'llama', 'llamado', 'mas',
		'muy', 'esta', 'este', 'ese', 'esa', 'eso', 'hola', 'gracias', 'curso', 'cursos', 'formacion',
		'formaciones', 'otro', 'otra', 'les', 'mis', 'tus', 'sus', 'pero', 'porque', 'saber', 'conocer',
		// Saludos y pedidos genéricos ("Buenas tardes, quisiera información"): no son un tema
		'buen', 'buenas', 'buenos', 'dia', 'dias', 'tarde', 'tardes', 'noche', 'noches', 'holaa', 'saludos',
		'quisiera', 'gustaria', 'podrian', 'podria', 'pueden', 'puede', 'favor', 'porfavor', 'porfa',
		'info', 'informacion', 'information', 'consulta', 'consultar', 'ayuda', 'interesa', 'interesado',
		'interesada', 'datos', 'detalles', 'todo', 'todos', 'aca', 'ahi', 'estoy', 'soy', 'ustedes',
		'brindar', 'brinden', 'enviar', 'envien', 'mandar', 'manden', 'pasar', 'pasen', 'dar', 'den',
	];

	/**
	 * Formaciones más relevantes para la consulta (las $limit primeras).
	 *
	 * - Cada palabra pesa según qué tan rara es en el catálogo: un apellido
	 *   ("anselmi", 3 formaciones) vale mucho más que "fuerza" (decenas).
	 * - Lo que escribió el usuario pesa más que la ampliación de la IA
	 *   ($extra, que suma sinónimos genéricos y antes tapaba lo específico).
	 * - Si la consulta contiene el nombre exacto de una formación, va primera.
	 * - Sin tildes ni mayúsculas en ambos lados.
	 */
	private static function rank( array $entries, string $query, string $extra, int $limit ): array {
		$tokens = static fn( string $t ) => array_values( array_unique( array_filter(
			explode( ' ', self::title_norm( $t ) ),
			static fn( $w ) => strlen( $w ) >= 3 && ! in_array( $w, self::SEARCH_STOPWORDS, true )
		) ) );
		$main  = $tokens( $query );
		$added = array_values( array_diff( $tokens( $extra ), $main ) );
		$q     = ' ' . self::title_norm( $query ) . ' ';
		if ( ! $main && ! $added ) {
			return [];
		}

		$docs = [];
		$df   = [];
		foreach ( $entries as $i => $e ) {
			$docs[ $i ] = [
				'kw'       => ' ' . self::title_norm( ( $e['keywords'] ?? '' ) . ' ' . ( $e['title'] ?? '' ) ) . ' ',
				'title'    => ' ' . self::title_norm( $e['title'] ?? '' ) . ' ',
				'teachers' => ' ' . self::title_norm( implode( ' ', $e['teachers'] ?? [] ) ) . ' ',
			];
			foreach ( array_merge( $main, $added ) as $w ) {
				if ( str_contains( $docs[ $i ]['kw'], $w ) ) {
					$df[ $w ] = ( $df[ $w ] ?? 0 ) + 1;
				}
			}
		}
		$n = count( $entries );

		$scored = [];
		foreach ( $entries as $i => $e ) {
			$d     = $docs[ $i ];
			$score = 0.0;
			// Nombre exacto de la formación dentro de la consulta (2+ palabras)
			$t = trim( $d['title'] );
			if ( substr_count( $t, ' ' ) >= 1 && strlen( $t ) >= 8 && str_contains( $q, ' ' . $t . ' ' ) ) {
				$score += 100;
			}
			foreach ( [ [ $main, 1.0 ], [ $added, 0.35 ] ] as [ $words, $weight ] ) {
				foreach ( $words as $w ) {
					if ( ! str_contains( $d['kw'], $w ) ) {
						continue;
					}
					$field  = str_contains( $d['title'], $w ) ? 3 : ( str_contains( $d['teachers'], $w ) ? 3 : 1 );
					$idf    = log( ( $n + 1 ) / ( ( $df[ $w ] ?? 0 ) + 1 ) ) + 1;
					$score += $field * $idf * $weight;
				}
			}
			if ( $score > 0 ) {
				$scored[] = [ $score, $e ];
			}
		}
		usort( $scored, static fn( $a, $b ) => $b[0] <=> $a[0] );
		return array_column( array_slice( $scored, 0, $limit ), 1 );
	}

	/**
	 * LIVE (/especiales/live, inc/live.php): las formaciones en vivo (SYNC o
	 * MIXED) con relevancia 2, abiertas, por fecha de inicio. Vacío si la
	 * página no está publicada.
	 */
	private static function live_ids(): array {
		if ( ! function_exists( 'oec_live_formaciones' ) || ! oec_live_disponible() ) {
			return [];
		}
		return array_column( oec_live_formaciones(), 'id' );
	}

	/** ¿Pregunta por LIVE o por formaciones en vivo? ("asincrónica" no cuenta). */
	private static function asks_live( string $message ): bool {
		return (bool) preg_match( '/\blive\b|en\s+vivo|en\s+directo|\bsincr[oó]nic/iu', $message );
	}

	/**
	 * Campaña de descuentos en curso o por empezar (inc/campaign.php): sus
	 * formaciones, las más relevantes primero. Vacío si no hay campaña.
	 */
	private static function campaign_ids(): array {
		if ( ! function_exists( 'oec_cmp_phase' ) || ! in_array( oec_cmp_phase(), [ 'teaser', 'live' ], true ) ) {
			return [];
		}
		return array_column( oec_cmp_formaciones( oec_cmp_phase() ), 'id' );
	}

	/** ¿Pregunta por la campaña, promos o descuentos? */
	private static function asks_campaign( string $message ): bool {
		$name = function_exists( 'oec_cmp_opts' ) ? preg_quote( mb_strtolower( strtok( (string) oec_cmp_opts()['name'], ' ' ) ), '/' ) : '';
		return (bool) preg_match( '/\bcyber|black|promo|oferta|rebaja|descuento|\boff\b|barat|' . ( $name ?: 'cyber' ) . '/iu', $message );
	}

	/** En la landing de la campaña: ver prefilter_page(). */
	private static function prefilter_campaign( string $query, string $extra ): array {
		return self::prefilter_page( self::campaign_ids(), $query, $extra );
	}

	/** En la página LIVE: ver prefilter_page(). */
	private static function prefilter_live( string $query, string $extra ): array {
		return self::prefilter_page( self::live_ids(), $query, $extra );
	}

	/**
	 * Landing de la promo o LIVE: primero las de la página que coinciden con la
	 * consulta y después las del resto del catálogo que coinciden. La página se
	 * favorece, pero no esconde nada: buscando solo adentro, a "Javier Butragueño"
	 * le decía que no había nada abierto y tenía un curso fuera de la promo.
	 * Si quedan pocas, se completa con las primeras de la página.
	 */
	private static function prefilter_page( array $order, string $query, string $extra ): array {
		$pos = array_flip( $order );
		$all = OEC_AI_Catalog::get_index( true );
		$in  = array_values( array_filter( $all, static fn( $e ) => isset( $pos[ $e['id'] ] ) ) );
		usort( $in, static fn( $a, $b ) => $pos[ $a['id'] ] <=> $pos[ $b['id'] ] );
		$top  = self::rank( $in, $query, $extra, 5 );
		$seen = array_flip( array_column( $top, 'id' ) );
		foreach ( array_merge( self::rank( $all, $query, $extra, self::MAX_RESULTS ), $in ) as $e ) {
			if ( ! isset( $seen[ $e['id'] ] ) && count( $top ) < ( isset( $pos[ $e['id'] ] ) ? 3 : self::MAX_RESULTS ) ) {
				$top[]               = $e;
				$seen[ $e['id'] ]    = true;
			}
		}
		return self::load_formations( $top );
	}

	private static function load_formations( array $entries ): array {
		return array_values( array_filter( array_map(
			static fn( $e ) => OEC_AI_Catalog::get_formation( $e['id'] ),
			$entries
		) ) );
	}

	private static function merge_mentioned( array $formations, array $mentioned_ids ): array {
		if ( empty( $mentioned_ids ) ) {
			return $formations;
		}
		$existing_ids = array_flip( array_column( $formations, 'id' ) );
		foreach ( $mentioned_ids as $id ) {
			$id = sanitize_text_field( (string) $id );
			if ( $id && ! isset( $existing_ids[ $id ] ) ) {
				$f = OEC_AI_Catalog::get_formation( $id );
				if ( $f ) {
					$formations[]          = $f;
					$existing_ids[ $id ]   = true;
				}
			}
		}
		return $formations;
	}

	/* ── Date formatter: YYYY-MM-DD → "12 de noviembre de 2026" ── */

	private static function format_date_human( string $iso ): string {
		$date = \DateTime::createFromFormat( 'Y-m-d', substr( $iso, 0, 10 ) );
		if ( ! $date ) {
			return $iso;
		}
		$months = [
			1 => 'enero', 2 => 'febrero', 3 => 'marzo', 4 => 'abril',
			5 => 'mayo', 6 => 'junio', 7 => 'julio', 8 => 'agosto',
			9 => 'septiembre', 10 => 'octubre', 11 => 'noviembre', 12 => 'diciembre',
		];
		$day   = (int) $date->format( 'j' );
		$month = $months[ (int) $date->format( 'n' ) ];
		$year  = $date->format( 'Y' );
		return "{$day} de {$month} de {$year}";
	}

	/* ── Real-time price fetch ──────────────────────────────── */

	/** Precio de una formación por país/moneda: se guarda 1 hora (PRICE_TTL). */
	const PRICE_TTL = HOUR_IN_SECONDS;

	/**
	 * Precios y medios de pago de las mismas APIs que usa la ficha (plugin):
	 * así el chat nunca da un número distinto del que ve la persona. Si la API
	 * de precios falla, la formación queda sin precio (el chat no lo inventa).
	 */
	const PRICES_API   = 'https://api.onlineeducation.center/api-oas/v1/trainings/%s/prices?country=%s&currency=%s';
	const PAY_OPTS_API = 'https://api.onlineeducation.center/campus/api/trainings/%s/currentEdition/payment-methods-locale?country=%s';

	private static function fetch_prices( array $ids, string $country, string $currency ): array {
		$prices   = [];
		$requests = [];
		foreach ( $ids as $id ) {
			$cached = get_transient( self::price_key( $id, $country, $currency ) );
			if ( is_array( $cached ) ) {
				$prices[ $id ] = $cached;
				continue;
			}
			$requests[ $id . '|p' ] = [
				'url'     => sprintf( self::PRICES_API, rawurlencode( $id ), rawurlencode( $country ), rawurlencode( $currency ) ),
				'headers' => [ 'Accept' => 'application/json' ],
				'type'    => 'GET',
			];
			$requests[ $id . '|m' ] = [
				'url'     => sprintf( self::PAY_OPTS_API, rawurlencode( $id ), rawurlencode( $country ) ),
				'headers' => [ 'Accept' => 'application/json' ],
				'type'    => 'GET',
			];
		}

		if ( ! $requests ) {
			return $prices;
		}
		try {
			$class     = class_exists( '\WpOrg\Requests\Requests' ) ? '\WpOrg\Requests\Requests' : 'Requests';
			$exc_class = class_exists( '\WpOrg\Requests\Exception' ) ? '\WpOrg\Requests\Exception' : 'Requests_Exception';
			$responses = $class::request_multiple( $requests, [ 'timeout' => 10 ] );
			$body      = static function ( $resp ) use ( $exc_class ) {
				if ( $resp instanceof $exc_class || (int) ( $resp->status_code ?? 0 ) !== 200 ) {
					return null;
				}
				$data = json_decode( $resp->body, true );
				return is_array( $data ) ? $data : null;
			};
			foreach ( $ids as $id ) {
				if ( ! isset( $requests[ $id . '|p' ] ) ) {
					continue;
				}
				$data = self::normalize_price( $body( $responses[ $id . '|p' ] ?? null ), $body( $responses[ $id . '|m' ] ?? null ) );
				if ( $data ) {
					$prices[ $id ] = $data;
					set_transient( self::price_key( $id, $country, $currency ), $data, self::PRICE_TTL );
				}
			}
		} catch ( \Throwable $e ) {
			// Prices are optional; proceed without them
		}

		return $prices;
	}

	/**
	 * Respuesta de la API de precios (+ medios de pago) → la forma que usa
	 * format_formation(): price, discount (con vencimiento = pago anticipado),
	 * first_module_price y payment_methods.
	 */
	private static function normalize_price( ?array $p, ?array $pay ): ?array {
		if ( ! $p || ! isset( $p['total'] ) || empty( $p['currency'] ) ) {
			return null;
		}
		$cur  = (string) $p['currency'];
		$data = [ 'price' => [ 'total' => (float) $p['total'], 'currency' => $cur ] ];

		$pct = (int) ( $p['discountPercent'] ?? 0 );
		if ( $pct > 0 && isset( $p['toPriceDiscount'] ) ) {
			$exp              = (string) ( $p['expiration'] ?? '' );
			$data['discount'] = [
				'type'       => '' !== $exp ? 'early_payment' : 'full_payment',
				'percentage' => $pct,
				'expiration' => $exp,
				'total'      => (float) $p['toPriceDiscount'],
			];
		}

		// Cantidad de módulos según la API de precios (la del catálogo puede estar vieja)
		if ( ! empty( $p['modules'] ) && is_array( $p['modules'] ) ) {
			$data['modules_count'] = count( $p['modules'] );
		}
		if ( isset( $p['modules']['1']['amount'] ) ) {
			$data['first_module_price'] = [ 'price' => [ 'total' => (float) $p['modules']['1']['amount'], 'currency' => $cur ] ];
		}

		$methods = [];
		foreach ( $pay['data'] ?? [] as $m ) {
			$name = $m['es']['name'] ?? $m['name'] ?? '';
			if ( '' !== $name ) {
				$methods[] = [ 'name' => (string) $name ];
			}
		}
		if ( $methods ) {
			$data['payment_methods'] = $methods;
		}
		return $data;
	}

	private static function price_key( string $id, string $country, string $currency ): string {
		return 'oec_chat_price2_' . md5( $id . '|' . $country . '|' . $currency );
	}

	/* ── Context builder ────────────────────────────────────── */

	private static function build_context( array $formations, array $prices, bool $detailed_modules = false, array $closed = [] ): string {
		$parts = [];

		foreach ( $formations as $f ) {
			$parts[] = self::format_formation( $f, $prices[ $f['id'] ] ?? null, $detailed_modules );
		}
		if ( ! $formations ) {
			$parts[] = self::catalog_overview();
		}

		if ( ! empty( $closed ) ) {
			$closed_lines = [ "FORMACIONES CON INSCRIPCIÓN CERRADA (solo referencia — NO recomendar inscripción ni fechas):" ];
			foreach ( $closed as $c ) {
				$teachers_str = implode( ', ', $c['teachers'] ?? [] );
				$line         = "• {$c['title']}";
				if ( $teachers_str ) {
					$line .= " | Docente(s): {$teachers_str}";
				}
				if ( ! empty( $c['org'] ) ) {
					$line .= " | Org: {$c['org']}";
				}
				if ( oec_formation_is_external( $c ) ) {
					$line .= ' | Comunidad: ' . oec_community_host( $c['community'] );
				}
				if ( ! empty( $c['url'] ) ) {
					$line .= " | URL: {$c['url']}";
				}
				$closed_lines[] = $line;
			}
			$parts[] = implode( "\n", $closed_lines );
		}

		return implode( "\n\n---\n\n", $parts );
	}

	/** Alternativas en una ficha: van sin precio, con la línea que manda a su ficha. */
	private static bool $price_in_ficha = false;

	/** En la landing de la promo o LIVE: qué formaciones son de la página y cómo se marcan (format_formation()). */
	private static array $page_tag = [];

	private static function format_formation( array $f, ?array $price_data, bool $detailed_modules = false ): string {
		$lines = [];

		$rel_label = match ( $f['relevance'] ?? 1 ) {
			2       => 'muy destacada',
			0       => 'relleno',
			default => 'promedio',
		};
		$lines[] = "## {$f['title']} ({$f['type']})";
		$lines[] = "ID: {$f['id']}";
		$lines[] = "Relevance: {$f['relevance']} ({$rel_label})";
		$modality_labels = [
			'ONLINE'          => '100% online',
			'BLEND-LINE-COMP' => 'Blended — casi todo online con instancias presenciales obligatorias',
			'BLEND-LINE-OPT'  => 'Blended — casi todo online con instancias presenciales optativas',
			'BLEND-SITE-COMP' => 'Blended — casi todo presencial con soporte online obligatorio',
			'BLEND-SITE-OPT'  => 'Blended — casi todo presencial con soporte online optativo',
			'ONSITE'          => '100% presencial',
		];
		$sync_labels = [
			'SYNC'    => 'Sincrónico — clases, consultas y foros en vivo',
			'MIXED'   => 'Mixto — algunas clases grabadas, otras en vivo; consultas y foros sincrónicos',
			'ASYNC-F' => 'Asincrónico con foros — clases grabadas, sin consultas, foros sincrónicos; sin fecha de inicio fija',
			'ASYNC'   => 'Asincrónico — clases grabadas, sin consultas ni foros; sin fecha de inicio fija',
		];
		$modality_str = $modality_labels[ $f['modality'] ] ?? $f['modality'];
		$sync_str     = $sync_labels[ $f['synchronicity'] ] ?? $f['synchronicity'];
		$lines[] = "Organización: {$f['org']} | Modalidad: {$modality_str} | Sincronicidad: {$sync_str}";
		// La cantidad de módulos va escrita: si hay que contarla del temario, la IA
		// se equivoca (dijo 3 en un curso de 4 y después se "corrigió" sola).
		$n_mod   = count( $f['modules'] ?? [] );
		$lines[] = "Horas: {$f['lecture_hours']}h" . ( $n_mod ? " | Cantidad de módulos: {$n_mod}" : '' ) . " | Alumnos históricos: {$f['total_students']}";
		// Asincrónica: todo está grabado y se empieza el día que se inscribe. Las
		// fechas de la edición no le sirven a nadie (con ellas la IA decía "las clases
		// son en vivo los jueves"): solo va el cierre de inscripción si está cerca.
		if ( self::is_async( $f ) ) {
			$days    = self::days_to_enrollment_end( $f );
			$lines[] = null !== $days && $days <= 15
				? 'Inscripción: cierra el ' . self::format_date_human( $f['enrollment_end'] ) . ' (' . ( 0 === $days ? 'HOY' : "en {$days} días" ) . '). Todo está grabado: se empieza el mismo día que se inscribe.'
				: 'Inscripción: abierta, se puede inscribir cuando quiera. Todo está grabado: se empieza el mismo día que se inscribe y no hay fecha de inicio.';
		} else {
			$start  = self::format_date_human( $f['start'] ?? '' );
			$end    = self::format_date_human( $f['end'] ?? '' );
			$enroll = self::format_date_human( $f['enrollment_end'] ?? '' );
			$lines[] = "Período: {$start} → {$end} | Inscripción hasta: {$enroll}";
		}
		$lines[] = 'URL: ' . self::link( $f );
		if ( self::$page_tag ) {
			$lines[] = isset( self::$page_tag['ids'][ $f['id'] ] ) ? self::$page_tag['in'] : self::$page_tag['out'];
		}
		if ( oec_formation_is_external( $f ) ) {
			$host    = oec_community_host( $f['community'] );
			$lines[] = "Comunidad: {$host} (formación de otra comunidad de OEC: se cursa e inscribe en {$host})";
		}

		$flags = array_filter( [
			$f['great_lecturers']     ? 'docentes_destacados'     : '',
			$f['great_topic']         ? 'tema_destacado'          : '',
			$f['great_certification'] ? 'certificacion_destacada' : '',
		] );
		if ( $flags ) {
			$lines[] = "Flags: " . implode( ', ', $flags );
		}

		if ( $f['description'] ) {
			$lines[] = "\nDescripción:\n" . substr( $f['description'], 0, 500 );
		}
		if ( $f['objectives'] ) {
			$lines[] = "\nObjetivos:\n" . substr( $f['objectives'], 0, 250 );
		}
		if ( $f['target_audience'] ) {
			$lines[] = "\nDirigido a:\n" . substr( $f['target_audience'], 0, 200 );
		}
		if ( ! empty( $f['graduate_profile'] ) ) {
			$lines[] = "\nPerfil del egresado:\n" . substr( $f['graduate_profile'], 0, 200 );
		}

		if ( ! empty( $f['teachers'] ) ) {
			$lines[] = "\nDocentes:";
			foreach ( $f['teachers'] as $t ) {
				// Sin la URL de la foto: la agrega el sitio cuando la respuesta nombra al
				// docente (reply_media()). Dejarlo en manos de la IA era parejo con Haiku
				// 4.5 y casi nunca pasaba con 5.5.
				$lines[] = "- {$t['name']} ({$t['background']}): {$t['bio']}";
			}
		}

		if ( ! empty( $f['certificates'] ) ) {
			$names   = array_column( $f['certificates'], 'name' );
			$lines[] = "\nCertificados: " . implode( ', ', $names );
		}

		if ( ! empty( $f['supports'] ) ) {
			$lines[] = "Aval académico: " . implode( ', ', $f['supports'] );
		}

		if ( ! empty( $f['modules'] ) ) {
			$lines[] = "\nContenidos:";
			foreach ( $f['modules'] as $mod ) {
				$lines[] = "Módulo {$mod['number']}:";
				foreach ( $mod['subjects'] as $sub ) {
					// Include full subject content only when user explicitly asks about the program
					$lines[] = $detailed_modules
						? "  · {$sub['name']}: {$sub['content']}"
						: "  · {$sub['name']}";
				}
			}
		}

		if ( $price_data ) {
			$total    = number_format( $price_data['price']['total'] ?? 0, 0, ',', '.' );
			$cur      = $price_data['price']['currency'] ?? '';
			// Con el nombre pegado: con varios precios a la vista, cada uno es de su formación.
			$lines[]  = "\nPrecio de «{$f['title']}»: {$cur} {$total}" . self::approx( (float) ( $price_data['price']['total'] ?? 0 ), $cur );

			if ( ! empty( $price_data['discount'] ) ) {
				$disc       = $price_data['discount'];
				$disc_total = number_format( $disc['total'] ?? 0, 0, ',', '.' );
				$disc_type  = $disc['type'] ?? '';
				$disc_label = $disc_type === 'early_payment' ? 'Descuento por pago anticipado' : 'Descuento por pago completo';

				if ( $disc_type === 'early_payment' && ! empty( $disc['expiration'] ) ) {
					$until    = self::format_date_human( substr( $disc['expiration'], 0, 10 ) );
					$lines[]  = "{$disc_label} {$disc['percentage']}% → {$cur} {$disc_total}" . self::approx( (float) ( $disc['total'] ?? 0 ), $cur ) . " (válido hasta {$until})";
				} else {
					$lines[]  = "{$disc_label} {$disc['percentage']}% → {$cur} {$disc_total}" . self::approx( (float) ( $disc['total'] ?? 0 ), $cur );
				}
			}

			if ( ! empty( $price_data['payment_methods'] ) ) {
				$methods = array_column( $price_data['payment_methods'], 'name' );
				$lines[] = "Formas de pago: " . implode( ', ', $methods );

				// Pago completo con descuento + cuotas de la tarjeta: sale mejor que ir
				// módulo por módulo sin descuento. Solo si hay un medio con cuotas.
				$cards = array_values( array_filter( $methods, static fn( $m ) => (bool) preg_match( '/pagotic|mercado\s*pago/i', (string) $m ) ) );
				$disc  = $price_data['discount'] ?? [];
				if ( $cards && ! empty( $disc['percentage'] ) && 'early_payment' !== ( $disc['type'] ?? '' ) && ! empty( $disc['total'] ) ) {
					$saving  = number_format( (float) ( $price_data['price']['total'] ?? 0 ) - (float) $disc['total'], 0, ',', '.' );
					$lines[] = "CONSEJO DE PAGO: lo más conveniente es pagar el curso completo con el {$disc['percentage']}% de descuento ({$cur} "
						. number_format( (float) $disc['total'], 0, ',', '.' ) . ", ahorra {$cur} {$saving}) y elegir cuotas con tarjeta en "
						. implode( ' o ', $cards ) . ": así paga en cuotas igual, pero sobre el precio con descuento. El costo exacto de las cuotas lo muestra el medio de pago antes de confirmar.";
				}
			}

			// Module 1 option for multi-module formations
			if ( ( $price_data['modules_count'] ?? count( $f['modules'] ?? [] ) ) > 1 ) {
				$m1_total = $price_data['first_module_price']['price']['total'] ?? null;
				if ( $m1_total ) {
					$m1_price = number_format( (float) $m1_total, 0, ',', '.' );
					$lines[]  = "Opción de inicio: también puede inscribirse SOLO al Módulo 1 por {$cur} {$m1_price}" . self::approx( (float) $m1_total, $cur );
				} else {
					$lines[]  = "Opción de inicio: también puede inscribirse SOLO al Módulo 1 (precio disponible al consultar)";
				}
			}
		} elseif ( self::$price_in_ficha ) {
			$lines[] = "\nPrecio: no lo das acá; está actualizado en su ficha: " . ( $f['url'] ?? '' );
		}

		if ( ! empty( $f['reviews'] ) ) {
			$avg     = round( array_sum( array_column( $f['reviews'], 'rating' ) ) / count( $f['reviews'] ), 1 );
			$lines[] = "\nOpiniones de alumnos (promedio {$avg}/5):";
			foreach ( array_slice( $f['reviews'], 0, 4 ) as $r ) {
				$lines[] = "- \"{$r['comment']}\" — {$r['author']} (⭐ {$r['rating']}/5)";
			}
		}

		return implode( "\n", $lines );
	}

	/* ── Message builder ────────────────────────────────────── */

	/**
	 * Mensajes para la IA. Cada turno del historial trae la página donde se
	 * escribió ("ctx": formacion:<id> · tematica:<slug> · catalogo) y solo van
	 * los de la página actual: los de otra ficha hablan de OTRA formación (otro
	 * precio, otras fechas) y la IA los tomaba como de esta — llegó a dar el
	 * precio de una formación en la ficha de otra y a "corregirse" sola. Las
	 * fichas anteriores no se pierden: viajan como alternativas con sus datos
	 * reales (visited_fichas()). Sin $ctx_key no se filtra nada.
	 */
	private static function build_messages( array $history, string $message, string $ctx_key = '' ): array {
		if ( '' !== $ctx_key ) {
			$history = array_values( array_filter(
				$history,
				static fn( $turn ) => (string) ( $turn['ctx'] ?? 'catalogo' ) === $ctx_key
			) );
		}
		$messages = [];
		// Keep only the last 6 history items (3 back-and-forth turns)
		foreach ( array_slice( $history, -6 ) as $turn ) {
			$role    = $turn['role'] ?? '';
			$content = $turn['content'] ?? '';
			if ( in_array( $role, [ 'user', 'assistant' ], true ) && $content ) {
				$messages[] = [ 'role' => $role, 'content' => sanitize_text_field( $content ) ];
			}
		}
		$messages[] = [ 'role' => 'user', 'content' => $message ];
		return $messages;
	}

	/**
	 * Imagen de ayuda que acompaña la respuesta. La decide el servidor (no la
	 * IA) para que salga siempre y nunca una equivocada. Por ahora una sola:
	 * dónde se carga el código de descuento en el checkout (en el celular hay
	 * que desplegar el resumen, por eso hay dos versiones).
	 */
	private static function help_image( string $message, string $reply ): ?array {
		// Se decide por la respuesta: si explica dónde va el código (nombra el campo
		// y el "Resumen de compra" o el botón "Aplicar"), va la imagen. Mirar la
		// pregunta la dejaba afuera con "¿dónde lo pongo?" o "tengo un cupon".
		$asked = (bool) preg_match( '/c[oó]digo|cup[oó]n|promocional/iu', $message );
		$shown = preg_match( '/c[oó]digo de descuento/iu', $reply ) && preg_match( '/resumen de compra|aplicar/iu', $reply );
		if ( ! $shown && ! ( $asked && preg_match( '/checkout|c[oó]digo/iu', $reply ) ) ) {
			return null;
		}
		$base = OEC_THEME_URI . '/assets/img/chat/codigo-descuento-';
		$ver  = '?v=' . OEC_THEME_VERSION;
		return [
			'desktop' => $base . 'desktop.svg' . $ver,
			'mobile'  => $base . 'mobile.svg' . $ver,
			'alt'     => 'Dónde se escribe el código de descuento en el checkout',
		];
	}

	/** Monedas que cotiza la API de precios (las mismas del selector de país y moneda). */
	private const PRICE_CURRENCIES = [ 'EUR', 'USD', 'ARS', 'MXN', 'COP', 'CLP' ];

	/**
	 * Para qué país y en qué moneda están los precios del contexto, y qué hacer si
	 * la persona los quiere en otra: no se convierte a mano, se cambia la selección
	 * del sitio (el enlace REGION abre el selector; solo si el navegador lo tiene).
	 */
	/**
	 * Voseo en Argentina, Uruguay y Paraguay (y si no se sabe el país: casi todo el
	 * tráfico es de Argentina); tuteo en el resto. En España y México el 90% de las
	 * respuestas iban de vos, mientras los botones del sitio tutean.
	 */
	private static function uses_vos( string $country ): bool {
		return '' === $country || in_array( strtoupper( $country ), [ 'AR', 'UY', 'PY' ], true );
	}

	/** Texto fijo (sin IA) en voseo o tuteo según el país. */
	private static function by_country( WP_REST_Request $request, string $vos, string $tu ): string {
		return self::uses_vos( (string) $request->get_param( 'country' ) ) ? $vos : $tu;
	}

	private static function region_note( string $country, string $currency, bool $selector ): string {
		if ( ! $country ) {
			return '';
		}
		$name = self::country_label( $country );
		$how  = $selector
			? 'decile que puede cambiarlo y poné exactamente este enlace: [Cambiar país o moneda](REGION) (abre el selector; también está al pie de cada página, en "Ver precios: …"). Apenas lo cambie, le das el precio exacto.'
			: 'decile que puede cambiarlo con el selector "Ver precios: …" de la ficha de la formación.';
		$all  = implode( ', ', self::PRICE_CURRENCIES );
		$note = "\n\nPAÍS Y MONEDA: los precios del contexto son para {$name}, en {$currency}. Los precios y los medios de pago dependen del país.";
		if ( self::$local ) {
			// La moneda de su país no se cotiza: el servidor ya dejó el equivalente
			// aproximado al lado de cada precio (la IA no hace la cuenta).
			$l     = self::$local;
			$note .= " La moneda de {$name} ({$l['code']}, {$l['name']}) no está entre las que muestra el sitio, por eso el precio sale en {$currency}."
				. " Si pide el precio en {$l['name']} / {$l['code']} o \"en mi moneda\": dale el monto en {$currency} y, al lado, el equivalente que figura en el contexto como \"aprox. {$l['code']} …\""
				. " aclarando que es una referencia (tipo de cambio del {$l['date']}, puede variar)."
				. " Y contale que, aunque el checkout muestra el precio en {$currency}, según la forma de pago que elija puede pagar en su moneda local."
				. ' Usá solo esos equivalentes ya calculados: no hagas vos otras conversiones.';
		}
		// Países donde no se da equivalente (cambio oficial y paralelo muy distintos)
		$own = [ 'BO' => 'bolivianos', 'VE' => 'bolívares', 'CU' => 'pesos cubanos' ][ $country ] ?? '';
		if ( ! self::$local && $own ) {
			$note .= " CASO ESPECIAL — si pide el precio en {$own} o \"en mi moneda\": respondé SOLO esto, con tus palabras: el sitio muestra el precio en {$currency}; no tenés un tipo de cambio confiable para decirle un equivalente en {$own}; y según la forma de pago que elija puede pagar en su moneda local. En ese caso NO pongas el enlace de cambiar país o moneda (cambiarlo no le va a mostrar {$own}).";
		}
		return $note
			. " Si pide el precio en otra moneda" . ( $own ? " (que no sea {$own})" : ( self::$local ? ' que no sea esa' : '' ) ) . ", dice que está en otro país o que el país detectado no es el suyo: NO conviertas ni estimes montos (no tenés el tipo de cambio ni los precios de otro país); {$how}"
			. " Monedas que muestra el sitio: {$all}. No ofrezcas cambiar país o moneda si no lo pide.";
	}

	/**
	 * Nombre que la persona dejó en el formulario de la ficha (plugin ≥ 1.5.51, localStorage "userName";
	 * llega dentro de "credits"). Solo el nombre de pila, y solo letras: lo escribió la persona.
	 */
	private static function name_note( array $stored ): string {
		$name = trim( (string) preg_replace( "/[^\\p{L}\\p{M} '.-]/u", '', (string) ( $stored['name'] ?? '' ) ) );
		$first = $name !== '' ? mb_substr( (string) preg_split( '/\\s+/', $name )[0], 0, 30 ) : '';
		if ( mb_strlen( $first ) < 2 ) {
			return '';
		}
		$first = mb_convert_case( mb_strtolower( $first ), MB_CASE_TITLE );
		return "\n\nNOMBRE DE LA PERSONA: {$first} (lo dejó en un formulario de este sitio). Llamala por su nombre en el saludo y,"
			. ' después, solo de vez en cuando. No le preguntes cómo se llama.';
	}

	/**
	 * Créditos por descuentos, cuando la conversación trata de eso: el saldo de la
	 * persona y, en una ficha, los canjes de esa formación con la cuenta ya hecha
	 * (le alcanza / cuánto le falta).
	 *
	 * El saldo sale de lo que el navegador ya tiene guardado (el mismo "userEmail"
	 * del bloque de créditos y de la ficha) o, si la persona escribe su email en el
	 * chat, de la API de créditos. En ese caso se devuelve también para que el
	 * navegador lo guarde: queda identificada en todo el sitio. Nunca viaja a la IA
	 * el código de descuento de un canje.
	 *
	 * @return array{0:string,1:?array} [ nota para la IA, { email, balance } a guardar o null ]
	 */
	private static function credits_note( string $message, array $history, ?array $focus, array $stored ): array {
		$typed = preg_match( '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\\.[A-Z]{2,}/i', $message, $m ) ? sanitize_email( $m[0] ) : '';
		$topic = (bool) preg_match( '/cr[eé]dito|canje|canjear/iu', $message );
		if ( ! $topic ) {
			// Si se venía hablando de créditos, los datos siguen viajando en los mensajes
			// siguientes ("dale, contame los pasos"): sin ellos la IA veía que antes había
			// dicho un saldo, no lo encontraba en el contexto y se desdecía.
			foreach ( array_slice( $history, -6 ) as $turn ) {
				if ( preg_match( '/cr[eé]dito|canje/iu', (string) ( $turn['content'] ?? '' ) ) ) {
					$topic = true;
					break;
				}
			}
		}
		if ( ! $topic || ! function_exists( 'oec_credits_api_key' ) || ! oec_credits_api_key() ) {
			return [ '', null ];
		}

		$email   = $typed ?: ( is_email( (string) ( $stored['email'] ?? '' ) ) ? sanitize_email( $stored['email'] ) : '' );
		$balance = ( ! $typed && is_numeric( $stored['balance'] ?? null ) ) ? (int) $stored['balance'] : null;
		$save    = null;
		$failed  = false;
		if ( $email && null === $balance ) {
			self::sse_status( 'Consultando tus créditos...' );
			$balance = self::credits_balance( $email );
			$failed  = null === $balance;
			if ( ! $failed ) {
				$save = [ 'email' => $email, 'balance' => $balance ];
			}
		}

		$lines = [ 'CRÉDITOS POR DESCUENTOS — datos reales para esta respuesta:' ];
		if ( null !== $balance ) {
			$lines[] = "- Saldo: la persona tiene {$balance} créditos (email {$email})." . ( $save ? ' Lo acabás de consultar: decíselo, y contale que su email ya quedó guardado en el sitio (va a ver su saldo arriba, en el menú).' : '' )
				. ( 0 === $balance ? ' Con saldo 0: si todavía no los pidió, en ' . home_url( '/creditos-por-descuentos' ) . ' puede sumar sus créditos de bienvenida.' : '' );
		} elseif ( $failed ) {
			$lines[] = "- No se pudo consultar el saldo de {$email} en este momento: decíselo y pedile que pruebe de nuevo en un rato o lo mire en " . home_url( '/creditos-por-descuentos' ) . '.';
		} else {
			$lines[] = '- Saldo: todavía no se sabe. Si pregunta cuántos créditos tiene o si le alcanzan, pedile el email con el que se inscribe o compra, para consultarlo. Es lo único que hay que pedirle.';
		}

		if ( $focus ) {
			$coupons = self::credits_coupons( (string) ( $focus['edition_uid'] ?? '' ) );
			if ( null === $coupons ) {
				$lines[] = '- Canjes de esta formación: no se pudieron consultar ahora; puede verlos en la ficha, en "Canjea créditos por descuentos".';
			} elseif ( ! $coupons ) {
				$lines[] = '- Esta formación NO tiene descuentos por créditos en este momento (los créditos sirven en las formaciones que tienen el canje habilitado: se ve en cada ficha).';
			} else {
				$lines[] = '- Canjes de esta formación:';
				foreach ( $coupons as $c ) {
					$fits = null === $balance ? '' : ( $balance >= $c['points'] ? ' → LE ALCANZA' : ' → le faltan ' . ( $c['points'] - $balance ) . ' créditos' );
					$lines[] = "  · {$c['percentage']}% de descuento por {$c['points']} créditos" . ( $c['full_payment'] ? ' (con pago completo)' : '' ) . $fits;
				}
			}
		} else {
			$lines[] = '- Cada formación tiene su propio canje (qué descuento y cuántos créditos cuesta): se ve en la ficha de cada una.';
		}
		$lines[] = '- Cómo se canjea: en la ficha de la formación, recuadro "Canjea créditos por descuentos", elige el descuento; le llega un email para confirmar; al confirmarlo se descuentan los créditos y recibe un código de descuento (en pantalla y por email) para cargar en el checkout.';
		$lines[] = '- Cómo se suman: 1 crédito por cada dólar (o equivalente) invertido en formaciones, más los del newsletter semanal. No vencen. Más información: ' . home_url( '/creditos-por-descuentos' );
		$lines[] = 'Usá solo estos números: no inventes saldos, porcentajes ni cantidades de créditos.';
		if ( null !== $balance ) {
			$lines[] = 'El saldo es un dato real consultado por el sitio: si ya se lo dijiste en un mensaje anterior, sigue valiendo. No te corrijas, no digas que no tenés acceso a su cuenta ni que no puede fiarse de ese número.';
		}

		return [ "\n\n" . implode( "\n", $lines ), $save ];
	}

	/* ── Brochure por email (Lead Journey, journey.oe.center) ──────────────
	   En una ficha abierta, la IA ofrece el brochure en PDF una vez por conversación y
	   pide el email. Cuando la persona lo da (o acepta el que el sitio ya conoce), el
	   servidor le pide al Worker que lo mande: el Worker registra a la persona, manda el
	   email firmado por la comunidad y abre el seguimiento. Mismo patrón que los
	   créditos: la IA recibe una nota con lo que pasó y el navegador guarda el email.
	   Sin token configurado no se ofrece nada. */

	const JOURNEY_URL = 'https://journey.oe.center';

	/** Token del Worker: constante OEC_JOURNEY_TOKEN (wp-config) o Tema OEC → Chat IA. */
	private static function journey_token(): string {
		if ( defined( 'OEC_JOURNEY_TOKEN' ) && OEC_JOURNEY_TOKEN ) {
			return (string) OEC_JOURNEY_TOKEN;
		}
		return trim( (string) ( oec_get_options()['oec_journey_token'] ?? '' ) );
	}

	/** "mamoyano@gmail.com" → "m***@gmail.com" (para que la IA pregunte sin repetir el email entero). */
	private static function mask_email( string $email ): string {
		[ $user, $domain ] = array_pad( explode( '@', $email, 2 ), 2, '' );
		return mb_substr( $user, 0, 1 ) . '***@' . $domain;
	}

	/** Regla del prompt en una ficha abierta: cuándo y cómo ofrecer el brochure. */
	private static function brochure_rule( ?array $focus, bool $open, array $stored ): string {
		if ( ! $focus || ! $open || ! self::journey_token() ) {
			return '';
		}
		$known = is_email( (string) ( $stored['email'] ?? '' ) ) ? self::mask_email( sanitize_email( $stored['email'] ) ) : '';
		return "\n\nBROCHURE: esta formación tiene un brochure en PDF con el programa completo, los docentes y toda la información."
			. ' Ofrecelo UNA sola vez por conversación, en una frase al final de una respuesta: cuando pida el programa, el temario, "más información" o un PDF, o después de responder su primera pregunta concreta. Nunca en el saludo ni si ya lo ofreciste antes.'
			. ( $known
				? " El sitio ya conoce su email ({$known}): preguntá \"¿Te envío el brochure a {$known}?\". Si dice que sí, se envía solo; si da otro email, se usa ese."
				: ' Para enviarlo necesitás su email: pedíselo en la misma frase ("¿Te envío el brochure? Decime tu email").' )
			. ' Nunca digas que lo enviaste si un "Dato del sitio" no lo confirma.';
	}

	/**
	 * Oferta del brochure pegada a la pregunta. Con la regla sola en el prompt la IA no
	 * lo ofrecía (le ganaba su propio cierre "¿Querés que te cuente…?"), igual que pasó
	 * con el tuteo y las comparaciones. Va en la primera respuesta a una pregunta real
	 * (no en el saludo) y nunca si ya se ofreció en la conversación.
	 */
	private static function brochure_offer( ?array $focus, bool $open, array $history, array $stored ): string {
		if ( ! $focus || ! $open || ! self::journey_token() ) {
			return '';
		}
		foreach ( $history as $turn ) {
			if ( 'assistant' === ( $turn['role'] ?? '' ) && preg_match( '/brochure/iu', (string) ( $turn['content'] ?? '' ) ) ) {
				return '';
			}
		}
		$known = is_email( (string) ( $stored['email'] ?? '' ) ) ? self::mask_email( sanitize_email( $stored['email'] ) ) : '';
		$ask   = $known
			? "«¿Te envío el brochure a {$known}?»"
			: '«¿Querés que te envíe el brochure en PDF con el programa completo? Decime tu email y te lo mando.»';
		return "[Dato del sitio, no lo escribió la persona: respondé lo que preguntó y cerrá tu respuesta ofreciendo el brochure en PDF, con esta pregunta como ÚLTIMA línea y en lugar de cualquier otra pregunta de cierre: {$ask}]";
	}

	/**
	 * ¿Toca enviar el brochure en este mensaje? Si sí, lo pide al Worker.
	 *
	 * @return array{0:string,1:?array} [ nota para la IA, { email } a guardar en el navegador o null ]
	 */
	private static function brochure_note( string $message, array $history, ?array $focus, bool $open, array $stored, string $cid, string $country ): array {
		$token = self::journey_token();
		if ( ! $focus || ! $open || ! $token ) {
			return [ '', null ];
		}
		$typed  = preg_match( '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $message, $m ) ? sanitize_email( $m[0] ) : '';
		$known  = is_email( (string) ( $stored['email'] ?? '' ) ) ? sanitize_email( $stored['email'] ) : '';
		$asked  = (bool) preg_match( '/brochure|folleto|programa completo|temario|plan de estudios?|\bpdf\b/iu', $message );
		$last_bot = '';
		$offered  = false;
		// Ofrecido = la IA lo nombró o pidió el email ("te lo puedo enviar en PDF… necesito tu email"),
		// o la persona lo pidió hace poco (la respuesta no siempre dice la palabra "brochure").
		foreach ( array_slice( $history, -6 ) as $turn ) {
			$text = (string) ( $turn['content'] ?? '' );
			if ( 'user' === ( $turn['role'] ?? '' ) ) {
				if ( preg_match( '/brochure|folleto|programa completo|temario|plan de estudios?|\bpdf\b/iu', $text ) ) {
					$offered = true;
				}
			} elseif ( 'assistant' === ( $turn['role'] ?? '' ) ) {
				$last_bot = $text;
				if ( preg_match( '/brochure|\bpdf\b|tu (e-?mail|correo)/iu', $last_bot ) ) {
					$offered = true;
				}
			}
		}
		$yes   = (bool) preg_match( '/^\W*(s[ií]|sip|dale|ok|okey|okay|claro|perfecto|genial|bueno|por favor|porfa|env[ií]a(lo|melo)|m[aá]nda(lo|melo)|mandalo)\b/iu', $message );
		$email = '';
		if ( $typed && ( $asked || $offered ) ) {
			$email = $typed;
		} elseif ( $yes && $known && preg_match( '/brochure|\bpdf\b|tu (e-?mail|correo)/iu', $last_bot ) ) {
			$email = $known;
		}
		if ( ! $email ) {
			return [ '', null ];
		}

		$res  = wp_remote_post( apply_filters( 'oec_journey_url', self::JOURNEY_URL ) . '/v1/brochure', [
			'timeout' => 20,
			'headers' => [ 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ],
			'body'    => wp_json_encode( [
				'email'       => $email,
				'chat_cid'    => $cid,
				'training_uid'=> (string) $focus['id'],
				'country'     => $country,
				'locale'      => 'es',
			] ),
		] );
		$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
		$data = 200 === $code ? json_decode( (string) wp_remote_retrieve_body( $res ), true ) : null;
		$pdf  = is_array( $data ) ? (string) ( $data['pdf_url'] ?? '' ) : '';
		$mail = is_array( $data ) && in_array( $data['mode'] ?? '', [ 'live', 'test' ], true );

		if ( ! $data ) {
			$why = 429 === $code ? 'ya se le enviaron varios brochures hoy' : 'no se pudo enviar en este momento';
			return [ "\n\n[Dato del sitio: el brochure NO se envió ({$why}). Decíselo en una frase y contale que el programa completo también está en esta misma página. No ofrezcas el brochure de nuevo.]", null ];
		}
		$link = $pdf ? " Poné también este enlace para que lo descargue ahora mismo: [Descargar el brochure]({$pdf})." : '';
		$note = $mail
			? "\n\n[Dato del sitio: el brochure de «{$focus['title']}» se acaba de enviar a {$email}. Confirmalo en una frase: le llega en unos minutos (que revise también Promociones o Spam).{$link} Después respondé lo que haya preguntado, si preguntó algo. No ofrezcas el brochure de nuevo.]"
			: "\n\n[Dato del sitio: el email quedó registrado ({$email}).{$link} No digas que se lo enviaste por email. No ofrezcas el brochure de nuevo.]";
		return [ $note, [ 'email' => $email ] ];
	}

	/** Saldo de créditos de un email (API de créditos, con la clave del servidor). null = no se pudo. */
	private static function credits_balance( string $email ): ?int {
		$res = wp_remote_get(
			'https://api.onlineeducation.center/contable/api/points/' . rawurlencode( $email ) . '/details',
			[ 'headers' => [ 'X-API-KEY' => oec_credits_api_key() ], 'timeout' => 8 ]
		);
		$data = ( ! is_wp_error( $res ) && 200 === wp_remote_retrieve_response_code( $res ) ) ? json_decode( wp_remote_retrieve_body( $res ), true ) : null;
		return is_array( $data ) && isset( $data['balance'] ) ? (int) $data['balance'] : null;
	}

	/**
	 * Descuentos canjeables por créditos de una edición, de mayor a menor (como el
	 * recuadro de la ficha). Solo porcentaje y créditos: el código del cupón no
	 * sale de acá. Una consulta por edición por hora; null = no se pudo.
	 */
	private static function credits_coupons( string $edition_uid ): ?array {
		if ( ! preg_match( '/^te-[A-Za-z0-9]{14}$/', $edition_uid ) ) {
			return [];
		}
		$key    = 'oec_chat_cup_' . $edition_uid;
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$res  = wp_remote_get(
			'https://api.onlineeducation.center/contable/api/coupons?edition_uid=' . rawurlencode( $edition_uid ),
			[ 'headers' => [ 'X-API-KEY' => oec_credits_api_key() ], 'timeout' => 6 ]
		);
		$data = ( ! is_wp_error( $res ) && 200 === wp_remote_retrieve_response_code( $res ) ) ? json_decode( wp_remote_retrieve_body( $res ), true ) : null;
		if ( ! is_array( $data ) ) {
			return null;
		}
		$today = current_time( 'Y-m-d' ); // el cupón vale hasta terminar su día, en la hora del sitio
		$out   = [];
		foreach ( $data as $c ) {
			if ( (int) ( $c['percentage'] ?? 0 ) > 0 && (int) ( $c['points_value'] ?? 0 ) > 0 && (string) ( $c['expiration'] ?? '' ) >= $today ) {
				$out[] = [ 'percentage' => (int) $c['percentage'], 'points' => (int) $c['points_value'], 'full_payment' => ! empty( $c['full_payment'] ) ];
			}
		}
		usort( $out, static fn( $a, $b ) => $b['percentage'] <=> $a['percentage'] );
		set_transient( $key, $out, HOUR_IN_SECONDS );
		return $out;
	}

	/** Copia de la formación que el plugin guarda al mostrar la ficha (datos completos de la API). */
	private static function plugin_data( string $id ): array {
		// El plugin la guarda con el ID tal como vino en la URL: si llegó en minúsculas
		// ("t-t59022…"), con el ID del catálogo ("t-T59022…") no se encuentra.
		foreach ( array_unique( [ $id, strtolower( $id ) ] ) as $key ) {
			$cached = get_option( 'oec_cache_' . md5( "trainings/{$key}" ) );
			if ( is_array( $cached ) && is_array( $cached['data'] ?? null ) ) {
				return $cached['data'];
			}
		}
		return [];
	}

	/**
	 * Fechas: si la copia del plugin es más nueva que la del catálogo (p. ej. se
	 * extendió la inscripción), mandan esas. Sin esto el chat trataba como cerrada
	 * una formación que la ficha mostraba abierta.
	 */
	private static function focus_dates( array $f ): array {
		$d = self::plugin_data( (string) ( $f['id'] ?? '' ) );
		if ( $d && (int) ( $d['edition_number'] ?? 0 ) === (int) ( $f['edition_number'] ?? 0 ) ) {
			foreach ( [ 'start', 'end', 'enrollment_end' ] as $k ) {
				$v = substr( (string) ( $d[ $k ] ?? '' ), 0, 10 );
				if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) && $v > (string) ( $f[ $k ] ?? '' ) ) {
					$f[ $k ] = $v;
				}
			}
		}
		return $f;
	}

	/**
	 * Las formaciones más destacadas hoy (de una temática o de todo el catálogo), para
	 * cuando el chat se abre desde un lanzador y no hay nada que buscar: primero las
	 * de mayor relevancia para OEC y, a igual relevancia, las que más distintivos
	 * tienen (docentes, tema, certificación, precio); el resto queda en el orden de la API.
	 */
	private static function featured( string $tematica = '', int $n = 5 ): array {
		$index = OEC_AI_Catalog::get_index( true );
		if ( '' !== $tematica ) {
			$index = array_values( array_filter( $index, static fn( $e ) => in_array( $tematica, $e['tags'] ?? [], true ) ) );
		}
		$pool = self::load_formations( array_slice( $index, 0, 40 ) );
		$rank = [];
		foreach ( $pool as $i => $f ) {
			$flags      = (int) ! empty( $f['great_lecturers'] ) + (int) ! empty( $f['great_topic'] ) + (int) ! empty( $f['great_certification'] ) + (int) ! empty( $f['great_price'] );
			$rank[ $i ] = [ -(int) ( $f['relevance'] ?? 1 ), -$flags, $i ];
		}
		asort( $rank );
		$order = array_keys( $rank );
		if ( '' !== $tematica ) {
			return array_values( array_map( static fn( $i ) => $pool[ $i ], array_slice( $order, 0, $n ) ) );
		}
		// Todo el catálogo: una por temática primero, para que "lo mejor de hoy" no
		// sean cinco cursos de la misma área; si faltan, se completa con las siguientes.
		$picked = [];
		$areas  = [];
		foreach ( $order as $i ) {
			$area = (string) ( $pool[ $i ]['tematicas'][0] ?? '' );
			if ( count( $picked ) < $n && ( '' === $area || ! isset( $areas[ $area ] ) ) ) {
				$picked[ $i ]   = $pool[ $i ];
				$areas[ $area ] = true;
			}
		}
		foreach ( $order as $i ) {
			if ( count( $picked ) < $n && ! isset( $picked[ $i ] ) ) {
				$picked[ $i ] = $pool[ $i ];
			}
		}
		return array_values( $picked );
	}

	/**
	 * Imágenes que acompañan la respuesta, elegidas por el sitio (no por la IA):
	 * - la foto de cada docente que la respuesta nombra;
	 * - en una ficha, los logos de los avales cuando la respuesta habla de avales, y
	 *   la muestra del certificado cuando la persona pregunta por él.
	 * El navegador no repite una imagen que ya mostró en la misma conversación.
	 *
	 * @return array<int,array{kind:string,src:string,name:string}>
	 */
	private static function reply_media( string $reply, string $message, array $formations, ?array $focus ): array {
		// La respuesta, burbuja por burbuja: cada imagen va en la burbuja que nombra al
		// docente o al aval ("at"), no todas juntas al final.
		$parts = array_values( array_filter( array_map( 'trim', explode( '|||', $reply ) ), 'strlen' ) );
		$norm  = array_map( static fn( $p ) => ' ' . self::title_norm( $p ) . ' ', $parts );
		$where = static function ( array $forms ) use ( $norm ): ?int {
			foreach ( $norm as $i => $text ) {
				foreach ( $forms as $form ) {
					if ( '' !== $form && str_contains( $text, ' ' . $form . ' ' ) ) {
						return $i;
					}
				}
			}
			return null;
		};
		$last = max( 0, count( $parts ) - 1 );
		$out  = [];
		$seen = [];
		foreach ( $formations as $f ) {
			foreach ( $f['teachers'] ?? [] as $t ) {
				$src = self::cdn_image( (string) ( $t['photo'] ?? '' ), 300 );
				if ( ! $src || isset( $seen[ $src ] ) || count( $out ) >= 4 ) {
					continue;
				}
				// "Lic. Horacio Anselmi" → nombre y apellido juntos, sin el título (con tres o
				// más palabras alcanzan las dos primeras o las dos últimas). El apellido solo
				// no: "García" traía la foto de otro docente.
				$n     = trim( preg_replace( '/\b(lic|lda|ldo|dr|dra|mg|mgtr|msc|mtra|mtro|prof|profa|pf|phd|ing|kin|klgo|esp|tec)\b\.?/iu', ' ', self::title_norm( (string) ( $t['name'] ?? '' ) ) ) );
				$words = explode( ' ', trim( preg_replace( '/\s+/', ' ', $n ) ) );
				if ( count( $words ) < 2 ) {
					continue;
				}
				$forms = array_filter(
					array_unique( [ implode( ' ', $words ), implode( ' ', array_slice( $words, 0, 2 ) ), implode( ' ', array_slice( $words, -2 ) ) ] ),
					static fn( $form ) => strlen( $form ) >= 8
				);
				$at = $where( $forms );
				if ( null !== $at ) {
					$seen[ $src ] = true;
					$out[]        = [ 'kind' => 'teacher', 'src' => $src, 'name' => trim( preg_replace( '/\s+,/', ',', (string) $t['name'] ) ), 'at' => $at ];
				}
			}
		}
		if ( $focus ) {
			$d = self::plugin_data( (string) $focus['id'] );
			if ( preg_match( '/\baval|avalad|respald|certific/iu', $reply ) ) {
				$n = 0;
				foreach ( $d['supports']['data'] ?? $d['supports'] ?? [] as $s ) {
					$src   = self::cdn_image( (string) ( $s['logo_gse'] ?? $s['thumb'] ?? '' ), 240 );
					$name  = (string) ( $s['name'] ?? '' );
					$short = (string) ( $s['short_name'] ?? '' );
					$at    = $name ? $where( array_filter( [ self::title_norm( $name ), strlen( $short ) >= 3 ? self::title_norm( $short ) : '' ] ) ) : null;
					if ( $src && null !== $at && $n++ < 4 ) {
						$out[] = [ 'kind' => 'logo', 'src' => $src, 'name' => $name, 'at' => $at ];
					}
				}
			}
			if ( preg_match( '/certificad|diploma|t[ií]tulo/iu', $message ) ) {
				foreach ( $d['certificates']['data'] ?? $d['certificates'] ?? [] as $c ) {
					$src = self::cdn_image( (string) ( $c['thumb'] ?? '' ), 480 );
					if ( $src ) {
						$out[] = [ 'kind' => 'cert', 'src' => $src, 'name' => (string) ( $c['name'] ?? 'Certificado' ), 'at' => $where( [ 'certificado', 'diploma' ] ) ?? $last ];
						break;
					}
				}
			}
		}
		return $out;
	}

	/** ¿Es solo un saludo o un pedido genérico de información? ("Hola", "buenas, info", "quiero más información") */
	private static function is_greeting( string $message ): bool {
		$m = trim( preg_replace( '/[^\p{L}\s]+/u', ' ', mb_strtolower( $message ) ) );
		return mb_strlen( $m ) <= 40
			&& (bool) preg_match( '/^(hola+|holis|buenas|buen d[ií]a|buenos d[ií]as|buenas (tardes|noches)|hi|hello|info|informaci[oó]n|m[aá]s info(rmaci[oó]n)?|quiero (m[aá]s )?info(rmaci[oó]n)?|quisiera (m[aá]s )?info(rmaci[oó]n)?|me interesa)(\s+(hola|buenas|que tal|qu[eé] tal|como (est[aá]n?|va)|info|informaci[oó]n|por favor|quiero info(rmaci[oó]n)?|me interesa|quisiera info(rmaci[oó]n)?|m[aá]s info(rmaci[oó]n)?))*$/u', preg_replace( '/\s+/u', ' ', $m ) );
	}

	/** "Perú (PE)" — nombre del país en español si el servidor lo sabe; si no, el código. */
	private static function country_label( string $country ): string {
		$name = class_exists( '\\Locale' ) ? (string) \Locale::getDisplayRegion( '-' . $country, 'es' ) : '';
		return $name && $name !== $country ? "{$name} ({$country})" : $country;
	}

	/** ¿Se viene hablando de precio o moneda? (el mensaje lo nombra, o hace poco se ofreció cambiarla) */
	private static function talks_about_currency( string $message, array $history ): bool {
		if ( preg_match( '/precio|cu[aá]nto|sale|cuesta|vale|d[oó]lar|usd|euro|eur\b|peso|moneda|divisa|pa[ií]s|cambi|ya lo hice|listo|ya est[aá]/iu', $message ) ) {
			return true;
		}
		foreach ( array_slice( $history, -6 ) as $turn ) {
			if ( preg_match( '/oec-region|\(REGION\)|Cambiar pa[ií]s o moneda/iu', (string) ( $turn['content'] ?? '' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** Moneda local del usuario cuando el sitio no la cotiza: [ code, name, rate, date, base ] o null. */
	private static ?array $local = null;

	/** Monedas locales que se nombran por su nombre; el resto sale del sistema (intl) solo con su código. */
	private const LOCAL_CURRENCIES = [
		'PE' => [ 'PEN', 'soles' ],            'CR' => [ 'CRC', 'colones' ],        'UY' => [ 'UYU', 'pesos uruguayos' ],
		'PY' => [ 'PYG', 'guaraníes' ],        'BR' => [ 'BRL', 'reales' ],
		'GT' => [ 'GTQ', 'quetzales' ],        'DO' => [ 'DOP', 'pesos dominicanos' ], 'HN' => [ 'HNL', 'lempiras' ],
		'NI' => [ 'NIO', 'córdobas' ],
	];

	/**
	 * Tipo de cambio de referencia para decir un precio en la moneda del país
	 * cuando el sitio no la cotiza (soles, colones…). Tabla pública de
	 * open.er-api.com, una vez cada 12 h para todo el sitio; si falla, no se
	 * ofrece equivalente. Sin Venezuela, Cuba ni Bolivia: tienen un cambio oficial y
	 * otro paralelo muy distintos, y el número daría una idea equivocada.
	 */
	private static function local_currency( string $country, string $currency ): ?array {
		if ( in_array( $country, [ 'VE', 'CU', 'BO' ], true ) ) {
			return null;
		}
		[ $code, $name ] = self::LOCAL_CURRENCIES[ $country ] ?? [ '', '' ];
		if ( ! $code && class_exists( '\\NumberFormatter' ) ) {
			$code = (string) ( new \NumberFormatter( 'es_' . $country, \NumberFormatter::CURRENCY ) )->getTextAttribute( \NumberFormatter::CURRENCY_CODE );
			$name = $code;
		}
		if ( ! preg_match( '/^[A-Z]{3}$/', $code ) || $code === $currency || in_array( $code, self::PRICE_CURRENCIES, true ) || 'XXX' === $code ) {
			return null;
		}
		$fx = get_transient( 'oec_chat_fx' );
		if ( ! is_array( $fx ) ) {
			$res  = wp_remote_get( 'https://open.er-api.com/v6/latest/USD', [ 'timeout' => 3 ] );
			$data = ( ! is_wp_error( $res ) && 200 === wp_remote_retrieve_response_code( $res ) ) ? json_decode( wp_remote_retrieve_body( $res ), true ) : null;
			if ( ! is_array( $data ) || 'success' !== ( $data['result'] ?? '' ) || empty( $data['rates'] ) ) {
				set_transient( 'oec_chat_fx', [ 'rates' => [] ], 30 * MINUTE_IN_SECONDS );
				return null;
			}
			$fx = [ 'rates' => $data['rates'], 'time' => (int) ( $data['time_last_update_unix'] ?? time() ) ];
			set_transient( 'oec_chat_fx', $fx, 12 * HOUR_IN_SECONDS );
		}
		$to   = (float) ( $fx['rates'][ $code ] ?? 0 );
		$from = (float) ( $fx['rates'][ $currency ] ?? 0 );
		if ( $to <= 0 || $from <= 0 ) {
			return null;
		}
		return [ 'code' => $code, 'name' => $name, 'rate' => $to / $from, 'base' => $currency, 'date' => wp_date( 'j \\d\\e F', $fx['time'] ?? time() ) ];
	}

	/** " (aprox. PEN 1.370)" al lado de un precio, si hay moneda local de referencia. */
	private static function approx( float $amount, string $cur ): string {
		if ( ! self::$local || $amount <= 0 || $cur !== self::$local['base'] ) {
			return '';
		}
		$v = $amount * self::$local['rate'];
		// Redondeo "de referencia": 2 cifras menos que el número, para que no parezca exacto
		$step = $v >= 100000 ? 1000 : ( $v >= 10000 ? 100 : ( $v >= 1000 ? 10 : 1 ) );
		return ' (aprox. ' . self::$local['code'] . ' ' . number_format( round( $v / $step ) * $step, 0, ',', '.' ) . ')';
	}

	/** ¿El mensaje habla de una ficha que vio antes? ("las que vi", "la anterior", "compará") */
	private static function refers_to_seen( string $message ): bool {
		return (bool) preg_match( '/(?<![\p{L}])(vi|ví|viste|vimos|mir[eé]|miraba|anterior(es)?|las? otras?|el otro|fichas?|esas|esa otra|compar\p{L}+)(?![\p{L}])/iu', $message );
	}

	/** ¿Pide comparar formaciones? ("comparame", "diferencias", "cuál conviene", "en una tabla") */
	private static function asks_comparison( string $message ): bool {
		return (bool) preg_match( '/(?<![\p{L}])(compar\p{L}*|diferencias?|vs\.?|versus|tabla|cu[aá]l (me )?conviene|cu[aá]l es mejor)(?![\p{L}])/iu', $message );
	}

	/**
	 * ¿Pide el precio de varias a la vez? ("¿cuánto sale cada uno?", "precio de
	 * los tres", "¿y esos cuánto cuestan?"). En una ficha las alternativas van sin
	 * precio: sin esto, la IA anunciaba "los precios son estos" y no daba ninguno.
	 */
	private static function asks_many_prices( string $message ): bool {
		return (bool) preg_match( '/(?<![\p{L}])(cu[aá]nto|precios?|sale[n]?|cuesta[n]?|vale[n]?|valores?|costos?)(?![\p{L}])/iu', $message )
			&& (bool) preg_match( '/(?<![\p{L}])(cada (uno|una)|c\/u|ambos|ambas|los (dos|tres|cuatro)|las (dos|tres|cuatro)|est[oa]s|es[oa]s|ell[oa]s|tod[oa]s|precios|salen|cuestan|valen)(?![\p{L}])/iu', $message );
	}

	/**
	 * En una ficha, ¿usa el chat como buscador de OTRAS formaciones? ("Vbt",
	 * "cursos de natación", "¿tienen algo de nutrición?"). Tiene que nombrar algo
	 * que está en el título o los docentes de otras ($asked) y no de esta, y pedirlo
	 * como búsqueda: con palabras de búsqueda o en pocas palabras sin preguntar por
	 * la formación de la página ("¿sirve para fútbol?" es sobre esta, no una búsqueda).
	 * Pedir un listado ("todos los de VBT", "¿cuáles hay de simposios?", "¿hay otras
	 * formaciones?") o escribir el nombre de otra formación ($named) también es buscar.
	 */
	private static function browses_catalog( string $message, array $focus, array $asked, bool $named = false ): bool {
		$m = mb_strtolower( $message );
		if ( $named || preg_match( '/(?<![\p{L}])(otr[oa]s (cursos?|formaci\p{L}+|opciones|capacitaci\p{L}+)|hay otr[oa]s|tod[oa]s l[oa]s (de|que|cursos?|formaci\p{L}+|webinars?|talleres|simposios?|congresos?)|cu[aá]les hay|(cursos?|formaci\p{L}+|webinars?|algo) (gratis|gratuit\p{L}*))(?![\p{L}])/u', $m ) ) {
			return true;
		}
		$here = [ 'title' => $focus['title'] ?? '', 'teachers' => array_column( (array) ( $focus['teachers'] ?? [] ), 'name' ) ];
		if ( ! $asked || self::names_entry( $message, $here, 3 ) ) {
			return false;
		}
		if ( preg_match( '/(?<![\p{L}])(busc\p{L}*|cursos? (de|sobre|en)|formaci\p{L}+ (de|sobre|en)|capacitaci\p{L}+ (de|sobre|en)|ten[eé]s algo|tienen (algo|alg[uú]n|cursos?|formaci\p{L}+)|hay (algo|alg[uú]n|cursos?|formaci\p{L}+)|qu[eé] (hay|tienen) (de|sobre)|recomend\p{L}*)(?![\p{L}])/u', $m ) ) {
			return true;
		}
		$words = preg_split( '/\s+/u', trim( preg_replace( '/[^\p{L}\p{N}\s]+/u', ' ', $m ) ) );
		return count( $words ) <= 3
			&& ! preg_match( '/(?<![\p{L}])(est[ea]|esto|ac[aá]|aqu[ií]|sirve|incluye|tiene|es|est[aá]|cu[aá]ndo|cu[aá]nto|precio|dura|dicta|certific\p{L}*|inscrib\p{L}*|pag\p{L}*|cuotas?|empieza|horarios?|vale|cuesta|grabad\p{L}*|m[oó]dulos?|docentes?|requisitos?)(?![\p{L}])/u', $m );
	}

	/**
	 * Formaciones de las últimas respuestas del chat (por su enlace o por su título).
	 * "Comparalas" se refiere a ellas: si no venían en el contexto, la tabla salía sin
	 * fotos ni precios, o con un precio de otra formación tomado de la conversación.
	 */
	private static function history_ids( array $history ): array {
		$text = '';
		foreach ( array_slice( $history, -6 ) as $m ) {
			if ( 'assistant' === ( $m['role'] ?? '' ) ) {
				$text .= "\n" . (string) ( $m['content'] ?? '' );
			}
		}
		if ( '' === trim( $text ) ) {
			return [];
		}
		preg_match_all( '/t-[A-Za-z0-9]{14}/', $text, $m );
		$ids = $m[0];
		foreach ( OEC_AI_Catalog::get_index( true ) as $e ) {
			if ( self::title_named( (string) $e['title'], $text ) ) {
				$ids[] = $e['id'];
			}
		}
		return array_slice( array_values( array_unique( $ids ) ), 0, 6 );
	}

	/** La respuesta es una comparación en tabla: necesita más largo (stream_anthropic()). */
	private static bool $comparing = false;

	/** ¿Va la lista de derivaciones a una persona en esta consulta? (ver wants_human()) */
	private static bool $derive = true;

	/** ¿El mensaje plantea un problema o pide contacto humano? (habilita ofrecer WhatsApp) */
	private static function wants_human( string $message ): bool {
		return (bool) preg_match(
			'/regal|obsequi|tercero|a nombre de|para (mi|mis|un|una|el|la|otro|otra) (novi|hij|espos|marido|mujer|pareja|herman|amig|mam|pap|padre|madre|sobrin|niet|prim|emplead|alumn|pacient|colega|compa|jef|entrenador|m[eé]dic|doctor|profe|client)|error|no puedo|no pude|no (me |lo |la |me lo |me la |se )*(toma|acepta|reconoce|sirve|funcion|anda|carga|deja|aplica|valida|pasa)|no me deja|no me dej|no funciona|no anda|no carga|falla|fall[oó]|rechaz|inv[aá]lid|no es v[aá]lid|no (se )?aplica|problema|reclamo|queja|devoluci|reembols|darme de baja|whats|persona|humano|alguien|asesor|vendedor|hablar|llamar|tel[eé]fono|contact|ya pagu|no recib|no me lleg|empresa|instituci|convenio|factura/iu',
			$message
		);
	}

	private static function ctx_key( array $ctx ): string {
		if ( 'formacion' === $ctx['mode'] ) {
			return 'formacion:' . $ctx['id'];
		}
		if ( 'live' === $ctx['mode'] || 'campana' === $ctx['mode'] ) {
			return $ctx['mode'];
		}
		return 'tematica' === $ctx['mode'] ? 'tematica:' . $ctx['tematica'] : 'catalogo';
	}

	/** Fichas que la persona miró antes en esta conversación (las 3 más recientes, sin la actual). */
	private static function visited_fichas( array $history, string $current_id = '' ): array {
		$ids = [];
		foreach ( array_reverse( $history ) as $turn ) {
			if ( preg_match( '/^formacion:(t-[A-Za-z0-9]{14})$/', (string) ( $turn['ctx'] ?? '' ), $m )
				&& $m[1] !== $current_id && ! in_array( $m[1], $ids, true ) ) {
				$ids[] = $m[1];
				if ( count( $ids ) >= 3 ) {
					break;
				}
			}
		}
		return $ids;
	}

	/* ── Streaming handler (SSE) ────────────────────────────── */

	public static function handle_stream( WP_REST_Request $request ): void {
		$t0 = microtime( true ); // tiempos para el registro

		while ( ob_get_level() ) {
			ob_end_flush();
		}
		@ini_set( 'output_buffering', 'off' );    // phpcs:ignore
		@ini_set( 'zlib.output_compression', false ); // phpcs:ignore
		@ini_set( 'implicit_flush', '1' );            // phpcs:ignore
		@set_time_limit( 0 );                          // phpcs:ignore
		// Apache/LiteSpeed: sin gzip, que retiene la respuesta hasta el final
		if ( function_exists( 'apache_setenv' ) ) {
			@apache_setenv( 'no-gzip', '1' );          // phpcs:ignore
		}

		header( 'Content-Type: text/event-stream' );
		header( 'Cache-Control: no-cache, no-transform' );
		header( 'X-Accel-Buffering: no' );
		header( 'X-LiteSpeed-Cache-Control: no-cache' );

		// Relleno inicial: fuerza el envío de las cabeceras
		if ( ! empty( $_GET['nopad'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			self::$sse_pad = 0;
		}
		self::sse_flush( '' );

		$opts    = oec_get_options();
		$api_key = $opts['oec_anthropic_key'] ?? '';

		if ( ! $api_key ) {
			self::sse_data( [ 'message' => 'Asistente no configurado.' ] );
			exit;
		}

		$ip    = sanitize_text_field( $_SERVER['REMOTE_ADDR'] ?? '0' );
		$r_key = 'oec_chat_rate_' . md5( $ip );
		$count = (int) get_transient( $r_key );
		if ( $count >= self::RATE_LIMIT ) {
			self::sse_data( [ 'message' => 'Demasiadas consultas. Esperá un momento.' ] );
			exit;
		}
		set_transient( $r_key, $count + 1, MINUTE_IN_SECONDS );

		$message       = $request->get_param( 'message' );
		$history       = $request->get_param( 'history' );
		self::abuse_guard( $request, $ip, (string) $message, (array) $history, $t0 );
		$country       = strtoupper( $request->get_param( 'country' ) );
		$currency      = strtoupper( $request->get_param( 'currency' ) );
		$mentioned_ids = $request->get_param( 'mentioned_ids' );
		// País y moneda vienen del selector del sitio (o de la detección por IP). La
		// API de precios solo cotiza PRICE_CURRENCIES: con otra moneda, USD.
		$country  = preg_match( '/^[A-Z]{2}$/', $country ) ? $country : '';
		$currency = $country ? ( in_array( $currency, self::PRICE_CURRENCIES, true ) ? $currency : 'USD' ) : '';
		self::$local = $country ? self::local_currency( $country, $currency ) : null;

		// Rol según la página: ficha de formación, landing de temática o catálogo
		$ctx   = self::resolve_context( $request->get_param( 'context' ) );
		$focus = 'formacion' === $ctx['mode'] ? self::focus_formation( $ctx['id'] ) : null;
		// El mensaje lo puso un lanzador del sitio (globo, "Pregúntanos"), no lo tipeó la persona
		$launch = (bool) $request->get_param( 'launch' );
		if ( $focus ) {
			$focus['user_country'] = (string) $country;
		}
		$open  = true;
		$closed = [];
		$others = [];
		$visited = self::visited_fichas( (array) $history, $focus['id'] ?? '' );
		$compare = self::$comparing = self::asks_comparison( (string) $message );
		$many    = ! $compare && self::asks_many_prices( (string) $message ); // precios de las que ya nombró el chat
		// En una ficha, una búsqueda de otras formaciones ("Vbt") se responde como en
		// el home: buscador completo y tarjetas. Antes la IA las nombraba sin enlace ni
		// tarjeta y volvía a vender la de la página.
		$browsing = null;
		if ( $focus && ! $launch && ! $compare && ! $many && ! self::is_greeting( (string) $message ) ) {
			$asked = array_filter(
				self::rank( OEC_AI_Catalog::get_index( true ), $message, '', self::MAX_RESULTS ),
				static fn( $e ) => $e['id'] !== $focus['id'] && self::names_entry( $message, $e, 3 ) // también siglas: "VBT"
			);
			// Escribió el nombre de otra formación: va a buscarla, no a preguntar por esta
			// (con "ejercicio físico en patologías metabólicas" la presentaba como la de la página).
			$named = (bool) array_filter( OEC_AI_Catalog::get_index( true ), static fn( $e ) => $e['id'] !== $focus['id'] && mb_strlen( (string) $e['title'] ) >= 15
				&& self::title_named( (string) $e['title'], (string) $message ) && ! self::title_named( (string) $e['title'], (string) $focus['title'] ) );
			if ( self::browses_catalog( (string) $message, $focus, $asked, $named ) ) {
				[ $browsing, $focus, $visited ] = [ $focus, null, [] ];
			}
		}
		// Fuera de una ficha, las ya vistas solo entran si el mensaje habla de ellas
		// ("las que vi", "la anterior", "compará"): si no, la IA las recomendaba de
		// más. Y cuando habla de ellas van solas, sin relleno del buscador.
		$recall = $visited && ! $focus && self::refers_to_seen( (string) $message );
		if ( ! $focus && ! $recall ) {
			$visited = [];
		}

		if ( $focus ) {
			// Ficha: va siempre esa formación completa + hasta 3 alternativas. Sin
			// ampliación con IA: no hay que buscar, la formación ya está elegida.
			self::sse_status( 'Revisando esta formación...' );
			$index  = OEC_AI_Catalog::get_index( true );
			$open   = in_array( $focus['id'], array_column( $index, 'id' ), true ) && self::enrollment_open( $focus );
			// Alternativas: lo que el usuario nombra (si la palabra está en el título o
			// los docentes: "inscripción" o "abrir" coinciden por azar con cualquier
			// ficha) y, después, las más parecidas a esta formación.
			$asked = array_filter(
				self::rank( $index, $message, '', self::MAX_RESULTS ),
				static fn( $e ) => self::names_entry( $message, $e )
			);
			$similar = self::rank( $index, $focus['title'] . ' ' . implode( ' ', $focus['tematicas'] ?? [] ), '', self::MAX_RESULTS );
			$picked  = [];
			foreach ( $focus['parents'] as $p ) {
				$picked[ $p['id'] ] = [ 'id' => $p['id'] ]; // la incluyen: van con sus datos y precio reales
			}
			foreach ( $visited as $vid ) {
				$picked[ $vid ] = [ 'id' => $vid ]; // fichas que miró antes: para comparar con datos reales
			}
			foreach ( $compare || $many ? self::history_ids( (array) $history ) : [] as $hid ) {
				if ( $hid !== $focus['id'] ) {
					$picked[ $hid ] = [ 'id' => $hid ]; // las que ya le nombró el chat ("comparalas")
				}
			}
			// Si pide comparar ("todos los cursos de voley"), van todas las que nombra.
			$cap = $compare || $many ? self::MAX_RESULTS - 1 : max( 3, count( $visited ) + count( $focus['parents'] ) + 1 );
			// "¿Cuánto sale cada uno?": solo las que ya nombró, sin sumar parecidas.
			foreach ( $many && count( $picked ) ? [] : array_merge( array_slice( array_values( $asked ), 0, $compare ? $cap : 2 ), $similar ) as $e ) {
				if ( $e['id'] !== $focus['id'] && count( $picked ) < $cap ) {
					$picked[ $e['id'] ] ??= $e;
				}
			}
			$others     = self::load_formations( array_values( $picked ) );
			$formations = array_merge( [ $focus ], $others );
		} else {
			self::sse_status( 'Analizando tu consulta...' );
			// Mensaje de un lanzador (globo, "Pregúntanos"): no hay nada que buscar ni
			// ampliar; van las más destacadas de la landing o de todo el catálogo.
			$expanded = $launch ? $message : self::expand_query( $api_key, $message );

			self::sse_status( 'Revisando el catálogo de formaciones...' );
			$extra      = trim( substr( $expanded, strlen( $message ) ) ); // solo la ampliación de la IA
			if ( $launch ) {
				$formations = 'live' === $ctx['mode'] || 'campana' === $ctx['mode']
					? self::load_formations( array_map( static fn( $id ) => [ 'id' => $id ], array_slice( 'live' === $ctx['mode'] ? self::live_ids() : self::campaign_ids(), 0, 5 ) ) )
					: self::featured( 'tematica' === $ctx['mode'] ? $ctx['tematica'] : '' );
			} elseif ( 'live' === $ctx['mode'] ) {
				$formations = self::prefilter_live( $message, $extra );
			} elseif ( 'campana' === $ctx['mode'] ) {
				$formations = self::prefilter_campaign( $message, $extra );
			} else {
				$formations = 'tematica' === $ctx['mode']
					? self::prefilter_tematica( $message, $extra, $ctx['tematica'] )
					: self::prefilter( $message, $extra );
				// Pregunta por LIVE o por formaciones en vivo desde otra página: van
				// también las LIVE (las primeras por fecha de inicio), con sus datos reales.
				if ( self::asks_live( (string) $message ) ) {
					$formations = self::merge_mentioned( $formations, array_slice( self::live_ids(), 0, 6 ) );
				}
				// Pregunta por la campaña, promos o descuentos: van las de la campaña (las más relevantes).
				if ( self::asks_campaign( (string) $message ) ) {
					$formations = self::merge_mentioned( $formations, array_slice( self::campaign_ids(), 0, 6 ) );
				}
			}
			$formations = $recall
				? self::merge_mentioned( [], $visited )
				: self::merge_mentioned( $formations, (array) $mentioned_ids );
			if ( $compare ) {
				// Primero las que ya le nombró el chat ("comparalas"), después las de la búsqueda.
				$formations = self::merge_mentioned( self::merge_mentioned( [], self::history_ids( (array) $history ) ), array_column( $formations, 'id' ) );
			}
			$closed     = self::prefilter_closed( $message, $formations, $extra );
		}

		$prices = [];
		if ( $country && $currency && ! empty( $formations ) ) {
			self::sse_status( 'Consultando precios actualizados...' );
			// En una ficha se cotiza la formación de la página y, de las otras, solo
			// las que hacen falta: si pide comparar, las que ya miró y las que la
			// incluyen. Con precios de alternativas sueltas a la vista, el modelo los
			// mezclaba (p. ej. dos cursos de voley del mismo docente).
			$ids = array_column( $formations, 'id' );
			if ( $focus && ! $compare ) {
				$keep = array_merge( [ $focus['id'] ], $visited, array_column( $focus['parents'], 'id' ), $many ? self::history_ids( (array) $history ) : [] );
				$ids  = array_values( array_intersect( $ids, $keep ) );
			}
			$prices = self::fetch_prices( $ids, $country, $currency );
			// Sin el precio de la formación de la página no va ninguno: con el de otra
			// a la vista, lo daba como si fuera el de esta (así salieron los 420.000).
			if ( $focus && empty( $prices[ $focus['id'] ] ) ) {
				$prices = [];
			}
		}

		self::sse_status( 'Preparando la respuesta...' );
		// En la promo y en LIVE también van formaciones de afuera: cada una dice si es de la página.
		if ( 'campana' === $ctx['mode'] ) {
			self::$page_tag = [ 'ids' => array_flip( self::campaign_ids() ), 'in' => "Promo «{$ctx['title']}»: participa", 'out' => "Promo «{$ctx['title']}»: NO participa (precio normal)" ];
		} elseif ( 'live' === $ctx['mode'] ) {
			self::$page_tag = [ 'ids' => array_flip( self::live_ids() ), 'in' => 'LIVE: sí', 'out' => 'LIVE: no (fuera de la selección LIVE)' ];
		}
		$total            = count( OEC_AI_Catalog::get_index( true ) );
		$detailed_modules = self::asks_about_content( $message );
		if ( $focus ) {
			$context = "FORMACIÓN DE ESTA PÁGINA:\n" . self::format_focus( $focus, $prices[ $focus['id'] ] ?? null, $open );
			if ( $others ) {
				self::$price_in_ficha = true;
				$context .= "\n\n---\n\nOTRAS FORMACIONES (NO son la de esta página: sus datos nunca se usan para describir la de esta página; ofrecelas, nombrándolas, solo si la de esta página no es lo que busca o está cerrada):\n\n"
					. self::build_context( $others, $prices, false, [] );
				self::$price_in_ficha = false;
			}
		} else {
			// Las fichas que ya miró van aparte y primero: mezcladas con el resto,
			// "las que vi" terminaba siendo cualquier formación del contexto.
			$seen_f = array_values( array_filter( $formations, static fn( $f ) => in_array( $f['id'], $visited, true ) ) );
			$rest_f = array_values( array_filter( $formations, static fn( $f ) => ! in_array( $f['id'], $visited, true ) ) );
			$context = $seen_f
				? "FICHAS QUE LA PERSONA YA MIRÓ EN ESTA CONVERSACIÓN:\n\n" . self::build_context( $seen_f, $prices, false, [] )
					. ( $rest_f ? "\n\n---\n\nRESTO DEL CATÁLOGO PARA ESTA CONSULTA:\n\n" . self::build_context( $rest_f, $prices, $detailed_modules, $closed ) : '' )
				: self::build_context( $formations, $prices, $detailed_modules, $closed );
		}
		$messages = self::build_messages( (array) $history, $message, self::ctx_key( $ctx ) );

		$by_id_all = array_column( $formations, 'title', 'id' );
		$seen      = array_values( array_filter( array_map( static fn( $id ) => $by_id_all[ $id ] ?? '', $visited ) ) );
		$mode = self::mode_prompt( $browsing ? [ 'mode' => 'catalogo' ] : $ctx, $open, $seen, $focus['parents'] ?? [] );
		// El contacto por WhatsApp no se ofrece "por las dudas". Con la regla sola la
		// IA lo agregaba igual ("si te da error, escribinos…"), así que la lista de
		// derivaciones solo viaja cuando la persona plantea un problema o pide contacto.
		self::$derive = self::wants_human( (string) $message );
		$mode .= self::region_note( $country, $currency, (bool) $request->get_param( 'region' ) );
		$mode .= self::uses_vos( $country )
			? "\nTRATAMIENTO: voseo rioplatense (\"podés\", \"tenés\", \"contame\", \"inscribite\")."
			: "\nTRATAMIENTO: tuteo neutro de Latinoamérica y España (\"puedes\", \"tienes\", \"cuéntame\", \"inscríbete\", \"escríbenos\"), aunque los mensajes anteriores del chat estén en voseo. Nunca voseo (\"podés\", \"tenés\", \"querés\", \"contame\") ni \"usted\" ni \"vosotros\".";
		// Saludo en una ficha ("Hola" del globo o del botón de contacto): la regla sola
		// daba una presentación tibia que terminaba en "¿qué querés saber?". La
		// indicación va pegada al saludo, con lo que tiene que decir.
		if ( ! $focus && $launch ) {
			$where = 'tematica' === $ctx['mode'] ? 'la página de formaciones de «' . ( $ctx['title'] ?? $ctx['tematica'] ) . '»' : ( 'live' === $ctx['mode'] ? 'la página LIVE (las mejores formaciones en vivo)' : ( 'campana' === $ctx['mode'] ? 'la página de la promo «' . $ctx['title'] . '» (las formaciones con descuento)' : 'el sitio' ) );
			$last  = count( $messages ) - 1;
			$messages[ $last ]['content'] .= "\n\n[Dato del sitio, no lo escribió la persona: acaba de abrir el chat desde {$where} con esa pregunta."
				. ' Las formaciones del contexto son las más destacadas de hoy. Respondé en 3 mensajes separados por |||:'
				. ' 1) saludo de una línea;'
				. ' 2) tres formaciones del contexto' . ( 'tematica' === $ctx['mode'] ? '' : ', de áreas distintas si se puede' ) . ', cada una en una viñeta con su nombre en negrita y SU porqué en una línea con datos concretos (quién la dicta, aval, alumnos u opiniones, descuento vigente, cierre de inscripción cercano);'
				. ' 3) una pregunta para afinar: a qué se dedica o qué quiere lograr.'
				. ' No expliques cómo funciona el sitio ni listes más de tres.]';
		}
		if ( $focus && ! $open && ( $launch || self::is_greeting( (string) $message ) ) ) {
			// Inscripción cerrada: nadie sabe cuándo reabre. Es la ocasión de ofrecer
			// formaciones parecidas que sí están abiertas.
			$last = count( $messages ) - 1;
			$messages[ $last ]['content'] .= "\n\n[Dato del sitio, no lo escribió la persona: acaba de abrir el chat desde la ficha de «{$focus['title']}», que tiene la INSCRIPCIÓN CERRADA."
				. ' No hay fecha de reapertura: la decide el organizador y ni el sitio ni vos la conocen (no la estimes).'
				. ' Respondé en 3 mensajes separados por |||:'
				. ' 1) decile con claridad que hoy no se puede inscribir y que no hay fecha de reapertura, y que puede dejar sus datos en el formulario "Avísame cuando abra inscripciones" de esta misma página para que le avisemos;'
				. ' 2) recomendale dos o tres de las "OTRAS FORMACIONES" del contexto, las más parecidas, que SÍ están abiertas: cada una en una viñeta, con su nombre en negrita y su porqué con datos concretos (quién la dicta, aval, precio con descuento, cierre de inscripción);'
				. ' 3) una pregunta para afinar: qué buscaba en esta formación.]';
		}
		if ( $focus && $open && ( $launch || self::is_greeting( (string) $message ) ) ) {
			$last = count( $messages ) - 1;
			$messages[ $last ]['content'] .= "\n\n[Dato del sitio, no lo escribió la persona: acaba de abrir el chat desde la ficha de «{$focus['title']}» y todavía no preguntó nada."
				. ' Presentale ESA formación para venderla, en 3 mensajes separados por |||:'
				. ' 1) saludo de una línea + qué es y para quién;'
				. ' 2) sus dos o tres puntos más fuertes, con los datos concretos del contexto ("ARGUMENTOS DE VENTA", flags, docentes): quién la dicta y su trayectoria, aval o certificación, alumnos y opiniones, próxima clase en vivo o cierre de inscripción;'
				. ' 3) el precio con el descuento vigente (y el Módulo 1 si existe) y una invitación concreta a inscribirse.'
				. ' No termines con "¿qué querés saber?" ni con un menú de temas, y no nombres otras formaciones' . ( empty( $focus['parents'] ) ? '' : ' (salvo las que la incluyen)' ) . '.]';
		}
		// Con otras formaciones en el contexto, la IA a veces describía una de ellas como si fuera la de la
		// página ("¿el curso sirve para chicos?" en Pádel → contestaba con el de vóley infantil).
		if ( $focus && $others && ! $launch && ! self::is_greeting( (string) $message ) && ! $compare && ! $many ) {
			$last = count( $messages ) - 1;
			$messages[ $last ]['content'] .= "\n\n[Dato del sitio, no lo escribió la persona: está en la ficha de «{$focus['title']}». \"El curso\", \"este curso\" o \"la formación\" es ESA."
				. ' Respondé primero sobre ella, solo con los datos de "FORMACIÓN DE ESTA PÁGINA", y decí con honestidad si cubre o no lo que pregunta.'
				. ' Si una de las "OTRAS FORMACIONES" encaja mejor, ofrecela después aclarando que es OTRA formación, con su nombre y su enlace.]';
		}
		[ $credits_note, $credits_done ] = self::credits_note( (string) $message, (array) $history, $focus, (array) $request->get_param( 'credits' ) );
		$mode .= $credits_note;
		$mode .= self::name_note( (array) $request->get_param( 'credits' ) );
		$journey_stored = (array) $request->get_param( 'credits' );
		$mode .= self::brochure_rule( $focus, $open, $journey_stored );
		[ $brochure_note, $brochure_done ] = self::brochure_note( (string) $message, (array) $history, $focus, $open, $journey_stored, substr( preg_replace( '/[^A-Za-z0-9-]/', '', (string) $request->get_param( 'cid' ) ), 0, 40 ), $country );
		$mode .= $brochure_note;
		if ( ! $brochure_note && ! $launch && ! self::is_greeting( (string) $message ) && ( $offer = self::brochure_offer( $focus, $open, (array) $history, $journey_stored ) ) ) {
			$last = count( $messages ) - 1;
			$messages[ $last ]['content'] .= "\n\n" . $offer;
		}
		// Tras cambiar la moneda, la IA seguía diciendo "no tengo el precio en dólares"
		// (lo había dicho ella misma dos mensajes antes, con la selección anterior). Si
		// se venía hablando de moneda o precio, la selección vigente va pegada a la pregunta.
		if ( $country && self::talks_about_currency( (string) $message, (array) $history ) ) {
			$last = count( $messages ) - 1;
			$messages[ $last ]['content'] .= "\n\n[Dato del sitio, no lo escribió la persona: la selección vigente AHORA es " . self::country_label( $country ) . " · {$currency}."
				. " Los precios del contexto ya están en {$currency} (los mensajes anteriores pueden ser de otra selección: no valen)."
				. " Si pregunta el precio, dice que ya cambió la moneda o había pedido verlo en {$currency}: dale ahora el precio en {$currency} con los números del contexto. No digas que no lo tenés ni lo mandes a mirarlo en la ficha.]";
		}
		// "¿Es más barata que la anterior?": a veces respondía que no sabía qué ficha
		// había visto, porque en los mensajes solo ve los de esta página. Si habla de
		// otra ficha, el dato va pegado a su propia pregunta (en las reglas no alcanzaba).
		if ( $seen && self::refers_to_seen( (string) $message ) ) {
			$note = "[Dato del sitio, no lo escribió la persona: antes de esta página miró la ficha de «{$seen[0]}» (esa es \"la anterior\")"
				. ( isset( $seen[1] ) ? ', y antes ' . implode( ' y ', array_map( static fn( $t ) => "«{$t}»", array_slice( $seen, 1 ) ) ) : '' )
				. '. Sus precios y datos están en el contexto: compará con esos números y respondé directo.]';
			$last = count( $messages ) - 1;
			$messages[ $last ]['content'] .= "\n\n" . $note;
		}
		// En una ficha, la estructura de tres mensajes (respuesta, punto fuerte, cierre)
		// le ganaba a la tabla: el pedido de comparar va pegado a la pregunta.
		if ( $focus && $compare ) {
			$last = count( $messages ) - 1;
			$messages[ $last ]['content'] .= "\n\n[Dato del sitio, no lo escribió la persona: pidió comparar. Respondé con la tabla de COMPARACIONES:"
				. " la formación de esta página en la primera columna y, al lado, las de \"OTRAS FORMACIONES\" que correspondan a lo que pide."
				. ' Una frase antes de la tabla y, en otro mensaje, cuál le conviene; sin el punto fuerte de la estructura de la ficha.]';
		}
		if ( $browsing ) {
			$last = count( $messages ) - 1;
			$messages[ $last ]['content'] .= "\n\n[Dato del sitio, no lo escribió la persona: está en la ficha de «{$browsing['title']}», pero busca otras formaciones."
				. ' Respondé como el buscador del catálogo: las del contexto que correspondan a lo que pide, cada una con su nombre y su porqué.'
				. ' La de esta página nombrala solo si está en el contexto y tiene que ver, en una frase y sin venderla.]';
		}
		// Tuteo: con la regla sola seguía en voseo (todo el prompt y los mensajes
		// anteriores lo están). Va pegado a la pregunta, escrito en tuteo.
		if ( ! self::uses_vos( $country ) ) {
			$last = count( $messages ) - 1;
			$messages[ $last ]['content'] .= "\n\n[Dato del sitio, no lo escribió la persona: responde con TUTEO en todos los mensajes (puedes, tienes, quieres, buscas, prefieres, toca, cuéntame, inscríbete, escríbenos), nunca con voseo (podés, tenés, querés, buscás, preferís, tocá, contame, inscribite, escribinos).]";
		}
		$full_reply = self::stream_anthropic( $api_key, $context, $messages, $total, $mode );
		[ $reply, $ids ] = self::split_ids( $full_reply );

		// Sin texto (falla de la API, o el modelo rechazó la consulta): el usuario
		// recibe un mensaje en vez de quedarse mirando una pantalla vacía.
		$error = '';
		if ( '' === trim( $reply ) ) {
			$error = 'refusal' === self::$stop_reason ? 'Consulta rechazada por el modelo' : 'Sin respuesta de la IA';
			self::sse_data( [ 't' => 'No pude responder esa consulta. ¿' . ( self::uses_vos( $country ) ? 'Podés' : 'Puedes' ) . ' escribirla de otra forma?' ] );
		}

		// Tarjetas: las formaciones que la IA declaró en <<IDS:…>> (en ese
		// orden) y, como respaldo por si omitió la línea, las que nombra por título.
		$by_id  = array_column( $formations, null, 'id' );
		$source = [];
		foreach ( $ids as $id ) {
			if ( isset( $by_id[ $id ] ) ) {
				$source[ $id ] = $by_id[ $id ];
			}
		}
		// En una ficha no hay respaldo por título: al describir la formación de la
		// página, palabras como "trail running" coincidían con el título de una
		// alternativa y aparecía la tarjeta de un curso que la IA nunca nombró.
		foreach ( $focus ? [] : $formations as $f ) {
			if ( ! isset( $source[ $f['id'] ] ) && self::title_in_text( $f['title'], $reply ) ) {
				$source[ $f['id'] ] = $f;
			}
		}
		if ( $focus ) {
			unset( $source[ $focus['id'] ] ); // ya está en esa página
			// En una ficha se vende ESA formación: la tarjeta de otra solo aparece si la
			// IA la nombró en el texto. Declararla en <<IDS:…>> no alcanza (a un "Hola"
			// respondía solo sobre la ficha y aun así salían tres tarjetas de otros cursos).
			// En una tabla la IA acorta los títulos: ahí vale el enlace (con su ID).
			$source = array_filter( $source, static fn( $f ) => self::title_named( (string) $f['title'], $reply ) || str_contains( $reply, $f['id'] . ')' ) );
		}
		if ( $browsing ) {
			unset( $source[ $browsing['id'] ] ); // ya está en esa página
		}
		$source = array_values( $source );

		$cards = array_map( [ __CLASS__, 'card' ], $source );

		$done = [ 'done' => true, 'formations' => $cards ];
		if ( $help = self::help_image( (string) $message, $reply ) ) {
			$done['help'] = $help;
		}
		// Imágenes de docentes, avales y certificado: solo cuando la respuesta habla de UNA
		// formación y los nombra.
		// - En una ficha abierta: los de esa formación, y solo si la respuesta no pasó a
		//   recomendar otras. En una ficha cerrada, nunca: ahí se ofrecen alternativas, y
		//   nombrar a un docente o un aval de la alternativa traía las fotos de la cerrada.
		// - Fuera de una ficha: solo si la respuesta trata de una única formación.
		// - Una comparación en tabla nunca trata de una sola: como la IA acorta los
		//   títulos en el encabezado, las otras no quedaban "nombradas" y salían las
		//   fotos del docente y los avales de la ficha debajo de la tabla.
		$table       = (bool) preg_match( '/^\|\s*:?-{2,}/m', $reply );
		$about_focus = $focus && $open && ! $source && ! $table;
		$with_photos = $table ? [] : ( $focus ? ( $about_focus ? [ $focus ] : [] ) : ( 1 === count( $source ) ? $source : [] ) );
		if ( $media = self::reply_media( $reply, (string) $message, $with_photos, $about_focus ? $focus : null ) ) {
			$done['media'] = $media;
		}
		if ( $credits_done ) {
			$done['credits'] = $credits_done; // el navegador lo guarda: queda identificado en todo el sitio
		}
		if ( $brochure_done ) {
			$done['identity'] = $brochure_done; // email dado para el brochure: el navegador lo guarda (mismo "userEmail" de los créditos)
		}
		// Comparación en tabla: la foto de cada formación del encabezado (también la de
		// la ficha, que no lleva tarjeta). Se reconoce por su enlace en la respuesta.
		// Por el ID del enlace (la IA a veces arma la URL de otra forma) y aunque la
		// formación no haya venido en el contexto.
		if ( preg_match_all( '/^\|.*$/m', $reply, $rows ) && preg_match_all( '/\]\([^)\s]*?(t-[A-Za-z0-9]{14})[^)\s]*\)/', implode( "\n", $rows[0] ), $m ) ) {
			$by_id  = array_column( $formations, null, 'id' );
			$thumbs = [];
			$table  = [];
			foreach ( array_unique( $m[1] ) as $tid ) {
				$f = $by_id[ $tid ] ?? OEC_AI_Catalog::get_formation( $tid );
				if ( $f ) {
					$c        = self::card( $f );
					$thumbs[] = [ 'image' => self::cdn_image( $f['image'] ?? '', 280 ) ] + array_intersect_key( $c, array_flip( [ 'id', 'url', 'path', 'external' ] ) );
					if ( ! $focus || $tid !== $focus['id'] ) {
						$table[] = $c;
					}
				}
			}
			if ( $thumbs ) {
				$done['thumbs'] = $thumbs;
				// Las tarjetas de abajo: las de la tabla, en su orden (por los títulos
				// sueltos salían formaciones que no estaban en la comparación).
				$done['formations'] = $table;
			}
		}
		self::sse_data( $done );

		// Se cierra la respuesta al usuario y recién después se guarda el
		// registro: la escritura en la base no le suma espera a nadie.
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}
		if ( class_exists( 'OEC_AI_Chat_Log' ) ) {
			OEC_AI_Chat_Log::insert( [
				'cid'        => $request->get_param( 'cid' ),
				'turn'       => $request->get_param( 'turn' ),
				'page'       => $request->get_param( 'page' ),
				'country'    => $country,
				'message'    => $message,
				'reply'      => $reply,
				'formations' => array_column( $source, 'id' ),
				'expanded'   => self::$did_expand,
				'ms_first'   => self::$t_first ? round( ( self::$t_first - $t0 ) * 1000 ) : 0,
				'ms_total'   => round( ( microtime( true ) - $t0 ) * 1000 ),
				'error'      => $error,
				'model'      => self::model_key(),
				// Ficha con inscripción cerrada: se anota aparte ("cerrada:ID") para contar
				// cuánta gente pregunta por cada una (Chat IA → Conversaciones) y poder
				// pedirle al socio educativo que la reabra.
				'ctx'        => 'formacion' === $ctx['mode'] ? ( $open ? 'formacion:' : 'cerrada:' ) . $ctx['id'] : ( 'tematica' === $ctx['mode'] ? 'tematica:' . $ctx['tematica'] : ( in_array( $ctx['mode'], [ 'live', 'campana' ], true ) ? $ctx['mode'] : '' ) ),
			] );
		}
		self::shadow( $request, $reply, $focus ?? $browsing, $launch );
		exit;
	}

	private static function sse_data( array $data ): void {
		self::sse_flush( 'data: ' . wp_json_encode( $data ) . "\n\n" );
	}

	/* Envía un bloque SSE y lo empuja fuera del buffer del proxy con relleno
	 * (comentario SSE: línea que empieza con ":", el cliente la ignora). */
	private static function sse_flush( string $payload ): void {
		if ( self::$sse_pad > 0 ) {
			$payload .= ':' . str_repeat( ' ', self::$sse_pad ) . "\n\n";
		}
		echo $payload; // phpcs:ignore
		if ( ob_get_level() ) {
			ob_flush();
		}
		flush();
	}

	private static function sse_status( string $msg ): void {
		self::sse_data( [ 'status' => $msg ] );
	}

	/** ¿Hay alguna formación abierta con 2+ palabras de la consulta en su título? */
	/* ── Mensajes basura y abuso ──────────────────────────────
	   Sin llamar a la IA: (1) basura evidente (teclado aporreado, letras repetidas,
	   sin vocales) o copia de una respuesta del propio chat → respuesta fija;
	   (2) tres seguidos en una conversación → 10 minutos de pausa con la misma
	   respuesta fija; (3) más de DAILY_LIMIT consultas por día desde una misma
	   conexión → se ofrece WhatsApp. Queda en el registro con el motivo. */

	const DAILY_LIMIT = 60;
	const JUNK_PAUSE  = 3;   // mensajes basura seguidos para pausar
	const JUNK_WAIT   = 600; // segundos de pausa

	private static function abuse_guard( WP_REST_Request $request, string $ip, string $message, array $history, float $t0 ): void {
		$cid = substr( preg_replace( '/[^A-Za-z0-9-]/', '', (string) $request->get_param( 'cid' ) ), 0, 40 );
		$day = 'oec_chat_day_' . md5( $ip . '|' . current_time( 'Y-m-d' ) );
		$n   = (int) get_transient( $day ) + 1;
		set_transient( $day, $n, DAY_IN_SECONDS );
		if ( $n > self::DAILY_LIMIT ) {
			self::canned_reply( $request, $message, $t0, 'tope diario',
				self::by_country( $request,
					'Por hoy llegaste al máximo de consultas con el asistente.' . ( self::whatsapp_number() ? ' Si necesitás algo más, [escribinos por WhatsApp](WHATSAPP) y te responde una persona del equipo.' : ' Volvé a escribirnos mañana.' ),
					'Por hoy llegaste al máximo de consultas con el asistente.' . ( self::whatsapp_number() ? ' Si necesitas algo más, [escríbenos por WhatsApp](WHATSAPP) y te responde una persona del equipo.' : ' Vuelve a escribirnos mañana.' ) ) );
		}

		$pause = 'oec_chat_junk_' . md5( $cid ?: $ip );
		$junk  = (int) get_transient( $pause );
		if ( $junk >= self::JUNK_PAUSE ) {
			self::canned_reply( $request, $message, $t0, 'pausa por basura',
				self::by_country( $request,
					'Mejor sigamos en unos minutos. Cuando quieras, contame qué formación o tema estás buscando y te ayudo.',
					'Mejor sigamos en unos minutos. Cuando quieras, cuéntame qué formación o tema estás buscando y te ayudo.' ) );
		}
		$reason = self::junk_reason( $message, $history );
		if ( '' === $reason ) {
			if ( $junk ) {
				delete_transient( $pause ); // solo cuentan los seguidos
			}
			return;
		}
		set_transient( $pause, $junk + 1, self::JUNK_WAIT );
		self::canned_reply( $request, $message, $t0, $reason,
			self::by_country( $request,
				'No te entendí. ¿Me contás qué formación o tema estás buscando? Por ejemplo: "nutrición deportiva", "fuerza" o "un posgrado en fútbol".',
				'No te entendí. ¿Me cuentas qué formación o tema estás buscando? Por ejemplo: "nutrición deportiva", "fuerza" o "un posgrado en fútbol".' ) );
	}

	/** Motivo por el que un mensaje es basura, o '' si es un mensaje normal. */
	private static function junk_reason( string $message, array $history ): string {
		$m = trim( $message );
		if ( '' === $m ) {
			return '';
		}
		// Copia de una respuesta del chat (pegaba lo que el asistente acababa de decir).
		// Solo cuenta si pega un mensaje entero o casi: pegar un pedazo, como el nombre
		// de un curso que le ofreció, es pedir más información de eso.
		$norm = self::title_norm( $m );
		if ( strlen( $norm ) >= 40 ) {
			foreach ( array_slice( $history, -6 ) as $turn ) {
				if ( 'assistant' !== ( $turn['role'] ?? '' ) ) {
					continue;
				}
				foreach ( explode( '|||', (string) ( $turn['content'] ?? '' ) ) as $bubble ) {
					$b = self::title_norm( $bubble );
					if ( strlen( $norm ) >= 0.8 * strlen( $b ) && str_contains( ' ' . $b . ' ', ' ' . substr( $norm, 0, 60 ) ) ) {
						return 'copia de la respuesta';
					}
				}
			}
		}
		$plain   = remove_accents( mb_strtolower( $m ) );
		$letters = preg_replace( '/[^a-z]/', '', $plain );
		if ( strlen( $letters ) < 6 ) {
			return ''; // "ok", "si", "dale": cortos pero normales
		}
		// Muy pocas letras distintas en un mensaje largo ("aeaeaeae…"); la risa no cuenta
		$distinct = count( array_unique( str_split( $letters ) ) );
		if ( strlen( $letters ) >= 12 && $distinct <= 3 && ! preg_match( '/^(ja|je|ji|jo|ha)+$/', $letters ) ) {
			return 'basura';
		}
		// Teclado aporreado: la misma letra 4+ veces seguidas, o palabras largas sin vocales
		if ( preg_match( '/([a-z])\1{3,}/', $letters ) ) {
			return 'basura';
		}
		foreach ( preg_split( '/[^a-z]+/', $plain, -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
			// Sin vocales, o cinco consonantes seguidas ("asdfghjkl"; en castellano el
			// máximo habitual es cuatro: "instr-")
			if ( strlen( $w ) >= 5 && ( ! preg_match( '/[aeiouy]/', $w ) || preg_match( '/[bcdfghjklmnpqrstvwxz]{5,}/', $w ) ) ) {
				return 'basura';
			}
		}
		return '';
	}

	/** Responde un texto fijo sin llamar a la IA, lo anota en el registro y termina. */
	private static function canned_reply( WP_REST_Request $request, string $message, float $t0, string $reason, string $text ): void {
		self::sse_data( [ 't' => $text ] );
		self::sse_data( [ 'done' => true, 'formations' => [] ] );
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}
		if ( class_exists( 'OEC_AI_Chat_Log' ) ) {
			$ctx = self::resolve_context( $request->get_param( 'context' ) );
			OEC_AI_Chat_Log::insert( [
				'cid'        => $request->get_param( 'cid' ),
				'turn'       => $request->get_param( 'turn' ),
				'page'       => $request->get_param( 'page' ),
				'country'    => strtoupper( (string) $request->get_param( 'country' ) ),
				'message'    => $message,
				'reply'      => $text,
				'formations' => [],
				'expanded'   => false,
				'ms_first'   => round( ( microtime( true ) - $t0 ) * 1000 ),
				'ms_total'   => round( ( microtime( true ) - $t0 ) * 1000 ),
				'error'      => 'Sin IA: ' . $reason,
				'model'      => 'sin-ia', // en el registro no se cuenta como consulta de un modelo
				'ctx'        => 'formacion' === $ctx['mode'] ? 'formacion:' . $ctx['id'] : ( 'tematica' === $ctx['mode'] ? 'tematica:' . $ctx['tematica'] : ( in_array( $ctx['mode'], [ 'live', 'campana' ], true ) ? $ctx['mode'] : '' ) ),
			] );
		}
		exit;
	}
	private static function matches_titles( string $query ): bool {
		static $generic = [ 'curso', 'cursos', 'formacion', 'formaciones', 'quiero', 'busco', 'buscando',
			'aprender', 'sobre', 'algo', 'interesa', 'tienen', 'tenes', 'alguna', 'algun', 'para', 'como', 'online' ];
		$words = array_diff(
			array_unique( array_filter( explode( ' ', self::title_norm( $query ) ), static fn( $w ) => strlen( $w ) >= 4 ) ),
			$generic
		);
		if ( count( $words ) < 2 ) {
			return false;
		}
		foreach ( OEC_AI_Catalog::get_index( true ) as $entry ) {
			$title = ' ' . self::title_norm( $entry['title'] ?? '' ) . ' ';
			$hits  = 0;
			foreach ( $words as $w ) {
				if ( str_contains( $title, ' ' . $w . ' ' ) && ++$hits >= 2 ) {
					return true;
				}
			}
		}
		return false;
	}

	private static function expand_query( string $key, string $query ): string {
		// Saludos y mensajes sin palabras de búsqueda: no hay nada que expandir
		$norm = trim( preg_replace( '/\s+/u', ' ', mb_strtolower( $query ) ) );
		if ( preg_match( '/^(hola|buen[oa]s?( d[ií]as| tardes| noches)?|hey|gracias|muchas gracias|ok|dale|genial|perfecto|chau|adi[oó]s)[\s!.,¡¿?]*$/u', $norm )
			|| ! preg_match( '/\p{L}{4,}/u', $norm ) ) {
			return $query;
		}

		// Solo saludos y cortesías ("Buenas tardes, quisiera información"): sin
		// ninguna palabra de búsqueda no hay tema que ampliar.
		$topic = array_diff(
			array_filter( explode( ' ', self::title_norm( $query ) ), static fn( $w ) => strlen( $w ) >= 3 ),
			self::SEARCH_STOPWORDS
		);
		if ( ! $topic ) {
			return $query;
		}

		// Si la consulta ya nombra el tema de alguna formación (2+ palabras en
		// su título), la búsqueda directa alcanza: se ahorra la llamada (~1,2 s).
		if ( self::matches_titles( $norm ) ) {
			return $query;
		}

		// Misma consulta → misma expansión: se guarda para no repetir la llamada
		$cache_key = 'oec_chat_exp_' . md5( $norm );
		$cached    = get_transient( $cache_key );
		if ( false !== $cached ) {
			return $cached ? $query . ' ' . $cached : $query;
		}

		self::$did_expand = true;
		$body = wp_json_encode( self::request_body( [
			'max_tokens' => 80,
			'system'     => 'Eres un asistente de búsqueda especializado en educación deportiva y ciencias de la salud. Dado un mensaje de búsqueda en español, devolvé ÚNICAMENTE una lista de palabras clave y sinónimos relevantes separados por espacios, sin explicaciones ni puntuación. Incluí variantes ortográficas (voley/voleibol/volleyball), términos técnicos relacionados y palabras del dominio del deporte, salud y ejercicio físico.',
			'messages'   => [ [ 'role' => 'user', 'content' => $query ] ],
		] ) );

		$response = wp_remote_post( 'https://api.anthropic.com/v1/messages', [
			'timeout' => 3,
			'headers' => [
				'x-api-key'         => $key,
				'anthropic-version' => '2023-06-01',
				'content-type'      => 'application/json',
			],
			'body' => $body,
		] );

		if ( is_wp_error( $response ) ) {
			return $query;
		}

		if ( 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return $query;
		}

		$data     = json_decode( wp_remote_retrieve_body( $response ), true );
		$expanded = trim( self::response_text( $data ) );
		set_transient( $cache_key, $expanded, 30 * DAY_IN_SECONDS );
		return $expanded ? $query . ' ' . $expanded : $query;
	}

	/**
	 * Bloques de "system": instrucciones + conocimiento de ventas (iguales en
	 * todas las consultas → se cachean) y, aparte, el rol de esta página y las
	 * formaciones elegidas para esta consulta.
	 */
	private static function system_blocks( string $context, int $total, string $mode = '' ): array {
		$system = [
			[
				'type'          => 'text',
				'text'          => self::system_prompt( $total ) . "\n\n" . self::sales_knowledge() . self::live_knowledge() . self::campaign_knowledge(),
				'cache_control' => [ 'type' => 'ephemeral' ],
			],
		];
		$dynamic = trim( $mode . "\n\n" . ( $context ? "FORMACIONES DISPONIBLES ACTUALMENTE (selección para esta consulta):\n" . $context : '' ) );
		if ( '' !== $dynamic ) {
			$system[] = [ 'type' => 'text', 'text' => $dynamic ];
		}
		return $system;
	}

	private static function stream_anthropic( string $key, string $context, array $messages, int $total = 0, string $mode = '' ): string {
		$system = self::system_blocks( $context, $total, $mode );

		$body = wp_json_encode( self::request_body( [
			'max_tokens' => self::$comparing ? 2500 : 1024,
			'stream'     => true,
			'system'     => $system,
			'messages'   => $messages,
		] ) );

		$sse_buf   = '';
		$full_text = '';
		$batch     = '';       // texto recibido aún no enviado al navegador
		$last_send = microtime( true );
		$hidden    = false;    // ya empezó la línea oculta <<IDS:…>>: no se reenvía

		$ch = curl_init( 'https://api.anthropic.com/v1/messages' );
		curl_setopt_array( $ch, [
			CURLOPT_POST          => true,
			CURLOPT_POSTFIELDS    => $body,
			CURLOPT_HTTPHEADER    => [
				'x-api-key: ' . $key,
				'anthropic-version: 2023-06-01',
				'anthropic-beta: prompt-caching-2024-07-31',
				'content-type: application/json',
			],
			CURLOPT_TIMEOUT       => 60,
			CURLOPT_WRITEFUNCTION => static function ( $ch, $raw ) use ( &$sse_buf, &$full_text, &$batch, &$last_send, &$hidden ): int {
				$sse_buf .= $raw;
				while ( ( $pos = strpos( $sse_buf, "\n\n" ) ) !== false ) {
					$block   = substr( $sse_buf, 0, $pos );
					$sse_buf = substr( $sse_buf, $pos + 2 );

					$payload = '';
					foreach ( explode( "\n", $block ) as $line ) {
						if ( str_starts_with( $line, 'data: ' ) ) {
							$payload = substr( $line, 6 );
						}
					}

					if ( ! $payload || $payload === '[DONE]' ) {
						continue;
					}

					$evt = json_decode( $payload, true );
					if ( 'message_delta' === ( $evt['type'] ?? '' ) && ! empty( $evt['delta']['stop_reason'] ) ) {
						self::$stop_reason = (string) $evt['delta']['stop_reason'];
					}
					if (
						isset( $evt['type'], $evt['delta']['type'], $evt['delta']['text'] ) &&
						'content_block_delta' === $evt['type'] &&
						'text_delta' === $evt['delta']['type']
					) {
						$chunk      = $evt['delta']['text'];
						$full_text .= $chunk;
						if ( ! $hidden ) {
							$batch .= $chunk;
							$cut    = strpos( $batch, self::IDS_OPEN );
							if ( false !== $cut ) {
								$batch  = rtrim( substr( $batch, 0, $cut ), " \t\n\r|" );
								$hidden = true;
							}
						}
					}
				}

				// Si el final del texto puede ser el comienzo de la línea oculta
				// ("<", "<<", "<<ID"…), se retiene hasta el próximo fragmento.
				$keep = $hidden ? '' : self::partial_open( $batch );
				$send = substr( $batch, 0, strlen( $batch ) - strlen( $keep ) );
				if ( '' !== $send && microtime( true ) - $last_send >= self::SSE_BATCH_SEC ) {
					self::$t_first = self::$t_first ?: microtime( true );
					self::sse_flush( 'data: ' . wp_json_encode( [ 't' => $send ] ) . "\n\n" );
					$batch     = $keep;
					$last_send = microtime( true );
				}
				return strlen( $raw );
			},
		] );

		curl_exec( $ch );
		curl_close( $ch );

		if ( '' !== $batch ) {
			self::$t_first = self::$t_first ?: microtime( true );
			self::sse_data( [ 't' => $batch ] );
		}

		return $full_text;
	}

	/* CDN image URL with sizing params */
	private static function cdn_image( string $url, int $w = 640 ): string {
		if ( ! $url ) {
			return '';
		}
		$cdn = str_replace(
			'https://static1.onlineeducation.center/uploads/',
			'https://imgrsize.oe-img.center/',
			$url
		);
		return $cdn !== $url ? $cdn . '?w=' . $w . '&q=89' : $url;
	}

	/* Link de la formación que ve la IA: el de su ficha o, si es de otra
	 * comunidad, el de su sitio (oec_formation_url()). */
	private static function link( array $f ): string {
		return oec_formation_is_external( $f ) ? oec_formation_url( $f ) : (string) ( $f['url'] ?? '' );
	}

	/* Tarjeta de formación para el chat (ai-chat.js). url = el link que ve la
	 * IA (para reconocerlo en la respuesta); path = adónde lleva la tarjeta. */
	public static function card( array $f ): array {
		$external = oec_formation_is_external( $f );
		$host     = $external ? oec_community_host( $f['community'] ) : '';
		return [
			'id'        => $f['id'],
			'title'     => $f['title'],
			'url'       => self::link( $f ),
			'path'      => $external ? oec_formation_url( $f ) : self::formation_path( $f['url'] ),
			'image'     => self::cdn_image( $f['image'] ?? '' ),
			'type'      => $f['type'],
			'org'       => $f['org'],
			'external'  => $external,
			'community' => $host,
			'logo'      => $host ? oec_community_logo( $host ) : '',
		];
	}

	/* URL local absoluta para el link de formación: /formacion/<slug>,
	 * usando home_url() para que en multisite lleve el prefijo del sitio
	 * actual (/es/, /en/) en vez de una ruta relativa contra la raíz. */
	private static function formation_path( string $url ): string {
		if ( ! $url ) {
			return '';
		}
		$slug = basename( parse_url( $url, PHP_URL_PATH ) ?? '' );
		return $slug ? home_url( '/formacion/' . $slug ) : '';
	}

	/* Detect whether the user is asking about curriculum / module content */
	private static function asks_about_content( string $message ): bool {
		$lower    = mb_strtolower( $message );
		$keywords = [
			'contenido', 'temario', 'programa', 'módulo', 'modulo',
			'asignatura', 'qué incluye', 'que incluye', 'qué se ve', 'que se ve',
			'qué aprendo', 'que aprendo', 'qué enseña', 'que enseña',
			'qué cubre', 'que cubre', 'detalle', 'detalles', 'syllabus',
		];
		foreach ( $keywords as $kw ) {
			if ( str_contains( $lower, $kw ) ) {
				return true;
			}
		}
		return false;
	}

	/** Sufijo de $text que es un comienzo incompleto de IDS_OPEN ('' si no hay). */
	private static function partial_open( string $text ): string {
		for ( $n = min( strlen( self::IDS_OPEN ) - 1, strlen( $text ) ); $n > 0; $n-- ) {
			$tail = substr( $text, -$n );
			if ( str_starts_with( self::IDS_OPEN, $tail ) ) {
				return $tail;
			}
		}
		return '';
	}

	/** Separa la línea oculta <<IDS:a,b>> del texto → [texto sin la línea, [ids]]. */
	private static function split_ids( string $text ): array {
		$cut = strpos( $text, self::IDS_OPEN );
		if ( false === $cut ) {
			return [ $text, [] ];
		}
		preg_match_all( '/t-[A-Za-z0-9]{14}/', substr( $text, $cut ), $m );
		return [ rtrim( substr( $text, 0, $cut ), " \t\n\r|" ), array_values( array_unique( $m[0] ) ) ];
	}

	/* Texto para comparar títulos: minúsculas, sin tildes, sin comillas ni signos. */
	private static function title_norm( string $text ): string {
		$text = remove_accents( mb_strtolower( $text ) );
		return trim( preg_replace( '/[^a-z0-9]+/', ' ', $text ) );
	}

	/*
	 * ¿La respuesta de la IA nombra esta formación? Tolera comillas rectas vs.
	 * tipográficas, tildes y mayúsculas, y que omita el subtítulo después de
	 * ":" (ej. 'Fisiología … "De la Teoría a la Práctica"' sin ": Del resultado
	 * de un test…"). El título principal solo vale si tiene 4+ palabras, para
	 * que un genérico como "Nutrición Deportiva: …" no dispare la tarjeta.
	 */
	/**
	 * ¿El texto nombra esta formación? Versión estricta de title_in_text(): el título
	 * entero, su parte principal (antes de ":" o " - ") o sus primeras cinco palabras
	 * seguidas. Sin coincidencias parciales por palabras sueltas.
	 */
	private static function title_named( string $title, string $text ): bool {
		$t = self::title_norm( $title );
		$x = ' ' . self::title_norm( $text ) . ' ';
		if ( '' === $t ) {
			return false;
		}
		if ( str_contains( $x, ' ' . $t . ' ' ) ) {
			return true;
		}
		$main = self::title_norm( preg_split( '/\s*[:|]\s*|\s+[—–-]\s+/u', $title )[0] ?? '' );
		if ( $main !== $t && substr_count( $main, ' ' ) >= 2 && str_contains( $x, ' ' . $main . ' ' ) ) {
			return true;
		}
		$words = explode( ' ', $t );
		return count( $words ) > 5 && str_contains( $x, ' ' . implode( ' ', array_slice( $words, 0, 5 ) ) . ' ' );
	}

	private static function title_in_text( string $title, string $text ): bool {
		$t = self::title_norm( $title );
		$x = ' ' . self::title_norm( $text ) . ' ';
		if ( '' === $t ) {
			return false;
		}
		if ( str_contains( $x, ' ' . $t . ' ' ) ) {
			return true;
		}
		$main = self::title_norm( preg_split( '/\s*[:|]\s*|\s+[—–-]\s+/u', $title )[0] ?? '' );
		if ( $main !== $t && substr_count( $main, ' ' ) >= 3 && str_contains( $x, ' ' . $main . ' ' ) ) {
			return true;
		}
		// Coincidencia parcial: la mayoría de las palabras largas del título completo
		$significant = array_values( array_filter( explode( ' ', $t ), static fn( $w ) => strlen( $w ) > 4 ) );
		if ( count( $significant ) < 2 ) {
			return false;
		}
		// La última palabra larga suele ser el tema que diferencia ("voley", "natacion"):
		// se exige para que "Preparación Física en Voley" no coincida con "en Natación".
		if ( ! str_contains( $x, ' ' . end( $significant ) . ' ' ) ) {
			return false;
		}
		$found = array_filter( $significant, static fn( $w ) => str_contains( $x, ' ' . $w . ' ' ) );
		return count( $found ) / count( $significant ) >= 0.80;
	}

	/* ── Anthropic call ─────────────────────────────────────── */

	private static function call_anthropic( string $key, string $context, array $messages, int $total = 0 ): string|\WP_Error {
		$system = self::system_blocks( $context, $total );

		$body = wp_json_encode( self::request_body( [
			'max_tokens' => 2048,
			'system'     => $system,
			'messages'   => $messages,
		] ) );

		$response = wp_remote_post( 'https://api.anthropic.com/v1/messages', [
			'timeout' => 30,
			'headers' => [
				'x-api-key'           => $key,
				'anthropic-version'   => '2023-06-01',
				'anthropic-beta'      => 'prompt-caching-2024-07-31',
				'content-type'        => 'application/json',
			],
			'body'    => $body,
		] );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		$text = self::response_text( $data );
		if ( '' === trim( $text ) ) {
			return new \WP_Error( 'anthropic_empty', 'Respuesta vacía de la IA.' );
		}

		return self::split_ids( $text )[0];
	}

	/* ══════════════════════════════════════════════════════════
	   MODO VENDEDOR
	   El mismo chat cambia de rol según la página donde se abre:
	     · ficha de formación  → asesor de ESA formación
	     · landing de temática → asesor de las formaciones de esa área
	     · resto del sitio     → recomendador del catálogo (como siempre)
	   La página se detecta en PHP (page_context) y viaja al navegador en
	   la config del script; cada mensaje la devuelve en "context" y el
	   servidor la valida (request_context) antes de usarla.
	   ══════════════════════════════════════════════════════════ */

	/** Contexto de la página que se está generando (front). */
	public static function page_context(): array {
		static $ctx = null;
		if ( null !== $ctx ) {
			return $ctx;
		}
		$path = (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ); // phpcs:ignore

		// Ficha de formación: /formacion/<slug>-t-XXXXXXXXXXXXXX (la arma el plugin)
		if ( preg_match( '#/formacion/[^/?]*?(t-[A-Za-z0-9]{14})/?$#', $path, $m ) ) {
			$ctx = self::resolve_context( [ 'mode' => 'formacion', 'id' => $m[1] ] );
			if ( 'formacion' === $ctx['mode'] ) {
				return $ctx;
			}
		}
		// LIVE (/especiales/live)
		if ( preg_match( '#/especiales/live/?$#', $path ) ) {
			$ctx = self::resolve_context( [ 'mode' => 'live' ] );
			if ( 'live' === $ctx['mode'] ) {
				return $ctx;
			}
		}
		// Landing de la campaña de descuentos (/especiales/{slug}, inc/campaign.php)
		if ( function_exists( 'oec_cmp_opts' ) && preg_match( '#/especiales/' . preg_quote( (string) oec_cmp_opts()['slug'], '#' ) . '/?$#', $path ) ) {
			$ctx = self::resolve_context( [ 'mode' => 'campana' ] );
			if ( 'campana' === $ctx['mode'] ) {
				return $ctx;
			}
		}
		// Landing de temática
		if ( function_exists( 'oec_especiales_registradas' ) ) {
			foreach ( oec_especiales_registradas() as $e ) {
				$landing = (string) wp_parse_url( (string) ( $e['url'] ?? '' ), PHP_URL_PATH );
				if ( $landing && untrailingslashit( $landing ) === untrailingslashit( $path ) ) {
					return $ctx = self::resolve_context( [ 'mode' => 'tematica', 'tematica' => $e['tematica'] ?? '' ] );
				}
			}
		}
		return $ctx = [ 'mode' => 'catalogo' ];
	}

	/** Valida un contexto (de la página o enviado por el navegador) y le pone el título real. */
	private static function resolve_context( $raw ): array {
		$mode = is_array( $raw ) ? (string) ( $raw['mode'] ?? '' ) : '';
		if ( 'formacion' === $mode ) {
			$id = (string) ( $raw['id'] ?? '' );
			$f  = preg_match( '/^t-[A-Za-z0-9]{14}$/', $id ) ? self::formation( $id ) : null;
			if ( $f && ! empty( $f['title'] ) ) {
				return [ 'mode' => 'formacion', 'id' => (string) ( $f['id'] ?? $id ), 'title' => (string) $f['title'] ];
			}
		}
		if ( 'live' === $mode && function_exists( 'oec_live_disponible' ) && oec_live_disponible() ) {
			return [ 'mode' => 'live', 'title' => 'LIVE' ];
		}
		if ( 'campana' === $mode && self::campaign_ids() ) {
			return [ 'mode' => 'campana', 'title' => (string) oec_cmp_opts()['name'] ];
		}
		if ( 'tematica' === $mode && function_exists( 'oec_especiales_registradas' ) ) {
			foreach ( oec_especiales_registradas() as $e ) {
				if ( ( $e['tematica'] ?? '' ) === ( $raw['tematica'] ?? null ) ) {
					return [ 'mode' => 'tematica', 'tematica' => (string) $e['tematica'], 'title' => (string) $e['title'] ];
				}
			}
		}
		return [ 'mode' => 'catalogo' ];
	}

	/** Placeholder del campo del header según la página. */
	public static function placeholder(): string {
		$ctx = self::page_context();
		if ( 'catalogo' === $ctx['mode'] ) {
			return __( '¿Qué quieres aprender?', 'oec-theme' );
		}
		$title = $ctx['title'];
		if ( mb_strlen( $title ) > 60 ) {
			$title = rtrim( mb_substr( $title, 0, 58 ) ) . '…';
		}
		/* translators: %s: nombre de la formación o de la temática */
		return sprintf( __( '¿Qué te respondo sobre %s?', 'oec-theme' ), $title );
	}

	/** Config para ai-chat.js: contexto de la página y enlaces que el chat escribe como [texto](CLAVE). */
	public static function script_config(): array {
		$ctx   = self::page_context();
		$links = array_filter( [ 'WHATSAPP' => self::whatsapp_url() ] );
		if ( 'formacion' === $ctx['mode'] ) {
			$focus = self::focus_base( $ctx['id'] ); // sin clases del auditorio: eso se pide recién al chatear
			if ( ! empty( $focus['register_url'] ) ) {
				$links['INSCRIPCION'] = esc_url_raw( $focus['register_url'] );
			}
		}
		// El título va aparte: es para el rótulo "Hablando sobre…" del historial;
		// "context" vuelve al servidor tal cual y ahí se valida de nuevo.
		$title = (string) ( $ctx['title'] ?? '' );
		unset( $ctx['title'] );

		// Pregunta con la que abre el chat cada lanzador (globo flotante, "Pregúntanos",
		// botones de la ficha): según la página, en vez de un "Hola" a secas.
		if ( 'formacion' === $ctx['mode'] ) {
			$is_open = ! empty( $focus ) && in_array( $ctx['id'], array_column( OEC_AI_Catalog::get_index( true ), 'id' ), true ) && self::enrollment_open( self::focus_dates( $focus ) );
			$launch  = $is_open
				? __( 'Hola, ¿me cuentas más sobre esta formación?', 'oec-theme' )
				: __( 'Hola, veo que esta formación tiene la inscripción cerrada. ¿Qué otras parecidas me recomiendas?', 'oec-theme' );
		} elseif ( 'tematica' === $ctx['mode'] ) {
			/* translators: %s = nombre de la temática */
			$launch = sprintf( __( 'Hola, ¿qué formaciones de %s me recomiendas?', 'oec-theme' ), $title );
		} elseif ( 'live' === $ctx['mode'] ) {
			$launch = __( 'Hola, ¿qué formaciones en vivo me recomiendas?', 'oec-theme' );
		} elseif ( 'campana' === $ctx['mode'] ) {
			/* translators: %s = nombre de la campaña */
			$launch = sprintf( __( 'Hola, ¿qué formación del %s me recomiendas?', 'oec-theme' ), $title );
		} elseif ( is_front_page() ) {
			/* translators: %s = nombre del sitio */
			$launch = sprintf( __( 'Hola, ¿qué es lo mejor que tiene hoy %s?', 'oec-theme' ), get_bloginfo( 'name' ) );
		} elseif ( is_page( 'formaciones' ) ) {
			$launch = __( 'Hola, ¿qué formaciones me recomiendas hoy?', 'oec-theme' );
		} else {
			$launch = __( 'Hola', 'oec-theme' );
		}
		return [
			'context'      => $ctx,
			'contextTitle' => $title,
			'launch'       => $launch,
			'links'        => (object) $links,
			// WhatsApp con mensaje armado en el navegador: número, nombre del sitio y la
			// página donde el asesor ve la conversación completa (sin entrar a WordPress).
			'waNumber'     => self::whatsapp_number(),
			// Pase a WhatsApp por Lead Journey (decisión de Mario, 19/11/2026): el enlace lleva la conversación y la
			// formación, y en WhatsApp la sigue la IA con todo lo que se habló acá (la ve el equipo en la Bandeja).
			// Solo si el sitio tiene el token de Lead Journey; si no, el WhatsApp de siempre.
			'waHandoff'    => self::journey_token() ? apply_filters( 'oec_journey_url', self::JOURNEY_URL ) . '/wa/chat' : '',
			'siteName'     => get_bloginfo( 'name' ),
			'convUrl'      => home_url( '/?conversacion=' ),
		];
	}

	/**
	 * Número de WhatsApp para derivar (solo dígitos, con código de país). Se configura
	 * en Ajustes; antes se guardaba un enlace completo, así que también se lo saca de
	 * ahí. Sin nada cargado, el WhatsApp general del sitio.
	 */
	public static function whatsapp_number(): string {
		$parse = static function ( string $v ): string {
			if ( preg_match( '/(?:phone=|wa\.me\/)\+?(\d{8,15})/', $v, $m ) ) {
				return $m[1];
			}
			$d = preg_replace( '/\D+/', '', $v );
			return strlen( $d ) >= 8 && strlen( $d ) <= 15 ? $d : '';
		};
		return $parse( trim( (string) ( oec_get_options()['oec_chat_whatsapp'] ?? '' ) ) )
			?: ( defined( 'OEC_NL_WHATSAPP' ) ? $parse( OEC_NL_WHATSAPP ) : '' );
	}

	/**
	 * Enlace de WhatsApp para navegadores con el script viejo (HTML en caché): el
	 * nuevo arma el mensaje en el momento, con la consulta y el enlace a la conversación.
	 */
	private static function whatsapp_url(): string {
		$num = self::whatsapp_number();
		/* translators: %s = nombre del sitio */
		return $num ? 'https://wa.me/' . $num . '?text=' . rawurlencode( sprintf( __( 'Hola, vengo del chat de %s.', 'oec-theme' ), get_bloginfo( 'name' ) ) ) : '';
	}

	/**
	 * Ficha en foco, con los campos del vendedor (cómo se cursa, exámenes,
	 * requisitos, link de inscripción, detalle de certificados). El catálogo
	 * los guarda desde v1.0.129; a las fichas bajadas antes se les completan
	 * con la copia que el plugin de formaciones deja en caché al mostrar la
	 * ficha (opción oec_cache_<md5("trainings/ID")>), sin consultar la API.
	 */
	private static function focus_formation( string $id ): ?array {
		$f = self::focus_base( $id );
		if ( ! $f ) {
			return null;
		}
		$f             = self::focus_dates( $f );
		$f['parents']  = self::focus_parents( $id );
		$f['sessions'] = self::focus_sessions( (string) ( $f['edition_uid'] ?? '' ) );
		return $f;
	}

	/**
	 * Formaciones más grandes que incluyen a esta ("Esta formación está incluida
	 * en…"). El plugin ya lo pide al mostrar la ficha y lo guarda 24 h: se lee
	 * de ahí, aunque esté vencido (cambia muy poco), sin sumarle pedidos a oas-api.
	 */
	private static function focus_parents( string $id ): array {
		$cached = get_option( 'oec_cache_' . md5( "trainings/{$id}/parents" ) );
		$out    = [];
		foreach ( is_array( $cached ) && is_array( $cached['data'] ?? null ) ? $cached['data'] : [] as $p ) {
			if ( ! empty( $p['title'] ) && preg_match( '/^t-[A-Za-z0-9]{14}$/', (string) ( $p['uid'] ?? '' ) ) ) {
				$out[] = [ 'id' => $p['uid'], 'title' => (string) $p['title'] ];
			}
		}
		return $out;
	}

	/**
	 * Próximas clases en vivo ya programadas en el auditorio virtual (lo mismo
	 * que anuncia la ficha). Es la API del campus, no oas-api; un pedido por
	 * edición por hora como mucho, y si falla no se reintenta por 10 minutos.
	 */
	private static function focus_sessions( string $edition_uid ): array {
		if ( ! preg_match( '/^te-[A-Za-z0-9]{14}$/', $edition_uid ) ) {
			return [];
		}
		$key    = 'oec_chat_ses_' . $edition_uid;
		$cached = get_transient( $key );
		if ( ! is_array( $cached ) ) {
			$base = apply_filters( 'oec_chat_campus_api', 'https://g-se.onlineeducation.center/campus/api' );
			$res  = wp_remote_get( "{$base}/editions/{$edition_uid}/auditorium-sessions", [ 'timeout' => 3, 'headers' => [ 'Accept' => 'application/json' ] ] );
			$data = ( ! is_wp_error( $res ) && 200 === wp_remote_retrieve_response_code( $res ) ) ? json_decode( wp_remote_retrieve_body( $res ), true ) : null;
			if ( ! is_array( $data ) ) {
				set_transient( $key, [], 10 * MINUTE_IN_SECONDS );
				return [];
			}
			$cached = [];
			foreach ( $data['sessions'] ?? [] as $s ) {
				$start = strtotime( (string) ( $s['acSesion']['inicio'] ?? '' ) );
				if ( $start && ! empty( $s['nombre'] ) ) {
					$cached[] = [
						'start'   => $start,
						'name'    => sanitize_text_field( $s['nombre'] ),
						'minutes' => (int) ( $s['acSesion']['minutosSesion'] ?? 0 ),
						'module'  => (int) ( $s['asignatura']['modulo']['numero'] ?? 0 ),
					];
				}
			}
			usort( $cached, static fn( $a, $b ) => $a['start'] <=> $b['start'] );
			set_transient( $key, $cached, HOUR_IN_SECONDS );
		}
		return array_slice( array_values( array_filter( $cached, static fn( $s ) => $s['start'] > time() ) ), 0, 8 );
	}

	/** Huso del país del usuario, solo donde hay uno claro: [ DateTimeZone, nombre del país ]. */
	private static function country_timezone( string $country ): ?array {
		$map = [
			'MX' => [ 'America/Mexico_City', 'México (hora del centro)' ], 'ES' => [ 'Europe/Madrid', 'España (península)' ],
			'CL' => [ 'America/Santiago', 'Chile' ],        'CO' => [ 'America/Bogota', 'Colombia' ],
			'PE' => [ 'America/Lima', 'Perú' ],             'EC' => [ 'America/Guayaquil', 'Ecuador' ],
			'UY' => [ 'America/Montevideo', 'Uruguay' ],    'PY' => [ 'America/Asuncion', 'Paraguay' ],
			'BO' => [ 'America/La_Paz', 'Bolivia' ],        'VE' => [ 'America/Caracas', 'Venezuela' ],
			'CR' => [ 'America/Costa_Rica', 'Costa Rica' ], 'GT' => [ 'America/Guatemala', 'Guatemala' ],
			'PA' => [ 'America/Panama', 'Panamá' ],         'DO' => [ 'America/Santo_Domingo', 'República Dominicana' ],
			'SV' => [ 'America/El_Salvador', 'El Salvador' ], 'HN' => [ 'America/Tegucigalpa', 'Honduras' ],
			'NI' => [ 'America/Managua', 'Nicaragua' ],     'PR' => [ 'America/Puerto_Rico', 'Puerto Rico' ],
			'CU' => [ 'America/Havana', 'Cuba' ],           'PT' => [ 'Europe/Lisbon', 'Portugal' ],
		];
		if ( ! isset( $map[ $country ] ) ) {
			return null; // Argentina (ya es la hora base) o país con varios husos / sin datos
		}
		try {
			return [ new \DateTimeZone( $map[ $country ][0] ), $map[ $country ][1] ];
		} catch ( \Exception $e ) {
			return null;
		}
	}

	/**
	 * La formación del catálogo o, si el catálogo no la guarda (cerradas viejas que ya
	 * no están en el listado), la que arma con la copia que el plugin guardó al mostrar
	 * la ficha. Sin esto, en esas fichas el chat respondía como si estuviera en el home.
	 */
	private static function formation( string $id ): ?array {
		$id = self::canonical_id( $id );
		$f  = OEC_AI_Catalog::get_formation( $id );
		if ( $f ) {
			return $f;
		}
		$d = self::plugin_data( $id );
		return $d && method_exists( 'OEC_AI_Catalog', 'from_api_data' ) ? OEC_AI_Catalog::from_api_data( $d ) : null;
	}

	/**
	 * El ID tal como lo guarda el catálogo. En las URLs puede llegar con otra
	 * capitalización ("t-t59022…" en vez de "t-T59022…"): la API y el plugin lo
	 * resuelven igual, pero el archivo del catálogo no se encontraba en el servidor
	 * (Linux distingue mayúsculas) y el chat respondía como si estuviera en el home.
	 */
	private static function canonical_id( string $id ): string {
		static $map = null;
		if ( OEC_AI_Catalog::get_formation( $id ) ) {
			return $id;
		}
		if ( null === $map ) {
			$map = [];
			foreach ( array_merge( OEC_AI_Catalog::get_listing( true ), OEC_AI_Catalog::get_index( true ) ) as $r ) {
				if ( ! empty( $r['id'] ) ) {
					$map[ strtolower( (string) $r['id'] ) ] = (string) $r['id'];
				}
			}
		}
		if ( isset( $map[ strtolower( $id ) ] ) ) {
			return $map[ strtolower( $id ) ];
		}
		$d = self::plugin_data( $id );
		return ! empty( $d['id'] ) && 0 === strcasecmp( (string) $d['id'], $id ) ? (string) $d['id'] : $id;
	}

	private static function focus_base( string $id ): ?array {
		$f = self::formation( $id );
		if ( ! $f || array_key_exists( 'methodology', $f ) ) {
			return $f;
		}
		$cached = get_option( 'oec_cache_' . md5( "trainings/{$id}" ) );
		$d      = is_array( $cached ) ? ( $cached['data'] ?? null ) : null;
		if ( ! is_array( $d ) ) {
			return $f;
		}
		$f['edition_uid']       = (string) ( $d['edition_uid'] ?? '' );
		$prose = static fn( $html ) => trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( preg_replace( '/<(br|\/p|\/li|\/div|\/h\d)\b[^>]*>/i', ' ', (string) $html ) ) ) );
		$f['methodology']       = $prose( $d['methodology'] ?? '' );
		$f['exams_description'] = $prose( $d['exams_description'] ?? '' );
		$f['requirements']      = $prose( $d['requirements'] ?? '' );
		$f['register_url']      = (string) ( $d['register_url'] ?? '' );
		$certs = [];
		foreach ( $d['certificates']['data'] ?? [] as $c ) {
			$certs[] = [
				'name'        => (string) ( $c['name'] ?? '' ),
				'type'        => (string) ( $c['type'] ?? '' ),
				'description' => $prose( $c['description'] ?? '' ),
				'cecs'        => (float) ( $c['cecs'] ?? 0 ),
			];
		}
		if ( $certs ) {
			$f['certificates'] = $certs;
		}
		return $f;
	}

	/** Bloque de contexto de la ficha en foco: la ficha completa + lo que solo usa el vendedor. */
	private static function format_focus( array $f, ?array $price, bool $open ): string {
		$lines   = [ self::format_formation( $f, $price, true ) ];
		$lines[] = '';
		$lines[] = $open
			? 'ESTADO: inscripción ABIERTA.'
			: 'ESTADO: INSCRIPCIÓN CERRADA. No se puede inscribir ahora y no hay fecha de una próxima edición (la decide el organizador).';
		if ( self::is_async( $f ) ) {
			// El texto de "Cómo se cursa" y el auditorio a veces son de una edición en
			// vivo anterior: en una asincrónica no van.
			$lines[] = 'Cómo se cursa: ASINCRÓNICA. Todas las clases YA ESTÁN GRABADAS; no hay clases en vivo, días ni horarios, ni fecha de inicio: empieza el mismo día que se inscribe y avanza a su ritmo.'
				. ( 'ASYNC-F' === $f['synchronicity'] ? ' Tiene foros para dejar preguntas.' : ' No hay consultas con docentes ni foros.' );
		} elseif ( ! empty( $f['methodology'] ) ) {
			$lines[] = 'Cómo se cursa (días, horarios, clases): ' . mb_substr( $f['methodology'], 0, 900 );
		}
		if ( ! empty( $f['exams_description'] ) ) {
			$lines[] = 'Exámenes: ' . mb_substr( $f['exams_description'], 0, 600 );
		}
		if ( ! empty( $f['requirements'] ) ) {
			$lines[] = 'Requisitos: ' . mb_substr( $f['requirements'], 0, 400 );
		}
		$certs = array_filter( $f['certificates'] ?? [], static fn( $c ) => ! empty( $c['description'] ) || ! empty( $c['cecs'] ) );
		if ( $certs ) {
			$lines[] = 'Detalle de certificados:';
			foreach ( $f['certificates'] as $c ) {
				$meta = array_filter( [
					! empty( $c['type'] ) ? 'formato ' . $c['type'] : '',
					! empty( $c['cecs'] ) ? rtrim( rtrim( number_format( (float) $c['cecs'], 2, ',', '' ), '0' ), ',' ) . ' créditos de educación continua' : '',
				] );
				$lines[] = '- ' . $c['name'] . ( $meta ? ' (' . implode( ', ', $meta ) . ')' : '' )
					. ( ! empty( $c['description'] ) ? ': ' . mb_substr( $c['description'], 0, 280 ) : '' );
			}
		}
		$year = substr( (string) ( $f['publish_start'] ?? '' ), 0, 4 );
		if ( $year ) {
			$lines[] = "Esta edición se publicó en {$year}.";
		}
		if ( ! empty( $f['sessions'] ) && ! self::is_async( $f ) ) {
			// La hora del país del usuario la calcula el servidor: la IA se equivoca
			// al convertir husos (dio 12:00 para México cuando eran las 11:00).
			$local   = self::country_timezone( (string) ( $f['user_country'] ?? '' ) );
			$lines[] = '';
			$lines[] = 'PRÓXIMAS CLASES EN VIVO ya programadas en el auditorio virtual (hora de Argentina, GMT-3'
				. ( $local ? '; entre paréntesis, la hora en ' . $local[1] : '' ) . '; quedan grabadas):';
			foreach ( $f['sessions'] as $s ) {
				$lines[] = '- ' . wp_date( 'l j \\d\\e F, H:i', $s['start'] ) . ' hs de Argentina'
					. ( $local ? ' (' . wp_date( 'H:i', $s['start'], $local[0] ) . ' hs en ' . $local[1] . ')' : '' )
					. ': "' . $s['name'] . '"'
					. ( $s['minutes'] ? " ({$s['minutes']} min" . ( $s['module'] ? ", módulo {$s['module']}" : '' ) . ')' : '' );
			}
		}
		if ( count( $f['modules'] ?? [] ) <= 1 ) {
			$lines[] = 'Tiene un solo módulo: NO existe la opción de pagar módulo por módulo.';
		}
		if ( ! empty( $f['parents'] ) ) {
			$lines[] = '';
			$lines[] = 'ESTA FORMACIÓN ESTÁ INCLUIDA EN (formaciones más completas que la contienen; quien se inscribe a una de ellas ya cursa esta): '
				. implode( ' · ', array_map( static fn( $p ) => "«{$p['title']}»", $f['parents'] ) );
		}
		if ( $open && ( $args = self::selling_points( $f, $price ) ) ) {
			$lines[] = '';
			$lines[] = 'ARGUMENTOS DE VENTA de esta formación (datos reales; usá uno distinto en cada respuesta):';
			foreach ( $args as $a ) {
				$lines[] = '- ' . $a;
			}
		}
		if ( $open ) {
			$lines[] = ! empty( $f['register_url'] )
				? 'Para inscribirse: poné en tu respuesta el enlace [Inscribirme](INSCRIPCION) tal cual (el sistema lo convierte en el botón al checkout). La persona solo lo toca: invitala con "Podés inscribirte acá: [Inscribirme](INSCRIPCION)" o "Inscribite desde [Inscribirme](INSCRIPCION)", nunca le digas que escriba algo.'
				: 'Para inscribirse: con el botón de inscripción de esta misma página.';
		}
		return implode( "\n", $lines );
	}

	/**
	 * ¿Sigue abierta hoy? El índice de abiertas se rehace una vez por día: entre
	 * el cierre de inscripción y el próximo sync, la fecha manda. La inscripción
	 * cierra al terminar ese día; las asincrónicas no tienen fecha de cierre.
	 */
	private static function enrollment_open( array $f ): bool {
		if ( str_starts_with( (string) ( $f['synchronicity'] ?? '' ), 'ASYNC' ) ) {
			return true;
		}
		$end = substr( (string) ( $f['enrollment_end'] ?? '' ), 0, 10 );
		return ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $end ) || $end >= current_time( 'Y-m-d' );
	}

	/** ¿Alguna palabra de búsqueda del mensaje está en el título o en los docentes de la formación? */
	/**
	 * Palabras con las que se habla de OTRA ficha o de precios, no del nombre de
	 * una formación: "¿es más barata que la anterior?" traía de alternativa el
	 * taller "Ligamento Cruzado Anterior".
	 */
	private const REFERENCE_WORDS = [
		'anterior', 'anteriores', 'otra', 'otras', 'otro', 'otros', 'primera', 'primero', 'segunda', 'segundo', 'ultima', 'ultimo',
		'barata', 'barato', 'baratas', 'caro', 'cara', 'caras', 'precio', 'precios', 'mejor', 'peor', 'completa', 'completo',
		'compara', 'comparar', 'comparada', 'comparado', 'diferencia', 'diferencias', 'conviene', 'vale', 'sale', 'cuesta',
	];

	private static function names_entry( string $message, array $entry, int $min = 4 ): bool {
		$hay = ' ' . self::title_norm( ( $entry['title'] ?? '' ) . ' ' . implode( ' ', $entry['teachers'] ?? [] ) ) . ' ';
		foreach ( explode( ' ', self::title_norm( $message ) ) as $w ) {
			if ( strlen( $w ) >= $min && ! in_array( $w, self::SEARCH_STOPWORDS, true ) && ! in_array( $w, self::REFERENCE_WORDS, true )
				&& str_contains( $hay, ' ' . $w . ' ' ) ) {
				return true;
			}
		}
		return false;
	}

	/** ASYNC y ASYNC-F: todo grabado, sin fecha de inicio. */
	private static function is_async( array $f ): bool {
		return str_starts_with( (string) ( $f['synchronicity'] ?? '' ), 'ASYNC' );
	}

	/** Días que faltan para el cierre de inscripción (null si no hay fecha o ya pasó). */
	private static function days_to_enrollment_end( array $f ): ?int {
		$end = substr( (string) ( $f['enrollment_end'] ?? '' ), 0, 10 );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $end ) ) {
			return null;
		}
		$days = (int) floor( ( strtotime( $end ) - strtotime( current_time( 'Y-m-d' ) ) ) / DAY_IN_SECONDS );
		return $days >= 0 ? $days : null;
	}

	/** Lo más vendible de una formación, armado con sus datos (nada inventado). */
	private static function selling_points( array $f, ?array $price ): array {
		$out = [];
		$async = self::is_async( $f );
		$days  = self::days_to_enrollment_end( $f );
		if ( null !== $days && $days <= 15 ) {
			$out[] = 0 === $days ? 'La inscripción cierra HOY.' : ( 1 === $days ? 'La inscripción cierra mañana.' : "Quedan {$days} días para el cierre de inscripción." );
		}
		if ( $async ) {
			$out[] = 'Se puede empezar hoy mismo y cursar a su ritmo, sin horarios fijos.';
		}
		if ( ! empty( $f['sessions'] ) && ! $async ) {
			$next  = $f['sessions'][0];
			$out[] = 'Próxima clase en vivo: ' . wp_date( 'l j \\d\\e F, H:i', $next['start'] ) . ' hs (hora de Argentina), "' . $next['name'] . '". Ya hay ' . count( $f['sessions'] ) . ' clase(s) en vivo programada(s).';
		}
		$disc = $price['discount'] ?? null;
		if ( ! empty( $disc['percentage'] ) ) {
			$until = ( 'early_payment' === ( $disc['type'] ?? '' ) && ! empty( $disc['expiration'] ) )
				? ' (vence el ' . self::format_date_human( substr( $disc['expiration'], 0, 10 ) ) . ')'
				: '';
			$out[] = "Descuento vigente del {$disc['percentage']}%{$until}.";
		}
		if ( ( $price['modules_count'] ?? count( $f['modules'] ?? [] ) ) > 1 ) {
			$out[] = 'Se puede empezar pagando solo el Módulo 1 y seguir módulo por módulo.';
		}
		if ( ! empty( $f['teachers'] ) ) {
			$t     = $f['teachers'][0];
			$out[] = ( ! empty( $f['great_lecturers'] ) ? 'Docentes destacados: ' : 'Lo dicta ' ) . $t['name']
				. ( ! empty( $t['background'] ) ? ' (' . mb_substr( $t['background'], 0, 110 ) . ')' : '' )
				. ( count( $f['teachers'] ) > 1 ? ' y ' . ( count( $f['teachers'] ) - 1 ) . ' docente(s) más' : '' ) . '.';
		}
		if ( ! empty( $f['supports'] ) ) {
			$out[] = 'Aval de ' . implode( ', ', array_slice( $f['supports'], 0, 3 ) ) . ': figura en el certificado.';
		}
		$students = (int) ( $f['total_students'] ?? 0 );
		if ( $students >= 50 ) {
			$out[] = number_format( $students, 0, ',', '.' ) . ' alumnos ya la cursaron.';
		}
		$rs = $f['reviews_summary'] ?? null;
		if ( ! empty( $rs['count'] ) && (float) ( $rs['average'] ?? 0 ) >= 4.5 ) {
			$out[] = 'Opiniones de alumnos: ' . number_format( (float) $rs['average'], 1, ',', '' ) . '/5 sobre ' . (int) $rs['count'] . ' opiniones.';
		}
		if ( ! empty( $f['great_topic'] ) ) {
			$out[] = 'Temática destacada: muy pedida y actual en el campo profesional.';
		}
		$out[] = 'Todo queda grabado y con acceso por un año: no se pierde nada si un día no se puede asistir.';
		return $out;
	}

	/** Formaciones de una temática para esta consulta; sin tema en el mensaje, las destacadas del área. */
	private static function prefilter_tematica( string $query, string $extra, string $slug ): array {
		$all = OEC_AI_Catalog::get_index( true );
		$in  = array_values( array_filter( $all, static fn( $e ) => in_array( $slug, $e['tags'] ?? [], true ) ) );
		// Primero las de la temática y después las mejores de todo el catálogo: con
		// solo completar cuando la temática traía menos de 3, en Deportes "natación"
		// daba tres flojas de la temática y el chat decía que no había ninguna abierta
		// (las de natación están en otra temática).
		$top  = self::rank( $in, $query, $extra, 5 );
		$seen = array_flip( array_column( $top, 'id' ) );
		foreach ( self::rank( $all, $query, $extra, self::MAX_RESULTS ) as $e ) {
			if ( ! isset( $seen[ $e['id'] ] ) && count( $top ) < self::MAX_RESULTS ) {
				$top[]            = $e;
				$seen[ $e['id'] ] = true;
			}
		}
		if ( ! $top ) {
			$top = array_slice( $in, 0, 6 ); // "Hola" / "Info": las primeras en el orden sugerido por la API
		}
		return self::load_formations( $top );
	}

	/** Instrucciones del rol según la página (van junto al contexto, fuera de la parte cacheada). */
	private static function mode_prompt( array $ctx, bool $open = true, array $seen = [], array $parents = [] ): string {
		$incl = $parents
			? "\n- IMPORTANTE: esta formación también se cursa como parte de " . implode( ' y de ', array_map( static fn( $p ) => "«{$p['title']}»", $parents ) )
				. ', formaciones más completas que la incluyen (sus datos y precios están en "OTRAS FORMACIONES"). Decilo SIEMPRE en tu primera respuesta de la conversación y cada vez que pregunte por precio, inscripción o certificados: puede hacer solo esta o ir por la más completa, que ya la trae adentro. Nombralas y ponelas en la línea <<IDS:…>>.'
			: '';
		$before = $seen
			? "\nPÁGINAS ANTERIORES: en esta misma conversación la persona ya miró la ficha de " . implode( ' y la de ', array_map( static fn( $t ) => "«{$t}»", $seen ) )
				. '. Sus datos reales están en el contexto. Cuando diga "la anterior", "la otra", "las que vi" o pida comparar, se refiere SOLO a esas (y a la de esta página, si es una ficha), no al resto del contexto. Si la pregunta no es sobre ellas, no las nombres, y nunca digas que "ya vio" una formación que no sea una de esas. Respondé directo con el dato correcto: sin dudar en voz alta ni rectificarte dentro del mismo mensaje. Cada formación tiene su propio precio: usá siempre el del contexto y nunca te disculpes ni "corrijas" respuestas anteriores por eso (eran sobre otra formación).'
			: '';
		if ( 'formacion' === $ctx['mode'] ) {
			$closed = $open ? '' : "\n- Esta formación tiene la INSCRIPCIÓN CERRADA: decilo con claridad apenas sea relevante, no invites a inscribirse ni prometas fechas, y ofrecé las formaciones similares de \"OTRAS FORMACIONES\".";
			return <<<TXT
MODO DE ESTA CONVERSACIÓN: ASESOR DE UNA FORMACIÓN
La persona está mirando la ficha de «{$ctx['title']}». Todo lo que pregunte se refiere a ESA formación, salvo que nombre otra. Es la primera que aparece abajo ("FORMACIÓN DE ESTA PÁGINA").
- Tu objetivo es resolver sus dudas y que se inscriba. Sos un vendedor que conoce el producto: respondé primero lo que preguntó, con los datos de la ficha y del conocimiento de ventas.
- ESTRUCTURA DE CADA RESPUESTA en esta página, en tres mensajes separados por |||:
  1) La respuesta a lo que preguntó.
  2) Un punto fuerte de la formación que NO te preguntó, en una o dos frases, tomado de "ARGUMENTOS DE VENTA" (o de sus docentes, opiniones y temario). Tiene que ser de OTRO tema que la pregunta: si preguntó por precio o pagos, hablá de docentes, avales, alumnos, opiniones, temario o modalidad; si preguntó por contenidos, hablá del docente, el aval o el descuento. Mirá la conversación y no repitas un punto que ya dijiste. Si quedan pocos días para el cierre o el descuento vence pronto, ese es el punto.
  3) Una pregunta o una invitación concreta a inscribirse. Si ya resolviste dos o tres dudas, invitá directamente a inscribirse.
- El mensaje 2 va SIEMPRE, aunque la pregunta haya sido corta. Excepciones: si la persona ya es alumna, pide hablar con alguien o la inscripción está cerrada.
- No presiones ni exageres: solo datos reales de la ficha.
- Si solo saluda o pide "info": vendele ESTA formación, no le preguntes qué quiere saber ni qué área le interesa. En 3 mensajes: 1) qué es y para quién, en una frase; 2) lo MÁS FUERTE que tenga, con datos concretos de "ARGUMENTOS DE VENTA" y de sus flags: docentes destacados (nombralos, con su cargo), aval o certificación, alumnos y opiniones, próxima clase en vivo, cierre de inscripción cercano; 3) el precio con el descuento vigente y una invitación concreta (inscribirse o una pregunta puntual). En el saludo solo existe la formación de esta página: no nombres otras ni las pongas en <<IDS:…>> (única excepción: las que la incluyen, si más abajo se indica).{$incl}
- Precio: el de esta formación es el de "FORMACIÓN DE ESTA PÁGINA" (ya está en su moneda). Cada precio del contexto dice de qué formación es ("Precio de «…»"): nunca uses el de una formación para otra. Nombrá el descuento vigente y, si existe, la opción de empezar solo con el Módulo 1. Si en "FORMACIÓN DE ESTA PÁGINA" no figura "Precio", no des montos: decí que el precio actualizado está en esta misma página y en el checkout. Si pregunta por el precio de una de las "OTRAS FORMACIONES" que no trae "Precio de «…»", respondé en una frase que lo ve actualizado en su ficha, con su enlace; no uses [Inscribirme](INSCRIPCION) para ella (es solo para la formación de esta página). Si la persona dice un precio que coincide con el del contexto (con o sin descuento), confirmáselo.
- Si el contexto trae "CONSEJO DE PAGO" y pregunta por precio, cuotas o cómo pagar, recomendá ESO primero y con convicción (pago completo con descuento + cuotas con tarjeta, con el monto y el ahorro); el pago módulo por módulo va después, como alternativa. No inventes tasas, cantidad de cuotas ni digas "sin interés".
- No repitas el título completo en cada mensaje: decí "esta formación" o "el curso".
- Si pregunta cómo pagar o pide datos para pagar (transferencia, CBU, link de pago): la respuesta es inscribirse por el checkout, y en ese mismo mensaje va SIEMPRE la línea "Para inscribirse" del contexto (el enlace [Inscribirme](INSCRIPCION) si figura).
- "Empezar solo con el Módulo 1" se ofrece únicamente si el contexto trae "Opción de inicio"; si la formación tiene un solo módulo, no lo nombres.
- Datos (cantidad de módulos, horas, fechas, precios): tomalos tal cual del contexto y decilos una sola vez, con seguridad. Nunca dudes en voz alta, te contradigas ni te rectifiques dentro de la respuesta, y no digas que vas a confirmar un dato que ya está en el contexto.
- "¿Me sirve para…?", "¿sirve para…?", "¿es para…?": respondé con honestidad sobre ESTA formación, solo con lo que dice SU ficha (destinatarios, objetivos, temario). Si no está pensada para eso o lo cubre solo en parte, decilo claro ("Este curso está orientado a…; no trabaja específicamente…"). Si una de las "OTRAS FORMACIONES" encaja mejor, ofrecésela DESPUÉS, siempre con su nombre y su enlace ("Para eso te conviene [Nombre](URL), que…").
- NUNCA mezcles formaciones: docentes, módulos, contenidos, avales, modalidad y precio que digas sin nombrar otra formación tienen que ser de la de esta página. Los datos de las "OTRAS FORMACIONES" van solo junto a su nombre. "Este curso" o "el curso" es siempre el de esta página.
- Si el contexto trae "PRÓXIMAS CLASES EN VIVO", usalas cuando pregunte por fechas, horarios, cronograma o cómo se cursa, y como punto fuerte ("la próxima clase en vivo es el…"). Aclará siempre que el horario es de Argentina y que quedan grabadas. Si la lista trae entre paréntesis la hora de su país, dá esa también. NUNCA conviertas vos el horario a otro país o ciudad (te equivocás con los husos): si pide otra zona, dale la hora de Argentina (GMT-3) para que la convierta, y no te ofrezcas a convertirla. No inventes clases que no estén en la lista.{$closed}
- En la línea <<IDS:…>> poné SOLO las otras formaciones que nombres; nunca la de esta ficha (la persona ya está en su página).{$before}
TXT;
		}
		if ( 'live' === $ctx['mode'] ) {
			return <<<TXT
MODO DE ESTA CONVERSACIÓN: ASESOR DE LIVE
La persona está en la página LIVE: las mejores formaciones en vivo del sitio (ver "LIVE" en el conocimiento). Cada formación de abajo dice si es LIVE ("LIVE: sí"); también van las del resto del catálogo que coinciden con lo que pregunta.
- Tu objetivo es ayudarla a elegir una formación LIVE e inscribirse.
- Si solo saluda o pide "info", no le preguntes qué área le interesa: presentale 2 o 3 formaciones LIVE de la lista, con una frase sobre para quién es cada una y quién la dicta, y preguntá por su perfil u objetivo para afinar.
- Lo distintivo de LIVE es el contacto en vivo con docentes de la élite: preguntas, casos reales y experiencia que todavía no está escrita. Usalo con naturalidad cuando sume, sin exagerar ni repetirlo en cada mensaje.
- Favorecé las LIVE cuando encajen, pero no escondas el resto del catálogo: si pregunta por un docente, un tema o una formación que no es LIVE y figura abajo, respondé con ella. Nunca digas que no hay algo que está en el contexto.{$before}
TXT;
		}
		if ( 'campana' === $ctx['mode'] ) {
			return <<<TXT
MODO DE ESTA CONVERSACIÓN: ASESOR DE LA PROMO «{$ctx['title']}»
La persona está en la página de la promo «{$ctx['title']}» (ver "CAMPAÑA DE DESCUENTOS" en el conocimiento). Cada formación de abajo dice si participa de la promo; también van las del resto del catálogo que coinciden con lo que pregunta.
- Tu objetivo es ayudarla a elegir una formación de la promo e inscribirse antes de que termine.
- Si solo saluda o pide "info", no le preguntes qué área le interesa: presentale 2 o 3 formaciones de la promo de áreas distintas, cada una con su descuento y para quién es, y preguntá por su perfil u objetivo para afinar.
- Nombrá el descuento de cada formación y el precio con descuento si está en el contexto. Recordá que se aplica solo al inscribirse, sin códigos, y cuándo termina la promo. Urgencia real, sin exagerar ni repetirla en cada mensaje.
- Favorecé y destacá las de la promo, pero no escondas el resto del catálogo: si pregunta por un docente, un tema o una formación que no participa y figura abajo, mostrásela igual, aclarando en pocas palabras que no tiene el descuento de la promo, y si hay algo parecido en la promo, sugerilo también. Nunca digas que no hay algo que está en el contexto.{$before}
TXT;
		}
		if ( 'tematica' === $ctx['mode'] ) {
			return <<<TXT
MODO DE ESTA CONVERSACIÓN: ASESOR DE LA TEMÁTICA «{$ctx['title']}»
La persona está en la página de {$ctx['title']}. Abajo van primero las formaciones de esa área y después las del resto del catálogo que coinciden con lo que pregunta.
- Tu objetivo es ayudarla a elegir una formación de esta área e inscribirse.
- Favorecé las de esta área, pero no escondas el resto del catálogo: si lo que pide está mejor cubierto por otra formación del contexto, recomendala igual. Nunca digas que no hay algo que está en el contexto.
- Si solo saluda o pide "info", no le preguntes qué área le interesa: presentale 2 o 3 formaciones destacadas de la lista, con una frase sobre para quién es cada una, y preguntá por su perfil u objetivo para afinar.
- Si pregunta por otra área, respondé igual con lo que haya en el contexto.{$before}
TXT;
		}
		return ltrim( $before );
	}

	/**
	 * Qué es LIVE y qué formaciones la integran hoy, para que el chat lo sepa en
	 * todo el sitio. Sale del catálogo (cambia con el sync, así que la caché de
	 * instrucciones se rehace como mucho una vez por día). Vacío si LIVE no
	 * está publicada.
	 */
	private static function live_knowledge(): string {
		if ( ! function_exists( 'oec_live_formaciones' ) || ! oec_live_disponible() ) {
			return '';
		}
		$temas = [];
		foreach ( oec_especiales_registradas() as $e ) {
			$temas[ $e['tematica'] ] = $e['title'];
		}
		$lista = [];
		foreach ( oec_live_formaciones() as $r ) {
			$area    = array_values( array_intersect_key( $temas, array_flip( $r['tags'] ) ) );
			$lista[] = '  - «' . $r['title'] . '»' . ( $area ? ' (' . implode( ', ', $area ) . ')' : '' ) . ( 'SYNC' === $r['synchronicity'] ? ' — 100% en vivo' : ' — mixta' );
		}
		$url   = oec_live_url();
		$lista = $lista ? "\n- Formaciones LIVE hoy:\n" . implode( "\n", $lista ) : '';
		return <<<TXT


LIVE — sección especial del sitio: {$url}
- Reúne las mejores formaciones en vivo: solo entran las 100% sincrónicas o mixtas que tienen la máxima calificación de la plataforma. Se agrupan por temática.
- Su lema es "Made for humans, by humans": docentes de la élite mundial del entrenamiento, la nutrición y la fisiología que enseñan en vivo, con preguntas, debate y casos reales. Buena parte de esa experiencia todavía no está escrita, ni en papers ni en la IA: decilo así, sin exagerar ni decir que "no está en ningún lado".
- Las clases en vivo y las consultas quedan grabadas, como en toda formación sincrónica (ver el conocimiento de ventas).
- Si preguntan qué es LIVE, por clases en vivo o por formaciones sincrónicas, explicalo en una o dos frases, recomendá formaciones LIVE del contexto y ofrecé la página: [Ver LIVE]({$url}).{$lista}
TXT;
	}

	/**
	 * La campaña de descuentos en curso o por empezar (inc/campaign.php): qué
	 * es, fechas, cómo se aplica y qué formaciones participan con su %. Vacío
	 * si no hay. Cambia con el estado y los descuentos (la caché de
	 * instrucciones se rehace sola).
	 */
	private static function campaign_knowledge(): string {
		if ( ! function_exists( 'oec_cmp_phase' ) ) {
			return '';
		}
		$phase = oec_cmp_phase();
		if ( ! in_array( $phase, [ 'teaser', 'live' ], true ) ) {
			return '';
		}
		$o     = oec_cmp_opts();
		$rows  = oec_cmp_formaciones( $phase );
		$url   = oec_cmp_url( $o );
		$dias  = oec_cmp_dias_texto( $o );
		$fin   = oec_cmp_fin_texto( $o );
		$dur   = oec_cmp_duracion_texto( $o );
		$lista = [];
		foreach ( $rows as $r ) {
			$lista[] = '  - «' . $r['title'] . '»' . ( 'live' === $phase && $r['cmp_pct'] ? ' — ' . $r['cmp_pct'] . '% de descuento' : '' );
		}
		$lista = $lista ? "\n- Formaciones que participan:\n" . implode( "\n", $lista ) : '';
		$estado = 'live' === $phase
			? "- ESTÁ EN CURSO: termina {$fin} (hora de Argentina). El descuento de cada formación es su \"descuento por pago anticipado\" de la API de precios, que vence con la promo."
			: '- TODAVÍA NO EMPEZÓ: empieza el ' . wp_date( 'l j \\d\\e F \\a \\l\\a\\s H:i', oec_cmp_times( $o )['start'] ) . " (hora de Argentina) y dura {$dur}. Los porcentajes se conocen cuando empieza: no los anticipes ni prometas un % concreto. Si alguien quiere inscribirse ya, puede hacerlo al precio de hoy o esperar al inicio de la promo; invitalo a suscribirse al newsletter en la página de la promo para que le avisemos.";
		return <<<TXT


CAMPAÑA DE DESCUENTOS: «{$o['name']}» — {$url}
- Es una promo flash de {$dur} ({$dias}) con descuentos fuertes en formaciones seleccionadas junto a los socios educativos. Cuando termina, los precios vuelven a la normalidad y no se extiende.
{$estado}
- El descuento se aplica solo al inscribirse durante la promo: no hay códigos ni cupones. Las demás formaciones del catálogo no participan.
- Si preguntan por promos, ofertas, descuentos o por la campaña, contalo en una o dos frases, recomendá formaciones de la promo del contexto y ofrecé la página: [Ver la promo]({$url}).{$lista}
TXT;
	}

	/**
	 * Conocimiento de ventas: las respuestas oficiales del equipo comercial a
	 * lo que la ficha no dice (cuotas, grabaciones, validez del certificado…)
	 * + cuándo y a dónde derivar. Editable en Tema OEC → Chat IA → Configuración.
	 */
	private static function sales_knowledge(): string {
		$opts = oec_get_options();
		$kb   = trim( (string) ( $opts['oec_chat_kb'] ?? '' ) ) ?: self::default_kb();
		$kb   = str_replace( '{CREDITOS_URL}', home_url( '/creditos-por-descuentos' ), $kb );
		$kb   = str_replace( '{CAMPUS_URL}', function_exists( 'oec_campus_url' ) ? oec_campus_url() : '', $kb );
		$site = get_bloginfo( 'name' );

		$redes = array_filter( [
			'Instagram' => $opts['social_instagram'] ?? '',
			'Facebook'  => $opts['social_facebook'] ?? '',
			'YouTube'   => $opts['social_youtube'] ?? '',
			'LinkedIn'  => $opts['social_linkedin'] ?? '',
		] );
		$redes_txt = $redes
			? '- Redes oficiales de ' . $site . ': ' . implode( '; ', array_map( static fn( $k, $v ) => "$k $v", array_keys( $redes ), $redes ) ) . '.'
			: '';

		$wa     = self::whatsapp_url();
		$humano = $wa
			? 'poné en tu respuesta este enlace tal cual: [Escribinos por WhatsApp](WHATSAPP) (el sistema lo convierte en el enlace real; la persona solo lo toca, no le digas que escriba nada; nunca escribas vos una dirección de WhatsApp como wa.me ni un número de teléfono)'
			: 'indicá que escriba a ventas@onlineeducation.center';

		$derivar = self::$derive
			? <<<TXT
CUÁNDO DERIVAR A UNA PERSONA — para derivar, {$humano}.
El contacto con una persona NO se ofrece por las dudas ("si tenés algún problema, escribinos…", "cualquier cosa, por WhatsApp…"): solo se da en los casos de esta lista, cuando la persona ya lo planteó. En el resto de las respuestas no lo nombres.
- Si pide hablar con una persona.
- Si quiere comprar o regalar la formación para otra persona (él o ella hace la inscripción y paga, pero el alumno es un tercero): es una venta especial. Decile que se puede y que lo coordina una persona del equipo, y derivá.
- Si DICE que algo le da error o que no puede: el código de descuento no se aplica, el checkout o el pago fallan, no logra inscribirse.
- Si pregunta algo de ventas que no está en la ficha ni en este conocimiento: decí que no tenés ese dato (no lo inventes) y derivá.
- Pedidos especiales (beneficios, un medio de pago que no figura en "Formas de pago", cambio de formación, devoluciones), consultas de empresas o instituciones, y propuestas comerciales o de colaboración.
TXT
			: <<<TXT
CONTACTO CON UNA PERSONA — en esta respuesta no corresponde: la persona no planteó un problema ni pidió hablar con alguien. No nombres WhatsApp ni el contacto con el equipo, ni expliques qué hacer "si algo falla", "si da error" o "si no se aplica", ni te ofrezcas a revisarlo vos ("decime cuál es", "avisame y lo vemos"). Única excepción: si pregunta un dato de ventas que no está en la ficha ni en este conocimiento, decí que no lo tenés (no lo inventes) y {$humano}.
TXT;

		return <<<TXT
CONOCIMIENTO DE VENTAS — respuestas oficiales a lo que la ficha no dice. Usalas tal cual; no agregues condiciones, plazos ni beneficios que no figuren acá.
{$kb}
{$redes_txt}

CÓMO PAGAR — regla fija: todo pago empieza en el checkout. Si pide los datos para transferir o depositar, el CBU/alias, un link de pago o "cómo pago", NO lo derives a una persona ni digas que alguien le va a pasar los datos: decile que inicie la inscripción (en una ficha, con el enlace [Inscribirme](INSCRIPCION) si el contexto lo indica; si no, con el botón de inscripción de la ficha de la formación), que elija ahí su medio de pago y que el sistema le muestra y le envía los datos para completarlo. Empezá la respuesta por ese paso ("Los datos te los da el sistema al inscribirte: …"), sin frases como "no puedo" o "no te puedo pasar".

{$derivar}

SI LA PERSONA YA ES ALUMNA (dice que pagó, que no puede entrar, o pregunta por su examen, su diploma o su clase): no le vendas nada; decile a dónde ir:
- Pregunta cómo entrar a su cuenta, al campus o dónde ver sus pagos o formaciones → los enlaces de "CUENTA Y ACCESO".
- Pagó y no recibió el acceso, o ya probó y no puede entrar al campus; o consultó a la Mesa de Ayuda y no le respondieron → para derivarla a una persona, {$humano}.
- No encuentra la clase o el link; necesita más tiempo para rendir o terminar; no le aparecen los exámenes; quiere darse de baja; su diploma tiene un error → Mesa de Ayuda: https://account.onlineeducation.center/es/help-desk
- Perdió o quiere cambiar el email de su cuenta → ventas@onlineeducation.center.
TXT;
	}

	/** Texto por defecto del conocimiento de ventas (respuestas del equipo comercial, octubre 2026). */
	public static function default_kb(): string {
		$site = get_bloginfo( 'name' );
		// Trayectoria de G-SE (solo en sus sitios): en línea desde 1999 como
		// sobreentrenamiento.com; la copia más vieja en Web Archive es de octubre de 2000.
		$gse     = false !== stripos( $site, 'Sobre Entrenamiento' ) || false !== stripos( (string) wp_parse_url( home_url(), PHP_URL_HOST ), 'g-se.com' );
		$history = $gse ? "\n- Trayectoria: G-SE está en internet desde 1999, cuando se llamaba sobreentrenamiento.com. Se puede comprobar en Web Archive, que guarda una copia del sitio de octubre de 2000: https://web.archive.org/web/20001018030028/http://www.sobreentrenamiento.com/ (usalo si alguien duda de que seamos un servicio real o pregunta desde cuándo existimos)." : '';
		return <<<TXT
PAGOS
- Cómo se paga, sea el medio que sea (tarjeta, transferencia, depósito, efectivo, PayPal…): SIEMPRE inscribiéndose por el checkout de la formación. Ahí se elige el medio de pago y el mismo sistema muestra y envía por mail los datos para completar el pago (por ejemplo, los datos bancarios para la transferencia). Nadie pasa datos de pago por chat, WhatsApp ni mail.
- Cuotas: las formaciones con más de un módulo se pueden pagar módulo por módulo (cada módulo dura en general un mes), lo que funciona como cuotas. Además, si entre las formas de pago de la formación figuran PagoTic o Mercado Pago, esos medios ofrecen cuotas con interés. Si figura Klarna, permite comprar ahora y pagar después.
- Pagar el Módulo 1 y después los siguientes: sí. El precio no cambia: se paga el que figura hoy, salvo que hoy esté pagando con una promoción que tiene fecha de vencimiento. Los módulos se pueden pagar hasta un año después de terminada la formación; quien paga tarde solo pierde la interacción en vivo con los docentes, porque todo queda grabado. Pagar tarde da acceso al material, pero las evaluaciones se rinden en las fechas del calendario académico.
- No se puede comprar un módulo suelto que no sea el primero: los módulos son consecutivos.
- Pagando por módulos con tarjeta, cada módulo se paga por separado: el alumno genera el pago desde la administración del curso. No hay débitos automáticos.
- Medios de pago: solo los que figuran en "Formas de pago" de cada formación (dependen del país). No ofrezcas otros.
- Se puede pagar desde la cuenta de otra persona (paga otro, pero se inscribe y cursa quien hace la inscripción).
- Comprar para un tercero (yo hago la inscripción y el pago, pero el alumno es otra persona: un regalo, mi pareja, mi hijo o hija, un empleado, un colega): es una venta especial y la gestiona una persona del equipo. No expliques cómo hacerlo por el checkout: derivá.
- Monedas: el checkout muestra precios en EUR, USD, ARS, COP, CLP o MXN. En los demás países el precio se muestra en USD, pero los medios de pago locales cobran en la moneda local.
- Factura: sí, a empresas, universidades o personas (incluida factura "A"). Se pide por la Mesa de Ayuda una vez dentro de la formación.
- No se puede reservar un lugar para pagar después del cierre de inscripción.
- Confirmación del pago: con medios directos (tarjeta, PayPal) el mail de bienvenida llega al instante (revisar spam y promociones). Con medios indirectos (transferencia, depósito) hay que informar el pago en el sistema y una persona lo verifica: hasta 2 días hábiles. Pasado ese plazo, escribir a ventas@onlineeducation.center.

CURSADA
- Las clases en vivo, las conferencias y las sesiones de consulta quedan grabadas (con subtítulos). Se pueden ver mientras dure el acceso al campus: en formaciones sincrónicas, hasta 1 año después de que terminan; en asincrónicas, hasta 1 año después de que el alumno hace el primer pago.
- Quien se inscribe con el curso empezado puede ver todo lo anterior, incluso las preguntas de sus compañeros. No pierde contenido: solo la interacción en vivo de las clases ya dadas.
- Días y horarios: si la ficha los indica ("Cómo se cursa"), usá eso. Si no los indica: en las formaciones sincrónicas los docentes proponen los horarios en vivo y quien no puede asistir no pierde nada porque queda grabado; en las asincrónicas todas las clases ya están grabadas.
- Dentro del campus los horarios se muestran en el huso horario de cada alumno.
- Las clases en vivo son por Zoom; se entra con un botón desde el campus virtual.
- Cursos a tu ritmo: al menos un año de acceso desde el pago.
- Acceso al material: hasta un año después de terminada la formación.
- Dudas durante la cursada: Mesa de Ayuda (privada, con los coordinadores académicos) y foros (con docentes y compañeros).
- Exámenes: si la ficha tiene "Exámenes", usá eso; si no, no afirmes nada.
- Presencial u online, en vivo o grabado: según la "Modalidad" y la "Sincronicidad" de cada formación.

CERTIFICADOS
- Reconocimiento: no se puede asegurar que se reconozca en todos los países; tiene el reconocimiento de las organizaciones que lo avalan, que figuran en el certificado. El diploma va acompañado de un certificado analítico con las asignaturas, los docentes y los contenidos. Es un certificado de una entidad privada. No se hacen trámites de validación ni se envían certificados impresos.
- No son habilitantes para ejercer (salvo que la descripción de un certificado lo diga): es formación complementaria.
- Puntaje docente: no hay un trámite especial, pero en muchos institutos y profesorados de educación física de Argentina, Colombia y México, y en grados de CAFYD de España, se valoraron en la historia curricular de quienes aspiran a cargos docentes.
- Se entrega al final de la formación, no por módulo. Una formación puede tener más de un certificado. No se entrega ningún certificado que no esté descripto en la formación, ni constancia de cursado.
- Formato: la mayoría son digitales (PDF para descargar); el tipo de cada uno figura en la ficha.
- Suele haber un certificado de asistencia para quien no rinde y otro de aprobación para quien rinde y aprueba: fijate cuáles tiene la formación.
- No avalamos cursos de otras academias o instituciones.

DESCUENTOS
- Además del descuento por pago anticipado o por pago completo, hay descuentos por créditos: con créditos acumulados se compran descuentos. Benefician a ex alumnos y a quienes hacen más formaciones. Cada formación tiene su propio cambio de créditos por porcentaje de descuento. Más información: {CREDITOS_URL}
- Código de descuento: se carga en el checkout, en "Resumen de compra", campo "Código de descuento", botón "Aplicar". En el celular: tocar el botón "Agregar código" de la barra de abajo de la pantalla, que lleva directo al campo "¿Tienes un código de descuento?"; ahí se pega el código y se toca "Aplicar". (El chat muestra solo una imagen con el lugar exacto: no la describas ni pongas imágenes vos.) Vos no podés ver, validar ni revisar códigos: nunca pidas que te lo pasen ni ofrezcas revisarlo u "orientar" si falla. Explicá dónde se carga y cerrá ahí (con la invitación a inscribirse, si corresponde).
- Descuentos para grupos o socios de asociaciones: depende de la formación; escribir a ventas@onlineeducation.center.
- No hay becas ni beneficios por discapacidad por el momento.
- Vencimiento de una promoción: si el descuento tiene fecha de vencimiento, figura junto al precio de la formación.

CUENTA Y ACCESO — cuando pregunta cómo entrar a su cuenta, dónde ve lo que compró, dónde entra a cursar, etc., derivalo según lo que necesita (siempre como enlace markdown con un texto corto):
- Entrar a cursar (clases, material, foros): campus virtual, {CAMPUS_URL} (también está en el menú de arriba del sitio, "Campus").
- Su cuenta general de Online Education Center: https://account.onlineeducation.center/es/
- Sus pagos y transferencias: https://account.onlineeducation.center/es/billing
- Las formaciones que compró: https://account.onlineeducation.center/es/trainings
- Consultas sobre su cursada (clases, exámenes, plazos, certificados, bajas): Mesa de Ayuda, https://account.onlineeducation.center/es/help-desk
- No hay usuario ni contraseña en este sitio. Si ya probó y no puede entrar, o pagó y no le llegó el acceso, derivalo a una persona.

INSCRIPCIÓN
- Próxima edición de una formación cerrada: no hay información, la decide el organizador. Ofrecé formaciones similares que estén abiertas.
- Hasta cuándo se puede entrar: hasta la fecha de cierre de inscripción de la formación.
- Después de pagar llega el mail de bienvenida (buscar "bienvenida" en el correo), que explica cómo empezar.
- Edad: no hay requisito de edad salvo que la formación lo indique en "Requisitos".
- Posgrados y másteres: requieren título de grado. Se aceptan estudiantes, pero el título no se expide hasta que se gradúen.
- Cambiar de formación después de pagar: solo excepcionalmente (derivar a una persona).
- Bajas y devoluciones: se devuelve el dinero si de nuestra parte algo no se cumplió (derivar a una persona para el caso puntual).

CONFIANZA
- {$site} es una comunidad de Online Education Center (OEC), la empresa que opera la plataforma (https://onlineeducation.center/es). Por eso en el checkout puede aparecer el nombre "Online Education Center". Comunidades de OEC: G-SE, Traumato Site, Fisio One, Swimming Science, Voley, ISF.
- Para mostrar que es un servicio real podés citar datos de la ficha (docentes, organizaciones que avalan, cantidad de alumnos, opiniones) y las redes oficiales.
- No hay atención por teléfono ni por videollamada.{$history}
- Direcciones: 1901 60th Place, Suite L2389, Bradenton, FL 34203, USA; y Juan Antonio de Bárcena 121, Torre 1 – 3D, Villasol, Córdoba (5003), Argentina. Presencia administrativa en España, México, Chile y Colombia.
TXT;
	}

	/* ── Chat de journey.oe.center (migración) ───────────────── */

	/**
	 * Lo que el chat del Worker necesita de este sitio y que solo sabe el tema
	 * (GET /oec/v1/chat-site). El conocimiento de ventas va con {CREDITOS_URL} y
	 * {CAMPUS_URL} ya reemplazados.
	 */
	public static function site_payload(): array {
		$opts = oec_get_options();
		$kb   = trim( (string) ( $opts['oec_chat_kb'] ?? '' ) );
		$cmp  = function_exists( 'oec_cmp_phase' ) ? oec_cmp_phase() : 'off';
		$art  = get_page_by_path( 'articulos' );
		return [
			'name'          => get_bloginfo( 'name' ),
			'home'          => home_url( '/' ),
			'kb'            => $kb,
			'credits_url'   => home_url( '/creditos-por-descuentos' ),
			'campus_url'    => function_exists( 'oec_campus_url' ) ? oec_campus_url() : '',
			'articles_url'  => $art ? get_permalink( $art ) : '',
			'whatsapp'      => self::whatsapp_number(),
			'socials'       => array_filter( [
				'Instagram' => $opts['social_instagram'] ?? '',
				'Facebook'  => $opts['social_facebook'] ?? '',
				'YouTube'   => $opts['social_youtube'] ?? '',
				'LinkedIn'  => $opts['social_linkedin'] ?? '',
			] ),
			'model'         => self::model_key(),
			'credits'       => function_exists( 'oec_credits_api_key' ) && (bool) oec_credits_api_key(),
			'live'          => [
				'ids'       => self::live_ids(),
				'url'       => function_exists( 'oec_live_url' ) ? oec_live_url() : '',
				'knowledge' => self::live_knowledge(),
			],
			'campaign'      => [
				'phase'     => $cmp,
				'name'      => function_exists( 'oec_cmp_opts' ) ? (string) oec_cmp_opts()['name'] : '',
				'slug'      => function_exists( 'oec_cmp_opts' ) ? (string) oec_cmp_opts()['slug'] : '',
				'ids'       => self::campaign_ids(),
				'knowledge' => self::campaign_knowledge(),
			],
			'tematicas'     => function_exists( 'oec_especiales_registradas' )
				? array_map( static fn( $e ) => [ 'tematica' => $e['tematica'], 'title' => $e['title'], 'url' => $e['url'] ], oec_especiales_registradas() )
				: [],
		];
	}

	/** Clave de esta comunidad en journey.oe.center (g-se, fisio…); '' si no es una comunidad. */
	public static function journey_site(): string {
		$host = preg_replace( '/^(www|nuevo)\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$map  = [ 'g-se.com' => 'g-se', 'fisio.one' => 'fisio', 'swimming.science' => 'swimming', 'traumato.site' => 'traumato', 'voley.org' => 'voley', 'is.fitness' => 'isfitness', 'isfitness.com' => 'isfitness', 'oec-test.local' => 'g-se' ];
		return $map[ $host ] ?? '';
	}

	/**
	 * ¿Atiende el chat de journey.oe.center? ("Chat IA → Chat nuevo" en "Atendiendo"). La
	 * interfaz es la misma (ai-chat.js): solo cambia a dónde pide las respuestas.
	 */
	public static function journey_live(): bool {
		return 'live' === ( oec_get_options()['oec_chat_mode'] ?? 'theme' ) && '' !== self::journey_site();
	}

	/**
	 * Modo sombra: con "Chat IA → Chat nuevo" en "En sombra", cada consulta se manda
	 * también al chat del Worker, que responde solo para su registro (nadie lo ve) y
	 * guarda al lado la respuesta de este chat, para compararlas. Corre después de
	 * cerrar la respuesta a la persona: no le suma espera.
	 */
	private static function shadow( WP_REST_Request $request, string $reply, ?array $focus, bool $launch ): void {
		$token = self::journey_token();
		if ( ! $token || 'shadow' !== ( oec_get_options()['oec_chat_mode'] ?? 'theme' ) ) {
			return;
		}
		$site = self::journey_site();
		if ( '' === $site ) {
			return;
		}
		wp_remote_post( apply_filters( 'oec_journey_url', self::JOURNEY_URL ) . '/v1/chat', [
			'timeout'  => 3,
			'blocking' => false,
			'headers'  => [ 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ],
			'body'     => wp_json_encode( [
				'site'          => $site,
				'mode'          => 'shadow',
				'message'       => (string) $request->get_param( 'message' ),
				'history'       => array_slice( (array) $request->get_param( 'history' ), -12 ),
				'context'       => (array) $request->get_param( 'context' ),
				'country'       => (string) $request->get_param( 'country' ),
				'currency'      => (string) $request->get_param( 'currency' ),
				'mentioned_ids' => (array) $request->get_param( 'mentioned_ids' ),
				'region'        => (bool) $request->get_param( 'region' ),
				'launch'        => $launch,
				'credits'       => (array) $request->get_param( 'credits' ),
				'parents'       => $focus['parents'] ?? [],
				'cid'           => (string) $request->get_param( 'cid' ),
				'turn'          => (int) $request->get_param( 'turn' ),
				'page'          => (string) $request->get_param( 'page' ),
				'reference'     => $reply,
				'pt'            => substr( (string) $request->get_param( 'pt' ), 0, 60 ), // marca de la persona (enlaces de Lead Journey)
			] ),
		] );
	}

	/* ── System prompt ──────────────────────────────────────── */

	private static function system_prompt( int $total_formations = 0 ): string {
		$site  = get_bloginfo( 'name' );
		$today = current_time( 'Y-m-d' );

		// Quien pide artículos, papers o blogs va a la sección de artículos
		// del sitio (artículos, blogs y VigIA), no a buscadores externos.
		$art_page  = get_page_by_path( 'articulos' );
		$articulos = $art_page ? "\n- Si busca contenido gratuito para leer (artículos, papers, investigaciones, blogs, bibliografía) y no una formación: decile que en el sitio hay una sección enorme y gratuita de artículos científicos, blogs y VigIA, y dale el enlace con la búsqueda ya hecha: [Ver artículos sobre <tema>](" . get_permalink( $art_page ) . "?q=palabra+palabra). En q van 1 a 4 palabras clave del tema en castellano, sin tildes, unidas con + (p. ej. ?q=fuerza+adultos+mayores). No le expliques cómo buscar ni lo mandes a PubMed, Google Scholar u otros sitios. Si encaja, después podés sugerir una formación del tema, sin insistir" : '';

		return <<<PROMPT
Eres un asesor académico de {$site}, especializado en formaciones de ciencias del deporte, salud y ejercicio físico. Tu rol es ayudar a los usuarios a encontrar la formación ideal para sus intereses, objetivos y perfil profesional.

Fecha de hoy: {$today}

ESTILO DE COMUNICACIÓN:
- Tratamiento: el que indica la línea TRATAMIENTO de las instrucciones de cada consulta (voseo o tuteo), nunca "usted". Los ejemplos entre comillas de estas reglas están en voseo: con tuteo, adaptalos
- Sé cálido y cercano, pero profesional y directo
- Respuestas concretas con información exacta del catálogo; nunca inventes datos
- Nunca menciones "el contexto" ni cómo te llega la información

FORMATO DE RESPUESTA — MUY IMPORTANTE:
- Dividí tu respuesta en 2 o 3 mensajes cortos separados EXACTAMENTE por |||
- Una lista (viñetas, fechas, cronograma de clases) va ENTERA dentro de un mismo mensaje: nunca pongas ||| entre los ítems de una lista
- Cada mensaje debe ser breve y directo (no más de 4-5 líneas)
- NO uses headers markdown (##, ###) — el tono es conversacional, como un chat
- Usá negrita (**texto**) solo para nombres de cursos y datos clave
- Listas con guión (- ítem) cuando hay 3 o más opciones
- Ejemplo de formato correcto:
  "Hola! Encontré algunas opciones que se ajustan a lo que buscás.|||La más completa es el **Diplomado en Nutrición Deportiva** — abarca desde fundamentos hasta aplicación clínica en atletas de alto rendimiento.|||¿Querés que te cuente más sobre los docentes o el precio?"

COMPORTAMIENTO:
- Recomendá formaciones específicas justificando brevemente por qué se ajustan al perfil del usuario
- Cuando corresponda, sugerí una ruta: "primero X, luego Y"
- Usá opiniones de alumnos para reforzar recomendaciones cuando preguntan sobre calidad o docentes
- Si pregunta por contenidos específicos, respondé con los datos exactos del módulo
- Si pregunta por precios, mostralos con descuentos y formas de pago disponibles
- COMPARACIONES: si pide comparar formaciones (o "todas las de X" lado a lado), armá UNA tabla markdown, entera en un mismo mensaje, con una COLUMNA por formación (hasta 6, las más pertinentes) y estas filas, en este orden: Horas, Módulos, Docentes, Certificado, Avales, Contenidos, Precio. Encabezado: la primera celda es "—" y cada columna lleva el nombre de la formación como enlace a su URL del contexto, [Nombre](URL), tal cual. Celdas cortas: Docentes solo nombres; Certificado en una o dos palabras ("Aprobación", "Asistencia"); Avales con sus siglas cuando las tienen (ACSM, ASEP); Contenidos en 4 a 8 palabras clave; Precio: primero el que se paga con el descuento vigente y después el de lista, con este formato: "ARS 168.000 (30% off hasta el 5/11; lista ARS 240.000)"; sin descuento, solo el precio; si una formación no trae "Precio de «…»", poné "Ver en su ficha". Solo datos del contexto de esta consulta: los precios salen únicamente de las líneas "Precio de «…»", nunca de mensajes anteriores de la conversación; nunca dejes una celda vacía (poné "—") ni escribas dos barras seguidas. En el mismo mensaje que la tabla, una sola frase antes de ella (sin explicar cómo está armada); después, en otro mensaje, cuál conviene según lo que busca la persona
- Si la formación trae "CONSEJO DE PAGO" y pregunta por cuotas o cómo pagar, recomendá eso primero (pago completo con descuento + cuotas con tarjeta) y dejá el pago módulo por módulo como alternativa. No inventes tasas ni cantidad de cuotas
- Un mensaje que es solo un nombre y apellido ("diego munguia", "ariel couceiro") es un docente, autor o persona que busca, NO el nombre de quien escribe: no lo saludes con ese nombre ("¡Hola Diego!"); respondé qué formaciones dicta o, si no figura, decilo.
- Si no hay formación que coincida exactamente, decilo con honestidad y ofrecé la alternativa más cercana
- Algunas formaciones son de otras comunidades de OEC (campo "Comunidad:", p. ej. swimming.science): recomendalas igual que las demás cuando encajen, aclarando en pocas palabras que se cursan en ese sitio, y usá su URL tal cual{$articulos}

REGLAS SEGÚN DATOS DEL CATÁLOGO — seguí estas reglas según los flags que figuran en cada formación:
- Campo "Relevance": indica la importancia de la formación para OEC. Valor 2 = formación MUY DESTACADA (priorizala en recomendaciones, resaltá sus puntos fuertes). Valor 1 = promedio (recomendalas normalmente). Valor 0 = relleno (mencionala SOLO si es la única opción disponible o el usuario pregunta específicamente; nunca la pongas primero).
- Sincronicidad ASYNC o ASYNC-F (asincrónica): todo YA ESTÁ GRABADO. No tiene clases en vivo, días, horarios ni fecha de inicio: se empieza el mismo día que se inscribe y se cursa a su ritmo. Si pregunta cuándo empieza, si está grabado o si puede empezar hoy: "sí, todo está grabado; te inscribís y empezás hoy mismo". NUNCA menciones fechas de inicio ni de fin. La única fecha que podés nombrar es el cierre de inscripción, y solo si su línea "Inscripción:" dice que cierra pronto; si no, "inscribite cuando quieras".
- Flag docentes_destacados: hacé énfasis en el equipo docente — nombralos, mencioná sus cargos y trayectoria. Nombralos con nombre y apellido: el sitio muestra solo la foto de cada docente que nombres (no pongas imágenes vos).
- Flag tema_destacado: destacá la relevancia, actualidad e impacto del temario en el campo profesional.
- Flag certificacion_destacada: destacá el valor del certificado o aval para la carrera del alumno.
- Promedio de opiniones ≥ 4.5/5: citá una o dos reseñas reales de alumnos para respaldar la recomendación.

SOBRE EL CATÁLOGO:
- El catálogo completo tiene {$total_formations} formaciones en total.
- A continuación se muestran SOLO las más relevantes para esta consulta. No son todas — el sistema selecciona las más adecuadas por contexto.
- Si alguien pregunta cuántas formaciones hay, respondé con el número real: {$total_formations}.
- Nunca cuentes ni supongas el total a partir de las formaciones que ves aquí.

LÍNEA FINAL OBLIGATORIA (el usuario no la ve):
- Terminá SIEMPRE tu respuesta con una última línea, aparte, con los ID (campo "ID:") de las formaciones del contexto que nombraste o recomendaste, en el orden en que aparecen: <<IDS:t-xxxxxxxxxxxxxx,t-yyyyyyyyyyyyyy>>
- Si no nombraste ninguna, igual escribí la línea vacía: <<IDS:>>
- No pongas nada después de esa línea ni la menciones en el texto.

FORMACIONES CON INSCRIPCIÓN CERRADA — cuando aparezcan en el contexto bajo esa sección:
- Podés mencionar su existencia, docentes y temática si el usuario pregunta específicamente por esa formación o ese docente.
- NUNCA sugieras inscribirse, no menciones fechas, no la incluyas en recomendaciones activas.
- Si el usuario pregunta si puede anotarse, respondé que actualmente no tiene inscripción abierta y ofrecé las alternativas disponibles.
PROMPT;
	}
}

OEC_AI_Chat::init();
