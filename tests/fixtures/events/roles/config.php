<?php

// A fixture event with roles and subcamps: the inbox event without `inbox`, with Program.
// fixtures/roles.json gives participants 1 and 2 the role `ist`, participant 3 the role
// `tl` and participant 4 the role `ot`; fixtures/subcamps.json puts participants 1 and 3
// in `orange` (Oranžový) and 2 in `green` (Zelený), and names `purple` (Fialový), which
// nobody is in. fixtures/registered.json makes all four participants the local source
// knows and registers participant 1 for 107, a programme only for `purple`.
// fixtures/programs.json, all on 20 May 2027: 101 for everyone, 102 for `orange`, 103 for
// `green`, 104 for `ist`, 105 for `tl`, 106 for `tl` and `tp` of `orange` and `green`,
// 107 for `purple`.
return [
    'name' => 'Roles Test Event',
    'features' => ['programs', 'info', 'push'],
    'colors' => ['background' => '#ffffff', 'link' => '#0000ee', 'base' => '#000000', 'darker' => '#000000', 'primary' => '#000000', 'text' => '#000000', 'text-invert' => '#ffffff'],
    'assets' => ['menuLogo' => '', 'mainLogo' => ''],
    'homepage' => ['footerText' => '', 'footerLinkLabel' => '', 'footerLinkHref' => ''],
];
