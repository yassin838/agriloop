<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/Database.php';

final class Don
{
    public function __construct(private PDO $pdo)
    {
    }

    public static function createWithDatabase(): self
    {
        return new self(Database::getConnexion());
    }

    public function create(array $data): int
    {
        $this->pdo->beginTransaction();
        try {
            $associationId = (int) $data['id_association'];
            $this->lockAssociationIds([$associationId]);
            $status = (string) ($data['statut'] ?? 'en_attente');
            if (in_array($status, ['en_attente', 'confirme'], true)) {
                $this->assertAllocationAvailable(
                    $associationId,
                    (string) $data['produit'],
                    (string) $data['date_retrait'],
                    (float) $data['quantite'],
                    null,
                    true,
                    0.0
                );
            }
            $id = $this->insertDonation($data, $associationId, (float) $data['quantite']);
            $this->pdo->commit();
            return $id;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function createForAssociation(array $data, int $associationId): array
    {
        $this->pdo->beginTransaction();

        try {
            $this->lockAssociationIds([$associationId]);
            $associationStmt = $this->pdo->prepare(
                'SELECT nom FROM association WHERE id = :id AND statut = "active"'
            );
            $associationStmt->execute(['id' => $associationId]);
            $associationName = $associationStmt->fetchColumn();
            if ($associationName === false) {
                throw new DomainException('Seules les associations actives peuvent recevoir un don.');
            }

            $quantity = (float) $data['quantite'];
            $this->assertAllocationAvailable(
                $associationId,
                (string) $data['produit'],
                (string) $data['date_retrait'],
                $quantity,
                null,
                true,
                0.0
            );
            $id = $this->insertDonation($data, $associationId, $quantity);
            $this->pdo->commit();

            return [
                'id' => $id,
                'association_nom' => $associationName,
                'quantite' => $quantity,
                'produit' => (string) $data['produit'],
            ];
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function allWithJointure(array $filters = []): array
    {
        $sql = 'SELECT d.*,
                       a.nom AS association_nom,
                       a.responsable AS association_responsable,
                       u.nom AS agriculteur_nom,
                       u.prenom AS agriculteur_prenom
                FROM don d
                INNER JOIN association a ON a.id = d.id_association
                INNER JOIN utilisateur u ON u.id = d.id_user';
        [$where, $params] = $this->buildFilter($filters);
        $sql .= $where;

        $sql .= $this->orderBy($filters);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    public function historyForUser(int $userId, array $filters = []): array
    {
        [$where, $params] = $this->buildFilter($filters, $userId);
        $stmt = $this->pdo->prepare(
            'SELECT d.*, a.nom AS association_nom,
                    u.nom AS agriculteur_nom, u.prenom AS agriculteur_prenom
             FROM don d
             INNER JOIN association a ON a.id = d.id_association
             INNER JOIN utilisateur u ON u.id = d.id_user'
             . $where . $this->orderBy($filters)
        );
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    public function find(int $id): ?array
    {
        $sql = 'SELECT d.*,
                       a.nom AS association_nom
                FROM don d
                INNER JOIN association a ON a.id = d.id_association
                WHERE d.id = :id';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['id' => $id]);
        $result = $stmt->fetch();

        return $result ?: null;
    }

    public function findForUser(int $id, int $userId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT d.*, a.nom AS association_nom
             FROM don d
             INNER JOIN association a ON a.id = d.id_association
             WHERE d.id = :id AND d.id_user = :user_id'
        );
        $stmt->execute(['id' => $id, 'user_id' => $userId]);
        $result = $stmt->fetch();

        return $result ?: null;
    }

    public function updateForUser(int $id, int $userId, array $data): bool
    {
        if ($userId <= 0) {
            return false;
        }

        return $this->updateRecord($id, $userId, $data);
    }

    private function updateRecord(int $id, int $userId, array $data): bool
    {
        $this->pdo->beginTransaction();
        try {
            $currentStmt = $this->pdo->prepare(
                'SELECT * FROM don WHERE id = :id AND id_user = :user_id FOR UPDATE'
            );
            $currentStmt->execute(['id' => $id, 'user_id' => $userId]);
            $current = $currentStmt->fetch();
            if (!$current) {
                $this->pdo->commit();
                return false;
            }

            if (in_array($current['statut'], ['annule', 'expire'], true)) {
                throw new DomainException('Un don annule ou expire ne peut plus etre modifie.');
            }
            if ($current['statut'] !== 'en_attente') {
                throw new DomainException('Seuls vos dons en attente peuvent etre modifies.');
            }
            if ($current['statut'] === 'en_attente' && (string) $current['date_retrait'] < date('Y-m-d')) {
                $expire = $this->pdo->prepare(
                    'UPDATE don SET statut = "expire" WHERE id = :id AND statut = "en_attente"'
                );
                $expire->execute(['id' => $id]);
                $this->pdo->commit();
                throw new DomainException('La date de retrait est passee : le don a ete expire et ne peut plus etre modifie.');
            }

            $associationId = (int) $data['id_association'];
            $product = (string) $data['produit'];
            $quantity = (float) $data['quantite'];
            $status = (string) $current['statut'];
            $this->lockAssociationIds([(int) $current['id_association'], $associationId]);

            if (in_array($status, ['en_attente', 'confirme'], true)) {
                $sameAllocation = (int) $current['id_association'] === $associationId
                    && (string) $current['produit'] === $product;
                $this->assertAllocationAvailable(
                    $associationId,
                    $product,
                    (string) $data['date_retrait'],
                    $quantity,
                    $id,
                    !$sameAllocation,
                    $sameAllocation ? (float) $current['quantite'] : 0.0
                );
            }

            $stmt = $this->pdo->prepare(
                'UPDATE don SET
                    quantite = :quantite,
                    produit = :produit,
                    date_retrait = :date_retrait,
                    date_consommation = :date_consommation,
                    remarque = :remarque,
                    statut = :statut,
                    id_association = :id_association
                 WHERE id = :id AND id_user = :user_id'
            );
            $stmt->execute([
                'id' => $id,
                'user_id' => $userId,
                'quantite' => $quantity,
                'produit' => $product,
                'date_retrait' => $data['date_retrait'],
                'date_consommation' => $data['date_consommation'],
                'remarque' => $data['remarque'],
                'statut' => $status,
                'id_association' => $associationId,
            ]);
            $this->pdo->commit();

            return true;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function cancelForUser(int $id, int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'SELECT * FROM don WHERE id = :id AND id_user = :user_id FOR UPDATE'
            );
            $stmt->execute(['id' => $id, 'user_id' => $userId]);
            $current = $stmt->fetch();
            if (!$current) {
                $this->pdo->commit();
                return false;
            }
            if ($current['statut'] !== 'en_attente') {
                throw new DomainException('Seuls vos dons en attente peuvent etre annules.');
            }
            if ((string) $current['date_retrait'] < date('Y-m-d')) {
                $expire = $this->pdo->prepare(
                    'UPDATE don SET statut = "expire" WHERE id = :id AND statut = "en_attente"'
                );
                $expire->execute(['id' => $id]);
                $this->pdo->commit();
                throw new DomainException('La date de retrait est passee : le don a ete expire au lieu d etre annule.');
            }

            $this->lockAssociationIds([(int) $current['id_association']]);
            $cancel = $this->pdo->prepare(
                'UPDATE don SET statut = "annule" WHERE id = :id AND id_user = :user_id AND statut = "en_attente"'
            );
            $cancel->execute(['id' => $id, 'user_id' => $userId]);
            $this->pdo->commit();

            return $cancel->rowCount() > 0;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function confirm(int $id): bool
    {
        $this->pdo->beginTransaction();
        try {
            $currentStmt = $this->pdo->prepare(
                'SELECT * FROM don WHERE id = :id AND statut = "en_attente" FOR UPDATE'
            );
            $currentStmt->execute(['id' => $id]);
            $current = $currentStmt->fetch();
            if (!$current) {
                $this->pdo->commit();
                return false;
            }

            if ((string) $current['date_retrait'] < date('Y-m-d')) {
                $expire = $this->pdo->prepare(
                    'UPDATE don SET statut = "expire" WHERE id = :id AND statut = "en_attente"'
                );
                $expire->execute(['id' => $id]);
                $this->pdo->commit();
                throw new DomainException('La date de retrait est passee : le don a ete expire et ne peut plus etre confirme.');
            }

            $associationId = (int) $current['id_association'];
            $this->lockAssociationIds([$associationId]);
            $this->assertAllocationAvailable(
                $associationId,
                (string) $current['produit'],
                (string) $current['date_retrait'],
                (float) $current['quantite'],
                $id,
                false,
                (float) $current['quantite']
            );

            $stmt = $this->pdo->prepare(
                'UPDATE don SET statut = "confirme" WHERE id = :id AND statut = "en_attente"'
            );
            $stmt->execute(['id' => $id]);
            $this->pdo->commit();

            return $stmt->rowCount() > 0;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function delete(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM don WHERE id = :id');
        return $stmt->execute(['id' => $id]) && $stmt->rowCount() > 0;
    }

    public function stats(array $filters = []): array
    {
        $this->expirePending();
        [$where, $params] = $this->buildFilter($filters);
        $sql = 'SELECT
                    COUNT(*) AS total,
                    COALESCE(SUM(d.statut = "en_attente"), 0) AS en_attente,
                    COALESCE(SUM(d.statut = "confirme"), 0) AS confirmes,
                    COALESCE(SUM(d.statut = "annule"), 0) AS annules,
                    COALESCE(SUM(d.statut = "expire"), 0) AS expires,
                    COALESCE(SUM(d.quantite), 0) AS quantite_totale,
                    COALESCE(SUM(CASE WHEN d.statut = "confirme" THEN d.quantite ELSE 0 END), 0) AS quantite_confirme
                FROM don d
                INNER JOIN association a ON a.id = d.id_association
                INNER JOIN utilisateur u ON u.id = d.id_user' . $where;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetch();
    }

    public function statsForUser(int $userId, array $filters = []): array
    {
        [$where, $params] = $this->buildFilter($filters, $userId);
        $stmt = $this->pdo->prepare(
            'SELECT
                COUNT(*) AS total,
                COALESCE(SUM(d.statut = "en_attente"), 0) AS en_attente,
                COALESCE(SUM(d.statut = "confirme"), 0) AS confirmes,
                COALESCE(SUM(d.statut = "annule"), 0) AS annules,
                COALESCE(SUM(d.statut = "expire"), 0) AS expires,
                COALESCE(SUM(d.quantite), 0) AS quantite_totale,
                COALESCE(SUM(CASE WHEN d.statut = "confirme" THEN d.quantite ELSE 0 END), 0) AS quantite_confirme
             FROM don d
             INNER JOIN association a ON a.id = d.id_association
             INNER JOIN utilisateur u ON u.id = d.id_user'
             . $where
        );
        $stmt->execute($params);

        return $stmt->fetch();
    }

    public function expirePending(): int
    {
        $stmt = $this->pdo->prepare(
            'UPDATE don
             SET statut = "expire"
             WHERE statut = "en_attente" AND date_retrait < :today'
        );
        $stmt->execute(['today' => date('Y-m-d')]);

        return $stmt->rowCount();
    }

    public function createDistributed(array $data): array
    {
        $this->expirePending();
        $this->pdo->beginTransaction();

        try {
            $this->pdo->query(
                'SELECT id FROM association WHERE statut = "active" ORDER BY id FOR UPDATE'
            )->fetchAll(PDO::FETCH_COLUMN);

            [$monthStart, $nextMonth] = $this->monthBounds((string) $data['date_retrait']);
            $stmt = $this->pdo->prepare(
                'SELECT a.id, a.nom, a.capacite_kg, n.produit, n.quantite_demandee_kg,
                        (SELECT COALESCE(SUM(d.quantite), 0)
                         FROM don d
                         WHERE d.id_association = a.id
                           AND d.produit = n.produit
                           AND d.statut IN ("en_attente", "confirme")) AS produit_reserve_kg,
                        (SELECT COALESCE(SUM(d.quantite), 0)
                         FROM don d
                         WHERE d.id_association = a.id
                           AND d.statut IN ("en_attente", "confirme")
                           AND d.date_retrait >= :month_start
                           AND d.date_retrait < :next_month) AS capacite_utilisee_kg
                 FROM association_besoin n
                 INNER JOIN association a ON a.id = n.id_association
                 WHERE a.statut = "active" AND LOWER(n.produit) = LOWER(:product)'
            );
            $stmt->execute([
                'month_start' => $monthStart,
                'next_month' => $nextMonth,
                'product' => $data['produit'],
            ]);
            $matchingNeeds = $stmt->fetchAll();
            if (!$matchingNeeds) {
                throw new DomainException('Aucune association active ne demande ce produit.');
            }

            $candidates = [];
            $totalAvailable = 0.0;
            foreach ($matchingNeeds as $association) {
                $need = max(0.0, round((float) $association['quantite_demandee_kg'] - (float) $association['produit_reserve_kg'], 2));
                $capacity = max(0.0, round((float) $association['capacite_kg'] - (float) $association['capacite_utilisee_kg'], 2));
                $available = min($need, $capacity);
                if ($available <= 0) {
                    continue;
                }

                $association['available'] = $available;
                $association['priority'] = $need / max($capacity, 0.01);
                $candidates[] = $association;
                $totalAvailable += $available;
            }

            $quantity = round((float) $data['quantite'], 2);
            if ($quantity > $totalAvailable + 0.001) {
                throw new DomainException(sprintf(
                    'Besoin ou capacite mensuelle insuffisants pour ce produit : %.2f kg disponibles sur %.2f kg demandes.',
                    $totalAvailable,
                    $quantity
                ));
            }

            usort($candidates, static function (array $left, array $right): int {
                $priority = $right['priority'] <=> $left['priority'];
                if ($priority !== 0) {
                    return $priority;
                }

                $need = (float) $right['quantite_demandee_kg'] <=> (float) $left['quantite_demandee_kg'];
                return $need !== 0 ? $need : strcmp((string) $left['nom'], (string) $right['nom']);
            });

            $allocations = [];
            $remaining = $quantity;
            foreach ($candidates as $association) {
                if ($remaining <= 0.001) {
                    break;
                }

                $allocated = round(min($remaining, (float) $association['available']), 2);
                if ($allocated <= 0) {
                    continue;
                }

                $id = $this->insertDonation([
                    'quantite' => $allocated,
                    'produit' => $data['produit'],
                    'date_retrait' => $data['date_retrait'],
                    'date_consommation' => $data['date_consommation'],
                    'remarque' => $data['remarque'],
                    'id_user' => (int) $data['id_user'],
                ], (int) $association['id'], $allocated);
                $allocations[] = [
                    'id' => $id,
                    'association_nom' => $association['nom'],
                    'quantite' => $allocated,
                    'produit' => $data['produit'],
                ];
                $remaining = round($remaining - $allocated, 2);
            }

            if ($remaining > 0.001) {
                throw new DomainException('La quantite n a pas pu etre repartie integralement.');
            }

            $this->pdo->commit();
            return $allocations;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function associationsActives(): array
    {
        return $this->pdo->query(
            'SELECT id, nom FROM association WHERE statut = "active" ORDER BY nom'
        )->fetchAll();
    }

    public function produitsDemandesActifs(): array
    {
        return $this->pdo->query(
            'SELECT DISTINCT n.produit
             FROM association_besoin n
             INNER JOIN association a ON a.id = n.id_association
             WHERE a.statut = "active"
               AND n.quantite_demandee_kg > (
                   SELECT COALESCE(SUM(d.quantite), 0)
                   FROM don d
                   WHERE d.id_association = a.id
                     AND d.produit = n.produit
                     AND d.statut IN ("en_attente", "confirme")
               )
               AND a.capacite_kg > 0
             ORDER BY n.produit'
        )->fetchAll(PDO::FETCH_COLUMN);
    }

    public function produitsDemandesParAssociation(): array
    {
        $rows = $this->pdo->query(
            'SELECT n.id_association, n.produit
             FROM association_besoin n
             INNER JOIN association a ON a.id = n.id_association
             WHERE a.statut = "active"
               AND n.quantite_demandee_kg > (
                   SELECT COALESCE(SUM(d.quantite), 0)
                   FROM don d
                   WHERE d.id_association = a.id
                     AND LOWER(d.produit) = LOWER(n.produit)
                     AND d.statut IN ("en_attente", "confirme")
               )
               AND a.capacite_kg > 0
             ORDER BY a.nom, n.produit'
        )->fetchAll();

        $productsByAssociation = [];
        foreach ($rows as $row) {
            $associationId = (string) $row['id_association'];
            $productsByAssociation[$associationId][] = (string) $row['produit'];
        }

        return $productsByAssociation;
    }

    public function associationEstActive(int $id): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM association WHERE id = :id AND statut = :statut'
        );
        $stmt->execute(['id' => $id, 'statut' => 'active']);

        return (bool) $stmt->fetchColumn();
    }

    private function buildFilter(array $filters, ?int $userId = null): array
    {
        $conditions = [];
        $params = [];
        if ($userId !== null) {
            $conditions[] = 'd.id_user = :user_id';
            $params['user_id'] = $userId;
        }
        $statut = $filters['statut'] ?? '';
        if (in_array($statut, ['en_attente', 'confirme', 'annule', 'expire'], true)) {
            $conditions[] = 'd.statut = :statut';
            $params['statut'] = $statut;
        }

        $query = trim((string) ($filters['q'] ?? ''));
        if ($query !== '') {
            $searchConditions = [];
            foreach (['id', 'association', 'nom', 'prenom', 'email', 'produit', 'remarque'] as $field) {
                $searchConditions[] = match ($field) {
                    'id' => 'CAST(d.id AS CHAR) LIKE :q_id',
                    'association' => 'a.nom LIKE :q_association',
                    'nom' => 'u.nom LIKE :q_nom',
                    'prenom' => 'u.prenom LIKE :q_prenom',
                    'email' => 'u.email LIKE :q_email',
                    'produit' => 'd.produit LIKE :q_produit',
                    default => 'd.remarque LIKE :q_remarque',
                };
                $params['q_' . $field] = '%' . $query . '%';
            }
            $conditions[] = '(' . implode(' OR ', $searchConditions) . ')';
        }

        foreach (['date_from' => '>=', 'date_to' => '<='] as $key => $operator) {
            $date = (string) ($filters[$key] ?? '');
            if ($date !== '') {
                $placeholder = $key;
                $conditions[] = 'd.date_retrait ' . $operator . ' :' . $placeholder;
                $params[$placeholder] = $date;
            }
        }

        return [$conditions ? ' WHERE ' . implode(' AND ', array_map(
            static fn (string $condition): string => '(' . $condition . ')',
            $conditions
        )) : '', $params];
    }

    private function orderBy(array $filters): string
    {
        $sort = (string) ($filters['sort'] ?? 'created_desc');
        $orders = [
            'created_desc' => 'd.created_at DESC, d.id DESC',
            'created_asc' => 'd.created_at ASC, d.id ASC',
            'date_asc' => 'd.date_retrait ASC, d.id ASC',
            'date_desc' => 'd.date_retrait DESC, d.id DESC',
            'quantity_asc' => 'd.quantite ASC, d.id DESC',
            'quantity_desc' => 'd.quantite DESC, d.id DESC',
            'product_asc' => 'd.produit ASC, d.id DESC',
            'status_asc' => 'd.statut ASC, d.created_at DESC, d.id DESC',
        ];

        return ' ORDER BY ' . ($orders[$sort] ?? $orders['created_desc']);
    }

    private function insertDonation(array $data, int $associationId, float $quantity): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO don
                (quantite, produit, date_retrait, date_consommation, remarque, statut, id_association, id_user)
             VALUES
                (:quantite, :produit, :date_retrait, :date_consommation, :remarque, :statut, :id_association, :id_user)'
        );
        $stmt->execute([
            'quantite' => $quantity,
            'produit' => $data['produit'],
            'date_retrait' => $data['date_retrait'],
            'date_consommation' => $data['date_consommation'],
            'remarque' => $data['remarque'] ?? '',
            'statut' => $data['statut'] ?? 'en_attente',
            'id_association' => $associationId,
            'id_user' => $data['id_user'],
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function lockAssociationIds(array $associationIds): void
    {
        $ids = array_values(array_unique(array_map('intval', $associationIds)));
        sort($ids);
        if (!$ids) {
            throw new DomainException('Aucune association a verrouiller.');
        }

        $placeholders = [];
        $params = [];
        foreach ($ids as $index => $associationId) {
            $placeholder = 'association_' . $index;
            $placeholders[] = ':' . $placeholder;
            $params[$placeholder] = $associationId;
        }
        $stmt = $this->pdo->prepare(
            'SELECT id FROM association WHERE id IN (' . implode(', ', $placeholders) . ') ORDER BY id FOR UPDATE'
        );
        $stmt->execute($params);
        if (count($stmt->fetchAll(PDO::FETCH_COLUMN)) !== count($ids)) {
            throw new DomainException('Association introuvable.');
        }
    }

    private function assertAllocationAvailable(
        int $associationId,
        string $product,
        string $date,
        float $quantity,
        ?int $excludedDonationId,
        bool $requireNeed,
        float $legacyMaximum
    ): void {
        $associationStmt = $this->pdo->prepare(
            'SELECT capacite_kg FROM association WHERE id = :id AND statut = "active"'
        );
        $associationStmt->execute(['id' => $associationId]);
        $capacityLimit = $associationStmt->fetchColumn();
        if ($capacityLimit === false) {
            throw new DomainException('Seules les associations actives peuvent recevoir un don.');
        }

        $needStmt = $this->pdo->prepare(
            'SELECT quantite_demandee_kg
             FROM association_besoin
             WHERE id_association = :association_id AND LOWER(produit) = LOWER(:product)
             FOR UPDATE'
        );
        $needStmt->execute(['association_id' => $associationId, 'product' => $product]);
        $requestedQuantity = $needStmt->fetchColumn();
        if ($requestedQuantity === false) {
            if ($requireNeed || $quantity > $legacyMaximum + 0.001) {
                throw new DomainException('Aucun besoin actif n est defini pour ce produit dans cette association.');
            }
        } else {
            $reservedNeed = $this->sumDonations(
                'id_association = :association_id AND LOWER(produit) = LOWER(:product)',
                ['association_id' => $associationId, 'product' => $product],
                $excludedDonationId
            );
            $remainingNeed = max(0.0, (float) $requestedQuantity - $reservedNeed);
            if ($quantity > $remainingNeed + 0.001) {
                throw new DomainException(sprintf(
                    'Le besoin restant pour %s est de %.2f kg.',
                    $product,
                    $remainingNeed
                ));
            }
        }

        [$monthStart, $nextMonth] = $this->monthBounds($date);
        $usedCapacity = $this->sumDonations(
            'id_association = :association_id AND date_retrait >= :month_start AND date_retrait < :next_month',
            [
                'association_id' => $associationId,
                'month_start' => $monthStart,
                'next_month' => $nextMonth,
            ],
            $excludedDonationId
        );
        $remainingCapacity = max(0.0, (float) $capacityLimit - $usedCapacity);
        if ($quantity > $remainingCapacity + 0.001) {
            throw new DomainException(sprintf(
                'La capacite restante de cette association pour le mois est de %.2f kg.',
                $remainingCapacity
            ));
        }
    }

    private function sumDonations(string $condition, array $params, ?int $excludedDonationId): float
    {
        $sql = 'SELECT COALESCE(SUM(quantite), 0)
                FROM don
                WHERE statut IN ("en_attente", "confirme") AND ' . $condition;
        if ($excludedDonationId !== null) {
            $sql .= ' AND id <> :excluded_donation_id';
            $params['excluded_donation_id'] = $excludedDonationId;
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return (float) $stmt->fetchColumn();
    }

    private function monthBounds(string $date): array
    {
        $month = new DateTimeImmutable($date);
        return [
            $month->modify('first day of this month')->format('Y-m-d'),
            $month->modify('first day of next month')->format('Y-m-d'),
        ];
    }
}
