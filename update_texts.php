<?php
/**
 * update_texts.php : logique de l'onglet « Mise à jour (JSON) » de console.php.
 *
 * Met à jour EN PLACE (par id) les textes français et toutes les traductions, sans jamais
 * rien supprimer : les ids français (et donc les statistiques et les liaisons fr_id) sont
 * conservés. GSDatabaseR n'est jamais touchée.
 *
 * Format du fichier (UTF-8, BOM accepté) :
 *   {"format":"questionnaire_update","version":1,
 *    "questions":[{"lang":"fr","id":440,"level":3,"fields":{"question":"..","answer":1}},
 *                 {"lang":"de","fr_id":440,"level":3,"fields":{"question":".."}}],
 *    "modules":[{"lang":"fr","level":3,"titre":"..","text":"<html>"}]}
 * La sauvegarde exportée par le même onglet utilise exactement ce format, avec en plus la clé
 * "backup": true. Elle peut contenir une clé "skipped" (lignes orphelines, pour information),
 * ignorée à la lecture. Un fichier avec "backup": true est lu en mode tolérant : les textes qui
 * enfreignent les règles de contenu (« __ », « _ » final, caractères de contrôle, bonne réponse
 * hors limites) deviennent des avertissements par ligne et sont restaurés tels quels (sauf « __ » :
 * ligne ignorée), et les lignes dont la question, la langue ou le module n'existent plus sont
 * ignorées avec un avertissement. Les autres erreurs (longueur, encodage, type, structure) restent bloquantes.
 *
 * Inclus par console.php uniquement.
 */

if (!defined('UPDATE_TEXTS_OK')) {
    http_response_code(403);
    exit('Accès refusé.');
}

const UT_FORMAT       = 'questionnaire_update';
const UT_VERSION      = 1;
const UT_MAX_BYTES    = 10485760; // 10 Mo
const UT_TTL          = 3600;     // durée de vie d'un aperçu en attente (1 h)
const UT_MAX_ERRORS   = 200;      // erreurs affichées
const UT_PREVIEW_ROWS = 100;      // lignes avant/après affichées par langue
const UT_Q_FIELDS     = ['question', 'rep1', 'rep2', 'rep3', 'rep4', 'rep5', 'expliq'];
const UT_M_FIELDS     = ['titre', 'text'];
const UT_TABLES       = ['GSDatabase', 'GSDatabaseT', 'GSDatabase_i18n', 'GSDatabaseT_i18n'];

/** Erreur dont le message peut être affiché tel quel à l'administrateur. */
class UpdateTextsException extends RuntimeException {}

// ---------------------------------------------------------------------------
//  Lecture de l'état actuel
// ---------------------------------------------------------------------------

/**
 * Contenu actuel des quatre tables, indexé. $lock : verrouille les lignes lues
 * (SELECT ... FOR UPDATE) pour la durée de la transaction courante.
 */
function ut_load_state(PDO $pdo, bool $lock = false): array
{
    $fu = $lock ? ' FOR UPDATE' : '';
    $state = ['langs' => ['fr' => true], 'fr' => [], 'i18n' => [], 't' => [], 't_i18n' => [], 't_dup' => []];

    foreach ($pdo->query("SELECT code FROM languages")->fetchAll(PDO::FETCH_COLUMN) as $code) {
        $state['langs'][(string) $code] = true;
    }
    $sql = "SELECT id, level, question, rep1, rep2, rep3, rep4, rep5, answer, qtype, expliq FROM GSDatabase ORDER BY id ASC";
    foreach ($pdo->query($sql . $fu)->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $state['fr'][(int) $r['id']] = $r;
    }
    $sql = "SELECT id, fr_id, lang, question, rep1, rep2, rep3, rep4, rep5, expliq FROM GSDatabase_i18n ORDER BY lang ASC, fr_id ASC";
    foreach ($pdo->query($sql . $fu)->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $state['i18n'][$r['lang'] . '|' . $r['fr_id']] = $r;
    }
    $sql = "SELECT level, titre, text FROM GSDatabaseT ORDER BY level ASC";
    foreach ($pdo->query($sql . $fu)->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $k = 'l' . $r['level'];
        if (isset($state['t'][$k])) {
            $state['t_dup'][$k] = true; // deux lignes pour un même niveau : modification refusée
        } else {
            $state['t'][$k] = $r;
        }
    }
    $sql = "SELECT level, lang, titre, text FROM GSDatabaseT_i18n ORDER BY lang ASC, level ASC";
    foreach ($pdo->query($sql . $fu)->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $state['t_i18n'][$r['lang'] . '|' . $r['level']] = $r;
    }
    return $state;
}

/** Moteur de chaque table. Valeur null = inconnu. */
function ut_engines(PDO $pdo): array
{
    $out = array_fill_keys(UT_TABLES, null);
    try {
        $st = $pdo->query("SELECT TABLE_NAME AS n, ENGINE AS e FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            foreach (UT_TABLES as $t) {
                if (strcasecmp($t, (string) $r['n']) === 0) { $out[$t] = (string) $r['e']; }
            }
        }
    } catch (Throwable $e) {
        error_log('[admin/update] ' . $e->getMessage());
    }
    return $out;
}

/** Tables dont le moteur n'est pas InnoDB : ['GSDatabase' => 'MyISAM', ...]. */
function ut_non_innodb(array $engines): array
{
    $out = [];
    foreach ($engines as $t => $e) {
        if (strcasecmp((string) $e, 'InnoDB') !== 0) { $out[$t] = ($e === null || $e === '') ? 'inconnu' : $e; }
    }
    return $out;
}

