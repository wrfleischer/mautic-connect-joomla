# Mautic Connect für Joomla – Anleitung

Version 1.4.0 · Joomla 5.2 und 6 · PHP 8.1+

Mautic Connect ersetzt das alte Mautic-Plugin für Joomla 3. Es läuft unter Joomla 5.2 und Joomla 6 (getestet mit 6.2.2), spricht die Mautic-REST-API über OAuth2 an und bringt fast alles, was Mautic auf einer Website kann, in Joomla: Tracking mit Einwilligung, Formulare, dynamische Inhalte, Fokus-Elemente, Downloads, Landingpages, Abgleich von Benutzern und Kontaktformular, eine Editor-Schaltfläche, ein Modul und zwei Aufgaben für den Planer.

Paket: `pkg_mauticconnect_1.4.0.zip` (selbst bauen mit `./build.sh` oder aus dem Ordner [releases](../releases)).

## 1. Was im Paket steckt

| Teil | Name in Joomla | Aufgabe |
| --- | --- | --- |
| Bibliothek | Mautic Connect - Bibliothek | API-Client mit OAuth2, Speicher für Token und Zwischenspeicher, Shortcodes, Kontaktabgleich |
| System-Plugin | System - Mautic Connect | Verbindung und Einstellungen, Tracking-Skript, Joomla-Kontaktformular, Shortcodes in Modulen und Template |
| Inhalts-Plugin | Inhalt - Mautic Connect | Shortcodes in Beiträgen, Joomla-Schlagwörter als Mautic-Tags |
| Benutzer-Plugin | Benutzer - Mautic Connect | Joomla-Benutzer ↔ Mautic-Kontakte (Registrierung, Profil, Gruppen, Löschen) |
| Editor-Schaltfläche | Schaltfläche - Mautic Connect | Button „Mautic“ im Editor: Formulare, Fokus-Elemente, Assets, Landingpages per Klick einfügen |
| Planer-Aufgaben | Aufgabe - Mautic Connect | Alle Benutzer nachträglich übertragen, Verbindung aktiv halten |
| Modul | Mautic Connect | Ein Mautic-Element an beliebiger Modulposition |

Nach der Installation sind System-, Inhalts-, Editor- und Aufgaben-Plugin aktiv. Das Benutzer-Plugin bleibt aus, damit keine Benutzerdaten nach Mautic gehen, bevor du die Einstellungen geprüft hast.

## 2. Installation

1. Joomla-Backend → System → Erweiterungen installieren → Paketdatei hochladen → `pkg_mauticconnect_1.4.0.zip`.
2. Ein altes Mautic-Plugin (Joomla 3) vorher deinstallieren. Die Shortcodes bleiben gültig (siehe Abschnitt 5).
3. Weiter mit Abschnitt 3.


## 3. Verbindung zu Mautic (OAuth2)

### In Mautic

1. Einstellungen → Konfiguration → API-Einstellungen: **API aktivieren** = Ja. Speichern.
2. Einstellungen → **API-Zugangsdaten** → Neu → Protokoll **OAuth 2**.
3. Name, z. B. „Joomla meine-seite.de“. Bei **Redirect URI** die Adresse eintragen, die das Plugin im Reiter „Verbindung“ anzeigt (nur bei Authorization Code nötig, schadet sonst nicht): `https://DEINE-SEITE/administrator/index.php?option=com_ajax&plugin=mauticconnect&group=system&format=raw&task=callback`
4. Speichern. Öffentlichen Schlüssel (Client-ID) und geheimen Schlüssel (Client-Secret) kopieren.

### In Joomla

System → Plugins → **System - Mautic Connect** → Reiter **Verbindung**:

