# LoxBerry-Plugin: Bewässerung vorausschauend

Gießen nach **Wasserbilanz** statt nach Zeitplan. Das Plugin rechnet nach dem
Standardverfahren **FAO-56**, wie viel Wasser der Boden je Zone verloren hat,
zieht den erwarteten Regen der nächsten Tage ab und sagt Loxone, wie viele
Durchläufe heute Nacht nötig sind.

> **Fassung 0.9.67 — ungeprüft im Betrieb.** Die Rechnung selbst ist gegen das
> veröffentlichte Rechenbeispiel aus FAO-56 geprüft; ob die Messwertzuordnung
> zu Ihrer Wetterstation passt, zeigt erst der Betrieb. Diese Angabe stand bis
> 0.9.6 auf „0.9.0“ und bis 0.9.18 auf „0.9.7“ — sechs
> und dann elf Fassungen lang. Sie gehört zu den vier Stellen, die
> `Werkzeuge/fassung_setzen.py` mitzieht.

## Neu in 0.9.67

- **Neuer Reiter „Schaubild“:** Er zeigt je Zone den Füllstand des Bodens mit der Schwelle, ab der gegossen wird, den Gießplan der Nacht als Zeitleiste und Verdunstung und Regen der letzten 30 Tage. Pause, „jetzt rechnen“ und die Ventile von GARDENA-Zonen lassen sich dort bedienen; Schalten ist ab Werk aus, die vorhandenen Freigaben und Sperren gelten weiter. Der Probelauf nennt Thema und Wert für Loxone und sagt, was den Befehl gerade aufhielte; die letzten 20 Befehle stehen darunter.
- **Berichtigt:** Die Testzeile „Führen Dienst und Oberfläche dieselben Vorgaben?“ war rot, weil der Dienst den Namen `meldung` nicht kannte.
- Beschriftungen sind mit ihrem Eingabefeld verbunden: Ein Klick auf den Text setzt den Cursor in das Feld, und ein Vorleseprogramm nennt es.
- Kommt ein Eingabewert als Liste statt als Text, antwortet das Plugin mit „400“ und einer Erklärung statt mit einer PHP-Meldung.
- Reiter *Test*: Ist ein Eintrag der Sprachausgabe ungültig, nennt die Prüfzeile ihn samt Grund. Bisher stand dort nur, dass die Ansage aus ist.

## Neu in 0.9.66

- **Behoben – Reihenfolge der Befehle:** Warteten mehrere Befehle gleichzeitig, arbeitete der Dienst sie in zufälliger Reihenfolge ab; aus „aus“ und dann „ein“ konnte „aus“ als letzter Befehl werden. Jetzt gilt die Reihenfolge, in der sie kamen.

## Neu in 0.9.65

