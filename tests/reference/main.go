// Interoperability oracle. Only tests depend on Go.
package main

import (
	"bufio"
	"encoding/hex"
	"fmt"
	"math/rand"
	"os"
	"strings"
	"time"

	"github.com/rs/xid"
)

func vectors() {
	ids := []xid.ID{
		xid.NilID(),
		{0x4d, 0x88, 0xe1, 0x5b, 0x60, 0xf4, 0x86, 0xe4, 0x28, 0x41, 0x2d, 0xc9},
		{0xff, 0xff, 0xff, 0xff, 0xff, 0xff, 0xff, 0xff, 0xff, 0xff, 0xff, 0xff},
	}
	// Walk every single bit, including the boundaries between the three words.
	for bit := 0; bit < 96; bit++ {
		var id xid.ID
		id[bit/8] = 1 << (bit % 8)
		ids = append(ids, id)
	}
	rng := rand.New(rand.NewSource(1))
	for len(ids) < 4096 {
		var id xid.ID
		for i := range id {
			id[i] = byte(rng.Intn(256))
		}
		ids = append(ids, id)
	}
	for _, id := range ids {
		fmt.Printf("%x %s\n", id.Bytes(), id.String())
	}
}

// Exercise all bytes in all positions, including invalid UTF-8 and the padding bits.
func mutations() {
	const sample = "9m4e2mr0ui3e8a215n4g"
	for i := range sample {
		for c := 0; c < 256; c++ {
			text := []byte(sample)
			text[i] = byte(c)
			id, err := xid.FromString(string(text))
			if err != nil {
				fmt.Printf("%x -\n", text)
			} else {
				fmt.Printf("%x %x\n", text, id.Bytes())
			}
		}
	}
}

func verifyPHP() {
	scanner := bufio.NewScanner(os.Stdin)
	seen := make(map[xid.ID]bool)
	for scanner.Scan() {
		raw, text, ok := strings.Cut(scanner.Text(), " ")
		id, err := xid.FromString(text)
		if !ok || err != nil || hex.EncodeToString(id.Bytes()) != raw || id.String() != text || seen[id] {
			panic("invalid or duplicate PHP ID: " + scanner.Text())
		}
		seen[id] = true
	}
	if scanner.Err() != nil || len(seen) != 4096 {
		panic("incomplete PHP results")
	}
	fmt.Println("Go verified 4096 IDs from PHP")
}

// Use real calls and a random starting counter. Emit only the five checkpoints
// at offsets 0, 1, 2^24-1, 2^24 and 2^24+1 to keep memory and output bounded.
func counterWrap() {
	const period = 1 << 24
	second := time.Unix(1700000000, 0)
	for i := 0; i <= period; i++ {
		id := xid.NewWithTime(second)
		if i < 2 || i >= period-1 {
			fmt.Println(id.String())
		}
	}
	fmt.Println(xid.NewWithTime(second.Add(time.Second)).String())
}

func main() {
	switch {
	case len(os.Args) == 1:
		vectors()
	case os.Args[1] == "mutations":
		mutations()
	case os.Args[1] == "verify":
		verifyPHP()
	case os.Args[1] == "wrap":
		counterWrap()
	case os.Args[1] == "identity":
		// Separate processes have different PIDs. Compare only the cpuset
		// contribution after removing the low 16 bits of our own PID.
		id := xid.New()
		fmt.Printf("%x %04x\n", id.Machine(), id.Pid()^uint16(os.Getpid()))
	default:
		panic("unexpected mode")
	}
}
