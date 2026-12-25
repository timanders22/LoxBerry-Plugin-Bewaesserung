#!/bin/bash
# Bewaesserung vorausschauend - preupgrade
# command <TEMPFOLDER> <NAME> <FOLDER> <VERSION> <BASEFOLDER>
#
# Gesichert werden Konfiguration, Zonen, Quellenzuordnung UND der Verlauf.
# Der Verlauf ist der Wasserhaushalt der letzten Wochen - geht er verloren,
# faengt die Bilanz bei Null an und giesst erst einmal zu wenig.
# [upgrade_daten] Argumente des Installers festhalten - unten sichert der gemeinsame Baustein
# [upgrade_daten] upgrade_daten.sh (neben diesem Skript) den ganzen Datenordner.
UPGD_ORDNER="$3"; UPGD_WURZEL="$5"
[ -f "$(dirname "$0")/upgrade_daten.sh" ] || { echo "<FAIL> Der Baustein upgrade_daten.sh fehlt neben $(basename "$0") - das Paket ist unvollstaendig, nichts angefasst."; exit 2; }

ARGV3=$3
ARGV5=$5
PFOLDER="${ARGV3:-bewaesserung}"
# 0.9.49: dieselbe Pruefung wie preinstall.sh - ein Ordnername mit "/" waere ein Pfad hinaus (Bauart MGiSmart).
case "$PFOLDER" in
    ''|.|..|*/*) echo "<FAIL> Unbrauchbarer Ordnername '$PFOLDER' - nichts angelegt."; exit 2 ;;
esac
BASE="${ARGV5:-$LBHOMEDIR}"
# Ohne diese Rueckfallebene arbeitet das Skript bei leerem $BASE als root
# auf /data/plugins/... - es legte Verzeichnisse im Wurzelverzeichnis an,
# und KEINE Sicherung griff. postinstall.sh und uninstall haben sie seit
# jeher, hier fehlte sie.
if [ -z "$BASE" ] || [ ! -d "$BASE" ]; then
    SELF=$(cd "$(dirname "$0")" && pwd)
    BASE=$(cd "$SELF/../.." 2>/dev/null && pwd)
fi
if [ -z "$BASE" ] || [ ! -f "$BASE/config/system/general.json" ]; then
    echo "<FAIL> Der LoxBerry-Ordner ist nicht bestimmbar ($BASE) - es wird NICHTS gesichert."
    # exit 2, nicht 1.
    #
    # Gemessen an sbin/plugininstall.pl eines LoxBerry 4, Zeilen
    # 854-864: Rueckgabewert 1 erzeugt nur eine Fehlerzeile und ein
    # push(@errors,...), 'exit > 1' ruft &fail(). Unmittelbar danach steht
    # bei :872-874 "# Purge old installation" und &purge_installation. Mit
    # 'exit 1' sagte dieses Skript also "es wird NICHTS gesichert" - und
    # liess anschliessend genau das geschehen, wovor es warnt:
    # config/plugins/<x>/ und data/plugins/<x>/ waren weg, samt
    # Aktionstoken, Zonen, Quellenzuordnung und Wasserhaushalt.
    #
    # Zusaetzlich wird jetzt gegen config/system/general.json geprueft: ein
    # LoxBerry hat sie immer, ein Rest aus einem Pruefstand nie.
    exit 2
fi

# ---------- Zuerst die Marke "Aktualisierung laeuft" ----------
# Sie steht VOR allem anderen, gleich hinter der Bestimmung des
# LoxBerry-Ordners (vorher ist ihr Ort nicht bekannt). Zwischen diesem
# Skript und postinstall.sh raeumt der Installer data/, config/, bin/,
# templates/ und webfrontend/ ab und legt die neuen Dateien samt Cron-Datei
# hin; am Geraet vergehen dabei rund 50 s (Regeln/06, Einspeisebremse).
#
# Gemessen in dieser Luecke (Pruefung-Bewaesserung-0.9.30, rot vorher): der
# Minutentakt startet nichts (Fall A1) - wohl aber die Knoepfe "Dienst
# starten", "neu starten" und "Jetzt rechnen" der Oberflaeche (A2 bis A4).
# Der Dienst rechnete dann ohne den Wasserhaushalt, sandte "giessen 0" an
# Loxone, und der Verlauf ging endgueltig verloren. bin/dienst.sh weist
# jeden Start ab, solange diese Marke hoechstens eine Stunde alt ist; die
# Oberflaeche zeigt in dieser Zeit nur einen Hinweis.
#
# NEBEN dem Datenordner - darin loeschte purge_installation sie mit.
mkdir -p "$BASE/data/plugins" 2>/dev/null
BW_MARKE="$BASE/data/plugins/$PFOLDER.upgrade_laeuft"
# 0.9.49: ohne Marke haelt preinstall.sh das Update fuer eine Neuinstallation und postinstall.sh spielt nichts zurueck.
# Deshalb Abbruch mit rc 2, VOR purge_installation. Bis 0.9.48 stand hier nur eine Warnung.
{ date +%s > "$BW_MARKE"; } 2>/dev/null
if grep -qx '[0-9][0-9]*' "$BW_MARKE" 2>/dev/null; then
    echo "<OK> Dienststart bis zum Ende der Aktualisierung gesperrt."
else
    rm -f "$BW_MARKE" 2>/dev/null
    echo "<FAIL> Die Marke $BW_MARKE liess sich nicht anlegen - die Aktualisierung wird abgebrochen,"
    echo "<FAIL> die bisherige Fassung bleibt unveraendert installiert."
    exit 2
fi

# Gruppe 2 / MQTT (0.9.44): die Befehlsbruecke vor dem Austausch der Dateien anhalten. Die Marke liegt schon -
# der Waechter im Minutentakt startet sie bis postinstall.sh nicht neu. Bis 0.9.43 gab es keine Bruecke (dann
# fehlt die Datei). Muster: Ferien und Feiertage 1.2.27.
BBSH="$BASE/bin/plugins/$PFOLDER/befehlsbruecke.sh"
if [ -f "$BBSH" ]; then
    echo "<INFO> Befehlsbruecke: $(timeout 40 bash "$BBSH" stop 2>&1 | head -n 1)"
fi

# 0.9.57: Was das Update bewusst NICHT ueberlebt (Baustein 1.1.0, Angabe UPGD_OHNE; Entscheidung des Hausherrn
# 15.11.2026, "Einheitlich ausnehmen", Regeln/06): der Ordner befehle/ der Befehlsbruecke - darin die
# Mosquitto-Optionsdateien mit dem Broker-Kennwort, zustand.json, waechter.json und die Sperrdatei. Damit liegt das
# Kennwort in keiner Update-Sicherung. Die Bruecke legt befehle/ samt Optionsdateien beim Start in postinstall.sh
# selbst neu an (befehlsbruecke.sh start, Optionsdateien aus config/system/general.json; nachgestellt in WSL
# 16.11.2026, Pruefung-Bewaesserung-0.9.57/update_nachgestellt/). Einen Ordner antworten/ fuehrt diese Linie nicht.
UPGD_OHNE="befehle"

# Anhalten ueber dienst.sh, nicht mit einem eigenen kill.
#
# Bis 0.9.0 stand hier: SIGTERM, zwei Sekunden warten, kill -9. Zwei Sekunden
# reichen nicht. Der Dienst prueft sein Halte-Merkmal zwar alle 0,5 s, aber
# ein laufender Rechengang blockiert die Schleife: die Abfrage bei Open-Meteo
# hat allein eine Zeitgrenze von 20 Sekunden.
#
# Was dabei NICHT passieren kann - anders als oft vermutet: eine kaputte
# verlauf.json. Der Dienst schreibt sie ueber eine Nebendatei und os.replace,
# und das ist auf Dateisystemebene unteilbar. Ein kill -9 mitten im Schreiben
# hinterlaesst die Nebendatei, nie eine halbe verlauf.json. Der Schaden eines
# harten Abschusses ist deshalb ein verlorener Rechengang, kein verlorener
# Wasserhaushalt.
#
# Trotzdem ist der harte Abschuss falsch, und dienst.sh stop laesst zehn
# Sekunden Zeit. Es entfernt ausserdem den Sollmerker, damit der Waechter aus
# dem Cron den Dienst nicht mitten im Update wieder hochzieht.
DIENST="$BASE/bin/plugins/$PFOLDER/dienst.sh"
PID="$BASE/data/plugins/$PFOLDER/dienst.pid"
BW_SKRIPT="$BASE/bin/plugins/$PFOLDER/bewaesserung_dienst.py"
# Dieses Skript ruft der Installer als root. Der Dienst gehoert loxberry -
# wo es den Benutzer nicht gibt, dem eigenen.
BW_UID=$(id -u loxberry 2>/dev/null || id -u)

# Ist die Nummer $1 GENAU dieser Dienst? Argumentweise, nicht als Suche
# ueber die ganze Befehlszeile: argv[0] ist ein python-Interpreter, argv[1]
# ist der eigene Dienstpfad, ein drittes Argument gibt es nicht.
# Wortgleich mit bw_ist_dienst() in bin/dienst.sh; Bauart:
# LoxBerry-Plugin-APC-UPS-1.2.11 (apc_ist_dienst).
bw_ist_dienst() {   # $1 Nummer, $2 UID des Dienstbenutzers ("" = nicht pruefen)
    [ -r "/proc/$1/cmdline" ] || return 1
    tr '\0' '\n' 2>/dev/null < "/proc/$1/cmdline" | {
        IFS= read -r a0 || exit 1
        IFS= read -r a1 || exit 1
        IFS= read -r a2 && exit 1
        case "${a0##*/}" in
            python|python3|python3.[0-9]|python3.[0-9][0-9]) ;;
            *) exit 1 ;;
        esac
        [ "$a1" = "$BW_SKRIPT" ]
    } || return 1
    [ -z "$2" ] && return 0
    [ "$(stat -c %u "/proc/$1" 2>/dev/null)" = "$2" ]
}

