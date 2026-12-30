# Mautic Connect für Joomla

Verbindet Joomla 5.2 und 6 mit [Mautic](https://www.mautic.org/): Formulare, dynamische Inhalte, Tracking mit Einwilligung und Kontaktabgleich, gesteuert über Shortcodes im Joomla-Editor.

**Ausführliche Anleitung:** [docs/anleitung.md](docs/anleitung.md) (Installation, Verbindung per OAuth2, Tracking und DSGVO, alle Shortcodes, Benutzer-Abgleich, Planer-Aufgaben, Fehlersuche).

## Inhalt des Pakets

- **Bibliothek:** API-Client (OAuth2 Client Credentials, OAuth2 Authorization Code oder Basic Auth), Token-Speicher, Shortcodes, Kontaktabgleich
- **System-Plugin:** Verbindung, Tracking mit Einwilligung (Cookie oder JS-Ereignis), Joomla-Kontaktformular → Mautic, Shortcodes in Modulen und Template
- **Inhalts-Plugin:** Shortcodes in Beiträgen, Joomla-Schlagwörter als Mautic-Tags
- **Benutzer-Plugin:** Registrierung, Profil, Gruppen und Löschen → Mautic (nach der Installation ausgeschaltet)
- **Editor-Schaltfläche** „Mautic“, **Modul** „Mautic Connect“ und **Planer-Aufgaben** (Benutzerabgleich, Verbindung aktiv halten)

## Shortcodes

```
{mauticform 3}
{mautic type="form" id=3 mode="joomla|iframe|html"}
{mautic type="content" slot="x"}Standardtext{/mautic}
{mautic type="focus" id=2}
{mautic type="asset" id=7}
{mautic type="page" id=4}
{mautic type="tags" values="a,-b"}
{mautic type="video" gate-time=15 form-id=1 src="..."}
```

## Formulare mit Spamschutz

Ab Version 1.3.0 können Formulare über Joomla laufen: wechselnde Rechenaufgabe, Zeitprüfung, Begrenzung pro Stunde und ein geheimes Feld, ohne Google und ohne fremde Skripte im Browser. [Anleitung](docs/anleitung.md)

## Dank statt Formular

Ab Version 1.2.0 kann nach dem Absenden ein eigener Dank an der Stelle des Formulars stehen, ohne eigene Danke-Seite und ohne fremde Skripte: [Anleitung](docs/anleitung.md).

## Installation

1. Paket bauen (siehe unten) oder das fertige Paket aus dem Ordner [releases](releases) herunterladen.
2. In Joomla: **System → Erweiterungen installieren → Paketdatei hochladen**.
3. Einrichten unter **System → Plugins → „System - Mautic Connect“**: Mautic-URL und Zugangsart eintragen. In Mautic dafür unter *Einstellungen → API-Zugangsdaten* einen OAuth2-Client anlegen. Schritt für Schritt: [Anleitung, Abschnitt 3](docs/anleitung.md).

## Paket bauen

```bash
./build.sh
```

Erzeugt `dist/pkg_mauticconnect_<version>.zip`. Benötigt `bash` und `zip`.

## Updates

Ab Version 1.1.1 meldet Joomla neue Versionen unter **System → Aktualisieren → Erweiterungen** und installiert sie per Klick.

Neue Version veröffentlichen: Versionsnummer in allen Manifesten erhöhen, `./release.sh` ausführen, dann alles committen und pushen.

## Mehrere Webseiten

Mehrere Joomla-Seiten können dasselbe Mautic nutzen. Jeder Kontakt bekommt das Schlagwort „Webseite: Name“ der Seite, von der er kommt. Den Namen legst du im System-Plugin fest.

## Stand

Version 1.3.0. Getestet auf Joomla 6.2.2 mit einem nachgebauten Mautic-Server. Verbindung und Formulare laufen auch mit einem echten Mautic 7. Rückmeldungen sind willkommen.

## Mitmachen

Fehler, Fragen und Ideen gern als [Issue](https://github.com/wrfleischer/mautic-connect-joomla/issues). Pull Requests sind willkommen: Repository forken, Änderung in einem eigenen Branch machen, Pull Request öffnen. Bitte niemals echte Zugangsdaten (Client Secret, Passwörter, Tokens) in Code, Issues oder Screenshots veröffentlichen.

## Lizenz

GNU General Public License Version 2 oder später, siehe [LICENSE](LICENSE). © 2026 Ralf Fleischer
