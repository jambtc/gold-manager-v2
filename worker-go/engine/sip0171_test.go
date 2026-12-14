package engine

import (
	"fmt"
	"testing"
)

// SIP-0171: discipline and injury notifications must be generated for live
// Go-simulated matches with the same semantics as PHP's
// NotificationService::discipline()/injury() (resolveGoCards/resolveGoInjury
// previously never produced any notification at all).

func TestDisciplineNotificationSecondYellowRed(t *testing.T) {
	for _, lang := range []string{"en-US", "it-IT"} {
		loc := getLocale(lang)
		title, body, tg, ok := disciplineNotification(loc, "Rossi", loc.CardReasonSecondYellow, 1)
		if !ok {
			t.Fatalf("%s: expected ok=true for second-yellow red card", lang)
		}
		if title == "" || body == "" || tg == "" {
			t.Errorf("%s: expected non-empty title/body/tg, got %q / %q / %q", lang, title, body, tg)
		}
	}
}

func TestDisciplineNotificationYellowBan(t *testing.T) {
	loc := getLocale("it-IT")
	reason := "5° giallo — squalifica"
	title, body, tg, ok := disciplineNotification(loc, "Bianchi", reason, 1)
	if !ok {
		t.Fatalf("expected ok=true when ban > 0")
	}
	if title != "Bianchi squalificato (5° giallo — squalifica)" {
		t.Errorf("title = %q", title)
	}
	if body != "Salta 1 gara/e" {
		t.Errorf("body = %q", body)
	}
	if tg != "🟥 <b>Bianchi</b> squalificato (5° giallo — squalifica) — salta 1 gara/e" {
		t.Errorf("tg = %q", tg)
	}
}

func TestDisciplineNotificationNoSuspensionIsSkipped(t *testing.T) {
	loc := getLocale("it-IT")
	// A yellow card that doesn't reach the ban threshold has matches=0 and
	// reason="" — must not produce a notification, mirroring PHP's
	// createDisciplineNews() which early-returns when $matches <= 0.
	title, body, tg, ok := disciplineNotification(loc, "Verdi", "", 0)
	if ok {
		t.Fatalf("expected ok=false when matches <= 0")
	}
	if title != "" || body != "" || tg != "" {
		t.Errorf("expected empty strings when ok=false, got %q / %q / %q", title, body, tg)
	}
}

func TestInjuryNotificationContent(t *testing.T) {
	loc := getLocale("it-IT")
	title, body, tg := injuryNotification(loc, "Verdi", "grave", 4)
	if title != "Verdi infortunato: grave" {
		t.Errorf("title = %q", title)
	}
	if body != "Fuori 4 settimane" {
		t.Errorf("body = %q", body)
	}
	if tg != "🏥 <b>Verdi</b> infortunato (grave) — fuori 4 settimane" {
		t.Errorf("tg = %q", tg)
	}
}

func TestInjuryNotificationContentEN(t *testing.T) {
	loc := getLocale("en-US")
	title, body, tg := injuryNotification(loc, "Smith", "moderate", 2)
	if title != "Smith injured: moderate" {
		t.Errorf("title = %q", title)
	}
	if body != "Out for 2 week(s)" {
		t.Errorf("body = %q", body)
	}
	if tg != "🏥 <b>Smith</b> injured (moderate) — out for 2 week(s)" {
		t.Errorf("tg = %q", tg)
	}
}

func TestCardReasonYellowBanFormatting(t *testing.T) {
	loc := getLocale("it-IT")
	got := fmt.Sprintf(loc.CardReasonYellowBan, 5)
	if got != "5° giallo — squalifica" {
		t.Errorf("CardReasonYellowBan(it-IT, 5) = %q", got)
	}

	locEN := getLocale("en-US")
	gotEN := fmt.Sprintf(locEN.CardReasonYellowBan, 5)
	if gotEN != "yellow card #5 — suspension" {
		t.Errorf("CardReasonYellowBan(en-US, 5) = %q", gotEN)
	}
}
