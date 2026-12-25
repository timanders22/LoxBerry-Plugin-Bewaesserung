<?php
/**
 * Bewaesserung vorausschauend - Bedienoberflaeche
 *
 * Reiter: Einstellungen | Quellen | Zonen | Verlauf | MQTT |
 *         Einbindung in Loxone | Test | Logdateien
 *
 * Acht Reiter: drei kommen zu den fuenf des Hausstandards hinzu, weil sie
 * eigene Vorgaenge sind - 'Quellen' ordnet die Wetterstation zu
 * (herstellerneutral), 'Zonen' pflegt Flaechen, Bepflanzung, Boden und die
 * Becherprobe, 'Verlauf' zeigt die Tagesreihe, aus der die Bilanz entsteht.
 * In den Einstellungen wuerden alle drei untergehen.
 *
 * Kein verstecktes 'formular=<name>': jeder Handler haengt an einem eigenen,
 * eindeutigen Schluessel (dem Knopfnamen bzw. 'save_mqtt'), und der
 * Wachposten leert $_POST, bevor irgendein Zweig anlaeuft. Ein zweites
 * Kennzeichen waere eine zweite Stelle, die niemand pflegt. Wer hier einen
 * Handler ergaenzt, prueft einen Schluessel, den KEIN anderes Formular
 * mitschickt - sonst laufen zwei Zweige auf einen Druck.
 */

require_once __DIR__ . '/eingaben.php';
eingaben_pruefen(array('einheit' => 1, 'pfad' => 1, 'thema' => 1, 'tts_ziel_art' => 1, 'tts_ziel_ein' => 1, 'tts_ziel_laut' => 1,
    'tts_ziel_loeschen' => 1, 'tts_ziel_sprache' => 1, 'tts_ziel_wo' => 1, 'weg' => 1, 'z_abfluss' => 1, 'z_ausgabe' => 1,
    'z_bepflanzung' => 1, 'z_boden' => 1, 'z_dauer' => 1, 'z_durchfluss' => 1, 'z_feuchte' => 1, 'z_flaeche' => 1,
    'z_gardena_ventil' => 1, 'z_giess_art' => 1, 'z_giess_thema' => 1, 'z_hoehe_pflanze' => 1, 'z_loeschen' => 1,
    'z_mikroklima' => 1, 'z_name' => 1, 'z_pflanzdatum' => 1, 'z_rate' => 1, 'z_regner' => 1, 'z_schluessel' => 1,
    'z_sensor_gewicht' => 1, 'z_theta_fc' => 1, 'z_theta_wp' => 1, 'z_wichtigkeit' => 1, 'z_zyklus' => 1));
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);

/* Welche Lage gilt, entscheidet der eigene Ablageort, nicht die Reihenfolge
 * der Versuche: liegt diese Datei unter .../plugins/<ordner>, ist sie
 * installiert (<Wurzel>/webfrontend/htmlauth/plugins/<ordner>), sonst liegt
 * sie in einem ausgepackten Archiv (../html/). Bis 0.9.32 wurden drei
 * Kandidaten der Reihe nach probiert, zwei davon VOR der eigenen Bibliothek
 * - aus einem Archiv unter / war der zweite /html/plugins/htmlauth/bw_lib.php
 * ab der Laufwerkswurzel, und was dort lag, lief als Bibliothek (in WSL
 * gemessen, Pruefung-Bewaesserung-0.9.33, Fall P7a, chroot). Der erste traf
 * nie etwas (<Wurzel>/webfrontend/htmlauth/html/...). Bauart:
 * LoxBerry-Plugin-ZendureSolarFlow-0.9.26. */
$bw_gefunden = false;
if (basename(dirname(__DIR__)) === 'plugins') {
    $bw_kandidaten = array(dirname(dirname(dirname(__DIR__))) . '/html/plugins/' . basename(__DIR__) . '/bw_lib.php');
} else {
    $bw_kandidaten = array(dirname(__DIR__) . '/html/bw_lib.php');
}
foreach ($bw_kandidaten as $bw_kandidat) {
    if (is_file($bw_kandidat)) { require_once $bw_kandidat; $bw_gefunden = true; break; }
}
if (!$bw_gefunden) {
    echo '<p><b>Fehler:</b> bw_lib.php wurde nicht gefunden. Bitte das Plugin neu installieren.</p>';
    exit;
}
require_once __DIR__ . '/bw_test.php';

$bw_p = bw_paths();
if ($bw_p['home'] !== '' && is_file($bw_p['home'] . '/libs/phplib/loxberry_system.php')) {
    require_once $bw_p['home'] . '/libs/phplib/loxberry_system.php';
    require_once $bw_p['home'] . '/libs/phplib/loxberry_web.php';
}

/* ---------------- Laeuft gerade eine Aktualisierung? ----------------
 *
 * Solange die Marke "Aktualisierung laeuft" gilt (bw_upgrade_marke()),
 * zeigt die Seite nur einen Hinweis - VOR jedem Lesen der Konfiguration,
 * vor dem Wachposten und vor allen Handlern. Zwischen preupgrade.sh und
 * postinstall.sh ist config/plugins/<ordner>/ abgeraeumt.
 *
 * Gemessen (Pruefung-Bewaesserung-0.9.30, 18.09.2026, WSL, rot vorher):
 *   Fall E4  Fehlt die Zweitschrift bewaesserung.backup.json, legt schon
 *            der blosse Seitenaufruf ein NEUES Aktionstoken an (bw_token())
 *            und speichert es. postinstall.sh spielt die Sicherung danach
 *            nicht ein - die Datei ist lesbar und nicht "{}". Jede in
 *            Loxone eingetragene Adresse bekaeme 403.
 *   Faelle A2 bis A4  Die Knoepfe "Dienst starten", "neu starten" und
 *            "Jetzt rechnen" liefen an; das faengt bin/dienst.sh jetzt
 *            selbst ab, die Sperre hier ist die zweite Stelle.
 *   Faelle E1 bis E3  Mit Zweitschrift ging durch Seitenaufruf und
 *            Speichern nichts verloren.
 * Der unangemeldete Endpunkt (webfrontend/html/index.php) sperrt NICHT: er
 * liest nur (bw_config(false)) und schaltet nichts.
 * Bauart: LoxBerry-Plugin-AnkerSolix-0.9.18, Intercom-2.2.11. */
list($bw_mk_liegt, $bw_mk_gilt) = bw_upgrade_marke();
if ($bw_mk_gilt) {
    $bw_mk_rahmen = class_exists('LBWeb', false) && method_exists('LBWeb', 'lbheader');
    if ($bw_mk_rahmen) {
        require_once __DIR__ . '/fassung.php';   // Fassung im Titel: gemeinsames Stueck fassung.php (21.11.2026)
        LBWeb::lbheader(plugin_kopftitel(bw_t('ALLG.TITEL'), __DIR__), 'https://www.fao.org/3/x0490e/x0490e00.htm', 'help.html');
    }
    echo '<div style="max-width:980px;margin:0 auto;'
       . 'font-family:-apple-system,Segoe UI,Roboto,sans-serif;color:#333">' . "\n"
       . '<div style="border-radius:8px;padding:10px 14px;margin:12px 0;'
       . 'background:#fdf3e3;border:1px solid #e0620d"><b>'
       . bw_e(bw_t('HINWEIS.UPGRADE_LAEUFT')) . '</b> '
       . bw_e(bw_t('HINWEIS.UPGRADE_NICHT_GESPEICHERT'))
       . '</div>' . "\n" . '</div>' . "\n";
    if ($bw_mk_rahmen && method_exists('LBWeb', 'lbfooter')) {
        LBWeb::lbfooter();
    }
    exit;
}

/* Positivliste: jeder Reiter MUSS hier stehen, sonst springt die Seite nach
 * jedem Absenden zurueck auf Einstellungen. */
$bw_muster = '/^tab-(settings|schaubild|sources|zones|history|mqtt|loxone|test|log)\z/';
$bw_tab = 'tab-settings';
if (isset($_POST['activetab']) && preg_match($bw_muster, (string) $_POST['activetab'])) {
    $bw_tab = (string) $_POST['activetab'];
} elseif (isset($_GET['form']) && is_string($_GET['form'])
          && preg_match($bw_muster, 'tab-' . $_GET['form'])) {
    $bw_tab = 'tab-' . (string) $_GET['form'];
}

$bw_meldungen = array();
$bw_fehler = array();
/* O4 (Durchgang 30.09.2026): was nicht gelungen ist, steht in einer
 * eigenen Liste mit eigener Ueberschrift - nicht unter "Bitte pruefen:",
 * das eine Eingabe beanstandet (Regeln/04). */
$bw_misserfolg = array();
$bw_erk = null;
$bw_erk_fehler = '';
$bw_bro = null;
/* X-2 (Verbesserungsbau 30.09.2026): welches Formular, welche Felder
 * beanstandet wurden - daraus reisen die Eingaben mit der Einmalmeldung. */
$bw_eingaben_form = '';
$bw_beanstandet = array();

/* ---------------------------------------------------------------- *
 * Der Wachposten - EIN Posten, vor allen Handlern.
 * Abgewiesen heisst gemeldet, und es wird NICHTS ausgefuehrt: $_POST
 * wird geleert, nur der aktive Reiter bleibt stehen, damit der Bediener
 * nach der Abweisung dort steht, wo er war.
 * ---------------------------------------------------------------- */
$bw_wache = bw_wachposten();
if ($bw_wache !== '') {
    $bw_reiter_merk = isset($_POST['activetab']) && is_string($_POST['activetab'])
        ? (string) $_POST['activetab'] : null;
    $_POST = array();
    if ($bw_reiter_merk !== null) {
        $_POST['activetab'] = $bw_reiter_merk;
    }
    $bw_fehler[] = $bw_wache;
}

$bw_ausgabe = '';
$bw_post = (isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : '') === 'POST';

$bw_sauber = function ($feld) {
    return trim(preg_replace('/[\x00-\x1F\x7F"\']/', '',
        (string) (isset($_POST[$feld]) ? $_POST[$feld] : '')));
};
$bw_kommazahl = function ($s) {
    // Deutsche Eingabe mit Komma zulassen - alles andere waere schikanoes.
    return str_replace(',', '.', trim((string) $s));
};

/* ==================================================================
 * DIE HANDLER STEHEN VOR lbheader() - DAS IST BAUVORSCHRIFT
 * ==================================================================
 *
 * Stand der Kopf davor, war er beim Aufruf von header() schon
 * geschrieben - "Cannot modify header information", und der Knopf
 * "Einstellungen sichern" lieferte eine Seite mit angehaengtem JSON
 * statt einer Datei.
 *
 * Am PHP-CLI ist das unsichtbar: header() ist dort wirkungslos und
 * headers_sent() immer falsch. Und wer OHNE gueltiges Formularmerkmal
 * misst, wird vom Wachposten abgewiesen, bevor der Handler anlaeuft.
 * Beides hat den Fehler lange verdeckt.
 *
 * Reihenfolge: Bibliothek, Konfiguration, Wachposten, Reiterwahl,
 * ALLE Handler samt Downloads, dann erst lbheader(), dann HTML.
 * ================================================================== */
/* ---------------- Schaubild (schaubild.php, schaubild_linie.php) ---------------- */
$bw_sb = require __DIR__ . '/schaubild_linie.php';
$bw_sb_felder = bw_fmt() . '<input data-role="none" type="hidden" name="activetab" value="tab-schaubild">';
if (!$bw_post) { schaubild_abruf($bw_sb, $bw_sb_felder); }
if ($bw_post && isset($_POST['action']) && $_POST['action'] === 'schaubild') {
    list($bw_sb_ok, $bw_sb_satz) = schaubild_absenden($bw_sb, $_POST);
    if ($bw_sb_ok) { $bw_meldungen[] = bw_e($bw_sb_satz); } else { $bw_misserfolg[] = bw_e($bw_sb_satz); }
    $bw_tab = 'tab-schaubild';
}

