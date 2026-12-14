package engine

import "testing"

func TestHarmonizeSuspenseDescriptionOnlyForHeading(t *testing.T) {
	tests := []struct {
		name        string
		suspense    string
		description string
		want        string
	}{
		{
			name:        "heading uses neutral verb",
			suspense:    "Colpo di testa imperioso sul secondo palo!",
			description: "Elio Cattani calcia e sfiora il palo!",
			want:        "Elio Cattani tira e sfiora il palo!",
		},
		{
			name:        "ordinary shot keeps original verb",
			suspense:    "Uno contro uno con il portiere!",
			description: "Elio Cattani calcia e sfiora il palo!",
			want:        "Elio Cattani calcia e sfiora il palo!",
		},
	}

	for _, test := range tests {
		t.Run(test.name, func(t *testing.T) {
			if got := harmonizeSuspenseDescription(test.suspense, test.description); got != test.want {
				t.Fatalf("got %q, want %q", got, test.want)
			}
		})
	}
}
