<?php
/**
 * auth.php — module d'authentification commun aux pages d'administration.
 *
 * Regroupe et corrige les problèmes de sécurité qui étaient dupliqués dans chaque
 * panneau admin :
 *   - Anti-force-brute robuste : compteur par IP stocké dans un FICHIER (pas dans la
 *     session), donc NON réinitialisable en supprimant le cookie / en se déconnectant.
 *   - Mots de passe hachés (password_hash / password_verify) avec migration
 *     transparente des anciens mots de passe stockés en clair.
 *   - Session durcie : cookie HttpOnly + SameSite=Strict (+ Secure en HTTPS),
 *     régénération de l'identifiant de session à la connexion (anti-fixation).
 *   - Jetons CSRF pour tous les formulaires qui modifient l'état.
 *   - Pas de fuite de détails d'erreur (display_errors off ; messages génériques).
 *
 * Usage dans une page admin :
 *   require_once 'auth.php';                 // démarre la session durcie, inclut conf.php
 *   $login_error = admin_handle_auth();      // gère login / logout, renvoie un message ou null
 *   if (admin_is_logged_in()) { ... }        // contenu protégé
 *   // Dans chaque formulaire : echo csrf_input();
 *   // En tête de chaque traitement POST d'action : admin_require_csrf();
 */

require_once __DIR__ . '/conf.php';
require_once __DIR__ . '/client_ip.php';

// --- Ne jamais exposer les erreurs PHP à l'utilisateur (les journaliser seulement) ---
// Mettre APP_DEBUG=1 dans l'environnement du serveur pour réactiver l'affichage en dev.
if (getenv('APP_DEBUG') === '1') {
    ini_set('display_errors', '1');
    ini_set('display_startup_errors', '1');
} else {
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
}
error_reporting(E_ALL);       // on garde le log complet, sans l'afficher
ini_set('log_errors', '1');

// --- Démarrage de session durci (les options cookie doivent précéder session_start) ---
if (session_status() !== PHP_SESSION_ACTIVE) {
    // X-Forwarded-Proto n'est cru que s'il vient de notre proxy (client_ip.php).
    $https = request_is_https();
    if (PHP_VERSION_ID >= 70300) {
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'httponly' => true,
            'secure'   => $https,
            'samesite' => 'Strict',
        ]);
    } else {
        // PHP < 7.3 : SameSite passé via le paramètre "path" (astuce compatible).
        session_set_cookie_params(0, '/; samesite=Strict', '', $https, true);
    }
    // Même durée de vie de fichier de session que index.php / game.php : le GC par défaut
    // (1440 s) déclenché depuis l'admin supprimait aussi les sessions publiques inactives
    // (hôte du Mode Jeu). L'expiration de l'admin est désormais explicite (ADMIN_IDLE_TIMEOUT).
    ini_set('session.gc_maxlifetime', 31536000);
    ini_set('session.use_strict_mode', '1'); // identifiant de session inconnu refusé (anti-fixation)
    session_start();
}

// Expiration de la connexion admin après inactivité (équivalent de l'ancien GC de 1440 s).
// Seul le drapeau admin est retiré : le reste de la session (questionnaire) n'est pas touché.
if (!defined('ADMIN_IDLE_TIMEOUT')) define('ADMIN_IDLE_TIMEOUT', 1440);
if (isset($_SESSION['is_logged_in']) && $_SESSION['is_logged_in'] === true) {
    if (isset($_SESSION['admin_last_seen']) && time() - (int) $_SESSION['admin_last_seen'] > ADMIN_IDLE_TIMEOUT) {
        unset($_SESSION['is_logged_in'], $_SESSION['admin_last_seen']);
    } else {
        $_SESSION['admin_last_seen'] = time();
    }
}

// ---------------------------------------------------------------------------
//  Anti-force-brute (stockage fichier, par adresse IP)
// ---------------------------------------------------------------------------

