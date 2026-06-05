<?php
// Gestion des partages avec lien masqué unique par joueur
require_once __DIR__ . '/../security.php';
require_once __DIR__ . '/../db.php';

header('Content-Type: application/json');

$action = $_GET['action'] ?? ($_POST['action'] ?? (json_decode(file_get_contents('php://input'),true)['action'] ?? ''));

$pdo = getPDO();

// Générer ou récupérer le lien de partage du joueur
if ($action === 'get_link') {
    require_login();
    $uid = $_SESSION['user_id'];
    $row = $pdo->prepare("SELECT token FROM partages WHERE user_id=?");
    $row->execute([$uid]); $row=$row->fetch();
    if (!$row) {
        $token = bin2hex(random_bytes(16));
        $pdo->prepare("INSERT INTO partages (user_id,token) VALUES (?,?)")->execute([$uid,$token]);
    } else {
        $token = $row['token'];
    }
    $link = (isset($_SERVER['HTTPS'])?'https':'http').'://'.$_SERVER['HTTP_HOST'].'/ref/'.$token;
    echo json_encode(['ok'=>true,'link'=>$link,'token'=>$token]);
    exit;
}

// Redirection lien de parrainage → accueil + cookie pour tracker
if ($action === 'track' || isset($_GET['ref'])) {
    $token = clean($_GET['ref'] ?? '');
    if ($token) {
        setcookie('ref_token', $token, time()+86400*30, '/', '', true, true);
    }
    header('Location: /index.php'); exit;
}

// Valider un partage (appelé quand quelqu'un visite via le lien)
if ($action === 'valider_partage') {
    require_login();
    csrf_check();
    $token = clean($_POST['token'] ?? '');
    if (!$token) { echo json_encode(['error'=>'Token manquant']); exit; }
    $parrain = $pdo->prepare("SELECT user_id FROM partages WHERE token=?");
    $parrain->execute([$token]); $parrain=$parrain->fetch();
    if (!$parrain || $parrain['user_id'] == $_SESSION['user_id']) {
        echo json_encode(['ok'=>false]); exit;
    }
    $uid_parrain = $parrain['user_id'];
    // Incrémenter missions partage du parrain
    $ms=$pdo->prepare("SELECT id,cible,recompense_coins FROM missions WHERE type='partage' AND active=1");
    $ms->execute();
    foreach($ms->fetchAll() as $m){
        $mj=$pdo->prepare("SELECT id,progression,completee FROM missions_joueurs WHERE user_id=? AND mission_id=?");
        $mj->execute([$uid_parrain,$m['id']]); $row=$mj->fetch();
        if(!$row){
            $pdo->prepare("INSERT INTO missions_joueurs (user_id,mission_id,progression) VALUES (?,?,1)")->execute([$uid_parrain,$m['id']]);
        } elseif(!$row['completee']){
            $np=$row['progression']+1;
            $done=($np>=$m['cible'])?1:0;
            $pdo->prepare("UPDATE missions_joueurs SET progression=?,completee=?,completee_at=? WHERE id=?")
                ->execute([$np,$done,$done?date('Y-m-d H:i:s'):null,$row['id']]);
            if($done){
                $pdo->prepare("UPDATE utilisateurs SET coins_virtuels=coins_virtuels+? WHERE id=?")->execute([$m['recompense_coins'],$uid_parrain]);
                $pdo->prepare("INSERT INTO transactions (user_id,type,montant,monnaie,description) VALUES (?,?,?,?,?)")->execute([$uid_parrain,'mission',$m['recompense_coins'],'virtuel','Mission partage complétée']);
            }
        }
    }
    echo json_encode(['ok'=>true]);
    exit;
}

echo json_encode(['error'=>'Action inconnue']);
