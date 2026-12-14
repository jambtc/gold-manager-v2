package main

import (
	"encoding/json"
	"errors"
	"testing"

	"github.com/DATA-DOG/go-sqlmock"
	"github.com/jmoiron/sqlx"
	"gold-manager-worker/stream"
)

func newNotificationPumpMock(t *testing.T) (*sqlx.DB, sqlmock.Sqlmock) {
	t.Helper()
	raw, mock, err := sqlmock.New()
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		for i := 0; i < raw.Stats().OpenConnections; i++ {
			mock.ExpectClose()
		}
		if err := raw.Close(); err != nil {
			t.Errorf("close mock DB: %v", err)
		}
		if err := mock.ExpectationsWereMet(); err != nil {
			t.Error(err)
		}
	})
	return sqlx.NewDb(raw, "mysql"), mock
}

func drainBroadcast(t *testing.T, ch chan string) string {
	t.Helper()
	select {
	case msg := <-ch:
		return msg
	default:
		t.Fatal("expected a broadcast message, got none")
		return ""
	}
}

func assertNoBroadcast(t *testing.T, ch chan string) {
	t.Helper()
	select {
	case msg := <-ch:
		t.Fatalf("expected no broadcast message, got %q", msg)
	default:
	}
}

func decodePayload(t *testing.T, msg string) (unreadCount, latestID int) {
	t.Helper()
	var decoded struct {
		UnreadCount int `json:"unread_count"`
		LatestID    int `json:"latest_id"`
		ServerTS    int `json:"server_ts"`
	}
	if err := json.Unmarshal([]byte(msg), &decoded); err != nil {
		t.Fatalf("decode payload %q: %v", msg, err)
	}
	if decoded.ServerTS <= 0 {
		t.Fatalf("payload missing server_ts: %q", msg)
	}
	return decoded.UnreadCount, decoded.LatestID
}

func TestPumpNotificationsOnceSkipsQueryWithNoConnectedUsers(t *testing.T) {
	db, _ := newNotificationPumpMock(t)
	hub := stream.NewNotificationHub()

	sent := pumpNotificationsOnce(db, hub, map[int]notificationSnapshot{99: {UnreadCount: 3, LatestID: 10}})

	if len(sent) != 0 {
		t.Fatalf("expected stale state to be forgotten once no one is connected, got %+v", sent)
	}
}

func TestPumpNotificationsOnceBroadcastsOnFirstTickIncludingZeroState(t *testing.T) {
	db, mock := newNotificationPumpMock(t)
	hub := stream.NewNotificationHub()

	chUser7 := hub.AddClient(7)
	chUser8 := hub.AddClient(8)

	rows := sqlmock.NewRows([]string{"user_id", "unread_count", "latest_id"}).
		AddRow(7, 2, 55)
		// user 8 has no news_item rows at all: absent from the result set.
	mock.ExpectQuery("SELECT user_id,.*FROM news_item.*WHERE user_id IN .*GROUP BY user_id").
		WillReturnRows(rows)

	sent := pumpNotificationsOnce(db, hub, map[int]notificationSnapshot{})

	unread, latest := decodePayload(t, drainBroadcast(t, chUser7))
	if unread != 2 || latest != 55 {
		t.Fatalf("user 7: got unread=%d latest=%d, want 2/55", unread, latest)
	}
	unread, latest = decodePayload(t, drainBroadcast(t, chUser8))
	if unread != 0 || latest != 0 {
		t.Fatalf("user 8 (no news rows): got unread=%d latest=%d, want 0/0", unread, latest)
	}

	if sent[7] != (notificationSnapshot{UnreadCount: 2, LatestID: 55}) {
		t.Fatalf("sent map not updated for user 7: %+v", sent)
	}
	if sent[8] != (notificationSnapshot{UnreadCount: 0, LatestID: 0}) {
		t.Fatalf("sent map not updated for user 8: %+v", sent)
	}
}