const ADMIN_MAX_ATTEMPTS   = 5;     // tentatives autorisées par IP...
const ADMIN_WINDOW_SECONDS = 900;   // ...dans cette fenêtre (15 min)
const ADMIN_LOCK_SECONDS   = 900;   // durée du blocage une fois le seuil atteint (15 min)
// Limite GLOBALE (toutes IP confondues) : un attaquant qui change d'IP à chaque essai
// (botnet, IPv6) est arrêté quand même. Le vrai admin peut se reconnecter à l'expiration.
const ADMIN_GLOBAL_MAX_ATTEMPTS = 50;
const ADMIN_GLOBAL_LOCK_SECONDS = 900;

function admin_throttle_dir() {
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lgbt_admin_throttle';
    if (!is_dir($dir)) { @mkdir($dir, 0700, true); }
    // Ménage best-effort (1 requête sur 100) : compteurs par IP inactifs depuis deux
    // fenêtres (plus aucun effet). global.json est conservé.
    static $gcDone = false;
    if (!$gcDone && mt_rand(1, 100) === 1) {
        $gcDone = true;
        $limit = time() - 2 * max(ADMIN_WINDOW_SECONDS, ADMIN_LOCK_SECONDS, ADMIN_GLOBAL_LOCK_SECONDS);
        foreach ((array) glob($dir . DIRECTORY_SEPARATOR . '*.json') as $f) {
            if (basename($f) !== 'global.json' && @filemtime($f) < $limit) { @unlink($f); }
        }
    }
    return $dir;
}

// ---------------------------------------------------------------------------
//  Appareil de confiance (exception à la limite GLOBALE)
// ---------------------------------------------------------------------------
// Sans cela, n'importe qui pouvait bloquer le vrai admin en ratant 50 connexions en 15 min
// (limite globale), même avec le bon mot de passe. Après une connexion réussie, le navigateur
// reçoit un cookie « appareil de confiance » (180 jours, HttpOnly, SameSite=Strict, Secure en
// HTTPS) = "<id aléatoire>.<HMAC-SHA256(id, secret serveur)>". Une tentative portant ce cookie
// valide n'est PAS bloquée par la limite globale ; la limite par IP s'applique toujours.
// Secret : variable d'environnement ADMIN_DEVICE_SECRET, sinon fichier aléatoire créé une fois
// dans sys_get_temp_dir() (s'il disparaît au redémarrage, les anciens cookies cessent juste
// de fonctionner : il suffit de se reconnecter une fois hors blocage).

const ADMIN_DEVICE_COOKIE = 'lgbt_admin_device';
const ADMIN_DEVICE_DAYS   = 180;

/** Secret HMAC des cookies d'appareil ('' si indisponible : aucun appareil reconnu). */
function admin_device_secret() {
    $env = getenv('ADMIN_DEVICE_SECRET');
    if ($env !== false && trim($env) !== '') return $env;
    $f = admin_throttle_dir() . DIRECTORY_SEPARATOR . 'device_secret.key';
    if (!is_file($f)) {
        // Création exclusive ('x') : deux requêtes simultanées ne génèrent pas deux secrets.
        $fp = @fopen($f, 'x');
        if ($fp) {
            fwrite($fp, bin2hex(random_bytes(32)));
            fclose($fp);
            @chmod($f, 0600);
        }
    }
    $s = @file_get_contents($f);
    return (is_string($s) && strlen(trim($s)) >= 32) ? trim($s) : '';
}

/** Le navigateur présente-t-il un cookie d'appareil de confiance valide ? */
function admin_device_trusted() {
    if (empty($_COOKIE[ADMIN_DEVICE_COOKIE]) || !is_string($_COOKIE[ADMIN_DEVICE_COOKIE])) return false;
    if (!preg_match('/^([0-9a-f]{32})\.([0-9a-f]{64})$/', $_COOKIE[ADMIN_DEVICE_COOKIE], $m)) return false;
    $secret = admin_device_secret();
    if ($secret === '') return false;
    return hash_equals(hash_hmac('sha256', $m[1], $secret), $m[2]);
}

