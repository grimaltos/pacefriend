package irsdk

import (
	"context"
	"encoding/binary"
	"errors"
	"math"
	"testing"

	"github.com/pacefriend/client/internal/telemetry"
)

func TestHeaderAndDynamicVarIndexing(t *testing.T) {
	if OfficialShmName != `Local\IRSDKMemMapFileName` {
		t.Fatalf("OfficialShmName must match IRSDK_MEMMAPFILENAME, got %q", OfficialShmName)
	}

	mem := buildSyntheticShmBlock(simSessionYAML)

	var hdr Header
	if err := ParseHeader(mem, &hdr); err != nil {
		t.Fatalf("ParseHeader failed: %v", err)
	}
	if hdr.Ver != 2 || hdr.NumBuf != 3 || hdr.TickRate != 60 {
		t.Fatalf("unexpected header values: %+v", hdr)
	}
	if req := RequiredMemorySize(&hdr); req != len(mem) {
		t.Fatalf("RequiredMemorySize=%d, expected %d", req, len(mem))
	}

	idx, err := IndexVariables(mem, &hdr)
	if err != nil {
		t.Fatalf("IndexVariables failed: %v", err)
	}

	// Write distinct values into buffer[1] with highest tickCount (42)
	// and stale values into buffer[0] (tickCount 41) & buffer[2] (tickCount 40).
	setBufTick := func(slot int, tick int32, speed float32, lap int32, pct float32, gear int32) {
		base := 48 + slot*VarBufSize
		binary.LittleEndian.PutUint32(mem[base:base+4], uint32(tick))
		bufOff := int(binary.LittleEndian.Uint32(mem[base+4 : base+8]))
		row := mem[bufOff : bufOff+simRowBufLen]
		binary.LittleEndian.PutUint32(row[0:4], math.Float32bits(speed))
		binary.LittleEndian.PutUint32(row[4:8], math.Float32bits(0.75))  // Brake
		binary.LittleEndian.PutUint32(row[8:12], math.Float32bits(0.10)) // Throttle
		binary.LittleEndian.PutUint32(row[12:16], uint32(lap))
		binary.LittleEndian.PutUint32(row[16:20], math.Float32bits(pct))
		binary.LittleEndian.PutUint32(row[20:24], uint32(gear))
		binary.LittleEndian.PutUint32(row[36:40], TrackSurfaceOff) // Off-track
	}

	setBufTick(0, 41, 30.0, 2, 0.10, 2)
	setBufTick(1, 42, 68.5, 3, 0.55, 5)
	setBufTick(2, 40, 20.0, 2, 0.05, 1)

	var frame telemetry.RawFrame
	ok, err := ReadFrameFromMemory(mem, idx, &frame)
	if err != nil || !ok {
		t.Fatalf("ReadFrameFromMemory expected ok=true, err=nil; got ok=%v err=%v", ok, err)
	}

	if frame.Sample.Speed != 68.5 || frame.Sample.Lap != 3 || frame.Sample.Gear != 5 {
		t.Fatalf("expected newest buffer[1] values, got %+v", frame.Sample)
	}
	if frame.Sample.Flags&telemetry.FlagOffTrack == 0 {
		t.Fatalf("expected FlagOffTrack to be set, got flags=%d", frame.Sample.Flags)
	}
}

func TestMissingRequiredVariableDetection(t *testing.T) {
	mem := buildSyntheticShmBlock(simSessionYAML)
	var hdr Header
	_ = ParseHeader(mem, &hdr)

	// Corrupt variable name "Brake" -> "Bogus" in varHeader[1]
	entry := mem[int(hdr.VarHeaderOffset)+1*VarHeaderSize : int(hdr.VarHeaderOffset)+2*VarHeaderSize]
	copy(entry[16:32], "Bogus\x00")

	_, err := IndexVariables(mem, &hdr)
	if !errors.Is(err, ErrMissingRequiredVar) {
		t.Fatalf("expected ErrMissingRequiredVar, got %v", err)
	}
}

