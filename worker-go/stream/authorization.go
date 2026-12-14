package stream

import (
	"errors"
	"net/http"
	"net/url"
	"strconv"
	"time"
)

type Authorization struct {
	Status int
	// ResolvedID is only populated for NotificationAuthorizeFunc responses —
	// the user id PHP resolved from the session, never a client-declared value.
	ResolvedID int
	Cookies    []string
}

type AuthorizeFunc func(*http.Request, int) Authorization

// NotificationAuthorizeFunc authorizes a connection whose channel key (the
// connecting user's own id) PHP must resolve itself: unlike a match stream,
// there is no client-declared id to validate — see SIP-0291.
type NotificationAuthorizeFunc func(*http.Request) Authorization

// ResolvedUserIDHeader carries the server-resolved user id on a 204
// authorization response for the notification channel. Only trusted when
// Status is 204; the client never supplies this id itself.
const ResolvedUserIDHeader = "X-Gm-User-Id"

// Session cookies are checked by Yii, never decoded or trusted by the worker.
func NewSessionAuthorizer(endpoint string) (AuthorizeFunc, error) {
	u, err := url.Parse(endpoint)
	if err != nil || u == nil || (u.Scheme != "http" && u.Scheme != "https") || u.Host == "" || u.User != nil || u.RawQuery != "" || u.Fragment != "" {
		return nil, errors.New("invalid stream authorization endpoint")
	}
	client := &http.Client{
		Timeout:       3 * time.Second,
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
		Transport:     &http.Transport{MaxIdleConnsPerHost: 8, MaxConnsPerHost: 16, IdleConnTimeout: 30 * time.Second, MaxResponseHeaderBytes: 64 * 1024},
	}
	return func(request *http.Request, fixtureID int) Authorization {
		if request.Header.Get("Cookie") == "" {
			return Authorization{Status: http.StatusUnauthorized}
		}
		target := *u
		query := url.Values{"fixtureId": {strconv.Itoa(fixtureID)}}
		target.RawQuery = query.Encode()
		check, err := http.NewRequestWithContext(request.Context(), http.MethodGet, target.String(), nil)
		if err != nil {
			return Authorization{Status: http.StatusServiceUnavailable}
		}
		check.Header.Set("Cookie", request.Header.Get("Cookie"))
		response, err := client.Do(check)
		if err != nil {
			return Authorization{Status: http.StatusServiceUnavailable}
		}
		defer response.Body.Close()
		switch response.StatusCode {
		case http.StatusNoContent:
			return Authorization{Status: http.StatusNoContent, Cookies: response.Header.Values("Set-Cookie")}
		case http.StatusUnauthorized, http.StatusForbidden, http.StatusNotFound, http.StatusBadRequest:
			return Authorization{Status: response.StatusCode}
		default:
			// Login HTML, redirects and backend failures must never grant access.
			return Authorization{Status: http.StatusServiceUnavailable}
		}
	}, nil
}

// NewUserSessionAuthorizer mirrors NewSessionAuthorizer but for a channel
// that is always "the connecting user's own" rather than a client-declared
// resource: no id is sent in the authorization request, and the resolved id
// comes back from PHP on ResolvedUserIDHeader — see SIP-0291.
func NewUserSessionAuthorizer(endpoint string) (NotificationAuthorizeFunc, error) {
	u, err := url.Parse(endpoint)
	if err != nil || u == nil || (u.Scheme != "http" && u.Scheme != "https") || u.Host == "" || u.User != nil || u.RawQuery != "" || u.Fragment != "" {
		return nil, errors.New("invalid notification stream authorization endpoint")
	}
	client := &http.Client{
		Timeout:       3 * time.Second,
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
		Transport:     &http.Transport{MaxIdleConnsPerHost: 8, MaxConnsPerHost: 16, IdleConnTimeout: 30 * time.Second, MaxResponseHeaderBytes: 64 * 1024},
	}
	return func(request *http.Request) Authorization {
		if request.Header.Get("Cookie") == "" {
			return Authorization{Status: http.StatusUnauthorized}
		}
		check, err := http.NewRequestWithContext(request.Context(), http.MethodGet, endpoint, nil)
		if err != nil {
			return Authorization{Status: http.StatusServiceUnavailable}
		}
		check.Header.Set("Cookie", request.Header.Get("Cookie"))
		response, err := client.Do(check)
		if err != nil {
			return Authorization{Status: http.StatusServiceUnavailable}
		}
		defer response.Body.Close()
		switch response.StatusCode {
		case http.StatusNoContent:
			resolvedID, parseErr := strconv.Atoi(response.Header.Get(ResolvedUserIDHeader))
			if parseErr != nil || resolvedID <= 0 {
				// Never grant access when the resolved id is missing or ambiguous.
				return Authorization{Status: http.StatusServiceUnavailable}
			}
			return Authorization{Status: http.StatusNoContent, ResolvedID: resolvedID, Cookies: response.Header.Values("Set-Cookie")}
		case http.StatusUnauthorized, http.StatusForbidden, http.StatusNotFound, http.StatusBadRequest:
			return Authorization{Status: response.StatusCode}
		default:
			return Authorization{Status: http.StatusServiceUnavailable}
		}
	}, nil
}
