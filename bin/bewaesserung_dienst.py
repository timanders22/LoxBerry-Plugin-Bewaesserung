#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""Bewaesserung vorausschauend - der Dienst.

Er tut vier Dinge und sonst nichts:

  1. Messwerte einsammeln (eigene Station ueber MQTT oder HTTP, sonst online)
  2. Einmal am Tag die Bilanz je Zone fortschreiben und den Plan rechnen
  3. Das Ergebnis in einen Zwischenspeicher schreiben
  4. Es ueber MQTT veroeffentlichen, damit Loxone es abonnieren kann

Was er ausdruecklich NICHT tut: Ventile schalten. Das macht der
Bewaesserungsbaustein im Miniserver, der das seit Jahren kann. Das Plugin
liefert die Zahl, Loxone entscheidet - dieselbe Aufgabenteilung wie bei den
uebrigen Plugins dieser Reihe.

Die eine Ausnahme ist eine Einstellung und ab Werk AUS (Gardena-1,
Verbesserungsbau 01.10.2026): "GARDENA-Ventile direkt". Zonen mit der
Ausgabeart GARDENA oeffnet und schliesst dann ein eigener Faden
(VentilFaden, bin/ventil.py) ueber die Schnittstelle des Plugins
GardenaSmartSystem - immer mit Dauer, sodass die Wolke das Ventil auch dann
schliesst, wenn danach niemand mehr antwortet. Alle anderen Zonen bleiben
beim Weg ueber Loxone.

Seit 0.9.7 hoert er zusaetzlich zu, WAS Loxone ausgebracht hat. Das ist
keine Umkehrung der Aufgabenteilung, sondern ihre Voraussetzung: eine
Wasserbilanz, die den Zufluss nicht kennt, laeuft weg. Gemessen an einer
Zone mit 105 mm Speicher, 14 Tage trocken bei ET0 5 mm/Tag - ohne
Rueckmeldung 63,2 mm Defizit und 'die Anlage schafft es nicht', mit
4 mm je Nacht 10,5 mm und 'kein Bedarf'. Bis 0.9.6 gab es das Feld dafuer
in der Bilanzgleichung, aber keinen Weg, es zu fuellen.

Aufrufe:
    bewaesserung_dienst.py             Dauerbetrieb
    bewaesserung_dienst.py --einmal    einmal rechnen und beenden
    bewaesserung_dienst.py --selbsttest
    bewaesserung_dienst.py --mqtt-leeren  (aus uninstall/uninstall: die
                                           behaltenen eigenen Themen loeschen)
