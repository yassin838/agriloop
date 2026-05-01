<?php

declare(strict_types=1);

require_once __DIR__ . '/../../config/session.php';

$currentUser = activeSessionUser();
if (!$currentUser || ($currentUser['role'] ?? '') !== 'administrateur') {
    header('Location: ../frontoffice/login.php');
    exit;
}

require_once __DIR__ . '/../../controller/AssociationBesoinController.php';
require_once __DIR__ . '/../../model/Association.php';

$associationId = (int) ($_GET['id'] ?? $_POST['id_association'] ?? 0);
$association = Association::createWithDatabase()->find($associationId);
if (!$association) {
    http_response_code(404);
    exit('Association introuvable.');
}

$controller = new AssociationBesoinController(new AssociationBesoin(Database::getConnexion()));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    http_response_code(405);
    header('Allow: GET');
    exit('Cette page est en lecture seule.');
}

$needs = $controller->index($associationId);

function eAssociationNeed(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Besoins de <?= eAssociationNeed($association['nom']) ?> | AgriLoop</title>
    <link rel="stylesheet" href="../frontoffice/styles.css">
    <link rel="stylesheet" href="../frontoffice/freshcart-template.css">
</head>
<body>
<div class="admin-layout">
    <aside class="admin-sidebar">
        <a class="brand" href="dashboard.php"><span class="brand-mark"></span><span>AgriLoop<small>Administration</small></span></a>
        <nav aria-label="Navigation du back-office">
            <p class="nav-title">Tableau de bord</p>
            <a class="admin-nav-link" href="dashboard.php">Vue generale</a>
            <a class="admin-nav-link" href="associations.php">Associations</a>
            <a class="admin-nav-link" href="dons.php">Dons</a>
            <p class="nav-title">Compte</p>
            <a class="admin-nav-link" href="../frontoffice/logout.php">Deconnexion</a>
        </nav>
    </aside>

    <main class="admin-main">
        <header class="admin-topbar">
            <div><p class="eyebrow">Suivi des demandes</p><h1><?= eAssociationNeed($association['nom']) ?></h1></div>
            <a class="button secondary" href="associations.php">Retour aux associations</a>
        </header>

        <section class="admin-content">
            <section class="admin-panel">
                <div class="admin-panel-head">
                    <div><h2>Besoins et progression</h2><p class="subtitle">Consultation seulement. Les acheteurs gerent les produits demandes depuis leur tableau de bord.</p></div>
                </div>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Produit</th><th>Demandé</th><th>Reçu</th><th>En attente</th><th>Reste à recevoir</th><th>Encore à allouer</th></tr></thead>
                        <tbody>
                        <?php if (!$needs): ?>
                            <tr><td colspan="6" class="empty">Aucun besoin produit n'est defini.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($needs as $need): ?>
                            <?php
                                $requested = (float) $need['quantite_demandee_kg'];
                                $received = (float) $need['quantite_recue_kg'];
                                $pending = (float) $need['quantite_reservee_kg'];
                                $remaining = max(0, $requested - $received);
                                $allocatable = max(0, $requested - $received - $pending);
                            ?>
                            <tr>
                                <td><strong><?= eAssociationNeed($need['produit']) ?></strong></td>
                                <td><?= number_format($requested, 1, ',', ' ') ?> kg</td>
                                <td><?= number_format($received, 1, ',', ' ') ?> kg</td>
                                <td><?= number_format($pending, 1, ',', ' ') ?> kg</td>
                                <td><?= number_format($remaining, 1, ',', ' ') ?> kg</td>
                                <td><?= number_format($allocatable, 1, ',', ' ') ?> kg</td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </section>
    </main>
</div>
</body>
</html>
