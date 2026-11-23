<?php
/**
 * game.php — contrôleur d'état pour le « Mode Jeu » (style Kahoot) des questionnaires.
 *
 * Pas de base de données : l'état d'une partie est un fichier JSON dans le dossier
 * temporaire système (un fichier par PIN). Hôte (index.php) et joueurs (play.php)
 * communiquent par polling AJAX. La bonne réponse (correctIndex) reste côté serveur
 * et n'est renvoyée aux joueurs qu'au moment du « reveal ».
 *
 * Actions (param `action`) :
 *   create  (hôte)   : crée une partie depuis la session → renvoie {pin}
 *   setq    (hôte)   : pousse la question courante (lue dans la session) → status=question
 *   reveal  (hôte)   : status=reveal (les téléphones voient juste/faux)
 *   end     (hôte)   : status=ended (classement final)
 *   resume  (hôte)   : rechargement / reconnexion de l'hôte → même partie (même PIN)
 *   abort   (hôte)   : status=cancelled (annulation explicite ; une partie « ended » le reste)
 *   state   + host=1 : champs réservés à l'hôte (correctPlayers) seulement si host=1 ET host_auth
 *   kick    (hôte)   : pin + pid → retire le joueur ; son pseudo redevient libre (« libérer » un
 *                      fantôme : l'élève qui a perdu sa session rejoint avec le même pseudo) ;
 *                      le téléphone exclu (son jeton) reçoit 'kicked' s'il tente de revenir seul
 *   join    (joueur) : pin + name [+ token] → crée un joueur → {pid, token} ; un pseudo déjà
 *                      pris n'est repris qu'avec le jeton de ce joueur (sinon 'name_taken')
 *   answer  (joueur) : pin + pid + token + choice → enregistre, +100 si correct
 *   state   (tous)   : renvoie l'état nettoyé (correctIndex masqué hors reveal/ended) ;
 *                      « me » seulement avec pid + token valides ; pids des joueurs = hôte seul
 * Actions hôte : POST uniquement. Limites par IP (fichiers, fenêtre glissante) : 429 'rate_limited'.
 * Paramètres non scalaires (pin[]=…) : 400 'bad_request'.
 *
 * Erreurs : 'not_found' = le fichier de la partie n'existe PLUS (seul cas où un joueur
 * oublie sa session) ; 'busy' = lecture momentanément impossible (à réessayer).
 *
 * Authentification de l'hôte : session_id() == hostSid OU cookie httponly
 * `lgbt_kahoot_host` = "<pin>.<hostKey>" (survit à une perte/régénération de session PHP,
 * p. ex. après une coupure réseau prolongée). Sur succès par cookie, hostSid est re-lié.
 */

// Même durée de vie que index.php : sinon le ramasse-miettes des sessions déclenché par
// les nombreux appels de polling (défaut 1440 s) supprime la session de l'hôte pendant
// une coupure réseau ou une longue explication => l'hôte perdait le contrôle de la partie.
// Mode bibliothèque : index.php inclut ce fichier (define('GAME_LIB_ONLY', true)) pour
// réutiliser les fonctions (annulation de l'ancienne partie) sans exécuter le contrôleur.
require_once __DIR__ . '/client_ip.php';
if (!defined('GAME_LIB_ONLY')) {
    ini_set('session.gc_maxlifetime', 31536000);
    // Cookie de session durci (s'applique si game.php crée la session, p. ex. un joueur).
    // HttpOnly, SameSite=Lax, Secure en HTTPS, mode strict (client_ip.php).
    app_session_cookie_params('Lax');
    session_start();
    header('Content-Type: application/json; charset=utf-8');
}

// Fonctions i18n (i18n_enabled_codes, etc.) : fichier sans effet de bord sur des variables
// globales (uniquement des declarations de fonctions), require_once sans risque ici meme
// en mode bibliotheque (index.php le re-requiert ensuite, no-op).
require_once __DIR__ . '/i18n.php';

$GAME_DIR = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lgbt_kahoot';
if (!defined('HOST_COOKIE')) define('HOST_COOKIE', 'lgbt_kahoot_host');

/** Pose le cookie hôte (12 h). En-tête brut : compatible avec toutes les versions de PHP. */
function host_cookie_set($pin, $key) {
    // Secure aussi derrière le proxy HTTPS (X-Forwarded-Proto, cru seulement s'il vient du proxy).
    $secure = request_is_https() ? '; Secure' : '';
    header('Set-Cookie: ' . HOST_COOKIE . '=' . $pin . '.' . $key
        . '; Max-Age=43200; Path=/; HttpOnly; SameSite=Lax' . $secure, false);
}
function host_cookie_clear() {
    $secure = request_is_https() ? '; Secure' : '';
    header('Set-Cookie: ' . HOST_COOKIE . '=deleted; Max-Age=0; Path=/; HttpOnly; SameSite=Lax' . $secure, false);
}

/** Le joueur $pid prouve-t-il son identité (jeton secret remis au join) ? */
function player_auth($game, $pid, $token) {
    if (!is_string($pid) || $pid === '' || !is_string($token) || $token === '') return false;
    if (!isset($game['players'][$pid]['token'])) return false;
    return hash_equals((string)$game['players'][$pid]['token'], $token);
}

// --- Limitation de débit (fichiers + flock dans le dossier temporaire, par IP client) ---
// Une classe entière (souvent plusieurs) partage UNE IP publique (NAT du lycée) : seuils larges,
// fenêtre GLISSANTE (horodatages des événements, pas de remise à zéro brutale).
if (!defined('GAME_RL_WINDOW'))     define('GAME_RL_WINDOW', 600);     // fenêtre glissante : 10 min
if (!defined('GAME_RL_JOIN_MAX'))   define('GAME_RL_JOIN_MAX', 200);   // nouveaux joueurs (join RÉUSSIS) par IP
if (!defined('GAME_RL_LOOKUP_MAX')) define('GAME_RL_LOOKUP_MAX', 200); // PIN inconnus par IP (anti-balayage)

