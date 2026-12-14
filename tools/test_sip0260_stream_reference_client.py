#!/usr/bin/env python3
"""Unit tests for the pure parts of sip0260_stream_reference_client.py (no network).
Run: python3 -m unittest tools.test_sip0260_stream_reference_client -v
     (or: cd tools && python3 -m unittest test_sip0260_stream_reference_client -v)
"""

from __future__ import annotations

import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).parent))

from sip0260_stream_reference_client import (  # noqa: E402
    MatchFrame,
    PlayerPos,
    interpolate_frame,
    lerp,
    parse_frame,
)


class LerpTest(unittest.TestCase):
    def test_midpoint(self) -> None:
        self.assertAlmostEqual(lerp(0.0, 1.0, 0.5), 0.5)

    def test_t_zero_returns_a(self) -> None:
        self.assertAlmostEqual(lerp(0.2, 0.8, 0.0), 0.2)

    def test_t_one_returns_b(self) -> None:
        self.assertAlmostEqual(lerp(0.2, 0.8, 1.0), 0.8)


class ParseFrameTest(unittest.TestCase):
    def test_parses_real_shape(self) -> None:
        # Exact shape captured from a live fixture's SSE "positions" field (SIP-0259 contract).
        raw = {
            "version": 1, "minute": 11, "ball_x": 0.26, "ball_y": 0.5,
            "players": [
                {"id": 4329, "side": "home", "gk": True, "x": 0.04, "y": 0.5},
                {"id": 964, "side": "home", "gk": False, "x": 0.94, "y": 0.23},
            ],
        }
        frame = parse_frame(raw)
        self.assertEqual(frame.version, 1)
        self.assertEqual(frame.minute, 11)
        self.assertEqual(len(frame.players), 2)
        self.assertTrue(frame.players[0].gk)
        self.assertFalse(frame.players[1].gk)

    def test_missing_players_key_gives_empty_tuple(self) -> None:
        frame = parse_frame({"version": 1, "minute": 0, "ball_x": 0.5, "ball_y": 0.5})
        self.assertEqual(frame.players, ())


class InterpolateFrameTest(unittest.TestCase):
    def test_interpolates_ball_and_matched_players(self) -> None:
        prev = MatchFrame(1, 10, 0.2, 0.5, (PlayerPos(1, "home", False, 0.0, 0.0),))
        nxt = MatchFrame(1, 11, 0.4, 0.5, (PlayerPos(1, "home", False, 1.0, 1.0),))
        mid = interpolate_frame(prev, nxt, 0.5)
        self.assertAlmostEqual(mid.ball_x, 0.3)
        self.assertAlmostEqual(mid.players[0].x, 0.5)
        self.assertAlmostEqual(mid.players[0].y, 0.5)

    def test_substitution_falls_back_to_new_frame_without_crashing(self) -> None:
        # Player 1 was subbed off; player 2 came on. No id overlap — must not raise.
        prev = MatchFrame(1, 60, 0.5, 0.5, (PlayerPos(1, "home", False, 0.3, 0.3),))
        nxt = MatchFrame(1, 61, 0.5, 0.5, (PlayerPos(2, "home", False, 0.6, 0.6),))
        mid = interpolate_frame(prev, nxt, 0.5)
        self.assertEqual(mid.players[0].id, 2)
        self.assertAlmostEqual(mid.players[0].x, 0.6)  # no matching old position: uses the new one


if __name__ == "__main__":
    unittest.main()
