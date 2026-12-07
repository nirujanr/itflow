<?php

/*
 * NiroGEN customizations - loaded at the end of functions.php (one line, see CUSTOMIZATIONS.md).
 * Everything here only defines functions: nothing runs on load, so a page that never uses it pays
 * nothing, and upstream updates never collide with it.
 */

require_once __DIR__ . '/rmm/pulseway.php';
require_once __DIR__ . '/rmm/huntress.php';
require_once __DIR__ . '/rmm/msp360.php';

/** The RMM Providers kinds NiroGEN adds - merged into rmmProviderKinds() (functions/rmm.php). */
function nirogenRmmKinds(): array
{
    return [
        'pulseway' => nirogenPulsewayKind(),
        'huntress' => nirogenHuntressKind(),
        'msp360' => nirogenMsp360Kind(),
    ];
}
