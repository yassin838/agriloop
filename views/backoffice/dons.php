<?php

declare(strict_types=1);

require_once __DIR__ . '/../../config/session.php';

$currentUser = activeSessionUser();
if (!$currentUser || ($currentUser['role'] ?? '') !== 'administrateur') {
    header('Location: ../frontoffice/login.php');
    exit;
}

require_once __DIR__ . '/../../controller/DonController.php';
require_once __DIR__ . '/../../model/Association.php';

$controller = new DonController(Don::createWithDatabase());
$associationModel = Association::createWithDatabase();

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $shouldRedirect = true;
    if (!hash_equals($_SESSION['csrf_token'], (string) ($_POST['csrf_token'] ?? ''))) {
        $_SESSION['flash'] = ['type' => 'error', 'message' => 'Session invalide. Rechargez la page.'];
    } else {
        $id = (int) ($_POST['id'] ?? 0);
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'confirme') {
            $result = $controller->confirm($id);
            $_SESSION['flash'] = $result['success']
                ? ['type' => 'success', 'message' => 'Don confirme.']
                : ['type' => 'error', 'message' => $result['error'] ?? 'Confirmation impossible.'];
        } elseif ($action === 'delete') {
            $result = $controller->delete($id);
            $_SESSION['flash'] = $result['success']
                ? ['type' => 'success', 'message' => 'Don supprimé.']
                : ['type' => 'error', 'message' => 'Suppression impossible.'];
        } else {
            $_SESSION['flash'] = ['type' => 'error', 'message' => 'Action non autorisee.'];
        }
    }

    if ($shouldRedirect) {
        header('Location: dons.php');
        exit;
    }
}

$filters = $controller->normalizeFilters($_GET);
$dons = $controller->index($filters);
$stats = $controller->stats($filters);
$exportQuery = http_build_query(array_filter($filters, static fn (string $value): bool => $value !== ''));
$associations = $associationModel->all();
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

