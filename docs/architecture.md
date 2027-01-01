Architecture
============

The gallery shows maps that exist somewhere else, or copies of them. It cannot change a map.

| Actor | Does | Decided by |
|---|---|---|
| Reader | opens the gallery, turns to the next map, compares two, writes comments | `view`, `comment`, and the rules of the source |
| Teacher | chooses the source, arranges and hides maps, refreshes copies | `addinstance`, `manageitems` |
| Moodle | backs up, restores, resets, exports and deletes personal data | core |

The parts
---------

| Part | Where | Task |
|---|---|---|
| Pages | `view.php`, `compare.php`, `comments.php`, `arrange.php`, `classes/output/` | print, process the forms for arranging |
| On the course page | `lib.php`, `vimigallery_cm_info_view()` | the album as part of the course, only for people who may open it |
| Sources | `classes/source/` | read maps from ViMi Pad, from quiz answers and model solutions, and from database fields |
| Copies | `lib.php`, `vimigallery_write_items()` | what a gallery with stored copies keeps, by the identity of the original |
| Curation, comments | `classes/local/` | order, visibility, comments, events |
| Web services | `classes/external/` | the next map, a comment, a new order |

A source answers three questions: which maps does this person see, one of them, and which maps are still there.
A list brings the first map with it; the others are fetched when somebody turns to them, and checked again then.

Live or stored
--------------

A live gallery reads its source at every view, with the rights of whoever looks. A stored one holds copies that a
teacher has published on purpose. Copies of model solutions, submissions, answers and entries are shown to all
readers of the gallery. Copies of working states stay under the rules of their ViMi Pad activity.

Interfaces to the outside
-------------------------

| Interface | Direction | Description |
|---|---|---|
| Web services `mod_vimigallery_*` | in | For the scripts of the page. `db/services.php` lists them. |
| `\mod_vimipad\api`, `\mod_vimipad\profile` | out | Maps, access, similarity. See https://github.com/ralferlebach/moodle-mod_vimipad/blob/main/docs/design/public-api.md |
| Tables of mod_quiz, the question engine, mod_data and qtype_vimipad | out | Read only |
| Uploaded map files | in | JSON or XML, checked like any map |
| Backup, completion, events, privacy | in and out | Moodle's interfaces |

The gallery opens no connections to other servers.
