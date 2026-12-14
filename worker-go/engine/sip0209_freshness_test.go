package engine

import "testing"

// SIP-0209 #15: the frozen match-freshness snapshot must be NULL (nil) when
// there are no on-pitch players (-1 sentinel), and the plain value otherwise.
func TestNullableFreshness_NoPlayersIsNil(t *testing.T) {
	if got := nullableFreshness(-1); got != nil {
		t.Fatalf("nullableFreshness(-1) = %v, want nil", got)
	}
}

func TestNullableFreshness_ZeroIsKept(t *testing.T) {
	got := nullableFreshness(0)
	if v, ok := got.(int); !ok || v != 0 {
		t.Fatalf("nullableFreshness(0) = %v, want int(0)", got)
	}
}

func TestNullableFreshness_PositiveIsKept(t *testing.T) {
	got := nullableFreshness(77)
	if v, ok := got.(int); !ok || v != 77 {
		t.Fatalf("nullableFreshness(77) = %v, want int(77)", got)
	}
}
