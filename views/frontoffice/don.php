<?php

declare(strict_types=1);

require_once __DIR__ . '/../../config/session.php';

require_once __DIR__ . '/../../controller/DonController.php';

$currentUser = activeSessionUser();
$canMakeDonation = $currentUser !== null
    && ($currentUser['role'] ?? '') === 'agriculteur';
$dashboardUrl = match ($currentUser['role'] ?? '') {
    'administrateur' => '../backoffice/dashboard.php',
    'agriculteur' => '../backoffice/dons-agriculteur.php',
    'acheteur' => '../backoffice/associations-acheteur.php',
    default => null,
};

$controller = new DonController(Don::createWithDatabase());
$associationsActives = [];
$produitsParAssociation = [];
$produitsDemandes = [];
$donationHistory = [];
$donationStats = null;
if ($canMakeDonation) {
    $associationsActives = $controller->associationsActives();
    $produitsParAssociation = $controller->produitsDemandesParAssociation();
    foreach ($produitsParAssociation as $associationProducts) {
        $produitsDemandes = array_merge($produitsDemandes, $associationProducts);
    }
    $produitsDemandes = array_values(array_unique($produitsDemandes));
    $farmerOverview = $controller->farmerOverview((int) $currentUser['id']);
    $donationStats = $farmerOverview['stats'];
    $donationHistory = $farmerOverview['history'];
}
$errors = [];
$old = [
    'produit' => '',
    'quantite' => '',
    'date_retrait' => '',
    'date_consommation' => '',
    'remarque' => '',
    'id_association' => '0',
];

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canMakeDonation) {
        $errors['authorization'] = 'Seuls les utilisateurs avec le role agriculteur peuvent proposer un don.';
    } elseif (!hash_equals($_SESSION['csrf_token'], (string) ($_POST['csrf_token'] ?? ''))) {
        $errors['csrf'] = 'Session invalide. Rechargez la page.';
    } else {
        $old = array_intersect_key($_POST, $old);
        $_POST['id_user'] = (int) $currentUser['id'];
        $result = $controller->store($_POST);

        if ($result['success']) {
            $distribution = array_map(
                static fn (array $allocation): string => number_format((float) $allocation['quantite'], 1, ',', ' ')
                    . ' kg de ' . $allocation['produit'] . ' à ' . $allocation['association_nom'],
                $result['allocations']
            );
            $_SESSION['flash'] = [
                'type' => 'success',
                'message' => 'Votre don a ete reparti et propose : ' . implode(', ', $distribution) . '. En attente de confirmation.',
            ];
            header('Location: don.php');
            exit;
        }

        $errors = $result['errors'];
    }
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