/** Longueurs maximales : ['GSDatabase' => ['rep1' => ['unit' => 'c'|'o', 'max' => 255]]]. */
function ut_column_limits(PDO $pdo): array
{
    $out = [];
    try {
        $st = $pdo->query("SELECT TABLE_NAME AS n, COLUMN_NAME AS c, DATA_TYPE AS d, CHARACTER_MAXIMUM_LENGTH AS mc,
                                  CHARACTER_OCTET_LENGTH AS mo
                           FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($r['mc'] === null) { continue; }
            foreach (UT_TABLES as $t) {
                if (strcasecmp($t, (string) $r['n']) !== 0) { continue; }
                $is_text = stripos((string) $r['d'], 'text') !== false; // TEXT : limite en octets
                $out[$t][(string) $r['c']] = $is_text
                    ? ['unit' => 'o', 'max' => (float) $r['mo']]
                    : ['unit' => 'c', 'max' => (float) $r['mc']];
            }
        }
    } catch (Throwable $e) {
        error_log('[admin/update] ' . $e->getMessage()); // la relecture après écriture reste le garde-fou
    }
    return $out;
}

// ---------------------------------------------------------------------------
//  Petits outils
// ---------------------------------------------------------------------------

/** Comparaison exacte, NULL et '' étant équivalents. */
function ut_same($a, $b): bool
{
    return (string) $a === (string) $b;
}

/** Liste JSON (clés 0..n-1) ? */
function ut_is_list($a): bool
{
    if (!is_array($a)) { return false; }
    $i = 0;
    foreach ($a as $k => $_) {
        if ($k !== $i++) { return false; }
    }
    return true;
}

/** Option de réponse vide ('null' : reliquat d'anciens imports, masqué sur le site). */
function ut_empty_option($v): bool
{
    $v = strtolower(trim((string) $v));
    return $v === '' || $v === 'null';
}

/** Représentation courte d'une valeur du fichier pour un message d'erreur. */
function ut_show($v): string
{
    if (is_array($v)) { return 'objet/liste'; }
    $s = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    return strlen($s) > 60 ? ut_cut($s, 60) : $s;
}

/** Coupe une chaîne UTF-8 sans casser de caractère (sans dépendre de mbstring). */
function ut_cut(string $s, int $bytes): string
{
    $s = substr($s, 0, $bytes);
    return preg_replace('/[\xC0-\xFD][\x80-\xBF]*\z/', '', $s) . '...';
}

/**
 * Contrôle d'un texte NOUVEAU (différent de la base). Renvoie un message d'erreur ou null.
 * Mode $lenient (fichier de sauvegarde) : les règles de contenu (« __ », « _ » final, caractère de
 * contrôle) ne sont plus des erreurs mais un avertissement ($warn). Un texte avec « __ » casserait le
 * protocole AJAX : $skip passe à true, la ligne ne doit alors pas être restaurée.
 * Les erreurs d'encodage et de longueur restent des erreurs dans tous les cas.
 */
function ut_text_problem(string $v, bool $is_question, ?array $limit, bool $lenient = false, ?string &$warn = null, bool &$skip = false): ?string
{
    $warn = null;
    $w = [];
    if (preg_match('//u', $v) !== 1) { return "texte UTF-8 invalide"; }
    if (strpos($v, '__') !== false) {
        if (!$lenient) { return "contient « __ » (séparateur interne du site)"; }
        $skip = true;
        $w[] = "contient « __ » (séparateur interne du site), ligne ignorée";
    }
    if ($is_question && substr($v, -1) === '_') {
        if (!$lenient) { return "se termine par « _ » (conflit avec le séparateur interne « __ »)"; }
        $w[] = "se termine par « _ » (conflit possible avec le séparateur interne « __ »)";
    }
    if (preg_match('/[\xF0-\xF4]/', $v)) { return "contient un caractère sur 4 octets (emoji...), non pris en charge par la connexion utf8"; }
    if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $v)) {
        if (!$lenient) { return "contient un caractère de contrôle"; }
        $w[] = "contient un caractère de contrôle";
    }
    if ($limit !== null) {
        $len = $limit['unit'] === 'o' ? strlen($v) : strlen(preg_replace('/[\x80-\xBF]/', '', $v));
        if ($len > $limit['max']) {
            return "trop long (" . $len . ($limit['unit'] === 'o' ? " octets" : " caractères") . ", maximum " . number_format($limit['max'], 0, '', '') . ")";
        }
    }
    if ($w) { $warn = implode(' ; ', $w); }
    return null;
}

/** Niveau du fichier sous forme de chaîne, ou false si le type est incorrect. */
function ut_level($v)
{
    if ($v === null) { return ''; }
    return (is_int($v) || is_string($v)) ? (string) $v : false;
}

/** Niveau / réponse de la base vers JSON : entier quand l'écriture est canonique. */
function ut_json_scalar($v)
{
    $s = (string) $v;
    return ((string) (int) $s === $s) ? (int) $s : $s;
}

// ---------------------------------------------------------------------------
//  Analyse + validation stricte + calcul des modifications (aucune écriture)
// ---------------------------------------------------------------------------

