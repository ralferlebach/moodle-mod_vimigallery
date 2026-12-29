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

namespace mod_vimigallery\fixtures;

/**
 * The database, and how much is read from it.
 *
 * @package    mod_vimigallery
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class counting_database {
    /** @var int How many records have been read. */
    public int $rows = 0;

    /** @var int How many bytes they had. */
    public int $bytes = 0;

    /** @var int How many large texts were among them. */
    public int $large = 0;

    /**
     * Constructor.
     *
     * @param \moodle_database $database The database.
     * @param int $limit From how many bytes a text is large.
     */
    public function __construct(
        /** @var \moodle_database The database. */
        private \moodle_database $database,
        /** @var int From how many bytes a text is large. */
        private int $limit
    ) {
    }

    /**
     * Pass on a call.
     *
     * @param string $name The method.
     * @param array $arguments Its arguments.
     * @return mixed What the database answers.
     */
    public function __call(string $name, array $arguments): mixed {
        $result = $this->database->$name(...$arguments);
        if (str_starts_with($name, 'get_') && !in_array($name, ['get_in_or_equal', 'get_columns', 'get_manager'], true)) {
            foreach (is_array($result) ? $result : [$result] as $row) {
                $this->rows++;
                foreach ((array) $row as $value) {
                    $length = is_scalar($value) ? strlen((string) $value) : 0;
                    $this->bytes += $length;
                    $this->large += (int) ($length >= $this->limit);
                }
            }
        }
        return $result;
    }
}