function game_rl_file($bucket) {
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lgbt_kahoot_rl';
    if (!is_dir($dir)) { @mkdir($dir, 0700, true); }
    // Purge best-effort des compteurs expirés.
    if (mt_rand(1, 100) === 1) {
        foreach ((array)glob($dir . DIRECTORY_SEPARATOR . '*.json') as $f) {
            if (@filemtime($f) < time() - 2 * GAME_RL_WINDOW) { @unlink($f); }
        }
    }
    return $dir . DIRECTORY_SEPARATOR . sha1($bucket . '|' . client_ip_bucket(client_ip())) . '.json';
}

/**
 * $add = 1 : compte un événement ; $add = 0 : simple lecture. Renvoie true si l'IP a
 * épuisé son quota de $max événements dans les GAME_RL_WINDOW dernières secondes
 * (fenêtre glissante : liste d'horodatages). Sous flock(LOCK_EX).
 */
function game_rl($bucket, $max, $add) {
    $fp = @fopen(game_rl_file($bucket), 'c+');
    if (!$fp) return false; // pas de compteur disponible : on ne bloque pas le jeu
    flock($fp, LOCK_EX);
    $d = json_decode((string)stream_get_contents($fp), true);
    $now = time();
    $hits = array();
    if (is_array($d)) {
        foreach ($d as $t) {
            if (is_int($t) && $t > $now - GAME_RL_WINDOW) $hits[] = $t;
        }
    }
    if ($add) {
        $hits[] = $now;
        if (count($hits) > $max + 1) $hits = array_slice($hits, -($max + 1)); // taille bornée
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($hits));
        fflush($fp);
    }
    flock($fp, LOCK_UN);
    fclose($fp);
    // Lecture : bloqué si le quota est déjà épuisé ; comptage : bloqué si cet événement le dépasse.
    return $add ? count($hits) > $max : count($hits) >= $max;
}

/**
 * Compteur des PIN inconnus à utiliser. Une requête qui porte des identifiants (cookie hôte
 * pour CE PIN, ou jeton de joueur) vient d'une partie qui a existé (fichier effacé par un
 * redémarrage du conteneur ou le ménage des 6 h) : elle n'est PAS comptée comme balayage de
 * l'IP ('lookup', qui bloquerait les nouveaux joueurs de tout le lycée), mais dans un compteur
 * séparé 'lookup_cred' (un identifiant inventé ne permet donc pas de balayer sans limite).
 */
function game_lookup_bucket($pin, $hasPlayerToken) {
    $c = host_cookie_get();
    return (($c && $c[0] === (string)$pin) || $hasPlayerToken) ? 'lookup_cred' : 'lookup';
}

/** Réponse 429 (le téléphone affiche un message « trop de tentatives »). */
function game_rate_limited() {
    http_response_code(429);
    header('Retry-After: ' . GAME_RL_WINDOW);
    jexit(['ok' => false, 'error' => 'rate_limited',
        'message' => 'Trop de tentatives depuis ce réseau. Réessaie dans quelques minutes.']);
}

/** Les actions hôte modifient l'état : POST uniquement (pas de déclenchement par simple lien). */
function require_post() {
    if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        jexit(['ok' => false, 'error' => 'method']);
    }
}

/** Clé de comparaison d'un pseudo (décodé, minuscules, sans espaces autour). */
function game_name_key($name) {
    return mb_strtolower(trim(html_entity_decode((string)$name, ENT_QUOTES, 'UTF-8')), 'UTF-8');
}
/** Renvoie [pin, hostKey] lus dans le cookie hôte, ou null. */
function host_cookie_get() {
    if (empty($_COOKIE[HOST_COOKIE])) return null;
    if (!preg_match('/^(\d{6})\.([0-9a-f]{16,64})$/', (string)$_COOKIE[HOST_COOKIE], $m)) return null;
    return array($m[1], $m[2]);
}
/** L'appelant prouve-t-il être l'hôte de $game (session ou cookie) ? */
function host_auth($game) {
    if (isset($game['hostSid']) && $game['hostSid'] === session_id()) return true;
    $c = host_cookie_get();
    return $c && $c[0] === (string)$game['pin'] && !empty($game['hostKey'])
        && hash_equals((string)$game['hostKey'], $c[1]);
}

function jexit($data) {
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit();
}

// Aléatoire portable (random_int/random_bytes : PHP 7+ ; repli mt_rand pour PHP plus ancien).
function rand_int($min, $max) {
    return function_exists('random_int') ? random_int($min, $max) : mt_rand($min, $max);
}
function rand_hex($bytes) {
    if (function_exists('random_bytes')) return bin2hex(random_bytes($bytes));
    $s = '';
    for ($i = 0; $i < $bytes * 2; $i++) { $s .= dechex(mt_rand(0, 15)); }
    return $s;
}
function jerr($msg) { jexit(['ok' => false, 'error' => $msg]); }

function game_path($dir, $pin) {
    // PIN strictement numérique : pas de traversée de chemin possible.
    return $dir . DIRECTORY_SEPARATOR . $pin . '.json';
}

/**
 * Lit une partie sous verrou PARTAGÉ.
 * Retourne : le tableau de la partie ; null si la partie n'existe pas (fichier absent) ;
 * false si la lecture a échoué momentanément.
 * (Avant : lecture sans verrou => pendant l'écriture d'un autre joueur (ftruncate puis
 * fwrite) on lisait un fichier VIDE → 'no_game' → les téléphones croyaient la partie
 * annulée et effaçaient leur session.)
 */
function load_game($dir, $pin) {
    if (!preg_match('/^\d{6}$/', (string)$pin)) return null;
    $path = game_path($dir, $pin);
    if (!is_file($path)) return null;
    $fp = @fopen($path, 'r');
    if (!$fp) return is_file($path) ? false : null;
    flock($fp, LOCK_SH);
    $raw = stream_get_contents($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    if ($raw === false || $raw === '') return false;
    $data = json_decode($raw, true);
    return is_array($data) ? $data : false;
}

function save_game($dir, $game) {
    if (!is_dir($dir)) { @mkdir($dir, 0700, true); }
    $path = game_path($dir, $game['pin']);
    $game['updatedAt'] = time();
    $fp = fopen($path, 'c+');
    if (!$fp) return false;
    flock($fp, LOCK_EX);
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($game, JSON_UNESCAPED_UNICODE));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return true;
}

