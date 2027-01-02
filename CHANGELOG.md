# Changelog — mod_vimigallery



## 1.2.0, build 2027010200

Needs mod_vimipad 2027010200. A candidate for 1.2.0, still MATURITY_ALPHA. The plugin itself works as in build 2027010102.

### Development
- A release now needs one start: the workflow "Release orchestrator" takes a tag, uses or starts the required checks on its commit, and publishes
  only if all of them are green. Files that are already published are never replaced. CONTRIBUTING.md describes it.
- Releases come with a bill of materials in the format CycloneDX 1.6.
- The test tools use glob 15, as versions before 15.0.14 have two known weaknesses. They are not part of the package.

### Documentation
- The README is shorter. It no longer repeats which combinations the pipeline tests, and no longer explains how to verify signed packages that are
  not there yet. It says where releases are published. The text of a signed release will have the command to verify it.

## 1.2.0-dev, build 2027010102

A state for development, not for real use. Only mod_vimigallery changes; the other three plugins stay at 2027010100.
This build fixes the failing CI of build 2027010101 without changing any runtime behaviour.

### Fixed
- The upgrade step from 2027010101 no longer fails static analysis. The two `xmldb_index` objects for the new indexes are now
  built with `null` as the type argument instead of the `XMLDB_INDEX_NOTUNIQUE` constant. Both mean exactly the same thing — a
  non-unique index, because `xmldb_index::set_attributes()` reads the type as `!empty($type)` — but the Moodle PHPStan stub types
  the argument as `string|null` and rejected the constant's boolean value `false`. The indexes created are unchanged. The fix is
  in the shipped PHP, so it no longer depends on the PHPStan baseline, which `git archive` strips via `.gitattributes`.
- The S5 Playwright story now matches the keyset comment pages it is meant to exercise (the "Show all comments" link without a
  count, the "Last page" link, and no assertion on the old per-map error text). This alignment was missing from the build that
  reached `development`.

## 1.2.0-dev, build 2027010101

A state for development, not for real use. Only mod_vimigallery changes; the other three plugins stay at 2027010100.

