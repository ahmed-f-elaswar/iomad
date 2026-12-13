<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace local_peermind;

/**
 * An explicit failure talking to Peer Mind. Callers must not substitute values.
 *
 * @package    local_peermind
 * @copyright  2026 Peer Mind maintainers
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class peermind_exception extends \moodle_exception {
    /** @var int HTTP status, or 0 when no response was received. */
    public readonly int $status;

    /**
     * Constructor.
     *
     * @param string $errorcode One of the local_peermind error strings.
     * @param int $status HTTP status or 0.
     * @param string|null $detail Non-secret detail for logs.
     */
    public function __construct(string $errorcode, int $status = 0, ?string $detail = null) {
        $this->status = $status;
        parent::__construct($errorcode, 'local_peermind', '', $status, $detail);
    }
}
