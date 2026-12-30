<?php

declare(strict_types=1);

namespace app\assets;

class FixtureReplayAsset extends FixtureLiveReplayAsset
{
    public $css = [
        'bundles/fixture/live-replay-common.css',
        'bundles/fixture/replay.css',
        'bundles/match-3d/match-3d.css',
    ];

    public $js = [
        'bundles/fixture/live-replay-common.js',
        'bundles/fixture/replay.js',
        // SIP-0304 §3: manager replay layout (timeline markers, lineup bar, panel); idle elsewhere.
        'bundles/fixture/replay-view.js',
        // SIP-0320: animated 3D replay (match-3d.js) in place of the SIP-0281 pitch.
        // #146: full-screen view, mounted by match-3d.js next to the camera switch.
        'bundles/match-3d/fullscreen.js',
        'bundles/match-3d/match-3d.js',
    ];
}