/* ---------------- Loxone-Vorlage ---------------- */
if ($bw_post && isset($_POST['vorlage_laden'])) {
    list($bw_name, $bw_xml) = bw_vorlage();
    while (ob_get_level() > 0) { @ob_end_clean(); }
    header('Content-Type: application/xml; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $bw_name . '"');
    echo $bw_xml;
    exit;
}

/* ---------------- Zonen- und Rueckmeldevorlage ----------------
 * Welle Bild 11 VOLL (0.9.41, Entscheidungen vom 12.10.2026): zwei neue
 * Vorlagen fuer die Vollausstattung des Musterprojekts (bw_zonen_vorlage(),
 * bw_rueckmelde_vorlage()). Beide lesen nur und schalten nichts; eine
 * unbekannte Zone oder gar keine liefert keine Datei, sondern eine Meldung.
 * Die Zone kommt nur als Zeichenkette an (ein Feld zone[] gilt als leer). */
if ($bw_post && isset($_POST['zonenvorlage_laden'])) {
    $bw_zwahl = (isset($_POST['zone']) && is_string($_POST['zone'])) ? $_POST['zone'] : '';
    $bw_zdatei = bw_zonen_vorlage($bw_zwahl);
    if (is_array($bw_zdatei)) {
        while (ob_get_level() > 0) { @ob_end_clean(); }
        header('Content-Type: application/xml; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $bw_zdatei[0] . '"');
        echo $bw_zdatei[1];
        exit;
    }
    $bw_fehler[] = bw_t('LOX.FEHLER_ZONE');
    $bw_tab = 'tab-loxone';
}
if ($bw_post && isset($_POST['rueckmeldung_laden'])) {
    $bw_zdatei = bw_rueckmelde_vorlage();
    if (is_array($bw_zdatei)) {
        while (ob_get_level() > 0) { @ob_end_clean(); }
        header('Content-Type: application/xml; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $bw_zdatei[0] . '"');
        echo $bw_zdatei[1];
        exit;
    }
    $bw_fehler[] = bw_t('LOX.KEINE_ZONE');
    $bw_tab = 'tab-loxone';
}
/* Gruppe 2 / MQTT (0.9.44): die Vorlage der MQTT-Befehle (Befehlsbruecke; eigener Ausgang "Bewaesserung
 * MQTT-Befehle", je Zone ein Befehl, bw_vorlage_befehle()). Liest nur. */
if ($bw_post && isset($_POST['befehle_vorlage_laden'])) {
    $bw_zdatei = bw_vorlage_befehle();
    if (is_array($bw_zdatei)) {
        while (ob_get_level() > 0) { @ob_end_clean(); }
        header('Content-Type: application/xml; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $bw_zdatei[0] . '"');
        echo $bw_zdatei[1];
        exit;
    }
    $bw_fehler[] = bw_t('BEFEHL.FEHLER_VORLAGE');
    $bw_tab = 'tab-loxone';
}

/* ---------------- Einstellungen ---------------- */
if ($bw_post && isset($_POST['speichern'])) {
    $bw_cfg = bw_config();
    /* Die Grenzen kommen aus bw_grenzen() (bw_lib.php) - EINE Stelle fuer
     * das Formular und fuer das Zurueckspielen einer Sicherungsdatei. Bis
     * 0.9.21 standen sie nur hier, und der Rueckspielweg kannte gar keine:
     * elf vom Formular verbotene Werte wurden elfmal angenommen. */
    $bw_gr = bw_grenzen();
    /* X-2: neue Beanstandungen seit dem letzten Merken gehoeren zu $feld. */
    $bw_n0 = count($bw_fehler);
    $bw_merke = function ($feld) use (&$bw_fehler, &$bw_beanstandet, &$bw_n0) {
        if ($feld !== '' && count($bw_fehler) > $bw_n0) {
            $bw_beanstandet[] = $feld;
        }
        $bw_n0 = count($bw_fehler);
    };
    // 0.9.51: beide Zahlen aus der Karte zusammen ins Feld Breitengrad kopiert ("50.123, 8.456") - hier aufteilen,
    // wenn Laengengrad leer ist oder schon die zweite Zahl traegt. Eine Kommazahl allein ("51,3") bleibt eine Zahl.
    if (isset($_POST['breite']) && is_string($_POST['breite'])
        && !preg_match('/^\s*-?\d+,\d+\s*\z/', $_POST['breite'])
        && preg_match('/^\s*(-?\d{1,3}(?:\.\d+)?)\s*[,;\/ ]\s*(-?\d{1,3}(?:\.\d+)?)\s*\z/', $_POST['breite'], $bw_pm)
        && (!isset($_POST['laenge']) || !is_string($_POST['laenge']) || trim($_POST['laenge']) === ''
            || str_replace(',', '.', trim($_POST['laenge'])) === $bw_pm[2])) {
        $_POST['breite'] = $bw_pm[1]; $_POST['laenge'] = $bw_pm[2];
    }
    foreach (array('breite', 'laenge', 'hoehe', 'wind_hoehe') as $f) {
        $g = $bw_gr[$f];
        $w = $bw_kommazahl($bw_sauber($f));
        if (!preg_match('/^-?[0-9]+(\.[0-9]+)?$/', $w)) {
            $bw_fehler[] = sprintf(bw_t('EINST.FEHLER_ZAHL'), bw_t('EINST.L_' . strtoupper($f)));
        } elseif ((float) $w < $g[0] || (float) $w > $g[1]) {
            $bw_fehler[] = sprintf(bw_t('EINST.FEHLER_BEREICH'),
                                   bw_t('EINST.L_' . strtoupper($f)), $g[0], $g[1]);
        } else {
            $bw_cfg[$f] = (float) $w;
        }
        $bw_merke($f);
    }
    foreach (array('vorschautage', 'zonendauer_s', 'pause_min',
                   'max_durchlaeufe', 'takt') as $f) {
        $g = $bw_gr[$f];
        $w = $bw_sauber($f);
        if (!preg_match('/^[0-9]+$/', $w)) {
            $bw_fehler[] = sprintf(bw_t('EINST.FEHLER_ZAHL'), bw_t('EINST.L_' . strtoupper($f)));
        } elseif ((int) $w < $g[0] || (int) $w > $g[1]) {
            $bw_fehler[] = sprintf(bw_t('EINST.FEHLER_BEREICH'),
                                   bw_t('EINST.L_' . strtoupper($f)), $g[0], $g[1]);
        } else {
            $bw_cfg[$f] = (int) $w;
        }
        $bw_merke($f);
    }
    foreach (array('regen_anteil', 'wirkungsgrad') as $f) {
        $w = $bw_kommazahl($bw_sauber($f));
        if (!preg_match('/^[0-9]+(\.[0-9]+)?$/', $w) || (float) $w < 0.1 || (float) $w > 1.0) {
            $bw_fehler[] = sprintf(bw_t('EINST.FEHLER_ANTEIL'), bw_t('EINST.L_' . strtoupper($f)));
        } else {
            $bw_cfg[$f] = (float) $w;
        }
        $bw_merke($f);
    }
    foreach (array('fenster_von', 'fenster_bis') as $f) {
        $w = $bw_sauber($f);
        if (!preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $w)) {
            $bw_fehler[] = sprintf(bw_t('EINST.FEHLER_ZEIT'), bw_t('EINST.L_' . strtoupper($f)));
        } else {
            $bw_cfg[$f] = $w;
        }
        $bw_merke($f);
    }
    // Gleiche Anfangs- und Endzeit wird abgewiesen.
    //
    // '08:00 bis 08:00' ist der Tippfehler, der entsteht, wenn jemand die
    // zweite Zeit vergisst zu aendern. Bis 0.9.0 fiel das in den
    // Mitternachtszweig der Fensterrechnung und kam als volle 24 Stunden
    // heraus - der Plan haette dann die ganze Nacht zum Giessen gehabt.
    // Wer wirklich rund um die Uhr giessen will, traegt 00:00 bis 23:59 ein;
    // das sagt dasselbe und meint es auch.
    if (isset($bw_cfg['fenster_von'], $bw_cfg['fenster_bis'])
        && $bw_cfg['fenster_von'] === $bw_cfg['fenster_bis']) {
        $bw_fehler[] = bw_t('EINST.FEHLER_FENSTER_GLEICH');
        $bw_merke('fenster_bis');
    }
    /* mqtt_ein und mqtt_topic werden hier NICHT mehr angefasst: sie
     * wohnen im Reiter MQTT und haben dort ein eigenes Formular. Die
     * Konfiguration kommt aus bw_config(), die Werte ueberleben also
     * unveraendert. */
    $bw_cfg['kuestennah'] = isset($_POST['kuestennah']) ? 1 : 0;

    /* ---- neu in 0.9.7 ---- */

    // Rechenzeit: dieselbe Pruefung wie beim Giessfenster.
    $bw_rz = $bw_sauber('rechenzeit');
    if (!preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $bw_rz)) {
        $bw_fehler[] = sprintf(bw_t('EINST.FEHLER_ZEIT'), bw_t('EINST.L_RECHENZEIT'));
    } else {
        $bw_cfg['rechenzeit'] = $bw_rz;
    }
    $bw_merke('rechenzeit');

    foreach (array('zonendauer_max_s', 'hoechstalter',
                   'melden_limit_tage', 'melden_station_tage',
                   'zisterne_volumen_l', 'zisterne_reserve_prozent') as $bw_f) {
        $bw_g = $bw_gr[$bw_f];
        $bw_w = $bw_sauber($bw_f);
        if (!preg_match('/^[0-9]+$/', $bw_w)) {
            $bw_fehler[] = sprintf(bw_t('EINST.FEHLER_ZAHL'), bw_t('EINST.L_' . strtoupper($bw_f)));
        } elseif ((int) $bw_w < $bw_g[0] || (int) $bw_w > $bw_g[1]) {
            $bw_fehler[] = sprintf(bw_t('EINST.FEHLER_BEREICH'),
                                   bw_t('EINST.L_' . strtoupper($bw_f)), $bw_g[0], $bw_g[1]);
        } else {
            $bw_cfg[$bw_f] = (int) $bw_w;
        }
        $bw_merke($bw_f);
    }

    // Die drei Sperrgrenzen. Sie duerfen negativ sein - Frost bei -3 Grad
    // ist der Regelfall, nicht die Ausnahme.
    foreach (array('frost_c', 'wind_kmh_max', 'regen_mmh_max') as $bw_f) {
        $bw_g = $bw_gr[$bw_f];
        $bw_w = $bw_kommazahl($bw_sauber($bw_f));
        if (!preg_match('/^-?[0-9]+(\.[0-9]+)?$/', $bw_w)) {
            $bw_fehler[] = sprintf(bw_t('EINST.FEHLER_ZAHL'), bw_t('EINST.L_' . strtoupper($bw_f)));
        } elseif ((float) $bw_w < $bw_g[0] || (float) $bw_w > $bw_g[1]) {
            $bw_fehler[] = sprintf(bw_t('EINST.FEHLER_BEREICH'),
                                   bw_t('EINST.L_' . strtoupper($bw_f)), $bw_g[0], $bw_g[1]);
        } else {
            $bw_cfg[$bw_f] = (float) $bw_w;
        }
        $bw_merke($bw_f);
    }

    // Die Haken. Sie stehen alle im SELBEN Formular wie der Speichern-Knopf -
    // sonst setzte isset() sie beim Absenden eines anderen Formulars auf 0,
    // und der Benutzer verloere Werte, die er nie gesehen hat.
    foreach (array('luecken_fuellen', 'plan_festhalten', 'frost_ein',
                   'wind_ein', 'regen_ein', 'melden_ein', 'ecowitt_regen') as $bw_f) {
        $bw_cfg[$bw_f] = isset($_POST[$bw_f]) ? 1 : 0;
    }

    /* Wetter-1 (Verbesserungsbau 30.09.2026): Ordner und Token der
     * Ecowitt-Weiche. Geprueft wird der ROHE Wert - nichts wird still
     * entfernt. Ein leeres Tokenfeld heisst "unveraendert": das Token
     * reist nie ins Formular zurueck. */
    $bw_eo = (isset($_POST['ecowitt_ordner']) && is_string($_POST['ecowitt_ordner']))
        ? trim($_POST['ecowitt_ordner']) : '';
    if (!bw_wert_pruefen('ecowitt_ordner', $bw_eo)) {
        $bw_fehler[] = bw_t('EINST.FEHLER_ECOWITT_ORDNER');
    } else {
        $bw_cfg['ecowitt_ordner'] = $bw_eo;
    }
    $bw_merke('ecowitt_ordner');
    $bw_et = (isset($_POST['ecowitt_token']) && is_string($_POST['ecowitt_token']))
        ? trim($_POST['ecowitt_token']) : '';
    if ($bw_et !== '') {
        if (!bw_wert_pruefen('ecowitt_token', $bw_et)) {
            $bw_fehler[] = bw_t('EINST.FEHLER_ECOWITT_TOKEN');
        } else {
            $bw_cfg['ecowitt_token'] = $bw_et;
        }
    }
    $bw_merke('ecowitt_token');

    /* Gardena-1 (Verbesserungsbau 01.10.2026): GARDENA-Ventile direkt. Der
     * Haken ist ab Werk aus. Ordner und Hoechstdauer werden ROH geprueft -
     * nichts wird still zurechtgebogen (Nr. 16/19). Das Ventil-Token wie ein
     * Kennwort: leeres Feld = unveraendert, es reist nie ins Formular
     * zurueck, der Haken "loeschen" leert es. */
    $bw_cfg['gardena_ein'] = isset($_POST['gardena_ein']) ? 1 : 0;
    $bw_go = (isset($_POST['gardena_ordner']) && is_string($_POST['gardena_ordner']))
        ? trim($_POST['gardena_ordner']) : '';
    if (!bw_wert_pruefen('gardena_ordner', $bw_go)) {
        $bw_fehler[] = bw_t('EINST.FEHLER_GARDENA_ORDNER');
    } else {
        $bw_cfg['gardena_ordner'] = $bw_go;
    }
    $bw_merke('gardena_ordner');
    $bw_gm = (isset($_POST['gardena_max_min']) && is_string($_POST['gardena_max_min']))
        ? trim($_POST['gardena_max_min']) : '';
    if (!preg_match('/^[0-9]{1,3}$/', $bw_gm) || !bw_wert_pruefen('gardena_max_min', $bw_gm)) {
        $bw_fehler[] = sprintf(bw_t('EINST.FEHLER_BEREICH'), bw_t('EINST.L_GARDENA_MAX_MIN'),
                               $bw_gr['gardena_max_min'][0], $bw_gr['gardena_max_min'][1]);
    } else {
        $bw_cfg['gardena_max_min'] = (int) $bw_gm;
    }
    $bw_merke('gardena_max_min');
    $bw_gt = (isset($_POST['gardena_token']) && is_string($_POST['gardena_token']))
        ? trim($_POST['gardena_token']) : '';
    $bw_gl = !empty($_POST['gardena_token_loeschen']);
    if ($bw_gl && $bw_gt !== '') {
        $bw_fehler[] = bw_t('EINST.FEHLER_GARDENA_TOKEN_BEIDES');
    } elseif ($bw_gl) {
        $bw_cfg['gardena_token'] = '';
    } elseif ($bw_gt !== '') {
        if (!bw_wert_pruefen('gardena_token', $bw_gt)) {
            $bw_fehler[] = bw_t('EINST.FEHLER_GARDENA_TOKEN');
        } else {
            $bw_cfg['gardena_token'] = $bw_gt;
        }
    }
    $bw_merke('gardena_token');
    /* Eingeschaltet ohne Token kann nichts schalten - beanstandet, nicht
     * still gespeichert. Das gilt auch fuer den Loeschhaken: wer das Token
     * loescht, schaltet die Kopplung im selben Zug aus. */
    if ($bw_cfg['gardena_ein'] && trim((string) $bw_cfg['gardena_token']) === ''
        && $bw_gt === '') {
        $bw_fehler[] = bw_t('EINST.FEHLER_GARDENA_OHNE_TOKEN');
    }
    $bw_merke('gardena_token');
    /* 0.9.52: Einheit des Wasservorrats - roh geprueft, nichts still zurechtgebogen. */
    $bw_ze = (isset($_POST['zisterne_einheit']) && is_string($_POST['zisterne_einheit'])) ? $_POST['zisterne_einheit'] : 'prozent';
    if (!bw_wert_pruefen('zisterne_einheit', $bw_ze)) {
        $bw_fehler[] = bw_t('EINST.FEHLER_ZISTERNE_EINHEIT');
    } else {
        $bw_cfg['zisterne_einheit'] = $bw_ze;
    }
    $bw_merke('zisterne_einheit');
    /* Nr. 36 b (Stufe 2): die Sprachausgabe. Die Anlass-Haken stehen im selben Formular;
     * den Block liest der Baustein des Moduls. Jede Beanstandung verhindert das Speichern
     * (Nr. 16); kein Sprechtoken steht in einer Meldung, ein leeres Tokenfeld heisst
     * "behalten", der Haken loescht, beides zugleich ist ein Widerspruch. */
    foreach (array_keys(bw_ansage_anlaesse()) as $bw_f) {
        $bw_cfg[$bw_f] = isset($_POST[$bw_f]) ? 1 : 0;
    }
    $bw_tmangel = array();
    $bw_tbean = array();
    $bw_thinw = array();     // Welle Mehrfach-Ziele (Sprachmodul 1.2.1): Hinweise des Moduls, die das Speichern nicht verhindern
    $bw_cfg['tts'] = ansage_formular_lesen($_POST, bw_tts($bw_cfg), $bw_tmangel, $bw_tbean,
        array('modi' => bw_ansage_modi(), 'ziele' => bw_mit_zielen(), 'token_vor_ort' => true, 'aus_gewinnt' => true), bw_ansage_k(), $bw_thinw);
    list($bw_cfg['ansage_regeln']) = ansage_regeln_formular($_POST, bw_ansage_regeln($bw_cfg), array(), $bw_tmangel, $bw_tbean, bw_ansage_k());     // S2: Wann gesprochen wird (Stamm)
    // 0.9.63: der Block 'Meldungen an SignalBot' (eine Beanstandung haelt das Speichern an, wie die Ansage)
    $bw_cfg['meldung'] = meld_formular_lesen($_POST, isset($bw_cfg['meldung']) ? $bw_cfg['meldung'] : null, bw_meld_anlaesse(), $bw_tmangel, $bw_tbean, bw_meld_k(), bw_meld_haken_vorgabe());
    // 0.9.49: ein eingetipptes oder geloeschtes Sprechtoken ist nicht mehr vom Nachbarn; bis 0.9.48 ueberschrieb es der naechste Abgleich.
    $bw_cfg['ansage_token_herkunft'] = ansage_token_herkunft_formular($_POST, isset($bw_cfg['ansage_token_herkunft']) ? $bw_cfg['ansage_token_herkunft'] : array());
    foreach ($bw_tmangel as $bw_tm) { $bw_fehler[] = bw_e($bw_tm['text']); }
    foreach ($bw_tbean as $bw_tb) { $bw_beanstandet[] = $bw_tb; }
    $bw_n0 = count($bw_fehler);
    if ($bw_beanstandet) {
        $bw_eingaben_form = 'settings';
    }

    if (!$bw_fehler) {
        if (bw_config_speichern($bw_cfg)) {
            $bw_meldungen[] = bw_t('EINST.GESPEICHERT');
            foreach ($bw_thinw as $bw_th) { $bw_meldungen[] = $bw_th['text']; }     // Welle Mehrfach-Ziele: erst nach dem Speichern
        }
        else { $bw_fehler[] = sprintf(bw_t('EINST.FEHLER_SPEICHERN'), bw_e($bw_p['config'])); }
    }
    $bw_tab = 'tab-settings';
}

/* ---------------- MQTT (eigener Reiter, eigenes Formular) ----------------
 *
 * Eigenes Formular UND eigener Handler gehoeren zusammen. Loesten beide
 * Formulare denselben Handler aus, setzte dieser die Haken des jeweils
 * nicht abgeschickten Formulars per isset() auf 0 - der Benutzer verloere
 * Werte, die er nie gesehen hat. */
if ($bw_post && isset($_POST['save_mqtt'])) {
    $bw_mcfg = bw_config();
    $bw_mcfg['mqtt_ein'] = isset($_POST['mqtt_ein']) ? 1 : 0;
    /* Gruppe 2 / MQTT (0.9.44): der Haken der Befehlsbruecke wohnt in diesem Formular (Entwurf gemeinsam 2.11). */
    $bw_mcfg['befehle_mqtt_ein'] = isset($_POST['befehle_mqtt_ein']) ? 1 : 0;
    /* 0.9.52: zweiter Haken "Ventil aus Loxone/MQTT oeffnen erlauben" (ab Werk aus) und Hoechstdauer je Befehl. */
    $bw_mcfg['befehl_ventil_ein'] = isset($_POST['befehl_ventil_ein']) ? 1 : 0;
    $bw_vm = (isset($_POST['befehl_ventil_max_min']) && is_string($_POST['befehl_ventil_max_min']))
        ? trim($_POST['befehl_ventil_max_min']) : '';
    if (!preg_match('/^[0-9]{1,3}$/', $bw_vm) || !bw_wert_pruefen('befehl_ventil_max_min', $bw_vm)) {
        $bw_gv2 = bw_grenzen();
        $bw_fehler[] = sprintf(bw_t('EINST.FEHLER_BEREICH'), bw_t('MQTT.L_VENTIL_MAX'),
                               $bw_gv2['befehl_ventil_max_min'][0], $bw_gv2['befehl_ventil_max_min'][1]);
        $bw_eingaben_form = 'mqtt';
        $bw_beanstandet[] = 'befehl_ventil_max_min';
    } else {
        $bw_mcfg['befehl_ventil_max_min'] = (int) $bw_vm;
    }
    $bw_mtopic = trim(preg_replace('/[\x00-\x1F\x7F"\']/', '',
        (string) (isset($_POST['mqtt_topic']) ? $_POST['mqtt_topic'] : '')));
    if ($bw_mtopic === '' || !preg_match('#^[A-Za-z0-9_/\-]{1,64}$#', $bw_mtopic)) {
        $bw_fehler[] = bw_t('EINST.FEHLER_TOPIC');
        $bw_eingaben_form = 'mqtt';
        $bw_beanstandet[] = 'mqtt_topic';
    } elseif (hb_bereich($bw_mtopic) !== '' && trim($bw_mtopic, '/') !== (string) $bw_mcfg['mqtt_topic']) {   // nur NEUE Eingaben: ein schon gespeichertes Praefix sperrt das Speichern
        // des Reiters nicht (Regeln/07; Bauart Einspeisebremse 0.9.25)
        /* 0.9.63 (Entscheidung des Hausherrn 23.11.2026 "Nur gemeinsame Bereiche", Regeln/07): kein Praefix auf einem
         * gemeinsamen Bereich unter haus/ - nur hier und beim Zurueckspielen, nicht in der Pruefung beim Lesen der
         * Konfiguration: ein schon gespeichertes bleibt in Betrieb, der Reiter Test meldet es. */
        $bw_fehler[] = sprintf(bw_t('HAUSBEREICH.FEHLER'), bw_e(trim($bw_mtopic, '/')), bw_e(hb_bereich($bw_mtopic)));
        $bw_eingaben_form = 'mqtt';
        $bw_beanstandet[] = 'mqtt_topic';
    } else {
        $bw_mcfg['mqtt_topic'] = trim($bw_mtopic, '/');
    }
    if (!$bw_fehler) {
        if (bw_config_speichern($bw_mcfg)) {
            $bw_meldungen[] = bw_t('EINST.GESPEICHERT');
            /* Gruppe 2 / MQTT (0.9.44): die Befehlsbruecke sofort schalten (bw_bruecke_schalten()) - der Waechter
             * im Minutentakt startet nach einem Start hoechstens alle 600 s neu (Stammfassung). */
            list($bw_brc, $bw_bart, $bw_baus) = bw_bruecke_schalten($bw_mcfg);
            if ($bw_bart === 'start') {
                if ($bw_brc === 0) { $bw_meldungen[] = bw_t('BEFEHL.M_EIN'); }
                else { $bw_misserfolg[] = sprintf(bw_t('BEFEHL.M_START_FEHL'), bw_e($bw_baus)); }
            } elseif ($bw_bart === 'stop') {
                if ($bw_brc === 0) { $bw_meldungen[] = bw_t('BEFEHL.M_AUS'); }
                else { $bw_misserfolg[] = sprintf(bw_t('BEFEHL.M_STOP_FEHL'), bw_e($bw_baus)); }
            } elseif ($bw_brc === 1 && !empty($bw_mcfg['befehle_mqtt_ein'])) {
                $bw_misserfolg[] = sprintf(bw_t('BEFEHL.M_START_FEHL'), bw_e($bw_baus));
            }
        } else {
            $bw_fehler[] = sprintf(bw_t('EINST.FEHLER_SPEICHERN'),
                                   bw_e($bw_p['config']));
        }
    }
    $bw_tab = 'tab-mqtt';
}

/* ---------------- Pause (0.9.52) ----------------
 * Dieselbe Funktion wie der Befehl "pause" ueber MQTT (bw_pause_setzen()). */
if ($bw_post && (isset($_POST['pause_setzen']) || isset($_POST['pause_aufheben']))) {
    $bw_pt = isset($_POST['pause_aufheben']) ? '0'
        : trim((string) (isset($_POST['pause_tage']) && is_string($_POST['pause_tage']) ? $_POST['pause_tage'] : ''));
    if (!preg_match('/^[0-9]{1,2}$/', $bw_pt) || ((int) $bw_pt < 1 && !isset($_POST['pause_aufheben']))) {
        $bw_fehler[] = bw_t('PAUSE.FEHLER_TAGE');
        $bw_eingaben_form = 'pause';
        $bw_beanstandet[] = 'pause_tage';
    } else {
        list($bw_pok, $bw_pgr) = bw_pause_setzen((int) $bw_pt, 'oberflaeche');
        if ($bw_pok) {
            $bw_pl = bw_pause_lesen();
            $bw_meldungen[] = $bw_pl['aktiv'] ? bw_e(sprintf(bw_t('PAUSE.M_GESETZT'), date('d.m.Y H:i', $bw_pl['bis_ts'])))
                                              : bw_e(bw_t('PAUSE.M_AUFGEHOBEN'));
            if (!bw_dienst_pid()) { $bw_meldungen[] = bw_e(bw_t('PAUSE.M_DIENST_STEHT')); }
        } else {
            $bw_fehler[] = bw_e(sprintf(bw_t('PAUSE.FEHLER'), $bw_pgr));
        }
    }
    $bw_tab = 'tab-settings';
}

/* ---------------- Dienst ---------------- */
if ($bw_post && isset($_POST['dienst'])) {
    $bw_was = (string) $_POST['dienst'];
    if (!in_array($bw_was, array('start', 'stop', 'restart'), true)) {
        $bw_fehler[] = bw_t('EINST.FEHLER_DIENST');
    } else {
        list($bw_ok, $bw_aus) = bw_dienst($bw_was);
        if ($bw_ok) { $bw_meldungen[] = sprintf(bw_t('EINST.DIENST_OK'), bw_e($bw_aus)); }
        else { $bw_fehler[] = sprintf(bw_t('EINST.DIENST_FEHL'), bw_e($bw_aus)); }
    }
    $bw_tab = 'tab-settings';
}

/* ---------------- Quellen ---------------- */
if ($bw_post && isset($_POST['vorlage_waehlen'])) {
    $bw_v = $bw_sauber('vorlage');
    $bw_alle = bw_vorlagen();
    if (!isset($bw_alle['vorlagen'][$bw_v])) {
        $bw_fehler[] = bw_t('QUELL.FEHLER_VORLAGE');
    } else {
        /* Eine Vorlage ERGAENZT, sie loescht nicht.
         *
         * Bis 0.9.10 stand hier '$bw_q['felder'] = <Vorlage>' - das hat beim
         * Wechsel der Vorlage JEDE bestehende Zuordnung weggeworfen, auch die
         * eines anderen Weges. Und die Adresse wurde durch den Platzhalter
         * der Vorlage ersetzt: aus einer funktionierenden 192.0.2.16
         * wurde 'http://GATEWAY-ADRESSE/get_livedata_info', und der naechste
         * Abruf endete mit 'Name or service not known'.
         *
         * Am Geraet gemeldet am 18.08.2026. Es ist derselbe Satz wie in
         * REGELN_2 unter 'Speichern-Handler: uebernehmen, was das Formular
         * nicht mitschickt' - hier nur mit einer Vorlage als Taeter.
         *
         * Ab jetzt: nur Groessen fuellen, die noch keinen Weg haben. Was
         * dasteht, bleibt stehen, und die Meldung sagt beide Zahlen.
         */
        $bw_q = bw_quellen();
        $bw_vorl_f = isset($bw_alle['vorlagen'][$bw_v]['felder'])
            ? (array) $bw_alle['vorlagen'][$bw_v]['felder'] : array();
        $bw_hat = isset($bw_q['felder']) && is_array($bw_q['felder'])
            ? $bw_q['felder'] : array();
        $bw_neu_n = 0; $bw_behalten = 0;
        foreach ($bw_vorl_f as $bw_g => $bw_f) {
            if (!empty($bw_hat[$bw_g]['weg'])) { $bw_behalten++; continue; }
            $bw_hat[$bw_g] = $bw_f;
            $bw_neu_n++;
        }
        $bw_q['felder'] = $bw_hat;

        /* Der Name der Vorlage wird nur uebernommen, wenn wenigstens ein
         * Feld aus ihr stammt.
         *
         * Bis 0.9.22 stand er ueber der Schleife und wurde bedingungslos
         * gesetzt. Wer eine zweite Vorlage waehlte, obwohl schon alles
         * eingerichtet war, aenderte damit NUR den Namen - die Oberflaeche
         * nannte danach eine Vorlage, von der kein einziges Feld stammte,
         * und der Reiter Test las daraus eine falsche Ursache ab. Genau
         * dieser Stand lag am 06.09.2026 auf der Anlage:
         * vorlage='ecowitt_mqtt_direkt' bei acht HTTP-Pfaden, 0 von 8
         * lesbar. Gemessen in 7.4 und 8.4 mit vorlagenbruch_probe.py. */
        if ($bw_neu_n > 0) { $bw_q['vorlage'] = $bw_v; }

        /* Die Adresse: ein Platzhalter wird NIE gespeichert, und eine
         * vorhandene Adresse wird nie ueberschrieben. Der Platzhalter steht
         * ohnehin schon im Eingabefeld. */
        $bw_url_neu = (string) (isset($bw_alle['vorlagen'][$bw_v]['http_url'])
            ? $bw_alle['vorlagen'][$bw_v]['http_url'] : '');
        $bw_url_alt = trim((string) (isset($bw_q['http_url']) ? $bw_q['http_url'] : ''));
        $bw_ist_platzhalter = ($bw_url_neu !== ''
            && preg_match('/GATEWAY-ADRESSE|GERAET|BEISPIEL/i', $bw_url_neu));
        if ($bw_url_neu !== '' && !$bw_ist_platzhalter && $bw_url_alt === '') {
            $bw_q['http_url'] = $bw_url_neu;
        }

        if (bw_quellen_speichern($bw_q)) {
            $bw_meldungen[] = sprintf(bw_t('QUELL.VORLAGE_ERGAENZT'),
                                      $bw_neu_n, $bw_behalten);
            if ($bw_url_alt !== '') {
                $bw_meldungen[] = sprintf(bw_t('QUELL.VORLAGE_ADRESSE_BEHALTEN'),
                                          bw_e($bw_url_alt));
            }
        } else {
            $bw_fehler[] = sprintf(bw_t('EINST.FEHLER_SPEICHERN'), bw_e($bw_p['quellen']));
        }
    }
    $bw_tab = 'tab-sources';
}

/* ---------------- Antwort abholen und zuordnen ----------------
 *
 * Die Antwort auf "ich weiss nicht, was in die Felder gehoert". Geholt wird
 * die eingetragene Adresse, aufgelistet wird JEDES Blatt der Antwort mit
 * seinem Pfad, und vorgeschlagen wird nur, was die gemessene
 * Kennungstabelle hergibt. Uebernommen wird nichts ohne den zweiten Klick.
 */
if ($bw_post && (isset($_POST['quellen_erkennen']) || isset($_POST['quellen_uebernehmen']))) {
    $bw_q = bw_quellen();
    $bw_url = trim((string) (isset($bw_q['http_url']) ? $bw_q['http_url'] : ''));
    if ($bw_url === '') {
        $bw_erk_fehler = bw_t('QUELL.ERK_KEINE_ADRESSE');
    } elseif (!preg_match('#^https?://\S{3,200}\z#i', $bw_url)) {
        /* O5 (Durchgang 30.09.2026): der Abruf prueft das Schema SELBST.
         * Bis 0.9.34 las file_get_contents() jede Adresse aus der Datei -
         * eine zurueckgespielte oder von Hand geaenderte
         * quellen_zuordnung.json mit file:///... zeigte hier den Anfang
         * einer beliebigen lesbaren Datei an. */
        $bw_erk_fehler = bw_t('QUELL.FEHLER_URL');
    } else {
        // Eigener Fehler-Aufnehmer statt @: ein eingehaengter Behandler wird
        // vom @-Zeichen nicht aufgehalten (gemessen mit rendern.py).
        $bw_ctx = stream_context_create(array('http' => array(
            'method' => 'GET', 'timeout' => 10, 'ignore_errors' => true,
            'follow_location' => 0, 'max_redirects' => 1)));
        set_error_handler(function () { return true; });
        $bw_roh_neu = file_get_contents($bw_url, false, $bw_ctx);
        restore_error_handler();
        if ($bw_roh_neu === false) {
            $bw_erk_fehler = sprintf(bw_t('QUELL.ERK_NICHT_ERREICHBAR'), bw_e($bw_url));
        } else {
            $bw_dek = json_decode($bw_roh_neu, true);
            if (!is_array($bw_dek)) {
                $bw_erk_fehler = sprintf(bw_t('QUELL.ERK_KEIN_JSON'),
                    bw_e(substr(trim($bw_roh_neu), 0, 200)));
            } else {
                $bw_erk = bw_antwort_erkennen($bw_dek);
            }
        }
    }
    if ($bw_erk_fehler !== '') { $bw_fehler[] = $bw_erk_fehler; }
    if ($bw_erk && isset($_POST['quellen_uebernehmen'])) {
        // Uebernommen wird NUR, was die Erkennung gerade gefunden hat, und
        // nur in die betroffenen Groessen. Alles andere bleibt stehen.
        $bw_qf = isset($bw_q['felder']) && is_array($bw_q['felder']) ? $bw_q['felder'] : array();
        $bw_n = 0;
        foreach ($bw_erk['felder'] as $bw_g => $bw_f) {
            $bw_qf[$bw_g] = array('weg' => 'http', 'pfad' => $bw_f['pfad']);
            if ($bw_f['einheit'] !== '') { $bw_qf[$bw_g]['einheit_quelle'] = $bw_f['einheit']; }
            $bw_n++;
        }
        $bw_q['felder'] = $bw_qf;
        if (bw_quellen_speichern($bw_q)) {
            $bw_meldungen[] = sprintf(bw_t('QUELL.ERK_UEBERNOMMEN'), $bw_n);
        } else {
            $bw_fehler[] = sprintf(bw_t('EINST.FEHLER_SPEICHERN'), bw_e($bw_p['quellen']));
        }
    }
    $bw_tab = 'tab-sources';
}

/* ---------------- Woher kommen die Werte? ---------------- */
if ($bw_post && isset($_POST['weg_speichern'])) {
    $bw_q = bw_quellen();
    $bw_u = trim((string) (isset($_POST['http_url']) ? $_POST['http_url'] : ''));
    if ($bw_u !== '' && !preg_match('#^https?://\S{3,200}$#', $bw_u)) {
        $bw_fehler[] = bw_t('QUELL.FEHLER_URL');
        $bw_eingaben_form = 'quellen_weg';
        $bw_beanstandet[] = 'http_url';
    } else {
        $bw_q['http_url'] = $bw_u;
    }
    $bw_th = trim(preg_replace('/[\x00-\x1F\x7F"\']/', '',
        (string) (isset($_POST['mqtt_thema']) ? $_POST['mqtt_thema'] : '')));
    if ($bw_th !== '' && !preg_match('#^[A-Za-z0-9_/\#+.\-]{1,128}$#', $bw_th)) {
        $bw_fehler[] = bw_t('QUELL.FEHLER_HORCHTHEMA');
        $bw_eingaben_form = 'quellen_weg';
        $bw_beanstandet[] = 'mqtt_thema';
    } else {
        $bw_q['mqtt_thema'] = $bw_th;
    }
    if (!$bw_fehler) {
        if (bw_quellen_speichern($bw_q)) {
            $bw_meldungen[] = bw_t('QUELL.WEG_GESPEICHERT');
        } else {
            $bw_fehler[] = sprintf(bw_t('EINST.FEHLER_SPEICHERN'),
                                   bw_e($bw_p['quellen']));
        }
    }
    $bw_tab = 'tab-sources';
}

/* ---------------- Aus dem Broker vorschlagen ---------------- */
if ($bw_post && (isset($_POST['broker_erkennen']) || isset($_POST['broker_uebernehmen']))) {
    $bw_bro = bw_broker_erkennen();
    if ($bw_bro['themen'] === 0) {
        $bw_fehler[] = bw_t('QUELL.BRO_NICHTS');
    } elseif (isset($_POST['broker_uebernehmen'])) {
        // Wie bei der Vorlage: ERGAENZEN, nicht loeschen.
        $bw_q = bw_quellen();
        $bw_hat = isset($bw_q['felder']) && is_array($bw_q['felder'])
            ? $bw_q['felder'] : array();
        $bw_n = 0;
        foreach ($bw_bro['felder'] as $bw_g => $bw_f) {
            $bw_hat[$bw_g] = array('weg' => 'mqtt', 'thema' => $bw_f['thema'],
                                   'pfad' => $bw_f['pfad']);
            if ($bw_f['einheit'] !== '') {
                $bw_hat[$bw_g]['einheit_quelle'] = $bw_f['einheit'];
            }
            $bw_n++;
        }
        $bw_q['felder'] = $bw_hat;
        if (bw_quellen_speichern($bw_q)) {
            $bw_meldungen[] = sprintf(bw_t('QUELL.BRO_UEBERNOMMEN'), $bw_n);
        } else {
            $bw_fehler[] = sprintf(bw_t('EINST.FEHLER_SPEICHERN'), bw_e($bw_p['quellen']));
        }
    }
    $bw_tab = 'tab-sources';
}

if ($bw_post && isset($_POST['quellen_speichern'])) {
    $bw_q = bw_quellen();
    $bw_url = trim((string) (isset($_POST['http_url']) ? $_POST['http_url'] : ''));
    if ($bw_url !== '' && !preg_match('#^https?://\S{3,200}$#', $bw_url)) {
        $bw_fehler[] = bw_t('QUELL.FEHLER_URL');
        $bw_eingaben_form = 'quellen';
        $bw_beanstandet[] = 'http_url';
    } else {
        $bw_q['http_url'] = $bw_url;
    }
    $bw_felder = array();
    $bw_alle = bw_vorlagen();
    foreach (array_keys(bw_tabelle($bw_alle['groessen'])) as $bw_g) {
        $bw_weg = isset($_POST['weg'][$bw_g]) ? (string) $_POST['weg'][$bw_g] : '';
        if (!in_array($bw_weg, array('', 'mqtt', 'http'), true)) {
            $bw_fehler[] = sprintf(bw_t('QUELL.FEHLER_WEG'), bw_e($bw_g));
            $bw_eingaben_form = 'quellen';
            $bw_beanstandet[] = 'weg[' . $bw_g . ']';
            continue;
        }
        if ($bw_weg === '') { continue; }
        $bw_thema = trim(preg_replace('/[\x00-\x1F\x7F"\']/', '',
            (string) (isset($_POST['thema'][$bw_g]) ? $_POST['thema'][$bw_g] : '')));
        $bw_pfad = trim(preg_replace('/[\x00-\x1F\x7F"\']/', '',
            (string) (isset($_POST['pfad'][$bw_g]) ? $_POST['pfad'][$bw_g] : '')));
        $bw_eh = trim(preg_replace('/[^A-Za-z0-9\/2]/', '',
            (string) (isset($_POST['einheit'][$bw_g]) ? $_POST['einheit'][$bw_g] : '')));
        if ($bw_weg === 'mqtt' && $bw_thema === '') {
            $bw_fehler[] = sprintf(bw_t('QUELL.FEHLER_THEMA'), bw_e($bw_g));
            $bw_eingaben_form = 'quellen';
            $bw_beanstandet[] = 'thema[' . $bw_g . ']';
            continue;
        }
        if ($bw_weg === 'http' && $bw_pfad === '') {
            $bw_fehler[] = sprintf(bw_t('QUELL.FEHLER_PFAD'), bw_e($bw_g));
            $bw_eingaben_form = 'quellen';
            $bw_beanstandet[] = 'pfad[' . $bw_g . ']';
            continue;
        }
        $bw_eintrag = array('weg' => $bw_weg);
        if ($bw_thema !== '') { $bw_eintrag['thema'] = $bw_thema; }
        if ($bw_pfad !== '')  { $bw_eintrag['pfad'] = $bw_pfad; }
        if ($bw_eh !== '')    { $bw_eintrag['einheit_quelle'] = $bw_eh; }
        $bw_felder[$bw_g] = $bw_eintrag;
    }
    if (!$bw_fehler) {
        /* Eine Zuordnung zu einer Groesse, die templates/quellen.json
         * nicht (mehr) fuehrt, wird UEBERNOMMEN statt weggeworfen.
         * Die Tabelle zeigt nur die bekannten Groessen; bis 0.9.18 war
         * jedes Speichern im Reiter Quellen damit ein stiller Loescher
         * fuer alles andere - dieselbe Klasse, gegen die der
         * Vorlagen-Handler weiter oben ausdruecklich abgesichert ist. */
        $bw_alt_f = isset($bw_q['felder']) && is_array($bw_q['felder'])
                  ? $bw_q['felder'] : array();
        $bw_behalten_n = 0;
        foreach ($bw_alt_f as $bw_ag => $bw_af) {
            if (!array_key_exists($bw_ag, bw_tabelle($bw_alle['groessen']))
                && !isset($bw_felder[$bw_ag])) {
                $bw_felder[$bw_ag] = $bw_af;
                $bw_behalten_n++;
            }
        }
        if ($bw_behalten_n > 0) {
            $bw_meldungen[] = sprintf(bw_t('QUELL.FREMD_BEHALTEN'),
                                      $bw_behalten_n);
        }
        $bw_q['felder'] = $bw_felder;
        if (bw_quellen_speichern($bw_q)) { $bw_meldungen[] = bw_t('QUELL.GESPEICHERT'); }
        else { $bw_fehler[] = sprintf(bw_t('EINST.FEHLER_SPEICHERN'), bw_e($bw_p['quellen'])); }
    }
    $bw_tab = 'tab-sources';
}

/* ---------------- Zonen ---------------- */
if ($bw_post && isset($_POST['zonen_speichern'])) {
    $bw_pf = bw_pflanzen();
    $bw_neu = array();
    $bw_schluessel = array();
    $bw_n = isset($_POST['z_name']) ? (array) $_POST['z_name'] : array();
    $bw_geloescht = array();
    foreach ($bw_n as $bw_i => $bw_name) {
        $bw_name = trim(preg_replace('/[\x00-\x1F\x7F"]/', '', (string) $bw_name));
        /* O2 (Durchgang 30.09.2026): der Schluessel wird GEPRUEFT, nicht
         * umgeschrieben. Bis 0.9.34 wurde aus "Beet 1" still "beet1", und
         * ein Schluessel mit 60 Zeichen wurde angenommen - danach wies der
         * Endpunkt die Zone mit ZONE_UNGUELTIG ab, und die eigene Sicherung
         * liess sich nicht mehr zurueckspielen (Pruefbericht Oberflaeche,
         * Befund 2). */
        $bw_s = (isset($_POST['z_schluessel'][$bw_i]) && is_string($_POST['z_schluessel'][$bw_i]))
            ? trim($_POST['z_schluessel'][$bw_i]) : '';
        /* O3 (Durchgang 30.09.2026): geloescht wird nur mit Haken. Bis
         * 0.9.34 genuegte ein geleerter Name - die Zone verschwand samt
         * Becherprobe, ohne Rueckfrage (Befund 3; Regeln/05: "geloescht
         * wird ueber einen Haken, nie durch Leeren"). */
        if (!empty($_POST['z_loeschen'][$bw_i])) {
            if ($bw_s !== '' || $bw_name !== '') {
                $bw_geloescht[] = $bw_name !== '' ? $bw_name : $bw_s;
            }
            continue;
        }
        if ($bw_name === '') {
            if ($bw_s !== '') {
                $bw_fehler[] = sprintf(bw_t('ZONE.FEHLER_NAME_LEER'), bw_e($bw_s));
                $bw_eingaben_form = 'zonen';
                $bw_beanstandet[] = 'z_name[' . $bw_i . ']';
            }
            continue;
        }
        if ($bw_s === '') {
            $bw_fehler[] = sprintf(bw_t('ZONE.FEHLER_SCHLUESSEL'), bw_e($bw_name));
            $bw_eingaben_form = 'zonen';
            $bw_beanstandet[] = 'z_schluessel[' . $bw_i . ']';
            continue;
        }
        if (!preg_match('/^[a-z0-9_-]{1,40}$/', $bw_s)) {
            $bw_fehler[] = sprintf(bw_t('ZONE.FEHLER_SCHLUESSEL_MUSTER'), bw_e($bw_name), bw_e($bw_s));
            $bw_eingaben_form = 'zonen';
            $bw_beanstandet[] = 'z_schluessel[' . $bw_i . ']';
            continue;
        }
        if (isset($bw_schluessel[$bw_s])) {
            $bw_fehler[] = sprintf(bw_t('ZONE.FEHLER_DOPPELT'), bw_e($bw_s));
            $bw_eingaben_form = 'zonen';
            $bw_beanstandet[] = 'z_schluessel[' . $bw_i . ']';
            continue;
        }
        $bw_schluessel[$bw_s] = 1;
        $bw_hol = function ($feld) use ($bw_i, $bw_kommazahl) {
            $a = isset($_POST[$feld]) ? (array) $_POST[$feld] : array();
            return $bw_kommazahl(trim(preg_replace('/[\x00-\x1F\x7F"\']/', '',
                (string) (isset($a[$bw_i]) ? $a[$bw_i] : ''))));
        };
        $bw_fl = $bw_hol('z_flaeche');
        if ($bw_fl !== '' && (!is_numeric($bw_fl) || (float) $bw_fl < 0 || (float) $bw_fl > 100000)) {
            $bw_fehler[] = sprintf(bw_t('ZONE.FEHLER_FLAECHE'), bw_e($bw_name));
            $bw_eingaben_form = 'zonen';
            $bw_beanstandet[] = 'z_flaeche[' . $bw_i . ']';
            continue;
        }
        $bw_bep = preg_replace('/[^a-z_]/', '', strtolower($bw_hol('z_bepflanzung')));
        $bw_bod = preg_replace('/[^a-z_]/', '', strtolower($bw_hol('z_boden')));
        $bw_bepd = isset($bw_pf['bepflanzung'][$bw_bep]) ? $bw_pf['bepflanzung'][$bw_bep] : null;
        $bw_bodd = isset($bw_pf['boden'][$bw_bod]) ? $bw_pf['boden'][$bw_bod] : null;
        if ($bw_bepd === null || $bw_bodd === null) {
            $bw_fehler[] = sprintf(bw_t('ZONE.FEHLER_AUSWAHL'), bw_e($bw_name));
            $bw_eingaben_form = 'zonen';
            $bw_beanstandet[] = 'z_bepflanzung[' . $bw_i . ']';
            $bw_beanstandet[] = 'z_boden[' . $bw_i . ']';
            continue;
        }
        $bw_rate = $bw_hol('z_rate');
        if ($bw_rate !== '' && (!is_numeric($bw_rate) || (float) $bw_rate < 0 || (float) $bw_rate > 200)) {
            $bw_fehler[] = sprintf(bw_t('ZONE.FEHLER_RATE'), bw_e($bw_name));
            $bw_eingaben_form = 'zonen';
            $bw_beanstandet[] = 'z_rate[' . $bw_i . ']';
            continue;
        }
        // Mikroklima-Faktor. Leer heisst 1,0 - und das ist der Regelfall.
        $bw_mk = $bw_hol('z_mikroklima');
        if ($bw_mk !== '' && (!is_numeric($bw_mk) || (float) $bw_mk < 0.3 || (float) $bw_mk > 1.5)) {
            $bw_fehler[] = sprintf(bw_t('ZONE.FEHLER_MIKRO'), bw_e($bw_name));
            $bw_eingaben_form = 'zonen';
            $bw_beanstandet[] = 'z_mikroklima[' . $bw_i . ']';
            continue;
        }
        /* 0.9.49: Datum Aussaat/Pflanzung, roh geprueft ($bw_hol wuerde ein Komma umschreiben). Leer heisst fester Kc. */
        $bw_pd_roh = (isset($_POST['z_pflanzdatum'][$bw_i]) && is_string($_POST['z_pflanzdatum'][$bw_i]))
            ? trim($_POST['z_pflanzdatum'][$bw_i]) : '';
        $bw_pd = $bw_pd_roh === '' ? '' : bw_pflanzdatum_lesen($bw_pd_roh);
        if ($bw_pd === null) {
            $bw_fehler[] = sprintf(bw_t('ZONE.FEHLER_PFLANZDATUM'), bw_e($bw_name));
            $bw_eingaben_form = 'zonen';
            $bw_beanstandet[] = 'z_pflanzdatum[' . $bw_i . ']';
            continue;
        }
        if ($bw_pd !== '' && !bw_bepflanzung_hat_phasen($bw_bep)) {
            $bw_fehler[] = sprintf(bw_t('ZONE.FEHLER_PFLANZDATUM_OHNE_PHASEN'), bw_e($bw_name));
            $bw_eingaben_form = 'zonen';
            $bw_beanstandet[] = 'z_pflanzdatum[' . $bw_i . ']';
            continue;
        }
        $bw_alt = bw_zone($bw_s);

        /* ---- neu in 0.9.7; O2 (Durchgang 30.09.2026): ABWEISEN ----
         *
         * Bis 0.9.34 wurden diese Felder ZURECHTGERUECKT: "abc" als Dauer
         * wurde 0, eine Pflanzenhoehe -3 wurde 0, ein Abfluss 7 wurde 0, ein
         * Sensorgewicht 5 blieb beim alten Wert, eine unbekannte Giessart
         * wurde 'minuten', θFC 0,9 wurde leer - gespeichert mit "Die Zonen
         * wurden gespeichert" und ohne eine Beanstandung (Pruefbericht
         * Oberflaeche, Befund 2). Jetzt wird jedes unlesbare oder zu grosse
         * Feld mit Namen beanstandet, und die Zonentabelle bleibt, wie sie
         * war. Leer (bei Dauer, Pflanzenhoehe und den Bodenwerten auch 0)
         * heisst weiter 'nichts eingetragen'. Die Grenzen stehen EINMAL in
         * bw_zonen_grenzen() - dieselben prueft das Zurueckspielen (O5).
         */
        $bw_fein_fehler = array();
        /* X-2: welches Formularfeld beanstandet wurde. */
        $bw_fein_felder = array();
        $bw_fein_name = array('dauer_s' => 'z_dauer', 'hoehe_pflanze' => 'z_hoehe_pflanze',
                              'abfluss' => 'z_abfluss', 'sensor_gewicht' => 'z_sensor_gewicht',
                              'theta_fc_eigen' => 'z_theta_fc', 'theta_wp_eigen' => 'z_theta_wp');
        $bw_fein = function ($k, $roh, $titel) use (&$bw_fein_fehler, &$bw_fein_felder, $bw_fein_name) {
            if ($roh === '') { return null; }
            if (!bw_zonen_zahl_taugt($k, $roh)) {
                $bw_fein_fehler[] = $titel;
                if (isset($bw_fein_name[$k])) { $bw_fein_felder[] = $bw_fein_name[$k]; }
                return null;
            }
            $g = bw_zonen_grenzen();
            if ($g[$k][2] && (float) $roh == 0.0) { return null; }
            return (float) $roh;
        };
        $bw_klar = function ($schl) {
            return trim(strip_tags(html_entity_decode(bw_t($schl), ENT_QUOTES, 'UTF-8')));
        };
        $bw_dauer = $bw_fein('dauer_s', $bw_hol('z_dauer'), $bw_klar('ZONE.T_DAUER'));
        $bw_hpf   = $bw_fein('hoehe_pflanze', $bw_hol('z_hoehe_pflanze'), $bw_klar('ZONE.T_HOEHE_PFLANZE'));
        $bw_abf   = $bw_fein('abfluss', $bw_hol('z_abfluss'), $bw_klar('ZONE.T_ABFLUSS'));
        $bw_sgw   = $bw_fein('sensor_gewicht', $bw_hol('z_sensor_gewicht'), $bw_klar('ZONE.T_SENSOR_GEWICHT'));
        // Eigene Bodenwerte aus einer Bodenprobe. pflanzen.json sagt seit
        // jeher zu: "wer es genau will, laesst eine Bodenprobe untersuchen
        // und traegt die Werte von Hand ein - das Feld dafuer gibt es". Es
        // gab es nicht. Jetzt gibt es zwei, und sie schlagen die Bodenart.
        $bw_tfc = $bw_fein('theta_fc_eigen', $bw_hol('z_theta_fc'), $bw_klar('ZONE.T_THETA_FC'));
        $bw_twp = $bw_fein('theta_wp_eigen', $bw_hol('z_theta_wp'), $bw_klar('ZONE.T_THETA_WP'));
        $bw_gart  = (isset($_POST['z_giess_art'][$bw_i]) && is_string($_POST['z_giess_art'][$bw_i]))
            ? $_POST['z_giess_art'][$bw_i] : 'minuten';
        if (!in_array($bw_gart, array('minuten', 'durchlaeufe', 'mm'), true)) {
            $bw_fein_fehler[] = $bw_klar('ZONE.T_GIESS_ART');
            $bw_fein_felder[] = 'z_giess_art';
        }
        if ($bw_fein_fehler) {
            $bw_fehler[] = sprintf(bw_t('ZONE.FEHLER_FEIN'), bw_e($bw_name),
                                   bw_e(implode(', ', $bw_fein_fehler)));
            $bw_eingaben_form = 'zonen';
            foreach ($bw_fein_felder as $bw_ff) { $bw_beanstandet[] = $bw_ff . '[' . $bw_i . ']'; }
            continue;
        }
        if ($bw_tfc !== null && $bw_twp !== null && $bw_twp >= $bw_tfc) {
            $bw_fehler[] = sprintf(bw_t('ZONE.FEHLER_THETA'), bw_e($bw_name));
            $bw_eingaben_form = 'zonen';
            $bw_beanstandet[] = 'z_theta_fc[' . $bw_i . ']';
            $bw_beanstandet[] = 'z_theta_wp[' . $bw_i . ']';
            $bw_tfc = null; $bw_twp = null;
        }
        $bw_gth = trim(preg_replace('/[\x00-\x1F\x7F"\']/', '',
            (string) (isset($_POST['z_giess_thema'][$bw_i]) ? $_POST['z_giess_thema'][$bw_i] : '')));
        // Ein Rueckmeldethema ohne Becherprobe kann nicht wirken - die Hoehe
        // entsteht aus Laufzeit MAL gemessener Rate. Gemeldet, nicht
        // blockiert: der Anwender traegt die Becherprobe gleich danach ein.
        if ($bw_gth !== '' && $bw_gart !== 'mm' && empty($bw_alt['rate_gemessen'])) {
            // HINWEIS, nicht Beanstandung.
            //
            // Bis 0.9.8 landete dieser Satz in $bw_fehler - und weil der
            // Handler nur speichert, wenn diese Liste leer ist, verhinderte
            // ein blosser Hinweis das Speichern der GANZEN Zonentabelle. Der
            // Anwender haette das Rueckmeldethema nie eintragen koennen, ohne
            // vorher die Becherprobe zu machen, obwohl beides in beliebiger
            // Reihenfolge geht. REGELN_2: melden, nicht blockieren.
            $bw_meldungen[] = sprintf(bw_t('ZONE.HINWEIS_GIESS_OHNE_RATE'), bw_e($bw_name));
        }
        /* Gardena-1 (Verbesserungsbau 01.10.2026): die Ausgabeart der Zone.
         * Ab Werk "loxone"; "gardena" braucht den Geraetenamen. Geprueft
         * wird der rohe Wert (Nr. 19), nur Leerraum am Rand faellt weg. */
        $bw_aus = (isset($_POST['z_ausgabe'][$bw_i]) && is_string($_POST['z_ausgabe'][$bw_i]))
            ? $_POST['z_ausgabe'][$bw_i] : 'loxone';
        $bw_gv = (isset($_POST['z_gardena_ventil'][$bw_i]) && is_string($_POST['z_gardena_ventil'][$bw_i]))
            ? trim($_POST['z_gardena_ventil'][$bw_i]) : '';
        if (!in_array($bw_aus, array('loxone', 'gardena'), true)) {
            $bw_fehler[] = sprintf(bw_t('ZONE.FEHLER_AUSGABE'), bw_e($bw_name));
            $bw_eingaben_form = 'zonen';
            $bw_beanstandet[] = 'z_ausgabe[' . $bw_i . ']';
            continue;
        }
        if ($bw_aus === 'gardena' && $bw_gv === '') {
            $bw_fehler[] = sprintf(bw_t('ZONE.FEHLER_GARDENA_OHNE_VENTIL'), bw_e($bw_name));
            $bw_eingaben_form = 'zonen';
            $bw_beanstandet[] = 'z_gardena_ventil[' . $bw_i . ']';
            continue;
        }
        if (!bw_gardena_ventil_taugt($bw_gv, true)) {
            $bw_fehler[] = sprintf(bw_t('ZONE.FEHLER_GARDENA_VENTIL'), bw_e($bw_name));
            $bw_eingaben_form = 'zonen';
            $bw_beanstandet[] = 'z_gardena_ventil[' . $bw_i . ']';
            continue;
        }
        /* 0.9.52: Wichtigkeit (0 = automatisch) und Durchfluss (leer = nicht gemessen), roh geprueft. */
        $bw_wi = (isset($_POST['z_wichtigkeit'][$bw_i]) && is_string($_POST['z_wichtigkeit'][$bw_i]))
            ? $_POST['z_wichtigkeit'][$bw_i] : '0';
        if (!in_array($bw_wi, array('0', '1', '2', '3'), true)) {
            $bw_fehler[] = sprintf(bw_t('ZONE.FEHLER_WICHTIGKEIT'), bw_e($bw_name));
            $bw_eingaben_form = 'zonen';
            $bw_beanstandet[] = 'z_wichtigkeit[' . $bw_i . ']';
            continue;
        }
        $bw_df = str_replace(',', '.', trim((string) (isset($_POST['z_durchfluss'][$bw_i]) && is_string($_POST['z_durchfluss'][$bw_i])
            ? $_POST['z_durchfluss'][$bw_i] : '')));
        if ($bw_df !== '' && (!preg_match('/^[0-9]{1,4}(\.[0-9]{1,2})?$/', $bw_df) || !bw_zonen_zahl_taugt('durchfluss_lmin', $bw_df))) {
            $bw_fehler[] = sprintf(bw_t('ZONE.FEHLER_DURCHFLUSS'), bw_e($bw_name));
            $bw_eingaben_form = 'zonen';
            $bw_beanstandet[] = 'z_durchfluss[' . $bw_i . ']';
            continue;
        }
        $bw_regner = preg_replace('/[^a-z_]/', '', strtolower($bw_hol('z_regner')));
        // Regnertyp: nur ein STARTWERT, und nur wenn noch keine Rate dasteht.
        // Er ueberschreibt niemals eine Becherprobe - der Katalogwert weicht
        // je nach Duesen und Druck regelmaessig um die Haelfte ab.
        if ($bw_rate === '' && $bw_regner !== ''
            && isset($bw_pf['regner'][$bw_regner]['mmh'])) {
            $bw_rate = (string) (float) $bw_pf['regner'][$bw_regner]['mmh'];
        }

        $bw_neu[] = array(
            'schluessel'   => $bw_s,
            'name'         => $bw_name,
            'flaeche'      => $bw_fl !== '' ? (float) $bw_fl : 0.0,
            'bepflanzung'  => $bw_bep,
            'boden'        => $bw_bod,
            'kc'           => (float) $bw_bepd['kc'],
            'zr'           => (float) $bw_bepd['zr'],
            'p'            => (float) $bw_bepd['p'],
            'theta_fc'     => $bw_tfc !== null ? $bw_tfc : (float) $bw_bodd['theta_fc'],
            'theta_wp'     => $bw_twp !== null ? $bw_twp : (float) $bw_bodd['theta_wp'],
            'theta_fc_eigen' => $bw_tfc !== null ? $bw_tfc : 0.0,
            'theta_wp_eigen' => $bw_twp !== null ? $bw_twp : 0.0,
            'rate_mmh'     => $bw_rate !== '' ? (float) $bw_rate : 0.0,
            'mikroklima'   => $bw_mk !== '' ? (float) $bw_mk : 1.0,
            'pflanzdatum'  => $bw_pd,     // 0.9.49
            /* Wer die Rate leert, nimmt die Becherprobe zurueck. Das
             * Merkmal aus $bw_alt zu uebernehmen ist richtig (es steht
             * in keinem Formularfeld) - aber nicht fuer eine Rate von
             * null: die Zone zeigte sonst 'aus eigenen Messwerten' mit
             * dem alten Datum bei einer Rate, die es nicht mehr gibt. */
            'rate_gemessen' => $bw_rate === '' ? 0
                : (int) (isset($bw_alt['rate_gemessen']) ? $bw_alt['rate_gemessen'] : 0),
            'im_zyklus'    => !empty($_POST['z_zyklus'][$bw_i]) ? 1 : 0,
            'feuchte_thema' => trim(preg_replace('/[\x00-\x1F\x7F"\']/', '',
                (string) (isset($_POST['z_feuchte'][$bw_i]) ? $_POST['z_feuchte'][$bw_i] : ''))),
            'sensor_gewicht' => $bw_sgw !== null ? $bw_sgw
                : (float) (isset($bw_alt['sensor_gewicht']) ? $bw_alt['sensor_gewicht'] : 0.5),
            'dr'           => (float) (isset($bw_alt['dr']) ? $bw_alt['dr'] : 0.0),
            // ---- neu in 0.9.7 ----
            'regner'        => $bw_regner,
            'dauer_s'       => $bw_dauer !== null ? (int) $bw_dauer : 0,
            'hoehe_pflanze' => $bw_hpf !== null ? $bw_hpf : 0.0,
            'abfluss'       => $bw_abf !== null ? $bw_abf : 0.0,
            'giess_thema'   => $bw_gth,
            'giess_art'     => $bw_gart,
            // Das Datum der Becherprobe stand bis 0.9.6 zwar in der Datei,
            // fehlte hier aber - und dieser Handler baut die Zone von Grund
            // auf neu. Jedes Speichern der Zonentabelle hat es also still
            // geloescht. Genau die Fehlerklasse, die in REGELN_2 unter
            // "Speichern-Handler: uebernehmen, was das Formular nicht
            // mitschickt" steht.
            'rate_gemessen_am' => $bw_rate === '' ? ''
                : (string) (isset($bw_alt['rate_gemessen_am'])
                    ? $bw_alt['rate_gemessen_am'] : ''),
        );
        /* Gardena-1: nur, was vom Werk abweicht - eine Zone ueber Loxone
         * steht in zonen.json wie bisher. */
        if ($bw_aus === 'gardena') { $bw_neu[count($bw_neu) - 1]['ausgabe'] = 'gardena'; }
        if ($bw_gv !== '') { $bw_neu[count($bw_neu) - 1]['gardena_ventil'] = $bw_gv; }
        /* 0.9.52: nur, was vom Werk abweicht - eine Zone ohne Angabe steht in zonen.json wie bisher. */
        if ((int) $bw_wi > 0) { $bw_neu[count($bw_neu) - 1]['wichtigkeit'] = (int) $bw_wi; }
        if ($bw_df !== '' && (float) $bw_df > 0) { $bw_neu[count($bw_neu) - 1]['durchfluss_lmin'] = (float) $bw_df; }
    }
    if (!$bw_fehler) {
        if ($bw_geloescht) {
            $bw_meldungen[] = sprintf(bw_t('ZONE.GELOESCHT'), bw_e(implode(', ', $bw_geloescht)));
        }
        if (bw_zonen_speichern($bw_neu)) { $bw_meldungen[] = bw_t('ZONE.GESPEICHERT'); }
        else { $bw_fehler[] = sprintf(bw_t('EINST.FEHLER_SPEICHERN'), bw_e($bw_p['zonen'])); }
    }
    $bw_tab = 'tab-zones';
}

/* ---------------- Becherprobe ----------------
 *
 * Ausgeloest wird am KNOPF, nicht am Auswahlfeld: 'becher' geht bei
 * jedem Absenden dieses Formulars mit, ein zweiter Knopf darin haette
 * die Becherprobe also mitgefeuert. Alle uebrigen Handler haengen
 * ebenfalls am Knopfnamen. */
if ($bw_post && isset($_POST['becher_senden'])) {
    $bw_s = preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $_POST['becher']));
    $bw_mm = $bw_kommazahl($bw_sauber('becher_mm'));
    $bw_min = $bw_kommazahl($bw_sauber('becher_min'));
    $bw_zone = bw_zone($bw_s);
    if ($bw_zone === null) {
        $bw_fehler[] = bw_t('ZONE.FEHLER_UNBEKANNT');
        $bw_eingaben_form = 'becher';
        $bw_beanstandet[] = 'becher';
    } elseif (!is_numeric($bw_mm) || !is_numeric($bw_min)
              || (float) $bw_mm <= 0 || (float) $bw_min <= 0) {
        $bw_fehler[] = bw_t('ZONE.FEHLER_BECHER');
        $bw_eingaben_form = 'becher';
        if (!is_numeric($bw_mm) || (float) $bw_mm <= 0) { $bw_beanstandet[] = 'becher_mm'; }
        if (!is_numeric($bw_min) || (float) $bw_min <= 0) { $bw_beanstandet[] = 'becher_min'; }
    } else {
        $bw_rate = bw_becherprobe((float) $bw_mm, (float) $bw_min);
        $bw_liste = array();
        foreach (bw_zonen() as $bw_z) {
            if ($bw_z['schluessel'] === $bw_s) {
                $bw_z['rate_mmh'] = round($bw_rate, 2);
                $bw_z['rate_gemessen'] = 1;
                $bw_z['rate_gemessen_am'] = date('Y-m-d');
            }
            $bw_liste[] = $bw_z;
        }
        if (bw_zonen_speichern($bw_liste)) {
            $bw_meldungen[] = sprintf(bw_t('ZONE.BECHER_OK'), bw_e($bw_zone['name']), $bw_rate);
        } else {
            $bw_fehler[] = sprintf(bw_t('EINST.FEHLER_SPEICHERN'), bw_e($bw_p['zonen']));
        }
    }
    $bw_tab = 'tab-zones';
}

