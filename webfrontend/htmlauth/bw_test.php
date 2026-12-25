<?php
/**
 * Bewaesserung vorausschauend - die Pruefungen des Reiters Test.
 *
 * Jede Zeile beantwortet eine Frage und nennt bei einem Kreuz die Abhilfe
 * mit. Ein "Fehler" ohne Hinweis, was zu tun ist, hilft niemandem.
 */

function bw_pruefzeile($stand, $frage, $befund)
{
    $z = array(1 => array('&#10003;', '#1a7f1a'), 0 => array('&#10007;', '#b00000'),
               -1 => array('&#8226;', '#888'));
    $s = isset($z[$stand]) ? $z[$stand] : $z[-1];
    return '<tr><td style="color:' . $s[1] . ';font-weight:700;width:22px;text-align:center">'
         . $s[0] . '</td><td>' . $frage . '</td><td>' . $befund . '</td></tr>';
}

/**
 * Den eigenen Endpunkt WIRKLICH aufrufen.
 *
 * Bis 0.9.6 las jede der elf Pruefzeilen nur Dateien; der Endpunkt, den
 * Loxone abfragt, wurde nie angefasst. Genau daran sind in dieser Reihe
 * schon zwei Plugins gestorben, ohne dass es jemand merkte - der Miniserver
 * liest kein Protokoll, und ein Endpunkt mit HTTP 500 sieht in Loxone aus
 * wie ein ruhiger Garten.
 *
 * Gerufen wird 127.0.0.1, nicht der Name aus HTTP_HOST: die Adresse, die ein
 * Programm benutzt, und die, die ein Mensch anklickt, sind zwei verschiedene
 * Dinge.
 *
 * DREI Ausgaenge, nicht zwei - der dritte ist der wichtige:
 *   HTTP 200 und die erwartete Kennung        Haken
 *   eine andere Antwort (etwa 500, leer)      Kreuz, mit Code und Rumpfanfang
 *   gar keine Antwort                         HINWEIS, kein Kreuz
 *
 * Ein Webserver, der nur eine Anfrage zugleich bearbeitet, kann sich
 * waehrend des Seitenaufbaus nicht selbst aufrufen. Ein Kreuz waere dort
 * ein Kreuz, das nichts bedeutet - und man sucht dann an der falschen Stelle.
 */
function bw_endpunkt_probe()
{
    $p = bw_paths();
    $cfg = bw_config();
    $token = (string) $cfg['aktionstoken'];
    if ($token === '') {
        return array(0, 'KEIN_TOKEN', '');
    }
    $url = 'http://127.0.0.1:' . bw_webport() . '/plugins/' . rawurlencode($p['plugin'])     // 0.9.49: Port wie die Gardena-Zeile
         . '/index.php?selftest=1&token=' . rawurlencode($token);
    $ctx = stream_context_create(array('http' => array(
        'method' => 'GET', 'timeout' => 5,
        'ignore_errors' => true,
        // Keine Weiterleitung: file_get_contents folgt von sich aus bis zu
        // zwanzigmal und schickt den Kopf erneut mit.
        'follow_location' => 0, 'max_redirects' => 1,
    )));
    /* Der eigene Fehler-Aufnehmer statt des @-Zeichens.
     *
     * Kein Webserver zu erreichen ist hier der NORMALFALL - bei jedem
     * Seitenaufbau, solange der Prueflauf von aussen kommt. Das @-Zeichen
     * setzt nur error_reporting herunter; ein eingehaengter Fehlerbehandler
     * wird trotzdem gerufen, und in der Prüfkette landete daraufhin bei
     * jedem Rendern eine Warnung. Gemessen am 18.08.2026 mit rendern.py
     * unter beiden PHP-Fassungen.
     *
     * Der Aufnehmer wird unmittelbar danach wieder abgehaengt - er darf
     * nichts anderes verschlucken als genau diesen einen Aufruf. */
    /* C9/O10 (Durchgang 30.09.2026): die Kopfzeilen kommen aus
     * stream_get_meta_data(), nicht mehr aus der Variablen, die
     * file_get_contents() still in den Aufrufbereich legt. PHP 8.5 meldet
     * deren Gebrauch schon beim Uebersetzen als veraltet (Bauart A und D
     * der Pruefkette). ignore_errors bleibt: auch eine 403 liefert einen
     * Datenstrom mit Kopf. */
    set_error_handler(function () { return true; });
    $rumpf = false;
    $kopf = array();
    $fh = fopen($url, 'rb', false, $ctx);
    if ($fh !== false) {
        $rumpf = stream_get_contents($fh);
        $meta = stream_get_meta_data($fh);
        if (isset($meta['wrapper_data']) && is_array($meta['wrapper_data'])) {
            $kopf = $meta['wrapper_data'];
        }
        fclose($fh);
    }
    restore_error_handler();
    if ($rumpf === false) {
        return array(-1, 'KEINE_ANTWORT', $url);
    }
    $code = 0;
    foreach ($kopf as $z) {
        if (is_string($z) && preg_match('#^HTTP/\S+\s+([0-9]{3})#', $z, $m)) { $code = (int) $m[1]; }
    }
    if ($code === 200 && strpos($rumpf, 'SELFTEST;OK=1') !== false) {
        return array(1, (string) $code, $url);
    }
    return array(0, $code . ' / ' . substr(trim((string) $rumpf), 0, 120), $url);
}

/**
 * 0.9.57 (Entscheidung des Hausherrn 15.11.2026, "Ja, nennen und stehen lassen"):
 * Nennt das Vervollstaendigen der Konfiguration beim Dienststart eine
 * unbekannte Einstellung mit Namen, laesst es sie stehen, und bleibt ihr Wert
 * aus der Protokollzeile?
 *
 * Gemessen mit Wirkung, an einer PROBEDATEI in einem eigenen Ordner unter dem
 * temporaeren Verzeichnis, nicht an der echten Konfiguration: die Vorgaben ohne
 * takt, ein Probe-Aktionstoken und eine unbekannte Einstellung mit Wert.
 * Gerufen wird derselbe Kern wie beim Dienststart
 * (bw_config_vervollstaendigen_datei()); er schreibt kein Protokoll, die Zeile
 * kommt als Rueckgabe. Danach werden Probedatei, Zweitschrift und Ordner
 * entfernt. Rueckgabe: array(stand, Text) mit stand 1, 0 oder -1 (nicht messbar).
 */
function bw_vervollstaendigen_probe()
{
    $ord = rtrim(sys_get_temp_dir(), '/\\') . '/bw_vprobe_' . getmypid() . '_' . mt_rand(100000, 999999);
    if (!@mkdir($ord, 0700)) {
        return array(-1, sprintf(bw_t('TEST.A_ERG_FREMD_NICHT'), bw_e($ord)));
    }
    $cfg = $ord . '/bewaesserung.json';
    $zweit = $ord . '/bewaesserung.backup.json';
    $name = 'zz_probe_unbekannt';
    $wert = 'ProbeWert' . mt_rand(100000, 999999);
    $d = bw_vorgaben();
    unset($d['takt']);
    $d['aktionstoken'] = 'probe' . substr(md5((string) mt_rand()), 0, 19);
    $d[$name] = $wert;
    $erg = bw_json_schreiben($cfg, $d, 0600) ? bw_config_vervollstaendigen_datei($cfg, $zweit) : null;
    $nach = is_file($cfg) ? json_decode((string) @file_get_contents($cfg), true) : null;
    foreach (array_merge(array($cfg, $zweit), glob($ord . '/*') ?: array()) as $f) {
        if (is_file($f)) { @unlink($f); }
    }
    @rmdir($ord);
    if (!is_array($erg)) {
        return array(-1, sprintf(bw_t('TEST.A_ERG_FREMD_NICHT'), bw_e($ord)));
    }
    $zeile = (string) $erg['zeile'];
    $mangel = array();
    if (strpos($zeile, $name) === false) { $mangel[] = bw_t('TEST.A_ERG_FREMD_M_NAME'); }
    if (strpos($zeile, $wert) !== false) { $mangel[] = bw_t('TEST.A_ERG_FREMD_M_WERT'); }
    if (!is_array($nach) || !isset($nach[$name]) || $nach[$name] !== $wert) { $mangel[] = bw_t('TEST.A_ERG_FREMD_M_WEG'); }
    if (!is_array($nach) || !array_key_exists('takt', $nach) || $erg['stand'] !== 'ergaenzt'
        || $erg['schluessel'] !== array('takt')) {
        $mangel[] = bw_t('TEST.A_ERG_FREMD_M_ERG');
    }
    if ($mangel) {
        return array(0, sprintf(bw_t('TEST.A_ERG_FREMD_FEHL'), implode(' ', $mangel)));
    }
    return array(1, sprintf(bw_t('TEST.A_ERG_FREMD_OK'), $name));
}

/** Die Vorgabeschluessel aus dem Python-Dienst lesen - fuer den Abgleich. */
function bw_vorgaben_python()
{
    $f = bw_paths()['bindir'] . '/bewaesserung_dienst.py';
    if (!is_file($f)) { return array(); }
    $t = (string) @file_get_contents($f);
    $i = strpos($t, 'VORGABEN = {');
    if ($i === false) { return array(); }
    $j = strpos($t, "\n}", $i);
    if ($j === false) { return array(); }
    $block = substr($t, $i, $j - $i);
    // Nur Zeilen, die WIRKLICH einen Schluessel setzen - ein Kommentar, der
    // einen Schluessel erwaehnt, darf nicht mitzaehlen.
    // Mit WERT, nicht nur mit Namen: die Frage lautet 'fuehren Dienst und
    // Oberflaeche dieselben VORGABEWERTE', und genau der abweichende Wert
    // ist der Schaden, den der Kommentar an bw_vorgaben() beschreibt.
    $aus = array();
    foreach (explode("\n", $block) as $z) {
        $z = ltrim($z);
        if ($z === '' || $z[0] === '#') { continue; }
        if (preg_match_all('/"([a-z0-9_]+)"\s*:\s*([^,#]+)/', $z, $m,
                           PREG_SET_ORDER)) {
            foreach ($m as $t) {
                $w = trim($t[2]);
                $w = rtrim($w, ',');
                if (strlen($w) >= 2 && ($w[0] === '"' || $w[0] === "'")) {
                    $w = substr($w, 1, -1);
                }
                $aus[$t[1]] = $w;
            }
        }
    }
    return $aus;
}

/**
 * Welche Themen zurueckbehalten werden - die Seite der Oberflaeche.
 *
 * Der Reiter MQTT zeigt daraus die Spalte "zurueckbehalten?". Gesendet wird
 * aber nach der Tabelle im Dienst; die Zeile "Retain" in bw_pruefungen()
 * haelt beide gegeneinander. Bis 0.9.26 stand sie hier nur als Kopie, die
 * niemand verglich.
 *
 * 'ok' und '<zone>/ok' seit 0.9.33 nicht mehr: eine Aussage des Dienstes
 * ueber sich selbst ist nie retained (Regeln/07, 18./19.09.2026) - siehe
 * RETAINED_GLOBAL in bin/bewaesserung_dienst.py.
 *
 * Seit 0.9.34 sind beide Listen leer: auch die Planwerte (giessen, reicht,
 * gesperrt, plan_fest, deckt, durchlaeufe, noetige_durchlaeufe, je Zone
 * sekunden und durchlaeufe) gehen ohne Retain hinaus - sie gelten "fuer
 * heute Nacht" (Entscheidung des Hausherrn, 25.09.2026). Die Spalte bleibt
 * und sagt bei jedem Thema "nein".
 */
function bw_retain_tabelle()
{
    /* 0.9.52: pause_bis ist ein vom Menschen gesetzter Zustand mit absolutem Datum (Regeln/07) und geht
     * retained hinaus - als einziges Thema; siehe RETAINED_GLOBAL im Dienst. */
    return array(
        'global' => array('pause_bis'),
        'zone'   => array(),
    );
}