/** Pose (ou renouvelle) le cookie d'appareil de confiance après une connexion réussie. */
function admin_device_remember() {
    $secret = admin_device_secret();
    if ($secret === '' || headers_sent()) return;
    $id = bin2hex(random_bytes(16));
    setcookie(ADMIN_DEVICE_COOKIE, $id . '.' . hash_hmac('sha256', $id, $secret), [
        'expires'  => time() + ADMIN_DEVICE_DAYS * 86400,
        'path'     => '/',
        'secure'   => request_is_https(),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
}

/**
 * IP du limiteur : client_ip() (TRUSTED_PROXIES définie : en-têtes lus seulement du proxy
 * de confiance ; absente : comportement historique, dernière IP publique de
 * X-Forwarded-For si REMOTE_ADDR est privée, pour que derrière le proxy Docker un
 * visiteur ne verrouille pas tout le monde). Avec des en-têtes forgés sans TRUSTED_PROXIES,
 * le compteur par IP est contournable : la limite GLOBALE reste le plafond.
 * IPv6 regroupée par /64 (sinon une adresse neuve par essai dans le même /64).
 */
function admin_client_ip() {
    return client_ip_bucket(client_ip());
}

function admin_throttle_file() {
    // Clé = hash de l'IP (nom de fichier sûr, pas de fuite d'IP en clair).
    return admin_throttle_dir() . DIRECTORY_SEPARATOR . sha1(admin_client_ip()) . '.json';
}

function admin_throttle_global_file() {
    return admin_throttle_dir() . DIRECTORY_SEPARATOR . 'global.json';
}

function admin_throttle_decode($raw) {
    $d = $raw ? json_decode($raw, true) : null;
    if (!is_array($d)) $d = [];
    return $d + ['count' => 0, 'first' => 0, 'locked_until' => 0];
}

/** Lecture simple (affichage du formulaire), sous verrou partagé. */
function admin_throttle_read_file($f) {
    if (!is_file($f)) return admin_throttle_decode('');
    $fp = @fopen($f, 'r');
    if (!$fp) return admin_throttle_decode('');
    flock($fp, LOCK_SH);
    $raw = stream_get_contents($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return admin_throttle_decode($raw);
}

function admin_throttle_read() {
    return admin_throttle_read_file(admin_throttle_file());
}

/**
 * Section critique unique sur les deux compteurs (global puis IP : ordre fixe, pas
 * d'interblocage). $cb(&$ip, &$global, $now) modifie les compteurs ; sa valeur de retour
 * est renvoyée. Lecture-modification-écriture sous flock(LOCK_EX) : plus de course entre
 * requêtes parallèles. Fichier inaccessible : null (l'appelant refuse par prudence).
 */
function admin_throttle_locked($cb) {
    $gfp = @fopen(admin_throttle_global_file(), 'c+');
    $ifp = @fopen(admin_throttle_file(), 'c+');
    if (!$gfp || !$ifp) {
        if ($gfp) fclose($gfp);
        if ($ifp) fclose($ifp);
        error_log('[auth] throttle: fichier de compteur inaccessible dans ' . admin_throttle_dir());
        return null;
    }
    flock($gfp, LOCK_EX);
    flock($ifp, LOCK_EX);
    $g = admin_throttle_decode(stream_get_contents($gfp));
    $i = admin_throttle_decode(stream_get_contents($ifp));
    $res = $cb($i, $g, time());
    foreach ([[$gfp, $g], [$ifp, $i]] as $pair) {
        ftruncate($pair[0], 0);
        rewind($pair[0]);
        fwrite($pair[0], json_encode($pair[1]));
        fflush($pair[0]);
    }
    flock($ifp, LOCK_UN); fclose($ifp);
    flock($gfp, LOCK_UN); fclose($gfp);
    return $res;
}

/** Renvoie ['blocked' => bool, 'remaining' => secondes restantes de blocage, 'global' => bool]. */
function admin_login_throttled() {
    $now = time();
    $g = admin_throttle_read_file(admin_throttle_global_file());
    if (!empty($g['locked_until']) && $g['locked_until'] > $now && !admin_device_trusted()) {
        return ['blocked' => true, 'remaining' => $g['locked_until'] - $now, 'global' => true];
    }
    $d = admin_throttle_read();
    if (!empty($d['locked_until']) && $d['locked_until'] > $now) {
        return ['blocked' => true, 'remaining' => $d['locked_until'] - $now, 'global' => false];
    }
    return ['blocked' => false, 'remaining' => 0, 'global' => false];
}

/**
 * Compte la tentative AVANT la vérification du mot de passe (atomique) et pose les
 * verrous dès que les seuils sont atteints. Même format que admin_login_throttled() :
 * 'blocked' => true = ne PAS vérifier le mot de passe.
 */
function admin_throttle_begin_attempt() {
    // Appareil de confiance : la limite GLOBALE ne le bloque pas (essai quand même compté).
    $trusted = admin_device_trusted();
    $r = admin_throttle_locked(function (&$i, &$g, $now) use ($trusted) {
        if (!$trusted && !empty($g['locked_until']) && $g['locked_until'] > $now) {
            return ['blocked' => true, 'remaining' => $g['locked_until'] - $now, 'global' => true];
        }
        if (!empty($i['locked_until']) && $i['locked_until'] > $now) {
            return ['blocked' => true, 'remaining' => $i['locked_until'] - $now, 'global' => false];
        }
        // Réinitialise un compteur si sa fenêtre est expirée, puis compte l'essai.
        if (empty($i['first']) || ($now - $i['first']) > ADMIN_WINDOW_SECONDS) { $i['first'] = $now; $i['count'] = 0; }
        if (empty($g['first']) || ($now - $g['first']) > ADMIN_WINDOW_SECONDS) { $g['first'] = $now; $g['count'] = 0; }
        $i['count']++;
        $g['count']++;
        if ($i['count'] >= ADMIN_MAX_ATTEMPTS) $i['locked_until'] = $now + ADMIN_LOCK_SECONDS;
        if ($g['count'] >= ADMIN_GLOBAL_MAX_ATTEMPTS) $g['locked_until'] = $now + ADMIN_GLOBAL_LOCK_SECONDS;
        return ['blocked' => false, 'remaining' => 0, 'global' => false];
    });
    return $r !== null ? $r : ['blocked' => true, 'remaining' => 60, 'global' => false];
}

/**
 * Connexion réussie : efface le compteur de l'IP ; l'essai réussi n'est pas compté dans
 * le global (et lève le verrou global s'il l'avait lui-même déclenché).
 */
function admin_throttle_success() {
    admin_throttle_locked(function (&$i, &$g, $now) {
        $i = ['count' => 0, 'first' => 0, 'locked_until' => 0];
        if ($g['count'] > 0) $g['count']--;
        if ($g['count'] < ADMIN_GLOBAL_MAX_ATTEMPTS) $g['locked_until'] = 0;
    });
}

/** Conservé pour compatibilité : l'essai est déjà compté par admin_throttle_begin_attempt(). */
function admin_throttle_register_failure() {
}

/** Efface le compteur (connexion réussie). */
function admin_throttle_clear() {
    admin_throttle_success();
}

// ---------------------------------------------------------------------------
//  Vérification des identifiants (avec migration des mots de passe en clair)
// ---------------------------------------------------------------------------

/**
 * Vérifie login+mot de passe contre la table stationl1.
 * Compatibilité : si le mot de passe est encore stocké en clair, on l'accepte une
 * dernière fois puis on le re-hache automatiquement (password_hash).
 * Renvoie true/false. Ne divulgue jamais de détail (anti-énumération).
 */
function admin_check_credentials($login, $pass) {
    global $DB_HOSTNAME, $DB_NAME, $DB_USERNAME, $DB_PASSWORD;
    try {
        $pdo = new PDO("mysql:host=$DB_HOSTNAME;dbname=$DB_NAME;charset=utf8", $DB_USERNAME, $DB_PASSWORD);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $stmt = $pdo->prepare("SELECT passconn FROM stationl1 WHERE loginconn = ?");
        $stmt->execute([$login]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('[auth] DB error: ' . $e->getMessage());
        return false;
    }
    if (!$user) {
        // Comparaison factice pour égaliser le temps de réponse (anti-timing/énumération).
        password_verify($pass, '$2y$10$usesomesillystringforsaltttttttttttttttttttttttttttttttu');
        return false;
    }

    $stored = (string) $user['passconn'];
    $isHash = (strncmp($stored, '$2y$', 4) === 0 || strncmp($stored, '$2a$', 4) === 0
               || strncmp($stored, '$argon2', 7) === 0);

    if ($isHash) {
        return password_verify($pass, $stored);
    }

    // Ancien format en clair : comparaison à temps constant puis re-hachage.
    if (hash_equals($stored, (string) $pass)) {
        try {
            $newHash = password_hash($pass, PASSWORD_DEFAULT);
            $upd = $pdo->prepare("UPDATE stationl1 SET passconn = ? WHERE loginconn = ?");
            $upd->execute([$newHash, $login]);
        } catch (PDOException $e) {
            error_log('[auth] rehash failed: ' . $e->getMessage());
        }
        return true;
    }
    return false;
}

// ---------------------------------------------------------------------------
//  Flux de connexion / déconnexion
// ---------------------------------------------------------------------------

function admin_is_logged_in() {
    return isset($_SESSION['is_logged_in']) && $_SESSION['is_logged_in'] === true;
}

function admin_logout() {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

/**
 * Gère les POST 'login' et 'logout'. À appeler juste après require_once 'auth.php'.
 * Renvoie un message d'erreur de connexion (string) ou null.
 * $redirectAfterLogin : URL vers laquelle rediriger après une connexion réussie
 * (pour éviter le renvoi du POST). null = pas de redirection.
 */
function admin_handle_auth($redirectAfterLogin = null, $redirectAfterLogout = null) {
    // Déconnexion (protégée par CSRF).
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['logout'])) {
        admin_require_csrf();
        admin_logout();
        $dest = $redirectAfterLogout ?: (basename($_SERVER['SCRIPT_NAME']));
        header('Location: ' . $dest);
        exit();
    }

    // Connexion.
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login'])) {
        admin_require_csrf();
        // Tentative comptée AVANT password_verify, de façon atomique (requêtes parallèles).
        $throttle = admin_throttle_begin_attempt();
        if ($throttle['blocked']) {
            return ($throttle['global']
                ? "Trop de tentatives de connexion sur le site. Connexion bloquée pendant environ "
                : "Trop de tentatives. Réessayez dans environ ")
                . ceil($throttle['remaining'] / 60) . " minute(s).";
        }
        $login = isset($_POST['identifiant']) ? (string) $_POST['identifiant'] : '';
        $pass  = isset($_POST['mot_de_passe']) ? (string) $_POST['mot_de_passe'] : '';
        if (admin_check_credentials($login, $pass)) {
            admin_throttle_success();
            admin_device_remember();              // appareil de confiance (exception limite globale)
            session_regenerate_id(true);          // anti-fixation de session
            $_SESSION['is_logged_in'] = true;
            if ($redirectAfterLogin !== null) {
                header('Location: ' . $redirectAfterLogin);
                exit();
            }
            return null;
        }
        return "Identifiant ou mot de passe incorrect.";
    }
    return null;
}

// ---------------------------------------------------------------------------
//  CSRF
// ---------------------------------------------------------------------------

function csrf_token() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = function_exists('random_bytes')
            ? bin2hex(random_bytes(32))
            : bin2hex(openssl_random_pseudo_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/** Champ caché à insérer dans chaque formulaire. */
function csrf_input() {
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}

/** Vérifie le jeton pour la requête POST courante. */
function csrf_check() {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') return true;
    $sent = isset($_POST['csrf_token']) ? (string) $_POST['csrf_token'] : '';
    return !empty($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $sent);
}

/** Coupe la requête si le jeton CSRF est absent/invalide. */
function admin_require_csrf() {
    if (!csrf_check()) {
        http_response_code(403);
        exit('Requête invalide (jeton CSRF manquant ou incorrect). Rechargez la page et réessayez.');
    }
}
