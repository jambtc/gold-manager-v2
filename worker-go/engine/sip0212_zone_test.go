package engine

import "testing"

// SIP-0212: stored-display zones (1001-1063) are DISPLAY cells and must not hit the
// canonical GK shortcut after decoding. Display cell 10 (stored 1010) is attacking,
// not the GK zone — the old code mis-scored it as GK inside teamPhaseStrength.
func TestNormalizedZoneRow_StoredDisplayCollisionNotGk(t *testing.T) {
	// 1010 decodes to display cell 10 (attack), must resolve to a forward row, not GK.
	if got := normalizedZoneRow(1010); got == 1 {
		t.Fatalf("normalizedZoneRow(1010) = %d (GK); stored-display cell 10 must not be GK", got)
	}
	if role := normalizedZoneRole(1010); role == "GK" {
		t.Fatalf("normalizedZoneRole(1010) = GK; must be an outfield role")
	}
}

func TestNormalizedZoneRow_RealGkStillGk(t *testing.T) {
	// The GK is stored as the raw display/canonical GK zone, never as 10xx.
	if got := normalizedZoneRow(10); got != 1 {
		t.Fatalf("normalizedZoneRow(10) = %d, want 1 (GK)", got)
	}
	if got := normalizedZoneRow(64); got != 1 {
		t.Fatalf("normalizedZoneRow(64) = %d, want 1 (GK)", got)
	}
	if role := normalizedZoneRole(10); role != "GK" {
		t.Fatalf("normalizedZoneRole(10) = %s, want GK", role)
	}
}

func TestNormalizedZoneRow_CollisionCellsAreOutfield(t *testing.T) {
	// Every display cell whose value collides with a canonical zone must resolve to
	// an outfield (non-GK) row when it arrives as a stored-display zone.
	for _, display := range []int{10, 21, 22, 23, 31, 32, 33, 41, 42, 43, 51, 52, 53, 61, 62, 63} {
		stored := 1000 + display
		if role := normalizedZoneRole(stored); role == "GK" {
			t.Fatalf("normalizedZoneRole(%d) = GK; stored display cell %d must be outfield", stored, display)
		}
	}
}
