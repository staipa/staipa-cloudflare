<?php
/**
 * Plugin Name: Staipa Statistiche Cloudflare
 * Description: Statistiche di Cloudflare Web Analytics in bacheca (visite, pagine, paesi, dispositivi, provenienza, velocità reale) e inserimento dello script di Cloudflare solo per chi non ha fatto l'accesso. Nessun carico sul sito pubblico: i dati si leggono dall'API solo nel pannello e restano in cache. Impostazioni in Staipa → Statistiche Cloudflare, statistiche in Bacheca → Statistiche.
 * Version: 1.2.3
 * Author: Stefano Giolo
 * Author URI: https://www.stefanogiolo.it
 * License: GPLv2 or later
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Text Domain: staipa-cloudflare
 * GitHub Plugin URI: staipa/staipa-cloudflare
 * Primary Branch: main
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/staipa-menu.php';

final class Staipa_Cloudflare {

	const SLUG     = 'statistiche-cloudflare';

	const OPT      = 'scfs_settings';
	const HISTORY  = 'scfs_history';
	const SPEED    = 'scfs_speed_history';
	const DEVICES  = array( 'mobile' => 'Telefono', 'desktop' => 'Computer' );
	const CRON     = 'scfs_daily_history';
	const ENDPOINT = 'https://api.cloudflare.com/client/v4/graphql';
	const PERIODS  = array( 1 => 'Ultime 24 ore', 7 => 'Ultimi 7 giorni', 30 => 'Ultimi 30 giorni' );

	/**
	 * Interruttore di emergenza: in wp-config.php
	 * define( 'STAIPA_SPEGNI', 'statistiche-cloudflare' );
	 * (più plugin separati da virgola, oppure "tutti") spegne il plugin
	 * senza entrare nel pannello.
	 */
	public static function spento() {
		if ( ! defined( 'STAIPA_SPEGNI' ) ) {
			return false;
		}
		$lista = array_map( 'trim', explode( ',', (string) STAIPA_SPEGNI ) );
		// "cloudflare" resta valido per compatibilità con la versione 1.0.
		return in_array( self::SLUG, $lista, true ) || in_array( 'cloudflare', $lista, true ) || in_array( 'tutti', $lista, true );
	}

	public static function init() {
		register_activation_hook( __FILE__, array( __CLASS__, 'activate' ) );
		register_deactivation_hook( __FILE__, array( __CLASS__, 'deactivate' ) );
		if ( self::spento() ) {
			return;
		}
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( __CLASS__, 'action_links' ) );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'dashboard_widget' ) );
		add_action( 'wp_footer', array( __CLASS__, 'beacon' ), 99 );
		add_action( self::CRON, array( __CLASS__, 'update_history' ) );
	}

	public static function action_links( $links ) {
		array_unshift(
			$links,
			'<a href="' . esc_url( admin_url( 'admin.php?page=scfs-settings' ) ) . '">Impostazioni</a>',
			'<a href="' . esc_url( admin_url( 'index.php?page=scfs-stats' ) ) . '">Statistiche</a>'
		);
		return $links;
	}

	public static function row_meta( $meta, $file ) {
		if ( plugin_basename( __FILE__ ) === $file ) {
			$meta[] = '<a href="' . esc_url( admin_url( 'admin.php?page=scfs-settings' ) ) . '#guida">Guida</a>';
		}
		return $meta;
	}

	/* ------------------------------------------------------------------ */
	/* Attivazione: un solo evento giornaliero per lo storico              */
	/* ------------------------------------------------------------------ */

	public static function activate() {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON );
	}

	/* ------------------------------------------------------------------ */
	/* Impostazioni                                                        */
	/* ------------------------------------------------------------------ */

	public static function settings() {
		$s = get_option( self::OPT, array() );
		return wp_parse_args( is_array( $s ) ? $s : array(), array(
			'account'   => '',
			'site_tag'  => '',
			'token'     => '',
			'cache_min' => 60,
			'no_unknown' => 1,
				'beacon'     => '',
		) );
	}

	public static function register_settings() {
		register_setting( 'scfs', self::OPT, array(
			'type'              => 'array',
			'sanitize_callback' => array( __CLASS__, 'sanitize' ),
			'default'           => array(),
		) );
	}

	public static function sanitize( $in ) {
		$old = self::settings();
		$out = array(
			'account'   => preg_replace( '/[^a-f0-9]/', '', strtolower( (string) ( $in['account'] ?? '' ) ) ),
			'site_tag'  => preg_replace( '/[^a-f0-9]/', '', strtolower( (string) ( $in['site_tag'] ?? '' ) ) ),
			'cache_min' => max( 5, min( 1440, (int) ( $in['cache_min'] ?? 60 ) ) ),
			'token'     => $old['token'],
			'no_unknown' => empty( $in['no_unknown'] ) ? 0 : 1,
			'beacon'     => preg_replace( '/[^a-f0-9]/', '', strtolower( (string) ( $in['beacon'] ?? '' ) ) ),
		);
		$token = trim( (string) ( $in['token'] ?? '' ) );
		if ( ! empty( $in['token_clear'] ) ) {
			$out['token'] = '';
		} elseif ( '' !== $token ) {
			$out['token'] = preg_replace( '/[^A-Za-z0-9_\-]/', '', $token );
		}
		self::flush_cache();
		return $out;
	}

	/**
	 * Script di Cloudflare Web Analytics inserito dal sito, solo per chi non ha
	 * fatto l'accesso: le visite dell'amministratore non vengono contate.
	 */
	public static function beacon() {
		$s = self::settings();
		if ( '' === $s['beacon'] || is_user_logged_in() ) {
			return;
		}
		printf(
			"<script defer src='https://static.cloudflareinsights.com/beacon.min.js' data-cf-beacon='%s'></script>\n",
			esc_attr( wp_json_encode( array( 'token' => $s['beacon'] ) ) )
		);
	}

	public static function flush_cache() {
		foreach ( array_keys( self::PERIODS ) as $d ) {
			delete_transient( 'scfs_data_' . $d );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Menu                                                                */
	/* ------------------------------------------------------------------ */

	public static function menu() {
		add_dashboard_page( 'Statistiche', 'Statistiche', 'manage_options', 'scfs-stats', array( __CLASS__, 'page_stats' ) );
		Staipa_Menu::pagina( 'Statistiche Cloudflare', 'Statistiche Cloudflare', 'manage_options', 'scfs-settings', array( __CLASS__, 'page_settings' ), 50 );
	}

	public static function page_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s = self::settings();
		?>
		<div class="wrap">
			<h1>Statistiche Cloudflare</h1>
			<p>Il plugin legge i dati di <strong>Cloudflare Web Analytics</strong> tramite l'API di Cloudflare. Il sito pubblico non viene toccato: la lettura avviene solo quando apri le statistiche in bacheca, e il risultato resta in cache.</p>
			<form method="post" action="options.php">
				<?php settings_fields( 'scfs' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="scfs-account">ID account Cloudflare</label></th>
						<td><input id="scfs-account" class="regular-text code" name="<?php echo esc_attr( self::OPT ); ?>[account]" value="<?php echo esc_attr( $s['account'] ); ?>">
						<p class="description">Si trova nell'indirizzo del pannello Cloudflare: dash.cloudflare.com/<strong>ID-account</strong>/…</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="scfs-site">Site tag di Web Analytics</label></th>
						<td><input id="scfs-site" class="regular-text code" name="<?php echo esc_attr( self::OPT ); ?>[site_tag]" value="<?php echo esc_attr( $s['site_tag'] ); ?>">
						<p class="description">In Cloudflare: Web Analytics → Gestisci sito. È il codice del sito, non il token dello snippet.</p></td>
					</tr>
				<tr>
					<th scope="row"><label for="scfs-beacon">Token dello snippet</label></th>
					<td><input id="scfs-beacon" type="text" class="regular-text code" name="<?php echo esc_attr( self::OPT ); ?>[beacon]" value="<?php echo esc_attr( $s['beacon'] ); ?>">
					<p class="description">In Cloudflare: Web Analytics → Gestisci sito → snippet JS, il valore di <code>token</code>. Se è compilato, il plugin inserisce lo script di Cloudflare solo per chi non ha fatto l'accesso, così le tue visite non vengono contate. In quel caso va disattivata in Cloudflare l'installazione automatica dello script.</p></td>
				</tr>
					<tr>
						<th scope="row"><label for="scfs-token">Token API</label></th>
						<td><input id="scfs-token" type="password" autocomplete="off" class="regular-text code" name="<?php echo esc_attr( self::OPT ); ?>[token]" value="" placeholder="<?php echo $s['token'] ? esc_attr__( 'Token salvato: lascia vuoto per mantenerlo' ) : ''; ?>">
						<p class="description">Token con il solo permesso <em>Account → Account Analytics → Read</em>. Non viene mai mostrato di nuovo.</p>
						<?php if ( $s['token'] ) : ?>
							<label><input type="checkbox" name="<?php echo esc_attr( self::OPT ); ?>[token_clear]" value="1"> Elimina il token salvato</label>
						<?php endif; ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="scfs-cache">Durata cache (minuti)</label></th>
						<td><input id="scfs-cache" type="number" min="5" max="1440" name="<?php echo esc_attr( self::OPT ); ?>[cache_min]" value="<?php echo esc_attr( $s['cache_min'] ); ?>"></td>
					</tr>
					<tr>
						<th scope="row">Browser sconosciuti</th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( self::OPT ); ?>[no_unknown]" value="1" <?php checked( $s['no_unknown'] ); ?>> Escludi le visite con browser non riconosciuto</label>
						<p class="description">Sono quasi sempre programmi automatici che Cloudflare non classifica come bot. Togli la spunta per contarle comunque.</p></td>
					</tr>
				</table>
				<?php submit_button( 'Salva' ); ?>
			</form>
			<?php if ( $s['token'] && $s['account'] && $s['site_tag'] ) : ?>
				<p><a class="button" href="<?php echo esc_url( admin_url( 'index.php?page=scfs-stats' ) ); ?>">Vai alle statistiche</a></p>
			<?php endif; ?>
			<?php self::guida(); ?>
		</div>
		<?php
	}

	private static function guida() {
		?>
		<h2 id="guida">Guida</h2>
		<ol style="max-width:820px">
			<li><strong>ID account</strong>: apri il pannello di Cloudflare; è il codice che compare nell'indirizzo, subito dopo <code>dash.cloudflare.com/</code>.</li>
			<li><strong>Site tag</strong>: in Cloudflare vai su <em>Web Analytics</em>, scegli il sito e apri <em>Gestisci sito</em>.</li>
			<li><strong>Token API</strong>: in Cloudflare, <em>Il mio profilo → Token API → Crea token → Token personalizzato</em>, con il solo permesso <em>Account → Account Analytics → Read</em>. Il token viene salvato e non viene più mostrato.</li>
			<li><strong>Token dello snippet</strong> (facoltativo): se lo compili, lo script di Cloudflare lo inserisce il plugin, solo per chi non ha fatto l'accesso, così le tue visite non vengono contate. In quel caso spegni in Cloudflare l'installazione automatica dello script, altrimenti verrebbe caricato due volte.</li>
		</ol>
		<ul style="list-style:disc;padding-left:20px;max-width:820px">
			<li>Le statistiche sono in <em>Bacheca → Statistiche</em>, con un riquadro riassuntivo nella bacheca.</li>
			<li>Cloudflare conserva i dati esatti per pochi giorni: ogni giorno il plugin salva un riassunto sul sito, che alimenta lo storico mensile.</li>
			<li>Anche la velocità ha il suo storico: ogni giorno il plugin salva, separatamente per telefono e computer, il valore entro cui sta il 75% delle visite per il contenuto principale visibile (LCP). Il grafico è in fondo alle statistiche. Lo storico parte dal momento in cui installi la versione 1.2, con i giorni che Cloudflare ha ancora (fino a 30, esatti solo gli ultimi 7).</li>
			<li><strong>Emergenza:</strong> se qualcosa non va e non riesci a entrare nel pannello, aggiungi in <code>wp-config.php</code> la riga <code>define( 'STAIPA_SPEGNI', 'statistiche-cloudflare' );</code>. Puoi elencare più plugin Staipa separati da virgola, oppure scrivere <code>tutti</code>.</li>
			<li>Cancellando il plugin dal pannello si cancellano anche impostazioni e storico.</li>
		</ul>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* API Cloudflare                                                      */
	/* ------------------------------------------------------------------ */

	private static function graphql( $query, $vars ) {
		$s = self::settings();
		if ( ! $s['token'] || ! $s['account'] || ! $s['site_tag'] ) {
			return new WP_Error( 'scfs_config', 'Configura ID account, site tag e token in Staipa → Statistiche Cloudflare.' );
		}
		$res = wp_remote_post( self::ENDPOINT, array(
			'timeout' => 20,
			'headers' => array(
				'Authorization' => 'Bearer ' . $s['token'],
				'Content-Type'  => 'application/json',
			),
			'body'    => wp_json_encode( array( 'query' => $query, 'variables' => $vars ) ),
		) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = wp_remote_retrieve_response_code( $res );
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code || ! is_array( $body ) ) {
			return new WP_Error( 'scfs_http', 'Risposta non valida da Cloudflare (HTTP ' . (int) $code . ').' );
		}
		if ( ! empty( $body['errors'] ) ) {
			$msg = implode( ' | ', array_map( function ( $e ) {
				return is_array( $e ) && isset( $e['message'] ) ? $e['message'] : '';
			}, $body['errors'] ) );
			return new WP_Error( 'scfs_api', 'Errore dall\'API di Cloudflare: ' . $msg );
		}
		$acc = $body['data']['viewer']['accounts'][0] ?? null;
		return is_array( $acc ) ? $acc : new WP_Error( 'scfs_empty', 'Nessun dato restituito: controlla ID account e permessi del token.' );
	}

	private static function filter( $from, $to ) {
		$s   = self::settings();
		$and = array(
			array(
				'datetime_geq' => gmdate( 'Y-m-d\TH:i:s\Z', $from ),
				'datetime_leq' => gmdate( 'Y-m-d\TH:i:s\Z', $to ),
			),
			array( 'siteTag' => $s['site_tag'] ),
			// Come il pannello di Cloudflare: esclude il traffico riconosciuto come bot.
			array( 'bot' => 0 ),
		);
		if ( ! empty( $s['no_unknown'] ) ) {
			$and[] = array( 'userAgentBrowser_neq' => 'Unknown' );
		}
		// Esclude l'area amministrativa (lo script di Cloudflare viene iniettato
		// anche lì) e i file aperti direttamente, che non sono pagine.
		foreach ( array( '%/wp-admin/%', '%/wp-login.php%', '%.jpg', '%.jpeg', '%.png', '%.gif', '%.webp', '%.svg', '%.pdf', '%.xml' ) as $pattern ) {
			$and[] = array( 'requestPath_notlike' => $pattern );
		}
		return array( 'AND' => $and );
	}

	/**
	 * Cloudflare campiona i dati quando l'intervallo richiesto è lungo: con
	 * poco traffico la stima diventa inaffidabile. Per questo i periodi oltre
	 * i 7 giorni vengono chiesti a blocchi di 7 giorni, una chiamata per
	 * blocco. Cloudflare però conserva esatti solo gli ultimi 7 giorni: per
	 * questo lo storico locale salva ogni giorno i valori esatti e li usa al
	 * posto delle stime per i giorni più vecchi.
	 */
	public static function fetch( $days, $force = false ) {
		$days = isset( self::PERIODS[ $days ] ) ? (int) $days : 7;
		$key  = 'scfs_data_' . $days;
		if ( ! $force ) {
			$cached = get_transient( $key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		$dim    = $days <= 1 ? 'datetimeHour' : 'date';
		$end    = time();
		$start  = $end - $days * DAY_IN_SECONDS;
		$chunks = array();
		// Blocchi costruiti a ritroso: l'ultimo copre esattamente gli ultimi
		// 7 giorni, che Cloudflare conserva senza campionamento.
		for ( $to = $end; $to > $start; $to -= 7 * DAY_IN_SECONDS ) {
			array_unshift( $chunks, array( max( $start, $to - 7 * DAY_IN_SECONDS + 1 ), $to ) );
		}
		// Una chiamata per blocco: se i blocchi viaggiano nella stessa query,
		// Cloudflare campiona l'intera richiesta.
		$acc = array();
		foreach ( $chunks as $i => $c ) {
			$q = 'query($a:String!,$f:AccountRumPageloadEventsAdaptiveGroupsFilter_InputObject){viewer{accounts(filter:{accountTag:$a}){'
				. 't:rumPageloadEventsAdaptiveGroups(limit:1,filter:$f){count sum{visits}}'
				. 's:rumPageloadEventsAdaptiveGroups(limit:200,filter:$f,orderBy:[' . $dim . '_ASC]){count sum{visits} dimensions{' . $dim . '}}'
				. 'p:rumPageloadEventsAdaptiveGroups(limit:50,filter:$f,orderBy:[count_DESC]){count sum{visits} dimensions{requestPath}}'
				. 'c:rumPageloadEventsAdaptiveGroups(limit:30,filter:$f,orderBy:[count_DESC]){count sum{visits} dimensions{countryName}}'
				. 'd:rumPageloadEventsAdaptiveGroups(limit:5,filter:$f,orderBy:[count_DESC]){count sum{visits} dimensions{deviceType}}'
				. 'r:rumPageloadEventsAdaptiveGroups(limit:30,filter:$f,orderBy:[count_DESC]){count sum{visits} dimensions{refererHost}}'
				. 'b:rumPageloadEventsAdaptiveGroups(limit:20,filter:$f,orderBy:[count_DESC]){count sum{visits} dimensions{userAgentBrowser}}'
				. 'o:rumPageloadEventsAdaptiveGroups(limit:15,filter:$f,orderBy:[count_DESC]){count sum{visits} dimensions{userAgentOS}}'
				. '}}}';
			$res = self::graphql( $q, array( 'a' => self::settings()['account'], 'f' => self::filter( $c[0], $c[1] ) ) );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			foreach ( array( 't', 's', 'p', 'c', 'd', 'r', 'b', 'o' ) as $k ) {
				$acc[ $k . $i ] = $res[ $k ] ?? array();
			}
		}
		$merge = function ( $prefix, $field, $sort, $limit ) use ( $acc, $chunks ) {
			$out = array();
			foreach ( array_keys( $chunks ) as $i ) {
				foreach ( (array) ( $acc[ $prefix . $i ] ?? array() ) as $r ) {
					$k = (string) ( $r['dimensions'][ $field ] ?? '' );
					if ( ! isset( $out[ $k ] ) ) {
						$out[ $k ] = array( 'key' => $k, 'views' => 0, 'visits' => 0 );
					}
					$out[ $k ]['views']  += (int) ( $r['count'] ?? 0 );
					$out[ $k ]['visits'] += (int) ( $r['sum']['visits'] ?? 0 );
				}
			}
			$out = array_values( $out );
			if ( 'key' === $sort ) {
				usort( $out, function ( $x, $y ) {
					return strcmp( $x['key'], $y['key'] );
				} );
			} else {
				usort( $out, function ( $x, $y ) {
					return $y['views'] <=> $x['views'];
				} );
			}
			return $limit ? array_slice( $out, 0, $limit ) : $out;
		};
		$views  = 0;
		$visits = 0;
		foreach ( array_keys( $chunks ) as $i ) {
			$views  += (int) ( $acc[ 't' . $i ][0]['count'] ?? 0 );
			$visits += (int) ( $acc[ 't' . $i ][0]['sum']['visits'] ?? 0 );
		}
		$data = array(
			'days'      => $days,
			'fetched'   => time(),
			'views'     => $views,
			'visits'    => $visits,
			'series'    => $merge( 's', $dim, 'key', 0 ),
			'pages'     => $merge( 'p', 'requestPath', 'views', 15 ),
			'countries' => $merge( 'c', 'countryName', 'views', 10 ),
			'devices'   => $merge( 'd', 'deviceType', 'views', 5 ),
			'referers'  => $merge( 'r', 'refererHost', 'views', 10 ),
			'browsers'  => $merge( 'b', 'userAgentBrowser', 'views', 8 ),
			'systems'   => $merge( 'o', 'userAgentOS', 'views', 8 ),
			// Velocità: solo sull'ultimo blocco (al massimo 7 giorni, dati esatti),
			// perché i percentili non si possono sommare tra blocchi.
			'speed'     => self::fetch_speed( end( $chunks ) ),
		);
		if ( 'date' === $dim ) {
			// Nello storico vanno solo i giorni esatti (ultimi 7, primo escluso
			// perché parziale). Per i giorni più vecchi, se lo storico ha il
			// valore esatto salvato in passato, si usa quello al posto della
			// stima campionata di Cloudflare.
			$exact_from = gmdate( 'Y-m-d', $end - 6 * DAY_IN_SECONDS );
			self::merge_history( array_filter( $data['series'], function ( $r ) use ( $exact_from ) {
				return $r['key'] >= $exact_from;
			} ) );
			$h = get_option( self::HISTORY, array() );
			if ( is_array( $h ) && $days > 7 ) {
				$first = gmdate( 'Y-m-d', $start );
				$byday = array();
				foreach ( $data['series'] as $r ) {
					$byday[ $r['key'] ] = $r;
				}
				foreach ( $h as $day => $v ) {
					if ( $day > $first && $day < $exact_from ) {
						$byday[ $day ] = array( 'key' => $day, 'views' => (int) $v[0], 'visits' => (int) $v[1] );
					}
				}
				ksort( $byday );
				$data['series'] = array_values( $byday );
				$data['views']  = array_sum( array_column( $data['series'], 'views' ) );
				$data['visits'] = array_sum( array_column( $data['series'], 'visits' ) );
			}
		}
		set_transient( $key, $data, self::settings()['cache_min'] * MINUTE_IN_SECONDS );
		return $data;
	}

	/**
	 * Velocità misurata sui visitatori reali (Core Web Vitals e tempo di
	 * caricamento). Se la chiamata fallisce il resto delle statistiche resta
	 * comunque visibile.
	 */
	private static function fetch_speed( $chunk ) {
		$q   = 'query($a:String!,$f:AccountRumWebVitalsEventsAdaptiveGroupsFilter_InputObject,$g:AccountRumPerformanceEventsAdaptiveGroupsFilter_InputObject){viewer{accounts(filter:{accountTag:$a}){'
			. 'w:rumWebVitalsEventsAdaptiveGroups(limit:1,filter:$f){count sum{lcpTotal lcpGood lcpPoor inpTotal inpGood inpPoor clsTotal clsGood clsPoor} quantiles{largestContentfulPaintP75 interactionToNextPaintP75 cumulativeLayoutShiftP75 timeToFirstByteP75 firstContentfulPaintP75}}'
			. 'p:rumWebVitalsEventsAdaptiveGroups(limit:30,filter:$f,orderBy:[count_DESC]){count quantiles{largestContentfulPaintP75 timeToFirstByteP75} dimensions{requestPath}}'
			. 't:rumPerformanceEventsAdaptiveGroups(limit:1,filter:$g){count quantiles{pageLoadTimeP50 pageLoadTimeP75}}'
			. '}}}';
		$f   = self::filter( $chunk[0], $chunk[1] );
		$res = self::graphql( $q, array( 'a' => self::settings()['account'], 'f' => $f, 'g' => $f ) );
		if ( is_wp_error( $res ) ) {
			return array( 'error' => $res->get_error_message() );
		}
		$w     = $res['w'][0] ?? array();
		$t     = $res['t'][0] ?? array();
		$pages = array();
		foreach ( (array) ( $res['p'] ?? array() ) as $r ) {
			if ( (int) $r['count'] < 3 ) {
				continue; // Con meno di 3 misure il dato non dice niente.
			}
			$pages[] = array(
				'key'   => (string) ( $r['dimensions']['requestPath'] ?? '' ),
				'count' => (int) $r['count'],
				'lcp'   => (int) ( $r['quantiles']['largestContentfulPaintP75'] ?? -1 ),
				'ttfb'  => (int) ( $r['quantiles']['timeToFirstByteP75'] ?? -1 ),
			);
		}
		usort( $pages, function ( $x, $y ) {
			return $y['lcp'] <=> $x['lcp'];
		} );
		return array(
			'from'    => $chunk[0],
			'samples' => (int) ( $w['count'] ?? 0 ),
			'q'       => (array) ( $w['quantiles'] ?? array() ),
			'sum'     => (array) ( $w['sum'] ?? array() ),
			'load50'  => (int) ( $t['quantiles']['pageLoadTimeP50'] ?? -1 ),
			'pages'   => array_slice( $pages, 0, 10 ),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Storico: Cloudflare conserva i dati per un periodo limitato,        */
	/* quindi il plugin salva un riassunto giornaliero in locale.          */
	/* ------------------------------------------------------------------ */

	private static function merge_history( $series ) {
		$h     = get_option( self::HISTORY, array() );
		$h     = is_array( $h ) ? $h : array();
		$today = gmdate( 'Y-m-d' );
		foreach ( $series as $row ) {
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $row['key'] ) && $row['key'] < $today ) {
				$h[ $row['key'] ] = array( $row['views'], $row['visits'] );
			}
		}
		ksort( $h );
		update_option( self::HISTORY, $h, false );
	}

	public static function update_history() {
		self::update_speed_history( true );
		$d = self::fetch( 30, true );
		if ( is_wp_error( $d ) ) {
			return;
		}
	}

	/**
	 * Storico della velocità: per ogni giorno e per telefono/computer salva il
	 * 75° percentile del contenuto principale visibile (LCP) e il numero di
	 * misure. È un'opzione separata dallo storico delle visite, che non cambia.
	 * Ogni volta riprende gli ultimi 7 giorni completi (dati esatti) e, se lo
	 * storico è vuoto, prova a recuperare fino a 30 giorni (più vecchi di una
	 * settimana sono stime campionate di Cloudflare, segnate come tali).
	 * Restituisce un messaggio d'errore o stringa vuota.
	 */
	public static function update_speed_history( $force = false ) {
		if ( ! $force && get_transient( 'scfs_speed_check' ) ) {
			return (string) get_transient( 'scfs_speed_error' );
		}
		set_transient( 'scfs_speed_check', 1, 6 * HOUR_IN_SECONDS );
		$h     = get_option( self::SPEED, array() );
		$h     = is_array( $h ) ? $h : array();
		$today = strtotime( gmdate( 'Y-m-d' ) . ' 00:00:00 UTC' );
		$exact = gmdate( 'Y-m-d', $today - 7 * DAY_IN_SECONDS );
		$start = $today - ( $h ? 7 : 30 ) * DAY_IN_SECONDS;
		if ( $h ) {
			// Se il sito non ha aperto le statistiche per un po', recupera i giorni mancanti.
			$last  = strtotime( array_key_last( $h ) . ' 00:00:00 UTC' );
			$start = max( $today - 30 * DAY_IN_SECONDS, min( $start, $last + DAY_IN_SECONDS ) );
		}
		$errore = '';
		for ( $from = $start; $from < $today; $from += 7 * DAY_IN_SECONDS ) {
			$to  = min( $today - 1, $from + 7 * DAY_IN_SECONDS - 1 );
			$q   = 'query($a:String!,$f:AccountRumWebVitalsEventsAdaptiveGroupsFilter_InputObject){viewer{accounts(filter:{accountTag:$a}){'
				. 'w:rumWebVitalsEventsAdaptiveGroups(limit:200,filter:$f,orderBy:[date_ASC]){count quantiles{largestContentfulPaintP75} dimensions{date deviceType}}'
				. '}}}';
			$res = self::graphql( $q, array( 'a' => self::settings()['account'], 'f' => self::filter( $from, $to ) ) );
			if ( is_wp_error( $res ) ) {
				// I giorni troppo vecchi possono non essere più disponibili: si va avanti.
				$errore = $res->get_error_message();
				continue;
			}
			foreach ( (array) ( $res['w'] ?? array() ) as $r ) {
				$day = (string) ( $r['dimensions']['date'] ?? '' );
				$dev = strtolower( (string) ( $r['dimensions']['deviceType'] ?? '' ) );
				$lcp = (int) ( $r['quantiles']['largestContentfulPaintP75'] ?? -1 );
				if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) || ! isset( self::DEVICES[ $dev ] ) || $lcp < 0 ) {
					continue;
				}
				$e = $day >= $exact ? 1 : 0;
				// Un valore esatto non viene mai sostituito da una stima.
				if ( ! $e && ! empty( $h[ $day ][ $dev ][2] ) ) {
					continue;
				}
				$h[ $day ][ $dev ] = array( $lcp, (int) $r['count'], $e );
			}
		}
		ksort( $h );
		$h = array_slice( $h, -400, null, true );
		update_option( self::SPEED, $h, false );
		set_transient( 'scfs_speed_error', $errore, 6 * HOUR_IN_SECONDS );
		return $errore;
	}

	/** Grafico giornaliero del 75° percentile di LCP, una linea per telefono e una per computer. */
	private static function speed_chart( $h, $giorni = 90 ) {
		$h     = is_array( $h ) ? $h : array();
		$last  = strtotime( gmdate( 'Y-m-d' ) . ' 00:00:00 UTC' ) - DAY_IN_SECONDS;
		$first = $last - ( $giorni - 1 ) * DAY_IN_SECONDS;
		$days  = array();
		foreach ( array_keys( $h ) as $d ) {
			$ts = strtotime( $d . ' 00:00:00 UTC' );
			if ( $ts >= $first && $ts <= $last ) {
				$first = min( $first, $ts );
			}
		}
		// L'asse parte dal primo giorno con dati, non 90 giorni fa.
		$dati = array_filter( array_keys( $h ), function ( $d ) use ( $first, $last ) {
			$ts = strtotime( $d . ' 00:00:00 UTC' );
			return $ts >= $first && $ts <= $last;
		} );
		if ( ! $dati ) {
			return '<p><em>Lo storico della velocità si sta formando: i primi giorni compariranno qui dopo il prossimo aggiornamento.</em></p>';
		}
		$from = strtotime( min( $dati ) . ' 00:00:00 UTC' );
		for ( $t = $from; $t <= $last; $t += DAY_IN_SECONDS ) {
			$days[] = gmdate( 'Y-m-d', $t );
		}
		$n   = count( $days );
		$max = 5000000;
		foreach ( $days as $d ) {
			foreach ( array_keys( self::DEVICES ) as $dev ) {
				if ( isset( $h[ $d ][ $dev ] ) && $h[ $d ][ $dev ][1] >= 3 ) {
					$max = max( $max, (int) $h[ $d ][ $dev ][0] );
				}
			}
		}
		$max  = (int) ceil( $max / 1000000 ) * 1000000;
		$w    = 900;
		$ht   = 240;
		$pad  = array( 'l' => 46, 'r' => 12, 't' => 12, 'b' => 34 );
		$iw   = $w - $pad['l'] - $pad['r'];
		$ih   = $ht - $pad['t'] - $pad['b'];
		$xf   = function ( $i ) use ( $pad, $iw, $n ) {
			return round( $n > 1 ? $pad['l'] + $i * $iw / ( $n - 1 ) : $pad['l'] + $iw / 2, 1 );
		};
		$yf   = function ( $v ) use ( $pad, $ih, $max ) {
			return round( $pad['t'] + $ih - min( $v, $max ) / $max * $ih, 1 );
		};
		$lab  = function ( $d ) {
			return wp_date( 'j M', strtotime( $d . ' 12:00:00 UTC' ) );
		};
		$svg  = '<svg class="scfs-chart" viewBox="0 0 ' . $w . ' ' . $ht . '" role="img" aria-label="Andamento del contenuto principale visibile (75° percentile) su telefono e computer">';
		// Fasce di Google: buono fino a 2,5 s, da migliorare fino a 4 s, poi scarso.
		$fasce = array( array( 0, 2500000, 'b-good' ), array( 2500000, 4000000, 'b-mid' ), array( 4000000, $max, 'b-poor' ) );
		foreach ( $fasce as $f ) {
			if ( $f[0] >= $max ) {
				continue;
			}
			$y1   = $yf( min( $f[1], $max ) );
			$svg .= '<rect x="' . $pad['l'] . '" y="' . $y1 . '" width="' . $iw . '" height="' . round( $yf( $f[0] ) - $y1, 1 ) . '" class="' . $f[2] . '"/>';
		}
		for ( $s = 0; $s <= $max; $s += 1000000 ) {
			$y    = $yf( $s );
			$svg .= '<line x1="' . $pad['l'] . '" x2="' . ( $w - $pad['r'] ) . '" y1="' . $y . '" y2="' . $y . '" class="grid"/>';
			$svg .= '<text x="' . ( $pad['l'] - 6 ) . '" y="' . ( $y + 4 ) . '" class="ylab">' . (int) ( $s / 1000000 ) . ' s</text>';
		}
		$every = max( 1, (int) ceil( $n / 10 ) );
		foreach ( $days as $i => $d ) {
			if ( 0 === $i % $every || $i === $n - 1 ) {
				// L'ultima etichetta è allineata a destra, per non uscire dal grafico.
				$svg .= '<text x="' . $xf( $i ) . '" y="' . ( $ht - 10 ) . '" class="xlab"' . ( $i === $n - 1 && $n > 1 ? ' style="text-anchor:end"' : '' ) . '>' . esc_html( $lab( $d ) ) . '</text>';
			}
		}
		foreach ( array_keys( self::DEVICES ) as $dev ) {
			$path = '';
			$dots = '';
			$prev = false;
			foreach ( $days as $i => $d ) {
				$v = $h[ $d ][ $dev ] ?? null;
				if ( ! $v || $v[1] < 3 ) {
					$prev = false; // Giorno senza misure sufficienti: la linea si interrompe.
					continue;
				}
				$x     = $xf( $i );
				$y     = $yf( $v[0] );
				$path .= ( $prev ? 'L' : 'M' ) . $x . ' ' . $y . ' ';
				$prev  = true;
				$dots .= '<circle cx="' . $x . '" cy="' . $y . '" r="3.5" class="d-' . $dev . ( $v[2] ? '' : ' stima' ) . '"><title>' . esc_html( self::DEVICES[ $dev ] . ', ' . $lab( $d ) . ': ' . self::fmt_time( (int) $v[0] ) . ' (' . number_format_i18n( (int) $v[1] ) . ' misure' . ( $v[2] ? '' : ', stima' ) . ')' ) . '</title></circle>';
			}
			if ( '' !== $path ) {
				$svg .= '<path d="' . trim( $path ) . '" class="l-' . $dev . '"/>' . $dots;
			}
		}
		$svg .= '</svg>';
		$svg .= '<p class="scfs-legend"><span class="k-mobile"></span> Telefono <span class="k-desktop"></span> Computer'
			. ' <span class="k-band b-good"></span> buono <span class="k-band b-mid"></span> da migliorare <span class="k-band b-poor"></span> scarso</p>';
		return $svg;
	}

	private static function monthly_history() {
		$h   = get_option( self::HISTORY, array() );
		$out = array();
		foreach ( (array) $h as $date => $v ) {
			$m = substr( $date, 0, 7 );
			if ( ! isset( $out[ $m ] ) ) {
				$out[ $m ] = array( 'key' => $m, 'views' => 0, 'visits' => 0, 'days' => 0 );
			}
			$out[ $m ]['views']  += (int) $v[0];
			$out[ $m ]['visits'] += (int) $v[1];
			$out[ $m ]['days']++;
		}
		return array_values( $out );
	}

	/* ------------------------------------------------------------------ */
	/* Grafici in SVG, senza librerie esterne                              */
	/* ------------------------------------------------------------------ */

	private static function chart( $series, $label_fn, $height = 220 ) {
		$n = count( $series );
		if ( ! $n ) {
			return '<p><em>Nessun dato nel periodo.</em></p>';
		}
		$w   = 900;
		$pad = array( 'l' => 46, 'r' => 12, 't' => 12, 'b' => 34 );
		$max = 1;
		foreach ( $series as $p ) {
			$max = max( $max, $p['views'], $p['visits'] );
		}
		$max   = self::nice_max( $max );
		$iw    = $w - $pad['l'] - $pad['r'];
		$ih    = $height - $pad['t'] - $pad['b'];
		$step  = $n > 1 ? $iw / ( $n - 1 ) : 0;
		$pt    = function ( $i, $v ) use ( $pad, $iw, $ih, $step, $n, $max ) {
			$x = $n > 1 ? $pad['l'] + $i * $step : $pad['l'] + $iw / 2;
			$y = $pad['t'] + $ih - ( $v / $max ) * $ih;
			return round( $x, 1 ) . ',' . round( $y, 1 );
		};
		$views = array();
		$visit = array();
		foreach ( $series as $i => $p ) {
			$views[] = $pt( $i, $p['views'] );
			$visit[] = $pt( $i, $p['visits'] );
		}
		$svg  = '<svg class="scfs-chart" viewBox="0 0 ' . $w . ' ' . $height . '" role="img" aria-label="Andamento di pagine viste e visite">';
		for ( $g = 0; $g <= 4; $g++ ) {
			$y    = $pad['t'] + $ih - $ih * $g / 4;
			$svg .= '<line x1="' . $pad['l'] . '" x2="' . ( $w - $pad['r'] ) . '" y1="' . $y . '" y2="' . $y . '" class="grid"/>';
			$svg .= '<text x="' . ( $pad['l'] - 6 ) . '" y="' . ( $y + 4 ) . '" class="ylab">' . number_format_i18n( $max * $g / 4 ) . '</text>';
		}
		$every = max( 1, (int) ceil( $n / 10 ) );
		foreach ( $series as $i => $p ) {
			if ( 0 === $i % $every || $i === $n - 1 ) {
				list( $x ) = explode( ',', $pt( $i, 0 ) );
				$svg      .= '<text x="' . $x . '" y="' . ( $height - 10 ) . '" class="xlab"' . ( $i === $n - 1 && $n > 1 ? ' style="text-anchor:end"' : '' ) . '>' . esc_html( $label_fn( $p['key'] ) ) . '</text>';
			}
		}
		$svg .= '<polyline class="l-views" points="' . implode( ' ', $views ) . '"/>';
		$svg .= '<polyline class="l-visits" points="' . implode( ' ', $visit ) . '"/>';
		foreach ( $series as $i => $p ) {
			list( $x, $y ) = explode( ',', $pt( $i, $p['views'] ) );
			$svg          .= '<circle cx="' . $x . '" cy="' . $y . '" r="3" class="d-views"><title>' . esc_html( $label_fn( $p['key'] ) . ': ' . number_format_i18n( $p['views'] ) . ' pagine viste, ' . number_format_i18n( $p['visits'] ) . ' visite' ) . '</title></circle>';
		}
		$svg .= '</svg>';
		$svg .= '<p class="scfs-legend"><span class="k-views"></span> Pagine viste <span class="k-visits"></span> Visite</p>';
		return $svg;
	}

	private static function nice_max( $v ) {
		$p = pow( 10, floor( log10( max( 1, $v ) ) ) );
		foreach ( array( 1, 2, 2.5, 5, 10 ) as $m ) {
			if ( $v <= $m * $p ) {
				return $m * $p;
			}
		}
		return 10 * $p;
	}

	private static function bars( $rows, $label_fn = null, $title = '' ) {
		if ( ! $rows ) {
			return '<p><em>Nessun dato.</em></p>';
		}
		$max   = max( 1, max( array_column( $rows, 'views' ) ) );
		$total = max( 1, array_sum( array_column( $rows, 'views' ) ) );
		$html  = '<table class="scfs-bars widefat striped"><thead><tr><th>' . esc_html( $title ) . '</th><th class="num">Pagine viste</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$label = $label_fn ? $label_fn( $r['key'] ) : $r['key'];
			$pct   = round( 100 * $r['views'] / $max, 1 );
			$html .= '<tr><td><div class="scfs-bar" style="width:' . $pct . '%"></div><span>' . $label . '</span></td><td class="num">' . number_format_i18n( $r['views'] ) . ' <small>(' . round( 100 * $r['views'] / $total ) . '%)</small></td></tr>';
		}
		return $html . '</tbody></table>';
	}

	private static function styles() {
		return '<style>
		.scfs-chart{display:block;float:none;width:100%;height:auto;max-width:1100px;background:#fff;border:1px solid #dcdcde;border-radius:4px}
		.scfs-wrap p.description,.scfs-wrap .scfs-legend{display:block;float:none}
		.scfs-wrap h3{font-size:1.3em;font-weight:600;margin:1.6em 0 .5em}
		.scfs-chart .grid{stroke:#e5e5e5;stroke-width:1}
		.scfs-chart .ylab{font-size:11px;fill:#646970;text-anchor:end}
		.scfs-chart .xlab{font-size:11px;fill:#646970;text-anchor:middle}
		.scfs-chart .l-views{fill:none;stroke:#2271b1;stroke-width:2.5}
		.scfs-chart .l-visits{fill:none;stroke:#d63638;stroke-width:2;stroke-dasharray:5 4}
		.scfs-chart .d-views{fill:#2271b1}
		.scfs-legend{margin:.4em 0 1.2em;color:#50575e}
		.scfs-legend span{display:inline-block;width:18px;height:3px;vertical-align:middle;margin:0 4px 0 12px}
		.scfs-legend .k-views{background:#2271b1}.scfs-legend .k-visits{background:#d63638}
		.scfs-chart .b-good{fill:#00a32a;opacity:.18}.scfs-chart .b-mid{fill:#f0b400;opacity:.25}.scfs-chart .b-poor{fill:#d63638;opacity:.18}
		.scfs-chart .l-mobile{fill:none;stroke:#7b2fd0;stroke-width:3}.scfs-chart .l-desktop{fill:none;stroke:#0a7c8c;stroke-width:3;stroke-dasharray:7 4}
		.scfs-chart .d-mobile{fill:#7b2fd0}.scfs-chart .d-desktop{fill:#0a7c8c}.scfs-chart .stima{fill:#fff;stroke-width:2}.scfs-chart .d-mobile.stima{stroke:#7b2fd0}.scfs-chart .d-desktop.stima{stroke:#0a7c8c}
		.scfs-legend .k-mobile{background:#7b2fd0;height:5px!important;width:26px!important}.scfs-legend .k-desktop{background:repeating-linear-gradient(90deg,#0a7c8c 0 7px,transparent 7px 11px);height:5px!important;width:26px!important}
		.scfs-legend .k-band{height:12px;width:14px;border:1px solid #dcdcde}.scfs-legend .k-band.b-good{background:#d1eed9}.scfs-legend .k-band.b-mid{background:#fbecbf}.scfs-legend .k-band.b-poor{background:#f6d3d3}
		.scfs-kpi{display:flex;gap:12px;flex-wrap:wrap;margin:1em 0}
		.scfs-kpi div{background:#fff;border:1px solid #dcdcde;border-radius:4px;padding:12px 18px;min-width:150px}
		.scfs-kpi b{display:block;font-size:26px;line-height:1.2}
		.scfs-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(340px,1fr));gap:18px;max-width:1100px}
		.scfs-grid>*{min-width:0}
		.scfs-bars{table-layout:fixed;width:100%}
		.scfs-bars td{position:relative;overflow-wrap:anywhere;word-break:break-word}.scfs-bars td span{position:relative}
		.scfs-bars .scfs-bar{position:absolute;left:0;top:3px;bottom:3px;background:#dbe9f6;border-radius:2px}
		.scfs-bars .num{text-align:right;white-space:nowrap;width:8.5em}
		.scfs-periods{margin:.8em 0}
		.scfs-speed div{max-width:230px;border-top-width:4px}.scfs-speed small{display:block;color:#646970;margin-top:4px}
		.scfs-speed .good{border-top-color:#00a32a}.scfs-speed .mid{border-top-color:#dba617}.scfs-speed .poor{border-top-color:#d63638}
		td.scfs-good{color:#007017}td.scfs-mid{color:#996800}td.scfs-poor{color:#b32d2e;font-weight:600}
		th.num,td.num{text-align:right;white-space:nowrap}
		</style>';
	}

	private static function label_series( $days ) {
		return function ( $k ) use ( $days ) {
			$ts = strtotime( $k );
			if ( ! $ts ) {
				return $k;
			}
			return $days <= 1 ? wp_date( 'H:i', $ts ) : wp_date( 'j M', $ts );
		};
	}

	public static function country_label( $k ) {
		$k = strtoupper( trim( (string) $k ) );
		if ( '' === $k || 'XX' === $k ) {
			return 'Sconosciuto';
		}
		$map  = array(
			'IT' => 'Italia', 'CH' => 'Svizzera', 'SM' => 'San Marino', 'VA' => 'Vaticano', 'US' => 'Stati Uniti',
			'GB' => 'Regno Unito', 'DE' => 'Germania', 'FR' => 'Francia', 'ES' => 'Spagna', 'NL' => 'Paesi Bassi',
			'BE' => 'Belgio', 'AT' => 'Austria', 'IE' => 'Irlanda', 'PT' => 'Portogallo', 'PL' => 'Polonia',
			'RO' => 'Romania', 'SE' => 'Svezia', 'CN' => 'Cina', 'RU' => 'Russia', 'IN' => 'India', 'JP' => 'Giappone',
			'CA' => 'Canada', 'BR' => 'Brasile', 'AR' => 'Argentina', 'AU' => 'Australia', 'SG' => 'Singapore',
			'HK' => 'Hong Kong', 'CO' => 'Colombia', 'MX' => 'Messico', 'UA' => 'Ucraina', 'FI' => 'Finlandia',
		);
		$name = $map[ $k ] ?? '';
		if ( '' === $name && class_exists( 'Locale' ) ) {
			$name = (string) Locale::getDisplayRegion( 'und-' . $k, 'it' );
		}
		return esc_html( ( '' === $name || $name === $k ) ? $k : $name );
	}

	public static function browser_label( $k ) {
		$map = array(
			'ChromeDerivative' => 'Basati su Chrome (Brave, Opera…)', 'ChromeMobile' => 'Chrome (smartphone)',
			'MobileSafari' => 'Safari (iPhone/iPad)', 'SamsungInternet' => 'Samsung Internet', 'FirefoxMobile' => 'Firefox (smartphone)',
			'ChromeMobileWebView' => 'App con browser interno (Android)', 'MobileSafariUIWebView' => 'App con browser interno (iPhone)',
			'FacebookApp' => 'App Facebook', 'InstagramApp' => 'App Instagram', 'Unknown' => 'Sconosciuto', '' => 'Sconosciuto',
		);
		return esc_html( $map[ $k ] ?? $k );
	}

	public static function os_label( $k ) {
		$map = array( 'MacOSX' => 'macOS', 'Unknown' => 'Sconosciuto', '' => 'Sconosciuto' );
		return esc_html( $map[ $k ] ?? $k );
	}

	/** Microsecondi → testo in secondi o millisecondi. */
	private static function fmt_time( $us ) {
		if ( $us < 0 ) {
			return '–';
		}
		return $us >= 1000000 ? number_format_i18n( $us / 1000000, 1 ) . ' s' : number_format_i18n( round( $us / 1000 ) ) . ' ms';
	}

	/** Valuta un valore con le soglie di Google: good, mid, poor. */
	private static function grade( $v, $good, $poor ) {
		if ( $v < 0 ) {
			return '';
		}
		return $v <= $good ? 'good' : ( $v <= $poor ? 'mid' : 'poor' );
	}

	private static function speed_html( $sp ) {
		if ( ! is_array( $sp ) ) {
			return '';
		}
		$html = '<h2>Velocità per i visitatori reali</h2>';
		if ( isset( $sp['error'] ) ) {
			return $html . '<p><em>Dati di velocità non disponibili: ' . esc_html( $sp['error'] ) . '</em></p>';
		}
		if ( $sp['samples'] < 1 ) {
			return $html . '<p><em>Ancora nessuna misura nel periodo.</em></p>';
		}
		$q   = $sp['q'];
		$sum = $sp['sum'];
		$pct = function ( $good, $total ) {
			return $total > 0 ? round( 100 * $good / $total ) . '% delle visite nella fascia buona' : 'nessuna misura';
		};
		$lcp  = (int) ( $q['largestContentfulPaintP75'] ?? -1 );
		$inp  = (int) ( $q['interactionToNextPaintP75'] ?? -1 );
		$cls  = isset( $q['cumulativeLayoutShiftP75'] ) ? (float) $q['cumulativeLayoutShiftP75'] : -1;
		$ttfb = (int) ( $q['timeToFirstByteP75'] ?? -1 );
		$fcp  = (int) ( $q['firstContentfulPaintP75'] ?? -1 );
		$cards = array(
			array( 'Contenuto principale visibile (LCP)', self::fmt_time( $lcp ), self::grade( $lcp, 2500000, 4000000 ), $pct( (int) ( $sum['lcpGood'] ?? 0 ), (int) ( $sum['lcpTotal'] ?? 0 ) ) . '. Buono fino a 2,5 s.' ),
			array( 'Risposta del server (TTFB)', self::fmt_time( $ttfb ), self::grade( $ttfb, 800000, 1800000 ), 'Tempo prima che arrivi il primo byte. Buono fino a 0,8 s.' ),
			array( 'Primo contenuto visibile (FCP)', self::fmt_time( $fcp ), self::grade( $fcp, 1800000, 3000000 ), 'Buono fino a 1,8 s.' ),
			array( 'Reattività ai clic (INP)', self::fmt_time( $inp ), self::grade( $inp, 200000, 500000 ), $pct( (int) ( $sum['inpGood'] ?? 0 ), (int) ( $sum['inpTotal'] ?? 0 ) ) . '. Buono fino a 200 ms.' ),
			array( 'Stabilità della pagina (CLS)', $cls < 0 ? '–' : number_format_i18n( $cls, 3 ), self::grade( $cls, 0.1, 0.25 ), $pct( (int) ( $sum['clsGood'] ?? 0 ), (int) ( $sum['clsTotal'] ?? 0 ) ) . '. Buono fino a 0,1.' ),
			array( 'Caricamento completo (mediana)', self::fmt_time( $sp['load50'] ), '', 'Metà delle visite carica la pagina entro questo tempo.' ),
		);
		$html .= '<p class="description">Misure dai browser dei visitatori dal ' . esc_html( wp_date( 'j M', $sp['from'] ) ) . ' (' . number_format_i18n( $sp['samples'] ) . ' misure). Per ogni voce il valore indicato è quello entro cui sta il 75% delle visite, come fa Google.</p>';
		$html .= '<div class="scfs-kpi scfs-speed">';
		foreach ( $cards as $c ) {
			$html .= '<div class="' . esc_attr( $c[2] ) . '">' . esc_html( $c[0] ) . '<b>' . esc_html( $c[1] ) . '</b><small>' . esc_html( $c[3] ) . '</small></div>';
		}
		$html .= '</div>';
		if ( $sp['pages'] ) {
			$html .= '<h3>Pagine più lente (con almeno 3 misure)</h3><table class="widefat striped" style="max-width:1100px;overflow-wrap:anywhere"><thead><tr><th>Pagina</th><th class="num">Misure</th><th class="num">Contenuto principale</th><th class="num">Risposta server</th></tr></thead><tbody>';
			foreach ( $sp['pages'] as $p ) {
				$html .= '<tr><td>' . esc_html( '' === $p['key'] ? '/' : $p['key'] ) . '</td><td class="num">' . (int) $p['count'] . '</td><td class="num scfs-' . esc_attr( self::grade( $p['lcp'], 2500000, 4000000 ) ) . '">' . esc_html( self::fmt_time( $p['lcp'] ) ) . '</td><td class="num scfs-' . esc_attr( self::grade( $p['ttfb'], 800000, 1800000 ) ) . '">' . esc_html( self::fmt_time( $p['ttfb'] ) ) . '</td></tr>';
			}
			$html .= '</tbody></table>';
		}
		return $html;
	}

	public static function device_label( $k ) {
		$map = array( 'desktop' => 'Computer', 'mobile' => 'Smartphone', 'tablet' => 'Tablet' );
		return esc_html( $map[ strtolower( $k ) ] ?? ( '' === $k ? 'Sconosciuto' : $k ) );
	}

	/* ------------------------------------------------------------------ */
	/* Pagina statistiche                                                  */
	/* ------------------------------------------------------------------ */

	public static function page_stats() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$days  = isset( $_GET['days'] ) ? (int) $_GET['days'] : 7; // phpcs:ignore WordPress.Security.NonceVerification
		$force = isset( $_GET['refresh'] ) && check_admin_referer( 'scfs_refresh' );
		$data  = self::fetch( $days, $force );
		$base  = admin_url( 'index.php?page=scfs-stats' );
		$host  = wp_parse_url( home_url(), PHP_URL_HOST );

		// Classe propria: alcuni plugin cambiano lo stile di titoli e descrizioni nel pannello.
		echo '<div class="wrap scfs-wrap"><h1>Statistiche</h1>' . self::styles();
		echo '<p class="scfs-periods">';
		foreach ( self::PERIODS as $d => $label ) {
			$cls = ( $d === ( is_array( $data ) ? $data['days'] : $days ) ) ? 'button button-primary' : 'button';
			echo '<a class="' . esc_attr( $cls ) . '" href="' . esc_url( add_query_arg( 'days', $d, $base ) ) . '">' . esc_html( $label ) . '</a> ';
		}
		echo '<a class="button-link" style="margin-left:10px" href="' . esc_url( wp_nonce_url( add_query_arg( array( 'days' => $days, 'refresh' => 1 ), $base ), 'scfs_refresh' ) ) . '">Aggiorna ora</a></p>';

		if ( is_wp_error( $data ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $data->get_error_message() ) . '</p></div>';
			echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=scfs-settings' ) ) . '">Apri le impostazioni</a></p></div>';
			return;
		}

		$ppv = $data['visits'] ? round( $data['views'] / $data['visits'], 1 ) : 0;
		echo '<div class="scfs-kpi">';
		echo '<div>Visite<b>' . number_format_i18n( $data['visits'] ) . '</b></div>';
		echo '<div>Pagine viste<b>' . number_format_i18n( $data['views'] ) . '</b></div>';
		echo '<div>Pagine per visita<b>' . esc_html( number_format_i18n( $ppv, 1 ) ) . '</b></div>';
		echo '</div>';

		echo self::chart( $data['series'], self::label_series( $data['days'] ) ); // SVG generato qui, valori già sanificati.

		$page_label = function ( $k ) use ( $host ) {
			$url = 'https://' . $host . $k;
			return '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( '' === $k ? '/' : $k ) . '</a>';
		};
		$ref_label = function ( $k ) use ( $host ) {
			if ( '' === $k ) {
				return '<em>Accesso diretto</em>';
			}
			return esc_html( $k === $host ? $k . ' (interno)' : $k );
		};

		echo '<div class="scfs-grid">';
		echo '<div><h2>Pagine più viste</h2>' . self::bars( $data['pages'], $page_label, 'Pagina' ) . '</div>';
		echo '<div><h2>Da dove arrivano</h2>' . self::bars( $data['referers'], $ref_label, 'Provenienza' ) . '</div>';
		echo '<div><h2>Paesi</h2>' . self::bars( $data['countries'], array( __CLASS__, 'country_label' ), 'Paese' ) . '</div>';
		echo '<div><h2>Dispositivi</h2>' . self::bars( $data['devices'], array( __CLASS__, 'device_label' ), 'Dispositivo' ) . '</div>';
		echo '<div><h2>Browser</h2>' . self::bars( $data['browsers'] ?? array(), array( __CLASS__, 'browser_label' ), 'Browser' ) . '</div>';
		echo '<div><h2>Sistemi operativi</h2>' . self::bars( $data['systems'] ?? array(), array( __CLASS__, 'os_label' ), 'Sistema' ) . '</div>';
		echo '</div>';
		echo self::speed_html( $data['speed'] ?? null ); // HTML costruito con valori già sanificati.

		$errore = self::update_speed_history();
		echo '<h3>Andamento del contenuto principale visibile (LCP), giorno per giorno</h3>';
		echo '<p class="description">Ogni punto è il valore entro cui sta il 75% delle visite di quel giorno, separato tra telefono e computer: così si vede se una modifica ha aiutato su un tipo di dispositivo. I giorni con meno di 3 misure non sono mostrati. I cerchi vuoti sono stime di Cloudflare (giorni più vecchi di una settimana, dati campionati). Con poche visite al giorno i singoli punti oscillano: conta la tendenza su più giorni.</p>';
		echo self::speed_chart( get_option( self::SPEED, array() ) ); // SVG generato qui, valori già sanificati.
		if ( '' !== $errore ) {
			echo '<p class="description">Alcuni giorni non sono stati recuperati: ' . esc_html( $errore ) . '</p>';
		}

		$months = self::monthly_history();
		if ( count( $months ) > 1 ) {
			echo '<h2>Storico mensile</h2><p class="description">Riassunto salvato sul sito, utile quando i dati di Cloudflare non sono più disponibili.</p>';
			echo self::chart( $months, function ( $k ) {
				$ts = strtotime( $k . '-01' );
				return $ts ? wp_date( 'M Y', $ts ) : $k;
			} );
		}

		echo '<p class="description">Dati di Cloudflare Web Analytics, aggiornati ' . esc_html( human_time_diff( $data['fetched'] ) ) . ' fa. Le visite sono contate senza cookie e senza i bot riconosciuti da Cloudflare' . ( self::settings()['no_unknown'] ? ' né le visite con browser sconosciuto' : '' ) . ': chi blocca gli script di statistica non viene conteggiato.</p>';
		echo '</div>';
	}

	/* ------------------------------------------------------------------ */
	/* Riquadro in bacheca                                                 */
	/* ------------------------------------------------------------------ */

	public static function dashboard_widget() {
		if ( current_user_can( 'manage_options' ) ) {
			wp_add_dashboard_widget( 'scfs_widget', 'Statistiche da Cloudflare', array( __CLASS__, 'render_widget' ) );
		}
	}

	public static function render_widget() {
		$data = self::fetch( 7 );
		if ( is_wp_error( $data ) ) {
			echo '<p>' . esc_html( $data->get_error_message() ) . '</p>';
			return;
		}
		echo self::styles();
		echo '<div class="scfs-kpi"><div>Visite<b>' . number_format_i18n( $data['visits'] ) . '</b></div><div>Pagine viste<b>' . number_format_i18n( $data['views'] ) . '</b></div></div>';
		echo self::chart( $data['series'], self::label_series( 7 ), 160 );
		echo '<p><a href="' . esc_url( admin_url( 'index.php?page=scfs-stats' ) ) . '">Tutte le statistiche</a></p>';
	}
}

Staipa_Cloudflare::init();
