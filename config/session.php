<?php

declare(strict_types=1);

ini_set('session.use_strict_mode', '1');
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');

if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    ini_set('session.cookie_secure', '1');
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$sessionLifetime = 1800;
if (isset($_SESSION['last_activity'])
    && (time() - (int) $_SESSION['last_activity']) > $sessionLifetime) {
    $_SESSION = [];
    session_destroy();
    session_start();
}
$_SESSION['last_activity'] = time();

function activeSessionUser(): ?array
{
    if (!isset($_SESSION['user'])) {
        return null;
    }

    $userId = filter_var($_SESSION['user']['id'] ?? null, FILTER_VALIDATE_INT);
    if ($userId === false || $userId <= 0) {
        unset($_SESSION['user']);
        session_regenerate_id(true);
        return null;
    }

    require_once __DIR__ . '/../model/Utilisateur.php';
    $user = (new Utilisateur(Database::getConnexion()))->findById($userId);
    if (!$user || (int) $user['actif'] !== 1) {
        unset($_SESSION['user']);
        $_SESSION['flash'] = [
            'type' => 'error',
            'message' => 'Ce compte est desactive ou introuvable. Connectez-vous avec un compte actif.',
        ];
        session_regenerate_id(true);
        return null;
    }

    $_SESSION['user'] = [
        'id' => (int) $user['id'],
        'nom' => $user['nom'],
        'prenom' => $user['prenom'],
        'email' => $user['email'],
        'role' => $user['role'],
    ];

    return $_SESSION['user'];
}

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline'; img-src 'self' data:");