func TestPumpNotificationsOnceSkipsBroadcastWhenSnapshotUnchanged(t *testing.T) {
	db, mock := newNotificationPumpMock(t)
	hub := stream.NewNotificationHub()
	ch := hub.AddClient(7)

	rows := sqlmock.NewRows([]string{"user_id", "unread_count", "latest_id"}).AddRow(7, 2, 55)
	mock.ExpectQuery("SELECT user_id,.*FROM news_item.*WHERE user_id IN .*GROUP BY user_id").
		WillReturnRows(rows)

	// Query still runs every tick (constant query count regardless of churn),
	// but nothing changed since the last sent snapshot, so no broadcast.
	sent := pumpNotificationsOnce(db, hub, map[int]notificationSnapshot{7: {UnreadCount: 2, LatestID: 55}})

	assertNoBroadcast(t, ch)
	if sent[7] != (notificationSnapshot{UnreadCount: 2, LatestID: 55}) {
		t.Fatalf("sent map changed unexpectedly: %+v", sent)
	}
}

func TestPumpNotificationsOnceBroadcastsWhenSnapshotChanges(t *testing.T) {
	db, mock := newNotificationPumpMock(t)
	hub := stream.NewNotificationHub()
	ch := hub.AddClient(7)

	rows := sqlmock.NewRows([]string{"user_id", "unread_count", "latest_id"}).AddRow(7, 3, 56)
	mock.ExpectQuery("SELECT user_id,.*FROM news_item.*WHERE user_id IN .*GROUP BY user_id").
		WillReturnRows(rows)

	sent := pumpNotificationsOnce(db, hub, map[int]notificationSnapshot{7: {UnreadCount: 2, LatestID: 55}})

	unread, latest := decodePayload(t, drainBroadcast(t, ch))
	if unread != 3 || latest != 56 {
		t.Fatalf("got unread=%d latest=%d, want 3/56", unread, latest)
	}
	if sent[7] != (notificationSnapshot{UnreadCount: 3, LatestID: 56}) {
		t.Fatalf("sent map not updated: %+v", sent)
	}
}

func TestPumpNotificationsOnceForgetsDisconnectedUsers(t *testing.T) {
	db, mock := newNotificationPumpMock(t)
	hub := stream.NewNotificationHub()
	ch := hub.AddClient(7)
	hub.RemoveClient(7, ch)
	hub.AddClient(9)

	rows := sqlmock.NewRows([]string{"user_id", "unread_count", "latest_id"}).AddRow(9, 1, 1)
	mock.ExpectQuery("SELECT user_id,.*FROM news_item.*WHERE user_id IN .*GROUP BY user_id").
		WillReturnRows(rows)

	sent := pumpNotificationsOnce(db, hub, map[int]notificationSnapshot{7: {UnreadCount: 5, LatestID: 50}})

	if _, stillPresent := sent[7]; stillPresent {
		t.Fatalf("expected disconnected user 7 to be forgotten, got %+v", sent)
	}
	if sent[9] != (notificationSnapshot{UnreadCount: 1, LatestID: 1}) {
		t.Fatalf("expected user 9 snapshot, got %+v", sent)
	}
}

func TestPumpNotificationsOnceLeavesStateUnchangedOnQueryError(t *testing.T) {
	db, mock := newNotificationPumpMock(t)
	hub := stream.NewNotificationHub()
	hub.AddClient(7)

	mock.ExpectQuery("SELECT user_id,.*FROM news_item.*WHERE user_id IN .*GROUP BY user_id").
		WillReturnError(errors.New("boom"))

	previous := map[int]notificationSnapshot{7: {UnreadCount: 2, LatestID: 55}}
	sent := pumpNotificationsOnce(db, hub, previous)

	if sent[7] != (notificationSnapshot{UnreadCount: 2, LatestID: 55}) {
		t.Fatalf("expected state preserved on query error, got %+v", sent)
	}
}

func TestFetchNotificationSnapshotsEmptyInputSkipsQuery(t *testing.T) {
	db, _ := newNotificationPumpMock(t)

	result, err := fetchNotificationSnapshots(db, nil)
	if err != nil {
		t.Fatal(err)
	}
	if len(result) != 0 {
		t.Fatalf("expected empty result, got %+v", result)
	}
}
