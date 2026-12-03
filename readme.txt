=== Staipa Cloudflare ===
Contributors: staipa
Tags: cloudflare, web analytics, statistiche, core web vitals
Requires at least: 6.0
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Statistiche di Cloudflare Web Analytics nel pannello, senza carico sul sito pubblico.

== Description ==

* Statistiche in Bacheca → Statistiche: visite, pagine viste, andamento, pagine più viste, provenienza, paesi, dispositivi, browser, sistemi operativi.
* Velocità misurata sui visitatori reali (Core Web Vitals) e pagine più lente.
* Storico mensile salvato sul sito, perché Cloudflare conserva i dati esatti per pochi giorni.
* Riquadro in bacheca con gli ultimi 7 giorni.
* Script di Cloudflare inserito solo per chi non ha fatto l'accesso (facoltativo).

= Interruttore di emergenza =

In wp-config.php: `define( 'STAIPA_SPEGNI', 'cloudflare' );`. La stessa costante vale per tutti i plugin Staipa (più nomi separati da virgola, oppure `tutti`).

== Installation ==

1. Se c'è, disattiva Staipa Statistiche Cloudflare (questo plugin lo sostituisce e ne usa le impostazioni).
2. Carica e attiva il plugin.
3. Compila ID account, site tag e token API in Impostazioni → Cloudflare (la guida è nella stessa pagina).

== Changelog ==

= 1.0 =
* Prima versione: sostituisce Staipa Statistiche Cloudflare 1.10, con le stesse impostazioni e lo stesso storico. Aggiunti guida, collegamenti nella pagina dei plugin e interruttore di emergenza.
