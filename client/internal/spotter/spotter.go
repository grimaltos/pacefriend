package spotter

import (
	"sync"
	"sync/atomic"
	"time"

	"github.com/pacefriend/client/internal/telemetry"
)

// iRacing CarLeftRight enum values
const (
	LRNone      int32 = 0
	LRClear     int32 = 1
	LRCarLeft   int32 = 2
	LRCarRight  int32 = 3
	LRThreeWide int32 = 4
	LR2CarsLeft int32 = 5
	LR2CarsRgt  int32 = 6
)

// iRacing SessionFlags bitmasks
const (
	FlagCheckered uint32 = 0x00000001
	FlagWhite     uint32 = 0x00000002
	FlagGreen     uint32 = 0x00000004
	FlagYellow    uint32 = 0x00000008
	FlagBlue      uint32 = 0x00000020
	FlagBlack     uint32 = 0x00010000
	FlagRepair    uint32 = 0x00100000
)

// Engine evaluates CarLeftRight lateral proximity, live SessionFlags, and Pit Speed Limiter
// locally at 20 Hz with zero heap allocations and <40ms latency.
type Engine struct {
	enabled atomic.Bool

	mu             sync.Mutex
	activeLR       int32
	pendingLR      int32
	pendingSince   time.Time
	wasInParallel  bool
	prevFlags      uint32
	lastFlagCallAt [7]time.Time
	wasOnPitRoad   bool
	lastLimWarnAt  time.Time
}

func New() *Engine {
	return &Engine{}
}

func (e *Engine) SetEnabled(v bool) {
	e.enabled.Store(v)
}

func (e *Engine) IsEnabled() bool {
	return e.enabled.Load()
}

// Step inspects a 20 Hz telemetry frame and returns a preloaded spotter clip ID if an alert should play.
func (e *Engine) Step(now time.Time, frame *telemetry.RawFrame, sessionType string) string {
	if !e.enabled.Load() || !frame.IsOnTrack {
		return ""
	}

	e.mu.Lock()
	defer e.mu.Unlock()

	onPitRoad := (frame.Sample.Flags & telemetry.FlagOnPitRoad) != 0

	// 1. Pit Speed Limiter alerts (works in all session types)
	if (onPitRoad || frame.PlayerTrackSurface == 2) && frame.Sample.Speed > 22.0 && !frame.PitLimiterOn {
		if now.Sub(e.lastLimWarnAt) >= 4*time.Second {
			e.lastLimWarnAt = now
			e.wasOnPitRoad = onPitRoad
			return "pit_lim_on"
		}
	}
	if e.wasOnPitRoad && !onPitRoad && frame.PitLimiterOn {
		if now.Sub(e.lastLimWarnAt) >= 4*time.Second {
			e.lastLimWarnAt = now
			e.wasOnPitRoad = onPitRoad
			return "pit_lim_off"
		}
	}
	e.wasOnPitRoad = onPitRoad

	// Suppress lateral spotter & race flags inside pit lane or stationary on grid
	if onPitRoad || frame.Sample.Speed < 7.0 {
		e.activeLR = LRClear
		e.pendingLR = LRClear
		e.wasInParallel = false
		e.prevFlags = frame.SessionFlags
		return ""
	}

	// 2. Lateral Spotter (CarLeftRight with anti-flicker hysteresis)
	lr := frame.CarLeftRight
	if lr != e.pendingLR {
		e.pendingLR = lr
		e.pendingSince = now
	}
	held := now.Sub(e.pendingSince)

	if isParallel(lr) && lr != e.activeLR && held >= 100*time.Millisecond {
		e.activeLR = lr
		e.wasInParallel = true
		switch lr {
		case LRCarLeft:
			return "spot_left"
		case LRCarRight:
			return "spot_right"
		case LRThreeWide:
			return "spot_three_wide"
		case LR2CarsLeft:
			return "spot_2_left"
		case LR2CarsRgt:
			return "spot_2_right"
		}
	} else if lr == LRClear && e.wasInParallel && held >= 220*time.Millisecond {
		e.activeLR = LRClear
		e.wasInParallel = false
		return "spot_clear"
	}

	// 3. Live Session Flags (edge-triggered with 6s debounce)
	rising := frame.SessionFlags &^ e.prevFlags
	e.prevFlags = frame.SessionFlags
	if rising != 0 && sessionType != "practice" {
		if (rising&FlagGreen) != 0 && e.allowFlag(now, 0) {
			return "flag_green"
		}
		if (rising&(FlagBlack|FlagRepair)) != 0 && e.allowFlag(now, 1) {
			return "flag_black"
		}
		if (rising&FlagYellow) != 0 && e.allowFlag(now, 2) {
			return "flag_yellow"
		}
		if (rising&FlagBlue) != 0 && e.allowFlag(now, 3) {
			return "flag_blue"
		}
		if (rising&FlagWhite) != 0 && e.allowFlag(now, 4) {
			return "flag_white"
		}
		if (rising&FlagCheckered) != 0 && e.allowFlag(now, 5) {
			return "flag_checkered"
		}
	}

	return ""
}

func (e *Engine) allowFlag(now time.Time, slot int) bool {
	if now.Sub(e.lastFlagCallAt[slot]) < 6*time.Second {
		return false
	}
	e.lastFlagCallAt[slot] = now
	return true
}

func isParallel(lr int32) bool {
	return lr >= LRCarLeft && lr <= LR2CarsRgt
}