/** Décode le fichier. Renvoie [tableau|null, erreurs]. */
function ut_decode(string $raw): array
{
    if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) { $raw = substr($raw, 3); }
    if (strlen($raw) > UT_MAX_BYTES) { return [null, ["Fichier trop volumineux (maximum " . (UT_MAX_BYTES / 1048576) . " Mo)."]]; }
    if (trim($raw) === '') { return [null, ["Le fichier est vide."]]; }
    if (preg_match('//u', $raw) !== 1) { return [null, ["Le fichier n'est pas en UTF-8 valide."]]; }
    $doc = json_decode($raw, true, 32);
    if (json_last_error() !== JSON_ERROR_NONE) { return [null, ["JSON invalide : " . json_last_error_msg() . "."]]; }
    if (!is_array($doc) || ($doc && ut_is_list($doc))) { return [null, ["Le fichier doit contenir un objet JSON."]]; }

    $errors = [];
    foreach ($doc as $k => $_) {
        if (!in_array($k, ['format', 'version', 'exported_at', 'backup', 'questions', 'modules', 'skipped'], true)) {
            $errors[] = "Clé inconnue à la racine : " . ut_show((string) $k) . ".";
        }
    }
    if (array_key_exists('backup', $doc) && !is_bool($doc['backup'])) { $errors[] = "« backup » doit valoir true ou false."; }
    if (($doc['format'] ?? null) !== UT_FORMAT) { $errors[] = "« format » doit valoir \"" . UT_FORMAT . "\"."; }
    if (($doc['version'] ?? null) !== UT_VERSION) { $errors[] = "« version » doit valoir " . UT_VERSION . "."; }
    foreach (['questions', 'modules'] as $k) {
        if (array_key_exists($k, $doc) && !ut_is_list($doc[$k])) { $errors[] = "« $k » doit être une liste."; }
    }
    if (!array_key_exists('questions', $doc) && !array_key_exists('modules', $doc)) {
        $errors[] = "Le fichier ne contient ni « questions » ni « modules ».";
    } elseif (!$errors && empty($doc['questions']) && empty($doc['modules'])) {
        $errors[] = "Le fichier ne contient aucune question ni aucun module.";
    }
    return [$errors ? null : $doc, $errors];
}

/**
 * Valide le document décodé par rapport à l'état de la base et calcule les modifications.
 * Renvoie ['errors' => [], 'ops' => [], 'counts' => [], 'answers' => [], 'diff' => [], 'warnings' => [], 'skipped' => n].
 * 'warnings' / 'skipped' : uniquement pour un fichier avec "backup": true (voir l'en-tête du fichier).
 */