/* ---------------- Token, Test, Log ---------------- */
if ($bw_post && isset($_POST['token_neu'])) {
    $bw_cfg = bw_config();
    $bw_cfg['aktionstoken'] = bw_token_erzeugen();
    if (bw_config_speichern($bw_cfg)) { $bw_meldungen[] = bw_t('LOX.TOKEN_NEU'); }
    else { $bw_fehler[] = sprintf(bw_t('EINST.FEHLER_SPEICHERN'), bw_e($bw_p['config'])); }
    $bw_tab = 'tab-loxone';
}
if ($bw_post && isset($_POST['log_leeren'])) {
    /* O3 (Durchgang 30.09.2026): nur mit Bestaetigungshaken (Regeln/04).
     * O4: "geleert" nur, wenn geschrieben wurde - bis 0.9.34 kam die
     * Meldung auch, wenn an der Stelle der Logdatei ein Ordner stand
     * (Pruefbericht Oberflaeche, Befunde 3 und 4). */
    if (empty($_POST['log_bestaetigt'])) {
        $bw_fehler[] = bw_t('LOG.FEHLER_HAKEN');
    } else {
        @mkdir(dirname($bw_p['log']), 0775, true);
        $bw_klar = trim(strip_tags(html_entity_decode(bw_t('LOG.GELEERT'), ENT_QUOTES, 'UTF-8')));
        if (@file_put_contents($bw_p['log'], '[' . date('Y-m-d H:i:s') . '] ' . $bw_klar . "\n") === false) {
            $bw_misserfolg[] = sprintf(bw_t('LOG.NICHT_GELEERT'), bw_e($bw_p['log']));
        } else {
            $bw_meldungen[] = bw_t('LOG.GELEERT');
        }
    }
    $bw_tab = 'tab-log';
}
if ($bw_post && isset($_POST['test'])) {
    list($bw_stand, $bw_text) = bw_test_aktion((string) $_POST['test']);
    if ($bw_stand === 1) { $bw_ausgabe = $bw_text; }
    else { $bw_fehler[] = bw_e($bw_text); }
    $bw_tab = 'tab-test';
}
if ($bw_post && isset($_POST['selbsttest'])) {
    $bw_ausgabe = bw_selbsttest_ausgabe();
    $bw_tab = 'tab-test';
}
/* Nr. 36 b: die Testansage. Ins Protokoll nur die Kurzform ohne Text und Token;
 * die Meldung reist mit der Einmalmeldung, F5 spricht nicht erneut (PRG). */
/* Welle Mehrfach-Ziele (Sprachmodul 1.2.1): die Knoepfe "Testansage an Ziel n" schicken ansage_test_ziel=n - es spricht
 * nur dieses Ziel; der bisherige Knopf spricht an alle Ziele gleichzeitig. Eine unbrauchbare Nummer spricht nichts. */
/* 0.9.63: Testmeldung an SignalBot (Knopf unter den Ansage-Regeln). */
if ($bw_post && isset($_POST['meld_test'])) {
    list($meld_ok, $meld_satz) = bw_meld_test();
    if ($meld_ok) { $bw_meldungen[] = bw_e($meld_satz); } else { $bw_misserfolg[] = bw_e($meld_satz); }
    $bw_tab = 'tab-test';
}
if ($bw_post && (isset($_POST['ansage_test']) || isset($_POST['ansage_test_ziel']))) {
    $bw_tk = bw_ansage_k();
    $bw_tnur = (isset($_POST['ansage_test_ziel']) && bw_mit_zielen()) ? ansage_test_ziel($_POST) : 0;
    if (isset($_POST['ansage_test_ziel']) && $bw_tnur === 0) {
        $bw_tr = array('stand' => 0, 'kennung' => 'ZIEL_UNBEKANNT|-', 'art' => '-', 'http' => 0, 'zeile' => '', 'zeichen' => 0);
    } elseif ($bw_tnur >= 1) {
        $bw_tr = ansage_testansage(bw_ansage_vor_ort(), $bw_tk, $bw_tnur);
    } else {
        $bw_tr = ansage_testansage(bw_ansage_vor_ort(), $bw_tk);
    }
    bw_log('Testansage' . ($bw_tnur >= 1 ? ' an Ziel ' . $bw_tnur : '') . ': ' . ansage_kurz($bw_tr));
    if ($bw_tr['stand'] === 1) {
        $bw_meldungen[] = bw_e(bw_t('TEST.M_ANSAGE_TEST_OK'));
    } elseif ($bw_tr['stand'] === -1) {
        $bw_meldungen[] = sprintf(bw_e(bw_t('TEST.M_ANSAGE_TEST_NICHTS')),
                                  bw_e(ansage_kennung_text($bw_tr['kennung'], $bw_tk)));
    } else {
        $bw_misserfolg[] = sprintf(bw_e(bw_t('TEST.M_ANSAGE_TEST_FEHL')),
                                   bw_e(ansage_kennung_text($bw_tr['kennung'], $bw_tk)));
    }
    $bw_tab = 'tab-test';
}

/* ---------------- Einstellungen sichern ----------------
 *
 * Ausgegeben wird die VOLLE Konfiguration - samt Aktionstoken. Ohne ihn
 * stuenden nach dem Zurueckspielen alle Felder richtig, und das Plugin
 * kaeme trotzdem nicht an die Anlage; die Datei waere wertlos. Damit
 * traegt sie ein Geheimnis, und der Hinweis am Knopf sagt das.
 *
 * Seit 0.9.57 baut das gemeinsame Sicherungsmodul Kopf und Inhalt
 * (bw_sicherung_bauen(), Beschreibung bw_sicherung_beschreibung()): _hinweis,
 * _plugin = LoxBerry-Plugin-Bewaesserung, _fassung, _stand, bei Bedarf
 * _warnung (X-3: das eigene Zurueckspielen wiese die Datei ab - nur Namen,
 * nie Werte), danach jede Einstellung oben und die Teile zonen und quellen.
 * Bis 0.9.56 lagen die Einstellungen unter "config", ohne _plugin. */
if ($bw_post && isset($_POST['bw_sichern'])) {
    $bw_js = sicherung_json(bw_sicherung_bauen());
    if ($bw_js !== '') {
        while (ob_get_level() > 0) { @ob_end_clean(); }
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="bewaesserung_einstellungen_'
               . date('Ymd_His') . '.json"');
        echo $bw_js;
        exit;
    }
    $bw_fehler[] = bw_t('EINST.SICH_SCHREIBFEHLER');
}

/* ---------------- Einstellungen zurueckspielen ----------------
 *
 * Seit 0.9.57 ueber das gemeinsame Sicherungsmodul, in jeder Linie gleich.
 * sicherung_eingang() prueft zuerst den Haken zurueck_ok (ohne ihn wird nichts
 * gelesen und nichts geaendert), dann is_uploaded_file() - ohne diese Pruefung
 * liesse sich jede Datei des Servers unterschieben - und die Groesse (256 KB
 * wie bisher). sicherung_zurueckspielen() liest (eine Sicherung 0.9.22 bis
 * 0.9.56 erkennt es am Merkmal, packt "config" aus und laesst zonen und
 * quellen daneben stehen), prueft jeden Wert, verwirft Unbekanntes mit Namen
 * und aendert bei einer Beanstandung gar nichts - auch nicht an Zonen und
 * Quellenzuordnung. Gespeichert wird genau der Stand, den das Modul liefert
 * (bw_config_speichern() zieht die Zweitschrift, das alte MQTT-Praefix und
 * die Abodatei mit); danach im Rueckruf 'nachziehen' die Teile, die in der
 * Datei stehen, jeder mit gelesenem Rueckgabewert, und der Satz zum Dienst.
 *
 * Dieser Zweig stand bis 0.9.18 als einziger schreibender Handler HINTER dem
 * Ladeblock. Er schrieb die Datei, aber $bw_cfg und $bw_token im Speicher
 * blieben die alten: die Seite meldete 'uebernommen' und zeigte daneben an
 * sechzehn Stellen die Werte von vorher, samt altem Token in der
 * Loxone-Adresse. Deshalb steht er bei den uebrigen Handlern. */
if ($bw_post && isset($_POST['bw_zurueck'])) {
    $bw_sb = bw_sicherung_beschreibung();
    list($bw_sroh, $bw_sr) = sicherung_eingang($bw_sb, $_POST, $_FILES, 'bw_sicherung');
    if ($bw_sr === null) {
        $bw_sb['speichern'] = function ($neu) { return bw_config_speichern($neu); };
        $bw_sb['zweitschrift'] = function () {
            $p = bw_paths();
            return array($p['config'], $p['sicherung']);
        };
        $bw_sb['nachziehen'] = function ($neu, $jetzt, $r) use (&$bw_fehler, $bw_p) {
            $h = array();
            /* Die beiden anderen Teile, jeder mit gelesenem Rueckgabewert. Sie
             * sind zu diesem Zeitpunkt bereits geprueft - sonst haette das Modul
             * gar nicht gespeichert. Ein Teil, der in der Datei fehlt, bleibt. */
            if (isset($r['teile']['zonen']) && is_array($r['teile']['zonen'])) {
                if (bw_zonen_speichern($r['teile']['zonen'])) {
                    $h[] = sprintf(bw_t('EINST.SICH_ZONEN_OK'), count($r['teile']['zonen']));
                } else {
                    $bw_fehler[] = sprintf(bw_t('EINST.FEHLER_SPEICHERN'), bw_e($bw_p['zonen']));
                }
            }
            if (isset($r['teile']['quellen']) && is_array($r['teile']['quellen'])) {
                $q = $r['teile']['quellen'];
                if (bw_quellen_speichern($q)) {
                    $h[] = sprintf(bw_t('EINST.SICH_QUELLEN_OK'),
                                   count(isset($q['felder']) && is_array($q['felder']) ? $q['felder'] : array()));
                } else {
                    $bw_fehler[] = sprintf(bw_t('EINST.FEHLER_SPEICHERN'), bw_e($bw_p['quellen']));
                }
            }
            /* Der Dienst rechnet mit Zonen und Zuordnung. Er merkt die
             * Aenderung von selbst (_stand_der_dateien beobachtet beide
             * Dateien), aber der Anwender soll es lesen. */
            $h[] = bw_t('EINST.SICH_DIENST');
            return $h;
        };
        $bw_sb['log'] = 'bw_log';
        $bw_sr = sicherung_zurueckspielen($bw_sb, $bw_sroh);
    }
    /* Die Saetze des Moduls sind maskiert; die Meldungen dieser Seite werden roh ausgegeben. */
    $bw_sm = sicherung_meldungen($bw_sb, $bw_sr);
    foreach ($bw_sm['hinweise'] as $bw_s) {
        $bw_meldungen[] = $bw_s;
    }
    foreach ($bw_sm['fehler'] as $bw_s) {
        $bw_fehler[] = $bw_s;
    }
    $bw_tab = 'tab-settings';
}

/* ---------------- O1: Post/Redirect/Get ----------------
 *
 * Jeder POST endet hier mit 303 und einer Einmalmeldung (bw_lib.php,
 * bw_einmalmeldung_*). Die Downloads (Vorlage, Sicherung) sind schon
 * vorher mit exit fertig. Laesst sich die Einmalmeldung nicht schreiben
 * (Datenordner nicht beschreibbar), bleibt es beim Verhalten bis 0.9.34:
 * die Seite antwortet direkt - lieber eine Meldung mit F5-Risiko als eine
 * stumme Umleitung. Auch eine Abweisung durch den Wachposten geht diesen
 * Weg. */
if ($bw_post) {
    $bw_merk = array('meldungen' => $bw_meldungen, 'fehler' => $bw_fehler,
                     'misserfolg' => $bw_misserfolg, 'ausgabe' => $bw_ausgabe,
                     'erk' => $bw_erk, 'erk_fehler' => $bw_erk_fehler,
                     'bro' => $bw_bro, 'tab' => $bw_tab,
                     /* X-2 */
                     'eingaben' => bw_eingaben_sammeln($bw_eingaben_form, $bw_beanstandet));
    if (bw_einmalmeldung_schreiben($bw_merk)) {
        header('Location: index.php?form=' . substr($bw_tab, 4), true, 303);
        exit;
    }
    /* X-2: auch ohne Umleitung (Einmalmeldung nicht schreibbar) die
     * Eingaben zeigen. */
    bw_eingaben_setzen($bw_merk['eingaben']);
} elseif ((isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : '') === 'GET') {
    $bw_em = bw_einmalmeldung_holen();
    if ($bw_em) {
        $bw_liste_oder_leer = function ($d, $k) {
            return (isset($d[$k]) && is_array($d[$k])) ? array_values(array_filter($d[$k], 'is_string')) : array();
        };
        $bw_meldungen = $bw_liste_oder_leer($bw_em, 'meldungen');
        $bw_fehler = $bw_liste_oder_leer($bw_em, 'fehler');
        $bw_misserfolg = $bw_liste_oder_leer($bw_em, 'misserfolg');
        $bw_ausgabe = isset($bw_em['ausgabe']) && is_string($bw_em['ausgabe']) ? $bw_em['ausgabe'] : '';
        $bw_erk = isset($bw_em['erk']) && is_array($bw_em['erk']) ? $bw_em['erk'] : null;
        $bw_erk_fehler = isset($bw_em['erk_fehler']) && is_string($bw_em['erk_fehler']) ? $bw_em['erk_fehler'] : '';
        $bw_bro = isset($bw_em['bro']) && is_array($bw_em['bro']) ? $bw_em['bro'] : null;
        if (isset($bw_em['tab']) && is_string($bw_em['tab']) && preg_match($bw_muster, $bw_em['tab'])) {
            $bw_tab = $bw_em['tab'];
        }
        /* X-2: nach einer Beanstandung die eingetippten Werte zeigen. */
        if (isset($bw_em['eingaben']) && is_array($bw_em['eingaben'])) {
            bw_eingaben_setzen($bw_em['eingaben']);
            if (bw_eingaben_aktiv() !== '') {
                $bw_meldungen[] = bw_t('ALLG.EINGABEN_ZURUECK');
            }
        }
    }
}

