# Staipa Statistiche Cloudflare

Plugin WordPress che porta nel pannello le statistiche di **Cloudflare Web Analytics** e, se vuoi, inserisce lo script di Cloudflare solo per chi non ha fatto l'accesso.

- **Nessun carico sul sito pubblico**: i dati si leggono dall'API di Cloudflare solo quando apri le statistiche nel pannello, e restano in cache.
- **Statistiche** in *Bacheca → Statistiche*: visite, pagine viste, andamento, pagine più viste, provenienza, paesi, dispositivi, browser, sistemi operativi.
- **Velocità reale**: Core Web Vitals (LCP, INP, CLS, TTFB, FCP) misurati sui visitatori, con le pagine più lente.
- **Storico**: Cloudflare conserva i dati esatti per pochi giorni; il plugin salva ogni giorno un riassunto sul sito e mostra lo storico mensile.
- **Andamento della velocità**: grafico giornaliero del contenuto principale visibile (LCP) al 75° percentile, separato tra telefono e computer, con le fasce di Google. Lo storico della velocità è salvato sul sito in un'opzione a parte.
- **Riquadro in bacheca** con gli ultimi 7 giorni.
- **Script di Cloudflare solo per i visitatori**: le tue visite da amministratore non vengono contate.

## Configurazione

In *Staipa → Statistiche Cloudflare*:

1. **ID account**: il codice nell'indirizzo del pannello Cloudflare, subito dopo `dash.cloudflare.com/`.
2. **Site tag**: in Cloudflare, *Web Analytics → sito → Gestisci sito*.
3. **Token API**: *Il mio profilo → Token API → Crea token → Token personalizzato*, con il solo permesso *Account → Account Analytics → Read*.
4. **Token dello snippet** (facoltativo): il valore `token` dello snippet JS di Web Analytics. Se lo compili, spegni in Cloudflare l'installazione automatica dello script.
5. **Durata cache** e **browser sconosciuti** (di solito programmi automatici, esclusi per default).

## Interruttore di emergenza

In `wp-config.php`:

```php
define( 'STAIPA_SPEGNI', 'statistiche-cloudflare' );
```

Spegne il plugin senza entrare nel pannello. La stessa costante vale per tutti i plugin Staipa: puoi elencarne più di uno separati da virgola, oppure scrivere `tutti`.

## Menù Staipa

Le impostazioni sono nella voce **Staipa** della barra laterale dell'amministrazione, condivisa da tutti i plugin Staipa e aperta su Staipa Git Updater. Il menù è nel file `staipa-menu.php`, uguale in ogni plugin: vale la prima copia caricata. I vecchi indirizzi (Impostazioni → …, Strumenti → …) portano alla pagina nuova.

## Aggiornamenti

Si aggiorna da GitHub con [Staipa Git Updater](https://github.com/staipa/staipa-git-updater) quando cambia il numero di `Version` nell'intestazione.

## Provenienza

È la continuazione del vecchio repository `staipa-statistiche-cloudflare` (versione 1.10, ora archiviato), con lo stesso nome visibile e le stesse impostazioni e lo stesso storico: passando dal vecchio al nuovo non si perde nulla. Prima di attivarlo va disattivato e cancellato il vecchio plugin, che ha la cartella `staipa-statistiche-cloudflare`.

## Disinstallazione

Cancellando il plugin dal pannello si cancellano impostazioni, storico e cache.

## Licenza

GPLv2 o successiva.