/**
 * Die Retain-Tabelle aus dem Python-Dienst lesen.
 *
 * Rueckgabe array('global' => [...], 'zone' => [...]) oder null, wenn eine
 * der beiden nicht gefunden wurde oder leer ist. Leer heisst "nicht
 * gelesen", nicht "nichts retained" - sonst stuende bei einer umbenannten
 * Konstante ein Haken ueber zwei leeren Mengen.
 *
 * Ausnahme seit 0.9.34: die AUSDRUECKLICH leere Schreibweise
 * 'RETAINED_GLOBAL = frozenset()' bzw. 'RETAINED_ZONE = ()' am Zeilenende
 * gilt als gelesen und leer. Eine umbenannte Konstante findet weder diese
 * noch die gefuellte Form und bleibt "nicht gelesen".
 */
function bw_retain_python()
{
    $f = bw_paths()['bindir'] . '/bewaesserung_dienst.py';
    if (!is_file($f)) { return null; }
    $t = (string) @file_get_contents($f);
    $aus = array();
    $anker = array('global' => array('RETAINED_GLOBAL' . ' = {', "\n}"),
                   'zone'   => array('RETAINED_ZONE' . ' = (', ')'));
    $leer = array('global' => '/^RETAINED_GLOBAL = frozenset\(\)[ \t]*$/m',
                  'zone'   => '/^RETAINED_ZONE = \(\)[ \t]*$/m');
    foreach ($anker as $k => $a) {
        if (preg_match($leer[$k], $t)) {
            $aus[$k] = array();
            continue;
        }
        $i = strpos($t, $a[0]);
        if ($i === false) { return null; }
        $i += strlen($a[0]);
        $j = strpos($t, $a[1], $i);
        if ($j === false) { return null; }
        $namen = array();
        foreach (explode("\n", substr($t, $i, $j - $i)) as $z) {
            // Ein Kommentar, der ein Thema nennt, zaehlt nicht mit.
            $h = strpos($z, '#');
            if ($h !== false) { $z = substr($z, 0, $h); }
            if (preg_match_all('/"([a-z0-9_]+)"/', $z, $m)) {
                $namen = array_merge($namen, $m[1]);
            }
        }
        if (!$namen) { return null; }
        $aus[$k] = array_values(array_unique($namen));
    }
    return $aus;
}

/** Alle Dateien der Oberflaeche - nicht nur index.php. */
function bw_oberflaechendateien()
{
    $aus = array();
    foreach (glob(__DIR__ . '/*.php') ?: array() as $p) {
        $t = @file_get_contents($p);
        if (is_string($t) && $t !== '') { $aus[basename($p)] = $t; }
    }
    return $aus;
}

/** Die Reiterbereiche einer Oberflaechendatei mit ihrem Inhalt. */
function bw_reiterbereiche($text)
{
    $aus = array();
    if (!preg_match_all('/<div class="sm-seite[^"]*"[^>]*id="(tab-[a-z0-9]+)"/',
                        $text, $m, PREG_OFFSET_CAPTURE)) {
        return $aus;
    }
    foreach ($m[0] as $i => $tref) {
        $rest = substr($text, $tref[1]);
        $tiefe = 0; $len = 0;
        if (preg_match_all('#</?div#', $rest, $tok, PREG_OFFSET_CAPTURE)) {
            foreach ($tok[0] as $t) {
                $tiefe += ($t[0] === '<div') ? 1 : -1;
                if ($tiefe === 0) { $len = $t[1] + strlen($t[0]); break; }
            }
        }
        $aus[$m[1][$i][0]] = $len ? substr($rest, 0, $len) : $rest;
    }
    return $aus;
}

/**
 * O6 (Durchgang 30.09.2026): Formulare und Merkmale im Quelltext zaehlen -
 * ohne Kommentare, je Formular.
 *
 * Ein Formularanfang ist die Zeichenfolge '<' 'form' in ausgegebenem HTML
 * (T_INLINE_HTML) oder in einer Zeichenkette; ein Merkmal ist ein AUFRUF
 * bw_fmt( - nicht die Definition, nicht ein Wort im Kommentar. Zwischen
 * einem Formularanfang und seinem Ende (oder dem naechsten Anfang) muss
 * ein Merkmal stehen. Das Suchwort wird hier zusammengesetzt, damit diese
 * Datei sich nicht selbst mitzaehlt.
 * Rueckgabe array(Formulare, Merkmale, Zeilen der Formulare ohne Merkmal).
 */
function bw_formulare_zaehlen($quelle)
{
    $auf = '<' . 'form';
    $zu = '</' . 'form';
    $ereignisse = array();
    $t = token_get_all((string) $quelle);
    $n = count($t);
    for ($i = 0; $i < $n; $i++) {
        if (!is_array($t[$i])) { continue; }
        list($art, $text, $zeile) = $t[$i];
        if (in_array($art, array(T_INLINE_HTML, T_CONSTANT_ENCAPSED_STRING,
                                 T_ENCAPSED_AND_WHITESPACE), true)) {
            $pos = 0;
            while (preg_match('#(' . preg_quote($zu, '#') . '|' . preg_quote($auf, '#') . ')(?=[\s>])#i',
                              $text, $m, PREG_OFFSET_CAPTURE, $pos)) {
                $z = $zeile + substr_count(substr($text, 0, $m[0][1]), "\n");
                $ereignisse[] = array(strtolower($m[1][0]) === $zu ? 'E' : 'F', $z);
                $pos = $m[0][1] + strlen($m[0][0]);
            }
            continue;
        }
        if ($art === T_STRING && $text === 'bw_fmt') {
            $j = $i + 1;
            while ($j < $n && is_array($t[$j]) && $t[$j][0] === T_WHITESPACE) { $j++; }
            $k = $i - 1;
            while ($k >= 0 && is_array($t[$k]) && $t[$k][0] === T_WHITESPACE) { $k--; }
            $ist_definition = ($k >= 0 && is_array($t[$k]) && $t[$k][0] === T_FUNCTION);
            if ($j < $n && $t[$j] === '(' && !$ist_definition) {
                $ereignisse[] = array('M', $zeile);
            }
        }
    }
    $formulare = 0; $merkmale = 0; $ohne = array();
    $offen = false; $hat = false; $offen_zeile = 0;
    foreach ($ereignisse as $e) {
        if ($e[0] === 'F') {
            if ($offen && !$hat) { $ohne[] = $offen_zeile; }
            $offen = true; $hat = false; $offen_zeile = $e[1];
            $formulare++;
        } elseif ($e[0] === 'M') {
            $merkmale++;
            if ($offen) { $hat = true; }
        } else {
            if ($offen && !$hat) { $ohne[] = $offen_zeile; }
            $offen = false;
        }
    }
    if ($offen && !$hat) { $ohne[] = $offen_zeile; }
    return array($formulare, $merkmale, $ohne);
}

/** b1 (Verbesserungsbau 30.09.2026): Uhrzeit fuer eine Pruefzeile - heute
 *  als hh:mm, sonst mit Datum davor (dd.mm. hh:mm). */
function bw_uhrzeit($ts)
{
    $ts = (int) $ts;
    if ($ts <= 0) { return '?'; }
    return date('Y-m-d', $ts) === date('Y-m-d') ? date('H:i', $ts) : date('d.m. H:i', $ts);
}

/**
 * b1 (Verbesserungsbau 30.09.2026): Wetterquelle und letzter guter Plan.
 *
 * Seit 0.9.35 (M1, Entscheidung Frage 6/11) bleibt beim Ausfall der
 * Wetterquelle der letzte gute Plan stehen, und ok geht auf 0. Wie alt
 * dieser Plan ist, stand nirgends auf der Seite - nur im Protokoll. Die
 * Zeile liest das Abbild: plan_gehalten, stoerung, stoerung_ts und ts
 * (Zeitpunkt des guten Rechengangs, plan_halten() laesst ihn stehen).
 */
function bw_wetterquelle_zeile($cfg, $a)
{
    $f = bw_t('TEST.F_WETTERQUELLE');
    $hat_ort = abs((float) $cfg['breite']) > 0.001 || abs((float) $cfg['laenge']) > 0.001;
    if (!$hat_ort) {
        return bw_pruefzeile(-1, $f, bw_t('TEST.A_WQ_KEIN_ORT'));
    }
    if (!is_array($a) || !$a) {
        return bw_pruefzeile(-1, $f, bw_t('TEST.A_NIE_GERECHNET'));
    }
    $gut = !empty($a['ts']) && !empty($a['plan']);
    $stoerung = trim((string) (isset($a['stoerung']) ? $a['stoerung'] : ''));
    $seit = isset($a['stoerung_ts']) ? (int) $a['stoerung_ts'] : 0;
    if (!empty($a['plan_gehalten']) || (empty($a['ok']) && $stoerung !== '')) {
        if ($gut) {
            return bw_pruefzeile(0, $f, sprintf(bw_t('TEST.A_WQ_GEHALTEN'),
                bw_e(bw_uhrzeit($seit)), bw_e($stoerung), bw_e(bw_uhrzeit($a['ts']))));
        }
        return bw_pruefzeile(0, $f, sprintf(bw_t('TEST.A_WQ_KEIN_PLAN'),
            bw_e(bw_uhrzeit($seit)), bw_e($stoerung)));
    }
    if (!$gut) {
        return bw_pruefzeile(-1, $f, bw_t('TEST.A_NIE_GERECHNET'));
    }
    return bw_pruefzeile(1, $f, sprintf(bw_t('TEST.A_WQ_OK'), bw_e(bw_uhrzeit($a['ts']))));
}

/**
 * Wetter-1 (Verbesserungsbau 30.09.2026): liefert die Ecowitt-Weiche den
 * Regen des Tages? Gelesen wird das Abbild des letzten Rechengangs
 * (abbild['ecowitt'], {} = Einstellung aus). Faellt sie aus, sagt die
 * Zeile, welche Quelle stattdessen gilt.
 */
function bw_ecowitt_zeile($cfg, $a)
{
    $f = bw_t('TEST.F_ECOWITT');
    if (empty($cfg['ecowitt_regen'])) {
        return bw_pruefzeile(-1, $f, bw_t('TEST.A_EW_AUS'));
    }
    $e = (is_array($a) && isset($a['ecowitt']) && is_array($a['ecowitt'])) ? $a['ecowitt'] : array();
    if (!$e || empty($e['ein'])) {
        return bw_pruefzeile(-1, $f, bw_t('TEST.A_EW_NOCH_NICHT'));
    }
    $wann = bw_e(bw_uhrzeit(isset($e['ts']) ? $e['ts'] : 0));
    if (!empty($e['ok'])) {
        return bw_pruefzeile(1, $f, sprintf(bw_t('TEST.A_EW_OK'),
            (float) (isset($e['tag_mm']) ? $e['tag_mm'] : 0), $wann));
    }
    $bisher = isset($e['bisher']) ? (string) $e['bisher'] : '';
    $bt = $bisher === 'station' ? bw_t('QUELL.HK_STATION')
        : ($bisher === 'open-meteo' ? bw_t('QUELL.HK_ONLINE') : bw_t('QUELL.HK_KEINE'));
    return bw_pruefzeile(0, $f, sprintf(bw_t('TEST.A_EW_AUSGEFALLEN'), $wann,
        bw_e((string) (isset($e['grund']) ? $e['grund'] : '')), bw_e($bt)));
}

/** Gardena-1: Port des LoxBerry-Webservers (general.json Webserver.Port),
 *  sonst 80 - dieselbe Regel wie lb_webport() im Dienst. */
function bw_webport()
{
    $h = bw_paths()['home'];
    $g = ($h !== '') ? bw_json_lesen($h . '/config/system/general.json') : array();
    $p = (isset($g['Webserver']) && is_array($g['Webserver']) && isset($g['Webserver']['Port']))
        ? trim((string) $g['Webserver']['Port']) : '';
    return (preg_match('/^[0-9]{1,5}$/', $p) && (int) $p > 0 && (int) $p <= 65535) ? (int) $p : 80;
}

/**
 * Gardena-1 (Verbesserungsbau 01.10.2026): den Zustand EINES GARDENA-Ventils
 * ueber die Schnittstelle des Plugins GardenaSmartSystem fragen. Gesendet
 * wird nur befehl=zustand - diese Seite oeffnet und schliesst nie ein Ventil.
 * POST an 127.0.0.1 (das Token steht im Rumpf, nie in einer Adresse), ohne
 * Proxy, ohne Umleitung, hoechstens 10 s.
 * Rueckgabe: array(HTTP-Code oder 0, Felder der Antwortzeile, Grund).
 */