/** Erreur « métier » levée dans une transaction pour annuler sans écrire. */
class GameError extends Exception {}

/**
 * Lecture-modification-écriture d'une partie sous verrou EXCLUSIF.
 * Évite les pertes de mises à jour quand plusieurs joueurs répondent en même temps
 * (sinon load_game + save_game séparés => le dernier écrivain écrase les autres).
 * $cb reçoit le tableau $game par référence ; il peut lever GameError pour annuler
 * sans écrire. Retourne le $game final, ou null si la partie n'existe pas.
 */
function mutate_game($dir, $pin, $cb) {
    if (!preg_match('/^\d{6}$/', (string)$pin)) return null;
    $path = game_path($dir, $pin);
    if (!is_file($path)) return null;
    $fp = @fopen($path, 'r+');
    if (!$fp) {
        if (!is_file($path)) return null;
        throw new GameError('busy'); // erreur passagère : le client réessaie
    }
    flock($fp, LOCK_EX);
    $raw  = stream_get_contents($fp);
    $game = json_decode($raw, true);
    if (!is_array($game)) { flock($fp, LOCK_UN); fclose($fp); throw new GameError('busy'); }
    try {
        $cb($game);
    } catch (GameError $e) {
        flock($fp, LOCK_UN); fclose($fp);
        throw $e;
    }
    $game['updatedAt'] = time();
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($game, JSON_UNESCAPED_UNICODE));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return $game;
}

/** Supprime les parties inactives depuis plus de 6 heures (ménage best-effort). */
function cleanup_old($dir) {
    if (!is_dir($dir)) return;
    foreach (glob($dir . DIRECTORY_SEPARATOR . '*.json') as $f) {
        if (@filemtime($f) < time() - 6 * 3600) { @unlink($f); }
    }
}

/**
 * Annule (status=cancelled) la partie $pin si l'appelant en est l'hôte. Une partie déjà
 * terminée (ended) reste « ended » (classement final conservé pour les téléphones).
 * 'busy' est réessayé brièvement côté serveur.
 * Retourne 'ok' | 'not_found' | 'not_host' | 'busy'.
 */
function game_cancel($dir, $pin) {
    for ($try = 0; $try < 5; $try++) {
        try {
            $g = mutate_game($dir, $pin, function (&$g) {
                if (!host_auth($g)) throw new GameError('not_host');
                if (isset($g['status']) && $g['status'] === 'ended') return;
                $g['status'] = 'cancelled';
            });
            return $g ? 'ok' : 'not_found';
        } catch (GameError $e) {
            if ($e->getMessage() !== 'busy') return $e->getMessage();
            usleep(200000);
        }
    }
    return 'busy';
}

/**
 * L'hôte quitte le module (index.php?back=1, autre module, nouveau lancement) : annule
 * la partie liée à sa session et/ou à son cookie hôte, et oublie le PIN de la session.
 * Sans cela, relancer le même module en Mode Jeu dans les 12 h reprenait l'ancienne partie.
 */
function game_cancel_host_game($dir) {
    $pins = array();
    if (!empty($_SESSION['game_pin'])) $pins[] = (string)$_SESSION['game_pin'];
    $c = host_cookie_get();
    if ($c && !in_array($c[0], $pins, true)) $pins[] = $c[0];
    foreach ($pins as $p) { game_cancel($dir, $p); }
    unset($_SESSION['game_pin']);
    // Le cookie ne peut être effacé qu'avant toute sortie (index.php : ?back / ?level). Sinon il
    // reste, mais pointe vers une partie annulée => « resume » est refusé et une partie neuve est créée.
    if ($c && !headers_sent()) host_cookie_clear();
    return count($pins) > 0;
}

/** Lit la question courante depuis la session de l'hôte (index.php). */
function current_question_from_session() {
    if (!isset($_SESSION['QuestionToUse'], $_SESSION['LastQuestion'])) return null;
    $idx   = (int)$_SESSION['LastQuestion'];
    $q     = explode('__', $_SESSION['QuestionToUse']);
    if (!isset($q[$idx])) return null;
    $rep   = [];
    for ($i = 1; $i <= 5; $i++) {
        $arr = explode('__', isset($_SESSION['Rep' . $i]) ? $_SESSION['Rep' . $i] : '');
        $rep[$i] = isset($arr[$idx]) ? $arr[$idx] : '';
    }
    $answerArr = explode('__', isset($_SESSION['answer']) ? $_SESSION['answer'] : '');
    $idArr     = explode('__', isset($_SESSION['IdInUse']) ? $_SESSION['IdInUse'] : '');
    $typeArr   = explode('__', isset($_SESSION['qtype']) ? $_SESSION['qtype'] : '');
    $expliqArr = explode('__', isset($_SESSION['expliqs']) ? $_SESSION['expliqs'] : '');

    $answers = [];
    for ($i = 1; $i <= 5; $i++) {
        $t = $rep[$i];
        if ($t === null || $t === 'null' || trim($t) === '') continue;
        $answers[] = ['n' => $i, 'text' => $t];
    }
    return [
        'text'         => $q[$idx],
        'answers'      => $answers,
        'correctIndex' => isset($answerArr[$idx]) ? (int)$answerArr[$idx] : 0, // numéro de slot 1..5
        'expliq'       => isset($expliqArr[$idx]) ? $expliqArr[$idx] : '',      // explication de la bonne réponse
        'qid'          => isset($idArr[$idx]) ? $idArr[$idx] : '',
        'qtype'        => isset($typeArr[$idx]) ? $typeArr[$idx] : 'qcm',
        'qNumber'      => $idx,
        'totalQ'       => isset($_SESSION['TotalQuestions']) ? (int)$_SESSION['TotalQuestions'] : 0,
    ];
}

/**
 * Connexion DB best-effort pour game.php (pas de $pdo partagé avec index.php : AJAX =
 * process séparé). Jamais fatal : null si indisponible, l'appelant se rabat sur la
 * langue hôte (dégradation gracieuse, comme le reste du système i18n).
 */
