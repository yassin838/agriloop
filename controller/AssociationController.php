<?php

declare(strict_types=1);

require_once __DIR__ . '/../model/Association.php';

final class AssociationController
{
    public function __construct(private Association $association)
    {
    }

    public function index(array $filters = []): array
    {
        return $this->association->all($this->normalizeFilters($filters));
    }

    public function forUser(int $userId, array $filters = []): array
    {
        return $userId > 0
            ? $this->association->allForUser($userId, $this->normalizeFilters($filters))
            : [];
    }

    public function statistics(array $filters = [], ?int $userId = null): array
    {
        return $this->association->statistics($this->normalizeFilters($filters), $userId);
    }

    public function normalizeFilters(array $input): array
    {
        $status = (string) ($input['statut'] ?? '');
        if (!in_array($status, ['en_attente', 'active', 'inactive'], true)) {
            $status = '';
        }
        $sort = (string) ($input['sort'] ?? 'created_desc');
        if (!in_array($sort, [
            'created_desc', 'created_asc', 'name_asc', 'name_desc',
            'status_asc', 'capacity_desc', 'need_desc',
        ], true)) {
            $sort = 'created_desc';
        }

        return [
            'q' => mb_substr(trim((string) ($input['q'] ?? '')), 0, 100),
            'statut' => $status,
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
        return $this->association->find($id);
    }

    public function findForUser(int $id, int $userId): ?array
    {
        return $userId > 0 ? $this->association->findForUser($id, $userId) : null;
    }

    public function store(array $input): array
    {
        $errors = $this->validate($input, true);
        $email = strtolower(trim((string) ($input['email'] ?? '')));

        if ($email !== '' && $this->association->emailExists($email)) {
            $errors['email'] = 'Cette adresse email est deja utilisee.';
        }

        if ($errors) {
            return ['success' => false, 'errors' => $errors];
        }

        $id = $this->association->create([
            'nom' => trim((string) $input['nom']),
            'domaine' => trim((string) $input['domaine']),
            'ville' => trim((string) $input['ville']),
            'telephone' => trim((string) $input['telephone']),
            'email' => $email,
            'responsable' => trim((string) $input['responsable']),
            'produit_demande' => $this->normalizeProduct((string) $input['produit_demande']),
            'quantite_demandee_kg' => (float) $input['quantite_demandee_kg'],
            'statut' => 'en_attente',
            'id_user' => $input['id_user'] ?? null,
        ]);

        return ['success' => true, 'id' => $id];
    }

    public function updateForUser(int $id, int $userId, array $input): array
    {
        if ($userId <= 0) {
            return ['success' => false, 'errors' => ['association' => 'Utilisateur invalide.']];
        }
        $association = $this->association->findForUser($id, $userId);
        if (!$association || !in_array($association['statut'], ['en_attente', 'active'], true)) {
            return ['success' => false, 'errors' => ['association' => 'Association introuvable ou non modifiable.']];
        }

        $errors = $this->validate($input);
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        $capacity = filter_var($input['capacite_kg'] ?? null, FILTER_VALIDATE_FLOAT);
        $goal = filter_var($input['objectif_mensuel_kg'] ?? null, FILTER_VALIDATE_FLOAT);
        if ($email !== '' && $this->association->emailExists($email, $id)) {
            $errors['email'] = 'Cette adresse email est deja utilisee.';
        }
        if ($capacity === false || $capacity < 0 || $capacity > 1000000) {
            $errors['capacite_kg'] = 'La capacite mensuelle doit etre entre 0 et 1 000 000 kg.';
        } elseif ($capacity + 0.001 < $this->association->maximumUpcomingMonthlyCapacityUsed($id)) {
            $errors['capacite_kg'] = 'La capacite ne peut pas etre inferieure aux dons deja recus ou reserves pour un mois en cours ou futur.';
        }
        if ($goal === false || $goal < 0 || $goal > 1000000) {
            $errors['objectif_mensuel_kg'] = 'L objectif mensuel doit etre entre 0 et 1 000 000 kg.';
        }
        if ($errors) {
            return ['success' => false, 'errors' => $errors];
        }

        try {
            $updated = $this->association->updateForUser($id, $userId, [
                'nom' => trim((string) $input['nom']),
                'domaine' => trim((string) $input['domaine']),
                'ville' => trim((string) $input['ville']),
                'telephone' => trim((string) $input['telephone']),
                'email' => $email,
                'responsable' => trim((string) $input['responsable']),
                'capacite_kg' => (float) $capacity,
                'objectif_mensuel_kg' => (float) $goal,
            ]);
        } catch (DomainException $exception) {
            return ['success' => false, 'errors' => ['association' => $exception->getMessage()]];
        }

        return $updated
            ? ['success' => true]
            : ['success' => false, 'errors' => ['association' => 'Association introuvable ou non modifiable.']];
    }

    public function cancelForUser(int $id, int $userId): array
    {
        try {
            $cancelled = $this->association->cancelForUser($id, $userId);
            return $cancelled
                ? ['success' => true]
                : ['success' => false, 'errors' => ['association' => 'Association introuvable ou deja annulee.']];
        } catch (DomainException $exception) {
            return ['success' => false, 'errors' => ['association' => $exception->getMessage()]];
        }
    }

    public function accept(int $id): array
    {
        return ['success' => $this->association->accept($id)];
    }

    public function delete(int $id): array
    {
        try {
            $deleted = $this->association->delete($id);
            return ['success' => $deleted];
        } catch (PDOException $exception) {
            return [
                'success' => false,
                'errors' => ['association' => 'Impossible de supprimer: des dons sont lies a cette association.'],
            ];
        }
    }

    private function validate(array $input, bool $requireInitialNeed = false): array
    {
        $errors = [];
        $nom = trim((string) ($input['nom'] ?? ''));
        $domaine = trim((string) ($input['domaine'] ?? ''));
        $ville = trim((string) ($input['ville'] ?? ''));
        $telephone = trim((string) ($input['telephone'] ?? ''));
        $email = trim((string) ($input['email'] ?? ''));
        $responsable = trim((string) ($input['responsable'] ?? ''));

        if (mb_strlen($nom) < 3 || mb_strlen($nom) > 150) {
            $errors['nom'] = 'Le nom doit contenir entre 3 et 150 caracteres.';
        }
        if ($domaine === '') {
            $errors['domaine'] = 'Choisissez un domaine d activite.';
        }
        if ($ville === '') {
            $errors['ville'] = 'Choisissez une ville.';
        }
        if (!preg_match('/^\+?[0-9][0-9 .-]{7,29}$/', $telephone)) {
            $errors['telephone'] = 'Saisissez un numero de telephone valide.';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 180) {
            $errors['email'] = 'Saisissez une adresse email valide.';
        }
        if (mb_strlen($responsable) < 3 || mb_strlen($responsable) > 150) {
            $errors['responsable'] = 'Le responsable doit contenir entre 3 et 150 caracteres.';
        }
        if ($requireInitialNeed) {
            $product = $this->normalizeProduct((string) ($input['produit_demande'] ?? ''));
            $requestedQuantity = filter_var($input['quantite_demandee_kg'] ?? null, FILTER_VALIDATE_FLOAT);
            if (mb_strlen($product) < 2 || mb_strlen($product) > 100) {
                $errors['produit_demande'] = 'Le produit demande doit contenir entre 2 et 100 caracteres.';
            }
            if ($requestedQuantity === false || $requestedQuantity <= 0 || $requestedQuantity > 1000000) {
                $errors['quantite_demandee_kg'] = 'La quantite demandee doit etre entre 0,1 et 1 000 000 kg.';
            }
        }

        return $errors;
    }

    private function normalizeProduct(string $product): string
    {
        return (string) preg_replace('/\s+/u', ' ', trim($product));
    }
}
