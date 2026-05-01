<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$host = getenv('AGRILOOP_DB_HOST') ?: '127.0.0.1';
$port = getenv('AGRILOOP_DB_PORT') ?: '3306';
$username = getenv('AGRILOOP_DB_USER') ?: 'root';
$password = getenv('AGRILOOP_DB_PASSWORD') ?: '';
$databaseName = getenv('AGRILOOP_DB_NAME') ?: 'agriloop';

echo "Vous allez supprimer et recreer la base '{$databaseName}'.\n";
echo "Toutes les donnees actuelles de cette base seront perdues.\n";
echo "Tapez RESET pour confirmer : ";
$answer = trim((string) fgets(STDIN));

if ($answer !== 'RESET') {
    echo "Operation annulee.\n";
    exit(0);
}

try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $host, $port),
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );

    $safeName = preg_replace('/[^a-zA-Z0-9_]/', '', $databaseName);
    if ($safeName === '' || $safeName !== $databaseName) {
        throw new InvalidArgumentException('Le nom de base doit contenir uniquement des lettres, chiffres et underscores.');
    }

    $sql = file_get_contents(__DIR__ . '/agriloop.sql');
    if ($sql === false) {
        throw new RuntimeException('Impossible de lire database/agriloop.sql.');
    }

    $sql = str_replace(
        'CREATE DATABASE IF NOT EXISTS agriloop',
        "CREATE DATABASE IF NOT EXISTS `{$safeName}`",
        $sql,
        $databaseDeclarationCount
    );
    $sql = str_replace('USE agriloop;', "USE `{$safeName}`;", $sql, $useDeclarationCount);
    if ($databaseDeclarationCount !== 1 || $useDeclarationCount !== 1) {
        throw new RuntimeException('Le fichier agriloop.sql ne contient pas les declarations de base attendues.');
    }

    $pdo->exec("DROP DATABASE IF EXISTS `{$safeName}`");
    $pdo->exec($sql);

    $accounts = [
        'acheteur' => ['Acheteur', 'Demo', 'acheteur@agriloop.tn', '22111111', 'Tunis'],
        'agriculteur' => ['Agriculteur', 'Demo', 'agriculteur@agriloop.tn', '22222222', 'Sousse'],
        'administrateur' => ['Admin', 'AgriLoop', 'admin.agriloop@agriloop.tn', '23333333', 'Tunis'],
    ];
    $generatedCredentials = [];

    foreach ($accounts as $role => $account) {
        $plainPassword = bin2hex(random_bytes(16));
        $userStmt = $pdo->prepare(
            'INSERT INTO utilisateur
             (nom, prenom, email, mot_de_passe, telephone, ville, role, actif)
             VALUES (:nom, :prenom, :email, :mot_de_passe, :telephone, :ville, :role, 1)'
        );
        $userStmt->execute([
            'nom' => $account[0],
            'prenom' => $account[1],
            'email' => $account[2],
            'mot_de_passe' => password_hash($plainPassword, PASSWORD_DEFAULT),
            'telephone' => $account[3],
            'ville' => $account[4],
            'role' => $role,
        ]);
        $generatedCredentials[$role] = [
            'email' => $account[2],
            'password' => $plainPassword,
        ];
    }

    echo "Base '{$safeName}' recreee avec succes.\n";
    echo "Tables : association, association_besoin, utilisateur, don.\n";
    echo "Aucune ligne dans don ; donnees de reference minimales dans association.\n";
    echo "Identifiants temporaires (copiez-les maintenant, ils ne seront pas affiches a nouveau) :\n";
    foreach ($generatedCredentials as $role => $credential) {
        echo "{$role} : {$credential['email']} / {$credential['password']}\n";
    }
} catch (Throwable $exception) {
    fwrite(STDERR, 'Erreur: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
