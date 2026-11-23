<?php

header('Content-Type: application/json');
// Même durée de vie de session que index.php / game.php : sinon le ramasse-miettes déclenché
// ici (défaut 1440 s) peut supprimer la session d'un hôte resté inactif (longue explication).
ini_set('session.gc_maxlifetime', 31536000);
session_start();
require_once 'conf.php';
require_once __DIR__ . '/access.php';
// Accès par clé (access.php) : une clé doit avoir été validée dans cette session.
// Pas de revérification "live" ici : un questionnaire déjà commencé peut être terminé.
if (empty($_SESSION['access_key'])) {
	echo "Erreur : accès non autorisé (clé d'accès requise).";
	exit();
}
// Rejeu sûr après une réponse perdue (coupure réseau) : le client envoie « expect » = numéro
// de la question qu'il affiche. Si le serveur a DÉJÀ avancé au-delà, on renvoie la question
// courante (même format) sans réenregistrer la réponse ni ré-incrémenter LastQuestion
// (sinon une question serait sautée). Sans « expect » : comportement historique inchangé.
$uq_expect = (isset($_POST['expect']) && ctype_digit((string)$_POST['expect'])) ? (int)$_POST['expect'] : null;

/** Réponse « question suivante » (format __ : voir indices ci-dessous) pour LastQuestion courant. */
function uq_next_payload() {
	$L = $_SESSION["LastQuestion"];
	$p = explode("__",$_SESSION["QuestionToUse"])[$L]; //0
	$p .= "__". explode("__",$_SESSION["Rep1"])[$L]; //1
	$p .= "__". explode("__",$_SESSION["Rep2"])[$L]; //2
	$p .= "__". explode("__",$_SESSION["Rep3"])[$L]; //3
	$p .= "__". explode("__",$_SESSION["Rep4"])[$L]; //4
	$p .= "__". explode("__",$_SESSION["Rep5"])[$L]; //5
	$p  .= "__" . $L; //6
	$p  .= "__" . explode("__",$_SESSION["answer"])[$L - 1]; //7
	$p  .= "__" . explode("__",$_SESSION["qtype"])[$L]; //8
	$p  .= "__" . explode("__",$_SESSION["qtype"])[$L - 1]; //9
	$p  .= "__" . explode("__",$_SESSION["IdInUse"])[$L]; //10
	// explication de la question à laquelle on vient de répondre (placée en dernier : peut contenir des espaces)
	$p  .= "__" . (isset($_SESSION["expliqs"]) ? explode("__",$_SESSION["expliqs"])[$L - 1] : ""); //11
	return $p;
}

/**
 * Valide la réponse postée (« choise ») pour la question n° $L selon son type ; renvoie la
 * valeur à enregistrer, ou null si elle est invalide. Formats produits par index.php :
 *   - qcm / echelle : numéro du bouton cliqué (1..5, seulement une réponse non vide de CETTE
 *     question) ou -1 (bouton « passer » / Mode Jeu, l'hôte avance sans répondre) ;
 *   - lien / mct : "<id>" puis des paires "&&Q@<ligne>|R@<n>" (localStorage lastationlienvar).
 * Aucun séparateur « __ » / « || » ne peut passer : une réponse ne peut pas en fabriquer d'autres.
 */
function uq_valid_choice($raw, $L) {
	if (!is_string($raw) || $L < 1) return null;
	$types = explode("__", $_SESSION["qtype"]);
	$ids = explode("__", $_SESSION["IdInUse"]);
	$type = isset($types[$L]) ? $types[$L] : '';
	$qid = isset($ids[$L]) ? (string)$ids[$L] : '';
	if (!ctype_digit($qid)) return null;
	if ($type === 'lien' || $type === 'mct') {
		if (!preg_match('/^\d{1,10}((?:&&Q@\d{1,3}\|R@\d{1,3}){0,50})$/', $raw, $m)) return null;
		// L'id en tête est toujours celui de la question courante (jamais celui envoyé).
		return $qid . $m[1];
	}
	if ($type === 'qcm' || $type === 'echelle') {
		if ($raw === '-1') return '-1';
		if (!preg_match('/^[1-5]$/', $raw)) return null;
		$reps = explode("__", (string)$_SESSION["Rep" . $raw]);
		$opt = isset($reps[$L]) ? $reps[$L] : null;
		if ($opt === null || $opt === 'null' || trim($opt) === '') return null;
		return $raw;
	}
	return null;
}

