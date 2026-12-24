<?php

// A fixture event with two required sections, for the time blocks and all they carry:
// Dílny (2) and Semináře (3) are required, Společný program (1) is not.
// fixtures/programs.json, all on 20 May 2027 and offered to `ist` and `tl`: 1 Snídaně
// (auto-enrolled); the morning block 10 Lezení and 11 Keramika, which overlap; 12 Šifry,
// which starts as 11 ends; the afternoon block 20 Kánoe, which overlaps both 21 Divadlo and
// 22 Improliga; 30 Koupání, open and all day in the plain section. fixtures/occupancy.json gives every one but the
// auto-enrolled a row, 21 full; the row of the open 30 is there to be left out. fixtures/registered.json: participant 1 has 10,
// 2 has 20, 3 has 10, 12 and 21, and 4 nothing; fixtures/roles.json makes 1 and 2 `ist`,
// 3 `tl` and 4 `guest`, whom nothing is offered to. The registration window is
// 15 March 2027 18:00 to 23 May 2027. The tests pin the clock: before the window
// 1 March 12:00, open 1 April 12:00, started 20 May 10:00, after 24 May 12:00.
return [
    'name' => 'Blocks Test Event',
    'shortName' => 'Bloky',
    'dates' => ['start' => '2027-05-19', 'end' => '2027-05-23'],
    'kissjUrl' => 'https://kissj.example/v2/event/blocks',
    'features' => ['programs', 'info', 'push'],
    'colors' => ['background' => '#ffffff', 'link' => '#0000ee', 'base' => '#000000', 'darker' => '#000000', 'primary' => '#000000', 'text' => '#000000', 'text-invert' => '#ffffff'],
    'assets' => ['menuLogo' => 'events/obrok19/Obrok19_minilogo.png', 'mainLogo' => 'events/obrok19/Obrok19_tmave_logo_800.png'],
    'homepage' => ['footerText' => '', 'footerLinkLabel' => '', 'footerLinkHref' => ''],
];
