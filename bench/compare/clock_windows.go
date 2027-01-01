package main

import (
	"syscall"
	"unsafe"
)

// The runtime's interrupt-time clock on Windows/amd64 can return the same
// timestamp for an entire short sample. Use QPC, as PHP's hrtime() does.
func init() {
	kernel := syscall.NewLazyDLL("kernel32.dll")
	frequency := kernel.NewProc("QueryPerformanceFrequency")
	counter := kernel.NewProc("QueryPerformanceCounter")
	read := func(proc *syscall.LazyProc) int64 {
		var n int64
		if ok, _, err := proc.Call(uintptr(unsafe.Pointer(&n))); ok == 0 {
			panic(err)
		}
		return n
	}
	hz := read(frequency)
	clock = func() int64 {
		n := read(counter)
		return (n/hz)*1e9 + (n%hz)*1e9/hz
	}
}
