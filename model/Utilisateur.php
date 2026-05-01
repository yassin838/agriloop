<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/Database.php';

final class Utilisateur
{
    public function __construct(private PDO $pdo)
    {
    }

    public static function createWithDatabase(): self
    {
        return new self(Database::getConnexion());
    }

    public function findByEmail(string $email): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM utilisateur WHERE email = :email'
        );
        $stmt->execute(['email' => strtolower(trim($email))]);
        $result = $stmt->fetch();

        return $result ?: null;
    }

    public function emailExists(string $email): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM utilisateur WHERE email = :email');
        $stmt->execute(['email' => strtolower(trim($email))]);
        return (bool) $stmt->fetchColumn();
    }

    public function create(array $data): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO utilisateur
             (nom, prenom, email, mot_de_passe, telephone, ville, role)
             VALUES (:nom, :prenom, :email, :mot_de_passe, :telephone, :ville, :role)'
        );
        $stmt->execute([
            'nom' => $data['nom'],
            'prenom' => $data['prenom'],
            'email' => strtolower(trim($data['email'])),
            'mot_de_passe' => password_hash($data['mot_de_passe'], PASSWORD_DEFAULT),
            'telephone' => $data['telephone'],
            'ville' => $data['ville'],
            'role' => $data['role'],
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function findAll(array $filters = []): array
    {
        [$where, $params] = $this->buildFilter($filters);
        $stmt = $this->pdo->prepare(
            'SELECT id, nom, prenom, email, telephone, ville, role, actif, created_at, updated_at
             FROM utilisateur' . $where . $this->orderBy($filters)
        );
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public function statistics(array $filters = []): array
    {
        [$where, $params] = $this->buildFilter($filters);
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS total,
                    COALESCE(SUM(actif = 1), 0) AS actifs,
                    COALESCE(SUM(actif = 0), 0) AS inactifs,
                    COALESCE(SUM(role = "agriculteur"), 0) AS agriculteurs,
                    COALESCE(SUM(role = "acheteur"), 0) AS acheteurs,
                    COALESCE(SUM(role = "administrateur"), 0) AS administrateurs
             FROM utilisateur' . $where
        );
        $stmt->execute($params);

        return $stmt->fetch();
    }

    private function buildFilter(array $filters): array
    {
        $conditions = [];
        $params = [];
        $query = trim((string) ($filters['q'] ?? ''));
        if ($query !== '') {
            $fields = [
                'id' => 'CAST(id AS CHAR)',
                'nom' => 'nom',
                'prenom' => 'prenom',
                'email' => 'email',
                'telephone' => 'telephone',
                'ville' => 'ville',
            ];
            $search = [];
            foreach ($fields as $key => $column) {
                $placeholder = 'q_' . $key;
                $search[] = $column . ' LIKE :' . $placeholder;
                $params[$placeholder] = '%' . $query . '%';
            }
            $conditions[] = '(' . implode(' OR ', $search) . ')';
        }

        $role = (string) ($filters['role'] ?? '');
        if (in_array($role, ['agriculteur', 'acheteur', 'administrateur'], true)) {
            $conditions[] = 'role = :role';
            $params['role'] = $role;
        }

        if (($filters['actif'] ?? '') === 'actif') {
            $conditions[] = 'actif = 1';
        } elseif (($filters['actif'] ?? '') === 'inactif') {
            $conditions[] = 'actif = 0';
        }

        foreach (['date_from' => '>=', 'date_to' => '<='] as $key => $operator) {
            $date = (string) ($filters[$key] ?? '');
            if ($date !== '') {
                $conditions[] = 'DATE(created_at) ' . $operator . ' :' . $key;
                $params[$key] = $date;
            }
        }

        return [
            $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '',
            $params,
        ];
    }

    private function orderBy(array $filters): string
    {
        $orders = [
            'created_desc' => 'created_at DESC, id DESC',
            'created_asc' => 'created_at ASC, id ASC',
            'name_asc' => 'nom ASC, prenom ASC, id ASC',
            'name_desc' => 'nom DESC, prenom DESC, id DESC',
            'email_asc' => 'email ASC, id ASC',
            'role_asc' => 'role ASC, nom ASC, id ASC',
        ];
        $sort = (string) ($filters['sort'] ?? 'created_desc');

        return ' ORDER BY ' . ($orders[$sort] ?? $orders['created_desc']);
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, nom, prenom, email, telephone, ville, role, actif, created_at, updated_at
             FROM utilisateur
             WHERE id = :id'
        );
        $stmt->execute(['id' => $id]);
        $result = $stmt->fetch();
        return $result ?: null;
    }

    public function ecoStatistics(int $userId): ?array
    {
        $sql = 'SELECT u.id, u.nom, u.prenom,
                       COALESCE(SUM(CASE WHEN d.statut = :confirme THEN d.quantite ELSE 0 END), 0) AS eco_points,
                       COALESCE(SUM(CASE WHEN d.statut = :confirme_count THEN 1 ELSE 0 END), 0) AS dons_confirmes,
                       COALESCE(SUM(CASE WHEN d.statut = :annule THEN 1 ELSE 0 END), 0) AS dons_annules
                FROM utilisateur u
                LEFT JOIN don d ON d.id_user = u.id
                WHERE u.id = :id AND u.role = :role AND u.actif = 1
                GROUP BY u.id, u.nom, u.prenom';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            'confirme' => 'confirme',
            'confirme_count' => 'confirme',
            'annule' => 'annule',
            'id' => $userId,
            'role' => 'agriculteur',
        ]);
        $result = $stmt->fetch();

        return $result ? $this->withEcoReputation($result) : null;
    }

    public function ecoRanking(): array
    {
        $sql = 'SELECT contributions.*,
                       CASE
                           WHEN contributions.dons_confirmes + contributions.dons_annules = 0 THEN 0
                           ELSE ROUND(
                               100 * contributions.dons_confirmes
                               / (contributions.dons_confirmes + contributions.dons_annules),
                               1
                           )
                       END AS reputation
                FROM (
                    SELECT u.id, u.nom, u.prenom,
                           COALESCE(SUM(CASE WHEN d.statut = :confirme THEN d.quantite ELSE 0 END), 0) AS eco_points,
                           COALESCE(SUM(CASE WHEN d.statut = :confirme_count THEN 1 ELSE 0 END), 0) AS dons_confirmes,
                           COALESCE(SUM(CASE WHEN d.statut = :annule THEN 1 ELSE 0 END), 0) AS dons_annules
                    FROM utilisateur u
                    LEFT JOIN don d ON d.id_user = u.id
                    WHERE u.role = :role AND u.actif = 1
                    GROUP BY u.id, u.nom, u.prenom
                    HAVING SUM(
                        CASE WHEN d.statut IN (:completed_confirmed, :completed_cancelled)
                             THEN 1 ELSE 0 END
                    ) > 0
                ) AS contributions
                ORDER BY eco_points DESC, reputation DESC, nom ASC, prenom ASC, id ASC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            'confirme' => 'confirme',
            'confirme_count' => 'confirme',
            'annule' => 'annule',
            'completed_confirmed' => 'confirme',
            'completed_cancelled' => 'annule',
            'role' => 'agriculteur',
        ]);

        return array_map(
            fn(array $row): array => $this->withEcoReputation($row),
            $stmt->fetchAll()
        );
    }

    public function emailExistsExcept(int $id, string $email): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM utilisateur
             WHERE email = :email AND id <> :id
             LIMIT 1'
        );
        $stmt->execute([
            'email' => strtolower(trim($email)),
            'id' => $id,
        ]);
        return (bool) $stmt->fetchColumn();
    }

    public function delete(int $id): bool
    {
        $this->pdo->beginTransaction();
        try {
            $activeAdministrators = $this->lockActiveAdministrators();
            $target = $this->lockUser($id);
            if (!$target) {
                $this->pdo->commit();
                return false;
            }
            if ($target['role'] === 'administrateur'
                && (int) $target['actif'] === 1
                && $activeAdministrators <= 1) {
                throw new DomainException('Le dernier administrateur actif ne peut pas etre supprime.');
            }

            $stmt = $this->pdo->prepare('DELETE FROM utilisateur WHERE id = :id');
            $stmt->execute(['id' => $id]);
            $deleted = $stmt->rowCount() > 0;
            $this->pdo->commit();

            return $deleted;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function countAdministrateurs(): int
    {
        $stmt = $this->pdo->query(
            "SELECT COUNT(*) FROM utilisateur WHERE role = 'administrateur' AND actif = 1"
        );
        return (int) $stmt->fetchColumn();
    }

    public function setActive(int $id, bool $active): bool
    {
        $this->pdo->beginTransaction();
        try {
            $activeAdministrators = $this->lockActiveAdministrators();
            $target = $this->lockUser($id);
            if (!$target) {
                $this->pdo->commit();
                return false;
            }
            if (!$active
                && $target['role'] === 'administrateur'
                && (int) $target['actif'] === 1
                && $activeAdministrators <= 1) {
                throw new DomainException('Le dernier administrateur actif ne peut pas etre desactive.');
            }

            $stmt = $this->pdo->prepare(
                'UPDATE utilisateur SET actif = :actif WHERE id = :id'
            );
            $stmt->execute([
                'actif' => $active ? 1 : 0,
                'id' => $id,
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

    private function lockActiveAdministrators(): int
    {
        $stmt = $this->pdo->query(
            "SELECT id FROM utilisateur WHERE role = 'administrateur' AND actif = 1 FOR UPDATE"
        );

        return count($stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    private function lockUser(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, role, actif FROM utilisateur WHERE id = :id FOR UPDATE');
        $stmt->execute(['id' => $id]);
        $user = $stmt->fetch();

        return $user ?: null;
    }

    public function updateProfile(int $id, array $data): bool
    {
        $sql = 'UPDATE utilisateur
                SET nom = :nom,
                    prenom = :prenom,
                    email = :email,
                    telephone = :telephone,
                    ville = :ville';
        $params = [
            'id' => $id,
            'nom' => $data['nom'],
            'prenom' => $data['prenom'],
            'email' => strtolower(trim($data['email'])),
            'telephone' => $data['telephone'],
            'ville' => $data['ville'],
        ];

        if (!empty($data['mot_de_passe'])) {
            $sql .= ', mot_de_passe = :mot_de_passe';
            $params['mot_de_passe'] = password_hash((string) $data['mot_de_passe'], PASSWORD_DEFAULT);
        }

        $sql .= ' WHERE id = :id';
        $stmt = $this->pdo->prepare($sql);
        return $stmt->execute($params);
    }

    private function withEcoReputation(array $stats): array
    {
        $confirmed = (int) $stats['dons_confirmes'];
        $cancelled = (int) $stats['dons_annules'];
        $total = $confirmed + $cancelled;
        $stats['eco_points'] = (float) $stats['eco_points'];
        $stats['reputation'] = $total === 0
            ? 0.0
            : round($confirmed / $total * 100, 1);

        return $stats;
    }

}