function bw_gardena_zustand($cfg, $ventil)
{
    $ordner = trim((string) (isset($cfg['gardena_ordner']) ? $cfg['gardena_ordner'] : ''));
    $token = trim((string) (isset($cfg['gardena_token']) ? $cfg['gardena_token'] : ''));
    if (!bw_wert_pruefen('gardena_ordner', $ordner)) { return array(0, array(), 'ORDNER_UNGUELTIG'); }
    if ($token === '' || !bw_wert_pruefen('gardena_token', $token)) { return array(0, array(), 'TOKEN_FEHLT'); }
    if (!bw_gardena_ventil_taugt($ventil, false)) { return array(0, array(), 'VENTIL_UNGUELTIG'); }
    if (!function_exists('curl_init')) { return array(0, array(), 'KEIN_CURL'); }
    $ch = curl_init('http://127.0.0.1:' . bw_webport() . '/plugins/' . rawurlencode($ordner) . '/index.php');
    curl_setopt_array($ch, array(
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(array('action' => 'ventil', 'token' => $token,
            'ventil' => trim((string) $ventil), 'befehl' => 'zustand', 'quelle' => 'bewaesserung')),
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
        CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 10,
    ));
    $text = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $zeit = curl_errno($ch) === 28;
    if (PHP_VERSION_ID < 80000) { curl_close($ch); }
    if (!is_string($text)) {
        return array(0, array(), $zeit ? 'ZEITUEBERSCHREITUNG' : 'KEINE_VERBINDUNG');
    }
    $felder = array();
    foreach (explode("\n", $text) as $z) {
        if (strpos($z, 'GARDENA_VENTIL;') !== 0) { continue; }
        foreach (array_slice(explode(';', trim($z)), 1) as $t) {
            $kv = explode('=', $t, 2);
            if (count($kv) === 2 && preg_match('/^[A-Z_]{1,40}$/', $kv[0])) {
                $felder[$kv[0]] = substr(preg_replace('/[^A-Za-z0-9_.:,|\-]/', '_', $kv[1]), 0, 80);
            }
        }
        break;
    }
    if (!$felder) { return array($code, array(), 'KEINE_GARDENA_ANTWORT'); }
    return array($code, $felder, isset($felder['GRUND']) ? $felder['GRUND'] : '');
}

/**
 * Gardena-1: je Zone mit Ausgabeart GARDENA die Zeile "GARDENA-Ventil
 * erreichbar, Token passt" (nur befehl=zustand) und die Zeile
 * "GARDENA-Lauf" aus dem Laufstand des Dienstes (ventil_lauf.json).
 */
function bw_gardena_zeilen($cfg)
{
    $zeilen = array();
    $f = bw_t('TEST.F_GARDENA');
    $gz = array();
    foreach (bw_zonen() as $z) {
        if (is_array($z) && isset($z['ausgabe']) && $z['ausgabe'] === 'gardena') { $gz[] = $z; }
    }
    if (empty($cfg['gardena_ein'])) {
        $zeilen[] = bw_pruefzeile(-1, $f, $gz ? sprintf(bw_t('TEST.A_GV_AUS_ZONEN'), count($gz))
                                              : bw_t('TEST.A_GV_AUS'));
        return $zeilen;
    }
    if (!$gz) {
        $zeilen[] = bw_pruefzeile(-1, $f, bw_t('TEST.A_GV_KEINE_ZONE'));
    }
    foreach ($gz as $z) {
        $ventil = isset($z['gardena_ventil']) ? (string) $z['gardena_ventil'] : '';
        $wer = sprintf(bw_t('TEST.F_GV_ZONE'), bw_e(isset($z['name']) ? $z['name'] : ''), bw_e($ventil));
        list($code, $fe, $grund) = bw_gardena_zustand($cfg, $ventil);
        $alt = isset($fe['ALTER']) ? $fe['ALTER'] : '-';
        if ($code === 200 && isset($fe['OK']) && ($fe['OK'] === '1' || $grund === 'VERALTET')) {
            $text = sprintf(bw_t('TEST.A_GV_OK'), bw_e(isset($fe['OFFEN']) ? $fe['OFFEN'] : '-'),
                bw_e($alt), bw_e(isset($fe['LETZTER_BEFEHL']) ? $fe['LETZTER_BEFEHL'] : '-'));
            if ($grund === 'VERALTET') { $text .= ' ' . bw_t('TEST.A_GV_VERALTET'); }
            $zeilen[] = bw_pruefzeile(1, $f . ' &ndash; ' . $wer, $text);
            continue;
        }
        if ($grund === 'KEIN_CURL') {
            $zeilen[] = bw_pruefzeile(-1, $f . ' &ndash; ' . $wer, bw_t('TEST.A_GV_KEIN_CURL'));
            continue;
        }
        if ($grund === 'TOKEN_FEHLT') {
            $text = bw_t('TEST.A_GV_KEIN_TOKEN');
        } elseif ($grund === 'ORDNER_UNGUELTIG' || $grund === 'VENTIL_UNGUELTIG') {
            $text = sprintf(bw_t('TEST.A_GV_EINGABE'), bw_e($grund));
        } elseif ($code === 0) {
            $text = sprintf(bw_t('TEST.A_GV_KEINE_ANTWORT'), bw_e($grund));
        } elseif ($grund === 'KEINE_GARDENA_ANTWORT') {
            $text = sprintf(bw_t('TEST.A_GV_KEIN_PLUGIN'), (int) $code);
        } else {
            $zusatz = '';
            foreach (array('ANZAHL', 'BIS', 'GRENZE') as $k) {
                if (isset($fe[$k])) { $zusatz .= ';' . $k . '=' . $fe[$k]; }
            }
            $text = sprintf(bw_t('TEST.A_GV_FEHLER'), (int) $code, bw_e($grund . $zusatz));
        }
        $zeilen[] = bw_pruefzeile(0, $f . ' &ndash; ' . $wer, $text . ' ' . bw_t('TEST.A_GV_RUECKFALL'));
    }
    $zeilen[] = bw_gardena_lauf_zeile();
    return $zeilen;
}

/** Gardena-1: was der Dienst in der letzten Nacht mit den GARDENA-Ventilen
 *  getan hat (ventil_lauf.json) - nie gegossen gilt nie als erledigt. */
function bw_gardena_lauf_zeile()
{
    $f = bw_t('TEST.F_GV_LAUF');
    $d = bw_json_lesen(bw_paths()['datadir'] . '/ventil_lauf.json');
    $w = (isset($d['wartet']) && is_array($d['wartet']) && isset($d['wartet']['nacht'])) ? $d['wartet'] : null;
    if ($w !== null && (!isset($d['nacht']) || strcmp((string) $w['nacht'], (string) $d['nacht']) > 0)) {
        /* Die Nacht laeuft, aber der Plan galt bisher nicht: nichts geoeffnet. */
        return bw_pruefzeile(0, $f, sprintf(bw_t('TEST.A_GV_LAUF_WARTET'),
            bw_e(str_replace('T', ' ', (string) $w['nacht'])),
            bw_e(isset($w['grund']) ? (string) $w['grund'] : '')));
    }
    if (!isset($d['nacht']) || !is_string($d['nacht'])) {
        return bw_pruefzeile(-1, $f, bw_t('TEST.A_GV_LAUF_NIE'));
    }
    $n = array('geplant' => 0, 'offen' => 0, 'fertig' => 0, 'fehler' => 0, 'verpasst' => 0,
               'ausgelassen' => 0, 'abgebrochen' => 0);
    $mm = 0.0;
    $letzt = '';
    $sperre = 0;
    foreach ((isset($d['schritte']) && is_array($d['schritte'])) ? $d['schritte'] : array() as $s) {
        if (!is_array($s) || !empty($s['alt']) || !isset($s['stand']) || !isset($n[$s['stand']])) { continue; }
        $n[$s['stand']]++;
        if (isset($s['gebucht']) && (int) $s['gebucht'] === 1 && isset($s['mm'])) { $mm += (float) $s['mm']; }
        $g = isset($s['grund']) ? (string) $s['grund'] : '';
        if (in_array($s['stand'], array('fehler', 'verpasst', 'ausgelassen', 'abgebrochen'), true)) {
            if (strpos($g, 'Sperre') === 0) { $sperre++; continue; }
            $t = (isset($s['oeffnen']['text']) && $s['stand'] === 'fehler') ? (string) $s['oeffnen']['text'] : $g;
            $letzt = sprintf('%s: %s', isset($s['name']) ? (string) $s['name'] : '?', $t);
        }
    }
    $wann = str_replace('T', ' ', $d['nacht']);
    $schlecht = $n['fehler'] + $n['verpasst'] + $n['ausgelassen'] + $n['abgebrochen'] - $sperre;
    if ($schlecht > 0) {
        return bw_pruefzeile(0, $f, sprintf(bw_t('TEST.A_GV_LAUF_FEHLER'), bw_e($wann), $n['fertig'],
            $schlecht, bw_e($letzt), $mm));
    }
    if ($n['geplant'] + $n['offen'] > 0) {
        return bw_pruefzeile(-1, $f, sprintf(bw_t('TEST.A_GV_LAUF_PLAN'), bw_e($wann), $n['fertig'],
            $n['offen'], $n['geplant']));
    }
    return bw_pruefzeile(1, $f, sprintf(bw_t('TEST.A_GV_LAUF_OK'), bw_e($wann), $n['fertig'], $mm, $sperre));
}

/**
 * Nr. 36 b (Stufe 2): die Zeile "Sprachausgabe" - eingestellte Ausgabeart und
 * letzte Ansage (ansage_pruefzeile(); Alexa-NG und Chromecast werden mit
 * selftest=1 gefragt, dort wird nichts gesprochen; der Music Server nie), dazu
 * die eingeschalteten Anlaesse und ob der Dienst die Bruecke rufen kann.
 * Laeuft nur bei offenem Reiter Test (bw_pruefungen()).
 */
function bw_ansage_zeile($cfg)
{
    $tts = bw_tts($cfg);
    list($st, $text) = ansage_pruefzeile(bw_ansage_pruefblock($cfg), true, bw_ansage_k());
    if ($tts['mode'] !== 'aus') {
        $an = array();
        foreach (bw_ansage_anlaesse() as $bw_ak => $bw_as) {
            if (!empty($cfg[$bw_ak])) { $an[] = bw_t('TEST.A_ANSAGE_' . $bw_as); }
        }
        if ($an) {
            $text .= ' ' . sprintf(bw_t('TEST.A_ANSAGE_ANLAESSE'), bw_e(implode(', ', $an)));
        } else {
            $text .= ' ' . bw_t('TEST.A_ANSAGE_KEIN_ANLASS');
            if ($st === 1) { $st = -1; }
        }
        if (!is_file(bw_paths()['bindir'] . '/bw_ansage.php')) {
            $text .= ' ' . bw_t('TEST.A_ANSAGE_KEINE_BRUECKE');
            $st = 0;
        } else {
            $php_da = false;
            foreach (array('/usr/bin/php', '/usr/local/bin/php') as $pk) {
                if (is_file($pk)) { $php_da = true; break; }
            }
            if (!$php_da) {
                $text .= ' ' . bw_t('TEST.A_ANSAGE_KEIN_PHP');
                if ($st === 1) { $st = -1; }
            }
        }
    }
    return bw_pruefzeile($st === 1 ? 1 : ($st === 0 ? 0 : -1), bw_t('TEST.F_ANSAGE'), $text);
}