"""

from __future__ import annotations

import asyncio
import datetime
import json
import logging
import logging.handlers
import os
import re
import signal
import socket
import sys
import threading
import time
import urllib.error
import urllib.parse
from pathlib import Path
from typing import Any

HIER = Path(__file__).resolve().parent
sys.path.insert(0, str(HIER))

import fao56                                        # noqa: E402
import giessplan                                    # noqa: E402
import quellen                                      # noqa: E402
import ventil                                       # noqa: E402
from meld_merker import merker_lesen, merker_schreiben, merker_wartet  # noqa: E402


def lb_wurzel_ermitteln():
    """Den LoxBerry-Wurzelordner ohne festen Systempfad bestimmen.

    Vom eigenen Ablageort aufwaerts, bis ein Verzeichnis gefunden ist, das
    config/plugins, data/plugins UND config/system/general.json traegt.

    Bis 0.9.32 genuegten config/plugins und webfrontend - genau diese Ordner
    hinterlaesst ein Pruefstand auf einem Arbeitsrechner (Regeln/06: eine
    solche Suche hat dort das Laufwerk selbst fuer die Wurzel gehalten). In
    WSL gemessen (Pruefung-Bewaesserung-0.9.33, Fall Y3a): in einem fremden
    Baum ohne general.json legte "--einmal" dort acht Eintraege an. Ein
    LoxBerry hat immer config/system/general.json; ein solcher Rest nie.
    """
    d = os.path.dirname(os.path.abspath(__file__))
    for _ in range(8):
        if os.path.isdir(os.path.join(d, "config", "plugins")) \
                and os.path.isdir(os.path.join(d, "data", "plugins")) \
                and os.path.isfile(os.path.join(d, "config", "system", "general.json")):
            return d
        eltern = os.path.dirname(d)
        if eltern == d:
            break
        d = eltern
    return ""


def mqtt_wert_saeubern(wert):
    """Einen Wert fuer den UDP-Eingang des MQTT-Gateways unschaedlich machen.

    Das Gateway liest zeilenweise. Ein Zeilenumbruch im Wert zerlegt die
    Uebertragung, und aus den Bruchstuecken bildet das Gateway erfundene
    Themen. Ein Tabulator schadet ebenso, weil Leerzeichen Thema und Wert
    trennt.
    """
    text = str(wert)
    for zeichen in ("\r\n", "\r", "\n", "\t"):
        text = text.replace(zeichen, " ")
    while "  " in text:
        text = text.replace("  ", " ")
    return text.strip()



def _home() -> str:
    """Die Wurzel: erst die Umgebung, dann die Suche - und DANACH NICHTS MEHR.

    Bis 0.9.32 stand hinter der Suche der Rueckfall HIER.parent.parent, und
    LBHOMEDIR galt schon, wenn es irgendein Verzeichnis war. Der Rueckfall
    macht jede Suche wirkungslos (Stand-Protokolle/2026-09-18_Welle1, "Neue
    Lehre fuer alle H1-Linien"); in WSL gemessen (Pruefung-Bewaesserung-0.9.33,
    Fall Y4a): ganz ohne Wurzel legte "--selbsttest" zehn Eintraege neben dem
    Plugin an. Ein gesetztes LBHOMEDIR gilt mit config/plugins UND
    data/plugins darunter - general.json wird dort nicht verlangt, damit die
    Attrappen der Pruefwerkzeuge (Werkzeuge/lb) weiter tragen; dieselbe Regel
    wie bin/dienst.sh. Rueckgabe '' heisst "keine Wurzel".
    """
    h = os.environ.get("LBHOMEDIR", "")
    if h and os.path.isdir(os.path.join(h, "config", "plugins")) \
            and os.path.isdir(os.path.join(h, "data", "plugins")):
        return os.path.realpath(h)
    return lb_wurzel_ermitteln()


def _ordner_aus_umgebung() -> str:
    """LBPPLUGINDIR, wenn es einen Pluginordner nennen KANN - sonst ''.
    Nur der letzte Pfadteil zaehlt; 'bin' und 'plugins' sind nie einer."""
    p = os.path.basename((os.environ.get("LBPPLUGINDIR") or "").rstrip("/"))
    return "" if p in ("", ".", "..", "bin", "plugins") else p


def _anlage() -> tuple:
    """Darf dieser Aufruf die Anlage anfassen? Rueckgabe (ja/nein, Grund).

    Ja nur, wenn diese Datei in <Wurzel>/bin/plugins/<ordner> liegt (physisch
    verglichen) oder der Aufrufer Wurzel UND Ordner ausdruecklich nennt
    (LBHOMEDIR und LBPPLUGINDIR, und der Ordner ist dort eingerichtet) - so
    ruft bin/dienst.sh den Dienst der Anlage auch aus einem Archiv heraus auf.
    Bauart: LoxBerry-Plugin-Spotpreis-Tibber-0.9.19 (tb_paths()).

    Bis 0.9.32 gab es diese Frage nicht. In WSL gemessen
    (Pruefung-Bewaesserung-0.9.33, Faelle Y1 und Y2): aus einem Archiv unter
    der Wurzel, mit LBHOMEDIR wie am Geraet aus /etc/environment, legte
    "--selbsttest" config/, data/ und log/plugins/<archivname> in der
    Anlage an, und "--einmal" rechnete mit Vorgaben und sandte 12 Themen an
    das Gateway der Anlage.
    """
    if not HOME:
        return (False, "keine Wurzel")
    if os.path.realpath(os.path.join(HOME, "bin", "plugins", ORDNER)) == str(HIER):
        return (True, "installiert")
    h = os.environ.get("LBHOMEDIR") or ""
    if h and _ordner_aus_umgebung() and os.path.realpath(h) == HOME \
            and os.path.isdir(os.path.join(HOME, "config", "plugins", ORDNER)):
        return (True, "ausdruecklich")
    return (False, "Archiv")


HOME = _home()
ORDNER = _ordner_aus_umgebung() or (HIER.name if HIER.parent.name == "plugins"
                                    else HIER.parent.name)
ANLAGE, ANLAGE_GRUND = _anlage()
if ANLAGE:
    CONFIGDIR = os.path.join(HOME, "config", "plugins", ORDNER)
    DATADIR = os.path.join(HOME, "data", "plugins", ORDNER)
    LOGDIR = os.path.join(HOME, "log", "plugins", ORDNER)
    TEMPLATES = os.path.join(HOME, "templates", "plugins", ORDNER)
else:
    # Archivmodus: jeder Pfad zeigt in den eigenen Ordner, nie in die Anlage.
    # main() steigt vor allem aus, was schreibt; nur --selbsttest laeuft,
    # und zwar ohne etwas anzulegen.
    CONFIGDIR = str(HIER.parent / "config")
    DATADIR = str(HIER.parent / "data")
    LOGDIR = str(HIER.parent / "log")
    TEMPLATES = str(HIER.parent / "templates")

DATEI_CONFIG = os.path.join(CONFIGDIR, "bewaesserung.json")
DATEI_ZONEN = os.path.join(CONFIGDIR, "zonen.json")
DATEI_QUELLEN = os.path.join(CONFIGDIR, "quellen_zuordnung.json")
DATEI_VORLAGEN = os.path.join(TEMPLATES, "quellen.json")
DATEI_PFLANZEN = os.path.join(TEMPLATES, "pflanzen.json")
DATEI_ABBILD = os.path.join(DATADIR, "abbild.json")
DATEI_ZUSTAND = os.path.join(DATADIR, "zustand.json")
DATEI_VERLAUF = os.path.join(DATADIR, "verlauf.json")
DATEI_ROH = os.path.join(DATADIR, "roh.json")
DATEI_EXTREME = os.path.join(DATADIR, "tagesextreme.json")
DATEI_NACHTPLAN = os.path.join(DATADIR, "nachtplan.json")
# Gardena-1: der Laufstand der GARDENA-Ventile (Fahrplan der Nacht, je Schritt
# Antwort, Laufzeit, verbuchtes Wasser). Ohne die Einstellung entsteht sie nie.
DATEI_VENTIL = os.path.join(DATADIR, "ventil_lauf.json")
# Nr. 36 b: die Wiederholsperre der Ansagen (Anlass und Ventilname mit Zeit, nie ein Text).
DATEI_ANSAGE_SPERRE = os.path.join(DATADIR, "ansage_sperre.json")
DATEI_PID = os.path.join(DATADIR, "dienst.pid")
# C1 (Durchgang 30.09.2026): die Sperre des Dienstes selbst.
DATEI_DIENSTSPERRE = os.path.join(DATADIR, "dienst.lock")
DATEI_LOG = os.path.join(LOGDIR, "bewaesserung.log")
# Gruppe 2 / MQTT (0.9.44): die Rueckmeldungen ueber die Befehlsbruecke (schreibt bw_rueckmeldung_annehmen()
# in webfrontend/html/bw_lib.php; {zonenschluessel: {"wert", "ts"}}) und der Merker, wann ueber den ALTEN Weg
# (giess_thema) zuletzt etwas kam (fuer den Hinweis im Reiter Test).
DATEI_RUECKMELDUNG = os.path.join(DATADIR, "rueckmeldung.json")
DATEI_RM_ALTWEG = os.path.join(DATADIR, "rueckmeldung_altweg.json")
# 0.9.52: Befehle aus Loxone/MQTT (bin/befehle_zuordnung.php, webfrontend/html/bw_lib.php) und die Zisterne.
#   pause.json          die Pause (bis_ts, bis, tage, quelle) - schreibt bw_pause_setzen(); ueberlebt den Neustart
#   rechnen_jetzt.json  Marke "sofort rechnen" - schreibt bw_rechnen_anstossen(); der Dienst nimmt sie weg
#   ventil_hand/        je Befehl "Ventil oeffnen" eine Datei - schreibt bw_ventil_befehl(); der GARDENA-Lauf nimmt sie weg
#   zisterne.json       der zuletzt gelesene Fuellstand (wert, ts) - damit "--einmal" dieselbe Rangfolge rechnet
DATEI_PAUSE = os.path.join(DATADIR, "pause.json")
DATEI_RECHNEN_JETZT = os.path.join(DATADIR, "rechnen_jetzt.json")
ORDNER_HAND = os.path.join(DATADIR, "ventil_hand")
DATEI_ZISTERNE = os.path.join(DATADIR, "zisterne.json")

VORGABEN = {
    "breite": 0.0, "laenge": 0.0, "hoehe": 0.0, "wind_hoehe": 2.0,
    "kuestennah": 0, "vorlage": "online",
    "rechenzeit": "20:00",        # wann der Plan fuer die Nacht steht
    "vorschautage": 2, "regen_anteil": 0.7, "wirkungsgrad": 0.75,
    "zonendauer_s": 240, "pause_min": 45,
    "fenster_von": "22:00", "fenster_bis": "08:00", "max_durchlaeufe": 8,
    "mqtt_ein": 1, "mqtt_topic": "bewaesserung",
    "aktionstoken": "", "takt": 300,

    # ---- neu in 0.9.7 ----
    #
    # Groesste Laufzeit, die eine gerechnete Ventilzeit annehmen darf.
    "zonendauer_max_s": 1800,
    #
    # Luecken im Verlauf aus den Vergangenheitstagen von Open-Meteo fuellen.
    #
    # Das ist der EINZIGE neue Schalter, der ab Werk AN steht, und das ist
    # eine bewusste Entscheidung mit Begruendung:
    #
    # Eine Luecke im Verlauf ist kein Geschmack, sondern ein Messfehler. Der
    # Dienst schreibt nur den jeweils heutigen Tag; war der LoxBerry aus oder
    # das Netz weg, fehlt der Tag fuer immer, und die Fortschreibung
    # ueberspringt ihn stillschweigend. Gemessen: fehlen 5 von 14 Tagen,
    # sinkt der gemeldete Bedarf von 24,3 auf 9,2 mm - auf 200 m2 sind das
    # 3 000 Liter, die niemand ausbringt, weil das Plugin sie nicht verlangt.
    #
    # Die Daten dafuer holt der Dienst ohnehin bei JEDEM Lauf mit
    # (past_days=10) und warf sie bis 0.9.6 weg. Gefuellt werden nur Tage,
    # die GAR NICHT dastehen; ein vorhandener Tag wird nie ueberschrieben,
    # auch nicht, wenn er von der eigenen Station stammt.
    #
    # Wer das nicht will, stellt es im Reiter Einstellungen ab. Die 0
    # ueberlebt jedes weitere Speichern - gemessen, siehe Reiter Test.
    "luecken_fuellen": 1,
    #
    # Die drei Sperren. Alle AUS: eine Sperre, die nach einem Update von
    # selbst greift, koennte einen Garten in der Hitze trockenlegen, ohne
    # dass jemand etwas angeklickt hat.
    "frost_ein": 0, "frost_c": 2.0,
    "wind_ein": 0, "wind_kmh_max": 40.0,
    "regen_ein": 0, "regen_mmh_max": 0.5,
    #
    # Den Plan der Nacht zur Rechenzeit einfrieren. AUS, weil es das
    # Verhalten aendert: bis dahin gilt immer der zuletzt gerechnete Stand.
    "plan_festhalten": 0,
    #
    # Meldungen in den LoxBerry-Benachrichtigungsbereich. AUS.
    "melden_ein": 0, "melden_limit_tage": 3, "melden_station_tage": 2,
    #
    # Groesstes Alter eines Stationswerts in Sekunden.
    "hoechstalter": 3600,
    #
    # Wetter-1 (Verbesserungsbau 30.09.2026): der Regen des Tages aus der
    # Ecowitt-Weiche (deren Endpunkt live.php) als lokale Regenquelle. AUS ab
    # Werk - eine eingerichtete Anlage rechnet nach dem Update wie vorher.
    # Ordner und Token sind die der Ecowitt-Weiche; das Token nur, wenn dort
    # eines hinterlegt ist.
    "ecowitt_regen": 0, "ecowitt_ordner": "ecowittweiche", "ecowitt_token": "",
    #
    # Gardena-1 (Verbesserungsbau 01.10.2026): GARDENA-Ventile direkt ueber
    # die Schnittstelle des Plugins GardenaSmartSystem (bin/ventil.py). AUS
    # ab Werk; dazu je Zone die Ausgabeart (zonen.json 'ausgabe', fehlt =
    # ueber Loxone). Das Ventil-Token ist ein Geheimnis: nie im Protokoll,
    # nie in der Sicherung. gardena_max_min muss zur Hoechstdauer in GARDENA
    # passen (1..180); laengere Ventilzeiten werden geteilt.
    "gardena_ein": 0, "gardena_ordner": "gardenasmartsystem", "gardena_token": "",
    "gardena_max_min": 60,
    #
    # Nr. 36 b (Stufe 2, seit 0.9.38): Sprachausgabe ueber die gemeinsame Sprachausgabe der
    # Plugins (PHP, Bruecke bin/bw_ansage.php). Die Ausgabe selbst ist seit 0.9.46 ab Werk AN (Block
    # tts); seine Vorgaben stehen nur in PHP (ansage_werk_block()), der
    # Dienst liest ihn nie und fuehrt hier nur den Namen. Die Haken waehlen die
    # Anlaesse einzeln ab und stehen ab Werk an - wer die Ausgabe einschaltet, hoert sofort.
    # 0.9.49: dazu ansage_sperre (Frost- oder Sturmsperre der kommenden Nacht).
    "ansage_ende": 1, "ansage_ventil": 1, "ansage_sperre": 1,
    # 0.9.49: nur "tts", wie bw_vorgaben(). ansage_regeln und ansage_token_herkunft standen seit 0.9.46 nur hier,
    # die Zeile "Vorgaben" im Reiter Test zeigte dadurch ein rotes Kreuz. Der Dienst liest keinen der drei.
    # 0.9.57: ansage_regeln und ansage_token_herkunft wieder hier - jetzt auch in bw_vorgaben() (die Oberflaeche
    # schreibt beide in bewaesserung.json; Regeln/05). Wie "tts" nur als Namen: der Dienst liest keinen davon.
    "tts": None, "ansage_regeln": None, "ansage_token_herkunft": None, "meldung": None, "schaubild": None,
    #
    # Gruppe 2 / MQTT (0.9.44): der Haken "Befehle ueber MQTT annehmen" der gemeinsamen Befehlsbruecke
    # (PHP, bin/befehlsbruecke.php). AUS ab Werk. Der Dienst liest ihn nie; er steht hier, damit beide
    # Vorgabelisten gleich bleiben (Reiter Test, Zeile "Vorgaben").
    "befehle_mqtt_ein": 0,
    #
    # 0.9.52: der zweite Haken der Befehlsbruecke - "Ventil aus Loxone/MQTT oeffnen erlauben". AUS ab Werk:
    # der UDP-Eingang des Gateways ist im Heimnetz ohne Anmeldung erreichbar (Regeln/07, 3a), und ein
    # Fremdbefehl oeffnete sonst Wasser. Dazu die Hoechstdauer je Befehl in Minuten (1..180).
    "befehl_ventil_ein": 0, "befehl_ventil_max_min": 30,
    #
    # 0.9.52: Wasservorrat (Zisterne/Tank) fuer die Rangfolge der Zonen. Ohne Quelle "zisterne" im Reiter
    # Quellen wirkt nichts davon. Einheit des Werts (prozent|liter), Fassungsvermoegen in Litern (0 = nicht
    # eingetragen, dann keine Rangfolge) und die Reserve in Prozent, die nie verbraucht wird.
    "zisterne_einheit": "prozent", "zisterne_volumen_l": 0, "zisterne_reserve_prozent": 20,
}

_LOG = logging.getLogger("bewaesserung")


class WachsameRotation(logging.handlers.RotatingFileHandler):
    """Umlaufender Protokollhandler, der eine geloeschte Datei neu oeffnet.

    `log/plugins` liegt auf einer Ramdisk (zram). Wird sie geleert, raeumt
    LoxBerrys `log_maint` auf, oder loescht jemand die Datei von Hand, dann
    schreibt ein einmal geoeffneter Handler bis zum Prozessende in einen
    Inode, den es nicht mehr gibt - ohne Fehlermeldung, ohne Datei, ohne
    Hinweis. Am Geraet gemessen (06.09.2026, Python 3.13.5): FileHandler und
    RotatingFileHandler verlieren die Zeile, WatchedFileHandler nicht.

    Die Standardbibliothek hat den WatchedFileHandler, aber nicht zusammen
    mit dem Umlauf. Deshalb hier beides: vor jeder Zeile Geraetenummer und
    Inode vergleichen, bei Abweichung neu oeffnen, nach jedem Umlauf die
    Kennung nachfuehren.
    """

    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        self._kennung = self._kennung_lesen()

    def _kennung_lesen(self):
        """(Geraetenummer, Inode) der Datei - None, wenn es sie nicht gibt."""
        try:
            s = os.stat(self.baseFilename)
        except OSError:
            return None
        return (s.st_dev, s.st_ino)

    def _nachfassen(self):
        """Neu oeffnen, wenn unter dem offenen Deskriptor eine andere (oder
        gar keine) Datei mehr liegt."""
        if self._kennung_lesen() == self._kennung:
            return
        if self.stream is not None:
            try:
                self.stream.flush()
            finally:
                self.stream.close()
                self.stream = None
        self.stream = self._open()
        self._kennung = self._kennung_lesen()

    def emit(self, record):
        try:
            self._nachfassen()
        except Exception:
            # Ein Fehlschlag beim Nachfassen darf die Zeile nicht kosten:
            # lieber in den alten Deskriptor schreiben als gar nicht.
            pass
        super().emit(record)

    def doRollover(self):
        super().doRollover()
        self._kennung = self._kennung_lesen()


def log_einrichten(nach_stdout: bool = False, datei: bool = True) -> None:
    """Das Protokoll einrichten - mit genau EINEM Kanal in die Datei.

    Bis 0.9.6 hingen hier zwei Aufnehmer: einer auf die Logdatei und einer
    auf die Standardausgabe. dienst.sh leitet die Standardausgabe aber in
    DIESELBE Datei um - der Kommentar dort sagt sogar ausdruecklich, das
    Python-Skript protokolliere deshalb nicht zusaetzlich dorthin. Tat es
    doch: jede Zeile stand zweimal drin.

    Schlimmer als die Doppelung ist die Nebenwirkung. Der
    RotatingFileHandler benennt die Datei beim Ueberlauf um; die
    Shell-Umleitung schreibt danach weiter in den alten Dateizeiger, also
    in die weggerollte Datei. Das Protokoll zerfaellt still in zwei Haelften.

    Der zweite Kanal wird deshalb nur noch dort angehaengt, wo die Ausgabe
    wirklich auf den Bildschirm gehoert: bei --einmal und --selbsttest.

    datei=False (Archivmodus, siehe _anlage()): gar keine Protokolldatei -
    der Ordner dafuer wuerde sonst angelegt.
    """
    _LOG.setLevel(logging.INFO)
    if _LOG.handlers:
        return
    if datei:
        os.makedirs(LOGDIR, exist_ok=True)
        h = WachsameRotation(DATEI_LOG, maxBytes=512000,
                                                 backupCount=2, encoding="utf-8")
        h.setFormatter(logging.Formatter("[%(asctime)s] %(levelname)s %(message)s",
                                         "%Y-%m-%d %H:%M:%S"))
        _LOG.addHandler(h)
    if nach_stdout:
        k = logging.StreamHandler(sys.stdout)
        k.setFormatter(logging.Formatter("%(levelname)s %(message)s"))
        _LOG.addHandler(k)


def melden(schwere: int, text: str) -> bool:
    """Eine Zeile in den LoxBerry-Benachrichtigungsbereich legen.

    Fuer Python gibt es dort keine Schnittstelle; das Zwischenstueck
    bin/bw_notify.php ruft notify_ext() aus libs/phplib/loxberry_log.php auf -
    derselbe Weg, den das APC-UPS-Plugin dieser Reihe seit Langem geht.

    Schlaegt es fehl, ist das kein Grund, den Rechengang abzubrechen: eine
    Meldung ist eine Beigabe, keine Aufgabe des Dienstes.
    """
    skript = os.path.join(HIER, "bw_notify.php")
    if not os.path.isfile(skript):
        return False
    php = None
    for k in ("/usr/bin/php", "/usr/local/bin/php", "php"):
        if os.path.isabs(k) and os.path.isfile(k):
            php = k
            break
        if not os.path.isabs(k):
            php = k
    try:
        import subprocess
        r = subprocess.run([php, skript, str(int(schwere)), str(text), ORDNER],
                           capture_output=True, text=True, timeout=20)
        if r.returncode != 0 or "ABLEGEN" not in r.stdout:
            _LOG.info("Meldung nicht abgelegt: %s",
                      (r.stderr or r.stdout or "").strip()[:200])
            return False
        return True
    except Exception as f:                        # noqa: BLE001
        _LOG.info("Meldung nicht abgelegt (%s): %s", type(f).__name__, f)
        return "ABLEGEN" in str(getattr(f, "stdout", None))


def noch_warten(seit, zuletzt, jetzt) -> bool:
    """Neuer Versuch nach einer Minute, dann verdoppeln sich die Abstaende bis 15 Minuten."""
    return 0 <= jetzt - zuletzt < min(900, max(60, zuletzt - seit))


def _lage_zaehlen(zaehler: dict, lage: str, gestoert: bool, grenze: int, heute: str) -> bool:
    """Einen Rechengang zaehlen. True = jetzt melden: einmal je Lage und hoechstens einmal je Tag."""
    alt = int(zaehler.get(lage) or 0)
    gemeldet = int(zaehler.get(lage + "_gemeldet", 1 if alt >= grenze else 0) or 0)
    if not gestoert:
        alt = -1
        gemeldet = 0
    zaehler[lage] = alt + 1
    jetzt = gestoert and not gemeldet and alt + 1 >= grenze and zaehler.get(lage + "_tag") != heute
    if jetzt:
        zaehler[lage + "_tag"] = heute
    zaehler[lage + "_gemeldet"] = 1 if jetzt else gemeldet
    return jetzt


def _merker(datei: str) -> dict:
    try:
        d = json.loads(merker_lesen(datei) or "{}")
    except ValueError:
        d = {}
    return d if isinstance(d, dict) else {}


def _merker_sichern(datei: str, d: dict) -> None:
    if not merker_schreiben(datei, json.dumps(d, ensure_ascii=False)):
        _LOG.error("Konnte %s nicht schreiben.", datei)


def zustand_schreiben(neu: dict) -> None:
    """zustand.json; Meldezaehler und Stationstag bleiben."""
    alt = _merker(DATEI_ZUSTAND)
    _merker_sichern(DATEI_ZUSTAND, dict(neu, **{k: alt[k] for k in ("meldezaehler", "stationstag") if k in alt}))


_GLOCKE: list = []     # Nebenlauf: [Faden, {Lage: [Text, seit]}, {Lage: abgelegt?}]


def _glocke_legen(auftraege: dict, erg: dict) -> None:
    for lage, (text, _seit) in auftraege.items():
        erg[lage] = melden(4, text)
        if not erg[lage]:
            return


def _glocke_ernten(noch: dict, ende: bool = False) -> None:
    if _GLOCKE and (ende or not _GLOCKE[0].is_alive()):
        faden, auftraege, erg = _GLOCKE
        haengt = next((k for k in auftraege if k not in erg), None)
        if faden.is_alive() and haengt and all(erg.values()):     # liegt beim Webserver: gilt als abgelegt
            erg = dict(erg, **{haengt: True})
        _GLOCKE.clear()
        for lage, auftrag in auftraege.items():
            if erg.get(lage) and list(noch.get(lage) or [])[:2] == auftrag:
                del noch[lage]


def glocke_uebernehmen(ende: bool = False) -> None:
    """Das Ergebnis des Nebenlaufs gleich sichern, sonst legt der Dienst die Meldung nach einem Neustart noch einmal ab."""
    if ende and _GLOCKE:
        _GLOCKE[0].join(1.0)
    if _GLOCKE and (ende or not _GLOCKE[0].is_alive()):
        stand = _merker(DATEI_ZUSTAND)
        _glocke_ernten((stand.get("meldezaehler") or {}).get("noch") or {}, ende)
        _merker_sichern(DATEI_ZUSTAND, stand)


def meldungen_pruefen(abbild: dict, cfg: dict, laufzeit: float | None = None) -> list:
    """Dauerstoerungen melden - nicht jeden einzelnen Rechengang.

    Zwei Lagen, beide erst nach der eingestellten Zahl aufeinanderfolgender
    Rechengaenge: die Anlage kommt dem Bedarf nicht nach (nicht waehrend einer
    Sperre oder Pause und nicht, wenn nur der Wasservorrat fehlt - der hat seine
    eigene Meldung), und die eigene Station liefert nichts mehr. Eine
    Meldung je Lage und hoechstens eine am Tag, gemerkt in der Zustandsdatei.

    laufzeit: Sekunden seit dem Dienststart. Bis zur Grenze, ab der auch der
    Healthcheck die Station beurteilt, zaehlt ihr Schweigen nicht.

    AUS ab Werk; ausgeschaltet gilt nichts als gemeldet.
    """
    stand = _merker(DATEI_ZUSTAND)
    if not int(cfg.get("melden_ein") or 0):
        if stand.pop("meldezaehler", None):
            _merker_sichern(DATEI_ZUSTAND, stand)
        return []
    zaehler = dict(stand.get("meldezaehler") or {})
    heute = abbild.get("datum") or ""
    raus = []
    noch = {k: w for k, w in (zaehler.get("noch") or {}).items()     # nicht abgelegt und die Lage gilt noch
            if (k != "zisterne" or zaehler.get("zisterne_tag") == heute)
            and isinstance(w, list) and len(w) == 3 and all(isinstance(x, (int, float)) for x in w[1:])}
    _glocke_ernten(noch)

    plan = abbild.get("plan") or {}
    grenze = max(1, int(cfg.get("melden_limit_tage") or 3))
    if int((abbild.get("sperre") or {}).get("aktiv") or 0) \
            or str(plan.get("grund") or "") in ("zisterne_knapp", "zisterne_gekuerzt"):
        if not zaehler.get("limit_gemeldet", int(zaehler.get("limit") or 0) >= grenze):
            zaehler["limit"] = 0
    elif _lage_zaehlen(zaehler, "limit", not int(plan.get("reicht") or 0)
                       and int(plan.get("noetige_durchlaeufe") or 0) > 0, grenze, heute):
        raus.append(("limit", "Die Bewaesserung kommt dem Bedarf seit %d Rechengaengen "
                        "nicht nach (noetig %d, geplant %d)."
                     % (zaehler["limit"], plan.get("noetige_durchlaeufe", 0),
                        plan.get("durchlaeufe", 0))))

    # Wer eine Station eingerichtet hat und NULL Werte von ihr bekommt,
    # hat ein Problem. Wer bewusst keine betreibt und rein mit dem Modell
    # rechnet, hat keines - bis 0.9.18 bekam er dieselbe Meldung, seine
    # Wetterstation liefere nichts mehr. Der Reiter Test hatte diesen
    # Waechter schon; hier fehlte er.
    herkunft = abbild.get("herkunft") or {}
    zuordnung = json_lesen(DATEI_QUELLEN)
    felder = [g for g, f in ((zuordnung or {}).get("felder") or {}).items()
              if isinstance(f, dict) and f.get("weg") and g not in ("zisterne", "bodenfeuchte")]
    eingerichtet = len(felder)
    hat_station = any(herkunft.get(g) == "station" for g in felder)
    stumm = bool(herkunft and eingerichtet > 0 and not hat_station)
    anlauf = laufzeit is not None and laufzeit <= 3 * max(600, min(3600, int(cfg.get("takt") or 300)))
    grenze2 = max(1, int(cfg.get("melden_station_tage") or 2))
    if not (stumm and anlauf) and _lage_zaehlen(zaehler, "station", stumm, grenze2, heute):
        raus.append(("station", "Die eigene Wetterstation liefert seit %d Rechengaengen "
                        "keinen Wert mehr - gerechnet wird mit dem Modell."
                     % zaehler["station"]))

    # 0.9.52: knapper Wasservorrat - einmal je Tag, wenn die Rangfolge Zonen auslaesst.
    # 0.9.53: auch, wenn Zonen nur eine gekuerzte Menge bekommen (Teilgabe).
    zi = plan.get("zisterne") or {}
    if (zi.get("ausgelassen") or zi.get("gekuerzt")) and not int((abbild.get("sperre") or {}).get("aktiv") or 0)             and zaehler.get("zisterne_tag") != heute:
        zaehler["zisterne_tag"] = heute
        teile = []
        if zi.get("not"):
            teile.append("zuerst (am Vertrocknen): %s" % ", ".join(str(x) for x in zi["not"]))
        if zi.get("gekuerzt"):
            teile.append("nur ein Teil: %s" % ", ".join(str(x) for x in zi["gekuerzt"]))
        if zi.get("ausgelassen"):
            teile.append("ausgelassen: %s" % ", ".join(str(x) for x in zi["ausgelassen"]))
        raus.append(("zisterne", "Wasservorrat knapp: heute Nacht reicht das Wasser nicht fuer alle Zonen - "
                        "%s." % "; ".join(teile)))

    jetzt = int(time.time())
    noch.update({lage: [text, jetzt, 0] for lage, text in raus})
    noch = zaehler["noch"] = {k: w for k, w in noch.items() if k == "zisterne" or zaehler.get(k + "_gemeldet")}
    zuletzt = max((w[2] for w in noch.values()), default=0)     # ein Versuch fuer alle
    faellig = {} if _GLOCKE else {k: w[:2] for k, w in noch.items() if not noch_warten(w[1], zuletzt, jetzt)}
    for k in faellig:
        noch[k] = faellig[k] + [jetzt]
    stand["meldezaehler"] = zaehler
    _merker_sichern(DATEI_ZUSTAND, stand)
    if faellig:
        # Im Nebenlauf: Ein haengender Webserver haelt den Rechengang so nur zwei Sekunden auf.
        erg: dict = {}
        _GLOCKE[:] = [threading.Thread(target=_glocke_legen, args=(faellig, erg), name="glocke", daemon=True), faellig, erg]
        _GLOCKE[0].start()
        _GLOCKE[0].join(2.0)
        _glocke_ernten(noch)
        _merker_sichern(DATEI_ZUSTAND, stand)
    return [t for _l, t in raus]


def stationslage_protokollieren(abbild: dict) -> bool:
    """Einmal je Tag ins Protokoll: greift die eigene Zuordnung ueberhaupt?

    Anlass, am Geraet gemessen am 06.09.2026: eine Anlage lief sechseinhalb
    Stunden mit eingerichteter Wetterstation, mit empfangenen Nutzlasten
    (34 Sekunden alt) - und NULL uebernommenen Werten. Jede Groesse kam von
    Open-Meteo, 'et0_abdeckung_h' blieb bei 0.0, 'tagesextreme.json' blieb
    leer, und die eigene Rechnung wurde in JEDEM Rechengang verworfen. Im
    Protokoll stand davon nichts.

    Den Waechter dafuer gibt es in meldungen_pruefen() - aber der steigt in
    seiner ersten Zeile aus, wenn 'melden_ein' nicht gesetzt ist, und das
    ist es ab Werk. Eine Benachrichtigung ist auch der falsche Ort: sie ist
    eine Beigabe. Das Protokoll ist der Ort, an dem man nachsieht.

    Deshalb hier, UNABHAENGIG von 'melden_ein' - und genau einmal je Tag.
    In jedem Rechengang waeren es bei einem Zehnminutentakt 144 Zeilen am
    Tag, und das ist dasselbe wie keine.

    Gezaehlt wird gegen die ZUORDNUNG, nicht gegen 'herkunft' allein: fuer
    tmin, tmax, rh_min, rh_max, wind, strahlung_wm2 und regen_tag
    ueberschreibt der Open-Meteo-Rueckfall in quellen.py die Herkunft,
    bevor der Grund gemerkt wird. Wer nur auf 'herkunft' sieht, kann "nie
    eingerichtet" nicht von "eingerichtet und stumm" unterscheiden - genau
    diese Verwechslung hat den Befund oben so lange verdeckt.

    Rueckgabe: True, wenn eine Zeile geschrieben wurde.
    """
    herkunft = abbild.get("herkunft") or {}
    heute = str(abbild.get("datum") or "")
    if not herkunft or not heute:
        return False
    stand = _merker(DATEI_ZUSTAND)
    if stand.get("stationstag") == heute:
        return False

    felder = (json_lesen(DATEI_QUELLEN) or {}).get("felder") or {}
    eingerichtet = sorted(g for g, f in felder.items()
                          if isinstance(f, dict) and f.get("weg"))
    liefern = sorted(g for g in eingerichtet if herkunft.get(g) == "station")
    # Der GRUND gehoert in die Zeile. "tmin, tmax, wind" sagt, WELCHE
    # Groessen schweigen; erst "tmin (pfad_fehlt)" sagt, wonach zu suchen
    # ist. Ohne ihn ist "eingerichtet und stumm" von "nie eingerichtet"
    # nicht zu unterscheiden - genau daran hing der Geraetebefund vom
    # 06.09.2026 sechseinhalb Stunden lang.
    gruende = abbild.get("herkunft_grund") or {}
    stumm = ["%s (%s)" % (g, gruende[g]) if gruende.get(g) else g
             for g in eingerichtet if g not in liefern]

    if not eingerichtet:
        _LOG.info("Eigene Messquellen: keine eingerichtet - gerechnet wird "
                  "mit dem Modell.")
    elif not liefern:
        _LOG.warning("Eigene Messquellen: %d eingerichtet, KEIN einziger Wert "
                     "uebernommen (%s) - gerechnet wird mit dem Modell. "
                     "Die Zuordnung im Reiter Quellen passt nicht mehr zu "
                     "dem, was die Station sendet.",
                     len(eingerichtet), ", ".join(stumm))
    elif stumm:
        _LOG.info("Eigene Messquellen: %d von %d liefern; ohne Wert: %s.",
                  len(liefern), len(eingerichtet), ", ".join(stumm))
    else:
        _LOG.info("Eigene Messquellen: alle %d liefern.", len(eingerichtet))

    stand["stationstag"] = heute
    _merker_sichern(DATEI_ZUSTAND, stand)
    return True


# ---------------------------------------------------------------- Dateien

# Die Rueckgabecodes der MQTT-Anmeldung, damit die Meldung den Grund
# nennt statt einer Zahl. Quelle: MQTT 3.1.1, Abschnitt 3.2.2.3.
# Am Geraet gemessen (06.09.2026, mosquitto mit allow_anonymous false):
# ein falsches Kennwort wird mit 5 abgewiesen, NICHT mit 4. Mosquitto
# fasst "Kennwort falsch" und "gar keine Anmeldung" zu einem Code
# zusammen. Der Text zu 5 muss deshalb beide Faelle nennen - bis 0.9.20
# nannte er nur den selteneren und schickte den Anwender damit an die
# falsche Stelle.
# Beide Zaehlweisen. paho 1.x liefert die CONNACK-Codes aus MQTT 3.1.1
# (1-5), paho 2.x bildet dieselben Faelle auf die Ursachencodes von MQTT 5
# ab (132-136). Bis 0.9.26 kannte die Tabelle nur 1-5: unter paho 2.x stand
# bei falschen Zugangsdaten "unbekannter Grund" im Protokoll. Heute faellt
# das nicht auf, weil im Venv dieser Linie paho 1.6.1 steckt (am Geraet
# gemessen 17.09.2026) - ein 'pip install -U' genuegt, um es zu kippen.
CONNACK_TEXT = {
    1: "Protokollfassung abgelehnt",
    2: "Kennung abgelehnt",
    3: "Broker nicht verfuegbar",
    # 4 benutzt mosquitto nicht; andere Broker schon.
    4: "Benutzername oder Kennwort falsch",
    5: "nicht berechtigt - Benutzername oder Kennwort falsch, oder der "
       "Broker verlangt eine Anmeldung",
    132: "Protokollfassung abgelehnt",
    133: "Kennung abgelehnt",
    136: "Broker nicht verfuegbar",
    134: "Benutzername oder Kennwort falsch",
    135: "nicht berechtigt - Benutzername oder Kennwort falsch, oder der "
         "Broker verlangt eine Anmeldung",
}


class _Uebersprungen(Exception):
    """Kein Fehler: dieser Takt wurde ausgelassen, weil ein anderer Lauf
    gerade rechnet. Eigene Klasse, damit der Auffangzweig sie nicht als
    "Rechengang fehlgeschlagen" protokolliert und keine Stoerung meldet."""


class Rechensperre:
    """Verhindert, dass Dienstschleife und "Jetzt rechnen" zugleich rechnen.

    json_schreiben() ist unteilbar (Nebendatei, fsync, os.replace) - eine
    halb geschriebene Datei kann nicht entstehen. Ein VERLORENES Schreiben
    schon: zwei Laeufe lesen denselben Verlauf, beide schreiben, und die
    Gieß-Rueckmeldung des ersten ist fort. Gemessen mit verschraenkten
    Lese-/Schreibfolgen am 06.09.2026.

    Die Sperre faellt OFFEN aus: gibt es kein fcntl (Bau-Rechner, Windows)
    oder laesst sich die Datei nicht anlegen, wird gerechnet wie bisher.
    Ein Schutz, der den Dienst anhaelt, waere schlimmer als der Schaden.
    Das Betriebssystem gibt die Sperre beim Prozessende von selbst frei;
    eine liegengebliebene Sperrdatei blockiert deshalb nichts.
    """

    def __init__(self, warte_s: float = 0.0) -> None:
        self.warte_s = float(warte_s)
        self._f = None

    def __enter__(self) -> bool:
        try:
            import fcntl
        except ImportError:
            return True
        try:
            os.makedirs(DATADIR, exist_ok=True)
            self._f = open(os.path.join(DATADIR, "rechnen.lock"), "w")
        except OSError:
            self._f = None
            return True
        ende = time.time() + self.warte_s
        while True:
            try:
                fcntl.flock(self._f.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
                return True
            except OSError:
                if time.time() >= ende:
                    return False
                time.sleep(0.5)

    def __exit__(self, *_a) -> None:
        if self._f is not None:
            try:
                self._f.close()
            except OSError:
                pass
            self._f = None


def dienstsperre_nehmen() -> bool:
    """C1 (Durchgang 30.09.2026): nur EIN Dienst je Installation.

    Sperrdatei dienst.lock im Datenordner, fcntl.flock ohne Warten. Der
    Deskriptor wird mit O_CLOEXEC geoeffnet und bleibt offen, solange der
    Dienst laeuft; das Betriebssystem gibt die Sperre beim Prozessende
    selbst frei. Rueckgabe False: ein anderer Dienst haelt sie.

    Ohne fcntl (Bau-Rechner) oder ohne anlegbare Datei faellt die Sperre
    OFFEN aus, wie die Rechensperre: dann bleibt es bei der Sperre in
    dienst.sh.
    """
    global _DIENSTSPERRE
    try:
        import fcntl  # noqa: PLC0415
    except ImportError:
        return True
    try:
        fd = os.open(DATEI_DIENSTSPERRE,
                     os.O_RDWR | os.O_CREAT | getattr(os, "O_CLOEXEC", 0), 0o644)
    except OSError as f:
        _LOG.warning("Sperrdatei %s nicht anlegbar (%s) - es gilt nur die "
                     "Startsperre in dienst.sh.", DATEI_DIENSTSPERRE, f)
        return True
    try:
        fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
    except OSError:
        os.close(fd)
        return False
    _DIENSTSPERRE = fd
    return True


_DIENSTSPERRE = None


def json_lesen(p: str) -> dict:
    """Eine JSON-Datei lesen - und einen Schaden nicht verschweigen.

    Bis 0.9.18 gaben "gibt es nicht" und "ist Muell" dasselbe zurueck:
    ein leeres Verzeichnis, ohne eine Zeile im Protokoll. Eine
    beschaedigte verlauf.json liess damit jede Zone mit Fuellstand 100 %
    und Bedarf 0 dastehen, und der naechste Lauf schrieb die Datei mit
    einem einzigen Tag neu - die Vorgeschichte war endgueltig weg.

    Eine unlesbare Datei wird deshalb beiseitegelegt und gemeldet. Fehlt
    sie oder ist sie leer, ist das der Normalfall des ersten Laufs und
    bleibt still.
    """
    try:
        with open(p, "r", encoding="utf-8") as fh:
            d = json.load(fh)
        return d if isinstance(d, dict) else {}
    except OSError:
        return {}
    except ValueError as f:
        beiseite = "%s.kaputt.%s" % (p, time.strftime("%Y%m%d_%H%M%S"))
        try:
            os.replace(p, beiseite)
            _LOG.error("%s ist unlesbar (%s) und liegt jetzt als %s "
                       "daneben.", os.path.basename(p), f,
                       os.path.basename(beiseite))
        except OSError as g:
            _LOG.error("%s ist unlesbar (%s) und liess sich nicht "
                       "beiseitelegen: %s", os.path.basename(p), f, g)
        return {}


def json_schreiben(p: str, d: Any, rechte: int | None = None) -> bool:
    """Nebendatei schreiben, dann umbenennen - os.replace ist unteilbar.

    Der Name der Nebendatei traegt die Prozessnummer. Ohne sie hiess sie
    schlicht <datei>.tmp, und die ist nicht eindeutig: der Dienst schreibt
    abbild.json im Takt, und derselbe Code laeuft ein zweites Mal, sobald
    jemand im Reiter Test auf 'Jetzt rechnen' klickt (dienst.sh einmal).
    Beide schrieben dann in dieselbe Nebendatei, und was am Ende umbenannt
    wurde, war eine Mischung aus zwei JSON-Dokumenten - also keines.

    fsync vor dem Umbenennen: ohne ihn steht nach einem Stromausfall zwar
    ein Dateiname da, aber womoeglich noch kein Inhalt. Beim Verlauf des
    Wasserhaushalts waere das der Unterschied zwischen 'Bilanz laeuft
    weiter' und 'faengt bei null an'.
    """
    tmp = "%s.tmp.%d" % (p, os.getpid())
    try:
        os.makedirs(os.path.dirname(p), exist_ok=True)
        with open(tmp, "w", encoding="utf-8") as fh:
            json.dump(d, fh, ensure_ascii=False, indent=1)
            fh.flush()
            os.fsync(fh.fileno())
        if rechte is not None:
            os.chmod(tmp, rechte)
        os.replace(tmp, p)
        return True
    except (OSError, TypeError, ValueError) as f:
        # TypeError/ValueError: ein nicht serialisierbarer Wert im Abbild.
        # Ohne diesen Zweig bliebe eine halbe Nebendatei liegen und der
        # Fehler flöge bis in die Hauptschleife.
        _LOG.error("Konnte %s nicht schreiben: %s", p, f)
        try:
            os.unlink(tmp)
        except OSError:
            pass
        return False


def config() -> dict:
    c = dict(VORGABEN)
    c.update(json_lesen(DATEI_CONFIG))
    return c


# ---------------------------------------------------------------------
# C4, C5 (Durchgang 30.09.2026): die Konfiguration des Dienstes.
#
# config() oben bleibt fuer die Deinstallation (--mqtt-leeren) und den
# Selbsttest. Der Rechenweg liest ueber config_streng(), und das rechnet
# NIE mit Werksvorgaben (Entscheidung Frage 6/11: "Nie wird mit
# Werksvorgaben gegossen").
#
# Bis 0.9.34 legte json_lesen() eine unlesbare bewaesserung.json beiseite
# und gab {} zurueck; config() fuellte daraus die Werksvorgaben, und der
# Dienst rechnete mit Breite 0, Laenge 0 und dem Werksfenster weiter. Die
# Datei war danach fort, und schon der naechste Neustart scheiterte an
# der fehlenden Konfiguration, bis jemand die Oberflaeche oeffnete. Ein
# unlesbarer Takt ("takt": "x") warf vor dem try und liess den Dienst im
# Minutentakt abstuerzen (Pruefbericht Code, C4/C5).
#
# Jetzt: wie bw_config() in bw_lib.php. Traegt die Konfiguration kein
# Aktionstoken (fehlt, leer, "{}", unlesbar, ohne Token) und liegt eine
# Zweitschrift MIT Token daneben, wird sie zurueckgeholt; der verdraengte
# Stand bleibt als <datei>.kaputt.<zeit> (0600) liegen. Sonst gilt die
# Konfiguration als kaputt: nicht rechnen, der letzte gute Plan bleibt
# stehen, ok=0 geht hinaus, gebremst eine Zeile im Protokoll.
# ---------------------------------------------------------------------
if ANLAGE:
    DATEI_SICHERUNG = os.path.join(HOME, "config", "plugins", ORDNER + ".backup.json")
else:
    DATEI_SICHERUNG = os.path.join(CONFIGDIR, "bewaesserung.backup.json")


class KonfigKaputt(Exception):
    """Die Konfiguration taugt nicht zum Rechnen (C4, C5)."""


def _json_lage(p: str) -> tuple:
    """Wie bw_json_lage() in bw_lib.php: (Lage, Daten). Legt NICHTS beiseite.

    Lage: fehlt, unlesbar, leer, ungueltig, neu (genau "{}") oder ok.
    """
    try:
        with open(p, "r", encoding="utf-8") as fh:
            roh = fh.read()
    except FileNotFoundError:
        return ("fehlt", {})
    except (OSError, UnicodeDecodeError, ValueError):
        return ("unlesbar", {})
    roh = roh.strip()
    if not roh:
        return ("leer", {})
    try:
        d = json.loads(roh)
    except ValueError:
        return ("ungueltig", {})
    if not isinstance(d, dict):
        return ("ungueltig", {})
    return ("neu" if roh == "{}" else "ok", d)


def _hat_token(d: dict) -> bool:
    return isinstance(d, dict) and str(d.get("aktionstoken") or "").strip() != ""


def _config_beiseite(grund: str) -> None:
    """Wie bw_config_beiseite(): der verdraengte Stand bleibt liegen, 0600.
    Leerraum, "{}" und "[]" tragen nichts und bekommen keine Nebendatei."""
    try:
        with open(DATEI_CONFIG, "rb") as fh:
            rest = b"".join(fh.read().split())
    except OSError:
        return
    if rest in (b"", b"{}", b"[]"):
        return
    beiseite = "%s.kaputt.%s" % (DATEI_CONFIG, time.strftime("%Y%m%d_%H%M%S"))
    if os.path.exists(beiseite):
        return
    try:
        os.replace(DATEI_CONFIG, beiseite)
        os.chmod(beiseite, 0o600)
        _LOG.error("Die Konfiguration %s und liegt jetzt als %s daneben.",
                   grund, os.path.basename(beiseite))
    except OSError as f:
        _LOG.error("Die Konfiguration %s und liess sich nicht beiseitelegen: %s",
                   grund, f)


def _pflichtzahlen(c: dict) -> dict:
    """Jede Zahl, die VORGABEN als Zahl fuehrt, muss eine endliche Zahl sein.

    Eine Zahl als Zeichenkette ("300") wird zur Zahl - so lesen sie die
    Rechenwege ohnehin (int(), float()). Was sich nicht lesen laesst, macht
    die Konfiguration kaputt, und der Name steht in der Meldung.
    """
    schlecht = []
    for k, vorgabe in VORGABEN.items():
        if isinstance(vorgabe, bool) or not isinstance(vorgabe, (int, float)):
            continue
        w = c.get(k)
        z = None
        if isinstance(w, bool):
            z = float(int(w))
        elif isinstance(w, (int, float)):
            z = float(w)
        elif isinstance(w, str):
            try:
                z = float(w.strip())
            except ValueError:
                z = None
        if z is None or z != z or z in (float("inf"), float("-inf")):
            schlecht.append(k)
            continue
        if isinstance(w, str):
            c[k] = int(z) if isinstance(vorgabe, int) else z
    if schlecht:
        raise KonfigKaputt("unlesbare Zahl in %s" % ", ".join(sorted(schlecht)))
    return c


_LAGE_TEXT = {
    "fehlt": "fehlt",
    "unlesbar": "ist nicht lesbar",
    "leer": "ist leer",
    "neu": "ist noch nicht eingerichtet ({})",
    "ungueltig": "ist kein gueltiges JSON",
    "ok": "traegt kein Aktionstoken",
}


def config_streng() -> dict:
    """Die Konfiguration fuer den Rechenweg - oder KonfigKaputt."""
    lage, d = _json_lage(DATEI_CONFIG)
    if not (lage == "ok" and _hat_token(d)):
        z_lage, z = _json_lage(DATEI_SICHERUNG)
        if z_lage == "ok" and _hat_token(z):
            _config_beiseite("war " + _LAGE_TEXT.get(lage, lage))
            if json_schreiben(DATEI_CONFIG, z, 0o600):
                _LOG.error("Die Konfiguration %s und wurde aus der Zweitschrift %s "
                           "zurueckgeholt. Die Ursache besteht moeglicherweise fort.",
                           _LAGE_TEXT.get(lage, lage), os.path.basename(DATEI_SICHERUNG))
            else:
                _LOG.error("Die Konfiguration %s; die Zweitschrift %s liess sich nicht "
                           "zurueckschreiben - gerechnet wird mit der Zweitschrift.",
                           _LAGE_TEXT.get(lage, lage), os.path.basename(DATEI_SICHERUNG))
            lage, d = "ok", z
    if lage != "ok":
        raise KonfigKaputt("%s %s" % (os.path.basename(DATEI_CONFIG),
                                      _LAGE_TEXT.get(lage, lage)))
    c = dict(VORGABEN)
    c.update(d)
    return _pflichtzahlen(c)


# ---------------------------------------------------------------------
# M1, C4 (Durchgang 30.09.2026): der letzte gute Plan bleibt stehen.
#
# Entscheidung Frage 6/11: "Faellt die Wetterquelle aus oder ist die
# Konfiguration kaputt, bleibt der letzte gute Plan stehen (aus dem
# Abbild), und ok geht auf 0." Bis 0.9.34 rechnete der Dienst bei einem
# Ausfall von Open-Meteo mit leerer Vorschau weiter - ohne
# Regenvorhersage kippte der Plan auf "giessen" (Pruefbericht MQTT, M1).
# ---------------------------------------------------------------------
def standort_gesetzt(cfg: dict) -> bool:
    try:
        return abs(float(cfg["breite"])) > 0.001 or abs(float(cfg["laenge"])) > 0.001
    except (KeyError, TypeError, ValueError):
        return False


def quelle_ausgefallen(abbild: dict, cfg: dict) -> str:
    """Der Grund, warum dieser Rechengang keinen Plan stellen darf - oder ''.

    Nur mit eingetragenem Standort: ohne ihn fragt der Dienst Open-Meteo gar
    nicht, und das Verhalten bleibt wie bis 0.9.34.
    """
    if not standort_gesetzt(cfg):
        return ""
    if not int(abbild.get("online_ok") or 0):
        return ("Wetterquelle Open-Meteo ausgefallen: %s"
                % (abbild.get("online_fehler") or "keine brauchbare Antwort"))
    if not int(abbild.get("online_zukunft") or 0):
        return "Wetterquelle Open-Meteo lieferte keine Vorhersagetage"
    if abbild.get("et0") is None:
        return "fuer heute liegt keine Verdunstung (ET0) vor"
    return ""


def plan_halten(grund: str, frisch: dict | None = None) -> dict:
    """Das Abbild auf ok=0 stellen und den letzten guten Plan darin lassen.

    Gut ist ein Abbild mit Plan und Zeitstempel, das ok=1 traegt oder
    selbst schon einen gehaltenen Plan fuehrt. 'ts' bleibt der des guten
    Rechengangs - ALTER am Endpunkt waechst also weiter und sagt die
    Wahrheit ueber den Plan. Gibt es keinen guten Plan, bleibt ein Abbild
    ohne 'ts' und ohne Plan; der Endpunkt antwortet dann mit 503 (C3).
    """
    alt = json_lesen(DATEI_ABBILD)
    gut = (bool(alt.get("plan")) and bool(alt.get("ts"))
           and (int(alt.get("ok") or 0) == 1 or int(alt.get("plan_gehalten") or 0) == 1))
    if gut:
        neu = dict(alt)
        neu["ok"] = 0
        neu["plan_gehalten"] = 1
    else:
        neu = {"ok": 0, "datum": datetime.date.today().isoformat()}
    neu["stoerung"] = str(grund)
    neu["stoerung_ts"] = int(time.time())
    if frisch is not None:
        neu["online_ok"] = int(frisch.get("online_ok") or 0)
        neu["online_fehler"] = str(frisch.get("online_fehler") or grund)
        # Wetter-1: der Stand der Ecowitt-Weiche ist eine Messung dieses
        # Rechengangs, kein Teil des gehaltenen Plans - der Reiter Test soll
        # ihn auch dann zeigen, wenn Open-Meteo ausfaellt.
        if "ecowitt" in frisch:
            neu["ecowitt"] = frisch.get("ecowitt") or {}
    json_schreiben(DATEI_ABBILD, neu)
    return neu


def zustand_stoerung(text: str) -> None:
    """zustand.json auf ok=0."""
    zustand_schreiben({"ok": 0, "ts": int(time.time()), "fehler": str(text)})


_STOERUNG_GEMELDET = {"zeit": 0.0, "text": ""}


def stoerung_melden(text: str) -> None:
    """Hoechstens eine Zeile je Stunde - oder sofort, wenn sich der Grund
    aendert. Der Dienst versucht es in jedem Takt erneut."""
    if (text != _STOERUNG_GEMELDET["text"]
            or time.time() - _STOERUNG_GEMELDET["zeit"] >= 3600):
        _STOERUNG_GEMELDET["zeit"] = time.time()
        _STOERUNG_GEMELDET["text"] = text
        _LOG.error(text)


def vorlagen() -> dict:
    for k in (DATEI_VORLAGEN, str(HIER.parent / "templates" / "quellen.json")):
        d = json_lesen(k)
        if d.get("groessen"):
            return d
    return {"groessen": {}, "vorlagen": {}, "einheiten": {}}


def pflanzen() -> dict:
    for k in (DATEI_PFLANZEN, str(HIER.parent / "templates" / "pflanzen.json")):
        d = json_lesen(k)
        if d.get("bepflanzung"):
            return d
    return {"bepflanzung": {}, "boden": {}, "regner": {}}


def zonen() -> list[dict]:
    d = json_lesen(DATEI_ZONEN)
    z = d.get("zonen")
    return z if isinstance(z, list) else []


# Eine Funktion zonen_speichern() stand hier bis 0.9.6 und wurde von keiner
# Zeile aufgerufen. Sie ist entfernt, nicht bloss auskommentiert: eine
# Schreibfunktion im Dienst, die aussieht, als schriebe der Dienst den
# Zonenstand zurueck, ist eine falsche Faehrte. Der Zonenstand 'dr' wird
# bewusst NICHT fortgeschrieben - die Bilanz entsteht bei jedem Lauf neu aus
# dem Verlauf, und zwei Quellen fuer dieselbe Zahl liefen zwangslaeufig
# auseinander.


# ------------------------------------------------------------------- MQTT

def bw_autostart(w):
    return w is None or str(w).strip().lower() in ("", "1", "true", "yes", "on", "enabled", "enable", "check", "checked", "select", "selected")


def mqtt_gateway() -> dict:
    """Das MQTT-Gateway ist seit LoxBerry 3 Bestandteil des Systems.

    Massgeblich ist 'Gatewayautostart', nicht 'Brokerhost': letzterer steht ab
    Werk auf 'localhost' und sagt deshalb nichts darueber aus, ob das Gateway
    ueberhaupt laeuft.

    Im Archivmodus (_anlage()) gibt es keinen Gateway: die general.json der
    Anlage wird aus einem Archiv heraus nicht einmal gelesen - ohne Wurzel
    waere der Pfad sonst relativ zum Arbeitsverzeichnis.
    """
    if not ANLAGE:
        return {"gefunden": 0}
    d = json_lesen(os.path.join(HOME, "config", "system", "general.json"))
    m = d.get("Mqtt") or d.get("MQTT") or {}
    if not isinstance(m, dict):
        return {"gefunden": 0}
    def hol(gross, klein):
        return m.get(gross, m.get(klein, ""))

    return {
        "gefunden": 1,
        "autostart": 1 if bw_autostart(hol("Gatewayautostart", "gatewayautostart")) else 0,
        "udpport": int(hol("Udpinport", "udpinport") or 0),
        "broker": str(hol("Brokerhost", "brokerhost") or ""),
        "brokerport": int(hol("Brokerport", "brokerport") or 1883),
        # Die Anmeldedaten des Brokers. Die PHP-Seite liest sie seit jeher,
        # der Dienst nicht - und verband sich deshalb anonym. Verlangt der
        # Broker eine Anmeldung, kam nie eine Nachricht an, und im Protokoll
        # stand 'Broker nicht erreichbar'.
        "user": str(hol("Brokeruser", "brokeruser") or ""),
        "pw": str(hol("Brokerpass", "brokerpass") or ""),
    }


# Welche Themen zurueckbehalten werden.
#
# Hausstandard seit 03.09.2026: Zustaende retained, Messwerte mit Zeitbezug
# nicht, das Lebenszeichen nie. Zustand ist hier alles, was einen Sollwert
# oder ein Flag traegt - nach einem Neustart des Miniservers oder des
# Gateways muss es sofort wieder dastehen. Messwerte (et0, liter, minuten,
# fuellstand, bedarf, defizit, gegossen) gehen bewusst OHNE Retain hinaus,
# damit nach einem Ausfall kein alter Wert als aktuell erscheint; ebenso
# 'alter', 'ts' und 'zaehler'.
#
# Bis 0.9.21 ging KEIN einziges Thema retained hinaus. Ueber Gateway v1
# heisst das UDP-Verb dafuer 'retain' statt 'publish' - gemessen am
# 06.09.2026 im Quelltext des Geraets (mqttgateway.pl:293: der UDP-Eingang
# kennt genau publish, retain, reconnect, save_relayed_states).
#
# 'sperrgrund' steht seit 0.9.27 NICHT mehr hier. Das Thema ist fast immer
# leer, und eine leere Nutzlast mit Retain LOESCHT das zurueckbehaltene
# Thema (am Broker gemessen 14.09.2026). Am Geraet standen am 17.09.2026
# deshalb 17 statt der 18 zurueckbehaltenen Themen, die die Tabelle
# versprach - 'sperrgrund' fehlte. Ob gesperrt ist, sagt 'gesperrt', und
# das bleibt retained.
#
# 'ok' und '<zone>/ok' stehen seit 0.9.33 NICHT mehr hier (Regeln/07,
# Abschnitt 3, Entscheidungen vom 18. und 19.09.2026: 'ok' ist nie retained,
# und eine Aussage des Dienstes ueber sich selbst ebensowenig). 'ok' sagt,
# ob die eigene Rechnung durchlief; stirbt der Dienst, bliebe ein
# zurueckbehaltenes 'ok=1' stehen, und nach einem Neustart von Broker oder
# Gateway laese Loxone "in Ordnung" von einem Dienst, der nicht mehr
# rechnet. Bis 0.9.32 ging im Stoerungsweg sogar 'ok=0' ausdruecklich
# retained hinaus. In WSL am empfangenen Paket gemessen
# (Pruefung-Bewaesserung-0.9.33, Faelle R1h, R1i, R3a): 'retain'. Die
# Altwerte raeumt mqtt_altlast_abraeumen() einmal ab.
#
# Seit 0.9.34 geht GAR NICHTS mehr retained hinaus - auch die Planwerte
# nicht ('giessen', 'reicht', 'gesperrt', 'plan_fest', 'deckt',
# 'durchlaeufe', 'noetige_durchlaeufe', je Zone 'sekunden' und
# 'durchlaeufe'). Entscheidung des Hausherrn vom 25.09.2026: der Plan gilt
# "fuer heute Nacht" und wird allein durch die Uhr falsch (Zeitbezug,
# Regeln/07 Abschnitt 3). Zurueckbehalten lieferte der Broker nach einem
# Neustart von Miniserver oder Gateway einen Plan, der Tage alt sein
# konnte - etwa wenn der Dienst seither stand. Jetzt kommt der Plan mit dem
# naechsten Vollversand, spaetestens max(600, takt) Sekunden nach dem
# Neustart (siehe Dienst.laufen()); bis dahin haelt Loxone, was es hat.
# Die beiden Tabellen bleiben stehen - ausdruecklich leer -, damit die
# Spalte "zurueckbehalten?" im Reiter MQTT und die Zeile "Retain" im Reiter
# Test weiter gegen den Dienst pruefen (bw_retain_python() nimmt genau
# diese Schreibweise als "gelesen, leer").
#
# 0.9.52: 'pause_bis' geht wieder retained hinaus - als einziges Thema. Es ist
# kein Plan "fuer heute Nacht", sondern ein Zustand, den ein Mensch gesetzt hat,
# mit einem ABSOLUTEN Datum (Regeln/07: ein absoluter Zeitpunkt ist retained;
# Funkwacht 1.0.3, 'letzte'). Die Uhr macht ihn nicht falsch, und nach einem
# Neustart von Miniserver oder Gateway steht sofort da, bis wann pausiert ist.
# Ohne Pause steht dort "-", nie ein leerer Wert (eine leere retain-Nutzlast
# loeschte das Thema). 'pausiert' (0/1) folgt dagegen der Uhr und bleibt
# fluechtig wie 'gesperrt'.
RETAINED_GLOBAL = {
    "pause_bis",
}
RETAINED_ZONE = ()

# Alle Themen, die dieser Dienst sendet - fuer das Abraeumen und die
# Deinstallation. Was hier nicht steht, ist kein eigenes Thema und wird nie
# geloescht (etwa ein fremdes Thema unter demselben Praefix).
# Gruppe 2 / MQTT (0.9.44): dazu das Lebenszeichen status/ok, status/ts, status/zaehler (lebenszeichen_senden())
# und je Zone "gemessen" (Becherprobe gemacht). Der Reiter Test haelt die Namenstabelle (bw_mqtt_namen() in
# bw_lib.php) gegen diese beiden Listen.
MQTT_GLOBAL = ("ok", "et0", "durchlaeufe", "noetige_durchlaeufe", "reicht",
               "giessen", "alter", "ts", "zaehler", "gesperrt", "sperrgrund",
               "plan_fest", "deckt", "gekuerzt_min",
               "status/ok", "status/ts", "status/zaehler",
               "pausiert", "pause_bis", "ausgelassen")
MQTT_ZONE = ("ok", "defizit_mm", "bedarf_mm", "dr_mm", "fuellstand", "liter",
             "minuten", "sekunden", "durchlaeufe", "gegossen_mm", "gemessen")
# Was frueher zurueckbehalten hinausging und es heute nicht mehr tut: 'ok'
# und '<zone>/ok' bis 0.9.32, 'sperrgrund' bis 0.9.26, die Planwerte bis
# 0.9.33. Nur diese gehen im UDP-Rueckfall als leere retain-Nutzlast hinaus
# - und nur, wenn im selben Zug ein gueltiger Wert folgt (mqtt_senden());
# am Broker wird jedes eigene, heute fluechtige Thema geloescht, das
# wirklich behalten dasteht.
ALTLAST_UDP_GLOBAL = ("ok", "sperrgrund", "giessen", "reicht", "gesperrt",
                      "plan_fest", "deckt", "durchlaeufe", "noetige_durchlaeufe")
ALTLAST_UDP_ZONE = ("ok", "sekunden", "durchlaeufe")
DATEI_RETAIN_ALTLAST = os.path.join(DATADIR, "retain_altlast")
# M4 (Durchgang 30.09.2026): Zeitpunkt des letzten UDP-Rueckfalls.
DATEI_RETAIN_UDP_AM = os.path.join(DATADIR, "retain_altlast_udp_am")
# M6/M7 (Durchgang 30.09.2026): das zuletzt benutzte alte Praefix
# (schreibt die Oberflaeche) und der Merker fuer "MQTT aus, geleert".
DATEI_PRAEFIX_ALT = os.path.join(DATADIR, "mqtt_praefix_alt")
DATEI_MQTT_AUS = os.path.join(DATADIR, "mqtt_aus_geleert")


def mqtt_eigenes_thema(praefix: str, thema: str) -> tuple:
    """(art, feld) fuer ein EIGENES Thema unter <praefix>/, sonst ('', '').
    art ist 'global' oder 'zone'."""
    if not thema.startswith(praefix + "/"):
        return ("", "")
    rest = thema[len(praefix) + 1:]
    if rest in MQTT_GLOBAL:
        return ("global", rest)
    teile = rest.split("/")
    if len(teile) == 2 and teile[0] and teile[1] in MQTT_ZONE:
        return ("zone", teile[1])
    return ("", "")


def mqtt_fluechtig(art: str, feld: str) -> bool:
    """Geht dieses eigene Thema OHNE retain hinaus?"""
    if art == "global":
        return feld not in RETAINED_GLOBAL
    if art == "zone":
        return feld not in RETAINED_ZONE
    return False


def _altlast_kennung(weg: str, praefix: str) -> str:
    """Weg, Praefix und die Liste der fluechtigen Namen. Ein anderer Praefix
    oder eine geaenderte Liste raeumt erneut ab; ein Merker, der ueber UDP
    entstand, gilt nicht fuer den Brokerweg - und kein Merker einer
    Vorfassung taeuscht ein "schon erledigt" vor."""
    namen = sorted([n for n in MQTT_GLOBAL if mqtt_fluechtig("global", n)]
                   + ["<zone>/" + n for n in MQTT_ZONE if mqtt_fluechtig("zone", n)])
    return "|".join((weg, praefix, ",".join(namen)))


def _merker_lesen() -> str:
    try:
        with open(DATEI_RETAIN_ALTLAST, "r", encoding="utf-8") as fh:
            return fh.read().strip()
    except OSError:
        return ""


def _merker_schreiben(kennung: str) -> None:
    tmp = "%s.tmp.%d" % (DATEI_RETAIN_ALTLAST, os.getpid())
    try:
        os.makedirs(DATADIR, exist_ok=True)
        with open(tmp, "w", encoding="utf-8") as fh:
            fh.write(kennung + "\n")
        os.replace(tmp, DATEI_RETAIN_ALTLAST)
    except OSError as f:
        _LOG.warning("MQTT: Merker %s nicht geschrieben: %s",
                     os.path.basename(DATEI_RETAIN_ALTLAST), f)


def _broker_leeren(praefix: str, auswahl, warten: float = 3.0) -> dict:
    """Behaltene Themen unter <praefix>/ am Broker loeschen und NACHLESEN.

    paho mit Brokerhost, Brokerport, Brokeruser und Brokerpass aus
    general.json (mqtt_gateway(), derselbe Weg wie der Horcher):
      1. geloescht wird nur, was WIRKLICH behalten im Broker liegt - gefunden
         ueber ein Abonnement - und was auswahl(thema) freigibt;
      2. danach ein zweites Abonnement: was dann noch behalten ankommt, ist
         stehengeblieben.
    Rueckgabe {"rc", "geleert", "rest", "grund"}: rc 0 = nichts (mehr)
    behalten, 1 = nach dem Loeschen stand noch etwas, 2 = nicht moeglich
    (kein paho, Broker fort, Anmeldung abgewiesen, Abonnement abgelehnt).

    Beide Abonnements gelten erst mit ihrem SUBACK. Ein Broker, dessen ACL
    das Lesen verweigert, antwortet mit 0x80 und schickt danach nichts;
    ungeprueft hiess das bis 0.9.33 "nichts behalten", der Merker lag auf
    einer Antwort, die keine war, und --mqtt-leeren meldete "nichts zu
    loeschen" (Muster 11 der Nachlese, 25.09.2026; in WSL gemessen,
    Pruefung-Bewaesserung-0.9.34, Faelle Q4 bis Q6). Bauart:
    bw_mqtt_behalten_liste() im Beschattungswaechter 0.9.21.
    Bauart: LoxBerry-Plugin-BYD-Autos-0.9.17 (_broker_leeren()),
    VolkswagenID 0.9.24 (mqtt_altlast_abraeumen()).
    """
    erg = {"rc": 2, "geleert": [], "rest": [], "grund": ""}
    if not praefix or "#" in praefix or "+" in praefix:
        erg["grund"] = "das Themenpraefix '%s' taugt nicht fuer ein Abonnement" % praefix
        return erg
    try:
        import paho.mqtt.client as mqtt  # noqa: PLC0415
    except ImportError:
        erg["grund"] = "das Paket paho-mqtt fehlt"
        return erg
    import threading  # noqa: PLC0415
    g = mqtt_gateway()
    if not g.get("gefunden"):
        erg["grund"] = "kein MQTT-Abschnitt in der general.json"
        return erg
    host = g.get("broker") or "127.0.0.1"
    if host == "localhost":
        host = "127.0.0.1"
    port = int(g.get("brokerport") or 1883)
    wo = "%s:%s" % (host, port)
    gesehen: set = set()
    angemeldet = threading.Event()
    code = {"wert": None}

    def bei_verbindung(_k, _d, _f, *rest):
        # paho 1.x und VERSION1: rc als Zahl; VERSION2: ReasonCode mit .value
        try:
            code["wert"] = int(getattr(rest[0], "value", rest[0]) or 0) if rest else 0
        except (TypeError, ValueError):
            code["wert"] = 0
        angemeldet.set()

    def bei_nachricht(_k, _d, n):
        # Nur BEHALTENES mit Inhalt: ein live gesendeter Wert ist keine
        # Altlast, und ein leeres Thema ist schon geloescht.
        if n.retain and n.payload and auswahl(n.topic):
            gesehen.add(n.topic)

    # Je Paketkennung die Rueckgabecodes des SUBACK. paho 1.x und VERSION1:
    # granted_qos als Zahlen; VERSION2: ReasonCode-Objekte mit .value.
    # 0x80 und darueber heisst abgelehnt.
    subacks: dict = {}

    def bei_abo(_k, _d, mid, codes, *_rest):
        werte = []
        try:
            for c in (codes or ()):
                werte.append(int(getattr(c, "value", c)))
        except (TypeError, ValueError):
            werte = [0x80]
        subacks[mid] = werte or [0x80]

    def abonnieren() -> str:
        """praefix/# abonnieren und den SUBACK abwarten. '' = bestaetigt,
        sonst der Grund, warum der Broker nicht zu fragen ist."""
        erg_sub = k.subscribe(praefix + "/#")
        try:
            rc_sub, mid = int(erg_sub[0]), erg_sub[1]
        except (TypeError, ValueError, IndexError):
            return "das Abonnement liess sich nicht absenden (%r)" % (erg_sub,)
        if rc_sub != 0:
            return "das Abonnement liess sich nicht absenden (rc %d)" % rc_sub
        ende = time.time() + 10
        while mid not in subacks and time.time() < ende:
            time.sleep(0.05)
        if mid not in subacks:
            return "der Broker %s hat das Abonnement nicht bestaetigt (kein SUBACK)" % wo
        schlecht = [w for w in subacks[mid] if w >= 0x80]
        if schlecht:
            return ("der Broker %s verweigert das Lesen von '%s/#' (SUBACK 0x%02X)"
                    % (wo, praefix, schlecht[0]))
        return ""

    name = "bewaesserung-leeren-%d" % os.getpid()
    try:
        k = mqtt.Client(mqtt.CallbackAPIVersion.VERSION2, client_id=name)
    except (AttributeError, TypeError):
        k = mqtt.Client(client_id=name)
    k.on_connect = bei_verbindung
    k.on_message = bei_nachricht
    k.on_subscribe = bei_abo
    if g.get("user"):
        k.username_pw_set(str(g["user"]), str(g.get("pw") or "") or None)
    try:
        k.connect(host, port, 30)
    except Exception as f:  # noqa: BLE001
        erg["grund"] = "der Broker %s ist nicht erreichbar (%s: %s)" % (wo, type(f).__name__, f)
        return erg
    k.loop_start()
    try:
        if not angemeldet.wait(10):
            erg["grund"] = "der Broker %s hat auf die Verbindung nicht geantwortet" % wo
            return erg
        if code["wert"]:
            erg["grund"] = ("der Broker %s hat die Anmeldung abgewiesen (CONNACK %d: %s)"
                            % (wo, code["wert"], CONNACK_TEXT.get(code["wert"], "unbekannter Grund")))
            return erg
        grund = abonnieren()
        if grund:
            erg["grund"] = grund
            return erg
        time.sleep(warten)
        k.unsubscribe(praefix + "/#")
        zu_leeren = sorted(gesehen)
        for thema in zu_leeren:
            info = k.publish(thema, b"", qos=1, retain=True)
            try:
                info.wait_for_publish(5)
            except TypeError:           # paho 1.x vor 1.6 kennt kein timeout
                info.wait_for_publish()
        # NACHLESEN: ein neues Abonnement bekommt alles, was noch behalten ist.
        gesehen.clear()
        erg["geleert"] = zu_leeren
        grund = abonnieren()
        if grund:
            # Geloescht ist dann schon; bestaetigt ist es nicht.
            erg["grund"] = "Nachlesen nicht moeglich - " + grund
            return erg
        time.sleep(warten)
        erg["rest"] = sorted(gesehen)
        erg["rc"] = 1 if erg["rest"] else 0
    except Exception as f:  # noqa: BLE001
        erg["rc"] = 2
        erg["grund"] = "das Loeschen am Broker %s scheiterte (%s: %s)" % (wo, type(f).__name__, f)
    finally:
        # ERST abmelden, DANN den Netzstrang anhalten.
        try:
            k.disconnect()
        except Exception:  # noqa: BLE001
            pass
        k.loop_stop()
    return erg


_ALTLAST_GEMELDET = {"zeit": 0.0}


def _altlast_melden(text: str) -> None:
    """Hoechstens eine Zeile je Stunde - der Versuch laeuft in jedem Takt."""
    if time.time() - _ALTLAST_GEMELDET["zeit"] >= 3600:
        _ALTLAST_GEMELDET["zeit"] = time.time()
        _LOG.warning(text)


def mqtt_altlast_abraeumen(praefix: str, zonen_schluessel) -> set:
    """Die zurueckbehaltenen Altwerte frueherer Fassungen einmal abraeumen.

    Erst am Broker (paho): loeschen, NACHLESEN, und nur dann der Merker
    'am-broker-nachgelesen|<praefix>|<liste>'. Blieb etwas stehen, gibt es
    keinen Merker, und es wird im naechsten Takt erneut versucht.

    Geht es am Broker nicht (paho fehlt, Broker fort, Anmeldung abgewiesen),
    liefert die Funktion die Namen, die mqtt_senden() im selben Zug als
    leere retain-Nutzlast UNMITTELBAR vor dem gueltigen Wert schickt. Der
    UDP-Eingang bestaetigt nichts und verwirft unter Last Datagramme
    (Regeln/07); deshalb gibt es auf diesem Weg KEINEN Merker - ein Merker
    auf den Sendeerfolg luegt (Regeln/07, Nachtrag 19.09.2026: am Geraet
    Merker gesetzt, Altwert stand weiter im Broker). Solange der Brokerweg
    nicht geht, wird HOECHSTENS EINMAL JE STUNDE ueber UDP abgeraeumt
    (M4, Durchgang 30.09.2026; bis 0.9.34 in jedem Lauf - bei zehn Minuten
    Takt 144 Loeschbefehle je Thema und Tag, jeder davon beim Miniserver ein
    leerer Wert vor dem gueltigen). Der Zeitpunkt steht in
    retain_altlast_udp_am; ein Merker "erledigt" entsteht auf diesem Weg
    nie. Ist paho spaeter da, wird am Broker nachgelesen und erst dann
    der Merker gesetzt.
    """
    praefix = _mqtt_thema(praefix.strip("/"))
    merker = _merker_lesen()
    if merker == _altlast_kennung("am-broker-nachgelesen", praefix):
        return set()

    def altlast(thema: str) -> bool:
        art, feld = mqtt_eigenes_thema(praefix, thema)
        return bool(art) and mqtt_fluechtig(art, feld)

    erg = _broker_leeren(praefix, altlast)
    if erg["rc"] == 0:
        _merker_schreiben(_altlast_kennung("am-broker-nachgelesen", praefix))
        if erg["geleert"]:
            _LOG.info("MQTT: %d zurueckbehaltene Altwerte frueherer Fassungen am Broker "
                      "geloescht und nachgelesen (%s).", len(erg["geleert"]),
                      ", ".join(erg["geleert"]))
        return set()
    if erg["rc"] == 1:
        _altlast_melden("MQTT: %d von %d zurueckbehaltenen Altwerten stehen noch im Broker "
                        "(zum Beispiel %s) - es wird im naechsten Takt erneut versucht."
                        % (len(erg["rest"]), len(erg["geleert"]), erg["rest"][0]))
        return set()
    # M4: hoechstens ein UDP-Versuch je Stunde. Eine Uhr, die
    # zurueckgesprungen ist (negativer Abstand), sperrt nicht.
    zuletzt = _datei_text(DATEI_RETAIN_UDP_AM)
    try:
        abstand = time.time() - float(zuletzt)
    except ValueError:
        abstand = 3600.0
    if 0 <= abstand < 3600:
        return set()
    try:
        os.makedirs(DATADIR, exist_ok=True)
        with open(DATEI_RETAIN_UDP_AM, "w", encoding="utf-8") as fh:
            fh.write("%d\n" % int(time.time()))
    except OSError as f:
        # Ohne Zeitmerker lieber gar nicht als in jedem Lauf.
        _altlast_melden("MQTT: Zeitmerker %s nicht schreibbar (%s) - kein "
                        "UDP-Abraeumen." % (os.path.basename(DATEI_RETAIN_UDP_AM), f))
        return set()
    _altlast_melden("MQTT: Altwerte am Broker nicht abraeumbar - %s. Sie gehen hoechstens "
                    "einmal je Stunde als leere retain-Nutzlast ueber den UDP-Eingang hinaus, "
                    "unmittelbar vor dem gueltigen Wert (Regeln/07); der UDP-Eingang "
                    "bestaetigt nichts." % erg["grund"])
    namen = set(ALTLAST_UDP_GLOBAL)
    for s in zonen_schluessel or ():
        for f in ALTLAST_UDP_ZONE:
            namen.add("%s/%s" % (s, f))
    return namen


_NEBENWEG_GEMELDET = {"zeit": 0.0}


def _nebenweg_melden(text: str) -> None:
    """Hoechstens eine Zeile je Stunde fuer das Abraeumen neben dem Versand."""
    if time.time() - _NEBENWEG_GEMELDET["zeit"] >= 3600:
        _NEBENWEG_GEMELDET["zeit"] = time.time()
        _LOG.warning(text)


def _datei_text(p: str) -> str:
    try:
        with open(p, "r", encoding="utf-8") as fh:
            return fh.read().strip()
    except OSError:
        return ""


def mqtt_nebenwege_abraeumen(cfg: dict) -> None:
    """M6/M7 (Durchgang 30.09.2026): Altwerte neben dem eigenen Versand.

    M6, Praefixwechsel: die Oberflaeche merkt sich beim Speichern das
    bisherige Praefix in data/plugins/<x>/mqtt_praefix_alt (bw_config_speichern).
    Behaltene EIGENE Themen darunter werden am Broker geloescht und
    nachgelesen; erst dann steht "geleert" in der Datei. Bis 0.9.34 blieben
    sie fuer immer stehen - der Merker retain_altlast kennt nur das
    aktuelle Praefix (Pruefbericht MQTT, M6).

    M7, MQTT aus: veroeffentlichen() kehrte bis 0.9.34 sofort zurueck, und
    ein behaltener Altwert frueherer Fassungen blieb im Broker, obwohl das
    Plugin gar nicht mehr sendet (Pruefbericht MQTT, M7). Jetzt wird unter
    dem eigenen Praefix jedes eigene, behaltene Thema am Broker geloescht
    und nachgelesen; der Merker mqtt_aus_geleert haengt am Erfolg.

    Beides nur am Broker: der UDP-Eingang bestaetigt nichts, und eine leere
    retain-Nutzlast ohne nachfolgenden Wert kaeme beim Miniserver als leerer
    Wert an (Regeln/07). Geht es nicht, eine Zeile je Stunde, und der
    naechste Rechengang versucht es erneut.
    """
    praefix = _mqtt_thema(str(cfg.get("mqtt_topic") or "bewaesserung").strip("/"))
    lage, alt = _json_lage(DATEI_PRAEFIX_ALT)
    ap = _mqtt_thema(str(alt.get("praefix") or "").strip("/")) if lage == "ok" else ""
    if ap and ap != praefix and not int(alt.get("geleert") or 0):
        erg = _broker_leeren(ap, lambda t: bool(mqtt_eigenes_thema(ap, t)[0]))
        if erg["rc"] == 0:
            alt["geleert"] = 1
            alt["geleert_ts"] = int(time.time())
            json_schreiben(DATEI_PRAEFIX_ALT, alt)
            _LOG.info("MQTT: altes Praefix '%s/' - %d behaltene Themen am Broker geloescht "
                      "und nachgelesen.", ap, len(erg["geleert"]))
        elif erg["rc"] == 1:
            _nebenweg_melden("MQTT: unter dem alten Praefix '%s/' stehen nach dem Loeschen "
                             "noch %d Themen im Broker (zum Beispiel %s) - neuer Versuch im "
                             "naechsten Rechengang." % (ap, len(erg["rest"]), erg["rest"][0]))
        else:
            _nebenweg_melden("MQTT: Altwerte unter dem alten Praefix '%s/' am Broker nicht "
                             "abraeumbar - %s. Neuer Versuch im naechsten Rechengang."
                             % (ap, erg["grund"]))
    if not int(cfg.get("mqtt_ein") or 0):
        kennung = "aus|" + praefix
        if _datei_text(DATEI_MQTT_AUS) != kennung:
            erg = _broker_leeren(praefix, lambda t: bool(mqtt_eigenes_thema(praefix, t)[0]))
            if erg["rc"] == 0:
                try:
                    os.makedirs(DATADIR, exist_ok=True)
                    with open(DATEI_MQTT_AUS, "w", encoding="utf-8") as fh:
                        fh.write(kennung + "\n")
                except OSError as f:
                    _LOG.warning("MQTT: Merker %s nicht geschrieben: %s",
                                 os.path.basename(DATEI_MQTT_AUS), f)
                if erg["geleert"]:
                    _LOG.info("MQTT ist ausgeschaltet: %d behaltene Themen unter '%s/' am "
                              "Broker geloescht und nachgelesen.", len(erg["geleert"]), praefix)
            elif erg["rc"] == 1:
                _nebenweg_melden("MQTT ist ausgeschaltet, unter '%s/' stehen nach dem Loeschen "
                                 "noch %d Themen im Broker (zum Beispiel %s) - neuer Versuch im "
                                 "naechsten Rechengang." % (praefix, len(erg["rest"]), erg["rest"][0]))
            else:
                _nebenweg_melden("MQTT ist ausgeschaltet, behaltene Altwerte unter '%s/' sind am "
                                 "Broker nicht abraeumbar - %s. Neuer Versuch im naechsten "
                                 "Rechengang." % (praefix, erg["grund"]))


def mqtt_leeren(warten: float = 3.0) -> int:
    """Fuer die Deinstallation (uninstall/uninstall): das eigene Praefix
    leeren und - M6/M7 (Durchgang 30.09.2026) - auch das zuletzt benutzte
    alte Praefix aus mqtt_praefix_alt. Bis 0.9.34 blieb es unberuehrt.
    Rueckgabe: der schlechtere der beiden Rueckgabewerte (0, 1, 2)."""
    cfg = config()
    praefix = _mqtt_thema(str(cfg.get("mqtt_topic") or "bewaesserung").strip("/"))
    rc = _mqtt_leeren_praefix(praefix, warten)
    lage, alt = _json_lage(DATEI_PRAEFIX_ALT)
    ap = _mqtt_thema(str(alt.get("praefix") or "").strip("/")) if lage == "ok" else ""
    if ap and ap != praefix:
        print("<INFO> MQTT: das zuletzt benutzte alte Praefix '%s/' wird ebenfalls geleert." % ap)
        rc = max(rc, _mqtt_leeren_praefix(ap, warten))
    return rc


def _mqtt_leeren_praefix(praefix: str, warten: float = 3.0) -> int:
    """Fuer die Deinstallation (uninstall/uninstall): alle behaltenen EIGENEN
    Themen am Broker loeschen und nachmessen; ohne Broker ueber UDP.

    Unabhaengig vom Schalter "MQTT ein": die Werte koennen aus der Zeit
    stammen, als er an war, und am Broker geloescht wird ohnehin nur, was
    wirklich behalten liegt. Ausgabe im Format des Installers. Rueckgabe 0
    geleert/nichts zu leeren, 1 es blieb etwas stehen, 2 nicht am Broker
    moeglich (dann der UDP-Rueckfall).
    Bauart: LoxBerry-Plugin-BYD-Autos-0.9.17 (mqtt_leeren()).
    """
    erg = _broker_leeren(praefix, lambda t: bool(mqtt_eigenes_thema(praefix, t)[0]), warten)
    if erg["rc"] == 0:
        if erg["geleert"]:
            print("<OK> MQTT: %d behaltene Themen unter '%s/' am Broker geloescht und "
                  "nachgemessen." % (len(erg["geleert"]), praefix))
        else:
            print("<INFO> MQTT: unter '%s/' war am Broker nichts von diesem Plugin behalten "
                  "- nachgemessen, nichts zu loeschen." % praefix)
        return 0
    if erg["rc"] == 1:
        print("<WARNING> MQTT: %d von %d behaltenen Themen unter '%s/' stehen nach dem "
              "Loeschen noch im Broker, zum Beispiel %s - bitte von Hand loeschen."
              % (len(erg["rest"]), len(erg["geleert"]), praefix, erg["rest"][0]))
        return 1
    print("<INFO> MQTT: am Broker nicht moeglich - %s." % erg["grund"])
    g = mqtt_gateway()
    if not g.get("gefunden") or not g.get("udpport"):
        print("<INFO> MQTT: auch kein UDP-Eingang des Gateways in general.json - die "
              "behaltenen Themen bleiben stehen und sind im Broker von Hand zu loeschen.")
        return 2
    themen = list(MQTT_GLOBAL)
    for z in zonen():
        s = str(z.get("schluessel") or "").strip()
        if s:
            themen += ["%s/%s" % (_mqtt_thema(s), f) for f in MQTT_ZONE]
    geschickt = 0
    s = None
    try:
        s = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
        for th in themen:
            try:
                s.sendto(("retain %s/%s " % (praefix, th)).encode("utf-8"),
                         ("127.0.0.1", int(g["udpport"])))
                geschickt += 1
                # M2: 5 ms je Datagramm (Regeln/07, UDP-Verluste).
                time.sleep(0.005)
            except OSError:
                pass
    except OSError as f:
        print("<INFO> MQTT: kein Socket (%s) - die behaltenen Themen bleiben stehen." % f)
        return 2
    finally:
        if s is not None:
            s.close()
    print("<INFO> MQTT: Rueckfall ueber den UDP-Eingang %d des Gateways: %d Loeschbefehle "
          "unter '%s/' fuer die eingerichteten Zonen geschickt (leere Nutzlast, 'retain')."
          % (int(g["udpport"]), geschickt, praefix))
    print("<INFO> MQTT: UDP bestaetigt nichts, und Themen geloeschter Zonen kennt dieser Weg "
          "nicht. Stehen danach noch Themen, sind sie im Broker von Hand zu loeschen.")
    return 2


def mqtt_senden(paare: dict, praefix: str, retained: set | None = None,
                abraeumen: set | None = None, bericht: dict | None = None) -> int:
    """Ueber den UDP-Eingang des Gateways veroeffentlichen.

    Der Weg ueber UDP braucht keine Zugangsdaten - das Gateway setzt sie
    selbst. Ein eigener Broker-Anmeldeversuch waere ein zweiter Ort, an dem
    ein Kennwort liegt.

    'retained' nennt die Themen (ohne Praefix), die mit dem Verb 'retain'
    statt 'publish' hinausgehen sollen. 'abraeumen' nennt die Themen, deren
    zurueckbehaltener Altwert UNMITTELBAR vor dem gueltigen Wert mit einer
    leeren retain-Nutzlast geloescht wird (UDP-Rueckfall von
    mqtt_altlast_abraeumen()); was davon gesendet wurde, steht danach in
    bericht["geraeumt"].
    """
    g = mqtt_gateway()
    if not g.get("gefunden") or not g.get("udpport"):
        return 0
    gesendet = 0
    geraeumt = set()
    s = None
    try:
        s = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
        for name, wert in paare.items():
            # 'publish ' bzw. 'retain ' davor - das ist die Form, die der
            # UDP-Eingang des LoxBerry-Gateways erwartet und die auch die
            # uebrigen Plugins dieser Reihe benutzen. Bis 0.9.0 fehlte das
            # Verb hier als einzigem Plugin.
            # M5 (Durchgang 30.09.2026): nie ein leerer Wert. Ein leerer
            # Wert kommt beim Miniserver als leerer Eingang an; betroffen
            # war 'sperrgrund' ohne Sperre. Jetzt steht dort "-".
            wert_text = mqtt_wert_saeubern(_mqtt_sauber(wert)) or "-"
            thema = "%s/%s" % (_mqtt_thema(praefix.strip("/")), _mqtt_thema(name))
            if abraeumen and name in abraeumen:
                s.sendto(("retain %s " % thema).encode("utf-8"),
                         ("127.0.0.1", int(g["udpport"])))
                geraeumt.add(name)
                time.sleep(0.005)
            # Ein leerer Wert geht nie retained hinaus: er wuerde das
            # zurueckbehaltene Thema im Broker loeschen (Hausstandard).
            verb = ("retain" if (retained and name in retained and wert_text)
                    else "publish")
            zeile = "%s %s %s" % (verb, thema, wert_text)
            s.sendto(zeile.encode("utf-8"), ("127.0.0.1", int(g["udpport"])))
            gesendet += 1
            # M2 (Durchgang 30.09.2026): 5 ms Pause je Datagramm. Der
            # UDP-Eingang des Gateways verwirft unter Last Pakete
            # (Regeln/07, am Geraet 17 bis 70 %); bis 0.9.34 gingen 13 + 10
            # je Zone Datagramme ohne Pause hinaus.
            time.sleep(0.005)
    except OSError as f:
        # Die schon gesendeten Themen werden GENANNT. Bis 0.9.21 gab die
        # Funktion hier 0 zurueck, und das Protokoll meldete "0 Themen
        # gesendet", obwohl die Haelfte draussen war.
        _LOG.warning("MQTT-Gateway nicht erreichbar nach %d Thema/Themen: %s",
                     gesendet, f)
        return gesendet
    finally:
        # In einem finally, nicht hinter der Schleife: brach sendto ab,
        # blieb der Dateizeiger bis zum Verlassen der Funktion offen.
        if s is not None:
            try:
                s.close()
            except OSError:
                pass
        if bericht is not None:
            bericht["geraeumt"] = geraeumt
    return gesendet


_ZAEHLER = -1


def _lauf_zaehler() -> int:
    """Das Lebenszeichen: 0...999, umlaufend, eins weiter je Vollversand.

    Nie retained (Hausstandard): ein zurueckbehaltenes Lebenszeichen zeigt
    nach einem Ausfall fuer immer "lebt". Wer in Loxone eine Ausfallerkennung
    baut, sieht an einer stehenden Zahl, dass nichts mehr kommt.
    """
    global _ZAEHLER
    _ZAEHLER = 0 if _ZAEHLER >= 999 else _ZAEHLER + 1
    return _ZAEHLER


# Gruppe 2 / MQTT (0.9.44, Entwurf bw 2.2 a, E1/E2): das Lebenszeichen nach Hausform - <praefix>/status/ok,
# status/ts und status/zaehler in JEDEM Takt des Dienstes (ab Werk 300 s), nie retained. 'zaehler' (je
# Vollversand, _lauf_zaehler()) bleibt fuer bestehende Anlagen daneben stehen. Die Ausfallerkennung des
# Musterprojekts haengt am Zaehler (Analogwertvalidierung, Tmc 5 x Takt); status/ok sagt, ob der Plan gilt.
_STATUS_ZAEHLER = -1


def _status_zaehler() -> int:
    """Lebenszeichen 0...999, umlaufend, eins weiter je Takt (nie retained)."""
    global _STATUS_ZAEHLER
    _STATUS_ZAEHLER = 0 if _STATUS_ZAEHLER >= 999 else _STATUS_ZAEHLER + 1
    return _STATUS_ZAEHLER


def plan_gilt(abbild: dict, cfg: dict, jetzt: float | None = None) -> bool:
    """Gilt der Plan im Abbild? Dieselbe Frage wie OK am HTTP-Endpunkt (bw_ok_gilt() in
    webfrontend/html/bw_lib.php): ok = 1 UND ein Zeitstempel, nicht aelter als
    3 x max(600, takt) Sekunden (Takt auf 60...3600 begrenzt) und hoechstens 300 s in der Zukunft
    (Uhrsprung). Wer eine der beiden Stellen aendert, aendert beide; der Selbsttest haelt die Faelle
    fest."""
    if not isinstance(abbild, dict) or not abbild.get("ok") or not abbild.get("ts"):
        return False
    try:
        takt = int(float(cfg.get("takt") or 300))
    except (TypeError, ValueError):
        takt = 300
    takt = max(60, min(3600, takt))
    try:
        alter = (time.time() if jetzt is None else jetzt) - int(abbild.get("ts") or 0)
    except (TypeError, ValueError):
        return False
    return -300 <= alter <= 3 * max(600, takt)


def lebenszeichen_senden(cfg: dict | None) -> int:
    """status/ok, status/ts, status/zaehler hinausgeben - am Ende JEDES Takts, auch nach einem
    ausgelassenen oder gescheiterten Rechengang. Ohne brauchbare Konfiguration oder bei MQTT aus
    nichts. Ein Fehler hier haelt die Schleife nie an."""
    if not cfg or not int(cfg.get("mqtt_ein") or 0):
        return 0
    try:
        a = json_lesen(DATEI_ABBILD)
        praefix = str(cfg.get("mqtt_topic") or "bewaesserung")
        return mqtt_senden({"status/ok": 1 if plan_gilt(a, cfg) else 0,
                            "status/ts": int(time.time()),
                            "status/zaehler": _status_zaehler()}, praefix)
    except Exception as f:  # noqa: BLE001
        _LOG.warning("Lebenszeichen nicht gesendet: %s", f)
        return 0


def lebenszeichen_selbstpruefung() -> list:
    """Gruppe 2 (0.9.44): Rechenkern von Lebenszeichen und Rueckmeldung - ohne Broker, ohne Dateien.
    plan_gilt() mit den Grenzfaellen von bw_ok_gilt() (PHP), die Umrechnung der Rueckmeldung (_giess_mm())
    und der Umlauf des Zaehlers. Rueckgabe [(ok, Text)]."""
    z: list = []
    t0 = 1_800_000_000.0
    for ok_soll, abbild, takt, text in (
            (True, {"ok": 1, "ts": t0}, 300, "frisch"),
            (True, {"ok": 1, "ts": t0 - 1790}, 300, "1790 s alt, Grenze 1800 s"),
            (False, {"ok": 1, "ts": t0 - 1810}, 300, "1810 s alt, Grenze 1800 s"),
            (False, {"ok": 0, "ts": t0}, 300, "ok = 0"),
            (False, {"ok": 1}, 300, "ohne Zeitstempel"),
            (True, {"ok": 1, "ts": t0 + 290}, 300, "290 s in der Zukunft"),
            (False, {"ok": 1, "ts": t0 + 310}, 300, "310 s in der Zukunft"),
            (True, {"ok": 1, "ts": t0 - 3590}, 1200, "Takt 1200: 3590 s alt, Grenze 3600 s"),
            (False, {"ok": 1, "ts": t0 - 3610}, 1200, "Takt 1200: 3610 s alt"),
            (True, {"ok": 1, "ts": t0 - 10790}, 9999, "Takt 9999 begrenzt auf 3600: Grenze 10800 s"),
            (True, {"ok": 1, "ts": t0 - 1790}, 10, "Takt 10 begrenzt auf 60: Grenze 1800 s")):
        ist = plan_gilt(abbild, {"takt": takt}, jetzt=t0)
        z.append((ist == ok_soll, "plan_gilt %s: %s" % (text, "gilt" if ist else "gilt nicht")))
    zone = {"giess_art": "durchlaeufe", "rate_mmh": 10.0, "rate_gemessen": 1, "dauer_s": 240}
    for soll, roh, zz, text in (
            (1.5, 3.0, zone, "3 Durchlaeufe x 240 s, 10 mm/h, Wirkungsgrad 0,75"),
            (7.5, 60.0, dict(zone, giess_art="minuten"), "60 Laufminuten, 10 mm/h, Wirkungsgrad 0,75"),
            (4.2, 4.2, dict(zone, giess_art="mm", rate_gemessen=0), "mm ohne Becherprobe"),
            (None, 3.0, dict(zone, rate_gemessen=0), "Durchlaeufe ohne Becherprobe: keine Rueckmeldung"),
            (None, 3.0, dict(zone, rate_mmh=0), "Rate 0: keine Rueckmeldung")):
        ist = _giess_mm(roh, zz, {"zonendauer_s": 240}, 0.75)
        z.append((ist == soll, "Rueckmeldung %s: %s mm" % (text, "-" if ist is None else ist)))
    ist = _giess_mm(1.0, dict(zone, rate_mmh=12.0, dauer_s=600), {}, 0.75, 300)
    z.append((ist == 0.75, "Rueckmeldung 1 Durchlauf mit gesendeter Ventilzeit 300 s (Zonendauer 600 s): %s mm"
              % ist))
    global _STATUS_ZAEHLER
    alt = _STATUS_ZAEHLER
    _STATUS_ZAEHLER = 998
    folge = [_status_zaehler(), _status_zaehler(), _status_zaehler()]
    _STATUS_ZAEHLER = alt
    z.append((folge == [999, 0, 1], "status/zaehler laeuft um: %s" % folge))
    return z


def stoerung_veroeffentlichen(cfg: dict) -> int:
    """Nach einem gescheiterten Rechengang wenigstens 'ok=0' hinausgeben.

    Bis 0.9.21 stand veroeffentlichen() im selben try wie rechnen(): warf
    der Rechengang, wurde gar nichts gesendet, und der Broker behielt das
    letzte 'ok=1'. Die eine Zahl, an der Loxone eine Stoerung erkennen soll,
    fehlte ausgerechnet im Stoerungsfall.

    Bis 0.9.32 ging 'ok=0' hier AUSDRUECKLICH retained hinaus (drittes
    Argument {"ok"}); seit 0.9.33 fluechtig wie im Normalweg - eine Aussage
    des Dienstes ueber sich selbst ist nie retained (Regeln/07, 19.09.2026).
    Die Altlast wird auch in diesem Weg abgeraeumt: scheitert jeder
    Rechengang, gaebe es sonst keinen anderen.
    """
    # M6/M7: auch bei ausgeschaltetem MQTT (dann nur am Broker).
    mqtt_nebenwege_abraeumen(cfg)
    if not int(cfg.get("mqtt_ein") or 0):
        return 0
    praefix = str(cfg.get("mqtt_topic") or "bewaesserung")
    abr = mqtt_altlast_abraeumen(praefix, [z.get("schluessel") for z in zonen()
                                           if z.get("schluessel")])
    bericht: dict = {}
    n = mqtt_senden({"ok": 0, "ts": int(time.time()),
                     "zaehler": _lauf_zaehler()},
                    praefix, None, abr, bericht)
    return n


def _mqtt_sauber(wert: Any) -> str:
    """Zeilenumbrueche und Steuerzeichen entfernen.

    Der UDP-Eingang des Gateways wertet einen Zeilenumbruch als Ende des
    Befehls: ein mehrzeiliger Wert zerfaellt dort in Bruchstuecke, aus denen
    das Gateway erfundene Themen bildet.

    Hier sind die Werte zwar durchweg Zahlen - aber die Themennamen kommen
    aus dem Zonenschluessel, und der stammt aus der Konfiguration. Ein
    Leerzeichen darin wuerde die Trennung zwischen Thema und Wert verschieben.
    """
    t = str(wert)
    for z in ("\r\n", "\r", "\n", "\t"):
        t = t.replace(z, " ")
    t = "".join(c for c in t if c >= " ")
    while "  " in t:
        t = t.replace("  ", " ")
    return t.strip()


def _mqtt_thema(teil: Any) -> str:
    """Einen Themenbestandteil bereinigen.

    Strenger als beim Wert: im Thema darf ueberhaupt kein Leerzeichen stehen,
    denn genau daran trennt das Gateway Thema und Nutzlast. Ein Zonenname wie
    'Rasen hinten' wuerde die Zeile sonst mitten im Thema abschneiden, und
    Loxone bekaeme das Thema 'bewaesserung/Rasen' mit dem Wert 'hinten'.
    """
    t = _mqtt_sauber(teil)
    for z in (" ", "+", "#"):        # + und # sind MQTT-Platzhalter
        t = t.replace(z, "_")
    return t or "unbenannt"


# ------------------------------------------------------------ Der Rechengang

def verlauf_lesen() -> dict:
    d = json_lesen(DATEI_VERLAUF)
    t = d.get("tage")
    return {"tage": t if isinstance(t, dict) else {}}


def verlauf_ergaenzen(datum: str, eintrag: dict) -> None:
    """Einen Tag in den Verlauf schreiben - ohne die Bewaesserung zu verlieren.

    Die ausgebrachte Menge je Zone steht unter 'bewaesserung' im selben
    Tageseintrag. Sie wird beim Fortschreiben UEBERNOMMEN, wenn der neue
    Eintrag keine mitbringt: der Rechengang laeuft mehrmals am Tag, und
    beim zweiten Lauf duerfte die Bewaesserung des ersten nicht verschwinden.
    """
    v = verlauf_lesen()
    alt = v["tage"].get(datum) or {}
    if "bewaesserung" not in eintrag and isinstance(alt.get("bewaesserung"), dict):
        eintrag = dict(eintrag, bewaesserung=alt["bewaesserung"])
    v["tage"][datum] = eintrag
    # Ein Jahr reicht: laenger zurueck rechnet niemand die Bilanz nach.
    schluessel = sorted(v["tage"])
    for alt_tag in schluessel[:-400]:
        v["tage"].pop(alt_tag, None)
    json_schreiben(DATEI_VERLAUF, v)


def verlauf_luecken_fuellen(nach_datum: dict, heute_s: str) -> list:
    """Fehlende Tage aus den Vergangenheitstagen von Open-Meteo nachtragen.

    Nur Tage, die GAR NICHT dastehen, und nur Tage VOR heute. Ein vorhandener
    Eintrag wird nie ueberschrieben - er kann von der eigenen Station stammen,
    und die schlaegt das Modell.

    Rueckgabe: die Liste der nachgetragenen Daten, damit das Protokoll sie
    nennen kann. Eine stille Ergaenzung waere hier falsch: sie aendert das
    Defizit, und wer die Zahl hinterher nicht erklaeren kann, glaubt ihr nicht.
    """
    v = verlauf_lesen()
    neu = []
    for datum in sorted(nach_datum):
        if datum >= heute_s:
            continue
        vorhanden = v["tage"].get(datum)
        # Ein Tag, der DASTEHT, aber kein 'et0' traegt, ist eine Luecke.
        #
        # Bis 0.9.21 stand hier nur "datum in v['tage']". Der Rechengang
        # legt fuer einen Tag ohne ET0 absichtlich einen Eintrag OHNE den
        # Schluessel an (siehe rechnen(), Abschnitt "Verlauf") - eigens
        # damit der Lueckenfueller ihn nachtragen kann. Genau das tat er
        # nicht: der Tag stand da, und giessplan.py las ihn dauerhaft als
        # 0,0 mm Verdunstung. Der Fehler ging in dieselbe Richtung wie die
        # Luecke selbst - zu wenig Wasser.
        if vorhanden is not None and vorhanden.get("et0") is not None:
            continue
        t = nach_datum[datum]
        if t.get("et0") is None:
            continue
        # Der vorhandene Eintrag wird ERGAENZT, nicht ersetzt: die
        # Gieß-Rueckmeldung des Tages ('bewaesserung') steht darin und
        # laesst sich nicht wiederbeschaffen.
        eintrag = dict(vorhanden or {})
        eintrag["et0"] = float(t["et0"])
        eintrag["nachgetragen"] = 1
        # Regen aus dem Modell nur, wenn der Tag keinen gemessenen traegt.
        # Der Eintrag eines Tages ohne ET0 setzt 'regen' auf 0.0, ohne dass
        # das jemand gemessen haette - das ist dieselbe stille Behauptung.
        if vorhanden is None or str(vorhanden.get("quelle") or "") in \
                ("", "keine", "unlesbar"):
            eintrag["regen"] = float(t.get("regen") or 0.0)
            eintrag["quelle"] = "open-meteo"
            eintrag["guete"] = "modell"
        v["tage"][datum] = eintrag
        neu.append(datum)
    if neu:
        schluessel = sorted(v["tage"])
        for alt_tag in schluessel[:-400]:
            v["tage"].pop(alt_tag, None)
        json_schreiben(DATEI_VERLAUF, v)
    return neu


def _giess_mm(roh: float, z: dict, cfg: dict, wirkungsgrad: float,
              ventilzeit_s: float | None = None) -> float | None:
    """Eine Rueckmeldung (Tagesstand seit Mitternacht) in Millimeter - nach "Rueckmeldung als" der Zone.
    None heisst: ohne gemessene Rate nicht umrechenbar (fail closed). Gemeinsam fuer beide Wege.

    0.9.53: 'ventilzeit_s' ist die Ventilzeit je Durchlauf, die zuletzt als <zone>/sekunden hinausging
    (festgehaltener Nachtplan, sonst der Plan - wie veroeffentlichen()). Bis 0.9.52 rechnete ein
    Durchlauf immer mit der Zonendauer; seit 0.9.7 ist die Ventilzeit aber je Zone und Nacht gerechnet
    (und seit 0.9.53 bei knappem Wasservorrat gekuerzt) - gebucht wurde dann mehr oder weniger, als lief.
    Fehlt sie oder ist sie 0 (Zone ausgesetzt, Sperre), gilt wie bisher die Zonendauer."""
    art = str(z.get("giess_art") or "minuten")
    rate = float(z.get("rate_mmh") or 0.0)
    if art == "mm":
        mm = roh
    elif rate <= 0 or not z.get("rate_gemessen"):
        # Fail closed: lieber keine Rueckmeldung als eine geratene.
        return None
    elif art == "durchlaeufe":
        try:
            vz = float(ventilzeit_s or 0.0)
        except (TypeError, ValueError):
            vz = 0.0
        dauer = vz if vz > 0 else float(z.get("dauer_s") or cfg.get("zonendauer_s") or 240)
        mm = roh * rate * wirkungsgrad * (dauer / 3600.0)
    else:
        mm = (roh / 60.0) * rate * wirkungsgrad
    return round(max(0.0, mm), 2)


def gesendete_ventilzeiten(abbild: dict) -> dict:
    """0.9.53: {zone: Sekunden je Durchlauf}, wie sie zuletzt als <zone>/sekunden hinausgingen.

    Dieselbe Reihenfolge wie veroeffentlichen(): erst der festgehaltene Nachtplan, dann der Plan. Nur Werte
    ueber 0 - eine ausgesetzte Zone faellt in _giess_mm() auf die Zonendauer zurueck."""
    aus = {}
    if not isinstance(abbild, dict):
        return aus
    fest = abbild.get("nachtplan") if isinstance(abbild.get("nachtplan"), dict) else {}
    plan = abbild.get("plan") if isinstance(abbild.get("plan"), dict) else {}
    for quelle in (plan.get("je_zone"), fest.get("je_zone")):     # fest zuletzt: gewinnt
        if not isinstance(quelle, dict):
            continue
        for s, jz in quelle.items():
            if not isinstance(jz, dict):
                continue
            try:
                sek = float(jz.get("sekunden_soll") or 0)
            except (TypeError, ValueError):
                continue
            if sek > 0:
                aus[str(s)] = sek
    return aus


def _altweg_merken(schluessel: str, ts: float) -> None:
    """Gruppe 2 (0.9.44): wann kam ueber den ALTEN Weg (giess_thema) zuletzt etwas an? Fuer den Hinweis im Reiter
    Test ("Loxone sendet noch an das alte Thema"). Hoechstens einmal je Stunde und Zone geschrieben."""
    try:
        d = json_lesen(DATEI_RM_ALTWEG)
        if not isinstance(d, dict):
            d = {}
        if ts - float(d.get(schluessel) or 0) < 3600:
            return
        d[schluessel] = int(ts)
        json_schreiben(DATEI_RM_ALTWEG, d)
    except Exception as f:  # noqa: BLE001
        _LOG.warning("Merker des alten Rueckmeldewegs nicht geschrieben: %s", f)


def giesswerte_einsammeln(sammler, zonenliste: list, cfg: dict) -> dict:
    """Was Loxone in dieser Nacht ausgebracht hat - je Zone in Millimetern.

    Zwei Wege, dieselben Pruefungen:

      1. die Befehlsbruecke (Gruppe 2, 0.9.44, Regelweg): Loxone sendet <praefix>/befehl/rueckmeldung/<zone>,
         die Bruecke prueft Zone, Wert und Becherprobe (bw_rueckmeldung_annehmen() in bw_lib.php) und legt den
         Wert mit Zeitstempel in rueckmeldung.json ab;
      2. der alte Weg (bis 0.9.43, weiter angenommen, Entwurf bw E8): ein MQTT-Thema je Zone (giess_thema), das
         dieser Dienst selbst abonniert.

    Ein schreibender HTTP-Endpunkt kaeme nicht in Frage - der unangemeldete Bereich darf nichts schreiben, und ein
    Endpunkt, der die Wasserbilanz verstellen kann, waere eine Angriffsflaeche ohne Gegenwert.

    Drei Lesarten, weil Loxone drei Dinge liefern kann:

      minuten       Laufzeit der Zone seit Mitternacht
      durchlaeufe   Zahl der fertigen Durchlaeufe seit Mitternacht
      mm            die Hoehe unmittelbar, falls jemand sie selbst rechnet

    Aus Minuten und Durchlaeufen wird die Hoehe mit der **gemessenen** Niederschlagsrate gerechnet. Ohne
    Becherprobe gibt es keine Rueckmeldung: eine erfundene Rate waere je nach Regner um den Faktor sechzehn
    falsch, und dieser Fehler ginge unmittelbar in die Bilanz.

    Kommt fuer eine Zone auf beiden Wegen etwas, gilt der groessere Wert - wie rechnen() ohnehin den
    Tageshoechstwert bucht; doppelt gezaehlt wird nichts.

    Rueckgabe: {zonenschluessel: mm}. Zonen ohne Rueckmeldung fehlen darin - das ist der Regelfall und kein
    Mangel.
    """
    aus = {}
    hoechstalter = float(cfg.get("hoechstalter") or 3600)
    wirkungsgrad = max(0.3, min(1.0, float(cfg.get("wirkungsgrad") or 0.75)))
    datei = json_lesen(DATEI_RUECKMELDUNG)
    if not isinstance(datei, dict):
        datei = {}
    jetzt = time.time()
    # 0.9.53: die zuletzt gesendete Ventilzeit je Zone (fuer 'Rueckmeldung als Durchlaeufe').
    ventilzeiten = gesendete_ventilzeiten(_still_lesen(DATEI_ABBILD))
    for z in zonenliste:
        s = str(z.get("schluessel") or "")
        if not s:
            continue
        kandidaten = []
        # 1. Befehlsbruecke
        e = datei.get(s)
        if isinstance(e, dict):
            try:
                roh, ts = float(e.get("wert")), float(e.get("ts"))
            except (TypeError, ValueError):
                roh, ts = None, 0.0
            if roh is not None and roh >= 0 and jetzt - ts <= hoechstalter:
                kandidaten.append(roh)
        # 2. alter Weg
        thema = str(z.get("giess_thema") or "").strip()
        if thema and sammler is not None:
            eintrag = sammler.mqtt.get(thema)
            if eintrag is not None:
                nutzlast, ts = eintrag
                if jetzt - ts <= hoechstalter:
                    roh = quellen.zahl(nutzlast)
                    if roh is not None and roh >= 0:
                        kandidaten.append(roh)
                        _altweg_merken(s, jetzt)
        mm = [m for m in (_giess_mm(r, z, cfg, wirkungsgrad, ventilzeiten.get(s)) for r in kandidaten)
              if m is not None]
        if mm:
            aus[s] = max(mm)
    return aus


def zonenfeuchte(sammler, zone: dict, cfg: dict,
                 allgemein: float | None = None) -> tuple[float | None, str]:
    """Die Bodenfeuchte einer Zone - mit Altersgrenze.

    Bis 0.9.6 wurde sie unmittelbar aus 'sammler.mqtt' gelesen und damit an
    der Verfallspruefung vorbei, die fuer jede andere Messgroesse gilt. Ein
    ausgefallener Fuehler lieferte seinen letzten Wert dadurch unbegrenzt
    lange weiter - und weil der Wert das gerechnete Defizit mit dem Gewicht
    0,5 zu sich zieht, haette ein bei 'nass' stehengebliebener Fuehler die
    Bewaesserung auf Dauer abgeschaltet.

    Rueckfall auf die allgemeine Groesse 'bodenfeuchte' aus dem Reiter
    Quellen, falls die Zone kein eigenes Thema hat. Bis 0.9.6 war diese
    Groesse zuordenbar und wurde von keiner Zeile Code gelesen.
    """
    hoechstalter = float(cfg.get("hoechstalter") or 3600)
    thema = str(zone.get("feuchte_thema") or "").strip()
    if sammler is not None and thema:
        eintrag = sammler.mqtt.get(thema)
        if eintrag is None:
            return None, "kein_empfang"
        nutzlast, ts = eintrag
        if time.time() - ts > hoechstalter:
            return None, "veraltet"
        bf = quellen.zahl(nutzlast)
        if bf is None:
            return None, "unlesbar"
        return bf, "thema"
    if allgemein is not None:
        return allgemein, "allgemein"
    return None, ""


_FENSTER_GEMELDET = {"zeit": 0.0}

# ------------------------------------------------ Wetter-1: Ecowitt-Weiche
# Belegt in templates/quellen.json ("kennungen"): 0x10 = Regen des Tages,
# gemessen an einem GW3000A gegen die Hersteller-App. Gesucht wird in dieser
# Reihenfolge; die Projektdatei des Hauses fuehrt beide Listen (WH40, WS90).
ECOWITT_TAG_KENNUNG = "0x10"
ECOWITT_LISTEN = ("rain", "piezoRain")
_ECOWITT_GEMELDET = {"zeit": 0.0, "grund": ""}


def lb_webport() -> int:
    """Port des LoxBerry-Webservers (general.json Webserver.Port), sonst 80 -
    dieselbe Regel wie ew_webport() in der Ecowitt-Weiche."""
    if not ANLAGE:
        return 80
    d = json_lesen(os.path.join(HOME, "config", "system", "general.json"))
    w = d.get("Webserver") if isinstance(d.get("Webserver"), dict) else {}
    try:
        port = int(str(w.get("Port") or "0").strip())
    except ValueError:
        port = 0
    return port if 0 < port <= 65535 else 80


def ecowitt_regen_holen(cfg: dict) -> dict:
    """Den Regen des Tages ueber den Endpunkt der Ecowitt-Weiche holen.

    Rueckgabe {"ein": 1, "ok": 0|1, "ts", "grund", "tag_mm", "liste"}.
    'grund' ist leer, wenn ok; sonst ein kurzer Satz ohne Adresse und ohne
    Token. Nie wird ein alter Wert weitergereicht: scheitert der Abruf,
    gilt in diesem Rechengang die bisherige Quelle.
    """
    aus = {"ein": 1, "ok": 0, "ts": int(time.time()), "grund": "",
           "tag_mm": None, "liste": ""}
    ordner = str(cfg.get("ecowitt_ordner") or "").strip()
    token = str(cfg.get("ecowitt_token") or "").strip()
    if not re.match(r"^[A-Za-z0-9_-]{1,64}$", ordner):
        aus["grund"] = "Ordner der Ecowitt-Weiche ungueltig"
        return aus
    if token and not re.match(r"^[A-Za-z0-9_.\-]{1,64}$", token):
        aus["grund"] = "Token der Ecowitt-Weiche ungueltig"
        return aus
    url = "http://127.0.0.1:%d/plugins/%s/live.php" % (lb_webport(), ordner)
    if token:
        url += "?token=" + urllib.parse.quote(token, safe="")
    try:
        d = quellen.http_holen(url, 12)
    except urllib.error.HTTPError as f:
        aus["grund"] = {403: "HTTP 403 (Token passt nicht)",
                        404: "HTTP 404 (Plugin nicht installiert?)",
                        503: "HTTP 503 (Station nicht erreichbar)"}.get(
                            f.code, "HTTP %d" % f.code)
        return aus
    except Exception as f:          # noqa: BLE001 - Netz kann alles werfen
        t = "%s: %s" % (type(f).__name__, f)
        if token:
            t = t.replace(token, "***")
        aus["grund"] = "keine Antwort (%s)" % t[:120]
        return aus
    if not isinstance(d, dict):
        aus["grund"] = "Antwort ist kein JSON-Objekt"
        return aus
    roh = None
    for liste in ECOWITT_LISTEN:
        roh = quellen.json_pfad(d, "%s[id=%s].val" % (liste, ECOWITT_TAG_KENNUNG))
        if roh is not None:
            aus["liste"] = liste
            break
    if roh is None:
        aus["grund"] = "kein Regen des Tages (%s) in der Antwort" % ECOWITT_TAG_KENNUNG
        return aus
    m = re.match(r"^\s*(\d+(?:[.,]\d+)?)\s*(mm|in)\s*$", str(roh), re.IGNORECASE)
    if not m:
        # Platzhalter ("--", "---.-") oder ein Wert ohne Einheit: nicht raten.
        aus["grund"] = "Regen des Tages unlesbar (%s)" % str(roh)[:20]
        return aus
    mm = float(m.group(1).replace(",", "."))
    if m.group(2).lower() == "in":
        mm *= 25.4
    if not quellen.plausibel("regen_tag", mm):
        aus["grund"] = "Regen des Tages unplausibel (%.1f mm)" % mm
        return aus
    aus["ok"] = 1
    aus["tag_mm"] = round(mm, 2)
    return aus


def _ecowitt_melden(e: dict) -> None:
    """Ausfall hoechstens einmal je Stunde (sofort bei neuem Grund), die
    Rueckkehr einmal."""
    grund = "" if e.get("ok") else str(e.get("grund") or "")
    jetzt = time.time()
    if grund:
        if grund != _ECOWITT_GEMELDET["grund"] or jetzt - _ECOWITT_GEMELDET["zeit"] >= 3600:
            _ECOWITT_GEMELDET["zeit"] = jetzt
            _LOG.warning("Ecowitt-Weiche: %s - es gilt die bisherige Regenquelle.", grund)
    elif _ECOWITT_GEMELDET["grund"]:
        _LOG.info("Ecowitt-Weiche liefert wieder: Regen des Tages %.1f mm.",
                  float(e.get("tag_mm") or 0.0))
    _ECOWITT_GEMELDET["grund"] = grund


# ------------------------------------------ Gardena-1: GARDENA-Ventile direkt
def ventil_buchen(datum: str, schluessel: str, mm: float) -> bool:
    """Das Wasser eines GARDENA-Schritts in den Verlauf schreiben.

    Dieselbe Stelle wie die Giess-Rueckmeldung aus Loxone: 'bewaesserung'
    je Zone im Tageseintrag. Addiert wird nur hier, einmal je Schritt (der
    Laufstand merkt 'gebucht'). rechnen() uebernimmt den Wert (Maximum mit
    einer Rueckmeldung, sonst unveraendert). Unter der Rechensperre - sonst
    ginge ein Schreiben verloren (siehe Rechensperre). Bekommt der Faden die
    Sperre nicht binnen 2 s, versucht er es im naechsten Takt wieder.
    """
    if not mm or float(mm) <= 0:
        return True
    with Rechensperre(2.0) as frei:
        if not frei:
            return False
        v = verlauf_lesen()
        e = dict(v["tage"].get(datum) or {})
        b = dict(e["bewaesserung"]) if isinstance(e.get("bewaesserung"), dict) else {}
        try:
            alt = float(b.get(schluessel) or 0.0)
        except (TypeError, ValueError):
            alt = 0.0
        b[schluessel] = round(alt + float(mm), 2)
        e["bewaesserung"] = b
        v["tage"][datum] = e
        return json_schreiben(DATEI_VERLAUF, v)


def _still_lesen(p: str) -> dict:
    """Lesen ohne Nebenwirkung: der Faden legt nichts beiseite und heilt
    nichts - das bleibt der Rechenschleife und der Oberflaeche."""
    lage, d = _json_lage(p)
    return d if lage in ("ok", "neu") and isinstance(d, dict) else {}


def ventil_lesen() -> tuple:
    """(Konfiguration oder None, Zonen, Abbild) fuer den GARDENA-Lauf.
    None, wenn die Konfiguration nicht zum Rechnen taugt (wie
    config_streng(), aber ohne Heilen): dann oeffnet der Lauf nichts und
    schliesst ein offenes Ventil."""
    lage, d = _json_lage(DATEI_CONFIG)
    cfg = None
    if lage == "ok" and _hat_token(d):
        try:
            c = dict(VORGABEN)
            c.update(d)
            cfg = _pflichtzahlen(c)
        except KonfigKaputt:
            cfg = None
    z = _still_lesen(DATEI_ZONEN).get("zonen")
    return cfg, (z if isinstance(z, list) else []), _still_lesen(DATEI_ABBILD)


# ------------------------------------------ Nr. 36 b: Sprachausgabe (Stufe 2)
#
# Der Dienst spricht nur ueber die Bruecke bin/bw_ansage.php (gemeinsame
# Sprachausgabe sprachausgabe.php, ansage_cli()). Der Auftrag geht als JSON ueber
# die STANDARDEINGABE - nie ueber die Kommandozeile, dort saehe ihn jeder in der
# Prozessliste; er traegt Anlass und Namen, nie ein Token. Den Satz baut die
# Bruecke aus der Sprachdatei (deutsch/englisch wie die Oberflaeche). Ins
# Protokoll kommt nur die Kurzzeile der Bruecke
# (ANSAGE;STAND=..;ART=..;KENNUNG=..;HTTP=..;ZEICHEN=..), nie der Satz.
#
# Anlaesse, erkannt in bin/ventil.py (Lauf), je ein Haken (ab Werk an; die
# Ausgabe selbst ist ab Werk aus):
#   ende    der GARDENA-Lauf einer Nacht ist zu Ende - einmal je Nacht.
#   ventil  ein GARDENA-Ventil oeffnet oder schliesst nicht - Flanke je Ventil
#           und Befehl: eine anhaltende Stoerung spricht einmal; erst wenn
#           dasselbe Ventil denselben Befehl wieder angenommen hat (Ende der
#           Stoerung), spricht die naechste wieder.
#   sperre  0.9.49: die Frost- oder Sturmsperre gilt fuer die kommende Nacht -
#           einmal je Nacht und Grund, siehe ansage_sperre().
# Die Bruecke laeuft in einem eigenen Faden mit Zeitgrenze, damit ein haengendes
# Alexa-NG den GARDENA-Lauf nicht aufhaelt; es laeuft hoechstens eine zugleich.
ANSAGE_ZEITGRENZE_S = 20.0      # die Bruecke kappt jede Ansage auf 15 s ('frist', bin/bw_ansage.php; B2)
ANSAGE_HOECHSTENS_WARTEND = 4
ANSAGE_HAKEN = {"ende": "ansage_ende", "ventil": "ansage_ventil", "sperre": "ansage_sperre"}


def meldung_will(cfg, art):
    """0.9.63: Meldungen an SignalBot (Block 'meldung' des gemeinsamen Moduls): eingeschaltet und der Haken des Anlasses
    gesetzt. Ein fehlender oder ungueltiger Block heisst aus. Geht ein Anlass so an die Bruecke, entscheidet sie und der
    Sender ueber die Wege (Ansage nur mit Ausgabeart und Ansage-Haken)."""
    b = (cfg or {}).get("meldung")
    if not isinstance(b, dict) or not isinstance(b.get("haken"), dict):
        return False
    try:
        return int(b.get("ein") or 0) == 1 and int(b["haken"].get(art) or 0) == 1
    except (TypeError, ValueError):
        return False
_ANSAGE_SCHLOSS = threading.Lock()
_ANSAGE_REIHE = threading.Lock()
_ANSAGE_STAND: dict = {}
_ANSAGE_FAEDEN: list = []
_ANSAGE_SPERRE_LAEUFT: list = []        # 0.9.49: hoechstens ein Auftrag 'sperre' zugleich


def _ansage_stand() -> dict:
    """Die Wiederholsperre: einmal aus der Datei gelesen, danach im Speicher
    gefuehrt und nach jeder Aenderung geschrieben (unter _ANSAGE_SCHLOSS)."""
    if not _ANSAGE_STAND:
        d = _merker(DATEI_ANSAGE_SPERRE)
        _ANSAGE_STAND["ende"] = d.get("ende") if isinstance(d.get("ende"), dict) else {}
        _ANSAGE_STAND["ventil"] = d.get("ventil") if isinstance(d.get("ventil"), dict) else {}
        _ANSAGE_STAND["sperre"] = d.get("sperre") if isinstance(d.get("sperre"), dict) else {}
        _ANSAGE_STAND["noch"] = d.get("noch") if isinstance(d.get("noch"), dict) else {}
    return _ANSAGE_STAND


def _ansage_stand_sichern() -> None:
    _merker_sichern(DATEI_ANSAGE_SPERRE, {k: _ANSAGE_STAND.get(k) or {} for k in ("ende", "ventil", "sperre", "noch")})


def _ansage_ventil_frei(name: str, befehl: str) -> bool:
    """Die Stoerung gilt nicht mehr als gemeldet. False: sie galt es nicht."""
    with _ANSAGE_SCHLOSS:
        st = _ansage_stand()
        je = st["ventil"].get(name)
        if not isinstance(je, dict) or befehl not in je:
            return False
        del je[befehl]
        if not je:
            del st["ventil"][name]
        st["noch"].pop("ventil|%s|%s" % (name, befehl), None)
        _ansage_stand_sichern()
    return True


def _ansage_schluessel(auftrag: dict) -> str:
    return "|".join([auftrag["anlass"]] + [auftrag[k] for k in ("ventil", "befehl") if k in auftrag])


def _ansage_quittiert(art: str, auftrag: dict) -> int:
    """Die Bruecke rufen; bis sie antwortet, bleibt der Auftrag fuer ansage_nachholen() stehen."""
    rc = ansage_rufen(art, auftrag)
    with _ANSAGE_SCHLOSS:
        noch = _ansage_stand()["noch"]
        s = _ansage_schluessel(auftrag)
        if s in noch and not auftrag.get("nur_fragen"):
            if rc in (0, 2, 3):
                del noch[s]
            else:
                noch[s]["zuletzt"] = int(time.time())
            _ansage_stand_sichern()
    return rc


def _ansage_ventil_rufen(art: str, auftrag: dict) -> int:
    """Die Bruecke rufen; war kein Weg an (Rueckgabe 3), gilt die Stoerung nicht als gemeldet."""
    rc = _ansage_quittiert(art, auftrag)
    if rc == 3:
        _ansage_ventil_frei(auftrag["ventil"], auftrag["befehl"])
    return rc


def ansage_nachholen() -> None:
    """Ein gestoertes Ventil, dessen Meldung in die Sperre fiel oder keinen Broker fand: noch einmal
    fragen, solange die Stoerung gilt, sonst abraeumen. Dazu jeder Auftrag, auf den die Bruecke nicht
    geantwortet hat, das Ende eines Laufs hoechstens zwoelf Stunden lang. Gerufen im Minutentakt, auch
    ohne neuen Versuch."""
    jetzt = int(time.time())
    with _ANSAGE_SCHLOSS:
        noch = _ansage_stand()["noch"]
        if "ende" in noch and jetzt - noch["ende"]["seit"] > 43200:
            del noch["ende"]
            _ansage_stand_sichern()
        rufe = [dict(n["auftrag"], erneut=n["seit"]) for n in noch.values()
                if not noch_warten(n["seit"], n["zuletzt"], jetzt)]
    for s in merker_wartet(DATADIR):
        if not s.startswith("ventil|") or s.count("|") < 2:
            continue
        name, befehl = s[7:].rsplit("|", 1)
        with _ANSAGE_SCHLOSS:
            je = _ansage_stand()["ventil"].get(name)
            seit = je.get(befehl) if isinstance(je, dict) else None
        zone = next((str(z.get("name") or "") for z in zonen() if isinstance(z, dict)
                     and str(z.get("gardena_ventil") or "").strip() == name), "")
        rufe.append(dict({"anlass": "ventil", "zone": zone, "ventil": name, "befehl": befehl},
                         **({"vorbei": 1} if seit is None else {"nur_fragen": 1, "seit": seit})))
    if rufe and not any(f.is_alive() for f in _ANSAGE_FAEDEN):
        _ansage_starten("ventil", rufe, _ansage_nachrufen)


def _ansage_nachrufen(art: str, rufe: list) -> None:
    for auftrag in rufe:
        art = auftrag["anlass"]
        if art == "ventil":
            _ansage_ventil_rufen(art, auftrag)
        elif art == "ende":
            _ansage_quittiert(art, auftrag)
        else:
            ansage_rufen(art, auftrag, ruhig=True)


def ansage_ereignis(art: str, daten: dict, cfg) -> str:
    """Ein Anlass aus dem GARDENA-Lauf (bin/ventil.py, Lauf._ansage()).

    art 'ende' / 'ventil': ansagen, wenn der Haken an ist und die
    Wiederholsperre es zulaesst; 'ventil_ok': derselbe Befehl an dieses Ventil
    ist gelungen - diese Stoerung ist vorbei. Rueckgabe: 'gestartet', 'aus' (Haken
    aus), 'gesperrt' (Wiederholsperre), 'quittiert', 'verworfen' oder ''.
    """
    daten = daten if isinstance(daten, dict) else {}
    if art == "sperre":
        return ansage_sperre(daten, cfg)
    if art == "ventil_ok":
        name = str(daten.get("ventil") or "")
        befehl = str(daten.get("befehl") or "")
        if not _ansage_ventil_frei(name, befehl):
            return ""
        _LOG.info("Ansage: die Stoerung am GARDENA-Ventil '%s' (%s) ist vorbei - eine neue wird "
                  "wieder angesagt.", name, befehl)
        ansage_nachholen()
        return "quittiert"
    haken = ANSAGE_HAKEN.get(art)
    if haken is None:
        return ""
    try:
        an = int((cfg or {}).get(haken) or 0) == 1
    except (TypeError, ValueError):
        an = False
    if not an and not meldung_will(cfg, art):     # 0.9.63: Ansage-Haken oder Meldung an SignalBot
        if art == "ventil":
            _ansage_ventil_frei(str(daten.get("ventil") or ""), str(daten.get("befehl") or ""))
        return "aus"
    schon = False
    with _ANSAGE_SCHLOSS:
        st = _ansage_stand()
        if art == "ende":
            nacht = str(daten.get("nacht") or "")
            if st["ende"].get("nacht") == nacht:
                return "gesperrt"
            st["ende"] = {"nacht": nacht, "ts": int(time.time())}
            try:
                zahl = max(0, int(daten.get("zonen") or 0))
            except (TypeError, ValueError):
                zahl = 0
            auftrag = {"anlass": "ende", "zonen": zahl,
                       "vollstaendig": 1 if daten.get("vollstaendig") == 1 else 0}
        else:
            name = str(daten.get("ventil") or "")
            befehl = str(daten.get("befehl") or "")
            je = st["ventil"].get(name)
            if not isinstance(je, dict):
                je = st["ventil"][name] = {}
            schon = befehl in je
            if schon and "ventil|%s|%s" % (name, befehl) in st["noch"]:
                return "gesperrt"
            if schon:
                _LOG.info("Ansage (ventil) unterdrueckt: die Stoerung am GARDENA-Ventil '%s' (%s) haelt "
                          "an - angesagt wird sie einmal, wieder erst nach ihrem Ende.", name, befehl)
            else:
                je[befehl] = int(time.time())
            auftrag = {"anlass": "ventil", "zone": str(daten.get("zone") or ""), "ventil": name,
                       "befehl": befehl, "nur_fragen": int(schon), "seit": je[befehl]}
        if not schon:
            st["noch"][_ansage_schluessel(auftrag)] = {"seit": int(time.time()), "zuletzt": 0, "auftrag": auftrag}
        _ansage_stand_sichern()
    erg = _ansage_starten(art, auftrag, _ansage_ventil_rufen if art == "ventil" else _ansage_quittiert)
    return "gesperrt" if schon else erg


def ansage_sperre(daten: dict, cfg) -> str:
    """Frost- oder Sturmsperre ansagen (0.9.49), je Rechengang aus dem Dienstlauf.

    daten: nacht (Datum des Abends, an dem die gesperrte Nacht beginnt) und die
    Befunde frost und wind aus giessplan.sperren_pruefen(). Regen und 'Anlage am
    Limit' sagen nichts an. Die Sperre selbst bleibt davon unberuehrt.

    Der Merker liegt im Stamm der Wiederholsperre (DATEI_ANSAGE_SPERRE), je Nacht
    und Grund, und wird erst gesetzt, wenn die Bruecke den Auftrag GELEGT hat
    (_ansage_sperre_rufen). In der Nachtruhe antwortet sie mit Rueckgabe 3; dann
    bleibt der Merker frei, und der naechste Rechengang ausserhalb der Nachtruhe
    sagt an, solange dieselbe Nacht noch kommt und die Sperre noch gilt. Ob gerade
    Nachtruhe ist, weiss nur PHP (Stamm, ansage_nachtruhe()).

    Beide Gruende zugleich: ein Satz (grund 'beide'), danach ist beides gemerkt.
    Rueckgabe wie ansage_ereignis(), dazu '' fuer keine Sperre und 'laeuft'.
    """
    gruende = [g for g in ("frost", "wind") if daten.get(g) == 1]
    # 0.9.52: knapper Wasservorrat (Zonen ausgelassen) - nur ohne Wettersperre, eigener Grund und Satz.
    if not gruende and daten.get("zisterne") == 1:
        gruende = ["zisterne"]
    # 0.9.53: nichts ausgelassen, aber Zonen bekommen nur einen Teil (Teilgabe) - eigener Satz.
    elif not gruende and daten.get("zisterne_gekuerzt") == 1:
        gruende = ["zisterne_gekuerzt"]
    nacht = str(daten.get("nacht") or "")
    try:
        zahl = max(1, int(daten.get("zisterne_zonen") or 1))
    except (TypeError, ValueError):
        zahl = 1
    _ansage_sperre_nachholen(gruende, nacht, zahl)
    if not gruende or not nacht:
        return ""
    try:
        an = int((cfg or {}).get(ANSAGE_HAKEN["sperre"]) or 0) == 1
    except (TypeError, ValueError):
        an = False
    if not an and not meldung_will(cfg, "sperre"):     # 0.9.63: Ansage-Haken oder Meldung an SignalBot
        return "aus"
    with _ANSAGE_SCHLOSS:
        schon = _ansage_sperre_schon(nacht)
        neu = [g for g in gruende if g not in schon]
        if not neu:
            return "gesperrt"
        if _ANSAGE_SPERRE_LAEUFT:
            return "laeuft"
        _ANSAGE_SPERRE_LAEUFT.append(1)
        seit = _ansage_sperre_seit(nacht)
    auftrag = {"anlass": "sperre", "grund": "beide" if len(neu) == 2 else neu[0],
               "erneut": min([seit[g] for g in neu if g in seit] or [0])}
    if neu in (["zisterne"], ["zisterne_gekuerzt"]):
        auftrag["zonen"] = zahl
    erg = _ansage_starten("sperre", auftrag, _ansage_sperre_rufen, (nacht, neu))
    if erg != "gestartet":
        with _ANSAGE_SCHLOSS:
            del _ANSAGE_SPERRE_LAEUFT[:]
    return erg


def _ansage_sperre_schon(nacht: str) -> dict:
    """Die in dieser Nacht schon gemeldeten Gruende (unter _ANSAGE_SCHLOSS)."""
    je = _ansage_stand()["sperre"]
    return dict(je["gruende"]) if je.get("nacht") == nacht and isinstance(je.get("gruende"), dict) else {}


def _ansage_sperre_seit(nacht: str) -> dict:
    """Grund -> erster Versuch, auf den die Bruecke nicht geantwortet hat (unter _ANSAGE_SCHLOSS)."""
    je = _ansage_stand()["sperre"]
    return dict(je["seit"]) if je.get("nacht") == nacht and isinstance(je.get("seit"), dict) else {}


def _ansage_sperre_nachholen(gruende: list, nacht: str, zahl: int) -> None:
    """Wie ansage_nachholen() fuer die Sperre: gilt der Grund fuer dieselbe Nacht noch, noch einmal fragen, sonst abraeumen."""
    wartet = [s[7:] for s in merker_wartet(DATADIR) if s.startswith("sperre|")]
    if not wartet:
        return
    with _ANSAGE_SCHLOSS:
        schon = _ansage_sperre_schon(nacht)
    rufe = []
    for g in wartet:
        gilt = all(x in gruende and x in schon for x in (("frost", "wind") if g == "beide" else (g,)))
        rufe.append({"anlass": "sperre", "grund": g, "zonen": zahl, "nur_fragen" if gilt else "vorbei": 1})
    _ansage_starten("sperre", rufe, _ansage_nachrufen)


def _ansage_sperre_rufen(art: str, auftrag: dict, nacht: str, gruende: list) -> int:
    """Die Bruecke rufen und den Merker erst nach der Annahme setzen (0.9.49)."""
    beginn = int(time.time())
    try:
        rc = ansage_rufen(art, auftrag, ruhig=True)
        if rc not in (2, 3):
            with _ANSAGE_SCHLOSS:
                schon, seit = _ansage_sperre_schon(nacht), _ansage_sperre_seit(nacht)
                for g in gruende:
                    if rc == 0:
                        schon[g] = int(time.time())
                    else:
                        seit.setdefault(g, beginn)
                _ansage_stand()["sperre"] = {"nacht": nacht, "gruende": schon, "seit": seit}
                _ansage_stand_sichern()
        return rc
    finally:
        with _ANSAGE_SCHLOSS:
            del _ANSAGE_SPERRE_LAEUFT[:]


def _ansage_starten(art: str, auftrag: dict, ziel=None, mehr: tuple = ()) -> str:
    with _ANSAGE_SCHLOSS:
        _ANSAGE_FAEDEN[:] = [f for f in _ANSAGE_FAEDEN if f.is_alive()]
        if len(_ANSAGE_FAEDEN) >= ANSAGE_HOECHSTENS_WARTEND:
            _LOG.warning("Ansage (%s) entfaellt: %d Ansagen laufen oder warten schon.",
                         art, len(_ANSAGE_FAEDEN))
            return "verworfen"
        f = threading.Thread(target=ziel or ansage_rufen, args=(art, auftrag) + tuple(mehr),
                             name="ansage", daemon=True)
        _ANSAGE_FAEDEN.append(f)
    f.start()
    return "gestartet"


def ansagen_abwarten(zeit: float) -> None:
    """Auf laufende Ansagen warten, hoechstens 'zeit' Sekunden (Pruefstaende)."""
    ende = time.time() + float(zeit)
    for f in list(_ANSAGE_FAEDEN):
        f.join(max(0.0, ende - time.time()))


def _ansage_php() -> str:
    for k in ("/usr/bin/php", "/usr/local/bin/php"):
        if os.path.isfile(k):
            return k
    return "php"


def _ansage_zeile(roh: bytes) -> str:
    """Die Kurzzeile der Bruecke (ASCII, hoechstens 200 Zeichen) - nie mehr."""
    for z in (roh or b"").decode("utf-8", "replace").splitlines():
        if z.startswith("ANSAGE;"):
            return re.sub(r"[^\x20-\x7e]", "?", z.strip())[:200]
    return ""


def ansage_rufen(art: str, auftrag: dict, ruhig: bool = False) -> int:
    """Die Bruecke aufrufen und ihren Rueckgabewert auswerten (ansage_cli()):
    0 gesendet, 1 gescheitert, 3 nichts gesendet ohne Fehler (etwa Ausgabe
    aus), 2 Aufruf falsch. Negativ: nicht aufrufbar, Zeitgrenze oder keine Antwortzeile.
    ruhig (0.9.49): Rueckgabe 3 nur auf Stufe DEBUG. 'sperre' fragt in jeder
    Nachtruhe bis zu jeden Rechengang neu; das soll keine Protokollzeile werden."""
    skript = os.path.join(HIER, "bw_ansage.php")
    if not os.path.isfile(skript):
        _LOG.warning("Ansage (%s) nicht moeglich: bin/bw_ansage.php fehlt.", art)
        return -1
    import subprocess  # noqa: PLC0415 - wie melden()
    eingabe = json.dumps(auftrag).encode("utf-8")
    with _ANSAGE_REIHE:
        try:
            r = subprocess.run([_ansage_php(), skript, ORDNER], input=eingabe,
                               capture_output=True, timeout=ANSAGE_ZEITGRENZE_S)
        except subprocess.TimeoutExpired:
            _LOG.warning("Ansage (%s): die Bruecke antwortete nicht binnen %d s und wurde beendet.",
                         art, int(ANSAGE_ZEITGRENZE_S))
            return -2
        except Exception as f:                  # noqa: BLE001 - eine Ansage haelt nichts auf
            _LOG.warning("Ansage (%s) nicht moeglich (%s).", art, type(f).__name__)
            return -3
    zeile = _ansage_zeile(r.stdout) or "(keine Antwortzeile)"
    rc = r.returncode if r.returncode not in (0, 3) or zeile.startswith("ANSAGE;") else -4
    if rc == 0:
        if "KENNUNG=GELEGT" in zeile:
            _LOG.info("Ansage (%s) gesendet: %s", art, zeile)
    elif rc == 3:
        _LOG.log(logging.DEBUG if ruhig else logging.INFO,
                 "Ansage (%s) nicht gesendet, kein Fehler: %s", art, zeile)
    elif rc == 1:
        _LOG.warning("Ansage (%s) gescheitert: %s", art, zeile)
    elif rc == 2:
        _LOG.warning("Ansage (%s): Aufruf der Bruecke falsch: %s", art, zeile)
    else:
        fehl = re.sub(r"[^\x20-\x7e]", "?", (r.stderr or b"").decode("utf-8", "replace").strip())
        _LOG.warning("Ansage (%s): die Bruecke endete mit %d: %s %s", art, rc, zeile, fehl[:160])
    return rc


def ansage_sperre_selbstpruefung() -> list:
    """0.9.49: ansage_sperre() ohne Bruecke und ohne Datei. Rueckgabe [(ok, Text)]."""
    z: list = []
    g = globals()
    alt = {k: g[k] for k in ("ansage_rufen", "_merker_sichern", "_merker", "merker_wartet")}
    stand_alt = dict(_ANSAGE_STAND)
    datei: dict = {}
    rufe: list = []
    fragen: list = []
    wartet: dict = {}
    antwort = [0]
    cfg = {"ansage_sperre": 1}

    def _rufen(art, auftrag, ruhig=False):
        if auftrag.get("nur_fragen") or auftrag.get("vorbei"):
            fragen.append((auftrag.get("grund"), auftrag.get("nur_fragen", 0)))
        else:
            rufe.append(auftrag.get("grund"))
        return antwort[0]

    def _schreiben(pfad, inhalt):
        datei.clear()
        datei.update(inhalt)

    def _los(nacht, frost=1, wind=0, c=None):
        e = ansage_ereignis("sperre", {"nacht": nacht, "frost": frost, "wind": wind},
                            cfg if c is None else c)
        ansagen_abwarten(5.0)
        return e

    g["ansage_rufen"], g["_merker_sichern"] = _rufen, _schreiben
    g["_merker"] = lambda pfad: dict(datei)
    g["merker_wartet"] = lambda ordner: dict(wartet)
    try:
        _ANSAGE_STAND.clear()
        z.append((_los("2026-11-05", c={"ansage_sperre": 0}) == "aus" and not rufe,
                  "Sperre-Ansage: Haken aus ruft die Bruecke nicht"))
        z.append((_los("2026-11-05", 0, 0) == "" and not rufe,
                  "Sperre-Ansage: ohne Frost und Sturm kein Aufruf"))
        antwort[0] = 3
        _los("2026-11-05")
        z.append((rufe == ["frost"] and "sperre" not in datei,
                  "Sperre-Ansage: Rueckgabe 3 (Nachtruhe) merkt nichts"))
        antwort[0] = 0
        _los("2026-11-05")
        z.append((_los("2026-11-05") == "gesperrt" and rufe == ["frost", "frost"],
                  "Sperre-Ansage: nach der Annahme einmal je Nacht"))
        _ANSAGE_STAND.clear()
        z.append((_los("2026-11-05") == "gesperrt" and len(rufe) == 2,
                  "Sperre-Ansage: die Sperre uebersteht einen Neustart"))
        _los("2026-11-05", 1, 1)
        z.append((rufe[-1] == "wind", "Sperre-Ansage: spaeter dazu nur der neue Grund"))
        _los("2026-11-06", 1, 1)
        z.append((rufe[-1] == "beide" and len(rufe) == 4,
                  "Sperre-Ansage: neue Nacht, beide Gruende, ein Satz"))
        wartet["sperre|beide"] = "m@1"
        _los("2026-11-06", 1, 1)
        _los("2026-11-06", 1, 0)
        _los("2026-11-07", 0, 0)
        z.append((fragen == [("beide", 1), ("beide", 0), ("beide", 0)] and len(rufe) == 4,
                  "Sperre-Ansage: was wartet, wird nachgefragt, solange die Sperre gilt, sonst abgeraeumt"))
    finally:
        g.update(alt)
        _ANSAGE_STAND.clear()
        _ANSAGE_STAND.update(stand_alt)
    return z


def ventil_lauf_neu(jetzt=time.time) -> "ventil.Lauf":
    """Der GARDENA-Lauf mit allen Anschluessen - EINE Stelle fuer VentilFaden und
    Pruefstaende (seit 0.9.38, Nr. 36 b: dazu die Ansagen)."""
    return ventil.Lauf(
        jetzt=jetzt, lesen=ventil_lesen, port=lb_webport,
        rufen=ventil.aufrufen, buchen=ventil_buchen,
        laden=lambda: _still_lesen(DATEI_VENTIL),
        speichern=lambda d: json_schreiben(DATEI_VENTIL, d),
        melden=lambda stufe, text: _LOG.log(stufe, text),
        ansagen=ansage_ereignis, hand=hand_auftraege_holen)


class VentilFaden(threading.Thread):
    """Der GARDENA-Lauf neben der Rechenschleife (bin/ventil.py).

    Ein eigener Faden, weil ein Ventil zur Sekunde schliessen soll, waehrend
    die Rechenschleife nur alle max(600, Takt) Sekunden rechnet und dabei bis
    zu 20 s auf Open-Meteo wartet. Solange die Einstellung aus ist, liest er
    jede Sekunde drei Dateien und tut sonst nichts.
    """

    def __init__(self) -> None:
        super().__init__(name="gardena-lauf", daemon=True)
        self.halt = threading.Event()

    def run(self) -> None:
        try:
            lauf = ventil_lauf_neu()
        except Exception as f:                  # noqa: BLE001
            _LOG.error("GARDENA-Lauf nicht gestartet: %s", f, exc_info=True)
            return
        while not self.halt.is_set():
            try:
                if lauf.schritt():
                    continue
            except Exception as f:              # noqa: BLE001
                _LOG.error("GARDENA-Lauf: %s", f, exc_info=True)
                self.halt.wait(30.0)
                continue
            self.halt.wait(1.0)
        # Der Dienst endet: ein offenes Ventil wird geschlossen.
        try:
            while lauf.schritt(halt=True):
                pass
        except Exception as f:                  # noqa: BLE001
            _LOG.error("GARDENA-Lauf beim Beenden: %s", f, exc_info=True)


def wasser_wird_gebucht(z: dict, cfg: dict) -> bool:
    """Kaeme eine Gabe dieser Zone im Verlauf an? Fuer giessplan.rueckblick().

    Ja, wenn ein Rueckmeldethema eingetragen ist oder das Plugin das
    GARDENA-Ventil selbst oeffnet. Aus Laufzeit oder Durchlaeufen wird nur mit
    Becherprobe eine Hoehe (siehe _giess_mm() und ventil_buchen()).
    """
    gemessen = bool(z.get("rate_gemessen")) and float(z.get("rate_mmh") or 0.0) > 0
    if ventil.gardena_zone(z):
        return gemessen and bool(int(cfg.get("gardena_ein") or 0)) and bool(int(z.get("im_zyklus") or 0))
    if not str(z.get("giess_thema") or "").strip():
        return False
    return gemessen or str(z.get("giess_art") or "") == "mm"


def rechnen(cfg: dict, sammler: quellen.Sammler | None = None) -> dict:
    """Einmal alles rechnen: Messwerte, ET0, Bilanz je Zone, Plan."""
    heute = datetime.date.today()
    jetzt_dt = datetime.datetime.now()
    standort = {"breite": cfg["breite"], "laenge": cfg["laenge"],
                "hoehe": cfg["hoehe"], "wind_hoehe": cfg["wind_hoehe"],
                "kuestennah": cfg["kuestennah"]}

    # --- online holen ---
    online = {"ok": 0, "tage": []}
    online_fehler = ""
    if abs(float(cfg["breite"])) > 0.001 or abs(float(cfg["laenge"])) > 0.001:
        try:
            online = quellen.open_meteo(float(cfg["breite"]), float(cfg["laenge"]),
                                        rueckwaerts=10,
                                        vorwaerts=max(2, int(cfg["vorschautage"]) + 1))
        except Exception as f:
            online_fehler = str(f)
            _LOG.warning("Open-Meteo antwortet nicht: %s", f)
    else:
        online_fehler = "Kein Standort eingetragen."

    nach_datum = {t["datum"]: t for t in (online.get("tage") or [])}
    heute_s = heute.isoformat()
    online_heute = nach_datum.get(heute_s)

    # --- Luecken im Verlauf schliessen (neu in 0.9.7) ---
    #
    # Die Vergangenheitstage sind bereits abgeholt (past_days=10) und wurden
    # bis 0.9.6 weggeworfen. Ein fehlender Tag faellt sonst ersatzlos aus der
    # Bilanz - und zwar nach unten: das Plugin verlangt dann zu wenig Wasser.
    nachgetragen = []
    if int(cfg.get("luecken_fuellen") or 0) and nach_datum:
        nachgetragen = verlauf_luecken_fuellen(nach_datum, heute_s)
        if nachgetragen:
            _LOG.info("Verlauf ergaenzt: %d fehlende Tage aus Open-Meteo (%s)",
                      len(nachgetragen), ", ".join(nachgetragen))

    # --- eigene Station ---
    if sammler is None:
        sammler_lokal = quellen.Sammler({}, vorlagen())
    else:
        sammler_lokal = sammler
        # Die Einstellung "Groesstes Alter eines Stationswerts" gilt ab
        # 0.9.22 auch fuer die Wetterwerte. Bis 0.9.21 stand sie in der
        # Oberflaeche, liess sich zwischen 300 und 86400 s stellen - und
        # wirkte nur auf die Gieß-Rueckmeldung und die Bodenfeuchte.
        sammler_lokal.hoechstalter = float(cfg.get("hoechstalter") or 3600)
        sammler.http_abholen()
        # Den Tagesverlauf fortschreiben, BEVOR die Werte gelesen werden -
        # sonst fehlt dem heutigen Tag genau der letzte Messpunkt.
        sammler.beobachten(heute_s)
        json_schreiben(DATEI_EXTREME, sammler.tag)
        # Was zuletzt wirklich angekommen ist - fuer den Reiter Quellen.
        #
        # Zwei Vorlagen in templates/quellen.json sagen woertlich zu: "Der
        # Reiter Quellen zeigt die Rohantwort - daran laesst sich jeder Pfad
        # in einer Minute richtigstellen" und "Der Reiter Quellen zeigt, was
        # zuletzt angekommen ist". Bis 0.9.6 zeigte er das nicht, und die
        # dafuer vorgesehene Datei roh.json wurde nie geschrieben. Das
        # Werkzeug, mit dem der Anwender seine Pfade richtigstellen soll,
        # gab es also nicht.
        #
        # Die Nutzlasten werden auf 2000 Zeichen gekuerzt: eine Wetterstation
        # kann sehr lange JSON-Antworten liefern, und die Datei soll die
        # Oberflaeche nicht lahmlegen.
        json_schreiben(DATEI_ROH, {
            "ts": int(time.time()),
            "http_url": sammler.http_url,
            "http_fehler": sammler.letzter_http_fehler,
            "http": (json.dumps(sammler.roh_http, ensure_ascii=False)[:2000]
                     if sammler.roh_http is not None else ""),
            "mqtt": {t: {"nutzlast": str(w[0])[:2000],
                         "alter_s": max(0, int(time.time() - w[1]))}
                     for t, w in sorted(sammler.mqtt.items())},
        })
    zus = quellen.messwerte_zusammenstellen(sammler_lokal, online_heute,
                                            standort, heute_s)
    # 0.9.52: der Wasservorrat (Quelle "zisterne" im Reiter Quellen). Er geht nicht in die Verdunstung ein,
    # steht aber wie jede eingerichtete Groesse in 'herkunft' - sonst meldete der Reiter Test sie als stumm.
    zisterne = zisterne_lesen(sammler_lokal, cfg)
    if zisterne.get("eingerichtet"):
        zus["herkunft"]["zisterne"] = zisterne.get("herkunft") or "keine"
        if zisterne.get("herkunft") != "station" and zisterne.get("grund"):
            zus.setdefault("grund", {})["zisterne"] = zisterne["grund"]

    m = dict(zus["messwerte"])
    # Das Jahr gehoert dazu: in einem Schaltjahr waere der Tagesindex
    # sonst ab dem 1. Maerz um eins zu klein (siehe fao56.tagesnummer).
    m["monat"], m["tag"], m["jahr"] = heute.month, heute.day, heute.year
    et0_eigen = None
    et0_fehler = ""
    if m.get("tmin") is not None and m.get("tmax") is not None:
        try:
            et0_eigen = fao56.et0_aus_messwerten(m)
        except Exception as f:
            et0_fehler = str(f)
    else:
        et0_fehler = "Ohne Tiefst- und Hoechsttemperatur laesst sich ET0 nicht rechnen."

    # Deckt die eigene Messreihe den Tag ueberhaupt ab?
    #
    # Am 18.08.2026 um 21:20 hat eine frisch eingerichtete Anlage aus EINEM
    # Momentanwert eine Tagesverdunstung von 0,39 mm gerechnet und als
    # "gemessen" in den Verlauf geschrieben - an einem Tag, fuer den das
    # Modell rund 3,8 mm nennt. Die Rechnung war richtig, die Eingangsgroessen
    # waren es auch; falsch war der ZEITBEZUG. Nachts ist die Strahlung 0 und
    # die Temperaturspanne ebenfalls, also faellt ET0 in sich zusammen.
    #
    # Seit 0.9.7 bildet der Sammler Tagesextremwerte - aber am ersten Tag,
    # nach jedem Neustart und bei jeder frischen Einrichtung ist die Reihe
    # noch kurz. Genau dann darf die eigene Zahl NICHT als Tageswert gelten.
    #
    # Die Grenze ist dieselbe wie beim Tagesmittel (18 Stunden). Darunter
    # gilt das Modell, und die Oberflaeche sagt warum. Ohne Modell bleibt die
    # eigene Zahl - dann aber mit der Guete 'momentaufnahme', damit niemand
    # sie fuer eine Tagesverdunstung haelt.
    et0_abdeckung_h = 0.0
    if sammler is not None:
        et0_abdeckung_h = max(sammler.abdeckung_stunden("tmin"),
                              sammler.abdeckung_stunden("tmax"))
    tag_gedeckt = et0_abdeckung_h >= quellen.MITTEL_MINDESTSTUNDEN
    et0_verworfen = ""
    if (et0_eigen is not None and not tag_gedeckt
            and online_heute and online_heute.get("et0") is not None):
        et0_verworfen = ("Die eigene Messreihe deckt erst %.1f Stunden ab. "
                         "Bis 18 Stunden gilt das Modell." % et0_abdeckung_h)
        _LOG.info("Eigene ET0 (%.2f mm) verworfen: nur %.1f h Abdeckung - "
                  "es gilt Open-Meteo (%.2f mm).",
                  et0_eigen["et0"], et0_abdeckung_h, float(online_heute["et0"]))
        et0_eigen = None

    # Welche Zahl gilt heute? Die eigene, wenn es sie gibt.
    if et0_eigen is not None:
        et0_heute = et0_eigen["et0"]
        et0_quelle = "station" if zus["herkunft"].get("tmax") == "station" else "gemischt"
        et0_guete = et0_eigen["guete"] if tag_gedeckt else "momentaufnahme"
        # 'gemessen' darf nur draufstehen, wenn die Strahlung wirklich von
        # einem Messfuehler kam. Kommt sie aus dem Modell, ist sie gerechnet -
        # ein Modellwert ist keine Messung, auch wenn er eine Zahl ist.
        if (et0_guete == "gemessen"
                and zus["herkunft"].get("strahlung_wm2") != "station"):
            et0_guete = "modellstrahlung"
    elif online_heute and online_heute.get("et0") is not None:
        et0_heute = float(online_heute["et0"])
        et0_quelle = "open-meteo"
        et0_guete = "modell"
    else:
        et0_heute = None
        et0_quelle = "keine"
        et0_guete = "keine"

    regen_heute = None
    w, woher = (sammler.wert("regen_tag") if sammler else (None, "fehlt"))
    if w is not None:
        regen_heute = w
    elif online_heute and online_heute.get("regen") is not None:
        regen_heute = float(online_heute["regen"])
    # Wetter-1 (Verbesserungsbau 30.09.2026): die Ecowitt-Weiche vor der
    # bisherigen Quelle - nur mit der Einstellung (ab Werk aus). Scheitert
    # der Abruf, bleibt es bei der bisherigen Zahl oben.
    regen_quelle = ("station" if w is not None
                    else ("open-meteo" if regen_heute is not None else "keine"))
    ecowitt: dict = {}
    if int(cfg.get("ecowitt_regen") or 0):
        ecowitt = ecowitt_regen_holen(cfg)
        _ecowitt_melden(ecowitt)
        if ecowitt.get("ok"):
            regen_heute = float(ecowitt["tag_mm"])
            regen_quelle = "ecowitt"
        ecowitt["bisher"] = ("station" if w is not None
                             else ("open-meteo" if online_heute
                                   and online_heute.get("regen") is not None
                                   else "keine"))

    # --- Was hat Loxone ausgebracht? (neu in 0.9.7) ---
    zonenliste = zonen()
    gegossen = giesswerte_einsammeln(sammler, zonenliste, cfg)

    if et0_heute is not None or gegossen:
        # Ohne ET0 wird der SCHLUESSEL weggelassen, nicht 0.0 eingetragen.
        # Eine 0.0 ist fuer die Bilanz ein Tag ohne jede Verdunstung, und
        # der Lueckenfueller trug ihn nie nach, weil er "dasteht" - der
        # Fehler ging in dieselbe Richtung wie die Luecke selbst: zu wenig
        # Wasser.
        eintrag = {"regen": regen_heute or 0.0,
                   "quelle": et0_quelle, "guete": et0_guete}
        if et0_heute is not None:
            eintrag["et0"] = et0_heute
        if gegossen:
            # Der groessere Wert gilt: die Rueckmeldung ist ein Tagesstand,
            # und ein zweiter Rechengang darf sie nicht kleiner machen.
            alt = (verlauf_lesen()["tage"].get(heute_s) or {}).get("bewaesserung") or {}
            eintrag["bewaesserung"] = {k: max(float(alt.get(k) or 0.0), v)
                                       for k, v in gegossen.items()}
            for k, w in alt.items():
                eintrag["bewaesserung"].setdefault(k, float(w or 0.0))
        verlauf_ergaenzen(heute_s, eintrag)

    # --- Bilanz je Zone ---
    v = verlauf_lesen()["tage"]
    vorschau = [nach_datum[d] for d in sorted(nach_datum)
                if d > heute_s][:int(cfg["vorschautage"])]

    # Wind und Luftfeuchte des Tages fuer die Klimaanpassung von Kc
    # [FAO-56, Gl. 62]. Sie greift nur bei Zonen mit eingetragener
    # Pflanzenhoehe - ohne die aendert sich nichts.
    wetter = None
    if et0_eigen is not None and m.get("rh_min") is not None:
        wetter = {"u2": et0_eigen.get("u2"), "rh_min": m.get("rh_min")}

    ergebnisse = {}
    tabelle_pflanzen = None     # 0.9.49: nur gelesen, wenn eine Zone ein Datum traegt
    for z in zonenliste:
        s = str(z.get("schluessel") or "")
        if not s:
            continue
        zz = dict(z)
        # 0.9.49: Wachstumsphasen. Kommen aus pflanzen.json, nicht aus zonen.json:
        # die Zone traegt nur ihr Datum. Ein ungueltiges Datum gilt als leer.
        if zz.get("pflanzdatum"):
            if giessplan.pflanzdatum_ungueltig(zz["pflanzdatum"], heute):
                pflanzdatum_melden(s, zz["pflanzdatum"])
            else:
                if tabelle_pflanzen is None:
                    tabelle_pflanzen = pflanzen().get("bepflanzung") or {}
                zz["phasen"] = (tabelle_pflanzen.get(str(zz.get("bepflanzung") or "")) or {}).get("phasen")
        # Der Verlauf je Zone: dieselben Tage, aber mit DER Bewaesserung,
        # die diese Zone bekommen hat. Ohne Rueckmeldung steht dort 0 - also
        # genau das, was bis 0.9.6 immer galt.
        verlauf_liste = []
        for tag_s in giessplan.rueckblick(v, s, wasser_wird_gebucht(z, cfg)):
            eintrag_t = dict(v[tag_s], datum=tag_s)
            bew = eintrag_t.get("bewaesserung")
            eintrag_t["bewaesserung"] = float((bew or {}).get(s, 0.0)) \
                if isinstance(bew, dict) else 0.0
            verlauf_liste.append(eintrag_t)
        # Bodenfeuchte je Zone - mit Altersgrenze, seit 0.9.7
        bf, bf_woher = zonenfeuchte(sammler, z, cfg, m.get("bodenfeuchte"))
        if bf is not None:
            zz["bodenfeuchte"] = bf
        ergebnisse[s] = giessplan.zone_rechnen(zz, verlauf_liste, vorschau,
                                               cfg, wetter, heute)
        ergebnisse[s]["feuchte_herkunft"] = bf_woher
        ergebnisse[s]["gegossen_mm"] = gegossen.get(s)
        if ergebnisse[s].get("ok"):
            ergebnisse[s]["liter"] = giessplan.mm_zu_litern(
                ergebnisse[s]["bedarf_mm"], float(z.get("flaeche") or 0.0))
            ergebnisse[s]["minuten"] = giessplan.mm_zu_minuten(
                ergebnisse[s]["bedarf_mm"], float(z.get("rate_mmh") or 0.0),
                float(cfg["wirkungsgrad"]))
            ergebnisse[s]["rate_gemessen"] = 1 if z.get("rate_gemessen") else 0

    plan = giessplan.plan_bauen(zonenliste, ergebnisse, cfg)
    # 0.9.52: Rangfolge bei knappem Wasservorrat - nur mit gelesenem Vorrat und Fassungsvermoegen. Ohne
    # Zisternenquelle (oder wenn sie schweigt) bleibt der Plan, wie er ist.
    if zisterne.get("ok"):
        # 0.9.53: mit den Rechenergebnissen - Notzonen (Dr/TAW >= 0,8) zuerst, Teilgabe ab 50 %
        # (Notzone: jeder Rest ab 30 s je Durchlauf).
        giessplan.zisterne_rangfolge(plan, zonenliste, zisterne["vorrat_l"], zisterne["reserve_l"],
                                     ergebnisse)
        zisterne_melden(heute_s, plan.get("zisterne") or {}, zisterne)

    # --- Sperren (neu in 0.9.7) ---
    #
    # Sie stehen NACH dem Plan, nicht davor: der Anwender soll sehen, was
    # noetig WAERE, und daneben, warum es heute Nacht trotzdem ausfaellt.
    # Ein Plan, der bei Frost einfach 'kein Bedarf' meldet, waere eine
    # stille Falschaussage.
    sperre = giessplan.sperren_pruefen(
        vorschau[0] if vorschau else None, cfg, m.get("regen_stunde"))
    # 0.9.52: die Pause (Befehl aus Loxone/MQTT oder Oberflaeche) wirkt wie eine Sperre mit Enddatum.
    sperre = giessplan.pause_einrechnen(sperre, _still_lesen(DATEI_PAUSE), time.time())
    plan["gesperrt"] = sperre["aktiv"]
    if sperre["aktiv"]:
        plan["durchlaeufe_ohne_sperre"] = plan["durchlaeufe"]
        plan["durchlaeufe"] = 0
        # a1: gesperrt wird nicht gegossen - also auch nichts gekuerzt.
        plan["fenster_gekuerzt_min_ohne_sperre"] = plan.get("fenster_gekuerzt_min", 0)
        plan["fenster_gekuerzt_min"] = 0
        plan["grund"] = sperre["grund"]
        for jz in plan.get("je_zone", {}).values():
            jz["durchlaeufe"] = 0
            # Auch die Ventilzeit. Bis 0.9.18 blieb sekunden_soll stehen
            # und ging als <zone>/sekunden voll hinaus: wer die Zeit an
            # Tv haengt und den Start anderswoher nimmt, goss bei Frost.
            jz["sekunden_soll"] = 0

    abbild = {
        "ok": 1 if et0_heute is not None else 0,
        "ts": int(time.time()), "datum": heute_s,
        "et0": et0_heute, "et0_quelle": et0_quelle, "et0_guete": et0_guete,
        "et0_fehler": et0_fehler,
        "et0_abdeckung_h": round(et0_abdeckung_h, 1),
        "et0_verworfen": et0_verworfen,
        "et0_teile": et0_eigen or {},
        "regen_heute": regen_heute,
        # Wetter-1: woher der Regen des Tages kam, und der Stand der
        # Ecowitt-Weiche ({} = Einstellung aus).
        "regen_quelle": regen_quelle,
        "ecowitt": ecowitt,
        "herkunft": zus["herkunft"],
        # 'herkunft_grund' steht NEBEN 'herkunft': warum eine eingerichtete
        # Groesse nichts geliefert hat ('pfad_fehlt', 'mqtt_veraltet',
        # 'mqtt_kein_json', 'unlesbar', ...). Bis 0.9.21 ueberschrieb der
        # Open-Meteo-Rueckfall die Herkunft, und die Oberflaeche zeigte
        # "Open-Meteo", wo in Wahrheit ein Pfad fehlte.
        "herkunft_grund": zus.get("grund") or {},
        "online_ok": online.get("ok", 0), "online_fehler": online_fehler,
        # M1: wie viele Tage NACH heute die Wetterquelle geliefert hat.
        # Ohne sie fehlt die Regenvorhersage, und der Plan darf nicht
        # gelten (quelle_ausgefallen()).
        "online_zukunft": sum(1 for d in nach_datum if d > heute_s),
        "vorschau": vorschau,
        "zonen": ergebnisse,
        "plan": plan,
        "sperre": sperre,
        # 0.9.52: Wasservorrat ({} -> eingerichtet 0 ohne Quelle); die Rangfolge steht in plan['zisterne'].
        "zisterne": zisterne,
        "gegossen": gegossen,
        "nachgetragen": nachgetragen,
        "abdeckung": ({g: round(sammler_lokal.abdeckung_stunden(g), 1)
                       for g in ("tmin", "tmax", "strahlung_wm2", "wind")}
                      if sammler is not None else {}),
    }

    # --- Nachtplan festhalten (neu in 0.9.7) ---
    #
    # M1 (Durchgang 30.09.2026): nicht in einem Rechengang, der wegen
    # eines Quellenausfalls nicht gelten darf. Sonst fror ein Plan ohne
    # Regenvorhersage um die Rechenzeit ein und galt die ganze Nacht.
    if quelle_ausgefallen(abbild, cfg):
        abbild["nachtplan"] = {}
    else:
        abbild["nachtplan"] = nachtplan_pflegen(abbild, cfg, jetzt_dt)
    # C6 (Durchgang 30.09.2026): die Kuerzung auf das Giessfenster steht
    # im Protokoll, hoechstens einmal je Stunde.
    if plan.get("fenster_gekuerzt") and not sperre["aktiv"]:
        if time.time() - _FENSTER_GEMELDET["zeit"] >= 3600:
            _FENSTER_GEMELDET["zeit"] = time.time()
            _LOG.warning("Giessfenster %s bis %s (%d min): der Plan passte nicht hinein. "
                         "Die Ventilzeiten wurden anteilig auf %d %% gekuerzt (%d min "
                         "Ventilzeit, Thema gekuerzt_min); das fehlende Wasser bleibt "
                         "als Defizit in der Bilanz.",
                         cfg.get("fenster_von"), cfg.get("fenster_bis"),
                         int(plan.get("fenster_minuten") or 0),
                         int(round(100 * float(plan.get("fenster_anteil") or 0))),
                         int(plan.get("fenster_gekuerzt_min") or 0))
    return abbild


def zisterne_lesen(sammler, cfg: dict, jetzt: float | None = None) -> dict:
    """Den Wasservorrat lesen (0.9.52) - Quelle 'zisterne' im Reiter Quellen.

    Rueckgabe: eingerichtet 0/1, ok 0/1 (Rangfolge moeglich), herkunft
    ('station' oder der Grund), grund, und mit ok: vorrat_l, prozent,
    reserve_l, verfuegbar_l, an_reserve, volumen_l.

    Der letzte gute Wert steht in zisterne.json. "--einmal" (Knopf "Jetzt
    rechnen" in der Oberflaeche) laeuft in einem eigenen Prozess ohne die
    MQTT-Werte des Dienstes; ohne diese Datei rechnete der Knopf ohne
    Rangfolge und schickte einen Plan hinaus, der ausgelassene Zonen wieder
    giessen liesse. Der Wert gilt nur so lange wie jeder Stationswert
    (hoechstalter).
    """
    jetzt = time.time() if jetzt is None else jetzt
    felder = getattr(sammler, "felder", None) or {}
    f = felder.get("zisterne") if isinstance(felder, dict) else None
    if not isinstance(f, dict) or not f.get("weg"):
        return {"eingerichtet": 0, "ok": 0}
    aus = {"eingerichtet": 1, "ok": 0, "herkunft": "", "grund": ""}
    einheit = str(cfg.get("zisterne_einheit") or "prozent")
    try:
        volumen = max(0.0, float(cfg.get("zisterne_volumen_l") or 0))
        reserve_p = max(0.0, min(90.0, float(cfg.get("zisterne_reserve_prozent") or 0)))
        hoechstalter = float(cfg.get("hoechstalter") or 3600)
    except (TypeError, ValueError):
        volumen, reserve_p, hoechstalter = 0.0, 20.0, 3600.0
    w, woher = sammler.wert("zisterne")
    if w is not None:
        if ANLAGE:
            json_schreiben(DATEI_ZISTERNE, {"wert": w, "ts": int(jetzt)})
    else:
        g = _still_lesen(DATEI_ZISTERNE)
        try:
            alt_w, alt_ts = float(g.get("wert")), float(g.get("ts") or 0)
        except (TypeError, ValueError):
            alt_w, alt_ts = None, 0.0
        if alt_w is not None and 0 <= jetzt - alt_ts <= hoechstalter:
            w = alt_w
    if w is None:
        aus["herkunft"] = woher if woher not in ("", "fehlt") else "keine"
        aus["grund"] = woher
        return aus
    aus["herkunft"] = "station"
    aus["roh"] = round(float(w), 1)
    aus["einheit"] = einheit
    if volumen <= 0:
        aus["grund"] = "volumen_fehlt"
        return aus
    if einheit == "liter":
        if w < 0 or w > volumen * 1.1:
            aus["grund"] = "unplausibel"
            return aus
        vorrat = min(float(w), volumen)
    else:
        if w < 0 or w > 110:
            aus["grund"] = "unplausibel"
            return aus
        vorrat = volumen * min(100.0, float(w)) / 100.0
    reserve = volumen * reserve_p / 100.0
    aus.update({"ok": 1, "volumen_l": round(volumen), "vorrat_l": round(vorrat),
                "prozent": round(100.0 * vorrat / volumen, 1), "reserve_prozent": reserve_p,
                "reserve_l": round(reserve), "verfuegbar_l": round(max(0.0, vorrat - reserve)),
                "an_reserve": 1 if vorrat <= reserve else 0})
    return aus


_ZISTERNE_GEMELDET = {"schluessel": ""}


def zisterne_melden(datum: str, info: dict, zisterne: dict) -> None:
    """Die Rangfolge ins Protokoll - je Tag nur, wenn sich das Ergebnis aendert (0.9.52)."""
    aus = list(info.get("ausgelassen") or [])
    gek = list(info.get("gekuerzt") or [])          # 0.9.53: Teilgabe
    not_ = list(info.get("not") or [])             # 0.9.53: Notzonen (Dr/TAW >= 0,8)
    ohne = list(info.get("ohne_menge") or [])
    k = "%s|%s|%s|%s" % (datum, ",".join(aus), ",".join(gek), ",".join(ohne))
    if k == _ZISTERNE_GEMELDET["schluessel"]:
        return
    _ZISTERNE_GEMELDET["schluessel"] = k
    if aus or gek:
        _LOG.warning("Wasservorrat knapp: %d l im Vorrat, Reserve %d l, verfuegbar %d l, geplant %d l. "
                     "Zuerst (am Vertrocknen): %s; nur ein Teil: %s; heute Nacht ausgelassen: %s.",
                     int(zisterne.get("vorrat_l") or 0), int(zisterne.get("reserve_l") or 0),
                     int(info.get("verfuegbar_l") or 0), int(info.get("bedarf_l") or 0),
                     ", ".join(not_) or "-", ", ".join(gek) or "-", ", ".join(aus) or "-")
    elif info.get("bedarf_l"):
        _LOG.info("Wasservorrat reicht: %d l verfuegbar (ohne Reserve %d l), geplant %d l.",
                  int(info.get("verfuegbar_l") or 0), int(zisterne.get("reserve_l") or 0),
                  int(info.get("bedarf_l") or 0))
    if ohne:
        _LOG.warning("Wasservorrat: fuer %s ist die Wassermenge unbekannt (kein Durchfluss, keine "
                     "Becherprobe mit Flaeche) - diese Zonen zaehlen in der Rangfolge nicht mit.",
                     ", ".join(ohne))


_PFLANZDATUM_GEMELDET: set = set()


def pflanzdatum_melden(schluessel: str, wert) -> None:
    """Ein ungueltiges Datum Aussaat/Pflanzung einmal je Zone und Wert ins
    Protokoll (0.9.49). Die Zone rechnet dann wie ohne Datum. Der Wert selbst
    steht nicht im Protokoll, er kommt aus einer Datei."""
    k = (schluessel, str(wert))
    if k in _PFLANZDATUM_GEMELDET:
        return
    _PFLANZDATUM_GEMELDET.add(k)
    _LOG.warning("Zone %s: das Datum Aussaat/Pflanzung ist ungueltig und wird wie leer "
                 "behandelt (fester Pflanzenbeiwert).", schluessel)


def nachtplan_pflegen(abbild: dict, cfg: dict, jetzt_dt) -> dict:
    """Den Plan der Nacht zur Rechenzeit einfrieren.

    Der Konfigurationsschluessel 'rechenzeit' stand seit 0.9.0 mit dem
    Kommentar "wann der Plan fuer die Nacht steht" in der Vorgabeliste - und
    wurde von keiner Zeile gelesen. Gerechnet wurde im Takt, rund um die Uhr.

    Das ist nicht bloss unordentlich: der Plan, den Loxone um 22:00 liest,
    konnte ein beliebiger Zwischenstand sein, und ein neuer Modelllauf um
    01:00 aenderte die Zahl mitten in der Nacht - waehrend der Zaehler in
    Loxone schon lief.

    Ab der eingestellten Uhrzeit steht die Zahl fuer diesen Tag. Die
    Oberflaeche rechnet weiter und zeigt beides.

    AUS ab Werk: es aendert das Verhalten, und niemand hat es bestellt.
    """
    if not int(cfg.get("plan_festhalten") or 0):
        return {}
    zeit = str(cfg.get("rechenzeit") or "20:00")
    try:
        st, mi = zeit.split(":")
        grenze = int(st) * 60 + int(mi)
        if not (0 <= int(st) <= 23 and 0 <= int(mi) <= 59):
            raise ValueError
    except (ValueError, AttributeError):
        return {}
    jetzt_min = jetzt_dt.hour * 60 + jetzt_dt.minute
    fest = json_lesen(DATEI_NACHTPLAN)
    # Der Plan gehoert zu der NACHT, die an diesem Tag beginnt. Nach
    # Mitternacht gilt deshalb noch der von gestern - sonst faellt die
    # eingefrorene Zahl mitten im Giessen auf einen neuen Stand.
    tag = abbild["datum"]
    if jetzt_min < grenze:
        tag = (datetime.date.fromisoformat(abbild["datum"])
               - datetime.timedelta(days=1)).isoformat()
        if fest.get("tag") == tag:
            return fest
        return {}
    if fest.get("tag") == tag:
        return fest
    plan = abbild.get("plan") or {}
    fest = {"tag": tag, "ts": int(time.time()), "zeit": zeit,
            "durchlaeufe": int(plan.get("durchlaeufe") or 0),
            "noetige_durchlaeufe": int(plan.get("noetige_durchlaeufe") or 0),
            "reicht": int(plan.get("reicht") or 0),
            "grund": str(plan.get("grund") or ""),
            "gekuerzt_min": int(plan.get("fenster_gekuerzt_min") or 0),
            # 0.9.52: welche Zonen der Wasservorrat zur Rechenzeit auslassen liess (Rangfolge).
            "ausgelassen": list(((plan.get("zisterne") or {}).get("ausgelassen")) or []),
            # 0.9.53: Zonen mit Teilgabe (sekunden_soll ist schon die gekuerzte Zeit).
            "gekuerzt": list(((plan.get("zisterne") or {}).get("gekuerzt")) or []),
            "je_zone": {k: dict({"sekunden_soll": w.get("sekunden_soll", 0),
                                 "durchlaeufe": w.get("durchlaeufe", 0)},
                                **({"zisterne_ausgelassen": 1} if w.get("zisterne_ausgelassen") else {}),
                                **({"zisterne_gekuerzt": 1} if w.get("zisterne_gekuerzt") else {}))
                        for k, w in (plan.get("je_zone") or {}).items()}}
    json_schreiben(DATEI_NACHTPLAN, fest)
    _LOG.info("Nachtplan fuer %s festgehalten: %d Durchlaeufe (Rechenzeit %s)",
              tag, fest["durchlaeufe"], zeit)
    return fest


def _haus_bereiche():
    """0.9.63 (Entscheidung des Hausherrn 23.11.2026 "Nur gemeinsame Bereiche", Regeln/07): das gemeinsame
    Modul haus_bereiche.py neben dem Dienst, beim ersten Aufruf geladen."""
    hier = os.path.dirname(os.path.abspath(__file__))
    if hier not in sys.path:
        sys.path.insert(0, hier)
    import haus_bereiche  # noqa: E402
    return haus_bereiche


def praefix_haus_melden(praefix):
    """0.9.63: einmal je Aenderung eine Protokollzeile, solange das Praefix auf einen gemeinsamen Bereich unter
    haus/ faellt; der Versand bleibt, wie er ist. Rueckgabe der gemeldete Bereich oder ""."""
    hb = _haus_bereiche()
    bereich = hb.hb_melden_faellig(praefix)
    if bereich:
        _LOG.warning("%s", hb.hb_logtext(praefix, bereich))
    return bereich


def veroeffentlichen(abbild: dict, cfg: dict) -> int:
    """Die Zahlen in den Broker legen.

    Drei Berichtigungen gegenueber 0.9.6, alle drei aus derselben Familie -
    ein Wert, der etwas anderes sagt, als sein Name verspricht:

    1. 'alter' stand fest auf 0. Als retained-Wert im Broker meldete das
       Thema damit fuer immer "gerade eben gerechnet", auch wenn der Dienst
       seit Tagen stand. Auf dem HTTP-Weg wurde dieselbe Zahl korrekt
       gebildet. Jetzt hier auch.
    2. 'et0' wurde bei fehlgeschlagener Rechnung als 0 gesendet. Eine
       erfundene Null sieht in Loxone aus wie ein Tag ohne Verdunstung. Die
       Regel steht im PHP-Zweig woertlich - fehlender Wert, nichts senden -
       und gilt hier genauso.
    3. '<zone>/defizit_mm' trug den BEDARF, waehrend das gleichnamige Feld
       am HTTP-Endpunkt das DEFIZIT fuehrt. Zwei Wege, ein Name, zwei
       Zahlen; gemessen lagen sie um den Faktor 2,6 auseinander.

    Punkt 3 wird ausdruecklich NICHT durch Umbenennen geloest. Das Thema
    haengt auf jeder bestehenden Anlage an einem virtuellen Eingang, und ein
    stiller Bedeutungswechsel waere schlimmer als die Unklarheit. Stattdessen
    kommen zwei eindeutig benannte Themen daneben: 'bedarf_mm' (dasselbe wie
    bisher 'defizit_mm') und 'dr_mm' (das wirkliche Defizit).
    """
    # M6/M7: auch bei ausgeschaltetem MQTT (dann nur am Broker).
    mqtt_nebenwege_abraeumen(cfg)
    if not int(cfg.get("mqtt_ein") or 0):
        return 0
    p = {}
    plan = abbild.get("plan") or {}
    sperre = abbild.get("sperre") or {}
    fest = abbild.get("nachtplan") or {}
    p["ok"] = int(abbild.get("ok") or 0)
    # Gruppe 2 (0.9.44, Entwurf bw E4, -1-Regel): ohne Verdunstung -1 statt nichts - Loxone liest dann
    # "noch unbekannt" (Status "Rechnung"), nicht einen alten Wert. Die Bilanz liest et0 aus dem Abbild.
    p["et0"] = round(float(abbild["et0"]), 2) if abbild.get("et0") is not None else -1
    # Der Nachtplan geht vor, sobald es einen fuer heute gibt.
    # Geklammert: "or" bindet staerker als der Bedingungsausdruck. Bis
    # 0.9.18 stand hier int(fest.get(...) if fest else ... or 0) - eine
    # vorhandene, aber unvollstaendige nachtplan.json ergab int(None) und
    # damit einen TypeError mitten im Veroeffentlichen. In diesem Takt
    # ging dann gar nichts hinaus.
    if fest:
        durchlaeufe = int(fest.get("durchlaeufe") or 0)
    else:
        durchlaeufe = int(plan.get("durchlaeufe") or 0)
    # Eine Sperre schlaegt auch den eingefrorenen Plan. Steht um 20:00 ein
    # Plan fest und zieht um 23:00 Frost auf, gingen sonst "gesperrt=1"
    # und "giessen=1" gleichzeitig hinaus, und welche der beiden Zahlen
    # der Miniserver befolgt, entscheidet die Verdrahtung.
    if int(sperre.get("aktiv") or 0):
        durchlaeufe = 0
    p["durchlaeufe"] = durchlaeufe
    p["noetige_durchlaeufe"] = int(plan.get("noetige_durchlaeufe") or 0)
    p["reicht"] = int(plan.get("reicht") or 0)
    p["giessen"] = 1 if durchlaeufe > 0 else 0
    p["alter"] = max(0, int(time.time()) - int(abbild.get("ts") or 0))
    # 'ts' und 'zaehler' stehen NEBEN 'alter', nicht an seiner Stelle.
    #
    # 'alter' rechnet richtig, misst hier aber nichts: veroeffentlichen()
    # laeuft unmittelbar hinter rechnen(), und rechnen() setzt abbild['ts']
    # auf die aktuelle Zeit - die Differenz ist immer 0. Gemessen am
    # 06.09.2026 ueber drei Rechengaenge: dreimal 0; dasselbe Abbild zwei
    # Stunden alt ergibt richtig 7200. Ueber MQTT war ein toter Dienst damit
    # von einem gesunden nicht zu unterscheiden, waehrend der HTTP-Weg
    # dieselbe Zahl richtig bildet (er liest das Abbild von der Platte).
    #
    # Das Thema 'alter' haengt auf jeder bestehenden Anlage an einem
    # virtuellen Eingang. Es behaelt deshalb Namen und Bedeutung, und die
    # brauchbare Zahl kommt eindeutig benannt daneben: 'ts' ist der
    # Zeitpunkt des Rechengangs in Unix-Sekunden, 'zaehler' das
    # Lebenszeichen.
    p["ts"] = int(abbild.get("ts") or 0)
    p["zaehler"] = _lauf_zaehler()
    p["gesperrt"] = int(sperre.get("aktiv") or 0)
    # M5: ohne Sperre "-", nie leer.
    p["sperrgrund"] = str(sperre.get("grund") or "") or "-"
    p["plan_fest"] = 1 if fest else 0
    # 'deckt' fehlte auf dem MQTT-Weg, waehrend der HTTP-Weg es seit jeher
    # als DECKT fuehrt. Ein reiner MQTT-Anwender bekam ausgerechnet die
    # Zahl nicht, die eine gedeckelte Ventilzeit sichtbar macht.
    p["deckt"] = int(plan.get("ventilzeit_deckt") or 0)
    # a1 (Verbesserungsbau 30.09.2026): um wie viele Minuten Ventilzeit das
    # Giessfenster den Plan dieser Nacht gekuerzt hat (0 = nicht gekuerzt).
    # Fluechtig wie der ganze Plan (Zeitbezug "heute Nacht"). Der
    # eingefrorene Nachtplan geht vor, eine Sperre setzt 0 - dieselbe
    # Rangfolge wie bei 'durchlaeufe'. Ein Nachtplan aus einer Fassung ohne
    # diese Zahl nimmt die des laufenden Plans.
    if int(sperre.get("aktiv") or 0):
        gekuerzt = 0
    elif fest and "gekuerzt_min" in fest:
        gekuerzt = int(fest.get("gekuerzt_min") or 0)
    else:
        gekuerzt = int(plan.get("fenster_gekuerzt_min") or 0)
    p["gekuerzt_min"] = gekuerzt
    # 0.9.52: die Pause (Befehl pause aus Loxone/MQTT oder Oberflaeche). 'pause_bis' ist das Datum, an dem
    # sie endet ("-" ohne Pause, nie leer) und geht retained hinaus (RETAINED_GLOBAL); 'pausiert' folgt der
    # Uhr und ist fluechtig. Dazu 'ausgelassen': wie viele Zonen heute Nacht wegen knappen Wasservorrats
    # aussetzen (Rangfolge, 0 ohne Zisternenquelle). Eine Sperre setzt 0 - dann giesst ohnehin keine Zone.
    p["pausiert"] = 1 if int(sperre.get("pause") or 0) else 0
    p["pause_bis"] = (str(sperre.get("pause_bis") or "") or "-") if p["pausiert"] else "-"
    if int(sperre.get("aktiv") or 0):
        ausgelassen = 0
    elif fest and isinstance(fest.get("ausgelassen"), list):
        ausgelassen = len(fest["ausgelassen"])
    else:
        ausgelassen = len(((plan.get("zisterne") or {}).get("ausgelassen")) or [])
    p["ausgelassen"] = ausgelassen
    for s, e in (abbild.get("zonen") or {}).items():
        # Der eingefrorene Plan gilt AUCH je Zone.
        #
        # Bis 0.9.21 kam 'durchlaeufe' oben aus 'fest', die Zahlen hier aus
        # 'plan'. Ein neuer Modelllauf um 01:00 aenderte damit die
        # Ventilzeit mitten in der Nacht, obwohl der Plan festgehalten war,
        # und '<zone>/durchlaeufe' widersprach 'durchlaeufe' im selben Takt.
        # Eine Zone, die es beim Einfrieren noch nicht gab, faellt auf den
        # frischen Plan zurueck - sonst bekaeme sie gar keine Ventilzeit.
        jz = {}
        if fest:
            jz = (fest.get("je_zone") or {}).get(s) or {}
        if not jz:
            jz = (plan.get("je_zone") or {}).get(s) or {}
        # '<zone>/ok' geht IMMER hinaus, auch wenn die Zone nicht rechnet.
        #
        # Bis 0.9.21 sprang die Schleife bei 'ok=0' heraus, und die Zone
        # sendete gar nichts. Der virtuelle Eingang behielt seine letzte
        # Ventilzeit, und Loxone goss weiter mit einer Zahl aus einem
        # Rechengang, der seither jedes Mal scheiterte. Die uebrigen
        # Zonenthemen bleiben in diesem Fall bewusst aus - sie behalten
        # ihren Stand, und '<zone>/ok' sagt, was davon zu halten ist.
        p["%s/ok" % s] = 1 if e.get("ok") else 0
        if not e.get("ok"):
            continue
        p["%s/defizit_mm" % s] = round(e["bedarf_mm"], 1)   # unveraendert
        p["%s/bedarf_mm" % s] = round(e["bedarf_mm"], 1)
        p["%s/dr_mm" % s] = round(e["dr"], 1)
        p["%s/fuellstand" % s] = round(e["fuellstand"], 0)
        p["%s/liter" % s] = round(e.get("liter") or 0.0, 0)
        p["%s/minuten" % s] = round(e.get("minuten") or 0.0, 0)
        p["%s/sekunden" % s] = int(jz.get("sekunden_soll") or 0)
        # Eine Sperre schlaegt auch die Zahl JE ZONE.
        #
        # Oben setzt die Sperre 'durchlaeufe' auf 0. Ohne diese Zeile stuende
        # daneben '<zone>/durchlaeufe = 4' - dieselbe Klasse Widerspruch im
        # selben Takt, nur eine Ebene tiefer. Die Ventilzeit
        # ('<zone>/sekunden') bleibt stehen: sie ist ein Sollwert, kein
        # Befehl, und Tv1..Tv8 sollen nicht bei jedem Frost auf 0 fallen.
        p["%s/durchlaeufe" % s] = 0 if int(sperre.get("aktiv") or 0)             else int(jz.get("durchlaeufe") or 0)
        # Gruppe 2 (0.9.44, Entwurf bw E5): immer, 0 ohne Rueckmeldung (wie HTTP, wie die Bilanz rechnet) -
        # "heute nichts zurueckgemeldet" ist ein Wert. Dazu "gemessen" (E7): Becherprobe gemacht.
        p["%s/gegossen_mm" % s] = round(float(e.get("gegossen_mm") or 0.0), 1)
        p["%s/gemessen" % s] = 1 if e.get("rate_gemessen") else 0
    behalten = set(RETAINED_GLOBAL)
    for s in (abbild.get("zonen") or {}):
        for f in RETAINED_ZONE:
            behalten.add("%s/%s" % (s, f))
    praefix = str(cfg.get("mqtt_topic") or "bewaesserung")
    # 'behalten' ist seit 0.9.34 leer (RETAINED_GLOBAL, RETAINED_ZONE).
    praefix_haus_melden(praefix)   # 0.9.63: im gemeinsamen Bereich? melden, nicht anhalten
    json_schreiben(os.path.join(DATADIR, "haus_bereiche.json"),   # 0.9.63: Liste fuer den Reiter Test
                   {"haus_bereiche": list(_haus_bereiche().HB_BEREICHE)})
    # Die Altwerte frueherer Fassungen ('ok', '<zone>/ok', 'sperrgrund',
    # seit 0.9.34 auch die Planwerte) einmal abraeumen - am Broker mit Nachlesen; geht das nicht,
    # hoechstens einmal je Stunde im selben Zug ueber den UDP-Eingang (M4, siehe
    # mqtt_altlast_abraeumen()).
    abr = mqtt_altlast_abraeumen(praefix, list((abbild.get("zonen") or {}).keys()))
    bericht: dict = {}
    n = mqtt_senden(p, praefix, behalten, abr, bericht)
    return n


# --------------------------------------------------------------- Betrieb

def _themen_sammeln(sammler, zonenliste: list, zuordnung: dict | None = None) -> set:
    """Alle Themen, die der Dienst abonnieren muss.

    Vier Quellen: die Messgroessen aus dem Reiter Quellen, das Feuchtethema
    je Zone, das Rueckmeldethema je Zone - und seit 0.9.11 das **Horchthema**.

    Das Horchthema loest ein Henne-Ei-Problem: der Vorschlag aus dem Broker
    kann nur zeigen, was der Dienst empfangen hat, und empfangen kann er nur,
    was er abonniert hat. Bis 0.9.10 musste man dafuer erst eine Groesse von
    Hand auf MQTT stellen - also genau die Zuordnung vornehmen, die der
    Vorschlag ersparen soll. Jetzt genuegt das Thema an einer Stelle.
    """
    themen = set(sammler.mqtt_themen())
    horch = str((zuordnung or {}).get("mqtt_thema") or "").strip()
    if horch:
        themen.add(horch)
    for z in zonenliste:
        for feld in ("feuchte_thema", "giess_thema"):
            t = str(z.get(feld) or "").strip()
            if t:
                themen.add(t)
    return themen


def _stand_der_dateien() -> tuple:
    """Zeitstempel der Dateien, die die Abonnements bestimmen.

    Bis 0.9.6 las der Dienst die Quellenzuordnung genau einmal beim Start.
    Wer im Reiter Quellen ein Thema aenderte oder eine Zone mit Feuchtethema
    anlegte, aenderte damit gar nichts - bis jemand den Dienst neu startete.
    Gesagt hat das niemand; die Meldung lautete schlicht 'gespeichert'.
    """
    aus = []
    for p in (DATEI_QUELLEN, DATEI_ZONEN):
        try:
            aus.append(os.path.getmtime(p))
        except OSError:
            aus.append(0.0)
    return tuple(aus)


def rechnen_marke_nehmen() -> bool:
    """Liegt eine Marke "sofort rechnen" (0.9.52)? Dann wegnehmen, protokollieren, True."""
    if not os.path.exists(DATEI_RECHNEN_JETZT):
        return False
    m = _still_lesen(DATEI_RECHNEN_JETZT)
    try:
        os.remove(DATEI_RECHNEN_JETZT)
    except OSError as f:
        # Ohne Wegnehmen rechnete jeder Takt sofort - dann lieber gar nicht.
        _LOG.warning("Marke 'sofort rechnen' liess sich nicht wegnehmen (%s) - sie wird uebergangen.", f)
        return False
    _LOG.info("Befehl 'sofort rechnen' (%s, %s) - es wird jetzt gerechnet.",
              str(m.get("quelle") or "?")[:20], str(m.get("anlass") or "rechnen")[:20])
    return True


def hand_auftraege_holen() -> list:
    """Die Befehle "Ventil oeffnen" aus ventil_hand/ (0.9.52; schreibt bw_ventil_befehl() in bw_lib.php).

    Jede Datei wird gelesen und SOFORT weggenommen - ein Befehl wird nie zweimal
    ausgefuehrt, auch nicht nach einem Neustart. Laesst sie sich nicht wegnehmen,
    wird sie nicht ausgefuehrt. Hoechstens zehn je Aufruf.
    """
    try:
        namen = sorted(n for n in os.listdir(ORDNER_HAND) if n.endswith(".json"))
    except OSError:
        return []
    aus = []
    for n in namen[:10]:
        pfad = os.path.join(ORDNER_HAND, n)
        d = _still_lesen(pfad)
        try:
            os.remove(pfad)
        except OSError as f:
            _LOG.warning("Ventilbefehl %s liess sich nicht wegnehmen (%s) - er wird nicht ausgefuehrt.", n, f)
            continue
        if isinstance(d, dict) and d:
            aus.append(d)
    return aus


class Dienst:
    def __init__(self) -> None:
        self.laeuft = True
        self.themen: set = set()
        self.themen_neu = False
        # Merker fuer eine vom Broker ABGELEHNTE Anmeldung (CONNACK != 0).
        # Er steht hier und nicht erst vor dem Verbindungsaufbau, damit der
        # Auffangzweig ihn auch dann lesen kann, wenn schon das Anlegen des
        # Klienten scheitert.
        self.abgewiesen = False
        # Gardena-1: der GARDENA-Lauf (VentilFaden), gestartet in laufen().
        self.faden = None
        self.beginn = time.monotonic()

    def anhalten(self, *_a) -> None:
        self.laeuft = False
        if self.faden is not None:
            self.faden.halt.set()     # das Ventil schliesst, auch wenn der Hauptlauf gerade wartet

    async def laufen(self) -> int:
        # C4/C5 (Durchgang 30.09.2026): die Konfiguration wird erst IM try
        # gelesen. Bis 0.9.34 stand hier config() und weiter unten der Takt
        # vor dem try - ein unlesbarer Takt beendete den Dienst beim Start,
        # und der Waechter startete ihn jede Minute neu.
        cfg = None
        cfg_gut = None      # die letzte brauchbare - fuer ok=0 ueber MQTT
        konfig_kaputt = False
        vor = vorlagen()
        zuordnung = json_lesen(DATEI_QUELLEN)
        sammler = quellen.Sammler(zuordnung, vor)
        # Den Tagesverlauf vom letzten Lauf uebernehmen. Ohne das verloere
        # ein Neustart um die Mittagszeit den Tagestiefstwert der Nacht -
        # und Tmin waere dann die Mittagstemperatur.
        sammler.tag_laden(json_lesen(DATEI_EXTREME))
        if sammler.tag.get("datum"):
            _LOG.info("Tagesverlauf uebernommen: %s, %d Groessen",
                      sammler.tag["datum"], len(sammler.tag.get("werte") or {}))
        self.themen = _themen_sammeln(sammler, zonen(), zuordnung)
        self.themen_neu = True
        # Der Horcher wird IMMER gestartet, auch wenn beim Start kein Thema
        # dasteht.
        #
        # Bis 0.9.21 stand hier "if self.themen:". mqtt_horchen() hat genau
        # eine Aufrufstelle - diese. Wer den Dienst laufen liess und danach
        # im Reiter Quellen seine Station eintrug, bekam die Protokollzeile
        # "Zuordnung geaendert: n Themen, wird neu abonniert" und trotzdem
        # nie einen Wert, weil der Horcher nie anlief. Er wartet jetzt auf
        # Themen, statt sie vorauszusetzen.
        _LOG.info("MQTT-Themen beim Start: %d", len(self.themen))
        asyncio.ensure_future(self.mqtt_horchen(sammler))
        # Gardena-1: der GARDENA-Lauf. Ohne die Einstellung tut er nichts.
        self.faden = VentilFaden()
        self.faden.start()

        letzte_rechnung = 0.0
        stand = _stand_der_dateien()
        takt = 300          # bis eine Konfiguration gelesen ist
        while self.laeuft:
            try:
                try:
                    cfg = config_streng()
                except KonfigKaputt as k:
                    text = ("Konfiguration unbrauchbar: %s. Es wird nicht gerechnet; "
                            "der letzte gute Plan bleibt stehen, ok=0. Abhilfe: die "
                            "Plugin-Oberflaeche oeffnen und speichern." % k)
                    stoerung_melden(text)
                    konfig_kaputt = True
                    with Rechensperre(0.0) as frei:
                        if frei:
                            plan_halten("Konfiguration unbrauchbar: %s" % k)
                            zustand_stoerung("Konfiguration unbrauchbar: %s" % k)
                    if cfg_gut is not None:
                        try:
                            stoerung_veroeffentlichen(cfg_gut)
                        except Exception as f2:  # noqa: BLE001
                            _LOG.warning("Stoerungsmeldung nicht absetzbar: %s", f2)
                    raise _Uebersprungen()
                if konfig_kaputt:
                    konfig_kaputt = False
                    letzte_rechnung = 0.0
                    _LOG.info("Die Konfiguration ist wieder brauchbar - es wird "
                              "sofort gerechnet.")
                cfg_gut = cfg
                # Der Takt wird in JEDEM Durchgang neu gebildet.
                #
                # Bis 0.9.21 stand die Zeile vor der Schleife. 'cfg' wurde
                # zwar jedes Mal neu gelesen, 'takt' nie - wer den Takt in
                # der Oberflaeche aenderte, wartete bis zum naechsten
                # Dienstneustart weiter mit dem alten Wert, ohne Hinweis.
                takt = max(60, min(3600, int(cfg.get("takt") or 300)))
                jetzt = time.time()
                # 0.9.52: Marke "sofort rechnen" (Befehl rechnen oder pause ueber die Befehlsbruecke,
                # Knopf "Pausieren" der Oberflaeche). Sie wird weggenommen, bevor gerechnet wird - ein
                # zweiter Befehl waehrend des Rechengangs legt eine neue und rechnet danach noch einmal.
                if rechnen_marke_nehmen():
                    letzte_rechnung = 0.0

                # Hat jemand in der Oberflaeche etwas geaendert? Dann die
                # Zuordnung neu lesen und gegebenenfalls neu abonnieren -
                # ohne Neustart des Dienstes.
                stand_jetzt = _stand_der_dateien()
                if stand_jetzt != stand:
                    stand = stand_jetzt
                    zuordnung = json_lesen(DATEI_QUELLEN)
                    # Der Tagesspeicher gehoert zur ALTEN Zuordnung: Weg,
                    # Pfad und Einheit stehen nicht darin. Wer mittags von
                    # HTTP (metrisch) auf MQTT (imperial) umstellt, fuehrte
                    # sonst Kleinst-, Groesst- und Summenwert desselben
                    # Tages aus zwei Einheiten fort.
                    if ((zuordnung or {}).get("felder") or {}) != sammler.felder:
                        sammler.tag = {"datum": "", "werte": {}}
                        _LOG.info("Zuordnung geaendert - der Tagesverlauf "
                                  "beginnt neu.")
                    sammler.felder = (zuordnung or {}).get("felder") or {}
                    sammler.http_url = str((zuordnung or {}).get("http_url") or "")
                    neue = _themen_sammeln(sammler, zonen(), zuordnung)
                    if neue != self.themen:
                        self.themen = neue
                        self.themen_neu = True
                        _LOG.info("Zuordnung geaendert: %d Themen, wird neu abonniert",
                                  len(neue))
                    else:
                        _LOG.info("Zuordnung neu gelesen (Themen unveraendert).")
                    letzte_rechnung = 0.0      # sofort neu rechnen

                if not 0 <= jetzt - letzte_rechnung < max(600, takt):     # auch nach einer zurueckgestellten Uhr
                    # Der ganze Rechengang steht unter einer Sperre.
                    #
                    # json_schreiben() ist unteilbar - eine halbe Datei kann
                    # nicht entstehen. Ein VERLORENES Schreiben schon: der
                    # Dienst und "Jetzt rechnen" lesen denselben Verlauf,
                    # beide schreiben, und die Gieß-Rueckmeldung des einen
                    # ist fort. Ohne Warten: bekommt die Schleife die Sperre
                    # nicht, hat der Anwender gerade selbst rechnen lassen -
                    # dann ist der Stand frisch, und der naechste Takt kommt.
                    with Rechensperre(0.0) as frei:
                        if not frei:
                            _LOG.info("Ein anderer Lauf rechnet gerade - "
                                      "dieser Takt wird ausgelassen.")
                            letzte_rechnung = jetzt
                            raise _Uebersprungen()
                        abbild = rechnen(cfg, sammler)
                        ausfall = quelle_ausgefallen(abbild, cfg)
                        if ausfall:
                            # M1: nicht dieser Plan, sondern der letzte gute;
                            # hinaus gehen nur ok=0, ts und zaehler.
                            plan_halten(ausfall, abbild)
                            zustand_stoerung(ausfall)
                            try:
                                stoerung_veroeffentlichen(cfg)
                            except Exception as f2:  # noqa: BLE001
                                _LOG.warning("Stoerungsmeldung nicht absetzbar: %s", f2)
                            stationslage_protokollieren(abbild)
                            stoerung_melden("%s - es gilt weiter der letzte gute "
                                            "Plan, ok=0." % ausfall)
                            letzte_rechnung = jetzt
                            raise _Uebersprungen()
                        json_schreiben(DATEI_ABBILD, abbild)
                        zustand_schreiben({
                            "ok": abbild["ok"], "ts": abbild["ts"],
                            "et0": abbild.get("et0"),
                            "durchlaeufe": (abbild.get("plan") or {}).get("durchlaeufe", 0),
                            "gesperrt": (abbild.get("sperre") or {}).get("aktiv", 0),
                            "fehler": abbild.get("et0_fehler") or abbild.get("online_fehler") or ""})
                        n = veroeffentlichen(abbild, cfg)
                        meldungen_pruefen(abbild, cfg, time.monotonic() - self.beginn)
                        # 0.9.49: erst hier, also nie aus einem Rechengang mit
                        # ausgefallener Quelle, und nicht aus --einmal.
                        sp_a = abbild.get("sperre") or {}
                        # 0.9.52: dazu der knappe Wasservorrat (Zonen ausgelassen), nur ohne Sperre.
                        zi_a = (abbild.get("plan") or {}).get("zisterne") or {}
                        # In der Pause wird ohnehin nicht gegossen - dann sagt die Wettersperre nichts an.
                        pause_a = int(sp_a.get("pause") or 0)
                        ansage_ereignis("sperre", {"nacht": abbild.get("datum"),
                                                   "frost": 0 if pause_a else sp_a.get("frost"),
                                                   "wind": 0 if pause_a else sp_a.get("wind"),
                                                   "zisterne": 1 if (zi_a.get("ausgelassen")
                                                                     and not sp_a.get("aktiv")) else 0,
                                                   # 0.9.53: nur gekuerzt -> eigener Satz
                                                   "zisterne_gekuerzt": 1 if (zi_a.get("gekuerzt")
                                                                              and not zi_a.get("ausgelassen")
                                                                              and not sp_a.get("aktiv")) else 0,
                                                   "zisterne_zonen": len(zi_a.get("ausgelassen") or [])
                                                   or len(zi_a.get("gekuerzt") or [])},
                                        cfg)
                        # Unabhaengig von 'melden_ein' und genau einmal
                        # je Tag - siehe die Funktion selbst.
                        stationslage_protokollieren(abbild)
                        sp = abbild.get("sperre") or {}
                        _LOG.info("Gerechnet: ET0 %s mm (%s), %d Durchlaeufe, "
                                  "%d Themen gesendet%s",
                                  ("%.2f" % abbild["et0"]) if abbild.get("et0") is not None else "-",
                                  abbild.get("et0_quelle"),
                                  (abbild.get("plan") or {}).get("durchlaeufe", 0), n,
                                  (" - GESPERRT (%s)" % sp.get("grund")) if sp.get("aktiv") else "")
                        letzte_rechnung = jetzt
            except _Uebersprungen:
                pass
            except Exception as f:
                # exc_info: ein KeyError erschien bis 0.9.21 als eine einzige
                # Zeile mit einem Schluesselnamen - ohne Typ, ohne
                # Rueckverfolgung, ohne Zeilennummer.
                _LOG.error("Rechengang fehlgeschlagen: %s", f, exc_info=True)
                zustand_stoerung(f)
                # M1/C4: auch das Abbild sagt ok=0; der Plan darin bleibt.
                try:
                    with Rechensperre(0.0) as frei:
                        if frei:
                            plan_halten("Rechengang fehlgeschlagen: %s" % f)
                except Exception as f3:  # noqa: BLE001
                    _LOG.warning("Abbild nicht auf ok=0 gestellt: %s", f3)
                # ... und die Stoerung geht auch nach aussen - mit der
                # letzten brauchbaren Konfiguration (C5).
                try:
                    if cfg_gut is not None:
                        stoerung_veroeffentlichen(cfg_gut)
                except Exception as f2:
                    _LOG.warning("Stoerungsmeldung nicht absetzbar: %s", f2)
            # Gruppe 2 (0.9.44, Entwurf bw E1): das Lebenszeichen in JEDEM Takt - auch nach einem
            # ausgelassenen oder gescheiterten Rechengang (mit der letzten brauchbaren Konfiguration).
            lebenszeichen_senden(cfg_gut)
            for i in range(takt * 2):
                if not self.laeuft:
                    break
                if i % 120 == 0:
                    ansage_nachholen()
                glocke_uebernehmen()
                # 0.9.52: eine Marke "sofort rechnen" beendet das Warten.
                if os.path.exists(DATEI_RECHNEN_JETZT):
                    break
                await asyncio.sleep(0.5)
        return 0

    async def mqtt_horchen(self, sammler: quellen.Sammler) -> None:
        """Auf den Broker horchen - wenn das Paket da ist.

        paho-mqtt ist FREIWILLIG. Fehlt es, laeuft alles Uebrige weiter; nur
        die MQTT-Quellen bleiben leer, und das steht dann auch im Reiter Test.
        """
        try:
            import paho.mqtt.client as mqtt
        except ImportError:
            _LOG.info("Paket paho-mqtt fehlt - MQTT-Quellen bleiben leer. "
                      "Alles Uebrige laeuft weiter.")
            return
        g = mqtt_gateway()
        broker = g.get("broker") or "localhost"
        if broker in ("localhost", ""):
            broker = "127.0.0.1"
        warte = 60
        while self.laeuft:
            try:
                # Fassungsfest: paho-mqtt ab 2.0 verlangt die Angabe der
                # Rueckruf-Schnittstelle und wirft sonst einen ValueError,
                # der unten als "Broker nicht erreichbar" erschiene - eine
                # Meldung, die auf Netz und Anmeldung zeigt, waehrend das
                # Paket gemeint ist. postinstall.sh pinnt nichts.
                # Die Fassung wird abgetastet, nicht angenommen: paho-mqtt 2.x schreibt
                # bei VERSION1 eine DeprecationWarning in JEDES Protokoll (am Geraet an
                # 2.1.0 gemessen, 06.09.2026), paho 1.x kennt die Aufzaehlung gar nicht.
                try:
                    c = mqtt.Client(mqtt.CallbackAPIVersion.VERSION2)
                except (AttributeError, TypeError):
                    try:
                        c = mqtt.Client(mqtt.CallbackAPIVersion.VERSION1)
                    except (AttributeError, TypeError):
                        c = mqtt.Client()
                if g.get("user"):
                    c.username_pw_set(str(g["user"]), str(g.get("pw") or ""))

                def bei_verbindung(client, _u=None, _flags=None, rc=0, *_a):
                    # Der Rueckgabecode wird GELESEN. Bis 0.9.18 fiel er in
                    # *_a, und ein Broker, der die Anmeldung mit CONNACK 5
                    # abweist, erzeugte dieselbe Zeile "Mit dem Broker
                    # verbunden" wie ein gelungener Anlauf. Es kam nie eine
                    # Nachricht an, und das Protokoll sagte das Gegenteil.
                    # "laeuft" ist nicht "angemeldet".
                    code = int(getattr(rc, "value", rc) or 0)
                    if code != 0:
                        _LOG.error("Der Broker hat die Verbindung abgelehnt "
                                   "(CONNACK %d: %s). Es wird NICHTS "
                                   "abonniert.", code,
                                   CONNACK_TEXT.get(code, "unbekannter Grund"))
                        try:
                            client.disconnect()
                        except Exception:
                            pass
                        # Merker statt 'return'.
                        #
                        # Bis 0.9.21 kehrte der Rueckruf hier einfach zurueck.
                        # Eine Ausnahme flog dabei nicht, die innere Schleife
                        # lief weiter in ihrem sleep(1), und der aeussere
                        # Wiederversuch griff nie: nach EINER abgelehnten
                        # Anmeldung blieb der Dienst bis zum Neustart stumm.
                        # An dieser Anlage ist der Fall erreichbar - der
                        # Broker laeuft mit allow_anonymous false und weist
                        # ein falsches Kennwort mit CONNACK 5 ab.
                        self.abgewiesen = True
                        return
                    for t in sorted(self.themen):
                        client.subscribe(t)
                    self.themen_neu = False
                    _LOG.info("Mit dem Broker verbunden, %d Themen abonniert",
                              len(self.themen))

                def bei_nachricht(_c, _u, msg):
                    sammler.mqtt_setzen(msg.topic,
                                        msg.payload.decode("utf-8", "replace"))

                abonniert = set(self.themen)
                self.abgewiesen = False
                c.on_connect = bei_verbindung
                c.on_message = bei_nachricht
                c.connect(broker, int(g.get("brokerport") or 1883), 60)
                c.loop_start()
                while self.laeuft and not self.abgewiesen:
                    await asyncio.sleep(1)
                    if self.themen_neu:
                        # Weggefallene Themen abbestellen: ein entferntes
                        # Thema blieb sonst abonniert und schrieb bis zum
                        # Neustart weiter frische Zeitstempel in den
                        # Sammler.
                        for t in sorted(abonniert - self.themen):
                            try:
                                c.unsubscribe(t)
                            except Exception:
                                pass
                            sammler.mqtt.pop(t, None)
                        abonniert = set(self.themen)
                        # Nachtraeglich abonnieren statt die Verbindung
                        # abzureissen - ein Broker-Neuaufbau kostet die
                        # bereits empfangenen retained-Werte.
                        for t in sorted(self.themen):
                            c.subscribe(t)
                        self.themen_neu = False
                        _LOG.info("Abonnement erneuert: %d Themen", len(self.themen))
                c.loop_stop()
                c.disconnect()
            except Exception as f:
                # Die Meldung nennt, OB eine Anmeldung mitging - sonst sucht
                # man bei einer abgelehnten Anmeldung im Netz.
                _LOG.warning("Broker %s:%s nicht erreichbar (%s: %s) - "
                             "Anmeldung %s, neuer Versuch in %d s",
                             broker, g.get("brokerport"), type(f).__name__, f,
                             ("als '%s'" % g["user"]) if g.get("user") else "ohne Benutzer",
                             warte)
            # Nachfassen erst nach einer Minute, dann immer seltener,
            # hoechstens alle fuenf Minuten (Hausstandard).
            #
            # Bis 0.9.21 waren es fest 30 s. Zusammen mit dem Merker oben
            # waere daraus bei falschem Kennwort eine Protokollzeile alle
            # 30 Sekunden geworden - rund 2 900 Zeilen in der Nacht, bei
            # einer Rotationsmarke von 512 000 Byte. Der Ausfall haette das
            # ganze uebrige Protokoll aus der Datei gerollt.
            if self.abgewiesen:
                _LOG.warning("Anmeldung am Broker abgelehnt - neuer Versuch "
                             "in %d s.", warte)
            for _ in range(warte * 2):
                if not self.laeuft:
                    return
                await asyncio.sleep(0.5)
            warte = min(300, warte * 2)


def einmal() -> int:
    # C4 (Durchgang 30.09.2026): nie mit Werksvorgaben rechnen.
    try:
        cfg = config_streng()
    except KonfigKaputt as k:
        with Rechensperre(20.0):
            plan_halten("Konfiguration unbrauchbar: %s" % k)
        print("Die Konfiguration taugt nicht zum Rechnen (%s). Es wurde nichts "
              "gerechnet und nichts gesendet; der letzte gute Plan bleibt stehen, "
              "ok=0. Bitte die Plugin-Oberflaeche oeffnen und speichern." % k)
        return 1
    zuordnung = json_lesen(DATEI_QUELLEN)
    s = quellen.Sammler(zuordnung, vorlagen())
    # Den Tagesverlauf des laufenden Dienstes uebernehmen.
    #
    # Bis 0.9.6 legte "Jetzt rechnen" einen frischen Sammler an, dessen
    # MQTT-Speicher naturgemaess leer ist - der laufende Dienst haelt seine
    # empfangenen Werte im eigenen Prozess. Der Knopf ersetzte damit ein
    # Ergebnis aus Stationswerten durch ein reines Modellergebnis und stellte
    # ausgerechnet die Spalte "Zuletzt von" auf "Open-Meteo" um. Also genau
    # die Anzeige, an der man ablesen soll, ob die eigene Zuordnung greift.
    #
    # Vollstaendig loesen laesst sich das nicht - die letzten Nutzlasten
    # liegen im anderen Prozess. Die Tagesextremwerte aber liegen auf der
    # Platte, und sie sind es, aus denen Tmin und Tmax entstehen.
    s.tag_laden(json_lesen(DATEI_EXTREME))
    # Dieselbe Einstellung wie im Dienst - sonst rechnete "Jetzt rechnen"
    # mit einer anderen Altersgrenze als der Takt daneben.
    s.hoechstalter = float(cfg.get("hoechstalter") or 3600)
    # "Jetzt rechnen" WARTET auf die Sperre, es laesst nicht aus: der
    # Anwender hat gerade gedrueckt und will ein Ergebnis sehen. Zwanzig
    # Sekunden reichen fuer einen Rechengang der Dienstschleife; danach
    # wird ohne Sperre gerechnet und gesagt, dass zwei Laeufe zugleich
    # geschrieben haben koennten.
    with Rechensperre(20.0) as frei:
        if not frei:
            print("Hinweis: der Dienst rechnet gerade selbst. Es wird "
                  "trotzdem gerechnet - der Verlauf koennte dabei einen "
                  "Eintrag verlieren.")
        a = rechnen(cfg, s)
        ausfall = quelle_ausgefallen(a, cfg)
        if ausfall:
            # M1: derselbe Weg wie in der Dienstschleife.
            plan_halten(ausfall, a)
            zustand_stoerung(ausfall)
            stationslage_protokollieren(a)
            n = stoerung_veroeffentlichen(cfg)
            print("%s. Es gilt weiter der letzte gute Plan, ok=0; %d Themen "
                  "(ok, ts, zaehler) ueber MQTT gesendet." % (ausfall, n))
            return 1
        json_schreiben(DATEI_ABBILD, a)
        zustand_schreiben({"ok": a["ok"], "ts": a["ts"], "et0": a.get("et0"),
                           "durchlaeufe": (a.get("plan") or {}).get("durchlaeufe", 0),
                           "fehler": a.get("et0_fehler") or ""})
        stationslage_protokollieren(a)
        n = veroeffentlichen(a, cfg)
    plan = a.get("plan") or {}
    print("ET0 heute: %s mm (%s, %s)" % (
        ("%.2f" % a["et0"]) if a.get("et0") is not None else "-",
        a.get("et0_quelle"), a.get("et0_guete")))
    print("Plan: %d von %d noetigen Durchlaeufen%s"
          % (plan.get("durchlaeufe", 0), plan.get("noetige_durchlaeufe", 0),
             "" if plan.get("reicht") else "  -- die Anlage kann den Bedarf nicht decken"))
    for s2, e in (a.get("zonen") or {}).items():
        if e.get("ok"):
            print("  %-16s Defizit %5.1f mm, Fuellstand %3.0f %%, Bedarf %5.1f mm"
                  % (s2, e["dr"], e["fuellstand"], e["bedarf_mm"]))
    sp = a.get("sperre") or {}
    if sp.get("aktiv"):
        print("GESPERRT: %s - heute Nacht wird nicht gegossen." % sp.get("grund"))
    if a.get("nachgetragen"):
        print("Verlauf ergaenzt: %s" % ", ".join(a["nachgetragen"]))
    if a.get("gegossen"):
        print("Rueckmeldung aus Loxone: %s"
              % ", ".join("%s %.1f mm" % (k, v) for k, v in sorted(a["gegossen"].items())))
    print("%d Themen ueber MQTT gesendet." % n)
    return 0 if a["ok"] else 1


def anlage_text() -> str:
    """Warum dieser Aufruf die Anlage nicht anfasst - fuer main() und den
    Selbsttest (siehe _anlage())."""
    if not HOME:
        return ("Es wurde kein LoxBerry-Wurzelverzeichnis gefunden: LBHOMEDIR traegt "
                "kein config/plugins und data/plugins, und oberhalb von %s traegt kein "
                "Verzeichnis config/plugins, data/plugins und config/system/general.json. "
                "Es wurde nichts angelegt, nichts gerechnet und nichts gesendet." % HIER)
    return ("Diese Datei liegt nicht in der Installation unter %s (ausgepacktes Archiv "
            "oder Pruefordner). Damit nichts in die Anlage kommt, wurde nichts angelegt, "
            "nichts gerechnet und nichts gesendet. Abhilfe: aus "
            "<LoxBerry-Wurzel>/bin/plugins/<ordner> aufrufen oder LBHOMEDIR und "
            "LBPPLUGINDIR ausdruecklich setzen." % HOME)


def _selbsttest_anlage() -> list:
    """Die Zeilen des Selbsttests, die Ordner anlegen und die Anlage lesen -
    nur, wenn dieser Aufruf die Anlage anfassen darf (_anlage())."""
    z: list[tuple[int, str]] = []
    for name, p in (("Konfiguration", CONFIGDIR), ("Daten", DATADIR), ("Log", LOGDIR)):
        os.makedirs(p, exist_ok=True)
        z.append((1 if os.access(p, os.W_OK) else 0,
                  "Ordner %s beschreibbar: %s" % (name, p)))
    c = config()
    hat_ort = abs(float(c["breite"])) > 0.001 or abs(float(c["laenge"])) > 0.001
    z.append((1 if hat_ort else 0,
              ("Standort: %.4f, %.4f" % (c["breite"], c["laenge"])) if hat_ort
              else "Kein Standort eingetragen - ohne ihn gibt es keine Strahlung "
                   "und keine Vorhersage."))
    zl = zonen()
    z.append((1 if zl else 0, "%d Zonen eingerichtet" % len(zl) if zl
              else "Noch keine Zone eingerichtet."))
    ohne_messung = [x.get("name") for x in zl if not x.get("rate_gemessen")]
    if ohne_messung:
        z.append((-1, "Niederschlagsrate noch nicht gemessen: %s. Liter und "
                      "Minuten sind dort geschaetzt." % ", ".join(map(str, ohne_messung))))
    g = mqtt_gateway()
    if not g.get("gefunden"):
        z.append((0, "Kein MQTT-Abschnitt in der general.json gefunden."))
    elif not g.get("autostart"):
        z.append((0, "MQTT-Gateway nicht auf Autostart - unter System, "
                     "MQTT Gateway einschalten."))
    else:
        z.append((1, "MQTT-Gateway auf Autostart, UDP-Eingang %d" % g["udpport"]))
        z.append((1, "Broker %s:%d, Anmeldung %s"
                  % (g.get("broker") or "127.0.0.1", g.get("brokerport") or 1883,
                     ("als '%s'" % g["user"]) if g.get("user")
                     else "ohne Benutzer (Broker muss anonym zulassen)")))
    a = json_lesen(DATEI_ABBILD)
    z.append((1 if a.get("ts") else -1,
              "Letzte Rechnung: %s" % datetime.datetime.fromtimestamp(
                  a["ts"]).strftime("%d.%m.%Y %H:%M") if a.get("ts")
              else "Noch nie gerechnet - 'Jetzt rechnen' im Reiter Test."))
    return z


def selbsttest() -> int:
    z: list[tuple[int, str]] = []
    z.append((1, "Python %s" % sys.version.split()[0]))
    # Welcher Interpreter laeuft hier eigentlich? Das ist die Frage, die man
    # sich stellt, wenn paho-mqtt 'fehlt', obwohl es installiert wurde: es
    # liegt dann in der virtuellen Umgebung, waehrend der Dienst mit dem
    # System-Python laeuft.
    in_venv = "/venv/" in sys.executable
    z.append((1, "Interpreter: %s (%s)" % (
        sys.executable,
        "virtuelle Umgebung" if in_venv
        else "System-Python - paho-mqtt muesste dann systemweit installiert sein")))
    try:
        import paho.mqtt.client  # noqa: F401
        z.append((1, "Paket paho-mqtt geladen (MQTT-Quellen moeglich)"))
    except ImportError:
        z.append((-1, "Paket paho-mqtt fehlt - nur Online- und HTTP-Quellen. "
                      "Alles Uebrige laeuft weiter." + ("" if in_venv else
                      " Achtung: dieser Lauf benutzt den System-Python. Wurde das "
                      "Paket in die virtuelle Umgebung installiert, sieht er es "
                      "nicht.")))
    if ANLAGE:
        z.extend(_selbsttest_anlage())
    else:
        # Archivmodus: die Zeilen, die Ordner anlegen und die Anlage lesen,
        # entfallen - bis 0.9.32 legte schon dieser Selbsttest config/,
        # data/ und log/plugins/<archivname> in der Anlage an (in WSL
        # gemessen, Pruefung-Bewaesserung-0.9.33, Fall Y2a). Die
        # Rechenkerne unten laufen trotzdem.
        z.append((0, anlage_text()))

    print("Selbsttest der Bewaesserung")
    fehlt = 0
    for stand, text in z:
        print({1: "[OK]   ", 0: "[FEHL] ", -1: "[INFO] "}[stand] + text)
        fehlt += 1 if stand == 0 else 0
    print()
    for name, modul in (("Verdunstung nach FAO-56", fao56),
                        ("Giessplan", giessplan),
                        ("Messwertbezug", quellen)):
        print("%s:" % name)
        for ok, text in modul.selbstpruefung():
            print(("  [OK]   " if ok else "  [FEHL] ") + text)
            fehlt += 0 if ok else 1
    # 0.9.50: die Tabellenwerte der Saisonkulturen in pflanzen.json, gegen FAO-56 Tabelle 11, 12 und 22.
    print("Pflanzenliste (FAO-56):")
    _bep = pflanzen().get("bepflanzung") or {}
    _lesbar = [k for k, v in _bep.items() if isinstance(v, dict) and "phasen" in v and fao56.phasen_lesen(v["phasen"])]
    for _ok, _text in (
            (sorted(_lesbar) == ["gemuese_klein", "kohl", "moehren", "tomate"],
             "Vier Saisonkulturen tragen lesbare Phasen"),
            ((_bep.get("moehren") or {}).get("phasen", {}).get("tage") == [30, 40, 60, 20]
             and (_bep.get("moehren") or {}).get("p") == 0.35,
             "Moehren: Tab. 11 Feb/Mar 30/40/60/20, Tab. 22 p 0,35"),
            ((_bep.get("kohl") or {}).get("phasen", {}).get("tage") == [20, 30, 20, 10]
             and (_bep.get("kohl") or {}).get("p") == 0.45,
             "Kohl: Tab. 11 Crucifers April 20/30/20/10, Tab. 22 p 0,45"),
            (all(((_bep.get(k) or {}).get("phasen", {}).get(s) == w)
                 for k in ("moehren", "kohl") for s, w in (("kc_ini", 0.7), ("kc_mid", 1.05), ("kc_end", 0.95))),
             "Moehren und Kohl: Tab. 12 Small Vegetables 0,7/1,05/0,95")):
        print(("  [OK]   " if _ok else "  [FEHL] ") + _text)
        fehlt += 0 if _ok else 1
    print("Lebenszeichen und Rueckmeldung (Gruppe 2):")
    for ok, text in lebenszeichen_selbstpruefung():
        print(("  [OK]   " if ok else "  [FEHL] ") + text)
        fehlt += 0 if ok else 1
    print("Ansage bei Frost- oder Sturmsperre (0.9.49):")
    for ok, text in ansage_sperre_selbstpruefung():
        print(("  [OK]   " if ok else "  [FEHL] ") + text)
        fehlt += 0 if ok else 1
    print()
    print("Nicht geprueft, weil dafuer echte Hardware noetig ist:")
    print("  - ob die Themen und Pfade zu IHRER Wetterstation passen")
    print("  - ob die Bodenfeuchtesensoren plausible Werte liefern")
    print("  - ob die Niederschlagsrate der Regner stimmt (Becherprobe!)")
    return 1 if fehlt else 0


def konfiguration_vervollstaendigen() -> str:
    """Seit 0.9.56 (Regeln/05): fehlende Vorgaben einmal in die Datei schreiben - beim Dienststart.

    Geschrieben wird ueber bin/bw_vervollstaendigen.php und damit ueber bw_config_vervollstaendigen() in
    bw_lib.php, nicht von hier: ein Schreiber fuer ein Format. Bis 0.9.55 ergaenzten Dienst und Oberflaeche
    fehlende Schluessel nur im Speicher. Die Protokollzeile mit den Namen schreibt bw_lib.php in dieselbe
    Datei; hier steht eine Zeile nur, wenn der Aufruf scheiterte - nie ein Wert. Waehrend einer
    Aktualisierung (Marke) schreibt das PHP-Stueck nichts.
    Rueckgabe: die Ausgabezeile des Skripts oder "" (fuer die Pruefung)."""
    import subprocess  # noqa: PLC0415 - wie melden()
    skript = os.path.join(HIER, "bw_vervollstaendigen.php")
    if not os.path.isfile(skript):
        _LOG.warning("Konfiguration nicht vervollstaendigt: bin/bw_vervollstaendigen.php fehlt.")
        return ""
    umgebung = dict(os.environ, LBHOMEDIR=HOME, LBPPLUGINDIR=ORDNER)
    try:
        r = subprocess.run([_ansage_php(), skript, ORDNER], stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                           env=umgebung, timeout=20, check=False)
    except (OSError, subprocess.SubprocessError) as fehler:
        _LOG.warning("Konfiguration nicht vervollstaendigt: Aufruf von bw_vervollstaendigen.php scheiterte (%s)",
                     type(fehler).__name__)
        return ""
    zeilen = r.stdout.decode("utf-8", "replace").strip().splitlines()
    zeile = zeilen[-1] if zeilen else ""
    if r.returncode != 0 or not zeile.startswith("VERVOLLSTAENDIGEN;"):
        _LOG.warning("Konfiguration nicht vervollstaendigt: Rueckgabe %s, Ausgabe %r", r.returncode, zeile[:200])
    return zeile


def main() -> int:
    # 0.9.49: ein Tippfehler startete bis 0.9.48 den Dauerdienst im Vordergrund, und dienst.sh erkannte ihn nicht als eigenen.
    if len(sys.argv) > 2 or (len(sys.argv) == 2 and sys.argv[1] not in ("--einmal", "--selbsttest", "--mqtt-leeren")):
        sys.stderr.write("Unbekannter Aufruf. Erlaubt: --einmal, --selbsttest oder --mqtt-leeren.\n")
        return 2
    # Der zweite Protokollkanal nur dort, wo die Ausgabe wirklich auf den
    # Bildschirm gehoert. Im Dauerbetrieb leitet dienst.sh die
    # Standardausgabe in dieselbe Datei um - siehe log_einrichten().
    auf_bildschirm = "--selbsttest" in sys.argv or "--einmal" in sys.argv
    # Die Frage "darf dieser Aufruf die Anlage anfassen?" steht VOR allem,
    # was schreibt - auch vor log_einrichten(), das den Protokollordner
    # anlegt (Faelle Y1 bis Y4 in Pruefung-Bewaesserung-0.9.33). Nur der
    # Selbsttest laeuft im Archivmodus weiter, ohne Protokolldatei.
    if not ANLAGE:
        if "--selbsttest" in sys.argv:
            log_einrichten(auf_bildschirm, datei=False)
            return selbsttest()
        sys.stderr.write("FEHLER: " + anlage_text() + "\n")
        return 1
    # --mqtt-leeren kommt aus uninstall/uninstall: VOR log_einrichten(),
    # damit bei der Deinstallation kein Protokoll mehr entsteht.
    if "--mqtt-leeren" in sys.argv:
        return mqtt_leeren()
    log_einrichten(auf_bildschirm)
    if "--selbsttest" in sys.argv:
        return selbsttest()
    if "--einmal" in sys.argv:
        return einmal()
    os.makedirs(DATADIR, exist_ok=True)
    # C1 (Durchgang 30.09.2026): die Sperre VOR der PID-Datei - ein
    # zweiter Dienst schreibt nichts und endet mit Rueckgabe 3.
    if not dienstsperre_nehmen():
        satz = ("Ein anderer Dienst dieses Plugins haelt die Sperre %s - dieser "
                "Start endet, ohne zu rechnen oder zu senden." % DATEI_DIENSTSPERRE)
        _LOG.warning(satz)
        print(satz, file=sys.stderr)
        return 3
    with open(DATEI_PID, "w", encoding="utf-8") as fh:
        fh.write(str(os.getpid()))
    # 0.9.56: fehlende Vorgaben einmal in die Datei, bevor der Dienst die Konfiguration liest (Regeln/05).
    konfiguration_vervollstaendigen()
    d = Dienst()
    signal.signal(signal.SIGTERM, d.anhalten)
    signal.signal(signal.SIGINT, d.anhalten)
    _LOG.info("Dienst gestartet (PID %d).", os.getpid())
    try:
        return asyncio.run(d.laufen())
    finally:
        # Gardena-1: ein offenes GARDENA-Ventil wird vor dem Ende
        # geschlossen (Zeitgrenze 8 s; dienst.sh wartet 10 s).
        if d.faden is not None:
            d.faden.halt.set()
            d.faden.join(9.0)
        glocke_uebernehmen(ende=True)
        _LOG.info("Dienst beendet.")
        # C1: die PID-Datei loescht nur der Dienst, dessen Nummer darin
        # steht - sonst naehme ein endender zweiter Vorgang dem laufenden
        # seine Buchfuehrung.
        try:
            with open(DATEI_PID, "r", encoding="utf-8") as fh:
                eigene = fh.read().strip() == str(os.getpid())
            if eigene:
                os.remove(DATEI_PID)
        except OSError:
            pass


if __name__ == "__main__":
    sys.exit(main())
