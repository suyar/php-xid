// Resident Go benchmark. Only the operation loop is timed.
package main

import (
	"bufio"
	"fmt"
	"io"
	"os"
	"runtime"
	"runtime/debug"
	"time"

	"github.com/rs/xid"
)

// Retain each result, including allocated strings, across loop iterations.
var lastID xid.ID
var lastText string

var epoch = time.Now()
var clock = func() int64 { return time.Since(epoch).Nanoseconds() }

func measure(op string, n int, sample string) {
	id, err := xid.FromString(sample)
	if err != nil {
		panic(err)
	}
	before := xid.New().Counter()
	start := clock()
	switch op {
	case "generate":
		for i := 0; i < n; i++ {
			lastID = xid.New()
		}
	case "generateString":
		for i := 0; i < n; i++ {
			lastText = xid.New().String()
		}
	case "encode":
		for i := 0; i < n; i++ {
			lastText = id.String()
		}
	case "fromString":
		for i := 0; i < n; i++ {
			lastID, err = xid.FromString(sample)
		}
	default:
		panic("unknown operation")
	}
	ns := clock() - start
	if err != nil {
		panic(err)
	}
	if op == "generate" || op == "fromString" {
		lastText = lastID.String()
	}
	fmt.Println(ns, before, lastText)
}

func xidVersion() string {
	build, _ := debug.ReadBuildInfo()
	for _, dep := range build.Deps {
		if dep.Path == "github.com/rs/xid" && dep.Replace == nil {
			return dep.Version
		}
	}
	panic("missing rs/xid module")
}

func main() {
	runtime.GOMAXPROCS(1)
	fmt.Println(runtime.Version(), xidVersion())
	in := bufio.NewReader(os.Stdin)
	for {
		var op, sample string
		var n int
		if _, err := fmt.Fscan(in, &op, &n, &sample); err == io.EOF {
			return
		} else if err != nil {
			panic(err)
		}
		measure(op, n, sample)
	}
}
