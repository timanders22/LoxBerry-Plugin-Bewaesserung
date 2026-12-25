<?php
/**
 * Bewaesserung vorausschauend - gemeinsame Bibliothek
 *
 * Liegt unter webfrontend/html/, weil der Loxone-Endpunkt sie ebenso braucht
 * wie die Oberflaeche. EINE Datei statt zweier Kopien, die auseinanderlaufen.
 *
 * Diese Bibliothek rechnet NICHTS. Gerechnet wird in bin/fao56.py und
 * bin/giessplan.py - dort steht die FAO-56-Rechnung mit ihren Belegen und
 * ihrer Selbstpruefung. Hier wird nur gelesen, geprueft und angezeigt.
 *
 * Praefix 'bw_', weil LBWeb::lbheader() SDK-Globale setzt.
 * Kompatibel mit PHP 7.4 und PHP 8.x (LoxBerry 3.x/4.x).
 */

/* Zeitzone ausdruecklich setzen.
 *
 * Ohne das richtet sich date() nach date.timezone in der php.ini - und die
 * steht auf manchen Systemen auf UTC. Der Python-Dienst schreibt seine
 * Protokollzeilen dagegen in Ortszeit. Beide schreiben in DIESELBE Datei;
 * mit zwei Stunden Versatz nebeneinander ist sie fuer die Fehlersuche
 * wertlos, weil sich die Reihenfolge der Ereignisse nicht mehr ablesen
 * laesst.
 *
 * Genommen wird die Zeitzone des Systems, nicht eine fest eingetragene:
 * wer seinen LoxBerry auf Wien stellt, will Wien - nicht Berlin.
 */
if (!ini_get('date.timezone')) {
    $bw_tz = @trim((string) @file_get_contents('/etc/timezone'));
    if ($bw_tz === '' || @date_default_timezone_set($bw_tz) === false) {
        @date_default_timezone_set('Europe/Berlin');
    }
    unset($bw_tz);
}

if (!function_exists('bw_e')) {
    function bw_e($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
}

/* Gemeinsame Sprachausgabe (Abschrift von Werkzeuge/gemeinsam/sprachausgabe.php, Nr. 36 b; seit 0.9.45 Stamm 1.2.1
 * mit weiteren Ausgabezielen, bw_mit_zielen(), Welle Mehrfach-Ziele). Liegt neben dieser Datei; sie schuetzt sich selbst gegen doppeltes Laden und weist einen
 * direkten Aufruf ueber den Webserver mit 403 ab. */
require_once __DIR__ . '/sprachausgabe.php';
require_once __DIR__ . '/meldung.php';     // Statusmeldungen an SignalBot (seit 0.9.63)
/* Gemeinsames Sicherungsmodul (Abschrift von Werkzeuge/gemeinsam/sicherung.php, seit 0.9.57): "Einstellungen sichern"
 * und "Einstellungen zurueckspielen" wie in allen Linien des Hauses; die Beschreibung dieser Linie steht in
 * bw_sicherung_beschreibung(). Die Abschrift weist einen direkten Aufruf ueber den Webserver mit 403 ab. */
require_once __DIR__ . '/sicherung.php';
require_once __DIR__ . '/schaubild.php';
require_once __DIR__ . '/haus_bereiche.php';     // gemeinsame Bereiche unter haus/ (seit 0.9.63, Regeln/07)


/* Den LoxBerry-Wurzelordner ohne festen Systempfad bestimmen.
 *
 * Vom eigenen Ablageort aufwaerts, bis ein Verzeichnis gefunden ist, das
 * config/plugins, data/plugins UND config/system/general.json traegt. Das
 * trifft die uebliche Installation genauso wie eine an einem anderen Ort -
 * und es trifft auch den Fall, dass das Plugin noch als entpacktes Archiv
 * daliegt (dann findet es nichts und gibt einen Leerstring zurueck, was der
 * Aufrufer ohnehin abfangen muss).
 *
 * general.json ist die entscheidende Bedingung. Bis 0.9.32 genuegten
 * config/plugins und webfrontend - genau diese Ordner hinterlaesst ein
 * Pruefstand auf einem Arbeitsrechner (Regeln/06: am 05.09.2026 hielt eine
 * solche Suche dort C:\ fuer die Wurzel). In WSL gemessen
 * (Pruefung-Bewaesserung-0.9.33, Fall P4a): in einem fremden Baum ohne
 * general.json nahm bw_paths() den Baum als Wurzel.
 *
 * Der Name traegt kein Plugin-Kuerzel und ist deshalb abgesichert: zwei
 * Bibliotheken landen nie im selben Prozess, aber die Pruefung kostet nichts.
 */
if (!function_exists('lb_wurzel_ermitteln')) {
    function lb_wurzel_ermitteln()
    {
        $d = __DIR__;
        for ($i = 0; $i < 8; $i++) {
            if (is_dir($d . '/config/plugins') && is_dir($d . '/data/plugins')
                && is_file($d . '/config/system/general.json')) {
                return $d;
            }
            $eltern = dirname($d);
            if ($eltern === $d) { break; }
            $d = $eltern;
        }
        return '';
    }
}

/* Die Wurzel in der Reihenfolge der Hausregel: erst die Umgebung, dann die
 * Suche - und DANACH NICHTS MEHR. Ein gesetztes LBHOMEDIR gilt seit 0.9.55
 * nur mit config/plugins, data/plugins UND config/system/general.json
 * darunter, wie die Suche (Regeln/06); die Attrappen der Pruefwerkzeuge
 * (Werkzeuge/lb, lb_attrappe, lb_leer, lb_mqtt) tragen alle drei, gemessen
 * 11.11.2026. Bis 0.9.54 wurde general.json dort nicht verlangt, bis 0.9.32
 * genuegte ein beliebiges Verzeichnis. Rueckgabe ''
 * heisst "keine Wurzel". Bauart: LoxBerry-Plugin-Spotpreis-Tibber-0.9.19
 * (tb_lbhome()). */
function bw_lbhome()
{
    $h = (string) getenv('LBHOMEDIR');
    if ($h !== '' && is_dir($h . '/config/plugins') && is_dir($h . '/data/plugins')
        && is_file($h . '/config/system/general.json')) {
        return rtrim($h, '/');
    }
    return lb_wurzel_ermitteln();
}

function bw_paths()
{
    static $p = null;
    if ($p !== null) { return $p; }
    $home = bw_lbhome();
    // Pluginordner aus dem Ablageort DIESER Datei - nicht ueber den
    // MD5-Schluessel der plugindatabase.json, der sich bei jedem Fork aendert.
    $dir = basename(dirname(__FILE__));
    /* LBPPLUGINDIR ist die Auskunft von LoxBerry selbst und geht vor; nur
     * der letzte Pfadteil zaehlt, und Namen, die nachweislich kein
     * Pluginordner sind, gelten nicht. Der feste Name 'bewaesserung' greift
     * nur dort, wo der abgeleitete keiner sein KANN (aus dem Archiv heisst er
     * 'html'). Bis 0.9.32 entschied hier, ob config/plugins/<name> schon
     * existiert - aus einem Archiv unter der Wurzel war das der Konfigordner
     * DER ANLAGE. */
    $lbp = basename(rtrim((string) getenv('LBPPLUGINDIR'), '/'));
    $lbp_gilt = ($lbp !== '' && !in_array($lbp, array('.', '..', '/', 'html', 'htmlauth', 'bin', 'plugins'), true));
    if ($lbp_gilt) {
        $dir = $lbp;
    } elseif (in_array($dir, array('', '.', '/', 'html', 'htmlauth', 'bin', 'plugins'), true)) {
        $dir = 'bewaesserung';
    }
    /* Archivmodus. Die Pfade DER ANLAGE gelten nur, wenn diese Bibliothek
     * dort installiert liegt (<Wurzel>/webfrontend/html/plugins/<ordner>,
     * physisch verglichen) oder der Aufrufer Wurzel UND Ordner ausdruecklich
     * nennt ($LBHOMEDIR und $LBPPLUGINDIR - so arbeiten die Pruefwerkzeuge
     * mit ihrer Attrappe). Sonst ist das ein ausgepacktes Archiv oder ein
     * Pruefordner: alles bleibt in dessen eigenem Ordner, auch dienst.sh.
     *
     * Bis 0.9.32 nahm ein Archiv unterhalb einer echten Wurzel - oder mit
     * $LBHOMEDIR allein, wie es am Geraet in /etc/environment steht - die
     * Wurzel und den festen Namen 'bewaesserung': Konfiguration, Token und
     * bin/dienst.sh der Anlage. In WSL gemessen (Pruefung-Bewaesserung-0.9.33,
     * Faelle P1a und P5a): der Knopf "Dienst anhalten" aus einem Archiv hielt
     * den Dienst der Anlage an. Bauart: Spotpreis-Tibber 0.9.19 (tb_paths()). */
    if ($home !== '') {
        $soll = @realpath($home . '/webfrontend/html/plugins/' . basename(__DIR__));
        $ist = @realpath(__DIR__);
        $installiert = ($soll !== false && $ist !== false && $soll === $ist);
        $ausdruecklich = $lbp_gilt && $home === rtrim((string) getenv('LBHOMEDIR'), '/');
        if (!$installiert && !$ausdruecklich) { $home = ''; }
    }
    if ($home) {
        $p = array(
            'home' => $home, 'plugin' => $dir,
            'configdir' => $home . '/config/plugins/' . $dir,
            'config'    => $home . '/config/plugins/' . $dir . '/bewaesserung.json',
            'zonen'     => $home . '/config/plugins/' . $dir . '/zonen.json',
            'quellen'   => $home . '/config/plugins/' . $dir . '/quellen_zuordnung.json',
            'sicherung' => $home . '/config/plugins/' . $dir . '.backup.json',
            /* Genau die Namen, die preupgrade.sh ohnehin schreibt und
             * postinstall.sh zurueckholt - EIN Sicherungsverfahren, nicht
             * zwei. Bis 0.9.21 entstanden sie nur beim Update; zwischen
             * zwei Updates gab es fuer Zonen und Quellenzuordnung gar
             * keine Zweitschrift und keine Selbstheilung. */
            'sicherung_zonen'   => $home . '/config/plugins/' . $dir . '.backup.zonen.json',
            'sicherung_quellen' => $home . '/config/plugins/' . $dir . '.backup.quellen_zuordnung.json',
            'datadir'   => $home . '/data/plugins/' . $dir,
            'bindir'    => $home . '/bin/plugins/' . $dir,
            'logdir'    => $home . '/log/plugins/' . $dir,
            'log'       => $home . '/log/plugins/' . $dir . '/bewaesserung.log',
            'vorlagen'  => $home . '/templates/plugins/' . $dir . '/quellen.json',
            'pflanzen'  => $home . '/templates/plugins/' . $dir . '/pflanzen.json',
        );
    } else {
        $b = dirname(dirname(__DIR__));
        $p = array('home' => '', 'plugin' => $dir,
            'configdir' => $b . '/config', 'config' => $b . '/config/bewaesserung.json',
            'zonen' => $b . '/config/zonen.json', 'quellen' => $b . '/config/quellen_zuordnung.json',
            'sicherung' => $b . '/config/bewaesserung.backup.json',
            'sicherung_zonen' => $b . '/config/bewaesserung.backup.zonen.json',
            'sicherung_quellen' => $b . '/config/bewaesserung.backup.quellen_zuordnung.json',
            'datadir' => $b . '/data', 'bindir' => $b . '/bin', 'logdir' => $b . '/log',
            'log' => $b . '/log/bewaesserung.log',
            'vorlagen' => $b . '/templates/quellen.json',
            'pflanzen' => $b . '/templates/pflanzen.json');
    }
    return $p;
}

/** Muss zu VORGABEN in bin/bewaesserung_dienst.py passen.
 *
 * Der Reiter Test prueft die Uebereinstimmung nach - zwei Listen, die
 * auseinanderlaufen, sind sonst erst dann zu bemerken, wenn ein Wert in der
 * Oberflaeche anders aussieht als in der Rechnung.
 */
function bw_vorgaben()
{
    return array(
        'breite' => 0.0, 'laenge' => 0.0, 'hoehe' => 0.0, 'wind_hoehe' => 2.0,
        'kuestennah' => 0, 'vorlage' => 'online', 'rechenzeit' => '20:00',
        'vorschautage' => 2, 'regen_anteil' => 0.7, 'wirkungsgrad' => 0.75,
        'zonendauer_s' => 240, 'pause_min' => 45,
        'fenster_von' => '22:00', 'fenster_bis' => '08:00', 'max_durchlaeufe' => 8,
        'mqtt_ein' => 1, 'mqtt_topic' => 'bewaesserung',
        // Gruppe 2 / MQTT (0.9.44): Haken "Befehle ueber MQTT annehmen" der Befehlsbruecke, ab Werk aus
        // (Entwurf bw E9: auch beim Update nicht von selbst gesetzt).
        'befehle_mqtt_ein' => 0,
        'aktionstoken' => '', 'takt' => 300,
        // ---- neu in 0.9.7 ----
        'zonendauer_max_s' => 1800,
        // Der einzige neue Schalter, der ab Werk AN steht. Begruendung
        // steht bei VORGABEN in bin/bewaesserung_dienst.py und im README:
        // eine Luecke im Verlauf ist ein Messfehler, kein Geschmack.
        'luecken_fuellen' => 1,
        'frost_ein' => 0, 'frost_c' => 2.0,
        'wind_ein' => 0, 'wind_kmh_max' => 40.0,
        'regen_ein' => 0, 'regen_mmh_max' => 0.5,
        'plan_festhalten' => 0,
        'melden_ein' => 0, 'melden_limit_tage' => 3, 'melden_station_tage' => 2,
        'hoechstalter' => 3600,
        // Wetter-1 (Verbesserungsbau 30.09.2026): Regen aus der
        // Ecowitt-Weiche, ab Werk aus.
        'ecowitt_regen' => 0, 'ecowitt_ordner' => 'ecowittweiche', 'ecowitt_token' => '',
        // Gardena-1 (Verbesserungsbau 01.10.2026): GARDENA-Ventile direkt,
        // ab Werk aus. Das Ventil-Token geht nie in eine Sicherung.
        'gardena_ein' => 0, 'gardena_ordner' => 'gardenasmartsystem', 'gardena_token' => '',
        'gardena_max_min' => 60,
        // Nr. 36 b (Stufe 2, seit 0.9.38): Sprachausgabe ueber die gemeinsame Sprachausgabe.
        // Die Ausgabe ist ab Werk aus (tts.mode 'aus'); die beiden Haken waehlen die Anlaesse
        // einzeln ab und stehen ab Werk an - wer die Ausgabe einschaltet, hoert sofort etwas.
        // Der Dienst fuehrt 'tts' nur als Namen (seine Vorgaben stehen nur hier).
        'ansage_ende' => 1, 'ansage_ventil' => 1, 'ansage_sperre' => 1,     // ansage_sperre: 0.9.49
        'meldung' => meld_vorgaben(bw_meld_anlaesse(), bw_meld_haken_vorgabe()),     // 0.9.63: Meldungen an SignalBot, ab Werk aus
        'schaubild' => schaubild_vorgaben(),
        'tts' => ansage_werk_block(),
        // 0.9.57 (Regeln/05 "Was ein gemeinsames Modul in die Konfiguration schreibt ..."): die beiden Schluessel, die
        // die Sprachausgabe seit 0.9.46 in bewaesserung.json schreibt - ansage_regeln (Formular "Wann gesprochen
        // wird", ansage_regeln_formular()) und den Vermerk ansage_token_herkunft (bw_ansage_token_pflegen()). Ohne
        // sie hier verwarf das Sicherungsmodul ansage_regeln als unbekannt; die Sicherung schreibt den Vermerk nie.
        'ansage_regeln' => ansage_regeln_vorgaben(), 'ansage_token_herkunft' => array(),
        // 0.9.52: zweiter Haken der Befehlsbruecke "Ventil aus Loxone/MQTT oeffnen erlauben" (ab Werk AUS,
        // der UDP-Eingang ist im Heimnetz offen - Regeln/07, 3a) und die Hoechstdauer je Befehl.
        'befehl_ventil_ein' => 0, 'befehl_ventil_max_min' => 30,
        // 0.9.52: Wasservorrat fuer die Rangfolge der Zonen; ohne Quelle "zisterne" (Reiter Quellen) wirkungslos.
        'zisterne_einheit' => 'prozent', 'zisterne_volumen_l' => 0, 'zisterne_reserve_prozent' => 20,
    );
}

function bw_json_lesen($pfad)
{
    if (!is_file($pfad)) { return array(); }
    $d = json_decode((string) @file_get_contents($pfad), true);
    return is_array($d) ? $d : array();
}

/**
 * JSON unteilbar schreiben.
 *
 * Der Name der Nebendatei traegt seit 0.9.1 die Prozessnummer und einen
 * Zufallsanteil. '<datei>.tmp' war nicht eindeutig: die Oberflaeche und der
 * Python-Dienst schreiben teils dieselben Dateien, und zwei gleichzeitige
 * Schreibvorgaenge haetten sich in derselben Nebendatei ueberlagert.
 *
 * Dass json_encode geprueft wird, war schon richtig - bei ungueltigem UTF-8
 * gibt es false zurueck, und file_put_contents machte daraus eine leere
 * Datei mit der Rueckgabe 0, also nicht false.
 */
function bw_json_schreiben($pfad, $daten, $rechte = null)
{
    $o = dirname($pfad);
    if (!is_dir($o) && !@mkdir($o, 0775, true) && !is_dir($o)) { return false; }
    $j = json_encode($daten, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($j === false) {
        bw_log('Schreibfehler ' . basename($pfad) . ': ' . json_last_error_msg()
             . ' - die Datei bleibt unveraendert.');
        return false;
    }
    $tmp = $pfad . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));
    // 0.9.49: erst die Rechte, dann der Inhalt - in der Konfiguration stehen Token (Bauart ansage_letzte_merken()).
    if ($rechte !== null) {
        if (@file_put_contents($tmp, '') === false) { return false; }
        @chmod($tmp, $rechte);
    }
    if (@file_put_contents($tmp, $j) !== strlen($j)) { @unlink($tmp); return false; }
    if (!@rename($tmp, $pfad)) { @unlink($tmp); return false; }
    return true;
}

/**
 * Die Lage einer JSON-Datei benennen, statt sie zu verschweigen.
 *
 * bw_json_lesen() gab bis 0.9.18 fuer "gibt es nicht" und "ist Muell"
 * dasselbe zurueck: ein leeres Feld, ohne eine Zeile im Protokoll. Eine
 * beschaedigte bewaesserung.json wurde damit zur reinen Vorgabenlage - mit
 * leerem Aktionstoken. Der Endpunkt antwortete danach dauerhaft
 * KEIN_TOKEN_GESETZT, in Loxone blieb jeder virtuelle Eingang stumm, und der
 * naechste Speichervorgang schrieb die Vorgabenlage ueber die Zweitschrift.
 *
 * Rueckgabe: array(Lage, Daten) mit Lage aus
 *   fehlt      | die Datei gibt es nicht          -> Neuinstallation
 *   leer       | vorhanden, aber ohne Inhalt      -> unlesbar
 *   neu        | genau "{}"                       -> Aktualisierungsfall
 *   ungueltig  | vorhanden, aber kein JSON        -> Schaden
 *   ok         | gelesen
 */
function bw_json_lage($pfad)
{
    clearstatcache(true, $pfad);
    if (!is_file($pfad)) { return array('fehlt', array()); }
    $roh = trim((string) @file_get_contents($pfad));
    if ($roh === '') { return array('leer', array()); }
    $d = json_decode($roh, true);
    if (!is_array($d)) { return array('ungueltig', array()); }
    return array($roh === '{}' ? 'neu' : 'ok', $d);
}

/**
 * Den ZUERST festgestellten Zustand der Konfiguration festhalten.
 *
 * Die Selbstheilung beseitigt den Schaden, den sie behebt - eine Pruefzeile,
 * die spaeter nachsieht, faende eine heile Datei und meldete "in Ordnung".
 * Ein geheilter Schaden ist aber kein Nicht-Schaden: die Zweitschrift kann
 * aelter sein als das, was verlorenging, und die Ursache besteht fort.
 * Deshalb gewinnt der erste Befund; nur die Heilung selbst wird angehaengt.
 */
function bw_config_zustand($setzen = null)
{
    static $z = '';
    if ($setzen !== null) {
        if ($z === '') {
            $z = (string) $setzen;
        } elseif ($setzen === 'zweitschrift' && strpos($z, 'zweitschrift') === false) {
            $z .= '+zweitschrift';
        }
    }
    return $z;
}

/**
 * Taugt die Zweitschrift? Entschieden wird nach INHALT, nicht nach Form.
 *
 * Bis 0.9.18 entschied allein die Form der Konfiguration ('' oder '{}'), und
 * die Zweitschrift wurde ungeprueft darueberkopiert. Damit galt der
 * Aktualisierungsfall als Schaden, der echte Schaden fiel durch, und eine
 * halb geschriebene Zweitschrift ersetzte die Konfiguration durch denselben
 * Schrott. Merkmal ist jetzt das Aktionstoken: es ist der eine Wert, der auf
 * jeder eingerichteten Anlage steht und dessen Verlust wehtut.
 */
function bw_zweitschrift_taugt($pfad)
{
    if (!is_file($pfad)) { return false; }
    $d = json_decode((string) @file_get_contents($pfad), true);
    return is_array($d) && isset($d['aktionstoken'])
        && trim((string) $d['aktionstoken']) !== '';
}

/**
 * Traegt dieser Stand das, was nur er tragen kann?
 *
 * Dasselbe Merkmal wie bei der Zweitschrift: das Aktionstoken. Es steht in
 * jeder Loxone-Adresse dieses Plugins; geht es verloren, antwortet der
 * Endpunkt jedem virtuellen Eingang mit 403, und zurueckrechnen laesst es
 * sich nicht. Eine Konfiguration OHNE Token ist auf keinem Weg der
 * Oberflaeche entstanden - bw_token() fuellt es beim ersten Seitenaufbau.
 *
 * Damit entscheidet ueber die Heilung der INHALT, nicht die Form. Bis
 * 0.9.29 fiel genau ein Fall durch: eine Datei, die nur "{}" enthaelt.
 * bw_json_lage() nennt sie 'neu', und 'neu' lief in den else-Zweig - es
 * wurde nicht geheilt, obwohl die Zweitschrift mit dem alten Token
 * danebenlag. Am Ende standen Konfiguration UND Zweitschrift auf
 * Werkseinstellung. Gemessen am 18.09.2026 unter PHP 8.3.6 und 7.4.33
 * (Bestand-2026-09-18/klasse-A, Fall "leer"). "{}" ist kein Randfall,
 * sondern der Aktualisierungsfall, den jede bestehende Anlage nach einem
 * Upgrade durchlaeuft.
 * Bauart: LoxBerry-Plugin-Sprachsteuerung-0.11.8 (sp_config_hat_inhalt),
 * LoxBerry-Plugin-Intercom-2.2.11 (ic_config_hat_inhalt).
 */
function bw_config_hat_inhalt($d)
{
    return is_array($d) && $d !== array() && isset($d['aktionstoken'])
        && trim((string) $d['aktionstoken']) !== '';
}

/**
 * Den verdraengten Stand beiseitelegen, statt ihn zu ueberbuegeln.
 *
 * Sonst ist die Ursache nach der Heilung nicht mehr zu sehen. Eine Datei,
 * die nur Leerraum, "{}" oder "[]" enthaelt, traegt nichts, was sich
 * aufheben liesse - fuer sie entsteht keine Nebendatei. Die Rechte bleiben
 * 0600: in der Konfiguration steht das Aktionstoken.
 */
function bw_config_beiseite($pfad, $grund, $wer = 'Die Konfiguration')
{
    if (!is_file($pfad)) { return; }
    $rest = preg_replace('/\s+/', '', (string) @file_get_contents($pfad));
    if ($rest === '' || $rest === '{}' || $rest === '[]') { return; }
    $beiseite = $pfad . '.kaputt.' . date('Ymd_His');
    if (!is_file($beiseite) && @rename($pfad, $beiseite)) {
        @chmod($beiseite, 0600);
        bw_log($wer . ' ' . $grund . ' und liegt jetzt als '
             . basename($beiseite) . ' daneben.');
    }
}

/**
 * Die Konfiguration lesen - und nur aus der angemeldeten Oberflaeche heilen.
 *
 * $erzeugen = false ist der unangemeldete Weg: der Loxone-Endpunkt liest die
 * Konfiguration, BEVOR er das Token prueft. Bis 0.9.18 legte damit jeder
 * Fremdaufruf aus dem Netz Verzeichnis und Konfigurationsdatei an - gemessen
 * am 04.09.2026 unter PHP 7.4 und 8.4. Ein Endpunkt legt nichts an.
 */
function bw_config($erzeugen = true)
{
    $p = bw_paths();
    list($lage, $daten) = bw_json_lage($p['config']);

    if ($lage === 'ungueltig') {
        bw_config_zustand('kaputt');
        if ($erzeugen) {
            /* Die kaputte Datei bleibt liegen, statt beim naechsten Speichern
             * ueberbuegelt zu werden - sonst ist die Ursache nicht mehr zu
             * sehen. */
            bw_config_beiseite($p['config'], 'war unlesbar');
            $daten = bw_config_heilen($p);
            if ($daten !== null) { list($lage, $daten) = bw_json_lage($p['config']); }
            else { $daten = array(); }
        }
    } elseif (!bw_config_hat_inhalt($daten)) {
        /* 'fehlt', 'leer', 'neu' ("{}") - und auch ein lesbares 'ok' ohne
         * Aktionstoken. Entschieden wird nach INHALT: was das Token nicht
         * traegt, ist kein gespeicherter Stand. Geheilt wird nur aus einer
         * Zweitschrift, die selbst Inhalt traegt (bw_zweitschrift_taugt);
         * liegt keine solche daneben, bleibt alles, wie es ist, und
         * bw_token() legt wie bisher ein neues Token an. */
        bw_config_zustand($lage);
        if ($erzeugen) {
            if (bw_zweitschrift_taugt($p['sicherung'])) {
                bw_config_beiseite($p['config'], 'trug kein Aktionstoken');
            }
            $g = bw_config_heilen($p);
            if ($g !== null) { list($lage, $daten) = bw_json_lage($p['config']); }
        }
    } else {
        bw_config_zustand($lage);       // 'ok'
    }
    return array_merge(bw_vorgaben(), is_array($daten) ? $daten : array());
}

/** Einmal aus der Zweitschrift zuruecklesen, einmal melden. */
function bw_config_heilen($p)
{
    static $getan = false;
    if ($getan || !bw_zweitschrift_taugt($p['sicherung'])) { return null; }
    $getan = true;
    $d = bw_json_lesen($p['sicherung']);
    if (!$d) { return null; }
    if (!bw_json_schreiben($p['config'], $d, 0600)) {
        bw_log('Die Konfiguration liess sich nicht aus der Zweitschrift '
             . 'zurueckschreiben.');
        return null;
    }
    bw_config_zustand('zweitschrift');
    bw_log('Die Konfiguration trug kein Aktionstoken und wurde aus der '
         . 'Zweitschrift zurueckgeholt. Die Ursache besteht moeglicherweise '
         . 'fort.');
    return $d;
}

/** Leere Objekte des Rohtextes ($o, json_decode ohne true) im Feld $a wieder als Objekt fuehren (seit 0.9.56),
 *  damit json_encode() sie als {} und nicht als [] schreibt. Nur fuer bw_config_vervollstaendigen(). */
function bw_json_leere_objekte($a, $o)
{
    if (!is_array($a)) { return $a; }
    if (is_object($o)) {
        if (!get_object_vars($o) && $a === array()) { return new stdClass(); }
        foreach ($a as $k => $v) {
            $ks = (string) $k;
            if (is_array($v) && property_exists($o, $ks)) { $a[$k] = bw_json_leere_objekte($v, $o->$ks); }
        }
    } elseif (is_array($o)) {
        foreach ($a as $k => $v) {
            if (is_array($v) && array_key_exists($k, $o)) { $a[$k] = bw_json_leere_objekte($v, $o[$k]); }
        }
    }
    return $a;
}

/**
 * Fehlende Vorgaben EINMAL in bewaesserung.json schreiben (seit 0.9.56, Regeln/05).
 *
 * Bis 0.9.55 ergaenzte bw_config() fehlende Schluessel bei jedem Lesen nur im
 * Speicher, und der Dienst (VORGABEN in bin/bewaesserung_dienst.py) ebenso; in
 * die Datei kamen sie erst mit dem naechsten Speichern im Formular.
 * Aufgerufen beim Dienststart ueber bin/bw_vervollstaendigen.php (main() in
 * bin/bewaesserung_dienst.py), vor dem ersten Lesen der Konfiguration; weil
 * nur bei FEHLENDEN Schluesseln geschrieben wird, bleibt es bei einem
 * Schreibvorgang.
 *
 * - Nur mit LoxBerry-Wurzel, nicht waehrend einer Aktualisierung (gueltige
 *   Marke, bw_upgrade_marke()), und nur, wenn die Datei ein Objekt ist und
 *   das Merkwort traegt (bw_config_hat_inhalt(): ein Aktionstoken). Eine
 *   fehlende, kaputte oder tokenlose Datei ist Sache der Selbstheilung bzw.
 *   des ersten Seitenaufbaus - hier wird nichts angelegt und nichts geheilt.
 * - Geschrieben werden die WERTE AUS DER DATEI plus die fehlenden Vorgaben,
 *   nicht die von bw_config() zusammengefuehrten; fremde Schluessel bleiben
 *   stehen. bw_config() kennt keine Lese-Regel fuer Bestandsdateien (ein
 *   fehlender Schluessel liest die Vorgabe), deshalb ist die Vorgabe hier
 *   auch der geschriebene Wert. Nur die Schluessel aus bw_vorgaben() - genau
 *   die, die das Speichern im Formular ohnehin schreibt.
 * - Geschrieben wird wie in bw_config_speichern() (0600, Zweitschrift wie beim
 *   Speichern, bw_config_datei_schreiben()), ohne den Nachzug der Abodatei des
 *   Gateways.
 * - Genau eine Protokollzeile mit den Namen, nie mit Werten. Seit 0.9.57
 *   (Entscheidung des Hausherrn 15.11.2026, "Ja, nennen und stehen lassen";
 *   Regeln/05 "fremd -> NENNEN, stehen lassen") nennt sie auch die Schluessel,
 *   die das Plugin nicht kennt und die stehen bleiben - mit Namen, nie mit
 *   Werten; fehlt nichts, steht die Zeile nur, wenn es solche gibt. Bis 0.9.56
 *   blieben sie stehen, ohne dass es irgendwo stand.
 *
 * Rueckgabe: array('stand' => ruht|ohne_datei|ohne_merkwort|vollstaendig
 *                  |ergaenzt|fehler, 'schluessel' => array(...),
 *                  'fremd' => array(...))
 */
function bw_config_vervollstaendigen()
{
    $p = bw_paths();
    $marke = bw_upgrade_marke();
    if ($p['home'] === '' || $marke[1]) {
        return array('stand' => 'ruht', 'schluessel' => array(), 'fremd' => array());
    }
    $e = bw_config_vervollstaendigen_datei($p['config'], $p['sicherung']);
    if ($e['zeile'] !== '') {
        bw_log($e['zeile']);
    }
    unset($e['zeile']);
    return $e;
}

/** Der Kern von bw_config_vervollstaendigen() an einer bestimmten Datei $config mit ihrer Zweitschrift $zweit (seit
 *  0.9.57 getrennt, damit der Reiter Test ihn an einer Probedatei messen kann, ohne die echte Konfiguration
 *  anzufassen). Schreibt kein Protokoll; die Zeile dafuer steht in 'zeile' (nur Namen, nie Werte). Heilt nicht. */
function bw_config_vervollstaendigen_datei($config, $zweit)
{
    clearstatcache(true, $config);
    if (!is_file($config)) {
        return array('stand' => 'ohne_datei', 'schluessel' => array(), 'fremd' => array(), 'zeile' => '');
    }
    $roh = @file_get_contents($config);
    $datei = is_string($roh) ? json_decode($roh, true) : null;
    if (!is_array($datei) || !bw_config_hat_inhalt($datei) || array_values($datei) === $datei) {
        return array('stand' => 'ohne_merkwort', 'schluessel' => array(), 'fremd' => array(), 'zeile' => '');
    }
    $vorgaben = bw_vorgaben();
    /* Unbekannte Schluessel bleiben stehen und werden genannt - nur der Name, durch sicherung_name() (keine
     * Zeilenumbrueche, kein Semikolon, hoechstens 64 Zeichen), nie der Wert. */
    $fremd = array();
    foreach (array_keys($datei) as $k) {
        if (!array_key_exists($k, $vorgaben)) {
            $fremd[] = sicherung_name((string) $k);
        }
    }
    $fremd_satz = $fremd ? '; unbekannt, nicht veraendert und nicht entfernt: ' . implode(', ', $fremd) : '';
    $fehlend = array();
    foreach ($vorgaben as $k => $w) {
        if (!array_key_exists($k, $datei)) {
            $datei[$k] = $w;
            $fehlend[] = $k;
        }
    }
    if (!$fehlend) {
        return array('stand' => 'vollstaendig', 'schluessel' => array(), 'fremd' => $fremd,
                     'zeile' => $fremd ? 'Konfiguration vollstaendig' . $fremd_satz . '.' : '');
    }
    // Ein leeres Objekt der Datei ({}) bliebe nach json_decode(..., true) ein leeres Feld und kaeme als []
    // zurueck - der Rohwert wird erhalten.
    $datei = bw_json_leere_objekte($datei, json_decode($roh));
    if (!bw_config_datei_schreiben($config, $zweit, $datei)) {
        return array('stand' => 'fehler', 'schluessel' => $fehlend, 'fremd' => $fremd,
                     'zeile' => 'Konfiguration NICHT vervollstaendigt: ' . basename($config)
                              . ' liess sich nicht schreiben (' . count($fehlend) . ' fehlende Schluessel).');
    }
    return array('stand' => 'ergaenzt', 'schluessel' => $fehlend, 'fremd' => $fremd,
                 'zeile' => 'Konfiguration vervollstaendigt - ' . count($fehlend) . ' fehlende Vorgaben in '
                          . basename($config) . ' geschrieben: ' . implode(', ', $fehlend) . $fremd_satz);
}

