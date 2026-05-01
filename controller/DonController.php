<?php

declare(strict_types=1);

require_once __DIR__ . '/../model/Don.php';

final class DonController
{
    public function __construct(private Don $don)
    {
    }

    public function index(array $filters = []): array
    {
        $this->don->expirePending();
        return $this->don->allWithJointure($this->normalizeFilters($filters));
    }

    public function stats(array $filters = []): array
    {
        return $this->don->stats($this->normalizeFilters($filters));
    }

    public function farmerOverview(int $userId, array $filters = []): array
    {
        $this->don->expirePending();
        $filters = $this->normalizeFilters($filters);
        return [
            'history' => $this->don->historyForUser($userId, $filters),
            'stats' => $this->don->statsForUser($userId, $filters),
        ];
    }

    public function normalizeFilters(array $input): array
    {
        $statut = (string) ($input['statut'] ?? '');
        if (!in_array($statut, ['en_attente', 'confirme', 'annule', 'expire'], true)) {
            $statut = '';
        }
        $sort = (string) ($input['sort'] ?? 'created_desc');
        if (!in_array($sort, [
            'created_desc', 'created_asc', 'date_asc', 'date_desc',
            'quantity_asc', 'quantity_desc', 'product_asc', 'status_asc',
        ], true)) {
            $sort = 'created_desc';
        }

        return [
            'statut' => $statut,
            'q' => mb_substr(trim((string) ($input['q'] ?? '')), 0, 100),
            'date_from' => $this->validDate((string) ($input['date_from'] ?? '')),
            'date_to' => $this->validDate((string) ($input['date_to'] ?? '')),
            'sort' => $sort,
        ];
    }

    public function find(int $id): ?array
    {
        return $this->don->find($id);
    }

    public function findForUser(int $id, int $userId): ?array
    {
        if ($userId <= 0) {
            return null;
        }
        $this->don->expirePending();
        return $this->don->findForUser($id, $userId);
    }

    public function associationsActives(): array
    {
        return $this->don->associationsActives();
    }

    public function produitsDemandesActifs(): array
    {
        return $this->don->produitsDemandesActifs();
    }

    public function produitsDemandesParAssociation(): array
    {
        return $this->don->produitsDemandesParAssociation();
    }

    public function store(array $input): array
    {
        $errors = $this->validate($input);
        $userId = filter_var($input['id_user'] ?? null, FILTER_VALIDATE_INT);
        if ($userId === false || $userId <= 0) {
            $errors['id_user'] = 'Utilisateur invalide.';
        }
        $associationId = filter_var($input['id_association'] ?? 0, FILTER_VALIDATE_INT);
        if ($associationId === false || $associationId < 0) {
            $errors['id_association'] = 'Choisissez une association valide ou la repartition automatique.';
        } elseif ($associationId > 0 && !$this->don->associationEstActive((int) $associationId)) {
            $errors['id_association'] = 'Choisissez une association active.';
        }
        if ($errors) {
            return ['success' => false, 'errors' => $errors];
        }

        try {
            $donation = [
                'quantite' => (float) $input['quantite'],
                'produit' => $this->normalizeProduct((string) $input['produit']),
                'date_retrait' => $input['date_retrait'],
                'date_consommation' => $input['date_consommation'],
                'remarque' => trim((string) ($input['remarque'] ?? '')),
                'id_user' => (int) $userId,
            ];
            $allocations = $associationId > 0
                ? [$this->don->createForAssociation($donation, (int) $associationId)]
                : $this->don->createDistributed($donation);
        } catch (DomainException $exception) {
            return ['success' => false, 'errors' => ['distribution' => $exception->getMessage()]];
        }

        return ['success' => true, 'allocations' => $allocations];
    }

