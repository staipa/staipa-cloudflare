# Staipa Cloudflare

Plugin WordPress che porta nel pannello le statistiche di **Cloudflare Web Analytics** e, se vuoi, inserisce lo script di Cloudflare solo per chi non ha fatto l'accesso.

- **Nessun carico sul sito pubblico**: i dati si leggono dall'API di Cloudflare solo quando apri le statistiche nel pannello, e restano in cache.
- **Statistiche** in *Bacheca → Statistiche*: visite, pagine viste, andamento, pagine più viste, provenienza, paesi, dispositivi, browser, sistemi operativi.
- **Velocità reale**: Core Web Vitals (LCP, INP, CLS, TTFB, FCP) misurati sui visitatori, con le pagine più lente.
- **Storico**: Cloudflare conserva i dati esatti per pochi giorni; il plugin salva ogni giorno un riassunto sul sito e mostra lo storico mensile.
- **Riquadro in bacheca** con gli ultimi 7 giorni.
- **Script di Cloudflare solo per i visitatori**: le tue visite da amministratore non vengono contate.

## Configurazione

In *Impostazioni → Cloudflare*:

1. **ID account**: il codice nell'indirizzo del pannello Cloudflare, subito dopo `dash.cloudflare.com/`.
2. **Site tag**: in Cloudflare, *Web Analytics → sito → Gestisci sito*.
3. **Token API**: *Il mio profilo → Token API → Crea token → Token personalizzato*, con il solo permesso *Account → Account Analytics → Read*.
4. **Token dello snippet** (facoltativo): il valore `token` dello snippet JS di Web Analytics. Se lo compili, spegni in Cloudflare l'installazione automatica dello script.
5. **Durata cache** e **browser sconosciuti** (di solito programmi automatici, esclusi per default).

## Interruttore di emergenza

In `wp-config.php`:

```php
define( 'STAIPA_SPEGNI', 'cloudflare' );
```

Spegne il plugin senza entrare nel pannello. La stessa costante vale per tutti i plugin Staipa: puoi elencarne più di uno separati da virgola, oppure scrivere `tutti`.

## Aggiornamenti

Si aggiorna da GitHub con [Staipa Git Updater](https://github.com/staipa/staipa-git-updater) quando cambia il numero di `Version` nell'intestazione.

## Provenienza

Sostituisce *Staipa Statistiche Cloudflare* (1.10): usa le stesse impostazioni e lo stesso storico, quindi passando da uno all'altro non si perde nulla. Prima di attivarlo va disattivato il vecchio plugin.

## Disinstallazione

Cancellando il plugin dal pannello si cancellano impostazioni, storico e cache.

## Licenza

GPLv2 o successiva.
