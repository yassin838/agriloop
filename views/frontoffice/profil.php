<?php

declare(strict_types=1);

require_once __DIR__ . '/../../config/session.php';

$currentUser = activeSessionUser();
if (!$currentUser) {
    header('Location: login.php');
    exit;
}
$dashboardUrl = match ($currentUser['role'] ?? '') {
    'administrateur' => '../backoffice/dashboard.php',
    'agriculteur' => '../backoffice/dons-agriculteur.php',
    'acheteur' => '../backoffice/associations-acheteur.php',
    default => null,
};

require_once __DIR__ . '/../../controller/UtilisateurController.php';
require_once __DIR__ . '/../../model/Utilisateur.php';

$controller = new UtilisateurController(Utilisateur::createWithDatabase());
$id = (int) $currentUser['id'];
$isEditing = $_SERVER['REQUEST_METHOD'] === 'POST' || (string) ($_GET['edit'] ?? '') === '1';
$errors = [];
$profileValues = [];

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'], (string) ($_POST['csrf_token'] ?? ''))) {
        $errors['csrf'] = 'Session invalide. Rechargez la page.';
    } else {
        $result = $controller->updateProfile($id, $_POST);
        if ($result['success']) {
            $updated = $controller->find($id);
            if ($updated) {
                $_SESSION['user']['nom'] = $updated['nom'];
                $_SESSION['user']['prenom'] = $updated['prenom'];
                $_SESSION['user']['email'] = $updated['email'];
            }
            $_SESSION['flash'] = ['type' => 'success', 'message' => 'Votre profil a ete modifie.'];
            header('Location: profil.php');
            exit;
        }
        $errors = $result['errors'];
        foreach (['nom', 'prenom', 'email', 'telephone', 'ville'] as $field) {
            if (isset($_POST[$field]) && is_string($_POST[$field])) {
                $profileValues[$field] = $_POST[$field];
            }
        }
    }
}

$user = $controller->find($id);
if ($user) {
    $profileValues = array_merge(
        array_intersect_key($user, array_flip(['nom', 'prenom', 'email', 'telephone', 'ville'])),
        $profileValues
    );
}
$ecoStats = null;
if ($user && ($user['role'] ?? '') === 'agriculteur') {
    $ecoStats = $controller->ecoStatistics($id);
    if ($ecoStats) {
        foreach ($controller->ecoRanking() as $farmer) {
            if ((int) $farmer['id'] === $id) {
                $ecoStats['rang'] = $farmer['rang'];
                break;
            }
        }
    }
}
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

