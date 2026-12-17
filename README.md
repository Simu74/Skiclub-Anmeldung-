# Anmeldungsportal JO SCGK – Anmeldung Training & Rennen

Einfache Web-App, mit der Eltern ihre Kinder für Trainings und Rennen anmelden und Leiter daraus Gruppen nach Können bilden. Optimiert fürs Handy.

## Was die App kann

**Eltern** (persönlicher Link, kein Passwort, keine App-Installation)
- Kinder sind vorgewählt, Häkchen setzen und eine Anmeldung pro Familie senden; abmelden oder krankmelden
- Fahrgelegenheit anbieten: Anzahl freie Plätze und Abfahrt/Treffpunkt
- Infos zum Event (formatierter Text) und Anhänge wie die Ausschreibung ansehen
- Notfallnummer und Gesundheitshinweise pflegen (sehen nur Leiter)
- **Mehrere Elternteile pro Familie** (z.B. getrennte Eltern): Jeder Elternteil hat einen eigenen Link für dieselben Kinder. Unter «Eltern» lädt man den anderen Elternteil ein, oder die Leitung erfasst ihn unter Familien.
- Alle Elternteile sehen alle An- und Abmeldungen, mit «angemeldet von …»
- Freiwillig «Zuständig in dieser Woche»: Die Erinnerung vor dem Anmeldeschluss geht dann an diesen Elternteil
- Info per E-Mail, wenn ein anderer Elternteil an- oder abmeldet (abschaltbar)
- Abmelden auf dem Gerät (z.B. geteiltes Handy)

**Leiter**
- Sieht freigeschaltete Events, Anmeldungen und Gruppeneinteilungen
- Trägt sich im **Leiterplan** für die ganze Saison ein («Ich leite» / «Kann nicht»), jederzeit änderbar
- Erfasst vor Ort die Präsenz (nach Gruppen sortiert)
- Gibt Rückmeldungen zu Kindern: neue Stufe vorschlagen, Verletzung, Notiz

**Hauptleiter** (alles vom Leiter, zusätzlich)
- Events aus Vorlagen erstellen, als Entwurf vorbereiten, freischalten, absagen
- Kategorien erstellen und umbenennen, Vorlagen erstellen, umbenennen und bearbeiten
- Infotext mit Formatierung (*fett*, _kursiv_, Aufzählungen, Links) und Anhänge (PDF, Bilder, Word, Excel, max. 10 MB)
- Saison vorbereiten: Termine als Serie aus einer Vorlage erstellen (Entwürfe), damit sich die Leiter früh eintragen können
- Leiterplan: sieht pro Event eingetragene / benötigte Leiter (Bedarf aus Anmeldungen, Gruppen oder fix), ergänzt oder streicht Leiter, «Leiter gesucht» per WhatsApp
- Gruppen automatisch nach Stufe einteilen (eingetragene Leiter werden den Gruppen automatisch zugeteilt), Kinder verschieben, Leiter ändern
- Pro Familie mehrere Elternteile mit eigenem Link, zwei bestehende Familien verknüpfen (gleichnamige Kinder werden zusammengeführt)
- Familien ohne Antwort per WhatsApp (an den zuständigen Elternteil) oder gesammelt per E-Mail erinnern
- Familien und Kinder erfassen (übersichtliche Liste mit Suche, Details zum Aufklappen), Stufe setzen, Rückmeldungen der Leiter übernehmen
- Excel-Export und -Import für Familien/Kinder und den Leiterplan (mit Vorschau vor dem Übernehmen; ohne PHP-Erweiterung «zip» als CSV)
- WhatsApp-Vorlagen: Einladung (inkl. Infotext), Erinnerung, Gruppenliste, Indoor, Findet statt, Absage

**Alle Leiter** können ihren Leiterplan für die ganze Saison drucken oder als PDF speichern (alle Termine, nur eigene Einsätze oder Gesamtplan).

**Admin** (alles, zusätzlich)
- Team verwalten: Personen hinzufügen, Rollen vergeben, Passwörter zurücksetzen, «Zugang senden» (Link, Benutzername und neues Initialpasswort per WhatsApp oder E-Mail, Versand von Hand)
- Teilnahmestatistik pro Saison und Kategorie mit Export (pro Kind, pro Event, Anwesenheitsliste für J+S)
- Events endgültig löschen

Jede Rolle sieht oben, wer angemeldet ist, und kann sich dort abmelden (wichtig beim Wechsel auf eine andere Person oder Rolle).

Stufen: Blau 1–2, Rot 3–4, Schwarz 5. Rennkategorien (U11–U21) werden aus dem Jahrgang berechnet.

## Version 2.0 (Release-Kandidat 2.0.0-rc.1)

Die aktuelle Version steht für alle Rollen unten auf jeder Seite (z.B. «Version 2.0.0-beta.1»). Bei Fragen an den Support bitte immer angeben.

