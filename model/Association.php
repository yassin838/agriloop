<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/Database.php';

final class Association
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getConnexion();
    }

    public static function createWithDatabase(): self
    {
        return new self(Database::getConnexion());
    }

    public function create(array $data): int
    {
        $this->pdo->beginTransaction();

        try {
            $sql = 'INSERT INTO association
                    (nom, domaine, ville, telephone, email, responsable, statut, id_user)
                    VALUES (:nom, :domaine, :ville, :telephone, :email, :responsable, :statut, :id_user)';

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                'nom' => $data['nom'],
                'domaine' => $data['domaine'],
                'ville' => $data['ville'],
                'telephone' => $data['telephone'],
                'email' => $data['email'],
                'responsable' => $data['responsable'],
                'statut' => $data['statut'] ?? 'en_attente',
                'id_user' => $data['id_user'] ?? null,
            ]);
            $associationId = (int) $this->pdo->lastInsertId();

            $needStmt = $this->pdo->prepare(
                'INSERT INTO association_besoin (id_association, produit, quantite_demandee_kg)
                 VALUES (:association_id, :produit, :quantite)'
            );
            $needStmt->execute([
                'association_id' => $associationId,
                'produit' => $data['produit_demande'],
                'quantite' => $data['quantite_demandee_kg'],
            ]);

            $legacyNeedStmt = $this->pdo->prepare(
                'UPDATE association SET besoin_kg = :quantite WHERE id = :id'
            );
            $legacyNeedStmt->execute([
                'quantite' => $data['quantite_demandee_kg'],
                'id' => $associationId,
            ]);

            $this->pdo->commit();
            return $associationId;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function all(array $filters = []): array
    {
        return $this->allForUser(null, $filters);
    }

    public function allForUser(?int $userId, array $filters = []): array
    {
        [$monthStart, $nextMonth] = $this->currentMonthBounds();
        $sql = 'SELECT a.*,
                    (SELECT COALESCE(SUM(n.quantite_demandee_kg), 0)
                     FROM association_besoin n
                     WHERE n.id_association = a.id) AS besoin_total_kg,
                    (SELECT COALESCE(SUM(d.quantite), 0)
                     FROM don d
                     WHERE d.id_association = a.id
                       AND d.statut = "confirme"
                       AND d.date_retrait >= :goal_month_start
                       AND d.date_retrait < :goal_next_month) AS objectif_mensuel_recu_kg,
                    (SELECT COALESCE(SUM(d.quantite), 0)
                     FROM don d
                     WHERE d.id_association = a.id
                       AND d.statut IN ("en_attente", "confirme")
                       AND d.date_retrait >= :capacity_month_start
                       AND d.date_retrait < :capacity_next_month) AS capacite_mensuelle_utilisee_kg
                FROM association a';
        [$where, $params] = $this->buildFilter($filters, $userId);
        $sql .= $where . $this->orderBy($filters);
        $stmt = $this->pdo->prepare($sql);
        $params = array_merge($params, [
            'goal_month_start' => $monthStart,
            'goal_next_month' => $nextMonth,
            'capacity_month_start' => $monthStart,
            'capacity_next_month' => $nextMonth,
        ]);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    public function statistics(array $filters = [], ?int $userId = null): array
    {
        [$where, $params] = $this->buildFilter($filters, $userId);
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS total,
                    COALESCE(SUM(a.statut = "en_attente"), 0) AS en_attente,
                    COALESCE(SUM(a.statut = "active"), 0) AS actives,
                    COALESCE(SUM(a.statut = "inactive"), 0) AS inactives,
                    COALESCE(SUM(a.besoin_kg), 0) AS besoin_total_kg,
                    COALESCE(SUM(a.capacite_kg), 0) AS capacite_totale_kg,
                    COALESCE(SUM(a.objectif_mensuel_kg), 0) AS objectif_total_kg
             FROM association a' . $where
        );
        $stmt->execute($params);

        return $stmt->fetch();
    }

    private function buildFilter(array $filters, ?int $userId): array
    {
        $conditions = [];
        $params = [];
        if ($userId !== null) {
            $conditions[] = 'a.id_user = :user_id';
            $params['user_id'] = $userId;
        }

        $status = (string) ($filters['statut'] ?? '');
        if (in_array($status, ['en_attente', 'active', 'inactive'], true)) {
            $conditions[] = 'a.statut = :statut';
            $params['statut'] = $status;
        }

        $query = trim((string) ($filters['q'] ?? ''));
        if ($query !== '') {
            $fields = [
                'id' => 'CAST(a.id AS CHAR)',
                'nom' => 'a.nom',
                'domaine' => 'a.domaine',
                'ville' => 'a.ville',
                'responsable' => 'a.responsable',
                'email' => 'a.email',
            ];
            $search = [];
            foreach ($fields as $key => $column) {
                $placeholder = 'q_' . $key;
                $search[] = $column . ' LIKE :' . $placeholder;
                $params[$placeholder] = '%' . $query . '%';
            }
            $conditions[] = '(' . implode(' OR ', $search) . ')';
        }

        foreach (['date_from' => '>=', 'date_to' => '<='] as $key => $operator) {
            $date = (string) ($filters[$key] ?? '');
            if ($date !== '') {
                $conditions[] = 'DATE(a.created_at) ' . $operator . ' :' . $key;
                $params[$key] = $date;
            }
        }

        $where = $conditions
            ? ' WHERE ' . implode(' AND ', array_map(
                static fn (string $condition): string => '(' . $condition . ')',
                $conditions
            ))
            : '';

        return [$where, $params];
    }

    private function orderBy(array $filters): string
    {
        $orders = [
            'created_desc' => 'a.created_at DESC, a.id DESC',
            'created_asc' => 'a.created_at ASC, a.id ASC',
            'name_asc' => 'a.nom ASC, a.id ASC',
            'name_desc' => 'a.nom DESC, a.id DESC',
            'status_asc' => 'a.statut ASC, a.created_at DESC, a.id DESC',
            'capacity_desc' => 'a.capacite_kg DESC, a.id DESC',
            'need_desc' => 'besoin_total_kg DESC, a.id DESC',
        ];
        $sort = (string) ($filters['sort'] ?? 'created_desc');

        return ' ORDER BY ' . ($orders[$sort] ?? $orders['created_desc']);
    }

    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM association WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $result = $stmt->fetch();

        return $result ?: null;
    }

    public function findForUser(int $id, int $userId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM association WHERE id = :id AND id_user = :user_id'
        );
        $stmt->execute(['id' => $id, 'user_id' => $userId]);
        $result = $stmt->fetch();

        return $result ?: null;
    }

    public function updateForUser(int $id, int $userId, array $data): bool
    {
        $this->pdo->beginTransaction();
        try {
            $lock = $this->pdo->prepare(
                'SELECT statut FROM association
                 WHERE id = :id AND id_user = :user_id
                 FOR UPDATE'
            );
            $lock->execute(['id' => $id, 'user_id' => $userId]);
            $status = $lock->fetchColumn();
            if (!in_array($status, ['en_attente', 'active'], true)) {
                $this->pdo->commit();
                return false;
            }
            if ((float) $data['capacite_kg'] + 0.001 < $this->maximumUpcomingMonthlyCapacityUsed($id)) {
                throw new DomainException('La capacite ne peut pas etre inferieure aux dons deja recus ou reserves pour un mois en cours ou futur.');
            }

            $stmt = $this->pdo->prepare(
                'UPDATE association SET
                    nom = :nom,
                    domaine = :domaine,
                    ville = :ville,
                    telephone = :telephone,
                    email = :email,
                    responsable = :responsable,
                    capacite_kg = :capacite_kg,
                    objectif_mensuel_kg = :objectif_mensuel_kg
                 WHERE id = :id AND id_user = :user_id'
            );
            $stmt->execute([
                'id' => $id,
                'user_id' => $userId,
                'nom' => $data['nom'],
                'domaine' => $data['domaine'],
                'ville' => $data['ville'],
                'telephone' => $data['telephone'],
                'email' => $data['email'],
                'responsable' => $data['responsable'],
                'capacite_kg' => $data['capacite_kg'],
                'objectif_mensuel_kg' => $data['objectif_mensuel_kg'],
            ]);
            $this->pdo->commit();

            return $stmt->rowCount() > 0 || $this->findForUser($id, $userId) !== null;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function cancelForUser(int $id, int $userId): bool
    {
        $this->pdo->beginTransaction();
        try {
            $lock = $this->pdo->prepare(
                'SELECT statut FROM association
                 WHERE id = :id AND id_user = :user_id
                 FOR UPDATE'
            );
            $lock->execute(['id' => $id, 'user_id' => $userId]);
            $status = $lock->fetchColumn();
            if (!in_array($status, ['en_attente', 'active'], true)) {
                $this->pdo->commit();
                return false;
            }

            $pending = $this->pdo->prepare(
                'SELECT COUNT(*) FROM don
                 WHERE id_association = :association_id
                   AND statut = "en_attente"
                   AND date_retrait >= CURDATE()'
            );
            $pending->execute(['association_id' => $id]);
            if ((int) $pending->fetchColumn() > 0) {
                throw new DomainException('Annulez ou faites traiter les dons en attente avant d annuler cette association.');
            }

            $cancel = $this->pdo->prepare(
                'UPDATE association SET statut = "inactive"
                 WHERE id = :id AND id_user = :user_id
                   AND statut IN ("en_attente", "active")'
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

    public function monthlyCapacityUsed(int $id): float
    {
        [$monthStart, $nextMonth] = $this->currentMonthBounds();
        $stmt = $this->pdo->prepare(
            'SELECT COALESCE(SUM(quantite), 0)
             FROM don
             WHERE id_association = :id_association
               AND statut IN ("en_attente", "confirme")
               AND date_retrait >= :month_start
               AND date_retrait < :next_month'
        );
        $stmt->execute([
            'id_association' => $id,
            'month_start' => $monthStart,
            'next_month' => $nextMonth,
        ]);

        return (float) $stmt->fetchColumn();
    }

    public function maximumUpcomingMonthlyCapacityUsed(int $id): float
    {
        [$monthStart] = $this->currentMonthBounds();
        $stmt = $this->pdo->prepare(
            'SELECT COALESCE(MAX(monthly_usage), 0)
             FROM (
                 SELECT SUM(quantite) AS monthly_usage
                 FROM don
                 WHERE id_association = :id_association
                   AND statut IN ("en_attente", "confirme")
                   AND date_retrait >= :month_start
                 GROUP BY YEAR(date_retrait), MONTH(date_retrait)
             ) monthly_capacity'
        );
        $stmt->execute([
            'id_association' => $id,
            'month_start' => $monthStart,
        ]);

        return (float) $stmt->fetchColumn();
    }

    public function accept(int $id): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE association SET statut = "active"
             WHERE id = :id AND statut = "en_attente"'
        );
        if (!$stmt->execute(['id' => $id])) {
            return false;
        }

        return $stmt->rowCount() > 0;
    }

    public function delete(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM association WHERE id = :id');
        return $stmt->execute(['id' => $id]) && $stmt->rowCount() > 0;
    }

    public function emailExists(string $email, ?int $exceptId = null): bool
    {
        if ($exceptId === null) {
            $stmt = $this->pdo->prepare('SELECT 1 FROM association WHERE email = :email');
            $stmt->execute(['email' => $email]);
        } else {
            $stmt = $this->pdo->prepare(
                'SELECT 1 FROM association WHERE email = :email AND id <> :id'
            );
            $stmt->execute(['email' => $email, 'id' => $exceptId]);
        }

        return (bool) $stmt->fetchColumn();
    }

    private function currentMonthBounds(): array
    {
        $start = new DateTimeImmutable('first day of this month 00:00:00');
        return [$start->format('Y-m-d'), $start->modify('first day of next month')->format('Y-m-d')];
    }
}
