=== Staipa Statistiche Cloudflare ===
Contributors: staipa
Tags: cloudflare, web analytics, statistiche, core web vitals
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.2.3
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

In wp-config.php: `define( 'STAIPA_SPEGNI', 'statistiche-cloudflare' );`. La stessa costante vale per tutti i plugin Staipa (più nomi separati da virgola, oppure `tutti`).

== Installation ==

1. Se c'è il vecchio plugin (cartella staipa-statistiche-cloudflare), disattivalo e cancellalo (questo plugin lo sostituisce e ne usa le impostazioni).
2. Carica e attiva il plugin.
3. Compila ID account, site tag e token API in Staipa → Statistiche Cloudflare (la guida è nella stessa pagina).

== Changelog ==

= 1.2.3 =
* Impaginazione delle statistiche indipendente dagli stili di altri plugin: grafici, descrizioni e titoli non si spostano più (su staipa.it il grafico finiva a destra della descrizione).

= 1.2.2 =
* Grafico della velocità più leggibile: telefono viola, computer verde acqua tratteggiato, fasce di sfondo più marcate.

= 1.2.1 =
* L'ultima etichetta in basso dei grafici non viene più tagliata.

= 1.2 =
* Nuovo grafico "Andamento del contenuto principale visibile": giorno per giorno il valore entro cui sta il 75% delle visite, separato tra telefono e computer, con le fasce buono / da migliorare / scarso.
* Nuovo storico locale della velocità (opzione separata: lo storico delle visite non cambia). Parte con i giorni che Cloudflare ha ancora, fino a 30.

= 1.1 =
* Le impostazioni sono nel menù **Staipa** della barra laterale dell'amministrazione (Staipa → …), che si apre su Staipa Git Updater. I vecchi indirizzi in Impostazioni e Strumenti portano alla pagina nuova; dopo il salvataggio compare di nuovo "Impostazioni salvate".

= 1.0.1 =
* Torna il nome Staipa Statistiche Cloudflare, anche nel menu delle impostazioni.

= 1.0 =
* Prima versione: sostituisce Staipa Statistiche Cloudflare 1.10, con le stesse impostazioni e lo stesso storico. Aggiunti guida, collegamenti nella pagina dei plugin e interruttore di emergenza.