function bw_pruefungen()
{
    $zeilen = array();
    $cfg = bw_config();
    $a = bw_abbild();

    /* Die erste Zeile ist der echte Aufruf - sie steht VOR allem anderen,
     * weil sie die Frage beantwortet, von der alle uebrigen abhaengen. */
    list($bw_ep, $bw_epinfo, $bw_epurl) = bw_endpunkt_probe();
    if ($bw_ep === 1) {
        $zeilen[] = bw_pruefzeile(1, bw_t('TEST.F_ENDPUNKT'), bw_t('TEST.A_ENDPUNKT_OK'));
    } elseif ($bw_ep === -1) {
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_ENDPUNKT'), bw_t('TEST.A_ENDPUNKT_STUMM'));
    } elseif ($bw_epinfo === 'KEIN_TOKEN') {
        $zeilen[] = bw_pruefzeile(0, bw_t('TEST.F_ENDPUNKT'), bw_t('TEST.A_ENDPUNKT_KEIN_TOKEN'));
    } else {
        $zeilen[] = bw_pruefzeile(0, bw_t('TEST.F_ENDPUNKT'),
            sprintf(bw_t('TEST.A_ENDPUNKT_FEHL'), bw_e($bw_epinfo)));
    }

    /* Pflichtzeile des Hausstandards: in welchem Zustand war die
     * Konfiguration, als sie zum ersten Mal in diesem Aufruf gelesen
     * wurde? bw_config() haelt den ZUERST festgestellten Zustand fest -
     * ohne das faende diese Zeile immer eine heile Datei, weil die
     * Selbstheilung lange vorher gelaufen ist. */
    $kz = bw_config_zustand();
    if (strpos($kz, 'kaputt') !== false) {
        /* Beide Schluessel woertlich, nicht zusammengesetzt: der
         * Schluesselpruefer sieht nur literale bw_t('KEY')-Aufrufe, und ein
         * fehlender Schluessel stuende sonst als Name auf dem Schirm. */
        $zeilen[] = strpos($kz, 'zweitschrift') !== false
            ? bw_pruefzeile(0, bw_t('TEST.F_KONFIG'), bw_t('TEST.A_KONFIG_KAPUTT_GEHEILT'))
            : bw_pruefzeile(0, bw_t('TEST.F_KONFIG'), bw_t('TEST.A_KONFIG_KAPUTT'));
    } elseif (strpos($kz, 'zweitschrift') !== false) {
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_KONFIG'),
                                  bw_t('TEST.A_KONFIG_ZWEITSCHRIFT'));
    } elseif ($kz === 'fehlt' || $kz === 'leer') {
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_KONFIG'),
                                  bw_t('TEST.A_KONFIG_LEER'));
    } elseif ($kz === 'neu') {
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_KONFIG'),
                                  bw_t('TEST.A_KONFIG_NEU'));
    } else {
        $zeilen[] = bw_pruefzeile(1, bw_t('TEST.F_KONFIG'),
                                  bw_t('TEST.A_KONFIG_OK'));
    }

    $pid = bw_dienst_pid();
    /* O8 (Durchgang 30.09.2026): mehr als ein Dienst ist ein Kreuz mit
     * allen Nummern. Bis 0.9.34 stand nur eine da, gruen. */
    $bw_pids = bw_dienst_pids();
    if (count($bw_pids) > 1) {
        $zeilen[] = bw_pruefzeile(0, bw_t('TEST.F_DIENST'),
            bw_e(sprintf(bw_t('TEST.A_DIENST_MEHRERE'), count($bw_pids), implode(', ', $bw_pids))));
    } elseif ($pid > 0) {
        $zeilen[] = bw_pruefzeile(1, bw_t('TEST.F_DIENST'),
            bw_e(bw_t('TEST.A_DIENST_LAEUFT')) . ' ' . (int) $pid);
    } elseif (bw_dienst_soll()) {
        $zeilen[] = bw_pruefzeile(0, bw_t('TEST.F_DIENST'), bw_t('TEST.A_DIENST_SOLL_TOT'));
    } else {
        /* Punkt, kein Kreuz: der Dienst steht, WEIL ihn jemand angehalten
         * hat. Die Unterscheidung stand schon da, nur das Zeichen folgte
         * ihr nicht. */
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_DIENST'), bw_t('TEST.A_DIENST_GESTOPPT'));
    }

    /* O7 (Durchgang 30.09.2026): Pflichtzeile "Steht der Cron-Eintrag?"
     * nach Regeln/04 (Raumklima 0.11.8): an ALLEN Takten suchen. Ohne
     * Eintrag laeuft ein abgestuerzter Dienst nie wieder an - das ist ein
     * Kreuz (CRON_FEHLT), kein Strich. Ausserhalb einer Installation
     * (Archiv) ein Punkt. */
    $bw_pp = bw_paths();
    if ($bw_pp['home'] === '') {
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_CRON'), bw_t('TEST.A_CRON_ARCHIV'));
    } else {
        $bw_ct = glob($bw_pp['home'] . '/system/cron/cron.*min/' . $bw_pp['plugin']) ?: array();
        $bw_cd = array_values(array_filter($bw_ct, 'is_file'));
        if (!$bw_ct) {
            $zeilen[] = bw_pruefzeile(0, bw_t('TEST.F_CRON'), bw_t('TEST.A_CRON_FEHLT'));
        } elseif (!$bw_cd) {
            $zeilen[] = bw_pruefzeile(0, bw_t('TEST.F_CRON'),
                sprintf(bw_t('TEST.A_CRON_KEINE_DATEI'), bw_e(implode(', ', $bw_ct))));
        } elseif (count($bw_ct) > 1) {
            $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_CRON'),
                sprintf(bw_t('TEST.A_CRON_MEHRERE'), bw_e(implode(', ', $bw_ct))));
        } else {
            $zeilen[] = bw_pruefzeile(1, bw_t('TEST.F_CRON'),
                sprintf(bw_t('TEST.A_CRON_OK'), bw_e($bw_cd[0])));
        }
    }

    /* Die Marke "Aktualisierung laeuft". Zu jeder Regel gehoert das
     * Werkzeug, das sie findet (Hausregeln 6). Erreichbar ist dieser Reiter
     * nur, solange sie NICHT gilt - die Seite haelt sonst schon am Eingang
     * an (index.php). Uebrig bleibt der Fall "liegt noch da, gilt aber
     * nicht mehr": eine abgebrochene Installation. */
    list($bw_mk_liegt, $bw_mk_gilt) = bw_upgrade_marke();
    if (!$bw_mk_liegt) {
        $zeilen[] = bw_pruefzeile(1, bw_t('TEST.F_UPGRADE_MARKE'), bw_t('TEST.A_UPGRADE_KEINE'));
    } else {
        $zeilen[] = bw_pruefzeile(0, bw_t('TEST.F_UPGRADE_MARKE'),
            sprintf(bw_t('TEST.A_UPGRADE_ALT'),
                bw_e(bw_paths()['plugin'] . '.upgrade_laeuft')));
    }

    $hat_ort = abs((float) $cfg['breite']) > 0.001 || abs((float) $cfg['laenge']) > 0.001;
    $zeilen[] = bw_pruefzeile($hat_ort ? 1 : 0, bw_t('TEST.F_STANDORT'),
        $hat_ort ? sprintf('%.4f, %.4f &mdash; %d m', (float) $cfg['breite'],
                           (float) $cfg['laenge'], (int) $cfg['hoehe'])
                 : bw_t('TEST.A_KEIN_STANDORT'));

    $zl = bw_zonen();
    if (!$zl) {
        $zeilen[] = bw_pruefzeile(0, bw_t('TEST.F_ZONEN'), bw_t('TEST.A_KEINE_ZONEN'));
    } else {
        $imz = 0;
        foreach ($zl as $z) { if (!empty($z['im_zyklus'])) { $imz++; } }
        $zeilen[] = bw_pruefzeile(1, bw_t('TEST.F_ZONEN'),
            sprintf(bw_t('TEST.A_ZONEN'), count($zl), $imz));
    }

    // Die Becherprobe ist der Unterschied zwischen einer Zahl und einer
    // Behauptung. Deshalb steht sie hier als eigene Zeile.
    // "Ja, bei allen Zonen im Zyklus" bei NULL Zonen ist wahr und wertlos.
    //
    // Am Gerät gemeldet: die Zeile stand auf gruen, waehrend die Zeile
    // darueber "Keine Zonen" meldete. Eine Prüfung, die eine leere Menge
    // bestaetigt, beruhigt genau dort, wo jemand hinsieht, weil etwas fehlt -
    // REGELN_1, Abschnitt 12.
    $imz = 0;
    foreach (bw_zonen() as $z) { if (!empty($z['im_zyklus'])) { $imz++; } }
    $ung = bw_ungemessen();
    if ($imz === 0) {
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_BECHER'), bw_t('TEST.A_BECHER_KEINE_ZONEN'));
    } else {
        $zeilen[] = bw_pruefzeile($ung === 0 ? 1 : -1, bw_t('TEST.F_BECHER'),
            $ung === 0 ? sprintf(bw_t('TEST.A_BECHER_OK'), $imz)
                       : sprintf(bw_t('TEST.A_BECHER_FEHLT'), $ung));
    }

    // Woher kamen die Messwerte?
    $h = isset($a['herkunft']) && is_array($a['herkunft']) ? $a['herkunft'] : array();
    $station = 0; $online = 0; $keine = 0;
    foreach ($h as $w) {
        if ($w === 'station') { $station++; }
        elseif ($w === 'open-meteo') { $online++; }
        else { $keine++; }
    }
    if (!$h) {
        $zeilen[] = bw_pruefzeile(0, bw_t('TEST.F_MESSWERTE'), bw_t('TEST.A_KEINE_MESSWERTE'));
    } else {
        // Wer eine Station eingerichtet hat und NULL Werte von ihr bekommt,
        // hat ein Problem - auch wenn Open-Meteo einspringt. Bis 0.9.7 war
        // das ein Haken, weil irgendeine Quelle geliefert hatte.
        $bw_qf = bw_quellen();
        $eingerichtet = 0;
        foreach ((isset($bw_qf['felder']) && is_array($bw_qf['felder']) ? $bw_qf['felder'] : array()) as $bw_ff) {
            if (!empty($bw_ff['weg'])) { $eingerichtet++; }
        }
        if ($eingerichtet > 0 && $station === 0) {
            $zeilen[] = bw_pruefzeile(0, bw_t('TEST.F_MESSWERTE'),
                sprintf(bw_t('TEST.A_MESSWERTE_STUMM'), $eingerichtet, $online));
        } else {
            $zeilen[] = bw_pruefzeile($station + $online > 0 ? 1 : 0, bw_t('TEST.F_MESSWERTE'),
                sprintf(bw_t('TEST.A_MESSWERTE'), $station, $online, $keine));
        }
    }

    if (isset($a['et0']) && $a['et0'] !== null) {
        $g = (string) (isset($a['et0_guete']) ? $a['et0_guete'] : '');
        $gt = bw_t('GUETE.' . strtoupper($g));
        // Eine Verdunstung aus einem einzigen Messpunkt ist keine
        // Tagesverdunstung. Am 18.08.2026 um 21:20 kamen so 0,39 mm heraus,
        // gekennzeichnet als "gemessen", an einem Tag mit rund 3,8 mm.
        if (!empty($a['et0_verworfen'])) {
            $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_ET0'),
                sprintf(bw_t('TEST.A_ET0_VERWORFEN'), (float) $a['et0'],
                        bw_e((string) $a['et0_verworfen'])));
        } elseif ($g === 'momentaufnahme') {
            $zeilen[] = bw_pruefzeile(0, bw_t('TEST.F_ET0'),
                sprintf(bw_t('TEST.A_ET0_MOMENT'), (float) $a['et0'],
                        (float) (isset($a['et0_abdeckung_h']) ? $a['et0_abdeckung_h'] : 0)));
        } else {
        $zeilen[] = bw_pruefzeile($g === 'gemessen' ? 1 : -1, bw_t('TEST.F_ET0'),
            sprintf(bw_t('TEST.A_ET0'), (float) $a['et0'], $gt));
        }
    } else {
        $zeilen[] = bw_pruefzeile(0, bw_t('TEST.F_ET0'),
            bw_e((string) (isset($a['et0_fehler']) ? $a['et0_fehler'] : '')) ?: bw_t('TEST.A_KEIN_ET0'));
    }

    $alter = bw_alter();
    if ($alter < 0) {
        $zeilen[] = bw_pruefzeile(0, bw_t('TEST.F_ALTER'), bw_t('TEST.A_NIE_GERECHNET'));
    } else {
        // O13 (Durchgang 30.09.2026): dieselbe Grenze wie OK am Endpunkt,
        // 3 x max(600, takt) (Entscheidung Nr. 4). Bis 0.9.34 36 Stunden.
        $bw_gr = bw_ok_grenze($cfg);
        $zeilen[] = bw_pruefzeile($alter <= $bw_gr ? 1 : 0, bw_t('TEST.F_ALTER'),
            sprintf(bw_t('TEST.A_ALTER'), (int) round($alter / 60), (int) round($bw_gr / 60)));
    }
    /* b1 (Verbesserungsbau 30.09.2026): Wetterquelle, letzter guter Plan. */
    $zeilen[] = bw_wetterquelle_zeile($cfg, $a);
    /* Wetter-1: Regen aus der Ecowitt-Weiche. */
    $zeilen[] = bw_ecowitt_zeile($cfg, $a);
    /* Gardena-1: GARDENA-Ventile direkt (nur befehl=zustand). */
    $zeilen = array_merge($zeilen, bw_gardena_zeilen($cfg));
    $zeilen[] = bw_ansage_zeile($cfg);               // Nr. 36 b

    $v = bw_verlauf();
    $tage = isset($v['tage']) && is_array($v['tage']) ? count($v['tage']) : 0;
    $zeilen[] = bw_pruefzeile($tage >= 3 ? 1 : -1, bw_t('TEST.F_VERLAUF'),
        sprintf(bw_t('TEST.A_VERLAUF'), $tage));

    $plan = isset($a['plan']) && is_array($a['plan']) ? $a['plan'] : array();
    if ($plan && (int) (isset($plan['zonen_im_zyklus']) ? $plan['zonen_im_zyklus'] : 0) === 0) {
        // "0 Durchlaeufe - der Boden ist feucht genug" ohne eine einzige Zone
        // ist die freundlichste Art, nichts zu sagen.
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_PLAN'), bw_t('TEST.A_PLAN_KEINE_ZONEN'));
    } elseif ($plan) {
        $grund = (string) (isset($plan['grund']) ? $plan['grund'] : '');
        $stand = ($grund === 'anlage_am_limit' || $grund === 'fenster_zu_kurz') ? 0 : 1;
        $zeilen[] = bw_pruefzeile($stand, bw_t('TEST.F_PLAN'),
            sprintf(bw_t('TEST.A_PLAN'), (int) $plan['durchlaeufe'],
                    (int) $plan['noetige_durchlaeufe'], (int) $plan['moegliche_durchlaeufe'])
            . ($grund !== '' ? ' &mdash; ' . bw_t('GRUND.' . strtoupper($grund)) : ''));
    } else {
        /* Ohne Abbild gab es bis 0.9.18 GAR KEINE Zeile - eine
         * verschwundene Zeile ist schlimmer als ein Punkt, weil sie nicht
         * einmal zum Nachfragen einlaedt. */
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_PLAN'), bw_t('TEST.A_NIE_GERECHNET'));
    }

    /* ---- neu in 0.9.7 ---- */

    // Sperren: der Zustand gehoert sichtbar auf die Seite, sonst sucht
    // jemand nach einem Defekt, waehrend das Plugin absichtlich nicht giesst.
    $sp = isset($a['sperre']) && is_array($a['sperre']) ? $a['sperre'] : array();
    $an = array();
    foreach (array('frost_ein' => 'GRUND.SPERRE_FROST', 'wind_ein' => 'GRUND.SPERRE_WIND',
                   'regen_ein' => 'GRUND.SPERRE_REGEN') as $sk => $st) {
        if (!empty($cfg[$sk])) { $an[] = bw_t($st); }
    }
    if (!$an) {
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_SPERREN'), bw_t('TEST.A_SPERREN_AUS'));
    } elseif (!empty($sp['aktiv'])) {
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_SPERREN'),
            sprintf(bw_t('TEST.A_SPERRE_AKTIV'), bw_t('GRUND.' . strtoupper((string) $sp['grund']))));
    } else {
        $zeilen[] = bw_pruefzeile(1, bw_t('TEST.F_SPERREN'),
            sprintf(bw_t('TEST.A_SPERREN_AN'), bw_e(implode(', ', $an))));
    }

    // Rueckmeldung der ausgebrachten Menge - die Voraussetzung dafuer, dass
    // die Bilanz ueberhaupt stimmen kann.
    /* Gruppe 2 / MQTT (0.9.44; Entwurf bw 3.3): zwei Wege. Eine Zone meldet zurueck, wenn sie ein altes
     * Rueckmeldethema traegt (giess_thema, weiter angenommen) ODER ueber die Befehlsbruecke in den letzten
     * 48 Stunden etwas kam (rueckmeldung.json). Kam ueber den alten Weg in den letzten 7 Tagen noch etwas, sagt eine
     * eigene Zeile, dass Loxone auf die Befehlsbruecke umzustellen ist (Merker des Dienstes, rueckmeldung_altweg.json). */
    $bw_rm = bw_rueckmeldung_lesen();
    $bw_aw = bw_rueckmeldung_altweg();
    $mit = 0; $ohne = array(); $imz = 0; $bw_alt = array();
    foreach (bw_zonen() as $z) {
        if (empty($z['im_zyklus'])) { continue; }
        $imz++;
        $bw_s = isset($z['schluessel']) ? (string) $z['schluessel'] : '';
        $bw_neu = isset($bw_rm[$bw_s]['ts']) && time() - (int) $bw_rm[$bw_s]['ts'] <= 172800;
        if (!empty($z['giess_thema']) || $bw_neu) { $mit++; } else { $ohne[] = (string) $z['name']; }
        if (isset($bw_aw[$bw_s]) && time() - (int) $bw_aw[$bw_s] <= 604800) {
            $bw_alt[] = (string) $z['name'] . ' (' . (isset($z['giess_thema']) ? (string) $z['giess_thema'] : '') . ')';
        }
    }
    if ($imz === 0) {
        /* Keine Zone im Zyklus heisst nicht 'der Rueckkanal fehlt',
         * sondern 'es gibt nichts zu melden'. Bis 0.9.18 stand hier ein
         * Kreuz samt Schadensbeschreibung auf einer Anlage, an der nichts
         * kaputt ist - dieselbe Falle, die die Becherproben-Zeile darueber
         * ausdruecklich vermeidet. */
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_RUECKKANAL'),
                                  bw_t('TEST.A_RUECKKANAL_KEINE_ZONEN'));
    } elseif ($mit === 0) {
        $zeilen[] = bw_pruefzeile(0, bw_t('TEST.F_RUECKKANAL'), bw_t('TEST.A_RUECKKANAL_KEINER'));
    } elseif ($ohne) {
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_RUECKKANAL'),
            sprintf(bw_t('TEST.A_RUECKKANAL_TEILS'), $mit, bw_e(implode(', ', $ohne))));
    } else {
        $zeilen[] = bw_pruefzeile(1, bw_t('TEST.F_RUECKKANAL'),
            sprintf(bw_t('TEST.A_RUECKKANAL_OK'), $mit));
    }
    if ($bw_alt) {
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_RUECKKANAL'),
            sprintf(bw_t('TEST.A_RUECKKANAL_ALTWEG'), bw_e(implode(', ', $bw_alt))));
    }

    // Luecken im Verlauf.
    /* Unter zwei Tagen kann bw_verlauf_luecken() nichts finden und gibt 0
     * zurueck - bis 0.9.18 wurde daraus der Haken 'Der Verlauf ist
     * lueckenlos'. 0 von 0 ist kein Haken. */
    if ($tage < 2) {
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_LUECKEN'),
                                  bw_t('TEST.A_LUECKEN_ZU_KURZ'));
    } else {
        $lk = bw_verlauf_luecken();
        $zeilen[] = bw_pruefzeile($lk === 0 ? 1 : ($cfg['luecken_fuellen'] ? -1 : 0),
            bw_t('TEST.F_LUECKEN'),
            $lk === 0 ? bw_t('TEST.A_LUECKEN_KEINE')
                      : sprintf(bw_t('TEST.A_LUECKEN'), (int) $lk));
    }

    // Abdeckung der Tagesreihe: aus vier Stunden Strahlung wird kein
    // Tagesmittel, und aus einem Momentanwert kein Tmin.
    $ab = isset($a['abdeckung']) && is_array($a['abdeckung']) ? $a['abdeckung'] : array();
    if (!$ab) {
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_ABDECKUNG'), bw_t('TEST.A_ABDECKUNG_KEINE'));
    } else {
        $st = max(0, (float) (isset($ab['tmin']) ? $ab['tmin'] : 0));
        $zeilen[] = bw_pruefzeile($st >= 18 ? 1 : -1, bw_t('TEST.F_ABDECKUNG'),
            sprintf(bw_t('TEST.A_ABDECKUNG'), $st));
    }

    // Der Nachtplan.
    $fest = isset($a['nachtplan']) && is_array($a['nachtplan']) ? $a['nachtplan'] : array();
    if (empty($cfg['plan_festhalten'])) {
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_NACHTPLAN'), bw_t('TEST.A_NACHTPLAN_AUS'));
    } elseif ($fest) {
        $zeilen[] = bw_pruefzeile(1, bw_t('TEST.F_NACHTPLAN'),
            sprintf(bw_t('TEST.A_NACHTPLAN'), bw_e((string) $fest['tag']),
                    (int) $fest['durchlaeufe'], bw_e((string) $fest['zeit'])));
    } else {
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_NACHTPLAN'),
            sprintf(bw_t('TEST.A_NACHTPLAN_OFFEN'), bw_e((string) $cfg['rechenzeit'])));
    }

    // Koennen Meldungen ueberhaupt abgelegt werden? Geprueft wird die
    // AUFRUFFORM, nicht der Name - ein Kommentar ist kein Beleg.
    if (empty($cfg['melden_ein'])) {
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_MELDEN'), bw_t('TEST.A_MELDEN_AUS'));
    } else {
        $sdk = bw_paths()['home'] . '/libs/phplib/loxberry_log.php';
        $da = is_file($sdk);
        $bruecke = is_file(bw_paths()['bindir'] . '/bw_notify.php');
        /* Geprueft wird die AUFRUFFORM, und jetzt auch wirklich: steht
         * notify_ext in der Bibliothek, ruft die Bruecke sie, und gibt es
         * ueberhaupt ein php-Programm? Der Dienst ruft die Bruecke ueber
         * subprocess.run([php, ...]) - ohne php-cli kommt nie eine Meldung
         * an, und die Zeile war trotzdem gruen. */
        $sdk_hat = $da && strpos((string) @file_get_contents($sdk),
                                 'function notify_ext') !== false;
        $br_ruft = $bruecke && strpos((string) @file_get_contents(
            bw_paths()['bindir'] . '/bw_notify.php'), 'notify_ext(') !== false;
        $php_da = false;
        foreach (array('/usr/bin/php', '/usr/local/bin/php') as $pk) {
            if (is_file($pk)) { $php_da = true; break; }
        }
        $zeilen[] = bw_pruefzeile($sdk_hat && $br_ruft && $php_da ? 1 : 0,
                                  bw_t('TEST.F_MELDEN'),
            $da && $bruecke ? bw_t('TEST.A_MELDEN_OK')
                            : sprintf(bw_t('TEST.A_MELDEN_FEHLT'), bw_e($sdk)));
    }

    // Zwei Vorgabelisten, die auseinanderlaufen koennen: PHP und Python.
    $vp_werte = bw_vorgaben_python();
    $vp = array_keys($vp_werte);
    if (!$vp) {
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_VORGABEN'), bw_t('TEST.A_VORGABEN_UNLESBAR'));
    } else {
        $php = array_keys(bw_vorgaben());
        $nur_py = array_values(array_diff($vp, $php));
        $nur_php = array_values(array_diff($php, $vp));
        /* Bis 0.9.18 wurden nur die NAMEN verglichen, waehrend Frage und
         * Antwort von Vorgabewerten sprachen: 'zonendauer_s' = 240 hier
         * und 300 dort waere gruen durchgegangen - genau der Schaden, den
         * der Kommentar an bw_vorgaben() beschreibt. */
        $wert_ab = array();
        foreach (bw_vorgaben() as $vk => $vv) {
            if (!array_key_exists($vk, $vp_werte)) { continue; }
            /* Nr. 36 b: der Block tts (Sprachausgabe) ist ein Verzeichnis; seine Vorgaben
             * stehen nur in ansage_vorgaben(), der Dienst fuehrt nur den Namen. Verglichen
             * wird hier der Name (oben), nicht der Wert. */
            if (is_array($vv)) { continue; }
            $py = $vp_werte[$vk];
            $gleich = (is_int($vv) || is_float($vv))
                ? (is_numeric($py) && abs((float) $py - (float) $vv) < 1e-9)
                : ((string) $py === (string) $vv);
            if (!$gleich) {
                $wert_ab[] = $vk . ' (' . $vv . ' / ' . $py . ')';
            }
        }
        $zeilen[] = bw_pruefzeile(!$nur_py && !$nur_php && !$wert_ab ? 1 : 0, bw_t('TEST.F_VORGABEN'),
            $wert_ab
                ? sprintf(bw_t('TEST.A_VORGABEN_WERT'),
                          bw_e(implode('; ', $wert_ab)))
                : (!$nur_py && !$nur_php
                    ? sprintf(bw_t('TEST.A_VORGABEN_OK'), count($php))
                    : sprintf(bw_t('TEST.A_VORGABEN_FEHL'),
                              bw_e(implode(', ', $nur_py)),
                              bw_e(implode(', ', $nur_php)))));
    }

    // 0.9.57: nennt das Vervollstaendigen beim Dienststart Unbekanntes und laesst es stehen? (an einer Probedatei)
    list($bw_vst, $bw_vtx) = bw_vervollstaendigen_probe();
    $zeilen[] = bw_pruefzeile($bw_vst, bw_t('TEST.F_ERG_FREMD'), $bw_vtx);

    // Zwei Retain-Tabellen, die auseinanderlaufen koennen: der Dienst
    // entscheidet, was zurueckbehalten wird, die Oberflaeche sagt es an.
    // Bis 0.9.26 sagte die Spalte bei 'sperrgrund' "ja", waehrend das Thema
    // im Broker fehlte. Verglichen wird in beide Richtungen und je Ebene.
    $rp = bw_retain_python();
    if ($rp === null) {
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_RETAIN'), bw_t('TEST.A_RETAIN_UNLESBAR'));
    } else {
        $rt = bw_retain_tabelle();
        $nur_dienst = array();
        $nur_seite = array();
        foreach (array('global' => '', 'zone' => '&lt;zone&gt;/') as $k => $vor) {
            foreach (array_diff($rp[$k], $rt[$k]) as $n) { $nur_dienst[] = $vor . bw_e($n); }
            foreach (array_diff($rt[$k], $rp[$k]) as $n) { $nur_seite[] = $vor . bw_e($n); }
        }
        if (!$nur_dienst && !$nur_seite) {
            $zeilen[] = bw_pruefzeile(1, bw_t('TEST.F_RETAIN'),
                sprintf(bw_t('TEST.A_RETAIN_OK'), count($rp['global']), count($rp['zone'])));
        } else {
            $zeilen[] = bw_pruefzeile(0, bw_t('TEST.F_RETAIN'),
                sprintf(bw_t('TEST.A_RETAIN_FEHL'),
                        $nur_dienst ? implode(', ', $nur_dienst) : '&mdash;',
                        $nur_seite ? implode(', ', $nur_seite) : '&mdash;'));
        }
    }

    // Jeder Grund, den der Plan erzeugen kann, braucht seinen Satz. Bis
    // 0.9.6 fehlten drei von sechs in BEIDEN Sprachdateien - im Reiter Test
    // stand dann buchstaeblich "GRUND.RATE_FEHLT".
    /* Die Gruende werden AUS giessplan.py gelesen, nicht hier abgeschrieben.
     * Eine Liste im Pruefcode beantwortet die Frage 'welche Gruende kann
     * der Plan erzeugen?' nicht - sie beantwortet 'welche kannte ich, als
     * ich sie tippte'. Bekommt giessplan.py einen zehnten Grund, meldete
     * die Zeile weiter gruen 'alle 9 haben ihren Satz', und im Reiter
     * stuende buchstaeblich der Schluesselname. */
    $gp = (string) @file_get_contents(bw_paths()['bindir'] . '/giessplan.py');
    $gruende = array();
    if ($gp !== '') {
        preg_match_all('/"grund":\s*"([a-z_]+)"/', $gp, $mg);
        preg_match_all('/grund\s*=\s*"([a-z_]+)"/', $gp, $mg2);
        preg_match_all('/"sperre_"\s*\+\s*([a-z_]+)/', $gp, $mg3);
        $gruende = array_unique(array_merge($mg[1], $mg2[1]));
        if ($mg3[0]) {
            $gruende = array_merge($gruende,
                array('sperre_frost', 'sperre_wind', 'sperre_regen'));
        }
        $gruende = array_values(array_unique($gruende));
    }
    if (!$gruende) {
        /* Nichts gelesen heisst nicht 'alles in Ordnung'. */
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_GRUENDE'),
                                  bw_t('TEST.A_GRUENDE_UNLESBAR'));
    } else {
    /* Dazu die Guetestufen: dieselbe Fehlerklasse, nur eine Tabelle
     * weiter - ohne Satz stuende 'GUETE.' auf dem Schirm. */
    foreach (array('gemessen', 'sonnenschein', 'geschaetzt', 'modell',
                   'modellstrahlung', 'keine', 'momentaufnahme') as $gg) {
        $gruende[] = 'guete:' . $gg;
    }
    $fehlend = array();
    foreach ($gruende as $gk) {
        $s = (strpos($gk, 'guete:') === 0)
           ? 'GUETE.' . strtoupper(substr($gk, 6))
           : 'GRUND.' . strtoupper($gk);
        if (bw_t($s) === $s) { $fehlend[] = $s; }
    }
    $zeilen[] = bw_pruefzeile($fehlend ? 0 : 1, bw_t('TEST.F_GRUENDE'),
        $fehlend ? sprintf(bw_t('TEST.A_GRUENDE_FEHLEN'), bw_e(implode(', ', $fehlend)))
                 : sprintf(bw_t('TEST.A_GRUENDE_OK'), count($gruende)));
    }

    list($sb_ok, $sb_satz) = schaubild_pruefzeile(require __DIR__ . '/schaubild_linie.php');
    $zeilen[] = bw_pruefzeile($sb_ok ? 1 : 0, bw_t('SCHAUBILD.PRUEFUNG'), bw_e($sb_satz));

    // Reiter, Bereiche und Positivliste gegeneinander - das prueft
    // hausstandard_pruefen.py nicht mehr, seit die Klassen zusammengesetzt
    // sind. Wer eine Pruefung blind macht, ersetzt sie.
    /* ALLE Dateien der Oberflaeche, nicht nur index.php: sobald ein Reiter
     * aus einer zweiten Datei kaeme, meldete die Zeile still eine zu
     * kleine Zahl - und die Zahl stimmte mit sich selbst ueberein. */
    $oberflaeche = implode("\n", bw_oberflaechendateien());
    preg_match_all('/data-ziel="(tab-[a-z0-9]+)"/', $oberflaeche, $m1);
    preg_match_all('/class="sm-seite[^"]*"[^>]*id="(tab-[a-z0-9]+)"/', $oberflaeche, $m2);
    $liste = array();
    if (preg_match('/\^tab-\(([a-z0-9|]+)\)/', $oberflaeche, $m3)) {
        foreach (explode('|', $m3[1]) as $x) { $liste[] = 'tab-' . $x; }
    }
    $r1 = array_unique($m1[1]); $r2 = array_unique($m2[1]);
    sort($r1); sort($r2); sort($liste);
    if (!$r1 && !$r2 && !$liste) {
        /* Nichts gelesen ist weder Haken noch Kreuz. */
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_REITER'),
                                  bw_t('TEST.A_REITER_UNLESBAR'));
    } elseif ($r1 && $r1 === $r2 && $r1 === $liste) {
        $zeilen[] = bw_pruefzeile(1, bw_t('TEST.F_REITER'),
            sprintf(bw_t('TEST.A_REITER'), count($r1), count($r2), count($liste)));
    } else {
        /* Bei einem Fehlbefund standen bis 0.9.18 ein rotes Kreuz und der
         * Satz 'alle drei stimmen ueberein' nebeneinander - und gemeldet
         * wurden nur Zahlen. Laufen die NAMEN bei gleicher Anzahl
         * auseinander, las man '8, 8, 8' und ein Kreuz. */
        $fehlt = array_merge(array_diff($r1, $r2), array_diff($r1, $liste),
                             array_diff($r2, $r1), array_diff($liste, $r1));
        $zeilen[] = bw_pruefzeile(0, bw_t('TEST.F_REITER'),
            sprintf(bw_t('TEST.A_REITER_FEHL'), count($r1), count($r2),
                    count($liste), bw_e(implode(', ', array_unique($fehlt)))));
    }

    /* Tragen ALLE Formulare das Merkmal gegen fremde Absender? Der
     * Wachposten weist jeden POST ohne Merkmal ab - ein vergessenes
     * bw_fmt() macht einen Knopf dauerhaft funktionslos, und kein
     * Werkzeug der Hauskette findet es. */
    /* O6 (Durchgang 30.09.2026): gezaehlt wird am Quelltext OHNE
     * Kommentare, und jedes Formular fuer sich. Bis 0.9.34 zaehlte
     * substr_count() auch den eigenen Kommentar und das Suchliteral -
     * in einer Mutante ohne Merkmal am Formular "Logdatei leeren" blieb
     * die Zeile gruen (Pruefbericht Oberflaeche, Befund 6). Ohne
     * Tokenizer (Erweiterung fehlt) ist die Zeile ein Punkt, kein Haken. */
    if (!function_exists('token_get_all')) {
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_FORMULARE'),
                                  bw_t('TEST.A_FORMULARE_OHNE_TOKENIZER'));
    } else {
        $formulare = 0; $merkmale = 0; $ohne = array();
        foreach (bw_oberflaechendateien() as $bw_dn => $bw_quelle) {
            list($f1, $m1, $o1) = bw_formulare_zaehlen($bw_quelle);
            $formulare += $f1; $merkmale += $m1;
            foreach ($o1 as $bw_zl) { $ohne[] = $bw_dn . ':' . $bw_zl; }
        }
        if ($formulare === 0) {
            $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_FORMULARE'),
                                      bw_t('TEST.A_FORMULARE_KEINE'));
        } elseif ($ohne) {
            $zeilen[] = bw_pruefzeile(0, bw_t('TEST.F_FORMULARE'),
                sprintf(bw_t('TEST.A_FORMULARE_OHNE'), $formulare, count($ohne),
                        bw_e(implode(', ', $ohne))));
        } else {
            $zeilen[] = bw_pruefzeile(1, bw_t('TEST.F_FORMULARE'),
                sprintf(bw_t('TEST.A_FORMULARE'), $formulare, $merkmale));
        }
    }

    /* Nennt jede Legende genau die Knopffarben ihres Reiters? Das misst
     * hausstandard_pruefen.py an dieser Linie NICHT: es sucht die
     * Legendenpunkte an einer Klasse, die diese Linie nicht schreibt, und
     * die Knoepfe an einer zweiten. Wer eine Pruefung blind macht,
     * ersetzt sie - hier ist der Ersatz. */
    $leg_schief = array();
    $leg_n = 0;
    foreach (bw_oberflaechendateien() as $inhalt) {
        foreach (bw_reiterbereiche($inhalt) as $tab => $bereich) {
            $leg_n++;
            preg_match_all('/<button[^>]*class="[^"]*\bsm-b-([a-z]+)/',
                           $bereich, $mk);
            $knopf = array_unique($mk[1]);
            $leg = array();
            if (preg_match_all('/<div class="sm-legende".*?<\/div>/s',
                               $bereich, $ml)) {
                foreach ($ml[0] as $lb) {
                    preg_match_all('/<span[^>]*class="[^"]*\bsm-b-([a-z]+)/',
                                   $lb, $mm);
                    $leg = array_merge($leg, $mm[1]);
                }
            }
            $leg = array_unique($leg);
            sort($knopf); sort($leg);
            if ($knopf && $knopf !== $leg) { $leg_schief[] = $tab; }
        }
    }
    if ($leg_n === 0) {
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_LEGENDEN'),
                                  bw_t('TEST.A_LEGENDEN_KEINE'));
    } else {
        $zeilen[] = bw_pruefzeile($leg_schief ? 0 : 1, bw_t('TEST.F_LEGENDEN'),
            $leg_schief
                ? sprintf(bw_t('TEST.A_LEGENDEN_FEHL'),
                          bw_e(implode(', ', $leg_schief)))
                : sprintf(bw_t('TEST.A_LEGENDEN_OK'), $leg_n));
    }

    /* Ist jedes Suchmuster eindeutig? Gemessen an der ERZEUGTEN
     * Antwortzeile, nicht am Quelltext: Loxone sucht woertlich und nimmt
     * den ersten Treffer, und seit die Muster aus bw_check() kommen,
     * steht keines mehr als Literal in einer Datei - das Hauswerkzeug
     * kann sie also nicht mehr zaehlen. Diese Zeile misst die Sache
     * statt der Schreibweise. */
    $zeile = bw_statuszeile();
    $felder = array_keys(bw_status_felder());
    if (!$felder || $zeile === '') {
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_MUSTER'),
                                  bw_t('TEST.A_MUSTER_KEINE'));
    } else {
        $doppelt = array();
        foreach ($felder as $f) {
            if (substr_count($zeile, ';' . $f . '=') !== 1) { $doppelt[] = $f; }
        }
        $zeilen[] = bw_pruefzeile($doppelt ? 0 : 1, bw_t('TEST.F_MUSTER'),
            $doppelt
                ? sprintf(bw_t('TEST.A_MUSTER_FEHL'), bw_e(implode(', ', $doppelt)))
                : sprintf(bw_t('TEST.A_MUSTER_OK'), count($felder)));
    }

    /* Ist die erzeugbare Loxone-Vorlage wohlgeformt? Ein kaputter Import
     * faellt sonst erst in Loxone Config auf. */
    /* bw_vorlage() gibt array(Dateiname, XML) zurueck - nicht die
     * Zeichenkette. Beim ersten Anlauf dieser Zeile stand hier $xml =
     * bw_vorlage(), und die Zeile meldete zuverlaessig 'keine Vorlage'.
     * Beim ersten Lauf einer neuen Pruefzeile gilt die Vermutung gegen die
     * Pruefung, nicht gegen den Prueflieferanten. */
    list($xml_name, $xml) = bw_vorlage();
    if (!is_string($xml) || $xml === '') {
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_VORLAGE'),
                                  bw_t('TEST.A_VORLAGE_KEINE'));
    } else {
        $vorher = libxml_use_internal_errors(true);
        $ok = simplexml_load_string($xml) !== false;
        libxml_clear_errors();
        libxml_use_internal_errors($vorher);
        $zeilen[] = bw_pruefzeile($ok ? 1 : 0, bw_t('TEST.F_VORLAGE'),
            $ok ? sprintf(bw_t('TEST.A_VORLAGE_OK'),
                          substr_count($xml, '<VirtualInHttpCmd'))
                : bw_t('TEST.A_VORLAGE_KAPUTT'));
    }

    /* --- Neu in 0.9.22: die drei Stellen, die auseinanderlaufen koennen ---
     *
     * Alle drei messen die AUSGABE, nicht die Absicht: die Datei index.php
     * wird gelesen, nicht das, was sie tun sollte.
     */
    /* bw_oberflaechendateien() gibt 'Dateiname => INHALT' zurueck, nicht
     * Pfade. Beim ersten Anlauf dieser drei Zeilen stand hier ein
     * file_get_contents() auf den Schluessel - beide Zeilen meldeten
     * dauerhaft "nicht feststellbar", und das sieht aus wie eine Pruefung.
     * "Geprueft und in Ordnung" und "konnte nicht pruefen" sind zwei
     * verschiedene Ausgaenge. */
    $bw_dateien = bw_oberflaechendateien();
    $bw_ip = isset($bw_dateien['index.php']) ? (string) $bw_dateien['index.php'] : '';

    /* (1) Themenliste des Reiters MQTT gegen den Sendecode.
     *
     * Die Tabelle im Reiter MQTT ist die Anleitung; sie sagt dem Anwender,
     * welche Themen es gibt. Nichts hielt sie bis 0.9.21 gegen
     * bin/bewaesserung_dienst.py. Heute stimmt sie - es fehlte der
     * Waechter, der es beim naechsten neuen Thema merkt. */
    $bw_py = '';
    $bw_pyd = bw_paths()['bindir'] . '/bewaesserung_dienst.py';
    if (is_file($bw_pyd)) { $bw_py = (string) @file_get_contents($bw_pyd); }
    if ($bw_ip === '' || $bw_py === '') {
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_THEMENLISTE'),
                                  bw_t('TEST.A_THEMENLISTE_KEINE'));
    } else {
        /* Globale Themen und Zonenthemen werden GETRENNT verglichen.
         * Sie stehen im Quelltext in verschiedener Gestalt: global als
         * p["name"], je Zone als p["%s/name" % s]. Wer beide in einen Topf
         * wirft, bekommt acht Scheinbefunde - beim ersten Anlauf dieser
         * Zeile am 06.09.2026 genau das. */
        $bw_tab = array();
        $bw_tab_z = array();
        if (preg_match_all("/'([a-z0-9_]+)' => 'MQTT\.B_(ZONE_)?/", $bw_ip, $bw_m,
                           PREG_SET_ORDER)) {
            foreach ($bw_m as $bw_tr) {
                if (!empty($bw_tr[2])) { $bw_tab_z[] = $bw_tr[1]; }
                else { $bw_tab[] = $bw_tr[1]; }
            }
        }
        $bw_tab = array_values(array_unique($bw_tab));
        $bw_tab_z = array_values(array_unique($bw_tab_z));
        $bw_code = array();
        if (preg_match_all('/[^"]p\["([a-z0-9_]+)"\]\s*=/', $bw_py, $bw_m2)) {
            $bw_code = array_values(array_unique($bw_m2[1]));
        }
        $bw_code_z = array();
        if (preg_match_all('/p\["%s\/([a-z0-9_]+)"/', $bw_py, $bw_m3)) {
            $bw_code_z = array_values(array_unique($bw_m3[1]));
        }
        $bw_fehl = array_merge(
            array_diff($bw_tab, $bw_code), array_diff($bw_code, $bw_tab),
            array_diff($bw_tab_z, $bw_code_z), array_diff($bw_code_z, $bw_tab_z));
        $bw_anz = count($bw_tab) + count($bw_tab_z);
        $zeilen[] = bw_pruefzeile($bw_anz === 0 ? -1 : ($bw_fehl ? 0 : 1),
            bw_t('TEST.F_THEMENLISTE'),
            $bw_anz === 0
                ? bw_t('TEST.A_THEMENLISTE_KEINE')
                : ($bw_fehl
                    ? sprintf(bw_t('TEST.A_THEMENLISTE_FEHL'), bw_e(implode(', ', $bw_fehl)))
                    : sprintf(bw_t('TEST.A_THEMENLISTE_OK'), $bw_anz)));
    }

    /* (2) Tragen die Muster der Feldtabelle das Trennzeichen?
     *
     * Die Tabelle in Schritt 1 des Reiters "Einbindung in Loxone" wird
     * ABGESCHRIEBEN. Bis 0.9.21 stand ihr Muster von Hand da, ohne
     * Semikolon, waehrend bw_check() und die Baustein-Liste eines MIT
     * Semikolon zeigten - zwei Anleitungen fuer dieselbe Sache auf
     * demselben Reiter. Gemessen: 0 von 10 gegen 4 von 4. */
    if ($bw_ip === '') {
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_ABSCHRIFT'),
                                  bw_t('TEST.A_ABSCHRIFT_KEINE'));
    } else {
        /* Gesucht wird die Zeichenfolge Rueckstrich-i, die NICHT von einem
         * Semikolon gefolgt wird - genau das ist ein von Hand geschriebenes
         * Suchmuster ohne Trennzeichen. Wer die Muster ueber bw_check()
         * ausgibt, hat keine einzige solche Stelle in der Datei.
         * Gemessen am 06.09.2026: 0.9.21 zwei Stellen, 0.9.22 keine. */
        $bw_ohne = preg_match_all('/\\\\i(?!;)/', $bw_ip);
        $zeilen[] = bw_pruefzeile($bw_ohne ? 0 : 1, bw_t('TEST.F_ABSCHRIFT'),
            $bw_ohne ? sprintf(bw_t('TEST.A_ABSCHRIFT_FEHL'), (int) $bw_ohne)
                     : bw_t('TEST.A_ABSCHRIFT_OK'));
    }

    /* (3) Namensvorschlaege gegen die Titel der Importvorlage.
     *
     * Bis 0.9.21 nannte die Baustein-Liste "BEW_GIESSEN", waehrend die
     * Vorlage "Bewaesserung heute Nacht giessen" anlegt. Wer beides tat,
     * hatte zwei virtuelle Eingaenge auf derselben Adresse. */
    /* O12 (Durchgang 30.09.2026): verglichen wird die Liste, die der
     * Reiter zeigt (bw_baustein_liste()), mit der Vorlage, die der Knopf
     * erzeugt (bw_vorlage()) - nicht zwei Sprachschluessel miteinander.
     * Welle Bild 6 (0.9.40): die Liste des Musterprojekts hat keine Zeile 0
     * mehr, Zeile 4 ist der Bewaesserungsbaustein. Die Zeilen 1 bis 3 gegen
     * die Titel der Befehle, und der Titel des Eingangs muss in ihrem Typ
     * stehen ("Vorlage ..."). */
    /* Gruppe 2 / MQTT (0.9.44; Entwurf bw 2.6): die Eingaenge der beiden Listen gegen die Namenstabelle
     * (bw_mqtt_namen()) mit den Beispielzonen des Musterprojekts (rasen, beet). Bis 0.9.43 standen hier die
     * Zeilen 1 bis 3 gegen die Titel der HTTP-Importvorlage - die Liste fuehrt seit 0.9.44 Virtuelle Eingaenge mit
     * den Namen des MQTT-Gateways, die Vorlage bleibt nur fuer bestehende Anlagen. */
    $bw_vi_typ = sprintf(bw_t('BAUSTEIN.T_VI_GW'), bw_e(bw_vorlage_titel_status()));
    $bw_nt_muster = array();
    foreach (bw_mqtt_namen($cfg, array(array('schluessel' => 'rasen', 'name' => 'Rasen'),
                                       array('schluessel' => 'beet', 'name' => 'Beet'))) as $bw_ntm) {
        if ($bw_ntm['gruppe'] !== 'bestand') { $bw_nt_muster[$bw_ntm['name']] = true; }
    }
    $bw_paare = array();
    $bw_un = array();
    foreach (array(1, 2) as $bw_ls) {
        foreach (bw_baustein_liste($cfg, '', $bw_ls) as $bw_bz) {
            if ($bw_bz[1] !== $bw_vi_typ) { continue; }
            $bw_paare[] = $bw_bz[2];
            if (!isset($bw_nt_muster[$bw_bz[2]])) { $bw_un[] = ($bw_ls === 2 ? 'Z' : '') . '#' . $bw_bz[0]; }
        }
    }
    $zeilen[] = bw_pruefzeile($bw_un || !$bw_paare ? 0 : 1, bw_t('TEST.F_NAMEN'),
        $bw_un ? sprintf(bw_t('TEST.A_NAMEN_FEHL'), bw_e(implode(', ', $bw_un)))
               : sprintf(bw_t('TEST.A_NAMEN_OK'), count($bw_paare)));

    /* Gruppe 2 / MQTT (0.9.44): sendet der Dienst jedes Thema der Namenstabelle? Die Tabelle (bw_lib.php) gegen
     * MQTT_GLOBAL/MQTT_ZONE im Python-Quelltext - zwei unabhaengige Stellen; status/befehle sendet die
     * Befehlsbruecke. */
    $bw_np = bw_mqtt_namen_pruefen();
    if ($bw_np === null) {
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_NAMENSTABELLE'), bw_t('TEST.A_NAMENSTABELLE_UNLESBAR'));
    } else {
        $zeilen[] = bw_pruefzeile($bw_np[1] ? 0 : 1, bw_t('TEST.F_NAMENSTABELLE'),
            $bw_np[1] ? sprintf(bw_t('TEST.A_NAMENSTABELLE_FEHL'), bw_e(implode(', ', $bw_np[1])))
                      : sprintf(bw_t('TEST.A_NAMENSTABELLE_OK'), (int) $bw_np[0]));
    }

    /* --- Neu in 0.9.22: liefern die eingerichteten Messgroessen? ---
     *
     * Gemessen wird am Abbild (wer hat zuletzt geliefert) und an der
     * zuletzt empfangenen Nutzlast (warum nicht). Der wichtigste Fall ist
     * der, den die Anlage am 06.09.2026 ueber Monate hatte: MQTT-Weg mit
     * den JSON-Pfaden der HTTP-Vorlage. Die Nutzlast eines Ecowitt-Gateways
     * ist ueber MQTT die Feldliste des Uploadprotokolls, kein JSON - ein
     * Pfad mit Punkt oder eckiger Klammer findet darin nie etwas. Das
     * Plugin sagte bis dahin nur, DASS nichts ankommt.
     */
    $bw_qz = bw_quellen();
    $bw_qf = isset($bw_qz['felder']) && is_array($bw_qz['felder'])
           ? $bw_qz['felder'] : array();
    $bw_ein = array();
    foreach ($bw_qf as $bw_g => $bw_e2) {
        if (is_array($bw_e2) && !empty($bw_e2['weg'])) { $bw_ein[$bw_g] = $bw_e2; }
    }
    if (!$bw_ein) {
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_QUELLEN'),
                                  bw_t('TEST.A_QUELLEN_KEINE'));
    } else {
        $bw_ab = bw_abbild();
        $bw_hk = isset($bw_ab['herkunft']) && is_array($bw_ab['herkunft'])
               ? $bw_ab['herkunft'] : array();
        $bw_stumm = array();
        foreach ($bw_ein as $bw_g => $bw_e2) {
            if ((isset($bw_hk[$bw_g]) ? $bw_hk[$bw_g] : '') !== 'station') {
                $bw_stumm[] = $bw_g;
            }
        }
        /* Die Diagnose: JSON-Pfad auf einer Nutzlast, die kein JSON ist. */
        $bw_roh = bw_json_lesen(bw_paths()['datadir'] . '/roh.json');
        $bw_nutz = isset($bw_roh['mqtt']) && is_array($bw_roh['mqtt'])
                 ? $bw_roh['mqtt'] : array();
        $bw_bruch = array();
        foreach ($bw_ein as $bw_g => $bw_e2) {
            if ((string) $bw_e2['weg'] !== 'mqtt') { continue; }
            $bw_pf2 = isset($bw_e2['pfad']) ? (string) $bw_e2['pfad'] : '';
            if ($bw_pf2 === '' || (strpos($bw_pf2, '[') === false
                                   && strpos($bw_pf2, '.') === false)) { continue; }
            $bw_th = isset($bw_e2['thema']) ? (string) $bw_e2['thema'] : '';
            if (!isset($bw_nutz[$bw_th]['nutzlast'])) { continue; }
            $bw_nl = (string) $bw_nutz[$bw_th]['nutzlast'];
            if (json_decode($bw_nl, true) !== null) { continue; }   // ist JSON
            if (strpos($bw_nl, '=') !== false && strpos($bw_nl, '&') !== false) {
                $bw_bruch[] = $bw_g;
            }
        }
        $bw_zusatz = $bw_bruch
            ? ' ' . sprintf(bw_t('TEST.A_QUELLEN_VORLAGE'),
                            bw_e(implode(', ', $bw_bruch)))
            : '';
        if (!$bw_stumm) {
            $zeilen[] = bw_pruefzeile(1, bw_t('TEST.F_QUELLEN'),
                sprintf(bw_t('TEST.A_QUELLEN_OK'), count($bw_ein)));
        } elseif (count($bw_stumm) === count($bw_ein)) {
            /* ALLE stumm ist ein Befund - das ist nie ein Zufall. */
            $zeilen[] = bw_pruefzeile(0, bw_t('TEST.F_QUELLEN'),
                sprintf(bw_t('TEST.A_QUELLEN_ALLE'), count($bw_ein),
                        bw_e(implode(', ', $bw_stumm))) . $bw_zusatz);
        } else {
            /* Einige stumm ist ein Hinweis, kein Befund: eine Groesse, die
             * die Station gar nicht sendet (Taupunkt beim GW3000A), waere
             * sonst dauerhaft rot - und ein Fehlalarm bei jedem Lauf ist
             * eine abgeschaltete Pruefung. */
            $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_QUELLEN'),
                sprintf(bw_t('TEST.A_QUELLEN_TEILS'),
                        count($bw_ein) - count($bw_stumm), count($bw_ein),
                        bw_e(implode(', ', $bw_stumm))) . $bw_zusatz);
        }
    }

    /* O9 (Durchgang 30.09.2026): der eigene Schalter zuerst. Bis 0.9.34
     * sah die Seite bei "sendet" und "sendet nicht" gleich aus - die
     * Gateway-Zeile war gruen, auch wenn das Plugin gar nicht sendet
     * (Befund 9). Aus ist ein Punkt, kein Kreuz: das ist eine Wahl. */
    if (empty($cfg['mqtt_ein'])) {
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_MQTT_EIN'), bw_t('TEST.A_MQTT_EIN_AUS'));
    } else {
        $zeilen[] = bw_pruefzeile(1, bw_t('TEST.F_MQTT_EIN'),
            sprintf(bw_t('TEST.A_MQTT_EIN_AN'), bw_e(trim((string) $cfg['mqtt_topic'], '/'))));
    }
    // 0.9.63: faellt das Themen-Praefix auf einen gemeinsamen Bereich unter haus/ (Regeln/07)?
    $bw_hb = bw_pruef_praefix_haus($cfg);
    $zeilen[] = bw_pruefzeile($bw_hb[0], bw_e(bw_t('HAUSBEREICH.F_TEST')), $bw_hb[1]);
    $g = bw_mqtt_zustand();
    if (empty($g['gefunden'])) {
        $zeilen[] = bw_pruefzeile(0, bw_t('TEST.F_MQTT'), bw_t('TEST.A_MQTT_NICHT_GEFUNDEN'));
    } elseif (empty($g['autostart'])) {
        $zeilen[] = bw_pruefzeile(0, bw_t('TEST.F_MQTT'), bw_t('TEST.A_MQTT_AUS'));
    } else {
        $zeilen[] = bw_pruefzeile(1, bw_t('TEST.F_MQTT'),
            sprintf(bw_t('TEST.A_MQTT_OK'), (int) $g['udpport']));
    }
    /* Gruppe 2 / MQTT (0.9.44): die Befehlsbruecke (Rueckmeldung aus Loxone), gemessen am Erzeugnis wie im
     * Waechter. Aus (Haken) ist ein Punkt, kein Kreuz. */
    list($bw_bl_ok, $bw_bl_text) = bw_bruecke_lage();
    $zeilen[] = bw_pruefzeile($bw_bl_ok === true ? 1 : ($bw_bl_ok === null ? -1 : 0), bw_t('TEST.F_BRUECKE'),
                              bw_e($bw_bl_text));
    /* Nachtwelle N9 (0.9.45): stehen unter MQTT-Gateway V2 die Haken der Hakenliste (Einbindung in Loxone, Schritt 2)
     * mit dem richtigen Noncached? Liest config/system/subscriptions.json; unter V1 und bei ausgeschaltetem MQTT ein
     * Punkt. */
    list($bw_v2s, $bw_v2t) = bw_v2_haken_lage($cfg);
    $zeilen[] = bw_pruefzeile($bw_v2s === 2 ? -1 : $bw_v2s, bw_t('TEST.F_V2_HAKEN'), bw_e($bw_v2t));

    /* 0.9.52: Pause, Wasservorrat und Ventilbefehl. Keine Pause, keine Zisterne und ein ausgeschalteter
     * Ventilbefehl sind eine Wahl - ein Punkt, kein Kreuz. */
    $bw_pt = bw_pause_lesen();
    $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_PAUSE'), $bw_pt['aktiv']
        ? bw_e(sprintf(bw_t('TEST.A_PAUSE_AKTIV'), date('d.m.Y H:i', $bw_pt['bis_ts']), $bw_pt['quelle'] !== '' ? $bw_pt['quelle'] : '-'))
        : bw_e(bw_t('TEST.A_PAUSE_KEINE')));
    $bw_za = bw_abbild();
    $bw_zz = isset($bw_za['zisterne']) && is_array($bw_za['zisterne']) ? $bw_za['zisterne'] : array();
    $bw_zq = bw_quellen();
    $bw_zein = !empty($bw_zq['felder']['zisterne']['weg']);
    if (!$bw_zein) {
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_ZISTERNE'), bw_e(bw_t('TEST.A_ZISTERNE_KEINE')));
    } elseif ((int) $cfg['zisterne_volumen_l'] <= 0) {
        $zeilen[] = bw_pruefzeile(0, bw_t('TEST.F_ZISTERNE'), bw_e(bw_t('TEST.A_ZISTERNE_VOLUMEN')));
    } elseif (!empty($bw_zz['ok'])) {
        $zeilen[] = bw_pruefzeile(1, bw_t('TEST.F_ZISTERNE'), bw_e(sprintf(bw_t('TEST.A_ZISTERNE_OK'),
            (int) $bw_zz['vorrat_l'], number_format((float) $bw_zz['prozent'], 0, ',', '.'),
            (int) $bw_zz['reserve_l'], (int) $bw_zz['verfuegbar_l'])));
    } else {
        $zeilen[] = bw_pruefzeile(0, bw_t('TEST.F_ZISTERNE'), bw_e(sprintf(bw_t('TEST.A_ZISTERNE_STUMM'),
            isset($bw_zz['grund']) && $bw_zz['grund'] !== '' ? (string) $bw_zz['grund'] : '-')));
    }
    if (empty($cfg['befehl_ventil_ein'])) {
        $zeilen[] = bw_pruefzeile(-1, bw_t('TEST.F_VENTILBEFEHL'), bw_e(bw_t('TEST.A_VENTILBEFEHL_AUS')));
    } else {
        $bw_gn = 0;
        foreach (bw_zonen() as $bw_z5) { if (is_array($bw_z5) && isset($bw_z5['ausgabe']) && $bw_z5['ausgabe'] === 'gardena') { $bw_gn++; } }
        $bw_vok = !empty($cfg['gardena_ein']) && $bw_gn > 0 && !empty($cfg['befehle_mqtt_ein']);
        $zeilen[] = bw_pruefzeile($bw_vok ? 1 : 0, bw_t('TEST.F_VENTILBEFEHL'), bw_e(sprintf(bw_t('TEST.A_VENTILBEFEHL_AN'),
            (int) $cfg['befehl_ventil_max_min'], $bw_gn,
            bw_t(!empty($cfg['gardena_ein']) ? 'TEST.A_GARDENA_AN' : 'TEST.A_GARDENA_AUS'),
            bw_t(!empty($cfg['befehle_mqtt_ein']) ? 'TEST.A_BRUECKE_AN' : 'TEST.A_BRUECKE_AUS'))));
    }
    return $zeilen;
}

function bw_pruefungen_html()
{
    return '<table class="sm-tabelle"><tr><th>&nbsp;</th><th>' . bw_e(bw_t('TEST.T_FRAGE'))
         . '</th><th>' . bw_e(bw_t('TEST.T_BEFUND')) . '</th></tr>'
         . implode('', bw_pruefungen()) . '</table>';
}

/** Die Knoepfe des Reiters Test. Rueckgabe: array(stand, Text). */
function bw_test_aktion($was)
{
    if ($was === 'status') { return array(1, bw_statuszeile()); }
    if ($was === 'roh') {
        $a = bw_abbild();
        if (!$a) { return array(0, bw_t('TEST.M_KEIN_ABBILD')); }
        return array(1, json_encode($a, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
                                       | JSON_UNESCAPED_SLASHES));
    }
    if ($was === 'rechnen') {
        list($ok, $aus) = bw_jetzt_rechnen();
        return array($ok, $aus !== '' ? $aus : bw_t('TEST.M_OHNE_AUSGABE'));
    }
    return array(0, bw_t('TEST.M_UNBEKANNT'));
}
