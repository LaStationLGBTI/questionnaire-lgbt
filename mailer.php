<?php
// Helper d'envoi des résultats par e-mail via PHPMailer + SMTP.
// Ne lève jamais d'exception vers l'appelant : renvoie true si parti, false sinon.

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/vendor/phpmailer/src/Exception.php';
require_once __DIR__ . '/vendor/phpmailer/src/PHPMailer.php';
require_once __DIR__ . '/vendor/phpmailer/src/SMTP.php';

function send_results_email($to, $subject, $htmlBody) {
    global $SMTP_HOST, $SMTP_PORT, $SMTP_SECURE, $SMTP_USER, $SMTP_PASS, $SMTP_FROM, $SMTP_FROM_NAME;

    // --- Diagnostic : seuls SMTP_HOST et le destinataire sont obligatoires ---
    // SMTP_USER / SMTP_PASS sont facultatifs : un relais sur le reseau local
    // accepte le courrier sans authentification (cf. config admin).
    $missing = array();
    if (empty($SMTP_HOST)) { $missing[] = 'SMTP_HOST vide'; }
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) { $missing[] = 'adresse destinataire invalide'; } // jamais l'adresse dans les logs
    if (!empty($missing)) {
        $reason = 'Envoi annule : ' . implode(', ', $missing);
        $GLOBALS['mail_last_error'] = $reason;
        error_log('[mail] ' . $reason);
        return false;
    }
    // Authentification seulement si un identifiant est fourni
    $useAuth = !empty($SMTP_USER);
    // On masque le login pour ne pas l'exposer dans les logs : ab***@domaine.eu
    $userMasked = $useAuth ? $SMTP_USER : '(sans auth)';
    if ($useAuth && strpos($SMTP_USER, '@') !== false) {
        list($u, $d) = explode('@', $SMTP_USER, 2);
        $userMasked = substr($u, 0, 2) . '***@' . $d;
    }
    error_log("[mail] Config OK (host=$SMTP_HOST, port=$SMTP_PORT, secure=$SMTP_SECURE, user=$userMasked) -> tentative d'envoi");

    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        // Production : aucune trace SMTP (elle contiendrait le destinataire et tout le message
        // de resultats). Diagnostic seulement avec MAIL_DEBUG=1 cote serveur, et alors
        // uniquement dans les logs du conteneur (jamais dans la reponse HTTP).
        if (getenv('MAIL_DEBUG') === '1') {
            $mail->SMTPDebug   = 2; // SMTP::DEBUG_SERVER
            $mail->Debugoutput = function ($str, $level) {
                error_log('[mail][smtp] ' . trim($str));
            };
        } else {
            $mail->SMTPDebug   = 0;
        }
        $mail->Host       = $SMTP_HOST;
        $mail->SMTPAuth   = $useAuth;
        if ($useAuth) {
            $mail->Username = $SMTP_USER;
            $mail->Password = $SMTP_PASS;
        }
        // Chiffrement : 'ssl' -> SMTPS, 'tls' -> STARTTLS, 'none'/'' -> aucun (relais local)
        $secure = strtolower((string) $SMTP_SECURE);
        if ($secure === 'ssl') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        } elseif ($secure === 'tls') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        } else {
            // Pas de chiffrement (ex: relais local en clair sur le port 25)
            $mail->SMTPSecure  = false;
            $mail->SMTPAutoTLS = false;
        }
        $mail->Port       = (int) $SMTP_PORT;
        $mail->CharSet    = 'UTF-8';

        $mail->setFrom($SMTP_FROM, $SMTP_FROM_NAME);
        $mail->addAddress($to);

        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $htmlBody;
        // Version texte : on retire d'abord le bloc <style> pour ne pas le voir en clair
        $plain = preg_replace('#<style.*?</style>#is', '', $htmlBody);
        $mail->AltBody = trim(preg_replace('/[ \t]+/', ' ', strip_tags($plain)));

        $mail->send();
        return true;
    } catch (Exception $e) {
        $GLOBALS['mail_last_error'] = $mail->ErrorInfo;
        // ErrorInfo peut citer le destinataire refuse : on masque les adresses e-mail.
        error_log('Envoi e-mail resultats echoue: ' . preg_replace('/[^\s<>()\'":,;]+@[^\s<>()\'":,;]+/', '***@***', $mail->ErrorInfo));
        return false;
    }
}
