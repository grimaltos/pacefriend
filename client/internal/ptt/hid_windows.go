//go:build windows

package ptt

import (
	"context"
	"runtime"
	"sync"
	"syscall"
	"unsafe"
)

const (
	wmInput     = 0x00FF
	wmClose     = 0x0010
	wmQuit      = 0x0012
	rimTypeHID  = 2
	ridInput    = 0x10000003
	ridevInputSink = 0x00000100

	ridiPreparsedData = 0x20000005
	ridiDeviceInfo    = 0x2000000b

	hidUsagePageGeneric = 0x01
	hidUsageJoystick    = 0x04
	hidUsageGamepad     = 0x05
	hidUsageMultiAxis   = 0x08
	hidUsagePageButton  = 0x09

	hidpInput      = 0
	hidpStatusSuccess = 0x00110000
)

var (
	kernel32HID             = syscall.NewLazyDLL("kernel32.dll")
	hidDLL                  = syscall.NewLazyDLL("hid.dll")
	procGetModuleHandleW    = kernel32HID.NewProc("GetModuleHandleW")
	procRegisterClassExW    = user32PTT.NewProc("RegisterClassExW")
	procCreateWindowExW     = user32PTT.NewProc("CreateWindowExW")
	procDefWindowProcW      = user32PTT.NewProc("DefWindowProcW")
	procGetMessageW         = user32PTT.NewProc("GetMessageW")
	procDispatchMessageW    = user32PTT.NewProc("DispatchMessageW")
	procPostMessageW        = user32PTT.NewProc("PostMessageW")
	procDestroyWindow       = user32PTT.NewProc("DestroyWindow")
	procRegisterRawInputDev = user32PTT.NewProc("RegisterRawInputDevices")
	procGetRawInputData     = user32PTT.NewProc("GetRawInputData")
	procGetRawInputDevInfoW = user32PTT.NewProc("GetRawInputDeviceInfoW")
	procHidPGetUsages       = hidDLL.NewProc("HidP_GetUsages")
)

type wndClassExW struct {
	cbSize        uint32
	style         uint32
	lpfnWndProc   uintptr
	cbClsExtra    int32
	cbWndExtra    int32
	hInstance     uintptr
	hIcon         uintptr
	hCursor       uintptr
	hbrBackground uintptr
	lpszMenuName  *uint16
	lpszClassName *uint16
	hIconSm       uintptr
}

type rawInputDevice struct {
	usUsagePage uint16
	usUsage     uint16
	dwFlags     uint32
	hwndTarget  uintptr
}

type rawInputHeader struct {
	dwType  uint32
	dwSize  uint32
	hDevice uintptr
	wParam  uintptr
}

type rawHIDHeader struct {
	dwSizeHid uint32
	dwCount   uint32
}

type ridDeviceInfoHID struct {
	cbSize          uint32
	dwType          uint32
	dwVendorId      uint32
	dwProductId     uint32
	dwVersionNumber uint32
	usUsagePage     uint16
	usUsage         uint16
	_unionPad       [8]byte // RID_DEVICE_INFO union is 24 bytes (keyboard = 6 DWORDs) -> total 32 bytes!
}

type msgWin32 struct {
	hwnd    uintptr
	message uint32
	wParam  uintptr
	lParam  uintptr
	time    uint32
	ptX     int32
	ptY     int32
}

type hidDevID struct {
	vid uint32
	pid uint32
}

type hidDevCache struct {
	vid       uint32
	pid       uint32
	preparsed []byte
}

type hidButtonTracker struct {
	mu      sync.RWMutex
	devices map[uintptr]*hidDevCache
	pressed map[hidDevID][4]uint64 // Up to 256 buttons per (VID, PID)
	once    sync.Once
}

var globalHID = &hidButtonTracker{
	devices: make(map[uintptr]*hidDevCache),
	pressed: make(map[hidDevID][4]uint64),
}

func (h *hidButtonTracker) start(ctx context.Context) {
	h.once.Do(func() {
		go h.runMessageLoop(ctx)
	})
}

func (h *hidButtonTracker) isPressed(vid, pid uint32, btn int) bool {
	if btn < 0 || btn >= 256 {
		return false
	}
	h.mu.RLock()
	mask := h.pressed[hidDevID{vid: vid, pid: pid}]
	h.mu.RUnlock()
	word := btn / 64
	bit := uint(btn % 64)
	return (mask[word] & (1 << bit)) != 0
}

func (h *hidButtonTracker) snapshot() map[hidDevID][4]uint64 {
	h.mu.RLock()
	defer h.mu.RUnlock()
	out := make(map[hidDevID][4]uint64, len(h.pressed))
	for k, v := range h.pressed {
		out[k] = v
	}
	return out
}