**Etappe 1 (2.0.0-beta.1)**
- Reiter Hauptleiter: Events, Plan, Einstellungen. Admin: Saisonplanung, Einstellungen, Statistik (der Admin erstellt und plant keine Events). Die bisherige Saisonplanung ist neu ein eigenes Modul des Admins (Familien, Leiterplanung, Vorlagen & Kategorien, Kommunikation). Hauptleiter erreichen Familien, Vorlagen, Team und Excel unter «Einstellungen».
- Neues Event aus Vorlage (nach Kategorie gruppiert) oder leer, «Speichern & freigeben», mehrere Events als Serie direkt unter Events. Hauptleiter können Events freigeben, zurückziehen & bearbeiten, absagen und löschen.
- Vorlagen aus «Treffpunkte und Zeiten»: Elsigenalp, Metsch, Kiental, Faltschen, Tschentenalp, je Mittwoch und Samstag.
- Treffpunkt und Trainingsende/Abholen als eigene Felder bei Event und Vorlage, für Eltern und in den WhatsApp-Texten sichtbar.
- Kind «verletzt» melden (Eltern unter «Meine Kinder» oder Leitung bei den Familien), optional mit Datum: gilt bei allen Events als abgemeldet, bis es wieder gesund gemeldet wird.
- Rennkategorien nach Swiss-Ski-Tabelle (U11 bis U21), vom Admin änderbar. Alter = Startjahr der Saison minus Jahrgang.
- Klub-Logo als Symbol auf dem Home-Bildschirm (iPhone/Android). Der Admin kann unter «Einstellungen» ein anderes Logo hochladen.

**Etappe 2 (2.0.0-beta.2): Ablauf Hauptleiter**
- Freigeben: Eltern und Leiter sehen beim nächsten Öffnen ein Hinweis-Fenster «Neues Event». Die WhatsApp-Einladung ist vorbereitet (Versand per Knopf, keine automatische WhatsApp).
- Unter «Events» eine Liste «Zu erledigen»: Erinnerung fällig, Präsenz fehlt, Event abschliessen.
- Erinnerung: einstellbar wie viele Stunden vor Anmeldeschluss, automatisch per E-Mail an Familien ohne Antwort (abschaltbar), für die anderen WhatsApp-Knöpfe.
- Abschluss (neuer Reiter beim Event): Präsenzliste mit anwesenden, kranken und verletzten Kindern und den Leitern, Prüfung ob alle Gruppen die Präsenz gemeldet haben (WhatsApp-Erinnerung an den Leiter), Versand per E-Mail automatisch X Stunden nach Trainingsende an einstellbare Adressen, «Event abschliessen».
- Neue WhatsApp-Vorlagen «Änderung Ort/Zeit» und «An Leiter».

**Etappe 3: Saisonplanung (Admin)**
1. *Familien:* Erfassungslink für neue Familien (einmalig oder mehrfach, per WhatsApp oder E-Mail senden). Die Eltern erfassen Familie, Elternteile, Kinder und die Angaben selbst und bekommen danach ihren persönlichen Link. Die Angaben (z.B. AHV-Nummer, Krankenkasse) legt der Admin unter «Angaben» frei fest (Text, Datum, Auswahl, Ja/Nein, Pflichtfeld). Eltern können sie später auf ihrer Seite ändern; sichtbar für Hauptleiter und Admin, auch im Excel-Export.
2. *Leiterplanung:* Jeder Leiter hat einen persönlichen Kalender-Link (ohne Login) und markiert die Tage, an denen er verfügbar ist. In der Leiterplanung und bei den Gruppen stehen zuerst nur die verfügbaren Leiter zur Auswahl.
3. *Event-Vorlagen, Kategorien und Rennkategorien* wie in Etappe 1.
4. *Kommunikation:* WhatsApp- und E-Mail-Vorlagen mit Platzhaltern ({titel}, {datum}, {treffpunkt}, {liste_anmeldungen} …) erstellen, bearbeiten, löschen. Empfängergruppen: Eltern, Leiter, Ganzes Team (automatisch) und eigene Gruppen mit E-Mail-Adressen und WhatsApp-Gruppenlink. Beim Event unter «Kommunikation»: WhatsApp-Text an eine Gruppe, E-Mails wie Rennanmeldung an den Veranstalter.

### Geplante Aufgabe (Cron) bei alwaysdata
Damit Erinnerungen und Präsenzlisten pünktlich verschickt werden: als Admin unter **Einstellungen › Geplante Aufgabe** die Adresse kopieren (enthält einen geheimen Schlüssel). Bei alwaysdata unter **Erweitert › Geplante Aufgaben › Hinzufügen** den Typ «URL aufrufen» wählen, die Adresse einfügen und «alle 15 Minuten» einstellen. Ohne geplante Aufgabe prüft die App beim Öffnen einer Seite (höchstens alle 10 Minuten).