- **Mautic-Adresse**: z. B. `https://mautic.example.com` (ohne `/api`; wird sonst automatisch abgeschnitten).
- **Name dieser Webseite in Mautic**: z. B. „Erlebe Usedom“. Jeder Kontakt, der über Joomla nach Mautic kommt, erhält das Schlagwort „Webseite: Erlebe Usedom“. So trennst du mehrere Webseiten mit einem Mautic. Für Empfängerlisten in Mautic ein Segment mit dem Filter „Schlagwörter“ anlegen. Kontakte aus Formularen, die direkt in Mautic abgeschickt werden, bekommen das Schlagwort nur, wenn das Tracking eingeschaltet und erlaubt ist.
- **Anmeldung**:
  - **OAuth2 – Client Credentials (empfohlen)**: Server spricht direkt mit Server, kein Login, das Token holt sich das Plugin selbst und erneuert es stündlich.
  - **OAuth2 – Authorization Code**: Speichern, dann **„Mit Mautic verbinden“** klicken, in Mautic anmelden und zustimmen. Danach läuft die Verbindung mit Refresh-Token weiter. Mautic lässt ein Refresh-Token nach 14 Tagen ohne Nutzung verfallen, deshalb die Planer-Aufgabe „Verbindung aktiv halten“ einrichten (Abschnitt 9).
  - **Basic Auth**: nur als Notlösung (in Mautic muss „HTTP Basic Auth“ aktiviert sein).
- **Client-ID / Client-Secret** eintragen → **Speichern** → **Verbindung testen**. Erfolgsmeldung: „Verbindung funktioniert. Mautic hat X Kontakte.“

Weitere Schaltflächen: **Mautic-Cache leeren** (nach neuen Formularen in Mautic), **Verbindung trennen** (löscht das gespeicherte Token).

Das Token liegt in einer eigenen Tabelle (`#__mauticconnect_store`), nicht in den Plugin-Einstellungen. Speichern des Plugins löscht es also nicht. Bei Wechsel von Mautic-Adresse oder Client-ID wird es automatisch verworfen.

## 4. Tracking und DSGVO

Reiter **Tracking** im System-Plugin. Das Skript `mtc.js` erkennt Besucher wieder, zählt Seitenaufrufe und ist Voraussetzung für dynamische Inhalte und Videos mit Formular-Sperre.

- **Tracking laden** – wann das Skript geladen wird:
  - **Nach Einwilligungs-Cookie** (Standard): erst wenn dein Cookie-Banner sein Cookie gesetzt hat. Cookie-Name eintragen (z. B. `cc_cookie`), optional einen Text, den der Wert enthalten muss (z. B. `marketing`). Das Plugin prüft auch ohne Neuladen der Seite, sobald der Besucher zustimmt.
  - **Nach JavaScript-Ereignis**: dein Banner ruft `MauticConnect.consent()` auf oder löst `document.dispatchEvent(new Event('mauticconnect:consent'))` aus.
  - **Immer**: ohne Einwilligung. In der EU nicht DSGVO-konform.
- **Do Not Track / GPC beachten**: kein Tracking bei entsprechendem Browser-Signal.
- **Angemeldete Benutzer erkennen**: schickt E-Mail und Namen eingeloggter Benutzer mit, damit Mautic Besuche dem richtigen Kontakt zuordnet. Die Felder müssen in Mautic unter Kontaktfelder „öffentlich aktualisierbar“ sein.
- **Diese Gruppen nicht tracken**: z. B. Super Users, damit deine eigenen Besuche nicht in der Statistik landen.

In die Datenschutzerklärung gehören: Mautic als Tracking-Werkzeug, Speicherort (eigener Server), Cookies `mtc_id`/`mautic_device_id`, Zweck und Widerruf.

## 5. Shortcodes (Beiträge, Module, Template)

Shortcodes funktionieren in Beiträgen und, mit der Option „Shortcodes überall“ (Standard: an), auch in Modulen, im Template und in Fremdkomponenten. In Bearbeitungsformularen werden sie nicht ersetzt.

