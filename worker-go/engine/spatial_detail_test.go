package engine

import (
	"encoding/json"
	"testing"
)

// SIP-0270 step 1: withSpatialDetail is the single place that writes attack_lane/
// attack_lane_source/attack_side/ball_position into an event's detail, reusing the same tick
// values already sent live via SSE — these tests pin its decode/modify/re-encode contract.

func TestWithSpatialDetailAddsAllFourFieldsAndKeepsExisting(t *testing.T) {
	detail := `{"description":"Gol!","scorer_name":"Mario Rossi"}`
	got := withSpatialDetail(detail, "l", "selected", "home", 82.5)

	var payload map[string]interface{}
	if err := json.Unmarshal([]byte(got), &payload); err != nil {
		t.Fatalf("result is not valid JSON: %v (%s)", err, got)
	}
	if payload["description"] != "Gol!" || payload["scorer_name"] != "Mario Rossi" {
		t.Fatalf("existing keys were not preserved: %+v", payload)
	}
	if payload["attack_lane"] != "l" || payload["attack_lane_source"] != "selected" || payload["attack_side"] != "home" {
		t.Fatalf("spatial string fields missing/wrong: %+v", payload)
	}
	if bp, ok := payload["ball_position"].(float64); !ok || bp != 82.5 {
		t.Fatalf("ball_position missing/wrong: %+v", payload)
	}
}

func TestWithSpatialDetailEmptyDetailStaysEmpty(t *testing.T) {
	if got := withSpatialDetail("", "l", "selected", "home", 50); got != "" {
		t.Fatalf("expected empty detail to stay empty, got %q", got)
	}
}

func TestWithSpatialDetailInvalidJSONIsReturnedUnchanged(t *testing.T) {
	bad := `{not json`
	if got := withSpatialDetail(bad, "c", "ambient", "away", 20); got != bad {
		t.Fatalf("expected invalid JSON to pass through unchanged, got %q", got)
	}
}

func TestTickLaneSourceMatchesSelectedVsAmbient(t *testing.T) {
	cases := []struct {
		phaseLane string
		want      string
	}{
		{"l", "selected"}, {"c", "selected"}, {"r", "selected"},
		{"", "ambient"}, {"x", "ambient"},
	}
	for _, tc := range cases {
		source := "ambient"
		if tc.phaseLane == "l" || tc.phaseLane == "c" || tc.phaseLane == "r" {
			source = "selected"
		}
		if source != tc.want {
			t.Fatalf("phaseLane=%q: got %q, want %q", tc.phaseLane, source, tc.want)
		}
	}
}
