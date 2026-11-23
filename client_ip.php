<?php
/**
 * IP réelle du client derrière le reverse-proxy Docker.
 *
 * REMOTE_ADDR vaut l'IP de la passerelle Docker (ex. 172.18.0.1) quand un proxy
 * est devant le conteneur.
 *
 * Variable d'environnement TRUSTED_PROXIES (liste séparée par des virgules d'IP ou de
 * CIDR, ex. "172.18.0.1" ou "172.16.0.0/12,10.0.0.0/8") :
 *   - définie : X-Forwarded-For / X-Real-IP ne sont lus QUE si REMOTE_ADDR est dans
 *     cette liste. Dans X-Forwarded-For on remonte depuis la droite en sautant nos
 *     propres proxys : la première IP non fiable est celle du client.
 *   - absente : comportement historique (en-têtes lus si REMOTE_ADDR est privée/locale,
 *     dernière IP publique de X-Forwarded-For). Le limiteur admin l'utilise aussi ; un
 *     en-tête forgé peut alors contourner le compteur par IP, mais pas la limite globale
 *     (auth.php). Définir TRUSTED_PROXIES en production pour un compteur par IP fiable.
 */
if (!function_exists('client_ip')) {
    function client_ip_is_public($ip) {
        return filter_var($ip, FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /** Liste TRUSTED_PROXIES (tableau de chaînes) ou null si la variable n'est pas définie. */
    function client_ip_trusted_proxies() {
        $env = getenv('TRUSTED_PROXIES');
        if ($env === false || trim($env) === '') return null;
        return array_values(array_filter(array_map('trim', explode(',', $env)), 'strlen'));
    }

    /** $ip appartient-elle à $cidr (IP seule ou "réseau/préfixe", IPv4 ou IPv6) ? */
    function client_ip_in_cidr($ip, $cidr) {
        $parts = explode('/', $cidr, 2);
        $a = @inet_pton($ip);
        $b = @inet_pton($parts[0]);
        if ($a === false || $b === false || strlen($a) !== strlen($b)) return false;
        $bits = isset($parts[1]) ? (int)$parts[1] : strlen($a) * 8;
        if ($bits < 0 || $bits > strlen($a) * 8) return false;
        $bytes = intdiv($bits, 8);
        if ($bytes > 0 && substr($a, 0, $bytes) !== substr($b, 0, $bytes)) return false;
        $rest = $bits % 8;
        if ($rest === 0) return true;
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return (ord($a[$bytes]) & $mask) === (ord($b[$bytes]) & $mask);
    }

    function client_ip_is_trusted($ip, $proxies) {
        foreach ($proxies as $p) {
            if (client_ip_in_cidr($ip, $p)) return true;
        }
        return false;
    }

    /**
     * La requête vient-elle de notre reverse-proxy (en-têtes X-Forwarded-* recevables) ?
     * TRUSTED_PROXIES définie : REMOTE_ADDR doit y figurer ; sinon : REMOTE_ADDR privée/locale.
     */
    function client_ip_from_proxy() {
        $remote = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
        if ($remote === '') return false;
        $proxies = client_ip_trusted_proxies();
        if ($proxies !== null) return client_ip_is_trusted($remote, $proxies);
        return !client_ip_is_public($remote);
    }

    function client_ip() {
        $remote = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
        $proxies = client_ip_trusted_proxies();
        if ($proxies !== null) {
            if ($remote === '' || !client_ip_is_trusted($remote, $proxies)) {
                return $remote !== '' ? $remote : 'unknown';
            }
            // Ici REMOTE_ADDR est un proxy de confiance (sinon retour plus haut).
            if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
                $list = array_reverse(array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])));
                $last = $remote;
                foreach ($list as $ip) {
                    if (filter_var($ip, FILTER_VALIDATE_IP) === false) break; // entrée illisible : on s'arrête
                    if (!client_ip_is_trusted($ip, $proxies)) return $ip;
                    $last = $ip;
                }
                // Chaîne entièrement de confiance ou illisible : dernière IP sûre, jamais
                // X-Real-IP (qui pourrait venir du client si le proxy ne l'écrase pas).
                return $last;
            }
            // Pas de X-Forwarded-For : X-Real-IP posé par le proxy de confiance (REMOTE_ADDR vérifié).
            if (!empty($_SERVER['HTTP_X_REAL_IP']) && filter_var(trim($_SERVER['HTTP_X_REAL_IP']), FILTER_VALIDATE_IP)) {
                return trim($_SERVER['HTTP_X_REAL_IP']);
            }
            return $remote;
        }
        // Comportement historique (TRUSTED_PROXIES absente).
        if ($remote === '' || client_ip_is_public($remote)) {
            return $remote !== '' ? $remote : 'unknown';
        }
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $list = array_reverse(array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])));
            foreach ($list as $ip) {
                if (client_ip_is_public($ip)) { return $ip; }
            }
        }
        if (!empty($_SERVER['HTTP_X_REAL_IP']) && client_ip_is_public(trim($_SERVER['HTTP_X_REAL_IP']))) {
            return trim($_SERVER['HTTP_X_REAL_IP']);
        }
        return $remote;
    }

    /** Clé de limitation : IPv4 telle quelle, IPv6 regroupée par /64 (un client = un /64). */
    function client_ip_bucket($ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $bin = inet_pton($ip);
            // IPv4 encapsulée (::ffff:a.b.c.d) : on garde l'adresse complète.
            if (substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") return inet_ntop($bin);
            return inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8)) . '/64';
        }
        return $ip;
    }

    /**
     * Connexion HTTPS ? HTTPS direct, ou X-Forwarded-Proto: https posé par notre proxy
     * (seulement si la requête vient du proxy, voir client_ip_from_proxy()).
     */
    function request_is_https() {
        if (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off') return true;
        return isset($_SERVER['HTTP_X_FORWARDED_PROTO'])
            && strtolower(trim(explode(',', $_SERVER['HTTP_X_FORWARDED_PROTO'])[0])) === 'https'
            && client_ip_from_proxy();
    }

    /**
     * À appeler juste avant session_start() : cookie de session HttpOnly, SameSite ($samesite),
     * Secure en HTTPS (request_is_https), et mode strict (identifiant de session inconnu refusé :
     * pas de fixation de session). Sans effet si la session est déjà démarrée.
     */
    function app_session_cookie_params($samesite = 'Lax') {
        if (session_status() === PHP_SESSION_ACTIVE) return;
        ini_set('session.use_strict_mode', '1');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'httponly' => true,
            'secure'   => request_is_https(),
            'samesite' => $samesite,
        ]);
    }
}