if(isset($_SESSION["finish"]))
if($_SESSION["finish"] == 1)
{
	// Rejeu de la requête de la DERNIÈRE question (réponse « fin » perdue) : même charge utile
	// que la branche « fin » (bonne réponse / type / explication de la dernière question).
	$fq = isset($_SESSION["LastQuestion"]) ? (int)$_SESSION["LastQuestion"] - 1 : -1;
	if ($uq_expect !== null && $fq >= 1 && $uq_expect === $fq && isset($_SESSION["answer"], $_SESSION["qtype"])) {
		$fa = explode("__",$_SESSION["answer"]);
		$ft = explode("__",$_SESSION["qtype"]);
		$fe = isset($_SESSION["expliqs"]) ? explode("__",$_SESSION["expliqs"]) : array();
		echo "fin__" . (isset($fa[$fq]) ? $fa[$fq] : "") . "__" . (isset($ft[$fq]) ? $ft[$fq] : "") . "__" . (isset($fe[$fq]) ? $fe[$fq] : "");
		exit();
	}
	echo "fin";
	exit();
}
if (isset($_SESSION['QuestionToUse'])) {
if (isset($_SESSION['start'])) {
	$uq_L = isset($_SESSION["LastQuestion"]) ? (int)$_SESSION["LastQuestion"] : 0;
	if ($uq_expect !== null && $uq_expect < $uq_L && $uq_L >= 2 && $uq_L <= (int)$_SESSION["TotalQuestions"]
		&& isset(explode("__",$_SESSION["QuestionToUse"])[$uq_L])) {
		// Déjà avancé (requête précédente traitée, réponse perdue) : on renvoie la question courante.
		$prochaineQ = uq_next_payload();
	} else {
	// Client en avance sur le serveur (onglet périmé d'un autre module, requête forgée) :
	// on refuse, rien n'est enregistré ni avancé.
	if ($uq_expect !== null && $uq_expect > $uq_L) {
		http_response_code(400);
		echo "Erreur : question inattendue.";
		exit();
	}
	if ($_SERVER["REQUEST_METHOD"] == "POST") {
		if(isset($_POST['choise']))
		{
		// Liste blanche selon le type de la question COURANTE (jamais une autre question) :
		// une réponse invalide est refusée (HTTP 400), rien n'est enregistré ni avancé.
		$uq_choice = uq_valid_choice($_POST['choise'], (int)$_SESSION["LastQuestion"]);
		if ($uq_choice === null) {
			http_response_code(400);
			echo "Erreur : réponse invalide.";
			exit();
		}
		if(isset($_SESSION['reponses']))
		{
			if(explode("__",$_SESSION["qtype"])[$_SESSION["LastQuestion"]] == "lien" || explode("__",$_SESSION["qtype"])[$_SESSION["LastQuestion"]] == "mct"){
			$_SESSION['reponses'] .= "__Q@".htmlspecialchars($uq_choice);
			}
			else
			$_SESSION['reponses'] .= "__Q@".explode("__", $_SESSION["IdInUse"])[$_SESSION["LastQuestion"]]."||R@".htmlspecialchars($uq_choice);
		}
		else
		{
			$_SESSION['reponses']  = "Q@".explode("__", $_SESSION["IdInUse"])[$_SESSION["LastQuestion"]]."||R@".htmlspecialchars($uq_choice);
		}
		}
	}
	if($_SESSION["LastQuestion"] < $_SESSION["TotalQuestions"]){
		if(isset(explode("__",$_SESSION["QuestionToUse"])[$_SESSION["LastQuestion"]]))
	{
			$_SESSION["LastQuestion"] += 1;

	$prochaineQ = uq_next_payload(); // indices 0..11 (cf. uq_next_payload)

	}
		else
	{
		echo "Erreur code 1 lors de la sélection de la question, veuillez contacter 'La station', id de la question est " . $ids = explode("__", $_SESSION["IdInUse"])[$_SESSION["LastQuestion"]];
		exit();
	}
	}
	else
	{
		$prochaineQ = "fin";
		$prochaineQ  .= "__" . explode("__",$_SESSION["answer"])[$_SESSION["LastQuestion"]]; //1
		$prochaineQ  .= "__" . explode("__",$_SESSION["qtype"])[$_SESSION["LastQuestion"]]; //2 type de la dernière question
		// explication de la dernière question (placée en dernier : peut contenir des espaces)
		$prochaineQ  .= "__" . (isset($_SESSION["expliqs"]) ? explode("__",$_SESSION["expliqs"])[$_SESSION["LastQuestion"]] : ""); //3
// RGPD (art. 9) : RIEN n'est écrit en base ici. Les réponses restent en session et ne sont
// enregistrées dans GSDatabaseR qu'à la validation du formulaire final AVEC consentement
// (index.php, POST acc + consent_rgpd). Sans consentement, rien n'est jamais stocké.
// Mode Jeu (Kahoot) : aucune écriture en base, aucun e-mail (classement côté game.php).
if (empty($_SESSION['game_mode'])) {
	$_SESSION["pending_store"] = 1;
}
	$_SESSION["LastQuestion"] += 1;
	$_SESSION["finish"] = 1;
	}
	} // fin du traitement normal (hors rejeu)
}
	else
	{
		echo "Erreur code 2 lors de la sélection de la question, veuillez contacter 'La station', id de la question est " . $ids = explode("__", $_SESSION["IdInUse"])[$_SESSION["LastQuestion"]];
		exit();
	}
}
	else
	{
		echo "Erreur code 3 lors de la sélection de la question, veuillez contacter 'La station', id de la question est " . $ids = explode("__", $_SESSION["IdInUse"])[$_SESSION["LastQuestion"]];
		exit();
	}
echo $prochaineQ;
?>
