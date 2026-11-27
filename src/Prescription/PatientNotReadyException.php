<?php

/**
 * OpenEMR does not yet hold what the eRx side needs for this patient (a
 * phone, an address, or the height and weight of a patient under 19), so
 * they cannot be registered there or prescribed for.
 *
 * Carries which values are the problem, never who the patient is or what the
 * values are: the message is safe in a log, and the screen builds its own
 * wording from getProblems().
 *
 * @package   OpenEMR Module: LogiCoy eRx
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace LogiCoy\ERx\Prescription;

class PatientNotReadyException extends PrescriptionWriteException
{
    /** @var array<int, string> */
    private array $problems;

    /**
     * @param array<int, string> $problems PatientReadiness::problems() keys
     */
    public function __construct(array $problems)
    {
        $this->problems = array_values($problems);

        parent::__construct('Patient is not ready for eRx: ' . implode(', ', $this->problems));
    }

    /**
     * @return array<int, string>
     */
    public function getProblems(): array
    {
        return $this->problems;
    }
}
