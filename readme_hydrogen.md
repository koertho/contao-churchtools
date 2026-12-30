# Contao ChurchTools

Importiert Termine aus ChurchTools (nur lesend) direkt in native Contao-Kalenderarchive und -Events.

- **ChurchTools** liefert Titel, Datum/Uhrzeit, Ort, Adresse, Beschreibung und öffentliche Terminbilder.
- **Contao** verwaltet redaktionelle Teaser, eigene Bilder, Inhaltselemente, Weiterleitungen und Sichtbarkeit.

## Voraussetzungen

- PHP 8.4+
- Contao 5.7 oder 6.x (inkl. `contao/calendar-bundle`)
- MariaDB / MySQL
- Ein ChurchTools-Login-Token (z. B. von einem technischen Benutzer mit Leserechten auf die gewünschten Kalender)

---

## Installation

1. Paket per Composer oder über den Contao Manager installieren:

   ```sh
   composer require koertho/contao-churchtools
   ```

2. Datenbank-Schema aktualisieren (über den Contao Manager oder `php vendor/bin/contao-console contao:migrate`).

---

## Einrichtung

### 1. Verbindung und Token konfigurieren

Lege die Konfiguration in `config/config.yaml` an:

```yaml
church_tools:
  instance_url: 'https://deine-gemeinde.church.tools'
  token: '%env(CT_TOKEN)%'
```

Hinterlege das zugehörige Token in `.env.local` (nicht im Repository speichern):

```dotenv
CT_TOKEN="dein-churchtools-login-token"
```

Leere danach den Symfony-Cache (`php vendor/bin/contao-console cache:clear`).

> **Hinweis:** Die Erweiterung greift ausschließlich lesend über HTTPS auf ChurchTools zu und verändert dort keine Termine.

### 2. Kalender im Contao-Backend zuordnen

1. Öffne im Backend **Events** und lege ein Kalenderarchiv an oder bearbeite ein bestehendes.
2. Wähle im Abschnitt **ChurchTools-Synchronisation** den gewünschten **ChurchTools-Kalender** aus.

Jeder ChurchTools-Kalender kann in Contao nur einem Archiv zugeordnet werden. Bestehende Archive ohne Zuordnung funktionieren unverändert weiter.

### 3. Frontend-Templates auswählen

Damit vererbte Serien-Inhalte, Bilder und geschützte ChurchTools-Texte korrekt dargestellt werden, wähle in deinen Frontend-Modulen die mitgelieferten Templates aus:

- **Eventliste / Kalender:** `event_list_churchtools`
- **Eventleser:** `event_full_churchtools`

### 4. Synchronisation einrichten

Die Synchronisation läuft automatisch **alle 15 Minuten** über den Contao-Cronjob (sofern Contao-Cron auf dem Server eingerichtet ist).

Alternativ lässt sich der Abgleich jederzeit manuell über die Konsole starten:

```sh
# Alle zugeordneten Kalender synchronisieren
php vendor/bin/contao-console koertho:churchtools:calendar:sync

# Nur ein bestimmtes Contao-Kalenderarchiv (ID) synchronisieren
php vendor/bin/contao-console koertho:churchtools:calendar:sync --archive=1
```

---

## Redaktionelle Hinweise

- **Geschützte Felder:** Von ChurchTools verwaltete Felder (Titel, Zeiten, Ort) können in Contao nicht überschrieben werden; importierte Events lassen sich nicht versehentlich kopieren oder löschen.
- **Sichtbarkeit & Weiterleitung:** Einzelne Termine können in Contao weiterhin ausgeblendet oder auf ein anderes Ziel weitergeleitet werden – diese Einstellungen bleiben bei späteren Synchronisationen erhalten.
- **ChurchTools-Serien:** Für wiederkehrende Termine legt die Synchronisation automatisch Einträge unter **ChurchTools-Serien** im Backend an. Dort lassen sich gemeinsame Teaser, Bilder und Inhaltselemente zentral für alle Termine einer Serie pflegen.
- **Vererbungsreihenfolge:**
  - **Inhalt (Leser):** Eigene Event-Inhaltselemente → Serien-Inhaltselemente
  - **Teaser:** Eigener Event-Teaser → Serien-Teaser → ChurchTools-Beschreibung
  - **Bild:** Eigenes Event-Bild → Serien-Bild → öffentliches ChurchTools-Terminbild

---

## Erweiterte Konfiguration

### Synchronisationszeitraum anpassen

Standardmäßig werden Termine **1 Monat rückwirkend** (`past_months: 1`, erlaubt `0–120`) und **6 Monate im Voraus** (`future_months: 6`, erlaubt `1–120`) synchronisiert:

```yaml
church_tools:
  instance_url: 'https://deine-gemeinde.church.tools'
  token: '%env(CT_TOKEN)%'
  sync:
    past_months: 1
    future_months: 6
```

Bereits importierte Termine außerhalb des aktiven Fensters bleiben in Contao erhalten.

### Speicherort für importierte Bilder

Öffentlich zugängliche Terminbilder aus ChurchTools werden lokal im öffentlichen Contao-Upload-Verzeichnis abgelegt (Standard: `churchtools-import`). Der Pfad lässt sich mit Platzhaltern strukturieren:

```yaml
church_tools:
  sync:
    image_path: 'churchtools-import/{year}/{month}/{day}/{alias}'
```

Verfügbare Platzhalter: `{year}`, `{month}`, `{day}` (lokales Startdatum des Termins) sowie `{alias}` (Event-Alias). Das Upload-Verzeichnis muss für den Webprozess beschreibbar sein; das erste Pfadsegment darf kein geschützter/privater Ordner sein.

### Token-Datei per Konsolenbefehl erzeugen (optional)

Für Neuinstallationen kann das Login-Token einmalig über Benutzername und Passwort abgerufen und mit restriktiven Rechten (`0600`) in einer Datei gespeichert werden:

```yaml
church_tools:
  instance_url: 'https://deine-gemeinde.church.tools'
  token: '%env(file:CHURCH_TOOLS_TOKEN_FILE)%'
  setup:
    username: '%env(CT_USERNAME)%'
    password: '%env(CT_PASSWORD)%'
```

```sh
php vendor/bin/contao-console church-tools:setup-token --output=/pfad/zu/secrets/churchtools-token
```

Der Befehl erstellt ausschließlich eine neue Datei (bestehende Dateien oder Symlinks werden nicht überschrieben). Anschließend können `setup.username` und `setup.password` wieder entfernt werden.

### Eigene Twig-Templates verwenden

Wer statt `event_list_churchtools` / `event_full_churchtools` eigene Twig-Templates erstellt, kann die aufgelösten Daten über `churchtools_event(_context)` laden (im Eventleser optional mit expliziter Bildgröße, z. B. `churchtools_event(_context, [640, 360, 'crop'])`).

Importierte Quelltextfelder (`title`, `link`, `location`, `address`) müssen dabei über den Filter `churchtools_source_text` ausgegeben werden, damit keine Insert-Tags ausgewertet werden:

```twig
{% with churchtools_event(_context) %}
  <h1>{{ ct_imported|default(false) ? title|churchtools_source_text : title }}</h1>
  ...
{% endwith %}
```
```