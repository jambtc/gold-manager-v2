package engine

import "sync"

// Independent budgets keep slow cosmetic work from consuming notification slots.
// No waiting queue: saturation cannot create another goroutine or retain a task.
const (
	optionalTaskLimit     = 8
	notificationTaskLimit = 8
)

type accessoryTaskLimiter struct {
	once  sync.Once
	slots chan struct{}
	jobs  sync.WaitGroup
}

func (l *accessoryTaskLimiter) tryRun(limit int, task func()) bool {
	if task == nil {
		return false
	}
	l.once.Do(func() { l.slots = make(chan struct{}, limit) })
	select {
	case l.slots <- struct{}{}:
		l.jobs.Add(1)
		go func() {
			defer l.jobs.Done()
			defer func() { <-l.slots }()
			task()
		}()
		return true
	default:
		return false
	}
}

// Call only after tick/admission producers have stopped. In particular, do not
// race a new producer against Wait on an empty budget.
func (e *MatchEngine) DrainAccessoryTasks() {
	e.optionalTasks.jobs.Wait()
	e.notificationTasks.jobs.Wait()
}

func (e *MatchEngine) tryOptionalTask(task func()) bool {
	return e.optionalTasks.tryRun(optionalTaskLimit, task)
}

// Notification admission never drops work. The tick caller supplies backpressure
// when all asynchronous slots are busy; existing DB/delivery handling is unchanged.
func (e *MatchEngine) runNotificationTask(task func()) {
	if task != nil && !e.notificationTasks.tryRun(notificationTaskLimit, task) {
		task()
	}
}

func (e *MatchEngine) notifyMatchAsync(fixtureID, userID int, category, icon, title, body, telegramText, telegramCategory string) {
	if fixtureID <= 0 || userID <= 0 || !instantNotificationAllowed(fixtureID, telegramCategory) {
		return
	}
	e.runNotificationTask(func() {
		e.insertMatchNotification(fixtureID, userID, category, icon, title, body, telegramText, telegramCategory)
	})
}

func (e *MatchEngine) hasStreamClients(fixtureID int) bool {
	return e.Hub != nil && e.Hub.HasClients(fixtureID)
}

func (e *MatchEngine) streamTemplateEventAsync(fixtureID int, eventID int64, eventType string, minute int, teamSide, description string, delayMs int) bool {
	if !e.hasStreamClients(fixtureID) {
		return false
	}
	return e.tryOptionalTask(func() {
		e.streamTemplateEventAfter(fixtureID, eventID, eventType, minute, teamSide, description, delayMs)
	})
}

func (e *MatchEngine) enrichOrStreamAnalysisAsync(fixtureID int, eventID int64, eventType string, minute int, teamSide, prompt, fallback string) bool {
	if isInstantFixture(fixtureID) {
		return false // SIP-0319: no LLM text for instant fixtures
	}
	return e.tryOptionalTask(func() {
		e.enrichOrStreamAnalysis(fixtureID, eventID, eventType, minute, teamSide, prompt, fallback)
	})
}

// EnrichPreMatchAsync performs bounded admission itself. Call directly, without
// an outer goroutine. On saturation the already-persisted fallback is retained.
// Enrichment can improve persistent text even when no SSE clients are connected.
func (e *MatchEngine) EnrichPreMatchAsync(fixtureID int, eventID int64, payload PreMatchPayload) {
	if fixtureID <= 0 || eventID <= 0 {
		return
	}
	e.tryOptionalTask(func() { e.enrichPreMatch(fixtureID, eventID, payload) })
}