| Shortcode | Ergebnis |
| --- | --- |
| `{mauticform 3}` oder `{mauticform id=3}` | Formular 3 (Mautic-Standard per JavaScript) |
| `{mautic type="form" id=3}` | dasselbe, Schreibweise des alten Plugins |
| `{mautic type="form" id=3 mode="iframe" height=600}` | Formular im iFrame (Design von Mautic, sauber getrennt) |
| `{mautic type="form" id=3 mode="joomla"}` | **Empfohlen.** Formular läuft über deine Joomla-Seite, mit Spamschutz. Siehe unten |
| `{mautic type="form" id=3 mode="html"}` | Formular-HTML wird per API geholt und direkt in die Seite gesetzt, am besten mit eigenem CSS zu gestalten. Fällt bei Mautic-Ausfall auf JavaScript zurück. Wird auch angezeigt, wenn ein Cookie-Hinweis fremde Skripte blockiert |
| `{mautic type="content" slot="hero"}Standardtext{/mautic}` | Platz für dynamischen Inhalt; Mautic ersetzt den Standardtext je nach Kontakt (braucht Tracking) |
| `{mautic type="focus" id=2}` | Fokus-Element: Pop-up, Leiste, Vollbild (Mautic steuert, wann es erscheint) |
| `{mautic type="asset" id=7}` / `… text="PDF laden"` | Download-Link auf ein Mautic-Asset; Downloads werden in Mautic gezählt, Assets können per Formular gesperrt sein |
| `{mautic type="page" id=4 text="Zur Aktion"}` | Link auf eine Mautic-Landingpage |
| `{mautic type="tags" values="interesse-laser,-alt"}` | Besucher dieser Seite bekommen den Tag „interesse-laser“, der Tag „alt“ wird entfernt (braucht Tracking) |
| `{mautic type="video" gate-time=15 form-id=1 src="https://www.youtube.com/watch?v=…"}` | Video, das nach 15 Sekunden ein Formular verlangt. Funktion von Mautic, vor dem Einsatz mit deiner Mautic-Version testen |

### Formulare über Joomla mit Spamschutz (ab 1.3.0)

Im Modul bei **Einbindung** „Über Joomla mit Spamschutz“ wählen, im Shortcode `mode="joomla"`, oder im System-Plugin als Standard für alle Formulare.

Was dann passiert:

- Das Formular geht zuerst an deine Joomla-Seite. Joomla prüft es und gibt es an Mautic weiter. Der Browser des Besuchers spricht nicht mit Mautic, Cookie-Hinweise blockieren also nichts.
- Bei jedem Aufruf steht eine **andere Rechenaufgabe** im Formular. Jede Aufgabe gilt nur einmal.
- Wer schneller als drei Sekunden abschickt, muss es noch einmal versuchen.
- Pro Anschluss sind fünf Nachrichten pro Stunde erlaubt (im System-Plugin einstellbar: „Nachrichten pro Stunde“). Die IP-Adresse wird dafür nicht im Klartext gespeichert, sondern nur ein Prüfwert, der nach einer Stunde verfällt.
- Bei einem Fehler bleiben die Eingaben stehen.
- Nach dem Absenden bleibt die Seite stehen (ab 1.4.0), nur das Formular wird gegen den Dank ausgetauscht. Ohne JavaScript im Browser wird die Seite neu geladen und springt zum Dank. Eine Weiterleitung in Mautic wird dabei nicht benutzt.

**Geheimes Feld (empfohlen):** Lege in Mautic im Formular ein Captcha-Feld an und trage als Antwort eine lange zufällige Zeichenfolge ein. Joomla zeigt das Feld nicht an und füllt es selbst aus. Wer sein Formular direkt an Mautic schickt, kennt die Antwort nicht und wird abgewiesen. Ein Captcha-Feld **ohne** Antwort bleibt als unsichtbare Falle für Bots im Formular.

Nicht möglich sind auf diesem Weg Datei-Uploads, mehrseitige Formulare und Felder, die von anderen Feldern abhängen. Solche Formulare bindet das Plugin automatisch per JavaScript ein.

In Mautic erscheint bei den Einsendungen die IP-Adresse deines Webservers, nicht die des Besuchers.

### Dank an der Stelle des Formulars bei HTML (API) (ab 1.2.0)

Nach dem Absenden kann der Besucher auf derselben Seite bleiben. Statt der Felder steht dort dein Dank, der Rest der Seite bleibt gleich.

1. Einbindung im Modul auf **HTML (API)** stellen (im Shortcode `mode="html"`).
2. In Mautic im Formular bei „Aktion nach dem Absenden“ **Weiterleitung** wählen und die Seite mit dem Formular eintragen, ergänzt um die Formularnummer. Beispiel für Formular 3:
   `https://www.beispiel.de/kontakt.html?mautic_form=3&mautic_done=1#mauticconnect-form-3`
3. Den Text im Modul unter **Dank nach dem Absenden** eintragen (leer = Standardtext), im Shortcode mit `thanks="…"`.

