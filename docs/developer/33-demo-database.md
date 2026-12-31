# Local demo database

Audience: Developers and technical operators.
Status: active.
Applies to: TPF Workbench Symfony backend, local development only.
Last verified: 2026-12-30 (page views, guest visits and traffic sources for the Dashboard; rebuild of `tpfwb_demo_dash`).
Source of truth: `src/Command/Demo/`, `db/demo/`, `tests/Unit/Architecture/DemoStoriesTest.php`, and `concepts/tools/demo-data.py` in the workspace.

A local development database can be filled with three made-up studies and about eight weeks of history, saved, and brought back. The fill sends every write through the platform API with the clock moved back. Demo data never goes into `db/seed/` or a migration.

A rebuild works at any time of day. From 10:00 UTC the last study day is today; before that it is yesterday, so everything planned for a morning is there (`DemoTimeline::lastDay`). The numbers of **today** on the Dashboard are filled only on the day of the rebuild, when it ran after 10:00 UTC.

The stories in `db/demo/stories/` are the source. A save is only a copy of what they made. Data typed in by hand is lost at the next rebuild or restore.

## Commands

Run these from the workspace root. Always pass `--database` and `--redis` unless you mean the development database `tpfwb`. Only the operator fills `tpfwb`. The rebuild time below was measured on 2026-12-30 for `tpfwb_demo_dash`. The other times were measured on 2026-12-29 for a check database.

| Command | What it does | Time |
| --- | --- | --- |
| `python concepts/tools/demo-data.py rebuild --database tpfwb_demo_try --redis 9 --yes` | empty the database, migrate, create the admin, seed the home page, fill every story, check | 1875 s fill, 315 people, 7701 requests (2026-12-30, `tpfwb_demo_dash`) |
| `python concepts/tools/demo-data.py check --database tpfwb_demo_try --redis 9` | run every line of `db/demo/expect/` | 2 s |
| `python concepts/tools/demo-data.py save --database tpfwb_demo_try --redis 9` | write `demo-saves/<name>/` | 1 s |
| `python concepts/tools/demo-data.py list` | name, date, age, size, people, records | under 1 s |
| `python concepts/tools/demo-data.py restore --database tpfwb_demo_try --redis 9 --yes` | save the present state, then load a save and check | 8 s |

`rebuild` of the development database also asks for the database name, stops the scheduler, and writes a save `demo-<date>`. `--only <story>` fills one story. `--no-cache-clear` skips `cache:clear`. `restore` without `--name` takes the newest save whose name starts with `demo-` and whose `about.json` names the same database.

A save older than 14 days is marked `old` in `list`. Its dates no longer fill every screen. Rebuild instead of shifting dates. After a restore of such a save the tool says: "The dates of this save are \<n\> days old and no longer fill every screen. Run rebuild."

## Accounts

The admin and the staff accounts are in [../../db/demo/accounts.json](../../db/demo/accounts.json). The password is the `password` field of that file. Made-up addresses end in `@demo.tpfwb.test`. Never use these accounts on a server.

## What each story holds

| Story | File | Holds |
| --- | --- | --- |
| `diary` | `db/demo/stories/10-diary.json` | running diary study: staff roles, 110 participants, invited and test people, diary / weekly / assessment forms, reminders that have run and that wait, conditions on actions and on two texts of the page `diary-info`, a paused action, attention items, activity, page views on the web and in the app, a morning visit on the last day |
| `trial` | `db/demo/stories/20-trial.json` | finished sleep trial: 130 people, two arms, blinding, two named people (one in each arm), four test participants |
| `site` | `db/demo/stories/30-site.json` | website apps, menus, draft study `memory-study`, showcase page, assets, registration codes, languages, global values, system texts, guest views of `home` and `showcase` with traffic sources |

Shared lists: `db/demo/names.json`, `db/demo/texts.json`. Bundles and small files sit under `db/demo/bundles/` and `db/demo/files/`.

## Where do I find …

Cast emails below are from the rebuild of 2026-12-29. A later rebuild of the same stories keeps the same person numbers.

