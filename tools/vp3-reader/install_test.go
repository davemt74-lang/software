package main

import (
	"crypto/ed25519"
	"encoding/hex"
	"os"
	"sync"
	"testing"
)

func TestSideBySide(t *testing.T) {
	pub, key, _ := ed25519.GenerateKey(nil)
	pin := hex.EncodeToString(pub)
	sign := func(s string) []byte { return ed25519.Sign(key, []byte(s)) }
	if _, e := verify([]byte("changed"), sign("trusted"), pin); e == nil {
		t.Fatal("tamper")
	}
	if _, e := verify([]byte("trusted"), sign("trusted"), ""); e == nil {
		t.Fatal("pin")
	}
	a, _ := verify([]byte("trusted"), sign("trusted"), pin)
	b, _ := verify([]byte("updated"), sign("updated"), pin)
	cache, menu := t.TempDir(), t.TempDir()
	bin := []byte("reader")
	if _, e := a.install(cache, menu, bin, true); e == nil {
		t.Fatal("missing")
	}
	var wg sync.WaitGroup
	for i := 0; i < 5; i++ {
		wg.Add(1)
		go func() {
			defer wg.Done()
			if _, e := a.install(cache, menu, bin, false); e != nil {
				t.Error(e)
			}
		}()
	}
	wg.Wait()
	old, e := a.install(cache, menu, bin, true)
	if e != nil {
		t.Fatal(e)
	}
	latest, e := b.install(cache, menu, bin, false)
	if e != nil || old == latest {
		t.Fatal("upgrade")
	}
	if e = os.WriteFile(latest, []byte("corrupt"), 0600); e != nil {
		t.Fatal(e)
	}
	if _, e = b.install(cache, menu, bin, false); e == nil {
		t.Fatal("overwrote damaged reader")
	}
	if _, e = a.install(cache, menu, bin, true); e != nil {
		t.Fatal("old unusable")
	}
	if _, e = a.install(cache, menu, []byte("other"), false); e == nil {
		t.Fatal("replaced launcher")
	}
}
