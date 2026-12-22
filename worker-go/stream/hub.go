package stream

import (
	"fmt"
	"net/http"
	"net/url"
	"strconv"
	"strings"
	"sync"
	"time"
)

type Hub struct {
	// Map of channel key (fixtureID, or resolved userID for a notification
	// hub) -> list of client channels.
	channels        map[int][]chan string
	mutex           sync.Mutex
	authorize       AuthorizeFunc
	notifyAuthorize NotificationAuthorizeFunc
	maxDuration     time.Duration
	// onSubscribe (SIP-0306 section 4, "Riconnessione e coerenza"): optional, called once per new
	// subscriber right after it is authorized and added, with the resolved channel key. A true
	// result is written to that one connection immediately, before it waits on its channel for the
	// next broadcast -- so a page opened mid-match, or a reconnect, does not sit on a stale/empty
	// pitch for up to one logical tick. Never touches Hub.Broadcast (that still only reaches
	// already-subscribed clients): this is a single extra write to the new client's own response.
	onSubscribe func(key int) (message string, ok bool)
}

// SetOnSubscribe installs (or clears, with nil) the onSubscribe hook. Not safe to call
// concurrently with ServeHTTP/ServeResolvedHTTP; set once at startup, same as NewHub's authorizer.
func (h *Hub) SetOnSubscribe(fn func(key int) (string, bool)) {
	h.onSubscribe = fn
}

// NewHub denies HTTP subscriptions unless an authorizer is explicitly supplied.
func NewHub(authorizers ...AuthorizeFunc) *Hub {
	var authorize AuthorizeFunc
	if len(authorizers) == 1 {
		authorize = authorizers[0]
	}
	return &Hub{
		channels:    make(map[int][]chan string),
		authorize:   authorize,
		maxDuration: 5 * time.Minute,
	}
}

// NewNotificationHub builds a hub whose channel key is resolved by the
// authorizer itself (the connecting user's id), never supplied by the
// client — see SIP-0291. Always a separate instance from NewHub: no state
// (channels, mutex) is ever shared with the match-stream hub.
func NewNotificationHub(authorizers ...NotificationAuthorizeFunc) *Hub {
	var authorize NotificationAuthorizeFunc
	if len(authorizers) == 1 {
		authorize = authorizers[0]
	}
	return &Hub{
		channels:        make(map[int][]chan string),
		notifyAuthorize: authorize,
		maxDuration:     5 * time.Minute,
	}
}

// HasClients is an advisory snapshot, not a delivery or authorization guarantee.
func (h *Hub) HasClients(fixtureID int) bool {
	h.mutex.Lock()
	defer h.mutex.Unlock()
	return len(h.channels[fixtureID]) > 0
}

// Keys is an advisory snapshot of channel keys that currently have at least
// one connected client — used by a shared polling loop to scope its query
// to only the users actually connected (SIP-0291), never as a delivery or
// authorization guarantee.
func (h *Hub) Keys() []int {
	h.mutex.Lock()
	defer h.mutex.Unlock()
	keys := make([]int, 0, len(h.channels))
	for key, chans := range h.channels {
		if len(chans) > 0 {
			keys = append(keys, key)
		}
	}
	return keys
}

func (h *Hub) AddClient(fixtureID int) chan string {
	h.mutex.Lock()
	defer h.mutex.Unlock()

	ch := make(chan string, 10)
	h.channels[fixtureID] = append(h.channels[fixtureID], ch)
	return ch
}

func (h *Hub) RemoveClient(fixtureID int, ch chan string) {
	h.mutex.Lock()
	defer h.mutex.Unlock()

	channels := h.channels[fixtureID]
	for i, c := range channels {
		if c == ch {
			h.channels[fixtureID] = append(channels[:i], channels[i+1:]...)
			close(ch)
			break
		}
	}
}

func (h *Hub) Broadcast(fixtureID int, message string) {
	h.mutex.Lock()
	defer h.mutex.Unlock()

	for _, ch := range h.channels[fixtureID] {
		select {
		case ch <- message:
		default:
			// Client slow or disconnected, skip
		}
	}
}

