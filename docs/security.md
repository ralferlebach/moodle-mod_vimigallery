Security
========

The assurance case of the gallery. What it takes from the activity is described in https://github.com/ralferlebach/moodle-mod_vimipad/blob/main/docs/security.md

What users can expect
---------------------

1. A gallery shows its maps, names and comments only to people who may open it, on its page, on the course page
   and through the web services alike.
2. A live gallery never shows more than the source would show to the same person. For quiz answers that includes the review options.
3. Hidden maps are out of reach, also for a direct request.
4. Labels, names and comments are shown as text.

What users cannot expect
------------------------

* A stored copy is a publication. Whoever may open the gallery sees it, even if they could not see the original.
  Only copies of working states are different. The README tells teachers so.
* Without author names a map can still contain names that somebody has written into it.

Where trust ends
----------------

Everything that a browser sends is untrusted: numbers of galleries and maps, orders, comments, forms. So are uploaded files,
the contents of a backup, and the maps of all sources, since learners make them.

Likely threats, and what stands against them
--------------------------------------------

| Threat | Countermeasure | Where | Tests |
|---|---|---|---|
| Reading an album on the course page without access | the activity has to be open for this person before anything is printed | `lib.php` | `course_page_access_test`, story C1 |
| Asking for a map by its number | the same selection as for the list, bound to the gallery | `classes/output/gallery.php`, `classes/source/` | `lazyload_test`, `quiz_source_test`, stories T2, W2, W3 |
| Seeing maps of other groups | the source asks mod_vimipad, or applies the rules of quiz and database | `classes/source/` | `source_test`, `working_state_test`, `quiz_source_test` |
| Script in a label, name or comment | escaped output, `textContent` in the scripts | `classes/output/`, `amd/src/` | `pages_test`, stories S1, S3, C1 |
| A foreign page makes a teacher change something | POST and session key | `arrange.php` | `pages_test` |
| Two people arrange or refresh at once | one lock per gallery, one transaction | `lib.php` | `source_limit_test`, `curation_test`, `pages_test` |
| Very large sources | at most 200 maps on a page, only one is read at a time, whatever the source | `source_interface::MAX_ITEMS`, `map_table` | `source_limit_test` |
| Very many or long comments | a limit for each person in a gallery. Also of comments from before that limit, or from a backup, a page reads only the latest 50 on each map and 500,000 characters altogether | `classes/local/comment_service.php` | `post_comment_test`, `old_comments_test` |
| Two large maps to compare | mod_vimipad compares each pair of labels once | `classes/output/compare.php` | `scorer_test` there |
| Personal data left behind | copies carry the id of the learner, also through a backup; privacy provider and reset delete them | `classes/privacy/`, `backup/` | `privacy_test`, `backup_restore_test` |

Principles are those of mod_vimipad: one place decides, deny by default, least rights, check late. The plugin uses
no cryptography; SHA-1 only tells whether two files or copies are the same. How all this is checked is in CONTRIBUTING.md.

Remaining risks
---------------

Comparing two maps of the largest size allowed, 1000 concepts each, takes the server some seconds. The comparison is off by default.

The privacy export of one person reads all of their comments at once, because it has to be complete. It runs in the background.

When a teacher makes or refreshes copies, all maps of the source are read at once.

A gallery reads tables of the quiz and the database activity. If Moodle changes them, a gallery can become empty. The tests on all
supported Moodle versions would show that before a release.