Damit Besucher auch bei einer falschen Eingabe (z. B. bei der Rechenfrage) auf deine Seite zurückkommen, trage deine Webseite in Mautic unter Einstellungen → Konfiguration → Systemeinstellungen bei den erlaubten CORS-Domains ein. Sonst zeigt Mautic den Hinweis auf einer eigenen Seite.

Die **Editor-Schaltfläche „Mautic“** unter dem Editor zeigt alle Formulare, Fokus-Elemente, Assets und Landingpages aus Mautic mit Namen und fügt den passenden Shortcode per Klick ein. Das funktioniert auch beim Bearbeiten im Frontend.

**Inhalts-Plugin – Optionen**

- **Joomla-Schlagwörter als Mautic-Tags**: Wer einen Beitrag mit dem Schlagwort „Lasergravur“ liest, bekommt in Mautic den Tag „interesse-Lasergravur“ (Präfix frei wählbar). Daraus lassen sich Segmente bauen: „alle, die sich für Lasergravur interessieren“.
- **Mautic-Feld für Kategorie**: schreibt die Kategorie des zuletzt gelesenen Beitrags in ein Kontaktfeld (z. B. `letztes_interesse`), nutzbar für Segmente und dynamische Inhalte.

## 6. Modul „Mautic Connect“

Inhalte → Site Module → Neu → **Mautic Connect**. Auswahl unter „Anzeigen“: Formular, dynamischer Inhalt, Fokus-Element, Download, Link zur Landingpage, Video mit Formular-Sperre oder beliebige Shortcodes. Alle Auswahllisten kommen live aus Mautic. Dazu ein optionaler Text darüber und „Besucher taggen“ (z. B. jeder, der die Seite mit dem Newsletter-Modul sieht, bekommt „newsletter-gesehen“).

## 7. Benutzer-Abgleich

System → Plugins → **Benutzer - Mautic Connect** (nach dem Einrichten aktivieren).

- **Wann**: bei Registrierung, bei Profiländerung, auch beim Speichern im Backend. Gesperrte oder noch nicht aktivierte Konten erst nach Aktivierung. Gruppen ausschließen (z. B. Super Users).
- **Einwilligungsfeld**: Name eines eigenen Benutzerfelds (Checkbox „Newsletter“). Dann werden nur Benutzer mit Haken übertragen. Wird der Haken entfernt, fliegt der Kontakt aus den Segmenten und bekommt einen Tag „einwilligung-widerrufen“.
- **Daten**: Name wird in Vor- und Nachname geteilt. Weitere Felder frei zuordnen (links `username`, `id`, `registerDate`, `lastvisitDate` oder der Name eines eigenen Benutzerfelds, rechts das Mautic-Feld aus einer Liste). Tags bei jedem Abgleich.
- **Einmalig beim ersten Verknüpfen**: in Segmente aufnehmen, in Kampagnen aufnehmen (z. B. Willkommensstrecke), Phase setzen, Punkte vergeben, Willkommens-E-Mail senden.
- **Benutzergruppe → Segment / Tag**: z. B. Gruppe „Kunden“ → Segment „Kunden“ + Tag „kunde“. Verlässt jemand die Gruppe, wird er aus dem Segment genommen.
- **Löschen eines Benutzers**: nichts tun, taggen und aus Segmenten nehmen, zusätzlich „Nicht kontaktieren“ oder den Mautic-Kontakt löschen (richtig bei einem Löschantrag nach DSGVO).

Joomla merkt sich die Mautic-Kontakt-ID im Benutzerprofil. Mautic erkennt doppelte Kontakte an der E-Mail und aktualisiert statt neu anzulegen.

## 8. Joomla-Kontaktformular → Mautic

Reiter **Joomla-Kontaktformular** im System-Plugin. Wer das Kontaktformular von Joomla (com\_contact) abschickt, landet als Kontakt in Mautic: mit Tags, Segmenten, Kampagne, Punkten, der Nachricht als Notiz und optional einer Mautic-E-Mail als Eingangsbestätigung. Fällt Mautic aus, funktioniert das Kontaktformular trotzdem. In der Datenschutzerklärung erwähnen.

Für eine Newsletter-Anmeldung besser ein **Mautic-Formular** nehmen (Shortcode oder Modul): Dort lassen sich Double-Opt-in per Bestätigungs-E-Mail und Kampagne direkt in Mautic bauen.

## 9. Planer-Aufgaben

System → Geplante Aufgaben → Neu:

