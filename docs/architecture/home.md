# Home

This document covers Domů, the event's first screen, in each phase of the event.

## Domů

**Domů** (`GET /`, `templates/homepage.twig`) is built by `Module\Home\HomeModel::build()` from the event's `dates`, read on the Prague calendar: `phase` is `before`, `during` or `after` (`null` for an event without dates, rendered as during). What the reader still has to do, the login included, is the checklist (below), in every phase.

`HomeModel::build()` returns a `Home\View\HomeView`, readonly like its parts under `src/Module/Home/View/`: the `phase` (a string, because the template compares it with one), the date heading, the `Countdown` (before the start only), today's notifications, and from the start the `NextUpView` of `NextItem` cards. `Home\ShowAction` renders it with the checklist, the newest notification (before the start only), the quick links and the toast as the `HomePage`.

## Reads

`Home\ShowAction` reads the participant once in every phase, for their registration, their programmes, and the role and subcamp that pick their notifications; a logged-out reader costs no provider read. For a paired one on an event with `programs` it then reads the programmes, the sections and the registration window, each best effort. A failed read from the provider never fails the page:

- the participant: no checklist and no `Můj program`, and only the notifications for everyone; a session KissJ no longer knows logs the reader out, and this very page says so in a toast and asks them to log in;
- the programmes: the auto-enrolled ones are missing from `Můj program`, the registered ones stay;
- the programmes, the sections or the window: a reminder to pick programmes is not among the notifications, the checklist has no `programmes` item, and `Všechno máš hotovo.` is not said, since that is not known.

The notifications are read, and the message database opened, in every phase on an event with `info`. That read is not best effort: a message database that fails fails Domů, before the start too, as it does Nástěnka, and telemetry reports it.

## Before the start

**Before the start**, in this order: the logo, the checklist, the newest notification the reader may see (`HomePage::$latest`, a reminder only while it holds for them, one `.news` card followed by the button `Všechny notifikace` to Nástěnka; neither without a notification), the device card, the countdown `Potkáme se už za N dní` with the event's range (`HomeModel::range()`, `19.–23. 5. 2027`), and the highlight links. The range is a `<p class="card-date">`, set at `--fs-sm` (14px) under the 17px heading, as a programme row's name and meta (`home.css`); its weight is the event's.

## From the start

**From the start** (and after the end): the date heading (`Pátek 21. 5.`, `data-home-date`), today's notifications as full `.news` cards (`NotificationList::today()`, the same markup as Nástěnka, a programme message only for a reader whose programmes (`Audience::mine()`, registered and auto-enrolled) include it, a role message only for a paired reader of that role, under `Pro: <label>`, and a subcamp message only for one in that subcamp, under `Pro: <name> subcamp`, and a reminder only for one it still holds for, without such a line, as on Nástěnka ([info.md](info.md)); which ones count as today's stays the server's choice), a `Starší notifikace` link to Nástěnka, then `Můj program` (`<section class="next-up" data-next-up>`, `HomeModel`'s `nextUp`, built on `Programs\NextUp::nextUp()`): every programme of the participant (their registrations and the preregistered programmes kissj auto-enrols them in by role and subcamp, `Audience::mine()`) is a `.link-card.is-highlight.next-card` with `data-start`/`data-end` instants, `data-time`/`data-until` (written as `Programs\Times::CLOCK`, `9:00`/`do 12:30`) and `data-location`, plus the section's title as a third line. The server shows the running one and the next two (`HomeModel::NEXT_SHOWN = 3`, the first three not over, `NextItem::$shown`), each with its lead line in `data-next-lead` (`HomeModel::lead()`, `NextItem::$lead`: `Právě · do 12:30 · Žlutý les` once started, `Za 25 min · 14:00 · Modrý les` within the hour, the minutes rounded up and exactly an hour included, else `14:00 · Modrý les`), and renders every other card `hidden` with an empty lead; it hides the box when everything is over. That is what a reader without JavaScript sees. Then the checklist, while an item on it is `todo` or `waiting`, and the device card. Each card links to the programme's sheet in Moje, `programy/moje#section-<sectionId>-program-<id>` (`NextItem::$sectionId`, from the programme, 0 for none), which the Program screen opens as Moje scrolled to that programme with its sheet open ([programs.md](programs.md), "The sheet has an address"), and carries `data-deep-link`, which tells the loader to keep that cross-screen hash link inside the app (push the entry with its hash and `go()`; a Program screen already wired reads the hash on `screen:shown`) instead of a plain navigation. The highlight links close the screen. The emergency box is not on Domů any more; it is Nástěnka's crisis contact.

## The checklist

What the event still wants from the reader is worked out in two pure classes. `App\Program\Pending` says what is open, for Domů's checklist and for the organisers' reminders alike, and `Module\Home\Checklist::build()` turns it into the items of a `View\Checklist`.

`Pending::blocksFor()` gives the reader's required blocks ([programs.md](programs.md), "Blocks"); nobody is asked to pick in an optional one:

- They are built from the programmes the reader may enrol in by KissJ's strict rule, `Audience::canEnrol()`: neither auto-enrolled nor open, the role in `targetRoles` (an empty list is nobody, `ot` has no shortcut), the subcamp in `targetSubcamps` or that list empty. Výběr shows by the lenient `Audience::shows()`, so it can list a block that is not counted here.
- A programme the reader holds without being offered it (an organiser assigned it) joins the blocks too, because KissJ refuses whatever overlaps it. Alone it makes no block, and an open one fills none.
- A block is left out from the second the last programme of a required section on offer in it starts: KissJ then refuses every one of them (`started`). A missed block is therefore neither on the checklist nor a reason for a reminder, while a block with a later one still to start is. An optional programme that can still be picked keeps no block here: required 9:00 to 10:30 beside optional 10:00 to 12:00 is asked for until 9:00.

