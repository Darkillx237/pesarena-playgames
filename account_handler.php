<?php
require_once __DIR__ . '/../security.php';
require_once __DIR__ . '/../db.php';
require_login();

$uid    = $_SESSION['user_id'];
$action = trim($_POST['action'] ?? (json_decode(file_get_contents('php://input'), true)['action'] ?? ''));

// CSRF
$token_in = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
if (!hash_equals($_SESSION['csrf_token'] ?? '', $token_in)) {
    $_SESSION['flash_error'] = 'Token CSRF invalide.';
    header('Location: /dashboard.php#compte'); exit;
}

function redir_compte(string $ok='', string $err=''): void {
    if ($ok)  $_SESSION['flash_ok']    = $ok;
    if ($err) $_SESSION['flash_error'] = $err;
    header('Location: /dashboard.php#compte'); exit;
}

try {
$pdo = getPDO();

if ($action === 'update_profile') {
    $pseudo = mb_substr(strip_tags(trim($_POST['pseudo'] ?? '')), 0, 50);
    $tel    = preg_replace('/[^0-9+]/', '', trim($_POST['telephone'] ?? ''));
    $email  = strtolower(trim($_POST['email'] ?? ''));
    $pass   = $_POST['password'] ?? '';

    if (strlen($pseudo) < 3)   redir_compte('', 'Pseudo trop court (min 3 caractères).');
    if (strlen($tel) < 8)      redir_compte('', 'Numéro de téléphone invalide.');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) redir_compte('', 'Email invalide.');

    // Vérifier unicité (en excluant l'utilisateur courant)
    $chk = $pdo->prepare("SELECT id FROM utilisateurs WHERE (pseudo=? OR telephone=? OR email=?) AND id!=?");
    $chk->execute([$pseudo, $tel, $email, $uid]);
    if ($chk->fetch()) redir_compte('', 'Pseudo, téléphone ou email déjà utilisé par un autre compte.');

    if ($pass) {
        if (strlen($pass) < 6) redir_compte('', 'Nouveau mot de passe trop court (min 6 caractères).');
        $hash = password_hash($pass, PASSWORD_BCRYPT);
        $pdo->prepare("UPDATE utilisateurs SET pseudo=?,telephone=?,email=?,password=? WHERE id=?")
            ->execute([$pseudo, $tel, $email, $hash, $uid]);
    } else {
        $pdo->prepare("UPDATE utilisateurs SET pseudo=?,telephone=?,email=? WHERE id=?")
            ->execute([$pseudo, $tel, $email, $uid]);
    }

    $_SESSION['user_pseudo'] = $pseudo;
    redir_compte('Profil mis à jour avec succès !');
}

// Achat coins via solde réel (JSON)
if ($action === 'acheter_coins') {
    header('Content-Type: application/json');
    $fcfa = intval(json_decode(file_get_contents('php://input'), true)['fcfa'] ?? 0);
    if ($fcfa < 100) { echo json_encode(['error' => 'Minimum 100 FCFA']); exit; }
    $user = $pdo->prepare("SELECT solde_reel FROM utilisateurs WHERE id=?");
    $user->execute([$uid]); $user = $user->fetch();
    if (floatval($user['solde_reel']) < $fcfa) { echo json_encode(['error' => 'Solde réel insuffisant']); exit; }
    $coins = intval($fcfa / 10); // 100 FCFA = 10 coins
    $pdo->prepare("UPDATE utilisateurs SET solde_reel=solde_reel-?,coins_virtuels=coins_virtuels+? WHERE id=?")
        ->execute([$fcfa, $coins, $uid]);
    $pdo->prepare("INSERT INTO transactions (user_id,type,montant,monnaie,description) VALUES (?,?,?,?,?)")
        ->execute([$uid, 'achat_coins', $fcfa, 'reel', "Achat {$coins} coins ({$fcfa} FCFA)"]);
    echo json_encode(['ok' => true, 'coins' => $coins, 'fcfa' => $fcfa]);
    exit;
}

} catch (PDOException $e) {
    error_log('account_handler PDO: ' . $e->getMessage());
    redir_compte('', 'Erreur base de données. Réessayez.');
} catch (Exception $e) {
    error_log('account_handler: ' . $e->getMessage());
    redir_compte('', 'Erreur serveur. Réessayez.');
}

header('Location: /dashboard.php'); exit;