| Key | E-mail | What they show | Screen |
| --- | --- | --- | --- |
| admin | `admin@demo.tpfwb.test` | the demo admin | Users |
| study-lead | `mara.keller@demo.tpfwb.test` | pages, data, users, groups, actions and jobs of the diary study; Dashboard with jobs and without the usage numbers | Roles |
| data-manager | `jonas.widmer@demo.tpfwb.test` | reads diary records and users, cannot change a page | Data |
| interviewer | `chiara.rossi@demo.tpfwb.test` | enters diary records on behalf of participants | Data |
| content-editor | `emil.brunner@demo.tpfwb.test` | edits and publishes diary pages, cannot open Users | Pages |
| read-only | `nora.steiner@demo.tpfwb.test` | reads every core admin area except the randomized arms, cannot change a group; Dashboard with the usage numbers and visits | Roles |
| four-roles | `lena.meier@demo.tpfwb.test` | one account with four diary roles | Users |
| no-roles | `samira.huber@demo.tpfwb.test` | a staff account with no role | Users |
| blocked-staff | `paul.gerber@demo.tpfwb.test` | a staff account that is blocked | Users |
| coordinator | `elena.fischer@demo.tpfwb.test` | a second study lead | Users |
| night-editor | `marc.dubois@demo.tpfwb.test` | a second content editor | Pages |
| audit-reader | `sofia.moretti@demo.tpfwb.test` | a second data manager | Data |
| trial-lead | `nina.arnold@demo.tpfwb.test` | opens the admin and sees the randomized arms of the sleep trial | Actions |
| trial-blinded | `otto.brunner@demo.tpfwb.test` | opens the admin and works on the sleep trial without seeing the arms | Actions |
| trial-both | `lara.vogel@demo.tpfwb.test` | holds both trial roles | Users |
| anna | `anna.mueller.165@demo.tpfwb.test` | the full diary story: forms, missed days, a reminder, a weekly record corrected twice, an excluded diary record, a visit in the coming week, a waiting mail | Timeline |
| luca | `luca.bernasconi.166@demo.tpfwb.test` | a short participation that ended with a block | Users |
| twin1 | `mia.keller.167@demo.tpfwb.test` | two people with the same name | Users |
| twin2 | `mia.keller.168@demo.tpfwb.test` | two people with the same name | Users |
| longname | `alexandra.christiana.margarethe.von.hohenberg.lindenfels@forschungsgruppen.demo.tpfwb.test` | a name of 70 letters and an address of 90 | Users |
| manygroups | `nina.brunner.170@demo.tpfwb.test` | a member of 10 groups | Users |
| nogroup | `otto.frei.171@demo.tpfwb.test` | no group, no role, never signed in | Users |
| newcomer | `lea.schmid.172@demo.tpfwb.test` | joined on the last day | Users |
| silent | `paul.meier.173@demo.tpfwb.test` | last seen five weeks ago | Users |
| tokyo | `yuki.tanaka.174@demo.tpfwb.test` | another time zone | Users |
| newyork | `chris.walker.175@demo.tpfwb.test` | another time zone | Users |
| test-plain | `tim.probelauf.176@demo.tpfwb.test` | diary test participant with no clock offset | Users |
| test-ahead | `tina.probelauf.177@demo.tpfwb.test` | diary test participant a week ahead | Users |
| test-reset | `tom.probelauf.178@demo.tpfwb.test` | diary test participant put back | Users |
| test-blocked | `tara.probelauf.179@demo.tpfwb.test` | blocked diary test participant | Users |
| mira | `mira.keller.310@demo.tpfwb.test` | a real trial participant, the first allocation | Groups |
| noah | `noah.frei.311@demo.tpfwb.test` | a real trial participant in the other arm than Mira, in every rebuild | Groups |
| test-a | `tina.probelauf.312@demo.tpfwb.test` | trial test participant on its own sequence | Users |
| test-b | `tom.probelauf.313@demo.tpfwb.test` | trial test participant on its own sequence | Users |
| test-c | `tara.probelauf.314@demo.tpfwb.test` | trial test participant on its own sequence | Users |
| test-d | `tim.probelauf.315@demo.tpfwb.test` | trial test participant on its own sequence | Users |
| imported | `frieda.import@demo.tpfwb.test` and five more `*.import@demo.tpfwb.test` | six people of the diary imported from CSV on the last day; status `imported`; no group | Users |

There are twelve test people, all marked as test participants. Search Users for `Probelauf` to find the eight named ones: four of the diary, four of the trial. The other four have drawn names. Search Users for `import` to find the six imported people.

| Known item | Where | Screen |
| --- | --- | --- |
| the wide form | page `diary-assessment`, form `assessment-form` (16 inputs) | Pages, Data |
| the deep page | page `showcase`, 56 sections, six levels | Pages |
| the empty group | group `diary-empty` | Groups |
| the restricted file | `site-image-07` in folder `site-restricted`, group `site-readers` | Assets |
| the failed mail | action **Coordinator copy**, recipient `not-an-address`; Needs attention `delivery_failed` | Actions, Needs attention |
| the page with unpublished changes | page `diary`: three published versions, then a later draft change | Pages |
| unused sections | two sections taken off `showcase` | Unused sections |
| a reused section | a `ref-container` on `showcase` and on `showcase-reuse` | Pages |
| never published | pages `memory-study`, `memory-study-info`, `memory-study-form` | Pages |
| start page | seeded home page | Dashboard |
| Dashboard with visits | page views of participants and of guests; Nora sees the numbers, Mara sees jobs without the numbers | Dashboard |
| live preview | any published public page, for example `/diary` | Preview |
| participant activity setup | tracking on, page time and clicks | Activity |
| one CMS app | `news` | CMS apps |
| records of one app | `news` | CMS app content |
| a new app record | `news` | CMS app form |
| one app record | `news` | CMS app record |
| changed platform texts | five system texts | System texts |
| missing French texts | `en-GB` texts without `fr-CH` | Translations |
| record and page history | Anna's weekly record (form `weekly-form`), corrected twice; three versions of `diary` | Data, Pages |
| texts shown to some people only | page `diary-info`: one text for `en-GB`, one for the group `diary-pilot` | Pages |

