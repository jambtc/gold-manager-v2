package engine

import (
	"context"
	"database/sql"
	"database/sql/driver"
	"errors"
	"fmt"
	"time"
)

// ErrMatchTickBusy means no tick ran; dispatchers must not advance a deadline.
var ErrMatchTickBusy = errors.New("match tick already in flight")

// Named locks belong to a connection, not to a transaction or the DB pool.
func (e *MatchEngine) withMatchTickLock(fixtureID int, tick func() error) (resultErr error) {
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	conn, err := e.DB.Connx(ctx)
	if err != nil {
		return fmt.Errorf("fixture %d tick lock connection: %w", fixtureID, err)
	}
	defer conn.Close()
	discard := func() {
		_ = conn.Raw(func(interface{}) error { return driver.ErrBadConn })
	}
	lockName := fmt.Sprintf("gm.match.tick.%d", fixtureID)
	var acquired sql.NullInt64
	if err := conn.GetContext(ctx, &acquired, "SELECT GET_LOCK(?, 0)", lockName); err != nil {
		// A lost response does not prove that the server did not acquire the lock.
		discard()
		return fmt.Errorf("fixture %d acquire tick lock: %w", fixtureID, err)
	}
	if !acquired.Valid || (acquired.Int64 != 0 && acquired.Int64 != 1) {
		discard()
		return fmt.Errorf("fixture %d acquire tick lock: invalid result", fixtureID)
	}
	if acquired.Int64 == 0 {
		return ErrMatchTickBusy
	}
	defer func() {
		ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
		defer cancel()
		var released sql.NullInt64
		err := conn.GetContext(ctx, &released, "SELECT RELEASE_LOCK(?)", lockName)
		if err == nil && (!released.Valid || released.Int64 != 1) {
			err = errors.New("lock ownership lost")
		}
		if err != nil {
			discard()
			resultErr = errors.Join(resultErr, fmt.Errorf("fixture %d release tick lock: %w", fixtureID, err))
		}
	}()
	return tick()
}