/* ---------------- Laden ---------------- */
$bw_cfg = bw_config();
$bw_token = bw_token();
$bw_zonen = bw_zonen();
$bw_q = bw_quellen();
$bw_vorl = bw_vorlagen();
$bw_pf = bw_pflanzen();
$bw_a = bw_abbild();
$bw_pid = bw_dienst_pid();
$bw_alter = bw_alter();
$bw_plan = isset($bw_a['plan']) && is_array($bw_a['plan']) ? $bw_a['plan'] : array();

$bw_rahmen = class_exists('LBWeb', false) && method_exists('LBWeb', 'lbheader');


if ($bw_rahmen) {
    require_once __DIR__ . '/fassung.php';   // Fassung im Titel: gemeinsames Stueck fassung.php (21.11.2026)
    LBWeb::lbheader(plugin_kopftitel(bw_t('ALLG.TITEL'), __DIR__), 'https://www.fao.org/3/x0490e/x0490e00.htm', 'help.html');
}

?>
<style>
.sm-wrap { max-width: 980px; margin: 0 auto; font-family: -apple-system, 'Segoe UI', Roboto, sans-serif; color: #333; }
.sm-wrap, .sm-wrap *, .sm-tabs, .sm-tabs * { text-shadow: none !important; }
.sm-wrap h2 { color: #6dac20; margin: 24px 0 10px; font-size: 1.15em; border-bottom: 2px solid #e0e0e0; padding-bottom: 6px; }
.sm-wrap h3 { color: #4f7d17; font-size: 1.0em; font-weight: 700; margin: 16px 0 2px; }
.sm-tabs { display: flex; gap: 4px; margin: 14px 0 0; border-bottom: 2px solid #6dac20; flex-wrap: wrap; }
.sm-tab { background: #eee; border: 1px solid #ccc; border-bottom: 0; border-radius: 8px 8px 0 0;
          padding: 9px 18px; font-size: 0.95em; color: #444 !important; text-decoration: none; display: inline-block; }
.sm-tab.sm-active { background: #6dac20; color: #fff !important; border-color: #6dac20; font-weight: 600; }
.sm-seite { display: none; }
.sm-seite.sm-active { display: block; }
.sm-feld { margin: 14px 0; }
.sm-feld > label { display: block; font-weight: 600; font-size: 0.9em; color: #555; margin: 0 0 4px; }
.sm-feld input[type=text], .sm-feld input[type=password], .sm-feld input[type=number],
.sm-feld select, .sm-feld textarea {
    width: 100%; padding: 8px 10px; border: 1px solid #ccc; border-radius: 6px;
    box-sizing: border-box; font-size: 0.95em; background: #fff; color: #333; }
.sm-hilfe { font-size: 0.84em; color: #777; margin: 3px 0 0; line-height: 1.45; }
/* Ein Auswahlfeld muss man als Auswahlfeld erkennen.
 *
 * Am Gerät gemeldet: die Vorlagenliste im Reiter Quellen sah aus wie ein
 * Textfeld - der eingebaute Pfeil sitzt am rechten Rand eines Feldes, das
 * ueber die ganze Breite geht, und faellt dort nicht auf. Wer nicht
 * hineinklickt, erfaehrt nie, dass es acht Vorlagen gibt.
 *
 * Der Pfeil wird deshalb selbst gezeichnet und sitzt sichtbar am Feldende.
 * Die Raute im SVG ist als %23 kodiert - eine rohe Raute beendet in einer
 * CSS-Adresse den Wert. */
.sm-wrap select {
    appearance: none; -webkit-appearance: none; -moz-appearance: none;
    background-image: url("data:image/svg+xml;charset=UTF-8,%3Csvg xmlns='http://www.w3.org/2000/svg' width='14' height='9' viewBox='0 0 14 9'%3E%3Cpath d='M1 1l6 6 6-6' fill='none' stroke='%234f7d17' stroke-width='2'/%3E%3C/svg%3E");
    background-repeat: no-repeat; background-position: right 10px center;
    padding-right: 32px; cursor: pointer; }
.sm-tabelle select { padding-right: 28px; background-position: right 7px center; }
.sm-hinweis { border: 1px solid #a5d6a7; background: #e8f5e9; border-radius: 6px; padding: 10px 12px; margin: 12px 0; font-size: 0.9em; }
.sm-warnung { border: 1px solid #f0c9a0; background: #fdf4ec; border-radius: 6px; padding: 10px 12px; margin: 12px 0; font-size: 0.9em; }
.sm-fehler { border: 1px solid #ef9a9a; background: #ffebee; border-radius: 6px; padding: 10px 12px; margin: 12px 0; font-size: 0.9em; }
.sm-an  { color: #1a7f1a; font-weight: 700; }
.sm-aus { color: #b00000; font-weight: 700; }
.sm-mono { font-family: Consolas, 'Courier New', monospace; background: #f2f2f2; padding: 1px 5px; border-radius: 4px; font-size: 0.92em; word-break: break-all; }
.sm-log { background: #1e1e1e; color: #d4d4d4; font-family: Consolas, 'Courier New', monospace;
    font-size: 0.82em; padding: 12px; border-radius: 8px; max-height: 480px; overflow: auto; white-space: pre-wrap; }
.sm-tabelle { border-collapse: collapse; width: 100%; font-size: 0.88em; margin: 10px 0; }
/* Eine Tabelle, die breiter ist als das Fenster, braucht eine eigene
 * Bildlaufleiste. Am Geraet gemeldet: die Spalte "im Zyklus" stand rechts
 * ausserhalb, und es gab keinen Weg, dorthin zu scrollen - der Haken, ohne
 * den keine Zone mitlaeuft, war schlicht unerreichbar. */
.sm-breit { overflow-x: auto; -webkit-overflow-scrolling: touch; margin: 10px 0; }
.sm-breit .sm-tabelle { margin: 0; min-width: 760px; }
.sm-tabelle th, .sm-tabelle td { border: 1px solid #ddd; padding: 6px 8px; text-align: left; vertical-align: top; }
.sm-tabelle th { background: #f5f5f5; font-weight: 600; }
/* Welle Mehrfach-Ziele (0.9.45): die Knoepfe "Testansage an Ziel n" tragen die Hausklasse sm-btn (gemeinsames Stueck). */
.sm-b, .sm-btn { border: 0; border-radius: 6px; padding: 9px 18px; font-size: 0.93em; cursor: pointer; color: #fff; margin: 4px 6px 4px 0; }
/* Die drei verbindlichen Hausfarben (Regeln/04, "Farblegende der Knoepfe").
   Bis 0.9.21 standen hier #4f7d17 / #6b7280 / #d97706 - gemessen am
   06.09.2026 fuehrten 173 Pluginordner des Bestands #6dac20, und diese
   Linie war die einzige Abweichung. Die Klassennamen (sm-b statt sm-btn,
   kein sm-punkt, keine sm-knopfreihe) bleiben, wie sie sind: die sind fuer
   diese Linie ausdruecklich zugelassen. */
.sm-b-lesen { background: #6dac20; } .sm-b-technik { background: #546e7a; } .sm-b-aktion { background: #e0620d; }
.sm-legende { font-size: 0.83em; color: #666; margin: 6px 0 14px; line-height: 1.8; }
.sm-legende span { display: inline-block; width: 12px; height: 12px; border-radius: 3px; vertical-align: -2px; margin-right: 5px; }
.sm-step { border-left: 3px solid #6dac20; padding: 2px 0 2px 14px; margin: 18px 0; }
.sm-step h3 { margin-top: 0; }
.sm-balken { height: 10px; border-radius: 5px; background: #eee; overflow: hidden; min-width: 90px; }
.sm-balken i { display: block; height: 100%; background: #6dac20; }
.sm-schaetz { color: #d97706; font-weight: 600; }
/* X-2 (Verbesserungsbau 30.09.2026): rot umrandetes Feld nach einer
 * Beanstandung - eigene Zutat dieser Linie. */
.sm-wrap input.sm-beanstandet, .sm-wrap select.sm-beanstandet, .sm-wrap textarea.sm-beanstandet {
    border: 2px solid #c62828 !important; background-color: #fff5f5; }
/* Ergaenzung (Welle Bild, Entscheidung 45): Bild der Bausteine aus dem gemeinsamen Musterprojekt. */
.sm-bild { margin: 12px 0; }
.sm-bild img { max-width: 100%; height: auto; border: 1px solid #ccc; border-radius: 4px; background: #fff; }
.sm-bild figcaption { font-size: .9em; color: #555; margin-top: 4px; }
/* Gruppe 2 (0.9.44): Kopierknopf der Namenstabelle, zugeklappte Abschnitte. */
.sm-wrap button.sm-kopier { font-size: 0.8em; padding: 1px 6px; margin-left: 4px; border: 1px solid #ccc; border-radius: 4px; background: #f5f5f5; color: #333; cursor: pointer; }
.sm-wrap details > summary { cursor: pointer; font-weight: 600; color: #4f7d17; margin: 18px 0 6px; }
</style>

<div class="sm-wrap">

<?php foreach ($bw_meldungen as $bw_m) { ?>
<div class="sm-hinweis"><?= $bw_m ?></div>
<?php } ?>
<?php if ($bw_fehler) { ?>
<div class="sm-fehler"><b><?= bw_e(bw_t('ALLG.BEANSTANDUNG')) ?></b>
<ul style="margin:6px 0 0;padding-left:20px">
<?php foreach ($bw_fehler as $bw_f) { ?><li><?= $bw_f ?></li><?php } ?>
</ul></div>
<?php } ?>
<?php if ($bw_misserfolg) { ?>
<div class="sm-fehler"><b><?= bw_e(bw_t('ALLG.NICHT_GELUNGEN')) ?></b>
<ul style="margin:6px 0 0;padding-left:20px">
<?php foreach ($bw_misserfolg as $bw_f) { ?><li><?= $bw_f ?></li><?php } ?>
</ul></div>
<?php } ?>

<table class="sm-tabelle" style="max-width:640px">
<tr><th><?= bw_e(bw_t('ALLG.EIGENSCHAFT')) ?></th><th><?= bw_e(bw_t('ALLG.WERT')) ?></th></tr>
<?php /* O8 (Durchgang 30.09.2026): laufen mehrere Dienste, steht jede
         Nummer da, rot, mit dem Weg hinaus. Bis 0.9.34 zeigte die Zeile
         nur eine - am Geraet liefen seit 28.09. zwei (Befund 8). */
      $bw_pids = bw_dienst_pids(); ?>
<tr><td><?= bw_e(bw_t('ALLG.DIENST')) ?></td>
    <td class="<?= ($bw_pid && count($bw_pids) <= 1) ? 'sm-an' : 'sm-aus' ?>"><?= count($bw_pids) > 1
        ? bw_e(sprintf(bw_t('ALLG.MEHRERE_DIENSTE'), count($bw_pids), implode(', ', $bw_pids)))
        : ($bw_pid
        ? bw_e(bw_t('ALLG.LAEUFT')) . ' (PID ' . (int) $bw_pid . ')' : bw_e(bw_t('ALLG.GESTOPPT'))) ?></td></tr>
<tr><td><?= bw_e(bw_t('ALLG.ET0')) ?></td>
    <td><?= isset($bw_a['et0']) && $bw_a['et0'] !== null
        ? '<b>' . number_format((float) $bw_a['et0'], 2, ',', '.') . '</b> mm &mdash; '
          . bw_e(bw_t('GUETE.' . strtoupper((string) $bw_a['et0_guete'])))
        : '<span class="sm-aus">' . bw_e(bw_t('ALLG.KEIN_ET0')) . '</span>' ?></td></tr>
<tr><td><?= bw_e(bw_t('ALLG.PLAN')) ?></td>
    <td><?php if ($bw_plan) {
        echo '<b>' . (int) $bw_plan['durchlaeufe'] . '</b> ' . bw_e(bw_t('ALLG.DURCHLAEUFE'));
        if ((int) $bw_plan['noetige_durchlaeufe'] > (int) $bw_plan['durchlaeufe']) {
            echo ' <span class="sm-aus">(' . sprintf(bw_e(bw_t('ALLG.NOETIG_WAEREN')),
                 (int) $bw_plan['noetige_durchlaeufe']) . ')</span>';
        }
    } else { echo bw_e(bw_t('ALLG.KEIN_PLAN')); } ?></td></tr>
<?php /* 0.9.52: Pause und Wasservorrat - nur, wenn es sie gibt. */
      $bw_pz = bw_pause_lesen();
      if ($bw_pz['aktiv']) { ?>
<tr><td><?= bw_e(bw_t('PAUSE.ZEILE')) ?></td>
    <td class="sm-aus"><?= bw_e(sprintf(bw_t('PAUSE.BIS'), date('d.m.Y H:i', $bw_pz['bis_ts']))) ?></td></tr>
<?php }
      $bw_zi = isset($bw_a['zisterne']) && is_array($bw_a['zisterne']) ? $bw_a['zisterne'] : array();
      if (!empty($bw_zi['eingerichtet'])) {
          $bw_zr = isset($bw_plan['zisterne']) && is_array($bw_plan['zisterne']) ? $bw_plan['zisterne'] : array(); ?>
<tr><td><?= bw_e(bw_t('ZISTERNE.ZEILE')) ?></td>
    <td><?php if (!empty($bw_zi['ok'])) {
        echo bw_e(sprintf(bw_t('ZISTERNE.STAND'), (int) $bw_zi['vorrat_l'], number_format((float) $bw_zi['prozent'], 0, ',', '.'),
                          (int) $bw_zi['reserve_l']));
        /* 0.9.53: Not (am Vertrocknen, zuerst) und gekuerzt (Teilgabe) nur zeigen, wenn das Wasser knapp ist. */
        if (!empty($bw_zr['knapp']) && !empty($bw_zr['not']) && is_array($bw_zr['not'])) {
            echo ' <span class="sm-aus">' . bw_e(sprintf(bw_t('ZISTERNE.NOT'), implode(', ', $bw_zr['not']))) . '</span>';
        }
        if (!empty($bw_zr['gekuerzt']) && is_array($bw_zr['gekuerzt'])) {
            echo ' <span class="sm-aus">' . bw_e(sprintf(bw_t('ZISTERNE.GEKUERZT'), implode(', ', $bw_zr['gekuerzt']))) . '</span>';
        }
        if (!empty($bw_zr['ausgelassen'])) {
            echo ' <span class="sm-aus">' . bw_e(sprintf(bw_t('ZISTERNE.AUSGELASSEN'), implode(', ', $bw_zr['ausgelassen']))) . '</span>';
        }
    } else {
        echo '<span class="sm-aus">' . bw_e(bw_t('ZISTERNE.KEIN_WERT')) . ' (' . bw_e((string) (isset($bw_zi['grund']) ? $bw_zi['grund'] : '')) . ')</span>';
    } ?></td></tr>
<?php } ?>
<tr><td><?= bw_e(bw_t('ALLG.ZONEN')) ?></td><td><?= count($bw_zonen) ?></td></tr>
<tr><td><?= bw_e(bw_t('ALLG.GERECHNET')) ?></td>
    <?php /* O13 (Durchgang 30.09.2026): gruen nur bis 3 x max(600, takt)
             Sekunden (bw_ok_grenze(), Entscheidung Nr. 4) - bis 0.9.34
             bis 36 Stunden. Unter zwei Stunden in Minuten. */ ?>
    <td class="<?= ($bw_alter >= 0 && $bw_alter <= bw_ok_grenze($bw_cfg)) ? 'sm-an' : 'sm-aus' ?>"><?= $bw_alter < 0
        ? bw_e(bw_t('ALLG.NIE')) : ($bw_alter < 7200
            ? sprintf(bw_e(bw_t('ALLG.VOR_MINUTEN')), (int) round($bw_alter / 60))
            : sprintf(bw_e(bw_t('ALLG.VOR_STUNDEN')), (int) round($bw_alter / 3600))) ?></td></tr>
</table>

<div class="sm-tabs">
  <a href="index.php?form=settings" class="sm-tab<?= $bw_tab === 'tab-settings' ? ' sm-active' : '' ?>" data-ziel="tab-settings"><?= bw_e(bw_t('REITER.EINSTELLUNGEN')) ?></a>
  <a href="index.php?form=schaubild" class="sm-tab<?= $bw_tab === 'tab-schaubild' ? ' sm-active' : '' ?>" data-ziel="tab-schaubild"><?= bw_e(bw_t('SCHAUBILD.REITER')) ?></a>
  <a href="index.php?form=sources" class="sm-tab<?= $bw_tab === 'tab-sources' ? ' sm-active' : '' ?>" data-ziel="tab-sources"><?= bw_e(bw_t('REITER.QUELLEN')) ?></a>
  <a href="index.php?form=zones" class="sm-tab<?= $bw_tab === 'tab-zones' ? ' sm-active' : '' ?>" data-ziel="tab-zones"><?= bw_e(bw_t('REITER.ZONEN')) ?></a>
  <a href="index.php?form=history" class="sm-tab<?= $bw_tab === 'tab-history' ? ' sm-active' : '' ?>" data-ziel="tab-history"><?= bw_e(bw_t('REITER.VERLAUF')) ?></a>
  <a href="index.php?form=mqtt" class="sm-tab<?= $bw_tab === 'tab-mqtt' ? ' sm-active' : '' ?>" data-ziel="tab-mqtt"><?= bw_e(bw_t('REITER.MQTT')) ?></a>
  <a href="index.php?form=loxone" class="sm-tab<?= $bw_tab === 'tab-loxone' ? ' sm-active' : '' ?>" data-ziel="tab-loxone"><?= bw_e(bw_t('REITER.LOXONE')) ?></a>
  <a href="index.php?form=test" class="sm-tab<?= $bw_tab === 'tab-test' ? ' sm-active' : '' ?>" data-ziel="tab-test"><?= bw_e(bw_t('REITER.TEST')) ?></a>
  <a href="index.php?form=log" class="sm-tab<?= $bw_tab === 'tab-log' ? ' sm-active' : '' ?>" data-ziel="tab-log"><?= bw_e(bw_t('REITER.LOG')) ?></a>
</div>

<!-- ============ Einstellungen ============ -->
<div class="sm-seite<?= $bw_tab === 'tab-settings' ? ' sm-active' : '' ?>" id="tab-settings">
<div class="sm-hinweis"><?= bw_t('EINST.WAS_IST_DAS') ?></div>

<h2><?= bw_e(bw_t('EINST.H_DIENST')) ?></h2>
<div class="sm-legende">
  <span class="sm-b-lesen"></span><?= bw_t('LEGENDE.LESEN') ?><br>
  <span class="sm-b-aktion"></span><?= bw_t('LEGENDE.AKTION') ?>
</div>
<form action="index.php" method="post">
  <?php echo bw_fmt(); ?>
  <input data-role="none" type="hidden" name="activetab" value="tab-settings">
  <?php /* Gruen: der Start stoert den Betrieb nicht. Die Trennlinie
           Gruen/Orange ist "kann den Betrieb stoeren", nicht "hat eine
           Wirkung" (Regeln/04). Anhalten und Neustarten bleiben orange. */ ?>
  <button data-role="none" class="sm-b sm-b-lesen" name="dienst" value="start"><?= bw_e(bw_t('EINST.K_START')) ?></button>
  <button data-role="none" class="sm-b sm-b-aktion" name="dienst" value="restart"><?= bw_e(bw_t('EINST.K_NEUSTART')) ?></button>
  <button data-role="none" class="sm-b sm-b-aktion" name="dienst" value="stop"><?= bw_e(bw_t('EINST.K_STOP')) ?></button>
</form>

<?php /* 0.9.52: Pause - dieselbe Funktion wie der Befehl "pause" aus Loxone/MQTT. */
      $bw_pf2 = bw_pause_lesen(); ?>
<h2><?= bw_e(bw_t('PAUSE.H_TITEL')) ?></h2>
<p class="sm-hilfe"><?= bw_t('PAUSE.ERKLAERUNG') ?></p>
<?php if ($bw_pf2['aktiv']) { ?>
<div class="sm-warnung"><?= bw_e(sprintf(bw_t('PAUSE.AKTIV'), date('d.m.Y H:i', $bw_pf2['bis_ts']), $bw_pf2['quelle'] !== '' ? $bw_pf2['quelle'] : '-')) ?></div>
<?php } ?>
<form action="index.php" method="post">
  <?php echo bw_fmt(); ?>
  <input data-role="none" type="hidden" name="activetab" value="tab-settings">
  <div class="sm-feld">
    <label for="pause_tage"><?= bw_e(bw_t('PAUSE.L_TAGE')) ?></label>
    <input data-role="none" type="text" name="pause_tage" id="pause_tage" size="4" value="<?= bw_e(bw_eingabe('pause', 'pause_tage', '')) ?>" placeholder="3"<?= bw_markierung('pause_tage') ?>>
  </div>
  <button data-role="none" class="sm-b sm-b-aktion" name="pause_setzen" value="1"><?= bw_e(bw_t('PAUSE.K_SETZEN')) ?></button>
  <?php if ($bw_pf2['aktiv']) { ?>
  <button data-role="none" class="sm-b sm-b-aktion" name="pause_aufheben" value="1"><?= bw_e(bw_t('PAUSE.K_AUFHEBEN')) ?></button>
  <?php } ?>
</form>

<form action="index.php" method="post">
  <?php echo bw_fmt(); ?>
<input data-role="none" type="hidden" name="activetab" value="tab-settings">
<h2><?= bw_e(bw_t('EINST.H_STANDORT')) ?></h2>
<p class="sm-hilfe"><?= bw_t('EINST.STANDORT_ERKLAERUNG') ?></p>
<?php foreach (array('breite', 'laenge', 'hoehe', 'wind_hoehe') as $bw_f) { ?>
<div class="sm-feld">
  <label for="<?= $bw_f ?>"><?= bw_t('EINST.L_' . strtoupper($bw_f)) ?></label>
  <input data-role="none" type="text" name="<?= $bw_f ?>" id="<?= $bw_f ?>" value="<?= bw_e(bw_eingabe('settings', $bw_f, $bw_cfg[$bw_f])) ?>"<?= bw_markierung($bw_f) ?>>
  <?php if ($bw_f === 'wind_hoehe') { ?><p class="sm-hilfe"><?= bw_t('EINST.H_WIND_HOEHE') ?></p><?php } ?>
  <?php if ($bw_f === 'breite') { ?><p class="sm-hilfe"><a href="<?= bw_e('https://mapatlas.eu/' . (bw_sprache() === 'de' ? 'de' : 'en') . '/tools/coordinates') ?>" target="_blank" rel="noopener"><?= bw_e(bw_t('EINST.KARTE')) ?></a>. <?= bw_e(bw_t('EINST.KARTE_ZUSAMMEN')) ?></p><?php } ?>
</div>
<?php } ?>
<label><input data-role="none" type="checkbox" name="kuestennah" value="1"<?= bw_eingabe_an('settings', 'kuestennah', !empty($bw_cfg['kuestennah'])) ? ' checked' : '' ?>>
  <?= bw_e(bw_t('EINST.L_KUESTENNAH')) ?></label>

<h2><?= bw_e(bw_t('EINST.H_RECHNUNG')) ?></h2>
<?php foreach (array('vorschautage', 'regen_anteil', 'wirkungsgrad', 'takt') as $bw_f) { ?>
<div class="sm-feld">
  <label for="<?= $bw_f ?>"><?= bw_t('EINST.L_' . strtoupper($bw_f)) ?></label>
  <input data-role="none" type="text" name="<?= $bw_f ?>" id="<?= $bw_f ?>" value="<?= bw_e(bw_eingabe('settings', $bw_f, $bw_cfg[$bw_f])) ?>"<?= bw_markierung($bw_f) ?>>
  <p class="sm-hilfe"><?= bw_t('EINST.H_' . strtoupper($bw_f)) ?></p>
</div>
<?php } ?>

<h2><?= bw_e(bw_t('EINST.H_ANLAGE')) ?></h2>
<p class="sm-hilfe"><?= bw_t('EINST.ANLAGE_ERKLAERUNG') ?></p>
<?php foreach (array('zonendauer_s', 'pause_min', 'fenster_von', 'fenster_bis', 'max_durchlaeufe') as $bw_f) { ?>
<div class="sm-feld">
  <label for="<?= $bw_f ?>"><?= bw_t('EINST.L_' . strtoupper($bw_f)) ?></label>
  <input data-role="none" type="text" name="<?= $bw_f ?>" id="<?= $bw_f ?>" value="<?= bw_e(bw_eingabe('settings', $bw_f, $bw_cfg[$bw_f])) ?>"<?= bw_markierung($bw_f) ?>>
</div>
<?php } ?>

<div class="sm-feld">
  <label for="zonendauer_max_s"><?= bw_t('EINST.L_ZONENDAUER_MAX_S') ?></label>
  <input data-role="none" type="text" name="zonendauer_max_s" id="zonendauer_max_s" value="<?= bw_e(bw_eingabe('settings', 'zonendauer_max_s', $bw_cfg['zonendauer_max_s'])) ?>"<?= bw_markierung('zonendauer_max_s') ?>>
  <p class="sm-hilfe"><?= bw_t('EINST.H_ZONENDAUER_MAX_S') ?></p>
</div>

<h2><?= bw_e(bw_t('EINST.H_NACHTPLAN')) ?></h2>
<p class="sm-hilfe"><?= bw_t('EINST.NACHTPLAN_ERKLAERUNG') ?></p>
<label><input data-role="none" type="checkbox" name="plan_festhalten" value="1"<?= bw_eingabe_an('settings', 'plan_festhalten', !empty($bw_cfg['plan_festhalten'])) ? ' checked' : '' ?>>
  <?= bw_e(bw_t('EINST.L_PLAN_FESTHALTEN')) ?></label>
<div class="sm-feld">
  <label for="rechenzeit"><?= bw_t('EINST.L_RECHENZEIT') ?></label>
  <input data-role="none" type="text" name="rechenzeit" id="rechenzeit" value="<?= bw_e(bw_eingabe('settings', 'rechenzeit', $bw_cfg['rechenzeit'])) ?>"<?= bw_markierung('rechenzeit') ?>>
  <p class="sm-hilfe"><?= bw_t('EINST.H_RECHENZEIT') ?></p>
</div>

<h2><?= bw_e(bw_t('EINST.H_SPERREN')) ?></h2>
<div class="sm-warnung"><?= bw_t('EINST.SPERREN_ERKLAERUNG') ?></div>
<label><input data-role="none" type="checkbox" name="frost_ein" value="1"<?= bw_eingabe_an('settings', 'frost_ein', !empty($bw_cfg['frost_ein'])) ? ' checked' : '' ?>>
  <?= bw_e(bw_t('EINST.L_FROST_EIN')) ?></label>
<div class="sm-feld">
  <label for="frost_c"><?= bw_t('EINST.L_FROST_C') ?></label>
  <input data-role="none" type="text" name="frost_c" id="frost_c" value="<?= bw_e(bw_eingabe('settings', 'frost_c', $bw_cfg['frost_c'])) ?>"<?= bw_markierung('frost_c') ?>>
  <p class="sm-hilfe"><?= bw_t('EINST.H_FROST_C') ?></p>
</div>
<label><input data-role="none" type="checkbox" name="wind_ein" value="1"<?= bw_eingabe_an('settings', 'wind_ein', !empty($bw_cfg['wind_ein'])) ? ' checked' : '' ?>>
  <?= bw_e(bw_t('EINST.L_WIND_EIN')) ?></label>
<div class="sm-feld">
  <label for="wind_kmh_max"><?= bw_t('EINST.L_WIND_KMH_MAX') ?></label>
  <input data-role="none" type="text" name="wind_kmh_max" id="wind_kmh_max" value="<?= bw_e(bw_eingabe('settings', 'wind_kmh_max', $bw_cfg['wind_kmh_max'])) ?>"<?= bw_markierung('wind_kmh_max') ?>>
  <p class="sm-hilfe"><?= bw_t('EINST.H_WIND_KMH_MAX') ?></p>
</div>
<label><input data-role="none" type="checkbox" name="regen_ein" value="1"<?= bw_eingabe_an('settings', 'regen_ein', !empty($bw_cfg['regen_ein'])) ? ' checked' : '' ?>>
  <?= bw_e(bw_t('EINST.L_REGEN_EIN')) ?></label>
<div class="sm-feld">
  <label for="regen_mmh_max"><?= bw_t('EINST.L_REGEN_MMH_MAX') ?></label>
  <input data-role="none" type="text" name="regen_mmh_max" id="regen_mmh_max" value="<?= bw_e(bw_eingabe('settings', 'regen_mmh_max', $bw_cfg['regen_mmh_max'])) ?>"<?= bw_markierung('regen_mmh_max') ?>>
  <p class="sm-hilfe"><?= bw_t('EINST.H_REGEN_MMH_MAX') ?></p>
</div>

<h2><?= bw_e(bw_t('EINST.H_WEITERES')) ?></h2>
<label><input data-role="none" type="checkbox" name="luecken_fuellen" value="1"<?= bw_eingabe_an('settings', 'luecken_fuellen', !empty($bw_cfg['luecken_fuellen'])) ? ' checked' : '' ?>>
  <?= bw_e(bw_t('EINST.L_LUECKEN_FUELLEN')) ?></label>
<p class="sm-hilfe"><?= bw_t('EINST.H_LUECKEN_FUELLEN') ?></p>
<div class="sm-feld">
  <label for="hoechstalter"><?= bw_t('EINST.L_HOECHSTALTER') ?></label>
  <input data-role="none" type="text" name="hoechstalter" id="hoechstalter" value="<?= bw_e(bw_eingabe('settings', 'hoechstalter', $bw_cfg['hoechstalter'])) ?>"<?= bw_markierung('hoechstalter') ?>>
  <p class="sm-hilfe"><?= bw_t('EINST.H_HOECHSTALTER') ?></p>
</div>
<label><input data-role="none" type="checkbox" name="melden_ein" value="1"<?= bw_eingabe_an('settings', 'melden_ein', !empty($bw_cfg['melden_ein'])) ? ' checked' : '' ?>>
  <?= bw_e(bw_t('EINST.L_MELDEN_EIN')) ?></label>
<p class="sm-hilfe"><?= bw_t('EINST.H_MELDEN_EIN') ?></p>
<div class="sm-feld">
  <label for="melden_limit_tage"><?= bw_t('EINST.L_MELDEN_LIMIT_TAGE') ?></label>
  <input data-role="none" type="text" name="melden_limit_tage" id="melden_limit_tage" value="<?= bw_e(bw_eingabe('settings', 'melden_limit_tage', $bw_cfg['melden_limit_tage'])) ?>"<?= bw_markierung('melden_limit_tage') ?>>
</div>
<div class="sm-feld">
  <label for="melden_station_tage"><?= bw_t('EINST.L_MELDEN_STATION_TAGE') ?></label>
  <input data-role="none" type="text" name="melden_station_tage" id="melden_station_tage" value="<?= bw_e(bw_eingabe('settings', 'melden_station_tage', $bw_cfg['melden_station_tage'])) ?>"<?= bw_markierung('melden_station_tage') ?>>
</div>

<?php /* Wetter-1 (Verbesserungsbau 30.09.2026): Regen aus der
         Ecowitt-Weiche. Ab Werk aus; das Token reist nie ins Formular. */ ?>
<h2><?= bw_e(bw_t('EINST.H_ECOWITT')) ?></h2>
<p class="sm-hilfe"><?= bw_t('EINST.ECOWITT_ERKLAERUNG') ?></p>
<label><input data-role="none" type="checkbox" name="ecowitt_regen" value="1"<?= bw_eingabe_an('settings', 'ecowitt_regen', !empty($bw_cfg['ecowitt_regen'])) ? ' checked' : '' ?>>
  <?= bw_e(bw_t('EINST.L_ECOWITT_REGEN')) ?></label>
<div class="sm-feld">
  <label for="ecowitt_ordner"><?= bw_t('EINST.L_ECOWITT_ORDNER') ?></label>
  <input data-role="none" type="text" name="ecowitt_ordner" id="ecowitt_ordner" value="<?= bw_e(bw_eingabe('settings', 'ecowitt_ordner', $bw_cfg['ecowitt_ordner'])) ?>"<?= bw_markierung('ecowitt_ordner') ?>>
  <p class="sm-hilfe"><?= bw_t('EINST.H_ECOWITT_ORDNER') ?></p>
</div>
<div class="sm-feld">
  <label for="ecowitt_token"><?= bw_t('EINST.L_ECOWITT_TOKEN') ?></label>
  <input data-role="none" type="password" name="ecowitt_token" id="ecowitt_token" value="" autocomplete="off"<?= bw_markierung('ecowitt_token') ?>
         placeholder="<?= bw_e(trim((string) $bw_cfg['ecowitt_token']) !== '' ? bw_t('EINST.P_ECOWITT_TOKEN_DA') : bw_t('EINST.P_ECOWITT_TOKEN_LEER')) ?>">
  <p class="sm-hilfe"><?= bw_t('EINST.H_ECOWITT_TOKEN') ?></p>
</div>

<?php /* Gardena-1 (Verbesserungsbau 01.10.2026): GARDENA-Ventile direkt.
         Ab Werk aus; das Ventil-Token reist nie ins Formular. */ ?>
<h2><?= bw_e(bw_t('EINST.H_GARDENA')) ?></h2>
<p class="sm-hilfe"><?= bw_t('EINST.GARDENA_ERKLAERUNG') ?></p>
<label><input data-role="none" type="checkbox" name="gardena_ein" value="1"<?= bw_eingabe_an('settings', 'gardena_ein', !empty($bw_cfg['gardena_ein'])) ? ' checked' : '' ?>>
  <?= bw_e(bw_t('EINST.L_GARDENA_EIN')) ?></label>
<div class="sm-feld">
  <label for="gardena_ordner"><?= bw_t('EINST.L_GARDENA_ORDNER') ?></label>
  <input data-role="none" type="text" name="gardena_ordner" id="gardena_ordner" value="<?= bw_e(bw_eingabe('settings', 'gardena_ordner', $bw_cfg['gardena_ordner'])) ?>"<?= bw_markierung('gardena_ordner') ?>>
  <p class="sm-hilfe"><?= bw_t('EINST.H_GARDENA_ORDNER') ?></p>
</div>
<div class="sm-feld">
  <label for="gardena_token"><?= bw_t('EINST.L_GARDENA_TOKEN') ?></label>
  <input data-role="none" type="password" name="gardena_token" id="gardena_token" value="" autocomplete="off"<?= bw_markierung('gardena_token') ?>
         placeholder="<?= bw_e(trim((string) $bw_cfg['gardena_token']) !== '' ? bw_t('EINST.P_GARDENA_TOKEN_DA') : bw_t('EINST.P_GARDENA_TOKEN_LEER')) ?>">
  <label><input data-role="none" type="checkbox" name="gardena_token_loeschen" value="1"<?= bw_eingabe_an('settings', 'gardena_token_loeschen', false) ? ' checked' : '' ?>>
    <?= bw_e(bw_t('EINST.L_GARDENA_TOKEN_LOESCHEN')) ?></label>
  <p class="sm-hilfe"><?= bw_t('EINST.H_GARDENA_TOKEN') ?></p>
</div>
<div class="sm-feld">
  <label for="gardena_max_min"><?= bw_t('EINST.L_GARDENA_MAX_MIN') ?></label>
  <input data-role="none" type="text" name="gardena_max_min" id="gardena_max_min" value="<?= bw_e(bw_eingabe('settings', 'gardena_max_min', $bw_cfg['gardena_max_min'])) ?>"<?= bw_markierung('gardena_max_min') ?>>
  <p class="sm-hilfe"><?= bw_t('EINST.H_GARDENA_MAX_MIN') ?></p>
</div>

<?php /* 0.9.52: Wasservorrat (Zisterne/Tank) fuer die Rangfolge der Zonen. Ohne Quelle "zisterne"
         (Reiter Quellen) wirkt nichts davon. */ ?>
<h2><?= bw_e(bw_t('ZISTERNE.H_TITEL')) ?></h2>
<p class="sm-hilfe"><?= bw_t('ZISTERNE.ERKLAERUNG') ?></p>
<div class="sm-feld">
  <label for="zisterne_einheit"><?= bw_e(bw_t('EINST.L_ZISTERNE_EINHEIT')) ?></label>
  <select data-role="none" name="zisterne_einheit" id="zisterne_einheit"<?= bw_markierung('zisterne_einheit') ?>>
    <?php foreach (array('prozent' => bw_t('ZISTERNE.EINHEIT_PROZENT'), 'liter' => bw_t('ZISTERNE.EINHEIT_LITER')) as $bw_zek => $bw_zev) { ?>
    <option value="<?= bw_e($bw_zek) ?>"<?= bw_eingabe('settings', 'zisterne_einheit', $bw_cfg['zisterne_einheit']) === $bw_zek ? ' selected' : '' ?>><?= bw_e($bw_zev) ?></option>
    <?php } ?>
  </select>
</div>
<div class="sm-feld">
  <label for="zisterne_volumen_l"><?= bw_e(bw_t('EINST.L_ZISTERNE_VOLUMEN_L')) ?></label>
  <input data-role="none" type="text" name="zisterne_volumen_l" id="zisterne_volumen_l" value="<?= bw_e(bw_eingabe('settings', 'zisterne_volumen_l', $bw_cfg['zisterne_volumen_l'])) ?>"<?= bw_markierung('zisterne_volumen_l') ?>>
  <p class="sm-hilfe"><?= bw_t('ZISTERNE.H_VOLUMEN') ?></p>
</div>
<div class="sm-feld">
  <label for="zisterne_reserve_prozent"><?= bw_e(bw_t('EINST.L_ZISTERNE_RESERVE_PROZENT')) ?></label>
  <input data-role="none" type="text" name="zisterne_reserve_prozent" id="zisterne_reserve_prozent" value="<?= bw_e(bw_eingabe('settings', 'zisterne_reserve_prozent', $bw_cfg['zisterne_reserve_prozent'])) ?>"<?= bw_markierung('zisterne_reserve_prozent') ?>>
  <p class="sm-hilfe"><?= bw_t('ZISTERNE.H_RESERVE') ?></p>
</div>

<?php /* Nr. 36 b (Stufe 2): Sprachausgabe ueber die gemeinsame Sprachausgabe. Die Ausgabe
         ist ab Werk aus; die Sprechtoken reisen nie ins Formular (Baustein des Moduls). */ ?>
<h2><?= bw_e(bw_t('EINST.H_ANSAGE')) ?></h2>
<p class="sm-hilfe"><?= bw_t('EINST.ANSAGE_ERKLAERUNG') ?></p>
<?= ansage_formular_html(bw_tts($bw_cfg), array(
    'w' => function ($n, $g) { return bw_eingabe('settings', $n, $g); },
    'm' => function ($n) { return bw_markierung($n); },
    'c' => function ($n, $g) { return bw_eingabe_an('settings', $n, $g); },
    'modi' => bw_ansage_modi(),
    /* Welle Mehrfach-Ziele (Sprachmodul 1.2.1): Tabelle der weiteren Ausgabeziele; nach einer Beanstandung traegt sie das Eingetippte. */
    'ziele' => bw_mit_zielen(),
    'ziele_post' => bw_eingaben_aktiv() === 'settings' ? bw_ziele_x2_post(bw_eingaben_setzen()['werte']) : null), bw_ansage_k()); ?>
<?= ansage_regeln_html(bw_ansage_regeln($bw_cfg), array(), array(), array(
    'w' => function ($n, $g) { return bw_eingabe('settings', $n, $g); },
    'm' => function ($n) { return bw_markierung($n); },
    'c' => function ($n, $g) { return bw_eingabe_an('settings', $n, $g); },
    'token_vor_ort' => true), bw_ansage_k()) ?>
<?= bw_meld_form_html($bw_cfg) ?>
<?php foreach (bw_ansage_anlaesse() as $bw_ak => $bw_as) { ?>
<label><input data-role="none" type="checkbox" name="<?= bw_e($bw_ak) ?>" value="1"<?= bw_eingabe_an('settings', $bw_ak, !empty($bw_cfg[$bw_ak])) ? ' checked' : '' ?>>
  <?= bw_e(bw_t('EINST.L_ANSAGE_' . $bw_as)) ?></label><br>
<?php } ?>
<p class="sm-hilfe"><?= bw_t('EINST.H_ANSAGE_ANLAESSE') ?></p>
<p class="sm-hilfe"><?= bw_t('EINST.ANSAGE_TEST_HINWEIS') ?></p>

<?php /* MQTT stand hier bis zu dieser Fassung. Es wohnt jetzt
         vollstaendig im Reiter MQTT - eine Sache, eine Stelle. */ ?>
<button data-role="none" class="sm-b sm-b-aktion" name="speichern" value="1"><?= bw_e(bw_t('ALLG.SPEICHERN')) ?></button>
</form>

<h2><?= bw_e(bw_t('EINST.H_SICHERUNG')) ?></h2>
<div class="sm-hinweis"><?= bw_t('EINST.SICH_ERKLAERUNG') ?></div>
<div class="sm-warnung"><?= bw_t('EINST.SICH_WARNUNG') ?></div>
<?php /* X-3 (Verbesserungsbau 30.09.2026): dieselbe Pruefung wie das
         Zurueckspielen, nur Namen. */
      $bw_sw = bw_rueckspiel_altwerte();
      if ($bw_sw) { ?>
<div class="sm-warnung"><?= sprintf(bw_t('EINST.SICH_ALTWERTE'), bw_e(implode(', ', $bw_sw))) ?></div>
<?php } ?>
<!-- ZWEI GETRENNTE Formulare. Das Sichern schickt einen Download und ruft
     exit auf; das Zurueckspielen braucht enctype="multipart/form-data".
     Wer beides in ein Formular legt, bekommt entweder keinen Upload oder
     einen Download, der das Speichern verschluckt. -->
  <form action="index.php" method="post">
    <?php echo bw_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-settings">
    <button data-role="none" class="sm-b sm-b-lesen" type="submit" name="bw_sichern" value="1"><?= bw_e(bw_t('EINST.K_SICHERN')) ?></button>
  </form>
  <form action="index.php" method="post" enctype="multipart/form-data">
    <?php echo bw_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-settings">
    <input data-role="none" type="file" name="bw_sicherung" accept=".json">
    <?= sicherung_haken_zeile(bw_sicherung_beschreibung()) ?>
    <button data-role="none" class="sm-b sm-b-aktion" type="submit" name="bw_zurueck" value="1"><?= bw_e(bw_t('EINST.K_ZURUECK')) ?></button>
  </form>
</div>

<!-- ============ Quellen ============ -->
<div class="sm-seite<?= $bw_tab === 'tab-schaubild' ? ' sm-active' : '' ?>" id="tab-schaubild">
<h2><?= bw_e(bw_t('SCHAUBILD.REITER')) ?></h2>
<?= schaubild_reiter_html($bw_sb, $bw_sb_felder) ?>
</div>

<div class="sm-seite<?= $bw_tab === 'tab-sources' ? ' sm-active' : '' ?>" id="tab-sources">
<h2><?= bw_e(bw_t('QUELL.H_TITEL')) ?></h2>
<div class="sm-legende">
  <span class="sm-b-lesen"></span><?= bw_t('LEGENDE.LESEN') ?><br>
  <span class="sm-b-aktion"></span><?= bw_t('LEGENDE.AKTION') ?>
</div>
<div class="sm-hinweis"><?= bw_t('QUELL.ERKLAERUNG') ?></div>
<div class="sm-warnung"><?= bw_t('QUELL.WEG_ERKLAERUNG') ?></div>

<form action="index.php" method="post">
  <?php echo bw_fmt(); ?>
<input data-role="none" type="hidden" name="activetab" value="tab-sources">
<div class="sm-feld">
  <label for="vorlage"><?= bw_e(bw_t('QUELL.L_VORLAGE')) ?></label>
  <select data-role="none" name="vorlage" id="vorlage">
  <?php foreach (bw_tabelle($bw_vorl['vorlagen']) as $bw_k => $bw_v) { ?>
    <option value="<?= bw_e($bw_k) ?>"<?= (isset($bw_q['vorlage']) && $bw_q['vorlage'] === $bw_k) ? ' selected' : '' ?>><?= bw_e(bw_txt($bw_v)) ?></option>
  <?php } ?>
  </select>
  <p class="sm-hilfe"><?= bw_t('QUELL.H_VORLAGE') ?></p>
</div>
<button data-role="none" class="sm-b sm-b-aktion" name="vorlage_waehlen" value="1"><?= bw_e(bw_t('QUELL.K_VORLAGE')) ?></button>
</form>
<?php if (isset($bw_q['vorlage']) && isset($bw_vorl['vorlagen'][$bw_q['vorlage']]['hinweis'])) { ?>
<div class="sm-warnung"><?= bw_e(bw_txt($bw_vorl['vorlagen'][$bw_q['vorlage']], 'hinweis')) ?></div>
<?php } ?>

<form action="index.php" method="post">
  <?php echo bw_fmt(); ?>
<input data-role="none" type="hidden" name="activetab" value="tab-sources">
<?php /* Die Adresse steht in Schritt 1. Zwei Eingabefelder fuer denselben
         Wert auf einer Seite sind eine Fehlerquelle: welches gilt? Das
         Formular hier schickt sie als verstecktes Feld mit, damit der
         Speichern-Handler sie nicht als leer liest und loescht. */ ?>
<input data-role="none" type="hidden" name="http_url"
       value="<?= bw_e(isset($bw_q['http_url']) ? $bw_q['http_url'] : '') ?>">
<h2><?= bw_e(bw_t('QUELL.S3_TITEL')) ?></h2>
<p class="sm-hilfe"><?= bw_t('QUELL.S3_TEXT') ?></p>
<?php
/* Die Summe ueber die Spalte Herkunft.
 *
 * Je Groesse stand 'unlesbar' schon immer da. Am 06.09.2026 standen acht
 * davon untereinander, monatelang, und niemand hat es bemerkt - eine Zahl
 * faellt auf, eine Spalte nicht. Die Zeile sagt ausdruecklich, dass sie
 * die LETZTE Rechnung beurteilt und nicht den Augenblick; sonst waere sie
 * unmittelbar nach einer Aenderung falsch. */
$bw_ein = 0; $bw_von_station = 0;
foreach (bw_tabelle($bw_vorl['groessen']) as $bw_zg => $bw_zu) {
    if (empty($bw_q['felder'][$bw_zg]['weg'])) { continue; }
    $bw_ein++;
    if (isset($bw_a['herkunft'][$bw_zg]) && $bw_a['herkunft'][$bw_zg] === 'station') {
        $bw_von_station++;
    }
}
if ($bw_ein > 0) {
    $bw_wann = isset($bw_a['ts']) && $bw_a['ts']
             ? date('d.m.Y H:i', (int) $bw_a['ts']) : '?';
    $bw_kl = ($bw_von_station === 0) ? 'sm-fehler'
           : (($bw_von_station < $bw_ein) ? 'sm-warnung' : 'sm-hinweis');
    ?>
<div class="<?= $bw_kl ?>"><?= sprintf(bw_t('QUELL.SUMME_HERKUNFT'),
    (int) $bw_von_station, (int) $bw_ein, bw_e($bw_wann)) ?><?php
    if ($bw_von_station === 0) { ?> <?= bw_t('QUELL.SUMME_NULL') ?><?php } ?></div>
<?php } ?>
<div class="sm-breit">
<table class="sm-tabelle">
<tr><th><?= bw_e(bw_t('QUELL.T_GROESSE')) ?></th><th><?= bw_e(bw_t('QUELL.T_WEG')) ?></th>
    <th><?= bw_e(bw_t('QUELL.T_THEMA')) ?></th><th><?= bw_e(bw_t('QUELL.T_PFAD')) ?></th>
    <th><?= bw_e(bw_t('QUELL.T_EINHEIT')) ?></th><th><?= bw_e(bw_t('QUELL.T_HERKUNFT')) ?></th></tr>
<?php
$bw_h = isset($bw_a['herkunft']) && is_array($bw_a['herkunft']) ? $bw_a['herkunft'] : array();
$bw_hgr = isset($bw_a['herkunft_grund']) && is_array($bw_a['herkunft_grund'])
        ? $bw_a['herkunft_grund'] : array();
foreach (bw_tabelle($bw_vorl['groessen']) as $bw_g => $bw_gd) {
    $bw_f = isset($bw_q['felder'][$bw_g]) ? $bw_q['felder'][$bw_g] : array(); ?>
<tr>
  <td><?= bw_e(bw_txt($bw_gd)) ?><?= !empty($bw_gd['pflicht']) ? ' <span class="sm-aus">*</span>' : '' ?>
      <div class="sm-hilfe sm-mono"><?= bw_e($bw_g) ?> [<?= bw_e($bw_gd['einheit']) ?>]</div></td>
  <td><select data-role="none" name="weg[<?= bw_e($bw_g) ?>]" style="min-width:88px"<?= bw_markierung('weg[' . $bw_g . ']') ?>>
      <?php foreach (array('' => bw_t('QUELL.WEG_KEINE'), 'mqtt' => 'MQTT', 'http' => 'HTTP') as $bw_wk => $bw_wt) { ?>
      <option value="<?= bw_e($bw_wk) ?>"<?= bw_eingabe('quellen', 'weg[' . $bw_g . ']', isset($bw_f['weg']) ? $bw_f['weg'] : '') === $bw_wk ? ' selected' : '' ?>><?= bw_e($bw_wt) ?></option>
      <?php } ?></select></td>
  <td><input data-role="none" type="text" name="thema[<?= bw_e($bw_g) ?>]" size="20"
             value="<?= bw_e(bw_eingabe('quellen', 'thema[' . $bw_g . ']', isset($bw_f['thema']) ? $bw_f['thema'] : '')) ?>"<?= bw_markierung('thema[' . $bw_g . ']') ?>></td>
  <td><input data-role="none" type="text" name="pfad[<?= bw_e($bw_g) ?>]" size="16"
             value="<?= bw_e(bw_eingabe('quellen', 'pfad[' . $bw_g . ']', isset($bw_f['pfad']) ? $bw_f['pfad'] : '')) ?>"<?= bw_markierung('pfad[' . $bw_g . ']') ?>></td>
  <td><input data-role="none" type="text" name="einheit[<?= bw_e($bw_g) ?>]" size="5"
             value="<?= bw_e(bw_eingabe('quellen', 'einheit[' . $bw_g . ']', isset($bw_f['einheit_quelle']) ? $bw_f['einheit_quelle'] : '')) ?>"<?= bw_markierung('einheit[' . $bw_g . ']') ?>></td>
  <?php /* Der GRUND steht dabei.
           Bis 0.9.21 ueberschrieb der Open-Meteo-Rueckfall die Herkunft, und
           die Spalte zeigte "Open-Meteo" - auch dann, wenn die Groesse
           eingerichtet war und nur der Pfad fehlte. Genau diese
           Verwechslung hat den Geraetebefund vom 06.09.2026 sechseinhalb
           Stunden lang verdeckt: Nutzlasten kamen an, uebernommen wurde
           nichts, und nirgends stand, warum. */ ?>
  <td><?php $bw_hw = isset($bw_h[$bw_g]) ? $bw_h[$bw_g] : '';
      $bw_hg = isset($bw_hgr[$bw_g]) ? (string) $bw_hgr[$bw_g] : '';
      echo $bw_hw === 'station' ? '<span class="sm-an">' . bw_e(bw_t('QUELL.HK_STATION')) . '</span>'
         : ($bw_hw === 'open-meteo' ? bw_e(bw_t('QUELL.HK_ONLINE'))
         : '<span class="sm-hilfe">' . bw_e($bw_hw !== '' ? $bw_hw : bw_t('QUELL.HK_KEINE')) . '</span>');
      if ($bw_hg !== '' && $bw_hw !== 'station' && !empty($bw_f['weg'])) {
          echo '<div class="sm-hilfe sm-aus">' . bw_e(bw_t('QUELL.HKG_' . strtoupper($bw_hg))) . '</div>';
      } ?></td>
</tr>
<?php } ?>
</table>
</div>
<p class="sm-hilfe"><?= bw_t('QUELL.FUSSNOTE') ?></p>
<p class="sm-hilfe"><?= bw_t('QUELL.FUSSNOTE_THEMA') ?></p>
<p class="sm-hilfe"><?= bw_t('QUELL.FUSSNOTE_TMINMAX') ?></p>
<button data-role="none" class="sm-b sm-b-aktion" name="quellen_speichern" value="1"><?= bw_e(bw_t('ALLG.SPEICHERN')) ?></button>
</form>

<h2><?= bw_e(bw_t('QUELL.H_ERKENNEN')) ?></h2>
<div class="sm-step">
<h3><?= bw_e(bw_t('QUELL.S1_TITEL')) ?></h3>
<p class="sm-hilfe"><?= bw_t('QUELL.S1_TEXT') ?></p>
<form action="index.php" method="post">
  <?php echo bw_fmt(); ?>
<input data-role="none" type="hidden" name="activetab" value="tab-sources">
<div class="sm-feld">
  <label for="http_url2"><?= bw_e(bw_t('QUELL.S1_L_HTTP')) ?></label>
  <?php $bw_u2 = (string) (isset($bw_q['http_url']) ? $bw_q['http_url'] : '');
        if (preg_match('/GATEWAY-ADRESSE|GERAET|BEISPIEL/i', $bw_u2)) { $bw_u2 = ''; } ?>
  <input data-role="none" type="text" name="http_url" id="http_url2"
         value="<?= bw_e(bw_eingabe('quellen_weg', 'http_url', $bw_u2)) ?>" placeholder="http://192.0.2.10/get_livedata_info"<?= bw_markierung('http_url') ?>>
</div>
<div class="sm-feld">
  <label for="mqtt_thema"><?= bw_e(bw_t('QUELL.S1_L_MQTT')) ?></label>
  <input data-role="none" type="text" name="mqtt_thema" id="mqtt_thema"
         value="<?= bw_e(bw_eingabe('quellen_weg', 'mqtt_thema', isset($bw_q['mqtt_thema']) ? $bw_q['mqtt_thema'] : '')) ?>"
         placeholder="ecowitt/FCE8C0F0BCD3"<?= bw_markierung('mqtt_thema') ?>>
  <p class="sm-hilfe"><?= bw_t('QUELL.S1_H_MQTT') ?></p>
</div>
<button data-role="none" class="sm-b sm-b-aktion" name="weg_speichern" value="1"><?= bw_e(bw_t('ALLG.SPEICHERN')) ?></button>
</form>
</div>

<div class="sm-step">
<h3><?= bw_e(bw_t('QUELL.S2_TITEL')) ?></h3>
<p class="sm-hilfe"><?= bw_t('QUELL.S2_TEXT') ?></p>
<table class="sm-tabelle" style="max-width:700px">
<tr><th><?= bw_e(bw_t('QUELL.S2_T_WEG')) ?></th><th><?= bw_e(bw_t('QUELL.S2_T_KNOPF')) ?></th>
    <th><?= bw_e(bw_t('QUELL.S2_T_VORAUS')) ?></th></tr>
<tr><td><b>HTTP</b></td>
    <td><form action="index.php" method="post" style="margin:0">
      <?php echo bw_fmt(); ?>
      <input data-role="none" type="hidden" name="activetab" value="tab-sources">
      <button data-role="none" class="sm-b sm-b-lesen" name="quellen_erkennen" value="1"><?= bw_e(bw_t('QUELL.K_ERKENNEN')) ?></button>
    </form></td>
    <td class="sm-hilfe"><?= bw_t('QUELL.S2_V_HTTP') ?></td></tr>
<tr><td><b>MQTT</b></td>
    <td><form action="index.php" method="post" style="margin:0">
      <?php echo bw_fmt(); ?>
      <input data-role="none" type="hidden" name="activetab" value="tab-sources">
      <button data-role="none" class="sm-b sm-b-lesen" name="broker_erkennen" value="1"><?= bw_e(bw_t('QUELL.K_BROKER')) ?></button>
    </form></td>
    <td class="sm-hilfe"><?= bw_t('QUELL.S2_V_MQTT') ?></td></tr>
</table>
<div class="sm-hinweis"><?= bw_t('QUELL.S2_RECHNEN') ?></div>
<?php if ($bw_bro !== null && $bw_bro['themen'] > 0) { ?>
<h3><?= sprintf(bw_e(bw_t('QUELL.BRO_VORSCHLAG')), (int) $bw_bro['themen']) ?></h3>
<?php if (!$bw_bro['felder']) { ?>
<div class="sm-warnung"><?= bw_t('QUELL.BRO_NICHTS_ERKANNT') ?></div>
<?php } else { ?>
<div class="sm-breit">
<table class="sm-tabelle">
<tr><th><?= bw_e(bw_t('QUELL.T_GROESSE')) ?></th><th><?= bw_e(bw_t('MQTT.T_THEMA')) ?></th>
    <th><?= bw_e(bw_t('QUELL.T_PFAD')) ?></th><th><?= bw_e(bw_t('QUELL.ERK_T_WERT')) ?></th>
    <th><?= bw_e(bw_t('QUELL.T_EINHEIT')) ?></th></tr>
<?php foreach ($bw_bro['felder'] as $bw_g => $bw_f) { ?>
<tr><td><?= bw_e($bw_g) ?></td><td class="sm-mono"><?= bw_e($bw_f['thema']) ?></td>
    <td class="sm-mono"><?= bw_e($bw_f['pfad']) ?></td>
    <td class="sm-mono"><?= bw_e($bw_f['wert']) ?></td>
    <td class="sm-mono"><?= bw_e($bw_f['einheit'] !== '' ? $bw_f['einheit'] : '—') ?></td></tr>
<?php } ?>
</table>
</div>
<form action="index.php" method="post">
  <?php echo bw_fmt(); ?>
  <input data-role="none" type="hidden" name="activetab" value="tab-sources">
  <button data-role="none" class="sm-b sm-b-aktion" name="broker_uebernehmen" value="1"><?= bw_e(bw_t('QUELL.K_UEBERNEHMEN')) ?></button>
</form>
<p class="sm-hilfe"><?= bw_t('QUELL.BRO_FUSSNOTE') ?></p>
<?php } ?>
<h4><?= bw_e(bw_t('QUELL.BRO_ALLE')) ?></h4>
<div class="sm-breit">
<table class="sm-tabelle">
<tr><th><?= bw_e(bw_t('MQTT.T_THEMA')) ?></th><th><?= bw_e(bw_t('QUELL.T_PFAD')) ?></th>
    <th><?= bw_e(bw_t('QUELL.ERK_T_WERT')) ?></th></tr>
<?php foreach ($bw_bro['blaetter'] as $bw_bl) { ?>
<tr><td class="sm-mono"><?= bw_e($bw_bl['thema']) ?></td>
    <td class="sm-mono"><?= bw_e($bw_bl['pfad']) ?></td>
    <td class="sm-mono"><?= bw_e($bw_bl['wert']) ?></td></tr>
<?php } ?>
</table>
</div>
<?php } ?>

<?php if ($bw_erk !== null) { ?>
<h3><?= bw_e(bw_t('QUELL.ERK_VORSCHLAG')) ?></h3>
<?php if (!$bw_erk['felder']) { ?>
<div class="sm-warnung"><?= bw_t('QUELL.ERK_NICHTS_ERKANNT') ?></div>
<?php } else { ?>
<div class="sm-breit">
<table class="sm-tabelle">
<tr><th><?= bw_e(bw_t('QUELL.T_GROESSE')) ?></th><th><?= bw_e(bw_t('QUELL.T_PFAD')) ?></th>
    <th><?= bw_e(bw_t('QUELL.ERK_T_WERT')) ?></th><th><?= bw_e(bw_t('QUELL.ERK_T_KENNUNG')) ?></th></tr>
<?php foreach ($bw_erk['felder'] as $bw_g => $bw_f) { ?>
<tr><td><?= bw_e($bw_g) ?></td><td class="sm-mono"><?= bw_e($bw_f['pfad']) ?></td>
    <td class="sm-mono"><?= bw_e($bw_f['wert']) ?></td>
    <td class="sm-mono"><?= bw_e($bw_f['kennung']) ?></td></tr>
<?php } ?>
</table>
</div>
<form action="index.php" method="post">
  <?php echo bw_fmt(); ?>
  <input data-role="none" type="hidden" name="activetab" value="tab-sources">
  <button data-role="none" class="sm-b sm-b-aktion" name="quellen_uebernehmen" value="1"><?= bw_e(bw_t('QUELL.K_UEBERNEHMEN')) ?></button>
</form>
<p class="sm-hilfe"><?= bw_t('QUELL.ERK_FUSSNOTE') ?></p>
<?php } ?>
<h3><?= bw_e(bw_t('QUELL.ERK_ALLE')) ?></h3>
<p class="sm-hilfe"><?= bw_t('QUELL.ERK_ALLE_TEXT') ?></p>
<div class="sm-breit">
<table class="sm-tabelle">
<tr><th><?= bw_e(bw_t('QUELL.T_PFAD')) ?></th><th><?= bw_e(bw_t('QUELL.ERK_T_WERT')) ?></th>
    <th><?= bw_e(bw_t('QUELL.T_EINHEIT')) ?></th></tr>
<?php foreach ($bw_erk['blaetter'] as $bw_bl) { ?>
<tr><td class="sm-mono"><?= bw_e($bw_bl['pfad']) ?></td>
    <td class="sm-mono"><?= bw_e($bw_bl['wert']) ?></td>
    <td class="sm-mono"><?= bw_e($bw_bl['einheit']) ?></td></tr>
<?php } ?>
</table>
</div>
<?php } ?>

</div>

<?php
/* Was zuletzt wirklich angekommen ist.
 *
 * Zwei Vorlagen sagen das seit jeher zu ("Der Reiter Quellen zeigt die
 * Rohantwort - daran laesst sich jeder Pfad in einer Minute richtigstellen"),
 * und bis 0.9.6 zeigte er es nicht. Ohne diese Anzeige muss man Pfade raten. */
$bw_roh = bw_json_lesen(bw_paths()['datadir'] . '/roh.json');
?>
<h2><?= bw_e(bw_t('QUELL.H_ROH')) ?></h2>
<p class="sm-hilfe"><?= bw_t('QUELL.ROH_ERKLAERUNG') ?></p>
<?php if (!$bw_roh) { ?>
<div class="sm-hinweis"><?= bw_t('QUELL.ROH_LEER') ?></div>
<?php } else { ?>
<p class="sm-hilfe"><?= sprintf(bw_t('QUELL.ROH_STAND'),
    date('d.m.Y H:i', (int) (isset($bw_roh['ts']) ? $bw_roh['ts'] : 0))) ?></p>
<?php
/* Eine leere Anzeige ohne Begruendung ist keine Anzeige.
 *
 * Am Gerät gemeldet: unter der Ueberschrift stand nur das Datum und sonst
 * nichts. Der Grund war harmlos - die Adresse war nach dem letzten
 * Rechengang eingetragen worden -, aber ablesbar war er nirgends. Jetzt
 * sagt der Abschnitt in jedem Fall, WAS er hat und was fehlt. */
$bw_roh_url = (string) (isset($bw_roh['http_url']) ? $bw_roh['http_url'] : '');
$bw_roh_hat = !empty($bw_roh['http']) || !empty($bw_roh['mqtt']);
$bw_url_jetzt = (string) (isset($bw_q['http_url']) ? $bw_q['http_url'] : '');
if (!$bw_roh_hat) { ?>
<div class="sm-warnung"><?php
    if ($bw_url_jetzt !== '' && $bw_roh_url === '') {
        echo bw_t('QUELL.ROH_NOCH_NICHT');
    } elseif ($bw_url_jetzt !== '' && $bw_roh_url !== $bw_url_jetzt) {
        echo bw_t('QUELL.ROH_ANDERE_ADRESSE');
    } elseif ($bw_url_jetzt === '') {
        echo bw_t('QUELL.ROH_KEINE_ADRESSE');
    } else {
        echo bw_t('QUELL.ROH_NICHTS');
    }
?></div>
<?php }
if (!empty($bw_roh['http_fehler'])) { ?>
<div class="sm-fehler"><?= sprintf(bw_t('QUELL.ROH_FEHLER'), bw_e($bw_roh['http_fehler'])) ?></div>
<?php }
if (!empty($bw_roh['http'])) { ?>
<h3><?= bw_e(bw_t('QUELL.ROH_HTTP')) ?> <span class="sm-mono"><?= bw_e($bw_roh['http_url']) ?></span></h3>
<div class="sm-log"><?= bw_e($bw_roh['http']) ?></div>
<?php }
if (!empty($bw_roh['mqtt']) && is_array($bw_roh['mqtt'])) { ?>
<h3><?= bw_e(bw_t('QUELL.ROH_MQTT')) ?></h3>
<table class="sm-tabelle">
<tr><th><?= bw_e(bw_t('MQTT.T_THEMA')) ?></th><th><?= bw_e(bw_t('QUELL.T_NUTZLAST')) ?></th>
    <th><?= bw_e(bw_t('QUELL.T_ALTER')) ?></th></tr>
<?php foreach ($bw_roh['mqtt'] as $bw_th => $bw_mw) { ?>
<tr><td class="sm-mono"><?= bw_e($bw_th) ?></td>
    <td class="sm-mono"><?= bw_e((string) (isset($bw_mw['nutzlast']) ? $bw_mw['nutzlast'] : '')) ?></td>
    <td><?= (int) (isset($bw_mw['alter_s']) ? $bw_mw['alter_s'] : 0) ?> s</td></tr>
<?php } ?>
</table>
<?php } } ?>
</div>

<!-- ============ Zonen ============ -->
<div class="sm-seite<?= $bw_tab === 'tab-zones' ? ' sm-active' : '' ?>" id="tab-zones">
<h2><?= bw_e(bw_t('ZONE.H_TITEL')) ?></h2>
<div class="sm-legende">
  <span class="sm-b-aktion"></span><?= bw_t('LEGENDE.AKTION') ?>
</div>
<p class="sm-hilfe"><?= bw_t('ZONE.ERKLAERUNG') ?></p>
<form action="index.php" method="post">
  <?php echo bw_fmt(); ?>
<input data-role="none" type="hidden" name="activetab" value="tab-zones">
<div class="sm-breit">
<table class="sm-tabelle">
<?php /* 'im Zyklus' steht seit 0.9.22 an zweiter Stelle.
         Bis 0.9.21 war es die NEUNTE und letzte Spalte, hinter der breiten
         Themen-Eingabe fuer die Bodenfeuchte - auf einem gewoehnlichen
         Bildschirm ausserhalb des Bildes, obwohl die Tabelle waagerecht
         scrollt. Ohne diesen Haken rechnet das Plugin fuer die Zone gar
         nicht (zonen_im_zyklus = 0 heisst durchlaeufe = 0), und genau das
         ist am 06.09.2026 passiert: drei Zonen angelegt, kein Haken
         gefunden, Plan leer. Der wichtigste Schalter der Tabelle gehoert
         ins Bild. */ ?>
<tr><th><?= bw_e(bw_t('ZONE.T_NAME')) ?></th><th><?= bw_e(bw_t('ZONE.T_ZYKLUS')) ?></th>
    <th><?= bw_e(bw_t('ZONE.T_SCHLUESSEL')) ?></th>
    <th><?= bw_e(bw_t('ZONE.T_FLAECHE')) ?></th><th><?= bw_e(bw_t('ZONE.T_BEPFLANZUNG')) ?></th>
    <th><?= bw_e(bw_t('ZONE.T_BODEN')) ?></th><th><?= bw_e(bw_t('ZONE.T_RATE')) ?></th>
    <th><?= bw_e(bw_t('ZONE.T_MIKRO')) ?></th>
    <th><?= bw_e(bw_t('ZONE.T_PFLANZDATUM')) ?></th>
    <th><?= bw_e(bw_t('ZONE.T_FEUCHTE')) ?></th>
    <th><?= bw_e(bw_t('ZONE.T_LOESCHEN')) ?></th></tr>
<?php /* Acht Zeilen sind die Vorgabe, aber NIE weniger, als es Zonen
         gibt: der Speichern-Handler baut die Liste aus dem Formular
         neu auf. Stuenden in zonen.json neun Zonen und die Tabelle
         zeigte acht, wuerde die neunte bei jedem Speichern still
         weggeworfen - sichtbar blieb sie in Auswahlfeld, Standtabelle
         und Themenliste, die alle ungekappt zaehlen. */
   $bw_zeilen_n = max(8, count($bw_zonen)); ?>
<?php for ($bw_i = 0; $bw_i < $bw_zeilen_n; $bw_i++) {
    $bw_z = isset($bw_zonen[$bw_i]) ? $bw_zonen[$bw_i] : array(); ?>
<tr>
  <td><input data-role="none" type="text" name="z_name[<?= $bw_i ?>]" size="16"
             value="<?= bw_e(bw_eingabe('zonen', 'z_name[' . $bw_i . ']', isset($bw_z['name']) ? $bw_z['name'] : '')) ?>"<?= bw_markierung('z_name[' . $bw_i . ']') ?>></td>
  <td style="text-align:center"><input data-role="none" type="checkbox" name="z_zyklus[<?= $bw_i ?>]" value="1"<?= bw_eingabe_an('zonen', 'z_zyklus[' . $bw_i . ']', !empty($bw_z['im_zyklus'])) ? ' checked' : '' ?>></td>
  <td><input data-role="none" type="text" name="z_schluessel[<?= $bw_i ?>]" size="9"
             value="<?= bw_e(bw_eingabe('zonen', 'z_schluessel[' . $bw_i . ']', isset($bw_z['schluessel']) ? $bw_z['schluessel'] : '')) ?>"<?= bw_markierung('z_schluessel[' . $bw_i . ']') ?>></td>
  <td><input data-role="none" type="text" name="z_flaeche[<?= $bw_i ?>]" size="6"
             value="<?= bw_e(bw_eingabe('zonen', 'z_flaeche[' . $bw_i . ']', isset($bw_z['flaeche']) ? $bw_z['flaeche'] : '')) ?>"<?= bw_markierung('z_flaeche[' . $bw_i . ']') ?>></td>
  <td><select data-role="none" name="z_bepflanzung[<?= $bw_i ?>]"<?= bw_markierung('z_bepflanzung[' . $bw_i . ']') ?>>
      <?php foreach (bw_tabelle($bw_pf['bepflanzung']) as $bw_k => $bw_v) { ?>
      <option value="<?= bw_e($bw_k) ?>"<?= bw_eingabe('zonen', 'z_bepflanzung[' . $bw_i . ']', isset($bw_z['bepflanzung']) ? $bw_z['bepflanzung'] : 'rasen_kuehl') === $bw_k ? ' selected' : '' ?>><?= bw_e(bw_txt($bw_v)) ?><?= !empty($bw_v['geschaetzt']) ? ' *' : '' ?></option>
      <?php } ?></select></td>
  <td><select data-role="none" name="z_boden[<?= $bw_i ?>]"<?= bw_markierung('z_boden[' . $bw_i . ']') ?>>
      <?php foreach (bw_tabelle($bw_pf['boden']) as $bw_k => $bw_v) { ?>
      <option value="<?= bw_e($bw_k) ?>"<?= bw_eingabe('zonen', 'z_boden[' . $bw_i . ']', isset($bw_z['boden']) ? $bw_z['boden'] : 'lehm') === $bw_k ? ' selected' : '' ?>><?= bw_e(bw_txt($bw_v)) ?><?= !empty($bw_v['geschaetzt']) ? ' *' : '' ?></option>
      <?php } ?></select></td>
  <td><input data-role="none" type="text" name="z_rate[<?= $bw_i ?>]" size="5"
             value="<?= bw_e(bw_eingabe('zonen', 'z_rate[' . $bw_i . ']', isset($bw_z['rate_mmh']) ? $bw_z['rate_mmh'] : '')) ?>"<?= bw_markierung('z_rate[' . $bw_i . ']') ?>>
      <select data-role="none" name="z_regner[<?= $bw_i ?>]" style="margin-top:3px">
      <option value=""><?= bw_e(bw_t('ZONE.REGNER_KEINER')) ?></option>
      <?php foreach (bw_tabelle($bw_pf['regner']) as $bw_rk => $bw_rv) { ?>
      <option value="<?= bw_e($bw_rk) ?>"<?= bw_eingabe('zonen', 'z_regner[' . $bw_i . ']', isset($bw_z['regner']) ? $bw_z['regner'] : '') === $bw_rk ? ' selected' : '' ?>><?= bw_e(bw_txt($bw_rv)) ?> (<?= bw_e($bw_rv['mmh']) ?> mm/h)</option>
      <?php } ?></select>
      <?php if (!empty($bw_z['schluessel'])) { ?>
      <div class="sm-hilfe"><?= !empty($bw_z['rate_gemessen'])
          ? '<span class="sm-an">' . bw_e(bw_t('ZONE.GEMESSEN'))
            . (!empty($bw_z['rate_gemessen_am'])
               ? ' ' . bw_e($bw_z['rate_gemessen_am']) : '') . '</span>'
          : '<span class="sm-schaetz">' . bw_e(bw_t('ZONE.GESCHAETZT')) . '</span>' ?></div>
      <?php } ?></td>
  <td><input data-role="none" type="text" name="z_mikroklima[<?= $bw_i ?>]" size="4"
             value="<?= bw_e(bw_eingabe('zonen', 'z_mikroklima[' . $bw_i . ']', isset($bw_z['mikroklima']) && (float) $bw_z['mikroklima'] != 1.0
                             ? $bw_z['mikroklima'] : '')) ?>" placeholder="1,0"<?= bw_markierung('z_mikroklima[' . $bw_i . ']') ?>></td>
  <td><input data-role="none" type="text" name="z_pflanzdatum[<?= $bw_i ?>]" size="10"
             value="<?= bw_e(bw_eingabe('zonen', 'z_pflanzdatum[' . $bw_i . ']', bw_pflanzdatum_anzeige(isset($bw_z['pflanzdatum']) ? $bw_z['pflanzdatum'] : ''))) ?>"
             placeholder="<?= bw_e(bw_t('ZONE.P_PFLANZDATUM')) ?>"<?= bw_markierung('z_pflanzdatum[' . $bw_i . ']') ?>></td>
  <td><input data-role="none" type="text" name="z_feuchte[<?= $bw_i ?>]" size="16"
             value="<?= bw_e(bw_eingabe('zonen', 'z_feuchte[' . $bw_i . ']', isset($bw_z['feuchte_thema']) ? $bw_z['feuchte_thema'] : '')) ?>"
             placeholder="<?= bw_e(bw_t('ZONE.P_FEUCHTE')) ?>"></td>
  <td style="text-align:center"><?php if (!empty($bw_z['schluessel'])) { ?><input data-role="none" type="checkbox" name="z_loeschen[<?= $bw_i ?>]" value="1"<?= bw_eingabe_an('zonen', 'z_loeschen[' . $bw_i . ']', false) ? ' checked' : '' ?>><?php } ?></td>
</tr>
<?php } ?>
</table>
</div>
<p class="sm-hilfe"><?= bw_t('ZONE.FUSSNOTE') ?></p>
<p class="sm-hilfe"><?= bw_t('ZONE.HILFE_MIKRO') ?></p>
<p class="sm-hilfe"><?= bw_t('ZONE.HILFE_PFLANZDATUM') ?></p>

<h3><?= bw_e(bw_t('ZONE.H_FEIN')) ?></h3>
<p class="sm-hilfe"><?= bw_t('ZONE.FEIN_ERKLAERUNG') ?></p>
<div class="sm-breit">
<table class="sm-tabelle">
<tr><th><?= bw_e(bw_t('ZONE.T_NAME')) ?></th><th><?= bw_e(bw_t('ZONE.T_DAUER')) ?></th>
    <th><?= bw_e(bw_t('ZONE.T_HOEHE_PFLANZE')) ?></th><th><?= bw_e(bw_t('ZONE.T_ABFLUSS')) ?></th>
    <th><?= bw_e(bw_t('ZONE.T_SENSOR_GEWICHT')) ?></th>
    <th><?= bw_e(bw_t('ZONE.T_THETA_FC')) ?></th><th><?= bw_e(bw_t('ZONE.T_THETA_WP')) ?></th>
    <th><?= bw_e(bw_t('ZONE.T_GIESS_THEMA')) ?></th><th><?= bw_e(bw_t('ZONE.T_GIESS_ART')) ?></th></tr>
<?php for ($bw_j = 0; $bw_j < $bw_zeilen_n; $bw_j++) {
    $bw_z = isset($bw_zonen[$bw_j]) ? $bw_zonen[$bw_j] : array(); ?>
<tr>
  <?php /* NICHT bw_e('&mdash;') - die Maskierfunktion macht daraus
             '&amp;mdash;', und auf dem Bildschirm steht dann der Quelltext.
             Genau der Befund mit 40 Fundstellen in 13 Plugins, hier von mir
             selbst neu eingeschleppt und am Geraet gesehen. Der Name geht
             durch bw_e(), das Zeichen daneben nicht. */ ?>
  <td class="sm-hilfe"><?= !empty($bw_z['name']) ? bw_e($bw_z['name']) : '&mdash;' ?></td>
  <td><input data-role="none" type="text" name="z_dauer[<?= $bw_j ?>]" size="5"
             value="<?= bw_e(bw_eingabe('zonen', 'z_dauer[' . $bw_j . ']', !empty($bw_z['dauer_s']) ? $bw_z['dauer_s'] : '')) ?>"
             placeholder="<?= bw_e($bw_cfg['zonendauer_s']) ?>"<?= bw_markierung('z_dauer[' . $bw_j . ']') ?>></td>
  <td><input data-role="none" type="text" name="z_hoehe_pflanze[<?= $bw_j ?>]" size="5"
             value="<?= bw_e(bw_eingabe('zonen', 'z_hoehe_pflanze[' . $bw_j . ']', !empty($bw_z['hoehe_pflanze']) ? $bw_z['hoehe_pflanze'] : '')) ?>"<?= bw_markierung('z_hoehe_pflanze[' . $bw_j . ']') ?>></td>
  <td><input data-role="none" type="text" name="z_abfluss[<?= $bw_j ?>]" size="5"
             value="<?= bw_e(bw_eingabe('zonen', 'z_abfluss[' . $bw_j . ']', !empty($bw_z['abfluss']) ? $bw_z['abfluss'] : '')) ?>" placeholder="0"<?= bw_markierung('z_abfluss[' . $bw_j . ']') ?>></td>
  <td><input data-role="none" type="text" name="z_sensor_gewicht[<?= $bw_j ?>]" size="5"
             value="<?= bw_e(bw_eingabe('zonen', 'z_sensor_gewicht[' . $bw_j . ']', isset($bw_z['sensor_gewicht'])
                 ? str_replace('.', ',', (string) $bw_z['sensor_gewicht']) : '')) ?>" placeholder="0,5"<?= bw_markierung('z_sensor_gewicht[' . $bw_j . ']') ?>></td>
  <td><input data-role="none" type="text" name="z_theta_fc[<?= $bw_j ?>]" size="5"
             value="<?= bw_e(bw_eingabe('zonen', 'z_theta_fc[' . $bw_j . ']', !empty($bw_z['theta_fc_eigen'])
                 ? str_replace('.', ',', (string) $bw_z['theta_fc_eigen']) : '')) ?>"
             placeholder="<?= bw_e(isset($bw_z['theta_fc'])
                 ? str_replace('.', ',', (string) $bw_z['theta_fc']) : '') ?>"<?= bw_markierung('z_theta_fc[' . $bw_j . ']') ?>></td>
  <td><input data-role="none" type="text" name="z_theta_wp[<?= $bw_j ?>]" size="5"
             value="<?= bw_e(bw_eingabe('zonen', 'z_theta_wp[' . $bw_j . ']', !empty($bw_z['theta_wp_eigen'])
                 ? str_replace('.', ',', (string) $bw_z['theta_wp_eigen']) : '')) ?>"
             placeholder="<?= bw_e(isset($bw_z['theta_wp'])
                 ? str_replace('.', ',', (string) $bw_z['theta_wp']) : '') ?>"<?= bw_markierung('z_theta_wp[' . $bw_j . ']') ?>></td>
  <td><input data-role="none" type="text" name="z_giess_thema[<?= $bw_j ?>]" size="18"
             value="<?= bw_e(bw_eingabe('zonen', 'z_giess_thema[' . $bw_j . ']', isset($bw_z['giess_thema']) ? $bw_z['giess_thema'] : '')) ?>"
             placeholder="<?= bw_e(bw_t('ZONE.P_GIESS')) ?>"></td>
  <td><select data-role="none" name="z_giess_art[<?= $bw_j ?>]"<?= bw_markierung('z_giess_art[' . $bw_j . ']') ?>>
      <?php foreach (array('minuten' => bw_t('ZONE.GIESS_MINUTEN'),
                           'durchlaeufe' => bw_t('ZONE.GIESS_DURCHLAEUFE'),
                           'mm' => bw_t('ZONE.GIESS_MM')) as $bw_gk => $bw_gv) { ?>
      <option value="<?= bw_e($bw_gk) ?>"<?= bw_eingabe('zonen', 'z_giess_art[' . $bw_j . ']', isset($bw_z['giess_art']) ? $bw_z['giess_art'] : 'minuten') === $bw_gk ? ' selected' : '' ?>><?= bw_e($bw_gv) ?></option>
      <?php } ?></select></td>
</tr>
<?php } ?>
</table>
</div>
<p class="sm-hilfe"><?= bw_t('ZONE.FEIN_FUSSNOTE') ?></p>
<?php /* Gruppe 2 / MQTT (0.9.44, Entwurf bw 3.3): das Thema der Rueckmeldung ueber die Befehlsbruecke je Zone;
         das Feld davor ist das alte Rueckmeldethema (wird weiter angenommen, E8). */ ?>
<p class="sm-hilfe"><?= bw_e(bw_t('ZONE.RM_NEU_H')) ?></p>
<?php if ($bw_zonen) { ?>
<ul class="sm-hilfe">
<?php foreach ($bw_zonen as $bw_zr) { if (!is_array($bw_zr) || !isset($bw_zr['schluessel']) || (string) $bw_zr['schluessel'] === '') { continue; } ?>
<li><?= bw_e(!empty($bw_zr['name']) ? $bw_zr['name'] : $bw_zr['schluessel']) ?>: <span class="sm-mono"><?= bw_e(bw_rueckmeldung_thema($bw_zr['schluessel'], $bw_cfg)) ?></span></li>
<?php } ?>
</ul>
<?php } ?>

<?php /* Gardena-1 (Verbesserungsbau 01.10.2026): Ausgabe je Zone - ab Werk
         ueber Loxone. Der Geraetename kommt aus der GARDENA-App; die
         Schnittstelle hat keinen Listenbefehl, und die Dateien des Plugins
         GardenaSmartSystem liest die Bewaesserung nicht (vb_RAHMEN). */ ?>
<h3><?= bw_e(bw_t('ZONE.H_AUSGABE')) ?></h3>
<p class="sm-hilfe"><?= bw_t('ZONE.AUSGABE_ERKLAERUNG') ?></p>
<div class="sm-breit">
<table class="sm-tabelle">
<tr><th><?= bw_e(bw_t('ZONE.T_NAME')) ?></th><th><?= bw_e(bw_t('ZONE.T_AUSGABE')) ?></th>
    <th><?= bw_e(bw_t('ZONE.T_GARDENA_VENTIL')) ?></th></tr>
<?php for ($bw_j = 0; $bw_j < $bw_zeilen_n; $bw_j++) {
    $bw_z = isset($bw_zonen[$bw_j]) ? $bw_zonen[$bw_j] : array(); ?>
<tr>
  <td class="sm-hilfe"><?= !empty($bw_z['name']) ? bw_e($bw_z['name']) : '&mdash;' ?></td>
  <td><select data-role="none" name="z_ausgabe[<?= $bw_j ?>]"<?= bw_markierung('z_ausgabe[' . $bw_j . ']') ?>>
      <?php foreach (array('loxone' => bw_t('ZONE.AUSGABE_LOXONE'),
                           'gardena' => bw_t('ZONE.AUSGABE_GARDENA')) as $bw_ak => $bw_av) { ?>
      <option value="<?= bw_e($bw_ak) ?>"<?= bw_eingabe('zonen', 'z_ausgabe[' . $bw_j . ']', isset($bw_z['ausgabe']) ? $bw_z['ausgabe'] : 'loxone') === $bw_ak ? ' selected' : '' ?>><?= bw_e($bw_av) ?></option>
      <?php } ?></select></td>
  <td><input data-role="none" type="text" name="z_gardena_ventil[<?= $bw_j ?>]" size="22"
             value="<?= bw_e(bw_eingabe('zonen', 'z_gardena_ventil[' . $bw_j . ']', isset($bw_z['gardena_ventil']) ? $bw_z['gardena_ventil'] : '')) ?>"
             placeholder="<?= bw_e(bw_t('ZONE.P_GARDENA_VENTIL')) ?>"<?= bw_markierung('z_gardena_ventil[' . $bw_j . ']') ?>></td>
</tr>
<?php } ?>
</table>
</div>
<p class="sm-hilfe"><?= bw_t('ZONE.AUSGABE_FUSSNOTE') ?></p>

<?php /* 0.9.52: Rangfolge bei knappem Wasservorrat. */ ?>
<h3><?= bw_e(bw_t('ZONE.H_VORRAT')) ?></h3>
<p class="sm-hilfe"><?= bw_t('ZONE.VORRAT_ERKLAERUNG') ?></p>
<div class="sm-breit">
<table class="sm-tabelle">
<tr><th><?= bw_e(bw_t('ZONE.T_NAME')) ?></th><th><?= bw_e(bw_t('ZONE.T_WICHTIGKEIT')) ?></th>
    <th><?= bw_e(bw_t('ZONE.T_DURCHFLUSS')) ?></th></tr>
<?php for ($bw_j = 0; $bw_j < $bw_zeilen_n; $bw_j++) {
    $bw_z = isset($bw_zonen[$bw_j]) ? $bw_zonen[$bw_j] : array();
    $bw_wauto = bw_wichtigkeit_auto(isset($bw_z['bepflanzung']) ? $bw_z['bepflanzung'] : ''); ?>
<tr>
  <td class="sm-hilfe"><?= !empty($bw_z['name']) ? bw_e($bw_z['name']) : '&mdash;' ?></td>
  <td><select data-role="none" name="z_wichtigkeit[<?= $bw_j ?>]"<?= bw_markierung('z_wichtigkeit[' . $bw_j . ']') ?>>
      <?php foreach (array('0' => sprintf(bw_t('ZONE.WICHTIG_AUTO'), $bw_wauto), '1' => bw_t('ZONE.WICHTIG_1'),
                           '2' => bw_t('ZONE.WICHTIG_2'), '3' => bw_t('ZONE.WICHTIG_3')) as $bw_wk => $bw_wv) { ?>
      <option value="<?= bw_e($bw_wk) ?>"<?= (string) bw_eingabe('zonen', 'z_wichtigkeit[' . $bw_j . ']', isset($bw_z['wichtigkeit']) ? (string) (int) $bw_z['wichtigkeit'] : '0') === (string) $bw_wk ? ' selected' : '' ?>><?= bw_e($bw_wv) ?></option>
      <?php } ?></select></td>
  <td><input data-role="none" type="text" name="z_durchfluss[<?= $bw_j ?>]" size="6"
             value="<?= bw_e(bw_eingabe('zonen', 'z_durchfluss[' . $bw_j . ']', !empty($bw_z['durchfluss_lmin']) ? str_replace('.', ',', (string) $bw_z['durchfluss_lmin']) : '')) ?>"
             placeholder="<?= bw_e(bw_t('ZONE.P_DURCHFLUSS')) ?>"<?= bw_markierung('z_durchfluss[' . $bw_j . ']') ?>></td>
</tr>
<?php } ?>
</table>
</div>
<p class="sm-hilfe"><?= bw_t('ZONE.VORRAT_FUSSNOTE') ?></p>
<button data-role="none" class="sm-b sm-b-aktion" name="zonen_speichern" value="1"><?= bw_e(bw_t('ALLG.SPEICHERN')) ?></button>
</form>

<h2><?= bw_e(bw_t('ZONE.H_BECHER')) ?></h2>
<div class="sm-warnung"><?= bw_t('ZONE.BECHER_ERKLAERUNG') ?></div>
<?php /* Die vier Absaetze beantworten die Fragen, die der Text darueber
         offen liess - allen voran die des Hausherrn vom 06.09.2026:
         welchen Durchmesser muessen die Becher haben? Keinen bestimmten,
         und der Grund dafuer ist derselbe, aus dem 'gerade' das
         entscheidende Wort ist. */ ?>
<p class="sm-hilfe"><?= bw_t('ZONE.BECHER_DURCHMESSER') ?></p>
<p class="sm-hilfe"><?= bw_t('ZONE.BECHER_ZEIT') ?></p>
<p class="sm-hilfe"><?= bw_t('ZONE.BECHER_TROPF') ?></p>
<p class="sm-hilfe"><?= bw_t('ZONE.BECHER_ML') ?></p>
<?php if ($bw_zonen) { ?>
<form action="index.php" method="post">
  <?php echo bw_fmt(); ?>
<input data-role="none" type="hidden" name="activetab" value="tab-zones">
<div class="sm-feld"><label for="becher"><?= bw_e(bw_t('ZONE.L_BECHER_ZONE')) ?></label>
<select data-role="none" name="becher" id="becher"<?= bw_markierung('becher') ?>>
<?php foreach ($bw_zonen as $bw_z) { ?>
<option value="<?= bw_e($bw_z['schluessel']) ?>"<?= bw_eingabe('becher', 'becher', '') === (string) $bw_z['schluessel'] ? ' selected' : '' ?>><?= bw_e($bw_z['name']) ?></option>
<?php } ?>
</select></div>
<div class="sm-feld"><label for="becher_min"><?= bw_e(bw_t('ZONE.L_BECHER_MIN')) ?></label>
<input data-role="none" type="text" name="becher_min" id="becher_min" value="<?= bw_e(bw_eingabe('becher', 'becher_min', '15')) ?>"<?= bw_markierung('becher_min') ?>></div>
<div class="sm-feld"><label for="becher_mm"><?= bw_e(bw_t('ZONE.L_BECHER_MM')) ?></label>
<input data-role="none" type="text" name="becher_mm" id="becher_mm" value="<?= bw_e(bw_eingabe('becher', 'becher_mm', '')) ?>"<?= bw_markierung('becher_mm') ?>></div>
<button data-role="none" class="sm-b sm-b-aktion" name="becher_senden" value="1"><?= bw_e(bw_t('ZONE.K_BECHER')) ?></button>
</form>
<?php } ?>

<?php if ($bw_a && !empty($bw_a['zonen'])) { ?>
<h2><?= bw_e(bw_t('ZONE.H_STAND')) ?></h2>
<?php /* Neun Spalten (0.9.49: Kc und Phase) - sie gehoert in sm-breit (Regeln/04: mehr als sechs
         Spalten oder Eingabefelder). Ohne Ueberlauf macht
         .sm-tabelle{width:100%} in einem .sm-wrap mit max-width:980px die
         rechten Spalten unerreichbar; genau das ist dieser Linie am
         18.08.2026 schon einmal passiert. Die drei Eingabetabellen der
         Datei liegen laengst richtig. */ ?>
<div class="sm-breit">
<table class="sm-tabelle">
<tr><th><?= bw_e(bw_t('ZONE.T_NAME')) ?></th><th><?= bw_e(bw_t('ZONE.T_FUELLSTAND')) ?></th>
    <th><?= bw_e(bw_t('ZONE.T_DEFIZIT')) ?></th><th><?= bw_e(bw_t('ZONE.T_BEDARF')) ?></th>
    <th><?= bw_e(bw_t('ZONE.T_LITER')) ?></th><th><?= bw_e(bw_t('ZONE.T_MINUTEN')) ?></th>
    <th><?= bw_e(bw_t('ZONE.T_VENTILZEIT')) ?></th><th><?= bw_e(bw_t('ZONE.T_GEGOSSEN')) ?></th>
    <th><?= bw_e(bw_t('ZONE.T_KC')) ?></th></tr>
<?php $bw_kc_durch = array();     // 0.9.49: Zonen, deren Kultur laut Rechnung durch ist
foreach ($bw_zonen as $bw_z) {
    $bw_s = (string) $bw_z['schluessel'];
    $bw_e = isset($bw_a['zonen'][$bw_s]) ? $bw_a['zonen'][$bw_s] : null;
    if (!is_array($bw_e) || empty($bw_e['ok'])) { continue; }
    if (!empty($bw_e['kc_durch'])) { $bw_kc_durch[] = (string) $bw_z['name']; }
    $bw_ges = empty($bw_z['rate_gemessen']); ?>
<tr><td><?= bw_e($bw_z['name']) ?></td>
    <td><div class="sm-balken"><i style="width:<?= (int) $bw_e['fuellstand'] ?>%"></i></div>
        <span class="sm-hilfe"><?= (int) $bw_e['fuellstand'] ?> %</span></td>
    <td><?= number_format((float) $bw_e['dr'], 1, ',', '.') ?> mm</td>
    <td><?= number_format((float) $bw_e['bedarf_mm'], 1, ',', '.') ?> mm</td>
    <td><?= number_format((float) (isset($bw_e['liter']) ? $bw_e['liter'] : 0), 0, ',', '.') ?><?= $bw_ges ? ' <span class="sm-schaetz">*</span>' : '' ?></td>
    <td><?= number_format((float) (isset($bw_e['minuten']) ? $bw_e['minuten'] : 0), 0, ',', '.') ?><?= $bw_ges ? ' <span class="sm-schaetz">*</span>' : '' ?></td>
<?php   /* Erst der eingefrorene Nachtplan, dann der frische - dieselbe
             Reihenfolge wie in bw_zonenzeile() und im Sendeweg. Sonst zeigt
             die Tabelle eine andere Ventilzeit, als in Loxone ankommt. */
        $bw_jz = array();
        if (isset($bw_a['nachtplan']['je_zone'][$bw_s])
            && is_array($bw_a['nachtplan']['je_zone'][$bw_s])) {
            $bw_jz = $bw_a['nachtplan']['je_zone'][$bw_s];
        }
        if (!$bw_jz) {
            $bw_jz = isset($bw_plan['je_zone'][$bw_s]) && is_array($bw_plan['je_zone'][$bw_s])
                   ? $bw_plan['je_zone'][$bw_s] : array();
        }
        $bw_ged = in_array((string) $bw_z['name'],
            isset($bw_plan['ventilzeit_gedeckelt']) && is_array($bw_plan['ventilzeit_gedeckelt'])
                ? $bw_plan['ventilzeit_gedeckelt'] : array(), true); ?>
    <td><?= (int) (isset($bw_jz['sekunden_soll']) ? $bw_jz['sekunden_soll'] : 0) ?> s<?php
        if ($bw_ged) { echo ' <span class="sm-aus">' . bw_e(bw_t('ZONE.GEDECKELT')) . '</span>'; }
        /* 0.9.53: Wasservorrat - Notzone, Teilgabe, setzt aus. */
        $bw_zrz = isset($bw_plan['zisterne']) && is_array($bw_plan['zisterne']) ? $bw_plan['zisterne'] : array();
        if (!empty($bw_zrz['knapp']) && isset($bw_zrz['not']) && is_array($bw_zrz['not'])
            && in_array((string) $bw_z['name'], $bw_zrz['not'], true)) {
            echo ' <span class="sm-aus">' . bw_e(bw_t('ZONE.ZISTERNE_NOT_KURZ')) . '</span>';
        }
        if (!empty($bw_jz['zisterne_gekuerzt'])) { echo ' <span class="sm-aus">' . bw_e(bw_t('ZONE.ZISTERNE_GEKUERZT_KURZ')) . '</span>'; }
        if (!empty($bw_jz['zisterne_ausgelassen'])) { echo ' <span class="sm-aus">' . bw_e(bw_t('ZONE.ZISTERNE_AUS_KURZ')) . '</span>'; } ?></td>
    <td><?= isset($bw_e['gegossen_mm']) && $bw_e['gegossen_mm'] !== null
        ? number_format((float) $bw_e['gegossen_mm'], 1, ',', '.') . ' mm'
        : '<span class="sm-hilfe">&mdash;</span>' ?></td>
    <td><?= isset($bw_e['kc']) ? number_format((float) $bw_e['kc'], 2, ',', '.') : '&mdash;' ?><?php
        if (isset($bw_e['kc_phase']) && is_string($bw_e['kc_phase']) && preg_match('/^[a-z]+$/', $bw_e['kc_phase'])) {
            echo '<br><span class="sm-hilfe">' . bw_e(bw_t('ZONE.PHASE_' . strtoupper($bw_e['kc_phase']))) . '</span>';
        } ?></td></tr>
<?php } ?>
</table>
</div>
<?php if ($bw_kc_durch) { ?><p class="sm-aus"><?= sprintf(bw_t('ZONE.KC_DURCH'), bw_e(implode(', ', $bw_kc_durch))) ?></p><?php } ?>
<p class="sm-hilfe"><?= bw_t('ZONE.STAND_FUSSNOTE') ?></p>
<?php
/* Die Zonen ohne Niederschlagsrate BENENNEN.
 *
 * README und Quelltext sagen seit 0.9.1 zu: "der Grund lautet rate_fehlt,
 * und die Oberflaeche zeigt, welche Zone es betrifft". Der Plan liefert die
 * Namensliste in 'ohne_rate' - angezeigt wurde sie nirgends. Ausgerechnet
 * der Fall, den der Quelltext als den gefaehrlichsten des Moduls bezeichnet,
 * war damit unsichtbar. */
$bw_or = isset($bw_plan['ohne_rate']) && is_array($bw_plan['ohne_rate'])
    ? $bw_plan['ohne_rate'] : array();
if ($bw_or) { ?>
<div class="sm-fehler"><?= sprintf(bw_t('ZONE.OHNE_RATE'), bw_e(implode(', ', $bw_or))) ?></div>
<?php }
/* 0.9.52: Rangfolge des Wasservorrats - wer heute Nacht aussetzt, und fuer wen die Menge unbekannt ist. */
$bw_zr2 = isset($bw_plan['zisterne']) && is_array($bw_plan['zisterne']) ? $bw_plan['zisterne'] : array();
if (!empty($bw_zr2['ausgelassen'])) { ?>
<div class="sm-warnung"><?= bw_e(sprintf(bw_t('ZONE.ZISTERNE_AUSGELASSEN'), implode(', ', $bw_zr2['ausgelassen']),
    (int) $bw_zr2['verfuegbar_l'], (int) $bw_zr2['bedarf_l'])) ?></div>
<?php }
/* 0.9.53: Teilgabe und Notzonen. */
if (!empty($bw_zr2['gekuerzt']) && is_array($bw_zr2['gekuerzt'])) { ?>
<div class="sm-warnung"><?= bw_e(sprintf(bw_t('ZONE.ZISTERNE_GEKUERZT'), implode(', ', $bw_zr2['gekuerzt']))) ?></div>
<?php }
if (!empty($bw_zr2['knapp']) && !empty($bw_zr2['not']) && is_array($bw_zr2['not'])) { ?>
<div class="sm-warnung"><?= bw_e(sprintf(bw_t('ZONE.ZISTERNE_NOT'), implode(', ', $bw_zr2['not']))) ?></div>
<?php }
if (!empty($bw_zr2['ohne_menge'])) { ?>
<div class="sm-warnung"><?= bw_e(sprintf(bw_t('ZONE.ZISTERNE_OHNE_MENGE'), implode(', ', $bw_zr2['ohne_menge']))) ?></div>
<?php }
$bw_gd = isset($bw_plan['ventilzeit_gedeckelt']) && is_array($bw_plan['ventilzeit_gedeckelt'])
    ? $bw_plan['ventilzeit_gedeckelt'] : array();
if ($bw_gd) { ?>
<div class="sm-warnung"><?= sprintf(bw_t('ZONE.GEDECKELT_TEXT'), bw_e(implode(', ', $bw_gd))) ?></div>
<?php }
/* Und der Sensorhinweis, der bis 0.9.6 sorgfaeltig formuliert und niemandem
 * gezeigt wurde. */
foreach ($bw_zonen as $bw_z) {
    $bw_s = (string) $bw_z['schluessel'];
    $bw_e2 = isset($bw_a['zonen'][$bw_s]) ? $bw_a['zonen'][$bw_s] : null;
    if (is_array($bw_e2) && !empty($bw_e2['sensor_hinweis'])) { ?>
<div class="sm-warnung"><b><?= bw_e($bw_z['name']) ?>:</b> <?= bw_e($bw_e2['sensor_hinweis']) ?></div>
<?php }
} ?>
<?php } ?>
</div>

<!-- ============ Verlauf ============ -->
<div class="sm-seite<?= $bw_tab === 'tab-history' ? ' sm-active' : '' ?>" id="tab-history">
<h2><?= bw_e(bw_t('VERL.H_TITEL')) ?></h2>
<div class="sm-hinweis"><?= bw_t('VERL.ERKLAERUNG') ?></div>
<?php
$bw_vt = bw_verlauf_tage(60);
$bw_luecken = bw_verlauf_luecken();
if ($bw_luecken > 0) { ?>
<div class="sm-warnung"><?= sprintf(bw_t('VERL.LUECKEN'), (int) $bw_luecken) ?></div>
<?php }
if (!$bw_vt) { ?>
<div class="sm-hinweis"><?= bw_t('VERL.LEER') ?></div>
<?php } else {
    // Summen ueber den gezeigten Zeitraum - die Zahl, nach der man wirklich
    // sucht: wie viel ist verdunstet, wie viel ist gefallen, wie viel wurde
    // ausgebracht.
    $bw_s_et0 = 0.0; $bw_s_reg = 0.0; $bw_s_bew = 0.0;
    foreach ($bw_vt as $bw_t2) {
        $bw_s_et0 += (float) $bw_t2['et0'];
        $bw_s_reg += (float) $bw_t2['regen'];
        $bw_s_bew += (float) $bw_t2['bew_summe'];
    }
    $bw_max = 1.0;
    foreach ($bw_vt as $bw_t2) {
        $bw_max = max($bw_max, (float) $bw_t2['et0'], (float) $bw_t2['regen']);
    }
?>
<table class="sm-tabelle" style="max-width:560px">
<tr><th><?= bw_e(bw_t('VERL.T_ZEITRAUM')) ?></th><td><?= count($bw_vt) ?> <?= bw_e(bw_t('VERL.TAGE')) ?></td></tr>
<tr><th><?= bw_e(bw_t('VERL.T_S_ET0')) ?></th><td><?= number_format($bw_s_et0, 1, ',', '.') ?> mm</td></tr>
<tr><th><?= bw_e(bw_t('VERL.T_S_REGEN')) ?></th><td><?= number_format($bw_s_reg, 1, ',', '.') ?> mm</td></tr>
<tr><th><?= bw_e(bw_t('VERL.T_S_BEW')) ?></th><td><?= number_format($bw_s_bew, 1, ',', '.') ?> mm</td></tr>
</table>
<table class="sm-tabelle">
<tr><th><?= bw_e(bw_t('VERL.T_DATUM')) ?></th><th><?= bw_e(bw_t('VERL.T_ET0')) ?></th>
    <th><?= bw_e(bw_t('VERL.T_REGEN')) ?></th><th><?= bw_e(bw_t('VERL.T_BEW')) ?></th>
    <th><?= bw_e(bw_t('VERL.T_QUELLE')) ?></th></tr>
<?php foreach ($bw_vt as $bw_t2) { ?>
<tr>
  <td class="sm-mono"><?= bw_e($bw_t2['datum']) ?></td>
  <td><?= $bw_t2['et0'] === null ? '&mdash;' : number_format((float) $bw_t2['et0'], 2, ',', '.') ?>
      <div class="sm-balken" style="max-width:70px"><i style="width:<?= (int) (100 * (float) $bw_t2['et0'] / $bw_max) ?>%"></i></div></td>
  <td><?= $bw_t2['regen'] === null ? '&mdash;' : number_format((float) $bw_t2['regen'], 1, ',', '.') ?></td>
  <td><?php if ($bw_t2['bew_summe'] > 0) {
          echo number_format((float) $bw_t2['bew_summe'], 1, ',', '.');
          echo ' <span class="sm-hilfe">(';
          $bw_teile = array();
          foreach ($bw_t2['bewaesserung'] as $bw_zk => $bw_zw) {
              $bw_teile[] = bw_e($bw_zk) . ' ' . number_format((float) $bw_zw, 1, ',', '.');
          }
          echo implode(', ', $bw_teile) . ')</span>';
      } else { echo '<span class="sm-hilfe">&mdash;</span>'; } ?></td>
  <td class="sm-hilfe"><?= bw_e($bw_t2['quelle']) ?><?= $bw_t2['nachgetragen']
      ? ' <span class="sm-schaetz">' . bw_e(bw_t('VERL.NACHGETRAGEN')) . '</span>' : '' ?></td>
</tr>
<?php } ?>
</table>
<p class="sm-hilfe"><?= bw_t('VERL.FUSSNOTE') ?></p>
<?php } ?>
</div>

<!-- ============ MQTT ============ --><!-- ============ MQTT ============ -->
<div class="sm-seite<?= $bw_tab === 'tab-mqtt' ? ' sm-active' : '' ?>" id="tab-mqtt">

<?php /* O17 (Durchgang 30.09.2026): hier stand eine zweite, feste
         Ueberschrift "MQTT" (Regeln/04). */ ?>
<form action="index.php" method="post">
  <?php echo bw_fmt(); ?>
<input data-role="none" type="hidden" name="save_mqtt" value="1">
<input data-role="none" type="hidden" name="activetab" value="tab-mqtt">
<h2><?= bw_e(bw_t('EINST.H_MQTT')) ?></h2>
<label><input data-role="none" type="checkbox" name="mqtt_ein" value="1"<?= bw_eingabe_an('mqtt', 'mqtt_ein', !empty($bw_cfg['mqtt_ein'])) ? ' checked' : '' ?>>
  <?= bw_e(bw_t('EINST.L_MQTT_EIN')) ?></label>
<div class="sm-feld">
  <label for="mqtt_topic"><?= bw_e(bw_t('EINST.L_MQTT_TOPIC')) ?></label>
  <input data-role="none" type="text" name="mqtt_topic" id="mqtt_topic" value="<?= bw_e(bw_eingabe('mqtt', 'mqtt_topic', $bw_cfg['mqtt_topic'])) ?>"<?= bw_markierung('mqtt_topic') ?>>
</div>
<?php /* Gruppe 2 / MQTT (0.9.44, Entwurf gemeinsam 2.11): ab Werk aus, mit dem Satz zum offenen UDP-Eingang. */ ?>
<label><input data-role="none" type="checkbox" name="befehle_mqtt_ein" value="1"<?= bw_eingabe_an('mqtt', 'befehle_mqtt_ein', !empty($bw_cfg['befehle_mqtt_ein'])) ? ' checked' : '' ?>>
  <?= bw_e(bw_t('MQTT.L_BEFEHLE_EIN')) ?></label>
<p class="sm-hilfe"><?= bw_e(bw_t('MQTT.BEFEHLE_H')) ?></p>
<?php /* 0.9.52: zweiter Haken der Befehlsbruecke - nur fuer den Befehl "Ventil oeffnen", ab Werk aus. */ ?>
<label><input data-role="none" type="checkbox" name="befehl_ventil_ein" value="1"<?= bw_eingabe_an('mqtt', 'befehl_ventil_ein', !empty($bw_cfg['befehl_ventil_ein'])) ? ' checked' : '' ?>>
  <?= bw_e(bw_t('MQTT.L_VENTIL_EIN')) ?></label>
<p class="sm-hilfe"><?= bw_e(bw_t('MQTT.VENTIL_H')) ?></p>
<div class="sm-feld">
  <label for="befehl_ventil_max_min"><?= bw_e(bw_t('MQTT.L_VENTIL_MAX')) ?></label>
  <input data-role="none" type="text" name="befehl_ventil_max_min" id="befehl_ventil_max_min" size="4" value="<?= bw_e(bw_eingabe('mqtt', 'befehl_ventil_max_min', $bw_cfg['befehl_ventil_max_min'])) ?>"<?= bw_markierung('befehl_ventil_max_min') ?>>
  <p class="sm-hilfe"><?= bw_e(bw_t('MQTT.VENTIL_MAX_H')) ?></p>
</div>
<?php /* Schreibweise wie im uebrigen Plugin: die Knopf-Grundklasse dieser
         Linie ist die kurze Form, und die Legendenpunkte bekommen ihre
         Groesse aus '.sm-legende span' und ihre Farbe unmittelbar aus dem
         style-Attribut. Eine eigene Punktklasse und eine Klasse fuer die
         Knopfreihe gibt es in dieser Linie nicht - bis 0.9.18 standen beide
         als Namen im HTML, ohne dass der Stilblock sie kannte. */ ?>
<div class="sm-legende">
  <span class="sm-b-aktion"></span><?= bw_t('LEGENDE.AKTION') ?>
</div>
<button data-role="none" class="sm-b sm-b-aktion" type="submit"><?= bw_e(bw_t('ALLG.SPEICHERN')) ?></button>
</form>
<h2><?= bw_e(bw_t('MQTT.H_TITEL')) ?></h2>
<?php $bw_g = bw_mqtt_zustand(); ?>
<table class="sm-tabelle" style="max-width:520px">
<tr><td><?= bw_e(bw_t('MQTT.T_GATEWAY')) ?></td>
    <td class="<?= !empty($bw_g['autostart']) ? 'sm-an' : 'sm-aus' ?>"><?= !empty($bw_g['autostart'])
        ? bw_e(bw_t('MQTT.AUTOSTART_EIN')) : bw_e(bw_t('MQTT.AUTOSTART_AUS')) ?></td></tr>
<tr><td><?= bw_e(bw_t('MQTT.T_UDP')) ?></td><td class="sm-mono"><?= (int) (isset($bw_g['udpport']) ? $bw_g['udpport'] : 0) ?></td></tr>
</table>
<div class="sm-warnung"><?= bw_abo_text() ?></div>
<div class="sm-hinweis"><?= bw_t('MQTT.RUECKKANAL') ?></div>
<p class="sm-hilfe"><?= bw_t('MQTT.ABO_TEXT') ?></p>
<p><span class="sm-mono"><?= bw_e($bw_cfg['mqtt_topic']) ?>/#</span></p>

<h3><?= bw_e(bw_t('MQTT.H_THEMEN')) ?></h3>
<?php
/* Welche Themen ZURUECKBEHALTEN werden - aus bw_retain_tabelle() in
 * bw_test.php. Die Liste des Dienstes steht in bin/bewaesserung_dienst.py;
 * seit 0.9.27 haelt die Zeile "Retain" im Reiter Test beide gegeneinander
 * (bis dahin tat das kein Werkzeug, und dieser Kommentar sagte es selbst).
 *
 * Hausstandard seit 03.09.2026: Zustaende retained, Messwerte mit
 * Zeitbezug nicht, das Lebenszeichen nie. Bis 0.9.21 ging KEIN Thema
 * dieser Linie retained hinaus, und die Tabelle sagte dazu gar nichts.
 * Seit 0.9.34 wieder keines: auch der Plan gilt nur "fuer heute Nacht"
 * (Entscheidung 25.09.2026) - die Spalte sagt jetzt ueberall "nein". */
$bw_rt = bw_retain_tabelle();
$bw_ret = $bw_rt['global'];
$bw_ret_zone = $bw_rt['zone'];
?>
<div class="sm-breit">
<table class="sm-tabelle">
<tr><th><?= bw_e(bw_t('MQTT.T_THEMA')) ?></th><th><?= bw_e(bw_t('MQTT.T_BEDEUTUNG')) ?></th><th><?= bw_e(bw_t('MQTT.T_RETAIN')) ?></th></tr>
<?php /* Gruppe 2 (0.9.44): dazu das Lebenszeichen status/ok, status/ts, status/zaehler, status/befehle (sendet
         die Befehlsbruecke) und je Zone gemessen; "Bestand" heisst: fuer bestehende Anlagen weiter gesendet. */
$bw_bestand = array('ok', 'alter', 'ts', 'zaehler');
$bw_bestand_z = array('ok', 'defizit_mm', 'bedarf_mm');
$bw_bestand_t = ' <span class="sm-hilfe">(' . bw_e(bw_t('MQTT.BESTAND')) . ')</span>';
foreach (array('status/ok' => 'MQTT.B_STATUS_OK', 'status/zaehler' => 'MQTT.B_STATUS_ZAEHLER',
               'status/ts' => 'MQTT.B_STATUS_TS', 'status/befehle' => 'MQTT.B_STATUS_BEFEHLE') as $bw_k => $bw_v) { ?>
<tr><td class="sm-mono"><?= bw_e($bw_cfg['mqtt_topic'] . '/' . $bw_k) ?></td><td><?= bw_t($bw_v) ?></td>
    <td><span class="sm-hilfe"><?= bw_e(bw_t('MQTT.RETAIN_NEIN')) ?></span></td></tr>
<?php } ?>
<?php foreach (array('ok' => 'MQTT.B_OK', 'et0' => 'MQTT.B_ET0', 'giessen' => 'MQTT.B_GIESSEN',
                     'durchlaeufe' => 'MQTT.B_DURCHLAEUFE', 'noetige_durchlaeufe' => 'MQTT.B_NOETIG',
                     'reicht' => 'MQTT.B_REICHT', 'deckt' => 'MQTT.B_DECKT',
                     'alter' => 'MQTT.B_ALTER', 'ts' => 'MQTT.B_TS',
                     'zaehler' => 'MQTT.B_ZAEHLER',
                     'gesperrt' => 'MQTT.B_GESPERRT', 'sperrgrund' => 'MQTT.B_SPERRGRUND',
                     'plan_fest' => 'MQTT.B_PLANFEST',
                     'gekuerzt_min' => 'MQTT.B_GEKUERZT',
                     /* 0.9.52 */
                     'pausiert' => 'MQTT.B_PAUSIERT', 'pause_bis' => 'MQTT.B_PAUSE_BIS',
                     'ausgelassen' => 'MQTT.B_AUSGELASSEN') as $bw_k => $bw_v) { ?>
<tr><td class="sm-mono"><?= bw_e($bw_cfg['mqtt_topic'] . '/' . $bw_k) ?></td><td><?= bw_t($bw_v) ?><?= in_array($bw_k, $bw_bestand, true) ? $bw_bestand_t : '' ?></td>
    <td><?= in_array($bw_k, $bw_ret, true) ? bw_e(bw_t('MQTT.RETAIN_JA')) : '<span class="sm-hilfe">' . bw_e(bw_t('MQTT.RETAIN_NEIN')) . '</span>' ?></td></tr>
<?php } ?>
<?php foreach ($bw_zonen as $bw_z) { $bw_s = bw_e($bw_z['schluessel']);
    foreach (array('ok' => 'MQTT.B_ZONE_OK',
                   'defizit_mm' => 'MQTT.B_ZONE_DEFIZIT', 'bedarf_mm' => 'MQTT.B_ZONE_BEDARF',
                   'dr_mm' => 'MQTT.B_ZONE_DR', 'fuellstand' => 'MQTT.B_ZONE_FUELLSTAND',
                   'liter' => 'MQTT.B_ZONE_LITER', 'minuten' => 'MQTT.B_ZONE_MINUTEN',
                   'sekunden' => 'MQTT.B_ZONE_SEKUNDEN',
                   'durchlaeufe' => 'MQTT.B_ZONE_DURCHLAEUFE',
                   'gegossen_mm' => 'MQTT.B_ZONE_GEGOSSEN',
                   'gemessen' => 'MQTT.B_ZONE_GEMESSEN') as $bw_zk => $bw_zv) { ?>
<tr><td class="sm-mono"><?= bw_e($bw_cfg['mqtt_topic']) ?>/<?= $bw_s ?>/<?= bw_e($bw_zk) ?></td><td><?= sprintf(bw_t($bw_zv), bw_e($bw_z['name'])) ?><?= in_array($bw_zk, $bw_bestand_z, true) ? $bw_bestand_t : '' ?></td>
    <td><?= in_array($bw_zk, $bw_ret_zone, true) ? bw_e(bw_t('MQTT.RETAIN_JA')) : '<span class="sm-hilfe">' . bw_e(bw_t('MQTT.RETAIN_NEIN')) . '</span>' ?></td></tr>
<?php } } ?>
</table>
</div>
<p class="sm-hilfe"><?= bw_e(bw_t('MQTT.BESTAND_H')) ?></p>
</div>

<!-- ============ Einbindung in Loxone ============ -->
<div class="sm-seite<?= $bw_tab === 'tab-loxone' ? ' sm-active' : '' ?>" id="tab-loxone">
<h2><?= bw_e(bw_t('LOX.H_TITEL')) ?></h2>
<div class="sm-legende">
  <span class="sm-b-technik"></span><?= bw_t('LEGENDE.TECHNIK') ?><br>
  <span class="sm-b-aktion"></span><?= bw_t('LEGENDE.AKTION') ?>
</div>
<p class="sm-hilfe"><?= bw_t('LOX.EINLEITUNG') ?></p>
<?php
/* Gruppe 2 / MQTT (0.9.44; Entwurf bw 2.5, Nachtrag 2 Gruppe 1): MQTT ist der Weg des Musterprojekts (Schritt 1-7);
 * der bisherige HTTP-Weg steht zugeklappt unter "Bestehende Anlagen". Alle Namen kommen aus derselben Rechnung wie
 * der Dienst (bw_mqtt_praefix(), bw_mqtt_gateway_name()); Namenstabelle und Hakenliste aus bw_mqtt_namen(); die
 * Befehle aus bb_liste() der Befehlsbruecke (bw_bruecke_liste()). */
$bw_eb_pf = bw_mqtt_praefix($bw_cfg);
$bw_eb_m = bw_mqtt_zustand();
$bw_eb_gw = isset($bw_eb_m['fassung']) ? (int) $bw_eb_m['fassung'] : 0;
$bw_eb_nt = bw_mqtt_namen($bw_cfg);
$bw_eb_takt = max(60, min(3600, (int) (is_numeric($bw_cfg['takt']) ? $bw_cfg['takt'] : 300)));
list($bw_eb_bl, $bw_eb_bl_fehl) = bw_bruecke_liste(); ?>

<div class="sm-step" id="eb-mqtt">
<h3><?= bw_e(bw_t('LOX.MQ_S1_TITEL')) ?></h3>
<p class="sm-hilfe"><?= bw_e(bw_t('LOX.MQ_S1_TEXT')) ?></p>
<?php if (!empty($bw_cfg['mqtt_ein'])) { ?>
<p class="sm-hilfe" id="eb-mqtt-ein"><?= bw_e(sprintf(bw_t('LOX.MQ_S1_EIN'), $bw_eb_pf)) ?></p>
<?php } else { ?>
<div class="sm-fehler" id="eb-mqtt-aus"><b><?= bw_e(bw_t('LOX.MQ_S1_AUS')) ?></b></div>
<?php } ?>
</div>

<div class="sm-step" id="eb-gateway">
<h3><?= bw_e(bw_t('LOX.MQ_S2_TITEL')) ?></h3>
<?php if ($bw_eb_gw < 2) { ?>
<div class="sm-warnung"><?= bw_abo_text() ?></div>
<?php } ?>
<?php if ($bw_eb_gw <= 0 || $bw_eb_gw >= 2) {
    $bw_eb_haken = array();
    $bw_eb_seite = 0;
    foreach ($bw_eb_nt as $bw_e3) {
        if (!$bw_e3['haken']) { continue; }
        $bw_eb_haken[] = $bw_e3;
        if ($bw_e3['muster']) { $bw_eb_seite++; }
    } ?>
<p class="sm-hilfe" id="eb-v2"><?= bw_e(sprintf(bw_t('LOX.MQ_S2_V2'), $bw_eb_pf)) ?></p>
<div class="sm-breit"><table class="sm-tabelle" id="eb-hakenliste">
<tr><th>#</th><th><?= bw_e(bw_t('LOX.HAKEN_SP_THEMA')) ?></th><th><?= bw_e(bw_t('LOX.HAKEN_SP_NAME')) ?></th><th><?= bw_e(bw_t('LOX.HAKEN_SP_SEITE')) ?></th><th><?= bw_e(bw_t('LOX.HAKEN_SP_NC')) ?></th></tr>
<?php foreach ($bw_eb_haken as $bw_hi => $bw_h) { ?>
<tr><td><?= (int) $bw_hi + 1 ?></td><td class="sm-mono"><?= bw_e(bw_mqtt_thema($bw_h['thema'], $bw_cfg)) ?></td><td class="sm-mono"><?= bw_e($bw_h['name']) ?></td><td><?= $bw_h['muster'] ? bw_e(bw_t('LOX.HAKEN_JA')) : '&ndash;' ?></td><td><?= !empty($bw_h['noncached']) ? bw_e(bw_t('LOX.HAKEN_JA')) : '&ndash;' ?></td></tr>
<?php } ?>
</table></div>
<p class="sm-hilfe"><?= bw_e(sprintf(bw_t('LOX.HAKEN_ZAHL'), count($bw_eb_haken), $bw_eb_seite)) ?> <?= bw_e(bw_t('LOX.HAKEN_RESET')) ?></p>
<?php } ?>
<p class="sm-hilfe" id="eb-reconnect"><?= bw_e(bw_t('LOX.RECONNECT')) ?></p>
</div>

<?php /* Keine Importvorlage fuer die Werte (Entscheidung des Hausherrn 19.10.2026): je Zahl ein Virtueller Eingang,
   fuer sperrgrund ein Virtueller Texteingang, Name exakt (Kopierknopf). Der Kopierknopf braucht kein
   navigator.clipboard (LoxBerry laeuft ueber http, dort fehlt es): er markiert den Namen in einem Hilfsfeld und
   kopiert mit execCommand; geht beides nicht, steht danach der Name auf dem Knopf. */ ?>
<div class="sm-step" id="eb-eingaenge">
<h3><?= bw_e(bw_t('LOX.MQ_S3_TITEL')) ?></h3>
<p class="sm-hilfe"><?= bw_e(bw_t('LOX.MQ_S3_TEXT')) ?></p>
<ul class="sm-hilfe">
<li><?= bw_e(bw_t('LOX.MQ_S3_DIGITAL')) ?></li>
<li><?= bw_e(bw_t('LOX.MQ_S3_RECHTE')) ?></li>
<li><?= bw_e(bw_t('LOX.MQ_S3_MUSTER')) ?></li>
<li><?= bw_e(bw_t('LOX.MQ_S3_ZONE')) ?></li>
</ul>
<?php if (!$bw_zonen) { ?>
<p class="sm-hilfe"><?= bw_e(bw_t('LOX.NT_KEINE_ZONE')) ?></p>
<?php } ?>
<div class="sm-breit"><table class="sm-tabelle" id="eb-namen">
<tr><th><?= bw_e(bw_t('LOX.NT_NAME')) ?></th><th><?= bw_e(bw_t('LOX.NT_BEDEUTUNG')) ?></th><th><?= bw_e(bw_t('LOX.NT_BEREICH')) ?></th><th><?= bw_e(bw_t('LOX.NT_ART')) ?></th></tr>
<?php foreach ($bw_eb_nt as $bw_ne) { if ($bw_ne['gruppe'] === 'bestand') { continue; } ?>
<tr><td style="white-space:nowrap"><span class="sm-mono"><?= bw_e($bw_ne['name']) ?></span> <button data-role="none" type="button" class="sm-kopier" data-name="<?= bw_e($bw_ne['name']) ?>" title="<?= bw_e(bw_t('LOX.NT_KOPIEREN')) ?>"><?= bw_e(bw_t('LOX.NT_KOPIEREN')) ?></button></td>
<td><?= bw_e(bw_mqtt_bedeutung($bw_ne)) ?><?php if ($bw_ne['muster']) { ?> <span class="sm-hilfe">(<?= bw_e(bw_t('LOX.NT_SEITE')) ?>)</span><?php } ?></td>
<td class="sm-hilfe"><?= bw_e($bw_ne['bereich']) ?></td>
<td><?= bw_e(bw_t($bw_ne['art'] === 'text' ? 'LOX.NT_TEXT' : 'LOX.NT_ZAHL')) ?></td></tr>
<?php } ?>
</table></div>
<details>
<summary><?= bw_e(bw_t('LOX.NT_BESTAND_TITEL')) ?></summary>
<p class="sm-hilfe"><?= bw_e(bw_t('LOX.NT_BESTAND_TEXT')) ?></p>
<div class="sm-breit"><table class="sm-tabelle" id="eb-namen-bestand">
<tr><th><?= bw_e(bw_t('LOX.NT_NAME')) ?></th><th><?= bw_e(bw_t('LOX.NT_BEDEUTUNG')) ?></th><th><?= bw_e(bw_t('LOX.NT_BEREICH')) ?></th></tr>
<?php foreach ($bw_eb_nt as $bw_ne) { if ($bw_ne['gruppe'] !== 'bestand') { continue; } ?>
<tr><td class="sm-mono"><?= bw_e($bw_ne['name']) ?></td><td><?= bw_e(bw_mqtt_bedeutung($bw_ne)) ?></td><td class="sm-hilfe"><?= bw_e($bw_ne['bereich']) ?></td></tr>
<?php } ?>
</table></div>
</details>
<script>
(function () {
  var knoepfe = document.querySelectorAll('#eb-namen button.sm-kopier');
  for (var i = 0; i < knoepfe.length; i++) {
    knoepfe[i].addEventListener('click', function () {
      var f = document.createElement('textarea');
      f.value = this.getAttribute('data-name');
      f.setAttribute('readonly', '');
      f.style.position = 'absolute'; f.style.left = '-9999px';
      document.body.appendChild(f);
      f.select();
      var ok = false;
      try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
      document.body.removeChild(f);
      this.textContent = ok ? '✓' : this.getAttribute('data-name');
    });
  }
})();
</script>
</div>

<div class="sm-step" id="eb-ausfall">
<h3><?= bw_e(bw_t('LOX.MQ_S4_TITEL')) ?></h3>
<p class="sm-hilfe"><?= bw_e(sprintf(bw_t('LOX.MQ_S4_TEXT'), bw_mqtt_gateway_name('status/zaehler', $bw_cfg), 5 * $bw_eb_takt, $bw_eb_takt, bw_mqtt_gateway_name('status/ok', $bw_cfg))) ?></p>
</div>

<div class="sm-step" id="eb-befehle">
<h3><?= bw_e(bw_t('BEFEHL.TITEL')) ?></h3>
<?php if ($bw_eb_bl === null) { ?>
<div class="sm-fehler"><?= bw_e(sprintf(bw_t('BEFEHL.NICHT_LADBAR'), $bw_eb_bl_fehl)) ?></div>
<?php } else {
    $bw_eb_bp = function_exists('bb_pfade') ? bb_pfade() : array();
    $bw_eb_port = $bw_eb_bp ? bb_broker($bw_eb_bp)['udpin'] : (!empty($bw_eb_m['udpport']) ? (int) $bw_eb_m['udpport'] : 11884); ?>
<p class="sm-hilfe"><?= bw_e(sprintf(bw_t('BEFEHL.TEXT'), (int) $bw_eb_port)) ?></p>
<div class="<?= !empty($bw_cfg['befehle_mqtt_ein']) ? 'sm-hinweis' : 'sm-warnung' ?>" id="eb-befehle-haken"><?= bw_e(bw_t(!empty($bw_cfg['befehle_mqtt_ein']) ? 'BEFEHL.HAKEN_AN' : 'BEFEHL.HAKEN_AUS')) ?></div>
<?php if (!$bw_zonen) { ?>
<p class="sm-hilfe"><?= bw_e(bw_t('BEFEHL.KEINE_ZONE')) ?></p>
<?php } else {
    $bw_eb_b = $bw_eb_bl['befehle'][0]; ?>
<div class="sm-breit"><table class="sm-tabelle" id="eb-befehlsliste">
<tr><th><?= bw_e(bw_t('BEFEHL.SP_ZONE')) ?></th><th><?= bw_e(bw_t('BEFEHL.SP_TITEL')) ?></th><th><?= bw_e(bw_t('BEFEHL.SP_BEFEHL')) ?></th><th><?= bw_e(bw_t('BEFEHL.SP_SPERRE')) ?></th><th><?= bw_e(bw_t('BEFEHL.SP_QUITTUNG')) ?></th></tr>
<?php foreach ($bw_zonen as $bw_bz3) {
    if (!is_array($bw_bz3) || !isset($bw_bz3['schluessel']) || (string) $bw_bz3['schluessel'] === '') { continue; }
    $bw_bn3 = (isset($bw_bz3['name']) && trim((string) $bw_bz3['name']) !== '') ? trim((string) $bw_bz3['name']) : (string) $bw_bz3['schluessel']; ?>
<tr><td><?= bw_e($bw_bn3) ?></td>
<td><?= bw_e("Bew\u{e4}sserung " . $bw_bn3 . " R\u{fc}ckmeldung (MQTT)") ?><div class="sm-hilfe"><?= bw_e(bw_t($bw_eb_b['kachel'])) ?></div></td>
<td class="sm-mono"><?= bw_e('publish ' . bw_rueckmeldung_thema($bw_bz3['schluessel'], $bw_cfg) . ' <v.0>') ?></td>
<td class="sm-hilfe"><?= bw_e(sprintf(bw_t('BEFEHL.SPERRE'), (int) $bw_eb_b['sperre_s'])) ?></td>
<td><?= bw_e(bw_t($bw_eb_b['quittung'] === 'uebergeben' ? 'BEFEHL.QUITTUNG_UEBERGEBEN' : 'BEFEHL.QUITTUNG_AUSGEFUEHRT')) ?></td></tr>
<?php } ?>
</table></div>
<p class="sm-hilfe"><?= bw_e(bw_t('BEFEHL.ZONEN_H')) ?></p>
<?php } ?>
<?php /* 0.9.52: Pause, jetzt rechnen, Ventil oeffnen - je Befehl eine Zeile mit Erklaerung und Beispiel. */
      $bw_gz = array();
      foreach ($bw_zonen as $bw_bz4) {
          if (is_array($bw_bz4) && isset($bw_bz4['ausgabe']) && $bw_bz4['ausgabe'] === 'gardena' && !empty($bw_bz4['schluessel'])) { $bw_gz[] = $bw_bz4; }
      } ?>
<h4><?= bw_e(bw_t('BEFEHL.NEU_TITEL')) ?></h4>
<div class="sm-breit"><table class="sm-tabelle" id="eb-befehle-neu">
<tr><th><?= bw_e(bw_t('BEFEHL.SP_WAS')) ?></th><th><?= bw_e(bw_t('BEFEHL.SP_THEMA')) ?></th><th><?= bw_e(bw_t('BEFEHL.SP_WERT')) ?></th><th><?= bw_e(bw_t('BEFEHL.SP_BEISPIEL')) ?></th></tr>
<tr><td><?= bw_e(bw_t('BEFEHL.PAUSE_WAS')) ?></td><td class="sm-mono"><?= bw_e(bw_befehl_thema('pause', $bw_cfg)) ?></td>
    <td class="sm-hilfe"><?= bw_e(bw_t('BEFEHL.PAUSE_WERT')) ?></td>
    <td class="sm-mono"><?= bw_e('publish ' . bw_befehl_thema('pause', $bw_cfg) . ' 3') ?><div class="sm-hilfe"><?= bw_e(bw_t('BEFEHL.PAUSE_BSP')) ?></div></td></tr>
<tr><td><?= bw_e(bw_t('BEFEHL.RECHNEN_WAS')) ?></td><td class="sm-mono"><?= bw_e(bw_befehl_thema('rechnen', $bw_cfg)) ?></td>
    <td class="sm-hilfe"><?= bw_e(bw_t('BEFEHL.RECHNEN_WERT')) ?></td>
    <td class="sm-mono"><?= bw_e('publish ' . bw_befehl_thema('rechnen', $bw_cfg) . ' 1') ?><div class="sm-hilfe"><?= bw_e(bw_t('BEFEHL.RECHNEN_BSP')) ?></div></td></tr>
<?php $bw_vbz = $bw_gz ? $bw_gz[0]['schluessel'] : 'beet'; ?>
<tr><td><?= bw_e(bw_t('BEFEHL.VENTIL_WAS')) ?></td><td class="sm-mono"><?= bw_e(bw_befehl_thema('ventil/<zone>', $bw_cfg)) ?></td>
    <td class="sm-hilfe"><?= bw_e(sprintf(bw_t('BEFEHL.VENTIL_WERT'), (int) $bw_cfg['befehl_ventil_max_min'])) ?></td>
    <td class="sm-mono"><?= bw_e('publish ' . bw_befehl_thema('ventil/' . bw_zone_befehlsteil($bw_vbz), $bw_cfg) . ' 10') ?><div class="sm-hilfe"><?= bw_e(bw_t('BEFEHL.VENTIL_BSP')) ?></div></td></tr>
</table></div>
<div class="<?= !empty($bw_cfg['befehl_ventil_ein']) ? 'sm-hinweis' : 'sm-warnung' ?>" id="eb-ventil-haken"><?= bw_e(bw_t(!empty($bw_cfg['befehl_ventil_ein']) ? 'BEFEHL.VENTIL_HAKEN_AN' : 'BEFEHL.VENTIL_HAKEN_AUS')) ?></div>
<p class="sm-hilfe"><?= bw_e(bw_t('BEFEHL.VENTIL_NUR_GARDENA')) ?><?php if ($bw_gz) { echo ' ' . bw_e(sprintf(bw_t('BEFEHL.VENTIL_ZONEN'), implode(', ', array_map(function ($x) { return bw_befehl_thema('ventil/' . bw_zone_befehlsteil($x['schluessel'])); }, $bw_gz)))); } ?></p>
<p class="sm-hilfe"><?= bw_e(bw_t('BEFEHL.VENTIL_NIE_ZUGLEICH')) ?></p>
<p class="sm-hilfe"><?= bw_e(bw_t('BEFEHL.ABGEWIESEN_H')) ?></p>
<p class="sm-hilfe"><?= sprintf(bw_t('BEFEHL.QUITTUNG_H'), bw_e($bw_eb_bl['lebenszeichen'])) ?></p>
<?php if ($bw_zonen) { ?>
<form action="index.php" method="post" style="display:inline">
  <?php echo bw_fmt(); ?>
  <input data-role="none" type="hidden" name="activetab" value="tab-loxone">
  <button data-role="none" class="sm-b sm-b-technik" name="befehle_vorlage_laden" value="1"><?= bw_e(bw_t('BEFEHL.K_VORLAGE')) ?></button>
</form>
<p class="sm-hilfe"><?= bw_t('BEFEHL.VORLAGE_H') ?></p>
<?php } ?>
<?php } ?>
</div>

<div class="sm-step">
<h3><?= bw_e(bw_t('LOX.S3_TITEL')) ?></h3>
<p class="sm-hilfe"><?= bw_t('LOX.S3_TEXT') ?></p>
<?php
/* O12 (Durchgang 30.09.2026): die Listen kommen aus bw_baustein_liste()
 * (bw_lib.php). Welle Bild 11 VOLL (0.9.41): zwei Seiten, je Ueberschrift, Kasten "So
 * uebernehmen Sie diese Seite", Tabelle, Hinweise, Bild und Link
 * (bw_baustein_seite()); jeder Abschnitt immer sichtbar. Gruppe 2 (0.9.44): die Namen
 * der Eingaenge sind die des MQTT-Gateways (bw_mqtt_gateway_name()). */
foreach (array(1, 2) as $bw_ls) {
    $bw_lk = bw_baustein_seite($bw_ls); ?>
<h3><?= bw_e($bw_lk['titel']) ?></h3>
<div class="sm-hinweis"><b><?= bw_e(bw_t('BAUSTEIN.SO_TITEL')) ?></b>
<ol>
<?php foreach ($bw_lk['schritte'] as $bw_lt) { ?>
<li><?= $bw_lt ?></li>
<?php } ?>
</ol>
</div>
<table class="sm-tabelle">
<tr><th>#</th><th><?= bw_e(bw_t('LOX.T_BAUSTEIN')) ?></th><th><?= bw_e(bw_t('LOX.T_NAMENSVORSCHLAG')) ?></th>
    <th><?= bw_e(bw_t('LOX.T_PARAMETER')) ?></th><th><?= bw_e(bw_t('LOX.T_EINGAENGE')) ?></th></tr>
<?php foreach (bw_baustein_liste($bw_cfg, $bw_token, $bw_ls) as $bw_z2) { ?>
<tr><td><?= (int) $bw_z2[0] ?></td><td><?= $bw_z2[1] ?></td>
    <td class="sm-mono"><?= bw_e($bw_z2[2]) ?></td>
    <td><?= $bw_z2[3] !== '' ? $bw_z2[3] : '&mdash;' ?></td>
    <td class="sm-mono"><?= $bw_z2[4] ?></td></tr>
<?php } ?>
</table>
<p class="sm-hilfe"><b><?= bw_e(bw_t('BAUSTEIN.H_TITEL')) ?></b></p>
<ul class="sm-hilfe">
<?php foreach ($bw_lk['hinweise'] as $bw_lt) { ?>
<li><?= $bw_lt ?></li>
<?php } ?>
</ul>
<figure class="sm-bild">
<img src="<?= bw_e($bw_lk['bild']) ?>" alt="<?= bw_e(bw_t('LOX.BILD_ALT')) ?>" loading="lazy">
<figcaption><?= bw_e(sprintf(bw_t('LOX.BILD_UNTERSCHRIFT'), $bw_lk['seite'])) ?></figcaption>
</figure>
<p class="sm-hilfe"><?= bw_t('LOX.MUSTERPROJEKT') ?></p>
<?php } ?>
<p class="sm-hilfe"><?= bw_t('LOX.S3_ANSAGE') ?></p>
</div>

<div class="sm-step" id="eb-gegenprobe">
<h3><?= bw_e(bw_t('LOX.MQ_S7_TITEL')) ?></h3>
<p class="sm-hilfe"><?= bw_e(sprintf(bw_t('LOX.MQ_S7_TEXT'), bw_mqtt_gateway_name('status/zaehler', $bw_cfg), $bw_eb_takt)) ?></p>
</div>

<?php /* Gruppe 2 (0.9.44): der bisherige Weg ueber HTTP, zugeklappt - fuer bestehende Anlagen unveraendert (Vorlagen,
   Adresse mit Token, Token, Ausfallerkennung ueber ALTER, Gegenprobe, alte Rueckmeldevorlage). */ ?>
<details id="eb-http">
<summary><?= bw_e(bw_t('LOX.HTTP_TITEL')) ?></summary>
<p class="sm-hilfe"><?= bw_e(bw_t('LOX.HTTP_TEXT')) ?></p>

<div class="sm-step">
<h3><?= bw_e(bw_t('LOX.S1_TITEL')) ?></h3>
<p class="sm-hilfe"><?= bw_t('LOX.S1_TEXT') ?></p>
<table class="sm-tabelle">
<tr><th><?= bw_e(bw_t('LOX.T_TITEL')) ?></th><th><?= bw_e(bw_t('LOX.T_BEFEHL')) ?></th><th><?= bw_e(bw_t('LOX.T_BEDEUTUNG')) ?></th></tr>
<?php foreach (bw_status_felder() as $bw_feld => $bw_info) { ?>
<?php /* Titel UND Suchmuster kommen aus derselben Quelle wie die
         Importvorlage - bw_status_felder() und bw_check(). Die Muster stehen
         hier absichtlich NICHT woertlich: die Pruefzeile im Reiter Test sucht
         genau diese Zeichenfolge, und ein Kommentar darf nicht enthalten,
         wonach ein Werkzeug sucht. */ ?>
<tr><td class="sm-mono"><?= bw_e($bw_info[2]) ?></td><td class="sm-mono"><?= bw_e(bw_check($bw_feld)) ?></td>
    <td><?= bw_t($bw_info[1]) ?><?= $bw_info[0] !== '' ? ' [' . bw_e($bw_info[0]) . ']' : '' ?></td></tr>
<?php } ?>
</table>
<p class="sm-hilfe sm-mono">http://<?= bw_e(isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'loxberry') ?>/plugins/<?= bw_e($bw_p['plugin']) ?>/index.php?token=<?= bw_e($bw_token) ?>&amp;aktion=status</p>
<form action="index.php" method="post" style="display:inline">
  <?php echo bw_fmt(); ?>
  <input data-role="none" type="hidden" name="activetab" value="tab-loxone">
  <?php /* Grau: Vorlage-Knoepfe im Reiter "Einbindung in Loxone" sind
           technische Auskunft, nicht "liest nur" (Regeln/04). */ ?>
  <button data-role="none" class="sm-b sm-b-technik" name="vorlage_laden" value="1"><?= bw_e(bw_t('LOX.K_VORLAGE')) ?></button>
</form>
<p class="sm-hilfe"><?= bw_t('LOX.IMPORT_HINWEIS') ?></p>
<?php $bw_lz = bw_zonen(); ?>
<?php if ($bw_lz) { ?>
<p class="sm-hilfe"><?= bw_t('LOX.ERKLAERUNG_ZONE') ?></p>
<form action="index.php" method="post" style="display:inline">
  <?php echo bw_fmt(); ?>
  <input data-role="none" type="hidden" name="activetab" value="tab-loxone">
  <label for="bw_vorlage_zone"><?= bw_e(bw_t('LOX.L_ZONE')) ?></label>
  <select data-role="none" name="zone" id="bw_vorlage_zone">
  <?php foreach ($bw_lz as $bw_lzz) { if (!is_array($bw_lzz) || !isset($bw_lzz['schluessel'])) { continue; } ?>
    <option value="<?= bw_e($bw_lzz['schluessel']) ?>"><?= bw_e((isset($bw_lzz['name']) ? $bw_lzz['name'] : '') . ' (' . $bw_lzz['schluessel'] . ')') ?></option>
  <?php } ?>
  </select>
  <button data-role="none" class="sm-b sm-b-technik" name="zonenvorlage_laden" value="1"><?= bw_e(bw_t('LOX.K_ZONENVORLAGE')) ?></button>
</form>
<p class="sm-hilfe"><?= bw_t('LOX.ERKLAERUNG_RM') ?></p>
<form action="index.php" method="post" style="display:inline">
  <?php echo bw_fmt(); ?>
  <input data-role="none" type="hidden" name="activetab" value="tab-loxone">
  <button data-role="none" class="sm-b sm-b-technik" name="rueckmeldung_laden" value="1"><?= bw_e(bw_t('LOX.K_RUECKMELDUNG')) ?></button>
</form>
<?php } else { ?>
<p class="sm-hilfe"><?= bw_t('LOX.KEINE_ZONE') ?></p>
<?php } ?>
</div>

<div class="sm-step">
<h3><?= bw_e(bw_t('LOX.S2_TITEL')) ?></h3>
<p class="sm-hilfe"><?= bw_t('LOX.S2_TEXT') ?></p>
<div class="sm-hinweis"><?= bw_t('LOX.S2_HINWEIS') ?></div>
</div>

<div class="sm-step">
<h3><?= bw_e(bw_t('LOX.S4_TITEL')) ?></h3>
<p class="sm-hilfe"><?= bw_t('LOX.S4_TEXT') ?></p>
<table class="sm-tabelle"><tr><th><?= bw_e(bw_t('LOX.T_TOKEN')) ?></th><td class="sm-mono"><?= bw_e($bw_token) ?></td></tr></table>
<form action="index.php" method="post" style="display:inline">
  <?php echo bw_fmt(); ?>
  <input data-role="none" type="hidden" name="activetab" value="tab-loxone">
  <button data-role="none" class="sm-b sm-b-aktion" name="token_neu" value="1"
    onclick="return confirm(<?= bw_e(json_encode(strip_tags(html_entity_decode(bw_t('LOX.TOKEN_FRAGE'), ENT_QUOTES, 'UTF-8')))) ?>)"><?= bw_e(bw_t('LOX.K_TOKEN_NEU')) ?></button>
</form>
</div>

<div class="sm-step">
<h3><?= bw_e(bw_t('LOX.S5_TITEL')) ?></h3>
<?php /* O13 (Durchgang 30.09.2026): die Verzoegerung aus 3 x max(600, takt). */ ?>
<p class="sm-hilfe"><?= sprintf(bw_t('LOX.S5_TEXT'), (int) ceil(bw_ok_grenze($bw_cfg) / 60)) ?></p>
</div>

<div class="sm-step">
<h3><?= bw_e(bw_t('LOX.S6_TITEL')) ?></h3>
<p class="sm-hilfe"><?= bw_t('LOX.S6_TEXT') ?></p>
<p class="sm-hilfe sm-mono">http://<?= bw_e(isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'loxberry') ?>/plugins/<?= bw_e($bw_p['plugin']) ?>/index.php?token=<?= bw_e($bw_token) ?>&amp;selftest=1</p>
</div>
</details>
</div>

<!-- ============ Test ============ -->
<div class="sm-seite<?= $bw_tab === 'tab-test' ? ' sm-active' : '' ?>" id="tab-test">
<h2><?= bw_e(bw_t('TEST.H_SELBSTPRUEFUNG')) ?></h2>
<p class="sm-hilfe"><?= bw_t('TEST.EINLEITUNG') ?></p>
<?php /* Nur im offenen Reiter rechnen. Der PHP-Ausdruck lief bis
         0.9.18 bei JEDEM Seitenaufbau - 'sm-active' steuert nur die
         Sichtbarkeit -, und darin steckt ein HTTP-Aufruf des eigenen
         Endpunkts mit fuenf Sekunden Zeitgrenze. Gemessen wurden 3,5 s
         je Aufruf des Reiters Einstellungen. */ ?>
<?php if ($bw_tab === 'tab-test') { ?>
<?= bw_pruefungen_html() ?>
<?php } else { ?>
<p class="sm-hilfe"><?= bw_e(bw_t('TEST.NUR_IM_REITER')) ?></p>
<?php } ?>

<h2><?= bw_e(bw_t('TEST.H_LESEN')) ?></h2>
<div class="sm-legende">
  <span class="sm-b-lesen"></span><?= bw_t('LEGENDE.LESEN') ?><br>
  <span class="sm-b-technik"></span><?= bw_t('LEGENDE.TECHNIK') ?><br>
  <span class="sm-b-aktion"></span><?= bw_t('LEGENDE.AKTION') ?>
</div>
<form action="index.php" method="post">
  <?php echo bw_fmt(); ?>
  <input data-role="none" type="hidden" name="activetab" value="tab-test">
  <button data-role="none" class="sm-b sm-b-lesen" name="test" value="status"><?= bw_e(bw_t('TEST.K_STATUS')) ?></button>
  <button data-role="none" class="sm-b sm-b-technik" name="test" value="roh"><?= bw_e(bw_t('TEST.K_ROH')) ?></button>
  <button data-role="none" class="sm-b sm-b-technik" name="selbsttest" value="1"><?= bw_e(bw_t('TEST.K_SELBSTTEST')) ?></button>
</form>

<?php /* Schaltende Knoepfe stehen unter EIGENER Ueberschrift, nie in
         derselben Reihe wie lesende (Regeln/04). "Jetzt rechnen" ruft
         dienst.sh einmal auf: es schreibt abbild.json und veroeffentlicht
         die MQTT-Themen neu, aus denen der Miniserver GIESSEN und
         DURCHLAEUFE liest. Bis 0.9.21 stand der Knopf zwischen "Status
         ansehen" und "Selbstpruefung", unter der Ueberschrift
         "Ansehen und rechnen". */ ?>
<h2><?= bw_e(bw_t('TEST.H_SCHALTEN')) ?></h2>
<div class="sm-warnung"><?= bw_t('TEST.SCHALTEN_HINWEIS') ?></div>
<form action="index.php" method="post">
  <?php echo bw_fmt(); ?>
  <input data-role="none" type="hidden" name="activetab" value="tab-test">
  <button data-role="none" class="sm-b sm-b-aktion" name="test" value="rechnen"><?= bw_e(bw_t('TEST.K_RECHNEN')) ?></button>
</form>
<?php /* Nr. 36 b: Testansage per POST, danach 303 - F5 spricht nicht erneut. */ ?>
<form action="index.php" method="post">
  <?php echo bw_fmt(); ?>
  <input data-role="none" type="hidden" name="activetab" value="tab-test">
  <button data-role="none" class="sm-b sm-b-aktion" name="ansage_test" value="1"><?= bw_e(bw_t('TEST.K_ANSAGE_TEST')) ?></button>
<?php /* Welle Mehrfach-Ziele (Sprachmodul 1.2.1): je weiteres Ziel ein Knopf "Testansage an Ziel n (Geraet (Plugin))";
   ohne weitere Ziele nichts. */
if (bw_mit_zielen()) { echo ansage_testknoepfe_html(bw_tts($bw_cfg), bw_ansage_k(), array('klasse' => 'sm-btn sm-b-aktion')); } ?>
</form>
<?= bw_ansage_lage_html() ?>
<p class="sm-hilfe"><?= bw_t('TEST.ANSAGE_TEST_HILFE') ?></p>
<?php if ($bw_ausgabe !== '') { ?>
<div class="sm-log"><?= bw_e($bw_ausgabe) ?></div>
<?php } ?>

<h2><?= bw_e(bw_t('TEST.H_UNGEPRUEFT')) ?></h2>
<div class="sm-warnung"><?= bw_t('TEST.UNGEPRUEFT') ?></div>
</div>

<!-- ============ Logdateien ============ -->
<div class="sm-seite<?= $bw_tab === 'tab-log' ? ' sm-active' : '' ?>" id="tab-log">
<h2><?= bw_e(bw_t('LOG.H_TITEL')) ?></h2>
<p class="sm-hilfe"><?= bw_t('LOG.ERKLAERUNG') ?></p>
<p class="sm-hilfe sm-mono"><?= bw_e($bw_p['log']) ?></p>
<?php
$bw_zeilen = array();
if (is_file($bw_p['log'])) {
    $bw_alle2 = @file($bw_p['log'], FILE_IGNORE_NEW_LINES);
    if (is_array($bw_alle2)) { $bw_zeilen = array_slice($bw_alle2, -400); }
}
if (!$bw_zeilen) { ?>
<div class="sm-hinweis"><?= bw_t('LOG.LEER') ?></div>
<?php } else { ?>
<div class="sm-log"><?= bw_e(implode("\n", $bw_zeilen)) ?></div>
<?php } ?>
<div class="sm-legende"><span class="sm-b-aktion"></span><?= bw_t('LEGENDE.AKTION_LOG') ?></div>
<form action="index.php" method="post">
  <?php echo bw_fmt(); ?>
  <input data-role="none" type="hidden" name="activetab" value="tab-log">
  <label><input data-role="none" type="checkbox" name="log_bestaetigt" value="1"> <?= bw_e(bw_t('LOG.L_BESTAETIGEN')) ?></label><br>
  <button data-role="none" class="sm-b sm-b-aktion" name="log_leeren" value="1"><?= bw_e(bw_t('LOG.K_LEEREN')) ?></button>
</form>
</div>

</div><!-- /sm-wrap -->

<script>
(function () {
	var reiter = document.querySelectorAll('.sm-tab');
	function zeige(id) {
		reiter.forEach(function (r) { r.classList.toggle('sm-active', r.dataset.ziel === id); });
		document.querySelectorAll('.sm-seite').forEach(function (s) { s.classList.toggle('sm-active', s.id === id); });
		document.querySelectorAll('input[name="activetab"]').forEach(function (f) { f.value = id; });
		if (history.replaceState) { history.replaceState(null, '', 'index.php?form=' + id.replace('tab-', '')); }
	}
	reiter.forEach(function (r) {
		// 0.9.49: die Pruefzeilen rechnet nur ein echter Abruf des Reiters. Bis 0.9.48 zeigte der Klick nur den Hinweissatz.
		if (r.dataset.ziel === 'tab-test') { return; }
		r.addEventListener('click', function (e) { e.preventDefault(); zeige(r.dataset.ziel); });
	});
	zeige(<?= json_encode($bw_tab) ?>);
})();
</script>
<script src="beschriftung.js?v=<?= (int) @filemtime(__DIR__ . '/beschriftung.js') ?>" defer></script>

<?php
if ($bw_rahmen) {
    LBWeb::lbfooter();
}
