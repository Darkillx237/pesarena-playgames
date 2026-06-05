<?php
require_once __DIR__ . '/../security.php';
require_once __DIR__ . '/../db.php';
require_login();
header('Content-Type: application/json');

// CSRF
$token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
    http_response_code(403);
    echo json_encode(['error' => 'Token CSRF invalide']); exit;
}

$input  = json_decode(file_get_contents('php://input'), true) ?? [];
$action = trim($input['action'] ?? '');
$pdo    = getPDO();
$uid    = $_SESSION['user_id'];

function jout(array $d): void { echo json_encode($d); exit; }

try {
switch ($action) {

  // ══════════════════════════════════════════
  case 'rejoindre':
    $tid = intval($input['tournoi_id'] ?? 0);
    if (!$tid) jout(['error' => 'Tournoi invalide.']);

    // Récupérer le tournoi (en_attente OU en_cours acceptés)
    $t = $pdo->prepare("SELECT * FROM tournois WHERE id=? AND statut IN ('en_attente','en_cours')");
    $t->execute([$tid]); $t = $t->fetch();
    if (!$t) jout(['error' => 'Tournoi introuvable ou non actif.']);

    // Déjà inscrit ?
    $chk = $pdo->prepare("SELECT id FROM participations WHERE tournoi_id=? AND user_id=?");
    $chk->execute([$tid, $uid]);
    if ($chk->fetch()) jout(['error' => 'Tu participes déjà à ce tournoi.']);

    // Complet ?
    $nb = $pdo->prepare("SELECT COUNT(*) FROM participations WHERE tournoi_id=?");
    $nb->execute([$tid]);
    if (intval($nb->fetchColumn()) >= intval($t['max_joueurs']))
        jout(['error' => 'Le tournoi est complet.']);

    // Infos joueur
    $user = $pdo->prepare("SELECT type, solde_reel, coins_virtuels FROM utilisateurs WHERE id=?");
    $user->execute([$uid]); $user = $user->fetch();
    if (!$user) jout(['error' => 'Utilisateur introuvable.']);

    $mise = floatval($t['mise']);

    // ── CAS 1 : Tournoi PREMIUM (mise en FCFA réels) ────────────────
    if ($t['type'] === 'premium') {
        if ($user['type'] !== 'premium')
            jout(['error' => 'Ce tournoi est réservé aux membres Premium.']);

        if ($mise > 0) {
            if (floatval($user['solde_reel']) < $mise)
                jout(['error' => 'Solde insuffisant. Mise requise : ' . number_format($mise, 0) . ' FCFA. Recharge ton solde.']);

            // Débiter le solde FCFA
            $pdo->prepare("UPDATE utilisateurs SET solde_reel = solde_reel - ? WHERE id = ? AND solde_reel >= ?")
                ->execute([$mise, $uid, $mise]);

            // Vérifier que la déduction a bien eu lieu (protection concurrence)
            $check = $pdo->prepare("SELECT solde_reel FROM utilisateurs WHERE id=?");
            $check->execute([$uid]);
            // Alimenter le prize_pool du tournoi
            $pdo->prepare("UPDATE tournois SET prize_pool = prize_pool + ? WHERE id=?")
                ->execute([$mise, $tid]);

            // Enregistrer la transaction
            $pdo->prepare("INSERT INTO transactions (user_id,type,montant,monnaie,description) VALUES (?,?,?,?,?)")
                ->execute([$uid, 'mise', $mise, 'reel', 'Mise tournoi premium : ' . $t['nom']]);
        }
    }

    // ── CAS 2 : Tournoi GRATUIT (mise en coins virtuels si > 0) ────
    else {
        $mise_coins = intval($mise); // la mise est en coins pour les tournois gratuits

        if ($mise_coins > 0) {
            if (intval($user['coins_virtuels']) < $mise_coins)
                jout([
                    'error' => 'Coins insuffisants. Mise : ' . $mise_coins . ' 🪙. '
                             . 'Tu as ' . intval($user['coins_virtuels']) . ' 🪙. Recharge tes coins depuis ton portefeuille.'
                ]);

            // Débiter les coins
            $pdo->prepare("UPDATE utilisateurs SET coins_virtuels = coins_virtuels - ? WHERE id = ? AND coins_virtuels >= ?")
                ->execute([$mise_coins, $uid, $mise_coins]);

            // Transaction coins
            $pdo->prepare("INSERT INTO transactions (user_id,type,montant,monnaie,description) VALUES (?,?,?,?,?)")
                ->execute([$uid, 'mise', $mise_coins, 'coins', 'Mise tournoi gratuit : ' . $t['nom']]);
        }
        // Si mise = 0 → vraiment gratuit, pas de débit
    }

    // Inscrire le joueur
    $pdo->prepare("INSERT INTO participations (tournoi_id, user_id) VALUES (?,?)")
        ->execute([$tid, $uid]);

    // Progression mission "tournoi"
    $ms = $pdo->prepare("SELECT id, recompense_coins FROM missions WHERE type='tournoi' AND active=1");
    $ms->execute();
    foreach ($ms->fetchAll() as $m) {
        $mj = $pdo->prepare("SELECT id, progression, completee FROM missions_joueurs WHERE user_id=? AND mission_id=?");
        $mj->execute([$uid, $m['id']]); $mj = $mj->fetch();
        if (!$mj) {
            $pdo->prepare("INSERT INTO missions_joueurs (user_id, mission_id, progression) VALUES (?,?,1)")
                ->execute([$uid, $m['id']]);
        } elseif (!$mj['completee']) {
            $pdo->prepare("UPDATE missions_joueurs SET progression = progression + 1 WHERE id=?")
                ->execute([$mj['id']]);
        }
    }

    $msg = $mise > 0
        ? ($t['type'] === 'premium'
            ? 'Inscription confirmée ! ' . number_format($mise, 0) . ' FCFA débités.'
            : 'Inscription confirmée ! ' . intval($mise) . ' 🪙 débités.')
        : 'Inscription confirmée ! Tournoi gratuit.';

    jout(['ok' => true, 'message' => $msg]);

  // ══════════════════════════════════════════
  case 'update_score':
    $tid   = intval($input['tournoi_id'] ?? 0);
    $score = intval($input['score'] ?? 0);
    if (!$tid || $score < 0) jout(['error' => 'Données invalides.']);
    $p = $pdo->prepare("SELECT id, score FROM participations WHERE tournoi_id=? AND user_id=?");
    $p->execute([$tid, $uid]); $p = $p->fetch();
    if (!$p) jout(['error' => 'Non inscrit à ce tournoi.']);
    if ($score > intval($p['score'])) {
        $pdo->prepare("UPDATE participations SET score=? WHERE id=?")->execute([$score, $p['id']]);
    }
    jout(['ok' => true]);

  // ══════════════════════════════════════════
  case 'get_classement':
    $tid = intval($input['tournoi_id'] ?? 0);
    if (!$tid) jout(['error' => 'Tournoi invalide.']);
    $rows = $pdo->prepare("
        SELECT u.pseudo, p.score, p.classement, p.gain
        FROM participations p
        JOIN utilisateurs u ON u.id = p.user_id
        WHERE p.tournoi_id = ?
        ORDER BY p.score DESC LIMIT 20
    ");
    $rows->execute([$tid]);
    jout(['classement' => $rows->fetchAll()]);

  // ══════════════════════════════════════════
  default:
    http_response_code(400);
    jout(['error' => 'Action inconnue.']);
}

} catch (PDOException $e) {
    error_log('tournament_handler PDO: ' . $e->getMessage());
    jout(['error' => 'Erreur base de données.']);
} catch (Exception $e) {
    error_log('tournament_handler: ' . $e->getMessage());
    jout(['error' => 'Erreur serveur.']);
}