- **Mautic – Joomla-Benutzer abgleichen**: überträgt vorhandene Benutzer in Portionen (Standard 50 pro Lauf), macht beim nächsten Lauf weiter, wo er aufgehört hat. Nutzt die Einstellungen des Benutzer-Plugins. Gut für den ersten Abgleich, danach ausschalten oder täglich laufen lassen.
- **Mautic – Verbindung aktiv halten**: erneuert das Token, prüft die Verbindung, räumt den Zwischenspeicher auf. Bei Authorization Code mindestens wöchentlich nötig.

## 10. Ideen für den Einsatz

- **Anfrageformular:** Mautic-Formular „Anfrage“ (Wunschprodukt, Text, Wunschtermin) als `{mautic type="form" id=… mode="html"}` auf der Kontaktseite. Jede Anfrage ist sofort ein Kontakt mit Verlauf.
- **Interessen erkennen:** Joomla-Schlagwörter an die Beiträge (z. B. „Lasergravur“, „3D-Druck“) → Tags in Mautic → Segmente → passende Angebote per E-Mail.
- **Dynamische Startseite:** `{mautic type="content" slot="start"}…{/mautic}` zeigt jedem Besucher die Angebote, die zu seinen Interessen passen.
- **Preisliste als Download:** PDF als Mautic-Asset mit Formular-Sperre („E-Mail eingeben, dann Download“), eingebunden per `{mautic type="asset" id=…}`.
- **Fokus-Element:** zeitgesteuerte Aktionsleiste in Mautic, eingebunden per Modul auf allen Seiten.
- **Newsletter:** Anmeldung per Mautic-Formular mit Double-Opt-in, Versand über Mautic.

## 11. Fehlersuche

- **Protokoll**: `administrator/logs/mauticconnect.php`. Fehler stehen immer drin, jeder API-Aufruf mit „Debug-Protokoll“ (Reiter Erweitert). Tokens und Passwörter werden nie protokolliert.
- **Liste leer, neues Formular fehlt**: „Mautic-Cache leeren“ klicken oder Zwischenspeicher-Zeit (Standard 300 s) senken.
- **„API authorization denied“**: API in Mautic nicht aktiviert, falsche Zugangsdaten oder Protokoll OAuth 1 gewählt.
- **„Autorisierung abgelaufen“** (Authorization Code): erneut „Mit Mautic verbinden“ klicken, Planer-Aufgabe „Verbindung aktiv halten“ einrichten.
- **Dynamischer Inhalt erscheint nicht**: Tracking aus oder noch keine Einwilligung; Slot-Name muss mit Mautic übereinstimmen.
- **Mautic nicht erreichbar**: Die Seite lädt weiter. Das Plugin merkt sich den Ausfall 60 Sekunden lang und fragt in dieser Zeit nicht bei jedem Seitenaufruf neu an; Formulare fallen auf den JavaScript-Weg zurück.

## 12. Sicherheit

- Das Plugin öffnet keine neue öffentliche Schnittstelle. Verbinden, Testen und Trennen gehen nur im Backend mit Rechten für Plugins und gültigem Sicherheits-Token; die Rückkehr von Mautic wird über einen Zufallswert (`state`) geprüft.
- Die Auswahl im Editor ist nur für angemeldete Benutzer mit Bearbeitungsrechten sichtbar.
- Client-Secret steht wie bei allen Joomla-Erweiterungen in den Plugin-Einstellungen. Empfehlung: für jede Joomla-Seite eigene API-Zugangsdaten in Mautic anlegen, dann lässt sich ein Zugang einzeln widerrufen.

## 13. Wie getestet wurde

Auf einer frischen Joomla-6.2.2-Installation mit einem nachgebauten Mautic-Server: Installation, Update und Deinstallation des Pakets; beide OAuth2-Verfahren inklusive Token-Erneuerung und abgelaufenem Refresh-Token; alle Shortcodes in Beitrag und Modulen; Editor-Schaltfläche und Auswahlfenster; Benutzer anlegen und löschen; Joomla-Kontaktformular; beide Planer-Aufgaben; Einwilligungslogik des Tracking-Skripts; Verhalten bei ausgefallenem Mautic. Tests gegen ein echtes Mautic 7 stehen noch aus. Rückmeldungen dazu sind willkommen.