func (h *Hub) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	w.Header().Set("Cache-Control", "no-store")
	if r.Method != http.MethodGet {
		w.Header().Set("Allow", "GET")
		http.Error(w, "Method not allowed", http.StatusMethodNotAllowed)
		return
	}
	raw := strings.TrimPrefix(r.URL.Path, "/stream/")
	id, err := strconv.ParseInt(raw, 10, 32)
	if !strings.HasPrefix(r.URL.Path, "/stream/") || err != nil || id <= 0 || strconv.FormatInt(id, 10) != raw {
		http.Error(w, "Invalid fixture ID", http.StatusBadRequest)
		return
	}
	if !originAllowed(r) {
		http.Error(w, "Origin not allowed", http.StatusForbidden)
		return
	}
	if h.authorize == nil {
		http.Error(w, "Stream unavailable", http.StatusServiceUnavailable)
		return
	}
	fixtureID := int(id)
	auth := h.authorize(r, fixtureID)
	if auth.Status != http.StatusNoContent {
		http.Error(w, "Stream access denied", sanitizeDenyStatus(auth.Status))
		return
	}
	h.serveStream(w, r, fixtureID, auth.Cookies)
}

// ServeResolvedHTTP serves the channel whose key the authorizer resolves
// from the session rather than from the URL — e.g. the connecting user's
// own notification channel. Only meaningful for hubs built with
// NewNotificationHub; see SIP-0291.
func (h *Hub) ServeResolvedHTTP(w http.ResponseWriter, r *http.Request) {
	w.Header().Set("Cache-Control", "no-store")
	if r.Method != http.MethodGet {
		w.Header().Set("Allow", "GET")
		http.Error(w, "Method not allowed", http.StatusMethodNotAllowed)
		return
	}
	if !originAllowed(r) {
		http.Error(w, "Origin not allowed", http.StatusForbidden)
		return
	}
	if h.notifyAuthorize == nil {
		http.Error(w, "Stream unavailable", http.StatusServiceUnavailable)
		return
	}
	auth := h.notifyAuthorize(r)
	if auth.Status != http.StatusNoContent || auth.ResolvedID <= 0 {
		http.Error(w, "Stream access denied", sanitizeDenyStatus(auth.Status))
		return
	}
	h.serveStream(w, r, auth.ResolvedID, auth.Cookies)
}

func originAllowed(r *http.Request) bool {
	origin := r.Header.Get("Origin")
	if origin == "" {
		return true
	}
	u, err := url.Parse(origin)
	return err == nil && (u.Scheme == "http" || u.Scheme == "https") && strings.EqualFold(u.Host, r.Host) && u.User == nil && u.Path == "" && u.RawQuery == "" && u.Fragment == ""
}

func sanitizeDenyStatus(status int) int {
	if status != 401 && status != 403 && status != 404 && status != 400 {
		return http.StatusServiceUnavailable
	}
	return status
}

// serveStream runs the actual SSE loop once a key (fixtureID or resolved
// userID) has been authorized. Shared by ServeHTTP and ServeResolvedHTTP.
func (h *Hub) serveStream(w http.ResponseWriter, r *http.Request, key int, cookies []string) {
	for _, cookie := range cookies {
		w.Header().Add("Set-Cookie", cookie)
	}

	w.Header().Set("Content-Type", "text/event-stream")
	w.Header().Set("Cache-Control", "no-cache, no-store, no-transform")
	w.Header().Set("Connection", "keep-alive")
	w.Header().Set("X-Accel-Buffering", "no")

	flusher, ok := w.(http.Flusher)
	if !ok {
		http.Error(w, "Streaming unsupported", http.StatusInternalServerError)
		return
	}

	clientCh := h.AddClient(key)
	defer h.RemoveClient(key, clientCh)

	if h.onSubscribe != nil {
		if msg, ok := h.onSubscribe(key); ok {
			if _, err := fmt.Fprintf(w, "data: %s\n\n", msg); err != nil {
				return
			}
			flusher.Flush()
		}
	}

	notify := r.Context().Done()
	heartbeat := time.NewTicker(10 * time.Second)
	defer heartbeat.Stop()
	// EventSource reconnects and checks the current session again after expiry.
	expires := time.NewTimer(h.maxDuration)
	defer expires.Stop()

	// Initial heartbeat to flush headers immediately.
	_, _ = fmt.Fprint(w, ": connected\n\n")
	flusher.Flush()

	for {
		select {
		case msg, ok := <-clientCh:
			if !ok {
				return
			}
			if _, err := fmt.Fprintf(w, "data: %s\n\n", msg); err != nil {
				return
			}
			flusher.Flush()
		case <-heartbeat.C:
			// Send heartbeat as data event so browser onmessage updates client-side liveness timer.
			if _, err := fmt.Fprintf(w, "data: {\"type\":\"heartbeat\",\"ts\":%d}\n\n", time.Now().Unix()); err != nil {
				return
			}
			flusher.Flush()
		case <-notify:
			return
		case <-expires.C:
			return
		}
	}
}
