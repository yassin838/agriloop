<?php

declare(strict_types=1);

require_once __DIR__ . '/../../config/session.php';

$currentUser = activeSessionUser();
if (!$currentUser || ($currentUser['role'] ?? '') !== 'administrateur') {
    header('Location: ../frontoffice/login.php');
    exit;
}

require_once __DIR__ . '/../../controller/AssociationController.php';

$controller = new AssociationController(Association::createWithDatabase());

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'], (string) ($_POST['csrf_token'] ?? ''))) {
        $_SESSION['flash'] = ['type' => 'error', 'message' => 'Session invalide. Rechargez la page.'];
        header('Location: associations.php');
        exit;
    }

    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'accept') {
        $result = $controller->accept((int) ($_POST['id'] ?? 0));
        $_SESSION['flash'] = $result['success']
            ? ['type' => 'success', 'message' => 'Association acceptee.']
            : ['type' => 'error', 'message' => 'Impossible d accepter cette association.'];
        header('Location: associations.php');
        exit;
    } elseif ($action === 'delete') {
        $result = $controller->delete((int) ($_POST['id'] ?? 0));
        $_SESSION['flash'] = $result['success']
            ? ['type' => 'success', 'message' => 'Association supprimee.']
            : ['type' => 'error', 'message' => ($result['errors']['association'] ?? 'Suppression impossible.')];
        header('Location: associations.php');
        exit;
    } else {
        $_SESSION['flash'] = ['type' => 'error', 'message' => 'Action non autorisee.'];
        header('Location: associations.php');
        exit;
    }
}

$filters = $controller->normalizeFilters($_GET);
$associations = $controller->index($filters);
$stats = $controller->statistics($filters);
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

