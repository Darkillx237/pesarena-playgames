<?php
require_once __DIR__ . '/../security.php';
require_once __DIR__ . '/../db.php';
header('Content-Type: application/json');
csrf_check();
$input  = json_decode(file_get_contents('php://input'), true) ?? [];
$action = $input['action'] ?? '';
$pdo    = getPDO();
function jout($d){ echo json_encode($d); exit; }

switch ($action) {

  case 'entrer_jeu':
    // Prélève les coins/FCFA à l'entrée du jeu
    require_login();
    $uid    = $_SESSION['user_id'];
    $jeu_id = intval($input['jeu_id'] ?? 0);
    $jeu    = $pdo->prepare("SELECT * FROM jeux WHERE id=? AND visible=1");
    $jeu->execute([$jeu_id]); $jeu=$jeu->fetch();
    if (!$jeu) jout(['error'=>'Jeu introuvable']);
    $user = $pdo->prepare("SELECT * FROM utilisateurs WHERE id=?");
    $user->execute([$uid]); $user=$user->fetch();

    if ($user['type'] === 'premium' && $jeu['prix_entree_reel'] > 0) {
      // Premium : prélèvement solde réel
      if ($user['solde_reel'] < $jeu['prix_entree_reel'])
        jout(['error'=>'Solde insuffisant ('.$jeu['prix_entree_reel'].' FCFA requis)']);
      $pdo->prepare("UPDATE utilisateurs SET solde_reel=solde_reel-? WHERE id=?")->execute([$jeu['prix_entree_reel'],$uid]);
      $pdo->prepare("INSERT INTO entrees_jeux (user_id,jeu_id,montant,monnaie) VALUES (?,?,?,?)")->execute([$uid,$jeu_id,$jeu['prix_entree_reel'],'reel']);
      $pdo->prepare("INSERT INTO transactions (user_id,type,montant,monnaie,description) VALUES (?,?,?,?,?)")->execute([$uid,'entree_jeu',$jeu['prix_entree_reel'],'reel','Entrée '.$jeu['nom']]);
      jout(['ok'=>true,'preleve'=>$jeu['prix_entree_reel'],'monnaie'=>'reel']);
    } else {
      // Gratuit ou premium sans prix réel : prélèvement coins
      $coins = $jeu['prix_entree_coins'] > 0 ? $jeu['prix_entree_coins'] : 10;
      if ($user['coins_journaliers_restants'] < $coins && $user['coins_virtuels'] < $coins)
        jout(['error'=>'Coins insuffisants. Accomplis des missions ou achète des coins !']);
      // Priorité coins journaliers
      if ($user['coins_journaliers_restants'] >= $coins) {
        $pdo->prepare("UPDATE utilisateurs SET coins_journaliers_restants=coins_journaliers_restants-? WHERE id=?")->execute([$coins,$uid]);
      } else {
        $pdo->prepare("UPDATE utilisateurs SET coins_virtuels=coins_virtuels-? WHERE id=?")->execute([$coins,$uid]);
      }
      $pdo->prepare("INSERT INTO entrees_jeux (user_id,jeu_id,montant,monnaie) VALUES (?,?,?,?)")->execute([$uid,$jeu_id,$coins,'virtuel']);
      jout(['ok'=>true,'preleve'=>$coins,'monnaie'=>'virtuel']);
    }

  case 'toggle_like':
    require_login();
    $uid=$_SESSION['user_id'];
    $jeu_id=intval($input['jeu_id']??0);
    $check=$pdo->prepare("SELECT id FROM likes_jeux WHERE jeu_id=? AND user_id=?");
    $check->execute([$jeu_id,$uid]);
    if($check->fetch()){
      $pdo->prepare("DELETE FROM likes_jeux WHERE jeu_id=? AND user_id=?")->execute([$jeu_id,$uid]);
      $pdo->prepare("UPDATE jeux SET likes=GREATEST(0,likes-1) WHERE id=?")->execute([$jeu_id]);
    } else {
      $pdo->prepare("INSERT IGNORE INTO likes_jeux (jeu_id,user_id) VALUES (?,?)")->execute([$jeu_id,$uid]);
      $pdo->prepare("UPDATE jeux SET likes=likes+1 WHERE id=?")->execute([$jeu_id]);
    }
    $likes=$pdo->prepare("SELECT likes FROM jeux WHERE id=?");
    $likes->execute([$jeu_id]);
    jout(['likes'=>intval($likes->fetchColumn())]);

  case 'get_comments':
    $jeu_id=intval($input['jeu_id']??0);
    $stmt=$pdo->prepare("SELECT c.texte,c.created_at,u.pseudo FROM commentaires c JOIN utilisateurs u ON u.id=c.user_id WHERE c.jeu_id=? ORDER BY c.created_at DESC LIMIT 50");
    $stmt->execute([$jeu_id]);
    jout(['comments'=>$stmt->fetchAll()]);

  case 'add_comment':
    require_login();
    $uid=$_SESSION['user_id'];
    $jeu_id=intval($input['jeu_id']??0);
    $texte=clean($input['texte']??'');
    if(strlen($texte)<2) jout(['error'=>'Trop court']);
    if(strlen($texte)>500) jout(['error'=>'Trop long (max 500)']);
    $pdo->prepare("INSERT INTO commentaires (jeu_id,user_id,texte) VALUES (?,?,?)")->execute([$jeu_id,$_SESSION['user_id'],$texte]);
    jout(['ok'=>true]);

  case 'refund_entree':
    // Remboursement en cas d'égalité (mode normal uniquement)
    require_login();
    $uid    = $_SESSION['user_id'];
    $jeu_id = intval($input['jeu_id'] ?? 0);
    if (!$jeu_id) jout(['error' => 'Jeu invalide']);

    $jeu = $pdo->prepare("SELECT * FROM jeux WHERE id=? AND visible=1");
    $jeu->execute([$jeu_id]); $jeu = $jeu->fetch();
    if (!$jeu) jout(['error' => 'Jeu introuvable']);

    $user = $pdo->prepare("SELECT type FROM utilisateurs WHERE id=?");
    $user->execute([$uid]); $user = $user->fetch();

    if ($user['type'] === 'premium' && $jeu['prix_entree_reel'] > 0) {
      // Remboursement solde réel
      $montant = floatval($jeu['prix_entree_reel']);
      $pdo->prepare("UPDATE utilisateurs SET solde_reel=solde_reel+? WHERE id=?")->execute([$montant, $uid]);
      $pdo->prepare("INSERT INTO transactions (user_id,type,montant,monnaie,description) VALUES (?,?,?,?,?)")
          ->execute([$uid, 'remboursement', $montant, 'reel', 'Remboursement égalité — '.$jeu['nom']]);
      jout(['ok' => true, 'montant' => $montant, 'monnaie' => 'reel']);
    } else {
      // Remboursement coins
      $coins = $jeu['prix_entree_coins'] > 0 ? $jeu['prix_entree_coins'] : 10;
      $pdo->prepare("UPDATE utilisateurs SET coins_virtuels=coins_virtuels+? WHERE id=?")->execute([$coins, $uid]);
      $pdo->prepare("INSERT INTO transactions (user_id,type,montant,monnaie,description) VALUES (?,?,?,?,?)")
          ->execute([$uid, 'remboursement', $coins, 'virtuel', 'Remboursement égalité — '.$jeu['nom']]);
      jout(['ok' => true, 'montant' => $coins, 'monnaie' => 'virtuel']);
    }

  case 'submit_score':
    require_login();
    $uid=$_SESSION['user_id'];
    $jeu_id=intval($input['jeu_id']??0);
    $score=intval($input['score']??0);
    if($score<0||$score>9999999) jout(['error'=>'Score invalide']);
    // Enregistrer le score dans le compte
    $pdo->prepare("INSERT INTO scores (user_id,jeu_id,score) VALUES (?,?,?)")->execute([$uid,$jeu_id,$score]);

    // Si tournoi_id fourni ET joueur inscrit → mettre à jour le score du tournoi
    $tournoi_id = intval($input['tournoi_id'] ?? 0);
    if ($tournoi_id > 0) {
        // Vérifier que le joueur est bien inscrit ET tournoi actif
        $chk = $pdo->prepare("
            SELECT p.id, p.score FROM participations p
            JOIN tournois t ON t.id = p.tournoi_id
            WHERE p.tournoi_id=? AND p.user_id=?
            AND t.statut IN ('en_attente','en_cours') AND t.fin > NOW()
        ");
        $chk->execute([$tournoi_id, $uid]);
        $part = $chk->fetch();
        if ($part) {
            // Garder seulement le meilleur score (pas de régression)
            if ($score > intval($part['score'])) {
                $pdo->prepare("UPDATE participations SET score=? WHERE id=?")
                    ->execute([$score, $part['id']]);
            }
            jout(['ok'=>true,'score'=>$score,'tournoi_score'=>true]);
        }
    }
    // MAJ missions score
    $ms=$pdo->prepare("SELECT id,cible,recompense_coins FROM missions WHERE type='score' AND active=1");
    $ms->execute();
    foreach($ms->fetchAll() as $m){
      $mj=$pdo->prepare("SELECT id,progression,completee FROM missions_joueurs WHERE user_id=? AND mission_id=?");
      $mj->execute([$uid,$m['id']]); $row=$mj->fetch();
      if(!$row){
        $pdo->prepare("INSERT INTO missions_joueurs (user_id,mission_id,progression) VALUES (?,?,?)")->execute([$uid,$m['id'],$score]);
      } elseif(!$row['completee']){
        $np=max($row['progression'],$score);
        $done=($np>=$m['cible'])?1:0;
        $pdo->prepare("UPDATE missions_joueurs SET progression=?,completee=?,completee_at=? WHERE id=?")
            ->execute([$np,$done,$done?date('Y-m-d H:i:s'):null,$row['id']]);
        if($done){
          $pdo->prepare("UPDATE utilisateurs SET coins_virtuels=coins_virtuels+? WHERE id=?")->execute([$m['recompense_coins'],$uid]);
          $pdo->prepare("INSERT INTO transactions (user_id,type,montant,monnaie,description) VALUES (?,?,?,?,?)")->execute([$uid,'mission',$m['recompense_coins'],'virtuel','Mission score complétée']);
        }
      }
    }
    jout(['ok'=>true,'score'=>$score]);

  case 'leaderboard':
    $jeu_id=intval($input['jeu_id']??0);
    $stmt=$pdo->prepare("SELECT u.pseudo,MAX(s.score) AS best FROM scores s JOIN utilisateurs u ON u.id=s.user_id WHERE s.jeu_id=? GROUP BY s.user_id ORDER BY best DESC LIMIT 10");
    $stmt->execute([$jeu_id]);
    jout(['leaderboard'=>$stmt->fetchAll()]);

  case 'utiliser_bonus':
    require_login();
    $uid=$_SESSION['user_id'];
    $code=strtoupper(clean($input['code']??''));
    if(!$code) jout(['error'=>'Code vide']);
    $b=$pdo->prepare("SELECT * FROM bonus WHERE code=? AND active=1");
    $b->execute([$code]); $b=$b->fetch();
    if(!$b) jout(['error'=>'Code invalide ou expiré']);
    if($b['expire_at'] && strtotime($b['expire_at'])<time()) jout(['error'=>'Code expiré']);
    if($b['utilisations_actuelles']>=$b['utilisations_max']) jout(['error'=>'Code épuisé']);
    $already=$pdo->prepare("SELECT id FROM bonus_utilisateurs WHERE user_id=? AND bonus_id=?");
    $already->execute([$uid,$b['id']]);
    if($already->fetch()) jout(['error'=>'Vous avez déjà utilisé ce code']);
    $pdo->prepare("INSERT INTO bonus_utilisateurs (user_id,bonus_id) VALUES (?,?)")->execute([$uid,$b['id']]);
    $pdo->prepare("UPDATE bonus SET utilisations_actuelles=utilisations_actuelles+1 WHERE id=?")->execute([$b['id']]);
    $pdo->prepare("UPDATE utilisateurs SET coins_virtuels=coins_virtuels+? WHERE id=?")->execute([$b['recompense_coins'],$uid]);
    $pdo->prepare("INSERT INTO transactions (user_id,type,montant,monnaie,description) VALUES (?,?,?,?,?)")->execute([$uid,'mission',$b['recompense_coins'],'virtuel','Bonus code: '.$code]);
    jout(['ok'=>true,'coins'=>$b['recompense_coins'],'titre'=>$b['titre']]);

  case 'acheter_coins':
    require_login();
    $uid=$_SESSION['user_id'];
    $fcfa=intval($input['fcfa']??0);
    if($fcfa<100) jout(['error'=>'Minimum 100 FCFA']);
    $user=$pdo->prepare("SELECT solde_reel FROM utilisateurs WHERE id=?");
    $user->execute([$uid]); $user=$user->fetch();
    if($user['solde_reel']<$fcfa) jout(['error'=>'Solde réel insuffisant']);
    $coins=$fcfa/10; // 100 FCFA = 10 coins
    $pdo->prepare("UPDATE utilisateurs SET solde_reel=solde_reel-?,coins_virtuels=coins_virtuels+? WHERE id=?")->execute([$fcfa,$coins,$uid]);
    $pdo->prepare("INSERT INTO transactions (user_id,type,montant,monnaie,description) VALUES (?,?,?,?,?)")->execute([$uid,'achat_coins',$fcfa,'reel',"Achat $coins coins ($fcfa FCFA)"]);
    jout(['ok'=>true,'coins'=>$coins]);

  default:
    http_response_code(400);
    jout(['error'=>'Action inconnue']);
}