/**
 * M3 (Durchgang 30.09.2026): die Abodatei des MQTT-Gateways.
 *
 * config/plugins/<ordner>/mqtt_subscriptions.cfg mit '<praefix>/#'. Das
 * Plugin liefert sie mit ('bewaesserung/#'); beim Speichern wird sie auf
 * das geltende Praefix nachgefuehrt, nur wenn sie abweicht, und das steht
 * im Protokoll. Bis 0.9.34 gab es sie nicht, und unter Gateway V1 kam
 * ohne Handeintrag nichts am Miniserver an (Pruefbericht MQTT, M3).
 * Bauart: Einspeisebremse 0.9.22 (eb_abo_datei()).
 * Rueckgabe array(Pfad, traegt die Datei das Abo).
 */
function bw_abo_datei($praefix, $schreiben = false)
{
    $p = bw_paths();
    $pfad = $p['configdir'] . '/mqtt_subscriptions.cfg';
    $soll = trim((string) $praefix, '/') . '/#';
    $roh = is_readable($pfad) ? (string) @file_get_contents($pfad) : '';
    $da = in_array($soll, array_map('trim', preg_split('/\r?\n/', $roh)), true);
    if ($schreiben && $soll !== '/#' && $roh !== $soll . "\n" && is_dir($p['configdir'])) {
        if (@file_put_contents($pfad, $soll . "\n") !== false) {
            @chmod($pfad, 0644);
            bw_log('Gateway-Abo gesetzt: ' . $soll);
            $da = true;
        } else {
            bw_log('Gateway-Abo nicht schreibbar: ' . $pfad);
        }
    }
    return array($pfad, $da);
}

/**
 * M6 (Durchgang 30.09.2026): das bisherige Praefix merken, wenn es
 * wechselt. Der Dienst raeumt darunter seine behaltenen Themen am Broker
 * ab und liest nach (mqtt_nebenwege_abraeumen()); die Deinstallation
 * leert es mit (--mqtt-leeren). Gemerkt wird das ZULETZT benutzte.
 */
function bw_praefix_alt_merken($alt)
{
    $p = bw_paths();
    $d = array('praefix' => (string) $alt, 'ts' => time(), 'geleert' => 0);
    if (!bw_json_schreiben($p['datadir'] . '/mqtt_praefix_alt', $d, 0644)) {
        bw_log('Das alte MQTT-Praefix ' . $alt . ' liess sich nicht vormerken - '
             . 'seine behaltenen Themen bleiben im Broker.');
        return false;
    }
    bw_log('MQTT-Praefix gewechselt: ' . $alt . ' ist vorgemerkt; der Dienst '
         . 'raeumt die behaltenen Themen darunter am Broker ab.');
    return true;
}

/* Bis 0.9.56 gab es hier den Schalter $nebenwege = false fuer bw_config_vervollstaendigen() (Datei und
 * Zweitschrift, aber kein Vormerken des alten Praefixes und kein Nachzug der Abodatei). Seit 0.9.57 geht das
 * Vervollstaendigen ueber bw_config_datei_schreiben() und braucht ihn nicht mehr. */
function bw_config_speichern($cfg)
{
    $p = bw_paths();
    /* M6: das bisherige Praefix VOR dem Schreiben lesen. */
    $bw_vorher = bw_json_lesen($p['config']);
    $bw_alt_pr = (is_array($bw_vorher) && isset($bw_vorher['mqtt_topic']))
        ? trim((string) $bw_vorher['mqtt_topic'], '/') : '';
    $bw_neu_pr = isset($cfg['mqtt_topic']) ? trim((string) $cfg['mqtt_topic'], '/') : '';
    // 0600, nicht 0644: in dieser Datei steht das Aktionstoken, mit dem der
    // Miniserver den unangemeldeten Endpunkt erreicht.
    if (!bw_config_datei_schreiben($p['config'], $p['sicherung'], $cfg)) { return false; }
    if ($bw_alt_pr !== '' && $bw_neu_pr !== '' && $bw_alt_pr !== $bw_neu_pr) {
        bw_praefix_alt_merken($bw_alt_pr);
    }
    /* M3: die Abodatei folgt dem geltenden Praefix. */
    bw_abo_datei($bw_neu_pr !== '' ? $bw_neu_pr : 'bewaesserung', true);
    return true;
}

/** Die Konfiguration $cfg nach $config schreiben (0600) und die Zweitschrift $zweit nachziehen - der Schreibweg von
 *  bw_config_speichern(), seit 0.9.57 mit den Pfaden als Argument, damit bw_config_vervollstaendigen_datei() ihn
 *  auch an einer Probedatei geht. Rueckgabe: false, wenn sich die Konfiguration nicht schreiben liess. */
function bw_config_datei_schreiben($config, $zweit, $cfg)
{
    if (!bw_json_schreiben($config, $cfg, 0600)) { return false; }
    /* Die Zweitschrift wird nur erneuert, wenn der gespeicherte Stand ein
     * Aktionstoken traegt. Sonst kopierte ein Speichervorgang auf einer
     * beschaedigten Anlage die Vorgabenlage darueber - und der letzte gute
     * Stand waere weg. Und der Rueckgabewert wird gelesen: ein stiller
     * Fehlschlag hier heisst, dass es beim naechsten Schaden nichts zu holen
     * gibt. */
    if (isset($cfg['aktionstoken']) && trim((string) $cfg['aktionstoken']) !== '') {
        if (@copy($config, $zweit)) {
            @chmod($zweit, 0600);
        } else {
            bw_log('Die Zweitschrift ' . basename($zweit)
                 . ' liess sich nicht erneuern.');
        }
    }
    return true;
}

/**
 * Die Eintraege einer Tabelle aus quellen.json oder pflanzen.json.
 *
 * Schluessel mit fuehrendem Unterstrich sind Beschreibung der Tabelle
 * (_hinweis, _quelle, _stand), nicht ihr Inhalt. Bis 0.9.18 filterten
 * zwei Stellen genau den einen Namen _hinweis - eine Auswahlliste zeigte
 * deshalb jede weitere Erklaerungszeile als waehlbaren Eintrag.
 */
/**
 * Einen Anzeigetext aus quellen.json / pflanzen.json holen - zweisprachig.
 *
 * Die Texte in den beiden Tabellendateien (Messgroessen, Vorlagen,
 * Bepflanzung, Boden, Regner) gingen bis 0.9.21 unuebersetzt durch: es gab
 * nur den Schluessel 'text'. Der englische Anwender bekam die
 * Messgroessentabelle, die Vorlagenliste, die Hinweiskaesten und die
 * Zonenauswahl auf Deutsch, waehrend die Reiterleiste englisch war -
 * sechsundzwanzig Texte. sprachschluessel_pruefen.py sieht das nicht: es
 * misst nur bw_t()-Schluessel und meldete zu Recht "ok".
 *
 * Statt die Texte in die .ini zu verlagern (die Schluesselnamen stehen in
 * zonen.json gespeichert und muessen bleiben) traegt jeder Eintrag jetzt
 * '<feld>_en' daneben. Fehlt er, bleibt es beim deutschen Text - das ist
 * dasselbe Verhalten wie bisher und nicht schlechter.
 */
function bw_txt($eintrag, $feld = 'text')
{
    if (!is_array($eintrag)) { return ''; }
    if (bw_sprache() !== 'de' && isset($eintrag[$feld . '_en'])
        && (string) $eintrag[$feld . '_en'] !== '') {
        return (string) $eintrag[$feld . '_en'];
    }
    return isset($eintrag[$feld]) ? (string) $eintrag[$feld] : '';
}

function bw_tabelle($feld)
{
    $aus = array();
    foreach ((array) $feld as $k => $v) {
        if ($k !== '' && $k[0] === '_') { continue; }
        $aus[$k] = $v;
    }
    return $aus;
}

function bw_vorlagen()
{
    static $t = null;
    if ($t !== null) { return $t; }
    $p = bw_paths();
    foreach (array($p['vorlagen'], dirname(dirname(__DIR__)) . '/templates/quellen.json') as $k) {
        $d = bw_json_lesen($k);
        if (!empty($d['groessen'])) { $t = $d; return $t; }
    }
    $t = array('groessen' => array(), 'vorlagen' => array(), 'einheiten' => array());
    return $t;
}

function bw_pflanzen()
{
    static $t = null;
    if ($t !== null) { return $t; }
    $p = bw_paths();
    foreach (array($p['pflanzen'], dirname(dirname(__DIR__)) . '/templates/pflanzen.json') as $k) {
        $d = bw_json_lesen($k);
        if (!empty($d['bepflanzung'])) { $t = $d; return $t; }
    }
    $t = array('bepflanzung' => array(), 'boden' => array(), 'regner' => array());
    return $t;
}

function bw_zonen()
{
    /* Erst heilen, dann lesen - wie bei der Konfiguration. Merkwort ist
     * 'zonen': eine Zweitschrift ohne diesen Schluessel ist keine. */
    bw_datei_heilen('zonen', 'sicherung_zonen', 'zonen');
    $d = bw_json_lesen(bw_paths()['zonen']);
    return isset($d['zonen']) && is_array($d['zonen']) ? $d['zonen'] : array();
}

function bw_zonen_speichern($liste)
{
    $d = bw_json_lesen(bw_paths()['zonen']);
    $d['zonen'] = array_values($liste);
    $d['geaendert'] = time();
    /* 0600 wie bei bewaesserung.json und quellen_zuordnung.json.
     *
     * bw_json_schreiben() setzt die Rechte nur, wenn sie uebergeben werden,
     * und ersetzt die Datei anschliessend per rename() - die neue Datei
     * traegt sonst die Rechte der Nebendatei (umask). Nach dem ersten
     * Speichern einer Zone stand zonen.json damit anders da als seine
     * beiden Nachbarn, die postinstall.sh auf 0600 gesetzt hatte. In
     * zonen.json steht kein Geheimnis; es ist die unbeabsichtigte
     * Ausnahme, und eine Ausnahme, die niemand beabsichtigt hat, ist keine. */
    if (!bw_json_schreiben(bw_paths()['zonen'], $d, 0600)) { return false; }
    bw_zweitschrift_ziehen('zonen', 'sicherung_zonen');
    return true;
}

function bw_zone($schluessel)
{
    foreach (bw_zonen() as $z) {
        if (isset($z['schluessel']) && $z['schluessel'] === $schluessel) { return $z; }
    }
    return null;
}

function bw_quellen()
{
    /* Merkwort ist 'felder': die Zuordnung ohne sie ist leer und taugt
     * nicht als Zweitschrift. */
    bw_datei_heilen('quellen', 'sicherung_quellen', 'felder');
    return bw_json_lesen(bw_paths()['quellen']);
}
/* 0600: in 'http_url' kann eine Adresse der Form
 * http://benutzer:kennwort@station/... stehen - bei Wetterstationen im
 * Heimnetz nicht ungewoehnlich. */
function bw_quellen_speichern($q)
{
    if (!bw_json_schreiben(bw_paths()['quellen'], $q, 0600)) { return false; }
    bw_zweitschrift_ziehen('quellen', 'sicherung_quellen');
    return true;
}

/**
 * Eine Zweitschrift NEBEN den Konfigordner ziehen.
 *
 * Neben ihn, nicht hinein: der Installateur raeumt config/plugins/<ordner>/
 * bei jedem Upgrade ab, der Nachbar mit dem Punkt im Namen ueberlebt es.
 * Dieselben Rechte wie das Original (0600) - in quellen_zuordnung.json kann
 * in 'http_url' eine Anmeldung stehen.
 *
 * Der Rueckgabewert wird gelesen und ein Fehlschlag protokolliert: eine
 * stille Zweitschrift, die es nicht gibt, ist schlimmer als keine.
 */
function bw_zweitschrift_ziehen($was, $wohin)
{
    $p = bw_paths();
    if (!isset($p[$was], $p[$wohin]) || !is_file($p[$was])) { return false; }
    if (@copy($p[$was], $p[$wohin])) {
        @chmod($p[$wohin], 0600);
        return true;
    }
    bw_log('Die Zweitschrift ' . basename($p[$wohin]) . ' liess sich nicht erneuern.');
    return false;
}

/**
 * Eine beschaedigte oder fehlende Datei einmal aus ihrer Zweitschrift holen.
 *
 * Dieselbe Bauart wie bw_config_heilen(): nach INHALT entscheiden (traegt
 * die Zweitschrift das Merkwort?), einmal wiederherstellen, einmal melden.
 * Der statische Riegel je Datei verhindert, dass ein Seitenaufbau mit
 * mehreren Lesevorgaengen dieselbe Meldung mehrfach schreibt.
 */
function bw_datei_heilen($was, $wohin, $merkwort)
{
    static $getan = array();
    if (isset($getan[$was])) { return false; }
    $p = bw_paths();
    if (!isset($p[$was], $p[$wohin])) { return false; }
    list($lage, $_d) = bw_json_lage($p[$was]);
    if ($lage === 'ok') { return false; }
    $z = bw_json_lesen($p[$wohin]);
    if (!is_array($z) || !array_key_exists($merkwort, $z)) { return false; }
    $getan[$was] = true;
    /* Der verdraengte Stand bleibt als <datei>.kaputt.<zeit> (0600) liegen,
     * wie bei der Konfiguration (bw_config_beiseite()). Bis 0.9.32 wurde eine
     * unlesbare zonen.json oder quellen_zuordnung.json einfach
     * ueberschrieben, und die Ursache war nicht mehr zu sehen (in WSL
     * gemessen, Pruefung-Bewaesserung-0.9.33, Fall P11b). Eine Datei, die
     * nur Leerraum, "{}" oder "[]" traegt, bleibt ohne Nebendatei. */
    bw_config_beiseite($p[$was], 'war ' . $lage, basename($p[$was]));
    if (bw_json_schreiben($p[$was], $z, 0600)) {
        bw_log(basename($p[$was]) . ' war ' . $lage
             . ' und wurde aus der Zweitschrift zurueckgeholt.');
        return true;
    }
    bw_log(basename($p[$was]) . ' liess sich nicht aus der Zweitschrift zurueckholen.');
    return false;
}
function bw_abbild()       { return bw_json_lesen(bw_paths()['datadir'] . '/abbild.json'); }
function bw_verlauf()      { return bw_json_lesen(bw_paths()['datadir'] . '/verlauf.json'); }

function bw_alter()
{
    $a = bw_abbild();
    return isset($a['ts']) ? max(0, time() - (int) $a['ts']) : -1;
}

/**
 * C2 (Durchgang 30.09.2026): ab welchem Alter gilt ein Plan nicht mehr?
 *
 * Entscheidung Nr. 4 vom 29.09.2026: OK=0 ab 3 x max(600, takt) Sekunden,
 * am Endpunkt fuer alle Zeilen. Der Dienst rechnet hoechstens alle
 * max(600, takt) Sekunden; drei ausgefallene Rechengaenge sind kein
 * Zufall mehr. Bis 0.9.34 hing OK allein am Merker im Abbild - stand der
 * Dienst, meldete der Endpunkt tagelang OK=1 mit einem Plan von vorgestern
 * (Pruefbericht Code, C2). Der Takt wird wie im Dienst auf 60 bis 3600
 * begrenzt. Dieselbe Zahl nutzen Schritt 5 und die Pruefzeile im Reiter
 * Test (O13).
 */
function bw_ok_grenze($cfg = null)
{
    if (!is_array($cfg)) { $cfg = bw_config(false); }
    $takt = (isset($cfg['takt']) && is_numeric($cfg['takt'])) ? (int) $cfg['takt'] : 300;
    $takt = max(60, min(3600, $takt));
    return 3 * max(600, $takt);
}

/** Gilt der Plan im Abbild? ok=1 UND nicht aelter als bw_ok_grenze().
 * Ein Zeitstempel mehr als 300 s in der Zukunft (Uhrsprung) gilt nicht. */
function bw_ok_gilt($a = null)
{
    if (!is_array($a)) { $a = bw_abbild(); }
    if (empty($a['ok']) || empty($a['ts'])) { return false; }
    $alter = time() - (int) $a['ts'];
    return $alter >= -300 && $alter <= bw_ok_grenze();
}

/* ---------------- Token ---------------- */

function bw_token_erzeugen($laenge = 24)
{
    $zeichen = 'abcdefghijkmnpqrstuvwxyz23456789';
    $t = '';
    for ($i = 0; $i < $laenge; $i++) { $t .= $zeichen[random_int(0, strlen($zeichen) - 1)]; }
    return $t;
}

/**
 * Das Aktionstoken holen, bei Bedarf erzeugen - hinter einer Dateisperre.
 *
 * Ohne Sperre koennen zwei gleichzeitige Aufrufe je ein eigenes Token
 * erzeugen und nacheinander speichern. Der zuerst angezeigte Wert waere dann
 * schon ueberholt, und die daraus gebaute Loxone-Vorlage traege ein Token,
 * das nicht mehr gilt - der Miniserver bekaeme spaeter HTTP 403.
 *
 * Nach dem Sperren wird die Konfiguration ERNEUT gelesen: wer die Sperre vor
 * uns hatte, hat womoeglich schon eines geschrieben.
 *
 * Zur Einordnung: der Endpunkt index.php ruft diese Funktion NIE auf. Er
 * liest das Token aus der Konfiguration und antwortet mit 403, solange
 * keines da ist. Das Rennen laeuft also zwischen zwei Aufrufen der
 * angemeldeten Oberflaeche - zwei offene Reiter genuegen -, nicht zwischen
 * Abfragen des Miniservers.
 */
function bw_token()
{
    $cfg = bw_config();
    if (trim((string) $cfg['aktionstoken']) !== '') {
        return (string) $cfg['aktionstoken'];
    }
    $p = bw_paths();
    if (!is_dir($p['datadir'])) { @mkdir($p['datadir'], 0775, true); }
    $fp = @fopen($p['datadir'] . '/token.lock', 'c+');
    if ($fp === false) {
        // Lieber ohne Sperre eines erzeugen als gar keines - ohne Token
        // laeuft der Endpunkt ueberhaupt nicht.
        bw_log('Die Sperrdatei fuer das Token liess sich nicht anlegen - '
             . 'es wird ohne Sperre erzeugt.');
        $cfg['aktionstoken'] = bw_token_erzeugen();
        if (!bw_config_speichern($cfg)) {
            bw_log('Das ohne Sperre erzeugte Aktionstoken liess sich nicht '
                 . 'speichern - es wird nicht ausgeliefert.');
            return '';
        }
        return (string) $cfg['aktionstoken'];
    }
    if (@flock($fp, LOCK_EX)) {
        $cfg = bw_config();                       // zweiter Blick unter der Sperre
        if (trim((string) $cfg['aktionstoken']) === '') {
            $cfg['aktionstoken'] = bw_token_erzeugen();
            if (!bw_config_speichern($cfg)) {
                bw_log('Das neu erzeugte Aktionstoken liess sich NICHT speichern. '
                     . 'Beim naechsten Aufruf entsteht ein anderes - die Adressen '
                     . 'in Loxone muessten dann erneut uebernommen werden.');
            }
        }
        @flock($fp, LOCK_UN);
    } else {
        /* Ohne Sperre wird NICHTS erzeugt - und das wird gesagt. Bis
         * 0.9.18 gab die Funktion hier stumm einen Leerstring zurueck;
         * bw_vorlage() baute daraus eine Importdatei mit 'token=', die
         * in Loxone dauerhaft 403 bekommt, ohne dass es auffaellt. */
        bw_log('Die Sperrdatei fuer das Token liess sich nicht sperren - '
             . 'es wurde KEIN Token erzeugt.');
    }
    fclose($fp);
    /* Ein Token, das nicht gespeichert werden konnte, wird auch nicht
     * herausgegeben: lieber sichtbar nichts als unsichtbar Falsches. */
    $stand = bw_config();
    return trim((string) $stand['aktionstoken']) !== ''
         ? (string) $stand['aktionstoken'] : '';
}

/* ---------------- Becherprobe ----------------
 *
 * Die einzige ehrliche Art, an die Niederschlagsrate zu kommen: Becher
 * aufstellen, Zone eine bekannte Zeit laufen lassen, nachmessen.
 *
 *     Rate [mm/h] = gemessene mm / Laufzeit [h]
 *
 * Alles andere ist ein Katalogwert, und Katalogwerte weichen je nach Duesen,
 * Druck und Verlegeabstand regelmaessig um die Haelfte ab.
 */
function bw_becherprobe($mm, $minuten)
{
    $mm = (float) $mm;
    $minuten = (float) $minuten;
    if ($mm <= 0 || $minuten <= 0) { return null; }
    return $mm / ($minuten / 60.0);
}

/** Zaehlt, wie viele Zonen ihre Rate noch nicht gemessen haben. */
function bw_ungemessen()
{
    $n = 0;
    foreach (bw_zonen() as $z) {
        if (empty($z['rate_gemessen']) && !empty($z['im_zyklus'])) { $n++; }
    }
    return $n;
}

/* ---------------- Felder fuer Loxone ---------------- */

/**
 * Die Felder der Statuszeile.
 *
 * Neue Felder kommen ANS ENDE. Wer eine Zeile in der Mitte einschiebt,
 * verschiebt nichts - die Befehlserkennung sucht nach Namen, nicht nach
 * Stellung -, aber die Reihenfolge in der Loxone-Vorlage bleibt so lesbar
 * wie die gewachsene Anlage.
 *
 * Textfelder gehoeren NICHT hierher: ein Semikolon oder Gleichheitszeichen
 * im Wert zerlegt die Zeile, und der Miniserver sieht nur den Anfang. Der
 * Sperrgrund im Klartext geht deshalb ueber MQTT und aktion=roh, nicht hier.
 */
/**
 * Der Suchtext eines Feldes fuer die Befehlserkennung in Loxone.
 *
 * EINE Stelle fuer Importvorlage, Baustein-Liste und Sprachdatei. Das
 * Trennzeichen davor ist Pflicht: Loxone sucht woertlich und nimmt den
 * ersten Treffer. Die Antwortzeile setzt vor JEDEN Feldnamen ein
 * Semikolon, auch vor den ersten (BEWAESSERUNG;OK=...) - ohne das
 * Trennzeichen faende das Muster eines kurzen Feldes beim naechsten
 * laengeren Namen, der darauf endet, die falsche Zahl.
 *
 * Bis 0.9.18 stand das Muster an einer Stelle mit Trennzeichen (der
 * Importvorlage) und an acht Stellen der beiden Sprachdateien ohne. Die
 * Sprachdatei traegt jetzt nur noch die Beschriftung mit Platzhalter.
 */
function bw_check($feld)
{
    return '\\i;' . $feld . '=' . '\\i' . '\\v';
}

function bw_status_felder()
{
    // Drittes Feld: der NAME, unter dem der Eingang in Loxone Config
    // steht. Bis 0.9.9 hiess er 'BEW_' plus dem technischen Kuerzel -
    // BEW_DECKT, BEW_PLANFEST, BEW_NOETIG. Am Bildschirm einer gewachsenen
    // Anlage steht das zwischen 'Bewegungsmelderzeit' und
    // 'Einfahrtstoroeffner', und niemand weiss ohne Nachschlagen, was
    // 'DECKT' bedeutet. Das Suchmuster bleibt technisch, der Name wird
    // lesbar - beides ist unabhaengig voneinander.
    // 0.9.42 (Regeln/07 Abschnitt 4): der Name steht hier selbst und FEST
    // deutsch - Titel einer Loxone-Vorlage gehen nie ueber die Sprachdatei
    // (bis 0.9.41 aus dem Abschnitt BW_TITEL, unter Englisch uebersetzt).
    return array(
        'OK'           => array('',   'BW_FELD.OK',          "Bew\u{e4}sserung Rechnung in Ordnung"),
        'ET0'          => array('mm', 'BW_FELD.ET0',         "Bew\u{e4}sserung Verdunstung heute"),
        'GIESSEN'      => array('',   'BW_FELD.GIESSEN',     "Bew\u{e4}sserung heute Nacht gie\u{df}en"),
        'DURCHLAEUFE'  => array('',   'BW_FELD.DURCHLAEUFE', "Bew\u{e4}sserung Durchl\u{e4}ufe heute Nacht"),
        'NOETIG'       => array('',   'BW_FELD.NOETIG',      "Bew\u{e4}sserung n\u{f6}tige Durchl\u{e4}ufe"),
        'REICHT'       => array('',   'BW_FELD.REICHT',      "Bew\u{e4}sserung Anlage deckt den Bedarf"),
        'ALTER'        => array('s',  'BW_FELD.ALTER',       "Bew\u{e4}sserung Alter der Rechnung"),
        'GESPERRT'     => array('',   'BW_FELD.GESPERRT',    "Bew\u{e4}sserung gesperrt"),
        'DECKT'        => array('',   'BW_FELD.DECKT',       "Bew\u{e4}sserung Ventilzeit deckt Bedarf"),
        'PLANFEST'     => array('',   'BW_FELD.PLANFEST',    "Bew\u{e4}sserung Nachtplan steht fest"),
        /* a1 (Verbesserungsbau 30.09.2026): hinten angehaengt. */
        'GEKUERZT'     => array('min', 'BW_FELD.GEKUERZT',    "Bew\u{e4}sserung durch Fenster gek\u{fc}rzt"),
    );
}

/**
 * a1 (Verbesserungsbau 30.09.2026): um wie viele Minuten Ventilzeit das
 * Giessfenster den Plan dieser Nacht gekuerzt hat. Dieselbe Rangfolge wie
 * veroeffentlichen() in bin/bewaesserung_dienst.py: eine Sperre setzt 0,
 * sonst gilt der eingefrorene Nachtplan (wenn er die Zahl traegt), sonst
 * der laufende Plan.
 */
function bw_gekuerzt_min($a = null)
{
    if (!is_array($a)) { $a = bw_abbild(); }
    $plan = isset($a['plan']) && is_array($a['plan']) ? $a['plan'] : array();
    $fest = isset($a['nachtplan']) && is_array($a['nachtplan']) ? $a['nachtplan'] : array();
    $sp = isset($a['sperre']) && is_array($a['sperre']) ? $a['sperre'] : array();
    if (!empty($sp['aktiv'])) { return 0; }
    if ($fest && array_key_exists('gekuerzt_min', $fest)) {
        return max(0, (int) $fest['gekuerzt_min']);
    }
    return max(0, (int) (isset($plan['fenster_gekuerzt_min']) ? $plan['fenster_gekuerzt_min'] : 0));
}

/**
 * Welche Durchlaufzahl gilt nach aussen?
 *
 * Ist der Nachtplan eingeschaltet und fuer heute festgehalten, gilt seine
 * Zahl - sonst die des laufenden Rechengangs. EINE Funktion dafuer, weil
 * Statuszeile, Zonenzeile und Oberflaeche sonst auseinanderlaufen: genau
 * dieser Fehler steht in REGELN_1 unter "Wer eine Funktion ergaenzt, sucht
 * die Saetze, die ihr Fehlen erklaert haben".
 */
function bw_durchlaeufe()
{
    $a = bw_abbild();
    $plan = isset($a['plan']) && is_array($a['plan']) ? $a['plan'] : array();
    $fest = isset($a['nachtplan']) && is_array($a['nachtplan']) ? $a['nachtplan'] : array();
    $sp = isset($a['sperre']) && is_array($a['sperre']) ? $a['sperre'] : array();
    /* Eine Sperre schlaegt auch den eingefrorenen Plan.
     *
     * Der Python-Zweig macht das seit jeher (bewaesserung_dienst.py,
     * veroeffentlichen()), diese Funktion nicht. Gemessen am 06.09.2026 mit
     * DEMSELBEN Abbild, beide PHP-Fassungen: ueber HTTP ging
     * "GIESSEN=1;DURCHLAEUFE=5;...;GESPERRT=1" hinaus, ueber MQTT
     * "giessen=0 durchlaeufe=0 gesperrt=1". Welche der beiden Zahlen der
     * Miniserver befolgt, entscheidet die Verdrahtung - und das ist keine
     * Frage, die eine Schnittstelle offenlassen darf. */
    if (!empty($sp['aktiv'])) {
        return 0;
    }
    if (!empty($fest)) {
        return (int) (isset($fest['durchlaeufe']) ? $fest['durchlaeufe'] : 0);
    }
    return (int) (isset($plan['durchlaeufe']) ? $plan['durchlaeufe'] : 0);
}

function bw_statuszeile()
{
    $a = bw_abbild();
    $plan = isset($a['plan']) && is_array($a['plan']) ? $a['plan'] : array();
    $sp = isset($a['sperre']) && is_array($a['sperre']) ? $a['sperre'] : array();
    $fest = isset($a['nachtplan']) && is_array($a['nachtplan']) ? $a['nachtplan'] : array();
    $durchlaeufe = bw_durchlaeufe();
    /* %F, nicht %f: %f richtet sich nach der Locale (LC_NUMERIC), und unter
     * einer deutschen Locale stand dort "ET0=1,23" - der Miniserver liest
     * die Zahl mit Punkt. Unter Windows mit PHP 7.4.33 und 8.4.24 gemessen
     * (Pruefung-Bewaesserung-0.9.33, locale_probe.php, Faelle L1a/L2a).
     * Bauart: LoxBerry-Plugin-ACTiKamera-1.9.21 (cam_lib.php). */
    /* C2: OK nur, solange der Plan gilt (bw_ok_gilt()). */
    return sprintf('BEWAESSERUNG;OK=%d;ET0=%.2F;GIESSEN=%d;DURCHLAEUFE=%d;NOETIG=%d;REICHT=%d;ALTER=%d;GESPERRT=%d;DECKT=%d;PLANFEST=%d;GEKUERZT=%d',
        (int) bw_ok_gilt($a),
        /* Gruppe 2 (0.9.44, Entwurf bw E4): ohne Verdunstung -1 statt 0 - eine 0 sieht in Loxone aus wie
         * ein Tag ohne Verdunstung (-1-Regel, auch ueber MQTT). */
        isset($a['et0']) && $a['et0'] !== null ? (float) $a['et0'] : -1.0,
        (int) ($durchlaeufe > 0),
        $durchlaeufe,
        (int) (isset($plan['noetige_durchlaeufe']) ? $plan['noetige_durchlaeufe'] : 0),
        (int) (isset($plan['reicht']) ? $plan['reicht'] : 0),
        bw_alter(),
        (int) (isset($sp['aktiv']) ? $sp['aktiv'] : 0),
        (int) (isset($plan['ventilzeit_deckt']) ? $plan['ventilzeit_deckt'] : 0),
        (int) (!empty($fest)),
        bw_gekuerzt_min($a));
}

/**
 * Die Zeile fuer eine Zone - oder ein NAMED Grund, warum es keine gibt.
 *
 * Bis 0.9.0 gab diese Funktion in beiden Faellen null zurueck: wenn es die
 * Zone nicht gibt UND wenn ihre Berechnung fehlgeschlagen ist. Der Endpunkt
 * meldete daraufhin beide Male ZONE_UNBEKANNT. Wer das in Loxone sah, suchte
 * einen Tippfehler im Zonennamen - waehrend in Wahrheit der Boden
 * unmoeglich eingetragen war oder noch nie gerechnet wurde.
 *
 * Rueckgabe: die Zeile, oder array('_grund' => …) mit einem der Gruende
 *   ZONE_UNBEKANNT       diesen Schluessel gibt es nicht
 *   NOCH_NICHT_GERECHNET es liegt ueberhaupt kein Abbild vor
 *   BERECHNUNGSFEHLER    die Zone gibt es, aber sie liess sich nicht rechnen
 */
function bw_zonenzeile($schluessel)
{
    $a = bw_abbild();
    $z = isset($a['zonen'][$schluessel]) ? $a['zonen'][$schluessel] : null;
    if (!is_array($z)) {
        // Steht der Schluessel wenigstens in der Zonenliste? Dann ist es kein
        // falscher Name, sondern ein fehlendes Ergebnis.
        foreach (bw_zonen() as $bekannt) {
            if (isset($bekannt['schluessel'])
                && (string) $bekannt['schluessel'] === (string) $schluessel) {
                return array('_grund' => empty($a['ts'])
                    ? 'NOCH_NICHT_GERECHNET' : 'BERECHNUNGSFEHLER',
                    '_text' => empty($a['ts'])
                        ? 'Die Zone ist eingerichtet, aber es hat noch kein Rechengang '
                          . 'stattgefunden. Reiter Test, Knopf "Jetzt rechnen".'
                        : 'Die Zone ist eingerichtet, liess sich aber nicht rechnen. '
                          . 'Der Grund steht im Reiter Logdateien.');
            }
        }
        return array('_grund' => 'ZONE_UNBEKANNT',
                     '_text' => 'Diesen Zonenschluessel gibt es nicht. Die gueltigen '
                              . 'stehen im Reiter Zonen.');
    }
    if (empty($z['ok'])) {
        return array('_grund' => 'BERECHNUNGSFEHLER',
                     '_text' => trim((string) (isset($z['meldung']) ? $z['meldung'] : ''))
                              ?: 'Die Zone liess sich nicht rechnen - Einzelheiten im '
                               . 'Reiter Logdateien.');
    }
    // SEKUNDEN und DURCHLAEUFE sind neu in 0.9.7. SEKUNDEN gehoert auf Tv1 bis
    // Tv8 des Bewaesserungsbausteins (unter "Erweiterte Parameter", als Eingang
    // eingeblendet). Einen Eingang fuer die Zahl der Durchlaeufe hat der Baustein
    // nicht - MaxP ist ein Regenparameter (Welle Bild 11 VOLL, in Config
    // abgelesen): ein Start ist ein Durchlauf aller Zonen, die Seite
    // "Bewaesserung" startet bis zur geplanten Zahl neu. GEGOSSEN meldet zurueck, was
    // das Plugin fuer diese Zone verbucht hat - damit laesst sich die eigene
    // Rueckmeldung gegenpruefen, ohne in Dateien zu sehen.
    $a2 = bw_abbild();
    /* Der eingefrorene Plan gilt AUCH je Zone - siehe veroeffentlichen()
     * in bin/bewaesserung_dienst.py. Bis 0.9.21 nahm diese Zeile immer den
     * frisch gerechneten Plan, waehrend bw_durchlaeufe() daneben die Zahl
     * des eingefrorenen lieferte. */
    $jz = array();
    if (isset($a2['nachtplan']['je_zone'][$schluessel])
        && is_array($a2['nachtplan']['je_zone'][$schluessel])) {
        $jz = $a2['nachtplan']['je_zone'][$schluessel];
    }
    if (!$jz && isset($a2['plan']['je_zone'][$schluessel])
        && is_array($a2['plan']['je_zone'][$schluessel])) {
        $jz = $a2['plan']['je_zone'][$schluessel];
    }
    /* %F statt %f aus demselben Grund wie in bw_statuszeile() (Fall L1b).
     * C2 (Durchgang 30.09.2026): OK folgt dem Plan als Ganzem - bis 0.9.34
     * stand hier fest OK=1, auch mit einem Plan von vorgestern oder bei
     * ausgefallener Wetterquelle. Die Werte bleiben stehen (der letzte gute
     * Plan, Entscheidung Frage 6/11); OK sagt, ob er gilt. */
    return sprintf('ZONE;OK=%d;DEFIZIT=%.1F;FUELLSTAND=%.0F;BEDARF=%.1F;LITER=%.0F;MINUTEN=%.0F;GEMESSEN=%d;SEKUNDEN=%d;DURCHLAEUFE=%d;GEGOSSEN=%.1F',
        (int) bw_ok_gilt($a2),
        (float) $z['dr'], (float) $z['fuellstand'], (float) $z['bedarf_mm'],
        (float) (isset($z['liter']) ? $z['liter'] : 0),
        (float) (isset($z['minuten']) ? $z['minuten'] : 0),
        (int) (isset($z['rate_gemessen']) ? $z['rate_gemessen'] : 0),
        (int) (isset($jz['sekunden_soll']) ? $jz['sekunden_soll'] : 0),
        (int) (isset($jz['durchlaeufe']) ? $jz['durchlaeufe'] : 0),
        (float) (isset($z['gegossen_mm']) && $z['gegossen_mm'] !== null
                 ? $z['gegossen_mm'] : 0));
}