func TestParseSessionInfoYAML(t *testing.T) {
	meta := ParseSessionInfoYAML([]byte(simSessionYAML))
	if meta.TrackSlug != "spa-up" {
		t.Fatalf("expected TrackSlug 'spa-up', got %q", meta.TrackSlug)
	}
	if meta.TrackName != "Circuit de Spa-Francorchamps" {
		t.Fatalf("expected TrackName 'Circuit de Spa-Francorchamps', got %q", meta.TrackName)
	}
	if meta.TrackLengthKm != 7.00 {
		t.Fatalf("expected TrackLengthKm 7.00, got %v", meta.TrackLengthKm)
	}
	if meta.CarName != "Porsche 911 GT3 R (992)" {
		t.Fatalf("expected player CarName 'Porsche 911 GT3 R (992)', got %q", meta.CarName)
	}
	if meta.SessionID != 104521 || meta.SubSessionID != 68912044 {
		t.Fatalf("unexpected session IDs: %+v", meta)
	}
}

func TestReadFrameZeroAllocs(t *testing.T) {
	sim := NewSimulatorSource(SimulatorConfig{Speedup: 5.0})
	if err := sim.Connect(context.Background()); err != nil {
		t.Fatalf("sim.Connect failed: %v", err)
	}
	defer sim.Close()

	var hdr Header
	_ = ParseHeader(sim.mem, &hdr)
	var frame telemetry.RawFrame

	allocs := testing.AllocsPerRun(1000, func() {
		_, _ = ReadFrameFromMemory(sim.mem, sim.varIndex, &frame)
	})
	if allocs != 0 {
		t.Fatalf("expected 0 heap allocations in ReadFrameFromMemory, got %f", allocs)
	}
}

func BenchmarkReadFrameFromMemory(b *testing.B) {
	sim := NewSimulatorSource(SimulatorConfig{Speedup: 1.0})
	_ = sim.Connect(context.Background())
	defer sim.Close()

	var frame telemetry.RawFrame
	b.ReportAllocs()
	b.ResetTimer()
	for i := 0; i < b.N; i++ {
		_, _ = ReadFrameFromMemory(sim.mem, sim.varIndex, &frame)
	}
}