function game_db() {
    require_once __DIR__ . '/conf.php';
    try {
        $pdo = new PDO("mysql:host=$DB_HOSTNAME;dbname=$DB_NAME;charset=utf8", $DB_USERNAME, $DB_PASSWORD);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        return $pdo;
    } catch (Throwable $e) {
        error_log('game_db: connexion impossible : ' . $e->getMessage());
        return null;
    }
}

/**
 * Construit, pour CHAQUE langue activée, le texte de question/réponses/explication de
 * l'id français $frId, en réutilisant la même sémantique COALESCE(NULLIF(trad,''), fr)
 * que le tirage initial (index.php) / i18n_relocalize_session. $slots = numéros de slot
 * (1..5) déjà déterminés côté appelant (texte hôte non vide) : on les réutilise tels
 * quels pour TOUTES les langues, afin que l'ENSEMBLE et la NUMÉROTATION des slots restent
 * identiques quelle que soit la langue choisie par un joueur (correctIndex reste valide).
 * Appelé une seule fois par `setq`, jamais pendant le polling (`state`).
 * Renvoie [] si $pdo est indisponible ou si aucune langue n'a pu être lue (dégradation :
 * l'appelant complète alors avec le texte hôte déjà en session).
 */
function game_build_qi18n($pdo, $frId, array $slots) {
    $map = [];
    try {
        $codes = i18n_enabled_codes($pdo);
    } catch (Throwable $e) {
        error_log('game_build_qi18n: i18n_enabled_codes a echoue : ' . $e->getMessage());
        return [];
    }
    foreach ($codes as $lang) {
        try {
            if ($lang === 'fr') {
                $st = $pdo->prepare("SELECT question, rep1, rep2, rep3, rep4, rep5, expliq
                                     FROM GSDatabase WHERE id = ?");
                $st->execute([$frId]);
            } else {
                $st = $pdo->prepare("SELECT
                        COALESCE(NULLIF(i.question, ''), f.question) AS question,
                        COALESCE(NULLIF(i.rep1, ''), f.rep1) AS rep1, COALESCE(NULLIF(i.rep2, ''), f.rep2) AS rep2,
                        COALESCE(NULLIF(i.rep3, ''), f.rep3) AS rep3, COALESCE(NULLIF(i.rep4, ''), f.rep4) AS rep4,
                        COALESCE(NULLIF(i.rep5, ''), f.rep5) AS rep5, COALESCE(NULLIF(i.expliq, ''), f.expliq) AS expliq
                    FROM GSDatabase f
                    LEFT JOIN GSDatabase_i18n i ON i.fr_id = f.id AND i.lang = ?
                    WHERE f.id = ?");
                $st->execute([$lang, $frId]);
            }
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) continue; // id introuvable pour cette langue : absente du tableau
            $answers = [];
            foreach ($slots as $n) {
                $n = (int)$n;
                $txt = isset($row['rep' . $n]) ? trim((string)$row['rep' . $n]) : '';
                if ($txt === '' || strtolower($txt) === 'null') $txt = '';
                $answers[] = ['n' => $n, 'text' => $txt];
            }
            $map[$lang] = [
                'text'    => (string)$row['question'],
                'answers' => $answers,
                'expliq'  => (string)$row['expliq'],
            ];
        } catch (Throwable $e) {
            error_log('game_build_qi18n: lecture ' . $lang . ' echouee : ' . $e->getMessage());
            // repli : cette langue reste absente du tableau, public_state() retombe sur la langue hôte.
        }
    }
    return $map;
}

/**
 * État renvoyé au client (correctIndex masqué hors reveal/ended).
 * $hostView : la requête vient de la page HÔTE (index.php : actions hôte, ou state avec
 * host=1). Un onglet play.php ouvert dans le navigateur de l'hôte est authentifié (cookie)
 * mais ne doit PAS recevoir les champs réservés à l'hôte (correctPlayers pendant la question).
 */
function public_state($game, $pid = null, $hostView = false, $lang = null) {
    $reveal = in_array($game['status'], ['reveal', 'ended'], true);
    // Langue PROPRE AU JOUEUR (drapeau play.php), indépendante de celle de l'hôte.
    // $qi18n est calculé une seule fois par setq (voir game_build_qi18n). Si $lang n'est
    // pas demandé, inconnu, vide, ou égal à la langue de l'hôte -> comportement HOTE
    // existant inchangé (y compris la relecture de session ci-dessous). Une langue
    // joueur absente du tableau (DB indisponible au moment du setq, etc.) retombe aussi
    // sur la langue hôte : jamais d'erreur, au pire un texte non traduit.
    $qi18n = (!empty($game['question']['qi18n']) && is_array($game['question']['qi18n'])) ? $game['question']['qi18n'] : [];
    // Pas de test "$lang !== $game['lang']" : $game['lang'] reste la langue initiale, alors que
    // $game['question'] suit la langue COURANTE de l'hôte -> un joueur resté sur la langue
    // initiale aurait suivi chaque changement de l'hôte.
    $playerLang = ($lang !== null && $lang !== '' && isset($qi18n[$lang])) ? $lang : null;
    // Identifiants des joueurs (pid) : RÉSERVÉS à la page hôte authentifiée (bouton
    // « exclure ») ; jamais renvoyés aux autres joueurs. Le jeton (token) n'est jamais renvoyé ici.
    $isHost = $hostView && host_auth($game);
    $players = [];
    foreach ($game['players'] as $id => $p) {
        $players[] = [
            'pid'      => (string)$id,
            'name'     => $p['name'],
            'score'    => (int)$p['score'],
            'answered' => !empty($p['answered']),
        ];
    }
    // Classement (par score décroissant) — utile pour lobby et fin.
    usort($players, function ($a, $b) { return $b['score'] - $a['score']; });
    $myRank = null;
    foreach ($players as $i => $row) {
        if ($pid !== null && $row['pid'] === (string)$pid) $myRank = $i + 1;
        if (!$isHost) unset($players[$i]['pid']);
    }

    $q = null;
    if (!empty($game['question'])) {
        // qid (id français) : clé stable cote play.php pour détecter un changement de
        // QUESTION (et non un simple changement de langue du même texte).
        $q = [
            'text'    => ($playerLang !== null) ? $qi18n[$playerLang]['text']    : $game['question']['text'],
            'answers' => ($playerLang !== null) ? $qi18n[$playerLang]['answers'] : $game['question']['answers'],
            'qNumber' => isset($game['qNumber']) ? $game['qNumber'] : 0,
            'totalQ'  => isset($game['totalQ']) ? $game['totalQ'] : 0,
            'qid'     => isset($game['question']['qid']) ? $game['question']['qid'] : '',
        ];
    }
    $out = [
        'ok'      => true,
        'pin'     => $game['pin'],
        'status'  => $game['status'],
        'lang'    => $game['lang'],
        'players' => $players,
        'count'   => count($game['players']),
        'answeredCount' => count(array_filter($game['players'], function ($p) { return !empty($p['answered']); })),
        'question' => $q,
    ];
    if ($reveal && isset($game['question']['correctIndex'])) {
        $ci = (int)$game['question']['correctIndex'];
        $out['correctIndex'] = $ci;
        if ($playerLang !== null) {
            // Joueur avec une langue différente de l'hôte : texte traduit précalculé au setq.
            $out['expliq'] = isset($qi18n[$playerLang]['expliq']) ? $qi18n[$playerLang]['expliq'] : '';
            $out['correctText'] = '';
            foreach ($qi18n[$playerLang]['answers'] as $a) {
                if (isset($a['n']) && (int)$a['n'] === $ci) { $out['correctText'] = $a['text']; break; }
            }
        } else {
        // Texte de la bonne réponse + explication, pour la fenêtre d'info chez l'hôte.
        $out['expliq'] = isset($game['question']['expliq']) ? $game['question']['expliq'] : '';
        $out['correctText'] = '';
        if (!empty($game['question']['answers'])) {
            foreach ($game['question']['answers'] as $a) {
                if (isset($a['n']) && (int)$a['n'] === $ci) { $out['correctText'] = $a['text']; break; }
            }
        }
        // Hote ayant change de langue en cours de partie : la session est deja re-traduite
        // (i18n_relocalize_session), on y relit le texte et l'explication si c'est la meme question.
        $qn  = isset($game['question']['qNumber']) ? (int)$game['question']['qNumber'] : -1;
        $ids = explode('__', isset($_SESSION['IdInUse']) ? $_SESSION['IdInUse'] : '');
        if ($qn > 0 && isset($ids[$qn], $game['question']['qid']) && (string)$ids[$qn] === (string)$game['question']['qid']) {
            $se = explode('__', isset($_SESSION['expliqs']) ? $_SESSION['expliqs'] : '');
            if (isset($se[$qn])) $out['expliq'] = $se[$qn];
            $sr = explode('__', isset($_SESSION['Rep' . $ci]) ? $_SESSION['Rep' . $ci] : '');
            if ($ci >= 1 && $ci <= 5 && isset($sr[$qn]) && trim($sr[$qn]) !== '' && $sr[$qn] !== 'null') $out['correctText'] = $sr[$qn];
        }
        }
    }
    // Panneau "bonnes réponses" — RÉSERVÉ À L'HÔTE (jamais envoyé aux joueurs).
    // Calculé côté serveur à partir du vrai correctIndex, y compris pendant la phase 'question'
    // (mise à jour en direct pour l'hôte), sans jamais révéler la bonne réponse aux joueurs.
    if ($isHost) {
        $ci =(isset($game['question']) && isset($game['question']['correctIndex']))
            ? (int)$game['question']['correctIndex'] : null;
        $correctCount = 0;
        $correctPlayers = [];
        if ($ci !== null) {
            foreach ($game['players'] as $p) {
                if (!empty($p['answered']) && isset($p['lastChoice']) && (int)$p['lastChoice'] === $ci) {
                    $correctCount++;
                    $correctPlayers[] = $p['name'];
                }
            }
        }
        $out['correctCount'] = $correctCount;
        $out['correctPlayers'] = $correctPlayers;
    }
    // Vue personnelle du joueur (son propre choix / score / rang). $pid n'est passé ici
    // qu'après vérification de son jeton (player_auth) par l'appelant.
    if ($pid !== null && isset($game['players'][$pid])) {
        $me = $game['players'][$pid];
        $out['me'] = [
            'name'       => $me['name'],
            'score'      => (int)$me['score'],
            'answered'   => !empty($me['answered']),
            'lastChoice' => isset($me['lastChoice']) ? $me['lastChoice'] : null,
            'rank'       => $myRank,
        ];
    }
    return $out;
}

if (defined('GAME_LIB_ONLY')) return; // inclus par index.php : fonctions seulement

// Paramètres attendus en chaînes : un tableau (pin[]=…) provoquait un TypeError (500).
foreach (array('action', 'pin', 'name', 'token', 'pid', 'lang', 'choice', 'host') as $k) {
    if (isset($_REQUEST[$k]) && !is_string($_REQUEST[$k])) {
        http_response_code(400);
        jexit(['ok' => false, 'error' => 'bad_request']);
    }
}
$action = isset($_REQUEST['action']) ? $_REQUEST['action'] : '';

switch ($action) {

    case 'create': {
        require_post();
        cleanup_old($GAME_DIR);
        if (!isset($_SESSION['level'])) jerr('no_level');
        // Seul l'hôte (qui a validé une clé d'accès via index.php) peut créer une partie.
        // Les joueurs (join/answer/state) n'ont jamais besoin de clé.
        if (empty($_SESSION['access_key'])) jerr('no_access');
        // Génère un PIN à 6 chiffres non utilisé.
        $pin = null;
        for ($try = 0; $try < 30; $try++) {
            $cand = str_pad((string)rand_int(0, 999999), 6, '0', STR_PAD_LEFT);
            if (!is_file(game_path($GAME_DIR, $cand))) { $pin = $cand; break; }
        }
        if ($pin === null) jerr('pin_alloc');
        $hostKey = rand_hex(16);
        $game = [
            'pin'     => $pin,
            'level'   => $_SESSION['level'],
            'lang'    => isset($_SESSION['language']) ? $_SESSION['language'] : 'fr',
            'status'  => 'lobby',
            'hostSid' => session_id(),
            'hostKey' => $hostKey, // secret de reprise hôte (cookie), jamais renvoyé en JSON
            'qNumber' => 0,
            'totalQ'  => isset($_SESSION['TotalQuestions']) ? (int)$_SESSION['TotalQuestions'] : 0,
            'question' => null,
            'players' => [],
            'createdAt' => time(),
        ];
        if (!save_game($GAME_DIR, $game)) jerr('busy');
        $_SESSION['game_pin'] = $pin;
        host_cookie_set($pin, $hostKey);
        jexit(['ok' => true, 'pin' => $pin]);
    }

    case 'resume': {
        require_post();
        // Rechargement / reconnexion de la page hôte : reprise de la MÊME partie (même PIN,
        // QR, joueurs, scores) au lieu d'en créer une nouvelle et vide. Le PIN vient de la
        // session, ou à défaut du cookie hôte (session PHP perdue ou régénérée).
        $cookie = host_cookie_get();
        $pin = !empty($_SESSION['game_pin']) ? $_SESSION['game_pin'] : ($cookie ? $cookie[0] : null);
        if (empty($pin)) jerr('no_game');
        $sid   = session_id();
        $level = isset($_SESSION['level']) ? (string)$_SESSION['level'] : null;
        try {
            $game = mutate_game($GAME_DIR, $pin, function (&$g) use ($sid, $level) {
                if (!host_auth($g)) throw new GameError('not_host');
                $st = isset($g['status']) ? $g['status'] : '';
                if ($st === 'ended' || $st === 'cancelled') throw new GameError('ended');
                // Autre module choisi entre-temps : ne pas mélanger deux questionnaires.
                if ($level !== null && isset($g['level']) && (string)$g['level'] !== $level) throw new GameError('other_level');
                $g['hostSid'] = $sid; // re-lie la partie à la session courante
            });
        } catch (GameError $e) {
            if ($e->getMessage() !== 'busy') { unset($_SESSION['game_pin']); }
            jerr($e->getMessage());
        }
        if (!$game) { unset($_SESSION['game_pin']); host_cookie_clear(); jerr('no_game'); }
        $_SESSION['game_pin'] = $pin;
        if (!empty($game['hostKey'])) host_cookie_set($pin, $game['hostKey']);
        // Session hôte repartie de zéro (questionnaire relancé) alors que la partie était
        // plus loin : on recale la question courante si c'est bien la même question (même id).
        $gq = isset($game['qNumber']) ? (int)$game['qNumber'] : 0;
        if (!empty($_SESSION['start']) && in_array($game['status'], array('question', 'reveal'), true)
            && isset($_SESSION['LastQuestion']) && (int)$_SESSION['LastQuestion'] < $gq
            && !empty($game['question']['qid'])) {
            $idArr = explode('__', isset($_SESSION['IdInUse']) ? $_SESSION['IdInUse'] : '');
            if (isset($idArr[$gq]) && (string)$idArr[$gq] === (string)$game['question']['qid']) {
                $_SESSION['LastQuestion'] = (string)$gq;
            }
        }
        jexit(['ok' => true, 'pin' => $pin, 'status' => $game['status'], 'qNumber' => $gq]);
    }

    case 'setq': {
        require_post();
        $pin = isset($_REQUEST['pin']) ? $_REQUEST['pin'] : (isset($_SESSION['game_pin']) ? $_SESSION['game_pin'] : '');
        // La question courante est lue dans la session de l'hôte (hors verrou : pas d'accès fichier).
        $cq  = current_question_from_session();
        $sid = session_id();
        // Précalcul des traductions par langue (une seule fois par question, hors du
        // verrou exclusif de mutate_game : pas de requête DB par poll côté `state`).
        // Repli : si la DB est indisponible, seule la langue hôte est disponible (public_state
        // retombe alors sur l'hôte pour toute autre langue demandée par un joueur).
        $qi18n = [];
        if ($cq) {
            $slots = array_map(function ($a) { return (int)$a['n']; }, $cq['answers']);
            $pdo = game_db();
            if ($pdo) { $qi18n = game_build_qi18n($pdo, $cq['qid'], $slots); }
            $hostLang = isset($_SESSION['language']) ? $_SESSION['language'] : 'fr';
            if (!isset($qi18n[$hostLang])) {
                $qi18n[$hostLang] = ['text' => $cq['text'], 'answers' => $cq['answers'], 'expliq' => $cq['expliq']];
            }
        }
        try {
            $game = mutate_game($GAME_DIR, $pin, function (&$g) use ($cq, $sid, $qi18n) {
                if (!host_auth($g)) throw new GameError('not_host');
                // Partie terminée / annulée : on ne la rouvre jamais (requête rejouée, autre onglet…).
                if ($g['status'] === 'ended' || $g['status'] === 'cancelled') throw new GameError('ended');
                $g['hostSid'] = $sid;
                if (!$cq) throw new GameError('no_question');
                // Même question déjà en cours (hôte rechargé / reconnecté, ou setq ré-émis) :
                // on NE remet PAS à zéro les réponses déjà données ni l'état reveal.
                if (in_array($g['status'], array('question', 'reveal'), true) && !empty($g['question'])
                    && (int)$g['qNumber'] === (int)$cq['qNumber']
                    && (string)$g['question']['qid'] === (string)$cq['qid']) {
                    // Hote ayant change de langue : on rafraichit seulement les textes (meme question,
                    // memes slots), sans toucher aux reponses ni a l'etat.
                    $g['question']['text']    = $cq['text'];
                    $g['question']['answers'] = $cq['answers'];
                    $g['question']['expliq']  = $cq['expliq'];
                    $g['question']['qi18n']   = $qi18n;
                    return;
                }
                $g['question'] = array(
                    'text'         => $cq['text'],
                    'answers'      => $cq['answers'],
                    'correctIndex' => $cq['correctIndex'],
                    'expliq'       => $cq['expliq'],
                    'qid'          => $cq['qid'],
                    'qi18n'        => $qi18n,
                );
                $g['qNumber'] = $cq['qNumber'];
                $g['totalQ']  = $cq['totalQ'];
                $g['status']  = 'question';
                foreach ($g['players'] as $id => $p) {
                    $g['players'][$id]['answered']   = false;
                    $g['players'][$id]['lastChoice'] = null;
                }
            });
        } catch (GameError $e) { jerr($e->getMessage()); }
        if (!$game) jerr('not_found');
        jexit(public_state($game, null, true));
    }

    case 'reveal':
    case 'end': {
        require_post();
        $pin = isset($_REQUEST['pin']) ? $_REQUEST['pin'] : (isset($_SESSION['game_pin']) ? $_SESSION['game_pin'] : '');
        $newStatus = ($action === 'end') ? 'ended' : 'reveal';
        $sid = session_id();
        try {
            $game = mutate_game($GAME_DIR, $pin, function (&$g) use ($sid, $newStatus) {
                if (!host_auth($g)) throw new GameError('not_host');
                $g['hostSid'] = $sid;
                if ($g['status'] === 'cancelled') throw new GameError('ended');
                // 'reveal' ne doit jamais rouvrir une partie terminée (requête rejouée après coupure).
                if ($newStatus === 'reveal' && $g['status'] === 'ended') return;
                $g['status'] = $newStatus;
            });
        } catch (GameError $e) { jerr($e->getMessage()); }
        if (!$game) jerr('not_found');
        if ($action === 'end') { host_cookie_clear(); }
        jexit(public_state($game, null, true));
    }

    case 'abort': {
        require_post();
        // Annulation EXPLICITE par l'hôte : status=cancelled (les téléphones affichent
        // « partie annulée » et oublient leur session). Le fichier est purgé par cleanup_old.
        // Une partie déjà terminée reste « ended » ; 'busy' persistant => erreur (le client réessaie).
        $pin = isset($_REQUEST['pin']) ? $_REQUEST['pin'] : (isset($_SESSION['game_pin']) ? $_SESSION['game_pin'] : '');
        $r = game_cancel($GAME_DIR, $pin);
        if ($r === 'busy') jerr('busy');
        unset($_SESSION['game_pin']);
        host_cookie_clear();
        jexit(['ok' => true, 'result' => $r]);
    }

    case 'kick': {
        // L'hôte exclut un joueur : il est retiré de la partie et son pseudo redevient LIBRE
        // (« libérer » le pseudo d'un élève qui a perdu sa session : il rejoint avec le même
        // pseudo, nouveau joueur à 0 point). Seul le jeton du joueur exclu est mémorisé : son
        // téléphone ne peut pas revenir automatiquement (join => 'kicked'). L'hôte peut
        // exclure de nouveau un élève qui revient à la main.
        require_post();
        $pin = isset($_REQUEST['pin']) ? $_REQUEST['pin'] : (isset($_SESSION['game_pin']) ? $_SESSION['game_pin'] : '');
        $kpid = isset($_REQUEST['pid']) ? (string)$_REQUEST['pid'] : '';
        try {
            $game = mutate_game($GAME_DIR, $pin, function (&$g) use ($kpid) {
                if (!host_auth($g)) throw new GameError('not_host');
                if ($kpid === '' || !isset($g['players'][$kpid])) return; // déjà exclu : rien à faire
                if (!isset($g['kickedTokens']) || !is_array($g['kickedTokens'])) $g['kickedTokens'] = array();
                if (!empty($g['players'][$kpid]['token'])) $g['kickedTokens'][(string)$g['players'][$kpid]['token']] = 1;
                unset($g['players'][$kpid]);
            });
        } catch (GameError $e) { jerr($e->getMessage()); }
        if (!$game) jerr('not_found');
        jexit(public_state($game, null, true));
    }

    case 'join': {
        $pin   = isset($_REQUEST['pin']) ? trim($_REQUEST['pin']) : '';
        $name  = isset($_REQUEST['name']) ? trim($_REQUEST['name']) : '';
        $token = isset($_REQUEST['token']) ? (string)$_REQUEST['token'] : '';
        if ($name === '') jerr('no_name');
        // Nettoyage / limite de longueur du pseudo.
        // On décode d'abord : le téléphone peut renvoyer le pseudo déjà échappé (celui reçu
        // du serveur, ex. « D&#039;Arc ») lors d'une reprise automatique → pas de double échappement.
        $plain = html_entity_decode($name, ENT_QUOTES, 'UTF-8');
        $name  = mb_substr(htmlspecialchars($plain, ENT_QUOTES, 'UTF-8'), 0, 24);
        // Clé de comparaison = pseudo TRONQUÉ décodé (comme celui stocké), sinon un pseudo > 24 car. créerait un doublon.
        $key   = game_name_key($name);
        $pid   = rand_hex(8);
        $newToken = rand_hex(16); // 128 bits : secret du joueur, renvoyé à LUI SEUL
        $reconnected = false;
        // Limites par IP (lues ici, comptées après) : PIN inconnus (balayage) et nouveaux joueurs.
        // Seuls les join RÉUSSIS d'un nouveau joueur sont comptés (pas les refus ni les reprises).
        $lookupBucket = game_lookup_bucket($pin, $token !== '');
        $lookupLimited = game_rl($lookupBucket, GAME_RL_LOOKUP_MAX, 0);
        $limited = $lookupLimited || game_rl('join', GAME_RL_JOIN_MAX, 0);
        try {
            $game = mutate_game($GAME_DIR, $pin, function (&$g) use (&$pid, $name, $key, $token, $newToken, $limited, $lookupLimited, &$reconnected) {
                // Téléphone exclu par l'hôte (son ancien jeton) : pas de retour automatique.
                if ($token !== '' && !empty($g['kickedTokens'][$token])) throw new GameError('kicked');
                // Reconnexion : seulement avec le jeton secret du joueur qui porte ce pseudo
                // (sortie accidentelle / perte de connexion) => score et progression conservés.
                foreach ($g['players'] as $existingPid => $p) {
                    if (isset($p['name']) && game_name_key($p['name']) === $key) {
                        if (!player_auth($g, (string)$existingPid, $token)) {
                            if ($lookupLimited) throw new GameError('rate_limited');
                            throw new GameError('name_taken');
                        }
                        if ($g['status'] === 'ended' || $g['status'] === 'cancelled') throw new GameError('ended');
                        $pid = (string)$existingPid;
                        $reconnected = true;
                        return;
                    }
                }
                if ($limited) throw new GameError('rate_limited');
                // Rejoindre est possible à TOUT moment (lobby, question, reveal)
                // tant que la partie n'est ni terminée ni annulée.
                if ($g['status'] === 'ended' || $g['status'] === 'cancelled') throw new GameError('ended');
                if (count($g['players']) >= 200) throw new GameError('full');
                $g['players'][$pid] = array(
                    'name'       => $name,
                    'score'      => 0,
                    'answered'   => false,
                    'lastChoice' => null,
                    'token'      => $newToken,
                );
            });
        } catch (GameError $e) {
            if ($e->getMessage() === 'rate_limited') game_rate_limited();
            jerr($e->getMessage());
        }
        if (!$game) {
            if (game_rl($lookupBucket, GAME_RL_LOOKUP_MAX, 1) || $lookupLimited) game_rate_limited();
            jerr('not_found');
        }
        if (!$reconnected) game_rl('join', GAME_RL_JOIN_MAX, 1);
        jexit(array(
            'ok'          => true,
            'pid'         => $pid,
            'token'       => $game['players'][$pid]['token'],
            'name'        => $game['players'][$pid]['name'], // casse d'origine conservée
            'status'      => $game['status'],
            'reconnected' => $reconnected,
        ));
    }

    case 'answer': {
        $pin    = isset($_REQUEST['pin']) ? trim($_REQUEST['pin']) : '';
        $pid    = isset($_REQUEST['pid']) ? (string)$_REQUEST['pid'] : '';
        $token  = isset($_REQUEST['token']) ? (string)$_REQUEST['token'] : '';
        $choice = isset($_REQUEST['choice']) ? (int)$_REQUEST['choice'] : 0;
        $lang   = isset($_REQUEST['lang']) ? (string)$_REQUEST['lang'] : null;
        $lookupBucket = game_lookup_bucket($pin, $pid !== '' && $token !== '');
        $limited = game_rl($lookupBucket, GAME_RL_LOOKUP_MAX, 0);
        try {
            $game = mutate_game($GAME_DIR, $pin, function (&$g) use ($pid, $token, $choice, $limited) {
                // Seul le joueur lui-même (pid + jeton secret) peut répondre pour ce pid.
                if (!player_auth($g, $pid, $token)) throw new GameError($limited ? 'rate_limited' : 'no_player');
                if ($g['status'] !== 'question') throw new GameError('not_open');
                if (!empty($g['players'][$pid]['answered'])) return; // déjà répondu : on ignore
                $g['players'][$pid]['answered']   = true;
                $g['players'][$pid]['lastChoice'] = $choice;
                $correct = isset($g['question']['correctIndex']) ? (int)$g['question']['correctIndex'] : -1;
                if ($choice === $correct && $correct > 0) {
                    $g['players'][$pid]['score'] += 100;
                }
            });
        } catch (GameError $e) {
            if ($e->getMessage() === 'rate_limited') game_rate_limited();
            jerr($e->getMessage());
        }
        if (!$game) {
            if (game_rl($lookupBucket, GAME_RL_LOOKUP_MAX, 1) || $limited) game_rate_limited();
            jerr('not_found');
        }
        jexit(public_state($game, $pid, false, $lang));
    }

    case 'state': {
        $pin   = isset($_REQUEST['pin']) ? trim($_REQUEST['pin']) : '';
        $pid   = isset($_REQUEST['pid']) ? (string)$_REQUEST['pid'] : null;
        $token = isset($_REQUEST['token']) ? (string)$_REQUEST['token'] : '';
        // Langue CHOISIE PAR LE JOUEUR (drapeau play.php), indépendante de celle de l'hôte.
        // Validée dans public_state() contre la carte qi18n précalculée au setq ; inconnue
        // ou absente -> repli silencieux sur la langue de l'hôte (jamais d'erreur).
        $lang = isset($_REQUEST['lang']) ? (string)$_REQUEST['lang'] : null;
        // Lecture seule : on libère tout de suite le verrou de session (polling fréquent).
        session_write_close();
        // Hôte (cookie de ce PIN) ou joueur (pid + jeton) : compteur séparé (game_lookup_bucket).
        $lookupBucket = game_lookup_bucket($pin, $pid !== null && $pid !== '' && $token !== '');
        $limited = game_rl($lookupBucket, GAME_RL_LOOKUP_MAX, 0);
        $game = load_game($GAME_DIR, $pin);
        if ($game === null) {
            // PIN inconnu : compté (anti-balayage des PIN), 429 au-delà du seuil.
            if (game_rl($lookupBucket, GAME_RL_LOOKUP_MAX, 1) || $limited) game_rate_limited();
            jerr('not_found'); // la partie n'existe plus (seul cas « définitif »)
        }
        if ($game === false) jerr('busy');     // échec passager : le client réessaie
        // « me » (score, choix, rang) seulement pour le joueur qui prouve son jeton.
        $pidOk = ($pid !== null && player_auth($game, $pid, $token)) ? $pid : null;
        // IP en dépassement : seuls le joueur authentifié et l'hôte continuent (même réponse
        // 429 qu'un PIN inconnu : le balayage n'apprend rien).
        if ($limited && $pidOk === null && !host_auth($game)) game_rate_limited();
        // Champs hôte uniquement si la page hôte le demande explicitement (host=1) ET s'authentifie.
        $hostView = isset($_REQUEST['host']) && $_REQUEST['host'] === '1';
        jexit(public_state($game, $pidOk, $hostView, $lang));
    }

    default:
        jerr('unknown_action');
}
