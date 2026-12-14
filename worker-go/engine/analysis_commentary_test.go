package engine

import "testing"

func TestTextRepeatsScore(t *testing.T) {
	tests := []struct {
		name string
		text string
		home int
		away int
		want bool
	}{
		{"hyphen", "The score is 0-1.", 0, 1, true},
		{"en dash", "Il punteggio e 0–1.", 0, 1, true},
		{"colon", "Risultato 1:0.", 0, 1, true},
		{"spaces", "Result 2 - 2.", 2, 2, true},
		{"technical only", "Pressing efficace e transizioni rapide.", 0, 1, false},
	}

	for _, tt := range tests {
		t.Run(tt.name, func(t *testing.T) {
			if got := textRepeatsScore(tt.text, tt.home, tt.away); got != tt.want {
				t.Fatalf("textRepeatsScore(%q, %d, %d) = %v; want %v", tt.text, tt.home, tt.away, got, tt.want)
			}
		})
	}
}