function bw_selbsttest_ausgabe()
{
    $p = bw_paths();
    $s = $p['bindir'] . '/dienst.sh';
    /* O14 (Durchgang 30.09.2026): der Text ueber bw_t(). */
    if (!is_file($s)) { return sprintf(bw_t('ALLG.DIENST_SH_FEHLT'), $s); }
    $a = array(); $c = 0;
    // Der Pfad wird als ARGUMENT maskiert. Die Maskierung fuer eine ganze
    // Kommandozeile laesst ein Leerzeichen im Pfad unangetastet, und der
    // Aufruf zerfiele in zwei Worte.
    @exec(escapeshellarg($s) . ' selbsttest 2>&1', $a, $c);
    return implode("\n", $a);
}

function bw_jetzt_rechnen()
{
    $p = bw_paths();
    $s = $p['bindir'] . '/dienst.sh';
    if (!is_file($s)) { return array(0, sprintf(bw_t('ALLG.DIENST_SH_FEHLT'), $s)); }
    $a = array(); $c = 0;
    @exec(escapeshellarg($s) . ' einmal 2>&1', $a, $c);
    return array($c === 0 ? 1 : 0, implode("\n", $a));
}

function bw_vorlage()
{
    $p = bw_paths();
    $host = bw_host();
    $token = bw_token();
    $cmds = array();
    foreach (bw_status_felder() as $feld => $info) {
        /* O11 (Durchgang 30.09.2026): kurzer Kommentar (hoechstens 40
         * Zeichen, BW_KOMMENTAR), Art, Grenzen und Einheit nach der
         * Massvorlage (bw_vorlage_art()). */
        $art = bw_vorlage_art($feld);
        $cmds[] = array(
            'title'   => isset($info[2]) ? $info[2] : ('BEW_' . $feld),
            'comment' => bw_kommentar_kurz(bw_t('BW_KOMMENTAR.' . $feld)),
            'signed'  => $art[0], 'analog' => $art[1],
            'min'     => $art[2], 'max' => $art[3], 'unit' => $art[4],
            // Das Semikolon gehoert ins Suchmuster: jedes Feld steht hinter
            // einem ';', und ein kuenftiger Feldname, der auf einen
            // bestehenden endet, traefe sonst die falsche Stelle. Gemessen
            // kollidiert heute nichts - es ist Vorsorge fuer das naechste
            // Feld, und drei Linien im Bestand halten es schon so.
            'check'   => bw_check($feld),
        );
    }
    return array('bewaesserung_status.xml', bw_xml_virtual_in_http(array(
        /* O14: Titel und Kommentar ueber bw_t(); der Kommentar hoechstens
         * 40 Zeichen (O11). */
        'title'   => bw_vorlage_titel_status(),
        'address' => 'http://' . $host . '/plugins/' . $p['plugin']
                   . '/index.php?token=' . $token . '&aktion=status',
        'polling' => '300',
        'comment' => bw_kommentar_kurz(sprintf(bw_t('LOX.VORLAGE_KOMMENTAR'), date('d.m.Y'))),
    ), $cmds));
}


/**
 * Eine Zeile ins Protokoll.
 *
 * LOCK_EX ist Pflicht: in diese eine Datei schreiben der Python-Dienst, die
 * Oberflaeche und der Miniserver-Endpunkt. Ohne Sperre koennen sich zwei
 * Zeilen ineinander schieben, und im Log stehen Bruchstuecke.
 *
 * Die Rotation macht dieses Skript nur dann, wenn der Dienst NICHT laeuft.
 * Das ist kein Geiz, sondern notwendig: der Python-Dienst haelt die Datei
 * ueber einen RotatingFileHandler dauerhaft geoeffnet und schreibt an eine
 * gemerkte Stelle. Wuerde PHP die Datei unter ihm kuerzen, schriebe Python
 * weiter an die alte Stelle - die Datei bekaeme davor ein Loch aus
 * Null-Bytes und waere im Log-Betrachter unlesbar. Laeuft der Dienst, ist
 * die Rotation ohnehin seine Aufgabe; er tut sie bei derselben Groesse.
 */
function bw_log($text)
{
    $p = bw_paths();
    if (!is_dir($p['logdir'])) {
        @mkdir($p['logdir'], 0775, true);
    }
    // Ohne diese Zeile oeffnet das Tor unten in einem langlebigen
    // Prozess nie: filesize() sieht die erste Groesse und danach keine
    // neue. Das clearstatcache UNTER der Sperre hilft dann nicht mehr,
    // weil es nie erreicht wird. Gemessen 29.08.2026 unter PHP 7.4.33.
    clearstatcache(true, $p['log']);
    if (is_file($p['log']) && filesize($p['log']) > 512000 && bw_dienst_pid() === 0) {
        $fp = @fopen($p['log'], 'c+');
        if ($fp !== false) {
            if (@flock($fp, LOCK_EX)) {
                clearstatcache(true, $p['log']);
                if (filesize($p['log']) > 512000) {
                    $inhalt = stream_get_contents($fp, -1, 0);
                    $rest = array_slice(explode("\n", (string) $inhalt), -400);
                    ftruncate($fp, 0);
                    rewind($fp);
                    fwrite($fp, implode("\n", $rest) . "\n");
                    fflush($fp);
                }
                @flock($fp, LOCK_UN);
            }
            fclose($fp);
        }
    }
    @file_put_contents($p['log'], '[' . date('Y-m-d H:i:s') . '] ' . $text . "\n",
                       FILE_APPEND | LOCK_EX);
}

/**
 * Eine Nutzlast im Ecowitt-Uploadformat in ein Verzeichnis wandeln.
 *
 * Zwilling von _feldliste_lesen() in bin/quellen.py - dieselbe Regel, damit
 * Oberflaeche und Dienst dasselbe sehen. Ein GW3000A sendet ueber MQTT kein
 * JSON, sondern 'PASSKEY=...&tempf=63.50&humidity=88&...'.
 */
function bw_feldliste_lesen($text)
{
    $text = trim((string) $text);
    if (strpos($text, '=') === false || strlen($text) > 20000) { return null; }
    $teile = array();
    foreach (explode('&', $text) as $t) {
        if (strpos($t, '=') === false) { continue; }
        $teile[] = $t;
    }
    if (count($teile) < 2) { return null; }
    $aus = array();
    foreach ($teile as $t) {
        list($k, $v) = array_pad(explode('=', $t, 2), 2, '');
        $k = trim($k);
        if ($k === '' || strpos($k, ' ') !== false) { return null; }
        $aus[$k] = urldecode($v);
    }
    return $aus;
}

/**
 * Aus dem, was zuletzt im Broker ankam, einen Zuordnungsvorschlag bilden.
 *
 * Quelle ist roh.json - die Datei, die der Dienst bei jedem Rechengang mit
 * den zuletzt empfangenen Nutzlasten schreibt. Vorgeschlagen wird nur, was
 * die gemessene Feldtabelle hergibt; alles Uebrige wird aufgelistet, damit
 * man es von Hand zuordnen kann.
 *
 * Der Vorschlag traegt das WIRKLICHE Thema, nicht den Platzhalter der
 * Vorlage - genau die Handarbeit, die er ersparen soll.
 */
function bw_broker_erkennen()
{
    $roh = bw_json_lesen(bw_paths()['datadir'] . '/roh.json');
    $mqtt = isset($roh['mqtt']) && is_array($roh['mqtt']) ? $roh['mqtt'] : array();
    $vor = bw_vorlagen();
    $tab = isset($vor['kennungen']['ecowitt_mqtt']['felder'])
        ? $vor['kennungen']['ecowitt_mqtt']['felder'] : array();

    $felder = array();
    $blaetter = array();
    foreach ($mqtt as $thema => $eintrag) {
        $last = (string) (isset($eintrag['nutzlast']) ? $eintrag['nutzlast'] : '');
        if ($last === '') { continue; }
        $fl = bw_feldliste_lesen($last);
        if ($fl !== null) {
            foreach ($fl as $k => $v) {
                $blaetter[] = array('thema' => $thema, 'pfad' => $k,
                                    'wert' => $v, 'einheit' => '');
                if (!isset($tab[$k])) { continue; }
                foreach (bw_tabelle($tab[$k]['groessen']) as $g => $unused) {
                    $felder[$g] = array('thema' => $thema, 'pfad' => $k,
                                        'wert' => $v,
                                        'einheit' => (string) $tab[$k]['einheit']);
                }
            }
            continue;
        }
        $j = json_decode($last, true);
        if (is_array($j)) {
            foreach (bw_blaetter($j) as $b) {
                $blaetter[] = array('thema' => $thema, 'pfad' => $b['pfad'],
                                    'wert' => $b['wert'], 'einheit' => $b['einheit']);
            }
            continue;
        }
        // Eine blanke Zahl: das Thema selbst ist der Wert.
        $blaetter[] = array('thema' => $thema, 'pfad' => '',
                            'wert' => $last, 'einheit' => '');
    }
    return array('felder' => $felder, 'blaetter' => $blaetter,
                 'themen' => count($mqtt));
}

/**
 * Der Verlauf als Liste - juengster Tag zuerst.
 *
 * Die Datei haelt bis zu 400 Tage, und bis 0.9.6 wurde sie an genau einer
 * Stelle benutzt: um die Tage zu ZAEHLEN. Der Reiter Verlauf zeigt sie
 * jetzt, samt der Bewaesserung je Zone und der Kennzeichnung, welche Tage
 * nachgetragen wurden.
 */
function bw_verlauf_tage($hoechstens = 60)
{
    $v = bw_verlauf();
    $tage = isset($v['tage']) && is_array($v['tage']) ? $v['tage'] : array();
    krsort($tage);
    $aus = array();
    foreach ($tage as $datum => $t) {
        if (count($aus) >= (int) $hoechstens) { break; }
        $bew = isset($t['bewaesserung']) && is_array($t['bewaesserung'])
            ? $t['bewaesserung'] : array();
        $aus[] = array(
            'datum'   => (string) $datum,
            'et0'     => isset($t['et0']) ? (float) $t['et0'] : null,
            'regen'   => isset($t['regen']) ? (float) $t['regen'] : null,
            'quelle'  => (string) (isset($t['quelle']) ? $t['quelle'] : ''),
            'guete'   => (string) (isset($t['guete']) ? $t['guete'] : ''),
            'nachgetragen' => !empty($t['nachgetragen']) ? 1 : 0,
            'bewaesserung' => $bew,
            'bew_summe'    => array_sum(array_map('floatval', $bew)),
        );
    }
    return $aus;
}

/** Fehlt im Verlauf ein Tag zwischen dem aeltesten und heute? */
function bw_verlauf_luecken()
{
    $v = bw_verlauf();
    $tage = isset($v['tage']) && is_array($v['tage']) ? array_keys($v['tage']) : array();
    if (count($tage) < 2) { return 0; }
    sort($tage);
    $von = strtotime($tage[0]);
    $bis = strtotime(date('Y-m-d'));
    if ($von === false || $bis === false || $bis < $von) { return 0; }
    $soll = (int) round(($bis - $von) / 86400) + 1;
    return max(0, $soll - count($tage));
}

/**
 * Jedes Blatt einer JSON-Antwort mit Pfad, Wert und erkannter Einheit.
 *
 * Das ist die Antwort auf die Frage "was soll ich hier eintragen": statt
 * einen Pfad zu raten, sieht man die Antwort des eigenen Geraets mit den
 * Pfaden daneben, die dorthin fuehren.
 *
 * Wo eine Liste Eintraege mit einem Feld 'id' enthaelt, wird der Pfad je
 * KENNUNG gebildet ('rain[id=0x10].val') statt je Stellung - die Stellung
 * verschiebt sich, sobald ein Sensor dazukommt.
 */
function bw_blaetter($daten, $pfad = '', &$aus = array(), $tiefe = 0)
{
    if ($tiefe > 6) { return $aus; }
    if (is_array($daten)) {
        $liste = array_keys($daten) === range(0, count($daten) - 1);
        foreach ($daten as $k => $w) {
            if ($liste) {
                $kennung = (is_array($w) && isset($w['id'])) ? (string) $w['id'] : null;
                $teil = $kennung !== null
                    ? '[id=' . $kennung . ']' : '[' . (int) $k . ']';
                bw_blaetter($w, $pfad . $teil, $aus, $tiefe + 1);
            } else {
                bw_blaetter($w, ($pfad === '' ? '' : $pfad . '.') . $k, $aus, $tiefe + 1);
            }
        }
        return $aus;
    }
    $wert = (string) $daten;
    // Die Einheit steht bei Ecowitt im Wert selbst ('2.3 m/s', '0.00 W/m2').
    $einheit = '';
    if (preg_match('#-?[0-9]+(?:[.,][0-9]+)?\s*([A-Za-z%/0-9]+)$#', trim($wert), $m)) {
        $einheit = $m[1];
    }
    $aus[] = array('pfad' => $pfad, 'wert' => $wert, 'einheit' => $einheit);
    return $aus;
}

/**
 * Aus einer abgeholten Antwort einen Zuordnungsvorschlag bilden.
 *
 * Vorgeschlagen wird NUR, was belegt ist: die Kennungstabelle in
 * templates/quellen.json ist an einem Geraet gegen die Hersteller-App
 * gemessen und traegt Quelle und Stand. Was dort nicht steht, bleibt offen -
 * geraten wird nichts.
 *
 * Rueckgabe: array(felder => [groesse => [pfad, wert]], blaetter => [...])
 */
function bw_antwort_erkennen($daten)
{
    $vor = bw_vorlagen();
    $ken = isset($vor['kennungen']) && is_array($vor['kennungen'])
        ? $vor['kennungen'] : array();
    $eco = isset($ken['ecowitt']) && is_array($ken['ecowitt']) ? $ken['ecowitt'] : array();
    $zu  = isset($ken['zuordnung']) && is_array($ken['zuordnung']) ? $ken['zuordnung'] : array();

    $felder = array();
    foreach ($eco as $liste => $eintraege) {
        if (!isset($daten[$liste]) || !is_array($daten[$liste])) { continue; }
        foreach ($eintraege as $kennung => $was) {
            foreach ($daten[$liste] as $e) {
                if (!is_array($e) || !isset($e['id'])) { continue; }
                if (strcasecmp((string) $e['id'], (string) $kennung) !== 0) { continue; }
                $name = (string) $was['groesse'];
                $ziele = isset($zu[$name]) ? (array) $zu[$name] : array($name);
                foreach ($ziele as $g) {
                    $felder[$g] = array(
                        'pfad'    => $liste . '[id=' . $kennung . '].val',
                        'wert'    => (string) (isset($e['val']) ? $e['val'] : ''),
                        'einheit' => (string) $was['einheit'],
                        'kennung' => (string) $kennung,
                    );
                }
                break;
            }
        }
    }
    return array('felder' => $felder, 'blaetter' => bw_blaetter($daten));
}

/* ---------------- Dienst ---------------- *//* ---------------- Dienst ---------------- */

/**
 * Die Benutzer, denen ein eigener Dienst gehoeren kann.
 *
 * loxberry, weil bin/plugins/<x>/dienst.sh sich vor allem anderen dorthin
 * herunterstuft; dazu der Benutzer, unter dem diese Seite laeuft - was sie
 * selbst gestartet hat, gehoert ihr. Gelesen wird /etc/passwd statt
 * posix_getpwnam(): die POSIX-Erweiterung ist auf einem LoxBerry nicht
 * zugesichert. is_readable() VOR dem Lesen, damit der Pruefstand unter
 * Windows - ohne /etc/passwd und ohne /proc - keine Warnung erzeugt; ein
 * Fehlalarm bei jedem Lauf ist eine abgeschaltete Pruefung.
 * Bauart: LoxBerry-Plugin-Chromecast4lox-1.3.11 (cc_dienst_uids).
 */
function bw_dienst_uids()
{
    static $u = null;
    if ($u !== null) {
        return $u;
    }
    $u = array();
    $eigen = @getmyuid();
    if ($eigen !== false) {
        $u[] = (int) $eigen;
    }
    $zeilen = is_readable('/etc/passwd')
        ? @file('/etc/passwd', FILE_IGNORE_NEW_LINES) : false;
    if (is_array($zeilen)) {
        foreach ($zeilen as $z) {
            $f = explode(':', $z);
            if (isset($f[2]) && $f[0] === 'loxberry') {
                $u[] = (int) $f[2];
                break;
            }
        }
    }
    $u = array_values(array_unique($u));
    return $u;
}

/**
 * ALLE Prozesse dieses Dienstes - argumentweise erkannt.
 *
 * Ein Treffer hat GENAU zwei Argumente: einen python-Interpreter und den
 * vollen Dienstpfad DIESES Plugin-Ordners; dazu gehoert er einem der
 * Benutzer aus bw_dienst_uids(). Dieselbe Regel wie in bin/dienst.sh und
 * preupgrade.sh.
 *
 * Bis 0.9.29 entschied hier eine Teilzeichenkette ueber die ganze
 * Befehlszeile ("bewaesserung_dienst.py" irgendwo darin). Das haelt auch
 * einen Editor mit der Datei offen, ein 'tail -f' darauf und den Dienst
 * eines zweiten Plugin-Ordners (LoxBerry haengt bei einer zweiten
 * Installation _01 an) fuer den eigenen Dienst. Und es sah immer nur EINEN
 * Prozess: liefen nach einem Update zwei, blieb einer unsichtbar.
 *
 * Rein lesend - diese Datei wird auch aus dem unangemeldeten Endpunkt
 * eingebunden, und der legt nichts an und raeumt nichts weg.
 *
 * Rueckgabe: aufsteigend sortierte Liste von Prozessnummern.
 */
function bw_dienst_pids()
{
    $skript = bw_paths()['bindir'] . '/bewaesserung_dienst.py';
    $uids = bw_dienst_uids();
    $aus = array();
    // Die Frage nach /proc wird gestellt, bevor opendir() sie mit einer
    // Warnung beantwortet (Pruefstand unter Windows, siehe oben).
    if (!is_dir('/proc')) {
        return $aus;
    }
    $d = @opendir('/proc');
    if ($d === false) {
        return $aus;
    }
    while (($e = readdir($d)) !== false) {
        if (!preg_match('/^[0-9]+$/', $e)) {
            continue;
        }
        $roh = @file_get_contents('/proc/' . $e . '/cmdline');
        if ($roh === false || $roh === '') {
            continue;
        }
        $args = explode("\0", rtrim($roh, "\0"));
        // Genau zwei Argumente: ein drittes waere '--einmal' oder
        // '--selbsttest' und damit ein kurzer Lauf, kein Dauerlaeufer.
        if (count($args) !== 2 || $args[1] !== $skript) {
            continue;
        }
        $i = basename($args[0]);
        if ($i !== 'python' && $i !== 'python3' && strpos($i, 'python3.') !== 0) {
            continue;
        }
        $besitzer = @fileowner('/proc/' . $e);
        if ($besitzer === false || !in_array((int) $besitzer, $uids, true)) {
            continue;
        }
        $aus[] = (int) $e;
    }
    closedir($d);
    sort($aus);
    return $aus;
}

/**
 * Laeuft der Dienst? Rueckgabe: PID oder 0.
 *
 * Die PID-Datei bleibt die erste Frage - steht ihre Nummer unter den
 * argumentweise bestaetigten Treffern, ist sie die Antwort. Sonst gilt der
 * erste Treffer. Eine PID-Datei, die ins Leere zeigt, bleibt liegen: das
 * Aufraeumen ist Sache von dienst.sh, nicht der Oberflaeche.
 */
function bw_dienst_pid()
{
    $pids = bw_dienst_pids();
    if (!$pids) {
        return 0;
    }
    $f = bw_paths()['datadir'] . '/dienst.pid';
    if (is_file($f)) {
        $eingetragen = (int) trim((string) @file_get_contents($f));
        if (in_array($eingetragen, $pids, true)) {
            return $eingetragen;
        }
    }
    return $pids[0];
}

function bw_dienst_soll()
{
    return is_file(bw_paths()['datadir'] . '/soll_laufen') ? 1 : 0;
}

/**
 * Liegt die Marke "Aktualisierung laeuft"?
 *
 * Rueckgabe array(liegt, gueltig, alter). "liegt" sagt, ob die Datei da ist,
 * "gueltig", ob bin/dienst.sh deswegen jeden Start abweist und die
 * Oberflaeche nur einen Hinweis zeigt. Beides getrennt: eine
 * liegengebliebene Marke ist ein anderer Befund als eine laufende
 * Aktualisierung.
 *
 * Die Datei liegt NEBEN dem Datenordner (data/plugins/<ordner>.upgrade_laeuft),
 * weil purge_installation den Ordner beim Upgrade abraeumt. Die Regel ist
 * dieselbe wie in bin/dienst.sh, marke_sperrt(): gueltig von -300 bis 3600 s
 * Alter; aelter, mehr als 300 s aus der Zukunft, leer oder unlesbar gilt sie
 * nicht. Wer eine der beiden Stellen aendert, aendert beide.
 *
 * Die 300 s Vorlauf: die Uhr kann ein Stueck zurueckspringen, nachdem
 * preupgrade.sh die Marke gesetzt hat (in WSL gemessen bis 0,64 s;
 * VolkswagenID 0.9.23 fuehrt dieselben 300 s). Bis 0.9.30 galt hier jede
 * Sekunde Zukunft als "gilt nicht" - die Seite war dann fuer einen
 * Augenblick offen (Pruefung-Bewaesserung-0.9.31, F15a).
 *
 * preg_match statt ctype_digit: ctype ist nicht zugesichert (Regeln/02).
 * Bauart: LoxBerry-Plugin-Govee-0.9.19 (gv_upgrade_marke).
 */
function bw_upgrade_marke()
{
    $p = bw_paths();
    if ($p['home'] === '') {
        return array(0, 0, -1);
    }
    $f = $p['home'] . '/data/plugins/' . $p['plugin'] . '.upgrade_laeuft';
    clearstatcache(true, $f);
    if (!is_file($f)) {
        return array(0, 0, -1);
    }
    $roh = trim((string) @file_get_contents($f));
    if ($roh === '' || !preg_match('/^[0-9]{1,12}$/', $roh)) {
        return array(1, 0, -1);
    }
    $alter = time() - (int) $roh;
    if ($alter < -300 || $alter > 3600) {
        return array(1, 0, $alter);
    }
    return array(1, 1, $alter);
}

/** $befehl ist 'start', 'stop' oder 'restart'. Rueckgabe: array(ok, Ausgabe) */
function bw_dienst($befehl)
{
    if (!in_array($befehl, array('start', 'stop', 'restart'), true)) {
        return array(0, bw_t('ALLG.BEFEHL_UNBEKANNT'));
    }
    $skript = bw_paths()['bindir'] . '/dienst.sh';
    if (!is_file($skript)) {
        return array(0, sprintf(bw_t('ALLG.DIENST_SH_FEHLT'), $skript));
    }
    $ausgabe = array();
    $code = 0;
    // Der Pfad wird als ARGUMENT maskiert, nicht als Kommandozeile -
    // dieselbe Lehre wie bei den beiden Aufrufen weiter oben: die
    // Kommandozeilen-Maskierung laesst ein Leerzeichen im Pfad
    // unangetastet, und der Aufruf zerfiele in zwei Worte.
    @exec(escapeshellarg($skript) . ' ' . escapeshellarg($befehl) . ' 2>&1', $ausgabe, $code);
    return array($code === 0 ? 1 : 0, implode("\n", $ausgabe));
}

/* Eine Befehlswarteschlange gibt es in dieser Linie NICHT. Hier stand bis
 * 0.9.32 ein Kopfkommentar "Befehlswarteschlange" ohne Funktion darunter
 * (Rest einer Vorlage). Der Endpunkt webfrontend/html/index.php liest nur;
 * die Knoepfe rufen bin/dienst.sh unmittelbar (start, stop, restart,
 * einmal) und bekommen dessen Antwort - es wird nichts eingereiht, das
 * ein spaeter startender Dienst abarbeiten koennte (Nachlese 24.09.2026,
 * Muster 5: gelesen, kein Befund). */


function bw_mqtt_zustand()
{
    $p = bw_paths();
    $leer = array('gefunden' => 0, 'autostart' => 0, 'fassung' => 0, 'udpport' => 0, 'broker' => '',
                  'brokerport' => '', 'user' => '', 'pw_gesetzt' => 0,
                  'lokal' => 0);
    if ($p['home'] === '') {
        return $leer;
    }
    $gen = bw_json_lesen($p['home'] . '/config/system/general.json');
    $m = array();
    if (isset($gen['Mqtt']) && is_array($gen['Mqtt'])) {
        $m = $gen['Mqtt'];
    } elseif (isset($gen['mqtt']) && is_array($gen['mqtt'])) {
        $m = $gen['mqtt'];
    }
    if (!$m) {
        return $leer;
    }
    $hol = function ($gross, $klein) use ($m) {
        if (isset($m[$gross])) {
            return $m[$gross];
        }
        return isset($m[$klein]) ? $m[$klein] : '';
    };
    return array(
        'gefunden'   => 1,
        'autostart'  => in_array((string) $hol('Gatewayautostart', 'gatewayautostart'), array('1', 'true'), true) ? 1 : 0,
        /* Die FASSUNG des MQTT-Gateways, ab Werk 1. Sie entscheidet, was der
         * Anwender eintragen muss: unter V1 jedes Thema von Hand, ab V2
         * erscheint die Themengruppe von selbst in den Subscriptions.
         * 0 heisst "nicht feststellbar" - dann wird nichts behauptet,
         * sondern es werden beide Faelle genannt. */
        'fassung'    => (int) $hol('Gatewayversion', 'gatewayversion'),
        'udpport'    => (int) $hol('Udpinport', 'udpinport'),
        'broker'     => (string) $hol('Brokerhost', 'brokerhost'),
        'brokerport' => (string) $hol('Brokerport', 'brokerport'),
        'user'       => (string) $hol('Brokeruser', 'brokeruser'),
        /* NUR die Frage 'ist eines hinterlegt', nicht das Kennwort. Kein
         * Aufrufer im Webfrontend hat es je gelesen; ein Geheimnis, das
         * man nicht holt, kann keine Fehlerausgabe ausplaudern. Der
         * Dienst holt es sich selbst aus derselben general.json. */
        'pw_gesetzt' => trim((string) $hol('Brokerpass', 'brokerpass')) !== '' ? 1 : 0,
        'lokal'      => in_array((string) $hol('Uselocalbroker', 'uselocalbroker'), array('1', 'true'), true) ? 1 : 0,
    );
}

/**
 * Der Hinweis zum MQTT-Abo - in der Fassung, die zum GATEWAY passt.
 *
 * Bis hierher stand an den Ausgabestellen unbedingt "Ohne diesen Eintrag
 * kommt am Miniserver nichts an". Das gilt fuer Gateway V1, wo jedes Thema
 * von Hand einzutragen ist. Ab V2 erscheint die Themengruppe von selbst in
 * den Subscriptions - der Satz schickte jeden V2-Anwender zu einem
 * Eingabeplatz, den es nicht gibt.
 *
 * Drei Ausgaenge, nicht zwei: ist die Fassung nicht feststellbar, werden
 * BEIDE Faelle genannt statt einer behauptet.
 */
function bw_abo_text()
{
    $m = bw_mqtt_zustand();
    $f = isset($m['fassung']) ? (int) $m['fassung'] : 0;
    if ($f <= 0) {
        return bw_t('MQTT.ABO_UNBEKANNT');
    }
    $gemessen = ' <span class="sm-mono">'
              . sprintf(bw_t('MQTT.ABO_GEMESSEN'), $f) . '</span>';
    /* M3: unter V1 liest das Gateway die mitgelieferte Abodatei. Traegt sie
     * das geltende Praefix, ist nichts einzutragen. */
    if ($f < 2) {
        $cfg = bw_config(false);
        $ab = bw_abo_datei(isset($cfg['mqtt_topic']) ? $cfg['mqtt_topic'] : 'bewaesserung');
        if ($ab[1]) {
            return bw_t('MQTT.ABO_MITGELIEFERT') . $gemessen;
        }
    }
    return bw_t($f >= 2 ? 'MQTT.ABO_V2' : 'MQTT.ABO_WARNUNG') . $gemessen;
}


/* ==================================================================
 * Loxone-Vorlagen
 *
 * Nachbau der Bausteine aus LoxBerry::LoxoneTemplateBuilder; das Modul gibt es
 * nur in Perl. Attributreihenfolge, CRLF als Zeilenende und der Tabulator vor
 * den Kindelementen entsprechen dem Original. Wortgleich uebernommen aus
 * LoxBerry-Plugin-APC-UPS-1.0.0 (ap_xml_virtual_in_http) - nicht neu
 * geschrieben, weil die Fassung dort geprueft ist.
 * ================================================================== */



/* ==================================================================
 * O1 (Durchgang 30.09.2026): Post/Redirect/Get mit Einmalmeldung.
 *
 * Bis 0.9.34 antwortete jeder POST-Zweig mit fertigem HTML. Ein F5 schickte
 * denselben POST noch einmal: "Neues Token" erzeugte ein zweites Token (die
 * gerade in Loxone eingetragene Adresse war sofort wieder ungueltig), und
 * Dienst-Neustart, "Jetzt rechnen" und das Zurueckspielen liefen doppelt
 * (Pruefbericht Oberflaeche, Befund 1). Jetzt endet jeder POST mit 303;
 * was die Seite danach zeigen soll, liegt in data/plugins/<x>/einmalmeldung.json
 * (0600), wird nur beim GET gelesen und sofort geloescht, und eine Datei
 * aelter als 120 s wird verworfen. Muster: Regeln/04, Docker NG 1.3.5,
 * Raumklima 0.11.8.
 * ================================================================== */
/* ==================================================================
 * X-2 (Verbesserungsbau 30.09.2026; Regeln/04 "Nach einer Beanstandung
 * stehen die eingetippten Werte wieder im Formular")
 *
 * Nur nach einer Beanstandung, nur das eine Formular und nur seine Felder.
 * Tabellenfelder reisen als 'name[schluessel]'. Nie ein Geheimnis: das
 * Token der Ecowitt-Weiche steht in keiner Liste (es wird nur markiert).
 * ================================================================== */

/** Die Felder je Formular: array(text => [...], haken => [...]). */
function bw_eingabe_felder($form)
{
    $felder = array(
        'settings' => array(
            'text'  => array('breite', 'laenge', 'hoehe', 'wind_hoehe', 'vorschautage',
                             'regen_anteil', 'wirkungsgrad', 'takt', 'zonendauer_s',
                             'pause_min', 'fenster_von', 'fenster_bis', 'max_durchlaeufe',
                             'zonendauer_max_s', 'rechenzeit', 'frost_c', 'wind_kmh_max',
                             'regen_mmh_max', 'hoechstalter', 'melden_limit_tage',
                             'melden_station_tage', 'ecowitt_ordner',
                             'gardena_ordner', 'gardena_max_min',
                             'zisterne_einheit', 'zisterne_volumen_l', 'zisterne_reserve_prozent'),
            'haken' => array('kuestennah', 'luecken_fuellen', 'plan_festhalten', 'frost_ein',
                             'wind_ein', 'regen_ein', 'melden_ein', 'ecowitt_regen',
                             'gardena_ein', 'gardena_token_loeschen'),
        ),
        'mqtt' => array('text' => array('mqtt_topic', 'befehl_ventil_max_min'),
                        'haken' => array('mqtt_ein', 'befehle_mqtt_ein', 'befehl_ventil_ein')),
        'pause' => array('text' => array('pause_tage'), 'haken' => array()),
        'quellen_weg' => array('text' => array('http_url', 'mqtt_thema'), 'haken' => array()),
        'quellen' => array('text' => array('weg', 'thema', 'pfad', 'einheit'), 'haken' => array()),
        'zonen' => array(
            'text'  => array('z_name', 'z_schluessel', 'z_flaeche', 'z_bepflanzung', 'z_boden',
                             'z_rate', 'z_regner', 'z_mikroklima', 'z_pflanzdatum', 'z_feuchte', 'z_dauer',
                             'z_hoehe_pflanze', 'z_abfluss', 'z_sensor_gewicht', 'z_theta_fc',
                             'z_theta_wp', 'z_giess_thema', 'z_giess_art',
                             'z_ausgabe', 'z_gardena_ventil', 'z_wichtigkeit', 'z_durchfluss'),
            'haken' => array('z_zyklus', 'z_loeschen'),
        ),
        'becher' => array('text' => array('becher', 'becher_min', 'becher_mm'), 'haken' => array()),
    );
    /* Nr. 36 b: die Felder der Sprachausgabe (ansage_x2_felder(), nie die Sprechtoken) und
     * die beiden Anlass-Haken gehoeren zum Formular Einstellungen. */
    // 0.9.46; 0.9.49: Tafel und HomePod dazu. ansage_regeln_formular() beanstandet sie, ohne Eintrag hier ging die Beanstandung samt Eingaben verloren.
    foreach (array_merge(ansage_regeln_x2_felder(), array('ansage_tafel_ein', 'ansage_tafel_namen', 'ansage_homepod_ein', 'ansage_homepod_geraet')) as $bw_xf) {
        $felder['settings'][in_array($bw_xf, array('ansage_ruhe_ein', 'ansage_tafel_ein', 'ansage_homepod_ein'), true) ? 'haken' : 'text'][] = $bw_xf;
    }
    foreach (ansage_x2_felder(bw_ansage_opt()) as $bw_xf) {
        $felder['settings'][substr($bw_xf, -9) === '_loeschen' ? 'haken' : 'text'][] = $bw_xf;
    }
    /* Welle Mehrfach-Ziele (0.9.45): die Tabelle der weiteren Ziele (Felder name[N]) - nur, wenn die Abschrift sie kann. */
    if (bw_mit_zielen()) {
        foreach (array('tts_ziel_art', 'tts_ziel_wo', 'tts_ziel_laut', 'tts_ziel_sprache') as $bw_xf) {
            $felder['settings']['text'][] = $bw_xf;
        }
        foreach (array('tts_ziel_ein', 'tts_ziel_loeschen') as $bw_xf) {
            $felder['settings']['haken'][] = $bw_xf;
        }
    }
    foreach (array_keys(bw_ansage_anlaesse()) as $bw_xf) {
        $felder['settings']['haken'][] = $bw_xf;
    }
    return isset($felder[$form]) ? $felder[$form] : null;
}

