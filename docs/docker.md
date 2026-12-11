# Betrieb im Docker-Container (Coolify)

*Für: wer Karte und Parser zusammen in **einem** Container betreibt, z. B. unter [Coolify](https://coolify.io/).*  
[← Dokumentation](README.md) · [Übersicht](../README.md)

Der Container enthält beides: den Webserver (Apache mit PHP 8.4), der die Karte aus `web/` ausliefert, und
den Parser. Ein Upload ist nicht nötig: Der Parser schreibt seine Ergebnisse direkt in das Verzeichnis, aus dem
die Karte liest, nach denselben Plausibilitätsprüfungen, die sonst `upload.php` macht. Alles, was sich ändert,
liegt im Volume `/data`.

```
 ┌──────────────────────── Container ghcr.io/ffansbach/de-map ────────────────────────┐
 │  Apache + PHP 8.4    /        → web/ (Karte, data.php, debug.php, fetch.php)       │
 │                      /admin/  → public-admin/ (Admin-Oberfläche, nur mit Passwort) │
 │  ffk-parse (stündlich als Scheduled Task):                                         │
 │     bin/parser run --out=var/out --upload  →  Prüfung  →  /data/cache/result_*.json │
 │  Volume /data:  cache/ (Ergebnisse)   var/ (parser.sqlite, gelerntes Wissen, Logs) │
 └────────────────────────────────────────────────────────────────────────────────────┘
```

## Das Image

GitHub Actions baut das Image bei jedem Push auf `main`, nachdem `composer check` grün ist, startet es
einmal zur Probe und veröffentlicht es in der GitHub Container Registry:

| Tag | Bedeutung |
|---|---|
| `ghcr.io/ffansbach/de-map:latest` | der letzte Stand von `main` |
| `ghcr.io/ffansbach/de-map:sha-1a2b3c4` | ein bestimmter Commit (zum Zurückrollen) |
| `ghcr.io/ffansbach/de-map:1.2.3`, `:1.2` | nur wenn ein Tag `v1.2.3` gepusht wird |

Pull Requests bauen und testen das Image nur, sie veröffentlichen nichts. **Einmalig nach dem ersten Lauf:**
auf GitHub unter *Packages → de-map → Package settings* die Sichtbarkeit auf *Public* stellen, dann braucht
Coolify keine Zugangsdaten für die Registry.

Selbst bauen: `docker build -t freifunk-karte .` im Projektverzeichnis.

## Einrichten in Coolify

1. **Neue Ressource:** *+ New → Docker Image*, Image `ghcr.io/ffansbach/de-map:latest`.
2. **Netzwerk:** *Ports Exposes* `80`, unter *Domains* die Adresse der Karte (z. B.
   `https://www.freifunk-karte.de`). TLS macht Coolify (Traefik); der Container selbst spricht nur HTTP.
3. **Persistent Storage:** ein Volume mit dem *Destination Path* `/data`. Ohne Volume ist nach jedem Deploy
   alles weg: Verlauf, gelerntes Wissen, und bis zum ersten Lauf ist die Karte leer.
4. **Umgebungsvariablen** nach Bedarf setzen ([Tabelle unten](#umgebungsvariablen)). Ohne jede Variable
   läuft die Karte mit OpenStreetMap-Kacheln, Blick auf Deutschland und mit Statistik in einer SQLite-Datei.
5. **Scheduled Task** für den Parser: *Scheduled Tasks → + Add*, Name `Parser`, Command `ffk-parse`,
   Frequency `0 * * * *` (stündlich), Container: der der Anwendung.
6. **Deploy.** Findet der Container beim Start noch keine Ergebnisdateien, startet er sofort einen ersten
   Lauf im Hintergrund (abschaltbar mit `FFK_PARSE_ON_START=0`); nach etwa einer Minute sind Knoten auf der
   Karte. Der Healthcheck des Images ruft `/` auf.

**Aktualisieren:** Nach einem Push auf `main` baut GitHub das neue Image (unter *Actions* zu sehen, wenige
Minuten). Dann in Coolify **Redeploy** drücken: Coolify holt `latest` neu, das Volume bleibt.
**Zurückrollen:** als Image `ghcr.io/ffansbach/de-map:sha-…` eines älteren Commits eintragen und deployen.

## Umgebungsvariablen

Alle optional. Sie werden bei jedem Start des Containers neu gelesen (`docker/setup.php` schreibt daraus die
Konfigurationsdateien des Parsers, `docker/config.php` ist das `config.php` der Karte).

| Variable | Standard | Bedeutung |
|---|---|---|
| `FFK_TILE_URL` | `https://tile.openstreetmap.de/{z}/{x}/{y}.png` | Kachelserver (wie `$tileServerUrl`) |
| `FFK_TILE_ATTRIBUTION` | OpenStreetMap | Quellenangabe der Kacheln als HTML |
| `FFK_MAP_LATITUDE`, `FFK_MAP_LONGITUDE`, `FFK_MAP_ZOOM` | `51.16`, `10.45`, `6` | Startansicht |
| `FFK_TRACKING_CODE` | leer | HTML/JS am Ende der Seite |
| `FFK_ADMIN_PASSWORD_HASH` | leer = Admin-Oberfläche gesperrt | Hash für `/admin/`, siehe [unten](#admin-oberfläche) |
| `FFK_ADMIN_USER` | `admin` | Benutzername für `/admin/` |
| `FFK_ADMIN_TITLE`, `FFK_TIMEZONE` | wie in [admin.local.json](konfiguration.md#configadminlocaljson-parser) | Titel und Zeitzone der Admin-Oberfläche |
| `FFK_INTEGRATIONS_JSON` | leer | der ganze Inhalt von [`integrations.local.json`](konfiguration.md#configintegrationslocaljson-parser) (healthchecks.io, InfluxDB) als eine Zeile JSON |
| `FFK_MIN_COMMUNITIES`, `FFK_MIN_ROUTERS`, `FFK_MAX_SHRINK` | `10`, `1000`, `0.5` | Plausibilitätsprüfung vor dem Ersetzen der Dateien ([`"type": "local"`](konfiguration.md#configuploadlocaljson-parser)) |
| `FFK_STATS` | `1` | `0`: Reiter Statistik ohne Daten, der Parser zählt nicht mit |
| `FFK_DB_HOST`, `FFK_DB_NAME`, `FFK_DB_USER`, `FFK_DB_PASSWORD` | aus; Name und Benutzer `freifunk_karte` | Statistik in MySQL/MariaDB statt in `/data/var/stats.sqlite` |
| `FFK_STATS_TOKEN` | wird erzeugt | Token für `log_to_db.php`; ohne Angabe erzeugt der Container eines und legt es in `/data/var/stats-token` ab |
| `FFK_PARSE_ON_START` | `1` | `0`: beim Start ohne Ergebnisdateien keinen ersten Lauf starten |

Ein Fehler in einer Variablen (kein gültiger Hash, kaputtes JSON, keine Zahl) verhindert den Start; der Grund
steht im Log des Containers.

## Admin-Oberfläche

Unter `https://DEINE-DOMAIN/admin/`. Ohne `FFK_ADMIN_PASSWORD_HASH` lässt sie niemanden herein. Den Hash
erzeugst du im *Terminal* des Containers in Coolify:

```bash
php bin/parser admin:password
```

Den ausgegebenen `passwordHash` als `FFK_ADMIN_PASSWORD_HASH` eintragen und neu starten. **In Coolify die
Variable als *Literal* markieren** (oder ohne *Is Build Variable*/Interpolation), denn der Hash enthält `$`.
Mehr zur Oberfläche: [Admin-Oberfläche](admin-oberflaeche.md).

## Statistik

Der Reiter „Statistik“ funktioniert ohne Einstellung: Die Werte liegen in `/data/var/stats.sqlite` im
Volume, und nach jedem erfolgreichen Lauf ruft der Parser `log_to_db.php` des eigenen Webservers auf.
Die Werte des alten Webspace übernimmst du beim [Umzug](#umzug-vom-bisherigen-betrieb-lxc--webspace).
Mit `FFK_DB_HOST` (interner Hostname, dazu `FFK_DB_NAME`, `FFK_DB_USER`, `FFK_DB_PASSWORD`) landen die
Werte stattdessen in MySQL/MariaDB, die Tabelle `log` aus [Statistik](statistik.md#mysqlmariadb) musst
du dort selbst anlegen. `FFK_STATS=0` schaltet die Statistik ab.

## Im Container arbeiten

Im Terminal des Containers (Coolify: *Terminal*; sonst `docker exec -it CONTAINER sh`), Arbeitsverzeichnis `/app`:

| Befehl | Wozu |
|---|---|
| `ffk-parse` | ein Lauf von Hand, genau wie der Scheduled Task; weitere Optionen gehen an `bin/parser run`, z. B. `ffk-parse -v` |
| `runuser -u www-data -- php bin/parser runs` | Verlauf der Läufe ([Befehle](befehle.md)) |
| `runuser -u www-data -- php bin/parser upload --from=var/out` | die Ergebnisse des letzten Laufs noch einmal einsetzen |
| `runuser -u www-data -- php bin/parser stats:import --from=/data/var/log.sql --replace` | alte Statistik übernehmen ([Umzug](#umzug-vom-bisherigen-betrieb-lxc--webspace)) |

`ffk-parse` läuft als `www-data` und verhindert, dass zwei Läufe gleichzeitig arbeiten (der zweite endet
mit Exit-Code 75). Andere `bin/parser`-Befehle, die etwas schreiben, nicht als `root` starten, sondern mit
`runuser -u www-data --`: Sonst gehören Dateien in `/data` `root`, und der nächste Lauf scheitert (ein
Neustart des Containers repariert die Rechte).

**Logs:** Apache und der erste Lauf erscheinen im Log des Containers; die Ausgabe jedes Scheduled Task zeigt
Coolify beim Task; die JSON-Logs des Parsers liegen in `/data/var/log/` (14 Tage). Fehlersuche allgemein:
[Betrieb und Fehlersuche](betrieb.md).

**Sicherung:** das Volume `/data`, vor allem `/data/var/parser.sqlite` (der Verlauf). Alles andere baut der
nächste Lauf wieder auf.

## Ohne Coolify

```bash
docker run -d --name freifunk-karte -p 8080:80 -v freifunk-karte:/data --restart unless-stopped \
    ghcr.io/ffansbach/de-map:latest
# stündlicher Lauf, z. B. im crontab des Docker-Hosts:
# 0 * * * *  docker exec freifunk-karte ffk-parse
```

Davor gehört ein Reverse-Proxy mit HTTPS.

## Umzug vom bisherigen Betrieb (LXC + Webspace)

1. Container wie oben einrichten, zunächst unter einer Test-Domain, und den ersten Lauf abwarten.
2. Auf dem LXC den Cronjob anhalten. Ab jetzt bekommt der alte Webspace keine neuen Daten mehr.
3. **Verlauf:** `var/parser.sqlite` (mit `parser.sqlite-wal`/`-shm`, falls vorhanden) und `var/cache/` des
   LXC in das Volume kopieren (nach `/data/var/`). Das ersetzt die Läufe der Testphase.
4. **Statistik:** in phpMyAdmin des alten Webspace die Tabelle `log` als **SQL** exportieren, die Datei nach
   `/data/var/log.sql` ins Volume legen und im Terminal des Containers
   `runuser -u www-data -- php bin/parser stats:import --from=/data/var/log.sql --replace` ausführen
   (`--replace` ersetzt die Werte der Testphase). Danach `/data/var/log.sql` löschen.
5. Container neu starten (der Start stellt die Dateirechte im Volume richtig).
6. Prüfen: `runuser -u www-data -- php bin/parser runs` zeigt die alten Läufe, der Reiter „Statistik“ reicht
   bis 2015 zurück und sieht aus wie auf der alten Seite.
7. Die Domain in Coolify auf die echte Adresse umstellen und den DNS-Eintrag auf den neuen Server zeigen lassen.
8. Den Cronjob auf dem LXC endgültig entfernen; der alte Webspace (`upload.php`, FTP) wird nicht mehr gebraucht.
