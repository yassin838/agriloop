<?php

declare(strict_types=1);

require_once __DIR__ . '/../model/Utilisateur.php';

final class UtilisateurController
{
    public function __construct(private Utilisateur $utilisateur)
    {
    }

    public function register(array $input): array
    {
        $errors = [];
        $nom = trim((string) ($input['nom'] ?? ''));
        $prenom = trim((string) ($input['prenom'] ?? ''));
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        $telephone = trim((string) ($input['telephone'] ?? ''));
        $ville = trim((string) ($input['ville'] ?? ''));
        $password = (string) ($input['mot_de_passe'] ?? '');
        $passwordConfirm = (string) ($input['mot_de_passe_confirmation'] ?? '');
        $role = (string) ($input['role'] ?? '');

        if (mb_strlen($nom) < 2 || mb_strlen($nom) > 100) {
            $errors['nom'] = 'Le nom doit contenir entre 2 et 100 caracteres.';
        }
        if (mb_strlen($prenom) < 2 || mb_strlen($prenom) > 100) {
            $errors['prenom'] = 'Le prenom doit contenir entre 2 et 100 caracteres.';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 180) {
            $errors['email'] = 'Saisissez une adresse email valide.';
        } elseif (strtolower($email) === 'admin.agriloop@agriloop.tn') {
            $errors['email'] = 'Cet email est reserve au compte administrateur.';
        } elseif ($this->utilisateur->emailExists($email)) {
            $errors['email'] = 'Cette adresse email est deja utilisee.';
        }
        if (!preg_match('/^\+?[0-9][0-9 .-]{7,29}$/', $telephone)) {
            $errors['telephone'] = 'Saisissez un numero de telephone valide.';
        }
        if (mb_strlen($ville) < 2 || mb_strlen($ville) > 100) {
            $errors['ville'] = 'Saisissez une ville valide.';
        }
        if (!in_array($role, ['agriculteur', 'acheteur'], true)) {
            $errors['role'] = 'Choisissez un role valide.';
        }
        if (mb_strlen($password) < 8) {
            $errors['mot_de_passe'] = 'Le mot de passe doit contenir au moins 8 caracteres.';
        } elseif ($password !== $passwordConfirm) {
            $errors['mot_de_passe_confirmation'] = 'Les mots de passe ne correspondent pas.';
        }

        if ($errors) {
            return ['success' => false, 'errors' => $errors];
        }

        $id = $this->utilisateur->create([
            'nom' => $nom,
            'prenom' => $prenom,
            'email' => $email,
            'mot_de_passe' => $password,
            'telephone' => $telephone,
            'ville' => $ville,
            'role' => $role,
        ]);

        return ['success' => true, 'id' => $id];
    }

    public function login(string $email, string $password): array
    {
        $user = $this->utilisateur->findByEmail($email);
        if (!$user || !password_verify($password, (string) $user['mot_de_passe'])) {
            return [
                'success' => false,
                'errors' => ['identifiants' => 'Email ou mot de passe incorrect.'],
            ];
        }
        if ((int) ($user['actif'] ?? 1) !== 1) {
            return [
                'success' => false,
                'errors' => ['identifiants' => 'Ce compte est desactive. Contactez l administrateur.'],
            ];
        }

        return ['success' => true, 'user' => $user];
    }

    public function all(array $filters = []): array
    {
        return $this->utilisateur->findAll($this->normalizeFilters($filters));
    }

    public function statistics(array $filters = []): array
    {
        return $this->utilisateur->statistics($this->normalizeFilters($filters));
    }

    public function normalizeFilters(array $input): array
    {
        $role = (string) ($input['role'] ?? '');
        if (!in_array($role, ['agriculteur', 'acheteur', 'administrateur'], true)) {
            $role = '';
        }
        $active = (string) ($input['actif'] ?? '');
        if (!in_array($active, ['actif', 'inactif'], true)) {
            $active = '';
        }
        $sort = (string) ($input['sort'] ?? 'created_desc');
        if (!in_array($sort, [
            'created_desc', 'created_asc', 'name_asc', 'name_desc',
            'email_asc', 'role_asc',
        ], true)) {
            $sort = 'created_desc';
        }

        return [
            'q' => mb_substr(trim((string) ($input['q'] ?? '')), 0, 100),
            'role' => $role,
            'actif' => $active,
            'date_from' => $this->validDate((string) ($input['date_from'] ?? '')),
            'date_to' => $this->validDate((string) ($input['date_to'] ?? '')),
            'sort' => $sort,
        ];
    }

