#!/usr/bin/env python3
"""
SIP-0260 — reference SSE client for an external 3D consumer (Unreal, or any engine).

This is NOT the Unreal client itself (that lives outside this repo, per SIP-0260's scope).
It is a small, dependency-free, runnable proof that the SIP-0259 position-frame contract is
consumable end-to-end by an external client with no authentication:

    connect -> parse SSE -> filter "state" ticks -> extract the "positions" frame -> interpolate

An Unreal (or Unity/Godot/whatever) client implements the same four steps in its own language;
this script exists so that logic can be verified and demonstrated without needing the target
engine installed. Stdlib only (urllib), Python 3.8+.

Usage:
    python3 tools/sip0260_stream_reference_client.py <fixture_id> [--base-url http://localhost:30203] [--ticks N]

Example (against a live fixture on localhost):
    python3 tools/sip0260_stream_reference_client.py 12891
"""

from __future__ import annotations

import argparse
import json
import sys
import urllib.request
from dataclasses import dataclass
from typing import Iterator, Optional


@dataclass(frozen=True)
class PlayerPos:
    id: int
    side: str
    gk: bool
    x: float
    y: float


@dataclass(frozen=True)
class MatchFrame:
    """Mirrors worker-go/engine/positions.go's MatchFrame (SIP-0259 contract)."""
    version: int
    minute: int
    ball_x: float
    ball_y: float
    players: tuple  # tuple[PlayerPos, ...]


def parse_frame(positions_json: dict) -> MatchFrame:
    players = tuple(
        PlayerPos(id=p["id"], side=p["side"], gk=bool(p.get("gk", False)), x=p["x"], y=p["y"])
        for p in positions_json.get("players", [])
    )
    return MatchFrame(
        version=positions_json.get("version", 0),
        minute=positions_json.get("minute", 0),
        ball_x=positions_json.get("ball_x", 0.5),
        ball_y=positions_json.get("ball_y", 0.5),
        players=players,
    )


def iter_sse_events(url: str, timeout: float = 30.0) -> Iterator[str]:
    """Yields the raw payload of each `data: ...` SSE line. No auth, no special headers needed —
    this is the same bare HTTP GET any external client (Unreal's HTTP module included) would do."""
    req = urllib.request.Request(url, headers={"Accept": "text/event-stream"})
    with urllib.request.urlopen(req, timeout=timeout) as resp:
        for raw_line in resp:
            line = raw_line.decode("utf-8", errors="replace").rstrip("\n")
            if line.startswith("data: "):
                yield line[len("data: "):]


def lerp(a: float, b: float, t: float) -> float:
    return a + (b - a) * t


def interpolate_frame(prev: MatchFrame, nxt: MatchFrame, t: float) -> MatchFrame:
    """Linear interpolation between two consecutive frames — the smoothing an external renderer
    applies between ticks (SIP-0260 criterion: "interpolazione fluida tra tick"). Players are
    matched by id; a player missing from one side (substitution) falls back to the frame that has
    it, never crashes.
    """
    by_id = {p.id: p for p in prev.players}
    out = []
    for np_ in nxt.players:
        old = by_id.get(np_.id)
        if old is None:
            out.append(np_)
            continue
        out.append(PlayerPos(
            id=np_.id, side=np_.side, gk=np_.gk,
            x=lerp(old.x, np_.x, t), y=lerp(old.y, np_.y, t),
        ))
    return MatchFrame(
        version=nxt.version,
        minute=nxt.minute,
        ball_x=lerp(prev.ball_x, nxt.ball_x, t),
        ball_y=lerp(prev.ball_y, nxt.ball_y, t),
        players=tuple(out),
    )


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("fixture_id", type=int)
    ap.add_argument("--base-url", default="http://localhost:30203")
    ap.add_argument("--ticks", type=int, default=5, help="stop after N 'state' ticks with a position frame (0 = unlimited)")
    args = ap.parse_args()

    url = f"{args.base_url}/stream/{args.fixture_id}"
    print(f"[sip0260] connecting to {url}", file=sys.stderr)

    seen = 0
    prev: Optional[MatchFrame] = None
    for payload in iter_sse_events(url):
        try:
            msg = json.loads(payload)
        except json.JSONDecodeError:
            continue  # heartbeat comments / malformed lines are not fatal to the consumer

        if msg.get("type") != "state" or "positions" not in msg:
            continue  # this stream interleaves event/commentary_event/state — only "state" carries a frame

        frame = parse_frame(msg["positions"])
        seen += 1
        print(
            f"[tick {seen}] minute={frame.minute} ball=({frame.ball_x:.3f},{frame.ball_y:.3f}) "
            f"players={len(frame.players)} attack_side={msg.get('attack_side')} lane={msg.get('attack_lane')}"
        )

        if prev is not None:
            mid = interpolate_frame(prev, frame, 0.5)
            print(f"          midpoint interpolation ok, ball=({mid.ball_x:.3f},{mid.ball_y:.3f})")
        prev = frame

        if args.ticks and seen >= args.ticks:
            break

    if seen == 0:
        print("[sip0260] no position frame observed (fixture not live, or stream had no state ticks in this window)", file=sys.stderr)
        return 1
    print(f"[sip0260] OK — consumed {seen} real position frame(s) end-to-end, no auth required.", file=sys.stderr)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