function ut_plan(array $doc, array $state, array $limits): array
{
    $backup = ($doc['backup'] ?? false) === true;
    $warnings = [];
    $skipped = 0;
    $errors = [];
    $ops = [];
    $counts = [];
    $answers = [];
    $diff = [];
    $seen = [];
    $zero = ['q_changed' => 0, 'q_same' => 0, 'q_inserted' => 0, 'm_changed' => 0, 'm_same' => 0, 'm_inserted' => 0];

    // ---------- Questions ----------
    foreach ($doc['questions'] ?? [] as $i => $e) {
        $at = "questions[$i]";
        if (!is_array($e)) { $errors[] = "$at : un objet est attendu."; continue; }
        $lang = $e['lang'] ?? null;
        if (!is_string($lang) || !isset($state['langs'][$lang])) {
            if ($backup && is_string($lang)) { $warnings[] = "$at : langue " . ut_show($lang) . " absente de l'onglet Langues, ligne ignorée."; $skipped++; continue; }
            $errors[] = "$at : langue inconnue " . ut_show($lang) . " (absente de l'onglet Langues)."; continue;
        }
        $idk =$lang === 'fr' ? 'id' : 'fr_id';
        $bad = array_diff(array_map('strval', array_keys($e)), ['lang', $idk, 'level', 'fields']);
        if ($bad) { $errors[] = "$at ($lang) : clé(s) non autorisée(s) : " . implode(', ', array_map('ut_show', $bad)) . "."; continue; }
        $id = $e[$idk] ?? null;
        if (!is_int($id) || $id < 1) { $errors[] = "$at ($lang) : « $idk » doit être un entier positif."; continue; }
        $at .= " ($lang, $idk $id)";
        if (isset($seen["q|$lang|$id"])) { $errors[] = "$at : question présente plusieurs fois."; continue; }
        $seen["q|$lang|$id"] = true;

        $level = array_key_exists('level', $e) ? ut_level($e['level']) : false;
        if ($level === false) { $errors[] = "$at : « level » manquant ou invalide."; continue; }
        if (!isset($state['fr'][$id])) {
            if ($backup) { $warnings[] = "$at : la question française $id n'existe plus, ligne ignorée."; $skipped++; continue; }
            $errors[] = "$at : la question française $id n'existe pas."; continue;
        }
        $fr = $state['fr'][$id];
        if ((string) $fr['level'] !== $level) {
            if ($backup) {
                $warnings[] = "$at : la question $id appartient maintenant au niveau " . ut_show($fr['level']) . " (sauvegarde : niveau " . ut_show($e['level']) . "), ligne ignorée."; $skipped++; continue;
            }
            $errors[] ="$at : la question française $id appartient au niveau " . ut_show($fr['level']) . ", pas au niveau " . ut_show($e['level']) . "."; continue;
        }
        $fields = $e['fields'] ?? null;
        if (!is_array($fields) || !$fields || ut_is_list($fields)) { $errors[] = "$at : « fields » doit être un objet non vide."; continue; }

        $table = $lang === 'fr' ? 'GSDatabase' : 'GSDatabase_i18n';
        $cur = $lang === 'fr' ? $fr : ($state['i18n']["$lang|$id"] ?? null);
        $set = [];
        $old = [];
        $ok = true;
        $row_skip = false;
        $row_warn = [];
        foreach ($fields as $f => $v) {
            $f = (string) $f;
            if ($f === 'answer' && $lang === 'fr') {
                // Valeur identique à la base : toujours acceptée (une sauvegarde doit rester importable).
                if (!is_array($v) && !is_bool($v) && !is_float($v) && ut_same($v, $cur['answer'])) { continue; }
                if (!is_int($v)) { $errors[] = "$at : « answer » doit être un entier."; $ok = false; continue; }
                $set['answer'] = $v;
                $old['answer'] = $cur['answer'];
                continue;
            }
            if (!in_array($f, UT_Q_FIELDS, true)) { $errors[] = "$at : champ non autorisé " . ut_show($f) . "."; $ok = false; continue; }
            if (!is_string($v)) { $errors[] = "$at : « $f » doit être un texte."; $ok = false; continue; }
            if ($cur !== null && ut_same($v, $cur[$f])) { continue; }
            $w = null;
            $pb = ut_text_problem($v, true, $limits[$table][$f] ?? null, $backup, $w, $row_skip);
            if ($pb !== null) { $errors[] = "$at : « $f » $pb."; $ok = false; continue; }
            if ($w !== null) { $row_warn[] = "« $f » $w"; }
            if ($lang === 'fr' && $f === 'question' && trim($v) === '') {
                if (!$backup) { $errors[] = "$at : la question française ne peut pas être vide."; $ok = false; continue; }
                $row_warn[] = "la question française est vide";
            }
            $set[$f] = $v;
            $old[$f] = $cur[$f] ?? null;
        }
        if (!$ok) { continue; }
        if ($row_skip) { $warnings[] = "$at : " . implode(' ; ', $row_warn) . "."; $skipped++; continue; }

        // Bonne réponse : contrôlée dès que la réponse ou une option change.
        if ($lang === 'fr' && array_intersect(array_keys($set), ['answer', 'rep1', 'rep2', 'rep3', 'rep4', 'rep5'])) {
            $after = array_merge($fr, $set);
            $a = (string) $after['answer'];
            $echelle = strtolower(trim((string) $fr['qtype'])) === 'echelle';
            $ans_pb = null;
            if (!preg_match('/^[0-5]$/', $a)) {
                $ans_pb = "« answer » vaut " . ut_show($after['answer']) . ", valeur attendue de " . ($echelle ? 0 : 1) . " à 5.";
            } elseif ($a === '0') {
                if (!$echelle) { $ans_pb = "« answer » = 0 n'est autorisé que pour le type echelle (type actuel : " . ut_show($fr['qtype']) . ")."; }
            } elseif (ut_empty_option($after['rep' . $a])) {
                $ans_pb = "la bonne réponse ($a) désigne une option vide.";
            }
            if ($ans_pb !== null) {
                if (!$backup) { $errors[] = "$at : $ans_pb"; continue; }
                $row_warn[] = $ans_pb;
            }
        }
        if ($row_warn) { $warnings[] = "$at : " . rtrim(implode(' ; ', $row_warn), '.') . ". Ligne restaurée telle quelle."; }

        if (!isset($counts[$lang])) { $counts[$lang] = $zero; }
        if ($cur === null) {
            $counts[$lang]['q_inserted']++;
            $ops[] = ['kind' => 'q_insert', 'lang' => $lang, 'id' => $id, 'set' => $set, 'old' => []];
        } elseif ($set) {
            $counts[$lang]['q_changed']++;
            $ops[] = ['kind' => 'q_update', 'lang' => $lang, 'id' => $id, 'set' => $set, 'old' => $old];
        } else {
            $counts[$lang]['q_same']++;
            continue;
        }
        if (array_key_exists('answer', $set)) {
            $answers[] = ['id' => $id, 'level' => $level, 'question' => (string) ($set['question'] ?? $fr['question']),
                'old' => (string) $fr['answer'], 'new' => (string) $set['answer'],
                'old_text' => (string) ($fr['rep' . $fr['answer']] ?? ''),
                'new_text' => (string) (array_merge($fr, $set)['rep' . $set['answer']] ?? '')];
        }
        foreach ($set as $f => $v) {
            $diff[$lang][] = ['ref' => "question $id (niveau $level)", 'field' => $f, 'new_row' => $cur === null,
                'before' => (string) ($old[$f] ?? ''), 'after' => (string) $v];
        }
    }

    // ---------- Modules ----------
    foreach ($doc['modules'] ?? [] as $i => $e) {
        $at = "modules[$i]";
        if (!is_array($e)) { $errors[] = "$at : un objet est attendu."; continue; }
        $lang = $e['lang'] ?? null;
        if (!is_string($lang) || !isset($state['langs'][$lang])) {
            if ($backup && is_string($lang)) { $warnings[] = "$at : langue " . ut_show($lang) . " absente de l'onglet Langues, ligne ignorée."; $skipped++; continue; }
            $errors[] = "$at : langue inconnue " . ut_show($lang) . " (absente de l'onglet Langues)."; continue;
        }
        $bad = array_diff(array_map('strval', array_keys($e)), ['lang', 'level', 'titre', 'text']);
        if ($bad) { $errors[] = "$at ($lang) : clé(s) non autorisée(s) : " . implode(', ', array_map('ut_show', $bad)) . "."; continue; }
        $level = array_key_exists('level', $e) ? ut_level($e['level']) : false;
        if ($level === false) { $errors[] = "$at ($lang) : « level » manquant ou invalide."; continue; }
        $at .= " ($lang, niveau $level)";
        if (isset($seen["m|$lang|$level"])) { $errors[] = "$at : module présent plusieurs fois."; continue; }
        $seen["m|$lang|$level"] = true;
        if (!array_key_exists('titre', $e) && !array_key_exists('text', $e)) { $errors[] = "$at : ni « titre » ni « text »."; continue; }

        if ($lang === 'fr') {
            $table = 'GSDatabaseT';
            $cur = $state['t']["l$level"] ?? null;
            if ($cur === null) {
                if ($backup) { $warnings[] = "$at : ce module n'existe plus dans GSDatabaseT, ligne ignorée."; $skipped++; continue; }
                $errors[] = "$at : ce niveau n'existe pas dans GSDatabaseT."; continue;
            }
        } else {
            $table = 'GSDatabaseT_i18n';
            $cur = $state['t_i18n']["$lang|$level"] ?? null;
            if ($cur === null && !isset($state['t']["l$level"])) {
                if ($backup) { $warnings[] = "$at : le module français n'existe plus dans GSDatabaseT, ligne ignorée."; $skipped++; continue; }
                $errors[] = "$at : le niveau français n'existe pas dans GSDatabaseT."; continue;
            }
        }
        $set = [];
        $old = [];
        $ok = true;
        $row_skip = false;
        $row_warn = [];
        foreach (UT_M_FIELDS as $f) {
            if (!array_key_exists($f, $e)) { continue; }
            $v = $e[$f];
            if (!is_string($v)) { $errors[] = "$at : « $f » doit être un texte."; $ok = false; continue; }
            if ($cur !== null && ut_same($v, $cur[$f])) { continue; }
            $w = null;
            $pb = ut_text_problem($v, false, $limits[$table][$f] ?? null, $backup, $w, $row_skip);
            if ($pb !== null) { $errors[] = "$at : « $f » $pb."; $ok = false; continue; }
            if ($w !== null) { $row_warn[] = "« $f » $w"; }
            if ($lang === 'fr' && $f === 'titre' && trim($v) === '') {
                if (!$backup) { $errors[] = "$at : le titre français ne peut pas être vide."; $ok = false; continue; }
                $row_warn[] = "le titre français est vide";
            }
            $set[$f] = $v;
            $old[$f] = $cur[$f] ?? null;
        }
        if (!$ok) { continue; }
        if ($row_skip) { $warnings[] = "$at : " . implode(' ; ', $row_warn) . "."; $skipped++; continue; }
        // Une traduction de module sans titre ou sans texte s'afficherait vide (pas de repli sur le français).
        if ($cur === null && (trim($set['titre'] ?? '') === '' || trim($set['text'] ?? '') === '')) {
            $errors[] = "$at : ligne absente de GSDatabaseT_i18n, « titre » et « text » sont tous deux obligatoires pour l'ajouter."; continue;
        }
        if ($cur !== null && $lang !== 'fr' && $set) {
            $after = array_merge($cur, $set);
            if (trim((string) $after['titre']) === '' || trim((string) $after['text']) === '') {
                $pb = "« titre » et « text » d'une traduction de module ne peuvent pas être vides (le module s'afficherait vide).";
                if (!$backup) { $errors[] = "$at : $pb"; continue; }
                $row_warn[] = $pb;
            }
        }
        if ($row_warn) { $warnings[] = "$at : " . rtrim(implode(' ; ', $row_warn), '.') . ". Ligne restaurée telle quelle."; }
        if ($set && $lang === 'fr' && isset($state['t_dup']["l$level"])) {
            $errors[] = "$at : plusieurs lignes GSDatabaseT portent ce niveau, modification impossible."; continue;
        }

        if (!isset($counts[$lang])) { $counts[$lang] = $zero; }
        if ($cur === null) {
            $counts[$lang]['m_inserted']++;
            $ops[] = ['kind' => 'm_insert', 'lang' => $lang, 'level' => $level, 'set' => $set, 'old' => []];
        } elseif ($set) {
            $counts[$lang]['m_changed']++;
            $ops[] = ['kind' => 'm_update', 'lang' => $lang, 'level' => $level, 'set' => $set, 'old' => $old];
        } else {
            $counts[$lang]['m_same']++;
            continue;
        }
        foreach ($set as $f => $v) {
            $diff[$lang][] = ['ref' => "module $level", 'field' => $f, 'new_row' => $cur === null,
                'before' => (string) ($old[$f] ?? ''), 'after' => (string) $v];
        }
    }

    return ['errors' => $errors, 'ops' => $ops, 'counts' => $counts, 'answers' => $answers, 'diff' => $diff,
            'warnings' => $warnings, 'skipped' => $skipped, 'backup' => $backup];
}

