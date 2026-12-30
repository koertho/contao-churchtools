# Contao ChurchTools

Importiert Termine aus [ChurchTools](https://church.tools) als **native Contao-Kalenderevents**. Der Zugriff auf ChurchTools erfolgt **ausschließlich lesend**. Es werden nie Daten nach ChurchTools zurückgeschrieben.

- **ChurchTools** liefert Titel, Datum, Uhrzeit, Ort und Beschreibung.
- **Contao** liefert Teaser, Bilder und Inhaltselemente.
- Jeder Termin einer Serie wird ein eigenes Contao-Event.

## Voraussetzungen

- PHP 8.4 oder höher
- Contao 5.7 oder 6.0 mit dem Calendar-Bundle
- MariaDB oder MySQL
- Eine ChurchTools-Instanz mit HTTPS
- Ein technischer ChurchTools-Account mit Leserechten auf die Kalender

## Installation

```sh
composer require koertho/contao-churchtools
php vendor/bin/contao-console contao:migrate
```

Der Contao Manager registriert das Bundle automatisch. Prüfe das Schema-Update vor dem Anwenden. Es ergänzt Felder in `tl_calendar` und `tl_calendar_events` und legt `tl_ct_series_templates` an.

## Einrichtung

### 1. Zugang konfigurieren

In `config/config.yaml`:

```yaml
church_tools:
  instance_url: 'https://deine-instanz.church.tools'
  token: '%env(CT_TOKEN)%'
```

Setze `CT_TOKEN` in der `.env.local` oder in der Server-Umgebung auf den Login-Token deines technischen Accounts. Schreibe den Token nicht direkt in die YAML-Datei.

### 2. Kalender zuordnen

1. Öffne im Contao-Backend ein **Kalenderarchiv**.
2. Wähle genau **einen ChurchTools-Kalender** aus.
3. Speichere.

Jeder ChurchTools-Kalender kann in der gesamten Installation nur **einem** Archiv zugeordnet werden. Archive ohne Zuordnung bleiben normale Contao-Kalender.

### 3. Synchronisation einrichten

Die Synchronisation läuft **alle 15 Minuten** über den Contao-Cron. Richte dafür den normalen Contao-Cronjob auf dem Server ein. Manuell startest du sie so:

```sh
# alle zugeordneten Archive
php vendor/bin/contao-console koertho:churchtools:calendar:sync

# nur ein Archiv
php vendor/bin/contao-console koertho:churchtools:calendar:sync --archive=1
```

Bei einem Fehler ist der Exit-Code `1`, bei einer ungültigen Archiv-ID `2`. Mit `-v` siehst du zusätzliche Hinweise, zum Beispiel zu Bildern.

### 4. Termine ausgeben

Nutze die Contao-Standardmodule **Eventliste**, **Kalender** und **Eventleser** und wähle diese Templates:

| Modul | Template |
|---|---|
| Eventliste | `event_list_churchtools` |
| Eventleser | `event_full_churchtools` |

## Redaktioneller Alltag

- Importierte Quellfelder (Titel, Datum, Ort …) sind **schreibgeschützt**. Importierte Events lassen sich nicht kopieren, verschieben oder löschen.
- Redakteure können Teaser, Bild und Inhaltselemente ergänzen und einzelne Events über die Veröffentlichung ausblenden. Auch eine Weiterleitung können sie setzen. Sie umgeht den Eventleser samt Inhalten.
- Manuelle Veröffentlichungen bleiben bei der Synchronisation erhalten.
- Termine, die in ChurchTools verschwinden, werden **depubliziert**, nie gelöscht.

### Serienvorlagen

Für wiederkehrende Termine legt die Synchronisation automatisch Vorlagen an. Du findest sie im Backend-Modul **ChurchTools-Serien**. Vergib dieses Modul und die üblichen Berechtigungen für Felder und Inhaltselemente an die Redakteure.

Eine Vorlage enthält einen gemeinsamen Teaser, ein Bild und beliebige Inhaltselemente. Sie gilt für alle Termine der Serie.

Es gilt diese Reihenfolge, der erste Treffer gewinnt:

| Ausgabe | Reihenfolge |
|---|---|
| Inhalt im Leser | Event-Inhalt → Serien-Inhalt |
| Teaser | Event-Teaser → Serien-Teaser → ChurchTools-Beschreibung |
| Bild | Event-Bild → Serien-Bild → ChurchTools-Bild |

> Ändert ChurchTools bei einer Serie die Termin-IDs, zum Beispiel nach einem Serien-Split, werden die alten Events depubliziert und neue importiert. Individuelle Inhalte werden **nicht** automatisch übertragen. Dazu erscheint eine Warnung im Log.

## Erweiterte Konfiguration

```yaml
church_tools:
  instance_url: 'https://deine-instanz.church.tools'
  token: '%env(CT_TOKEN)%'
  sync:
    past_months: 1          # 0–120, Standard: 1
    future_months: 6        # 1–120, Standard: 6
    image_path: 'churchtools-import'
```

### Zeitfenster
`past_months` und `future_months` legen fest, welche Termine abgeglichen werden. Bereits importierte Events außerhalb des Fensters bleiben unverändert erhalten, werden aber nicht mehr mit ChurchTools abgeglichen.

### Bilder

ChurchTools-Bilder werden **öffentlich** und ohne Zugangsdaten heruntergeladen (bis 1920 × 1920 px) und unter `files/` abgelegt. Das funktioniert nur für öffentlich erreichbare Bilder auf deiner HTTPS-Instanz. Der Webserver braucht Schreibrechte auf das Upload-Verzeichnis.

`image_path` ist relativ zum Contao-Upload-Verzeichnis und kennt diese Platzhalter:

| Platzhalter | Inhalt |
|---|---|
| `{year}`, `{month}`, `{day}` | Startdatum des Events (`YYYY`, `MM`, `DD`) |
| `{alias}` | Contao-Alias des Events |

Beispiel: `churchtools-import/{year}/{month}/{alias}`

Alte Bilddateien werden nie automatisch gelöscht. Schlägt ein Download fehl, bleibt das bisherige Bild bestehen und der nächste Lauf versucht es erneut.

### Token aus einer Datei

Statt einer Umgebungsvariable kannst du eine Token-Datei verwenden:

```yaml
church_tools:
  token: '%env(file:CHURCH_TOOLS_TOKEN_FILE)%'
```

Den Token kannst du optional mit dem Setup-Befehl erzeugen. Er legt eine neue, private Datei an (Modus `0600`) und gibt das Secret nie aus:

```yaml
church_tools:
  setup:
    username: 'technischer-account'
    password: '%env(CT_PASSWORD)%'
```

```sh
php vendor/bin/contao-console church-tools:setup-token --output=/pfad/zum/geheimen/churchtools-token
```

Der Befehl überschreibt keine bestehenden Dateien. Nutze ihn nicht, um einen bereits konfigurierten Token zu ersetzen.

### Eigene Twig-Templates

Eigene Event-Templates (im Contao-Twig-Namespace) können die aufgelösten Daten über `churchtools_event(_context)` beziehen. Importierte Texte (Titel, Ort, Adresse) **müssen** durch den Filter `churchtools_source_text` ausgegeben werden. Der Filter verhindert, dass Insert-Tags aus ChurchTools-Daten ausgeführt werden. Die Beschreibung aus ChurchTools wird als Klartext mit Zeilenumbrüchen ausgegeben.

```twig
{% with churchtools_event(_context) %}
  <h1>{{ title|churchtools_source_text }}</h1>
{% endwith %}
```

Die Bildgröße im Leser kannst du überschreiben mit `churchtools_event(_context, [640, 360, 'crop'])`.

## Hinweise und Sicherheit

- **Contao 6:** Titel, Ort und Adresse mit `{{` werden beim Import abgelehnt, weil Contao sie als Insert-Tag interpretieren würde. Wurden Daten schon vor dieser Prüfung importiert, kontrolliere die Felder `title`, `location` und `address` und leere den Cache.
- **Leere Kalender:** Ein Kalender ohne Termine im Zeitfenster gilt als Fehler. So bleiben Events erhalten, wenn der Zugriff nur versehentlich verloren gegangen ist.
- **Datenhoheit:** Weder Token noch Rohdaten aus ChurchTools erscheinen in Logs.

## Fehlersuche

| Problem | Lösung |
|---|---|
| Keine Termine nach dem Sync | Prüfe `instance_url` (HTTPS), den Token und die Leserechte des Accounts. Prüfe außerdem die Kalenderzuordnung. Prüfe das Contao-Log. |
| Bilder fehlen | Schreibrechte auf `files/` prüfen. Bild muss in ChurchTools öffentlich sein. Mit `-v` Details anzeigen. |
| Änderung erscheint nicht im Frontend | Contao-Cache leeren. |

## Lizenz

LGPL-3.0-or-later