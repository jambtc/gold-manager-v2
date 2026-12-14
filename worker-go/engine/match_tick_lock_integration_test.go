package engine

import (
	"context"
	"errors"
	"fmt"
	"os"
	"testing"
	"time"

	_ "github.com/go-sql-driver/mysql"
	"github.com/jmoiron/sqlx"
)

// Opt-in local MariaDB test: named locks only, no fixture or gameplay writes.
func TestMatchTickLockMariaDB(t *testing.T) {
	db := localTickTestDB(t)
	db.SetMaxOpenConns(3)
	e := &MatchEngine{DB: db}
	other, err := db.Connx(context.Background())
	if err != nil {
		t.Fatal(err)
	}
	defer other.Close()
	// Negative IDs cannot overlap real fixtures. Both workers use the real lock key.
	fixtureID := -int(time.Now().UnixNano())
	lockName := fmt.Sprintf("gm.match.tick.%d", fixtureID)
	var acquired int
	if err := other.GetContext(context.Background(), &acquired, "SELECT GET_LOCK(?, 0)", lockName); err != nil || acquired != 1 {
		t.Fatal("cannot acquire competing lock", err)
	}
	defer other.ExecContext(context.Background(), "SELECT RELEASE_LOCK(?)", lockName)
	if err := e.withMatchTickLock(fixtureID, func() error {
		t.Fatal("competing tick must not execute")
		return nil
	}); !errors.Is(err, ErrMatchTickBusy) {
		t.Fatalf("expected explicit busy outcome, got %v", err)
	}
	if err := other.GetContext(context.Background(), &acquired, "SELECT RELEASE_LOCK(?)", lockName); err != nil || acquired != 1 {
		t.Fatal("competing worker lost ownership", err)
	}
	want := errors.New("test tick failure")
	if err := e.withMatchTickLock(fixtureID, func() error {
		// A different DB connection must not be able to take the running tick's lock.
		if err := other.GetContext(context.Background(), &acquired, "SELECT GET_LOCK(?, 0)", lockName); err != nil || acquired != 0 {
			t.Fatal("tick lock not held on its pinned connection", err)
		}
		return want
	}); !errors.Is(err, want) {
		t.Fatalf("tick error lost: %v", err)
	}
	if err := other.GetContext(context.Background(), &acquired, "SELECT GET_LOCK(?, 0)", lockName); err != nil || acquired != 1 {
		t.Fatal("tick did not release its lock", err)
	}
}

func localTickTestDB(t *testing.T) *sqlx.DB {
	t.Helper()
	dsn := os.Getenv("GM_TEST_MYSQL_DSN")
	if dsn == "" {
		t.Skip("set GM_TEST_MYSQL_DSN for local MariaDB lock integration")
	}
	db, err := sqlx.Connect("mysql", dsn)
	if err != nil {
		t.Fatal("cannot connect to local test database")
	}
	t.Cleanup(func() { db.Close() })
	var database string
	if err := db.Get(&database, "SELECT DATABASE()"); err != nil || database != "gold_manager_test" {
		t.Fatal("lock integration requires gold_manager_test")
	}
	return db
}