/** Empreinte du plan : garantit que la confirmation applique exactement ce qui a été affiché. */
function ut_plan_hash(array $ops): string
{
    return hash('sha256', serialize($ops));
}

// ---------------------------------------------------------------------------
//  Application (une seule transaction)
// ---------------------------------------------------------------------------

/**
 * Revalide puis applique le fichier. Renvoie le plan appliqué (avec 'errors' non vide = rien écrit).
 * Toute exception est relancée après rollback.
 */
function ut_apply(PDO $pdo, array $doc, string $expected_hash): array
{
    $limits = ut_column_limits($pdo);
    $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $pdo->beginTransaction();
    try {
        $plan = ut_plan($doc, ut_load_state($pdo, $lock), $limits);
        if ($plan['errors']) {
            $pdo->rollBack();
            return $plan;
        }
        if (!hash_equals($expected_hash, ut_plan_hash($plan['ops']))) {
            throw new UpdateTextsException("le contenu de la base a changé depuis l'aperçu. Envoyez à nouveau le fichier pour obtenir un aperçu à jour");
        }
        foreach ($plan['ops'] as $op) {
            try {
                ut_write($pdo, $op);
            } catch (PDOException $e) {
                error_log('[admin/update] ' . $e->getMessage());
                throw new UpdateTextsException("erreur de base de données pendant l'écriture de la ligne " . ut_op_ref($op));
            }
        }
        foreach ($plan['ops'] as $op) {
            try {
                ut_verify($pdo, $op);
            } catch (PDOException $e) {
                error_log('[admin/update] ' . $e->getMessage());
                throw new UpdateTextsException("erreur de base de données pendant la relecture de la ligne " . ut_op_ref($op));
            }
        }
        $pdo->commit();
        return $plan;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $e;
    }
}

