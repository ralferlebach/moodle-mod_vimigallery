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

/**
 * Upgrade steps for mod_vimigallery.
 *
 * @package    mod_vimigallery
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Execute mod_vimigallery upgrade from the given old version.
 *
 * The shape of a Moodle upgrade function is prescribed: a sequence of
 * "if ($oldversion < N) { ... upgrade_mod_savepoint(N) }" blocks that must stay
 * in version order and must never be reordered or merged. It therefore grows by
 * one branch per release, and is excluded from the phpmd size rules in the
 * makefile rather than being split.
 *
 * @param int $oldversion The version we are upgrading from.
 * @return bool Always true on success.
 */
function xmldb_vimigallery_upgrade($oldversion) {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026081104) {
        $table = new xmldb_table('vimigallery');

        $fields = [
            new xmldb_field('sourcetype', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'upload', 'showauthors'),
            new xmldb_field('sourcecmid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'sourcetype'),
            new xmldb_field('sourcefieldid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'sourcecmid'),
            new xmldb_field('freshness', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, 'live', 'sourcefieldid'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        upgrade_mod_savepoint(true, 2026081104, 'vimigallery');
    }

    if ($oldversion < 2026081105) {
        $table = new xmldb_table('vimigallery');
        $field = new xmldb_field('sourcemode', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'reference', 'freshness');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, 2026081105, 'vimigallery');
    }

    if ($oldversion < 2026081111) {
        // Add the comment and completion settings to the instance.
        $table = new xmldb_table('vimigallery');
        $field = new xmldb_field('allowcomments', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'sourcemode');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $field = new xmldb_field(
            'completioncommentsmin',
            XMLDB_TYPE_INTEGER,
            '10',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'allowcomments'
        );
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Add a content hash to items (nullable: char columns take no empty default).
        $table = new xmldb_table('vimigallery_item');
        $field = new xmldb_field('contenthash', XMLDB_TYPE_CHAR, '40', null, null, null, null, 'authorname');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
            $rs = $DB->get_recordset('vimigallery_item', null, '', 'id, mapjson');
            foreach ($rs as $item) {
                $DB->set_field('vimigallery_item', 'contenthash', sha1((string) $item->mapjson), ['id' => $item->id]);
            }
            $rs->close();
        }

        // Create the comment table.
        $table = new xmldb_table('vimigallery_comment');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
            $table->add_field('galleryid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $table->add_field('itemid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $table->add_field('content', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL, null, null);
            $table->add_field('format', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '1');
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('galleryid', XMLDB_KEY_FOREIGN, ['galleryid'], 'vimigallery', ['id']);
            $table->add_key('itemid', XMLDB_KEY_FOREIGN, ['itemid'], 'vimigallery_item', ['id']);
            $table->add_key('userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
            $table->add_index('itemid-timecreated', XMLDB_INDEX_NOTUNIQUE, ['itemid', 'timecreated']);
            $dbman->create_table($table);
        }

        upgrade_mod_savepoint(true, 2026081111, 'vimigallery');
    }

    if ($oldversion < 2026081112) {
        $table = new xmldb_table('vimigallery');
        $field = new xmldb_field(
            'enablecompare',
            XMLDB_TYPE_INTEGER,
            '1',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'completioncommentsmin'
        );
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, 2026081112, 'vimigallery');
    }

    if ($oldversion < 2026081117) {
        // Provenance of a materialised item, so the privacy API can find and
        // remove copies of a learner's work that live in a gallery.
        $table = new xmldb_table('vimigallery_item');
        $field = new xmldb_field('sourceuserid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'contenthash');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, 2026081117, 'vimigallery');
    }

    if ($oldversion < 2026081123) {
        // A stable identity for the origin record. The content hash is ambiguous
        // whenever two maps are identical and stays as an integrity marker only.
        $table = new xmldb_table('vimigallery_item');
        $field = new xmldb_field('sourcekey', XMLDB_TYPE_CHAR, '255', null, null, null, null, 'sourceuserid');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, 2026081123, 'vimigallery');
    }

    if ($oldversion < 2026081125) {
        // Contributors to a materialised item. A frozen group map is joint work,
        // so one sourceuserid cannot describe it; without this the privacy API
        // could not find a group member's contribution at all.
        $table = new xmldb_table('vimigallery_item_user');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
            $table->add_field('itemid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('itemid', XMLDB_KEY_FOREIGN, ['itemid'], 'vimigallery_item', ['id']);
            $table->add_key('userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
            $table->add_index('itemid-userid', XMLDB_INDEX_UNIQUE, ['itemid', 'userid']);
            $dbman->create_table($table);
        }
        upgrade_mod_savepoint(true, 2026081125, 'vimigallery');
    }

    if ($oldversion < 2026122401) {
        // Copies of model solutions from a quiz were known by the version of the
        // question they came from. Every new version looked like another map, and the
        // comments on the old one were lost. From now on the question is the identity.
        $rs = $DB->get_recordset_sql(
            "SELECT i.id, i.sourcekey
               FROM {vimigallery_item} i
               JOIN {vimigallery} g ON g.id = i.galleryid
              WHERE g.sourcetype = 'qtype' AND i.sourcekey LIKE 'qt%'"
        );
        foreach ($rs as $item) {
            $entryid = $DB->get_field('question_versions', 'questionbankentryid', [
                'questionid' => (int) substr($item->sourcekey, 2),
            ]);
            if ($entryid) {
                $DB->set_field('vimigallery_item', 'sourcekey', 'qe' . $entryid, ['id' => $item->id]);
            }
        }
        $rs->close();
        upgrade_mod_savepoint(true, 2026122401, 'vimigallery');
    }

    if ($oldversion < 2026122402) {
        // Which question of the quiz a map belongs to, and in which version. Copies made
        // before get it with their next refresh.
        $table = new xmldb_table('vimigallery_item');
        foreach (['questionslot' => 'sourcekey', 'questionversion' => 'questionslot'] as $name => $previous) {
            $field = new xmldb_field($name, XMLDB_TYPE_INTEGER, '10', null, null, null, null, $previous);
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        upgrade_mod_savepoint(true, 2026122402, 'vimigallery');
    }

    if ($oldversion < 2026122701) {
        // Whose work a stored map is. So far this was read from the people linked to it, and
        // these links go when somebody asks to be forgotten.
        $table = new xmldb_table('vimigallery_item');
        $field = new xmldb_field('learnerwork', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '1', 'questionversion');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        require_once(__DIR__ . '/upgradelib.php');
        vimigallery_upgrade_learnerwork();
        upgrade_mod_savepoint(true, 2026122701, 'vimigallery');
    }

    if ($oldversion < 2027010101) {
        // However many comments and maps there are, a page finds the ones it shows in one of these
        // indexes, in the right order and without counting or sorting the others.
        foreach (
            [
                'vimigallery_item' => ['galleryid-visible-sortorder-id' => ['galleryid', 'visible', 'sortorder', 'id']],
                'vimigallery_comment' => [
                    'itemid-timecreated-id' => ['itemid', 'timecreated', 'id'],
                    'galleryid-userid-timecreated' => ['galleryid', 'userid', 'timecreated'],
                ],
            ] as $name => $indexes
        ) {
            foreach ($indexes as $indexname => $fields) {
                // Second argument null is equivalent to XMLDB_INDEX_NOTUNIQUE here: xmldb_index::set_attributes
                // sets unique = !empty($type), so null yields a non-unique index. We pass null because the Moodle
                // PHPStan stub types the parameter as string|null and rejects the bool false (= XMLDB_INDEX_NOTUNIQUE).
                $index = new xmldb_index($indexname, null, $fields);
                if (!$dbman->index_exists(new xmldb_table($name), $index)) {
                    $dbman->add_index(new xmldb_table($name), $index);
                }
            }
        }
        // The new one takes its place.
        $table = new xmldb_table('vimigallery_comment');
        $index = new xmldb_index('itemid-timecreated', null, ['itemid', 'timecreated']);
        if ($dbman->index_exists($table, $index)) {
            $dbman->drop_index($table, $index);
        }
        upgrade_mod_savepoint(true, 2027010101, 'vimigallery');
    }

    return true;
}