/** Nur markiert, nie mitgenommen. */
function bw_eingabe_geheim()
{
    $bw_n = ansage_feldnamen(bw_ansage_opt());
    return array('ecowitt_token', 'gardena_token', $bw_n['alexa_token'], $bw_n['google_token']);
}

/** Der Grundname eines Feldes ('z_name[3]' -> 'z_name'). */
function bw_eingabe_grund($name)
{
    $i = strpos((string) $name, '[');
    return $i === false ? (string) $name : substr((string) $name, 0, $i);
}

/**
 * Die eingetippten Werte eines Formulars aus $_POST, fuer die Einmalmeldung.
 * Ein Wert, der kein gueltiges UTF-8 ist oder laenger als 256 Byte, reist
 * nicht mit (sonst scheiterte json_encode und mit ihm die Umleitung) - das
 * Feld zeigt dann den gespeicherten Stand. Tabellenschluessel nur als Zahl
 * oder [a-z0-9_]{1,40}.
 */
function bw_eingaben_sammeln($form, $beanstandet)
{
    $f = bw_eingabe_felder($form);
    if ($f === null || !$beanstandet) {
        return null;
    }
    $gut = function ($v) {
        return is_string($v) && strlen($v) <= 256 && preg_match('//u', $v) === 1;
    };
    $schl = function ($k) {
        return is_int($k) || preg_match('/^[a-z0-9_]{1,40}$/', (string) $k) === 1;
    };
    $werte = array();
    foreach ($f['text'] as $feld) {
        if (!isset($_POST[$feld])) { continue; }
        if (is_array($_POST[$feld])) {
            foreach ($_POST[$feld] as $k => $v) {
                if ($schl($k) && $gut($v)) { $werte[$feld . '[' . $k . ']'] = $v; }
            }
        } elseif ($gut($_POST[$feld])) {
            $werte[$feld] = $_POST[$feld];
        }
    }
    foreach ($f['haken'] as $feld) {
        if (isset($_POST[$feld]) && is_array($_POST[$feld])) {
            /* Tabellenhaken: nur die angekreuzten stehen im POST; ein
             * fehlender heisst "nicht angekreuzt" (bw_eingabe_an()). */
            foreach ($_POST[$feld] as $k => $v) {
                if ($schl($k)) { $werte[$feld . '[' . $k . ']'] = '1'; }
            }
        } else {
            $werte[$feld] = isset($_POST[$feld]) ? '1' : '';
        }
    }
    return array('form' => $form, 'werte' => $werte,
                 'beanstandet' => array_values(array_unique(array_map('strval', $beanstandet))));
}

/** Die Eingaben aus der Einmalmeldung annehmen (nur bekannte Felder, nur Text).
 *  Ohne Argument: der angenommene Stand. */
function bw_eingaben_setzen($roh = null)
{
    static $ein = array('form' => '', 'werte' => array(), 'beanstandet' => array());
    if ($roh === null) {
        return $ein;
    }
    if (!is_array($roh) || !isset($roh['form']) || !is_string($roh['form'])
        || bw_eingabe_felder($roh['form']) === null) {
        return $ein;
    }
    $f = bw_eingabe_felder($roh['form']);
    $namen = array_merge($f['text'], $f['haken']);
    $werte = array();
    if (isset($roh['werte']) && is_array($roh['werte'])) {
        foreach ($roh['werte'] as $k => $v) {
            if (is_string($v) && in_array(bw_eingabe_grund($k), $namen, true)) {
                $werte[(string) $k] = $v;
            }
        }
    }
    $bean = array();
    if (isset($roh['beanstandet']) && is_array($roh['beanstandet'])) {
        foreach ($roh['beanstandet'] as $b) {
            if (is_string($b) && strlen($b) <= 80
                && in_array(bw_eingabe_grund($b), array_merge($namen, bw_eingabe_geheim()), true)) {
                $bean[] = $b;
            }
        }
    }
    if ($bean) {
        $ein = array('form' => $roh['form'], 'werte' => $werte, 'beanstandet' => $bean);
    }
    return $ein;
}

/** Welches Formular zeigt gerade Eingaben ('' = keines)? */
function bw_eingaben_aktiv()
{
    $ein = bw_eingaben_setzen();
    return $ein['form'];
}

/** Wert eines Feldes: die Eingabe nach einer Beanstandung, sonst der gespeicherte. */
function bw_eingabe($form, $feld, $gespeichert)
{
    $ein = bw_eingaben_setzen();
    if ($ein['form'] === $form && array_key_exists($feld, $ein['werte'])) {
        return $ein['werte'][$feld];
    }
    return $gespeichert;
}

/** Haken: nach einer Beanstandung der abgeschickte Stand, sonst der gespeicherte. */
function bw_eingabe_an($form, $feld, $gespeichert)
{
    $ein = bw_eingaben_setzen();
    if ($ein['form'] === $form) {
        return isset($ein['werte'][$feld]) && $ein['werte'][$feld] === '1';
    }
    return (bool) $gespeichert;
}

/** Das beanstandete Feld wird rot umrandet (Klasse sm-beanstandet). */
function bw_markierung($feld)
{
    $ein = bw_eingaben_setzen();
    return in_array((string) $feld, $ein['beanstandet'], true)
        ? ' class="sm-beanstandet" aria-invalid="true"' : '';
}

function bw_einmalmeldung_pfad()
{
    return bw_paths()['datadir'] . '/einmalmeldung.json';
}

function bw_einmalmeldung_schreiben($daten)
{
    $daten['ts'] = time();
    return bw_json_schreiben(bw_einmalmeldung_pfad(), $daten, 0600);
}

function bw_einmalmeldung_holen()
{
    $pf = bw_einmalmeldung_pfad();
    clearstatcache(true, $pf);
    if (!is_file($pf)) { return array(); }
    $d = bw_json_lesen($pf);
    @unlink($pf);
    if (!is_array($d) || !isset($d['ts']) || abs(time() - (int) $d['ts']) > 120) {
        return array();
    }
    return $d;
}

/* O12 (Durchgang 30.09.2026): der Rechnername fuer Adressen - EINE Stelle
 * fuer Vorlage und Baustein-Liste. */
function bw_host()
{
    return isset($_SERVER['HTTP_HOST']) && $_SERVER['HTTP_HOST'] !== ''
        ? preg_replace('/[^A-Za-z0-9\.\-:]/', '', (string) $_SERVER['HTTP_HOST'])
        : (gethostname() ?: 'loxberry');
}

/**
 * O12 (Durchgang 30.09.2026): die Baustein-Liste aus Schritt 3.
 *
 * Bis 0.9.34 stand sie als feste Tabelle in index.php, mit eigenen Namen
 * (BAUSTEIN.N01 bis N04): im Englischen wich N04 vom Titel der
 * Importvorlage ab, P08 nannte den seit 0.9.22 fortgefallenen Namen
 * BEW_DURCHLAEUFE, #1 bis #4 hiessen "Virtueller Eingang (analog)", die
 * Zeile fuer den virtuellen HTTP-Eingang selbst fehlte, und die
 * Ruecksetzzeit stand fest auf 22:00 (Pruefbericht Oberflaeche, Befund 12).
 * Jetzt: Namen 1 bis 4 aus BW_TITEL - also genau die Titel, die die Vorlage
 * anlegt -, eine Zeile 0 mit Adresse und Abfragezeit, P08 mit dem geltenden
 * Namen, P07 mit fenster_von. Der Reiter Test vergleicht diese Liste mit
 * der erzeugten Vorlage.
 *
 * Rueckgabe: Zeilen array(Nr, Typ (HTML), Name (Klartext), Parameter
 * (HTML), Eingaenge (HTML)).
 *
 * X-10 (0.9.39): die Spalte Eingaenge in der Schreibweise von
 * Werkzeuge/leitungen_setzen.py - "#N" (erster Eingang), "I1 = #N, I2 = #M",
 * Anschlussnamen wie in Loxone Config ("AI1 = #7", "Off = #9") statt Pfeil.
 *
 * Welle Bild 6 (0.9.40): ersetzt durch die Liste des LoxBerry-Plugins Musterprojekts
 * (13 Zeilen, keine Zeile 0 mehr). Der Reiter Test vergleicht die Zeilen 1 bis 3.
 *
 * Welle Bild 11 VOLL (0.9.41): Vollausstattung, zwei Seiten ($seite 1: 46 Zeilen,
 * $seite 2: 18 Zeilen); Schritte, Hinweise und Bild je Seite in bw_baustein_seite().
 */
function bw_baustein_liste($cfg, $token, $seite = 1)
{
    /* Welle Bild 6 (0.9.40, Entscheidung A): die Liste ist die im LoxBerry-Plugins Musterprojekt in Loxone Config
     * gebaute und mit leitungen_setzen.py verbundene (Musterprojekt/baustein_listen.txt) - eine Zeile = ein Baustein.
     * Welle Bild 11 VOLL (0.9.41): ZWEI Seiten, $seite 1 = Abschnitt "Bewaesserung", $seite 2 = "Bewaesserung Zonen"
     * (Beispielzonen Rasen und Beet wie im Musterprojekt). $token bleibt in der Unterschrift (Aufrufer index.php und
     * bw_test.php).
     *
     * Gruppe 2 / MQTT (0.9.44; Entwurf bw Abschnitt 9, Musterprojekt nach Nachtrag 2 der Gruppe 1): die Werte kommen
     * ueber das MQTT-Gateway in einfache Virtuelle Eingaenge. Ihre Namen rechnet bw_mqtt_gateway_name() aus dem
     * Praefix (Reiter MQTT) - dieselbe Funktion wie Namenstabelle und Hakenliste; im Musterprojekt (Praefix
     * bewaesserung, Zonen rasen und beet) heissen sie bewaesserung_giessen usw. Die Rueckmeldung geht als zwei
     * Befehle am gemeinsamen Ausgang "LoxBerry MQTT-Gateway" an die Befehlsbruecke (Nr. 40, 43; Thema aus
     * bw_rueckmeldung_thema()). Nr. 15 (Alter der Rechnung) entfaellt, Nr. 47 Lebenszeichen und Nr. 48 bis 54
     * Leersperre sind neu (Entscheidung des Hausherrn 19.10.2026, Punkt 5: Schalter "Leersperre an", ab Werk aus).
     * Den Ausgang "Durchlauf fertig" hat der Bewaesserungsbaustein nicht (#7 zaehlt die fallende Flanke der Pumpe),
     * und einen Eingang fuer die Zahl der Durchlaeufe auch nicht: ein Start ist ein Durchlauf aller Zonen, #44 bis
     * #46 starten bis zur geplanten Zahl neu. */
    if (!is_array($cfg)) { $cfg = bw_config(false); }
    $t = function ($k) { return bw_t('BAUSTEIN.' . $k); };
    $n = function ($thema) use ($cfg) { return bw_mqtt_gateway_name($thema, $cfg); };
    $vi = sprintf(bw_t('BAUSTEIN.T_VI_GW'), bw_e(bw_vorlage_titel_status()));
    if ((int) $seite === 2) {
        $aus = array();
        $nr = 0;
        foreach (array('rasen' => array('Rasen', 'Z9_VERB'), 'beet' => array('Beet', 'Z18_VERB')) as $s => $zz) {
            $i = 0;
            foreach (array('fuellstand', 'dr_mm', 'liter', 'minuten', 'gemessen', 'durchlaeufe', 'sekunden',
                           'gegossen_mm') as $feld) {
                $i++;
                $aus[] = array(++$nr, $vi, $n($s . '/' . $feld), $t('Z' . $i . '_PARAM'), $t('STRICH'));
            }
            $aus[] = array(++$nr, $t('T_STATUS'), sprintf(bw_t('BAUSTEIN.Z_STATUS_NAME'), $zz[0]),
                           $t('Z9_PARAM'), $t($zz[1]));
        }
        return $aus;
    }
    $vq = $t('T_VQ_GW');
    return array(
        array(1,  $vi, $n('giessen'),     $t('B1_PARAM'),  $t('B1_VERB')),
        array(2,  $vi, $n('durchlaeufe'), $t('B2_PARAM'),  $t('B2_VERB')),
        array(3,  $vi, $n('reicht'),      $t('B3_PARAM'),  $t('B3_VERB')),
        array(4,  $t('T_BEW'),     $t('B4_NAME'),  $t('B4_PARAM'),  $t('B4_VERB')),
        array(5,  $t('T_SWS'),     $t('B5_NAME'),  $t('B5_PARAM'),  $t('B5_VERB')),
        array(6,  $t('T_NICHT'),   $t('B6_NAME'),  $t('B6_PARAM'),  $t('B6_VERB')),
        array(7,  $t('T_FLANKE'),  $t('B7_NAME'),  $t('B7_PARAM'),  $t('B7_VERB')),
        array(8,  $t('T_IMPULS'),  $t('B8_NAME'),  $t('B8_PARAM'),  $t('B8_VERB')),
        array(9,  $t('T_ZAEHLER'), $t('B9_NAME'),  $t('B9_PARAM'),  $t('B9_VERB')),
        array(10, $t('T_GROESSERGLEICH'), $t('B10_NAME'), $t('B10_PARAM'), $t('B10_VERB')),
        array(11, $t('T_ODER'),    $t('B11_NAME'), $t('B11_PARAM'), $t('B11_VERB')),
        array(12, $t('T_SWS'),     $t('B12_NAME'), $t('B12_PARAM'), $t('B12_VERB')),
        array(13, $t('T_BENACH'),  $t('B13_NAME'), $t('B13_PARAM'), $t('B13_VERB')),
        array(14, $vi, $n('status/ok'), $t('B14_PARAM'), $t('STRICH')),
        array(15, $t('T_ENTFAELLT'), $t('B15_NAME'), $t('B15_PARAM'), $t('B15_VERB')),
        array(16, $vi, $n('gesperrt'),            $t('B16_PARAM'), $t('STRICH')),
        array(17, $vi, $n('noetige_durchlaeufe'), $t('B17_PARAM'), $t('STRICH')),
        array(18, $vi, $n('plan_fest'),           $t('B18_PARAM'), $t('STRICH')),
        array(19, $vi, $n('deckt'),               $t('B19_PARAM'), $t('STRICH')),
        array(20, $vi, $n('gekuerzt_min'),        $t('B20_PARAM'), $t('STRICH')),
        array(21, $vi, $n('et0'),                 $t('B21_PARAM'), $t('STRICH')),
        array(22, $t('T_STATUS'),  $t('B22_NAME'), $t('B22_PARAM'), $t('B22_VERB')),
        array(23, $t('T_STATUS'),  $t('B23_NAME'), $t('B23_PARAM'), $t('B23_VERB')),
        array(24, $t('T_STATUS'),  $t('B24_NAME'), $t('B24_PARAM'), $t('B24_VERB')),
        array(25, $t('T_KONST'),   $t('B25_NAME'), $t('B25_PARAM'), $t('STRICH')),
        array(26, $t('T_AWV'),     $t('B26_NAME'), $t('B26_PARAM'), $t('B26_VERB')),
        array(27, $t('T_NICHT'),   $t('B27_NAME'), $t('STRICH'),    $t('B27_VERB')),
        array(28, $t('T_ODER'),    $t('B28_NAME'), $t('STRICH'),    $t('B28_VERB')),
        array(29, $t('T_EINVERZ'), $t('B29_NAME'), $t('B29_PARAM'), $t('B29_VERB')),
        array(30, $t('T_BENACH'),  $t('B30_NAME'), $t('B30_PARAM'), $t('B30_VERB')),
        array(31, $t('T_SWS'),     $t('B31_NAME'), $t('B31_PARAM'), $t('B31_VERB')),
        array(32, $t('T_SWS'),     $t('B32_NAME'), $t('B32_PARAM'), $t('B32_VERB')),
        array(33, $t('T_ODER'),    $t('B33_NAME'), $t('STRICH'),    $t('B33_VERB')),
        array(34, $t('T_BENACH'),  $t('B34_NAME'), $t('B34_PARAM'), $t('B34_VERB')),
        array(35, $vi, $n('rasen/sekunden'), $t('B35_PARAM'), $t('STRICH')),
        array(36, $vi, $n('beet/sekunden'),  $t('B36_PARAM'), $t('STRICH')),
        array(37, $t('T_IMPULS'),  $t('B37_NAME'), $t('B37_PARAM'), $t('STRICH')),
        array(38, $t('T_FLANKE'),  $t('B38_NAME'), $t('B38_PARAM'), $t('B38_VERB')),
        array(39, $t('T_ZAEHLER'), $t('B39_NAME'), $t('STRICH'),    $t('B39_VERB')),
        array(40, $vq, $t('B40_NAME'), sprintf(bw_t('BAUSTEIN.B40_PARAM'), bw_e(bw_rueckmeldung_thema('rasen', $cfg))), $t('B40_VERB')),
        array(41, $t('T_FLANKE'),  $t('B41_NAME'), $t('B41_PARAM'), $t('B41_VERB')),
        array(42, $t('T_ZAEHLER'), $t('B42_NAME'), $t('STRICH'),    $t('B42_VERB')),
        array(43, $vq, $t('B43_NAME'), sprintf(bw_t('BAUSTEIN.B43_PARAM'), bw_e(bw_rueckmeldung_thema('beet', $cfg))), $t('B43_VERB')),
        array(44, $t('T_NICHT'),   $t('B44_NAME'), $t('STRICH'),    $t('B44_VERB')),
        array(45, $t('T_UND'),     $t('B45_NAME'), $t('B45_PARAM'), $t('B45_VERB')),
        array(46, $t('T_ODER'),    $t('B46_NAME'), $t('B46_PARAM'), $t('B46_VERB')),
        array(47, $vi, $n('status/zaehler'), $t('B47_PARAM'), $t('STRICH')),
        array(48, $t('T_VI'),      $t('B48_NAME'), $t('B48_PARAM'), $t('STRICH')),
        array(49, $t('T_VI_SCHALTER'), $t('B49_NAME'), $t('B49_PARAM'), $t('STRICH')),
        array(50, $t('T_SWS'),     $t('B50_NAME'), $t('B50_PARAM'), $t('B50_VERB')),
        array(51, $t('T_UND'),     $t('B51_NAME'), $t('B51_PARAM'), $t('B51_VERB')),
        array(52, $t('T_ODER'),    $t('B52_NAME'), $t('B52_PARAM'), $t('B52_VERB')),
        array(53, $t('T_EINVERZ'), $t('B53_NAME'), $t('B53_PARAM'), $t('B53_VERB')),
        array(54, $t('T_BENACH'),  $t('B54_NAME'), $t('B54_PARAM'), $t('B54_VERB')),
    );
}

/**
 * O11 (Durchgang 30.09.2026): was ein Feld in der Vorlage ist.
 * Rueckgabe array(Signed, Analog, MinVal, MaxVal, Unit) nach der
 * Massvorlage XML_Vorlagen_0.9.10: 0/1-Felder digital und nicht signed,
 * Grenzen 0/1; die Einheit mit Platzhalter <v.1> (ET0 zwei Stellen).
 */
function bw_vorlage_art($feld)
{
    if (in_array($feld, array('OK', 'GIESSEN', 'REICHT', 'GESPERRT', 'DECKT', 'PLANFEST'), true)) {
        return array('false', 'false', '0', '1', '<v.1>');
    }
    switch ($feld) {
        /* Gruppe 2 (0.9.44): -1 = noch unbekannt, also signed und Min -1. */
        case 'ET0':         return array('true', 'true', '-1', '50', '<v.2> mm');
        case 'DURCHLAEUFE': return array('false', 'true', '0', '24', '<v.1>');
        case 'NOETIG':      return array('false', 'true', '0', '2147483647', '<v.1>');
        case 'ALTER':       return array('true', 'true', '-1', '2147483647', '<v.1> s');
        case 'GEKUERZT':    return array('false', 'true', '0', '1440', '<v.1> min');
    }
    return array('true', 'true', '-2147483647', '2147483647', '<v.1>');
}

/* O11: ein Kommentar in Loxone Config traegt hoechstens 40 Zeichen. Ohne
 * mbstring zulaessig (Regeln/02): per preg mit /u gekuerzt. */
function bw_kommentar_kurz($t)
{
    $t = trim(strip_tags(html_entity_decode((string) $t, ENT_QUOTES, 'UTF-8')));
    if (preg_match('/^.{0,40}/us', $t, $m)) { return $m[0]; }
    return substr($t, 0, 40);
}

/* ==================================================================
 * O5 (Durchgang 30.09.2026): Zonen - dieselben Regeln fuer Formular und
 * Sicherung.
 *
 * Bis 0.9.34 prueften bw_zonen_pruefen() und bw_quellen_pruefen() nur Art
 * und Schluesselname. Eine Sicherung mit Flaeche -5, Rate 9999, Gießart
 * "xyz" oder einer Zone nur aus dem Schluessel lief ohne Beanstandung durch,
 * und eine http_url "file:///..." liess "Antwort abholen" eine beliebige
 * lesbare Datei anzeigen (Pruefbericht Oberflaeche, Befund 5). Die Grenzen
 * stehen jetzt HIER, und der Speicher-Handler im Reiter Zonen nimmt
 * dieselben (bw_zonen_zahl_taugt()).
 * ================================================================== */
/* Schluessel => array(min, max, 0 heisst "nicht eingetragen", ganzzahlig) */
function bw_zonen_grenzen()
{
    return array(
        'flaeche'        => array(0, 100000, false, false),
        'rate_mmh'       => array(0, 200, false, false),
        'mikroklima'     => array(0.3, 1.5, false, false),
        'dauer_s'        => array(30, 3600, true, true),
        'hoehe_pflanze'  => array(0.05, 10, true, false),
        'abfluss'        => array(0, 1, false, false),
        'sensor_gewicht' => array(0, 1, false, false),
        'theta_fc_eigen' => array(0.05, 0.60, true, false),
        'theta_wp_eigen' => array(0.01, 0.45, true, false),
        'theta_fc'       => array(0.01, 0.99, false, false),
        'theta_wp'       => array(0, 0.99, false, false),
        'kc'             => array(0, 3, false, false),
        'zr'             => array(0, 10, false, false),
        'p'              => array(0, 1, false, false),
        'dr'             => array(0, 10000, false, false),
        'im_zyklus'      => array(0, 1, false, true),
        'rate_gemessen'  => array(0, 1, false, true),
        'wichtigkeit'    => array(0, 3, false, true),       // 0.9.52
        'durchfluss_lmin' => array(0, 1000, false, false),  // 0.9.52
    );
}

function bw_zonen_zahl_taugt($k, $w)
{
    $g = bw_zonen_grenzen();
    if (!isset($g[$k])) { return true; }
    if (is_bool($w) || !is_numeric($w)) { return false; }
    $z = (float) $w;
    if ($g[$k][2] && $z == 0.0) { return true; }
    if ($g[$k][3] && $z != floor($z)) { return false; }
    return $z >= $g[$k][0] && $z <= $g[$k][1];
}

/* Die Pflichtschluessel einer Zone: ohne sie rechnet der Dienst die Zone
 * nicht (zone_rechnen braucht Kc, Wurzeltiefe, p und die Bodenwerte), und
 * die Oberflaeche braucht den Namen. */
function bw_zonen_pflicht()
{
    return array('schluessel', 'name', 'bepflanzung', 'boden',
                 'kc', 'zr', 'p', 'theta_fc', 'theta_wp');
}

/**
 * 0.9.49: das Datum Aussaat/Pflanzung lesen. Nimmt TT.MM.JJJJ und JJJJ-MM-TT,
 * Rueckgabe JJJJ-MM-TT oder null (kein Kalendertag, oder mehr als ein Jahr in der
 * Zukunft: 366 Tage, dieselbe Regel wie giessplan.pflanzdatum_lesen() im Dienst).
 */
function bw_pflanzdatum_lesen($roh, $jetzt = null)
{
    $roh = trim((string) $roh);
    if (preg_match('/^([0-9]{1,2})\.([0-9]{1,2})\.([0-9]{4})$/', $roh, $m)) {
        list($j, $mo, $t) = array((int) $m[3], (int) $m[2], (int) $m[1]);
    } elseif (preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/', $roh, $m)) {
        list($j, $mo, $t) = array((int) $m[1], (int) $m[2], (int) $m[3]);
    } else {
        return null;
    }
    if ($j < 1900 || !checkdate($mo, $t, $j)) { return null; }
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    /* In UTC und auf Tagen gerechnet: eine Zeitumstellung verschiebt die Grenze nicht. */
    $tage = (int) floor((gmmktime(0, 0, 0, $mo, $t, $j) - gmmktime(0, 0, 0, (int) date('n', $jetzt), (int) date('j', $jetzt), (int) date('Y', $jetzt))) / 86400);
    if ($tage > 366) { return null; }
    return sprintf('%04d-%02d-%02d', $j, $mo, $t);
}

/* 0.9.49: traegt diese Bepflanzung Wachstumsphasen? (pflanzen.json) */
function bw_bepflanzung_hat_phasen($bep)
{
    $pf = bw_pflanzen();
    return isset($pf['bepflanzung'][$bep]['phasen']) && is_array($pf['bepflanzung'][$bep]['phasen']);
}

/* 0.9.49: das gespeicherte Datum fuer das Formular; deutsch TT.MM.JJJJ, sonst wie gespeichert. */
function bw_pflanzdatum_anzeige($iso)
{
    $iso = (string) $iso;
    if (bw_sprache() === 'de' && preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/', $iso, $m)) {
        return $m[3] . '.' . $m[2] . '.' . $m[1];
    }
    return $iso;
}

/* Die Textfelder einer Zone gegen die Regeln des Formulars; Rueckgabe
 * true, wenn der Wert taugt. */
function bw_zonen_text_taugt($k, $w)
{
    $w = (string) $w;
    if (preg_match('/[\x00-\x1F\x7F"]/', $w)) { return false; }
    switch ($k) {
        case 'name':
            return trim($w) !== '';
        case 'bepflanzung':
        case 'boden':
            $pf = bw_pflanzen();
            return isset($pf[$k][$w]) && is_array($pf[$k][$w]) && $w !== '' && $w[0] !== '_';
        case 'regner':
            if ($w === '') { return true; }
            $pf = bw_pflanzen();
            return isset($pf['regner'][$w]) && is_array($pf['regner'][$w]) && $w[0] !== '_';
        case 'giess_art':
            return in_array($w, array('minuten', 'durchlaeufe', 'mm'), true);
        case 'rate_gemessen_am':
            return $w === '' || preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $w) === 1;
        case 'pflanzdatum':     // 0.9.49
            return $w === '' || (preg_match('/^[0-9]{4}-/', $w) === 1 && bw_pflanzdatum_lesen($w) !== null);
        case 'feuchte_thema':
        case 'giess_thema':
            return strpos($w, "'") === false;
        /* Gardena-1: Ausgabeart und Geraetename (wie bin/ventil.py). */
        case 'ausgabe':
            return in_array($w, array('loxone', 'gardena'), true);
        case 'gardena_ventil':
            return bw_gardena_ventil_taugt($w, true);
    }
    return true;
}

/**
 * Gardena-1 (Verbesserungsbau 01.10.2026): taugt der Geraetename eines
 * GARDENA-Ventils? 1 bis 100 Zeichen (Leerraum am Rand zaehlt nicht), keine
 * Steuerzeichen, kein Anfuehrungszeichen - dieselbe Regel wie
 * ventil_name_taugt() in bin/ventil.py. GARDENA selbst nimmt bis 200
 * Zeichen. $leer_ok: ein leerer Name ist erlaubt (Zone ueber Loxone).
 */
function bw_gardena_ventil_taugt($w, $leer_ok)
{
    if (!is_string($w) && !is_numeric($w)) { return false; }
    $w = (string) $w;
    if (trim($w) === '') { return (bool) $leer_ok; }
    if (preg_match('/[\x00-\x1F\x7F"]/', $w)) { return false; }
    return preg_match('/^.{1,100}$/us', trim($w)) === 1;
}

function bw_x($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

function bw_xml_virtual_in_http($kopf, $cmds)
{
    $crlf = "\r\n";
    $o = '<?xml version="1.0" encoding="utf-8"?>' . $crlf;
    /* O11 (Durchgang 30.09.2026): nach der Massvorlage XML_Vorlagen_0.9.10 -
     * HintText zuerst am Kopf, das Element Info, je Befehl Unit und
     * HintText, 0/1-Werte digital und nicht signed, SourceValHigh und
     * DestValHigh 1. Bis 0.9.34 fehlten Info, Unit und HintText, und alle
     * zehn Befehle waren analog und signed (Pruefbericht Oberflaeche,
     * Befund 11). */
    $o .= '<VirtualInHttp HintText="" ';
    $o .= 'Title="' . bw_x($kopf['title']) . '" ';
    $o .= 'Comment="' . bw_x(isset($kopf['comment']) ? $kopf['comment'] : '') . '" ';
    $o .= 'Address="' . bw_x(isset($kopf['address']) ? $kopf['address'] : '') . '" ';
    $o .= 'PollingTime="' . bw_x(isset($kopf['polling']) ? $kopf['polling'] : '60') . '"';
    $o .= '>' . $crlf;
    $o .= "\t" . '<Info templateType="2" minVersion="17010727"/>' . $crlf;
    foreach ($cmds as $c) {
        $o .= "\t" . '<VirtualInHttpCmd ';
        $o .= 'Title="' . bw_x($c['title']) . '" ';
        $o .= 'Comment="' . bw_x(isset($c['comment']) ? $c['comment'] : '') . '" ';
        $o .= 'Check="' . bw_x(isset($c['check']) ? $c['check'] : ' ') . '" ';
        $o .= 'Signed="' . bw_x(isset($c['signed']) ? $c['signed'] : 'true') . '" ';
        $o .= 'Analog="' . bw_x(isset($c['analog']) ? $c['analog'] : 'true') . '" ';
        $o .= 'SourceValLow="0" ';
        $o .= 'DestValLow="0" ';
        $o .= 'SourceValHigh="1" ';
        $o .= 'DestValHigh="1" ';
        $o .= 'DefVal="0" ';
        $o .= 'MinVal="' . bw_x(isset($c['min']) ? $c['min'] : '-2147483647') . '" ';
        $o .= 'MaxVal="' . bw_x(isset($c['max']) ? $c['max'] : '2147483647') . '" ';
        $o .= 'Unit="' . bw_x(isset($c['unit']) ? $c['unit'] : '<v.1>') . '" ';
        $o .= 'HintText=""';
        $o .= '/>' . $crlf;
    }
    $o .= '</VirtualInHttp>' . $crlf;
    return $o;
}

/* ==================================================================
 * Welle Bild 11 VOLL (0.9.41, Entscheidungen vom 12.10.2026): die beiden
 * Seiten des Reiters "Einbindung in Loxone" und zwei neue Vorlagen.
 *
 * - Vorlage je Zone ("Bewaesserung Zone <Name>"): die Zonenwerte lieferte
 *   der Endpunkt schon (aktion=zone, bw_zonenzeile()), eine Vorlage dafuer
 *   gab es nicht. Acht Befehle wie Musterprojekt/vorlagen/
 *   VI_Bewaesserung_Zone_<Name>.xml; OK und BEDARF bleiben frei (OK gleich
 *   dem Statuswert, BEDARF gleich DEFIZIT).
 * - Rueckmeldevorlage ("Bewaesserung Rueckmeldung"): je Zone ein Befehl
 *   "publish <Rueckmeldethema> <v.0>" an den UDP-Eingang des MQTT-Gateways,
 *   wie Musterprojekt/vorlagen/VQ_Bewaesserung_Rueckmeldung.xml. Den
 *   Rueckweg (Thema je Zone, giesswerte_einsammeln() im Dienst) gab es schon.
 * Beide lesen nur (Zonen, Token, MQTT-Gateway) und schalten nichts.
 * ================================================================== */

/* Ueberschrift, Seitenname im Musterprojekt, Bild, Schritte und Hinweise
 * einer Seite (1 "Bewaesserung", 2 "Bewaesserung Zonen"). Texte als HTML. */
function bw_baustein_seite($seite)
{
    if ((int) $seite === 2) {
        return array(
            'titel' => bw_t('BAUSTEIN.UE_ZONEN'),
            'seite' => bw_t('BAUSTEIN.SEITE_ZONEN'),
            'bild'  => 'einbindung_loxone_zonen.png',
            'schritte' => array(bw_t('BAUSTEIN.B_S1'), bw_t('BAUSTEIN.B_S2'),
                                bw_t('BAUSTEIN.B_S3'), bw_t('BAUSTEIN.B_S4')),
            'hinweise' => array(bw_t('BAUSTEIN.B_H1'), bw_t('BAUSTEIN.B_H2')),
        );
    }
    return array(
        'titel' => bw_t('BAUSTEIN.UE_STEUERN'),
        'seite' => bw_t('BAUSTEIN.SEITE_STEUERN'),
        'bild'  => 'einbindung_loxone.png',
        'schritte' => array(bw_t('BAUSTEIN.A_S1'), bw_t('BAUSTEIN.A_S2'), bw_t('BAUSTEIN.A_S3'),
                            bw_t('BAUSTEIN.A_S4'), bw_t('BAUSTEIN.A_S5'), bw_t('BAUSTEIN.A_S6'),
                            bw_t('BAUSTEIN.A_S7'), bw_t('BAUSTEIN.A_S8'), bw_t('BAUSTEIN.A_S9')),
        /* Gruppe 2 (0.9.44): A_H9 Lebenszeichen und Takt, A_H4/A_H8 Leersperre. */
        'hinweise' => array(bw_t('BAUSTEIN.A_H1'), bw_t('BAUSTEIN.A_H7'), bw_t('BAUSTEIN.A_H9'),
                            bw_t('LOX.S3_ERLAEUTERUNG'),
                            bw_t('BAUSTEIN.H_DURCHLAUF'), bw_t('BAUSTEIN.H_OFF'),
                            bw_t('BAUSTEIN.H_IMPULS'), bw_t('BAUSTEIN.A_H6'),
                            bw_t('BAUSTEIN.A_H5'), bw_t('BAUSTEIN.A_H2'),
                            bw_t('BAUSTEIN.A_H3'), bw_t('BAUSTEIN.A_H4'), bw_t('BAUSTEIN.A_H8')),
    );
}

/* Die Werte der Zonenvorlage in der Reihenfolge des Musterprojekts:
 * Feld der Zonenzeile => array(Signed, Analog, MinVal, MaxVal, Unit). */
function bw_zonen_felder()
{
    return array(
        'FUELLSTAND'  => array('false', 'true',  '0', '100',     '<v.0> %'),
        'DEFIZIT'     => array('false', 'true',  '0', '1000',    '<v.1> mm'),
        'LITER'       => array('false', 'true',  '0', '1000000', '<v.0> l'),
        'MINUTEN'     => array('false', 'true',  '0', '1440',    '<v.0> min'),
        'GEMESSEN'    => array('false', 'false', '0', '1',       '<v.1>'),
        'DURCHLAEUFE' => array('false', 'true',  '0', '24',      '<v.1>'),
        'SEKUNDEN'    => array('false', 'true',  '0', '86400',   '<v.0> s'),
        'GEGOSSEN'    => array('false', 'true',  '0', '1000',    '<v.1> mm'),
    );
}

/* 0.9.42 (Entscheidung Hausherr 13.10.2026, Regeln/07 Abschnitt 4): Titel
 * einer Loxone-Vorlage - Wurzel und Befehle - sind FEST deutsch, in jeder
 * Sprache gleich und gleich dem Musterprojekt und den Baustein-Listen. Nur
 * die Kommentare kommen aus der Sprachdatei. Bis 0.9.41 kamen die Titel aus
 * BW_TITEL und BW_ZONE und waren unter englischer Oberflaeche englisch. */
function bw_vorlage_titel_status()
{
    return "Bew\u{e4}sserung vorausschauend";
}

function bw_zonen_titelteil($feld)
{
    $t = array(
        'FUELLSTAND' => "F\u{fc}llstand (Proz)",
        'DEFIZIT' => "Defizit",
        'LITER' => "Liter",
        'MINUTEN' => "Minuten",
        'GEMESSEN' => "Rate gemessen",
        'DURCHLAEUFE' => "Durchl\u{e4}ufe",
        'SEKUNDEN' => "Ventilzeit",
        'GEGOSSEN' => "gegossen",
    );
    return isset($t[$feld]) ? $t[$feld] : $feld;
}

function bw_rueckmelde_titel()
{
    return "Bew\u{e4}sserung R\u{fc}ckmeldung";
}

function bw_rueckmelde_befehl_titel($name)
{
    return $name . " R\u{fc}ckmeldung senden";
}

/* Titel eines Befehls der Zonenvorlage, "Bewaesserung <Name> <Wert>" -
 * EINE Stelle fuer bw_zonen_vorlage() und die Baustein-Listen. */
function bw_zonen_befehl_titel($name, $feld)
{
    return "Bew\u{e4}sserung " . $name . ' ' . bw_zonen_titelteil($feld);
}

function bw_zonen_vorlage_titel($name)
{
    return "Bew\u{e4}sserung Zone " . $name;
}

/* Ein Zonenname als Teil eines Dateinamens: Umlaute umschrieben, alles
 * ausser Buchstaben, Ziffern, _ und - wird zu _. */
function bw_dateiname_teil($s)
{
    $s = strtr((string) $s, array("\xc3\xa4" => 'ae', "\xc3\xb6" => 'oe', "\xc3\xbc" => 'ue',
        "\xc3\x84" => 'Ae', "\xc3\x96" => 'Oe', "\xc3\x9c" => 'Ue', "\xc3\x9f" => 'ss'));
    return trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '_', $s), '_');
}

