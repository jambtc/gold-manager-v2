package engine

import "testing"

// Issue #83: the match revenue line follows the home manager's language.
func TestMatchRevenueDescription(t *testing.T) {
	cases := map[string]string{
		"it-IT": "Incasso partita contro Bari",
		"en-US": "Match revenue vs Bari",
		"":      "Incasso partita contro Bari",
		"xx-XX": "Incasso partita contro Bari",
	}
	for lang, want := range cases {
		if got := matchRevenueDescription(lang, "Bari"); got != want {
			t.Errorf("lang %q: got %q, want %q", lang, got, want)
		}
	}
}
