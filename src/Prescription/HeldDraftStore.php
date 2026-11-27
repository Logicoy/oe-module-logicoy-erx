<?php

/**
 * Drafts saved without a pharmacy, in logicoy_erx_held_draft.
 *
 * @package   OpenEMR Module: LogiCoy eRx
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace LogiCoy\ERx\Prescription;

use OpenEMR\Common\Database\QueryUtils;

class HeldDraftStore implements HeldDraftStoreInterface
{
    public const TABLE = 'logicoy_erx_held_draft';

    /** The content columns a caller may set; anything else in $fields is ignored. */
    private const CONTENT_COLUMNS = [
        'ndc_number',
        'drug_name',
        'sig',
        'quantity',
        'days_supply',
        'refills',
        'effective_date',
        'notes',
        'substitution_allowed',
        'rx_drug_type',
    ];

    private const SCOPE = 'draft_uuid = ? AND pid = ? AND facility_id = ? AND provider_user_id = ?';

    /**
     * False on an install whose database has not had the 1.0.11 upgrade run.
     */
    public static function available(): bool
    {
        return QueryUtils::existsTable(self::TABLE);
    }

    public function insert(string $draftUuid, int $pid, int $facilityId, int $userId, array $fields): void
    {
        [$set, $binds] = self::assignments($fields);

        QueryUtils::sqlStatementThrowException(
            'INSERT INTO ' . self::TABLE . ' SET draft_uuid = ?, pid = ?, facility_id = ?, provider_user_id = ?, '
            . 'status = ?, ' . $set . ', created_at = NOW(), updated_at = NOW()',
            array_merge([$draftUuid, $pid, $facilityId, $userId, self::STATUS_HELD], $binds)
        );
    }

    public function find(string $draftUuid, int $pid, int $facilityId, int $userId): ?array
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT * FROM ' . self::TABLE . ' WHERE ' . self::SCOPE . ' LIMIT 1',
            [$draftUuid, $pid, $facilityId, $userId]
        );

        return $rows[0] ?? null;
    }

    public function listWaiting(int $pid, int $facilityId, int $userId): array
    {
        return QueryUtils::fetchRecords(
            'SELECT * FROM ' . self::TABLE . ' WHERE pid = ? AND facility_id = ? AND provider_user_id = ? '
            . 'AND erx_medication_uuid IS NULL AND status IN (?, ?) ORDER BY id DESC LIMIT 100',
            [$pid, $facilityId, $userId, self::STATUS_HELD, self::STATUS_PROMOTING]
        );
    }

    public function updateFields(string $draftUuid, int $pid, int $facilityId, int $userId, array $fields): bool
    {
        [$set, $binds] = self::assignments($fields);

        QueryUtils::sqlStatementThrowException(
            'UPDATE ' . self::TABLE . ' SET ' . $set . ', updated_at = NOW() '
            . 'WHERE ' . self::SCOPE . ' AND status = ? AND erx_medication_uuid IS NULL',
            array_merge($binds, [$draftUuid, $pid, $facilityId, $userId, self::STATUS_HELD])
        );

        // ROW_COUNT() is 0 for a save that changed nothing, which is still a
        // draft that exists.
        $row = $this->find($draftUuid, $pid, $facilityId, $userId);

        return $row !== null && $row['status'] === self::STATUS_HELD && empty($row['erx_medication_uuid']);
    }

    public function delete(string $draftUuid, int $pid, int $facilityId, int $userId): bool
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM ' . self::TABLE . ' WHERE ' . self::SCOPE . ' AND status = ? AND erx_medication_uuid IS NULL',
            [$draftUuid, $pid, $facilityId, $userId, self::STATUS_HELD]
        );

        return (int)QueryUtils::fetchSingleValue('SELECT ROW_COUNT() AS c', 'c', []) > 0;
    }

    public function claim(string $draftUuid, int $pid, int $facilityId, int $userId, int $staleAfterSeconds): bool
    {
        $token = bin2hex(random_bytes(16));

        // The UPDATE decides the winner; the SELECT only reads who it was.
        QueryUtils::sqlStatementThrowException(
            'UPDATE ' . self::TABLE . ' SET status = ?, claim_token = ?, claimed_at = NOW(), updated_at = NOW() '
            . 'WHERE ' . self::SCOPE . ' AND erx_medication_uuid IS NULL '
            . 'AND (status = ? OR (status = ? AND claimed_at < DATE_SUB(NOW(), INTERVAL ? SECOND)))',
            [
                self::STATUS_PROMOTING,
                $token,
                $draftUuid,
                $pid,
                $facilityId,
                $userId,
                self::STATUS_HELD,
                self::STATUS_PROMOTING,
                max(1, $staleAfterSeconds),
            ]
        );

        return QueryUtils::fetchRecords(
            'SELECT id FROM ' . self::TABLE . ' WHERE draft_uuid = ? AND claim_token = ? LIMIT 1',
            [$draftUuid, $token]
        ) !== [];
    }

    public function release(string $draftUuid): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE ' . self::TABLE . ' SET status = ?, claim_token = NULL, claimed_at = NULL, updated_at = NOW() '
            . 'WHERE draft_uuid = ? AND status = ? AND erx_medication_uuid IS NULL',
            [self::STATUS_HELD, $draftUuid, self::STATUS_PROMOTING]
        );
    }

    public function markPromoted(string $draftUuid, string $erxMedicationUuid): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE ' . self::TABLE . ' SET status = ?, erx_medication_uuid = ?, claim_token = NULL, '
            . 'updated_at = NOW() WHERE draft_uuid = ?',
            [self::STATUS_PROMOTED, substr($erxMedicationUuid, 0, 64), $draftUuid]
        );
    }

    /**
     * "col = ?, col = ?" and its binds, for the allowlisted content columns
     * only. Column names never come from the caller's keys.
     *
     * @param array<string, mixed> $fields
     * @return array{0: string, 1: array<int, mixed>}
     */
    private static function assignments(array $fields): array
    {
        $set = [];
        $binds = [];
        foreach (self::CONTENT_COLUMNS as $column) {
            $set[] = $column . ' = ?';
            $binds[] = $fields[$column] ?? null;
        }

        return [implode(', ', $set), $binds];
    }
}