/* Die Vorlage einer Zone. Rueckgabe array(Dateiname, XML) oder null, wenn
 * es den Schluessel nicht gibt. Adresse und Token wie bw_vorlage(). */
function bw_zonen_vorlage($schluessel)
{
    $z = bw_zone((string) $schluessel);
    if (!is_array($z) || !isset($z['schluessel']) || (string) $z['schluessel'] === '') {
        return null;
    }
    $s = (string) $z['schluessel'];
    $name = (isset($z['name']) && trim((string) $z['name']) !== '') ? trim((string) $z['name']) : $s;
    $p = bw_paths();
    $cmds = array();
    foreach (bw_zonen_felder() as $feld => $art) {
        $cmds[] = array(
            'title'   => bw_zonen_befehl_titel($name, $feld),
            'comment' => bw_kommentar_kurz(bw_t('BW_ZONE.K_' . $feld)),
            'signed'  => $art[0], 'analog' => $art[1],
            'min'     => $art[2], 'max' => $art[3], 'unit' => $art[4],
            'check'   => bw_check($feld),
        );
    }
    $teil = bw_dateiname_teil($name);
    if ($teil === '') { $teil = bw_dateiname_teil($s); }
    return array('VI_Bewaesserung_Zone_' . $teil . '.xml', bw_xml_virtual_in_http(array(
        'title'   => bw_zonen_vorlage_titel($name),
        'address' => 'http://' . bw_host() . '/plugins/' . $p['plugin']
                   . '/index.php?token=' . bw_token() . '&aktion=zone&zone=' . rawurlencode($s),
        'polling' => '300',
        'comment' => bw_kommentar_kurz(sprintf(bw_t('BW_ZONE.KOMMENTAR'), $s)),
    ), $cmds));
}

/* Das Rueckmeldethema einer Zone; ist keines eingetragen, der Vorschlag
 * loxone/bewaesserung/<Schluessel> (wie der Platzhalter im Reiter Zonen) -
 * der Hinweis am Knopf sagt, dass es dann dort einzutragen ist. */
function bw_rueckmelde_thema($z)
{
    $t = isset($z['giess_thema']) ? trim((string) $z['giess_thema']) : '';
    return $t !== '' ? $t : 'loxone/bewaesserung/' . (string) $z['schluessel'];
}

/* Die Rueckmeldevorlage: je Zone ein Befehl. Rueckgabe array(Dateiname,
 * XML) oder null ohne Zone. Adresse: der UDP-Eingang des MQTT-Gateways auf
 * diesem LoxBerry (Port aus general.json, sonst 11884 ab Werk). */
function bw_rueckmelde_vorlage()
{
    $cmds = array();
    foreach (bw_zonen() as $z) {
        if (!is_array($z) || !isset($z['schluessel']) || (string) $z['schluessel'] === '') { continue; }
        $s = (string) $z['schluessel'];
        $name = (isset($z['name']) && trim((string) $z['name']) !== '') ? trim((string) $z['name']) : $s;
        $cmds[] = array(
            'title'   => bw_rueckmelde_befehl_titel($name),
            'comment' => bw_kommentar_kurz(sprintf(bw_t('BW_ZONE.RM_BEFEHL_KOMMENTAR'), $s)),
            'on'      => 'publish ' . bw_rueckmelde_thema($z) . ' <v.0>',
        );
    }
    if (!$cmds) { return null; }
    $h = bw_host();
    if (substr_count($h, ':') === 1) { $h = substr($h, 0, strpos($h, ':')); }
    $m = bw_mqtt_zustand();
    $port = !empty($m['udpport']) ? (int) $m['udpport'] : 11884;
    return array('VQ_Bewaesserung_Rueckmeldung.xml', bw_xml_virtual_out(array(
        'title'   => bw_rueckmelde_titel(),
        'comment' => bw_t('BW_ZONE.RM_KOMMENTAR'),
        'address' => '/dev/udp/' . $h . '/' . $port,
    ), $cmds));
}

/* Virtueller Ausgang in der Form der Musterprojekt-Vorlagen (Attribute in
 * dieser Reihenfolge, CRLF wie bw_xml_virtual_in_http()). Alle Befehle
 * analog, gesendet wird nur CmdOn. */
function bw_xml_virtual_out($kopf, $cmds)
{
    $crlf = "\r\n";
    $o = '<?xml version="1.0" encoding="utf-8"?>' . $crlf;
    $o .= '<VirtualOut HintText="" ';
    $o .= 'Title="' . bw_x($kopf['title']) . '" ';
    $o .= 'Comment="' . bw_x(isset($kopf['comment']) ? $kopf['comment'] : '') . '" ';
    $o .= 'Address="' . bw_x(isset($kopf['address']) ? $kopf['address'] : '') . '" ';
    $o .= 'CmdInit="" CloseAfterSend="true" CmdSep=""';
    $o .= '>' . $crlf;
    $o .= "\t" . '<Info templateType="3" minVersion="17010727"/>' . $crlf;
    foreach ($cmds as $c) {
        $o .= "\t" . '<VirtualOutCmd ';
        $o .= 'Title="' . bw_x($c['title']) . '" ';
        $o .= 'Comment="' . bw_x(isset($c['comment']) ? $c['comment'] : '') . '" ';
        $o .= 'CmdOnMethod="GET" CmdOffMethod="GET" ';
        $o .= 'CmdOn="' . bw_x(isset($c['on']) ? $c['on'] : '') . '" ';
        $o .= 'CmdOnHTTP="" CmdOnPost="" CmdOff="" CmdOffHTTP="" CmdOffPost="" CmdAnswer="" ';
        $o .= 'Analog="true" Repeat="0" RepeatRate="0" HintText=""';
        $o .= '/>' . $crlf;
    }
    $o .= '</VirtualOut>' . $crlf;
    return $o;
}

/* ==================================================================
 * Sprache (Pflicht: Deutsch und Englisch)
 *
 * Englisch ist die Rueckfallebene, nicht Deutsch: wer eine dritte Sprache
 * eingestellt hat, versteht eher Englisch. Deshalb muss language_en.ini immer
 * vollstaendig sein.
 *
 * Die Funktion setzt kein bw_paths() voraus, damit derselbe Block in jedes
 * Plugin passt. Der Pfad wird zweistufig gesucht:
 *   installiert: <home>/templates/plugins/<ordner>/lang
 *   Archiv:      <pluginwurzel>/templates/lang
 * ================================================================== */



function bw_sprache()
{
    $sprache = 'de';
    if (class_exists('LBSystem', false) && method_exists('LBSystem', 'lblanguage')) {
        $sprache = LBSystem::lblanguage();
    } elseif (getenv('LBLANG')) {
        $sprache = getenv('LBLANG');
    }
    $sprache = strtolower(substr((string) $sprache, 0, 2));
    return in_array($sprache, array('de', 'en'), true) ? $sprache : 'en';
}

function bw_t($schluessel)
{
    static $texte = null;
    if ($texte === null) {
        /* Die Wurzel kommt aus bw_paths(), nicht aus einer eigenen Suche.
         * Bis 0.9.32 stand hier eine zweite Suche ohne general.json, und
         * ohne Wurzel wurde '' . '/templates/plugins/html/lang' gelesen -
         * ein Pfad ab der Laufwerkswurzel. In WSL gemessen
         * (Pruefung-Bewaesserung-0.9.33, Fall P6a, chroot): aus einem Archiv
         * unter / kam der Titel aus einer fremden Sprachdatei
         * /templates/plugins/html/lang. Ohne Wurzel gilt nur noch das Archiv
         * selbst. */
        $p = bw_paths();
        $pfad = '';
        if ($p['home'] !== '') {
            $pfad = $p['home'] . '/templates/plugins/' . $p['plugin'] . '/lang';
        }
        if ($pfad === '' || !is_dir($pfad)) {
            $pfad = dirname(dirname(dirname(__FILE__))) . '/templates/lang';
        }
        $texte = @parse_ini_file($pfad . '/language_' . bw_sprache() . '.ini', true, INI_SCANNER_RAW);
        if (!is_array($texte)) {
            $texte = array();
        }
        $rueck = @parse_ini_file($pfad . '/language_en.ini', true, INI_SCANNER_RAW);
        if (is_array($rueck)) {
            $texte = array_replace_recursive($rueck, $texte);
        }
        // INI_SCANNER_RAW liefert die Werte samt der Anfuehrungszeichen
        // zurueck, in die sie in der Datei stehen muessen. Die gehoeren nicht
        // in die Ausgabe.
        foreach ($texte as $ab => $paare) {
            if (!is_array($paare)) {
                continue;
            }
            foreach ($paare as $s => $w) {
                $texte[$ab][$s] = trim((string) $w, '"');
            }
        }
    }
    $teile = array_pad(explode('.', $schluessel, 2), 2, '');
    return isset($texte[$teile[0]][$teile[1]]) ? $texte[$teile[0]][$teile[1]] : $schluessel;
}

/* Hier stand bis 0.9.6 die Ueberschrift "Dashboard-eigene Teile" und
 * darunter der angefangene Kommentar "Die Adresse, die auf das Wandtablet
 * gehoert." - und dann nichts mehr. Ein Dashboard gibt es in diesem Plugin
 * nicht; der Rest stammt aus einer Vorlage. Entfernt, damit niemand nach
 * einer Funktion sucht, die es nie gab.
 */


/**
 * Taugt ein Wert ueberhaupt fuer diese Konfiguration?
 *
 * Erste Stufe, ohne Kenntnis des Schluessels: kein Feld, kein Objekt, kein
 * null, keine Steuerzeichen, nicht endlos lang. bw_sicherung_lesen() hat bis
 * 0.9.18 NUR die Schluessel geprueft - gemessen am 04.09.2026 gingen ein Feld,
 * ein null, ein Zeilenumbruch, 100 000 Zeichen und "sofort" als Taktzeit
 * anstandslos durch.
 */
function bw_wert_taugt($w)
{
    if (is_array($w) || is_object($w) || is_null($w)) { return false; }
    if (is_bool($w)) { return true; }
    $s = (string) $w;
    if (strlen($s) > 512) { return false; }
    return preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $s) !== 1;
}

/**
 * Ist der Wert fuer DIESEN Schluessel zulaessig?
 *
 * Zweite Stufe, gegen dieselben Muster, die das Formular benutzt. Die Art
 * kommt aus den Vorgaben: ein Vorgabewert vom Typ int verlangt eine
 * nichtnegative ganze Zahl, ein float eine Zahl, alles Uebrige eine
 * Zeichenkette mit eigenem Muster.
 */
/**
 * Die zulaessigen Wertebereiche - an EINER Stelle.
 *
 * Bis 0.9.21 standen sie ausschliesslich im Formularzweig von
 * webfrontend/htmlauth/index.php. bw_wert_pruefen() prueft dagegen nur die
 * ART eines Wertes (ganzzahlig >= 0 bzw. numerisch) und kannte keinen
 * einzigen Bereich. Gemessen am 06.09.2026: elf vom Formular verbotene
 * Werte, elfmal "angenommen" - darunter 'breite' = 999. Die laeuft
 * ungebremst in fao56.extraterrestrische_strahlung (math.radians(999)),
 * und die Verdunstung wird still falsch. Der Docstring von
 * bw_sicherung_lesen() sagt zu, eine halb gueltige Datei aendere gar
 * nichts; das galt fuer fremde Schluessel, nicht fuer unmoegliche Werte.
 *
 * Die Zahlen sind woertlich die des Formulars. Wer eine Grenze aendert,
 * aendert sie hier, und beide Wege ziehen mit.
 */
function bw_grenzen()
{
    return array(
        'breite'              => array(-90.0, 90.0),
        'laenge'              => array(-180.0, 180.0),
        'hoehe'               => array(-500.0, 5000.0),
        'wind_hoehe'          => array(0.5, 50.0),
        'vorschautage'        => array(1, 7),
        'zonendauer_s'        => array(30, 3600),
        'pause_min'           => array(0, 240),
        'max_durchlaeufe'     => array(1, 24),
        'takt'                => array(60, 3600),
        'zonendauer_max_s'    => array(60, 7200),
        'hoechstalter'        => array(300, 86400),
        'melden_limit_tage'   => array(1, 30),
        'melden_station_tage' => array(1, 30),
        'frost_c'             => array(-20.0, 15.0),
        'wind_kmh_max'        => array(5.0, 150.0),
        'regen_mmh_max'       => array(0.1, 50.0),
        'ecowitt_regen'       => array(0, 1),
        'gardena_ein'         => array(0, 1),
        /* Hoechstdauer je Oeffnen, wie in GARDENA (1-180 min, Entscheidung 10). */
        'gardena_max_min'     => array(1, 180),
        /* Nr. 36 b: die Anlass-Haken der Sprachausgabe (ansage_sperre: 0.9.49). */
        'ansage_ende'         => array(0, 1),
        'ansage_ventil'       => array(0, 1),
        'ansage_sperre'       => array(0, 1),
        /* Gruppe 2 / MQTT (0.9.44): der Haken der Befehlsbruecke. */
        'befehle_mqtt_ein'    => array(0, 1),
        /* 0.9.52: Ventilbefehl und Wasservorrat. */
        'befehl_ventil_ein'        => array(0, 1),
        'befehl_ventil_max_min'    => array(1, 180),
        'zisterne_volumen_l'       => array(0, 1000000),
        'zisterne_reserve_prozent' => array(0, 90),
    );
}

function bw_wert_pruefen($k, $w)
{
    if ($k === 'meldung') { return !meld_block_pruefen($w, bw_meld_anlaesse()); }     // 0.9.63: Meldungen an SignalBot
    if ($k === 'schaubild') { return schaubild_block_ok($w); }
    $v = bw_vorgaben();
    if (!array_key_exists($k, $v)) { return false; }
    $soll = $v[$k];
    /* Der Bereich zuerst: er gilt fuer beide Zahlenarten. */
    $gr = bw_grenzen();
    if (isset($gr[$k])) {
        if (is_bool($w) || !is_numeric($w)) { return false; }
        $z = (float) $w;
        if ($z < $gr[$k][0] || $z > $gr[$k][1]) { return false; }
    }
    if (is_int($soll)) {
        if (is_bool($w)) { return true; }
        return is_numeric($w) && (float) $w >= 0 && (float) $w == (int) (float) $w;
    }
    if (is_float($soll)) { return is_numeric($w); }
    $s = (string) $w;
    switch ($k) {
        case 'rechenzeit':
        case 'fenster_von':
        case 'fenster_bis':
            return preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $s) === 1;
        case 'mqtt_topic':
            return preg_match('#^[A-Za-z0-9_/\-]{1,64}$#', $s) === 1;
        case 'aktionstoken':
            /* Weit gefasst: zugelassen wird, was ohne Kodierung in eine
             * Adresse passt. Ein zu enges Muster verwirft ein von Hand
             * gesetztes Token, und der Schaden ist derselbe wie bei einem
             * verlorenen. Die Laenge 0 bleibt zulaessig - "kein Token
             * gesichert" ist kein unzulaessiger Wert. */
            return preg_match('/^[A-Za-z0-9_.\-]{0,64}$/', $s) === 1;
        case 'vorlage':
            return preg_match('/^[a-z0-9_]{0,40}$/', $s) === 1;
        /* Wetter-1: Ordner und Token der Ecowitt-Weiche - das Token nach
         * deren eigenem Muster (ew_token_taugt(), leer = keines). */
        case 'ecowitt_ordner':
            return preg_match('/^[A-Za-z0-9_-]{1,64}$/', $s) === 1;
        case 'ecowitt_token':
            return preg_match('/^[A-Za-z0-9_.\-]{0,64}$/', $s) === 1;
        /* Gardena-1: Ordner des Plugins GardenaSmartSystem und Ventil-Token
         * (32 Hex-Zeichen, GARDENA1_SCHNITTSTELLE.md; leer = keines). */
        case 'gardena_ordner':
            return preg_match('/^[A-Za-z0-9_-]{1,64}$/', $s) === 1;
        case 'gardena_token':
            return preg_match('/^([0-9A-Fa-f]{32})?$/', $s) === 1;
        case 'zisterne_einheit':     // 0.9.52
            return in_array($s, array('prozent', 'liter'), true);
    }
    return is_string($w);
}

/**
 * Eine Sicherungsdatei einlesen - und dabei NICHTS durchgehen lassen.
 *
 * Die sieben Punkte aus REGELN_2, und der wichtigste ist der dritte: eine
 * halb gueltige Datei ueberschreibt GAR NICHTS. Wer eine Sicherung
 * zurueckspielt, will entweder den ganzen Stand oder gar keinen - eine zur
 * Haelfte uebernommene Konfiguration ist schlimmer als die alte, und man
 * sieht es ihr nicht an.
 *
 * Unbekannte Schluessel sind eine Beanstandung, kein stiller Verlust: sie
 * stammen aus einer anderen Fassung oder einem anderen Plugin.
 *
 * Rueckgabe: array(Konfiguration|null, Beanstandungen[], uebernommene Werte).
 */
/**
 * Die Schluessel, die eine Zone tragen darf - und wie sie zu lesen sind.
 *
 * Woertlich die Liste, die der Speicher-Handler in
 * webfrontend/htmlauth/index.php aufbaut. Wer dort einen Schluessel
 * ergaenzt, ergaenzt ihn hier: eine Sicherung mit unbekanntem Schluessel
 * wird abgelehnt, nicht still beschnitten.
 */
function bw_zonen_schluessel()
{
    return array(
        'schluessel' => 'text', 'name' => 'text',
        'flaeche' => 'zahl', 'bepflanzung' => 'text', 'boden' => 'text',
        'kc' => 'zahl', 'zr' => 'zahl', 'p' => 'zahl',
        'theta_fc' => 'zahl', 'theta_wp' => 'zahl',
        'theta_fc_eigen' => 'zahl', 'theta_wp_eigen' => 'zahl',
        'rate_mmh' => 'zahl', 'mikroklima' => 'zahl',
        'rate_gemessen' => 'zahl', 'im_zyklus' => 'zahl',
        'feuchte_thema' => 'text', 'sensor_gewicht' => 'zahl',
        'dr' => 'zahl', 'regner' => 'text', 'dauer_s' => 'zahl',
        'hoehe_pflanze' => 'zahl', 'abfluss' => 'zahl',
        'giess_thema' => 'text', 'giess_art' => 'text',
        'rate_gemessen_am' => 'text',
        'pflanzdatum' => 'text',     // 0.9.49: Aussaat/Pflanzung, JJJJ-MM-TT oder leer
        /* Gardena-1: Ausgabeart (fehlt = ueber Loxone) und Geraetename. */
        'ausgabe' => 'text', 'gardena_ventil' => 'text',
        /* 0.9.52: Wichtigkeit (0 = automatisch aus der Bepflanzung, 1 zuerst .. 3 zuletzt) und Durchfluss
         * in Litern je Minute (0 = nicht gemessen) fuer die Rangfolge bei knappem Wasservorrat. */
        'wichtigkeit' => 'zahl', 'durchfluss_lmin' => 'zahl',
    );
}

/**
 * Eine Zonenliste aus einer Sicherungsdatei pruefen.
 *
 * Rueckgabe: array(Liste|null, Beanstandungen[]). Wie bei der
 * Konfiguration gilt: eine einzige Beanstandung heisst, dass GAR NICHTS
 * uebernommen wird - eine zur Haelfte zurueckgespielte Zonentabelle ist
 * schlimmer als die alte, und man sieht es ihr nicht an.
 */
function bw_zonen_pruefen($liste, &$namen = null)
{
    /* X-3 (Verbesserungsbau 30.09.2026): zu jeder Beanstandung ein NAME,
     * nie ein Wert - fuer die Warnung beim Sichern. */
    if (!is_array($namen)) { $namen = array(); }
    $mangel = array();
    if (!is_array($liste)) {
        $namen[] = 'zonen';
        return array(null, array(bw_t('EINST.SICH_ZONEN_KEINE_LISTE')));
    }
    $erlaubt = bw_zonen_schluessel();
    $gesehen = array();
    $aus = array();
    foreach (array_values($liste) as $i => $z) {
        if (!is_array($z)) {
            $mangel[] = sprintf(bw_t('EINST.SICH_ZONE_KAPUTT'), (int) $i + 1);
            $namen[] = 'zonen[' . (int) $i . ']';
            continue;
        }
        $s = isset($z['schluessel']) ? (string) $z['schluessel'] : '';
        /* Derselbe Schluesselraum wie am Endpunkt (webfrontend/html/index.php):
         * Kleinbuchstaben, Ziffern, Strich, Unterstrich. Ein Schluessel mit
         * Schraegstrich oder Leerzeichen ergaebe ein MQTT-Thema, das niemand
         * abonnieren kann. */
        if (!preg_match('/^[a-z0-9_-]{1,40}$/', $s)) {
            $mangel[] = sprintf(bw_t('EINST.SICH_ZONE_SCHLUESSEL'),
                                htmlspecialchars($s, ENT_QUOTES, 'UTF-8'));
            $namen[] = 'zonen[' . (int) $i . '].schluessel';
            continue;
        }
        if (isset($gesehen[$s])) {
            $mangel[] = sprintf(bw_t('EINST.SICH_ZONE_DOPPELT'),
                                htmlspecialchars($s, ENT_QUOTES, 'UTF-8'));
            $namen[] = 'zonen[' . (int) $i . '].schluessel';
            continue;
        }
        $gesehen[$s] = 1;
        $neu = array();
        foreach ($z as $k => $w) {
            if (!isset($erlaubt[$k])) {
                $mangel[] = sprintf(bw_t('EINST.SICH_ZONE_FREMD'),
                                    htmlspecialchars((string) $k, ENT_QUOTES, 'UTF-8'),
                                    htmlspecialchars($s, ENT_QUOTES, 'UTF-8'));
                $namen[] = 'zonen[' . (int) $i . '].' . substr((string) $k, 0, 60);
                continue;
            }
            if (!bw_wert_taugt($w)) {
                $mangel[] = sprintf(bw_t('EINST.SICH_ZONE_WERT'),
                                    htmlspecialchars((string) $k, ENT_QUOTES, 'UTF-8'),
                                    htmlspecialchars($s, ENT_QUOTES, 'UTF-8'));
                $namen[] = 'zonen[' . (int) $i . '].' . (string) $k;
                continue;
            }
            if ($erlaubt[$k] === 'zahl') {
                if (!is_numeric($w) && !is_bool($w)) {
                    $mangel[] = sprintf(bw_t('EINST.SICH_ZONE_WERT'),
                                        htmlspecialchars((string) $k, ENT_QUOTES, 'UTF-8'),
                                        htmlspecialchars($s, ENT_QUOTES, 'UTF-8'));
                    $namen[] = 'zonen[' . (int) $i . '].' . (string) $k;
                    continue;
                }
                /* O5: dieselben Grenzen wie das Formular. */
                if (!bw_zonen_zahl_taugt($k, $w)) {
                    $mangel[] = sprintf(bw_t('EINST.SICH_ZONE_BEREICH'),
                                        htmlspecialchars((string) $k, ENT_QUOTES, 'UTF-8'),
                                        htmlspecialchars($s, ENT_QUOTES, 'UTF-8'));
                    $namen[] = 'zonen[' . (int) $i . '].' . (string) $k;
                    continue;
                }
                $neu[$k] = (float) $w;
            } else {
                /* O5: Auswahllisten, Name und Themen wie im Formular. */
                if (!bw_zonen_text_taugt($k, $w)) {
                    $mangel[] = sprintf(bw_t('EINST.SICH_ZONE_BEREICH'),
                                        htmlspecialchars((string) $k, ENT_QUOTES, 'UTF-8'),
                                        htmlspecialchars($s, ENT_QUOTES, 'UTF-8'));
                    $namen[] = 'zonen[' . (int) $i . '].' . (string) $k;
                    continue;
                }
                $neu[$k] = (string) $w;
            }
        }
        /* O5: die Pflichtschluessel. Eine Zone nur aus dem Schluessel lief
         * bis 0.9.34 durch und liess die Seite danach elfmal "Undefined
         * array key" melden. */
        foreach (bw_zonen_pflicht() as $pk) {
            if (!array_key_exists($pk, $z)) {
                $mangel[] = sprintf(bw_t('EINST.SICH_ZONE_PFLICHT'),
                                    htmlspecialchars($pk, ENT_QUOTES, 'UTF-8'),
                                    htmlspecialchars($s, ENT_QUOTES, 'UTF-8'));
                $namen[] = 'zonen[' . (int) $i . '].' . $pk;
            }
        }
        /* 0.9.49: wie im Formular - ein Datum nur bei einer Bepflanzung mit Phasen. */
        if (isset($neu['pflanzdatum']) && $neu['pflanzdatum'] !== ''
            && isset($neu['bepflanzung']) && !bw_bepflanzung_hat_phasen($neu['bepflanzung'])) {
            $mangel[] = sprintf(bw_t('EINST.SICH_ZONE_BEREICH'), 'pflanzdatum',
                                htmlspecialchars($s, ENT_QUOTES, 'UTF-8'));
            $namen[] = 'zonen[' . (int) $i . '].pflanzdatum';
        }
        /* Gardena-1: eine Zone mit Ausgabeart GARDENA braucht den
         * Geraetenamen - sonst haette sie weder Loxone noch ein Ventil. */
        if (isset($neu['ausgabe']) && $neu['ausgabe'] === 'gardena'
            && (!isset($neu['gardena_ventil']) || trim($neu['gardena_ventil']) === '')) {
            $mangel[] = sprintf(bw_t('EINST.SICH_ZONE_GARDENA'),
                                htmlspecialchars($s, ENT_QUOTES, 'UTF-8'));
            $namen[] = 'zonen[' . (int) $i . '].gardena_ventil';
        }
        $aus[] = $neu;
    }
    return array($mangel ? null : $aus, $mangel);
}

/**
 * Die Quellenzuordnung aus einer Sicherungsdatei pruefen.
 *
 * Vier Schluessel sind zugelassen; 'felder' traegt je Messgroesse ein
 * Verzeichnis mit Weg, Thema, Pfad und Einheit. Steuerzeichen und
 * Anfuehrungszeichen fliegen heraus - dieselbe Saeuberung wie im Formular.
 */
function bw_quellen_pruefen($q, &$namen = null)
{
    /* X-3: zu jeder Beanstandung ein NAME, nie ein Wert. */
    if (!is_array($namen)) { $namen = array(); }
    $mangel = array();
    if (!is_array($q)) {
        $namen[] = 'quellen';
        return array(null, array(bw_t('EINST.SICH_QUELLEN_KEINE')));
    }
    $aus = array();
    foreach ($q as $k => $w) {
        if (!in_array($k, array('felder', 'http_url', 'vorlage', 'mqtt_thema'), true)) {
            $mangel[] = sprintf(bw_t('EINST.SICH_QUELLEN_FREMD'),
                                htmlspecialchars((string) $k, ENT_QUOTES, 'UTF-8'));
            $namen[] = 'quellen.' . substr((string) $k, 0, 60);
            continue;
        }
        if ($k === 'felder') {
            if (!is_array($w)) {
                $mangel[] = bw_t('EINST.SICH_QUELLEN_FELDER');
                $namen[] = 'quellen.felder';
                continue;
            }
            $f = array();
            foreach ($w as $g => $e) {
                if (!is_array($e) || !isset($e['weg'])
                    || !in_array((string) $e['weg'], array('mqtt', 'http'), true)) {
                    $mangel[] = sprintf(bw_t('EINST.SICH_QUELLEN_WEG'),
                                        htmlspecialchars((string) $g, ENT_QUOTES, 'UTF-8'));
                    $namen[] = 'quellen.felder.' . substr((string) $g, 0, 60);
                    continue;
                }
                $e2 = array('weg' => (string) $e['weg']);
                /* O5 (Durchgang 30.09.2026): wie das Formular - aber
                 * ABGEWIESEN statt still gesaeubert: ein Zeichen, das das
                 * Formular entfernt, ist in einer Sicherung ein Mangel. */
                $bw_qok = preg_match('/^[a-z0-9_]{1,40}$/', (string) $g) === 1;
                foreach (array('thema', 'pfad', 'einheit_quelle') as $t) {
                    if (!isset($e[$t])) { continue; }
                    if (!bw_wert_taugt($e[$t])
                        || preg_match('/[\x00-\x1F\x7F"\']/', (string) $e[$t])
                        || ($t === 'einheit_quelle'
                            && !preg_match('#^[A-Za-z0-9/]{0,20}$#', (string) $e[$t]))) {
                        $bw_qok = false;
                        continue;
                    }
                    $e2[$t] = (string) $e[$t];
                }
                if ($e2['weg'] === 'mqtt' && (!isset($e2['thema']) || trim($e2['thema']) === '')) { $bw_qok = false; }
                if ($e2['weg'] === 'http' && (!isset($e2['pfad']) || trim($e2['pfad']) === '')) { $bw_qok = false; }
                if (!$bw_qok) {
                    $mangel[] = sprintf(bw_t('EINST.SICH_QUELLEN_FELD'),
                                        htmlspecialchars((string) $g, ENT_QUOTES, 'UTF-8'));
                    $namen[] = 'quellen.felder.' . substr((string) $g, 0, 60);
                    continue;
                }
                $f[(string) $g] = $e2;
            }
            $aus['felder'] = $f;
            continue;
        }
        /* O5 (Durchgang 30.09.2026): dieselben Muster wie die Formulare -
         * http_url nur http/https (bis 0.9.34 ging file:/// durch), die
         * Vorlage aus der Liste, das Horchthema nach dem Formularmuster. */
        $bw_qs = is_string($w) || is_numeric($w) ? (string) $w : '';
        $bw_qtaugt = bw_wert_taugt($w) && !preg_match('/[\x00-\x1F\x7F"\']/', $bw_qs);
        if ($bw_qtaugt && $k === 'http_url' && $bw_qs !== ''
            && !preg_match('#^https?://\S{3,200}\z#i', $bw_qs)) { $bw_qtaugt = false; }
        if ($bw_qtaugt && $k === 'mqtt_thema' && $bw_qs !== ''
            && !preg_match('#^[A-Za-z0-9_/\#+.\-]{1,128}$#', $bw_qs)) { $bw_qtaugt = false; }
        if ($bw_qtaugt && $k === 'vorlage' && $bw_qs !== '') {
            $bw_qv = bw_vorlagen();
            if (!isset($bw_qv['vorlagen'][$bw_qs]) || $bw_qs[0] === '_') { $bw_qtaugt = false; }
        }
        if (!$bw_qtaugt) {
            $mangel[] = sprintf(bw_t('EINST.SICH_QUELLEN_WERT'),
                                htmlspecialchars((string) $k, ENT_QUOTES, 'UTF-8'));
            $namen[] = 'quellen.' . (string) $k;
            continue;
        }
        $aus[$k] = $bw_qs;
    }
    return array($mangel ? null : $aus, $mangel);
}