    public function updateForUser(int $id, int $userId, array $input): array
    {
        if ($userId <= 0) {
            return ['success' => false, 'errors' => ['don' => 'Utilisateur invalide.']];
        }
        $donation = $this->findForUser($id, $userId);
        if (!$donation || $donation['statut'] !== 'en_attente') {
            return ['success' => false, 'errors' => ['don' => 'Don introuvable ou non modifiable.']];
        }

        $errors = $this->validate($input, true);
        if ($errors) {
            return ['success' => false, 'errors' => $errors];
        }

        try {
            $updated = $this->don->updateForUser($id, $userId, [
                'quantite' => (float) $input['quantite'],
                'produit' => $this->normalizeProduct((string) $input['produit']),
                'date_retrait' => $input['date_retrait'],
                'date_consommation' => $input['date_consommation'],
                'remarque' => trim((string) ($input['remarque'] ?? '')),
                'id_association' => (int) $input['id_association'],
            ]);

            return $updated
                ? ['success' => true]
                : ['success' => false, 'errors' => ['don' => 'Don introuvable ou non autorise.']];
        } catch (DomainException $exception) {
            return ['success' => false, 'errors' => ['don' => $exception->getMessage()]];
        }
    }

    public function cancelForUser(int $id, int $userId): array
    {
        try {
            $cancelled = $this->don->cancelForUser($id, $userId);
            return $cancelled
                ? ['success' => true]
                : ['success' => false, 'errors' => ['don' => 'Don introuvable ou non autorise.']];
        } catch (DomainException $exception) {
            return ['success' => false, 'errors' => ['don' => $exception->getMessage()]];
        }
    }

    public function confirm(int $id): array
    {
        try {
            return ['success' => $this->don->confirm($id)];
        } catch (DomainException $exception) {
            return ['success' => false, 'error' => $exception->getMessage()];
        }
    }

    public function delete(int $id): array
    {
        return ['success' => $this->don->delete($id)];
    }

    private function validate(array $input, bool $requireAssociation = false): array
    {
        $errors = [];
        $quantite = filter_var($input['quantite'] ?? null, FILTER_VALIDATE_FLOAT);
        $produit = $this->normalizeProduct((string) ($input['produit'] ?? ''));
        $date = (string) ($input['date_retrait'] ?? '');
        $dateConsommation = (string) ($input['date_consommation'] ?? '');

        if ($quantite === false || $quantite <= 0 || $quantite > 1000000) {
            $errors['quantite'] = 'La quantite doit etre un nombre positif inferieur ou egal a 1 000 000.';
        }
        if (mb_strlen($produit) < 2 || mb_strlen($produit) > 100) {
            $errors['produit'] = 'Le produit doit contenir entre 2 et 100 caracteres.';
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $errors['date_retrait'] = 'Saisissez une date valide.';
        } else {
            [$year, $month, $day] = array_map('intval', explode('-', $date));
            if (!checkdate($month, $day, $year)) {
                $errors['date_retrait'] = 'Saisissez une date valide.';
            } elseif ($date < date('Y-m-d')) {
                $errors['date_retrait'] = 'La date de retrait doit etre aujourd hui ou ulterieure.';
            }
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateConsommation)) {
            $errors['date_consommation'] = 'Saisissez une date de consommation valide.';
        } else {
            [$year, $month, $day] = array_map('intval', explode('-', $dateConsommation));
            if (!checkdate($month, $day, $year)) {
                $errors['date_consommation'] = 'Saisissez une date de consommation valide.';
            } elseif (!isset($errors['date_retrait']) && $dateConsommation < $date) {
                $errors['date_consommation'] = 'La date de consommation doit etre le jour du retrait ou apres.';
            }
        }
        if ($requireAssociation) {
            $associationId = filter_var($input['id_association'] ?? null, FILTER_VALIDATE_INT);
            if ($associationId === false || $associationId <= 0) {
                $errors['id_association'] = 'Choisissez une association.';
            } elseif (!$this->don->associationEstActive($associationId)) {
                $errors['id_association'] = 'Choisissez une association active.';
            }
        }
        if (mb_strlen((string) ($input['remarque'] ?? '')) > 1000) {
            $errors['remarque'] = 'La remarque ne doit pas depasser 1000 caracteres.';
        }

        return $errors;
    }

    private function validDate(string $date): string
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return '';
        }

        [$year, $month, $day] = array_map('intval', explode('-', $date));
        return checkdate($month, $day, $year) ? $date : '';
    }

    private function normalizeProduct(string $product): string
    {
        return (string) preg_replace('/\s+/u', ' ', trim($product));
    }
}