function eDon(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Proposer un don | AgriLoop</title>
    <link rel="stylesheet" href="styles.css">
    <link rel="stylesheet" href="freshcart-template.css">
</head>
<body>
<div class="page">
    <header class="site-header">
        <a class="brand" href="../../index.php"><span class="brand-mark"></span>AgriLoop</a>
        <nav class="main-nav" aria-label="Navigation utilisateur">
            <a href="../../index.php">Accueil</a>
            <a href="association.php">Associations</a>
            <a href="don.php" aria-current="page">Dons</a>
            <a href="classement-eco.php">Eco-ranking</a>
            <?php if ($currentUser): ?>
                <a href="<?= eDon($dashboardUrl) ?>">Mon espace</a>
                <a href="profil.php">Mon profil</a>
                <a href="logout.php">Deconnexion (<?= eDon($currentUser['role']) ?>)</a>
            <?php else: ?>
                <a href="login.php">Connexion</a>
                <a href="register.php">Inscription</a>
            <?php endif; ?>
        </nav>
    </header>

    <div class="fo-layout">
        <aside class="fo-sidebar" aria-label="Menu utilisateur">
            <p>ESPACE UTILISATEUR</p>
            <a href="../../index.php">Accueil</a>
            <a href="association.php">Associations</a>
            <a class="active" href="don.php">Dons</a>
            <?php if ($currentUser): ?>
                <a href="<?= eDon($dashboardUrl) ?>">Mon back-office</a>
                <a href="profil.php">Mon profil</a>
                <a href="logout.php">Deconnexion</a>
            <?php else: ?>
                <a href="register.php">Inscription</a>
                <a href="login.php">Connexion</a>
            <?php endif; ?>
        </aside>
        <main class="content fo-main">
        <div class="page-heading">
            <div>
                <p class="eyebrow">Proposition utilisateur</p>
                <h1>Proposer un don</h1>
                <p class="subtitle">Le don sera réparti entre les associations qui demandent ce produit, selon leur besoin restant et leur capacité du mois.</p>
            </div>
        </div>

        <?php if ($flash): ?>
            <div class="alert <?= eDon($flash['type']) ?>" role="alert"><?= eDon($flash['message']) ?></div>
        <?php endif; ?>
        <?php if (isset($errors['csrf'])): ?>
            <div class="alert error" role="alert"><?= eDon($errors['csrf']) ?></div>
        <?php endif; ?>

        <?php if (!$canMakeDonation): ?>
            <div class="alert error" role="alert">
                <?= isset($errors['authorization'])
                    ? eDon($errors['authorization'])
                    : 'Connectez-vous avec le role agriculteur pour proposer un don.' ?>
            </div>
            <article class="card" style="max-width:700px;padding:24px;">
                <p>Seuls les agriculteurs peuvent remplir le formulaire de don.</p>
                <div class="form-actions">
                    <a class="button" href="login.php">Se connecter</a>
                    <a class="button secondary" href="register.php">Creer un compte agriculteur</a>
                </div>
            </article>
        <?php else: ?>
        <section class="admin-panel" style="margin-bottom:20px;padding:20px;">
            <div class="admin-panel-head" style="padding:0 0 16px;">
                <div>
                    <h2>Suivi de vos dons</h2>
                    <p class="subtitle">Historique, statistiques et repartition automatique, réservés à l'agriculteur connecté.</p>
                </div>
                <a class="button secondary" href="export-mes-dons.php">Exporter mon historique en PDF</a>
            </div>
            <div class="alert" role="note" style="margin:16px 0;">
                Un don encore en attente expire après sa date de retrait. Les dons proposés sont répartis entre les associations actives selon leurs besoins produits et leur capacité mensuelle.
            </div>
            <div class="stats-grid">
                <article class="stat-card"><p>Répartitions</p><strong><?= (int) ($donationStats['total'] ?? 0) ?></strong></article>
                <article class="stat-card"><p>Quantité proposée</p><strong><?= number_format((float) ($donationStats['quantite_totale'] ?? 0), 1, ',', ' ') ?> kg</strong></article>
                <article class="stat-card"><p>En attente</p><strong><?= (int) ($donationStats['en_attente'] ?? 0) ?></strong></article>
                <article class="stat-card"><p>Confirmées</p><strong><?= (int) ($donationStats['confirmes'] ?? 0) ?> · <?= number_format((float) ($donationStats['quantite_confirme'] ?? 0), 1, ',', ' ') ?> kg</strong></article>
                <article class="stat-card"><p>Annulées</p><strong><?= (int) ($donationStats['annules'] ?? 0) ?></strong></article>
                <article class="stat-card"><p>Expirées</p><strong><?= (int) ($donationStats['expires'] ?? 0) ?></strong></article>
            </div>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Produit</th><th>Association destinataire</th><th>Quantité</th><th>Retrait</th><th>Consommation</th><th>Statut</th></tr></thead>
                    <tbody>
                    <?php if (!$donationHistory): ?>
                        <tr><td colspan="6" class="empty">Vous n'avez pas encore proposé de don.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($donationHistory as $donation): ?>
                        <tr>
                            <td><strong><?= eDon($donation['produit']) ?></strong></td>
                            <td><?= eDon($donation['association_nom']) ?></td>
                            <td><?= number_format((float) $donation['quantite'], 1, ',', ' ') ?> kg</td>
                            <td><?= eDon($donation['date_retrait']) ?></td>
                            <td><?= eDon($donation['date_consommation']) ?></td>
                            <td><span class="status <?= eDon($donation['statut']) ?>"><?= eDon(str_replace('_', ' ', $donation['statut'])) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <article class="card" style="max-width:900px;padding:24px;">
            <form class="form-grid" method="post">
                <input type="hidden" name="csrf_token" value="<?= eDon($_SESSION['csrf_token']) ?>">
                <input type="hidden" name="action" value="create">

                <?php
                    $selectedAssociationId = (string) ($old['id_association'] ?? '0');
                    $availableProducts = $selectedAssociationId === '0'
                        ? $produitsDemandes
                        : ($produitsParAssociation[$selectedAssociationId] ?? []);
                ?>
                <div class="field field-full">
                    <label for="id_association">Association destinataire <span>*</span></label>
                    <select id="id_association" name="id_association" required>
                        <option value="0" <?= $selectedAssociationId === '0' ? 'selected' : '' ?>>Repartition automatique selon les besoins</option>
                        <?php foreach ($associationsActives as $association): ?>
                            <?php $associationId = (string) $association['id']; ?>
                            <?php if (!empty($produitsParAssociation[$associationId])): ?>
                                <option value="<?= eDon($associationId) ?>" <?= $selectedAssociationId === $associationId ? 'selected' : '' ?>><?= eDon($association['nom']) ?></option>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </select>
                    <?php if (isset($errors['id_association'])): ?><small class="field-error"><?= eDon($errors['id_association']) ?></small><?php endif; ?>
                    <small class="subtitle">Choisissez une association ou laissez le systeme repartir le don automatiquement.</small>
                </div>

                <div class="field">
                    <label for="produit">Produit <span>*</span></label>
                    <select id="produit" name="produit" required>
                        <option value="" disabled <?= $old['produit'] === '' ? 'selected' : '' ?>>Choisir un produit demande...</option>
                        <?php if ($old['produit'] !== '' && !in_array($old['produit'], $availableProducts, true)): ?>
                            <option value="<?= eDon($old['produit']) ?>" selected><?= eDon($old['produit']) ?> — a revalider</option>
                        <?php endif; ?>
                        <?php foreach ($availableProducts as $produit): ?>
                            <option value="<?= eDon($produit) ?>" <?= $old['produit'] === $produit ? 'selected' : '' ?>><?= eDon($produit) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if (isset($errors['produit'])): ?><small class="field-error"><?= eDon($errors['produit']) ?></small><?php endif; ?>
                    <small class="subtitle">Les produits proposes correspondent aux besoins actifs de l'association choisie.</small>
                </div>
                <div class="field">
                    <label for="quantite">Quantite (kg) <span>*</span></label>
                    <input id="quantite" name="quantite" type="number" min="0.1" max="1000000" step="0.1" inputmode="decimal" required value="<?= eDon($old['quantite']) ?>">
                    <?php if (isset($errors['quantite'])): ?><small class="field-error"><?= eDon($errors['quantite']) ?></small><?php endif; ?>
                </div>

                <div class="field">
                    <label for="date_retrait">Date de retrait <span>*</span></label>
                    <input id="date_retrait" name="date_retrait" type="date" min="<?= date('Y-m-d') ?>" required value="<?= eDon($old['date_retrait']) ?>">
                    <?php if (isset($errors['date_retrait'])): ?><small class="field-error"><?= eDon($errors['date_retrait']) ?></small><?php endif; ?>
                </div>

                <div class="field">
                    <label for="date_consommation">Date de consommation <span>*</span></label>
                    <input id="date_consommation" name="date_consommation" type="date" min="<?= eDon($old['date_retrait'] ?: date('Y-m-d')) ?>" required value="<?= eDon($old['date_consommation']) ?>">
                    <?php if (isset($errors['date_consommation'])): ?><small class="field-error"><?= eDon($errors['date_consommation']) ?></small><?php endif; ?>
                </div>

                <div class="field field-full">
                    <?php if (isset($errors['distribution'])): ?><small class="field-error" role="alert"><?= eDon($errors['distribution']) ?></small><?php endif; ?>
                    <label for="remarque">Remarque</label>
                    <textarea id="remarque" name="remarque" maxlength="1000" rows="4"><?= eDon($old['remarque']) ?></textarea>
                    <?php if (isset($errors['remarque'])): ?><small class="field-error"><?= eDon($errors['remarque']) ?></small><?php endif; ?>
                </div>

                <div class="form-actions field-full">
                    <button type="reset" class="button neutral">Effacer</button>
                    <button type="submit" class="button">Envoyer</button>
                </div>
            </form>
        </article>
        <?php endif; ?>
        </main>
    </div>
</div>
<?php if ($canMakeDonation): ?>
    <script type="application/json" id="produits-par-association"><?= json_encode($produitsParAssociation, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?></script>
    <script src="../assets/donation-association.js"></script>
<?php endif; ?>
<script src="../assets/typing-controls.js"></script>
</body>
</html>