/**
 * Was der Knopf "Einstellungen sichern" ausgibt.
 *
 * Drei Abschnitte statt einer flachen Liste. Der Zweck der Knoepfe ist der
 * Umzug auf einen zweiten LoxBerry; bis 0.9.21 standen dort danach die
 * Einstellungen und das Token, aber keine Zone und keine Quellenzuordnung -
 * samt der Becherprobe, die der Anwender von Hand gemessen hatte.
 *
 * Der lesbare Kopf '_stand' sagt, woher die Datei stammt; '_fassung' sagt
 * dem Lesecode, welche Gestalt er vor sich hat.
 */
/**
 * Die Fassungsnummer aus plugin.cfg lesen.
 *
 * Keine zweite Stelle im Quelltext: 'Fassungsnummer aus einer Quelle' ist
 * Hausstandard, und eine Konstante hier waere beim naechsten Release
 * genau die Stelle, die niemand nachzieht. Findet sich die Datei nicht,
 * bleibt das Feld leer - der Kopf der Sicherungsdatei ist Lesehilfe, kein
 * Pruefmerkmal.
 */
/* ------------------------------------------------------------------
 * Sprachausgabe (Nr. 36 b, Stufe 2, seit 0.9.38)
 * ------------------------------------------------------------------
 * Die Bewaesserung spricht ueber die gemeinsame Sprachausgabe der Plugins
 * dieses Hauses (sprachausgabe.php). Angesagt wird nur, was der Dienst selbst
 * erlebt: das Ende des GARDENA-Laufs einer Nacht und eine Stoerung an einem
 * GARDENA-Ventil, das er direkt schaltet (bin/ventil.py). Der Dienst (Python)
 * spricht ueber die Bruecke bin/bw_ansage.php; Haken und Wiederholsperre
 * entscheidet er selbst (ansage_ereignis() in bin/bewaesserung_dienst.py).
 */

/** Erlaubte Ausgabearten: alle des Moduls ausser 'audioserver' - die Linie hat
 *  keinen Antwortweg, auf dem Loxone einen Ansagetext abholt.
 *  Seit 0.9.45 (Nachtwelle N9, Modul 1.2.0, Pflegewelle 22) dazu Sonos4Lox und - nur ab Modul 1.1.4, damit
 *  eine zuerst geladene aeltere Abschrift nichts anbietet, was sie nicht kann - SonoX (ungemessen, kein Sonos im
 *  Haus; das Modul prueft Installation und Zone bzw. Raum). Weitere Ausgabeziele (Tabelle, 'ziele') seit 0.9.45
 *  mit Stamm 1.2.1 - bw_mit_zielen() unten; ohne Tabelle wie 1.1.4. */
function bw_ansage_modi()
{
    $m = array('aus', 'musicserver', 'ms4h', 'custom', 'alexang', 'cc4lox', 'sonos4lox');
    if (defined('ANSAGE_FASSUNG') && version_compare(ANSAGE_FASSUNG, '1.1.4', '>=')) {
        $m[] = 'sonox';
    }
    return $m;
}

/** Optionen fuer Formular-Baustein und Formular-Lesen. */
function bw_ansage_opt()
{
    return array('modi' => bw_ansage_modi());
}

/** Welle Mehrfach-Ziele (Sprachmodul 1.2.1): bietet diese Linie die Tabelle der weiteren Ausgabeziele an? Nur, wenn die
 *  geladene Abschrift sie kann - laden zwei Abschriften im selben Prozess, gilt die zuerst geladene. */
function bw_mit_zielen() {
    return version_compare(ANSAGE_FASSUNG, '1.2.0', '>=') && function_exists('ansage_ziele_html')
        && function_exists('ansage_ziele_pruefen') && function_exists('ansage_testknoepfe_html');
}

/** Welle Mehrfach-Ziele (0.9.45), X-2: aus den gesammelten Eingaben (bw_eingaben_sammeln(), Schluessel name[N]) wieder
 *  das POST der Tabelle (ziele_post); null, wenn die Tabelle nicht darin steht (die gespeicherten Ziele bleiben sichtbar). */
function bw_ziele_x2_post(array $werte)
{
    $p = array();
    foreach ($werte as $k => $v) {
        if (is_string($v) && preg_match('/^(tts_ziel_[a-z]+)\[([2-9])\]\z/', (string) $k, $m)) { $p[$m[1]][(int) $m[2]] = $v; }
    }
    return isset($p['tts_ziel_art']) ? $p : null;
}

/* Hier stand bis 0.9.56 bw_sicherung_spaet() (Welle Mehrfach-Ziele, 0.9.45): fehlte die Liste der weiteren Ziele
 * (tts.ziele) in einer Sicherung, galten die jetzigen weiter. Seit 0.9.57 sagt das die Beschreibung fuer das
 * Sicherungsmodul ('fehlt' => 'behalten' am Unterschluessel ziele, bw_sicherung_beschreibung()); das Modul nennt
 * den Namen tts.ziele in der Meldung. */

/** Die Anlaesse: Haken in der Konfiguration => Kennung der Texte (EINST.L_ANSAGE_<K>, TEST.A_ANSAGE_<K>). */
/* ---------------- Sprachansagen: Regeln aus dem Stamm (0.9.46, Welle S2, Stamm sprachausgabe.php 1.3.2) ----------------
 *
 * Nachtruhe, Sperre und Schalter "Ansagen aus" stehen im Stamm. Ab Werk EIN: ansage_werk_block() in den Vorgaben, also nur fuer einen
 * nie gespeicherten Block; ein gespeicherter bleibt, auch 'aus'. Ein Minutenlauf und ein Dienst sprechen nie selbst: Sie legen den Anlass
 * in <Daten>/ansage_warte.json, ein abgekoppelter Sender (php -r, eigene Sperre) spricht und wartet auf die Lautsprecher.
 */

/** So alt darf ein wartender Anlass werden (nach einem Update oder Hang wird nichts Aufgestautes angesagt). */
if (!defined('BW_ANSAGE_HOECHSTALTER')) { define('BW_ANSAGE_HOECHSTALTER', 600); }

/** Die Regeln: gespeichert und gueltig, sonst aus einer alten Einstellung dieser Linie, sonst die Vorgabe (mit Nachtruhe). */
function bw_ansage_regeln($cfg = null)
{
    if ($cfg === null) { $cfg = bw_config(false); }
    $g = '';
    if (isset($cfg['ansage_regeln'])) {
        $r = ansage_regeln_wert($cfg['ansage_regeln'], $g);
        return $r === null ? ansage_regeln_vorgaben() : $r;
    }
    $r = ansage_regeln_vorgaben();
    $p = ansage_regeln_wert($r, $g);
    return $p === null ? ansage_regeln_vorgaben() : $p;
}

/**
 * 0.9.62 (Entscheidung des Hausherrn 22.11.2026, Sprachmodul 1.5.0): Gilt jetzt die Nachtruhe - mit den Regeln fuer heute? An Nicht-Schultagen endet
 * sie spaeter (ansage_regeln_heute_lesen(): hoechstens eine kurze Sitzung am Broker, nur wenn es etwas aendern kann).
 * Mit einem Sprachmodul vor 1.5.0 wie bisher ansage_nachtruhe(). $k wie bw_ansage_k(); $k['haus'] ersetzt die Sitzung.
 */
function bw_nachtruhe_heute(array $rg, $jetzt, array $k = array())
{
    $jetzt = (int) $jetzt;
    if (ansage_nachtruhe($rg, $jetzt)) { return true; }
    if (!function_exists('ansage_regeln_heute_lesen')) { return false; }
    list($rh) = ansage_regeln_heute_lesen($rg, $k + array('jetzt' => function () use ($jetzt) { return $jetzt; }));
    return ansage_nachtruhe($rh, $jetzt);
}

/** Die Warteliste unter einer Dateisperre aendern: $fn(Liste) -> array(neue Liste, Ergebnis). */
function bw_ansage_warte($fn)
{
    $d = bw_paths()['datadir'];
    if (!is_dir($d)) { @mkdir($d, 0775, true); }
    $f = $d . '/ansage_warte.json';
    $h = @fopen($f, 'c+');
    if ($h === false) { return null; }
    if (!flock($h, LOCK_EX)) { fclose($h); return null; }
    $alt = json_decode((string) stream_get_contents($h), true);
    list($neu, $erg) = call_user_func($fn, is_array($alt) ? $alt : array());
    rewind($h);
    ftruncate($h, 0);
    fwrite($h, (string) json_encode($neu));
    fflush($h);
    flock($h, LOCK_UN);
    fclose($h);
    @chmod($f, 0600);
    return $erg;
}

/**
 * Anlaesse hinlegen und den Sender starten; wartet auf nichts. $l: Eintraege fuer ansage_regel_sprechen() (schluessel, text, dringend,
 * sperre_min, nur_nach). Die Schale schliesst vor dem exec jede Deskriptor-Nummer ueber 2, sonst erbte der Sender die Sperren des Rufers.
 */
function bw_ansage_legen(array $l, $jetzt = null)
{
    if (!$l) { return 'nichts'; }
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    bw_ansage_warte(function ($alt) use ($l, $jetzt) {
        foreach ($l as $e) { $alt[] = $e + array('zeit' => $jetzt); }
        return array(array_slice($alt, -50), null);
    });
    $php = (defined('PHP_BINARY') && PHP_BINARY !== '' && is_executable(PHP_BINARY) && stripos(basename(PHP_BINARY), 'php') === 0 && stripos(basename(PHP_BINARY), 'fpm') === false) ? PHP_BINARY : 'php';
    $befehl = 'for f in /proc/$$/fd/*; do n=${f##*/}; [ "$n" -gt 2 ] 2>/dev/null && eval "exec $n>&-"; done; '
            . 'exec ' . escapeshellarg($php) . ' -r ' . escapeshellarg('chdir(dirname($argv[1])); $_SERVER["SCRIPT_FILENAME"] = $_SERVER["PHP_SELF"] = $argv[1]; require $argv[1]; bw_ansage_senden();') . ' -- ' . escapeshellarg(__FILE__);
    $aus = array();
    $rc = 1;
    @exec('bash -c ' . escapeshellarg($befehl) . ' </dev/null >/dev/null 2>&1 &', $aus, $rc);
    return $rc === 0 ? 'gestartet' : 'kein_start';
}

/** Das Sprechtoken aus Alexa-NG und Chromecast4lox uebernehmen (Stamm 1.3.1). Schreibt NUR bei einer Aenderung, nennt nie das Token. */
function bw_ansage_token_pflegen($cfg = null)
{
    if ($cfg === null) { $cfg = bw_config(false); }
    list($neu, $her2, $g) = ansage_token_abgleich(bw_tts($cfg), isset($cfg['ansage_token_herkunft']) ? $cfg['ansage_token_herkunft'] : array(), bw_ansage_k());
    if (!$g) { return false; }
    $cfg = bw_config(false);
    $cfg['tts'] = $neu;
    $cfg['ansage_token_herkunft'] = $her2;
    if (!bw_config_speichern($cfg)) { return false; }
    bw_log('Ansage: Sprechtoken uebernommen (' . implode(', ', $g) . ').');
    return true;
}

/** Der Block fuer Testansage und Pruefzeile: uebernommene Token aufgeloest. Nur im Speicher. */
function bw_ansage_vor_ort($cfg = null)
{
    if ($cfg === null) { $cfg = bw_config(false); }
    return ansage_tafel_einreihen(ansage_token_fuer_lauf(bw_tts($cfg), isset($cfg['ansage_token_herkunft']) ? $cfg['ansage_token_herkunft'] : array(), bw_ansage_k()), bw_ansage_regeln($cfg), bw_ansage_k(), true);     // Stamm 1.4.0: die Tafel, wenn sie bereitsteht
}

/** Der Block fuer die Pruefzeile: nur die eingerichteten Ziele; ist keines eingerichtet, sagt die Zeile "aus" statt eines Kreuzes. */
function bw_ansage_pruefblock($cfg = null)
{
    if ($cfg === null) { $cfg = bw_config(false); }
    $t = bw_tts($cfg);
    if ($t['mode'] === 'aus') { return $t; }
    list($b) = ansage_ziele_bereit(bw_ansage_vor_ort($cfg), bw_ansage_k());
    if ($b === null) { $t['mode'] = 'aus'; return $t; }
    return $b;
}

/** Die Lage im Reiter Test: Ziele, Nachtruhe, Schalter. Nur im geoeffneten Reiter (der Schalter fragt den Broker). */
function bw_ansage_lage_html($cfg = null)
{
    if ($cfg === null) { $cfg = bw_config(false); }
    $k = bw_ansage_k();
    $o = array();
    foreach (ansage_regel_lage(bw_tts($cfg), bw_ansage_regeln($cfg), $k, true) as $z) {
        $o[] = '<div class="sm-hilfe">' . htmlspecialchars((string) $z[1], ENT_QUOTES, 'UTF-8') . '</div>';
    }
    return implode("\n", $o) . "\n";
}

/** Die Felder der Regeln fuer die Einmalmeldung (X-2). */
function bw_ansage_regel_felder(array $anlaesse = array())
{
    return ansage_regeln_x2_felder($anlaesse);
}

/**
 * Im Vorgang sprechen, wo der Rufer das Ergebnis braucht (Antwort an Loxone, Befehl): Regeln aus dem Stamm mit "dringend, ohne Sperre" - es zaehlt nur der Schalter.
 * Schalter gesetzt: stand -1, Kennung SCHALTER. Nichts bereit oder Original-Audioserver: wie bisher ansage_sprechen(), damit die Antwort sagt, was fehlt.
 */
function bw_ansage_direkt($text, array $e = array(), $tts = null)
{
    $conf = bw_config(false);
    $k = bw_ansage_k();
    $t = $tts === null ? bw_tts($conf) : $tts;
    $a = ansage_regel_sprechen(array($e + array('schluessel' => 'direkt', 'text' => (string) $text, 'dringend' => true, 'sperre_min' => 0)), $t, bw_ansage_regeln($conf), $k);
    if ($a['r'] !== null) { return $a['r']; }
    if ($a['regel'] === 'SCHALTER') {
        return array('stand' => -1, 'kennung' => 'SCHALTER', 'art' => isset($t['mode']) ? (string) $t['mode'] : '-', 'http' => 0, 'zeile' => '', 'zeichen' => 0);
    }
    return ansage_sprechen((string) $text, $t, $k);
}

/**
 * Der Sender: eigene Sperre, nimmt die Warteliste und spricht nach den Regeln. "aus" und "kein Ziel eingerichtet" hinterlassen keine Zeile;
 * ein gescheitertes Ziel genau eine je Aenderung (ab Werk EIN darf kein Protokoll vollaufen). Text und Token stehen nie im Protokoll.
 */
function bw_ansage_senden($jetzt = null)
{
    $d = bw_paths()['datadir'];
    if (!is_dir($d)) { @mkdir($d, 0775, true); }
    $fh = @fopen($d . '/ansage_senden.lock', 'c');
    if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) { return 'laeuft'; }
    $erg = 'nichts';
    $l = bw_ansage_warte(function ($alt) { return array(array(), $alt); });
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    $frisch = array();
    foreach (is_array($l) ? $l : array() as $e) {
        if (is_array($e) && isset($e['zeit']) && $jetzt - (int) $e['zeit'] <= BW_ANSAGE_HOECHSTALTER) { $frisch[] = $e; }
    }
    if ($frisch) {
        $conf = bw_config(false);
        bw_ansage_token_pflegen($conf);
        $conf = bw_config(false);
        bw_meld_senden($frisch, $conf);     // 0.9.63: dieselben Anlaesse an SignalBot (eigene Haken)
        $frisch = bw_meld_nur_ansage($frisch, $conf);     // die Ansage nur mit ihrem eigenen Haken
        $a = ansage_regel_sprechen($frisch, bw_tts($conf), bw_ansage_regeln($conf), bw_ansage_k());
        $erg = $a['regel'] !== '' ? $a['regel'] : 'gesprochen';
        if ($a['r'] !== null) {
            $merk = $d . '/ansage_lage.txt';
            $lage = $a['r']['stand'] === 1 ? 'gesprochen' : ansage_kurz($a['r']);
            if ($a['r']['stand'] === 1 || (string) @file_get_contents($merk) !== $lage) { bw_log('Ansage: ' . ansage_regel_kurz($a)); }
            @file_put_contents($merk, $lage);
        } elseif ($a['regel'] !== 'AUS' && $a['regel'] !== 'KEIN_ZIEL') {
            bw_log('Ansage entfaellt: ' . ansage_regel_kurz($a));
        }
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    return $erg;
}

function bw_ansage_anlaesse()
{
    return array('ansage_ende' => 'ENDE', 'ansage_ventil' => 'VENTIL', 'ansage_sperre' => 'SPERRE');     // SPERRE: 0.9.49
}

/** Der Block tts. Nie gesetzt: ab Werk (ansage_werk_block(), wie bw_vorgaben()). Gespeichert: geprueft und
 *  vervollstaendigt; ein ungueltiger gilt als 'aus' und schaltet nie etwas ein (0.9.49, Stamm). */
function bw_tts($cfg = null)
{
    if (!is_array($cfg)) { $cfg = bw_config(false); }
    if (!array_key_exists('tts', $cfg)) { return ansage_werk_block(); }
    return ansage_block_oder_aus($cfg['tts'], bw_ansage_modi());
}

/** Der Kontext des Moduls: Webport, Kopfzeile, Ordner fuer <art>_letzte.json, Texte. */
function bw_ansage_k()
{
    $p = bw_paths();
    return array(
        'werk' => ansage_werk_modus(),
        'port'   => ansage_webport($p['home'] !== '' ? $p['home'] . '/config/system/general.json' : ''),
        'kopf'   => array('User-Agent: LoxBerry Bewaesserung'),
        'ordner' => @is_dir($p['datadir']) ? $p['datadir'] : '',
        't'      => function ($s) { return bw_t($s); },
        /* K_TTS_EINTRAG: den Satz bringt das Modul seit 1.1.2 selbst mit (wortgleich); die
         * Umlenkung auf EINST.SICH_TTS_EINTRAG ist seit 0.9.39 gestrichen (X-10).
         * K_KEIN_FELD bleibt umgelenkt: der Satz der Linie ("kein Verzeichnis") ist nicht der
         * des Moduls ("kein Feld von Einstellungen"). Ab Werk aus - kein 'werk'. */
        'schluessel' => array('K_KEIN_FELD' => 'EINST.SICH_TTS_KEIN_FELD'),
    );
}

/** Ein Name (Zone, Ventil) fuer den Ansagesatz: ohne Steuerzeichen, ohne < > und ",
 *  die Alexa-NG/Chromecast abweisen; '' wenn nichts bleibt. */
function bw_ansage_name($w)
{
    if (!is_string($w) || preg_match('//u', $w) !== 1) { return ''; }
    $w = trim((string) preg_replace('/[\x00-\x1F\x7F<>"\s]+/u', ' ', $w));
    return strlen($w) <= 200 ? $w : '';
}

/**
 * Der Satz zu einem Auftrag des Dienstes (bin/bw_ansage.php), aus der Sprachdatei
 * (Abschnitt SPRECHEN). '' fuer einen unbekannten oder unvollstaendigen Auftrag.
 *   ende:   zonen (Zahl der fertig gegossenen Zonen), vollstaendig (0/1)
 *   ventil: zone, ventil (Ersatz, wenn die Zone keinen Namen hat), befehl oeffnen|schliessen
 *   sperre: grund frost|wind|beide (0.9.49)
 */
function bw_ansage_text($d)
{
    if (!is_array($d) || !isset($d['anlass']) || !is_string($d['anlass'])) { return ''; }
    if ($d['anlass'] === 'ende') {
        $n = (isset($d['zonen']) && is_int($d['zonen'])) ? $d['zonen'] : -1;
        if ($n < 0 || $n > 1000) { return ''; }
        $voll = isset($d['vollstaendig']) && $d['vollstaendig'] === 1;
        if (!$voll || $n === 0) { return bw_t('SPRECHEN.ENDE_TEIL'); }
        return $n === 1 ? bw_t('SPRECHEN.ENDE_1') : sprintf(bw_t('SPRECHEN.ENDE_N'), $n);
    }
    if ($d['anlass'] === 'ventil') {
        $z = bw_ansage_name(isset($d['zone']) ? $d['zone'] : null);
        if ($z === '') { $z = bw_ansage_name(isset($d['ventil']) ? $d['ventil'] : null); }
        $b = isset($d['befehl']) ? $d['befehl'] : '';
        if ($z === '' || !in_array($b, array('oeffnen', 'schliessen'), true)) { return ''; }
        return sprintf(bw_t($b === 'oeffnen' ? 'SPRECHEN.VENTIL_AUF' : 'SPRECHEN.VENTIL_ZU'), $z);
    }
    if ($d['anlass'] === 'sperre') {     // 0.9.49
        if (isset($d['grund']) && $d['grund'] === 'zisterne') {     // 0.9.52
            $n = (isset($d['zonen']) && is_int($d['zonen'])) ? $d['zonen'] : 1;
            if ($n < 1 || $n > 1000) { return ''; }
            return $n === 1 ? bw_t('SPRECHEN.SPERRE_ZISTERNE_1') : sprintf(bw_t('SPRECHEN.SPERRE_ZISTERNE_N'), $n);
        }
        if (isset($d['grund']) && $d['grund'] === 'zisterne_gekuerzt') {     // 0.9.53: Teilgabe, nichts ausgelassen
            $n = (isset($d['zonen']) && is_int($d['zonen'])) ? $d['zonen'] : 1;
            if ($n < 1 || $n > 1000) { return ''; }
            return $n === 1 ? bw_t('SPRECHEN.SPERRE_ZISTERNE_GEKUERZT_1')
                            : sprintf(bw_t('SPRECHEN.SPERRE_ZISTERNE_GEKUERZT_N'), $n);
        }
        $g = array('frost' => 'SPRECHEN.SPERRE_FROST', 'wind' => 'SPRECHEN.SPERRE_WIND', 'beide' => 'SPRECHEN.SPERRE_BEIDE');
        return (isset($d['grund']) && is_string($d['grund']) && isset($g[$d['grund']])) ? bw_t($g[$d['grund']]) : '';
    }
    return '';
}

function bw_plugin_fassung()
{
    /* NEU: zuerst LoxBerry selbst fragen.
     *
     * Am Geraet gemessen (07.09.2026): plugininstall.pl liest die
     * plugin.cfg aus dem Auspackordner und loescht sie danach -
     * installiert wird sie NIRGENDWOHIN. Eine Fassungsfunktion, die nur
     * Dateien kennt, gibt auf jeder Installation eine leere Zeichenkette
     * zurueck; im Arbeitsordner faellt das nie auf, weil dort der
     * Archivfall der Kandidatenliste immer trifft.
     *
     * LBSystem::pluginversion() (loxberry_system.php:403) liest die
     * plugindatabase.json und ist die Auskunft von LoxBerry selbst.
     * Die Dateikandidaten darunter bleiben stehen - sie tragen den
     * Auspackordner, und der ist der Pruefstand. */
    if (class_exists('LBSystem', false)
        && method_exists('LBSystem', 'pluginversion')) {
        /* Ueber den Ordnernamen fragen (Regeln/03): ohne Argument haengt die
         * Antwort am ersten eingebundenen Skript - am Geraet gemessen
         * 17.09.2026: aus einem fremden Einstieg (php -r) NULL, mit dem
         * Ordnernamen die installierte Fassung. Installiert liegt diese Datei
         * unter webfrontend/html(auth)/plugins/<ordner>/. */
        $aus = @LBSystem::pluginversion(basename(__DIR__));
        if ($aus !== null && trim((string) $aus) !== '') {
            return trim((string) $aus);
        }
    }
    static $f = null;
    if ($f !== null) { return $f; }
    $f = '';
    /* BERICHTIGT 07.09.2026, zwei Sachen an dieser Stelle:
     *
     * 1. Der zweite Kandidat war die plugindatabase.json - abgefragt mit
     *    /^VERSION=([0-9][0-9.]*)/m. Dort steht kein VERSION=; die Datei ist
     *    JSON. Der Rueckfall sah richtig aus und hat NIE getroffen. Das ist
     *    der gefaehrlichere Fall: ohne Rueckfall waere es aufgefallen. Die
     *    Datenbank fragt jetzt LBSystem::pluginversion() weiter oben ab.
     * 2. Der Dateikandidat lag eine Ebene zu hoch: von webfrontend/html aus
     *    ist der Auspackordner dirname(dirname(...)), nicht
     *    dirname(dirname(dirname(...))) - letzteres zeigt auf den Ordner
     *    UEBER dem Plugin. Am Pruefstand gemessen: die Lage "Auspackordner"
     *    gab eine leere Zeichenkette, obwohl die plugin.cfg dalag.
     * Die alte Form stand bis 0.9.32 als zweiter Eintrag daneben ("kostet
     * nichts"). Sie kostete doch: aus einem Archiv unter / ist der Ordner
     * ueber dem Plugin die Laufwerkswurzel, und gelesen wurde /plugin.cfg (in
     * WSL gemessen, Pruefung-Bewaesserung-0.9.33, Fall P8a, chroot:
     * Ergebnis 6.6.6 aus einer fremden Datei). */
    foreach (array(dirname(dirname(__DIR__)) . '/plugin.cfg') as $k) {
        if (!is_file($k)) { continue; }
        $t = (string) @file_get_contents($k);
        if (preg_match('/^VERSION=([0-9][0-9.]*)/m', $t, $m)) { $f = $m[1]; break; }
    }
    return $f;
}

/* ==================================================================
 * EINSTELLUNGEN SICHERN UND ZURUECKSPIELEN (seit 0.9.57: gemeinsames Sicherungsmodul)
 * ==================================================================
 *
 * Bis 0.9.56 baute und las diese Linie ihre Sicherung selbst (bw_sicherung_bauen(), bw_sicherung_lesen()). Seit
 * 0.9.57 tun das sicherung_bauen() und sicherung_zurueckspielen() des gemeinsamen Moduls (Abschrift sicherung.php,
 * Auftrag des Hausherrn 12.11.2026: alle Plugins verhalten sich gleich); diese Linie uebergibt ihre Beschreibung
 * (bw_sicherung_beschreibung()).
 *
 * Die Datei seit 0.9.57: Kopf _hinweis, _plugin = LoxBerry-Plugin-Bewaesserung (Name des Repositorys, wie bei den
 * Linien, die nie ein _plugin schrieben: Ecowitt-Weiche, FerienFeiertage), _fassung, _stand, bei Bedarf _warnung
 * (nur Namen); danach jede Einstellung oben - samt Aktionstoken, ohne Ventil-Token fuer GARDENA, ohne Sprechtoken
 * und ohne den Vermerk ansage_token_herkunft -, dazu die Teile zonen (zonen.json) und quellen
 * (quellen_zuordnung.json).
 *
 * Aeltere Sicherungen: 0.9.22 bis 0.9.56 schrieben _stand, _fassung (die Zahl 2), config (die Einstellungen), zonen
 * und quellen, kein _plugin. Das Modul erkennt sie ueber bw_sicherung_alt_erkennen() ('uebersetzer'), packt config
 * aus ('huelle') und laesst zonen und quellen daneben stehen ('neben_huelle', Modul 1.2.6). Sicherungen ganz ohne
 * Kopf (0.9.16 bis 0.9.21, die Konfiguration flach) werden abgewiesen wie in jeder Linie (Regel 1 des Moduls,
 * Entscheidung des Hausherrn 15.11.2026). Bis 0.9.56 sagte ein Kommentar in bw_sicherung_lesen() zu, eine solche
 * flache Datei werde angenommen ("Zwei Gestalten werden angenommen"); gemessen 15.11.2026 wies 0.9.57 sie trotzdem
 * ab, weil ihr Einstellungen fehlten, die erst spaeter dazukamen - ebenso jede Sicherung von 0.9.22 bis 0.9.48
 * (PHP 7.4 und 8.4, Sicherungen aller Fassungen mit dem Knopf der Fassung gebaut: 9 von 42 angenommen).
 *
 * Wie bisher: jeder Wert geht durch bw_wert_taugt() und bw_wert_pruefen() (dieselben Grenzen wie das Formular) und
 * wird in die Art der Vorgabe gebracht; Sprachausgabe und Regeln prueft das Sprachmodul; Zonen und
 * Quellenzuordnung pruefen bw_zonen_pruefen() und bw_quellen_pruefen(); eine Datei mit Ventil-Token oder
 * Sprechtoken wird abgewiesen, die gespeicherten bleiben; fehlt die Liste tts.ziele, bleibt die geltende; eine
 * Beanstandung in einem Teil laesst alle drei unberuehrt; alle Beanstandungen werden gesammelt. Ein Teil, der in
 * der Datei fehlt, bleibt, wie er ist; einer, der darin steht, ersetzt den gespeicherten.
 *
 * Neu mit dem Modul, in allen Linien gleich: der Haken "Zurueckspielen bestaetigen"; eine unbekannte Einstellung
 * wird verworfen und genannt, statt die ganze Datei abzuweisen; ein leerer Wert ueberschreibt keinen bestehenden
 * (bis 0.9.56 nur beim Aktionstoken); eine Einstellung, die die Fassung der Datei noch nicht kannte, behaelt ihren
 * geltenden Wert und wird genannt (Regel 6 der Entscheidungen vom 12.11.2026; bis 0.9.56 wurde die Datei dann
 * abgewiesen, nur sechs spaete Schluessel gingen still auf die Werkseinstellung, das Ventil-Token blieb); eine
 * Einstellung der geltenden Konfiguration, die das Plugin nicht kennt, faellt beim Zurueckspielen weg und wird
 * genannt.
 */

/** Was einer Sicherung mit Kopf fehlen darf: die Einstellungen, die eine Vorfassung noch nicht schrieb (gemessen
 *  15.11.2026 an den Sicherungen aller 36 Fassungen 0.9.22 bis 0.9.57, je mit dem Knopf der Fassung gebaut;
 *  ansage_regeln steht seit 0.9.46 nur nach einem Speichern im Formular darin). Sie behalten den geltenden Wert,
 *  und die Meldung nennt sie. Die uebrigen 32 Einstellungen schrieb jede dieser Fassungen; fehlt eine, wird die
 *  Datei abgewiesen. */
function bw_sicherung_spaet_schluessel()
{
    return array('ecowitt_regen', 'ecowitt_ordner', 'ecowitt_token',             // seit 0.9.36
                 'gardena_ein', 'gardena_ordner', 'gardena_max_min',             // seit 0.9.37
                 'ansage_ende', 'ansage_ventil', 'tts',                          // seit 0.9.38
                 'befehle_mqtt_ein',                                             // seit 0.9.44
                 'ansage_regeln',                                                // seit 0.9.46, nur nach Speichern
                 'ansage_sperre',                                                // seit 0.9.49
                 'befehl_ventil_ein', 'befehl_ventil_max_min',                   // seit 0.9.52
                 'zisterne_einheit', 'zisterne_volumen_l', 'zisterne_reserve_prozent',     // seit 0.9.52
                 'schaubild');
}

/**
 * Merkmal der Sicherungen 0.9.22 bis 0.9.56, die noch kein _plugin trugen (Rueckruf 'uebersetzer' des Moduls):
 * _fassung ist die Zahl 2, und _stand beginnt mit dem Titel des Plugins und einem Leerzeichen. Den Titel nahm jede
 * dieser Fassungen aus ALLG.TITEL ihrer Sprachdatei, in allen 36 Fassungen gleich (gemessen 15.11.2026 an den
 * Archiven 0.9.22 bis 0.9.57): de "Bewässerung vorausschauend", en "Predictive irrigation". Er steht deshalb hier
 * fest und nicht aus der heutigen Sprachdatei: ein spaeter geaenderter Titel aendert die alten Dateien nicht.
 * Eindeutig: gemessen 15.11.2026 ueber jede Textdatei der hoechsten Fassung von 59 anderen Linien traegt keine den
 * Titel und keine ein _fassung mit einer Zahl (Regeln/05, Abschnitt "Modul 1.2.6").
 * Rueckgabe: die Datei unveraendert (ausgepackt wird im Modul) oder null - dann weist das Modul sie ab.
 */
function bw_sicherung_alt_erkennen($daten)
{
    if (!is_array($daten) || !array_key_exists('_fassung', $daten) || $daten['_fassung'] !== 2
        || !isset($daten['_stand']) || !is_string($daten['_stand'])) {
        return null;
    }
    foreach (array('Bewässerung vorausschauend', 'Predictive irrigation') as $titel) {
        if (strpos($daten['_stand'], $titel . ' ') === 0) { return $daten; }
    }
    return null;
}