- Gemeinsames Sprachmodul 1.5.1 (Beitrag von Liver64, AWM-Abfuhr PR #4): Ist das Plugin Sonos4Lox auf demselben LoxBerry installiert und sind dort Zonen eingerichtet, wird die Sonos-Zone (Sprachausgabe und weitere Ausgabeziele) aus einer Liste gewählt statt von Hand eingetippt. Ohne Sonos4Lox bleibt das Eingabefeld. Ein gespeicherter Zonenname, den Sonos4Lox nicht mehr kennt, bleibt erhalten und wählbar.
- Interne Verweise in Kommentaren vereinheitlicht; am Verhalten ändert sich nichts.

## Neu in 0.9.63

- **Themen-Präfix auf einem gemeinsamen Bereich (Entscheidung des Hausherrn 23.11.2026 „Nur gemeinsame Bereiche“):** Ein MQTT-Präfix, das einer der gemeinsamen Bereiche unter `haus/` ist oder darin beginnt (`haus/<bereich>` bzw. `haus/<bereich>/…` für abfahrt, abfuhr, alarm, ansage, anwesenheit, energie, fahrzeug, kalender, klima, pv, raumklima, sonne, speicher, strompreis, szene, tag, tuer, usv, wetter), weisen Speichern im Reiter *MQTT* und das Zurückspielen einer Sicherung jetzt mit Namen ab: Dort liefern die Plugins einander Zustände ohne eigenes Präfix. `haus` allein und andere Präfixe unter `haus/` (etwa `haus/fenster`) bleiben erlaubt; Groß und Klein zählen wie bei MQTT. Ist ein solches Präfix schon gespeichert, ändert sich am Betrieb nichts – das Plugin sendet weiter darunter, nennt es einmal im Protokoll, und der Reiter *Test* zeigt die Zeile „Liegt das Themen-Präfix außerhalb der gemeinsamen Bereiche unter haus/?“ rot. Liste und Texte kommen aus dem gemeinsamen Modul `haus_bereiche.php` bzw. `haus_bereiche.py` im Dienst.
- **Statusmeldungen an SignalBot (Auftrag des Hausherrn 23.11.2026):** Im Reiter *Einstellungen* steht unter den Sprachansagen der neue Block „Meldungen an SignalBot“, ab Werk aus. Eingeschaltet schickt das Plugin dieselben Anlässe, die es ansagen kann – je Anlass eigener Haken, auch ohne eingerichtete Ansage – als Nachricht über MQTT an das Plugin SignalBot (Thema `haus/meldung/<ordner>`, nie retained; SignalBot ab 0.9.44 mit „Meldungen unter haus/meldung annehmen“ und diesem Ordner unter „Meldungen anderer Plugins annehmen von“). Dieselbe Meldung frühestens wieder nach der eingestellten Sperre (Vorgabe 60 Minuten), „wieder da“ nur nach einer gemeldeten Störung, höchstens 10 Nachrichten je Stunde, darüber eine Sammelzeile; die Nachtruhe stellt SignalBot. Ein Text, der wie ein Zugangsdatum aussieht, geht nicht hinaus. Der Knopf „Testmeldung senden“ prüft den Weg mit Quittung, die Zeile darunter nennt die letzte. Gemeinsames Modul `meldung.php`, Texte im Abschnitt `[SIGNALMELDUNG]`.
- Gemeinsames Sicherungsmodul auf 1.3.0 nachgezogen (Einheitlichkeit, wie in der Welle Lade-Beanstandungen); am Verhalten von „Einstellungen sichern“ und „Einstellungen zurückspielen“ ändert sich nichts.

## Neu in 0.9.62

- Gemeinsames Sprachmodul 1.5.0 (Entscheidung des Hausherrn 22.11.2026): Die Nachtruhe der Ansagen kann an Nicht-Schultagen (Samstag, Sonntag, Feiertage, Ferien) später enden. Neues Feld „Nachtruhe an Nicht-Schultagen bis“ bei „Wann gesprochen wird“, ab Werk leer: Dann gilt die Zeit, die im Plugin Ferien und Feiertage eingestellt ist (MQTT-Thema `haus/ansage/nachtruhe_frei_bis`); ohne sie endet die Nachtruhe wie an Schultagen. Ob heute ein Schultag ist, sagt `haus/kalender/heute/frei` (nur bei `haus/kalender/datum` = heute); ohne diese Aussage zählen nur Samstag und Sonntag. Dringende Ansagen übergehen die Nachtruhe wie bisher. Ohne Vorgabe und ohne eigene Zeit ändert sich nichts.
- Reiter Test: neue Zeile zum Ende der Nachtruhe an Nicht-Schultagen (Quelle der Zeit, Art des heutigen Tages).
- Die Ansage einer Sperre (Frost, Sturm, Wasservorrat) wartet an Nicht-Schultagen bis zum späteren Ende der Nachtruhe; der Dienst fragt wie bisher im nächsten Rechengang wieder.

## Neu in 0.9.61

- Die Kopfzeile zeigt jetzt die installierte Fassung, einheitlich in allen Plugins.

## Neu in 0.9.60

- **Behoben – Takt lief während des Updates:** Während einer Aktualisierung ruht jetzt der Minutentakt, bevor irgendetwas angelegt wird. Bis 0.9.59 lief er in der Lücke zwischen dem Löschen der alten Fassung und `postinstall.sh` und legte im Datenordner `befehle/` neu an. Ist die Marke eine Stunde oder älter, liegt sie in der Zukunft oder enthält sie keine Unixzeit, gilt sie nicht, damit eine abgebrochene Aktualisierung den Takt nicht dauerhaft stilllegt. Alle Plugins dieser Reihe fragen die Marke mit demselben Block ab. Es wirkt schon beim Update auf diese Fassung, denn der Installer legt die Takte der neuen Fassung vor der Lücke an, und das `preupgrade.sh` der neuen Fassung legt die Marke an. Gemessen in einer Nachstellung des Update-Ablaufs auf dem Arbeitsrechner (WSL); am Gerät nicht gemessen.
- **Geändert – Befehlsbrücke 1.0.3:** Während einer Aktualisierung legen Wächter und Start der Befehlsbrücke nichts mehr an. Bis 1.0.2 entstanden in der Lücke `befehle/`, die Optionsdateien und die Sperrdatei, bevor die Marke den Start abwies. Gemessen in einer Nachstellung auf dem Arbeitsrechner (WSL); am Gerät nicht gemessen.
- **Gemeinsames Sprachmodul 1.4.4:** Das Modul bringt einen gemeinsamen Weg mit, die Einstellungen der Sprachausgabe in der Konfiguration zu prüfen: unbekannte Einträge verwerfen, jeden ungültigen Eintrag einzeln nennen und alles mit denselben Sätzen melden. Dieses Plugin ruft diesen Weg nicht auf; an seinem Verhalten ändert sich dadurch nichts. Gemessen auf dem Arbeitsrechner: Abschrift byte-gleich mit der Stammfassung 1.4.4, Abschnitt [ANSAGE] der Sprachdateien um die drei Sätze dieses Wegs ergänzt und gleich der Textdatei 1.4.4 (317 Schlüssel), Syntax unter PHP 7.4 und 8.4; am Gerät nicht gemessen.

## Neu in 0.9.59

- **Einstellungen sichern und zurückspielen mit dem gemeinsamen Sicherungsmodul 1.2.11 statt 1.2.9:** Neu in 1.2.10 ist, dass ein leerer Wert auch in einem Teil der Sicherung, der nur aus einem einzelnen Wert besteht (etwa einem Zugangsschlüssel in einer eigenen Datei), einen gesetzten Wert nicht mehr überschreibt; er bleibt stehen und wird in der Meldung genannt. Dieses Plugin führt keinen solchen Teil; an seinem Verhalten ändert sich dadurch nichts. Gemessen mit dem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4 (3 Vorfassungen zurückgespielt). Am Gerät nicht gemessen.
- **Sicherungsmodul 1.2.11:** Wandelt ein Plugin beim Zurückspielen eine Sicherung aus einer Textdatei um, sagt die Meldung das jetzt mit einem gemeinsamen Satz, und Mängel darin werden in allen Plugins mit denselben Bezeichnungen genannt. Dieses Plugin wandelt keine Textdateien um; an seinem Verhalten ändert sich dadurch nichts. Gemessen mit dem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4. Am Gerät nicht gemessen.

## Neu in 0.9.58

- **Einstellungen sichern und zurückspielen mit dem gemeinsamen Sicherungsmodul 1.2.9 statt 1.2.6:** Die übrigen Neuerungen der Modulfassungen bis 1.2.9 betreffen Fähigkeiten, die dieses Plugin nicht nutzt; an ihm ändert sich dadurch nichts.
- Sicherungen der früheren Fassungen werden weiter angenommen wie bisher; gemessen mit dem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4, der über einen Webserver die echten Knöpfe drückt und 3 Vorfassungen zurückspielt. Am Gerät nicht gemessen.

## Neu in 0.9.57

- **„Einstellungen sichern“ und „Zurückspielen“ laufen über das gemeinsame Sicherungsmodul** (Fassung 1.2.6), wie in den übrigen Plugins dieses Autors. Was sich ändert:
  - **Haken vor dem Zurückspielen:** Der Knopf *Zurückspielen* wirkt nur, wenn der Haken unmittelbar davor gesetzt ist. Ohne Haken wird die Datei nicht gelesen und nichts geändert; die Meldung sagt es.
  - **Neue Form der Datei:** Der Kopf trägt `_hinweis`, `_plugin` = `LoxBerry-Plugin-Bewaesserung`, `_fassung` und `_stand`; die Einstellungen stehen oben in der Datei statt unter `config`, daneben wie bisher `zonen` und `quellen`. Inhalt wie bisher: alle Einstellungen samt Aktionstoken, die Zonen samt Becherprobe und die Quellenzuordnung; das Ventil-Token für GARDENA und die Sprechtoken stehen nie darin. Die Datei bitte wie ein Passwort behandeln. Eine Datei eines anderen Plugins wird als Ganzes abgewiesen.
  - **Ältere Sicherungen werden angenommen:** Eine Sicherung aus 0.9.22 bis 0.9.56 (ohne `_plugin`, Einstellungen unter `config`) erkennt das Plugin an ihrem Kopf und spielt sie zurück; die Meldung sagt „ältere Sicherung erkannt“. Einstellungen, die die Fassung der Datei noch nicht kannte, behalten ihren geltenden Wert, und die Meldung nennt sie. Bisher wies 0.9.56 jede Sicherung aus 0.9.22 bis 0.9.48 ab, weil ihr später hinzugekommene Einstellungen fehlten; gemessen mit den Sicherungen aller 42 Fassungen 0.9.16 bis 0.9.57: bisher 9 angenommen, jetzt 36. Sechs spätere Einstellungen (*Befehle über MQTT annehmen*, Ventilbefehl samt Höchstdauer und die drei Angaben zum Wasservorrat) fielen bisher still auf die Werkseinstellung, wenn sie in der Datei fehlten; jetzt behalten sie den geltenden Wert und werden genannt.
  - **Sicherungen ohne Kopf** (0.9.16 bis 0.9.21) werden abgewiesen, wie in allen Plugins dieses Autors. Auch bisher ließen sie sich nicht zurückspielen.
  - **Unbekannte Einstellung in der Datei:** wird verworfen und mit Namen genannt; der Rest wird zurückgespielt. Bisher wies sie die ganze Datei ab.
  - **Unbekannte Einstellung in der geltenden Konfiguration** (etwa von Hand eingetragen): fällt beim Zurückspielen weg und wird mit Namen genannt, nie mit Wert. Bisher fiel sie still weg.
  - **Leerer Wert in der Datei:** überschreibt keine bestehende Einstellung; sie bleibt und wird genannt. Bisher galt das nur für das Aktionstoken.
  - **Wie bisher:** Jeder Wert wird mit denselben Grenzen wie im Formular geprüft; eine Datei mit Ventil-Token oder Sprechtoken wird abgewiesen, die gespeicherten bleiben; ist ein Wert unzulässig, ändert sich nichts, auch nicht an Zonen und Quellenzuordnung, und die Meldung nennt alle Beanstandungen. Fehlen `zonen` oder `quellen` in der Datei, bleiben die gespeicherten. „Einstellungen sichern“ warnt am Knopf, wenn das eigene Zurückspielen einen gespeicherten Wert abweisen würde.
  - **Zurück auf eine ältere Fassung:** Eine mit 0.9.57 erstellte Sicherung lässt sich in 0.9.56 und älter nicht zurückspielen (gemessen).
- **Vorgaben:** `ansage_regeln` („Wann gesprochen wird“) und `ansage_token_herkunft`, die die Sprachausgabe seit 0.9.46 in `bewaesserung.json` schreibt, stehen jetzt in den Vorgaben von Oberfläche und Dienst. Fehlen sie in Ihrer Konfiguration, trägt der Dienst sie beim nächsten Start einmal ein (Regeln ab Werk, leerer Vermerk); was gesprochen wird, ändert sich dadurch nicht.
- **Konfiguration vervollständigen:** Die Protokollzeile beim Dienststart nennt jetzt auch Einstellungen, die das Plugin nicht kennt, mit Namen und ohne Wert; sie bleiben stehen. Fehlt nichts, steht die Zeile nur, wenn es solche Einstellungen gibt. Der Reiter *Test* misst das in einer neuen Zeile an einer Probedatei im temporären Ordner; die echte Konfiguration bleibt dabei unberührt.
- **Update:** Der ganze Datenordner wird über das Update getragen (gemeinsamer Baustein `upgrade_daten.sh`). Bisher überstanden nur Verlauf, Tageswerte, Nachtplan und Zustand ein Update; jetzt auch Abbild, Pause, Rückmeldungen, Wasservorrat und die übrigen Dateien. Den Ordner `befehle/` der Befehlsbrücke nimmt das Update bewusst nicht mit, denn darin steht das Kennwort des Brokers; die Brücke legt ihn beim Start nach dem Update selbst neu an.
- **Dokumentation:** `plugin.cfg` nennt die Adresse des Repositorys (`WEBSITE`); LoxBerry zeigt sie bei der Installation als Knopf „Dokumentation“.
- Gemessen auf dem Arbeitsrechner unter PHP 7.4 und 8.4 und in einer nachgestellten Aktualisierung (WSL); am Gerät ist es noch nicht gemessen.

## Neu in 0.9.56

- **Konfiguration wird nach einem Update vervollständigt:** Fehlen in `bewaesserung.json` Einstellungen, die eine neuere Fassung mitbringt, trägt der Dienst sie beim Start jetzt einmal in die Datei ein, bevor er die Konfiguration zum ersten Mal liest. Geschrieben wird über das neue Kommandozeilenstück `bin/bw_vervollstaendigen.php` und damit über die Bibliothek der Oberfläche (`bw_config_vervollstaendigen()` in `webfrontend/html/bw_lib.php`), mit denselben Rechten (0600) und derselben Zweitschrift wie beim Speichern im Formular; die Abodatei des MQTT-Gateways wird dabei nicht angefasst. Das Protokoll `bewaesserung.log` nennt die ergänzten Namen in einer Zeile, keine Werte. Bisher ergänzten Oberfläche und Dienst fehlende Einstellungen nur beim Lesen; in die Datei kamen sie erst beim nächsten Speichern im Formular.
- Geschrieben werden die Werte aus der Datei, wie sie dort stehen (auch ein leeres Objekt `{}` bleibt eines), plus die fehlenden Vorgaben; Schlüssel, die das Plugin nicht kennt, bleiben stehen. Was Oberfläche und Dienst aus der Konfiguration lesen, ändert sich dadurch nicht. Nicht angefasst werden eine fehlende oder unlesbare `bewaesserung.json`, eine ohne Aktionstoken und jede Datei während einer Aktualisierung.
- Gemessen im Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4, einschließlich eines Aufrufs der Startfunktion des Dienstes in einem nachgebildeten LoxBerry-Baum; am Gerät ist es noch nicht gemessen.

## Neu in 0.9.55

- **Ansage-Brücke des Dienstes:** `bin/bw_ansage.php` nimmt eine LoxBerry-Wurzel nur noch an, wenn dort `config/plugins`, `data/plugins` und `config/system/general.json` liegen – für `LBHOMEDIR` ebenso wie für die Orte, an denen es die Bibliothek der Anlage sucht (installiert, drei Ebenen über dem eigenen Ablageort). Ein Ort ohne solche Wurzel wird übersprungen; findet sich weder eine Wurzel noch die Bibliothek im eigenen entpackten Archiv, antwortet die Brücke mit `KENNUNG=WURZEL` und Rückgabewert 1. Aus einem entpackten Archiv lädt sie ihre mitgelieferte Bibliothek wie bisher.
- **Wurzel für Meldungen und Pfade:** `bin/bw_notify.php` und `bw_lbhome()` in `webfrontend/html/bw_lib.php` nehmen `LBHOMEDIR` ebenfalls nur noch mit `config/plugins`, `data/plugins` und `config/system/general.json` an; sonst suchen sie die Wurzel wie bisher vom eigenen Ablageort aus.
- **Gemeinsames Sprachmodul 1.4.3:** Als LoxBerry-Wurzel aus `LBHOMEDIR` gilt für die Sprachausgabe nur noch ein Ordner mit `config/plugins`, `data/plugins` und `config/system/general.json`; bis 1.4.2 genügte `config/system`, und ein Prüfstand oder Rest mit diesem Ordner wurde wie ein LoxBerry gelesen. Auf einem LoxBerry ändert sich nichts.

## Neu in 0.9.54

- Gemeinsames Sprachmodul 1.4.2: Wird eine Ansage bewusst nicht gesprochen (gerade eben schon gesagt, gesperrt oder Ruhezeit), steht das im Protokoll jetzt so – und nicht mehr als Fehler.

## Neu in 0.9.53

- **Wasservorrat: wer am Vertrocknen ist, geht vor.** Bisher teilte das Plugin knappes Zisternenwasser starr nach Wichtigkeit zu (Gemüse vor Sträuchern vor Rasen). Stand das Gemüse kaum unter Stress und der Rasen kurz vor dem Welkepunkt, bekam das Gemüse alles und der Rasen vertrocknete. Jetzt gilt:
  1. **Zuerst Zonen am Vertrocknen** – deren Wurzelzone zu 80 Prozent oder mehr erschöpft ist (FAO-56: Dr/TAW ≥ 0,8). Untereinander die trockenste zuerst. Die Schwelle liegt immer über dem Gießauslöser (RAW = p · TAW, p höchstens 0,8), trifft also nur Zonen, die ohnehin Wasser verlangen.
  2. **Danach nach Wichtigkeit** 1, 2, 3 – bei gleicher Wichtigkeit die gestresstere zuerst (Dr/RAW). Die Wichtigkeit entscheidet also nur, solange keine Zone am Vertrocknen ist.
  3. **Teilgabe statt Ausfall:** Reicht der Rest nicht für die volle Menge der nächsten Zone, aber für mindestens die Hälfte (und mindestens 30 Sekunden Ventilzeit je Durchlauf), bekommt sie diesen Teil – die Ventilzeit `<zone>/sekunden` wird entsprechend gekürzt. Darunter setzt sie eine Nacht aus. **Ausnahme Zone am Vertrocknen:** sie bekommt den Rest auch unter der Hälfte, solange er für mindestens 30 Sekunden je Durchlauf reicht; erst darunter setzt auch sie aus und der Rest bleibt im Vorrat. Grund im Plan: `zisterne_gekuerzt` (werden zugleich Zonen ausgelassen, bleibt es bei `zisterne_knapp`). Plan, Reiter *Zonen*, Protokoll, Meldung und Ansage nennen gekürzte Zonen und Zonen am Vertrocknen.
  4. **Verbucht wird, was wirklich gegossen wurde** – die Rückmeldung aus Loxone bzw. die gemessene Öffnungszeit eines GARDENA-Ventils, nie die geplante Menge. Die Wasserbilanz von morgen rechnet also mit der Teilgabe.
- **Rückmeldung „als Durchläufe“ bucht jetzt richtig:** Ein gemeldeter Durchlauf zählt mit der Ventilzeit, die das Plugin zuletzt als `<zone>/sekunden` gesendet hat (festgehaltener Nachtplan, sonst der Plan), nicht mehr mit der eingestellten Zonendauer. Bisher wurde zu viel oder zu wenig gebucht, sobald die Ventilzeit von der Zonendauer abwich – also seit 0.9.7 fast immer, und erst recht bei einer Teilgabe (300 s gelaufen bei 600 s Zonendauer: jetzt 0,75 statt 1,5 mm bei 12 mm/h). Voraussetzung wie im Musterprojekt: Tv der Zone kommt aus `<zone>/sekunden`. Rückmeldung in Minuten oder mm und GARDENA-Ventile buchen unverändert.
- **Bewusst nicht gebaut:** das Wasser anteilig auf alle durstigen Zonen zu verteilen. Viele flache Gaben benetzen nur die obere Bodenschicht, verdunsten zum großen Teil und ziehen die Wurzeln nach oben; wenige volle Gaben erreichen die Wurzelzone. Deshalb bekommen lieber wenige Zonen genug als alle zu wenig.
- **Ohne Füllstand ändert sich nichts.**

## Neu in 0.9.52

- **Pause (neu):** Die Bewässerung lässt sich für 1 bis 60 Nächte anhalten – im Reiter *Einstellungen* (Abschnitt „Pause“) oder aus Loxone mit dem Befehl `publish bewaesserung/befehl/pause 3` (3 Nächte; `0` hebt die Pause auf). Die Pause endet von selbst nach dem Gießfenster der letzten Nacht und gilt auch nach einem Neustart. Über MQTT neu: `pausiert` (0/1), `pause_bis` (Datum, an dem sie endet, „-“ ohne Pause; als einziges Thema zurückbehalten) und `sperrgrund` = `pause`.
- **Jetzt rechnen aus Loxone (neu):** `publish bewaesserung/befehl/rechnen 1` rechnet den Plan sofort neu, statt auf den nächsten Takt zu warten. Läuft der Dienst nicht, wird der Befehl mit `DIENST_STEHT` abgelehnt.
- **Ventil von Hand öffnen (neu, ab Werk AUS):** `publish bewaesserung/befehl/ventil/<zone> 10` öffnet das Ventil einer **GARDENA-Zone** 10 Minuten lang; `0` schließt es wieder. Dafür braucht es im Reiter *MQTT* den Haken „Ventil aus Loxone/MQTT öffnen erlauben“ und eine Höchstdauer je Befehl (ab Werk 30 Minuten, längere Befehle werden abgelehnt). Zonen, die über Loxone gießen, werden abgelehnt – deren Ventile öffnen Sie in Loxone. Frost- und Sturmsperre und ein Wasservorrat an der Reserve gelten auch hier; jeder Befehl steht im Protokoll. Erst einschalten, wenn die Ventile am Gerät getestet sind.
- **Wenn das Wasser knapp ist (neu):** Wer aus Zisterne oder Tank gießt, trägt im Reiter *Quellen* in der Zeile „zisterne“ ein, woher der Füllstand kommt, und im Reiter *Einstellungen* (Abschnitt „Wasservorrat“) Einheit, Fassungsvermögen und Reserve (ab Werk 20 Prozent). Reicht der Vorrat für eine Nacht nicht, gießen zuerst die wichtigen Zonen (Reiter *Zonen*: „Wichtigkeit“, automatisch aus der Bepflanzung – Gemüse und Kübel vor Sträuchern vor Rasen); die übrigen setzen eine Nacht aus. Das steht im Plan, im Protokoll, über MQTT als `ausgelassen` und – wenn eingeschaltet – als Meldung und Ansage. Die Wassermenge je Zone kommt aus dem „Durchfluss“ (Liter je Minute) oder aus Becherprobe mal Fläche; fehlt beides, sagt die Oberfläche das. **Ohne Füllstand ändert sich nichts.** Damit Loxone ausgelassene Zonen überspringt, muss Tv der Zone aus `<zone>/sekunden` kommen (wie im Musterprojekt).
- Alle Befehle mit Erklärung und Beispiel stehen im Reiter *Einbindung in Loxone*, Schritt 5; der Reiter *Test* hat drei neue Prüfzeilen (Pause, Zisternenquelle, Ventilbefehl).

## Neu in 0.9.51

- Standort: Unter dem Feld „Breite (Grad, Nord positiv)“ steht ein Link zu einer Karte (mapatlas.eu). Dort die Adresse eingeben und die Zahlen unter „Dezimalgrad“ kopieren. Beide Zahlen dürfen auch zusammen ins Feld „Breite (Grad, Nord positiv)“ kopiert werden („50.123, 8.456“, getrennt durch Komma, Semikolon, Schrägstrich oder Leerzeichen, Dezimalpunkt); das Plugin teilt sie beim Speichern auf, wenn das Feld Längengrad leer ist oder schon die zweite Zahl trägt. Eine einzelne Zahl mit Komma („51,3“) wird nicht aufgeteilt.

## Neu in 0.9.50

- **Möhren und Kohl als eigene Bepflanzung:** mit Wachstumsphasen nach FAO-56 (Tabelle 11 und 12, https://www.fao.org/4/x0490e/x0490e0b.htm): Möhren 150 Tage (30/40/60/20, Aussaat Feb/März, Mittelmeerraum), Kohl 80 Tage (20/30/20/10, Crucifers, April, Mittelmeerraum), Kc 0,7/1,05/0,95. Die Tabelle nennt für andere Sorten und Termine 100 bis 200 bzw. 80 bis 195 Tage und hat keine Zeile für Mitteleuropa. Zr und p aus Tabelle 22 (Möhren 0,75 m/0,35, Kohl 0,65 m/0,45). „Gemüse, kleinwüchsig“ bleibt und rechnet wie bisher; eine Zone mit dieser Bepflanzung ändert sich nicht von selbst.
- **Formular:** Ein beanstandeter Tafel- oder HomePod-Name bleibt zur Korrektur im Feld stehen. Bis 0.9.49 mussten Sie ihn neu eintragen.

## Neu in 0.9.49

- **Update:** Scheitert die Sicherung oder die Marke, bricht das Update ab und die bisherige Fassung bleibt.
- **Ansage bei Frost- oder Sturmsperre (neu, ab Werk an):** Greift eine von Ihnen eingeschaltete Frost- oder Sturmsperre für die kommende Nacht, sagt die Bewässerung das einmal je Nacht und Grund an, zum Beispiel „Achtung, Frostsperre. Die Bewässerung pausiert heute Nacht.“ Nachts schweigt sie: Wird die Sperre in der Nachtruhe erkannt, fällt die Ansage beim ersten Rechengang danach, wenn die Sperre dann noch gilt. Der neue Haken im Abschnitt Sprachausgabe schaltet nur die Ansage ab, nie die Sperre. Regensperre und „Anlage am Limit“ sagen nichts an.
- **Wachstumsphasen nach FAO-56 (neu, freiwillig):** Im Reiter Zonen gibt es für Tomaten und kleinwüchsiges Gemüse (seit 0.9.50 auch Möhren und Kohl) das Feld „Aussaat/Pflanzung“. Mit Datum läuft der Pflanzenbeiwert Kc je Tag durch Anfang, Entwicklung, Mitte und Ende (FAO-56, Tabelle 11 und 12, Gleichung 66), auch rückwirkend in der Wasserbilanz und in der Vorschau. Ohne Datum rechnet die Zone genau wie bisher. Die Tabelle „Stand der Zonen“ zeigt Kc und Phase und sagt, wenn eine Kultur laut Rechnung durch ist. MQTT-Themen ändern sich nicht.
- **Reiter Test:** Ein Klick auf den Reiter zeigt jetzt die Prüfzeilen. Bisher stand dort nur der Hinweissatz, außer die Seite wurde direkt mit `form=test` geöffnet.
- **Zeile „Vorgaben“:** Das rote Kreuz seit 0.9.46 ist weg. Es war ein Fehler der Liste, kein Fehler Ihrer Anlage.
- **Sprechtoken:** Ein von Hand eingetragenes Alexa- oder Google-Token wird nicht mehr vom Token des Nachbar-Plugins überschrieben.
- **Sicherung zurückspielen:** Ungültige Regeln der Sprachausgabe in der Datei werden jetzt gemeldet und die Datei wird abgewiesen, statt sie still zu übergehen.
- **Formular Einstellungen:** Ein beanstandeter Tafelname oder HomePod-Name wird rot markiert, und Ihre übrigen Eingaben bleiben stehen. Den beanstandeten Namen selbst tragen Sie neu ein.
- **Update:** Lässt sich die Marke für die Aktualisierung nicht anlegen, bricht das Update ab und die bisherige Fassung bleibt. Einstellungen gehen dabei nicht verloren.
- **Kleinere Korrekturen:** Selbstprüfung des Endpunkts auf dem eingestellten Webport, Zeitgrenze für `pip`, Rechte vor dem Schreiben der Token, `cron.err` wird bei 256 kB gekürzt, unbekannte Schalter starten den Dienst nicht mehr, der Dienst erbt keine offenen Dateien des Aufrufers, CRLF in der Befehlsvorlage.

## Neu in 0.9.48

- Vor einem Download wird jeder offene Ausgabepuffer geleert: PHP-Warnungen oder Reste landen nicht mehr in der heruntergeladenen Datei.

## Neu in 0.9.47

* **Ansagen auch auf den offenen Dashboard-Tafeln, ab Werk an.** Mit Dashboard ab 0.9.40 und einer offenen Tafel kommt jede Ansage dieses Plugins auch dort an: Gong, Sprache und der Text groß. Ohne Dashboard oder ohne offene Tafel wird das Ziel ohne Fehler übergangen. Ausschalten: Reiter *Einstellungen*, Haken „Auch auf offenen Dashboard-Tafeln ansagen“; ein gespeichertes Aus bleibt. Es gelten dieselben Regeln wie für die Lautsprecher.
* **Gemeinsame Sprachausgabe 1.4.0.** Einstellungen und ein gespeichertes Aus bleiben, wie sie sind; am Gerät ist nichts einzurichten.

## Neu in 0.9.46

**Ab dieser Fassung sind die Sprachansagen ab Werk an, auch nach einem Update, wenn Sie die Ausgabeart nie gespeichert haben.** Eine gespeicherte Einstellung bleibt, wie sie ist, auch „aus“. **Ausschalten:** Reiter *Einstellungen*, Abschnitt Sprachausgabe, Ausgabeart **„aus“** wählen und speichern; das bleibt auch nach jedem weiteren Update aus.

* **Was angesagt wird:** Nachtlauf beendet und Ventil gestört (dringend, also auch nachts), jeder Anlass mit eigenem Haken. Endet der Nachtlauf in der Nachtruhe, entfällt seine Ansage.
* **Wohin:** ab Werk zugleich Loxone Music Server (braucht seine Adresse), Google-Lautsprecher über Chromecast4lox (braucht dort ein Standardgerät oder hier den Namen) und Amazon Echo über Alexa-NG. Ein Ziel, das nicht bereitsteht, wird ohne Fehler übergangen; der Reiter *Test* sagt, was ihm fehlt. Das Sprechtoken der beiden Plugins müssen Sie nicht abschreiben: Es wird übernommen, in der Konfiguration gespeichert und nachgezogen; ein von Hand eingetragenes bleibt.
* **Wann nicht:** Nachtruhe 22 bis 7 Uhr (einstellbar, wird nicht nachgeholt; Dringendes spricht trotzdem), dieselbe Ansage höchstens einmal in 30 Minuten (einstellbar) und solange Loxone das retained MQTT-Thema `haus/ansage/ruhe` auf 1 setzt (das gilt auch für Dringendes). Die Testansage im Reiter *Test* spricht immer.
* **Der Minutenlauf wartet nicht auf Lautsprecher:** Gesprochen wird in einem eigenen Vorgang.


## Neu in 0.9.45

Pflegefassung der Nachtwelle (29.10.2026) mit der Welle Mehrfach-Ziele, ohne Änderung an Rechnung, Werten oder Befehlen:

* **Befehlsbrücke 1.0.2** (gemeinsame Stammfassung, bisher 1.0.0): die Vorlagen der MQTT-Befehle kommen wie die
  Ausfuhren der Loxone Config mit Windows-Zeilenenden (CRLF); Titel, Adresse und Befehle sind unverändert, ein Neuimport
  ist nicht nötig. `stop` legt als root nichts mehr an, `befehle_start.log` wird gekappt, der Befehlsordner ist nur für
  das Plugin lesbar (0700).
* **Gemeinsame Sprachausgabe 1.2.1** (bisher 1.1.2), dazu die Ausgabearten **Sonos4Lox** und **SonoX** (ab Werk nicht
  gewählt, ungemessen – kein Sonos im Haus). Das Formular zeigt Zone bzw. Raum, Lautstärke und (SonoX) Sprache; der
  Reiter Test prüft Installation und Zone bzw. Raum. **SonoX schickt den Ansagetext an Google** und antwortet erst nach
  der Wiedergabe. Jede Ansage dauert höchstens 15 s – seit 1.2.1 auch mit einem einzigen Ziel und mit Sonos (bisher
  bis 30 s); der Dienst wartet höchstens 20 s.
* **Mehrere Lautsprecher gleichzeitig (Sprachmodul 1.2.1):** Unter der Ausgabeart (jetzt „Ziel 1“) nimmt die Tabelle
  *Weitere Ausgabeziele (gleichzeitig)* bis zu fünf weitere Ziele auf – etwa Google-Lautsprecher (Chromecast 4 Lox NG)
  in einem Raum und Amazon Echo (Alexa-NG) in einem anderen neben dem Loxone Music Server. Die Ansage geht an alle
  eingeschalteten Ziele zugleich (eine Ansage dauert so lange wie das langsamste Ziel, höchstens 15 s);
  scheitert eines, sprechen die anderen. Protokoll und Reiter Test nennen jedes Ziel, im Reiter Test gibt es je Ziel
  eine Testansage. Die bestehende Einstellung ist unverändert Ziel 1; ohne weitere Ziele verhält sich alles wie in
  0.9.44. Antwort an Loxone, MQTT-Themen und Brückenbefehl `ansage` bleiben, wie sie sind.
* **Vor einem Zurückgehen** auf 0.9.44 oder älter die weiteren Ziele entfernen: ältere Fassungen kennen die Liste nicht
  und fielen beim Laden auf die Werkseinstellung der Sprachausgabe zurück.
* **Reiter Test, neue Zeile „Gateway V2: sind alle Datenpunkte der Hakenliste angehakt?“** Unter MQTT-Gateway V2
  liest das Plugin `config/system/subscriptions.json` und nennt jeden Datenpunkt der Hakenliste (Reiter *Einbindung in
  Loxone*, Schritt 2), der dort nicht angehakt ist, und jeden, bei dem „Noncached“ nicht stimmt. Unter Gateway V1 und
  bei ausgeschalteter MQTT-Veröffentlichung heißt die Zeile „trifft nicht zu“.
* **Noncached:** Die Hakenliste hat eine Spalte *Noncached*. Nötig ist es für `status/ok` und `status/befehle`
  (Gateway V2 unterdrückt einen gleichen Wert; ohne den Haken fehlten beide nach einem Neustart des Miniservers).

## Neu in 0.9.44

Umstellung auf MQTT (Gruppe 2): Werte über das MQTT-Gateway in einfache Virtuelle Eingänge, die Rückmeldung aus
Loxone über die gemeinsame Befehlsbrücke. Der HTTP-Weg und der bisherige Rückmeldeweg bleiben für bestehende Anlagen –
**wer heute an `loxone/bewaesserung/<zone>` zurückmeldet, muss nichts ändern.**

* **Reiter „Einbindung in Loxone“ neu, MQTT als Regelweg:** Schritt 1 MQTT einschalten (ab Werk an), 2 Gateway (V1:
  Abo kommt mit; V2: Hakenliste, 13 + 8 je Zone, kein Thema braucht „Noncached“), 3 **Namenstabelle** – je Name ein
  Virtueller Eingang, Name mit Kopierknopf, „Als Digitaleingang verwenden“ nicht anhaken, der LoxBerry-Benutzer braucht
  Rechte auf die Eingänge; eine Importvorlage für diese Werte gibt es nicht –, 4 Ausfallerkennung, 5 Rückmeldung
  (Befehle), 6 die zwei Baustein-Listen, 7 Gegenprobe. Die HTTP-Vorlagen (Status, je Zone, alte Rückmeldevorlage),
  Adresse und Token stehen zugeklappt unter „Bestehende Anlagen: Weg über HTTP“.
* **Lebenszeichen in jedem Takt:** `<präfix>/status/ok` (1 = der Plan gilt, dieselbe Altersgrenze wie `OK` am
  Endpunkt: dreimal max(600 s, Takt)), `status/ts` und `status/zaehler` (0–999) gehen bei jedem Takt des Dienstes
  hinaus (ab Werk 300 s), nie zurückbehalten. Die Musterseite erkennt den Ausfall am Zähler (Analogwertvalidierung,
  Tmc 1500 s = fünf Takte); die Anzeige „gerechnet vor … s“ und der Eingang „Alter der Rechnung“ entfallen dort.
  `ok`, `ts`, `zaehler` und `alter` gehen für bestehende Anlagen unverändert weiter.
* **Neue Themen und −1-Regel:** je Zone `<zone>/gemessen` (Becherprobe gemacht); `et0` ohne Wert jetzt **−1** – über
  MQTT (bisher: nichts) und in der HTTP-Zeile (bisher `ET0=0.00`); `<zone>/gegossen_mm` geht immer hinaus, 0 ohne
  Rückmeldung (wie HTTP). Eine Zone, die sich nicht rechnen lässt, hält ihre Werte (−1 wäre an Tv1/Tv2 eine
  Ventilzeit). Die HTTP-Vorlage trägt bei ET0 jetzt Min −1 (signed); bereits importierte Eingänge behalten Min 0 –
  wer −1 sehen will, stellt MinVal am Eingang auf −1.
* **Rückmeldung über die Befehlsbrücke** (Haken „Befehle über MQTT annehmen“ im Reiter MQTT, ab Werk aus; die Brücke
  startet beim Speichern, der Minutentakt wacht über sie): Loxone sendet je Zone
  `publish <präfix>/befehl/rueckmeldung/<zone> <v.0>` (ein „-“ im Zonenschlüssel wird „_“). Die Brücke prüft Zone,
  Wert (0–1440) und Becherprobe und quittiert auf `…/quittung`: „angenommen“ heißt übergeben, verbucht wird beim
  nächsten Rechengang (Tageshöchstwert – alter und neuer Weg zusammen zählen nichts doppelt). **Neu:** ohne
  Becherprobe heißt die Quittung „abgelehnt: BECHERPROBE_FEHLT“ statt still verworfen. Gleicher Wert binnen 60 s wird
  abgelehnt (schadet nicht). Knopf „Vorlage MQTT-Befehle erzeugen“ (eigener Ausgang „Bewässerung MQTT-Befehle“); im
  Musterprojekt hängen die Befehle am gemeinsamen Ausgang „LoxBerry MQTT-Gateway“.
* **Bisheriger Rückmeldeweg bleibt:** ein im Reiter Zonen eingetragenes Rückmeldethema (jetzt „Altes Rückmeldethema“)
  wird weiter abonniert und verbucht, ohne Haken. Kommt darüber in den letzten 7 Tagen noch etwas, sagt der Reiter
  Test, dass der Ausgang auf die Befehlsbrücke umgestellt werden kann. Entfernt wird der alte Weg frühestens in einer
  späteren Fassung, nach Ankündigung hier.
* **Musterseite „Bewässerung“ mit Leersperre** (ab Nr. 48): „Wasservorrat (eigene Quelle)“ und Schalter „Leersperre
  an“ (ab Werk 0 – ohne Zisterne bleibt alles wie bisher), Schwellwert 20/30 %, Meldung „Bewässerung Wasservorrat
  leer“. Beide Bilder neu.
* Reiter Test: neue Zeilen „Befehlsbrücke“ und „Sendet der Dienst jedes Thema der Namenstabelle?“; die Namensprüfung
  vergleicht jetzt die Eingänge der Listen mit der Namenstabelle. Deinstallation: hält die Befehlsbrücke an, entfernt
  ihre Zugangsdaten und tut nichts, wenn ein anderes Plugin mit ähnlichem Namen deinstalliert wird.
* Geprüft unter PHP 7.4, 8.4 und 8.5 und mit Python gegen Attrappen (Brücke ohne Broker über ihren Rechenkern), nicht
  am Gerät.


## Neu in 0.9.43

Einbindung in Loxone: Eingang En der Analogwertvalidierung nicht negieren (Hinweis und Bild); ohne diese Korrektur löste die Ausfallmeldung nie aus. Config legt den Eingang En negiert an – die Konstante 1 kam dann
als 0 an, und die Validierung #26 der Seite „Bewässerung“ prüfte die Zeit Tmc nicht. Wer die Seite schon gebaut hat: Haken bei ‚En‘ entfernen (Eigenschaftsfenster, Parameter). Das Bild zeigt den Eingang jetzt ohne
Negation. Plugin-Verhalten unverändert.

## Neu in 0.9.42

Die Titel aller drei Loxone-Vorlagen (Status, je Zone, Rückmeldung) sind jetzt in jeder Sprache
deutsch, passend zu Musterprojekt und Baustein-Listen – wer eine Vorlage unter englischer Oberfläche
importiert hatte, bekommt nach erneutem Import deutsche Namen; die Kommentare bleiben übersetzt.

## Neu in 0.9.41

Reiter „Einbindung in Loxone“: Vollausstattung aus dem LoxBerry-Plugins Musterprojekt mit zwei Bildern
und Schritt-für-Schritt-Anleitung – „Steuern, Nachtplan und Meldungen“ (46 Zeilen) und „Werte je
Zone“ (18 Zeilen) statt einer Liste mit 13 Zeilen –, dazu die neuen Knöpfe „Zonenvorlage erzeugen“
(mit Zonenauswahl) und „Rückmeldevorlage erzeugen“.

* **Berichtigt:** Bis 0.9.40 stand hier im Abschnitt zu 0.9.34, die Zahl der Durchläufe gehöre an
  einen Eingang des Bewässerungsbausteins. Den gibt es nicht – MaxP ist ein Regenparameter (in Config
  „MaxR – größte Niederschlagsmenge l/m²“). Ein Start ist ein Durchlauf aller Zonen; die Seite
  „Bewässerung“ startet bis zur geplanten Zahl neu. Die Ventilzeiten Tv1/Tv2 kommen aus dem Plugin.
* Gerendert unter PHP 7.4, 8.4 und 8.5, nicht am Gerät angesehen.

## Neu in 0.9.40

Reiter „Einbindung in Loxone“ zeigt ein Bild der Bausteine aus dem gemeinsamen Musterprojekt und
verlinkt die Projektdatei; die Baustein-Liste ist die dort in Loxone Config gebaute.

* Unter der Baustein-Liste (Schritt 3) steht das Bild der Seite „Bewässerung“ aus dem
  [LoxBerry-Plugins Musterprojekt](https://github.com/timanders22/LoxBerry-Plugins-Musterprojekt); das Bild liegt im Plugin,
  nachgeladen wird nichts. Config kürzt lange Bausteinnamen, die vollen Namen stehen in der Tabelle.
* **Baustein-Liste neu (13 Zeilen):** eine Zeile = ein Baustein, nur die Hauptvariante, so wie im
  Musterprojekt gebaut und verbunden. **Berichtigt:** Die Liste nannte als Zähleingang den Ausgang
  „Durchlauf fertig“ des Bewässerungsbausteins – den gibt es in Loxone nicht. Jetzt zählt eine
  Flankenerkennung die fallende Flanke der Pumpe (Ausgang P) in einen Aufwärtszähler; ein Impuls zum
  Fensterbeginn setzt ihn zurück. Die Eingänge sind jetzt `Bewässerung heute Nacht gießen`,
  `Bewässerung Durchläufe heute Nacht` und `Bewässerung Anlage deckt den Bedarf`; Verdunstung und
  die eigene Zeile für den virtuellen HTTP-Eingang stehen nicht mehr in der Liste (die Vorlage legt
  alles weiter an). Unter der Tabelle drei neue Hinweise: kein Ausgang „Durchlauf fertig“, den
  Eingang Off über „+“ einblenden, die Uhrzeit des Impulses ist der Beginn des Nachtfensters.
* Reiter Test: Die Prüfung „Heißen die Bausteine in der Liste so, wie die Importvorlage sie
  anlegt?“ vergleicht jetzt die drei Eingänge der neuen Liste.
* Gerendert unter PHP 7.4, 8.4 und 8.5, nicht am Gerät angesehen.

## Neu in 0.9.39

Baustein-Liste in der Schreibweise des Leitungswerkzeugs, gemeinsame Sprachausgabe 1.1.2.

* **Baustein-Liste (Reiter Einbindung in Loxone, Schritt 3):** Die Spalte „Eingänge verbinden mit“
  schreibt die Anschlüsse mit Gleichheitszeichen, wie Loxone Config sie nennt: `AI1 = #7, AI2 = #2`,
  `Off = #9`. Gleiche Bausteine, gleiche Verbindungen.
* **Sprachausgabe 1.1.2:** gemeinsames Modul und Abschnitt [ANSAGE] mit 157 Sätzen. Den Satz zu einem
  unbekannten Eintrag im Block der Sprachausgabe bringt jetzt das Modul mit; die eigene Umlenkung ist
  gestrichen (gleicher Wortlaut). Der eigene Satz „der Block der Sprachausgabe ist kein Verzeichnis“
  bleibt. Dazu aus dem Modul: Zeichenzahl bei kaputtem UTF-8 in Zeichen, die Meldung „Port
  abgewiesen“ nennt das Feld nicht mehr doppelt.
* Gerendert unter PHP 7.4, 8.4 und 8.5, nicht am Gerät angesehen.

## Neu in 0.9.38

Eigene Sprachausgabe für die GARDENA-Ventile, ab Werk aus (Entscheidungen 36/40, Sprachmodul Stufe 2).
Gemessen unter PHP 7.4 und 8.5 gegen Attrappen (Music Server, Alexa-NG, GARDENA-Schnittstelle) und mit dem echten
Dienst unter gestellter Uhr; nicht am Gerät, nicht an einem echten Lautsprecher.

* **Neu: Sprachausgabe (ab Werk aus).** Reiter Einstellungen, Abschnitt „Sprachausgabe“: Loxone Music Server,
  MusicServer4Home, eine eigene Adressvorlage, Alexa-NG oder Google-Lautsprecher (Chromecast 4 Lox NG).
* **Zwei Anlässe, je ein Haken:** der GARDENA-Lauf einer Nacht ist beendet (einmal je Nacht), und ein GARDENA-Ventil
  öffnet oder schließt nicht (einmal je Störung; erst wenn das Ventil wieder öffnet bzw. schließt, wird die nächste
  angesagt). Angesagt wird nur, was der Dienst selbst schaltet.
* Der Satz kommt aus der Sprachdatei (deutsch/englisch); ins Protokoll kommt nur das Ergebnis, nie der Satz.
* Adresse des Music Servers und Adressvorlage müssen im Heimnetz liegen.
* Testansage per Knopf im Reiter Test; neue Zeile „Sprachausgabe“ im Reiter Test.
* Die Sprechtoken stehen nie in der Seite, im Protokoll oder in „Einstellungen sichern“; eine Datei, die eines trägt,
  wird abgewiesen.
* Baustein-Liste: kein neuer Baustein nötig; Logikbausteine heißen NICHT und ODER wie in Loxone Config.
* Eine mit 0.9.38 erstellte Sicherung lässt sich in 0.9.37 nicht zurückspielen.

**In Loxone:** nichts zu tun; wer die Ansage will, schaltet sie im Reiter Einstellungen ein.

## Neu in 0.9.37

Gardena-1 aus der Verbesserungsliste (`Pruefung-Durchgang-2026-09-29/VERBESSERUNGEN_OFFEN.md`, Abschnitt D, Entscheidungen 16 und 19).
Gemessen mit einer Attrappe der GARDENA-Schnittstelle unter PHP 7.4, 8.3 und 8.5 und mit dem echten Dienst; nicht an echten Ventilen.

* **GARDENA-Ventile direkt (ab Werk aus):** Je Zone lässt sich als Ausgabe
  „GARDENA-Ventil“ statt „Loxone“ wählen. Die Bewässerung öffnet das Ventil dann
  über das Plugin GardenaSmartSystem (ab 1.2.13, dort die Schnittstelle für die
  Bewässerung einschalten und das Ventil-Token übernehmen) – immer mit Dauer, so
  dass die GARDENA-Wolke selbst schließt, auch wenn der LoxBerry ausfällt. Bei
  Abbruch, Sperre, Fensterende oder Dienstende wird aktiv geschlossen.
* **Gezählt wird nur, was GARDENA angenommen hat.** Abweisungen (Plugin aus,
  Schnittstelle aus, Mehrventil-Gerät, Token, Abrufsperre) und
  Zeitüberschreitungen gelten als nicht gegossen; Protokoll und Reiter Test
  nennen Code und Grund.
* Eine GARDENA-Zone sollte vom Loxone-Baustein getrennt werden, sonst gießen
  beide. Zonen an einem Wasseranschluss am besten auf dieselbe Ausgabe stellen.
* Reiter Test: zwei neue Zeilen („GARDENA-Ventil erreichbar, Token passt“ und
  „GARDENA-Lauf“); der Test öffnet nie ein Ventil.
* Das Ventil-Token wird wie ein Kennwort behandelt und steht nie in „Einstellungen
  sichern“. Für Zonen mit Ausgabe Loxone ändert sich nichts.
* Hinweis: Eine mit dieser Fassung erstellte Sicherung lässt sich in 0.9.36 und
  älter nicht zurückspielen (unbekannte Felder).

## Neu in 0.9.36

Verbesserungen aus dem Durchgang vom 30.09.2026 (Verbesserungsliste
`Pruefung-Durchgang-2026-09-29/VERBESSERUNGEN_OFFEN.md`). Gemessen an Attrappen
für Wetterdienst, Ecowitt-Weiche und Broker unter PHP 7.4, 8.3 und 8.5; nicht am
Gerät.

* **Neues Thema `gekuerzt_min`** (flüchtig, dazu `GEKUERZT` am Endpunkt): um wie
  viele Minuten das Gießfenster die Ventilzeit gekürzt hat; 0 = nicht gekürzt,
  eine Sperre setzt 0. Die Loxone-Vorlage hat jetzt 11 Eingänge – wer sie nutzt,
  importiert sie neu.
* **Reiter Test: „Wetterquelle“** – ob Open-Meteo liefert und von wann der
  letzte gute Plan stammt; bei Ausfall seit wann und warum.
* **Neu, ab Werk aus: Regen aus der Ecowitt-Weiche** (Tagesregen) als lokale
  Regenquelle mit Vorrang; die Vorhersage kommt weiter von Open-Meteo. Fällt die
  Weiche aus, gilt die bisherige Quelle, und der Reiter Test sagt es. Das Token
  der Weiche wird nie angezeigt.
* Nach einer Beanstandung stehen die eingetippten Werte wieder im Formular, das
  Feld ist rot umrandet; gespeichert wird nichts (wie bisher).
* „Einstellungen sichern“ warnt gelb mit Namen, wenn ein Wert das Zurückspielen
  nicht bestünde. Sicherungen aus 0.9.35 werden angenommen; eine Sicherung aus
  dieser Fassung lässt sich in 0.9.35 nicht zurückspielen.

## Neu in 0.9.35 — kein Gießen mehr bei Quellenausfall, das Fenster ist eine Grenze, nur noch ein Dienst

Durchgang vom 30.09.2026 mit vier Prüfern (Code, Oberfläche, Installer, MQTT).
Befunde mit Datei:Zeile:
`Pruefung-Durchgang-2026-09-29/Bewaesserung_BEFUNDE_UND_VERBESSERUNGEN.md`.

**Was sich am Gießen ändert**

* **Wetterquelle fällt aus:** Es bleibt der letzte gute Plan stehen, `ok`
  geht auf 0. Bis 0.9.34 fehlte dann die Regenvorhersage, und der Plan kippte
  auf „gießen“ – gemessen: vorher „nicht gießen, 30 mm Regen kommen“, nach
  einem 503 von Open-Meteo `giessen 1`, acht Durchläufe.
* **Kaputte Konfiguration:** Der Dienst rechnet nicht mehr mit
  Werksvorgaben (dabei fielen Sperren, Gießfenster und Deckel still weg),
  sondern heilt aus der Zweitschrift oder hält den letzten Plan.
* **Das Gießfenster ist eine harte Grenze** (Entscheidung des Hausherrn):
  Passt der Bedarf nicht hinein, werden alle Zonen anteilig gekürzt; der Rest
  bleibt als Defizit in der Bilanz und wird am nächsten Abend nachgeholt.
  Bisher ergaben 30 Minuten Fenster bei drei Zonen 90 Minuten Ventilzeit.
* **Unplausible Messwerte** der eigenen Station (etwa 85 °C) zählen als
  fehlend statt die Verdunstung zu verfünffachen.

**Dienst**

* **Startsperre:** Beim Systemstart holt cron nach einem Uhrsprung verpasste
  Minuten nach und startete den Wächter zweimal in derselben Sekunde – am Gerät
  liefen so seit dem 28.09. zwei Dienste. Jetzt gibt es nur noch einen;
  `status` nennt alle Prozesse, und der Wächter beendet einen überzähligen.
* Ein Absturz beim Start führt nicht mehr zu einem Neustart jede Minute.

**Endpunkt und MQTT**

* `OK=0`, wenn der Plan älter als das Dreifache des Rechentakts ist; ohne
  jeden Plan antwortet der Endpunkt mit 503.
* 5 ms Pause je Datagramm; das Leeren über den UDP-Rückfall höchstens einmal
  je Stunde statt in jedem Lauf.
* Beim Präfixwechsel und beim Abschalten werden die alten Werte abgeräumt; die
  Abodatei `mqtt_subscriptions.cfg` führt das Plugin selbst.

**Oberfläche und Installation**

* Jedes Absenden endet mit einer Umleitung; F5 erzeugt kein zweites Token.
* Die Antwortadresse der Wetterquelle nimmt nur `http(s)://` – eine
  zurückgespielte Sicherung konnte bis 0.9.34 `file://…` setzen und damit
  jede lesbare Datei im Reiter anzeigen.
* Eingaben der Zonen werden abgewiesen statt verbogen; Löschen braucht ein
  Häkchen.
* Eine Neuinstallation spielt keine alte Zweitschrift mehr ein
  (`preinstall.sh`); eine abgeschnittene `zonen.json` überschreibt beim Update
  nicht mehr die heile Zweitschrift.

## Neu in 0.9.34 — der Gießplan wird nicht mehr zurückbehalten

* **Kein Thema geht mehr mit Retain hinaus – auch der Plan nicht.**
  `giessen`, `durchlaeufe`, `noetige_durchlaeufe`, `reicht`, `deckt`,
  `plan_fest`, `gesperrt` und je Zone `sekunden` und `durchlaeufe` gelten „für
  heute Nacht“. Zurückbehalten lieferte der Broker nach einem Neustart von
  Miniserver oder Gateway einen Plan, der Tage alt sein konnte – etwa wenn der
  Dienst seither stand oder das Plugin angehalten war. Jetzt kommt der Plan mit
  dem nächsten Rechengang: der Dienst rechnet und sendet alle
  `max(600, Takt)` Sekunden (Vorgabe: alle 10 Minuten, höchstens stündlich)
  **alle** Themen, beim Dienststart sofort. Bis dahin behält Loxone, was der
  virtuelle Eingang gerade hat. Namen und Bedeutung der Themen bleiben; die
  Spalte „zurückbehalten?“ im Reiter MQTT sagt jetzt überall „nein“.
  **Grenze:** eine Zone, die gerade nicht rechnen kann (`<zone>/ok = 0`),
  sendet ihre `sekunden` und `durchlaeufe` nicht, bis sie wieder rechnet –
  wie bisher; nur liegt jetzt auch im Broker kein alter Wert mehr bereit.
* **Die alten, zurückbehaltenen Planwerte werden einmal abgeräumt** – auf
  demselben Weg wie in 0.9.33 (`ok`, `sperrgrund`): am Broker löschen,
  nachlesen, erst dann der Merker `retain_altlast`. Ein Merker aus 0.9.33
  gilt dafür nicht, weil seine Themenliste die Planwerte nicht nennt. Ohne
  `paho-mqtt` oder Broker gehen die leeren Nachrichten in jedem Lauf über den
  UDP-Eingang unmittelbar vor dem gültigen Wert (bis zu drei je Zone und neun
  allgemeine mehr je Takt), ohne Merker. Eine Zone, die in diesem Rückfall nicht
  rechnet, bekommt keinen gültigen Wert und deshalb auch keine Löschung; ihr
  alter Plan steht dann im Broker, bis sie wieder rechnet oder der Brokerweg
  geht. `bewaesserung_dienst.py --mqtt-leeren` (Deinstallation) nahm die
  Planwerte schon immer mit.
* **Verweigert der Broker das Lesen, gilt das nicht mehr als „nichts
  behalten“.** Beim Abräumen und bei der Deinstallation meldet sich der
  Dienst am Broker an und abonniert `bewaesserung/#`. Lehnte der Broker das
  Abonnement ab (SUBACK 0x80, etwa durch eine Zugriffsliste), kam nichts an –
  bis 0.9.33 hieß das „alles abgeräumt“: der Merker wurde gesetzt, und die
  Deinstallation meldete „nichts zu löschen“, obwohl alles noch dastand. Jetzt
  wartet der Dienst die Bestätigung jedes Abonnements ab; ohne sie nimmt er
  den UDP-Rückfall und setzt keinen Merker.
* **Die Deinstallation hängt nicht mehr am Leeren der MQTT-Themen.** Bis
  0.9.33 stand dort `timeout 60` ohne `-k` und dahinter `|| true`: ein
  Abbruch nach 60 s erschien nirgends, und ein Prozess, der SIGTERM nicht
  annimmt, hielt die Deinstallation an – die Zweitschriften mit dem
  Aktionstoken blieben dann liegen. Jetzt folgt nach weiteren 5 s SIGKILL, und
  ein Abbruch steht als Warnung mit dem Hinweis zum Löschen von Hand in der
  Ausgabe des Installers.

Gemessen in WSL (`Pruefung-Bewaesserung-0.9.34/`: 123 Prüfzeilen, vorher 28
rot, nachher 0; `messe_timeout.sh` 8 Fälle, vorher 7 rot, nachher 0; 12
Rückbauten einzeln geeicht) am empfangenen Paket eines Prüfbrokers; die
SUBACK-Auswertung zusätzlich mit echtem `paho-mqtt` 1.6.1 unter Windows.
Nicht am Gerät, nicht an mosquitto.

Wer die Themen wie vorgesehen am Bewässerungsbaustein angeschlossen hat
(`<zone>/sekunden` an `Tv1` … `Tv8`; eine Zahl der Durchläufe nimmt der Baustein
nicht – ein Start ist ein Durchlauf aller Zonen, die Seite „Bewässerung“ startet
bis zur geplanten Zahl neu, Nr. 44–46): nach einem
Neustart des Miniservers tragen diese Eingänge bis zum nächsten Rechengang des
Dienstes, was Loxone nach dem Neustart für sie hält (am Gerät nicht gemessen).
Ein Neustart in den zehn Minuten vor dem Gießbeginn kann diese Nacht also
verändern; einen Tage alten Plan gibt es dafür nicht mehr.

## Neu in 0.9.33 — `ok` nicht mehr zurückbehalten, Archive fassen die Anlage nicht an

Geprüft auf die zehn Muster der Nachlese vom 24.09.2026; gemessen in WSL
(`Pruefung-Bewaesserung-0.9.33/`, 92 Prüfzeilen, vorher 55 bzw. im Nachtrag
4 rot, nachher 0, 31 Rückbauten einzeln geeicht) und unter Windows mit PHP 7.4.33 und 8.4.24
(Locale). Nicht am Gerät.

* **`ok` und `<zone>/ok` gehen ohne Retain hinaus.** Beide sagen, ob die
  eigene Rechnung des Dienstes durchlief – eine Aussage des Dienstes über sich
  selbst. Stirbt der Dienst, blieb ein zurückbehaltenes `ok=1` stehen, und
  nach einem Neustart von Broker oder Gateway las Loxone „in Ordnung“ von
  einem Dienst, der nicht mehr rechnet. Im Störungsweg ging `ok=0` bis 0.9.32
  sogar ausdrücklich zurückbehalten hinaus. Zurückbehalten blieben (bis 0.9.33) `giessen`,
  `reicht`, `gesperrt`, `plan_fest`, `deckt`, `durchlaeufe`,
  `noetige_durchlaeufe` und je Zone `sekunden` und `durchlaeufe`; die Spalte
  „zurückbehalten?“ im Reiter MQTT sagt dasselbe.
* **Die alten Werte werden einmal abgeräumt** – `ok`, `<zone>/ok` und ein
  `sperrgrund` aus Fassungen bis 0.9.26. Der Dienst meldet sich dafür mit den
  Zugangsdaten aus der `general.json` am Broker an, löscht nur eigene Themen,
  die wirklich zurückbehalten dastehen, und liest nach; erst dann merkt er es
  sich (`data/plugins/<ordner>/retain_altlast`). **Grenze:** fehlt `paho-mqtt`
  oder ist der Broker nicht erreichbar, gehen die leeren Nachrichten in
  **jedem** Lauf über den UDP-Eingang des Gateways, unmittelbar vor dem
  gültigen Wert (drei bis vier Datagramme mehr je Takt), und es gibt keinen
  Merker: der UDP-Eingang bestätigt nichts und verwirft unter Last
  Datagramme, ein Merker auf den Sendeerfolg hätte am Gerät schon gelogen
  (Regeln/07). Ob ein Altwert wirklich weg ist, zeigt
  `mosquitto_sub -t 'bewaesserung/#' --retained-only -v`; sobald `paho-mqtt`
  da ist, sieht der Dienst am Broker nach und hört danach auf.
* **Die Deinstallation räumt die zurückbehaltenen Themen ab**
  (`bewaesserung_dienst.py --mqtt-leeren`, am Broker mit Nachmessen, sonst
  über UDP für die eingerichteten Zonen), überschreibt die Zweitschriften
  (mit dem Aktionstoken) vor dem Löschen – das erschwert das Wiederfinden,
  löscht auf Speicherkarte oder eMMC aber nicht sicher –, sieht nach, ob der
  Dienst wirklich steht, und zählt nach, was liegen blieb. Sie prüft die Wurzel (ohne
  LoxBerry-Wurzel wird nichts gelöscht, sondern gewarnt) und den Ordnernamen,
  bevor sie `rm -rf` ruft – ein Ordnername `../../config` löschte bis 0.9.32
  den Konfigurationsbaum der Wurzel.
* **Ein ausgepacktes Archiv fasst die Anlage nicht mehr an.** `dienst.sh`,
  der Dienst und die Oberfläche arbeiten nur dann mit der Anlage, wenn sie
  dort installiert liegen oder `LBHOMEDIR` **und** `LBPPLUGINDIR` sie
  ausdrücklich nennen. Bis 0.9.32 hielt `dienst.sh stop` aus einem Archiv
  unter der Wurzel den Dienst der Anlage an, der Knopf „Dienst anhalten“ aus
  einem Archiv ebenso, und `--einmal` aus einem Archiv sandte mit
  Vorgabewerten zwölf Themen an das Gateway der Anlage.
* **Die Wurzel wird nur dort gesucht, wo eine ist**: aufwärts gilt ein
  Verzeichnis nur mit `config/plugins`, `data/plugins` und
  `config/system/general.json` (Dienst, Bibliothek, `bw_notify.php`), und
  ohne Wurzel gibt es keinen Rückfall mehr. Sprachdateien, Bibliothek und
  `plugin.cfg` werden nie mehr ab der Laufwerkswurzel gelesen.
* **`postinstall.sh` spielt nach Inhalt zurück, nicht nach Größe**: eine
  `bewaesserung.json` ohne Aktionstoken, ein Verlauf `{}` oder eine
  Langzeitdatei `{}` gelten als leer. Der verdrängte Stand bleibt als
  `<datei>.kaputt.<zeit>` (0600) liegen, und die Update-Sicherung wird nur
  weggeräumt, wenn jede gesicherte Datei nachweislich an ihrem Platz liegt –
  sonst bleibt sie mit einer Warnung samt Ablageort liegen. Eine unlesbare
  `zonen.json` oder `quellen_zuordnung.json` wird ebenfalls beiseitegelegt,
  bevor die Oberfläche sie aus der Zweitschrift heilt.
* **Die Antwortzeilen für Loxone tragen immer einen Punkt** (`ET0=1.23`,
  `DEFIZIT=4.5`), auch unter einer deutschen Locale (`%F` statt `%f`).

## Neu in 0.9.32 — nach einem Update keine Erstanleitung mehr

Die „Nächsten Schritte“ am Ende der Installation (Standort, Quellen, Zonen
eintragen) erscheinen nur noch, wenn die Konfiguration nach dem Zurückspielen
kein Aktionstoken trägt – also bei der Erstinstallation oder wenn die
Rückholung gescheitert ist; nach einem gelungenen Update steht stattdessen
`<OK> Aktualisierung abgeschlossen, Einstellungen uebernommen.` (gemessen in WSL,
`Pruefung-Bewaesserung-0.9.32/postinstall_hinweis.md`). Eine Zweitschrift ohne
Einstellungen (`{}`, bei `bewaesserung.json` ohne Aktionstoken) wird nicht mehr
kopiert und als „wiederhergestellt“ gemeldet, sondern mit „Sicherung ohne
Einstellungen - nichts zurueckgespielt“.

## Neu in 0.9.31 — `dienst.sh` liest die Wurzel, statt sie zu raten

**Ein bloßes `dienst.sh status` konnte in der laufenden Installation Ordner
anlegen.** `bin/dienst.sh` rechnete die LoxBerry-Wurzel als „drei Ebenen über
dem eigenen Ablageort" aus, nahm den Ordnernamen aus dem Verzeichnisnamen und
überschrieb dabei ein gesetztes `$LBHOMEDIR`. Gleich danach legte es Daten-
und Protokollordner an — bei **jedem** Aufruf, auch bei `status`. Nachgestellt
unter WSL/Ubuntu mit den echten Skripten und einem Platzhalter als Dienst:

* aus einem Prüfarchiv unter `<LoxBerry-Wurzel>/pruefung/bewaesserung/bin`
  heraus legte `status` in der laufenden Installation `data/plugins/bin` und
  `log/plugins/bin` an;
* aus einem ausgepackten Archiv heraus, mit `LBHOMEDIR` und `LBPPLUGINDIR`
  auf die Installation gesetzt, meldete `status` „gestoppt", obwohl der Dienst
  der Installation lief, und legte neben dem Archiv Ordner an;
* in der Lücke eines Updates, in der LoxBerry den Datenordner abgeräumt hat,
  legte schon `status` ihn wieder an — ebenso ein Start, den die
  Upgrade-Marke abweist.

Jetzt kommt die Wurzel zuerst aus `$LBHOMEDIR`; fehlt sie, wird aufwärts nach
einem Verzeichnis gesucht, das `config/plugins`, `data/plugins` **und**
`config/system/general.json` trägt. Der Ordnername kommt aus `$LBPPLUGINDIR`,
sonst aus dem Ablageort. Liegt `dienst.sh` weder unter
`<LoxBerry-Wurzel>/bin/plugins/<ordner>` noch benennt der Aufruf ein
eingerichtetes Plugin, endet es mit einer Fehlermeldung und legt nichts an.
Dienstskript und virtuelle Umgebung werden aus der gelesenen Wurzel genommen,
nicht aus dem Ablageort. Daten- und Protokollordner entstehen nur noch beim
Start und im Minutentakt, und dort erst nach allen Abweisungen.

**Die Upgrade-Marke gilt jetzt auch bis 300 s „aus der Zukunft".** Bis 0.9.30
galt jede Sekunde Zukunft als „gilt nicht". Springt die Uhr ein Stück zurück,
nachdem `preupgrade.sh` die Marke gesetzt hat — unter WSL gemessen bis 0,64 s —,
war der Start in diesem Augenblick wieder frei und die Seite offen.
`bin/dienst.sh` und die Oberfläche rechnen dieselbe Grenze. Weiter voraus
liegende Marken gelten weiterhin nicht.

Gegenproben, vorher wie nachher grün: aus der Installation heraus, aus `/`
aufgerufen, mit und ohne `LBHOMEDIR` (so, wie der Minutentakt mit und ohne
`/etc/environment` läuft), über einen Verweis auf die Wurzel, bei einer
Neuinstallation und im Minutentakt ohne Protokollordner. Nicht am Gerät
gemessen — nur unter WSL/Ubuntu (bash 5.2, PHP 8.3.6, Python 3.12).

## Neu in 0.9.30 — während eines Updates startet nichts mehr

**In der Lücke eines Updates ließ sich der Dienst starten — und er schickte
Loxone dann „nicht gießen".** Zwischen `preupgrade.sh` und `postinstall.sh`
räumt LoxBerry die Ordner des Plugins ab und legt die neuen Dateien hin; am
Gerät vergeht dabei rund eine Minute. Der Minutentakt startet in dieser Zeit
nichts. Wer aber die Seite des Plugins öffnete und „Dienst starten", „Dienst
neu starten" oder im Reiter Test „Jetzt rechnen" drückte, bekam einen Dienst,
der ohne den Wasserhaushalt der letzten Wochen rechnete: der lag noch in der
Sicherung. Nachgestellt unter Linux mit den echten Skripten, einer Zone und
vierzehn trockenen Tagen im Verlauf: vor dem Update gingen `giessen 1` und
649 s Ventilzeit an Loxone, in der Lücke `giessen 0` und 0 s — beides
zurückbehalten, also genau das, woran der Bewässerungsbaustein sich hält.
Danach holte `postinstall.sh` den Verlauf nicht mehr zurück, weil schon einer
dalag; der Wasserhaushalt war endgültig verloren und die Meldezähler ebenso.
Ein Druck auf „Dienst starten", während `postinstall.sh` noch das Paket für
MQTT einrichtet, kostete die Meldezähler auf demselben Weg. Und ein vorher
bewusst angehaltener Dienst lief nach einem solchen Knopfdruck weiter.

`preupgrade.sh` legt deshalb als Erstes die Marke
`data/plugins/<ordner>.upgrade_laeuft` mit der Uhrzeit an. Solange sie
höchstens eine Stunde alt ist, weist `bin/dienst.sh` jeden Start ab — auch
„Jetzt rechnen" und den Minutentakt —, und die Seite des Plugins zeigt nur
einen Hinweis. Die Seite zu sperren war eine eigene Messung: ohne die
Zweitschrift `bewaesserung.backup.json` legte schon der bloße Seitenaufruf in
der Lücke ein neues Aktionstoken an, und jede in Loxone eingetragene Adresse
hätte danach 403 bekommen. Ältere, leere, unlesbare oder in der Zukunft
liegende Marken gelten nicht; ohne lesbare Uhr gilt die Marke. `postinstall.sh`
— hier das letzte Hakenskript — startet den Dienst, wenn er vorher lief, und
entfernt die Marke erst danach, auch wenn es vorzeitig aussteigt. Bricht
`preupgrade.sh` selbst ab, nimmt es die Marke gleich wieder weg. `uninstall`
räumt sie ebenfalls weg, und der Reiter Test nennt eine liegengebliebene Marke.

Nachgemessen ohne Befund: ein Dienst ohne PID-Datei wird von `preupgrade.sh`
beendet, nach dem Update läuft genau einer. Nicht am Gerät gemessen — nur
unter WSL/Ubuntu (Python 3.12, PHP 8.3.6), mit einer nachgebildeten
Wetterstation und einem mitschreibenden Ersatz für den UDP-Eingang des
MQTT-Gateways statt eines Miniservers.

## Neu in 0.9.29 — zwei gemessene Befunde aus dem Bestandslauf vom 18.09.2026

**Das Plugin konnte einen fremden Prozess beenden.** `bin/dienst.sh` suchte
einen laufenden Dienst über eine Zeichenkettensuche in der Befehlszeile
*aller* Prozesse des Systems, nahm davon den ersten Treffer, schrieb dessen
Nummer in die eigene PID-Datei und schickte ihm anschließend das Signal zum
Beenden. Gemessen wurde das in einem Wegwerfbaum unter Linux: ein
`python3 -c "…" <dienstpfad>`, der mit dem Plugin nichts zu tun hat, wurde von
`dienst.sh status` als „laeuft“ gemeldet, seine Nummer landete in `dienst.pid`,
und `dienst.sh stop` hat ihn beendet. Dasselbe traf ein `tail -f` auf die
Dienstdatei und den Dienst einer zweiten Installation im Nachbarordner.

Erkannt wird jetzt **argumentweise**: das erste Argument muss ein
python-Interpreter sein, das zweite genau der eigene Dienstpfad, ein drittes
darf es nicht geben, und der Prozess muss dem Dienstbenutzer gehören. Vor
**jedem** Signal — auch vor dem harten Abschuss zehn Sekunden später — wird die
Befehlszeile erneut gelesen, denn eine freigewordene Prozessnummer kann
inzwischen einem anderen gehören. Eine Abfrage (`status`) schreibt nichts mehr
in den Datenordner; nachgetragen wird eine Nummer nur beim `start`, und nur
eine, die diese Prüfung bestanden hat. Umgekehrt beendet `stop` jetzt **alle**
eigenen Dienste, auch einen ohne Eintrag in der PID-Datei — die Datei liegt in
`data/plugins/<ordner>/` und ist nach jedem Update weg.

Dieselbe Prüfung steckt in der Rückfallebene von `preupgrade.sh` (sie greift,
wenn `dienst.sh` fehlt oder sein `stop` scheitert) und in `bw_dienst_pid()` der
Oberfläche, die bisher ebenfalls nach einer Teilzeichenkette entschied und
immer nur *einen* Prozess sah. Vorbilder der Bauart: APC-UPS 1.2.11,
Midea2Lox 4.5.7, Chromecast4lox 1.3.11.

**Eine Konfiguration, die nur `{}` enthält, wird wieder aus der Zweitschrift
geheilt.** Das ist der Zustand jeder bestehenden Anlage nach einem Update, und
genau er fiel durch: die abgeschnittene und die unlesbare Datei waren sauber
behandelt, `{}` galt als „neu“ und blieb unangetastet — obwohl die Zweitschrift
mit dem alten Aktionstoken danebenlag. Danach standen Konfiguration **und**
Zweitschrift auf Werkseinstellung, und jede Loxone-Adresse mit dem alten Token
bekam HTTP 403. Entschieden wird jetzt nach **Inhalt**: was kein Aktionstoken
trägt, ist kein gespeicherter Stand und wird aus einer Zweitschrift geheilt,
die selbst eines trägt. Der verdrängte Stand bleibt als `.kaputt.<Zeit>`
(0600) daneben liegen, sofern er mehr enthielt als `{}`. Liegt keine taugliche
Zweitschrift daneben, ändert sich nichts — dann legt die Oberfläche wie bisher
ein neues Token an. Bauart: Sprachsteuerung 0.11.8, Intercom 2.2.11.

**Am Verhalten im Normalbetrieb ändert sich nichts.** Gemessen in beide
Richtungen: der echte Dienst wird weiterhin erkannt und beendet, zwei eigene
Dienste gehen beide mit, `stop` ohne laufenden Dienst meldet das und endet mit
0, und eine heile Konfiguration wird nicht angefasst. Jede der sechs
Korrekturen wurde einzeln zurückgebaut; der Prüfstand wurde jedes Mal an genau
ihrer Stelle rot. Nicht am Gerät gemessen — nur unter WSL/Ubuntu (Python 3.12,
PHP 8.3.6) und mit Windows-PHP 7.4.33.

## Neu in 0.9.27

**Das Installationsprotokoll behauptete, einen Dienst angehalten zu haben, der
gar nicht lief.** Die Meldung hing am Rückgabewert von `dienst.sh stop` — und
`anhalten()` gibt auch ohne laufenden Dienst 0 zurück („laeuft nicht"). Sie
hängt jetzt am Merker `lief_vorher`, der zwei Zeilen darüber ohnehin gesetzt
wird und die Frage wirklich beantwortet.

Dasselbe im **Rückfallweg** ohne `dienst.sh`: dort stand die Meldung hinter
`rm -f "$PID"` und damit außerhalb der Prüfung, ob der Prozess überhaupt
lebte — eine liegengebliebene PID-Datei genügte. Jetzt wird nur gemeldet, was
auch geschehen ist.

Geprüft mit `Werkzeuge/preupgrade_meldung_pruefen.py`: gegen 0.9.27 grün, gegen
0.9.26 rot. **Am Verhalten ändert sich nichts** — angehalten wird wie bisher,
nur die Aussage darüber stimmt.

**Eine abgelehnte Anmeldung am Broker wird auch unter paho-mqtt 2.x benannt.**
paho 1.x meldet die Ablehnungsgründe als Codes 1–5, paho 2.x als 132–136. Die
Klartexttabelle kannte nur die erste Zählweise; unter paho 2.x stand bei
falschen Zugangsdaten „unbekannter Grund“ im Protokoll. Das Plugin bringt
paho 1.6.1 mit, deshalb war es bisher nicht zu sehen.

**`sperrgrund` geht nicht mehr zurückbehalten hinaus.** Das Thema ist fast
immer leer, und eine leere Nachricht mit Retain löscht das zurückbehaltene
Thema im Broker — die Tabelle im Reiter MQTT versprach also etwas, das nie
eintrat. Ob gesperrt ist, sagt weiterhin das zurückbehaltene `gesperrt`.
Allgemein gilt jetzt: ein leerer Wert geht nie mit Retain hinaus.

**Neue Prüfzeile im Reiter Test: „Sagt der Reiter MQTT richtig an, welche
Themen zurückbehalten werden?“** Die Spalte „zurückbehalten?“ im Reiter MQTT
und die Tabelle, nach der der Dienst sendet, waren zwei von Hand gepflegte
Listen, die niemand verglich. Die Zeile liest jetzt die Tabelle des Dienstes
und nennt jedes Thema, das nur auf einer Seite steht.

## Neu in 0.9.24

### Der Dienst konnte sein Protokoll verlieren, ohne dass es auffiel

`log/plugins` liegt auf einer Ramdisk (`/dev/zram0`). Wird sie geleert — beim
Neustart, durch LoxBerrys `log_maint`, oder von Hand —, ist die Datei fort. Ein
`RotatingFileHandler`, der sie beim Start **einmal** geöffnet hat, schreibt
danach bis zum nächsten Neustart in einen gelöschten Inode: keine
Fehlermeldung, keine Datei, kein Hinweis. Auch die Rotation greift dann nicht
mehr.

Diese Fassung benutzt deshalb `WachsameRotation` in `bin/bewaesserung_dienst.py` — einen
umlaufenden Handler, der vor jeder Zeile Gerätenummer und Inode vergleicht und
nötigenfalls neu öffnet. Die Standardbibliothek hat für den einen Fall den
`WatchedFileHandler` und für den anderen den `RotatingFileHandler`, aber
nichts, was beides kann; deshalb die eigene Klasse.

Auf dem LoxBerry geeicht, vier Prüfungen und in beide Richtungen: schreiben,
nach dem Löschen weiterschreiben, Umlauf bei Überlänge, nach dem Umlauf erneut
löschen. Mit dem alten Handler ist die Zeile nach dem Löschen verloren und
bleibt es, mit dem neuen steht sie in der wieder angelegten Datei. Auf einem
Windows-Arbeitsplatz lässt sich das nicht messen — dort kann eine offene Datei
gar nicht gelöscht werden.

Aufgefallen ist die Bauart am Heimkino-Plugin, dessen Dienst sieben Stunden
ohne Protokolldatei lief, und am laufenden Gerät belegt: der
Midea2Lox-Dienst hielt `midea2lox.log (deleted)` offen, während unter
demselben Namen längst eine neue Datei fortgeschrieben wurde — von außen sah
das Plugin gesund aus. Elf Linien tragen dieselbe Bauart; alle elf sind am
06.09.2026 nachgezogen worden.

**Die zweite Hälfte gehört dem Startskript.** `bin/dienst.sh` hängte die
Ausgabe des Dienstes mit `nohup … >> "$LOGDATEI"` an **dieselbe** Datei, die
der Handler führt. Damit hält die Shell einen zweiten, anhängenden Deskriptor
darauf — und der bleibt auf der gelöschten Datei stehen, gleich wie gut das
Programm nachfasst. Am Gerät gemessen (06.09.2026): sieben laufende Dienste
hielten so eine gelöschte Protokolldatei offen. Die Ausgabe geht jetzt in
`bewaesserung_start.log`, das bei jedem Start geleert wird; das Protokoll gehört
allein dem Handler. Übernommen von AnkerSolix, das es seit 0.9.6 so macht.

Im Sandkasten am Gerät geprüft, in beide Richtungen: mit dem alten Skript
steht die Dienstausgabe im Protokoll und es gibt keine Startdatei, mit dem
neuen ist es umgekehrt — Start, Startdatei, unberührtes Protokoll und Stopp
je sechs von sechs.


## Herstellerneutral — das ist der Kern

Das Plugin kennt **keine** Wetterstation. Es kennt Messgrößen und drei Wege:

| Weg | Wofür |
|---|---|
| `mqtt` | ein Thema je Größe — Ecowitt über ecowitt2mqtt, WeeWX, Zigbee2MQTT, Shelly, ESPHome, Eigenbau |
| `http` | eine JSON-Antwort abholen, Pfad punktgetrennt: `common_list[2].val` |
| `online` | Open-Meteo, kostenlos und ohne Schlüssel |

Vorlagen für Ecowitt (lokal und MQTT), WeeWX, WeatherFlow und freie Zuordnung
liegen bei. **Fehlt eine Größe, fällt genau diese einzeln auf Open-Meteo
zurück** — nicht die ganze Rechnung. Wer nur einen Regenmesser hat, bekommt
seinen echten Regen und den Rest aus dem Modell. Im Ergebnis steht je Größe,
woher sie kam.

## Was gerechnet wird

    ET0  = FAO-56 Penman-Monteith aus Temperatur, Feuchte, Wind, Strahlung
    ETc  = Kc × ET0                                     [FAO-56, Tab. 12]
    TAW  = 1000 (θFC − θWP) Zr                          [FAO-56, Gl. 82]
    RAW  = p × TAW,  p = p_Tab + 0,04 (5 − ETc)         [FAO-56, Gl. 83]
    Dr,i = Dr,i−1 − (P − RO) − I + ETc·Ks + DP          [FAO-56, Gl. 85]

Gegossen wird, wenn `Dr ≥ RAW`. Die Menge deckt das Defizit **bis RAW**, nicht
bis Feldkapazität — auffüllen bis obenhin hieße, dass der nächste Regen
abläuft.

## Der Trockenstress ist eingerechnet

Sobald `Dr > RAW`, bremst der Boden die Verdunstung (Ks, FAO-56 Gl. 84). Wer
das wegläßt, überschätzt den Bedarf in jeder längeren Trockenheit systematisch.

## Die Anlage ist die Grenze, nicht der Bedarf

Der Plan rechnet mit Zonendauer, Pause zwischen den Durchläufen und
Zeitfenster. Reicht das nicht, sagt er das (`REICHT=0`) — statt eine Zahl
auszugeben, die niemand liefern kann. Bei einem Brunnen mit Erholungspause ist
das der Regelfall an heißen Tagen, und man sollte es wissen.

Das Gießfenster ist dabei eine harte Grenze: passt schon ein Durchlauf nicht
hinein, werden die Ventilzeiten anteilig gekürzt, und der Rest bleibt als
Defizit in der Bilanz. **Um wie viele Minuten Ventilzeit gekürzt wurde**,
steht im MQTT-Thema `<präfix>/gekuerzt_min` (nicht zurückbehalten, `0` = nicht
gekürzt) und im Feld `GEKUERZT` der Statuszeile am Endpunkt. Die Zahl zählt
über alle Zonen und Durchläufe und ist zugleich die Zeit, um die der
ungekürzte Plan das Fenster überzogen hätte. Eine Sperre setzt sie auf `0`,
ein festgehaltener Nachtplan hält sie mit fest.

## Regen aus der Ecowitt-Weiche (Einstellung, ab Werk aus)

Wer das Plugin **Ecowitt-Weiche** betreibt, kann dessen *Regen des Tages* als
lokale Regenquelle nehmen: Reiter Einstellungen, Abschnitt „Regen aus der
Ecowitt-Weiche“. Ab Werk ist das aus; eine eingerichtete Anlage rechnet nach
dem Update wie vorher.

* **Quelle:** der Endpunkt der Ecowitt-Weiche,
  `http://127.0.0.1:<Webserver-Port>/plugins/<Ordner>/live.php[?token=…]`
  (Ordner ab Werk `ecowittweiche`; Token nur, wenn dort eines hinterlegt ist).
  Die Dateien der anderen Linie werden nie gelesen.
* **Wert:** Kennung `0x10` (Regen des Tages) aus der Liste `rain`, sonst
  `piezoRain`, mit Einheit `mm` oder `in`. Gemessen ist die Kennung an einem
  GW3000A gegen die Hersteller-App (siehe `templates/quellen.json`,
  „kennungen“).
* **Vorrang:** vor der bisherigen Quelle (Zuordnung `regen_tag` im Reiter
  Quellen, sonst Open-Meteo).
* **Ausfall:** antwortet die Ecowitt-Weiche nicht (keine Antwort, 403, 404,
  503) oder liefert sie keinen lesbaren Wert, gilt in diesem Rechengang die
  bisherige Quelle. Die Zeile „Regen aus der Ecowitt-Weiche“ im Reiter Test
  nennt Grund und Ersatzquelle, das Protokoll höchstens einmal je Stunde.
* **Unberührt:** die Regenvorhersage kommt weiter von Open-Meteo. Fällt
  Open-Meteo aus, bleibt wie bisher der letzte gute Plan stehen und `ok` geht
  auf 0 — die Ecowitt-Weiche ersetzt keine Vorhersage.
* Ein Wert „Regen der letzten 24 Stunden“ wird nicht übernommen: die
  Bilanz rechnet tageweise, und eine Kennung dafür ist an keinem Gerät dieses
  Hauses belegt.

## GARDENA-Ventile direkt (Einstellung, ab Werk aus)

Wer seine GARDENA-Ventile über das Plugin **GardenaSmartSystem** (ab 1.2.13)
betreibt, kann sie von der Bewässerung direkt öffnen und schließen lassen,
statt über den Bewässerungsbaustein in Loxone. Ab Werk ist das aus, und jede
Zone steht auf „über Loxone“; eine eingerichtete Anlage verhält sich nach dem
Update wie vorher.

* **Einrichten:** in GARDENA die „Schnittstelle für die Bewässerung“
  einschalten und das Ventil-Token abschreiben. Hier im Reiter Einstellungen
  „GARDENA-Ventile direkt“ anhaken, Ordner (ab Werk `gardenasmartsystem`),
  Ventil-Token und Höchstdauer je Öffnen (wie in GARDENA, ab Werk 60 min)
  eintragen. Im Reiter Zonen je Zone die Ausgabe „GARDENA-Ventil“ und den
  Gerätenamen aus der GARDENA-App wählen. Eine solche Zone gehört nicht mehr
  an den Loxone-Baustein, sonst gießen beide.
* **Aufruf:** `POST http://127.0.0.1:<Webserver-Port>/plugins/<Ordner>/index.php`
  mit `action=ventil`, `befehl=oeffnen` (Pflichtfeld `minuten`), `schliessen`
  oder `zustand` und `quelle=bewaesserung` — die Schnittstelle von GARDENA,
  nie dessen Dateien.
* **Ablauf:** zu Beginn des Gießfensters entsteht aus dem Plan der Nacht
  (eingefrorener Nachtplan, sonst der laufende) ein Fahrplan: die
  GARDENA-Zonen nacheinander mit ihrer Ventilzeit (`<zone>/sekunden`), so oft
  wie `durchlaeufe`, dazwischen die Pause. Nichts ragt über das Fensterende.
  Geöffnet wird nur, wenn der Plan gilt (`ok=1`, nicht älter als das
  Dreifache des Rechentakts) und keine Sperre greift — bei einem Ausfall der
  Wetterquelle wird nicht gegossen.
* **Nie ohne Dauer:** jedes Öffnen trägt `minuten` (aufgerundete Ventilzeit,
  höchstens die Höchstdauer; längere Ventilzeiten werden geteilt). Die
  GARDENA-Wolke schließt das Ventil danach selbst — auch wenn LoxBerry,
  GARDENA oder das Netz mitten im Lauf ausfallen. Zusätzlich geht
  `schliessen` hinaus: am Ende jeder Zone, bei einer Sperre, am Fensterende,
  beim Ausschalten und beim Beenden des Dienstes.
* **Gezählt wird nur, was angenommen ist:** HTTP 200 mit `OK=1` und
  `GESENDET=1` oder `UNVERAENDERT=1` (derselbe Befehl lief binnen 60 s schon,
  etwa aus Loxone), und nur die Zeit bis zum Schließen — mit gemessener
  Becherprobe als Millimeter in der Bilanz. Jede andere Antwort (409 etwa für
  „Schnittstelle aus“, „Plugin aus“ oder ein Gerät mit mehreren Ventilen,
  403 für das Token, 404, 429, 503, keine Antwort binnen 45 s) steht mit
  Code und Grund im Protokoll und im Reiter Test, und die Zone gilt als
  **nicht** gegossen; ihr Defizit bleibt für die nächste Nacht. Nach einer
  Zeitüberschreitung fragt der Dienst `zustand` und schließt vorsorglich,
  statt blind zu wiederholen.
* **Reiter Test:** je GARDENA-Zone „GARDENA-Ventil erreichbar, Token passt“
  (fragt nur `zustand`, öffnet nie) und „GARDENA-Lauf“ mit dem Ergebnis der
  letzten Nacht.
* **Ventil-Token** wie ein Kennwort: Kennwortfeld, leer lassen heißt
  unverändert, ein Haken löscht es; nie in einer Adresse, nie im Protokoll,
  nie in „Einstellungen sichern“. Beim Zurückspielen gilt das gespeicherte
  weiter; eine Datei, die eines trägt, wird abgewiesen.
* **Grenzen:** GARDENA nimmt höchstens 30 schaltende Befehle je Stunde an
  (gemeinsam mit Loxone); jede Zone kostet zwei. Laufen Zonen gemischt über
  Loxone und über GARDENA, beginnt der GARDENA-Fahrplan ebenfalls mit dem
  Fenster — beide können dann gleichzeitig Wasser ziehen. Nicht gemessen an
  der echten Wolke und an echten Ventilen.

## Sprachausgabe (Einstellung, ab Werk aus)

Seit 0.9.38 kann die Bewässerung über die gemeinsame Sprachausgabe der Plugins
dieses Hauses ansagen – über den Loxone Music Server, MusicServer4Home, eine eigene
Adressvorlage, Alexa-NG oder Google-Lautsprecher (Chromecast 4 Lox NG). Ab Werk ist
die Ausgabe aus (Reiter Einstellungen, Abschnitt „Sprachausgabe“).

* **Anlässe**, je ein Haken: der GARDENA-Lauf einer Nacht ist beendet (einmal je
  Nacht), und ein GARDENA-Ventil öffnet oder schließt nicht (einmal je Störung und
  Ventil; erst wenn das Ventil wieder öffnet bzw. schließt, wird die nächste
  Störung dieser Art angesagt). Angesagt wird nur, was der Dienst selbst schaltet;
  Zonen über Loxone kennt er nur als Plan.
* Der Satz kommt aus der Sprachdatei (deutsch/englisch). Ins Protokoll kommt nur das
  Ergebnis, nie der Satz. Adresse und Vorlage müssen im Heimnetz liegen.
* Testansage und Prüfzeile im Reiter Test. Die Sprechtoken für Alexa-NG und
  Chromecast 4 Lox NG stehen nie in der Seite, im Protokoll oder in „Einstellungen
  sichern“; eine Datei, die eines trägt, wird abgewiesen.

## Reiter Test: Wetterquelle und letzter guter Plan

Die Zeile „Wetterquelle“ sagt, ob Open-Meteo liefert und **von wann der letzte
gute Plan stammt** (`hh:mm`, an einem anderen Tag mit Datum). Fällt die
Quelle aus, steht dort seit wann und warum; es gilt dann der letzte gute Plan,
und `ok` steht auf 0.

## Beanstandung und Sicherung

* Wird beim Speichern ein Feld beanstandet, wird **nichts** gespeichert —
  auch die übrigen Werte des Formulars nicht. Die eingetippten Werte stehen
  danach wieder im Formular, das beanstandete Feld ist rot umrandet
  (Einstellungen, MQTT, Quellen, Zonen, Becherprobe). Das Token der
  Ecowitt-Weiche und das Ventil-Token für GARDENA kommen nie ins Formular
  zurück; das Ventil-Token steht auch nie in der Sicherung.
* „Einstellungen sichern“ prüft die eigene Sicherung mit derselben Prüfung
  wie das Zurückspielen. Würde ein gespeicherter Wert abgewiesen, steht am
  Knopf eine gelbe Warnung mit den Namen der Werte; die Datei wird trotzdem
  vollständig geliefert und trägt `_warnung` (nur Namen, nie Werte).

## Millimeter kann es rechnen, Liter nur mit Messung

Für Liter und Minuten braucht es die Niederschlagsrate der Regner. Die steht in
keinem Katalog verlässlich. Deshalb gibt es die **Becherprobe**: Behälter
aufstellen, Zone laufen lassen, Höhe messen, eintragen. Bis dahin sind alle
Liter- und Minutenangaben mit einem Stern als geschätzt markiert — auch am
Endpunkt (`geschaetzt: 1`).

**Der Durchmesser der Behälter ist gleichgültig.** Das Plugin rechnet
`Rate = Höhe / Laufzeit` — es nimmt die Höhe, nicht das Volumen, und in einem
geraden Gefäß kürzt sich die Öffnungsfläche heraus. Ein breiter Becher fängt
mehr Wasser und verteilt es über entsprechend mehr Fläche.

Entscheidend ist stattdessen dreierlei:

* **Senkrechte Wände.** Ein konischer Eimer fängt über die weite Öffnung und
  sammelt in einen engeren Querschnitt: die Höhe liest sich zu hoch, die Rate
  kommt zu hoch heraus, und das Plugin gießt dauerhaft zu wenig — derselbe
  Fehler wie gar keine Messung, nur unsichtbar.
* **Genug Millimeter.** Der Ablesefehler liegt bei etwa 0,5 mm, unabhängig von
  der Bechergröße. Bei 5 mm sind das ±10 %, bei 2,5 mm ±20 %. Richtwerte:
  Sprühdüsen 15 Minuten, Viereck-, Impuls- und Versenkregner 30.
* **Mehrere Becher**, über die Zone verteilt, auf Pflanzenhöhe, waagerecht,
  nicht unmittelbar neben dem Regner — und der Mittelwert wird eingetragen.

Bei **Perlschlauch und Tropfern** taugt die Becherprobe nicht, es fällt nichts
von oben. Dort wird der Durchfluss gemessen und auf die Fläche umgerechnet:
ein Liter je Quadratmeter ist genau ein Millimeter, also
`Rate [mm/h] = Durchfluss [l/h] / Fläche [m²]`. Das Ergebnis als Höhe mit
60 Minuten Laufzeit eintragen.

Wer nur einen Messbecher mit Milliliter-Strichen hat, braucht den Durchmesser
doch — dann gilt `Höhe [mm] = 10 · Volumen [ml] / Fläche [cm²]` mit
`Fläche = π · (d/2)²`. Bei 10 cm Durchmesser sind das 78,5 cm², ein Millimeter
also 7,85 ml.

## Aufbau

    bin/fao56.py              Verdunstung und Bodenwasserhaushalt,
                              mit Selbstprüfung gegen FAO-56 Beispiel 18
    bin/giessplan.py          Bedarf, Vorschau, Plan unter den Anlagengrenzen
    bin/quellen.py            Messwertbezug: MQTT, HTTP-JSON, Open-Meteo
    bin/bewaesserung_dienst.py  Dienst
    bin/ventil.py             GARDENA-Ventile direkt (Einstellung, ab Werk aus)
    templates/quellen.json    Messgrößen, Vorlagen, Einheiten — EINE Datei
    templates/pflanzen.json   Kc, Zr, p, Bodenkennwerte, Regnertypen
    webfrontend/htmlauth/     Oberfläche (neun Reiter)
    webfrontend/html/         Endpunkt (nur lesend) + Bibliothek

Kein Pflichtpaket. `paho-mqtt` ist freiwillig und nur für MQTT-Quellen nötig.

## Der Endpunkt kann nichts schalten

Er liefert Werte und sonst nichts. Ein Endpunkt im unangemeldeten Bereich, der
Wasser aufdrehen kann, wäre eine Angriffsfläche ohne Gegenwert — geschaltet
wird vom Bewässerungsbaustein im Miniserver. Daran ändert auch
„GARDENA-Ventile direkt“ nichts: dort schaltet der Dienst selbst, über die
Schnittstelle des Plugins GardenaSmartSystem; der Endpunkt bleibt lesend.

Die Bausteine der beiden Baustein-Listen aus dem Reiter *Einbindung in Loxone* stehen fertig verbunden
auf den Seiten „Bewässerung“ und „Bewässerung Zonen“ im [LoxBerry-Plugins Musterprojekt](https://github.com/timanders22/LoxBerry-Plugins-Musterprojekt),
einer gemeinsamen Projektdatei mit allen Plugin-Seiten und Vorlagen; die Zonen- und die
Rückmeldevorlage erzeugt das Plugin selbst (Reiter *Einbindung in Loxone*, Schritt 1).

## Neu in 0.9.23 — zwei Punkte aus einer Messung an der Anlage

* **Der Name der Vorlage wird nur noch übernommen, wenn wenigstens eine Größe
  aus ihr stammt.** Bis 0.9.22 wurde er bedingungslos gesetzt: Wer eine zweite
  Vorlage wählte, obwohl schon alles eingerichtet war, änderte damit **nur den
  Namen** — die Oberfläche nannte danach eine Vorlage, von der keine einzige
  Größe kam, und der Reiter Test las daraus eine falsche Ursache ab. Genau
  dieser Stand lag am 06.09.2026 auf der Anlage: eingetragen war
  `ecowitt_mqtt_direkt`, hinterlegt waren acht HTTP-Pfade, gelesen wurden
  0 von 8 Größen. Die Größen selbst überschreibt eine Vorlage schon lange nicht
  mehr (in 0.9.16 nachgemessen, dem ältesten hier vorliegenden Archiv) — es war
  allein der Name, der log.
* **Der Reiter „Quellen" zieht die Herkunft jetzt zusammen:** „Bei der letzten
  Rechnung (Zeitpunkt) kamen *N* von *M* eingerichteten Messgrößen von der
  Station." Je Größe stand „unlesbar" schon immer da; am 06.09.2026 standen
  acht davon untereinander, monatelang, und es ist niemandem aufgefallen —
  **eine Zahl fällt auf, eine Spalte nicht.** Kommt keine einzige Größe von der
  Station, sagt die Zeile ausdrücklich, dass mit Open-Meteo gerechnet wurde.
  Sie beurteilt die **letzte Rechnung**, nicht den Augenblick, und nennt deren
  Zeitpunkt mit — sonst stünde sie unmittelbar nach einer Änderung falsch da.

Beides ist Anzeige und Eingabepfad; an der Rechnung, am Dienst und am
MQTT-Weg ist nichts geändert.

## Neu in 0.9.22 — eine vollständige Durchsicht, 36 Befunde

0.9.22 ist keine neue Funktion, sondern eine Durchsicht: am 06.09.2026 wurde
die Fassung 0.9.21 von Grund auf gegengelesen und gemessen — beide
PHP-Fassungen, die Dienstschleife, der Installateur, der MQTT-Weg. Alles
Folgende ist gemessen, nicht vermutet.

**Was im Betrieb wirkt**

* **Ein gedeckelter Plan meldet nicht mehr „reicht".** Trug eine Zone eine
  eigene Laufzeit über der längsten zugelassenen Ventilzeit, kürzte das Plugin
  die Ventilzeit — und meldete an Loxone trotzdem `REICHT=1`. Über 720
  zulässige Einstellungen gemessen: 274 solche Fälle, im schlimmsten bekam die
  Zone 1,5 von 20 mm und galt als versorgt.
* **Sperre und Ventilzeit sagen auf beiden Wegen dasselbe.** Bei Frost, Wind
  oder Regen gingen über HTTP `GESPERRT=1` **und** `GIESSEN=1` gleichzeitig
  hinaus, während über MQTT `giessen=0` stand. Ebenso beim eingefrorenen
  Nachtplan: die Gesamtzahl kam aus dem eingefrorenen Plan, die Ventilzeit je
  Zone aus dem frisch gerechneten — sie änderte sich also mitten in der Nacht,
  obwohl der Plan festgehalten war.
* **Zustände gehen retained hinaus.** Bis 0.9.21 ging kein einziges Thema
  zurückbehalten hinaus; nach einem Neustart des Miniservers oder des Gateways
  standen alle Eingänge leer, bis der nächste Vollversand kam — frühestens
  zehn Minuten später. Jetzt gehen die Zustände zurückbehalten hinaus: neun der
  dreizehn allgemeinen Themen (`ok`, `giessen`, `reicht`, `gesperrt`,
  `sperrgrund` — seit 0.9.27 nicht mehr, siehe oben —, `plan_fest`, `deckt`,
  `durchlaeufe`, `noetige_durchlaeufe`) und
  drei der zehn Themen je Zone (`ok`, `sekunden`, `durchlaeufe`). Die übrigen
  vier allgemeinen (`et0`, `alter`, `ts`, `zaehler`) und sieben je Zone sind
  Messwerte mit Zeitbezug und gehen bewusst ohne Retain hinaus.
* **Ausfall ist erkennbar.** Neu sind `ts` (Zeitpunkt des Rechengangs) und
  `zaehler` (Lebenszeichen, 0…999). Das bisherige `alter` behält Name und
  Bedeutung, war über MQTT aber immer 0 — es entsteht im selben Augenblick wie
  der Zeitstempel, gegen den es rechnet. Ein gescheiterter Rechengang sendet
  jetzt `ok=0`, statt zu schweigen; eine Zone, die nicht rechnet, sendet
  `<zone>/ok = 0`, statt ihre alte Ventilzeit stehen zu lassen.
* **Der Broker wird wieder versucht.** Wies er die Anmeldung ab (falsches
  Kennwort, CONNACK 5), blieb der Dienst bis zum Neustart stumm. Jetzt wird
  erneut versucht — nach einer Minute, dann immer seltener, höchstens alle
  fünf Minuten.
* **Ein Thema, das später eingetragen wird, wird auch abonniert.** Wer den
  Dienst laufen ließ und danach seine Station einrichtete, las im Protokoll
  „wird neu abonniert" und bekam nie einen Wert.
* **Der Lückenfüller trägt einen Tag ohne ET0 wirklich nach.** Er übersprang
  ihn, weil der Tag „dasteht" — die Bilanz rechnete ihn dauerhaft als Tag ohne
  jede Verdunstung, also in Richtung zu wenig Wasser.
* **„Größtes Alter eines Stationswerts" wirkt.** Die Einstellung galt bisher
  nur für die Gießrückmeldung und die Bodenfeuchte; für Temperatur, Wind,
  Strahlung, Regen und Luftfeuchte galten unverändert 3600 s.
* **Der Takt wirkt sofort**, nicht erst nach einem Neustart des Dienstes.

**Beim Aktualisieren**

* **`postinstall.sh` prüfte die Konfiguration nie wirklich.** Die Prüfung, ob
  die vorhandene Datei lesbar ist, benutzte den Python-Pfad 59 Zeilen vor
  seiner Zuweisung — sie schlug also immer fehl, und die Zweitschrift wurde
  bedingungslos darüber kopiert. Gemessen: eine heile Konfiguration wurde von
  einer überholten Sicherung ersetzt.
* **`preupgrade.sh` bricht jetzt wirklich ab**, wenn es nicht sichern kann.
  Sein `exit 1` war für den Installateur nur eine Fehlerzeile; das Löschen der
  alten Installation lief danach trotzdem. Zusätzlich wird am Ende nachgezählt,
  ob wirklich gesichert wurde.
* **`postupgrade.sh` ist entfallen.** Es rief `postinstall.sh` ein zweites Mal
  auf — der Installateur ruft es ohnehin bei jedem Lauf.
* Die Rettung der Langzeitwerte bleibt liegen, wenn das Zurückholen scheiterte,
  statt weggeworfen zu werden. Die Fehlerausgabe des minütlichen Wächters geht
  ins Protokoll statt nach `/dev/null`.

**In der Oberfläche**

* Im Auswahlfeld „Regnertyp" stand ein Rest Quelltext — 48-mal in der Seite.
* Der Reiter „Einbindung in Loxone" zeigte zwei verschiedene Suchmuster für
  dasselbe Feld (die abzuschreibende Tabelle ohne Semikolon, die Bausteinliste
  darunter mit) und zwei verschiedene Namen für denselben virtuellen Eingang.
  Beides kommt jetzt aus einer Quelle. Dazu zwei neue Schritte
  (Ausfallerkennung, Gegenprobe) und der Satz, dass Loxone Config beim Import
  neu anlegt.
* Vier Bausteine hießen anders als im Loxone-Katalog — „Vergleicher" gibt es
  dort nicht.
* Die Spalte „Herkunft" nennt jetzt den Grund: bisher zeigte sie „Open-Meteo",
  auch wenn die Größe eingerichtet war und nur ein Pfad fehlte.
* Die Anzeigetexte der Tabellen (Bepflanzung, Boden, Regner, Messgrößen,
  Vorlagen) sind zweisprachig und in richtiger deutscher Schreibweise; bisher
  waren sie durchgehend deutsch und in Umschrift.
* Knopffarben nach Hausstandard, Dienststart grün, Vorlage-Knopf grau,
  „Jetzt rechnen" unter eigener Überschrift, die achtspaltige Standtabelle
  scrollbar.
* Drei neue Prüfzeilen im Reiter Test: Themenliste gegen Sendecode,
  Suchmuster mit Trennzeichen, Bausteinnamen gegen die Vorlagentitel.

**Sonst**

* Eine zurückgespielte Sicherungsdatei wird jetzt gegen dieselben
  Wertebereiche geprüft wie das Formular. Vorher wurden elf von elf
  unmöglichen Werten angenommen, darunter ein Breitengrad von 999.
* `zonen.json` wird mit 0600 geschrieben wie seine beiden Nachbarn.
* Dienstschleife und „Jetzt rechnen" rechnen nicht mehr gleichzeitig.

## Neu in 0.9.21 — drei Dinge, die eine Messung am Gerät gefunden hat

Am 05./06.09.2026 lief 0.9.19 zum ersten Mal seit 0.9.11 auf einer echten
Anlage und wurde dort nachgemessen. Drei Befunde, drei Korrekturen.

**1. Das Protokoll sagt jetzt einmal am Tag, ob die eigene Station greift.**
Auf der gemessenen Anlage lief das Plugin sechseinhalb Stunden mit
eingerichteter Wetterstation, empfing ihre Nachrichten im Minutentakt — und
übernahm **keinen einzigen Wert**. Jede Größe kam aus dem Modell, die eigene
Rechnung wurde in jedem Durchgang verworfen, und im Protokoll stand davon
nichts. Den Wächter dafür gab es, aber er hing an den Benachrichtigungen, und
die sind ab Werk aus. Jetzt steht die Lage im Protokoll, unabhängig davon —
genau einmal je Tag:

    Eigene Messquellen: 3 eingerichtet, KEIN einziger Wert uebernommen
    (rh_mittel, taupunkt, regen_stunde) - gerechnet wird mit dem Modell.
    Die Zuordnung im Reiter Quellen passt nicht mehr zu dem, was die
    Station sendet.

Gezählt wird gegen die **Zuordnung**, nicht gegen die angezeigte Herkunft: für
Tmin, Tmax, Feuchte, Wind, Strahlung und Tagesregen überschreibt der Rückfall
auf das Modell die Herkunft, bevor der Grund gemerkt wird. Wer nur dorthin
sieht, kann „nie eingerichtet" nicht von „eingerichtet und stumm"
unterscheiden — und genau das hat den Befund monatelang verdeckt. Dazu:
**„Jetzt rechnen" wirft die Tagesmarken nicht mehr weg.** Bis 0.9.20 setzte
der Knopf Meldezähler und Tagesmarke zurück; dieselbe Fehlerklasse, die 0.9.19
in der Dienstschleife behoben hat.

**2. Die Zweitschrift des Verlaufs steht auf 0600.** Beim Update sichert das
Plugin die Konfiguration neben den Ordner, damit der Installer sie nicht
mitlöscht. Für die drei Konfigurationsdateien wurde dabei ausdrücklich 0600
gesetzt — für den Verlauf nicht, und `cp -p` erbt die Rechte der Quelle. Am
Gerät gemessen: von vier Zweitschriften dieser Linie stand genau diese eine auf
0664. Im Verlauf steht kein Zugangsdatum und kein Token, aber der
Konfigurationszweig ist 0600, und eine Ausnahme, die niemand beabsichtigt hat,
ist keine.

**3. Die Meldung bei abgelehnter Broker-Anmeldung nennt den richtigen Grund.**
Gemessen mit einem einzigen Anmeldeversuch mit falschem Kennwort: der Broker
antwortet mit **CONNACK 5**, nicht mit 4 — mosquitto fasst „Kennwort falsch"
und „gar keine Anmeldung" zu einem Code zusammen. Der Text zu 5 fragte bisher
nur „verlangt der Broker eine Anmeldung?" und schickte damit an die falsche
Stelle, während der passende Text unter 4 stand und nie erreicht wurde. Jetzt
nennt die Zeile beide Fälle.

Für bestehende Anlagen ändert sich nichts an der Rechnung und nichts an den
MQTT-Themen.

## Neu in 0.9.20

Die erzeugte Loxone-Vorlage nannte das Plugin „Bewaesserung"; sie sagt jetzt
„Bewässerung", und der Titel in der Plugin-Verwaltung ebenso. Das MQTT-Thema
`loxone/bewaesserung/rasen` bleibt **unverändert** — ein umbenanntes Thema
bräche jeden virtuellen Eingang in Loxone und jeden gespeicherten Wert im
Broker, die daran hängen.

## Neu in 0.9.7

**Zuerst die einzige Änderung, die ohne Ihr Zutun greift.** Der neue Schalter
*Fehlende Tage im Verlauf nachtragen* steht ab Werk auf **an**. Grund: eine
Lücke im Verlauf ist kein Geschmack, sondern ein Messfehler. Der Dienst
schrieb nur den jeweils heutigen Tag; war der LoxBerry aus oder das Netz weg,
fehlte der Tag für immer, und die Fortschreibung übersprang ihn stillschweigend.

Gemessen an einer Zone mit 105 mm Speicher, vierzehn Tage trocken bei
ET0 5 mm/Tag: fehlen fünf Tage, sinkt der gemeldete Bedarf von **24,3 auf
9,2 mm** — auf 200 m² sind das **3 000 Liter**, die niemand ausbringt, weil das
Plugin sie nicht verlangt. Die Daten dafür holt der Dienst bei jedem Lauf
ohnehin mit (`past_days=10`) und warf sie bis 0.9.6 weg. Nachgetragen werden
nur Tage, die **gar nicht** dastehen; ein vorhandener Tag wird nie
überschrieben. Abschalten im Reiter Einstellungen — die 0 überlebt jedes
weitere Speichern, und der Reiter Test sagt, was gilt.

Alle übrigen neuen Funktionen sind **ab Werk aus** und ändern an einer
bestehenden Anlage nichts. Nachgemessen: 280 Werte aus vier Wetterlagen und
vier FAO-Rechnungen sind gegenüber 0.9.6 unverändert.

### Der schwerste Befund: die eigene Station machte die Rechnung schlechter

**Alle vier mitgelieferten Stationsvorlagen** — Ecowitt lokal, ecowitt2mqtt,
WeeWX und WeatherFlow — zeigten `tmin` und `tmax` auf **dieselbe Quelle**. Eine
Wetterstation liefert einen Momentanwert; FAO-56 rechnet mit Tiefst- und
Höchstwert des Tages. In der Rechnung kam damit Tmax − Tmin = 0 heraus.

Gemessen für einen Sommertag von 12 bis 28 °C ohne Strahlungsmesser:

    richtige Spanne     ET0 = 5,40 mm    (Rs = 25,8 MJ)
    tmin = tmax = 22    ET0 = 1,95 mm    (Rs =  0,0 MJ, denn Wurzel aus 0 ist 0)

Wer seine eigene Station nach Vorlage einrichtete, bekam eine dreifach zu
kleine Verdunstung — und zwar still, gekennzeichnet als „“ statt als
Fehler. Die Auflösung braucht keine Umstellung: der Dienst merkt sich den
Tagesverlauf je Messgröße und gibt für `tmin` das Minimum und für `tmax` das
Maximum des Tages zurück. Das ist in beiden Fällen richtig — auch wenn Ihre
Station einen echten Tagestiefstwert liefert, denn dessen Minimum über den Tag
ist derselbe Wert. Wind und Strahlung werden gemittelt; deckt die Messreihe
weniger als 18 Stunden ab, gilt der Mittelwert als zu dünn und die Größe fällt
auf Open-Meteo zurück.

### Die Bilanz erfährt jetzt, was ausgebracht wurde

Die Bilanzgleichung hatte seit jeher ein Feld für die Bewässerung — gefüllt
hat es nichts. Das Plugin schrieb den Wasserhaushalt fort, als würde nie
gegossen. Gemessen, vierzehn Tage trocken:

| | Defizit | Füllstand | Bedarf | Plan |
|---|---|---|---|---|
| ohne Rückmeldung | 63,2 mm | 40 % | 24,3 mm | 8 von 49 — „“ |
| mit 4 mm je Nacht | 10,5 mm | 90 % | 0,0 mm | „“ |

Tragen Sie im Reiter Zonen je Kreis ein **Rückmeldethema** ein und lassen Sie
Loxone dorthin die Laufminuten oder die fertigen Durchläufe der Nacht
schreiben. Kein neuer Endpunkt: der unangemeldete Bereich darf nichts
schreiben, und ein Endpunkt, der die Wasserbilanz verstellen kann, wäre eine
Angriffsfläche ohne Gegenwert. **Ohne Becherprobe bleibt die Rückmeldung
wirkungslos** — aus Laufzeit wird nur mit gemessener Rate eine Höhe, und eine
erfundene wäre je nach Regner um den Faktor sechzehn falsch.

### Ventilzeit je Zone — die Zahl für Tv1 bis Tv8

Bis 0.9.6 galt **eine** Zonendauer für alle Kreise, und der Plan gab **eine**
Durchlaufzahl aus. Die mitgelieferte Regnertabelle reicht von 4 mm/h
(Tropfer) bis 35 mm/h (Sprühdüsen) — Faktor neun. Gemessen an zwei Zonen mit
je 13,9 mm Bedarf und 240 s Dauer:

    Rasen (35 mm/h)          bekam 21,0 mm   ->  50 Prozent zu viel
    Tropfschlauchbeet (5)    bekam  3,0 mm   ->  80 Prozent zu wenig

Jede Zone kann jetzt eine eigene Dauer tragen, und der Plan rechnet je Zone
eine **Ventilzeit**: die Sekunden je Durchlauf, mit denen genau diese Zone
nach der geplanten Zahl von Durchläufen ihren Bedarf gedeckt hat. Für dasselbe
Beispiel: 239 s für die Sprühdüsen, 1 674 s für den Tropfschlauch. Das ist die
Zahl, die auf Tv1 bis Tv8 des Bewässerungsbausteins gehört. Reicht die längste
erlaubte Ventilzeit nicht, wird die Zone **benannt** statt beschönigt.

### Frost, Sturm, Starkregen — drei Sperren, alle ab Werk aus

Jeder Vorschautag trug bereits Tiefsttemperatur und Wind; gelesen wurden nur
Verdunstung und Regen. Die Messgröße *Regenrate* war im Reiter Quellen
zuordenbar und wurde von **keiner Zeile Code** gelesen. Alle drei Sperren
lassen sich jetzt einschalten; eingeschaltet setzen sie die Durchläufe auf
null und nennen den Grund — was ohne die Sperre nötig gewesen wäre, steht
daneben. **Ohne Daten wird nie gesperrt:** eine Sperre aus einem Netzausfall
abzuleiten hieße, den Garten trockenzulegen.

### Weiteres

- **Der Dienst läuft nach einem Update wieder an.** `preupgrade.sh` hielt ihn
  über `dienst.sh stop` an, und `stop` entfernt den Sollmerker, an dem der
  minütliche Wächter hängt. `postinstall.sh` rief niemals `start`. Nach **jedem**
  Update stand das Plugin still, bis jemand die Oberfläche öffnete — und weil
  der Endpunkt weiter den letzten Stand auslieferte, sah das in Loxone nicht
  nach einem Defekt aus, sondern nach einem ruhigen Garten. Ein bewusst
  angehaltener Dienst bleibt angehalten.
- **Reiter Verlauf.** Die Verlaufsdatei hält bis zu 400 Tage und wurde bis
  0.9.6 an genau einer Stelle benutzt: um die Tage zu *zählen*. Jetzt stehen
  Verdunstung, Regen und ausgebrachte Menge Tag für Tag da, mit Summen.
- **`?selftest=1` am Endpunkt** — die Tokenprobe des Hausstandards, ohne jede
  Wirkung. Und der **Reiter Test ruft den eigenen Endpunkt wirklich auf**, mit
  drei Ausgängen: Haken, Kreuz mit Code, und *Hinweis* statt Kreuz, wenn gar
  keine Antwort kommt — ein Webserver, der eine Anfrage zugleich bearbeitet,
  kann sich beim Seitenaufbau nicht selbst aufrufen.
- **Der Reiter Quellen zeigt, was zuletzt angekommen ist.** Zwei Vorlagen
  sagten das seit jeher zu; die dafür vorgesehene Datei wurde nie geschrieben.
- **Drei Gründe hatten keinen Satz.** `rate_fehlt`, `rate_fehlt_teilweise` und
  `fenster_ungueltig` fehlten in **beiden** Sprachdateien — im Reiter Test
  stand buchstäblich „“. Ausgerechnet der Fall, den der
  Quelltext als den gefährlichsten des Moduls bezeichnet. Und die Zonen ohne
  Niederschlagsrate werden jetzt mit Namen genannt, wie es seit 0.9.1 zugesagt
  war.
- **Die feste Rechenzeit gibt es wirklich.** Der Schlüssel `rechenzeit` stand
  seit 0.9.0 mit dem Kommentar „“ in der
  Vorgabeliste und wurde von keiner Zeile gelesen.
- **Ein Bodenfeuchtefühler altert jetzt.** Er wurde am Verfallsdatum vorbei
  gelesen, das für jede andere Messgröße gilt; ein bei „“ stehengebliebener
  Fühler hätte die Bewässerung auf Dauer abgeschaltet. Dasselbe für die
  HTTP-Quelle, die gar keine Altersgrenze hatte.
- **Zwei Eingaben ohne Wirkung sind jetzt erreichbar:** der
  Oberflächenabfluss-Anteil je Zone (Hanglage) und das Sensorgewicht. Beide
  wurden von der Rechnung gelesen und hatten kein Eingabefeld.
- **Das Datum der Becherprobe überlebt das Speichern.** Es wurde geschrieben
  und beim nächsten Speichern der Zonentabelle still gelöscht.
- **MQTT:** `alter` stand fest auf 0 und meldete als retained-Wert für immer
  „“. `et0` wurde bei fehlgeschlagener Rechnung als 0
  gesendet. Und `<zone>/defizit_mm` trug den *Bedarf*, während das gleichnamige
  Feld am HTTP-Endpunkt das *Defizit* führt — gemessen lagen sie um den Faktor
  5,4 auseinander. Das Thema behält seine Bedeutung; daneben stehen jetzt die
  eindeutig benannten `bedarf_mm` und `dr_mm`.
- **Der Pflanzenbeiwert lässt sich an trockene Luft und Wind anpassen**
  (FAO-56, Gl. 62) — nur mit eingetragener Pflanzenhöhe, sonst ändert sich
  nichts. Die Größenordnung, gerechnet: +4,6 % beim Rasen, +6,4 % bei Tomaten
  an einem heißen, trockenen, windigen Tag.
- **Meldungen** über den Benachrichtigungsbereich von LoxBerry, wenn die
  Anlage mehrere Tage nicht nachkommt oder die Station schweigt. Ab Werk aus.
- **Der Dienst liest Änderungen ohne Neustart.** Wer im Reiter Quellen ein
  Thema änderte, änderte bis 0.9.6 nichts, bis jemand den Dienst neu startete.
- **Das Protokoll stand doppelt in der Datei** — ein Aufnehmer auf die
  Logdatei und einer auf die Standardausgabe, die `dienst.sh` in dieselbe
  Datei umleitet.

### Wie das geprüft wurde

- Die Selbstprüfungen der drei Rechenmodule laufen durch (FAO-56 Beispiel 18
  unverändert bei 3,88 mm/Tag).
- 41 Wirkungsprüfungen gegen den vollständigen Rechengang, gegen einen
  nachgebauten LoxBerry-Baum und mit fester statt echter Wetterantwort.
- Acht Prüfungen für Installation und Update, samt der Gegenfälle.
- **Und jede der sechzehn Korrekturen ist geeicht:** einzeln zurückgebaut,
  und die zugehörige Prüfung wird rot. Eine Prüfung, die auch ohne die
  Korrektur grün bleibt, prüft nichts — zwei Zeilen sind dabei aufgeflogen und
  wieder entfernt worden, weil sie beweisbar wirkungslos waren.
- 280 Werte aus 0.9.6 und 0.9.7 Zahl für Zahl verglichen: null Abweichungen.

### Was diese Fassung *nicht* beantwortet

Alles hier ist gegen Prüfstände gemessen, nicht an einer laufenden Anlage. Ob
die Rückmeldung aus **Ihrem** Miniserver ankommt, ob die Themen zu **Ihrer**
Wetterstation passen und ob die Ventilzeiten Ihre Regner richtig treffen, zeigt
erst der Betrieb.

## Die Fassungen dazwischen

Diese Datei sprang von 0.9.1 auf 0.9.7. Die Anmerkungen zu 0.9.2 bis 0.9.6
stehen hier in Kurzform; für **0.9.8 bis 0.9.16** stehen sie
ausschließlich auf den Release-Seiten des Repositoriums. Der Satz
„damit die Reihe vollständig ist“ stand hier bis 0.9.18 und
war seit 0.9.8 falsch — eine Zusage, die zehn Fassungen lang niemand
eingelöst hat.

**0.9.2 — übersetzbare Hilfe.** Die Hilfeseite trug ihren Text fest
verdrahtet in `help.html`, auf Deutsch. Wer das Plugin auf Englisch benutzte,
bekam die Hilfe trotzdem auf Deutsch. Jetzt stehen dort nur noch Platzhalter,
der Text in `templates/lang/help_de.ini` und `help_en.ini`.

**0.9.3 — Deinstallation ohne fest verdrahteten Systempfad.** Fand das
Deinstallationsskript die LoxBerry-Wurzel weder über das fünfte Argument noch
über die Umgebung, fiel es auf einen festen Pfad zurück — der ins Leere zeigt,
sobald LoxBerry anderswo installiert ist, und zwar beim Aufräumen, also genau
dann, wenn niemand mehr hinsieht.

**0.9.4 wurde nie veröffentlicht.** Die Nummer fehlt in der Release-Reihe.

**0.9.5 — Sprachdateien nach Hausstandard neu erzeugt.** Jeder Wert in
doppelten Anführungszeichen, damit `parse_ini_file` an einem Semikolon nichts
abschneidet, und kein Schlüssel doppelt im selben Abschnitt.

**0.9.6 — Textpflege, keine Verhaltensänderung.** Die damals
betroffenen Umschreibungen durch echte Umlaute ersetzt; nur Sprachdateien.
(Vollständig war das nicht: zehn Wertzeilen blieben stehen und sind
erst in 0.9.19 nachgezogen worden. Der Satz hier nannte zwei Wörter
als Beispiel, die beide noch dastanden.) Dazu eine
Richtigstellung in der `LICENSE`, die als Urheber „“
nannte — ein Übernahmefehler aus einer Vorlage.

## Neu in 0.9.1

Eine Durchsicht hat neun Stellen zutage gefördert. Keine davon ändert das
Verhalten bei heilen Daten — die FAO-56-Rechnung liefert für das
veröffentlichte Beispiel 18 unverändert 3,88 mm/Tag.

**Die schwerwiegendste zuerst:** `postinstall.sh` setzte die Rechte der
Konfigurationsdateien, aber nie den **Eigentümer**. LoxBerry führt das Skript
als `root` aus; alles, was dabei entsteht — die mit `echo {} >` angelegten
Dateien ebenso wie die mit `cp -p` aus der Sicherung zurückgeholten — gehörte
danach `root`. Oberfläche und Dienst laufen als `loxberry` und konnten lesen,
aber nicht schreiben. Wer nach der Installation eine Zone anlegte und auf
Speichern klickte, verlor die Eingabe. Das betraf nicht nur das Update, sondern
schon die Erstinstallation. Jetzt steht dort ein `chown -R loxberry:loxberry`.

- **Eine Zone ohne gemessene Niederschlagsrate wird benannt, nicht
  verschwiegen.** Bisher ergab sie null nötige Durchläufe, und weil der Plan
  nur die größte Zahl nimmt, stand am Ende `kein_bedarf` — eine durstige Zone
  wurde als versorgt gemeldet. Jetzt lautet der Grund `rate_fehlt`, und die
  betroffene Zone steht mit Namen dabei. Geraten wird nichts: eine erfundene
  Laufzeit wäre je nach Regner um den Faktor sechzehn falsch.
- **Gleiche Anfangs- und Endzeit des Gießfensters ergibt 0 Minuten, nicht
  1440.** `08:00 bis 08:00` fiel bisher in den Mitternachtszweig und kam als
  volle 24 Stunden heraus. Die Oberfläche weist die Eingabe jetzt schon beim
  Speichern zurück und nennt die gemeinte Schreibweise (`00:00` bis `23:59`).
- **Der Tagesindex folgt dem echten Kalender.** Er wurde immer mit dem Jahr
  2001 gebildet; in einem Schaltjahr lag dadurch jeder Tag ab dem 1. März um
  eine Nummer zu niedrig, und die extraterrestrische Strahlung wich um bis zu
  1,4 Prozent ab. Der Teiler 365 in Gleichung 24 bleibt, wie er ist — so
  definiert ihn das Standardwerk, und ihn auf 366 zu setzen würde den Fehler
  vergrößern, nicht verkleinern.
- **`publish` vor der MQTT-Zeile.** Das Verb fehlte hier als einzigem Plugin
  dieser Reihe. Dazu werden Zeilenumbrüche aus den Werten und Leerzeichen aus
  den Themennamen entfernt — eine Zone namens „“ hätte das Thema
  sonst mitten im Namen abgeschnitten.
- **Ein Zonenfehler heißt nicht mehr „“.** Der Endpunkt
  unterschied nicht zwischen einem falschen Zonenschlüssel und einer Zone, die
  sich nicht rechnen ließ. Wer das in Loxone sah, suchte einen Tippfehler, den
  es nicht gab. Jetzt gibt es `ZONE_UNBEKANNT`, `NOCH_NICHT_GERECHNET` und
  `BERECHNUNGSFEHLER`, jeweils mit Klartext.
- **Das Aktionstoken entsteht hinter einer Dateisperre**, das Protokoll wird
  mit `LOCK_EX` geschrieben, und die Zeitzone wird ausdrücklich gesetzt — sonst
  standen PHP- und Python-Zeilen mit Versatz nebeneinander in derselben Datei.
  Die Rotation überlässt PHP jetzt dem Dienst, solange dieser läuft: kürzte PHP
  die Datei unter dem offenen Dateizeiger des Dienstes, entstand davor ein Loch
  aus Null-Bytes.
- **Nebendateien beim atomaren Schreiben sind eindeutig** (Prozessnummer im
  Namen), in PHP wie in Python. `<datei>.tmp` kollidierte, sobald neben dem
  Dienst ein zweiter Lauf über „“ schrieb. Python macht zusätzlich
  ein `fsync`, bevor umbenannt wird.
- **Open-Meteo wirft nicht mehr durch.** Die Zeitgrenze wurde bereits im Dienst
  abgefangen; die Funktion gibt jetzt selbst ein leeres, wohlgeformtes Ergebnis
  zurück, damit sie auch von anderer Stelle gefahrlos aufrufbar ist.
- **Eingehende MQTT-Nutzlasten werden nur einmal zerlegt.** Gemessen: 100
  Abfragen auf dieselbe Nutzlast brauchen jetzt einen `json.loads`-Aufruf statt
  hundert. Der Zeitgewinn ist klein — der eigentliche ist, dass eine kaputte
  Nutzlast einmal als kaputt erkannt wird.

**Oberfläche nach Hausstandard:** 25 Bedienelemente hatten kein
`data-role="none"` und wurden vom jQuery-Mobile-Thema umgezeichnet; keines der
zehn Formulare hatte `action="index.php"`, sodass ein Klick auf Speichern bei
Aufruf über das Verzeichnis auf der LoxBerry-Startseite landete; die Reiter
waren `href="#"` und ohne JavaScript unerreichbar. Alle drei sind behoben.
Die drei `__pycache__`-Dateien sind aus dem Archiv entfernt.


### Nachtrag zu 0.9.1

- **Mikroklima-Faktor je Zone.** `ETc = Kc · ET0` unterstellt die freie Fläche
  der Grasreferenz; ein Garten ist das selten. Der Faktor korrigiert das
  optional: leer oder 1,0 ändert nichts, 0,8 Halbschatten, 0,6 Nordseite,
  0,4 dichter Vollschatten. Nach oben gilt dasselbe und wird meist vergessen:
  1,2 bis 1,3 vor einer Südmauer oder im Kiesbeet. Er wirkt auf ETc, nicht auf
  ET0 — die Referenzverdunstung am Standort bleibt für alle Zonen dieselbe
  Zahl, sie je Zone zu verbiegen wäre eine Falschaussage über das Wetter. Eine
  0 gilt als „“, nicht als „“.
- **Der Dienst läuft jetzt auch ohne virtuelle Python-Umgebung.**
  `postinstall.sh` sagte zu: „Das Plugin läuft trotzdem — dann aber ohne
  MQTT-Quellen“, falls sich die Umgebung nicht anlegen lässt (etwa ohne das
  Paket `python3-venv`). `dienst.sh` hielt sich nicht daran: es bestand auf
  `venv/bin/python3` und verweigerte den Start mit „“.
  Die Installation meldete also Erfolg, und der Dienst lief nie an — auch der
  Reiter Test schlug fehl, mit einem Hinweis auf die falsche Ursache. Jetzt ist
  der System-Python die Rückfallebene, und der Selbsttest nennt, welcher
  Interpreter läuft und wo `paho-mqtt` dann liegen müsste.

## Fassung 0.9.19 — die Durchsicht vom 04./05.09.2026

Eine vollstaendige Gegenlesung der Fassung 0.9.18. Der Reihe nach, mit dem,
was gemessen wurde:

**Der Endpunkt legt nichts mehr an.** `bw_config()` las die Konfiguration und
holte sie dabei aus der Zweitschrift zurueck — auch aus dem
unangemeldeten Bereich, und zwar **vor** der Tokenpruefung. Ein Aufruf ohne
Token aus dem Netz hat damit Verzeichnis und Konfigurationsdatei erzeugt
(gemessen in neun Lagen unter PHP 7.4 und 8.4). Der Endpunkt ruft jetzt
`bw_config(false)`, und der Kopfkommentar der Datei sagt wieder die Wahrheit.

**Eine beschaedigte Konfiguration wird erkannt.** Bisher gaben „gibt es
nicht“ und „ist unlesbar“ dasselbe zurueck: ein leeres Feld,
ohne eine Zeile im Protokoll. Der Endpunkt antwortete dann dauerhaft
`KEIN_TOKEN_GESETZT`, und der naechste Speichervorgang kopierte die
Werkseinstellungen ueber die Zweitschrift. Jetzt wird die kaputte Datei als
`.kaputt.<Zeitstempel>` beiseitegelegt, einmal gemeldet und — wenn die
Zweitschrift ein Aktionstoken traegt — daraus wiederhergestellt. Der
Reiter Test hat dafuer eine neue Pflichtzeile mit fuenf Ausgaengen.

**Der Aktualisierungsfall ist kein Schaden mehr.** Eine Konfiguration, die nur
`{}` enthaelt, ist der Zustand jeder bestehenden Anlage nach einem Update.
Bisher wurde sie durch die Zweitschrift ersetzt; entschieden wird jetzt nach
dem Inhalt, nicht nach der Form.

**Die Sicherungsdatei wird auf ihre Werte geprueft.** Bisher wurden nur die
Schluessel angesehen. Gemessen gingen ein Feld, ein `null`, ein
Zeilenumbruch, 100 000 Zeichen und `"sofort"` als Taktzeit anstandslos durch
— sieben von vierzehn Faellen. Und eine Datei ohne `aktionstoken` setzte
es beim Zurueckspielen auf leer, womit jede im Miniserver eingetragene
Adresse stumm ungueltig wurde; das laufende Token wird jetzt behalten.

**Die Anmeldung am Broker wird ausgewertet.** Der Rueckgabecode des
MQTT-Verbindungsaufbaus fiel bisher unter den Tisch: ein Broker, der die
Anmeldung ablehnt (CONNACK 4 oder 5), erzeugte dieselbe Protokollzeile
„Mit dem Broker verbunden“ wie ein gelungener Anlauf. Es kam nie
eine Nachricht an, und das Protokoll sagte das Gegenteil.

**Die Tageswerte ueberleben das Update wirklich.** `postinstall.sh` startete
den Dienst, **bevor** `tagesextreme.json` zurueckgelegt wurde. Der Dienst
liest die Datei beim Anlauf und schreibt sie im ersten Rechengang zurueck
— die Rettung war damit wirkungslos. Der Block steht jetzt vor dem
Dienststart, und `nachtplan.json` und `zustand.json` werden mitgerettet.

**Ein MQTT-Feld ohne Pfad wird abgewiesen.** Traegt die Nachricht mehrere
Werte (JSON oder die Feldliste des Ecowitt-Uploadprotokolls) und ist kein
Pfad eingetragen, ging bisher die ganze Zeichenkette an die Zahlenauswertung
— gemessen wurde daraus `123.0`, gelesen aus `PASSKEY=ABC123`. Jetzt
gibt es dafuer den Grund `pfad_fehlt`.

**Die Selbstpruefung laeuft nur im offenen Reiter.** Sie ruft den eigenen
Endpunkt ueber das Netz auf, mit fuenf Sekunden Zeitgrenze, und lief bei
jedem Seitenaufbau — gemessen 3,5 s je Aufruf des Reiters Einstellungen.

**Sperren wirken auch auf die Ventilzeit.** Bei Frost wurden die Durchlaeufe
auf null gesetzt, die Ventilzeit je Zone aber unveraendert veroeffentlicht.
Und ein eingefrorener Nachtplan schlug die Sperre: `gesperrt=1` und
`giessen=1` standen gleichzeitig in der Meldung.

Dazu 16 kleinere Berichtigungen, darunter der zerbrochene
Bestaetigungsdialog am Knopf „neues Token“ (die Rueckfrage entfiel
ersatzlos), Zonen ab der neunten, die jedes Speichern still verlor, drei
CSS-Klassen ohne Definition, zehn Zeilen mit ASCII-Umschrift in der
deutschen Sprachdatei und eine Beispieladresse aus dem Heimnetz.

Neu im Reiter Test: **Ist die Konfiguration heil?**, **Tragen alle Formulare
das Merkmal gegen fremde Absender?**, **Nennt jede Legende genau die
Knopffarben ihres Reiters?** und **Ist die erzeugbare Loxone-Vorlage
wohlgeformt?** — die dritte ersetzt eine Pruefung, die das Hauswerkzeug
an dieser Linie nicht durchfuehren kann, weil sie eine andere
Klassenschreibweise benutzt.

**Nicht geprueft:** nichts davon ist an einer Anlage gemessen. Die letzte
Fassung, die auf echter Hardware lief, ist 0.9.11.

## Fassung 0.9.17 — der Stat-Zwischenspeicher
Die Protokollkappung (512 000 Byte) stand in
`webfrontend/html/bw_lib.php:570`, `webfrontend/html/bw_lib.php:575`. PHP
merkt sich aber die Antworten von `stat()`: innerhalb **eines** Prozesses
sieht `filesize()` die erste Größe und danach nie wieder eine neue —
`file_put_contents(…, FILE_APPEND)` macht den Eintrag nicht ungültig. Die
Kappung fällt dann still aus.

Gemessen am 29.08.2026, 20 000 Zeilen im selben Prozess:

| | ohne `clearstatcache` | mit |
|---|---|---|
| PHP 7.4.33 | 1 220 000 Byte, **nicht gekappt** | 220 332 Byte, gekappt |
| PHP 8.4.24 | 220 332 Byte, gekappt | 220 332 Byte, gekappt |

Die beiden PHP-Fassungen verhalten sich also verschieden — und LoxBerry 3.x
fährt 7.4. Wer nur unter 8.4 misst, sieht den Fehler nie. Folgen hatte das
hier nicht: die Aufrufer sind kurzlebig, und ein **frischer** Prozess kappt
richtig. Eine Funktion darf aber nicht davon abhängen, wer sie wie oft ruft.

Ein `clearstatcache` stand hier schon **unter der Sperre** — erreicht wurde
es nur nie, weil bereits das äußere Tor am veralteten Wert hängenblieb.
Gemessen mit genau diesem Bau: 1 220 000 Byte, ungekappt.

Abhilfe: `clearstatcache(true, …)` **vor** dem Tor; der zweite Parameter
beschränkt das Leeren auf diese eine Datei. Dasselbe Muster tragen Robonect,
Saugroboter, SignalBot, Octopus, Sprachsteuerung und WärmepumpeCloud schon
länger — es ist am 29.08.2026 im ganzen Bestand nachgezogen worden.

## Grundlage

FAO Irrigation and Drainage Paper 56 (Allen, Pereira, Raes, Smith), Kapitel 4
und 8. Vorhersagedaten von Open-Meteo — kostenlos und ohne Schlüssel für nicht
gewerbliche Nutzung, ebenfalls nach FAO-56 Penman-Monteith gerechnet.