# Alle eigenen Dienste, eine Nummer je Zeile. Rein lesend.
bw_dienste_suchen() {
    for BW_D in /proc/[0-9]*; do
        BW_P=${BW_D#/proc/}
        bw_ist_dienst "$BW_P" "$BW_UID" && echo "$BW_P"
    done
    return 0
}
# NEBEN das Datenverzeichnis, nicht hinein: der Installer raeumt
# data/plugins/<ordner>/ vollstaendig ab, bevor postinstall.sh laeuft.
# Gemessen am Installationsprotokoll vom 18.08.2026 (Zeilen 1148/1152).
MERKER="$BASE/config/plugins/$PFOLDER.backup.lief_vorher"

# Merken, ob der Dienst lief - und zwar VOR dem Anhalten.
#
# Das ist die Berichtigung eines Fehlers, der seit 0.9.0 in jedem Update
# steckte: 'dienst.sh stop' entfernt den Sollmerker (soll_laufen), und der
# minuetliche Waechter startet nur, wenn dieser Merker liegt. postinstall.sh
# ruft an keiner Stelle 'start' auf. Nach JEDEM Update stand das Plugin
# also still, bis jemand die Oberflaeche oeffnete und den Knopf drueckte -
# und weil der Endpunkt dann einfach den letzten Stand auslieferte, sah es
# in Loxone nicht nach einem Defekt aus, sondern nach einem ruhigen Garten.
rm -f "$MERKER"
if [ -x "$DIENST" ] && "$DIENST" status >/dev/null 2>&1; then
    : > "$MERKER"
    echo "<INFO> Der Dienst lief - er wird nach dem Update wieder gestartet."
fi

# Der Rueckgabewert von stop entscheidet. Bis 0.9.18 lief die
# Rueckfallebene nur, wenn dienst.sh FEHLTE - scheiterte das Anhalten,
# schrieb der Dienst waehrend des Updates weiter in data/plugins/<x>/.
# Die Meldung haengt am MERKER, nicht am Rueckgabewert von stop.
#
# `anhalten()` in dienst.sh gibt auch dann 0 zurueck, wenn gar kein
# Dienst lief („laeuft nicht", return 0) - diese Bedingung war also
# immer wahr, und das Installationsprotokoll meldete bei jedem Update
# einen angehaltenen Dienst. Gemessen am 11.09.2026 ueber den Bestand;
# derselbe Fehler steckte in vier Linien.
if [ -x "$DIENST" ] && "$DIENST" stop >/dev/null 2>&1; then
    if [ -f "$MERKER" ]; then
        echo "<INFO> Laufender Dienst ueber dienst.sh angehalten."
    else
        echo "<INFO> Der Dienst lief nicht - es war nichts anzuhalten."
    fi
else
    # Rueckfallebene: dienst.sh fehlt oder sein 'stop' ist gescheitert.
    #
    # Beendet wird nur, was argumentweise als eigener Dienst erkannt ist -
    # nicht, was in der PID-Datei steht. Bis 0.9.29 genuegten die Nummer
    # aus der Datei und ein 'kill -0'; ein fremder Vorgang, der die Nummer
    # geerbt hatte, bekam SIGTERM. Gemessen am 18.09.2026 in WSL
    # (Bestand-2026-09-18/klasse-F, Fall 8 des Pruefstands): ein
    # 'sleep 600' mit seiner Nummer in dienst.pid war nach diesem Skript
    # tot. Die Probe auf die Befehlszeile gab es nur vor dem 'kill -9',
    # nicht vor dem SIGTERM davor.
    #
    # Gesucht wird ueber /proc, nicht ueber die PID-Datei: der Installer
    # loescht data/plugins/<x>/ beim Upgrade, ein Dienst ohne Eintrag war
    # hier sonst unsichtbar und haette waehrend des Updates weiter in den
    # Datenordner geschrieben.
    BW_ZIEL=$(bw_dienste_suchen)
    if [ -n "$BW_ZIEL" ]; then
        for P in $BW_ZIEL; do
            bw_ist_dienst "$P" "$BW_UID" && kill "$P" 2>/dev/null
        done
        i=0
        while [ $i -lt 15 ] && [ -n "$(bw_dienste_suchen)" ]; do
            sleep 1
            i=$((i + 1))
        done
        # Nummernrecycling ausschliessen, bevor mit -9 nachgesetzt wird:
        # die Befehlszeile wird VOR diesem Signal erneut gelesen.
        for P in $(bw_dienste_suchen); do
            bw_ist_dienst "$P" "$BW_UID" && kill -9 "$P" 2>/dev/null
        done
        # Nur hier gemeldet: eine liegengebliebene PID-Datei allein ist
        # kein laufender Dienst.
        echo "<INFO> Laufender Dienst angehalten (Rueckfallebene ohne dienst.sh)."
    elif [ -f "$PID" ]; then
        echo "<INFO> Die Nummer aus $(basename "$PID") gehoert keinem eigenen Dienst -"
        echo "<INFO> es wurde nichts beendet, die Datei wird entfernt."
    fi
    rm -f "$PID"
fi

# I2 (Durchgang 30.09.2026): gesichert wird nur, was INHALT traegt, und
# zwar ueber eine Nebendatei <zweitschrift>.neu, die erst nach cmp und
# Inhaltspruefung an ihren Platz kommt. Bis 0.9.34 kopierte cp -p jede
# vorhandene Datei - eine abgeschnittene zonen.json ueberschrieb die heile
# Zweitschrift, und nach dem Update waren die Zonen fort (Pruefbericht
# Installer). Inhalt heisst dasselbe wie in postinstall.sh: bei
# bewaesserung.json ein nicht leeres Aktionstoken, beim Verlauf Tage, sonst
# lesbares JSON, das nicht leer ist. Ohne python3 genuegt eine Datei, die
# mehr als Leerraum, "{}" oder "[]" traegt.
BW_PY=$(command -v python3 2>/dev/null)
bw_inhalt() {   # $1 Dateiname, $2 Pfad
    [ -f "$2" ] || return 1
    if [ -n "$BW_PY" ]; then
        case "$1" in
            bewaesserung.json) "$BW_PY" -c 'import json,sys
d=json.load(open(sys.argv[1]))
t=d.get("aktionstoken") if isinstance(d,dict) else None
sys.exit(0 if t is not None and str(t).strip() else 1)' "$2" >/dev/null 2>&1 ;;
            verlauf.json) "$BW_PY" -c 'import json,sys
