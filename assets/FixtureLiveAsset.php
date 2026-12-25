<?php

declare(strict_types=1);

namespace app\assets;

class FixtureLiveAsset extends FixtureLiveReplayAsset
{
    public $css = [
        'bundles/fixture/live-replay-common.css',
        'bundles/fixture/live.css',
        'bundles/match-3d/match-3d.css',
    ];

    public $js = [
        'bundles/fixture/live-replay-common.js',
        'bundles/fixture/live.js',
        // SIP-0320 phase 2: animated 3D scene driven by the Go positions, in place of the
        // SIP-0281 pitch.
        'bundles/match-3d/match-3d.js',
    ];
}
