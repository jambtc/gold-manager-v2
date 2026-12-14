package main

import (
	"context"
	"encoding/json"
	"log"
	"time"

	"github.com/jmoiron/sqlx"
	"gold-manager-worker/stream"
)

type notificationSnapshot struct {
	UnreadCount int
	LatestID    int
}

// runNotificationPump is the shared single cycle behind SIP-0291's
// notification SSE hub: one query per tick for every currently connected
// user, never one query per connection. It only sends a payload to a
// channel when that user's snapshot actually changed since the last tick,
// mirroring NotificationController::actionStream()'s previous-value check.
func runNotificationPump(ctx context.Context, db *sqlx.DB, hub *stream.Hub, interval time.Duration) {
	sent := make(map[int]notificationSnapshot)
	ticker := time.NewTicker(interval)
	defer ticker.Stop()

	for {
		select {
		case <-ctx.Done():
			return
		case <-ticker.C:
			sent = pumpNotificationsOnce(db, hub, sent)
		}
	}
}

// pumpNotificationsOnce runs a single cycle: one shared query for every
// currently connected user, a broadcast only to channels whose snapshot
// changed since the previous cycle, and pruning of state for users who
// disconnected. Returns the updated "last sent" map. Split out from
// runNotificationPump so it is testable without a real ticker/context.
func pumpNotificationsOnce(db *sqlx.DB, hub *stream.Hub, sent map[int]notificationSnapshot) map[int]notificationSnapshot {
	keys := hub.Keys()
	if len(keys) == 0 {
		if len(sent) > 0 {
			return make(map[int]notificationSnapshot)
		}
		return sent
	}

	snapshots, err := fetchNotificationSnapshots(db, keys)
	if err != nil {
		log.Printf("[notifications_pump] query error: %v", err)
		return sent
	}

	connected := make(map[int]bool, len(keys))
	for _, userID := range keys {
		connected[userID] = true
		snap := snapshots[userID] // zero value (0,0) when the user has no news rows at all

		if prev, ok := sent[userID]; ok && prev == snap {
			continue
		}

		payload, err := json.Marshal(struct {
			UnreadCount int   `json:"unread_count"`
			LatestID    int   `json:"latest_id"`
			ServerTS    int64 `json:"server_ts"`
		}{snap.UnreadCount, snap.LatestID, time.Now().Unix()})
		if err != nil {
			continue
		}

		hub.Broadcast(userID, string(payload))
		sent[userID] = snap
	}

	// Forget state for users no longer connected, so a later reconnect is
	// treated as a fresh first snapshot.
	for userID := range sent {
		if !connected[userID] {
			delete(sent, userID)
		}
	}
	return sent
}

// fetchNotificationSnapshots mirrors NewsService::snapshot() but for every
// requested user in a single grouped query, not one query per user.
func fetchNotificationSnapshots(db *sqlx.DB, userIDs []int) (map[int]notificationSnapshot, error) {
	result := make(map[int]notificationSnapshot, len(userIDs))
	if len(userIDs) == 0 {
		return result, nil
	}

	query, args, err := sqlx.In(`
		SELECT user_id,
			SUM(CASE WHEN is_read = 0 THEN 1 ELSE 0 END) AS unread_count,
			MAX(id) AS latest_id
		FROM news_item
		WHERE user_id IN (?)
		GROUP BY user_id
	`, userIDs)
	if err != nil {
		return nil, err
	}
	query = db.Rebind(query)

	rows, err := db.Queryx(query, args...)
	if err != nil {
		return nil, err
	}
	defer rows.Close()

	for rows.Next() {
		var userID, unread, latest int
		if err := rows.Scan(&userID, &unread, &latest); err != nil {
			return nil, err
		}
		result[userID] = notificationSnapshot{UnreadCount: unread, LatestID: latest}
	}
	return result, rows.Err()
}
