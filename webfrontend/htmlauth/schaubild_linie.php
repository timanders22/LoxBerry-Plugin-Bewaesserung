<?php
/** Schaubild der Linie: was gezeigt und bedient wird. Zeichnen, Pruefen und Senden macht schaubild.php. */
if (!function_exists('bw_config')) {
    $bw_sb = basename(dirname(__DIR__)) === 'plugins' ? dirname(__DIR__, 3) . '/html/plugins/' . basename(__DIR__) : dirname(__DIR__) . '/html';
    require_once $bw_sb . '/bw_lib.php';
}
if (PHP_SAPI !== 'cli' && realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) { http_response_code(403); exit; }

if (!function_exists('bw_schaubild')) {

function bw_schaubild_zahl($w, $einheit, $stellen = 0)
{
    return schaubild_mit(is_numeric($w) ? (float) $w : null, array('einheit' => $einheit, 'stellen' => $stellen), bw_schaubild_linie());
}

/** Das laufende oder naechste Giessfenster: array(Beginn, Ende) oder null. */
function bw_schaubild_fenster(array $c, $jetzt)
{
    $v = bw_hhmm($c['fenster_von']);
    $b = bw_hhmm($c['fenster_bis']);
    if ($v === null || $b === null || $v === $b) { return null; }
    foreach (array(-1, 0, 1) as $k) {
        $d = (int) date('j', $jetzt) + $k;
        $a = mktime(intdiv($v, 60), $v % 60, 0, (int) date('n', $jetzt), $d, (int) date('Y', $jetzt));
        $e = mktime(intdiv($b, 60), $b % 60, 0, (int) date('n', $jetzt), $d + ($b > $v ? 0 : 1), (int) date('Y', $jetzt));
        if ($e > $jetzt) { return array($a, $e); }
    }
    return null;
}

/** Schritte des GARDENA-Laufs im gezeigten Fenster je Zone; leer, solange der Dienst keinen Fahrplan angelegt hat. */
function bw_schaubild_lauf($von, $bis)
{
    $d = bw_json_lesen(bw_paths()['datadir'] . '/ventil_lauf.json');
    $art = array('geplant' => 'plan', 'offen' => 'warn', 'fertig' => 'gut');
    $aus = array();
    foreach (isset($d['schritte']) && is_array($d['schritte']) ? $d['schritte'] : array() as $s) {
        if (!is_array($s) || !isset($s['zone'], $s['beginn'], $s['ende'], $s['stand']) || !empty($s['alt'])) { continue; }
        if ($s['ende'] <= $von || $s['beginn'] >= $bis) { continue; }
        $aus[(string) $s['zone']][] = array('von' => (int) $s['beginn'], 'bis' => (int) $s['ende'], 'stand' => (string) $s['stand'],
            'art' => isset($art[$s['stand']]) ? $art[$s['stand']] : 'schlecht');
    }
    return $aus;
}

function bw_schaubild()
{
    $L = bw_schaubild_linie();
    $c = bw_config(false);
    $a = bw_abbild();
    $jetzt = time();
    $zd = bw_json_lesen(bw_paths()['zonen']);
    $zonen = isset($zd['zonen']) && is_array($zd['zonen']) ? $zd['zonen'] : array();
    $plan = isset($a['plan']) && is_array($a['plan']) ? $a['plan'] : array();
    $fest = isset($a['nachtplan']) && is_array($a['nachtplan']) ? $a['nachtplan'] : array();
    $sp = isset($a['sperre']) && is_array($a['sperre']) ? $a['sperre'] : array();
    $n = bw_durchlaeufe();
    $fe = bw_schaubild_fenster($c, $jetzt);
    $lauf = $fe === null ? array() : bw_schaubild_lauf($fe[0], $fe[1]);
    $regler = array();
    $gabe = array();
    foreach ($zonen as $z) {
        $s = isset($z['schluessel']) ? (string) $z['schluessel'] : '';
        $jz = isset($fest['je_zone'][$s]) ? $fest['je_zone'][$s] : (isset($plan['je_zone'][$s]) ? $plan['je_zone'][$s] : array());
        $m = min($n, isset($jz['durchlaeufe']) ? (int) $jz['durchlaeufe'] : 0);
        $sek = isset($jz['sekunden_soll']) ? (int) $jz['sekunden_soll'] : 0;
        if ($s !== '' && !empty($z['im_zyklus']) && $m > 0 && $sek > 0) { $gabe[$s] = array($m, $sek, isset($z['ausgabe']) && $z['ausgabe'] === 'gardena' ? 1 : 0); }
    }

    $karten = array();
    foreach ($zonen as $z) {
        $s = isset($z['schluessel']) ? (string) $z['schluessel'] : '';
        if ($s === '') { continue; }
        $e = isset($a['zonen'][$s]) && is_array($a['zonen'][$s]) ? $a['zonen'][$s] : array();
        $gilt = !empty($e['ok']);
        $offen = null;
        foreach (isset($lauf[$s]) ? $lauf[$s] : array() as $x) { if ($x['stand'] === 'offen') { $offen = $x['bis']; } }
        $k = array('name' => isset($z['name']) && $z['name'] !== '' ? (string) $z['name'] : $s, 'werte' => array(), 'regler' => array(),
            'lage' => !$gilt ? ($e ? 'fehler' : 'weg') : ($offen !== null || isset($gabe[$s]) ? 'an' : (!empty($sp['aktiv']) && !empty($e['noetig']) ? 'warn' : 'aus')),
            'text' => !$gilt ? bw_t('BILD.OHNE_RECHNUNG') : ($offen !== null ? sprintf(bw_t('BILD.OFFEN_BIS'), date('H:i', $offen))
                : (isset($gabe[$s]) ? sprintf(bw_t('BILD.GABE'), $gabe[$s][0], schaubild_dauer($gabe[$s][1], $L)) : bw_t('BILD.KEINE_GABE'))));
        if ($gilt && isset($e['fuellstand'], $e['taw'], $e['raw']) && $e['taw'] > 0) {
            $k['anteil'] = (float) $e['fuellstand'];
            $k['anteil_text'] = sprintf(bw_t('BILD.FUELLSTAND'), bw_schaubild_zahl($e['fuellstand'], '%'), bw_schaubild_zahl(100 * (1 - $e['raw'] / $e['taw']), '%'));
            $k['werte'][] = array(bw_t('BILD.W_DEFIZIT'), sprintf(bw_t('BILD.VON'), bw_schaubild_zahl($e['dr'], 'mm', 1), bw_schaubild_zahl($e['taw'], 'mm')));
            $k['werte'][] = array(bw_t('BILD.W_BEDARF'), bw_schaubild_zahl($e['bedarf_mm'], 'mm', 1) . (!empty($e['liter']) ? ' (' . bw_schaubild_zahl($e['liter'], 'l') . ')' : ''));
        }
        if ($gilt && isset($e['gegossen_mm'])) { $k['werte'][] = array(bw_t('BILD.W_GEGOSSEN'), bw_schaubild_zahl($e['gegossen_mm'], 'mm', 1)); }
        if (isset($z['ausgabe']) && $z['ausgabe'] === 'gardena' && count($regler) < 8) {
            $t = bw_zone_befehlsteil($s);
            $regler[] = array('id' => 'ventil_' . $t, 'name' => bw_t('BILD.R_VENTIL'), 'befehl' => 'ventil/{zone}', 'teile' => array('zone' => $t), 'wert' => null, 'anfang' => min(10, (int) $c['befehl_ventil_max_min']),
                'max' => (int) $c['befehl_ventil_max_min'], 'einheit' => 'min', 'rueckmeldung' => false, 'frage' => sprintf(bw_t('BILD.F_VENTIL'), $k['name']), 'hilfe' => bw_t('BILD.H_VENTIL'));
            $k['regler'][] = 'ventil_' . $t;
        }
        $karten[] = $k;
    }
    $zi = isset($a['zisterne']) && is_array($a['zisterne']) ? $a['zisterne'] : array();
    if (!empty($zi['eingerichtet'])) {
        $da = !empty($zi['ok']);
        $karten[] = array('name' => bw_t('BILD.VORRAT'), 'text' => $da ? (!empty($zi['an_reserve']) ? bw_t('BILD.AN_RESERVE') : '') : bw_t('ZISTERNE.KEIN_WERT'), 'lage' => $da ? (!empty($zi['an_reserve']) ? 'warn' : 'an') : 'weg',
            'anteil' => $da ? (float) $zi['prozent'] : null, 'anteil_text' => $da ? sprintf(bw_t('BILD.VORRAT_STAND'), bw_schaubild_zahl($zi['vorrat_l'], 'l'), bw_schaubild_zahl($zi['volumen_l'], 'l')) : '',
            'werte' => $da ? array(array(bw_t('BILD.W_FREI'), bw_schaubild_zahl($zi['verfuegbar_l'], 'l'))) : array(), 'regler' => array('reserve'));
        $regler[] = array('id' => 'reserve', 'name' => bw_t('BILD.R_RESERVE'), 'einstellung' => true, 'art' => 'ganz', 'min' => 0, 'max' => 90, 'einheit' => '%', 'wert' => (int) $c['zisterne_reserve_prozent']);
    }
    $teile = array(array('art' => 'karten', 'id' => 'zonen', 'titel' => bw_t('BILD.T_ZONEN'), 'text' => bw_t('BILD.X_ZONEN'), 'karten' => $karten, 'leer' => bw_t('BILD.LEER_ZONEN')));

    $spuren = array();
    foreach ($zonen as $z) {
        $s = isset($z['schluessel']) ? (string) $z['schluessel'] : '';
        if ($fe === null || !isset($gabe[$s]) && !isset($lauf[$s])) { continue; }
        $st = array();
        if (isset($lauf[$s])) {
            foreach ($lauf[$s] as $x) { $st[] = array('von' => $x['von'], 'bis' => $x['bis'], 'art' => $x['art'], 'text' => in_array($x['stand'], array('geplant', 'offen', 'fertig'), true) ? bw_t('BILD.S_' . strtoupper($x['stand'])) : bw_t('BILD.S_AUS')); }
        } else {
            $summe = 0;
            $vor = 0;
            foreach ($gabe as $k => $x) { if ($x[2] === $gabe[$s][2]) { if ($k === $s) { $vor = $summe; } $summe += $x[1]; } }
            for ($d = 0; $d < $gabe[$s][0]; $d++) {
                $b = $fe[0] + $d * ($summe + 60 * (int) $c['pause_min']) + $vor;
                if ($b < $fe[1]) { $st[] = array('von' => $b, 'bis' => min($fe[1], $b + $gabe[$s][1]), 'art' => 'plan', 'text' => bw_t('BILD.S_GEPLANT')); }
            }
        }
        $spuren[] = array('name' => isset($z['name']) && $z['name'] !== '' ? (string) $z['name'] : $s, 'unter' => isset($gabe[$s]) ? $gabe[$s][0] . ' × ' . schaubild_dauer($gabe[$s][1], $L) : '', 'strecken' => $st);
    }
    $grund = !empty($sp['aktiv']) && !empty($sp['grund']) ? $sp['grund'] : (!empty($plan['grund']) ? $plan['grund'] : '');
    $grund = is_string($grund) && preg_match('/^[a-z_]{1,40}\z/', $grund) === 1 ? bw_t('GRUND.' . strtoupper($grund)) : '';
    $teile[] = array('art' => 'zeitleiste', 'id' => 'plan', 'titel' => bw_t('BILD.T_PLAN'), 'text' => bw_t('BILD.X_PLAN'), 'von' => $fe === null ? 0 : $fe[0], 'bis' => $fe === null ? 0 : $fe[1], 'jetzt' => $jetzt, 'spuren' => $spuren,
        'leer' => empty($a['ts']) ? bw_t('BILD.LEER_PLAN') : rtrim(bw_t('BILD.KEIN_PLAN') . ($grund !== '' ? ' ' . sprintf(bw_t('BILD.GRUND'), $grund) : '')));

    $et0 = array();
    $regen = array();
    foreach (array_reverse(bw_verlauf_tage(30)) as $t) {
        $ts = strtotime($t['datum'] . ' 12:00');
        if ($ts === false) { continue; }
        $et0[] = array($ts, $t['et0']);
        $regen[] = array($ts, $t['regen']);
    }
    $teile[] = array('art' => 'verlauf', 'id' => 'tage', 'titel' => bw_t('BILD.T_TAGE'), 'text' => bw_t('BILD.X_TAGE'), 'einheit' => 'mm', 'stellen' => 1, 'min' => 0, 'luecke' => 130000, 'leer' => bw_t('BILD.LEER_TAGE'),
        'reihen' => array(array('name' => bw_t('BILD.VERDUNSTUNG'), 'punkte' => $et0), array('name' => bw_t('BILD.REGEN'), 'punkte' => $regen)));

    $pa = bw_pause_lesen($jetzt);
    array_unshift($regler,
        array('id' => 'pause', 'name' => bw_t('BILD.R_PAUSE'), 'befehl' => 'pause', 'wert' => $pa['aktiv'] ? $pa['tage'] : 0, 'einheit' => bw_t('BILD.NAECHTE'), 'hilfe' => $pa['aktiv'] ? sprintf(bw_t('BILD.PAUSE_BIS'), date('d.m.Y H:i', $pa['bis_ts'])) : bw_t('BILD.H_PAUSE')),
        array('id' => 'rechnen', 'name' => bw_t('BILD.R_RECHNEN'), 'befehl' => 'rechnen', 'rueckmeldung' => false),
        array('id' => 'regen_anteil', 'name' => bw_t('BILD.R_REGEN'), 'einstellung' => true, 'art' => 'ganz', 'min' => 10, 'max' => 100, 'schritt' => 5, 'einheit' => '%', 'wert' => (int) round(100 * (float) $c['regen_anteil']), 'hilfe' => bw_t('BILD.H_REGEN')));
    return array('stand' => !empty($a['ts']) ? (int) $a['ts'] : null, 'alt_ab' => bw_ok_grenze($c), 'hinweis' => !empty($sp['aktiv']) ? rtrim(bw_t('BILD.GESPERRT') . ' ' . ($grund !== '' ? sprintf(bw_t('BILD.GRUND'), $grund) : '')) : '',
        'teile' => $teile, 'regler' => $regler);
}

function bw_schaubild_speichern($block)
{
    $c = bw_config(false);
    $c['schaubild'] = $block;
    return bw_config_speichern($c) ? true : bw_t('BILD.F_SPEICHERN');
}

function bw_schaubild_einstellen($id, $wert)
{
    $c = bw_config(false);
    if ($id === 'reserve' && bw_wert_pruefen('zisterne_reserve_prozent', $wert)) { $c['zisterne_reserve_prozent'] = (int) $wert; }
    elseif ($id === 'regen_anteil' && (int) $wert >= 10 && (int) $wert <= 100 && bw_wert_pruefen('regen_anteil', $wert / 100)) { $c['regen_anteil'] = round($wert / 100, 2); }
    else { return sprintf(bw_t('EINST.SICH_WERT'), $id); }
    return bw_config_speichern($c) ? true : bw_t('BILD.F_SPEICHERN');
}

function bw_schaubild_sperre($befehl, $wert)
{
    if ($befehl === 'pause') { return ''; }
    if ($befehl === 'ventil/{zone}') {
        $c = bw_config(false);
        if (empty($c['befehl_ventil_ein'])) { return bw_t('BILD.G_VENTIL_AUS'); }
        if (empty($c['gardena_ein'])) { return bw_t('BILD.G_GARDENA_AUS'); }
        if ((int) $wert === 0) { return ''; }
        $a = bw_abbild();
        if (!empty($a['sperre']['frost'])) { return bw_t('BILD.G_FROST'); }
        if (!empty($a['sperre']['wind'])) { return bw_t('BILD.G_STURM'); }
        if (!empty($a['zisterne']['ok']) && !empty($a['zisterne']['an_reserve'])) { return bw_t('BILD.G_VORRAT'); }
        if (bw_ventil_lauf_lage() !== '') { return bw_t('BILD.G_VENTIL_OFFEN'); }
    }
    return bw_dienst_pid() ? '' : bw_t('BILD.G_DIENST');
}

function bw_schaubild_linie()
{
    static $L = null;
    if ($L !== null) { return $L; }
    $L = array(
        't' => 'bw_t',
        'titel' => 'Bewässerung',
        'bild' => 'bw_schaubild',
        'cfg' => function () { return bw_config(false); },
        'speichern' => 'bw_schaubild_speichern',
        'einstellen' => 'bw_schaubild_einstellen',
        'sperre' => 'bw_schaubild_sperre',
        'befehle' => function () {
            $f = bw_paths()['bindir'] . '/befehle_zuordnung.php';
            if (!is_file($f)) { return array(); }
            $z = require $f;
            $z['befehle']['pause']['tun'] = function ($w, $t) { return bw_pause_setzen($w, 'oberflaeche'); };
            $z['befehle']['rechnen']['tun'] = function ($w, $t) { return bw_rechnen_anstossen('oberflaeche'); };
            $z['befehle']['ventil/{zone}']['tun'] = function ($w, $t) { return bw_ventil_befehl($t['zone'], $w, 'oberflaeche'); };
            return $z;
        },
    );
    return $L;
}

}
return bw_schaubild_linie();