### Push-Mitteilungen (ab 2.0.0-rc.5)
Wird ein Event zum ersten Mal freigegeben, bekommen Eltern (und Leiter) mit eingeschalteten Mitteilungen eine Meldung auf dem Handy; das Logo auf dem Home-Bildschirm zeigt die Zahl der noch nicht beantworteten Events. Eltern schalten es auf der Startseite oder unter «Eltern» mit «Mitteilungen erlauben» ein, Leiter unter «Einstellungen». Auf dem iPhone geht das nur in der App auf dem Home-Bildschirm (ab iOS 16.4). Kostenlos, ohne Zusatzdienst: der Schlüssel wird beim ersten Gebrauch in `data/vapid.json` erzeugt (nie löschen, sonst müssen alle neu einschalten). Braucht PHP mit openssl und curl und HTTPS.

### Anleitungen (ab 2.0.0-rc.20)
Unten auf jeder Seite steht unter der Versionsnummer der Link «📖 Anleitung für …» zur passenden Anleitung der Rolle (Eltern, Leiter, Hauptleiter, Admin). Die PDFs liegen in `assets/anleitung/` und zeigen nur erfundene Testdaten. Die Anleitungen werden bei jeder Änderung an der App im selben PR nachgeführt (Stand 2.0.0-rc.22, inkl. «Zugang senden» für Leiter in der Admin-Anleitung). Auf der Login-Seite erscheint kein Link, im persönlichen Kalender-Link der Leiter die Leiter-Anleitung.

## Installation auf dem Webhosting

Voraussetzung: PHP 8.1 oder neuer mit SQLite (bei Hostpoint, cyon, Infomaniak usw. Standard). Eine MySQL-Datenbank ist nicht nötig.

1. Alle Dateien per FTP in einen Ordner des Webhostings hochladen, z.B. auf eine Subdomain `anmeldung.skiklub-xy.ch`.
2. Prüfen, dass der Ordner `data/` beschreibbar ist (Rechte 750 oder 755). Dort legt die App die Datenbank an.
3. Im Browser `https://…/admin/` öffnen. Beim ersten Mal erscheint «Admin anlegen». Name, Benutzername und Passwort eingeben.
4. Unter **Team** die Hauptleiter und Leiter mit ihrer Rolle erfassen, unter **Familien** die Familien mit Kindern. Danach jeder Familie den Link per WhatsApp senden und unter **Team › Zugang senden** jedem Leiter und Hauptleiter seinen Zugang schicken.
5. Unter **Events** das erste Training aus einer Vorlage erstellen und freischalten.

HTTPS (SSL-Zertifikat) im Hosting-Panel einschalten, das ist bei den meisten Anbietern gratis.

Optional: `config.sample.php` als `config.php` kopieren, um den Klubnamen zu ändern oder die Datenbank ausserhalb des Web-Ordners abzulegen (empfohlen, falls das Hosting das erlaubt).

## Sicherheit und Datenschutz

- Die Datenbank (`data/skiklub.sqlite`) enthält Kinderdaten. Sie ist per `.htaccess` gesperrt und wird nie ins Repository übernommen.
- Bitte regelmässig eine Kopie von `data/skiklub.sqlite` herunterladen (Backup).
- Eltern sehen nur ihre eigenen Kinder. Gesundheitsangaben sehen nur eingeloggte Leiter.
- Wurde ein Familienlink weitergegeben, unter **Familien** einen neuen Link erstellen.
- Keine externen Schriften, Tracker oder Cookies von Drittanbietern.
- Ausgetretene Kinder auf «inaktiv» setzen oder die Familie löschen.

## Update

Neue Version per FTP hochladen und dabei den Ordner `data/` und eine eventuelle `config.php` **nicht** überschreiben. Datenbank-Änderungen macht die App beim nächsten Aufruf selbst.

Beim Update auf die Version mit Rollen werden bestehende Admins zu **Admin** und alle anderen Leiter zu **Hauptleiter**, damit niemand Rechte verliert. Danach unter **Team** die Rollen anpassen.

Der Name der App steht in `config.php` unter `site_name`. Steht dort noch der alte Name «Skiklub Nachwuchs», zeigt die App automatisch «Anmeldungsportal JO SCGK».

Beim Update auf die Version mit mehreren Elternteilen wird aus jeder Familie ein erster Elternteil mit dem bisherigen Link und der bisherigen Handynummer. Alle verschickten Links funktionieren weiter. E-Mails verschickt die App mit der PHP-Funktion `mail()` (bei alwaysdata vorhanden); Absender und Ausschalten in `config.php` (siehe `config.sample.php`).

Anhänge liegen in `data/uploads/` und sind wie die Datenbank vor direktem Zugriff geschützt. Erlaubt das Hosting kleinere Uploads als 10 MB, gilt dessen Grenze (`upload_max_filesize` in den PHP-Einstellungen).

## Lokal ausprobieren

```
php -S localhost:8000
```
Dann `http://localhost:8000/admin/` öffnen.
