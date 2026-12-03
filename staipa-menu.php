<?php
/**
 * Menù "Staipa" condiviso dai plugin Staipa (stesso file in ogni plugin: vale la prima copia caricata).
 *
 * Tutte le pagine di impostazioni dei plugin Staipa stanno sotto la voce "Staipa" della barra laterale.
 * La voce si apre su Staipa Git Updater; se Git Updater non è attivo, sulla prima pagina registrata.
 * I vecchi indirizzi (Impostazioni → …, Strumenti → …) portano alla pagina nuova.
 *
 * Uso, dentro admin_menu: Staipa_Menu::pagina( $titolo, $voce, $capacita, $slug, $callback, $ordine );
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Staipa_Menu' ) ) {

	final class Staipa_Menu {

		const VERSIONE = '1.0';
		const GIT      = 'staipa-git-updater';

		/** @var string Slug della voce principale del menù. */
		private static $padre = '';

		/** @var array<string,int> Pagine registrate nel menù, con la loro posizione. */
		private static $pagine = array();

		/**
		 * Aggiunge una pagina al menù Staipa e restituisce l'hook della pagina (come add_submenu_page).
		 *
		 * @param string   $titolo   Titolo della pagina.
		 * @param string   $voce     Testo della voce nel menù.
		 * @param string   $capacita Capacità richiesta.
		 * @param string   $slug     Slug della pagina (resta quello di prima).
		 * @param callable $callback Funzione che mostra la pagina.
		 * @param int      $ordine   Posizione nel menù (Git Updater è 0).
		 */
		public static function pagina( $titolo, $voce, $capacita, $slug, $callback, $ordine = 50 ) {
			if ( '' === self::$padre ) {
				$git_attivo = class_exists( 'Staipa_Git_Updater' ) || defined( 'STAIPA_GIT_UPDATER_FILE' );
				if ( ! $git_attivo || self::GIT === $slug ) {
					self::$padre = $slug;
					add_menu_page( 'Staipa', 'Staipa', $capacita, $slug, $callback, 'dashicons-admin-plugins', 81 );
				} else {
					self::$padre = self::GIT; // Git Updater registra la voce principale con priorità più alta
				}
				// Dopo che tutti i plugin hanno registrato le loro pagine: ordine e vecchi indirizzi.
				add_action( 'admin_menu', array( __CLASS__, 'fine' ), PHP_INT_MAX );
			}
			self::$pagine[ $slug ] = (int) $ordine;
			$hook = add_submenu_page( self::$padre, $titolo, $voce, $capacita, $slug, $callback, $ordine );
			if ( $hook ) {
				// Fuori da Impostazioni WordPress non mostra da solo "Impostazioni salvate" e gli errori di salvataggio.
				add_action( 'load-' . $hook, array( __CLASS__, 'avvisi_salvataggio' ) );
			}
			return $hook;
		}

		public static function avvisi_salvataggio() {
			add_action( 'admin_notices', 'settings_errors' );
		}

		/** Indirizzo di una pagina del menù. */
		public static function url( $slug, $resto = '' ) {
			return admin_url( 'admin.php?page=' . $slug . ( '' !== $resto ? '&' . ltrim( $resto, '&' ) : '' ) );
		}

		public static function fine() {
			self::ordina();
			self::vecchi_indirizzi();
		}

		/** Mette le voci nell'ordine indicato, qualunque sia l'ordine in cui WordPress ha caricato i plugin. */
		private static function ordina() {
			global $submenu;
			if ( empty( $submenu[ self::$padre ] ) || ! is_array( $submenu[ self::$padre ] ) ) {
				return;
			}
			$voci = array_values( $submenu[ self::$padre ] );
			$pos  = self::$pagine;
			usort(
				$voci,
				function ( $a, $b ) use ( $pos ) {
					$pa = isset( $pos[ $a[2] ] ) ? $pos[ $a[2] ] : 999;
					$pb = isset( $pos[ $b[2] ] ) ? $pos[ $b[2] ] : 999;
					return $pa === $pb ? strcmp( (string) $a[0], (string) $b[0] ) : $pa - $pb;
				}
			);
			$submenu[ self::$padre ] = $voci; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}

		/** I vecchi indirizzi options-general.php?page=… e tools.php?page=… portano alla pagina nuova. */
		private static function vecchi_indirizzi() {
			global $pagenow;
			$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( '' === $page || ! isset( self::$pagine[ $page ] ) || ! in_array( $pagenow, array( 'options-general.php', 'tools.php' ), true ) ) {
				return;
			}
			$q = wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			unset( $q['page'] );
			wp_safe_redirect( add_query_arg( array_map( 'rawurlencode', (array) $q ), admin_url( 'admin.php?page=' . $page ) ) );
			exit;
		}
	}
}
