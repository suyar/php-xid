// Package resources measures the live Go heap for retained XIDs.
package resources

import (
	"fmt"
	"runtime"
	"strconv"

	"github.com/rs/xid"
)

func liveBytes() uint64 {
	var stats runtime.MemStats
	runtime.GC()
	runtime.ReadMemStats(&stats)
	return stats.HeapAlloc
}

// MeasureMemory runs once per process so the two representations cannot
// reuse one another's storage. Include the backing array of the Go slice.
func MeasureMemory(kind, count string) {
	n, err := strconv.Atoi(count)
	if err != nil || n < 1 || n > 1<<20 || (kind != "id" && kind != "text") {
		panic("invalid memory measurement")
	}
	runtime.GOMAXPROCS(1)
	first := xid.New().Counter()
	var ids []xid.ID
	var texts []string
	before := liveBytes()
	if kind == "id" {
		ids = make([]xid.ID, n)
		for i := range ids {
			ids[i] = xid.New()
		}
	} else {
		texts = make([]string, n)
		for i := range texts {
			texts[i] = xid.New().String()
		}
	}
	after := liveBytes()
	for i := 0; i < n; i++ {
		var id xid.ID
		if kind == "id" {
			id = ids[i]
		} else {
			id, err = xid.FromString(texts[i])
			if err != nil || id.String() != texts[i] {
				panic("invalid retained text")
			}
		}
		if id.Counter() != (first+int32(i)+1)&0xffffff {
			panic("invalid retained counter")
		}
	}
	if after <= before {
		panic("nonpositive Go heap delta")
	}
	fmt.Println(after - before)
}