d=json.load(open(sys.argv[1]))
t=d.get("tage") if isinstance(d,dict) else None
sys.exit(0 if isinstance(t,dict) and t else 1)' "$2" >/dev/null 2>&1 ;;
            *) "$BW_PY" -c 'import json,sys
sys.exit(0 if json.load(open(sys.argv[1])) else 1)' "$2" >/dev/null 2>&1 ;;
        esac
        return $?
    fi
    case "$(tr -d ' \t\r\n' < "$2" 2>/dev/null)" in ''|'{}'|'[]') return 1 ;; esac
    return 0
}
bw_sichern() {   # $1 Dateiname, $2 Quelle, $3 Zweitschrift
    # 05.11.2026: Rechte vor Inhalt und .neu.<pid> (Bauart Govee 0.9.34); bis hierher trug die Kopie kurz die Rechte der Quelle.
    bw_neu="$3.neu.$$"
    rm -f "$bw_neu" 2>/dev/null
    if { : > "$bw_neu"; } 2>/dev/null && chmod 600 "$bw_neu" 2>/dev/null \
       && cp "$2" "$bw_neu" 2>/dev/null && cmp -s "$2" "$bw_neu" && bw_inhalt "$1" "$bw_neu"; then
        mv -f "$bw_neu" "$3" && return 0
    fi
    rm -f "$bw_neu" 2>/dev/null
    return 1
}
BW_FEHLT=""
for f in bewaesserung.json zonen.json quellen_zuordnung.json; do
    CF="$BASE/config/plugins/$PFOLDER/$f"
    BK="$BASE/config/plugins/$PFOLDER.backup.$f"
    [ -f "$CF" ] || continue
    if ! bw_inhalt "$f" "$CF"; then
        if bw_inhalt "$f" "$BK"; then
            echo "<WARNING> $f ist leer oder beschaedigt - die heile Zweitschrift bleibt und wird nach dem Update eingespielt."
        else
            echo "<INFO> $f traegt keine Einstellungen - nichts zu sichern."
        fi
        continue
    fi
    if bw_sichern "$f" "$CF" "$BK"; then
        echo "<INFO> $f gesichert."
    else
        BW_FEHLT="$BW_FEHLT $f"
    fi
