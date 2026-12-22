# Componenti di terzi e fonti

Il codice di MilAir ITA è distribuito sotto GPL-3.0 (vedi `LICENSE`). Nel repository ci sono anche componenti di terzi, ciascuno con la sua licenza, compatibile con la GPL-3.0.

## Componenti inclusi

| Componente | Versione | Dove | Licenza |
|---|---|---|---|
| [Leaflet](https://leafletjs.com) | 1.9.4 | `leaflet/leaflet.js`, `leaflet/leaflet.css`, `leaflet/images/` | BSD-2-Clause, © Vladimir Agafonkin, CloudMade |
| [Leaflet.draw](https://github.com/Leaflet/Leaflet.draw) | 1.0.4 | `leaflet/leaflet.draw.js`, `leaflet/leaflet.draw.css` | MIT, © Jacob Toye, Jon West, Smartrak, Leaflet |
| [Leaflet.heat](https://github.com/Leaflet/Leaflet.heat) con [simpleheat](https://github.com/mourner/simpleheat) | — | `leaflet/leaflet-heat.js` | BSD-2-Clause, © Vladimir Agafonkin |
| [Chart.js](https://www.chartjs.org) | 4.4.4 | `vendor/chart.umd.js` | MIT, © Chart.js Contributors (testo in `vendor/LICENSE-chartjs.md`) |
| [JetBrains Mono](https://www.jetbrains.com/lp/mono/) | — | `fonts/` | SIL Open Font License 1.1 (testo in `fonts/LICENSE-JetBrainsMono.txt`) |
| Bandiere | — | `flags/*.svg` | Origine da verificare: il formato (riquadro 513×342) corrisponde a [country-flag-icons](https://gitlab.com/catamphetamine/country-flag-icons), licenza MIT |

Chart.js è servito dal sito, non più da una CDN: il browser di chi visita non comunica più il suo indirizzo IP a un servizio esterno per vedere i grafici.

## Dati e immagini scaricati a runtime (non nel repository)

Il sito li scarica e li mostra con il credito della fonte. Le condizioni d'uso vanno verificate da chi installa la piattaforma:

- **Dati ADS-B**: [adsb.fi](https://adsb.fi/), API pubbliche.
- **Watchlist estesa**: [plane-alert-db](https://github.com/sdr-enthusiasts/plane-alert-db), Open Database License (ODbL). Chi pubblica un database che ne deriva deve citarne la fonte e offrirlo, o offrire il metodo per derivarlo, alle stesse condizioni. Il metodo di MilAir è quello di `importa_watchlist.php`.
- **Foto reali degli esemplari**: Planespotters.net e Airport-Data.com, tramite le loro API e mai copiate: il browser le carica dalla fonte, con il nome del fotografo e il link.
- **Foto dei modelli e disegni tecnici**: doc8643.com (`download_photos.php`, `download_drawings.php`).
- **Silhouette**: flightdb.net (`download_silhouettes.php`).
- **Loghi degli operatori**: Virtual Radar Server OperatorFlags (`download_opflags.php`).
- **Aeroporti e basi**: [OurAirports](https://ourairports.com/data/), pubblico dominio; `aeroporti.json` è un estratto (Europa, Mediterraneo e dintorni) del 22 dicembre 2026.
- **NOTAM**: notaminfo.com (`fetch_notams.php`).
- **METAR** del campo osservato: [aviationweather.gov](https://aviationweather.gov/) (NOAA/NWS), letti ogni 30 minuti solo se un campo è configurato.
- **Mappe**: Esri World Dark Gray, con dati HERE, Garmin e © OpenStreetMap contributors. **Immagini satellitari**: Copernicus Sentinel-2. **Meteo**: OpenWeather.

Gli script di scaricamento si presentano con il nome del progetto (`MILAIR_USER_AGENT` in `percorsi.php`) e fanno una pausa tra una richiesta e l'altra.

## Idee

La pagina del campo osservato (`campo.php`) prende da [AboveTustin](https://github.com/kevinabrandon/AboveTustin) (MIT, © Kevin Brandon) l'idea di sorvegliare una zona attorno a un punto, di fissare il passaggio più vicino e di annunciare chi passa con un'immagine (la scheda tecnica, `campo_scheda.php`). Il codice è scritto da capo: nessun file viene da quel progetto.
