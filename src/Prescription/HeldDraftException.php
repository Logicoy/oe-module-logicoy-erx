<?php

/**
 * A held draft could not be used: it is not there, or another request is
 * creating it at LogiCoy right now.
 *
 * @package   OpenEMR Module: LogiCoy eRx
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace LogiCoy\ERx\Prescription;

use RuntimeException;

class HeldDraftException extends RuntimeException
{
    public const NOT_FOUND = 'not_found';
    public const BUSY = 'busy';

    private string $reason;

    public function __construct(string $reason)
    {
        $this->reason = $reason;

        parent::__construct('Held draft unavailable: ' . $reason);
    }

    public function getReason(): string
    {
        return $this->reason;
    }
}