done
# 0600 auch hier. Die Schleife darueber setzt es, diese Kopie liess es
# bis 0.9.20 aus - und "cp -p" erbt die Rechte der Quelle, die in
# data/plugins/ 0664 ist. Am Geraet gemessen (06.09.2026): von vier
# Zweitschriften dieser Linie stand genau diese eine auf 0664. Im
# Verlauf steht kein Token, aber der Konfigurationszweig ist 0600, und
# eine Ausnahme, die niemand beabsichtigt hat, ist keine.
VL="$BASE/data/plugins/$PFOLDER/verlauf.json"
VLB="$BASE/config/plugins/$PFOLDER.backup.verlauf.json"
# I2: derselbe Weg - ein Verlauf ohne Tage ueberschreibt keinen mit Tagen.
if [ -f "$VL" ]; then
    if ! bw_inhalt verlauf.json "$VL"; then
        if bw_inhalt verlauf.json "$VLB"; then
            echo "<WARNING> verlauf.json ist leer oder beschaedigt - die heile Sicherung des Verlaufs bleibt."
        fi
    elif bw_sichern verlauf.json "$VL" "$VLB"; then
        echo "<INFO> Verlauf des Wasserhaushalts gesichert."
    else
        echo "<WARNING> Der Verlauf liess sich nicht sichern - nach dem Update faengt die Bilanz bei null an."
    fi