function eAdminAssociation(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Gestion des associations | AgriLoop</title>
    <link rel="stylesheet" href="../frontoffice/styles.css">
    <link rel="stylesheet" href="../frontoffice/freshcart-template.css">
</head>
<body>
<div class="admin-layout">
    <aside class="admin-sidebar">
        <a class="brand" href="dons.php"><span class="brand-mark"></span><span>AgriLoop<small>Administration</small></span></a>
        <nav aria-label="Navigation du back-office">
            <p class="nav-title">Tableau de bord</p>
            <a class="admin-nav-link" href="dashboard.php">Vue generale</a>
            <a class="admin-nav-link" href="utilisateurs.php">Utilisateurs</a>
            <p class="nav-title">Gestion Yassine Amri</p>
            <a class="admin-nav-link active" href="associations.php">Associations <span><?= count($associations) ?></span></a>
            <a class="admin-nav-link" href="dons.php">Dons</a>
            <p class="nav-title">Navigation</p>
            <a class="admin-nav-link" href="../../index.php">Retour au site</a>
            <a class="admin-nav-link" href="../frontoffice/logout.php">Deconnexion</a>
        </nav>
    </aside>

    <main class="admin-main">
        <header class="admin-topbar">
            <div><p class="eyebrow">Module administrateur</p><h1>Gestion des associations</h1></div>
            <a class="button secondary" href="dons.php">Voir les dons</a>
        </header>

        <section class="admin-content">
            <?php if ($flash): ?>
                <div class="alert <?= eAdminAssociation($flash['type']) ?>" role="alert"><?= eAdminAssociation($flash['message']) ?></div>
            <?php endif; ?>

            <div class="stats-grid">
                <article class="stat-card"><p>Associations filtrees</p><strong><?= (int) ($stats['total'] ?? 0) ?></strong></article>
                <article class="stat-card"><p>En attente</p><strong><?= (int) ($stats['en_attente'] ?? 0) ?></strong></article>
                <article class="stat-card"><p>Actives</p><strong><?= (int) ($stats['actives'] ?? 0) ?></strong></article>
                <article class="stat-card"><p>Inactives</p><strong><?= (int) ($stats['inactives'] ?? 0) ?></strong></article>
                <article class="stat-card"><p>Besoins produits</p><strong><?= number_format((float) ($stats['besoin_total_kg'] ?? 0), 1, ',', ' ') ?> kg</strong></article>
                <article class="stat-card"><p>Capacite totale</p><strong><?= number_format((float) ($stats['capacite_totale_kg'] ?? 0), 1, ',', ' ') ?> kg</strong></article>
            </div>
            <section class="admin-panel">
                <div class="admin-panel-head">
                    <div><h2>Historique des associations</h2><p class="subtitle">Les administrateurs peuvent accepter les demandes en attente ou supprimer une association.</p></div>
                    <form class="filter-form" method="get">
                        <label for="q" class="eyebrow">Recherche</label>
                        <input id="q" name="q" type="search" maxlength="100" placeholder="Nom, domaine, ville, responsable..." value="<?= eAdminAssociation($filters['q']) ?>">
                        <label for="statut" class="eyebrow">Statut</label>
                        <select id="statut" name="statut">
                            <option value="">Tous les statuts</option>
                            <?php foreach (['en_attente' => 'En attente', 'active' => 'Actives', 'inactive' => 'Inactives'] as $value => $label): ?>
                                <option value="<?= eAdminAssociation($value) ?>" <?= $filters['statut'] === $value ? 'selected' : '' ?>><?= eAdminAssociation($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <label for="date_from" class="eyebrow">Inscrite du</label>
                        <input id="date_from" name="date_from" type="date" value="<?= eAdminAssociation($filters['date_from']) ?>">
                        <label for="date_to" class="eyebrow">au</label>
                        <input id="date_to" name="date_to" type="date" value="<?= eAdminAssociation($filters['date_to']) ?>">
                        <label for="sort" class="eyebrow">Trier par</label>
                        <select id="sort" name="sort">
                            <?php foreach (['created_desc' => 'Plus recentes', 'created_asc' => 'Plus anciennes', 'name_asc' => 'Nom A-Z', 'name_desc' => 'Nom Z-A', 'status_asc' => 'Statut', 'capacity_desc' => 'Capacite', 'need_desc' => 'Besoins'] as $value => $label): ?>
                                <option value="<?= eAdminAssociation($value) ?>" <?= $filters['sort'] === $value ? 'selected' : '' ?>><?= eAdminAssociation($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button class="button secondary" type="submit">Filtrer</button>
                        <a class="button neutral" href="associations.php">Effacer</a>
                    </form>
                </div>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Inscrite le</th><th>Association</th><th>Domaine</th><th>Ville</th><th>Responsable</th><th>Objectif mensuel</th><th>Capacité restante</th><th>Besoins produits</th><th>Statut</th><th>Actions</th></tr></thead>
                        <tbody>
                        <?php if (!$associations): ?>
                            <tr><td colspan="10" class="empty">Aucune association ne correspond aux filtres.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($associations as $association): ?>
                            <tr>
                                <td><?= !empty($association['created_at']) ? date('d/m/Y', strtotime($association['created_at'])) : '—' ?></td>
                                <td><strong><?= eAdminAssociation($association['nom']) ?></strong><small><?= eAdminAssociation($association['email']) ?></small></td>
                                <td><?= eAdminAssociation($association['domaine']) ?></td>
                                <td><?= eAdminAssociation($association['ville']) ?></td>
                                <td><?= eAdminAssociation($association['responsable']) ?></td>
                                <?php
                                    $goal = (float) $association['objectif_mensuel_kg'];
                                    $goalReceived = (float) $association['objectif_mensuel_recu_kg'];
                                    $goalPercent = $goal > 0 ? (int) round(($goalReceived / $goal) * 100) : 0;
                                    $goalBar = min(100, max(0, $goalPercent));
                                    $capacityUsed = (float) $association['capacite_mensuelle_utilisee_kg'];
                                    $capacityRemaining = max(0, (float) $association['capacite_kg'] - $capacityUsed);
                                ?>
                                <td>
                                    <strong><?= number_format($goal, 1, ',', ' ') ?> kg</strong>
                                    <small><?= $goal > 0 ? number_format($goalReceived, 1, ',', ' ') . ' kg reçus · ' . $goalPercent . '%' : 'Objectif non défini' ?></small>
                                    <?php if ($goal > 0): ?><div class="association-progress"><span style="width: <?= $goalBar ?>%"></span></div><?php endif; ?>
                                </td>
                                <td>
                                    <strong><?= number_format($capacityRemaining, 1, ',', ' ') ?> kg restants</strong>
                                    <small><?= number_format($capacityUsed, 1, ',', ' ') ?> / <?= number_format((float) $association['capacite_kg'], 1, ',', ' ') ?> kg ce mois</small>
                                </td>
                                <td>
                                    <strong><?= number_format((float) $association['besoin_total_kg'], 1, ',', ' ') ?> kg</strong>
                                    <small><a href="association-besoins.php?id=<?= (int) $association['id'] ?>">Consulter les produits demandés</a></small>
                                </td>
                                <td><span class="status <?= eAdminAssociation($association['statut']) ?>"><?= eAdminAssociation($association['statut']) ?></span></td>
                                <td class="admin-actions">
                                    <?php if ($association['statut'] === 'en_attente'): ?>
                                        <form method="post">
                                            <input type="hidden" name="csrf_token" value="<?= eAdminAssociation($_SESSION['csrf_token']) ?>">
                                            <input type="hidden" name="action" value="accept">
                                            <input type="hidden" name="id" value="<?= (int) $association['id'] ?>">
                                            <button class="icon-button" type="submit">Accepter</button>
                                        </form>
                                    <?php endif; ?>
                                    <form method="post" onsubmit="return confirm('Supprimer cette association ?');">
                                        <input type="hidden" name="csrf_token" value="<?= eAdminAssociation($_SESSION['csrf_token']) ?>">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= (int) $association['id'] ?>">
                                        <button class="icon-button danger" type="submit">Supprimer</button>
                                    </form>
                                </td>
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
