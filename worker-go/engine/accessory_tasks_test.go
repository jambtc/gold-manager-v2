package engine

import (
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"gold-manager-worker/stream"
)

func TestAccessoryTasksBoundedAndReusable(t *testing.T) {
	var limiter accessoryTaskLimiter
	started := make(chan struct{}, 2)
	release := make(chan struct{})
	var finished sync.WaitGroup
	finished.Add(2)
	for i := 0; i < 2; i++ {
		if !limiter.tryRun(2, func() { started <- struct{}{}; <-release; finished.Done() }) {
			t.Fatal("task rejected below budget")
		}
	}
	for i := 0; i < 2; i++ {
		select {
		case <-started:
		case <-time.After(time.Second):
			t.Fatal("task not started")
		}
	}
	if limiter.tryRun(2, func() { t.Error("saturated task executed") }) || limiter.tryRun(2, nil) {
		t.Fatal("saturation/nil task accepted")
	}
	close(release)
	finished.Wait()
	deadline := time.Now().Add(time.Second)
	for len(limiter.slots) != 0 && time.Now().Before(deadline) {
		time.Sleep(time.Millisecond)
	}
	if len(limiter.slots) != 0 {
		t.Fatal("task slots leaked")
	}
	done := make(chan struct{})
	if !limiter.tryRun(2, func() { close(done) }) {
		t.Fatal("released slot not reusable")
	}
	<-done
}

func TestNotificationSaturationUsesCallerWithoutDropping(t *testing.T) {
	e := &MatchEngine{}
	release := make(chan struct{})
	var drained sync.WaitGroup
	drained.Add(notificationTaskLimit)
	for i := 0; i < notificationTaskLimit; i++ {
		if !e.notificationTasks.tryRun(notificationTaskLimit, func() { defer drained.Done(); <-release }) {
			t.Fatal("notification budget prematurely exhausted")
		}
	}
	var calls atomic.Int32
	e.runNotificationTask(func() { calls.Add(1) })
	if calls.Load() != 1 {
		t.Fatal("saturated notification was dropped or deferred")
	}
	close(release)
	drained.Wait()
}

func TestTemplateStreamWithoutSubscribersDoesNotAllocateTasks(t *testing.T) {
	e := &MatchEngine{Hub: stream.NewHub()}
	if e.streamTemplateEventAsync(42, 1, "goal", 1, "home", "Goal", 0) {
		t.Fatal("stream started without subscribers")
	}
	if e.optionalTasks.slots != nil {
		t.Fatal("optional budget allocated for unseen stream")
	}
	client := e.Hub.AddClient(42)
	if !e.hasStreamClients(42) || e.hasStreamClients(43) {
		t.Fatal("incorrect subscriber scope")
	}
	e.Hub.RemoveClient(42, client)
	if e.hasStreamClients(42) {
		t.Fatal("removed subscriber retained")
	}
}

func TestAccessoryDrainWaitsForBothBudgets(t *testing.T) {
	e := &MatchEngine{}
	releaseOptional, releaseNotification := make(chan struct{}), make(chan struct{})
	e.tryOptionalTask(func() { <-releaseOptional })
	e.runNotificationTask(func() { <-releaseNotification })
	drained := make(chan struct{})
	go func() { e.DrainAccessoryTasks(); close(drained) }()
	select {
	case <-drained:
		t.Fatal("drain ignored active work")
	default:
	}
	close(releaseOptional)
	select {
	case <-drained:
		t.Fatal("drain ignored notifications")
	default:
	}
	close(releaseNotification)
	select {
	case <-drained:
	case <-time.After(time.Second):
		t.Fatal("drain did not finish")
	}
}
