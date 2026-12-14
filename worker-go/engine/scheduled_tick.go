package engine

import (
	"database/sql"
	"errors"
)

// A stale dispatcher snapshot must not run a fixture ahead of its DB deadline.
var ErrMatchTickNotDue = errors.New("match tick not due")

func (e *MatchEngine) RunScheduledTick(fixtureID int) error {
	return e.withMatchTickLock(fixtureID, func() error {
		var due struct {
			Next *int64 `db:"next_tick_at"`
			Now  int64  `db:"server_now"`
		}
		err := e.DB.Get(&due, `SELECT ms.next_tick_at, UNIX_TIMESTAMP() AS server_now
			FROM fixture f LEFT JOIN match_state ms ON ms.fixture_id = f.id
			WHERE f.id = ? AND f.status = 1`, fixtureID)
		if errors.Is(err, sql.ErrNoRows) {
			return ErrMatchTickNotDue
		}
		if err != nil {
			return err
		}
		if due.Next != nil && *due.Next > due.Now {
			return ErrMatchTickNotDue
		}
		return e.runTick(fixtureID)
	})
}
