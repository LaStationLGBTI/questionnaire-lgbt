<?php
header('Content-Type: application/json');
// Même durée de vie de session que index.php / game.php (le GC par défaut, 1440 s, pouvait
// supprimer la session d'un hôte du Mode Jeu resté inactif).
ini_set('session.gc_maxlifetime', 31536000);
session_start();
// Accès par clé (access.php) : une clé doit avoir été validée dans cette session.
// Pas de revérification "live" ici : un questionnaire déjà commencé peut être terminé.
if (empty($_SESSION['access_key'])) {
	echo "Erreur : accès non autorisé (clé d'accès requise).";
	exit();
}
// Changement de langue juste apres une reponse (popup + Continuer a l'ecran) : index.php
// demande « review=N » pour reafficher la question N DEJA repondue, sans rien ecrire ni
// avancer. Format : [0..5] question/reponses, [6] N, [7] qtype, [8] id, [9] bonne reponse,
// [10] 1 si c'etait la derniere question, [11] explication (en dernier, peut contenir des espaces).
require_once __DIR__ . '/i18n.php';
$sq_review = (isset($_POST['review']) && ctype_digit((string)$_POST['review'])) ? (int)$_POST['review'] : 0;
if ($sq_review > 0 && i18n_review_ok($sq_review)) {
	$p = explode("__",$_SESSION["QuestionToUse"])[$sq_review];
	foreach (["Rep1","Rep2","Rep3","Rep4","Rep5"] as $rk) {
		$rv = explode("__",$_SESSION[$rk]);
		$p .= "__" . (isset($rv[$sq_review]) ? $rv[$sq_review] : "");
	}
	$sa = explode("__",$_SESSION["answer"]);
	$se = isset($_SESSION["expliqs"]) ? explode("__",$_SESSION["expliqs"]) : array();
	$p .= "__" . $sq_review;
	$p .= "__" . explode("__",$_SESSION["qtype"])[$sq_review];
	$p .= "__" . explode("__",$_SESSION["IdInUse"])[$sq_review];
	$p .= "__" . (isset($sa[$sq_review]) ? $sa[$sq_review] : "");
	$p .= "__" . (!empty($_SESSION["finish"]) ? "1" : "0");
	$p .= "__" . (isset($se[$sq_review]) ? $se[$sq_review] : "");
	echo $p;
	exit();
}
if(isset($_SESSION["finish"]))
if($_SESSION["finish"] == 1)
{
	echo "fin";
	exit();
}

if (isset($_SESSION['QuestionToUse'])) {
if (isset($_SESSION['start'])) {
	if($_SESSION["LastQuestion"] - 1 < $_SESSION["TotalQuestions"]){
		if(isset(explode("__",$_SESSION["QuestionToUse"])[$_SESSION["LastQuestion"]]))
	{
	$prochaineQ = explode("__",$_SESSION["QuestionToUse"])[$_SESSION["LastQuestion"]]; //0
	$prochaineQ .= "__". explode("__",$_SESSION["Rep1"])[$_SESSION["LastQuestion"]]; //1
	$prochaineQ .= "__". explode("__",$_SESSION["Rep2"])[$_SESSION["LastQuestion"]]; //2
	$prochaineQ .= "__". explode("__",$_SESSION["Rep3"])[$_SESSION["LastQuestion"]]; //3
	$prochaineQ .= "__". explode("__",$_SESSION["Rep4"])[$_SESSION["LastQuestion"]]; //4
	$prochaineQ .= "__". explode("__",$_SESSION["Rep5"])[$_SESSION["LastQuestion"]]; //5
	$prochaineQ  .= "__" . $_SESSION["LastQuestion"]; //6
	$prochaineQ  .= "__" . explode("__",$_SESSION["qtype"])[$_SESSION["LastQuestion"]]; //7
	$prochaineQ  .= "__" . explode("__",$_SESSION["IdInUse"])[$_SESSION["LastQuestion"]]; //8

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
		$_SESSION["finish"] = 1;
	}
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