    private function validDate(string $value): string
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date && $date->format('Y-m-d') === $value ? $value : '';
    }

    public function find(int $id): ?array
    {
        return $id > 0 ? $this->utilisateur->findById($id) : null;
    }

    public function ecoStatistics(int $id): ?array
    {
        return $this->utilisateur->ecoStatistics($id);
    }

    public function ecoRanking(): array
    {
        $ranking = $this->utilisateur->ecoRanking();
        foreach ($ranking as $index => &$farmer) {
            $farmer['rang'] = $index + 1;
        }
        unset($farmer);

        return $ranking;
    }

    public function createByAdmin(array $input): array
    {
        $nom = trim((string) ($input['nom'] ?? ''));
        $prenom = trim((string) ($input['prenom'] ?? ''));
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        $telephone = trim((string) ($input['telephone'] ?? ''));
        $ville = trim((string) ($input['ville'] ?? ''));
        $role = (string) ($input['role'] ?? '');
        $password = (string) ($input['mot_de_passe'] ?? '');
        $errors = [];

        if (mb_strlen($nom) < 2 || mb_strlen($nom) > 100) {
            $errors['nom'] = 'Le nom doit contenir entre 2 et 100 caracteres.';
        }
        if (mb_strlen($prenom) < 2 || mb_strlen($prenom) > 100) {
            $errors['prenom'] = 'Le prenom doit contenir entre 2 et 100 caracteres.';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 180) {
            $errors['email'] = 'Saisissez une adresse email valide.';
        } elseif ($this->utilisateur->emailExists($email)) {
            $errors['email'] = 'Cette adresse email est deja utilisee.';
        }
        if (!preg_match('/^\+?[0-9][0-9 .-]{7,29}$/', $telephone)) {
            $errors['telephone'] = 'Saisissez un numero de telephone valide.';
        }
        if (mb_strlen($ville) < 2 || mb_strlen($ville) > 100) {
            $errors['ville'] = 'Saisissez une ville valide.';
        }
        if (!in_array($role, ['agriculteur', 'acheteur', 'administrateur'], true)) {
            $errors['role'] = 'Choisissez un role valide.';
        }
        if (mb_strlen($password) < 8) {
            $errors['mot_de_passe'] = 'Le mot de passe doit contenir au moins 8 caracteres.';
        }
        if ($errors) {
            return ['success' => false, 'errors' => $errors];
        }

        $id = $this->utilisateur->create([
            'nom' => $nom,
            'prenom' => $prenom,
            'email' => $email,
            'mot_de_passe' => $password,
            'telephone' => $telephone,
            'ville' => $ville,
            'role' => $role,
        ]);
        return ['success' => true, 'id' => $id];
    }

    public function delete(int $id, int $currentUserId): array
    {
        if ($id <= 0) {
            return ['success' => false, 'errors' => ['utilisateur' => 'Utilisateur introuvable.']];
        }
        if ($id === $currentUserId) {
            return ['success' => false, 'errors' => ['utilisateur' => 'Vous ne pouvez pas supprimer votre propre compte.']];
        }

        try {
            $deleted = $this->utilisateur->delete($id);
        } catch (DomainException $exception) {
            return ['success' => false, 'errors' => ['utilisateur' => $exception->getMessage()]];
        } catch (PDOException $exception) {
            return [
                'success' => false,
                'errors' => ['utilisateur' => 'Suppression impossible : des donnees peuvent etre liees a ce compte. Verifiez les liens puis reessayez.'],
            ];
        }

        return $deleted
            ? ['success' => true]
            : ['success' => false, 'errors' => ['utilisateur' => 'Suppression impossible.']];
    }

    public function updateProfile(int $id, array $input): array
    {
        $user = $this->utilisateur->findById($id);
        if (!$user) {
            return ['success' => false, 'errors' => ['profil' => 'Utilisateur introuvable.']];
        }

        $nom = trim((string) ($input['nom'] ?? ''));
        $prenom = trim((string) ($input['prenom'] ?? ''));
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        $telephone = trim((string) ($input['telephone'] ?? ''));
        $ville = trim((string) ($input['ville'] ?? ''));
        $password = (string) ($input['mot_de_passe'] ?? '');
        $passwordConfirmation = (string) ($input['mot_de_passe_confirmation'] ?? '');
        $errors = [];

        if (mb_strlen($nom) < 2 || mb_strlen($nom) > 100) {
            $errors['nom'] = 'Le nom doit contenir entre 2 et 100 caracteres.';
        }
        if (mb_strlen($prenom) < 2 || mb_strlen($prenom) > 100) {
            $errors['prenom'] = 'Le prenom doit contenir entre 2 et 100 caracteres.';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 180) {
            $errors['email'] = 'Saisissez une adresse email valide.';
        } elseif ($this->utilisateur->emailExistsExcept($id, $email)) {
            $errors['email'] = 'Cette adresse email est deja utilisee.';
        }
        if (!preg_match('/^\+?[0-9][0-9 .-]{7,29}$/', $telephone)) {
            $errors['telephone'] = 'Saisissez un numero de telephone valide.';
        }
        if (mb_strlen($ville) < 2 || mb_strlen($ville) > 100) {
            $errors['ville'] = 'Saisissez une ville valide.';
        }
        if ($password !== '' && mb_strlen($password) < 8) {
            $errors['mot_de_passe'] = 'Le nouveau mot de passe doit contenir au moins 8 caracteres.';
        } elseif ($password !== $passwordConfirmation) {
            $errors['mot_de_passe_confirmation'] = 'Les mots de passe ne correspondent pas.';
        }

        if ($errors) {
            return ['success' => false, 'errors' => $errors];
        }

        $updated = $this->utilisateur->updateProfile($id, [
            'nom' => $nom,
            'prenom' => $prenom,
            'email' => $email,
            'telephone' => $telephone,
            'ville' => $ville,
            'mot_de_passe' => $password,
        ]);
        return $updated
            ? ['success' => true]
            : ['success' => false, 'errors' => ['profil' => 'Modification impossible.']];
    }

    public function setActive(int $id, bool $active, int $currentUserId): array
    {
        if ($id === $currentUserId) {
            return ['success' => false, 'errors' => ['utilisateur' => 'Vous ne pouvez pas modifier l activation de votre propre compte.']];
        }
        try {
            $updated = $this->utilisateur->setActive($id, $active);
        } catch (DomainException $exception) {
            return ['success' => false, 'errors' => ['utilisateur' => $exception->getMessage()]];
        } catch (PDOException $exception) {
            return ['success' => false, 'errors' => ['utilisateur' => 'La modification a echoue. Reessayez.']];
        }

        return $updated
            ? ['success' => true]
            : ['success' => false, 'errors' => ['utilisateur' => 'Utilisateur introuvable ou modification impossible.']];
    }
}
