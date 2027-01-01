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

namespace mod_vimigallery\source;

use mod_vimipad\api\value;

/**
 * What a gallery takes for a map, wherever it comes from.
 *
 * This is less than {@see value::validate()} asks of a map that somebody saves. A gallery shows
 * what is there: maps from older versions, whose elements may have ids that are refused today,
 * and maps without a profile, which are concept maps. The editor can show all of them. It cannot
 * show something else than lists of elements, and the size has the same limit as everywhere.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class map_reader {
    /** @var string The profile of a map that names none. */
    public const DEFAULT_PROFILE = 'conceptmap';

    /** @var int How much of the beginning of a text {@see map_reader::glance()} needs. */
    public const HEAD_LENGTH = 160;

    /**
     * The profile of a map.
     *
     * @param string|null $json The text.
     * @return string|null The profile, or null if this is no map that can be shown.
     */
    public static function profile(?string $json): ?string {
        if ($json === null || strlen($json) > value::MAX_BYTES) {
            return null;
        }
        $map = json_decode($json, true);
        if (!is_array($map) || !isset($map['nodes'])) {
            return null;
        }
        foreach (['nodes', 'relations', 'containers', 'memberships'] as $kind) {
            if (isset($map[$kind]) && (!is_array($map[$kind]) || !array_is_list($map[$kind]))) {
                return null;
            }
        }
        $profile = $map['profile'] ?? null;
        return is_string($profile) && preg_match('/^\w{1,40}$/D', $profile) ? $profile : self::DEFAULT_PROFILE;
    }

    /**
     * Why a text for which {@see map_reader::profile()} finds none is no map.
     *
     * @param string $json The text.
     * @return string What mod_vimipad calls it.
     */
    public static function fault(string $json): string {
        return strlen($json) > value::MAX_BYTES ? 'toolarge' : 'notjson';
    }

    /**
     * An item for somebody who opens it.
     *
     * @param \stdClass|null $item The item, or null if there is none.
     * @return \stdClass|null The same.
     * @throws \moodle_exception If its map is damaged.
     */
    public static function whole(?\stdClass $item): ?\stdClass {
        if (!empty($item->damaged)) {
            throw new \moodle_exception('error:invalidmapvalue', 'mod_vimipad', '', $item->fault);
        }
        return $item;
    }

    /**
     * What can be told of a text from its two ends, without reading all of it.
     *
     * @param string $head Its first {@see map_reader::HEAD_LENGTH} characters.
     * @param string $tail Its last character.
     * @return string|null The profile that a map would have, as far as it is named there. Null if it is no map for sure.
     */
    public static function glance(string $head, string $tail): ?string {
        if (!preg_match('/^\s*(\{|$)/D', $head) || trim($head . $tail) === '' || !preg_match('/^[}\s]$/D', $tail)) {
            return null;
        }
        return preg_match('/^\s*\{\s*"profile"\s*:\s*"(\w{1,40})"/', $head, $match) ? $match[1] : self::DEFAULT_PROFILE;
    }
}
