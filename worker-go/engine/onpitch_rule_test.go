package engine

import (
	"regexp"
	"strings"
	"testing"
)

// OnPitchSQL is the single rule for "is this slot on the pitch", shared by the match engine
// and the CPU-formation safety net in main.go. The safety net used to carry a hand-copied
// variant that had drifted: it omitted the goalkeeper's DISPLAY zone (64), so a valid CPU XI
// with the keeper in zone 64 counted as 10 starters, was judged incomplete, and got rebuilt
// as a 4-4-2 — silently destroying the coach's chosen module before kickoff.
//
// These tests pin the four zone families the rule must accept. If any is dropped again, a
// valid line-up would count short and the safety net would wreck it: fail loudly instead.

func TestOnPitchSQLAcceptsEveryOnPitchZoneFamily(t *testing.T) {
	clause := OnPitchSQL("zone")

	families := map[string]string{
		"canonical GK (10)":                "zone = 10",
		"display GK (64) — the dropped one": "zone = 64",
		"canonical outfield rows (20-103)": "zone BETWEEN 20 AND 103",
		"stored-display (1001-1063)":       "zone BETWEEN 1001 AND 1063",
	}
	for name, fragment := range families {
		if !strings.Contains(clause, fragment) {
			t.Errorf("OnPitchSQL must accept %s: fragment %q missing from %q", name, fragment, clause)
		}
	}
}

func TestOnPitchSQLKeepsTheLaneGuardOnCanonicalRows(t *testing.T) {
	// Canonical outfield zones are row*10+lane with lane 1..3; the MOD guard rejects lane 0
	// and 4+. Without it, a bench slot stored at e.g. zone 20 (lane 0) would count as a
	// starter. The guard must survive any future edit to the rule.
	clause := OnPitchSQL("zone")
	if !regexp.MustCompile(`MOD\(zone,\s*10\)\s+BETWEEN\s+1\s+AND\s+3`).MatchString(clause) {
		t.Errorf("OnPitchSQL lost the lane guard MOD(zone,10) BETWEEN 1 AND 3: %q", clause)
	}
}

func TestOnPitchSQLSubstitutesTheColumnEverywhere(t *testing.T) {
	// The rule is reused with different column expressions (zone, fs.zone). Every slot must
	// carry the caller's column, or a JOIN query would reference the wrong table.
	clause := OnPitchSQL("fs.zone")
	if strings.Contains(clause, " zone ") || strings.Contains(clause, "(zone ") {
		t.Errorf("OnPitchSQL leaked a bare 'zone' when asked for 'fs.zone': %q", clause)
	}
	if !strings.Contains(clause, "fs.zone = 64") {
		t.Errorf("OnPitchSQL did not apply the column to the GK display zone: %q", clause)
	}
}
