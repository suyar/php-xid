// Resident Go benchmark. Only the operation loop is timed.
package main

import (
	"bufio"
	"crypto/sha256"
	"fmt"
	"io"
	"os"
	"runtime"
	"runtime/debug"
	"strconv"
	"time"

	"github.com/rs/xid"
)

// Retain each result, including allocated strings, across loop iterations.
var lastID xid.ID
var lastText string
var varied [256]string
var variedBytes [256][]byte

var epoch = time.Now()
var clock = func() int64 { return time.Since(epoch).Nanoseconds() }

func measure(op string, n int, sample string) {
	id, err := xid.FromString(sample)
	if err != nil {
		panic(err)
	}
	raw := id.Bytes()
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
	case "fromStringVaried":
		for i := 0; i < n; i++ {
			lastID, err = xid.FromString(varied[i&255])
		}
	case "fromBytes":
		for i := 0; i < n; i++ {
			lastID, err = xid.FromBytes(raw)
		}
	case "fromBytesVaried":
		for i := 0; i < n; i++ {
			lastID, err = xid.FromBytes(variedBytes[i&255])
		}
	default:
		panic("unknown operation")
	}
	ns := clock() - start
	if err != nil {
		panic(err)
	}
	if op != "generateString" && op != "encode" {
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
	for i := range varied {
		digest := sha256.Sum256([]byte(strconv.Itoa(i)))
		var id xid.ID
		copy(id[:], digest[:])
		varied[i] = id.String()
		variedBytes[i] = id.Bytes()
	}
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
		if op == "quit" {
			return
		}
		measure(op, n, sample)
	}
}