/** Table, colonnes et paramètres identifiant la ligne visée par une opération. */
function ut_target(array $op): array
{
    if ($op['kind'] === 'q_update' || $op['kind'] === 'q_insert') {
        return $op['lang'] === 'fr'
            ? ['GSDatabase', ['id' => $op['id']]]
            : ['GSDatabase_i18n', ['fr_id' => $op['id'], 'lang' => $op['lang']]];
    }
    return $op['lang'] === 'fr'
        ? ['GSDatabaseT', ['level' => $op['level']]]
        : ['GSDatabaseT_i18n', ['level' => $op['level'], 'lang' => $op['lang']]];
}

/** Désignation lisible (sans SQL) de la ligne visée : « langue fr, question 440 », « langue de, module niveau 3 ». */
function ut_op_ref(array $op): string
{
    $what = ($op['kind'] === 'q_update' || $op['kind'] === 'q_insert') ? 'question ' . $op['id'] : 'module niveau ' . $op['level'];
    return '(langue ' . $op['lang'] . ', ' . $what . ')';
}

function ut_write(PDO $pdo, array $op): void
{
    // Noms de table et de colonnes : uniquement des constantes de ce fichier (liste blanche de ut_plan()).
    list($table, $key) = ut_target($op);
    if ($op['kind'] === 'q_insert' || $op['kind'] === 'm_insert') {
        $all = $op['kind'] === 'q_insert' ? UT_Q_FIELDS : UT_M_FIELDS;
        $row = $key;
        foreach ($all as $f) { $row[$f] = $op['set'][$f] ?? ''; }
        $sql = "INSERT INTO `$table` (`" . implode('`, `', array_keys($row)) . "`) VALUES (" . implode(', ', array_fill(0, count($row), '?')) . ")";
        $pdo->prepare($sql)->execute(array_values($row));
        return;
    }
    $sql = "UPDATE `$table` SET `" . implode('` = ?, `', array_keys($op['set'])) . "` = ? WHERE `" . implode('` = ? AND `', array_keys($key)) . "` = ?";
    $pdo->prepare($sql)->execute(array_merge(array_values($op['set']), array_values($key)));
}

/** Relecture : une seule ligne visée, et textes stockés exactement comme demandé. */
function ut_verify(PDO $pdo, array $op): void
{
    list($table, $key) = ut_target($op);
    $ref = $table . ' ' . implode(' / ', array_map('strval', $key));
    $cols = $op['set'] ? array_keys($op['set']) : array_keys($key);
    $st = $pdo->prepare("SELECT `" . implode('`, `', $cols) . "` FROM `$table` WHERE `" . implode('` = ? AND `', array_keys($key)) . "` = ?");
    $st->execute(array_values($key));
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) !== 1) {
        throw new UpdateTextsException("la ligne $ref n'est pas unique (" . count($rows) . " trouvée(s))");
    }
    foreach ($op['set'] as $f => $v) {
        if (!ut_same($rows[0][$f], $v)) {
            throw new UpdateTextsException("le texte relu diffère du texte écrit ($ref, champ $f : longueur ou jeu de caractères de la colonne)");
        }
    }
}

// ---------------------------------------------------------------------------
//  Sauvegarde (même format)
// ---------------------------------------------------------------------------

/** Document complet, toutes langues. Les lignes orphelines (jamais modifiables ici) vont dans "skipped". */
function ut_export_doc(array $state): array
{
    $q = [];
    $m = [];
    $skip = ['questions' => [], 'modules' => []];
    foreach ($state['fr'] as $id => $r) {
        $fields = [];
        foreach (UT_Q_FIELDS as $f) { $fields[$f] = (string) $r[$f]; }
        $fields['answer'] = ut_json_scalar($r['answer']);
        $q[] = ['lang' => 'fr', 'id' => $id, 'level' => ut_json_scalar($r['level']), 'fields' => $fields];
    }
    foreach ($state['i18n'] as $r) {
        $fields = [];
        foreach (UT_Q_FIELDS as $f) { $fields[$f] = (string) $r[$f]; }
        $fr_id = (int) $r['fr_id'];
        $fr = $state['fr'][$fr_id] ?? null;
        $entry = ['lang' => (string) $r['lang'], 'fr_id' => $fr_id, 'level' => $fr ? ut_json_scalar($fr['level']) : null, 'fields' => $fields];
        if ($fr && isset($state['langs'][(string) $r['lang']]) && $r['lang'] !== 'fr') { $q[] = $entry; } else { $skip['questions'][] = $entry; }
    }
    foreach ($state['t'] as $r) {
        $m[] = ['lang' => 'fr', 'level' => ut_json_scalar($r['level']), 'titre' => (string) $r['titre'], 'text' => (string) $r['text']];
    }
    foreach ($state['t_i18n'] as $r) {
        $entry = ['lang' => (string) $r['lang'], 'level' => ut_json_scalar($r['level']), 'titre' => (string) $r['titre'], 'text' => (string) $r['text']];
        if (isset($state['langs'][(string) $r['lang']]) && $r['lang'] !== 'fr') { $m[] = $entry; } else { $skip['modules'][] = $entry; }
    }
    $doc = ['format' => UT_FORMAT, 'version' => UT_VERSION, 'backup' => true, 'exported_at' => date('Y-m-d H:i:s'), 'questions' => $q, 'modules' => $m];
    if ($skip['questions'] || $skip['modules']) { $doc['skipped'] = $skip; }
    return $doc;
}