`Pending::unpicked()` lists the blocks that hold none of the reader's programmes, none while they may not enrol, and `Pending::missingBlocks()` counts them.

`Pending::of()` lists `programmes` (a required block without a pick, and the registration is `paid` or not known: KissJ lets nobody else enrol) and `deal:<slug>` for each deal not done. `Pending::participantsMissingProgrammes()` applies the same to all of `getEnrolments()`, building the blocks once per role, subcamp and set of assigned programmes. Neither looks at the registration window. `Pending::holding()` does: it is `of()` with `programmes` only while the window is ahead or open (`canStillPick()`) and every read was made, and it decides which reminders a reader sees.

`Checklist::build()` gives these items, `todo` first, then `waiting`, then `done`, each group in this order:

| Key | When | State | Label | Link |
|---|---|---|---|---|
| `login` | not paired; then the only item | todo | `Přihlas se do aplikace` | Profil |
| `status` | `open` | todo | `Dokonči registraci v KissJ` | `kissjUrl` |
| `status` | `closed` | waiting | `Registrace čeká na schválení` | none |
| `status` | `approved` | todo | `Zaplať registraci` | `kissjUrl` |
| `status` | `paid` | done | `Registrace je zaplacená` | none |
| `deal-<slug>` | each deal | todo or done | the deal's name | its `url`, else `kissjUrl`; none when done |
| `programmes` | before the window | waiting | `Výběr programů začne 15. 3. v 18:00` | none |
| `programmes` | window open, blocks missing | todo | `Zbývá ti vybrat 2 bloky` | Výběr |
| `programmes` | window open, none missing | done | `Programy máš vybrané` | none |

There is no `programmes` item without `programs`, for a reader with no blocks (the event has none, none is offered to them, or no required programme of theirs is still to start), while the registration is known and not `paid`, after the window or without one. The window's start belongs to it and its end does not (`RegistrationWindow::state()`), as on the sheet. An event without `kissjUrl` has the KissJ items without a link. A paired reader whose participant could not be read has no checklist (`null`), and neither has one with no item, such as a reader of a local event without registration data: nothing is known about them, so nothing is said. `done` is true when every item is, as for a paid reader with nothing else after the window. A deal's `url` is a secret: it is the item's link and nothing else, and no code of the registration is on the checklist.

**On the screen** (`homepage.twig`'s `checklist` macro) it is a `<section class="checklist">` headed `Co ještě zbývá`, one row per item, each at least 44px high. Before the start a checklist with every item done is the single line `Všechno máš hotovo.`; from the start it is not rendered. A row's mark (a ring, a clock, a tick) is decoration: the state is said in words to a screen reader after the label, `(zbývá)`, `(čeká se)` or `(hotovo)`. An item's key is its `data-key`, never an id, because a deal's slug may hold characters an id must not. A link out of the app opens in a new tab (`rel="noopener"`), which the loader leaves to the browser and the worker does not answer, and `Referrer-Policy: same-origin` ([http.md](http.md)) sends that site no `Referer`.

**Morph keys.** The checklist, each notification, the buttons `Všechny notifikace` and `Starší notifikace` and each highlight link carry a `data-key`: unkeyed paragraphs are matched by position, so the first notification to arrive on an open Domů would turn the first highlight link into the button and leave its `target` on it (`NewsLiveTest`).

**Kept copies.** Domů is a document of the worker's list, so a login, a logout, a register, a withdrawal and a swap purge its stored copy with the rest and it is fetched again ([service-worker.md](service-worker.md)); after a logout no stored page holds a deal's link. In the page, `refreshAll()` checks Domů after a write made in place and shows the new checklist when the reader comes back to it ([shell-and-loader.md](shell-and-loader.md)). A copy read offline shows the checklist as it was.

## The device clock

Domů is rendered for the day it was fetched on and read on others: a copy cached days ago, or one read offline. So its clock-driven parts are drawn again from the device clock by `www/js/home/`. `home/index.js` subscribes three draws to `ui/clock.js`'s `onClockRedraw()`, in this order: `drawNextUp` (`home/nextup.js`), `drawCountdown` and `drawHomeDate` (`home/countdown.js`). They run after `ui/reltime.js` has redrawn the relative times, on every redraw of the clock ([shell-and-loader.md](shell-and-loader.md)). `drawNextUp` corrects the server's pick of `Můj program`: `shownCards()` picks the first `NEXT_SHOWN` (`3`, the same value as `HomeModel::NEXT_SHOWN`) cards not over by the device clock, `nextLead()` rewrites each shown card's lead, the others are hidden, and the box is hidden when none is left. `nextLead()` and `HomeModel::lead()` write the same words at the same moment, which `HomeModelTest` and `tests/js/home.test.js` pin on the same cards, at the start and at exactly an hour ahead, so on a fresh copy the script changes nothing. The countdown counts whole Prague days to the start (`den`/`dny`/`dní`) and is hidden from the start on; the date heading is `data-home-date`, in the same words `HomeModel::todayLabel()` uses. The pure parts (`nextLead()`, `shownCards()`, `czechDays()`, `daysUntil()`, `dateLabel()`) are exported and tested in `tests/js/home.test.js`.

The device card that Domů shows is described in [shell-and-loader.md](shell-and-loader.md), its second step, the notifications, in [push.md](push.md).
