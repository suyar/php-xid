// Compare Go goroutines with Swoole threads in the same Linux container.
package main

import (
	"bufio"
	"encoding/json"
	"fmt"
	"io"
	"os"
	"runtime"
	"runtime/debug"
	"sync"
	"time"

	"github.com/rs/xid"
)

type window struct {
	Start, Stop int64
	Text        string
	id          xid.ID
}

func measure(op string, workers, n int) []any {
	if (op != "generate" && op != "generateString") || workers < 1 || workers > 4 || n < 1 || n > 1000000 {
		panic("invalid parallel benchmark parameters")
	}
	runtime.GOMAXPROCS(workers)
	before := xid.New().Counter()
	results := make([]window, workers)
	epoch := time.Now()
	var ready, done sync.WaitGroup
	ready.Add(workers)
	done.Add(workers)
	start := make(chan struct{})
	for i := range results {
		go func(index int) {
			var w window
			ready.Done()
			<-start
			w.Start = time.Since(epoch).Nanoseconds()
			if op == "generate" {
				for j := 0; j < n; j++ {
					w.id = xid.New()
				}
			} else {
				for j := 0; j < n; j++ {
					w.Text = xid.New().String()
				}
			}
			w.Stop = time.Since(epoch).Nanoseconds()
			results[index] = w
			done.Done()
		}(i)
	}
	ready.Wait()
	close(start)
	done.Wait()
	if op == "generate" {
		for i := range results {
			results[i].Text = results[i].id.String()
		}
	}
	return []any{before, xid.New().Counter(), results}
}

func main() {
	build, ok := debug.ReadBuildInfo()
	if !ok {
		panic("missing build info")
	}
	var version string
	for _, dep := range build.Deps {
		if dep.Path == "github.com/rs/xid" && dep.Replace == nil {
			version = dep.Version
		}
	}
	if version == "" {
		panic("missing rs/xid module")
	}
	fmt.Println(runtime.Version(), version)
	in := bufio.NewReader(os.Stdin)
	out := json.NewEncoder(os.Stdout)
	for {
		var op string
		var workers, n int
		if _, err := fmt.Fscan(in, &op, &workers, &n); err == io.EOF {
			return
		} else if err != nil {
			panic(err)
		}
		if err := out.Encode(measure(op, workers, n)); err != nil {
			panic(err)
		}
	}
}
