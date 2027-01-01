moodle-mod_vimigallery
======================

[![Moodle Plugin CI](https://github.com/ralferlebach/moodle-mod_vimigallery/actions/workflows/moodle-release.yml/badge.svg?branch=main)](https://github.com/ralferlebach/moodle-mod_vimigallery/actions/workflows/moodle-release.yml?query=branch%3Amain)
[![MDL Shield](https://img.shields.io/endpoint?url=https%3A%2F%2Fmdlshield.com%2Fapi%2Fbadge%2Fmod_vimigallery)](https://mdlshield.com/plugins/mod_vimigallery)
[![Coverage Status](https://coveralls.io/repos/github/ralferlebach/moodle-mod_vimigallery/badge.svg?branch=main)](https://coveralls.io/github/ralferlebach/moodle-mod_vimigallery?branch=main)
[![OpenSSF Baseline](https://www.bestpractices.dev/projects/18894/baseline)](https://www.bestpractices.dev/projects/18894)
[![OpenSSF Best Practices](https://www.bestpractices.dev/projects/18894/badge)](https://www.bestpractices.dev/projects/18894)
[![ViMi Pad: Gallery](https://img.shields.io/badge/ViMi%20Pad-Gallery-0f6cbf)](https://ralferlebach.github.io/Moodle-ViMiPad-Plugins/)

The ViMi Gallery activity shows a set of ViMi Pad knowledge maps as an album - one map at a time, with previous and next controls - either embedded on the course page or behind a link.

ViMi Pad is not a single plugin but a family of four that work as one system. They are released
together, carry the same version number and the three satellites declare the activity as a
dependency, so a satellite is only ever as current as the activity it was qualified against.

* **mod_vimipad** is the editor and the data model: it owns the map itself - nodes, relations, containers, revisions, snapshots, annotations and grades - and exposes the public map API that the other three build on.
* **mod_vimigallery** is the reading view: it shows a set of maps as an album, one at a time, embedded on the course page or behind a link.
* **qtype_vimipad** turns a map into a quiz question: learners answer by drawing, and the answer is marked automatically against a reference map.
* **datafield_vimipad** adds a map as a field type in the Database activity, so a map can be one column of a collection.

This README documents **mod_vimigallery** - the second bullet point above. The other three plugins
are documented in their own repositories.

Because the responsibilities are split this way, the gallery never parses map data itself. It hands
every map it shows to the activity's map API, which is why a map that would not open in the editor
also never reaches a reader here.


Requirements
------------

This plugin requires Moodle 4.5 and supports Moodle 4.5 to 5.3, the range declared as `$plugin->supported` in version.php.

These combinations are tested automatically for every release:

| Moodle | PHP | Database |
|---|---|---|
| 4.5 | 8.2, 8.3 | MariaDB, PostgreSQL |
| 5.0 | 8.2, 8.3 | PostgreSQL, MariaDB |
| 5.1 | 8.3 | PostgreSQL, MariaDB |
| 5.2 | 8.3 | PostgreSQL |
| 5.3 | 8.3 | PostgreSQL |

Other PHP versions that your Moodle release accepts may work, but are not tested here.

It also requires the ViMi Pad activity, declared as a dependency in version.php. Install both from the same release:
every build pins the activity build it was tested against:

* **mod_vimipad (ViMi Pad)** - required dependency: the gallery renders through its embeddable read-only editor and validates through its map API\
  https://github.com/ralferlebach/moodle-mod_vimipad
* **qtype_vimipad (ViMi Pad question type)** - optional, only needed to show reference maps from a Quiz\
  https://github.com/ralferlebach/moodle-qtype_vimipad
* **datafield_vimipad (ViMi Pad database field)** - optional, only needed to show maps from a Database activity\
  https://github.com/ralferlebach/moodle-datafield_vimipad

The two optional peers degrade gracefully: if they are absent, the corresponding source yields an
empty gallery rather than an error.


Motivation for this plugin
--------------------------

Maps are worth reading, not only worth making. Once a class has produced thirty concept maps, the
interesting work is comparing them - and that is exactly what the editor is not for: it is built for
one person changing one map.

This plugin separates reading from editing. It collects maps from wherever they already live -
submissions, database entries, quiz reference answers or uploaded files - and presents them as an
album a reader can page through, compare side by side and comment on, without any risk of changing
them.


Installation
------------

Install the plugin like any other plugin to folder
/mod/vimigallery

See http://docs.moodle.org/en/Installing_plugins for details on installing Moodle plugins

Verifying a download
--------------------

Next to the ZIP every release has its SHA-256 checksum and, from 1.2.0 on, a signed statement about which commit
and which workflow it was built from. GitHub signs it by means of Sigstore, so there is no key to download. With the
command line tool of GitHub:

`gh attestation verify moodle-mod_vimigallery-<version>.zip --repo ralferlebach/moodle-mod_vimigallery`

The command fails if the file was changed or was not built by the pipeline of this repository. Without
the tool, `sha256sum -c moodle-mod_vimigallery-<version>.zip.sha256` tells whether the file has arrived complete.



Quick start
-----------

1. You need a course with a ViMi Pad activity in which somebody has handed in a map, or a map that was exported as a file.
2. Add the activity "ViMi Gallery" to the course. Choose the ViMi Pad activity as the source and the submissions as what is shown, or upload the file.
3. Save and open it. Turn the pages with the arrows. With comments switched on, readers can write below each map, up to 1000 comments and 200,000 characters for each person in a gallery. The album shows the latest 50 comments on each map, or fewer if they are very long, and leads to the page with all of them.


Usage & Settings
----------------

After installing the plugin, it does not do anything to Moodle yet. Add a ViMi Gallery activity to a
course and choose where its maps come from: a ViMi Pad activity, a Database field, a Quiz question,
or files you upload.

For a ViMi Pad activity you can also choose which state is shown: the model solution, the maps as
they were submitted, or the current working state, submitted or not. In group mode the working state
shows one map per group, and a reader sees only the groups the ViMi Pad activity would show them.

The gallery has no site-wide settings. Everything is decided per activity: whether it appears
embedded on the course page or behind a link, whether author names are shown, whether readers may
comment, and whether the side-by-side comparison is offered. A gallery can read its source live or
keep a saved copy, which is what makes a snapshot of the class's work possible at a chosen moment.

If you want to learn more about using activity plugins in Moodle, please see https://docs.moodle.org/en/Activities.


Capabilities
------------

This plugin also introduces these additional capabilities:

* **mod/vimigallery:addinstance** - Add a ViMi Gallery to a course. By default, this is assigned to managers and editing teachers.
* **mod/vimigallery:view** - View a ViMi Gallery. By default, this is assigned to all participating roles.
* **mod/vimigallery:comment** - Comment on the maps in a gallery. By default, this is assigned to students and teachers.
* **mod/vimigallery:manageitems** - Curate the gallery: reorder maps and hide individual ones. By default, this is assigned to teachers and managers.


Scheduled Tasks
---------------

This plugin does not add any additional scheduled tasks.


How this plugin works / Pitfalls
--------------------------------

A gallery does not store maps of its own unless you ask it to. In live mode it reads its source each
time someone opens it, so it always shows the current state and obeys the access rules of the
activity the maps come from - a learner never sees through the gallery what they could not see
directly.

In static mode the gallery keeps a copy taken when you saved the activity, which is what makes it
usable as a record: the album stays as it was even if the underlying maps keep changing. That copy
can be refreshed from the source at any time.

**Saving a copy publishes it.** This is the difference that matters most when you choose a mode:

| | Live | Static or snapshot |
|---|---|---|
| Whose rights decide which maps are in the album? | Those of each reader, at the moment of reading. | Those of the person who saves or refreshes the gallery. |
| Who sees them? | Each reader sees only what the source activity would show them. | Everybody who may open the gallery sees all of them. |
| Model solutions | Only for people who may grade in the source activity. | For everybody who may open the gallery. |
| Submissions, quiz answers and database entries | Rules of the source apply: groups, approval of entries, review options of the quiz. | These rules are not applied again. Copies of all groups and of entries not yet approved are visible, if the person who saved the gallery could see them. |
| Working state of a ViMi Pad activity | Rules of the source apply. | Rules of the source still apply to every reader. Nobody has handed these maps in, so a copy does not publish them. |

So use a saved copy to show results on purpose, for example model solutions after an exam. If the
right time has not come yet, restrict access to the gallery or hide it. A restriction also holds back
the maps, names and comments of a gallery that is embedded in the course page. To keep single maps
back, hide them on the page for arranging the gallery.

Rendering goes through the activity's embeddable read-only editor, so a map looks here exactly as it
does in the editor, including its diagram form, and nothing on this page can modify it.

**Pitfall:** a gallery in static mode will not show later edits until you refresh it. That is the
point of the mode, but it surprises people who expect the album to follow the course.

**Pitfall:** when a teacher opens a submission again in ViMi Pad, it is no submission any more. It leaves
a live gallery at once. A saved copy stays, because it was published on purpose, until somebody refreshes
the gallery.

**Pitfall:** author names are only as meaningful as the source allows. Maps materialised from group
work name the group's contributors, not a single author.

**Pitfall:** a gallery on the course page is never opened, so it cannot be completed by viewing. Show it
on a page of its own for that, or let it be completed by commenting.


Data and privacy
----------------

* The plugin stores comments, the order of the maps and, if you ask for a saved copy, copies of the maps with the names of their authors. It sends nothing to other services.
* The plugin supports Moodle's privacy tools. When the data of one person is deleted, their comments and the copies of their maps go as well. The copy of a joint map stays, without the link to that person.
* Resetting a course offers to delete the comments and the copies of learners' maps, whoever is still linked to them. Uploaded maps and model solutions stay. A gallery that is refreshed afterwards gets new copies, unless the activity was reset as well.
* A gallery with stored copies shows up to 200 maps and says so if there are more. A live gallery takes the 200 latest submissions, entries or quiz attempts, without saying so. A quiz attempt counts once, however many ViMi Pad questions it has, so there can be more than 200 maps.
* A map that cannot be read says so in its place in the album. Copies of it from before are kept.


Theme support
-------------

This plugin is developed and tested on Moodle Core's Boost theme.
It should also work with Boost child themes, including Moodle Core's Classic theme. However, we can't support any other theme than Boost.


Plugin repositories
-------------------

This plugin is not published in the Moodle plugins repository.

The latest development version can be found on Github:
https://github.com/ralferlebach/moodle-mod_vimigallery

An overview of the whole plugin family is published at:
https://ralferlebach.github.io/Moodle-ViMiPad-Plugins/


Security reports and contributions
----------------------------------

Please do not report a security problem in a public issue; see SECURITY.md. How to contribute a change, and which checks it has to pass, is described in CONTRIBUTING.md.


Bug and problem reports / Support requests
------------------------------------------

This plugin is carefully developed and thoroughly tested, but bugs and problems can always appear.

Please report bugs and problems on Github:
https://github.com/ralferlebach/moodle-mod_vimigallery/issues

We will do our best to solve your problems, but please note that due to limited resources we can't always provide per-case support.


Feature proposals
-----------------

Due to limited resources, the functionality of this plugin is primarily implemented for our own local needs and published as-is to the community. We are aware that members of the community will have other needs and would love to see them solved by this plugin.

Please issue feature proposals on Github:
https://github.com/ralferlebach/moodle-mod_vimigallery/issues

Please create pull requests on Github:
https://github.com/ralferlebach/moodle-mod_vimigallery/pulls

We are always interested to read about your feature proposals or even get a pull request from you, but please accept that we can handle your issues only as feature _proposals_ and not as feature _requests_.


Moodle release support
----------------------

Due to limited resources, this plugin is only maintained for the most recent major release of Moodle as well as the most recent LTS release of Moodle. Bugfixes are backported to the LTS release. However, new features and improvements are not necessarily backported to the LTS release.

Apart from these maintained releases, previous versions of this plugin which work in legacy major releases of Moodle are still available as-is without any further updates in the Moodle Plugins repository.

There may be several weeks after a new major release of Moodle has been published until we can do a compatibility check and fix problems if necessary. If you encounter problems with a new major release of Moodle - or can confirm that this plugin still works with a new major release - please let us know on Github.

This plugin is designed to be compatible with all currently supported versions of Moodle, leveraging its latest APIs. However, if you are using a legacy version of Moodle, we kindly advise against installing or using this plugin. Instead, we strongly recommend updating your Moodle instance to a supported version to ensure security and compliance with current technological standards. Thank you for your understanding.


Translating this plugin
-----------------------

The released package of this plugin contains English only. The repository also keeps translations into 15 languages, for testing and as a starting point. Translations into other languages must be managed through AMOS (https://lang.moodle.org), where they will become part of Moodle's official language pack.

As the plugin creator, we continue to maintain the German translation. For all other languages, we kindly ask you to contribute your translations directly in AMOS. These contributions will be reviewed by Moodle's official language pack maintainers before being included in the official repository.

Thank you for supporting the global Moodle community!


Right-to-left support
---------------------

This plugin has not been tested with Moodle's support for right-to-left (RTL) languages.
If you want to use this plugin with a RTL language and it doesn't work as-is, you are free to send us a pull request on Github with modifications.


Maintainers
-----------

The plugin is maintained by\
Ralf Erlebach


Copyright
---------

The copyright of this plugin is held by\
Ralf Erlebach

Individual copyrights of individual developers are tracked in PHPDoc comments and Git commits.