/** JSON d'une sauvegarde : une entrée par ligne (compact mais lisible). */
function ut_export_json(array $doc): string
{
    $fl = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
    $parts = [];
    foreach ($doc as $k => $v) {
        if ($k === 'questions' || $k === 'modules') {
            $lines = [];
            foreach ($v as $e) { $lines[] = json_encode($e, $fl); }
            $parts[] = json_encode($k) . ":[\n" . implode(",\n", $lines) . "\n]";
        } else {
            $parts[] = json_encode($k) . ':' . json_encode($v, $fl);
        }
    }
    return "{" . implode(",\n", $parts) . "}\n";
}

// ---------------------------------------------------------------------------
//  Fichier en attente entre l'aperçu et la confirmation
// ---------------------------------------------------------------------------

function ut_pending_dir(): string
{
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lgbt_admin_update';
    if (!is_dir($dir)) { @mkdir($dir, 0700, true); }
    return $dir;
}

/** Chemin dérivé UNIQUEMENT du jeton aléatoire gardé en session (jamais de la requête). */
function ut_pending_path(string $token): string
{
    return ut_pending_dir() . DIRECTORY_SEPARATOR . 'ut_' . $token . '.json';
}

/** Supprime les aperçus abandonnés de plus d'une heure. */
function ut_pending_purge(): void
{
    foreach (glob(ut_pending_dir() . DIRECTORY_SEPARATOR . 'ut_*.json') ?: [] as $f) {
        if (is_file($f) && time() - (int) @filemtime($f) > UT_TTL) { @unlink($f); }
    }
}

/** Enregistre le fichier validé et renvoie son jeton. */
function ut_pending_store(string $raw, string $plan_hash): string
{
    ut_pending_discard();
    $token = bin2hex(random_bytes(32));
    $path = ut_pending_path($token);
    $h = @fopen($path, 'xb');
    if ($h === false) { throw new UpdateTextsException("impossible d'enregistrer l'aperçu dans le dossier temporaire du serveur"); }
    @chmod($path, 0600);
    $written = fwrite($h, $raw);
    $closed = fclose($h);
    if ($written !== strlen($raw) || !$closed) {
        @unlink($path);
        throw new UpdateTextsException("écriture incomplète de l'aperçu dans le dossier temporaire du serveur");
    }
    $_SESSION['update_texts'] = ['token' => $token, 'time' => time(), 'sha' => hash('sha256', $raw), 'plan' => $plan_hash];
    return $token;
}

/** Oublie l'aperçu en attente de la session courante et efface son fichier. */
function ut_pending_discard(): void
{
    $p = $_SESSION['update_texts'] ?? null;
    unset($_SESSION['update_texts']);
    if (is_array($p) && preg_match('/^[a-f0-9]{64}$/', (string) ($p['token'] ?? ''))) {
        $path = ut_pending_path($p['token']);
        if (is_file($path)) { @unlink($path); }
    }
}

/**
 * Consomme l'aperçu en attente (fichier effacé dans tous les cas). $sent : jeton du formulaire,
 * comparé à celui de la session (deux onglets ouverts = l'ancien aperçu est refusé).
 * Renvoie ['raw' => ..., 'plan' => ...].
 */
function ut_pending_take(string $sent): array
{
    $p = $_SESSION['update_texts'] ?? null;
    if (!is_array($p) || !preg_match('/^[a-f0-9]{64}$/', (string) ($p['token'] ?? ''))) {
        throw new UpdateTextsException("aucun aperçu en attente (déjà appliqué, annulé ou expiré). Envoyez à nouveau le fichier");
    }
    if (!hash_equals($p['token'], $sent)) {
        throw new UpdateTextsException("cet aperçu a été remplacé par un envoi plus récent. Envoyez à nouveau le fichier");
    }
    $path = ut_pending_path($p['token']);
    $raw = is_file($path) ? @file_get_contents($path) : false;
    ut_pending_discard();
    if (time() - (int) $p['time'] > UT_TTL || $raw === false) {
        throw new UpdateTextsException("l'aperçu a expiré. Envoyez à nouveau le fichier");
    }
    if (!hash_equals((string) $p['sha'], hash('sha256', $raw))) {
        throw new UpdateTextsException("le fichier en attente a été modifié. Envoyez à nouveau le fichier");
    }
    return ['raw' => $raw, 'plan' => (string) $p['plan']];
}

// ---------------------------------------------------------------------------
//  Envoi du fichier + affichage
// ---------------------------------------------------------------------------

/** Message d'erreur d'un envoi, ou null si le fichier est utilisable. */
function ut_upload_problem(?array $file): ?string
{
    $err = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if (is_array($err)) { return "Un seul fichier est attendu."; }
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        return "Le fichier dépasse la taille autorisée par le serveur (upload_max_filesize = " . ini_get('upload_max_filesize') . "). Découpez-le, par exemple un fichier par langue.";
    }
    if ($err === UPLOAD_ERR_NO_FILE) { return "Aucun fichier sélectionné."; }
    if ($err !== UPLOAD_ERR_OK) { return "Erreur lors du téléchargement du fichier (code " . (int) $err . ")."; }
    if (strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION)) !== 'json') { return "Veuillez sélectionner un fichier au format JSON."; }
    if ((int) $file['size'] > UT_MAX_BYTES) { return "Fichier trop volumineux (maximum " . (UT_MAX_BYTES / 1048576) . " Mo)."; }
    return null;
}

