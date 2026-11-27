<?php

/**
 * @package   OpenEMR Module: LogiCoy eRx
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace LogiCoy\ERx\Tests;

use LogiCoy\ERx\Prescription\HeldDraftStoreInterface;

class InMemoryHeldDraftStore implements HeldDraftStoreInterface
{
    /** @var array<string, array<string, mixed>> draft uuid => row */
    public array $rows = [];

    public function insert(string $draftUuid, int $pid, int $facilityId, int $userId, array $fields): void
    {
        $this->rows[$draftUuid] = $fields + [
            'draft_uuid' => $draftUuid,
            'pid' => $pid,
            'facility_id' => $facilityId,
            'provider_user_id' => $userId,
            'status' => self::STATUS_HELD,
            'erx_medication_uuid' => null,
        ];
    }

    public function find(string $draftUuid, int $pid, int $facilityId, int $userId): ?array
    {
        $row = $this->rows[$draftUuid] ?? null;

        return $row !== null && $this->owns($row, $pid, $facilityId, $userId) ? $row : null;
    }

    public function listWaiting(int $pid, int $facilityId, int $userId): array
    {
        return array_values(array_reverse(array_filter(
            $this->rows,
            fn(array $row): bool => $this->owns($row, $pid, $facilityId, $userId)
                && $row['erx_medication_uuid'] === null
        )));
    }

    public function updateFields(string $draftUuid, int $pid, int $facilityId, int $userId, array $fields): bool
    {
        if (!$this->isHeld($draftUuid, $pid, $facilityId, $userId)) {
            return false;
        }
        $this->rows[$draftUuid] = array_merge($this->rows[$draftUuid], $fields);

        return true;
    }

    public function delete(string $draftUuid, int $pid, int $facilityId, int $userId): bool
    {
        if (!$this->isHeld($draftUuid, $pid, $facilityId, $userId)) {
            return false;
        }
        unset($this->rows[$draftUuid]);

        return true;
    }

    public function claim(string $draftUuid, int $pid, int $facilityId, int $userId, int $staleAfterSeconds): bool
    {
        if (!$this->isHeld($draftUuid, $pid, $facilityId, $userId)) {
            return false;
        }
        $this->rows[$draftUuid]['status'] = self::STATUS_PROMOTING;

        return true;
    }

    public function release(string $draftUuid): void
    {
        if (($this->rows[$draftUuid]['status'] ?? '') === self::STATUS_PROMOTING) {
            $this->rows[$draftUuid]['status'] = self::STATUS_HELD;
        }
    }

    public function markPromoted(string $draftUuid, string $erxMedicationUuid): void
    {
        $this->rows[$draftUuid]['status'] = self::STATUS_PROMOTED;
        $this->rows[$draftUuid]['erx_medication_uuid'] = $erxMedicationUuid;
    }

    private function isHeld(string $draftUuid, int $pid, int $facilityId, int $userId): bool
    {
        $row = $this->find($draftUuid, $pid, $facilityId, $userId);

        return $row !== null && $row['status'] === self::STATUS_HELD && $row['erx_medication_uuid'] === null;
    }

    /** @param array<string, mixed> $row */
    private function owns(array $row, int $pid, int $facilityId, int $userId): bool
    {
        return $row['pid'] === $pid && $row['facility_id'] === $facilityId && $row['provider_user_id'] === $userId;
    }
}