fi
# Die WIRKUNG pruefen, nicht den Rueckgabewert: liegt hinterher etwas da?
#
# Scheiterte 'cp' (volles Dateisystem, Rechte), fehlte bis 0.9.21 nur eine
# <INFO>-Zeile, und 'exit 0' am Ende meldete Erfolg - waehrend der Purge
# gleich danach das Original loeschte.
# BW_FEHLT fuellt seit 0.9.35 die Sicherungsschleife oben: nur eine Datei
# MIT Inhalt, deren Zweitschrift nicht entstand oder nicht gleich ist.
if [ -n "$BW_FEHLT" ]; then
    echo "<FAIL> Nicht gesichert:$BW_FEHLT - das Update wird abgebrochen, damit der Purge die Originale nicht loescht."
    # Mit 'exit 2' endet die Installation hier (&fail), postinstall.sh
    # laeuft nie und raeumte die Marke nie weg. Die alte Fassung bleibt
    # stehen, ihr Dienst ist aber angehalten - und liesse sich eine Stunde
    # lang nicht wieder starten, ohne dass irgendwo stuende, warum (Fall
    # C13). Also hier weg damit.
    rm -f "$BW_MARKE"
    # 26.11.2026: "dienst.sh stop" oben hat soll_laufen entfernt; lief der Dienst, kommt der Merker zurueck,
    # und der Minutenwaechter startet ihn wieder.
    [ -f "$MERKER" ] && : > "$BASE/data/plugins/$PFOLDER/soll_laufen" 2>/dev/null
    exit 2
