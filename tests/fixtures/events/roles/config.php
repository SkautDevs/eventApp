<?php

// A fixture event with roles: the inbox event without `inbox`. fixtures/roles.json gives
// participants 1 and 2 the role `ist` and participant 3 the role `tl`, and
// fixtures/registered.json makes all three participants the local source knows.
return [
    'name' => 'Roles Test Event',
    'features' => ['info', 'push'],
    'colors' => ['background' => '#ffffff', 'link' => '#0000ee', 'base' => '#000000', 'darker' => '#000000', 'primary' => '#000000', 'text' => '#000000', 'text-invert' => '#ffffff'],
    'assets' => ['menuLogo' => '', 'mainLogo' => ''],
    'homepage' => ['footerText' => '', 'footerLinkLabel' => '', 'footerLinkHref' => ''],
];
