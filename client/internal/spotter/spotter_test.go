package spotter

import (
	"testing"
	"time"

	"github.com/pacefriend/client/internal/telemetry"
)

func TestSpotterLateralHysteresisFlagsAndPitLimiter(t *testing.T) {
	sp := New()
	sp.SetEnabled(true)

	t0 := time.Now()
	frame := telemetry.RawFrame{
		IsOnTrack:    true,
		CarLeftRight: LRClear,
		Sample:       telemetry.Sample{Speed: 55.0},
	}

	// 1. Initial Clear -> no alert
	if id := sp.Step(t0, &frame, "race"); id != "" {
		t.Fatalf("expected empty on initial clear, got %q", id)
	}

	// 2. CarLeft held >= 100ms -> spot_left, then Clear held >= 220ms -> spot_clear
	frame.CarLeftRight = LRCarLeft
	_ = sp.Step(t0.Add(20*time.Millisecond), &frame, "race")
	if id := sp.Step(t0.Add(140*time.Millisecond), &frame, "race"); id != "spot_left" {
		t.Fatalf("expected spot_left after 120ms, got %q", id)
	}

	frame.CarLeftRight = LRClear
	_ = sp.Step(t0.Add(160*time.Millisecond), &frame, "race")
	if id := sp.Step(t0.Add(400*time.Millisecond), &frame, "race"); id != "spot_clear" {
		t.Fatalf("expected spot_clear after 240ms, got %q", id)
	}

	// 3. Race Flags (Yellow & Black)
	frame.SessionFlags = FlagYellow
	if id := sp.Step(t0.Add(450*time.Millisecond), &frame, "race"); id != "flag_yellow" {
		t.Fatalf("expected flag_yellow, got %q", id)
	}
	frame.SessionFlags |= FlagBlack
	if id := sp.Step(t0.Add(500*time.Millisecond), &frame, "race"); id != "flag_black" {
		t.Fatalf("expected flag_black, got %q", id)
	}

	// 4. Pit Speed Limiter ON / OFF reminders
	frame.PlayerTrackSurface = 2 // ApproachingPits
	frame.Sample.Speed = 30.0
	frame.PitLimiterOn = false
	if id := sp.Step(t0.Add(600*time.Millisecond), &frame, "race"); id != "pit_lim_on" {
		t.Fatalf("expected pit_lim_on, got %q", id)
	}

	frame.Sample.Flags |= telemetry.FlagOnPitRoad
	frame.PitLimiterOn = true
	_ = sp.Step(t0.Add(700*time.Millisecond), &frame, "race")
	// Exit pit road with limiter still ON after cooldown
	frame.Sample.Flags &^= telemetry.FlagOnPitRoad
	frame.PlayerTrackSurface = 3
	if id := sp.Step(t0.Add(5*time.Second), &frame, "race"); id != "pit_lim_off" {
		t.Fatalf("expected pit_lim_off when exiting pits with limiter on, got %q", id)
	}
}