function ut_h($s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function ut_errors_html(array $errors, string $title): string
{
    $h = "<div class='error' style='text-align:left;'><strong>" . ut_h($title) . "</strong> Aucune modification n'a été enregistrée.<ul>";
    foreach (array_slice($errors, 0, UT_MAX_ERRORS) as $e) { $h .= '<li>' . ut_h($e) . '</li>'; }
    $h .= '</ul>';
    if (count($errors) > UT_MAX_ERRORS) { $h .= '<p>' . UT_MAX_ERRORS . ' erreurs affichées sur ' . count($errors) . '.</p>'; }
    return $h . '</div>';
}

function ut_counts_html(array $counts): string
{
    $h = "<table class='db-table'><thead><tr><th>Langue</th><th>Questions modifiées</th><th>Questions inchangées</th><th>Questions ajoutées</th>"
       . "<th>Modules modifiés</th><th>Modules inchangés</th><th>Modules ajoutés</th></tr></thead><tbody>";
    foreach ($counts as $lang => $c) {
        $h .= '<tr><td><strong>' . ut_h($lang) . '</strong></td>';
        foreach (['q_changed', 'q_same', 'q_inserted', 'm_changed', 'm_same', 'm_inserted'] as $k) { $h .= '<td>' . (int) $c[$k] . '</td>'; }
        $h .= '</tr>';
    }
    return $h . '</tbody></table>';
}

/** Aperçu : compteurs, réponses modifiées, tableau avant/après. */
function ut_preview_html(array $plan): string
{
    $h = '';
    if (!empty($plan['backup'])) {
        $h .= "<div class='message' style='text-align:left; background:#e2e3e5; border:1px solid #d6d8db; padding:1rem; border-radius:5px;'>"
            . "Fichier de sauvegarde : les textes des lignes existantes sont restaurés. Les lignes ajoutées depuis la sauvegarde ne sont pas supprimées.</div>";
    }
    $h .= ut_counts_html($plan['counts']);
    if (!empty($plan['warnings'])) {
        $h .= "<div style='text-align:left; background:#fff3cd; border:1px solid #ffeeba; color:#856404; padding:1rem; border-radius:5px; margin:1rem 0;'>"
            . '<strong>' . count($plan['warnings']) . ' avertissement(s)</strong>, dont ' . (int) ($plan['skipped'] ?? 0) . ' ligne(s) ignorée(s) :<ul>';
        foreach (array_slice($plan['warnings'], 0, UT_MAX_ERRORS) as $w) { $h .= '<li>' . ut_h($w) . '</li>'; }
        $h .= '</ul>';
        if (count($plan['warnings']) > UT_MAX_ERRORS) { $h .= '<p>' . UT_MAX_ERRORS . ' avertissements affichés sur ' . count($plan['warnings']) . '.</p>'; }
        $h .= '</div>';
    }

    $h .= '<h3>Bonnes réponses modifiées : ' . count($plan['answers']) . '</h3>';
    if ($plan['answers']) {
        $h .= "<table class='db-table'><thead><tr><th>ID</th><th>Niveau</th><th>Question</th><th>Ancienne réponse</th><th>Nouvelle réponse</th></tr></thead><tbody>";
        foreach ($plan['answers'] as $a) {
            $h .= '<tr><td><strong>' . (int) $a['id'] . '</strong></td><td>' . ut_h($a['level']) . '</td><td>' . ut_h($a['question']) . '</td>'
                . '<td><strong>' . ut_h($a['old']) . '</strong> ' . ut_h($a['old_text']) . '</td>'
                . '<td><strong>' . ut_h($a['new']) . '</strong> ' . ut_h($a['new_text']) . '</td></tr>';
        }
        $h .= '</tbody></table>';
    }

    $h .= '<h3>Détail des champs modifiés</h3>';
    foreach ($plan['diff'] as $lang => $rows) {
        $total = count($rows);
        $h .= "<details style='margin-bottom:1rem;'><summary style='cursor:pointer;'><strong>" . ut_h($lang) . '</strong> : ' . $total . ' champ(s)'
            . ($total > UT_PREVIEW_ROWS ? ', les ' . UT_PREVIEW_ROWS . ' premiers affichés' : '') . '</summary>';
        $h .= "<table class='db-table'><thead><tr><th style='width:15%;'>Élément</th><th style='width:9%;'>Champ</th><th>Avant</th><th>Après</th></tr></thead><tbody>";
        foreach (array_slice($rows, 0, UT_PREVIEW_ROWS) as $r) {
            $before = $r['new_row'] ? '<em>(nouvelle ligne)</em>' : ($r['before'] === '' ? '<em>(vide)</em>' : ut_h($r['before']));
            $after = $r['after'] === '' ? '<em>(vide)</em>' : ut_h($r['after']);
            $h .= '<tr><td>' . ut_h($r['ref']) . '</td><td>' . ut_h($r['field']) . "</td><td style='white-space:pre-wrap;'>" . $before
                . "</td><td style='white-space:pre-wrap;'>" . $after . '</td></tr>';
        }
        $h .= '</tbody></table></details>';
    }
    if (!$plan['diff']) { $h .= '<p>Aucun champ ne diffère de la base.</p>'; }
    return $h;
}
