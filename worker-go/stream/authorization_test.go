package stream

import (
	"context"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"
)

func TestSessionAuthorizerChecksExactFixtureAndForwardsOnlyCookies(t *testing.T) {
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Method != "GET" || r.URL.Query().Get("fixtureId") != "42" || r.Header.Get("Cookie") != "PHPSESSID=test-only" || r.Header.Get("Authorization") != "" || r.Header.Get("X-User-ID") != "" {
			t.Errorf("unexpected authorization handshake")
		}
		w.Header().Add("Set-Cookie", "PHPSESSID=renewed-test-only; HttpOnly; Path=/")
		w.WriteHeader(204)
	}))
	defer server.Close()
	authorize, err := NewSessionAuthorizer(server.URL + "/stream/authorize")
	if err != nil {
		t.Fatal(err)
	}
	request := httptest.NewRequest("GET", "http://game.test/stream/42", nil)
	request.Header.Set("Cookie", "PHPSESSID=test-only")
	request.Header.Set("Authorization", "do-not-forward")
	request.Header.Set("X-User-ID", "123")
	result := authorize(request, 42)
	if result.Status != 204 || len(result.Cookies) != 1 {
		t.Fatalf("authorization denied: %+v", result)
	}
}

func TestSessionAuthorizerFailsClosed(t *testing.T) {
	for _, status := range []int{200, 204, 301, 302, 400, 401, 403, 404, 500} {
		t.Run(http.StatusText(status), func(t *testing.T) {
			server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
				w.Header().Set("Location", "/unexpected-redirect")
				w.Header().Set("Set-Cookie", "never-forward-on-failure=yes")
				w.WriteHeader(status)
			}))
			defer server.Close()
			authorize, err := NewSessionAuthorizer(server.URL)
			if err != nil {
				t.Fatal(err)
			}
			r := httptest.NewRequest("GET", "/stream/42", nil)
			r.Header.Set("Cookie", "PHPSESSID=test-only")
			result := authorize(r, 42)
			want := status
			if status != 204 && status != 400 && status != 401 && status != 403 && status != 404 {
				want = 503
			}
			if result.Status != want || (status != 204 && len(result.Cookies) != 0) {
				t.Fatalf("status=%d result=%+v", status, result)
			}
		})
	}
	for _, endpoint := range []string{"", "file:///tmp/auth", "http://user:pass@game.test/auth", "http://game.test/auth?fixtureId=1", "http://game.test/auth#x"} {
		if _, err := NewSessionAuthorizer(endpoint); err == nil {
			t.Fatalf("unsafe endpoint accepted")
		}
	}
	authorize, _ := NewSessionAuthorizer("http://127.0.0.1:1/auth")
	r := httptest.NewRequest("GET", "/stream/42", nil)
	if result := authorize(r, 42); result.Status != 401 {
		t.Fatal("missing cookie must not contact backend")
	}
	r.Header.Set("Cookie", "PHPSESSID=test-only")
	if result := authorize(r, 42); result.Status != 503 {
		t.Fatal("backend outage must deny")
	}
	ctx, cancel := context.WithCancel(r.Context())
	cancel()
	if result := authorize(r.WithContext(ctx), 42); result.Status != 503 {
		t.Fatal("cancelled handshake must deny")
	}
}