fi
echo "<OK> preupgrade abgeschlossen."

# ---------- Langzeitwerte retten ----------
# die Tageshoechst- und -tiefstwerte, aus denen die Bilanz waechst.
# Der Installer loescht data/plugins/<x>/ bei JEDEM Update - gemessen an
# sbin/plugininstall.pl (Zweig master, 23.08.2026): &purge_installation steht
# im Upgrade-Zweig (:886), und ihr Rumpf loescht ohne Bedingung (:1631).
# Deshalb NEBEN den Ordner: "rm -rf .../<x>/" trifft den Nachbarn mit dem
# Punkt nicht. postinstall.sh holt ihn zurueck und raeumt ihn weg.
LANG_SICHER="$BASE/data/plugins/$PFOLDER.upgrade_sicherung"
# I3 (Durchgang 30.09.2026): alter Bestand aus einem frueheren Vorgang
# wird VOR dem Anlegen entfernt. postinstall.sh laesst die Sicherung
# liegen, wenn es nicht alles zurueckholen konnte; bis 0.9.34 spielte das
# naechste Update diesen alten Stand mit ein - etwa den Nachtplan einer
# laengst vergangenen Nacht. Der Pfad wird vorher geprueft.
case "$LANG_SICHER" in
    */data/plugins/?*.upgrade_sicherung) rm -rf "${LANG_SICHER:?}" 2>/dev/null ;;
esac
mkdir -p "$LANG_SICHER" 2>/dev/null
chmod 0700 "$LANG_SICHER" 2>/dev/null
# nachtplan.json gehoert dazu: ein Update im Giessfenster raeumte ihn
# weg, der Dienst fror einen NEUEN Plan ein, und die Zahl, gegen die
# Loxone bereits zaehlt, aenderte sich mitten in der Nacht - das
# Gegenteil dessen, was das Einfrieren zusagt. zustand.json traegt die
# Meldezaehler; ohne ihn verschiebt sich jede Dauerstoerungsmeldung um
# die verlorenen Tage.
for LANG_F in tagesextreme.json nachtplan.json zustand.json; do
    [ -f "$BASE/data/plugins/$PFOLDER/$LANG_F" ] \
        && cp -p "$BASE/data/plugins/$PFOLDER/$LANG_F" "$LANG_SICHER/$LANG_F" 2>/dev/null
done
# Die Wirkung pruefen, nicht den Rueckgabewert: liegt hinterher etwas da?
if [ -n "$(ls -A "$LANG_SICHER" 2>/dev/null)" ]; then
    echo "<OK> Langzeitwerte gesichert."
fi
# Fehlerweg fuer den gemeinsamen Baustein (unten): misslingt das Sichern des Datenordners, bricht das Update
# mit Rueckgabe 2 ab und die bisherige Fassung bleibt. "dienst.sh stop" oben hat den Merker soll_laufen
# entfernt; wie im eigenen Abbruch weiter oben kommt er zurueck, wenn der Dienst lief, und der Minutenwaechter startet ihn wieder.
# Die Marke entfernt der Baustein selbst.
upgd_bei_fehler() {
    [ -f "$MERKER" ] || return 0
    if : 2>/dev/null > "$BASE/data/plugins/$PFOLDER/soll_laufen"; then
        echo "<INFO> Der Dienst lief vorher - der Merker soll_laufen ist wieder angelegt, der Waechter startet ihn."
        return 0
    fi
    echo "<WARNING> Der Merker soll_laufen liess sich nicht wieder anlegen - den Dienst bitte im Reiter Einstellungen starten."
    return 1
}
# [upgrade_daten] Gemeinsamer Baustein (Werkzeuge/gemeinsam/upgrade_daten.sh): den ganzen Datenordner
# [upgrade_daten] neben den Ordner sichern; misslingt das, bricht die Aktualisierung mit Rueckgabe 2 ab.
if [ -f "$(dirname "$0")/upgrade_daten.sh" ] && . "$(dirname "$0")/upgrade_daten.sh"; then
    upgrade_daten_sichern "$UPGD_ORDNER" "$UPGD_WURZEL" || exit 2
else
    echo "<FAIL> Der Baustein upgrade_daten.sh fehlt neben $(basename "$0") - die Aktualisierung wird abgebrochen,"
    echo "<FAIL> die bisherige Fassung bleibt installiert."
    exit 2
fi
exit 0
