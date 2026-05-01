<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Cette migration doit etre executee en ligne de commande.\n");
    exit(1);
}

require_once __DIR__ . '/../config/Database.php';

try {
    $pdo = Database::getConnexion();

    $associationColumns = array_column($pdo->query('SHOW COLUMNS FROM association')->fetchAll(), 'Field');
    if (!in_array('objectif_mensuel_kg', $associationColumns, true)) {
        $pdo->exec(
            'ALTER TABLE association ADD COLUMN objectif_mensuel_kg DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER capacite_kg'
        );
        echo 'Objectif mensuel ajoute aux associations.' . PHP_EOL;
    }

    $donColumns = array_column($pdo->query('SHOW COLUMNS FROM don')->fetchAll(), 'Field');
    if (!in_array('produit', $donColumns, true)) {
        $pdo->exec(
            "ALTER TABLE don ADD COLUMN produit VARCHAR(100) NOT NULL DEFAULT 'Non precise' AFTER quantite"
        );
        echo 'Produit ajoute aux dons existants (valeur initiale : Non precise).' . PHP_EOL;
    }

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS association_besoin (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            id_association INT UNSIGNED NOT NULL,
            produit VARCHAR(100) NOT NULL,
            quantite_demandee_kg DECIMAL(10,2) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_association_besoin_produit (id_association, produit),
            CONSTRAINT fk_association_besoin_association
                FOREIGN KEY (id_association) REFERENCES association(id)
                ON UPDATE CASCADE ON DELETE CASCADE
        ) ENGINE=InnoDB'
    );

    $indexes = array_column($pdo->query('SHOW INDEX FROM don')->fetchAll(), 'Key_name');
    if (!in_array('idx_don_assoc_produit_statut_retrait', $indexes, true)) {
        $pdo->exec(
            'CREATE INDEX idx_don_assoc_produit_statut_retrait ON don (id_association, produit, statut, date_retrait)'
        );
        echo 'Index de suivi des dons par produit ajoute.' . PHP_EOL;
    }

    echo 'Migration des fonctionnalites Association terminee.' . PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, 'Erreur de migration: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
