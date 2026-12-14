package engine

import (
	"strings"
	"testing"
)

func TestRenderTemplateText(t *testing.T) {
	tpl := "Il {player} segna al minuto {minute}!"
	got := renderTemplateText(tpl, map[string]string{
		"player": "Rossi",
		"minute": "72",
	})
	want := "Il Rossi segna al minuto 72!"
	if got != want {
		t.Errorf("renderTemplateText = %q; want %q", got, want)
	}
}

func TestRenderTemplateTextMissingToken(t *testing.T) {
	tpl := "Gol di {player}!"
	got := renderTemplateText(tpl, map[string]string{})
	if got != tpl {
		t.Errorf("missing token should leave placeholder intact: got %q; want %q", got, tpl)
	}
}

func TestCommentaryCompetitionSubtype(t *testing.T) {
	tests := []struct {
		competitionType string
		countryCode     string
		want            string
	}{
		{"league", "IT", "league"},
		{"friendly", "IT", "friendly"},
		{"youth", "IT", "youth"},
		{"cup", "IT", "national_cup"},
		{"cup", "XX", "champions"},
		{"playoff", "IT", "playoff"},
		{"admin_test", "IT", ""},
	}
	for _, tt := range tests {
		if got := commentaryCompetitionSubtype(tt.competitionType, tt.countryCode); got != tt.want {
			t.Errorf("commentaryCompetitionSubtype(%q, %q) = %q; want %q", tt.competitionType, tt.countryCode, got, tt.want)
		}
	}
}

func TestPreMatchMilestoneStage(t *testing.T) {
	for minutes, want := range map[int]string{15: "minus_15", 10: "minus_10", 5: "minus_5"} {
		if got := preMatchMilestoneStage(minutes); got != want {
			t.Errorf("preMatchMilestoneStage(%d) = %q; want %q", minutes, got, want)
		}
	}
}

func TestPreferCommentaryContextUsesExactThenGeneric(t *testing.T) {
	rows := []commentaryTemplateRow{
		{ID: 1, Subtype: "", GameState: ""},
		{ID: 2, Subtype: "league", GameState: ""},
		{ID: 3, Subtype: "champions", GameState: ""},
		{ID: 4, Subtype: "league", GameState: "minus_15"},
	}

	exact := preferCommentaryContext(rows, "league", "minus_15")
	if len(exact) != 1 || exact[0].ID != 4 {
		t.Fatalf("exact context = %+v; want row 4", exact)
	}
	generic := preferCommentaryContext(rows, "", "")
	if len(generic) != 1 || generic[0].ID != 1 {
		t.Fatalf("empty context = %+v; want generic row 1", generic)
	}
}

func TestCleanOllamaTextValid(t *testing.T) {
	input := "  Gran gol di testa! Il portiere non poteva farci nulla.  "
	got := cleanOllamaText(input)
	if got == "" {
		t.Error("valid text should not be filtered")
	}
	if strings.HasPrefix(got, " ") || strings.HasSuffix(got, " ") {
		t.Error("result should be trimmed")
	}
}

func TestCleanOllamaTextBannedWord(t *testing.T) {
	cases := []string{
		"Non posso rispondere a questo.",
		"Mi dispiace ma non posso aiutarti.",
		"Come AI ti rispondo...",
	}
	for _, c := range cases {
		if got := cleanOllamaText(c); got != "" {
			t.Errorf("banned phrase should return empty: input=%q got=%q", c, got)
		}
	}
}

func TestCleanOllamaTextTooLong(t *testing.T) {
	// > 220 runes → filtered
	long := strings.Repeat("a ", 120)
	if got := cleanOllamaText(long); got != "" {
		t.Errorf("text > 220 chars should return empty, got %q", got)
	}
}

func TestCleanOllamaLongTextValid(t *testing.T) {
	// 35–150 words
	words := strings.Repeat("parola ", 60)
	got := cleanOllamaLongText(words)
	if got == "" {
		t.Error("60-word text should pass cleanOllamaLongText")
	}
}

func TestCleanOllamaLongTextTooShort(t *testing.T) {
	short := "Solo dieci parole qui, poche per passare il filtro."
	if got := cleanOllamaLongText(short); got != "" {
		t.Errorf("< 35 words should return empty, got %q", got)
	}
}

func TestSplitTemplateChunksWordMode(t *testing.T) {
	chunks := splitTemplateChunks("ciao mondo", "word")
	if len(chunks) != 2 {
		t.Errorf("word mode: got %d chunks; want 2", len(chunks))
	}
	if chunks[0] != "ciao " || chunks[1] != "mondo " {
		t.Errorf("word mode chunks = %v; want [ciao  mondo ]", chunks)
	}
}

func TestSplitTemplateChunksClauseMode(t *testing.T) {
	text := "Gol! Che bel tiro. Il portiere non aveva scampo."
	chunks := splitTemplateChunks(text, "clause")
	if len(chunks) == 0 {
		t.Error("clause mode: expected at least one chunk")
	}
	joined := strings.Join(chunks, "")
	for _, word := range strings.Fields(text) {
		if !strings.Contains(joined, strings.Trim(word, ".!?")) {
			t.Errorf("word %q missing from clause chunks", word)
		}
	}
}

func TestSplitTemplateChunksEmpty(t *testing.T) {
	if chunks := splitTemplateChunks("", "word"); chunks != nil {
		t.Errorf("empty input should return nil, got %v", chunks)
	}
	if chunks := splitTemplateChunks("   ", "clause"); chunks != nil {
		t.Errorf("whitespace-only input should return nil, got %v", chunks)
	}
}

func TestMatchAnalysisLLMAllowlist(t *testing.T) {
	for _, eventType := range []string{"half_time_analysis", "full_time_analysis"} {
		if !shouldEnrichMatchAnalysis(eventType) {
			t.Errorf("analysis event %q must allow LLM", eventType)
		}
	}

	for _, eventType := range []string{"pre_match", "goal", "gk_save", "near_miss", "half_time", "full_time"} {
		if shouldEnrichMatchAnalysis(eventType) {
			t.Errorf("event %q must remain template-only in match enrichment", eventType)
		}
	}
}

func TestDeriveGameState(t *testing.T) {
	cases := []struct {
		home, away int
		side       string
		minute     int
		want       string
	}{
		{1, 0, "home", 50, "winning"},
		{0, 1, "home", 50, "losing"},
		{0, 0, "home", 50, "drawing"},
		{0, 0, "home", 65, "balanced"},
		{0, 1, "home", 85, "late_push"},
		{1, 0, "home", 85, "time_wasting"},
		{0, 0, "home", 85, "late_push"},
		{0, 0, "away", 65, "balanced"},
		{1, 0, "away", 50, "losing"},  // away is losing
		{0, 1, "away", 50, "winning"}, // away is winning
	}
	for _, c := range cases {
		got := deriveGameState(c.home, c.away, c.side, c.minute)
		if got != c.want {
			t.Errorf("deriveGameState(%d,%d,%q,%d) = %q; want %q",
				c.home, c.away, c.side, c.minute, got, c.want)
		}
	}
}
