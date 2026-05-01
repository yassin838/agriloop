<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$host = getenv('AGRILOOP_DB_HOST') ?: '127.0.0.1';
$port = getenv('AGRILOOP_DB_PORT') ?: '3306';
$databaseName = getenv('AGRILOOP_DB_NAME') ?: 'agriloop';
$username = getenv('AGRILOOP_DB_USER') ?: 'root';
$password = getenv('AGRILOOP_DB_PASSWORD') ?: '';

try {
    $safeName = preg_replace('/[^a-zA-Z0-9_]/', '', $databaseName);
    if ($safeName === '' || $safeName !== $databaseName) {
        throw new InvalidArgumentException('Le nom de base doit contenir uniquement des lettres, chiffres et underscores.');
    }

    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $host, $port),
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );

    $sql = file_get_contents(__DIR__ . '/agriloop.sql');
    if ($sql === false) {
        throw new RuntimeException('Impossible de lire agriloop.sql.');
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

    $pdo->exec($sql);
    echo "Base {$safeName} installee avec succes.\n";
    echo "Tables: association, association_besoin, utilisateur, don.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, 'Erreur: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