func (h *hidButtonTracker) runMessageLoop(ctx context.Context) {
	runtime.LockOSThread()
	defer runtime.UnlockOSThread()

	hInst, _, _ := procGetModuleHandleW.Call(0)
	className, _ := syscall.UTF16PtrFromString("PaceFriendRawHIDClass")

	wndProc := syscall.NewCallback(func(hwnd uintptr, msg uint32, wParam, lParam uintptr) uintptr {
		if msg == wmInput {
			h.handleWMInput(lParam)
			return 0
		}
		if msg == wmClose {
			_, _, _ = procDestroyWindow.Call(hwnd)
			return 0
		}
		ret, _, _ := procDefWindowProcW.Call(hwnd, uintptr(msg), wParam, lParam)
		return ret
	})

	wc := wndClassExW{
		cbSize:        uint32(unsafe.Sizeof(wndClassExW{})),
		lpfnWndProc:   wndProc,
		hInstance:     hInst,
		lpszClassName: className,
	}
	_, _, _ = procRegisterClassExW.Call(uintptr(unsafe.Pointer(&wc)))

	hwndMessage := ^uintptr(2) // HWND_MESSAGE = (HWND)-3
	hwnd, _, _ := procCreateWindowExW.Call(
		0,
		uintptr(unsafe.Pointer(className)),
		uintptr(unsafe.Pointer(className)),
		0,
		0, 0, 0, 0,
		hwndMessage,
		0,
		hInst,
		0,
	)
	if hwnd == 0 {
		return
	}

	rids := []rawInputDevice{
		{usUsagePage: hidUsagePageGeneric, usUsage: hidUsageJoystick, dwFlags: ridevInputSink, hwndTarget: hwnd},
		{usUsagePage: hidUsagePageGeneric, usUsage: hidUsageGamepad, dwFlags: ridevInputSink, hwndTarget: hwnd},
		{usUsagePage: hidUsagePageGeneric, usUsage: hidUsageMultiAxis, dwFlags: ridevInputSink, hwndTarget: hwnd},
	}
	_, _, _ = procRegisterRawInputDev.Call(
		uintptr(unsafe.Pointer(&rids[0])),
		uintptr(len(rids)),
		unsafe.Sizeof(rawInputDevice{}),
	)

	go func() {
		<-ctx.Done()
		_, _, _ = procPostMessageW.Call(hwnd, wmClose, 0, 0)
	}()

	var m msgWin32
	for {
		ret, _, _ := procGetMessageW.Call(uintptr(unsafe.Pointer(&m)), hwnd, 0, 0)
		if int32(ret) <= 0 {
			break
		}
		_, _, _ = procDispatchMessageW.Call(uintptr(unsafe.Pointer(&m)))
	}
}

func (h *hidButtonTracker) handleWMInput(hRawInput uintptr) {
	var size uint32
	hdrSize := uint32(unsafe.Sizeof(rawInputHeader{}))
	r1, _, _ := procGetRawInputData.Call(hRawInput, ridInput, 0, uintptr(unsafe.Pointer(&size)), uintptr(hdrSize))
	if r1 != 0 || size < hdrSize+8 || size > 4096 {
		return
	}

	var buf [4096]byte
	r2, _, _ := procGetRawInputData.Call(hRawInput, ridInput, uintptr(unsafe.Pointer(&buf[0])), uintptr(unsafe.Pointer(&size)), uintptr(hdrSize))
	if int32(r2) < int32(hdrSize+8) {
		return
	}

	hdr := (*rawInputHeader)(unsafe.Pointer(&buf[0]))
	if hdr.dwType != rimTypeHID || hdr.hDevice == 0 {
		return
	}

	dev := h.resolveDevice(hdr.hDevice)
	if dev == nil || len(dev.preparsed) == 0 {
		return
	}

	hidHdr := (*rawHIDHeader)(unsafe.Pointer(&buf[hdrSize]))
	reportSize := hidHdr.dwSizeHid
	reportCount := hidHdr.dwCount
	dataOffset := hdrSize + uint32(unsafe.Sizeof(rawHIDHeader{}))
	if reportSize == 0 || reportCount == 0 || dataOffset+reportSize*reportCount > size {
		return
	}

	for c := uint32(0); c < reportCount; c++ {
		reportPtr := unsafe.Pointer(&buf[dataOffset+c*reportSize])
		var usages [128]uint16
		usageLen := uint32(len(usages))
		status, _, _ := procHidPGetUsages.Call(
			hidpInput,
			hidUsagePageButton,
			0,
			uintptr(unsafe.Pointer(&usages[0])),
			uintptr(unsafe.Pointer(&usageLen)),
			uintptr(unsafe.Pointer(&dev.preparsed[0])),
			uintptr(reportPtr),
			uintptr(reportSize),
		)
		if uint32(status) != hidpStatusSuccess {
			continue
		}

		var mask [4]uint64
		for i := uint32(0); i < usageLen; i++ {
			u := int(usages[i])
			if u >= 1 && u <= 256 {
				btn := u - 1
				mask[btn/64] |= 1 << uint(btn%64)
			}
		}

		h.mu.Lock()
		h.pressed[hidDevID{vid: dev.vid, pid: dev.pid}] = mask
		h.mu.Unlock()
	}
}

func (h *hidButtonTracker) resolveDevice(hDevice uintptr) *hidDevCache {
	h.mu.RLock()
	cached := h.devices[hDevice]
	h.mu.RUnlock()
	if cached != nil {
		return cached
	}

	var info ridDeviceInfoHID
	info.cbSize = uint32(unsafe.Sizeof(info))
	infoSize := info.cbSize
	r1, _, _ := procGetRawInputDevInfoW.Call(hDevice, ridiDeviceInfo, uintptr(unsafe.Pointer(&info)), uintptr(unsafe.Pointer(&infoSize)))
	if int32(r1) < 0 || info.dwType != rimTypeHID {
		return nil
	}

	var ppSize uint32
	_, _, _ = procGetRawInputDevInfoW.Call(hDevice, ridiPreparsedData, 0, uintptr(unsafe.Pointer(&ppSize)))
	if ppSize == 0 || ppSize > 65536 {
		return nil
	}

	pp := make([]byte, ppSize)
	r2, _, _ := procGetRawInputDevInfoW.Call(hDevice, ridiPreparsedData, uintptr(unsafe.Pointer(&pp[0])), uintptr(unsafe.Pointer(&ppSize)))
	if int32(r2) < 0 {
		return nil
	}

	entry := &hidDevCache{
		vid:       info.dwVendorId,
		pid:       info.dwProductId,
		preparsed: pp,
	}
	h.mu.Lock()
	h.devices[hDevice] = entry
	h.mu.Unlock()
	return entry
}
