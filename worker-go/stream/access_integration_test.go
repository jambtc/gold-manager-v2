package stream

import (
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"os"
	"strconv"
	"strings"
	"testing"
	"time"
)

func TestStreamAccessLocalE2E(t *testing.T) {
	path := os.Getenv("GM_STREAM_E2E_SESSION_FILE")
	if path == "" {
		t.Skip("isolated local session file not provided")
	}
	data, err := os.ReadFile(path)
	if err != nil {
		t.Fatal("cannot read isolated local session file")
	}
	var session struct {
		FixtureID int    `json:"fixtureId"`
		Cookie    string `json:"cookie"`
	}
	if err = json.Unmarshal(data, &session); err != nil || session.FixtureID <= 0 || session.Cookie == "" {
		t.Fatal("invalid isolated session")
	}
	authorize, err := NewSessionAuthorizer("http://nginx/stream/authorize")
	if err != nil {
		t.Fatal(err)
	}
	hub := NewHub(authorize)
	hub.maxDuration = 20 * time.Millisecond
	server := httptest.NewServer(hub)
	defer server.Close()
	client := &http.Client{Timeout: 5 * time.Second}
	for _, tc := range []struct {
		label, path, cookie string
		want                int
	}{
		{"guest", "/stream/" + strconv.Itoa(session.FixtureID), "", 401},
		{"forged-session", "/stream/" + strconv.Itoa(session.FixtureID), "PHPSESSID=invalid-test-only", 401},
		{"authenticated", "/stream/" + strconv.Itoa(session.FixtureID), session.Cookie, 200},
		{"other-id", "/stream/2147483647", session.Cookie, 404},
		{"invalid-id", "/stream/42junk", session.Cookie, 400},
	} {
		t.Run(tc.label, func(t *testing.T) {
			r, err := http.NewRequest("GET", server.URL+tc.path, nil)
			if err != nil {
				t.Fatal(err)
			}
			if tc.cookie != "" {
				r.Header.Set("Cookie", tc.cookie)
			}
			response, err := client.Do(r)
			if err != nil {
				t.Fatal("local stream handshake failed")
			}
			defer response.Body.Close()
			body, err := io.ReadAll(io.LimitReader(response.Body, 4096))
			if err != nil {
				t.Fatal("local stream read failed")
			}
			if response.StatusCode != tc.want || response.Header.Get("Access-Control-Allow-Origin") != "" {
				t.Fatalf("status=%d expected=%d", response.StatusCode, tc.want)
			}
			if tc.want == 200 && (response.Header.Get("Content-Type") != "text/event-stream" || !strings.Contains(string(body), ": connected")) {
				t.Fatal("authenticated SSE did not connect")
			}
		})
	}
	if hub.HasClients(session.FixtureID) {
		t.Fatal("expired subscriber was not removed")
	}
}