/** Die Beschreibung dieser Linie fuer das gemeinsame Sicherungsmodul. */
function bw_sicherung_beschreibung()
{
    $p = bw_paths();
    $vorgaben = bw_vorgaben();
    $schluessel = array(
        /* Der Block der Sprachausgabe (seit 0.9.38): eine Sicherung dieses Plugins traegt nie ein Sprechtoken -
         * traegt die Datei eines, wird sie abgewiesen (gemessen am Block der DATEI, $roh: Regel 3 des Moduls setzt
         * ein leeres Feld vorher auf den geltenden Wert). Fehlt die Liste der weiteren Ziele (Sicherung vor
         * 0.9.45), bleibt die geltende. */
        'tts' => sicherung_block(array_merge(array_keys(ansage_werk_block()), ansage_geheim()),
                                 array('ziele' => sicherung_liste(array('art', 'wo', 'laut', 'sprache', 'ein'))
                                                  + array('fehlt' => 'behalten')))
                 + array(
                     'sichern' => 'ansage_sicherung_bereinigen',
                     'pruefen' => function ($w, $k = '', $neu = null, $roh = null) {
                         $m = ansage_sicherung_mangel($roh);
                         if ($m) {
                             return sprintf(bw_t('EINST.SICH_TTS_TOKEN'), bw_e(implode(', ', $m)));
                         }
                         $g = '';
                         if (ansage_wert_pruefen(ansage_sicherung_bereinigen($w), $g, bw_ansage_modi()) === null) {
                             return sprintf(bw_t('EINST.SICH_TTS'), bw_e(ansage_kennung_text($g, bw_ansage_k())));
                         }
                         return '';
                     },
                     'wandeln' => function ($w) {
                         $g = '';
                         return ansage_wert_pruefen(ansage_sicherung_bereinigen($w), $g, bw_ansage_modi());
                     }),
        /* "Wann gesprochen wird" (seit 0.9.46): ungueltig = abgewiesen (seit 0.9.49), gueltig = in der Form von
         * ansage_regeln_wert() uebernommen. */
        'meldung' => meld_sicherung_knoten(bw_meld_anlaesse(), bw_meld_k()),     // 0.9.63
        'schaubild' => schaubild_sicherung_knoten(array('t' => 'bw_t')),
        'ansage_regeln' => sicherung_block(array_keys(ansage_regeln_vorgaben())) + array(
            'pruefen' => function ($w) {
                $g = '';
                return ansage_regeln_wert($w, $g) === null
                    ? sprintf(bw_t('EINST.SICH_TTS'),
                              bw_e(ansage_kennung_text($g !== '' ? $g : 'M_R_BLOCK', bw_ansage_k())))
                    : '';
            },
            'wandeln' => function ($w) { $g = ''; return ansage_regeln_wert($w, $g); }),
    );
    /* Jeder einfache Wert in die Art seiner Vorgabe, nach bestandener Pruefung (wie bis 0.9.56): sonst stuende nach
     * dem Zurueckspielen eine Zeichenkette da, wo das Formular eine Zahl schreibt. */
    foreach ($vorgaben as $k => $soll) {
        if (is_array($soll) || isset($schluessel[$k])) { continue; }
        $schluessel[$k] = array('wandeln' => function ($w) use ($soll) {
            if (is_int($soll)) { return (int) $w; }
            if (is_float($soll)) { return (float) $w; }
            return (string) $w;
        });
    }
    foreach (bw_sicherung_spaet_schluessel() as $s) {
        if (!isset($schluessel[$s])) { $schluessel[$s] = array(); }
        $schluessel[$s]['fehlt'] = 'behalten';
    }
    return array(
        'kennzeichen' => 'LoxBerry-Plugin-Bewaesserung',
        'uebersetzer' => 'bw_sicherung_alt_erkennen',
        'huelle' => 'config',
        'neben_huelle' => array('zonen', 'quellen'),
        /* _fassung aus bw_plugin_fassung() (Plugin-Datenbank, sonst plugin.cfg) - EINE Quelle; das Modul faellt
         * ohne Antwort auf dieselben beiden zurueck. */
        'fassung' => 'bw_plugin_fassung',
        'home' => (string) $p['home'], 'ordner' => (string) $p['plugin'],
        'plugin_cfg' => dirname(dirname(__DIR__)) . '/plugin.cfg',
        'vorgaben' => $vorgaben,
        'schluessel' => $schluessel,
        /* Das Ventil-Token fuer GARDENA geht nie in eine Sicherung (wie ein Kennwort, seit Gardena-1); der Vermerk
         * ansage_token_herkunft ebenso. Beide behalten beim Zurueckspielen ihren geltenden Wert. */
        'nie_aus_datei' => array('gardena_token', 'ansage_token_herkunft'),
        'teile' => array('zonen' => 'bw_sicherung_zonen', 'quellen' => 'bw_sicherung_quellen'),
        'pruefen' => function ($k, $w) {
            /* 0.9.63: kein Praefix auf einem gemeinsamen Bereich unter haus/ (Regeln/07) - wie im Formular. */
            if ($k === 'mqtt_topic' && is_string($w) && hb_bereich($w) !== '') {
                return sprintf(bw_t('EINST.SICH_WERT'), bw_e($k)) . ' ' . bw_e(sprintf(bw_t('HAUSBEREICH.SICH_W'), hb_bereich($w)));
            }
            return (bw_wert_taugt($w) && bw_wert_pruefen($k, $w)) ? '' : sprintf(bw_t('EINST.SICH_WERT'), bw_e($k));
        },
        'quer' => 'bw_sicherung_quer',
        'vorbereiten' => 'bw_sicherung_vorbereiten',
        'jetzt' => 'bw_config',
        't' => 'bw_t',
    );
}

/** Die Teile der Sicherung neben den Einstellungen, wie sie gespeichert sind. */
function bw_sicherung_teile()
{
    return array('zonen' => bw_zonen(), 'quellen' => bw_quellen());
}

/** Teil "zonen" (Rueckruf des Moduls): geprueft wie bis 0.9.56. Rueckgabe array(Liste|null, Beanstandungen). */
function bw_sicherung_zonen($w)
{
    $n = array();
    list($z, $m) = bw_zonen_pruefen($w, $n);
    return $m ? array(null, $m) : array($z, array());
}

/** Teil "quellen" (Rueckruf des Moduls): geprueft wie bis 0.9.56. Rueckgabe array(Zuordnung|null, Beanstandungen). */
function bw_sicherung_quellen($w)
{
    $n = array();
    list($q, $m) = bw_quellen_pruefen($w, $n);
    return $m ? array(null, $m) : array($q, array());
}

/** Rueckruf 'quer': eine Sicherung dieses Plugins traegt nie ein Ventil-Token fuer GARDENA (Gardena-1). Traegt die
 *  Datei eines, stammt sie nicht aus "Einstellungen sichern" und wird abgewiesen (Name, nie der Wert); das
 *  gespeicherte bleibt. Ein leeres Feld ist keines. $daten: die Datei vor Regel 2 und 3. */
function bw_sicherung_quer($neu, $r, $daten)
{
    if (is_array($daten) && array_key_exists('gardena_token', $daten)
        && !(is_string($daten['gardena_token']) && $daten['gardena_token'] === '')) {
        return array(array('gardena_token', bw_t('EINST.SICH_GARDENA_TOKEN')));
    }
    return array();
}

/** Rueckruf 'vorbereiten' (vor dem Speichern): der Block tts wird vervollstaendigt wie bis 0.9.56, und die geltenden
 *  Sprechtoken bleiben (die Sicherung traegt keine). Kam er nicht aus der Datei, steht dort schon der geltende. */
function bw_sicherung_vorbereiten($neu, $jetzt, $r)
{
    if (!in_array('tts', $r['fehlt_behalten'], true) && isset($neu['tts']) && is_array($neu['tts'])) {
        $jt = (is_array($jetzt) && isset($jetzt['tts']) && is_array($jetzt['tts'])) ? $jetzt['tts'] : array();
        list($tv) = ansage_vervollstaendigen($neu['tts'], 'aus');
        $neu['tts'] = ansage_sicherung_tokens_behalten($tv, $jt);
    }
    return $neu;
}

/** Die Sicherung als Feld (Knopf "Einstellungen sichern"): Kopf und Einstellungen baut das Modul, dazu die Teile.
 *  Wuerde das eigene Zurueckspielen sie abweisen, traegt sie _warnung mit den Namen (Modul, wie bis 0.9.56 X-3). */
function bw_sicherung_bauen()
{
    return sicherung_bauen(bw_sicherung_beschreibung(), bw_config(), bw_sicherung_teile());
}

/**
 * X-3 (Verbesserungsbau 30.09.2026): wuerde die eigene Sicherung beim
 * Zurueckspielen abgewiesen? Seit 0.9.57 ueber das Modul: die Datei, die
 * "Einstellungen sichern" liefert, gegen dieselbe Pruefung wie das
 * Zurueckspielen (sicherung_selbstpruefung()). Rueckgabe: die Namen der
 * beanstandeten Werte (nie die Werte), leer = besteht.
 */
function bw_rueckspiel_altwerte()
{
    $b = bw_sicherung_beschreibung();
    $cfg = bw_config();
    return sicherung_selbstpruefung($b, sicherung_bauen($b, $cfg, bw_sicherung_teile()), $cfg);
}

/* ==================================================================
 * WACHPOSTEN GEGEN FREMDE FORMULARE
 * ==================================================================
 *
 * htmlauth/ schuetzt gegen den UNANGEMELDETEN Aufruf. Es schuetzt nicht
 * dagegen, dass der Browser eines angemeldeten Bedieners ein Formular
 * abschickt, das auf einer fremden Seite steht - die Anmeldung schickt er
 * automatisch mit.
 *
 * Gemessen an Schwesterlinien (Skoda Connect 0.9.12, Midea 4.2.12, beide
 * am 27.08.2026): ein einziger fremder POST genuegte, um das Aktionstoken
 * neu zu wuerfeln. Danach beantwortet der Endpunkt jeden Virtuellen Eingang
 * mit 403 - und ein Virtueller Eingang wertet die Antwort NICHT aus. Der
 * Ausfall bleibt still.
 *
 * Der leere Fall wird eigens abgefangen: hash_equals('', '') ist in PHP
 * TRUE. Wer das Feld nicht vor dem Vergleich auf leer prueft, hat einen
 * Posten gebaut, den jeder passiert, der das Feld leer laesst.
 *
 * Das Merkmal wird aus $_POST und $_GET gelesen, nie aus $_REQUEST:
 * $_REQUEST enthaelt je nach variables_order auch Cookies.
 * ================================================================== */

function bw_merkwort()
{
    static $wort = null;
    if ($wort !== null) {
        return $wort;
    }
    $pfade = bw_paths();
    $verz  = isset($pfade['datadir']) ? $pfade['datadir'] : '';
    if ($verz === '') {
        return '';
    }
    $datei = $verz . '/formmerkwort';
    if (is_readable($datei)) {
        $roh = trim((string) @file_get_contents($datei));
        if (preg_match('/^[0-9a-f]{32,64}$/', $roh)) {
            $wort = $roh;
            return $wort;
        }
    }
    if (function_exists('random_bytes')) {
        $neu = bin2hex(random_bytes(24));
    } else {
        $neu = substr(hash('sha256', uniqid((string) mt_rand(), true) . microtime(true)), 0, 48);
    }
    if (!is_dir($verz)) {
        @mkdir($verz, 0775, true);
    }
    /* Die Rechte werden gesetzt, BEVOR die Datei ihren endgueltigen
     * Namen bekommt: unter diesem Namen gibt es sie nie mit offenen
     * Rechten. (Bis 0.9.18 behauptete der Kommentar hier 'Rechte VOR dem
     * Inhalt' - das tat der Code nie.)
     *
     * Der Name der Nebendatei traegt Prozessnummer und Zufall, wie in
     * bw_json_schreiben: zwei offene Reiter schrieben sonst in dieselbe
     * Datei, und einer der beiden Umbenennungen traefe eine, die der
     * andere gerade fuellt. */
    $tmp = $datei . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));
    $steht = false;
    @file_put_contents($tmp, '');     // 0.9.49: erst die Rechte, dann der Inhalt
    @chmod($tmp, 0600);
    if (@file_put_contents($tmp, $neu) !== false) {
        @chmod($tmp, 0600);
        if (@rename($tmp, $datei)) { $steht = true; }
        else { @unlink($tmp); }
    }
    if (!$steht) {
        /* Kein Merkwort auf der Platte heisst: jeder Aufruf bekaeme ein
         * anderes, und der Wachposten wiese JEDES Speichern ab - ohne
         * dass irgendwo stuende, warum. Lieber leer zurueckgeben; der
         * Wachposten faellt dann geschlossen aus und nennt denselben
         * Grund. */
        bw_log('Das Formularmerkwort liess sich nicht schreiben ('
             . $datei . ') - das Speichern wird abgewiesen.');
        $wort = '';
        return $wort;
    }
    $wort = $neu;
    return $wort;
}

function bw_formtoken()
{
    $grund = bw_merkwort();
    return $grund === '' ? '' : hash_hmac('sha256', 'formular-v1', $grund);
}

/* Das versteckte Feld. Bewusst OHNE den Escape-Helfer des Plugins: der
 * steht bei einigen Linien in index.php und waere von hier aus nicht da.
 * Der Wert ist hexadezimal. */
function bw_fmt()
{
    return '<input data-role="none" type="hidden" name="fmt" value="'
         . htmlspecialchars(bw_formtoken(), ENT_QUOTES, 'UTF-8') . '">';
}

/** Rueckgabe: '' wenn die Anfrage durchgelassen wird, sonst der Grund. */
function bw_wachposten()
{
    if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
        return '';
    }
    $soll = bw_formtoken();
    $ist = isset($_POST['fmt']) ? $_POST['fmt']
         : (isset($_GET['fmt']) ? $_GET['fmt'] : null);
    if (!is_string($ist) || $ist === '' || $soll === '') {
        return bw_t('WACHE.FEHLT');
    }
    if (!hash_equals($soll, $ist)) {
        return bw_t('WACHE.FALSCH');
    }
    return '';
}

/* ==================================================================
 * Gruppe 2 / MQTT (0.9.44; Musterprojekt/entwurf_gruppe2_bw.txt, ENTSCHEIDUNGEN_GRUPPE2_MQTT.md)
 *
 * Werte gehen ueber das MQTT-Gateway in einfache Virtuelle Eingaenge (Name = Name, den das Gateway vergibt), nicht
 * mehr in eine Importvorlage (Nachtrag 2 Gruppe 1, Regeln/07 R2_078); die Rueckmeldung aus Loxone kommt ueber die
 * gemeinsame Befehlsbruecke (bin/befehlsbruecke.php, Tabelle bin/befehle_zuordnung.php). Der HTTP-Weg und der alte
 * Rueckmeldeweg (giess_thema) bleiben fuer bestehende Anlagen.
 * ================================================================== */

/** Das Themenpraefix - dieselbe Rechnung wie der Dienst (str(cfg['mqtt_topic'] or 'bewaesserung'), Rand-"/" weg). */
function bw_mqtt_praefix($cfg = null)
{
    if (!is_array($cfg)) { $cfg = bw_config(false); }
    $t = (isset($cfg['mqtt_topic']) && is_scalar($cfg['mqtt_topic'])) ? trim((string) $cfg['mqtt_topic'], '/') : '';
    return $t !== '' ? $t : 'bewaesserung';
}

/** Ein Themenbestandteil wie _mqtt_thema() im Dienst: Leerzeichen, "+" und "#" werden "_". */
function bw_mqtt_teil($s)
{
    $s = trim((string) preg_replace('/[\x00-\x1F\x7F]/', '', (string) $s));
    $s = str_replace(array(' ', '+', '#'), '_', $s);
    return $s !== '' ? $s : 'unbenannt';
}

/** Das volle Thema <praefix>/<thema>, gebaut wie mqtt_senden() im Dienst. */
function bw_mqtt_thema($thema, $cfg = null)
{
    return bw_mqtt_teil(bw_mqtt_praefix($cfg)) . '/' . bw_mqtt_teil($thema);
}

/**
 * Der Name, den das MQTT-Gateway (V1 und V2) dem Thema gibt: "/", Leerzeichen und "%" werden "_" (Regeln/07,
 * mqtt_gateway.py build_vi_name; Gedaechtnis mqtt-gateway-v2-verhalten). EINE Funktion fuer Namenstabelle,
 * Hakenliste, Baustein-Liste und Selbstpruefung (Regeln/07 "Themennamen aus EINER Funktion").
 */
function bw_mqtt_gateway_name($thema, $cfg = null)
{
    return str_replace(array('/', ' ', '%'), '_', bw_mqtt_thema($thema, $cfg));
}

/** Der Teil eines Zonenschluessels in einem Befehlsthema: "-" wird "_" (die Bruecke erlaubt je Ebene nur a-z, 0-9,
 *  _; Entwurf bw E10). */
function bw_zone_befehlsteil($schluessel)
{
    return str_replace('-', '_', strtolower((string) $schluessel));
}

/** 0.9.52: ein Befehlsthema <praefix>/befehl/<name> (pause, rechnen, ventil/<zone>). */
function bw_befehl_thema($name, $cfg = null)
{
    return bw_mqtt_teil(bw_mqtt_praefix($cfg)) . '/befehl/' . (string) $name;
}

/** Das Befehlsthema der Rueckmeldung einer Zone (fuer Reiter Zonen, Einbindung und die Vorlage). */
function bw_rueckmeldung_thema($schluessel, $cfg = null)
{
    return bw_mqtt_teil(bw_mqtt_praefix($cfg)) . '/befehl/rueckmeldung/' . bw_zone_befehlsteil($schluessel);
}

/**
 * Die Namen, die das Gateway aus den Themen des Dienstes macht (Entwurf bw 2.4) - EINE Liste fuer die Namenstabelle
 * (Reiter Einbindung, Schritt 3), die Hakenliste fuer Gateway V2, die Themenliste und die Selbstpruefung.
 * Je Eintrag array('thema' (ohne Praefix), 'name' (Gateway), 'bedeutung' (Sprachschluessel, bei Zonen mit %s),
 * 'bereich', 'art' zahl|text, 'gruppe' global|zone|bestand, 'zone' (Name oder ''), 'haken' (V2-Hakenliste),
 * 'quelle' dienst|bruecke, 'muster' (steht auf einer Musterprojekt-Seite), 'noncached' (seit 0.9.45, Nachtwelle N9:
 * aus bw_mqtt_noncached(), nur bei Haken)).
 * Zahl global 12 (status/befehle sendet die Bruecke), Text 1 (sperrgrund), je Zone 8 -> 13 + 8 x Zonen Haken.
 * "Weitere Themen fuer bestehende Anlagen" (gruppe bestand) stehen nicht in der Hakenliste.
 * $zonen: Liste wie bw_zonen() (ohne Angabe die eingerichteten).
 */
function bw_mqtt_namen($cfg = null, $zonen = null)
{
    if (!is_array($cfg)) { $cfg = bw_config(false); }
    if (!is_array($zonen)) { $zonen = bw_zonen(); }
    $muster = array();
    foreach (array(1, 2) as $bw_s) {
        foreach (bw_baustein_liste($cfg, '', $bw_s) as $bw_z) { $muster[(string) $bw_z[2]] = true; }
    }
    $aus = array();
    $neu = function ($thema, $bed, $bereich, $art, $gruppe, $zone, $quelle) use (&$aus, $cfg, $muster) {
        $n = bw_mqtt_gateway_name($thema, $cfg);
        $aus[] = array('thema' => $thema, 'name' => $n, 'bedeutung' => $bed, 'bereich' => $bereich,
                       'art' => $art, 'gruppe' => $gruppe, 'zone' => $zone,
                       'haken' => $gruppe !== 'bestand', 'quelle' => $quelle, 'muster' => isset($muster[$n]),
                       'noncached' => $gruppe !== 'bestand' && in_array($thema, bw_mqtt_noncached(), true));
    };
    $neu('status/ok', 'MQTT.B_STATUS_OK', '0/1', 'zahl', 'global', '', 'dienst');
    $neu('status/zaehler', 'MQTT.B_STATUS_ZAEHLER', '0 … 999', 'zahl', 'global', '', 'dienst');
    $neu('status/befehle', 'MQTT.B_STATUS_BEFEHLE', '1 / 0 / -1', 'zahl', 'global', '', 'bruecke');
    $neu('et0', 'MQTT.B_ET0', '-1 … 50 mm', 'zahl', 'global', '', 'dienst');
    $neu('giessen', 'MQTT.B_GIESSEN', '0/1', 'zahl', 'global', '', 'dienst');
    $neu('durchlaeufe', 'MQTT.B_DURCHLAEUFE', '0 … 24', 'zahl', 'global', '', 'dienst');
    $neu('noetige_durchlaeufe', 'MQTT.B_NOETIG', '0 … 2147483647', 'zahl', 'global', '', 'dienst');
    $neu('reicht', 'MQTT.B_REICHT', '0/1', 'zahl', 'global', '', 'dienst');
    $neu('gesperrt', 'MQTT.B_GESPERRT', '0/1', 'zahl', 'global', '', 'dienst');
    $neu('deckt', 'MQTT.B_DECKT', '0/1', 'zahl', 'global', '', 'dienst');
    $neu('plan_fest', 'MQTT.B_PLANFEST', '0/1', 'zahl', 'global', '', 'dienst');
    $neu('gekuerzt_min', 'MQTT.B_GEKUERZT', '0 … 1440 min', 'zahl', 'global', '', 'dienst');
    $neu('sperrgrund', 'MQTT.B_SPERRGRUND', 'sperre_frost / sperre_wind / sperre_regen / pause / -', 'text', 'global', '', 'dienst');
    /* 0.9.52: Pause (pause_bis zurueckbehalten, Datum, ohne Pause "-") und Rangfolge des Wasservorrats. */
    $neu('pausiert', 'MQTT.B_PAUSIERT', '0/1', 'zahl', 'global', '', 'dienst');
    $neu('ausgelassen', 'MQTT.B_AUSGELASSEN', '0 … 50', 'zahl', 'global', '', 'dienst');
    $neu('pause_bis', 'MQTT.B_PAUSE_BIS', 'JJJJ-MM-TT / -', 'text', 'global', '', 'dienst');
    foreach ($zonen as $z) {
        if (!is_array($z) || !isset($z['schluessel']) || (string) $z['schluessel'] === '') { continue; }
        $s = (string) $z['schluessel'];
        $name = (isset($z['name']) && trim((string) $z['name']) !== '') ? trim((string) $z['name']) : $s;
        foreach (array('fuellstand' => array('MQTT.B_ZONE_FUELLSTAND', '0 … 100 %'),
                       'dr_mm' => array('MQTT.B_ZONE_DR', '0 … 1000 mm'),
                       'liter' => array('MQTT.B_ZONE_LITER', '0 … 1000000 l'),
                       'minuten' => array('MQTT.B_ZONE_MINUTEN', '0 … 1440 min'),
                       'gemessen' => array('MQTT.B_ZONE_GEMESSEN', '0/1'),
                       'durchlaeufe' => array('MQTT.B_ZONE_DURCHLAEUFE', '0 … 24'),
                       'sekunden' => array('MQTT.B_ZONE_SEKUNDEN', '0 … 86400 s'),
                       'gegossen_mm' => array('MQTT.B_ZONE_GEGOSSEN', '0 … 1000 mm')) as $f => $b) {
            $neu($s . '/' . $f, $b[0], $b[1], 'zahl', 'zone', $name, 'dienst');
        }
    }
    foreach (array('ok' => array('MQTT.B_OK', '0/1'), 'alter' => array('MQTT.B_ALTER', '0 … 2147483647 s'),
                   'ts' => array('MQTT.B_TS', 's'), 'zaehler' => array('MQTT.B_ZAEHLER', '0 … 999'),
                   'status/ts' => array('MQTT.B_STATUS_TS', 's')) as $t => $b) {
        $neu($t, $b[0], $b[1], 'zahl', 'bestand', '', 'dienst');
    }
    foreach ($zonen as $z) {
        if (!is_array($z) || !isset($z['schluessel']) || (string) $z['schluessel'] === '') { continue; }
        $s = (string) $z['schluessel'];
        $name = (isset($z['name']) && trim((string) $z['name']) !== '') ? trim((string) $z['name']) : $s;
        foreach (array('ok' => array('MQTT.B_ZONE_OK', '0/1'), 'defizit_mm' => array('MQTT.B_ZONE_DEFIZIT', 'mm'),
                       'bedarf_mm' => array('MQTT.B_ZONE_BEDARF', 'mm')) as $f => $b) {
            $neu($s . '/' . $f, $b[0], $b[1], 'zahl', 'bestand', $name, 'dienst');
        }
    }
    return $aus;
}

/**
 * Nachtwelle N9 (0.9.45): die Themen, die unter MQTT-Gateway V2 "Noncached" brauchen - EINE Quelle fuer die
 * Namenstabelle (bw_mqtt_namen(), Feld 'noncached'), die Spalte Noncached der Hakenliste und den Selbsttest gegen
 * subscriptions.json. status/ok kommt mit jedem Takt meist mit gleichem Wert, status/befehle schickt der Waechter
 * der Befehlsbruecke jede Minute mit gleichem Wert; Gateway V2 unterdrueckt einen gleichen Wert (Dedup) - ohne
 * "Noncached" fehlten beide nach einem Neustart des Miniservers (Vorschrift Nachtwelle, Nachtrag 29.10.).
 */
function bw_mqtt_noncached()
{
    return array('status/ok', 'status/befehle');
}

/** Die Bedeutung eines Eintrags aus bw_mqtt_namen() als Klartext (Zonen mit Zonennamen). */
function bw_mqtt_bedeutung($e)
{
    $t = bw_t($e['bedeutung']);
    return $e['zone'] !== '' ? sprintf($t, $e['zone']) : $t;
}

/**
 * Selbstpruefung "Namenstabelle": jeder Name der Tabelle gehoert zu einem Thema, das der Dienst (MQTT_GLOBAL,
 * MQTT_ZONE in bin/bewaesserung_dienst.py) bzw. die Befehlsbruecke (status/befehle) sendet. Zwei unabhaengige
 * Stellen: die Tabelle hier gegen die Listen im Python-Quelltext. Rueckgabe array(geprueft, fehlend[]) oder null,
 * wenn die Listen nicht lesbar sind.
 */
function bw_mqtt_namen_pruefen($namen = null)
{
    $f = bw_paths()['bindir'] . '/bewaesserung_dienst.py';
    $t = is_file($f) ? (string) @file_get_contents($f) : '';
    $lese = function ($name) use ($t) {
        if (!preg_match('/^' . $name . ' = \((.*?)\)/ms', $t, $m)) { return null; }
        preg_match_all('/"([a-z0-9_\/]+)"/', $m[1], $mm);
        return $mm[1] ? $mm[1] : null;
    };
    $g = $lese('MQTT_GLOBAL');
    $zo = $lese('MQTT_ZONE');
    if ($g === null || $zo === null) { return null; }
    if (!is_array($namen)) { $namen = bw_mqtt_namen(); }
    $fehlt = array();
    foreach ($namen as $e) {
        if ($e['quelle'] === 'bruecke') {
            if ($e['thema'] !== 'status/befehle') { $fehlt[] = $e['name']; }
            continue;
        }
        if ($e['zone'] === '') {
            if (!in_array($e['thema'], $g, true)) { $fehlt[] = $e['name']; }
        } else {
            $teil = substr($e['thema'], strrpos($e['thema'], '/') + 1);
            if (!in_array($teil, $zo, true)) { $fehlt[] = $e['name']; }
        }
    }
    return array(count($namen), $fehlt);
}

/* ---------------- Gateway V2: Selbsttest der Haken (Nachtwelle N9, 0.9.45) ---------------- */

/**
 * Die Abos des MQTT-Gateways V2 aus config/system/subscriptions.json (Subscriptions[].Id je Thema, Noncached):
 * array(Thema => Noncached ja/nein), null = nicht lesbar. Form wie MGiSmart 1.1.28 mg_v2_abos(), Govee 0.9.30
 * gv_mqtt_v2_haken_lage() und ACTiKamera 1.9.34 (Nachtwelle N4); die Datei liest bw_v2_haken_lage(). Rein.
 */
function bw_v2_abos($daten)
{
    if (!is_array($daten)) {
        return null;
    }
    $liste = array();
    foreach (array('Subscriptions', 'subscriptions') as $s) {
        if (isset($daten[$s]) && is_array($daten[$s])) {
            $liste = $daten[$s];
            break;
        }
    }
    $abo = array();
    foreach ($liste as $e) {
        if (!is_array($e)) {
            continue;
        }
        $id = '';
        foreach (array('Id', 'id', 'Topic', 'topic') as $k) {
            if (isset($e[$k]) && is_string($e[$k])) {
                $id = trim($e[$k]);
                break;
            }
        }
        if ($id === '') {
            continue;
        }
        $nc = false;
        foreach (array('Noncached', 'noncached') as $k) {
            if (isset($e[$k]) && is_scalar($e[$k])) {
                $nc = ($e[$k] === true || in_array(strtolower(trim((string) $e[$k])), array('1', 'true', 'yes', 'on'), true));
                break;
            }
        }
        $abo[$id] = !empty($abo[$id]) || $nc;
    }
    return $abo;
}

/**
 * Soll gegen Ist, rein (liest nichts): array(1|0, fehlt[], noncached_fehlt[], noncached_zu_viel[], angehakt, soll).
 * Soll je Zeile array('thema' => volles Thema, 'name' => Gateway-Name, 'noncached' => bool). Noncached wird in
 * beide Richtungen verglichen: fehlt es, reicht das Gateway einen gleichen Wert nach einem Neustart des Miniservers
 * nicht weiter; steht es zu viel, geht jeder Wert erneut an den Miniserver.
 */
function bw_v2_haken_abgleich(array $soll, array $abo)
{
    $fehlt = array();
    $nc_fehlt = array();
    $nc_zuviel = array();
    $da = 0;
    foreach ($soll as $e) {
        if (!array_key_exists($e['thema'], $abo)) {
            $fehlt[] = $e['name'];
            continue;
        }
        $da++;
        if ($e['noncached'] && !$abo[$e['thema']]) {
            $nc_fehlt[] = $e['name'];
        } elseif (!$e['noncached'] && $abo[$e['thema']]) {
            $nc_zuviel[] = $e['name'];
        }
    }
    return array(($fehlt || $nc_fehlt || $nc_zuviel) ? 0 : 1, $fehlt, $nc_fehlt, $nc_zuviel, $da, count($soll));
}

/**
 * Das Soll fuer den Selbsttest: die Eintraege der Namenstabelle mit Haken (bw_mqtt_namen() - DIESELBE Liste wie die
 * Hakenliste im Reiter Einbindung in Loxone, Schritt 2, Regeln/07; 13 + 8 je Zone, mit dem Textthema sperrgrund, fuer
 * das die Einbindung einen Virtuellen Texteingang vorsieht). Thema voll wie beim Senden (bw_mqtt_thema()). Noncached
 * aus bw_mqtt_noncached(): status/ok und status/befehle.
 */
function bw_v2_haken_soll($cfg)
{
    $aus = array();
    foreach (bw_mqtt_namen($cfg) as $z) {
        if (empty($z['haken'])) {
            continue;
        }
        $aus[] = array('thema' => bw_mqtt_thema($z['thema'], $cfg), 'name' => $z['name'],
                       'noncached' => !empty($z['noncached']));
    }
    return $aus;
}

/**
 * Selbsttestzeile "Gateway V2: sind alle Datenpunkte der Hakenliste angehakt?" (Nachtwelle N9, Vorschrift Punkt 4):
 * array(1|0|2, Text ohne Markup). 1 alle Haken da und Noncached wie in der Hakenliste; 0 es fehlt ein Haken oder
 * Noncached stimmt nicht (mit Namen); 2 trifft nicht zu (MQTT dieses Plugins aus, Gateway V1) oder nicht
 * feststellbar (Fassung 0, keine Wurzel, subscriptions.json nicht lesbar). Liest nur.
 */
function bw_v2_haken_lage($cfg = null)
{
    if (!is_array($cfg)) {
        $cfg = bw_config(false);
    }
    if (empty($cfg['mqtt_ein'])) {
        return array(2, bw_t('TEST.V2_AUS'));
    }
    $m = bw_mqtt_zustand();
    $fassung = (int) $m['fassung'];
    $home = (string) bw_paths()['home'];
    if ($fassung === 0 || $home === '') {
        return array(2, bw_t('TEST.V2_UNKLAR'));
    }
    if ($fassung < 2) {
        return array(2, bw_t('TEST.V2_V1'));
    }
    $abo = bw_v2_abos(@json_decode((string) @file_get_contents($home . '/config/system/subscriptions.json'), true));
    if ($abo === null) {
        return array(2, bw_t('TEST.V2_UNKLAR'));
    }
    $liste = bw_v2_haken_soll($cfg);
    if (!$liste) {
        return array(2, bw_t('TEST.V2_LEER'));   // leere Hakenliste: kein Urteil (Hausform wie N7)
    }
    list($ok, $fehlt, $nc_fehlt, $nc_zuviel, $da, $soll) = bw_v2_haken_abgleich($liste, $abo);
    $txt = sprintf(bw_t('TEST.V2_ZAHL'), $da, $soll);
    if ($fehlt) {
        $txt .= ' ' . sprintf(bw_t('TEST.V2_FEHLT'), implode(', ', array_slice($fehlt, 0, 12))
            . (count($fehlt) > 12 ? ' …' : ''));
    }
    if ($nc_fehlt) {
        $txt .= ' ' . sprintf(bw_t('TEST.V2_NC_FEHLT'), implode(', ', $nc_fehlt));
    }
    if ($nc_zuviel) {
        $txt .= ' ' . sprintf(bw_t('TEST.V2_NC_ZUVIEL'), implode(', ', $nc_zuviel));
    }
    return array($ok, $txt);
}

/**
 * Die Rueckmeldung einer Zone annehmen - Uebergabe der Befehlsbruecke (bin/befehle_zuordnung.php, Befehl
 * rueckmeldung/{zone}). Keine zweite Logik (Entwurf bw 3.2): geprueft werden nur Zone, Wert und Becherprobe, und
 * geschrieben wird nur data/plugins/<ordner>/rueckmeldung.json ({schluessel: {wert, ts}}, 0600); verbucht wird wie
 * bisher im Dienst (giesswerte_einsammeln(): Hoechstalter, gemessene Rate, "Rueckmeldung als", Tageshoechstwert).
 * $teil: Zonenschluessel mit "_" statt "-" (bw_zone_befehlsteil()); zwei Zonen auf denselben Teil -> ZONE_MEHRDEUTIG.
 * Ohne gemessene Rate und Lesart nicht "mm" -> BECHERPROBE_FEHLT (dieselbe Bedingung wie im Dienst, dort bisher
 * still verworfen; E11). Rueckgabe array(bool ok, string grund) - die Form der Bruecke.
 */
function bw_rueckmeldung_annehmen($teil, $wert, $quelle = 'mqtt')
{
    $teil = (string) $teil;
    $treffer = array();
    foreach (bw_zonen() as $z) {
        if (!is_array($z) || !isset($z['schluessel']) || (string) $z['schluessel'] === '') { continue; }
        if (bw_zone_befehlsteil($z['schluessel']) === $teil) { $treffer[] = $z; }
    }
    if (!$treffer) { return array(false, 'ZONE_UNBEKANNT'); }
    if (count($treffer) > 1) { return array(false, 'ZONE_MEHRDEUTIG'); }
    $z = $treffer[0];
    if (is_bool($wert) || !is_numeric($wert) || (float) $wert < 0 || (float) $wert > 1440) {
        return array(false, 'WERT_UNGUELTIG');
    }
    $art = (isset($z['giess_art']) && is_string($z['giess_art']) && $z['giess_art'] !== '') ? $z['giess_art'] : 'minuten';
    $rate = isset($z['rate_mmh']) && is_numeric($z['rate_mmh']) ? (float) $z['rate_mmh'] : 0.0;
    if ($art !== 'mm' && ($rate <= 0 || empty($z['rate_gemessen']))) {
        return array(false, 'BECHERPROBE_FEHLT');
    }
    $p = bw_paths();
    $s = (string) $z['schluessel'];
    if (!is_dir($p['datadir']) && !@mkdir($p['datadir'], 0775, true) && !is_dir($p['datadir'])) {
        return array(false, 'NICHT_GESPEICHERT');
    }
    $fp = @fopen($p['datadir'] . '/rueckmeldung.lock', 'c');
    if ($fp !== false) { @flock($fp, LOCK_EX); }
    $d = bw_json_lesen($p['datadir'] . '/rueckmeldung.json');
    $d[$s] = array('wert' => round((float) $wert, 3), 'ts' => time());
    $ok = bw_json_schreiben($p['datadir'] . '/rueckmeldung.json', $d, 0600);
    if ($fp !== false) { @flock($fp, LOCK_UN); fclose($fp); }
    if (!$ok) { return array(false, 'NICHT_GESPEICHERT'); }
    bw_log(sprintf('Rueckmeldung %s: Zone %s, %s (%s) - wird beim naechsten Rechengang verbucht.',
        $quelle === 'mqtt' ? 'ueber MQTT (Befehlsbruecke)' : (string) $quelle, $s, rtrim(rtrim(sprintf('%.3F', (float) $wert), '0'), '.'), $art));
    return array(true, '');
}

