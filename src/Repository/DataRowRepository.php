<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Repository;

use App\Entity\DataRow;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<DataRow>
 */
class DataRowRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DataRow::class);
    }

    /**
     * The internal id of a record named by its public id, or null when none exists.
     */
    public function findIdByPublicId(string $publicId): ?int
    {
        $id = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT id FROM data_rows WHERE public_id = :id',
            ['id' => $publicId],
        );

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * The public id of a record named by its internal id, or null when none exists.
     */
    public function findPublicIdById(int $id): ?string
    {
        $publicId = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT public_id FROM data_rows WHERE id = :id',
            ['id' => $id],
        );

        return is_string($publicId) && $publicId !== '' ? $publicId : null;
    }

    /**
     * The record stored with this submission key, or null when none is.
     *
     * @return array{id:int, table_name:string, owner_id:?int}|null
     */
    public function findBySubmissionKey(string $key): ?array
    {
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT r.id, t.name AS table_name, r.id_users AS owner_id FROM data_rows r INNER JOIN data_tables t ON t.id = r.id_data_tables WHERE r.submission_key = :key',
            ['key' => $key],
            ['key' => ParameterType::STRING],
        );
        if ($row === false) {
            return null;
        }

        $id = $row['id'] ?? null;
        $tableName = $row['table_name'] ?? null;
        $ownerId = $row['owner_id'] ?? null;
        if (!is_numeric($id) || !is_string($tableName) || $tableName === '') {
            return null;
        }
        if ($ownerId !== null && !is_numeric($ownerId)) {
            return null;
        }

        return [
            'id' => (int) $id,
            'table_name' => $tableName,
            'owner_id' => $ownerId === null ? null : (int) $ownerId,
        ];
    }

    /**
     * The newest live record of this owner in this live table, or null when none is.
     */
    public function findLiveOwnRecordId(string $tableName, int $ownerId): ?int
    {
        $id = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT r.id FROM data_rows r INNER JOIN data_tables t ON t.id = r.id_data_tables AND t.deleted_at IS NULL WHERE t.name = :name AND r.id_users = :owner AND r.deleted_at IS NULL ORDER BY r.id DESC LIMIT 1',
            ['name' => $tableName, 'owner' => $ownerId],
            ['name' => ParameterType::STRING, 'owner' => ParameterType::INTEGER],
        );

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * Take a named MySQL lock, waiting at most `$seconds`. True when the lock was taken.
     */
    public function acquireNamedLock(string $name, int $seconds): bool
    {
        $got = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT GET_LOCK(:name, :seconds)',
            ['name' => $name, 'seconds' => $seconds],
            ['name' => ParameterType::STRING, 'seconds' => ParameterType::INTEGER],
        );

        return is_numeric($got) && (int) $got === 1;
    }

    /**
     * Release a named MySQL lock taken on this connection.
     */
    public function releaseNamedLock(string $name): void
    {
        $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT RELEASE_LOCK(:name)',
            ['name' => $name],
            ['name' => ParameterType::STRING],
        );
    }
}