## Add data for a new screen

1. Add the request to a story in `db/demo/stories/`.
2. Add a line to that story's file in `db/demo/expect/`.
3. Name the example in a cast `shows` field or in the table above.
4. Try it with `python concepts/tools/demo-data.py rebuild --database tpfwb_demo_try --redis 9 --only <story>`.
5. Rebuild the development database, which also makes the new save.

`tests/Unit/Architecture/DemoStoriesTest.php` reads every story, matches each request to `docs/reference/access/api-routes.json`, checks that every e-mail under `db/demo/` ends in `.test` (`not-an-address` is the one exception), and checks that every condition is JSON Logic: an object with one operator as its only key. Any other object counts as true and shows its section to everybody.

## Story format

One JSON file per story, read in file-name order. All stories share one timeline.

- Top keys: `name`, `start_days_ago`, `setup`, `people`, `cast`, `visits`, `events`, `guest_views`.
- A request has `as` (`admin`, a cast key, or a staff key), `method`, `path` below `/cms-api/v1`, optional `body`, `bundle`, `body_file`, `files`, `expect`, `lock_page`.
- `{ "make_staff": true }` in `setup` creates the staff of that story. `{ "advance": "1w" }` and `{ "reset": true }` move a test participant's clock.
- References such as `${page:diary}`, `${person:anna}`, `${table:diary-form}`, `${app:Testimonials}` (a CMS app by its name) and `${code:available:1}` (the n-th unused registration code) are resolved just before the request, in values and in the keys of an object: `{ "${column:weekly-comment}": "…" }`. Never write a fixed id. An unknown reference stops the run. A bundle holds no references.
- People get generated names and addresses. Only cast members and accounts are named in an event.
- An answer of a visit is one of `int` (a range), `choice` (a list), `text` (a fixed text), `from` (a list of `db/demo/texts.json` in the person's language) or `date_in_days` (a range counted from the visit). `date_in_days` takes an optional `time`, a list of clock times, for a field with date and time. `chance` leaves the answer out when the draw misses.
- Visits send the form, and with `activity: true` also a page view of 1 to 6 minutes and a click. A visit with `mobile` (a share from 0 to 1) also opens its page with `X-Page-View: 1`; that share of people send `X-Client-Type: mobile`. A visit with `on_day` happens on that study day only, for people who are not cast and who joined before that day.
- `guest_views` rows open a page as a guest: `page`, `from_day`, `to_day`, `per_day` (a range), `mobile`, optional `referrers` (host to share). Each view uses visitor `demo-guest-1` to `demo-guest-40`.
- People are created at 09:00 UTC of their join day.
- A story is refused when it is read if it holds an unknown key, an event about a cast member before their `join_day`, a block of a cast member without an `until_day` or on a day before it, or a visit that can fall on the join day and starts before 12:00 (`hours`; `once` with `after_days` 0, or repeated visits).

## What the tool refuses

| Check | Sentence |
| --- | --- |
| database host is not this computer | Only a database on this computer. DATABASE_URL points to \<host\>. |
| development mail is not Mailpit | Local mail must go to Mailpit. Set MAILER_DSN=smtp://localhost:1025 in tpfwb-backend/.env.dev, then start again. |
| `--database` is not `tpfwb_demo_<letters or digits>` | A check database name must match tpfwb_demo_\<letters or digits\>. |
| `--redis` missing or equal to the development Redis number | --redis is needed with --database. / --redis must not be the Redis database number the development database uses. |
| fill sees a remote host | Demo data is only written to a database on this computer. |
| fill mailer is not `null://` | The fill must not send mail. Start it through demo-data.py. |
| fill database is not empty | The fill needs a fresh database. Start it through demo-data.py. |
| restore of another database | This save belongs to another database. |
| story blocks somebody too early | \<path\> block of \<key\> before until_day |
| story has a visit before the person exists | \<path\> visit of \<people\> before 12:00 on the join day |
| restore of an older schema | This save fits an older schema. Run rebuild. |

`app:demo:fill` is registered only in `dev` and `test`. `php bin/console list --env=prod --no-debug` does not name it.

MySQL client tools are read from `MYSQL_BIN`, then `PATH`, then the local MySQL folder. The password travels in `MYSQL_PWD`, never on the command line. The tool never prints a value of the backend env files.
