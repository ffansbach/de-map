# Statistik: Knotenzahl im Zeitverlauf

*Für: wer den Reiter „Statistik“ der Karte nutzen möchte (optional).*  
[← Dokumentation](README.md) · [Übersicht](../README.md)

Der Reiter „Statistik“ zeigt die Entwicklung der Knotenzahl: pro Kalenderwoche ein Punkt für den
kleinsten und einen für den größten Wert. Nach jedem erfolgreichen Lauf ruft der Parser dazu
`log_to_db.php` auf, das die aktuelle Knotenzahl in die Tabelle `log` einträgt. Ein neuer Punkt im
Diagramm erscheint also erst mit der nächsten Woche.

Eine Kalenderwoche läuft von Sonntag bis Samstag, nach deutscher Zeit. Gezeigt werden nur Werte über
5000 Knoten. Eine Woche, deren Minimum unter 75 % des zuletzt gezeigten fällt, wird als Messausfall
(z. B. nicht erreichbare API-Dateien) ausgeblendet.

Die Daten liegen in einer von zwei Datenbanken; `$dbAccess` in `web/config.php` wählt sie aus
([Konfiguration](konfiguration.md#configphp-webserver)):

| Datenbank | `$dbAccess` | Wo üblich |
|---|---|---|
| SQLite-Datei | `array('sqlite' => '/pfad/stats.sqlite')` | [Docker-Container](docker.md#statistik) (Standard dort) |
| MySQL/MariaDB | `array('host' => …, 'db' => …, 'user' => …, 'pass' => …)` | Webspace |

`log_to_db.php` und `lib/log.php` liegen schon in `web/` und werden mit hochgeladen; sie brauchen nur
PHP mit `pdo_sqlite` bzw. `mysqli`, kein Composer.

## SQLite

Die Datei und die Tabelle legt `log_to_db.php` beim ersten Aufruf selbst an. Der Webserver muss in das
Verzeichnis der Datei schreiben dürfen. Im Container ist das `/data/var/stats.sqlite`, eingerichtet
ohne weiteres Zutun.

## MySQL/MariaDB

Die Tabelle ergibt sich aus den Abfragen im Code (ein fertiges Schema liegt nicht bei):

```sql
CREATE TABLE `log` (
  `id`    INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `ts`    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `count` INT UNSIGNED NOT NULL,
  KEY `ts` (`ts`)
);
```

Die Kalenderwochen rechnet hier MySQL, in der Zeitzone des Datenbankservers.

## Der Aufruf durch den Parser

`$setDataLogPointToken` in `web/config.php` setzen und im Parser in `config/upload.local.json`:

```json
"statsPingUrl": "https://DEINE-DOMAIN/log_to_db.php?token=DAS-TOKEN-AUS-CONFIG-PHP"
```

Im Container richtet sich das von selbst ein (Token und Aufruf).

## Alte Daten übernehmen (MySQL → SQLite)

Die Werte seit 2015 stehen in der MySQL-Tabelle `log` des alten Webspace. So kommen sie in die
SQLite-Datei:

1. In phpMyAdmin die Tabelle `log` öffnen, *Exportieren*, Format **SQL** (nicht CSV: dort stehen
   Ortszeiten, die in der Stunde der Zeitumstellung nicht eindeutig sind).
2. `php bin/parser stats:import --from=DATEI.sql` ([Befehle](befehle.md#statsimport)). Der Befehl
   übernimmt die Zeilen mit ihren IDs. Hat die Tabelle schon Zeilen (z. B. aus einer Testphase),
   bricht er ab; `--replace` ersetzt sie dann.

Wie das im Container geht: [Umzug](docker.md#umzug-vom-bisherigen-betrieb-lxc--webspace).

## Prüfen

Ob die Einträge ankommen, siehst du am schnellsten direkt in der Datenbank. MySQL:
`SELECT MAX(ts), COUNT(*) FROM log;`, SQLite: `SELECT datetime(MAX(ts), 'unixepoch'), COUNT(*) FROM log;`
(Zeit in UTC). Der neueste Zeitstempel sollte höchstens eine Stunde alt sein.
Für eine reine Karte kannst du diesen Teil weglassen (`$dbAccess = array();`); der Reiter „Statistik“
zeigt dann ein leeres Diagramm.