func TestDryingTrackWetnessFixAndCarSetupRivalYAML(t *testing.T) {
	yamlWithSetupAndRivals := `---
WeekendInfo:
 TrackName: spa up
 TrackLength: 7.00 km
 TrackDisplayName: Circuit de Spa-Francorchamps
 SessionID: 104521
 SubSessionID: 68912044
DriverInfo:
 DriverCarIdx: 0
 Drivers:
 - CarIdx: 0
   UserName: Vicent Grimaltos
   CarNumber: "14"
   IRating: 2450
   LicString: A 3.82
   CarScreenName: Porsche 911 GT3 R (992)
 - CarIdx: 1
   UserName: Marco Rossi
   CarNumber: "46"
   IRating: 2180
   LicString: C 1.38
   CarScreenName: Ferrari 296 GT3
CarSetup:
 Chassis:
  Front:
   BrakeBias: 56.4%
   ABS: 4
  Rear:
   TractionControl: 3
   WingSetting: 5 deg
`
	meta := ParseSessionInfoYAML([]byte(yamlWithSetupAndRivals))
	if meta.Setup.BrakeBiasPct != 56.4 || meta.Setup.ABSLevel != 4 || meta.Setup.TCLevel != 3 || meta.Setup.WingSetting != "5 deg" {
		t.Fatalf("expected parsed CarSetup {56.4, 4, 3, '5 deg'}, got %+v", meta.Setup)
	}
	if meta.CarDriverNames[1] != "Marco Rossi" || meta.CarIRatings[1] != 2180 || meta.CarLicStrings[1] != "C 1.38" {
		t.Fatalf("expected parsed rival metadata for CarIdx 1, got name=%q ir=%d lic=%q", meta.CarDriverNames[1], meta.CarIRatings[1], meta.CarLicStrings[1])
	}

	// Build a minimal memory block with TrackWetness, WeatherDeclaredWet, Precipitation, and EngineWarnings
	bufLen := 48
	numVars := 10
	varHdrOff := HeaderSize
	dataOff := varHdrOff + numVars*VarHeaderSize
	mem := make([]byte, dataOff+bufLen)

	binary.LittleEndian.PutUint32(mem[0:4], 2)
	binary.LittleEndian.PutUint32(mem[4:8], StatusConnected)
	binary.LittleEndian.PutUint32(mem[8:12], 60)
	binary.LittleEndian.PutUint32(mem[24:28], uint32(numVars))
	binary.LittleEndian.PutUint32(mem[28:32], uint32(varHdrOff))
	binary.LittleEndian.PutUint32(mem[32:36], 1)
	binary.LittleEndian.PutUint32(mem[36:40], uint32(bufLen))
	binary.LittleEndian.PutUint32(mem[48:52], 1)
	binary.LittleEndian.PutUint32(mem[52:56], uint32(dataOff))

	putVar := func(i int, name string, vType VarType, offset int) {
		entry := mem[varHdrOff+i*VarHeaderSize : varHdrOff+(i+1)*VarHeaderSize]
		binary.LittleEndian.PutUint32(entry[0:4], uint32(vType))
		binary.LittleEndian.PutUint32(entry[4:8], uint32(offset))
		binary.LittleEndian.PutUint32(entry[8:12], 1)
		copy(entry[16:], name+"\x00")
	}
	putVar(0, "Speed", VarTypeFloat, 0)
	putVar(1, "Brake", VarTypeFloat, 4)
	putVar(2, "Throttle", VarTypeFloat, 8)
	putVar(3, "Lap", VarTypeInt, 12)
	putVar(4, "LapDistPct", VarTypeFloat, 16)
	putVar(5, "Gear", VarTypeInt, 20)
	putVar(6, "TrackWetness", VarTypeInt, 24)
	putVar(7, "WeatherDeclaredWet", VarTypeBool, 28)
	putVar(8, "Precipitation", VarTypeFloat, 32)
	putVar(9, "EngineWarnings", VarTypeBitField, 36)

	idx, err := IndexVariables(mem, &Header{
		Ver: 2, Status: StatusConnected, NumVars: int32(numVars),
		VarHeaderOffset: int32(varHdrOff), NumBuf: 1, BufLen: int32(bufLen),
	})
	if err != nil {
		t.Fatalf("IndexVariables failed: %v", err)
	}

	row := mem[dataOff : dataOff+bufLen]
	// Case 1: Race Control previously declared wet (WeatherDeclaredWet = true), rain stopped (Precipitation = 0),
	// and racing line has dried to TrackWetness = 2 (MostlyDry) -> IsWet MUST be false!
	binary.LittleEndian.PutUint32(row[24:28], 2) // MostlyDry
	row[28] = 1                                  // WeatherDeclaredWet stays true!
	binary.LittleEndian.PutUint32(row[32:36], math.Float32bits(0.0))

	var frame telemetry.RawFrame
	if ok, err := ReadFrameFromMemory(mem, idx, &frame); !ok || err != nil {
		t.Fatalf("ReadFrameFromMemory failed: ok=%v err=%v", ok, err)
	}
	if frame.IsWet {
		t.Fatalf("expected IsWet=false when track dried to MostlyDry (level 2) despite WeatherDeclaredWet=true!")
	}

	// Case 2: Standing water on racing groove (TrackWetness = 4 ModeratelyWet) -> IsWet MUST be true!
	binary.LittleEndian.PutUint32(row[24:28], 4)
	if _, _ = ReadFrameFromMemory(mem, idx, &frame); !frame.IsWet {
		t.Fatalf("expected IsWet=true when TrackWetness=4 (ModeratelyWet)")
	}

	// Case 3: EngineWarnings pit speed limiter bit (0x10) -> PitLimiterOn MUST be true!
	binary.LittleEndian.PutUint32(row[36:40], 0x10)
	if _, _ = ReadFrameFromMemory(mem, idx, &frame); !frame.PitLimiterOn {
		t.Fatalf("expected PitLimiterOn=true when EngineWarnings & 0x10 != 0")
	}
	binary.LittleEndian.PutUint32(row[36:40], 0x00)
	if _, _ = ReadFrameFromMemory(mem, idx, &frame); frame.PitLimiterOn {
		t.Fatalf("expected PitLimiterOn=false when EngineWarnings & 0x10 == 0")
	}
}
