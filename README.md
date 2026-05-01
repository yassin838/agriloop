# AgriLoop

AgriLoop est un projet web PHP/MySQL developpe en equipe par quatre membres.

## Modules

- Ilyes Mami : categories et offres
- Amri Med Yassine : utilisateurs communs, associations et dons
- Belhoula Firas : avis et signalements
- Aziz Sassi : parcelles et consommations d'eau

## Socle commun deja present

- template FreshCart
- fond GettyImages-2228011090
- connexion PDO
- table utilisateur
- inscription, authentification et deconnexion
- roles agriculteur, acheteur et administrateur
- configuration XAMPP MySQL
- fichiers SQL de creation et reinitialisation
- controles HTML, JavaScript et PHP
- gestion CRUD des utilisateurs dans le back-office
- gestion des rôles et controle serveur des autorisations
- gestion sécurisée des sessions, CSRF et en-têtes HTTP

## Structure du projet

```text
config/          connexion PDO
database/        scripts SQL et installation
model/           classes metier
controller/      validations et traitements
views/frontoffice/ pages utilisateur
views/backoffice/  pages administrateur
views/assets/      template, images et JavaScript
```

## Installation locale

1. Installer le projet dans `C:\xampp\htdocs\agriloop`.
2. Demarrer Apache et MySQL dans XAMPP.
3. Executer :

```powershell
cd C:\xampp\htdocs\agriloop
C:\xampp\php\php.exe database\reset.php
```

4. Ouvrir :

```text
http://localhost/agriloop/
```

5. phpMyAdmin :

```text
http://localhost/phpmyadmin
```

## Comptes de demonstration

`database/reset.php` generates unique temporary passwords and prints them once
in the CLI after a successful reset. Save them securely; they are not stored
in the repository or displayed again. If an existing installation used older
demo credentials, change those passwords from the account profile.

## Regles d'acces

- L'agriculteur peut proposer un don.
- L'acheteur peut proposer une association.
- L'agriculteur peut modifier ou annuler uniquement ses dons en attente.
- L'acheteur peut modifier ou annuler uniquement ses associations.
- L'administrateur peut accepter les associations en attente, confirmer les dons
  en attente ou supprimer les associations et les dons. Il ne peut pas modifier
  leurs informations ni annuler ou reactiver leurs statuts.
- Les pages d'administration des utilisateurs, associations et dons proposent
  recherche, filtres, tri et statistiques; les tableaux de bord acheteur et
  agriculteur donnent les memes outils sur leurs propres historiques.

## EcoPoints, reputation et classement

- Un agriculteur gagne 1 EcoPoint par kilogramme de don confirme.
- La reputation est calculee ainsi : dons confirmes / (dons confirmes + dons
  annules) x 100. Le statut `confirme` represente un don realise dans cette
  version. Les dons en attente ne comptent pas; sans don confirme ou annule,
  la reputation est de 0 %.
- Le classement public des agriculteurs trie d'abord par EcoPoints decroissants,
  puis par reputation decroissante. Il n'affiche que les agriculteurs ayant
  au moins un don confirme ou annule; un profil sans don termine n'affiche pas
  de faux rang zero.
- Les resultats sont calcules depuis les dons dans la base; aucun score n'est
  saisi ou modifie manuellement. Le profil de l'agriculteur affiche son rang,
  ses EcoPoints et sa reputation.

## Fonctionnalites des dons

- Les dons en attente expirent apres leur date de retrait. Les pages de gestion
  les mettent a jour lorsqu'elles sont consultees; pour une expiration
  quotidienne meme sans visite, planifiez le script
  `database\expire_pending_donations.php` dans le Planificateur de taches
  Windows.
- L'historique administrateur et agriculteur comprend recherche, filtres, tri et
  statistiques calculees selon les resultats; l'administrateur dispose aussi
  d'un export PDF sans dependance Composer.
- Un agriculteur choisit un produit demande et peut soit choisir une association
  active destinataire, soit laisser le systeme repartir le don entre plusieurs
  associations. Dans les deux cas, le besoin restant et la capacite mensuelle
  sont controles; une repartition incomplete est annulee.
- Le tableau de bord agriculteur affiche uniquement son historique, ses
  statistiques et l'export PDF de ses dons.

## Fonctionnalites des associations

- L'acheteur proprietaire configure l'objectif mensuel et la capacite en kg.
  La progression du mois civil courant utilise seulement les dons confirmes
  comme quantite recue.
- La capacite maximale est mensuelle. Les dons confirmes et en attente dont la
  date de retrait tombe dans le mois consomment la capacite; elle se renouvelle
  au debut de chaque mois. Une reduction de capacite ne peut pas faire passer
  les dons deja reçus ou reserves d'un mois en cours ou futur au-dessus de la
  nouvelle limite.
- Les besoins sont suivis par produit et en kg. Le tableau de bord acheteur
  distingue les quantites demandees, recues, reservees, le reste a recevoir et
  le reste encore distribuable. Les dons ne peuvent etre distribues que vers un
  besoin correspondant.
- Lorsqu'un acheteur enregistre une association, il indique son premier produit
  demande et la quantite souhaitee. Ces informations creent le premier besoin
  produit et sont visibles dans son tableau de bord.
- Le tableau de bord acheteur affiche uniquement les associations liees a son
  compte, leur statut, leur progression mensuelle, leur capacite et leurs
  besoins produits.
- Depuis son tableau de bord, l'acheteur peut creer et modifier les besoins.
  L'administrateur consulte ces besoins en lecture seule. Un besoin avec des
  dons confirmes/reserves ne peut pas etre supprime, et son montant ne peut pas
  passer sous les quantites deja recues ou reservees.

Apres une installation deja existante, appliquer les changements de schema sans
reinitialiser les donnees :

```powershell
C:\xampp\php\php.exe database\migrate_date_consommation.php
C:\xampp\php\php.exe database\migrate_donation_features.php
C:\xampp\php\php.exe database\migrate_association_features.php
```

Pour une base existante, appliquer les migrations dans cet ordre. La migration
de date de consommation est requise uniquement si cette colonne n'existe pas
encore. Les anciens dons reçoivent le produit « Non precise »; ils ne sont pas
associes automatiquement a de nouveaux besoins par produit.

Pour l'expiration quotidienne Windows, creer une tache quotidienne qui lance
`C:\xampp\php\php.exe` avec l'argument
`C:\xampp\htdocs\agriloop\database\expire_pending_donations.php`.

## Organisation Git

`main` contient uniquement le socle commun valide :

- template
- connexion PDO
- utilisateur
- authentification
- navigation commune
- scripts de base

Chaque membre travaille dans sa branche personnelle :

```text
ilyes-mami-offres
med-yassine-amri-dons-associations
belhoula-firas-avis-signalements
aziz-sassi-parcelles-eau
```

Avant de commencer :

```powershell
git switch main
git pull origin main
git switch -c NOM-ET-NOMDUMODULE
```

Chaque membre ne doit modifier que son module, sauf pour un fichier commun
coordonne avec toute l'equipe.

Avant un merge :

```powershell
C:\xampp\php\php.exe -l fichier.php
git diff
git status
git add .
git commit -m "Description claire"
git push -u origin NOM-ET-NOMDUMODULE
```

Ne jamais modifier directement `main`.
