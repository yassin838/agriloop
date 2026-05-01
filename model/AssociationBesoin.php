<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/Database.php';

final class AssociationBesoin
{
    public function __construct(private PDO $pdo)
    {
    }

    public static function createWithDatabase(): self
    {
        return new self(Database::getConnexion());
    }

    public function allWithProgress(int $associationId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT n.id, n.produit, n.quantite_demandee_kg,
                    COALESCE(SUM(CASE WHEN d.statut = "confirme" THEN d.quantite ELSE 0 END), 0) AS quantite_recue_kg,
                    COALESCE(SUM(CASE WHEN d.statut = "en_attente" THEN d.quantite ELSE 0 END), 0) AS quantite_reservee_kg
             FROM association_besoin n
             LEFT JOIN don d
               ON d.id_association = n.id_association
              AND d.produit = n.produit
              AND d.statut IN ("en_attente", "confirme")
             WHERE n.id_association = :association_id
             GROUP BY n.id, n.produit, n.quantite_demandee_kg
             ORDER BY n.produit'
        );
        $stmt->execute(['association_id' => $associationId]);

        return $stmt->fetchAll();
    }

    public function activeWithProgress(): array
    {
        $stmt = $this->pdo->query(
            'SELECT a.id AS association_id, a.nom AS association_nom,
                    n.id, n.produit, n.quantite_demandee_kg,
                    COALESCE(SUM(CASE WHEN d.statut = "confirme" THEN d.quantite ELSE 0 END), 0) AS quantite_recue_kg,
                    COALESCE(SUM(CASE WHEN d.statut = "en_attente" THEN d.quantite ELSE 0 END), 0) AS quantite_reservee_kg
             FROM association a
             LEFT JOIN association_besoin n ON n.id_association = a.id
             LEFT JOIN don d
               ON d.id_association = a.id
              AND d.produit = n.produit
              AND d.statut IN ("en_attente", "confirme")
             WHERE a.statut = "active"
             GROUP BY a.id, a.nom, n.id, n.produit, n.quantite_demandee_kg
             ORDER BY a.nom, n.produit'
        );

        return $stmt->fetchAll();
    }

    public function find(int $associationId, int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, produit, quantite_demandee_kg
             FROM association_besoin
             WHERE id_association = :association_id AND id = :id'
        );
        $stmt->execute(['association_id' => $associationId, 'id' => $id]);
        $result = $stmt->fetch();

        return $result ?: null;
    }

    public function save(int $associationId, int $id, string $product, float $quantity, ?int $userId = null): int
    {
        $this->pdo->beginTransaction();

        try {
            $this->lockAssociation($associationId, $userId);
            if ($id > 0) {
                $needStmt = $this->pdo->prepare(
                    'SELECT produit FROM association_besoin
                     WHERE id_association = :association_id AND id = :id
                     FOR UPDATE'
                );
                $needStmt->execute(['association_id' => $associationId, 'id' => $id]);
                $currentProduct = $needStmt->fetchColumn();
                if ($currentProduct === false) {
                    throw new DomainException('Ce besoin n existe plus.');
                }

                if (mb_strtolower((string) $currentProduct) !== mb_strtolower($product)) {
                    $linked = $this->pdo->prepare(
                        'SELECT COUNT(*) FROM don
                         WHERE id_association = :association_id
                           AND produit = :product
                           AND statut IN ("en_attente", "confirme")'
                    );
                    $linked->execute(['association_id' => $associationId, 'product' => $currentProduct]);
                    if ((int) $linked->fetchColumn() > 0) {
                        throw new DomainException('Le produit ne peut pas etre change tant que des dons sont recus ou reserves.');
                    }
                }

                $duplicate = $this->pdo->prepare(
                    'SELECT 1 FROM association_besoin
                     WHERE id_association = :association_id
                       AND LOWER(produit) = LOWER(:product)
                       AND id <> :need_id
                     LIMIT 1'
                );
                $duplicate->execute([
                    'association_id' => $associationId,
                    'product' => $product,
                    'need_id' => $id,
                ]);
                if ($duplicate->fetchColumn()) {
                    throw new DomainException('Un besoin existe deja pour ce produit.');
                }

                $reserved = $this->reservedQuantity($associationId, $product);
                if ($quantity + 0.001 < $reserved) {
                    throw new DomainException(sprintf(
                        'Le besoin ne peut pas etre inferieur aux %.2f kg deja recus ou reserves.',
                        $reserved
                    ));
                }

                $update = $this->pdo->prepare(
                    'UPDATE association_besoin
                     SET produit = :product, quantite_demandee_kg = :quantity
                     WHERE id_association = :association_id AND id = :id'
                );
                $update->execute([
                    'product' => $product,
                    'quantity' => $quantity,
                    'association_id' => $associationId,
                    'id' => $id,
                ]);
                $needId = $id;
            } else {
                $duplicate = $this->pdo->prepare(
                    'SELECT 1 FROM association_besoin
                     WHERE id_association = :association_id AND LOWER(produit) = LOWER(:product)
                     LIMIT 1'
                );
                $duplicate->execute(['association_id' => $associationId, 'product' => $product]);
                if ($duplicate->fetchColumn()) {
                    throw new DomainException('Un besoin existe deja pour ce produit.');
                }

                $insert = $this->pdo->prepare(
                    'INSERT INTO association_besoin (id_association, produit, quantite_demandee_kg)
                     VALUES (:association_id, :product, :quantity)'
                );
                $insert->execute([
                    'association_id' => $associationId,
                    'product' => $product,
                    'quantity' => $quantity,
                ]);
                $needId = (int) $this->pdo->lastInsertId();
            }

            $this->syncLegacyNeedTotal($associationId);
            $this->pdo->commit();

            return $needId;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function delete(int $associationId, int $id): bool
    {
        $this->pdo->beginTransaction();

        try {
            $this->lockAssociation($associationId);
            $needStmt = $this->pdo->prepare(
                'SELECT produit FROM association_besoin
                 WHERE id_association = :association_id AND id = :id
                 FOR UPDATE'
            );
            $needStmt->execute(['association_id' => $associationId, 'id' => $id]);
            $product = $needStmt->fetchColumn();
            if ($product === false) {
                $this->pdo->commit();
                return false;
            }

            $pending = $this->pdo->prepare(
                'SELECT COUNT(*) FROM don
                 WHERE id_association = :association_id
                   AND produit = :product
                   AND statut IN ("en_attente", "confirme")'
            );
            $pending->execute(['association_id' => $associationId, 'product' => $product]);
            if ((int) $pending->fetchColumn() > 0) {
                throw new DomainException('Ce besoin ne peut pas etre supprime tant qu il existe des dons recus ou reserves.');
            }

            $delete = $this->pdo->prepare(
                'DELETE FROM association_besoin WHERE id_association = :association_id AND id = :id'
            );
            $delete->execute(['association_id' => $associationId, 'id' => $id]);
            $this->syncLegacyNeedTotal($associationId);
            $this->pdo->commit();

            return $delete->rowCount() > 0;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function lockAssociation(int $associationId, ?int $userId = null): void
    {
        $sql = 'SELECT id FROM association WHERE id = :id';
        $params = ['id' => $associationId];
        if ($userId !== null) {
            $sql .= ' AND id_user = :user_id AND statut IN ("en_attente", "active")';
            $params['user_id'] = $userId;
        }
        $stmt = $this->pdo->prepare($sql . ' FOR UPDATE');
        $stmt->execute($params);
        if ($stmt->fetchColumn() === false) {
            throw new DomainException(
                $userId === null
                    ? 'Association introuvable.'
                    : 'Association introuvable ou non modifiable.'
            );
        }
    }

    private function reservedQuantity(int $associationId, string $product): float
    {
        $stmt = $this->pdo->prepare(
            'SELECT COALESCE(SUM(quantite), 0)
             FROM don
             WHERE id_association = :association_id
               AND produit = :product
               AND statut IN ("en_attente", "confirme")'
        );
        $stmt->execute(['association_id' => $associationId, 'product' => $product]);

        return (float) $stmt->fetchColumn();
    }

    private function syncLegacyNeedTotal(int $associationId): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE association
             SET besoin_kg = (
                 SELECT COALESCE(SUM(quantite_demandee_kg), 0)
                 FROM association_besoin
                 WHERE id_association = :need_association_id
             )
             WHERE id = :association_id'
        );
        $stmt->execute([
            'need_association_id' => $associationId,
            'association_id' => $associationId,
        ]);
    }
}
