<?php

declare(strict_types=1);

namespace app\assets;

class FixtureLiveAsset extends FixtureLiveReplayAsset
{
    public $css = [
        'bundles/fixture/live-replay-common.css',
        // SIP-0304 §3: the live page sits on the replay's shell (band, stage, ticker, lineup,
        // panel); live.css only adds what the live has on top (tactics, inline substitutions).
        'bundles/fixture/replay.css',
        'bundles/fixture/live.css',
        'bundles/match-3d/match-3d.css',
    ];

    public $js = [
        'bundles/fixture/live-replay-common.js',
        'bundles/fixture/live.js',
        // SIP-0304 §3: panel tabs and collapse, commentary history, steppers, timeline markers.
        'bundles/fixture/live-shell.js',
        // SIP-0320 phase 2: animated 3D scene driven by the Go positions, in place of the
        // SIP-0281 pitch.
        'bundles/match-3d/fullscreen.js',
        'bundles/match-3d/match-3d.js',
    ];
}
