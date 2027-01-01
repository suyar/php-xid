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
	"slices"
	"strconv"
	"time"

	"github.com/rs/xid"
	"php_xid/tests/reference/resources"
)

const batchSize = 256

// Retain each result, including allocated strings, across loop iterations.
var lastID xid.ID
var lastText string
var lastBytes []byte
var lastTexts []string
var lastIDs []xid.ID
var varied [batchSize]string
var variedBytes [batchSize][]byte
var packed [batchSize * 12]byte

var epoch = time.Now()
var clock = func() int64 { return time.Since(epoch).Nanoseconds() }

func bytesToString(raw []byte) string {
	id, err := xid.FromBytes(raw)
	if err != nil {
		panic(err)
	}
	return id.String()
}

func parseText(text string) xid.ID {
	id, err := xid.FromString(text)
	if err != nil {
		panic(err)
	}
	return id
}

func measure(op string, n int, sample string) {
	if n <= 0 {
		panic("expected a positive iteration count")
	}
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
	case "bytesToString":
		for i := 0; i < n; i++ {
			lastText = bytesToString(variedBytes[i&255])
		}
	case "stringToBytes":
		for i := 0; i < n; i++ {
			lastBytes = parseText(varied[i&255]).Bytes()
		}
	case "bytesToStrings":
		for i := 0; i < n; i++ {
			out := make([]string, batchSize)
			for j := range out {
				out[j] = bytesToString(packed[j*12 : (j+1)*12])
			}
			lastTexts = out
		}
	case "stringsToBytes":
		for i := 0; i < n; i++ {
			out := make([]byte, len(packed))
			for j, text := range varied[:] {
				id := parseText(text)
				copy(out[j*12:], id[:])
			}
			lastBytes = out
		}
	case "bytesToIds":
		for i := 0; i < n; i++ {
			out := make([]xid.ID, batchSize)
			for j := range out {
				out[j], err = xid.FromBytes(packed[j*12 : (j+1)*12])
				if err != nil {
					panic(err)
				}
			}
			// Make every result escape the loop, including the backing array.
			lastIDs = out
		}
	default:
		panic("unknown operation")
	}
	ns := clock() - start
	if err != nil {
		panic(err)
	}
	switch op {
	case "generateString", "encode", "bytesToString":
		// Already a string.
	case "stringToBytes":
		lastText = bytesToString(lastBytes)
	case "bytesToStrings":
		if !slices.Equal(lastTexts, varied[:]) {
			panic("invalid text batch")
		}
		lastText = lastTexts[batchSize-1]
	case "stringsToBytes":
		if !slices.Equal(lastBytes, packed[:]) {
			panic("invalid binary batch")
		}
		lastText = bytesToString(lastBytes[len(lastBytes)-12:])
	case "bytesToIds":
		if len(lastIDs) != batchSize {
			panic("invalid ID batch size")
		}
		for j := range lastIDs {
			if !slices.Equal(lastIDs[j][:], packed[j*12:(j+1)*12]) {
				panic("invalid ID batch item")
			}
		}
		lastText = lastIDs[batchSize-1].String()
	default:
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
	if len(os.Args) == 4 && os.Args[1] == "--memory" {
		resources.MeasureMemory(os.Args[2], os.Args[3])
		return
	}
	if len(os.Args) != 1 {
		panic("expected no arguments or --memory OP COUNT")
	}
	for i := range varied {
		digest := sha256.Sum256([]byte(strconv.Itoa(i)))
		var id xid.ID
		copy(id[:], digest[:])
		varied[i] = id.String()
		variedBytes[i] = id.Bytes()
		copy(packed[i*12:], id[:])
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