function eProfil(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Mon profil | AgriLoop</title>
    <link rel="stylesheet" href="styles.css">
    <link rel="stylesheet" href="freshcart-template.css">
</head>
<body>
<div class="page">
    <header class="site-header">
        <a class="brand" href="../../index.php"><span class="brand-mark"></span>AgriLoop</a>
        <nav class="main-nav">
            <a href="../../index.php">Accueil</a>
            <a class="active" href="profil.php" aria-current="page">Mon profil</a>
            <a href="logout.php">Deconnexion</a>
        </nav>
    </header>
    <div class="fo-layout">
        <aside class="fo-sidebar" aria-label="Menu utilisateur">
            <p>ESPACE UTILISATEUR</p>
            <a href="../../index.php">Accueil</a>
            <a href="association.php">Associations</a>
            <a href="don.php">Dons</a>
            <a href="classement-eco.php">Classement écologique</a>
            <a class="active" href="profil.php">Mon profil</a>
            <a href="<?= eProfil($dashboardUrl) ?>">Mon back-office</a>
        </aside>
        <main class="content fo-main">
            <div class="page-heading">
                <div><p class="eyebrow">Compte personnel</p><h1>Mon profil</h1><p class="subtitle">Consultez les informations de votre compte.</p></div>
                <?php if ($user && !$isEditing): ?><a class="button" href="?edit=1">Modifier le profil</a><?php endif; ?>
            </div>
            <?php if ($flash): ?><div class="alert <?= eProfil($flash['type']) ?>"><?= eProfil($flash['message']) ?></div><?php endif; ?>
            <?php if (isset($errors['csrf'])): ?><div class="alert error"><?= eProfil($errors['csrf']) ?></div><?php endif; ?>
            <?php if (!$user): ?><div class="alert error">Compte introuvable.</div><?php else: ?>
            <?php if ($ecoStats): ?>
                <section class="admin-panel" style="margin-bottom:20px;padding:20px;">
                    <div class="admin-panel-head">
                        <div>
                            <h2>Mon impact écologique<?= isset($ecoStats['rang']) ? ' — rang #' . (int) $ecoStats['rang'] : '' ?></h2>
                            <p class="subtitle">1 EcoPoint par kg de don confirmé. Réputation = dons confirmés / dons terminés × 100.</p>
                            <?php if (!isset($ecoStats['rang'])): ?><p class="subtitle">Votre rang apparaîtra après un don confirmé ou annulé.</p><?php endif; ?>
                        </div>
                        <a class="button secondary" href="classement-eco.php">Voir le classement</a>
                    </div>
                    <div class="stats-grid">
                        <article class="stat-card"><p>EcoPoints</p><strong><?= number_format($ecoStats['eco_points'], 1, ',', ' ') ?></strong></article>
                        <article class="stat-card"><p>Réputation</p><strong><?= number_format($ecoStats['reputation'], 1, ',', ' ') ?> %</strong></article>
                        <article class="stat-card"><p>Dons confirmés</p><strong><?= (int) $ecoStats['dons_confirmes'] ?></strong></article>
                        <article class="stat-card"><p>Dons annulés</p><strong><?= (int) $ecoStats['dons_annules'] ?></strong></article>
                    </div>
                </section>
            <?php endif; ?>
            <?php if (!$isEditing): ?>
                <section class="admin-panel" style="padding:20px;">
                    <div class="admin-panel-head" style="padding:0 0 16px;">
                        <div><h2>Informations du compte</h2><p class="subtitle">Profil de <?= eProfil($user['prenom'] . ' ' . $user['nom']) ?>.</p></div>
                    </div>
                    <div class="stats-grid">
                        <article class="stat-card"><p>Nom complet</p><strong><?= eProfil($user['prenom'] . ' ' . $user['nom']) ?></strong></article>
                        <article class="stat-card"><p>Email</p><strong style="font-size:14px;overflow-wrap:anywhere;"><?= eProfil($user['email']) ?></strong></article>
                        <article class="stat-card"><p>Téléphone</p><strong><?= eProfil($user['telephone']) ?></strong></article>
                        <article class="stat-card"><p>Ville</p><strong><?= eProfil($user['ville']) ?></strong></article>
                        <article class="stat-card"><p>Type de compte</p><strong><?= eProfil(ucfirst($user['role'])) ?></strong></article>
                    </div>
                </section>
            <?php else: ?>
            <article class="card" style="max-width:900px;padding:24px;">
                <form class="form-grid" method="post" action="profil.php?edit=1">
                    <input type="hidden" name="csrf_token" value="<?= eProfil($_SESSION['csrf_token']) ?>">
                    <div class="field"><label for="nom">Nom *</label><input id="nom" name="nom" minlength="2" maxlength="100" required value="<?= eProfil($profileValues['nom']) ?>"><?php if (isset($errors['nom'])): ?><small class="field-error"><?= eProfil($errors['nom']) ?></small><?php endif; ?></div>
                    <div class="field"><label for="prenom">Prenom *</label><input id="prenom" name="prenom" minlength="2" maxlength="100" required value="<?= eProfil($profileValues['prenom']) ?>"><?php if (isset($errors['prenom'])): ?><small class="field-error"><?= eProfil($errors['prenom']) ?></small><?php endif; ?></div>
                    <div class="field"><label for="email">Email *</label><input id="email" name="email" type="email" maxlength="180" required value="<?= eProfil($profileValues['email']) ?>"><?php if (isset($errors['email'])): ?><small class="field-error"><?= eProfil($errors['email']) ?></small><?php endif; ?></div>
                    <div class="field"><label for="telephone">Telephone *</label><input id="telephone" name="telephone" type="tel" maxlength="30" pattern="\+?[0-9][0-9 .-]{7,29}" required value="<?= eProfil($profileValues['telephone']) ?>"><?php if (isset($errors['telephone'])): ?><small class="field-error"><?= eProfil($errors['telephone']) ?></small><?php endif; ?></div>
                    <div class="field"><label for="ville">Ville *</label><input id="ville" name="ville" minlength="2" maxlength="100" required value="<?= eProfil($profileValues['ville']) ?>"><?php if (isset($errors['ville'])): ?><small class="field-error"><?= eProfil($errors['ville']) ?></small><?php endif; ?></div>
                    <div class="field"><label>Role</label><input value="<?= eProfil($user['role']) ?>" disabled></div>
                    <div class="field"><label for="mot_de_passe">Nouveau mot de passe</label><input id="mot_de_passe" name="mot_de_passe" type="password" minlength="8" autocomplete="new-password"><?php if (isset($errors['mot_de_passe'])): ?><small class="field-error"><?= eProfil($errors['mot_de_passe']) ?></small><?php endif; ?></div>
                    <div class="field"><label for="mot_de_passe_confirmation">Confirmation</label><input id="mot_de_passe_confirmation" name="mot_de_passe_confirmation" type="password" minlength="8" autocomplete="new-password"><?php if (isset($errors['mot_de_passe_confirmation'])): ?><small class="field-error"><?= eProfil($errors['mot_de_passe_confirmation']) ?></small><?php endif; ?></div>
                    <div class="form-actions field-full"><a class="button neutral" href="profil.php">Annuler</a><button type="submit" class="button">Enregistrer mon profil</button></div>
                </form>
            </article>
            <?php endif; ?>
            <?php endif; ?>
        </main>
    </div>
</div>
</body>
</html>
