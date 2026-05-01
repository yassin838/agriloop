<?php

declare(strict_types=1);

require_once __DIR__ . '/../model/AssociationBesoin.php';

final class AssociationBesoinController
{
    public function __construct(private AssociationBesoin $besoin)
    {
    }

    public function index(int $associationId): array
    {
        return $this->besoin->allWithProgress($associationId);
    }

    public function activeWithProgress(): array
    {
        return $this->besoin->activeWithProgress();
    }

    public function find(int $associationId, int $id): ?array
    {
        return $this->besoin->find($associationId, $id);
    }

    public function save(int $associationId, array $input, ?int $userId = null): array
    {
        $errors = [];
        $id = filter_var($input['id'] ?? 0, FILTER_VALIDATE_INT);
        $product = preg_replace('/\s+/u', ' ', trim((string) ($input['produit'] ?? '')));
        $quantity = filter_var($input['quantite_demandee_kg'] ?? null, FILTER_VALIDATE_FLOAT);

        if ($id === false || $id < 0) {
            $errors['id'] = 'Identifiant de besoin invalide.';
        }
        if (mb_strlen($product) < 2 || mb_strlen($product) > 100) {
            $errors['produit'] = 'Le produit doit contenir entre 2 et 100 caracteres.';
        }
        if ($quantity === false || $quantity <= 0 || $quantity > 1000000) {
            $errors['quantite_demandee_kg'] = 'La quantite demandee doit etre entre 0,1 et 1 000 000 kg.';
        }
        if ($errors) {
            return ['success' => false, 'errors' => $errors];
        }

        try {
            $needId = $this->besoin->save(
                $associationId,
                (int) $id,
                $product,
                (float) $quantity,
                $userId
            );
            return ['success' => true, 'id' => $needId];
        } catch (DomainException $exception) {
            return ['success' => false, 'errors' => ['besoin' => $exception->getMessage()]];
        }
    }

    public function delete(int $associationId, int $id): array
    {
        try {
            $deleted = $this->besoin->delete($associationId, $id);
            return [
                'success' => $deleted,
                'errors' => $deleted ? [] : ['besoin' => 'Ce besoin est introuvable.'],
            ];
        } catch (DomainException $exception) {
            return ['success' => false, 'errors' => ['besoin' => $exception->getMessage()]];
        }
    }
}