### Fixed
- Reading comments now has a bound in the database as well, not only in PHP: however many comments there are, a page reads
  only the few it shows. The album asks each map for its latest in one round trip; the page with all comments walks them by
  keyset (First/Previous/Next/Last), not by counting. No comment is deleted. (#26, dynamischer PEN-Test)
- The gallery's list of maps is bounded in the database too: hidden and unreadable maps are left out before the limit counts,
  and at most MAX_ITEMS are read. (#26)

### Added
- Indexes `itemid, timecreated, id` and `galleryid, userid, timecreated` on the comments, and `galleryid, visible, sortorder, id`
  on the items, so a page finds what it shows without scanning the rest. Upgrade step 2027010101.

## 1.2.0-dev, build 2027010100

Needs mod_vimipad 2027010100. A state for development, not for real use.

### Added
- A page with all comments on a map, 50 at a time. The album leads to it where it does not show all of them. (#26)

### Fixed
- Comments from before the limits of build 2026123102 no longer make a page too large, and neither do those from a backup. None of them is
  deleted. The album reads the latest 50 comments on each map and 500,000 characters altogether. (#26)

## 1.2.0-dev, build 2026123102

Needs mod_vimipad 2026123102. A state for development, not for real use.

### Changed
- One person can write up to 1000 comments with 200,000 characters altogether in a gallery. A page shows all comments on its maps, so before
  one person could make it too large for everybody. (#26)
- A database entry or a submission whose map is damaged has a place in the album and says so there. Before, it was missing without a word.
  Quiz answers have worked this way already. (#26)

### Fixed
- Large maps in a database or a ViMi Pad activity no longer keep a page from coming up. The album read all of them although it shows one, and
  about 25 large maps of one person were enough to break the course page for everybody. Now one map is read at a time, as for a quiz. (#26)
- The comparison of large maps no longer runs into the time limit. Two maps with 200 concepts take a fraction of a second. (#26)
- A copy that was restored from a backup is found again when the person asks what is stored about them, also if they are no longer in the
  course or only the gallery was backed up. Copies that were restored before are not repaired. (#26)
- Comments on hidden maps are not read for the page, and arranging a gallery does not read its maps. (#26)
- A map number with too many digits is refused like any other wrong number, not with an error of the database. (#26)

## 1.2.0-dev, build 2026123100

No changes to the plugin itself. Needs mod_vimipad 2026123100. A state for development, not for real use.

## 1.2.0-dev, build 2026123002

Needs mod_vimipad 2026123002. A state for development, not for real use.

### Changed
- A map is drawn by its own diagram form, whatever has been noted down for it or for the activity. In the comparison,
  two maps of different forms are each drawn by their own. (#31)
- The canvas has no end, and two buttons show the whole map or bring back the regular size of 100 %. In the comparison
  each side has its own. There are no buttons for changes any more, not even greyed-out ones. (#31)
- Interim states of a map are not shown, only submissions or, where the gallery is set to it, the current state.

### Build and tests
- Browser stories show the 20 reference maps of mod_vimipad from every source, as they are now and as copies. (#31)

## 1.2.0-dev, build 2026123000

A state for development, not for real use.

### Fixed
- If a new order could not be stored, the page of the teacher kept showing it, although everybody else still got the old
  one. Now the list goes back to the stored order, and the next attempt counts. Several moves in a row are sent one
  after the other, so that an earlier one cannot arrive last. (ralferlebach/moodle-mod_vimipad#49)

### Build and tests
- The pipeline also builds `amd/src/failure.js` again and compares the result.

## 1.2.0-dev, build 2026122907

No changes to the plugin itself. A state for development, not for real use.

### Build and tests
- A browser story for a live gallery of quiz answers: an older map, a damaged one, and somebody who is taken out of
  the group while the gallery is open. The browser workflow installs qtype_vimipad for it. (#26, #29)

## 1.2.0-dev, build 2026122906

Needs mod_vimipad 2026122800, like before. A state for development, not for real use.

### Fixed
- A map of a quiz that cannot be read says so in its place in the album and in the comparison. It was an
  empty tile, or missing, depending on how it was opened. (#29)
- If the connection is lost, commenting, turning to the next map and arranging say so. With Moodle 4.5 to
  5.2 nothing happened. The message is where people are, not in a dialogue.
- A live gallery of quiz answers could take a very long time if the database had not yet noticed how many
  attempts there are, as after a restore or on a new site. It now asks two simple questions instead of
  one complicated one.

### Changed
- The overview of a live gallery of a quiz reads one map, however the others are written. Unusual but
  valid ones were all read in full. (#29)
- What counts as a map is the same for quizzes, databases and ViMi Pad activities. Something whose elements are
  no lists is none.

### Documentation
- The README says what the limit of 200 means for a live gallery and for a quiz with several questions. (#29)
- The working papers are gone from docs/. A summary is in "How versions 0.1.0 to 1.0.0 came about" below. (#30)

## 1.2.0-dev, build 2026122905

No changes to the plugin itself. A state for development, not for real use.

### Documentation
- GOVERNANCE.md says who decides, who has which role and who has access. CODE_OF_CONDUCT.md says how
  people treat each other here. (mod_vimipad #32)
- Commits have to be signed off, see CONTRIBUTING.md. It also says how dependencies are chosen. (mod_vimipad #32)
- docs/architecture.md describes the parts and interfaces, docs/security.md what is protected and how.
  Working papers have moved out of the repository.
- The README has a quick start and says how to verify a download.

### Build and tests
- A release is signed: a statement by Sigstore says from which commit and by which workflow the ZIP was
  built. (mod_vimipad #32)

## 1.1.1, build 2026122904

A maintenance release after an external review. Works with mod_vimipad from build 2026122800.

The security advisories that 1.1.0 announced are about version 1.0.0. There is none for 1.1.1. (#28)

### Security
- A gallery that is embedded in the course page shows its maps, names and comments only to
  people who may open it. Somebody who was kept out by an access restriction could read them
  there. Please update if you use this display mode. (#26)

### Fixed
- A comment can contain characters such as `<`. A "<3" was refused with a technical message.
- If somebody else is changing the gallery for too long, the message says so.
- The completion rule works in the default and in the bulk completion form of a course.

### Added
- Comments, changes of the arrangement, refreshes and the list of galleries are logged. The
  logs do not contain texts of maps or comments.

### Changed
- A live gallery of quiz answers or model solutions takes the same number of database queries for
  1 and for 200 attempts, and reads only the map that is shown first. Turning to a map loads this
  one only, however many questions the quiz has. (#26)

### Documentation
- The README says who sees what in a live gallery and in one with stored copies.

### Build and tests
- A browser story for a gallery on the course page that is for one group only.
- The buttons for arranging are tested while somebody else changes the gallery.
- Updates of the test tools and the GitHub actions.

## 1.1.0, build 2026122800

The first stable release after 1.0.0. The entries below, from "1.1.0-dev", say in detail what
has changed since then. Needs mod_vimipad 2026122800.

### After an update from 1.0.0
- Several fixes concern security. Please do not stay on 1.0.0. Details follow in security
  advisories.
- Stored galleries follow the access rules of their source. Somebody may see fewer maps than
  before.

### Fixed
- Turning to another map says which one is shown. A comment that has been posted is read out,
  and the focus stays at the button.
- The album has a name for screen readers.

### Documentation
- SECURITY.md promises a first response to a report within seven calendar days. (#10)

### Build and tests
- Checked once with the screen reader Orca. The same way is a browser story.

## 1.1.0-dev, build 2026122701

### Fixed
- Resetting a course deletes the stored copies of learners' maps also when the people linked
  to them have been forgotten. Each stored map now says whose work it is. The upgrade and the
  restoring of older backups work that out from where the map came from. Uploaded maps and
  model solutions stay.
- A copy of a map that a whole course shares names those who worked on it, for the privacy
  export and deletion.
- When the data of a person is deleted, the comments on the copies of their maps go as well.

### Build and tests
- The pages are checked at 400 % zoom.

## 1.1.0-dev, build 2026122502

Needs mod_vimipad 2026122502.

### Security
- Which submissions of a ViMi Pad activity somebody sees is decided by the activity itself,
  with separate groups and closed groups as there.

### Added
- Completion by viewing works. It needs a gallery on a page of its own, because one on the
  course page is never opened. The form says so.
- Resetting a course offers to delete the comments and the stored copies of learners' maps.

### Changed
- A gallery on the course page needs no query of its own any more.
- Settings from a backup or a web service are held to what the form offers.
- A request that gets no answer within a minute ends with a message.
- The description of the activity is no longer shown twice.

### Build and tests
- A pull request from development to main is tested with mod_vimipad and the other plugins
  as they are on development. After the merge main is checked against main.

## 1.1.0-dev, build 2026122501

### Security
- Graders get the model solutions of those answers only that the quiz lets them see, with
  separate groups and groupings as for the answers themselves.

### Changed
- The comparison pairs an answer with the solution of the very question that was answered,
  not by its place and version, which two questions drawn at random can share. Both carry
  the name of the question, and an answer has a link to its solution. Where question or
  solution are gone there is none. (#13)
- A backup keeps the order of maps and comments on every database.

### Build and tests
- No known vulnerability of any level in the packages for testing. parse5 is at 8.1.1, so
  that no exception is left. Findings of a lower level are named in the log. (#10)

## 1.1.0-dev, build 2026122402

### Changed
- Maps from a quiz say which question they belong to and in which version. When answers
  are compared, graders also get the model solutions of the versions that were really
  attempted, also for questions drawn at random. (#13)
- Files that hold no map, or are too large, are refused by name in the form. They used to
  be left out without a word. A map whose file has become unreadable keeps its place and
  its comments, and the page for arranging names the file.
- Arranging, hiding and commenting wait for a refresh and the other way round.

### Fixed
- With names switched off, the name of an author in an uploaded file stays hidden however
  the file writes it.

### Build and tests
- A coverage figure that has a floor and is missing, or that has nothing to count, now fails
  the check, and so does code without a floor. Exceptions need a written reason.
- After each measurement the pipeline checks that every test file has run.
- More code counts as critical: the pages for arranging and comparing, and the renderer.

## 1.1.0-dev, build 2026122401

### Security
- Maps from a database or a quiz follow all the rules of that activity.

### Changed
- A map leaves a gallery only if its original is gone. That a source lists only its
  newest maps, or that a person may not see a map, is no reason any more. If there are
  more maps than a page shows, a message says so. (#14, #8)
- The model solution of a quiz comes from the version of the question that the quiz uses.
  It stays the same item, with its comments, when the question gets a new version. An
  attempt is shown with the question it was made with, whatever has become of the quiz
  since. (#13)

### Fixed
- Two refreshes at the same time could store maps twice.

### Build and tests
- Every coverage figure is at least 90 %, and the pipelines fail below that. This holds
  for lines and branches, pages, code that decides about access, AMD modules and changed
  lines.
- The measurement no longer crashes with Xdebug 3.5: only files of the plugin are
  measured, not what the tests put in place of the database.
- A test with random sequences of changes, rights and refreshes checks that a refresh
  never loses, doubles or exposes a map. (#9)
- New tests for the pages, for every web service and for every upgrade step.
- The browser stories run when somebody starts them, no longer at every push. They must
  have run on the commit before a release.
- The browser stories log in again at once if Moodle has emptied the password field.

## 1.1.0-dev, build 2026122400

### Changed
- A refresh keeps the order of the maps and the hidden ones. New maps are added at
  the end.
- The similarity of two maps does not depend on which one is on the left.

### Fixed
- A refresh by somebody who may not see every map of the source removed the other
  maps from the gallery, with their comments. They now stay as they are, and a
  message says how many. A gallery pointed at another source starts afresh. (#8)
- The comparison page showed the names of the authors even if the gallery does not
  show them, which is the default. Without names the maps are now numbered, and
  names inside uploaded files are not sent to the browser either.
- If a refresh fails half way, the gallery stays as it was.

### Build and tests
- The pipelines wait up to ten minutes for a branch of mod_vimipad that is behind,
  and then say which build is missing. Every job of a run uses the same commit.
- Coverage has separate figures for pages and for the code that decides about access
  and stored data. Pages count among the branches.

## 1.1.0-dev, build 2026122301

### Security
- Output on the comparison page. Details will follow in a security advisory.
- Stored copies of current maps (static and snapshot galleries) were shown to
  everybody who could open the gallery. They now follow the rules of the ViMi Pad
  activity at every view, as live galleries do, for the page, a single map, the
  comparison and comments. (#8)

### Fixed
- A page with the current maps of many groups put every map together, although it
  shows only the first. It now asks the database no more often for a hundred groups
  than for three. Stored galleries read only the first map as well.
- Contributors of a stored map were lost in a restore, and stored copies of current
  maps still pointed to the maps of the old course.

### Build and tests
- Coverage counts lines and branches, separately for PHP and JavaScript, and shows
  the changed lines on their own. A missing report, one from another commit, or one
  that leaves out a file of the plugin stops the pipeline. The floors in
  .github/coverage.json warn until the maintainer confirms them.
- PHPCompatibility for PHP 8.2 to 8.4, and Semgrep with own rules for the ways data
  enters and leaves a Moodle plugin. Both are tried on examples first.
- The browser stories run on development as well, on Moodle 4.5 and 5.3.
- A release also needs the security workflow and the browser stories of both
  Moodle versions. A skipped PHP unit test fails the run.
- The tests of the quiz and database sources run in every pipeline.
- Load test with galleries on several sources, and requests for maps of other
  groups: tests/load/sources.php.

## 1.1.0-dev, build 2026122300

### Added
- A gallery can show the current working state of a ViMi Pad activity, submitted
  or not. In group mode every group is one map, and a reader sees only the groups
  the ViMi Pad activity would show them. (#8)

### Fixed
- Arrow keys pressed in the comment box turned the page.
- The previous and next buttons were covered by the map when no comments were
  shown below it.
- "Scroll both maps together" had no effect on the comparison page.

### Build and tests
- PHP 8.1 is no longer tested. The supported Moodle range is unchanged.
- The pipelines pin their actions, moodle-plugin-ci and PHPStan, keep coverage
  reports for PHP and JavaScript, and have a separate security workflow (npm
  audit, workflow checks, CodeQL, Scorecard) and Dependabot.
- mod_vimipad is resolved once per run, to one commit, for every job. The release
  check refuses runs with different commits, or a commit without a tag.
- A tagged release needs every check in .github/release-requirements.json,
  successful and on the commit that is packed. Missing, skipped or neutral checks
  stop it, and the published ZIP must be the one that was installed for the test.
- Developer scripts answer the web with 404 and an empty page, and are tested for
  it. Development files stay out of the release ZIP.
- PHPStan (level 5, with a baseline of reviewed findings) runs against a real
  Moodle code base.
- Accessibility stories: WCAG 2.2 A and AA rules with axe, use by keyboard alone,
  and use at 200 % zoom.
- Browser stories for hiding a map, comments, comparison and the working state;
  JavaScript unit tests for the viewer, comparison and arranging.
- SECURITY.md and CONTRIBUTING.md; the README names the tested combinations, and
  its badge shows the release pipeline of main.

## 1.1.0-dev, builds up to 2026100601

- Development line after 1.0.0: MATURITY_ALPHA, release 1.1.0-dev. Version
  numbers now advance with every delivered build.

### Added
- A display-check gallery in the Playwright seed holds one map in snapshot
  shape, and story D1 checks that it is drawn at its stored positions, with its
  arrowheads and without editing tools.

### Added
- Plugin logo added as pix/mod_vimigallery-icon-color-200.png and .svg. The
  existing pix/monologo.svg is kept.

### Changed
- The gallery has its own icon. Until now pix/icon.svg was a generic picture
  pictogram from the initial commit, so the activity chooser showed something
  that looked like a stock icon rather than part of the ViMi family. The new
  pix/monologo.svg - the name Moodle has used for activity icons since 4.0 -
  shows stacked image cards with the ViMi network motif, drawn in the same
  stroke and grid as mod_vimipad's icon.

## How versions 0.1.0 to 1.0.0 came about

A summary of the plans and reports from the development. The entries below have the details of each
version. The papers themselves are in the history of the repository. (#30)

| Versions | What was the matter |
|---|---|
| 0.1 | Uploaded maps in an activity of its own or on the course page |
| 0.2 | An album to leaf through with buttons, keys and swipes, map and list, maps from a database, a quiz and a ViMi Pad activity, live or as a stored copy, arranging and hiding |
| 0.3 | Comments and completion by commenting, comparison of two maps side by side with a similarity score |
| 1.0 (September and October 2026) | Joint release of all four plugins with Moodle 5.3 |

Decisions from that time that still hold: every source applies the rules of its own activity, the gallery
never lets anybody change or export a map, and only the map on show and its neighbours are loaded.

## 1.0.0 (2026-10-05)

### Changed
- First stable release: MATURITY_STABLE, release 1.0.0, build 2026100500. The
  whole ViMi Pad family moves to stable together and carries the same build.
- Declared and tested Moodle support extended to 5.3 ($plugin->supported =
  [405, 503]). Moodle 5.3 is now part of every PHPUnit, Behat and release matrix,
  excluded on PHP 8.1 and 8.2 because its composer.json requires PHP >= 8.3.
- README rewritten along the plugin template, with the family overview, the
  capabilities and scheduled tasks each plugin actually ships, and a badge
  linking to the project site.

### Fixed
- Added the missing LICENSE file in the plugin root, which blocked the
  Marketplace review (issue #4).
- Defined the capability string vimigallery:comment, which was declared in
  db/access.php but never translated, so the capability showed its raw key
  (issue #5). Added in all shipped languages.

## 1.0.0-RC1 - 2026-09-11

First release candidate. Maturity raised to MATURITY_RC.



### Fixed
- A gallery set to "On the course page" broke the course page with "Cannot set
  this data from _cm_info_view". set_no_view_link() may only be called before the
  course module reaches its dynamic state; it now runs in
  vimigallery_cm_info_dynamic(). The failure took down the whole course page for
  every participant, not just the activity.

### Added
- PHPUnit tests (tests/course_callbacks_test.php) and a Behat scenario covering
  the callbacks Moodle core runs while rendering the course page. Earlier tests
  only called the plugin directly, so this path was never exercised.
- Playwright user-story suite (Teacher, Student) with a seed, a workflow and a
  video recorded on every run, success included. See tests/playwright and the
  family-wide ViMi_User_Stories.md.
### Fixed
- A test comment started lowercase, which the strict CI lint (moodle-cs) rejects;
  the local check had silently passed because the moodle standard was not
  registered in that run.
- Privacy (P1, release blocker): a context-wide deletion left materialised group
  maps behind. It only removed items with a sourceuserid (individual maps) and,
  for group maps, deleted just the contributor links while the shared mapjson
  stayed. It now removes every learner-derived item - individual maps and group
  maps (no owner but at least one contributor) - along with their contributor
  links and comments, while teacher uploads survive. A null sourceuserid is no
  longer treated as proof that an item is not personal data. Single-contributor
  deletion is unchanged: a shared group map and its other contributors stay.

### Added
- $plugin->supported = [405, 502], matching the rest of the family, with the
  support range stated in the README.
- Moodle 5.1 in development and release CI.
- The release workflow can pin the mod_vimipad dependency to an immutable tag or
  SHA (workflow input or VIMIPAD_RELEASE_REF) and records the qualified SHA in
  the job summary; development runs still float on development.

## 0.3.9 - 2026-08-13

### Fixed
- The settings scenarios named the activity by its display name. That step passes
  its argument straight to modedit.php as the plugin name, so "ViMi Gallery"
  became the component mod_ViMiGallery and Moodle refused it. Moodle 4.5 happened
  not to reach the check, which is why it only failed from 5.0 onwards. The
  scenarios now use the plugin name, vimigallery.

## 0.3.8 - 2026-08-13

### Fixed
- Viewing a gallery threw: view.php instantiated \core\event\course_module_viewed,
  which is abstract. Each module must declare its own subclass naming the table
  the objectid refers to, so mod_vimigallery\event\course_module_viewed now
  exists and is used. Behat caught this because it is the only suite that loads
  the page; a unit test now covers the event as well.

## 0.3.7 - 2026-08-12

### Added
- Group-map provenance. A materialised group submission is joint work, so one
  sourceuserid cannot describe it and the privacy API could not find a group
  member's contribution at all. Items now record every contributor in
  vimigallery_item_user, filled from the parent plugin's public submissions API.

### Changed
- A deletion request from a group member removes only that person's link. The map
  and its group label stay, because the map also holds other people's work and
  the group name is not a person. This mirrors how mod_vimipad anonymises shared
  contributions rather than deleting them. An individual map remains this
  learner's own work and its copy is still deleted.
- Contributors travel through backup and restore with user mapping, and are
  cleared on rebuild and on deleting the activity.

## 0.3.6 - 2026-08-12

### Fixed
- Added the missing CamelCaseNamespace exclusion to phpmd.xml. The plugin now
  reports zero findings.

### Changed
- The AMD target can refresh the browserslist database with
  BROWSERSLIST_UPDATE=1 (off by default).

## 0.3.5 - 2026-08-12

### Fixed
- Provenance was lost for quiz submissions: normalise_entries() dropped
  sourceuserid, so a materialised learner answer reached the item table with no
  owner and the privacy API could not find, export or delete it.
- Live source ids were positional (qs0, vp0, ...). A submission arriving between
  the initial render and a lazy fetch shifted every later id, so a slide could
  show one learner's name beside another learner's map. Ids now derive from the
  origin record (attempt and slot, or snapshot).
- Comments were re-linked across a rebuild by content hash, which cannot tell
  identical maps apart - empty maps, a shared template, identical answers - and
  could move a comment onto someone else's map. Items now carry a stable
  sourcekey and are matched on that; the hash remains an integrity marker.
- Posting a comment required only mod/vimigallery:comment, and the service did
  not check visibility. It now requires view as well, and refuses hidden items.
- README described the 0.1.0 skeleton; it now describes the plugin as it is.
- Changelog consolidated into descending order with the duplicate 0.2.5 merged.

## 0.3.4 - 2026-08-12

### Changed
- PHPMD findings reduced from 368 to zero, by refactoring rather than by
  silencing: datafield_source::get_items() (104 lines, NPath 16416) split into
  resolve/fetch/build steps; qtype_source and vimipad_source likewise; the
  renderer's render_gallery() (138 lines) and render_compare() (104 lines) split
  into per-slide, per-pane and control builders; mod_form::definition(),
  data_preprocessing(), prepare_source_fields(), validate_source_selection() and
  rebuild_items() each split into named parts.
- Added phpmd.xml, a curated ruleset that excludes only the rules contradicting
  the Moodle coding standard, each with its reason.

### Fixed
- qtype_source::get_items() carried an unused $DB global.

## 0.3.3 - 2026-08-12

### Added
- Load-test results for the album fetch are documented in
  tests/load/RESULTS-2026-08-12.md: 46 436 requests across both runners with zero
  errors, and a response size flat to within 152 bytes across 24 805 fetches,
  which is the direct evidence that the lazy path does no per-album work.
- A test-js target running Jest, now part of `make check`.

### Changed
- Frontend dependencies can be refreshed before Jest with NPM_REFRESH=1
  (npm update plus npm audit fix --force). Off by default: --force accepts
  breaking major versions, which changes the bundled output and therefore the
  committed amd/build artefacts.
- `make load-seed` now fails when the seed script fails, instead of reporting
  success and writing an empty .load-env.

## 0.3.2 - 2026-08-12

### Fixed
- Five language keys were defined twice in both en and de (novimipads,
  source_vimipad, sourcemode_submissions, vimipadsource, vimipadsource_help),
  left over from the same incomplete merge that duplicated the form element.
  phpcs rejects duplicate keys, so this broke the lint job.
- The qtype reference loop set an item is provenance from a variable that does not
  exist in that scope. It happened to yield the right value (null), since a
  reference map is teacher content, but the code was misleading; it now says so
  explicitly.

### Added
- Load-test harness (tests/load): seed, JMeter plan and k6 script for the album is
  lazy item fetch, plus a README. Not distributed (export-ignore), downloads and
  results gitignored.

## 0.3.1 - 2026-08-12

### Changed
- Real lazy loading of maps. The page now carries only its first map; every
  further map is fetched through the new mod_vimigallery_get_item web service as
  the viewer reaches it. Previously each map was read from the database, held in
  PHP, escaped and written into the HTML on every page view, even though only one
  is ever on screen. The service resolves items through the same renderable the
  page uses, so item visibility and the per-viewer security of live sources apply
  unchanged; a failed fetch leaves the slide retryable instead of blank.

## 0.3.0 - 2026-08-12

First beta. Maturity raised from ALPHA to BETA.

### Added
- Provenance on materialised items (sourceuserid), so the privacy API can find,
  export and remove copies of a learners work that live in a gallery. A deletion
  request removes the copy rather than anonymising it: the copy is derived data
  and the source activity remains the authoritative record. Teacher uploads are
  untouched. The column travels through backup and restore with user mapping.

### Changed
- Comments for a gallery page load in two queries instead of two per map.
- All three activity sources batch author and group names into one query and are
  bounded by source_interface::MAX_ITEMS (newest first, then chronological). This
  matters most for the quiz source, where each attempt needs its own question
  usage load that cannot be batched.
- Optional peer plugins degrade gracefully: if qtype_vimipad or datafield_vimipad
  is not installed, the corresponding source yields an empty gallery instead of
  failing on a missing table.

### Tests
- Privacy coverage for materialised learner maps (discovery, userlist, export,
  deletion, and that teacher uploads are not affected) and a query-budget test
  for the comment loader.

## 0.2.15 - 2026-08-12

### Security
- compare.php now requires mod/vimigallery:view. Previously only login was
  checked, so a user whose view access had been removed could still reach the
  comparison via the direct URL.
- Curation actions (move, hide, show, refresh) are POST-only. They were reachable
  as plain links, which makes a state change something a prefetch or an embedded
  URL could trigger; the sesskey check alone did not prevent that.

### Fixed
- Deleting a gallery now removes its comments as well, instead of leaving
  orphaned rows (or failing where the foreign keys are enforced).
- Rebuilding the item set runs in a transaction: a failure while reading or
  writing the source no longer leaves the gallery emptied.
- The chosen source activity is validated server-side (exists, right module type,
  same course, and for a database source the field belongs to that activity and is
  a ViMi Pad field). The form only offered same-course activities, but the posted
  ids were taken on trust.
- Source ids are remapped on restore. sourcecmid/sourcefieldid used to be written
  back verbatim, so a restored gallery could point at a missing module or at an
  unrelated one with the same numeric id. A source that did not travel with the
  backup now resets the gallery to an empty upload gallery.
- Items materialised from another activity are no longer included in a backup
  taken without user information: they are copies of learners work and carry
  their names.
- Uploaded maps are validated against the public ViMi Pad map policy and bounded
  in size; the privacy notice no longer claims the plugin stores no personal data,
  and materialised items are declared in the privacy metadata.
- Removed three duplicated blocks left by an incomplete merge (the vimipadsource
  form element, its preprocessing, and the vimipad branch in the source fields).

## 0.2.14 - 2026-08-12

### Fixed
- Install failed under moodle-plugin-ci because the new item content-hash column
  was a CHAR NOT NULL with an empty-string default, which XMLDB rejects (the
  emitted debugging message fails every install-dependent CI cell). The column is
  now nullable with no default in both install.xml and the upgrade step; existing
  rows are back-filled with their hash on upgrade, and comment re-linking treats an
  empty/absent hash as no match.

## 0.2.13 - 2026-08-11

### Added
- Jest coverage for the dependency-free gallery JS logic: the compare views
  scroll coupling (including its re-entrancy guard) and the comment DOM builder
  (which renders author and body as text, preventing markup injection). The logic
  now lives in amd/src/logic.js, imported by both compare.js and viewer.js, so the
  tested code is the shipped code.
- CI: a dedicated Jest job, and the AMD build-reproducibility gate now covers all
  modules (viewer, compare, logic, arrange) rather than only viewer.

## 0.2.12 - 2026-08-11

### Added
- Backup/restore roundtrip test: proves a gallerys settings, items (with content
  hash) and comments (re-linked, with user mapping) survive a course backup and
  restore into a new course.
- Behat scenarios: creating a gallery with the comment and compare options, and
  reaching the compare view. All steps resolve against existing step definitions.

## 0.2.11 - 2026-08-11

### Added
- Side-by-side comparison: when the teacher enables it, a "Compare" view lets
  users place any two maps of the gallery next to each other, both read-only.
- Optional similarity score between the two maps, computed with mod_vimipads
  public scoring facade (token matching), shown as a percentage.
- Optional coupled scrolling so both panes move together.

## 0.2.10 - 2026-08-11

### Added
- Per-map comments: learners with the new mod/vimigallery:comment capability can
  comment on each map in the album when the teacher enables comments. Comments are
  posted via a web service and appended in place.
- Completion rule "require comments": mark the activity complete once a learner has
  posted at least a configurable number of comments.
- Comments survive a rebuild/refresh: each item now carries a content hash and
  comments are re-linked to the same map by content; comments on maps that have
  disappeared are removed.
- Full privacy provider covering comments (export and deletion) and backup/restore
  of comments (with the userinfo setting).

## 0.2.9 - 2026-08-11

### Fixed
- CI: the datafield and qtype source tests now skip gracefully when their optional
  peer plugin (datafield_vimipad / qtype_vimipad) is not installed, instead of
  failing. This plugins own CI only installs mod_vimipad as a dependency, so the
  qtype integration tests could not create a vimipad question there. The tests run
  fully in an environment where the peer plugins are present.

## 0.2.8 - 2026-08-11

### Added
- Qtype submissions mode: a gallery can show the learners submitted maps from the
  vimipad questions of a Quiz. Visibility follows the quiz: a learner sees only
  their own finished attempts; a viewer with report/grade access sees everyone, and
  under separate groups only their own groups. Completes both qtype modes.

## 0.2.7 - 2026-08-11

### Added
- Drag-and-drop reordering on the arrange page (core/sortable_list) persisted via a
  new mod_vimigallery_reorder web service. The up/down links remain as an accessible,
  no-JavaScript fallback. New curation::set_order operation.

## 0.2.6 - 2026-08-11

### Added
- Arrange (curation) page for teachers (mod/vimigallery:manageitems): reorder maps,
  hide or show individual maps, and refresh a materialised static/snapshot source
  from its origin. Order and visibility persist. Live sources have no stored items
  and are not curated. A link to the page appears on the gallery for managers.
- New curation service (`\mod_vimigallery\local\curation`) with move, visibility
  and normalise operations.

## 0.2.5 - 2026-08-11

### Added
- ViMi Pad source: a gallery can draw from a ViMi Pad activity. Submissions mode
  shows the submitted maps (a learner sees their own; a grader sees all; separate
  groups honoured). Reference mode shows the model solution to graders (a teacher
  may publish it via static/snapshot). The qtype source now also offers the
  submissions option in the form (qtype submissions extraction remains a later
  step; qtype currently returns reference only).
- All three source adapters (datafield, qtype, vimipad) are covered by the shared
  factory and normalised source interface.
- mod_vimipad source: a gallery can draw from a ViMi Pad activity, showing either
  its model solution (reference mode, graders only live) or the submitted maps
  (submissions mode). Submissions follow the activity access rules: a learner sees
  only their own and their groups; a grader sees all, subject to separate groups.
- Completes the three activity source adapters (datafield, qtype, vimipad) behind
  the shared source factory. The source mode setting now also offers submissions.

## 0.2.4 - 2026-08-11

### Added
- Qtype source: a gallery can draw the model solutions of the ViMi Pad questions
  of a Quiz activity (reference mode). Model solutions are shown live only to
  users who may grade the quiz; a teacher can publish them to everyone via a
  static/snapshot freshness.
- New source mode setting and a shared source factory covering datafield and
  qtype. Schema: sourcemode column with an upgrade step.

### Note
- Qtype submissions mode (learners attempt responses) is planned as a separate
  step (it involves the quiz attempt data model).

## 0.2.3 - 2026-08-11

### Added
- Source adapters: a gallery can now draw its maps from a Database (mod_data)
  activity field (datafield_vimipad) instead of uploads. New source configuration
  on the activity (source type, database field, freshness).
- The datafield source strictly follows the source database access rules: the
  viewer must be able to view its entries, unapproved entries are hidden unless
  the viewer may approve or owns them, and separate groups are honoured.
- Freshness: 'live' reads the current entries per viewer at view time; 'static'
  and 'snapshot' materialise a copy of the maps the teacher can see when the
  activity is saved. Default is live.
- Schema: source columns added to the vimigallery table with an upgrade step.

## 0.2.1 - 2026-08-11

### Changed
- The showtabs setting is now functional: it drives mod_vimipad's new read-only
  Map/List toggle (showViewToggle). Dependency raised to mod_vimipad 2026080810
  (0.9.10).

## 0.2.0 - 2026-08-11

### Added
- Album/swipe: multiple maps are shown one at a time with previous/next controls,
  a counter, keyboard (arrow keys) and touch-swipe navigation. The active map and
  its immediate neighbours are mounted lazily. A single map shows no controls.
- Per-profile form configs are delivered via a JSON script element (deduplicated),
  keeping js_call_amd arguments small. Added `styles.css` for the album layout.

## 0.1.0 - 2026-08-11

### Added
- Initial skeleton of the ViMi Gallery activity module (depends on mod_vimipad).
- `displaymode` setting: `page` (link and description, like mod_page) or `course`
  (embedded on the course page with no link, like mod_label).
- Uploaded JSON maps are stored and shown read-only through mod_vimipad's
  embeddable editor (mountValue, read-only, lazy-mounted, dynamic height with a
  minimum). Settings `showtabs` and `showauthors` (the tab toggle is wired through
  and takes effect once mod_vimipad exposes a read-only view toggle).
- Backup/restore and a null privacy provider (no personal data yet).