func TestHubValidatesAccessBeforeSubscribing(t *testing.T) {
	for _, tc := range []struct {
		path, method, origin string
		want                 int
	}{
		{"/stream/1junk", "GET", "", 400}, {"/stream/-1", "GET", "", 400}, {"/stream/0", "GET", "", 400},
		{"/stream/01", "GET", "", 400}, {"/stream/2147483648", "GET", "", 400}, {"/stream/42/extra", "GET", "", 400},
		{"/other/42", "GET", "", 400}, {"/stream/42", "POST", "", 405}, {"/stream/42", "GET", "https://other.test", 403},
		{"/stream/42", "GET", "null", 403}, {"/stream/42", "GET", "", 401},
	} {
		t.Run(tc.path+tc.method+tc.origin, func(t *testing.T) {
			hub := NewHub(func(*http.Request, int) Authorization { return Authorization{Status: 401} })
			r := httptest.NewRequest(tc.method, "http://game.test"+tc.path, nil)
			if tc.origin != "" {
				r.Header.Set("Origin", tc.origin)
			}
			w := httptest.NewRecorder()
			hub.ServeHTTP(w, r)
			if w.Code != tc.want || hub.HasClients(42) || w.Header().Get("Access-Control-Allow-Origin") != "" {
				t.Fatalf("unexpected access response: %d", w.Code)
			}
		})
	}
	hub := NewHub()
	w := httptest.NewRecorder()
	hub.ServeHTTP(w, httptest.NewRequest("GET", "/stream/42", nil))
	if w.Code != 503 {
		t.Fatal("unconfigured hub must deny by default")
	}
}

func TestHubAuthorizedStreamExpiresAndClosesSubscription(t *testing.T) {
	hub := NewHub(func(_ *http.Request, id int) Authorization {
		if id != 42 {
			t.Error("incorrect fixture authorization")
		}
		return Authorization{Status: 204, Cookies: []string{"PHPSESSID=renewed-test-only; HttpOnly"}}
	})
	hub.maxDuration = 5 * time.Millisecond
	r := httptest.NewRequest("GET", "http://game.test/stream/42", nil)
	r.Header.Set("Origin", "http://game.test")
	w := httptest.NewRecorder()
	hub.ServeHTTP(w, r)
	if w.Code != 200 || !strings.Contains(w.Body.String(), ": connected") || hub.HasClients(42) || w.Header().Get("Set-Cookie") == "" || w.Header().Get("Access-Control-Allow-Origin") != "" {
		t.Fatal("stream lifecycle or cookie renewal failed")
	}
}

// SIP-0306 section 4 ("Riconnessione e coerenza"): a fresh subscriber gets whatever onSubscribe
// returns written immediately, before it ever waits on a broadcast.

func TestHubWritesOnSubscribeSnapshotBeforeAnyBroadcast(t *testing.T) {
	hub := NewHub(func(_ *http.Request, id int) Authorization { return Authorization{Status: 204} })
	hub.maxDuration = 5 * time.Millisecond
	var gotKey int
	hub.SetOnSubscribe(func(key int) (string, bool) {
		gotKey = key
		return `{"type":"positions"}`, true
	})
	r := httptest.NewRequest("GET", "http://game.test/stream/42", nil)
	r.Header.Set("Origin", "http://game.test")
	w := httptest.NewRecorder()
	hub.ServeHTTP(w, r)
	if gotKey != 42 {
		t.Fatalf("onSubscribe called with key=%d, want 42", gotKey)
	}
	if !strings.Contains(w.Body.String(), `data: {"type":"positions"}`) {
		t.Fatalf("initial snapshot not written before the stream loop: %s", w.Body.String())
	}
}

func TestHubSkipsOnSubscribeWhenItReturnsFalse(t *testing.T) {
	hub := NewHub(func(_ *http.Request, id int) Authorization { return Authorization{Status: 204} })
	hub.maxDuration = 5 * time.Millisecond
	hub.SetOnSubscribe(func(int) (string, bool) { return "", false })
	r := httptest.NewRequest("GET", "http://game.test/stream/42", nil)
	r.Header.Set("Origin", "http://game.test")
	w := httptest.NewRecorder()
	hub.ServeHTTP(w, r)
	if strings.Contains(w.Body.String(), `"type":"positions"`) {
		t.Fatalf("must write nothing when onSubscribe reports false: %s", w.Body.String())
	}
}

func TestHubWithoutOnSubscribeConfiguredIsUnaffected(t *testing.T) {
	hub := NewHub(func(_ *http.Request, id int) Authorization { return Authorization{Status: 204} })
	hub.maxDuration = 5 * time.Millisecond
	r := httptest.NewRequest("GET", "http://game.test/stream/42", nil)
	r.Header.Set("Origin", "http://game.test")
	w := httptest.NewRecorder()
	hub.ServeHTTP(w, r) // must not panic with no hook installed
	if w.Code != 200 || !strings.Contains(w.Body.String(), ": connected") {
		t.Fatal("stream must still work normally with no onSubscribe hook")
	}
}