/* ------------------------------------------------------------------
 * 0.9.52: Befehle Pause, sofort rechnen, Ventil oeffnen - EINE Funktion je
 * Befehl fuer die Befehlsbruecke (bin/befehle_zuordnung.php) und die
 * Oberflaeche. Rueckgabe wie bw_rueckmeldung_annehmen(): array(bool, GRUND).
 * Der Dienst liest die Dateien (bin/bewaesserung_dienst.py: DATEI_PAUSE,
 * DATEI_RECHNEN_JETZT, ORDNER_HAND).
 * ------------------------------------------------------------------ */

/** "HH:MM" -> Minuten seit Mitternacht oder null. */
function bw_hhmm($s)
{
    if (!is_string($s) || !preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9])$/', $s, $m)) { return null; }
    return (int) $m[1] * 60 + (int) $m[2];
}

/**
 * Wann endet eine Pause von N Tagen? N Tage sind N Naechte, beginnend mit der laufenden Nacht (wenn das
 * Giessfenster gerade offen ist) oder der naechsten. Die Pause endet mit dem Ende des Giessfensters der
 * N-ten Nacht. Ohne brauchbares Fenster: Tag + N um 12:00. mktime() rechnet die Zeitumstellung mit.
 */
function bw_pause_ende($tage, $jetzt = null, $cfg = null)
{
    if (!is_array($cfg)) { $cfg = bw_config(false); }
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    $tage = max(1, (int) $tage);
    $j = (int) date('Y', $jetzt); $mo = (int) date('n', $jetzt); $d = (int) date('j', $jetzt);
    $vm = bw_hhmm(isset($cfg['fenster_von']) ? $cfg['fenster_von'] : '');
    $bm = bw_hhmm(isset($cfg['fenster_bis']) ? $cfg['fenster_bis'] : '');
    if ($vm === null || $bm === null || $vm === $bm) {
        return mktime(12, 0, 0, $mo, $d + $tage, $j);
    }
    $ueber = $bm > $vm ? 0 : 1;      // Fenster ueber Mitternacht
    $start = null;
    foreach (array(-1, 0) as $k) {
        $b = mktime(intdiv($vm, 60), $vm % 60, 0, $mo, $d + $k, $j);
        $e = mktime(intdiv($bm, 60), $bm % 60, 0, $mo, $d + $k + $ueber, $j);
        if ($b <= $jetzt && $jetzt < $e) { $start = $d + $k; }
    }
    if ($start === null) {
        $start = ($jetzt < mktime(intdiv($vm, 60), $vm % 60, 0, $mo, $d, $j)) ? $d : $d + 1;
    }
    return mktime(intdiv($bm, 60), $bm % 60, 0, $mo, $start + $tage - 1 + $ueber, $j);
}

/** Die Pause: array('aktiv' => bool, 'bis_ts' => int, 'bis' => 'JJJJ-MM-TT', 'tage' => int, 'quelle' => ''). */
function bw_pause_lesen($jetzt = null)
{
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    $d = bw_json_lesen(bw_paths()['datadir'] . '/pause.json');
    $bis = (is_array($d) && isset($d['bis_ts']) && is_numeric($d['bis_ts'])) ? (int) $d['bis_ts'] : 0;
    return array('aktiv' => $bis > $jetzt, 'bis_ts' => $bis,
                 'bis' => $bis > 0 ? date('Y-m-d', $bis) : '',
                 'tage' => (is_array($d) && isset($d['tage'])) ? (int) $d['tage'] : 0,
                 'quelle' => (is_array($d) && isset($d['quelle']) && is_string($d['quelle'])) ? $d['quelle'] : '');
}

/** Pause setzen (N = 1..60 Tage) oder aufheben (N = 0). Ueberlebt den Neustart (pause.json); der Dienst
 *  rechnet sofort neu (Marke), damit Plan, Status und MQTT gleich stimmen. */
function bw_pause_setzen($tage, $quelle = 'mqtt', $jetzt = null)
{
    if (is_bool($tage) || !is_numeric($tage) || (float) $tage != (int) (float) $tage
        || (int) $tage < 0 || (int) $tage > 60) {
        return array(false, 'WERT_UNGUELTIG');
    }
    $tage = (int) $tage;
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    $q = preg_replace('/[^a-z0-9_]/', '', strtolower((string) $quelle));
    $bis = $tage > 0 ? bw_pause_ende($tage, $jetzt) : 0;
    $d = array('bis_ts' => $bis, 'bis' => $bis > 0 ? date('Y-m-d', $bis) : '', 'tage' => $tage,
               'gesetzt' => $jetzt, 'quelle' => $q);
    if (!bw_json_schreiben(bw_paths()['datadir'] . '/pause.json', $d, 0664)) {
        return array(false, 'NICHT_GESPEICHERT');
    }
    bw_log($tage > 0
        ? sprintf('Pause gesetzt (%s): %d Tag(e), bis %s - so lange wird nicht gegossen.', $q, $tage, date('d.m.Y H:i', $bis))
        : sprintf('Pause aufgehoben (%s) - es wird wieder nach Plan gegossen.', $q));
    bw_rechnen_marke($q, 'pause');
    return array(true, '');
}

/** Die Marke "sofort rechnen" legen (ohne Pruefung). */
function bw_rechnen_marke($quelle, $anlass)
{
    return bw_json_schreiben(bw_paths()['datadir'] . '/rechnen_jetzt.json',
        array('ts' => time(), 'quelle' => (string) $quelle, 'anlass' => (string) $anlass), 0664);
}

/** Befehl "jetzt rechnen": nur, wenn der Dienst laeuft - sonst rechnete niemand, und die Quittung log. */
function bw_rechnen_anstossen($quelle = 'mqtt')
{
    if (!bw_dienst_pid()) { return array(false, 'DIENST_STEHT'); }
    $q = preg_replace('/[^a-z0-9_]/', '', strtolower((string) $quelle));
    if (!bw_rechnen_marke($q, 'rechnen')) { return array(false, 'NICHT_GESPEICHERT'); }
    bw_log(sprintf('Befehl jetzt rechnen (%s) - der Dienst rechnet innerhalb einer Sekunde.', $q));
    return array(true, '');
}

/** Liter, die eine Zone in so vielen Minuten nimmt (wie giessplan.liter_je_nacht()), oder null. */
function bw_zone_liter($z, $minuten)
{
    $d = isset($z['durchfluss_lmin']) && is_numeric($z['durchfluss_lmin']) ? (float) $z['durchfluss_lmin'] : 0.0;
    if ($d > 0) { return $d * $minuten; }
    $r = isset($z['rate_mmh']) && is_numeric($z['rate_mmh']) ? (float) $z['rate_mmh'] : 0.0;
    $f = isset($z['flaeche']) && is_numeric($z['flaeche']) ? (float) $z['flaeche'] : 0.0;
    if (!empty($z['rate_gemessen']) && $r > 0 && $f > 0) { return $r * $f * $minuten / 60.0; }
    return null;
}

/**
 * Befehl "Ventil der Zone fuer X Minuten oeffnen" (0 = ein von Hand geoeffnetes Ventil schliessen).
 * Nur mit dem Haken befehl_ventil_ein, nur fuer GARDENA-Zonen (Entscheidung des Hausherrn 06.11.2026: Zonen
 * ueber Loxone oeffnet nur Loxone selbst), hoechstens befehl_ventil_max_min Minuten, nicht bei Frost- oder
 * Sturmsperre und nicht, wenn der Wasservorrat an der Reserve liegt oder nicht reicht. Geschrieben wird ein
 * Auftrag in ventil_hand/; der Dienst prueft beim Oeffnen noch einmal und protokolliert.
 */
function bw_ventil_befehl($teil, $wert, $quelle = 'mqtt')
{
    $teil = (string) $teil;
    $q = preg_replace('/[^a-z0-9_]/', '', strtolower((string) $quelle));
    $treffer = array();
    foreach (bw_zonen() as $z) {
        if (!is_array($z) || !isset($z['schluessel']) || (string) $z['schluessel'] === '') { continue; }
        if (bw_zone_befehlsteil($z['schluessel']) === $teil) { $treffer[] = $z; }
    }
    $ab = function ($g) use ($teil, $wert, $q) {
        bw_log(sprintf('Ventilbefehl (%s) Zone %s, %s min abgewiesen: %s', $q, $teil, is_scalar($wert) ? (string) $wert : '?', $g));
        return array(false, $g);
    };
    if (!$treffer) { return $ab('ZONE_UNBEKANNT'); }
    if (count($treffer) > 1) { return $ab('ZONE_MEHRDEUTIG'); }
    $z = $treffer[0];
    if (is_bool($wert) || !is_numeric($wert) || (float) $wert != (int) (float) $wert
        || (int) $wert < 0 || (int) $wert > 180) {
        return $ab('WERT_UNGUELTIG');
    }
    $min = (int) $wert;
    $cfg = bw_config(false);
    if (empty($cfg['befehl_ventil_ein'])) { return $ab('VENTILBEFEHL_AUS'); }
    if (!isset($z['ausgabe']) || $z['ausgabe'] !== 'gardena') { return $ab('ZONE_UEBER_LOXONE'); }
    if (empty($cfg['gardena_ein'])) { return $ab('GARDENA_AUS'); }
    $grenze = max(1, min(180, (int) $cfg['befehl_ventil_max_min']));
    if ($min > $grenze) { return $ab('LAENGER_ALS_' . $grenze . '_MIN'); }
    if ($min > 0) {
        $a = bw_abbild();
        $sp = isset($a['sperre']) && is_array($a['sperre']) ? $a['sperre'] : array();
        if (!empty($sp['frost'])) { return $ab('FROSTSPERRE'); }
        if (!empty($sp['wind'])) { return $ab('STURMSPERRE'); }
        $zi = isset($a['zisterne']) && is_array($a['zisterne']) ? $a['zisterne'] : array();
        if (!empty($zi['ok'])) {
            if (!empty($zi['an_reserve'])) { return $ab('WASSERVORRAT_AN_RESERVE'); }
            $l = bw_zone_liter($z, $min);
            if ($l !== null && $l > (float) $zi['verfuegbar_l']) { return $ab('WASSERVORRAT_REICHT_NICHT'); }
        }
        /* Nachtrag 06.11.2026: nie zwei Ventile zugleich (Druckabfall) - dieselbe Regel wie der Lauf im Dienst. */
        $lage = bw_ventil_lauf_lage();
        if ($lage === 'nacht') { return $ab('NACHTLAUF_LAEUFT'); }
        if ($lage === 'hand') { return $ab('ANDERES_VENTIL_OFFEN'); }
        if (!bw_dienst_pid()) { return $ab('DIENST_STEHT'); }
    }
    $s = (string) $z['schluessel'];
    $uhr = explode(' ', microtime());
    $datei = bw_paths()['datadir'] . '/ventil_hand/' . sprintf('%d_%06d_%s.json', (int) $uhr[1], min(999999, (int) ((float) $uhr[0] * 1000000)), bin2hex(random_bytes(4)));
    if (!bw_json_schreiben($datei, array('zone' => $s, 'minuten' => $min, 'ts' => time(), 'quelle' => $q), 0664)) {
        return $ab('NICHT_GESPEICHERT');
    }
    bw_log(sprintf('Ventilbefehl (%s) Zone %s: %s - an den Dienst uebergeben.', $q, $s,
        $min > 0 ? $min . ' min oeffnen' : 'schliessen'));
    return array(true, '');
}

/**
 * Nachtrag 0.9.52: was die GARDENA-Ventile gerade tun, aus ventil_lauf.json (schreibt der Dienst) - wie
 * nachtlauf_laeuft() und handlauf_aktiv() in bin/ventil.py. Rueckgabe 'nacht' (Nachtlauf laeuft), 'hand' (ein
 * Ventil ist von Hand offen oder eingeplant) oder '' (frei).
 */
function bw_ventil_lauf_lage($jetzt = null)
{
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    $d = bw_json_lesen(bw_paths()['datadir'] . '/ventil_lauf.json');
    $sch = (is_array($d) && isset($d['schritte']) && is_array($d['schritte'])) ? $d['schritte'] : array();
    $nacht = array(); $hand = false;
    foreach ($sch as $s) {
        if (!is_array($s)) { continue; }
        $stand = isset($s['stand']) ? (string) $s['stand'] : '';
        if (!empty($s['hand'])) {
            if ($stand === 'offen' || $stand === 'geplant') { $hand = true; }
            continue;
        }
        if (empty($s['alt'])) { $nacht[] = $s; }
    }
    $beginn = null; $aus = false;
    foreach ($nacht as $s) {
        $stand = isset($s['stand']) ? (string) $s['stand'] : '';
        if ($stand === 'offen') { return 'nacht'; }
        $b = isset($s['beginn']) ? (float) $s['beginn'] : 0.0;
        $beginn = $beginn === null ? $b : min($beginn, $b);
        $fe = isset($s['fenster_ende']) ? (float) $s['fenster_ende'] : (isset($s['ende']) ? (float) $s['ende'] : 0.0);
        if ($stand === 'geplant' && $jetzt < $fe) { $aus = true; }
    }
    if ($aus && $beginn !== null && $beginn <= $jetzt) { return 'nacht'; }
    return $hand ? 'hand' : '';
}

/** 0.9.52: die Wichtigkeit einer Zone (wie giessplan.wichtigkeit()): eigene 1..3, sonst aus der Bepflanzung. */
function bw_wichtigkeit_auto($bep)
{
    $t = array('gemuese_klein' => 1, 'moehren' => 1, 'kohl' => 1, 'tomate' => 1, 'erdbeere' => 1, 'topf_kuebel' => 1,
               'beerenstraucher' => 2, 'hecke_gehoelz' => 2, 'staudenbeet' => 2,
               'rasen_kuehl' => 3, 'rasen_warm' => 3, 'rasen_sparsam' => 3);
    return isset($t[(string) $bep]) ? $t[(string) $bep] : 2;
}

/** Die Rueckmeldungen ueber die Bruecke (data/plugins/<ordner>/rueckmeldung.json): {schluessel: {wert, ts}}. */
function bw_rueckmeldung_lesen()
{
    $d = bw_json_lesen(bw_paths()['datadir'] . '/rueckmeldung.json');
    return is_array($d) ? $d : array();
}

/** Wann kam ueber den ALTEN Rueckmeldeweg (giess_thema) zuletzt etwas an? Der Dienst merkt es sich je Zone
 *  (rueckmeldung_altweg.json, hoechstens einmal je Stunde geschrieben). {schluessel: ts}. */
function bw_rueckmeldung_altweg()
{
    $d = bw_json_lesen(bw_paths()['datadir'] . '/rueckmeldung_altweg.json');
    return is_array($d) ? $d : array();
}

/**
 * Die Befehlsbruecke als Bibliothek laden (BB_NUR_LADEN; Stammfassung Werkzeuge/gemeinsam/befehlsbruecke.php,
 * byte-gleich unter bin/). Installiert liegt sie unter bin/plugins/<ordner>/, in einem Arbeitsordner unter bin/ neben
 * webfrontend/. Rueckgabe true, wenn bb_waechter() danach da ist.
 */
function bw_bruecke_laden()
{
    if (function_exists('bb_waechter')) { return true; }
    $p = bw_paths();
    $kand = array();
    if ($p['home'] !== '') { $kand[] = $p['bindir'] . '/befehlsbruecke.php'; }
    $kand[] = dirname(dirname(__DIR__)) . '/bin/befehlsbruecke.php';
    foreach ($kand as $k) {
        if (is_file($k)) {
            if (!defined('BB_NUR_LADEN')) { define('BB_NUR_LADEN', true); }
            require_once $k;
            return function_exists('bb_waechter');
        }
    }
    return false;
}

/** Die Befehlsliste der Bruecke (bb_liste(): EINE Quelle fuer Reiter, Vorlage und Musterprojekt). Rueckgabe
 *  array(Liste oder null, Fehlertext). */
function bw_bruecke_liste()
{
    if (!bw_bruecke_laden()) { return array(null, bw_t('BEFEHL.T_NICHT_DA')); }
    list($z, $fehler) = bb_zuordnung_laden();
    if ($z === null) { return array(null, $fehler); }
    $GLOBALS['bb_zuordnung'] = $z;
    list($fehl) = bb_zuordnung_pruefen($z);
    if ($fehl) { return array(null, $fehl[0]); }
    return array(bb_liste($z, bb_einstellungen($z)), '');
}

/**
 * Die Bruecke sofort schalten (Reiter MQTT, nach dem Speichern; wie Ferien fer_bruecke_schalten(), Abfuhrkalender
 * awm_bruecke_starten()). Soll sie laufen (Haken "Befehle ueber MQTT annehmen" und MQTT an): befehlsbruecke.sh start -
 * startet nur nach --soll, nie als root, nie waehrend eines Updates, nie zweimal. Soll sie nicht laufen und laeuft sie:
 * befehlsbruecke.sh stop. Grund: der Waechter startet nach einem Start hoechstens alle 600 s neu (Neustart-Bremse der
 * Stammfassung). Rueckgabe array(rc oder null = nichts zu tun, 'start'|'stop'|'', Ausgabe).
 */
function bw_bruecke_schalten($cfg = null)
{
    if (!is_array($cfg)) { $cfg = bw_config(false); }
    if (!bw_bruecke_laden()) { return array(1, '', bw_t('BEFEHL.T_NICHT_DA')); }
    $p = bb_pfade();
    if (!$p) { return array(1, '', 'keine LoxBerry-Installation erkannt'); }
    if (!empty($cfg['befehle_mqtt_ein']) && !empty($cfg['mqtt_ein'])) {
        list($rc, $aus) = bb_sh($p, 'start');
        return array($rc, 'start', $aus);
    }
    if (!bb_dienste()) { return array(null, '', ''); }
    list($rc, $aus) = bb_sh($p, 'stop');
    return array($rc, 'stop', $aus);
}

/**
 * Die Vorlage der MQTT-Befehle: eigener Ausgang "Bewaesserung MQTT-Befehle" an /dev/udp/<LoxBerry>/<Udpinport>, je
 * eingerichteter Zone ein analoger Befehl "Bewaesserung <Zonenname> Rueckmeldung (MQTT)", Befehl bei Analogwert
 * "publish <praefix>/befehl/rueckmeldung/<zone> <v.0>". bb_vorlage() der Stammfassung legt fuer ein Muster
 * ({zone}) nur einen Kommentar an - die Zonen kennt nur die Linie (wie Alexa NG je Geraet, Brueckenbericht 6).
 * Befehlszeile in der Form von bb_vorlage_befehl(). Rueckgabe array(name, inhalt) oder null (keine Zone, Bruecke
 * nicht ladbar).
 */
function bw_vorlage_befehle()
{
    list($l) = bw_bruecke_liste();
    if ($l === null) { return null; }
    $cfg = bw_config(false);
    $z = array();
    foreach (bw_zonen() as $zone) {
        if (!is_array($zone) || !isset($zone['schluessel']) || (string) $zone['schluessel'] === '') { continue; }
        $s = (string) $zone['schluessel'];
        $name = (isset($zone['name']) && trim((string) $zone['name']) !== '') ? trim((string) $zone['name']) : $s;
        $z[] = bb_vorlage_befehl("Bew\u{e4}sserung " . $name . " R\u{fc}ckmeldung (MQTT)",
            bw_kommentar_kurz(sprintf(bw_t('BEFEHL.VQ_KOMMENTAR'), $s)),
            'publish ' . bw_rueckmeldung_thema($s, $cfg) . ' <v.0>', '', true);
    }
    if (!$z) { return null; }
    /* 0.9.52: Pause, sofort rechnen und - nur fuer GARDENA-Zonen - Ventil oeffnen. */
    $z[] = bb_vorlage_befehl("Bew\u{e4}sserung Pause Tage (MQTT)", bw_kommentar_kurz(bw_t('BEFEHL.VQ_PAUSE')),
        'publish ' . bw_befehl_thema('pause', $cfg) . ' <v.0>', '', true);
    $z[] = bb_vorlage_befehl("Bew\u{e4}sserung jetzt rechnen (MQTT)", bw_kommentar_kurz(bw_t('BEFEHL.VQ_RECHNEN')),
        'publish ' . bw_befehl_thema('rechnen', $cfg) . ' 1', '', false);
    foreach (bw_zonen() as $zone) {
        if (!is_array($zone) || !isset($zone['schluessel']) || (string) $zone['schluessel'] === ''
            || !isset($zone['ausgabe']) || $zone['ausgabe'] !== 'gardena') { continue; }
        $s = (string) $zone['schluessel'];
        $name = (isset($zone['name']) && trim((string) $zone['name']) !== '') ? trim((string) $zone['name']) : $s;
        $z[] = bb_vorlage_befehl("Bew\u{e4}sserung " . $name . " Ventil Minuten (MQTT)",
            bw_kommentar_kurz(sprintf(bw_t('BEFEHL.VQ_VENTIL'), $s)),
            'publish ' . bw_befehl_thema('ventil/' . bw_zone_befehlsteil($s), $cfg) . ' <v.0>', '', true);
    }
    $h = bw_host();
    if (substr_count($h, ':') === 1) { $h = substr($h, 0, strpos($h, ':')); }
    $bp = bb_pfade();
    $port = $bp ? bb_broker($bp)['udpin'] : 11884;
    if (!$bp) {
        $m = bw_mqtt_zustand();
        if (!empty($m['udpport'])) { $port = (int) $m['udpport']; }
    }
    $x = array('<?xml version="1.0" encoding="utf-8"?>');
    $x[] = '<VirtualOut HintText="" Title="' . bb_xml("Bew\u{e4}sserung MQTT-Befehle") . '" Comment="'
         . bb_xml(bw_kommentar_kurz(bw_t('BEFEHL.VQ_KOPF_KOMMENTAR'))) . '" Address="'
         . bb_xml('/dev/udp/' . $h . '/' . (int) $port) . '" CmdInit="" CloseAfterSend="true" CmdSep="">';
    $x[] = "\t" . '<Info templateType="3" minVersion="17010727"/>';
    $x = array_merge($x, $z);
    $x[] = '</VirtualOut>';
    return array('VQ_bewaesserung_mqtt.xml', implode("\r\n", $x) . "\r\n");     // 0.9.49: CRLF wie die Ausfuhren der Config (Regeln/07)
}

/**
 * Lage der Befehlsbruecke fuer den Reiter Test (Entwurf gemeinsam 2.11). Gemessen wird das Erzeugnis wie im Waechter:
 * Dienst laeuft (argumentweise), zustand.json juenger als 180 s, Abo steht. Rueckgabe array(ok true/false/null, Text) -
 * null heisst "aus" (Haken) und zaehlt nicht als bestanden.
 */
function bw_bruecke_lage()
{
    if (!bw_bruecke_laden()) { return array(false, bw_t('BEFEHL.T_NICHT_DA')); }
    list($soll, $grund) = bb_soll_ermitteln();
    if ($soll === 1) { return array(null, bw_t('BEFEHL.T_AUS')); }
    if ($soll !== 0) { return array(false, sprintf(bw_t('BEFEHL.T_DEFEKT'), $grund)); }
    $zu = bb_zustand_lesen();
    $pids = bb_dienste();
    $alter = (is_array($zu) && isset($zu['ts'])) ? time() - (int) $zu['ts'] : null;
    if ($pids && $alter !== null && $alter <= BB_WACHE_GRENZE && !empty($zu['abo'])) {
        $zl = (isset($zu['zaehler']) && is_array($zu['zaehler'])) ? $zu['zaehler'] : array();
        $txt = sprintf(bw_t('BEFEHL.T_LAEUFT'), implode(' ', $pids),
            is_string($zu['abo']) ? $zu['abo'] : bw_mqtt_praefix() . '/befehl/#',
            isset($zl['angenommen']) ? (int) $zl['angenommen'] : 0, isset($zl['abgelehnt']) ? (int) $zl['abgelehnt'] : 0);
        $lz = isset($zu['letzter']) && is_array($zu['letzter']) ? $zu['letzter'] : null;
        if ($lz !== null && isset($lz['name'])) {
            $txt .= ' ' . sprintf(bw_t('BEFEHL.T_LETZTER'), (string) $lz['name'],
                isset($lz['ergebnis']) ? (string) $lz['ergebnis'] : '-',
                isset($lz['zeit']) ? max(0, time() - (int) $lz['zeit']) : 0);
        } else {
            $txt .= ' ' . bw_t('BEFEHL.T_KEINER');
        }
        return array(true, $txt);
    }
    $wie = !$pids ? 'kein Dienst' : ($alter === null ? 'kein Zustand' : ($alter > BB_WACHE_GRENZE
        ? 'Zustand ' . $alter . ' s alt' : 'ohne Abo' . (is_array($zu) && !empty($zu['fehler']) ? ': ' . $zu['fehler'] : '')));
    return array(false, sprintf(bw_t('BEFEHL.T_STEHT'), $wie));
}

/**
 * 0.9.63 (Entscheidung des Hausherrn 23.11.2026 "Nur gemeinsame Bereiche", Regeln/07): Zeile im Reiter Test -
 * faellt das gespeicherte Themen-Praefix auf einen gemeinsamen Bereich unter haus/? Speichern und Zurueckspielen
 * weisen ein solches Praefix ab; ein schon gespeichertes bleibt in Betrieb und ist hier rot, grau bei ausgeschaltetem MQTT.
 * Dazu der Vergleich der Liste mit der, die der Dienst in seinen Zustand schreibt (haus_bereiche).
 * Liste und Pruefung aus dem gemeinsamen Modul haus_bereiche.php. Rueckgabe array(stand, html).
 */
function bw_pruef_praefix_haus($cfg)
{
    $p = (trim((string) $cfg['mqtt_topic'], '/') !== '' ? trim((string) $cfg['mqtt_topic'], '/') : 'bewaesserung');
    $b = hb_bereich($p);
    if ($b !== '') {
        if (!(!empty($cfg['mqtt_ein']))) {
            return array(-1, sprintf(bw_t('HAUSBEREICH.A_AUS'), bw_e($p), bw_e($b)));
        }
        return array(0, sprintf(bw_t('HAUSBEREICH.A_NEIN'), bw_e($p), bw_e($b)));
    }
    $z = (is_array(bw_json_lesen(bw_paths()['datadir'] . '/haus_bereiche.json')) && isset(bw_json_lesen(bw_paths()['datadir'] . '/haus_bereiche.json')['haus_bereiche'])) ? bw_json_lesen(bw_paths()['datadir'] . '/haus_bereiche.json')['haus_bereiche'] : null;
    if (!is_array($z)) {
        return array(-1, sprintf(bw_t('HAUSBEREICH.A_UNBEKANNT'), bw_e($p)));
    }
    if ($z !== hb_bereiche()) {
        return array(0, sprintf(bw_t('HAUSBEREICH.A_LISTE'), bw_e(implode(', ', hb_bereiche())),
            bw_e(implode(', ', array_map('strval', $z)))));
    }
    return array(1, sprintf(bw_t('HAUSBEREICH.A_JA'), bw_e($p)));
}

if (!function_exists('bw_meld_block')) {

/* ---------------- Statusmeldungen an SignalBot (0.9.63, gemeinsames Modul meldung.php) ----------------
 *
 * Auftrag des Hausherrn 23.11.2026, Entscheidungen 23./24.11.2026: dieselben Anlaesse wie die Ansage, eigener Haken je
 * Anlass, ab Werk aus; Sperre, Bremse und Versand im Modul. Die Erkennung laeuft auch ohne Ausgabeart, wenn eine Meldung
 * eingeschaltet ist (bw_meld_aktiv()), und legt einen Anlass hin, wenn Ansage ODER Meldung ihn will
 * (bw_meld_will()); der Sender trennt die Wege wieder (bw_meld_nur_ansage()).
 */

/** Die meldbaren Anlaesse: Name => Beschriftung (dieselben wie die Ansage). */
function bw_meld_anlaesse()
{
    return array('ende' => bw_t('EINST.N_ENDE'), 'ventil' => bw_t('EINST.N_VENTIL'), 'sperre' => bw_t('EINST.N_SPERRE'));
}

/** Die ab-Werk-Haken der Ansage dieser Linie: so stehen auch die Haken der Meldung, solange der Block nie gespeichert ist. */
function bw_meld_haken_vorgabe()
{
    return array('ende' => 1, 'ventil' => 1, 'sperre' => 1);
}

/** Ist der Haken dieses Anlasses fuer die ANSAGE gesetzt? */
function bw_ansage_anlass_sprache($a, $cfg = null)
{
    if ($cfg === null) { $cfg = bw_config(false); }
    return in_array((string) $a, array('ende', 'ventil', 'sperre'), true) && is_array($cfg) && !empty($cfg['ansage_' . $a])
        && bw_tts($cfg)['mode'] !== 'aus';
}

/** Der wirksame Block 'meldung' fuer den Betrieb (ungueltig gespeichert gilt als aus und wird im Formular genannt). */
function bw_meld_block($cfg = null)
{
    if ($cfg === null) { $cfg = bw_config(false); }
    list($b) = meld_block(is_array($cfg) && array_key_exists('meldung', $cfg) ? $cfg['meldung'] : null, bw_meld_anlaesse(), bw_meld_haken_vorgabe());
    return $b;
}

/** Die Beanstandungen eines gespeicherten Blocks (leer = gueltig). */
function bw_meld_bean($cfg = null)
{
    if ($cfg === null) { $cfg = bw_config(false); }
    list(, $f) = meld_block(is_array($cfg) && array_key_exists('meldung', $cfg) ? $cfg['meldung'] : null, bw_meld_anlaesse(), bw_meld_haken_vorgabe());
    return $f;
}

/** Ist irgendein Anlass zur Meldung eingeschaltet? Dann laeuft die Erkennung auch ohne Ausgabeart. */
function bw_meld_aktiv($cfg = null)
{
    return meld_irgendein_an(bw_meld_block($cfg));
}

/** Will die Ansage ODER die Meldung diesen Anlass? */
function bw_meld_will($a, $cfg = null)
{
    if ($cfg === null) { $cfg = bw_config(false); }
    return bw_ansage_anlass_sprache($a, $cfg) || meld_anlass_an(bw_meld_block($cfg), (string) $a);
}

/** Der Kontext des Moduls: Datenordner (data/plugins/<ordner>, daraus der Absender) und Texte - wie bei der Ansage. */
function bw_meld_k()
{
    return bw_ansage_k();
}

/** Fuer die Ansage nur Eintraege, deren Ansage-Haken gesetzt ist; ein Eintrag ohne bekannten Anlass bleibt wie bisher. */
function bw_meld_nur_ansage(array $l, $cfg = null)
{
    if ($cfg === null) { $cfg = bw_config(false); }
    $anl = bw_meld_anlaesse();
    $aus = array();
    foreach ($l as $e) {
        if (is_array($e) && array_key_exists(meld_anlass_von($e), $anl) && !bw_ansage_anlass_sprache(meld_anlass_von($e), $cfg)) { continue; }
        $aus[] = $e;
    }
    return $aus;
}

/** Die Eintraege an SignalBot melden. Protokoll: eine Zeile, wenn gesendet oder gescheitert (nie der Text). */
function bw_meld_senden(array $l, $cfg = null)
{
    if ($cfg === null) { $cfg = bw_config(false); }
    $b = bw_meld_block($cfg);
    if (empty($b['ein']) || !$l) { return null; }
    $a = meld_regel_senden($l, $b, bw_meld_k());
    if ($a['regel'] === '' || in_array($a['regel'], array('BREMSE', 'STAND', 'ORDNER'), true)) {
        bw_log(meld_regel_kurz($a));
    }
    return $a;
}

/** Der Knopf "Testmeldung senden": array(angenommen, Satz). Geht an Haken, Sperre und Bremse vorbei. */
function bw_meld_test()
{
    $r = meld_testmeldung(bw_meld_k());
    bw_log('Testmeldung an SignalBot: ' . ($r[0] ? 'angenommen' : 'nicht angenommen'));
    return $r;
}

/** Der Block im Einstellungsformular (unter den Ansage-Regeln, im selben Formular), mit Lage und Knopf. */
function bw_meld_form_html($cfg = null)
{
    if ($cfg === null) { $cfg = bw_config(false); }
    $e = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
    $k = bw_meld_k();
    $o = array();
    /* 0.9.63: unsichtbarer Doppel des Speicherknopfs VOR dem Knopf Testmeldung - die Eingabetaste in einem Textfeld
     * loest den ersten Absendeknopf des Formulars aus; sie soll speichern wie bisher, nicht die Testmeldung senden. */
    $o[] = '<button data-role="none" type="submit" name="speichern" value="1" tabindex="-1" aria-hidden="true" style="position:absolute;left:-10000px;top:auto;width:1px;height:1px;overflow:hidden"></button>';
    $o[] = '<h3>' . $e(meld_t('TITEL', $k)) . '</h3>';
    $o[] = meld_formular_html(bw_meld_block($cfg), bw_meld_anlaesse(), array(), $k);
    list(, $lage) = meld_pruefzeile(bw_meld_block($cfg), bw_meld_bean($cfg), $k);
    $o[] = '<div class="sm-hilfe">' . $e(meld_t('F_TEST', $k) . ' ' . $lage) . '</div>';
    $o[] = '<div><button data-role="none" class="sm-b sm-b-aktion" type="submit" name="meld_test" value="1">'
         . $e(meld_t('K_TEST', $k)) . '</button></div>';
    return implode("\n", $o) . "\n";
}
}