function eBack(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Gestion des dons | AgriLoop</title>
    <link rel="stylesheet" href="../frontoffice/styles.css">
    <link rel="stylesheet" href="../frontoffice/freshcart-template.css">
</head>
<body>
<div class="admin-layout">
    <aside class="admin-sidebar">
        <a class="brand" href="dons.php"><span class="brand-mark"></span><span>AgriLoop<small>Administration</small></span></a>
        <nav aria-label="Navigation du back-office">
            <p class="nav-title">Vue generale</p>
            <a class="admin-nav-link" href="dashboard.php">⌂ Tableau de bord</a>
            <a class="admin-nav-link" href="utilisateurs.php">♙ Utilisateurs</a>
            <p class="nav-title">Gestion</p>
            <a class="admin-nav-link" href="associations.php">♧ Associations <span><?= count($associations) ?></span></a>
            <a class="admin-nav-link active" href="dons.php" aria-current="page">♡ Dons <span><?= (int) ($stats['total'] ?? 0) ?></span></a>
            <p class="nav-title">Compte</p>
            <a class="admin-nav-link" href="../frontoffice/logout.php">Deconnexion</a>
        </nav>
    </aside>

    <main class="admin-main">
        <header class="admin-topbar">
            <div><p class="eyebrow">Espace de gestion</p><h1>Gestion des dons</h1></div>
            <a class="button secondary" href="dashboard.php">Tableau de bord</a>
        </header>

        <section class="admin-content">
            <?php if ($flash): ?>
                <div class="alert <?= eBack($flash['type']) ?>" role="alert"><?= eBack($flash['message']) ?></div>
            <?php endif; ?>

            <div class="page-heading">
                <div><p class="eyebrow">Suivi des échanges</p><h2>Dons proposés</h2><p class="subtitle">L'administrateur peut confirmer les dons en attente ou les supprimer.</p></div>
            </div>

            <div class="stats-grid">
                <article class="stat-card"><p>Dons correspondants</p><strong><?= (int) ($stats['total'] ?? 0) ?></strong></article>
                <article class="stat-card"><p>Quantité totale</p><strong><?= number_format((float) ($stats['quantite_totale'] ?? 0), 1, ',', ' ') ?> kg</strong></article>
                <article class="stat-card"><p>En attente</p><strong><?= (int) ($stats['en_attente'] ?? 0) ?></strong></article>
                <article class="stat-card"><p>Dons confirmés</p><strong><?= (int) ($stats['confirmes'] ?? 0) ?></strong></article>
                <article class="stat-card"><p>Dons annulés / expirés</p><strong><?= (int) ($stats['annules'] ?? 0) ?> / <?= (int) ($stats['expires'] ?? 0) ?></strong></article>
                <article class="stat-card"><p>Quantité confirmée</p><strong><?= number_format((float) ($stats['quantite_confirme'] ?? 0), 1, ',', ' ') ?> kg</strong></article>
            </div>

            <section class="admin-panel">
                <div class="admin-panel-head">
                    <div><h2>Historique des dons</h2><p class="subtitle">Recherche, filtres et indicateurs selon les critères choisis.</p></div>
                    <form class="filter-form" method="get">
                        <label for="q" class="eyebrow">Recherche</label>
                        <input id="q" name="q" type="search" maxlength="100" placeholder="Don, produit, association..." value="<?= eBack($filters['q']) ?>">
                        <label for="statut" class="eyebrow">Statut</label>
                        <select id="statut" name="statut">
                            <option value="">Tous les statuts</option>
                            <?php foreach (['en_attente' => 'En attente', 'confirme' => 'Confirmés', 'annule' => 'Annulés', 'expire' => 'Expirés'] as $value => $label): ?>
                                <option value="<?= eBack($value) ?>" <?= $filters['statut'] === $value ? 'selected' : '' ?>><?= eBack($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <label for="date_from" class="eyebrow">Retrait du</label>
                        <input id="date_from" name="date_from" type="date" value="<?= eBack($filters['date_from']) ?>">
                        <label for="date_to" class="eyebrow">au</label>
                        <input id="date_to" name="date_to" type="date" value="<?= eBack($filters['date_to']) ?>">
                        <label for="sort" class="eyebrow">Trier par</label>
                        <select id="sort" name="sort">
                            <?php foreach (['created_desc' => 'Plus recents', 'created_asc' => 'Plus anciens', 'date_asc' => 'Retrait croissant', 'date_desc' => 'Retrait decroissant', 'quantity_asc' => 'Quantite croissante', 'quantity_desc' => 'Quantite decroissante', 'product_asc' => 'Produit A-Z', 'status_asc' => 'Statut'] as $value => $label): ?>
                                <option value="<?= eBack($value) ?>" <?= $filters['sort'] === $value ? 'selected' : '' ?>><?= eBack($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button class="button secondary" type="submit">Filtrer</button>
                        <a class="button neutral" href="dons.php">Effacer</a>
                    </form>
                    <a class="button" href="export-dons.php<?= $exportQuery !== '' ? '?' . eBack($exportQuery) : '' ?>">Exporter le rapport PDF</a>
                </div>

                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Propose le</th><th>Agriculteur</th><th>Produit</th><th>Association destinataire</th><th>Quantité</th><th>Retrait</th><th>Consommation</th><th>Statut</th><th>Actions</th></tr></thead>
                        <tbody>
                        <?php if (!$dons): ?>
                            <tr><td colspan="9" class="empty">Aucun don ne correspond aux filtres.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($dons as $don): ?>
                            <tr>
                                <td><?= !empty($don['created_at']) ? date('d/m/Y', strtotime($don['created_at'])) : '—' ?></td>
                                <td><?= eBack(trim($don['agriculteur_prenom'] . ' ' . $don['agriculteur_nom'])) ?></td>
                                <td><?= eBack($don['produit']) ?></td>
                                <td><strong><?= eBack($don['association_nom']) ?></strong><small><?= eBack($don['association_responsable']) ?></small></td>
                                <td><?= number_format((float) $don['quantite'], 1, ',', ' ') ?> kg</td>
                                <td><?= date('d/m/Y', strtotime($don['date_retrait'])) ?></td>
                                <td><?= !empty($don['date_consommation']) ? date('d/m/Y', strtotime($don['date_consommation'])) : '—' ?></td>
                                <td><span class="status <?= eBack($don['statut']) ?>"><?= eBack(['en_attente' => 'En attente', 'confirme' => 'Confirmé', 'annule' => 'Annulé', 'expire' => 'Expiré'][$don['statut']] ?? $don['statut']) ?></span></td>
                                <td class="admin-actions">
                                    <?php if ($don['statut'] === 'en_attente'): ?>
                                        <form method="post"><input type="hidden" name="csrf_token" value="<?= eBack($_SESSION['csrf_token']) ?>"><input type="hidden" name="id" value="<?= (int) $don['id'] ?>"><input type="hidden" name="action" value="confirme"><button class="icon-button" type="submit">Confirmer</button></form>
                                    <?php endif; ?>
                                    <form method="post" onsubmit="return confirm('Supprimer ce don ?');"><input type="hidden" name="csrf_token" value="<?= eBack($_SESSION['csrf_token']) ?>"><input type="hidden" name="id" value="<?= (int) $don['id'] ?>"><input type="hidden" name="action" value="delete"><button class="icon-button danger" type="submit">Supprimer</button></form>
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
<script src="../assets/typing-controls.js"></script>
</body>
</html>