// SIP-0291: notification channel key comes from the authorizer, never from
// the client/URL.

func TestHubKeysSnapshotsOnlyKeysWithConnectedClients(t *testing.T) {
	hub := NewHub()
	if keys := hub.Keys(); len(keys) != 0 {
		t.Fatalf("expected no keys, got %v", keys)
	}
	ch1 := hub.AddClient(5)
	hub.AddClient(6)
	if keys := hub.Keys(); len(keys) != 2 {
		t.Fatalf("expected 2 keys, got %v", keys)
	}
	hub.RemoveClient(5, ch1)
	keys := hub.Keys()
	if len(keys) != 1 || keys[0] != 6 {
		t.Fatalf("expected only key 6 after removal, got %v", keys)
	}
}

func TestHubServeResolvedHTTPValidatesAccessBeforeSubscribing(t *testing.T) {
	for _, tc := range []struct {
		name, method, origin string
		auth                 Authorization
		want                 int
	}{
		{"wrong-method", "POST", "", Authorization{Status: 204, ResolvedID: 1}, 405},
		{"bad-origin", "GET", "https://other.test", Authorization{Status: 204, ResolvedID: 1}, 403},
		{"denied", "GET", "", Authorization{Status: 401}, 401},
		{"ok-status-but-no-id", "GET", "", Authorization{Status: 204, ResolvedID: 0}, 503},
		{"ok-status-but-negative-id", "GET", "", Authorization{Status: 204, ResolvedID: -5}, 503},
		{"unexpected-status", "GET", "", Authorization{Status: 999, ResolvedID: 1}, 503},
	} {
		t.Run(tc.name, func(t *testing.T) {
			hub := NewNotificationHub(func(*http.Request) Authorization { return tc.auth })
			r := httptest.NewRequest(tc.method, "http://game.test/notifications-stream/", nil)
			if tc.origin != "" {
				r.Header.Set("Origin", tc.origin)
			}
			w := httptest.NewRecorder()
			hub.ServeResolvedHTTP(w, r)
			if w.Code != tc.want {
				t.Fatalf("got %d, want %d", w.Code, tc.want)
			}
		})
	}
	hub := NewNotificationHub()
	w := httptest.NewRecorder()
	hub.ServeResolvedHTTP(w, httptest.NewRequest("GET", "/notifications-stream/", nil))
	if w.Code != 503 {
		t.Fatal("unconfigured notification hub must deny by default")
	}
}

func TestHubServeResolvedHTTPUsesAuthorizerResolvedKeyNeverClientSuppliedID(t *testing.T) {
	hub := NewNotificationHub(func(*http.Request) Authorization {
		return Authorization{Status: 204, ResolvedID: 77, Cookies: []string{"PHPSESSID=renewed-test-only; HttpOnly"}}
	})
	hub.maxDuration = 5 * time.Millisecond
	// A client-supplied id in the query string must be ignored entirely.
	r := httptest.NewRequest("GET", "http://game.test/notifications-stream/?id=999999", nil)
	r.Header.Set("Origin", "http://game.test")
	w := httptest.NewRecorder()
	hub.ServeResolvedHTTP(w, r)
	if w.Code != 200 || !strings.Contains(w.Body.String(), ": connected") || w.Header().Get("Set-Cookie") == "" {
		t.Fatal("resolved stream lifecycle or cookie renewal failed")
	}
	if hub.HasClients(77) {
		t.Fatal("expired subscriber was not removed")
	}
	if hub.HasClients(999999) {
		t.Fatal("must never key the channel off a client-supplied id")
	}
}

func TestUserSessionAuthorizerResolvesIDOnlyFromTrustedHeaderNeverFromClient(t *testing.T) {
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Method != "GET" || r.URL.Query().Get("fixtureId") != "" || r.Header.Get("Cookie") != "PHPSESSID=test-only" {
			t.Errorf("unexpected authorization handshake: %+v", r)
		}
		w.Header().Add("Set-Cookie", "PHPSESSID=renewed-test-only; HttpOnly; Path=/")
		w.Header().Set(ResolvedUserIDHeader, "77")
		w.WriteHeader(204)
	}))
	defer server.Close()
	authorize, err := NewUserSessionAuthorizer(server.URL + "/stream/authorize-notifications")
	if err != nil {
		t.Fatal(err)
	}
	// A client-supplied id must never influence which channel is resolved.
	request := httptest.NewRequest("GET", "http://game.test/notifications-stream/?id=999999", nil)
	request.Header.Set("Cookie", "PHPSESSID=test-only")
	result := authorize(request)
	if result.Status != 204 || result.ResolvedID != 77 || len(result.Cookies) != 1 {
		t.Fatalf("authorization denied or wrong id: %+v", result)
	}
}

func TestUserSessionAuthorizerFailsClosedOnMissingOrAmbiguousID(t *testing.T) {
	for _, tc := range []struct{ name, header string }{
		{"missing", ""}, {"non-numeric", "abc"}, {"zero", "0"}, {"negative", "-5"},
	} {
		t.Run(tc.name, func(t *testing.T) {
			server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
				if tc.header != "" {
					w.Header().Set(ResolvedUserIDHeader, tc.header)
				}
				w.WriteHeader(204)
			}))
			defer server.Close()
			authorize, err := NewUserSessionAuthorizer(server.URL)
			if err != nil {
				t.Fatal(err)
			}
			r := httptest.NewRequest("GET", "/notifications-stream/", nil)
			r.Header.Set("Cookie", "PHPSESSID=test-only")
			result := authorize(r)
			if result.Status != 503 || result.ResolvedID != 0 {
				t.Fatalf("expected fail-closed 503, got %+v", result)
			}
		})
	}
}

func TestUserSessionAuthorizerFailsClosedOnBackendFailureAndValidatesEndpoint(t *testing.T) {
	for _, status := range []int{200, 301, 302, 500} {
		t.Run(http.StatusText(status), func(t *testing.T) {
			server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
				w.Header().Set("Set-Cookie", "never-forward-on-failure=yes")
				w.WriteHeader(status)
			}))
			defer server.Close()
			authorize, err := NewUserSessionAuthorizer(server.URL)
			if err != nil {
				t.Fatal(err)
			}
			r := httptest.NewRequest("GET", "/notifications-stream/", nil)
			r.Header.Set("Cookie", "PHPSESSID=test-only")
			result := authorize(r)
			if result.Status != 503 || len(result.Cookies) != 0 {
				t.Fatalf("status=%d result=%+v", status, result)
			}
		})
	}
	for _, status := range []int{401, 403, 404, 400} {
		t.Run(http.StatusText(status), func(t *testing.T) {
			server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
				w.WriteHeader(status)
			}))
			defer server.Close()
			authorize, err := NewUserSessionAuthorizer(server.URL)
			if err != nil {
				t.Fatal(err)
			}
			r := httptest.NewRequest("GET", "/notifications-stream/", nil)
			r.Header.Set("Cookie", "PHPSESSID=test-only")
			result := authorize(r)
			if result.Status != status {
				t.Fatalf("status=%d result=%+v", status, result)
			}
		})
	}
	for _, endpoint := range []string{"", "file:///tmp/auth", "http://user:pass@game.test/auth", "http://game.test/auth?fixtureId=1", "http://game.test/auth#x"} {
		if _, err := NewUserSessionAuthorizer(endpoint); err == nil {
			t.Fatalf("unsafe endpoint accepted: %s", endpoint)
		}
	}
	authorize, _ := NewUserSessionAuthorizer("http://127.0.0.1:1/auth")
	r := httptest.NewRequest("GET", "/notifications-stream/", nil)
	if result := authorize(r); result.Status != 401 {
		t.Fatal("missing cookie must not contact backend")
	}
	r.Header.Set("Cookie", "PHPSESSID=test-only")
	if result := authorize(r); result.Status != 503 {
		t.Fatal("backend outage must deny")
	}
}
