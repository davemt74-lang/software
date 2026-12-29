//go:build windows

package main

import (
	"crypto/ed25519"
	"encoding/hex"
	"os"
	"os/exec"
	"path/filepath"
	"testing"
)

// Exercise the actual Windows GUI subsystem executable in isolated standard
// mode. It must never write to the real Start menu or require network access.
func TestWindowsExecutable(t *testing.T) {
	work := t.TempDir()
	payload := filepath.Join(work, "payload")
	if err := os.Mkdir(payload, 0700); err != nil {
		t.Fatal(err)
	}
	write := func(name string, data []byte) {
		if err := os.WriteFile(filepath.Join(work, name), data, 0600); err != nil {
			t.Fatal(err)
		}
	}
	for _, name := range []string{"go.mod", "main_windows.go", "install.go"} {
		data, err := os.ReadFile(name)
		if err != nil {
			t.Fatal(err)
		}
		write(name, data)
	}
	public, key, err := ed25519.GenerateKey(nil)
	if err != nil {
		t.Fatal(err)
	}
	page := []byte("<!doctype html><title>Local test</title>")
	write("payload/Reader.html", page)
	write("payload/Reader.sig", ed25519.Sign(key, page))
	exe := filepath.Join(work, "Setup.exe")
	build := exec.Command("go", "build", "-buildvcs=false", "-ldflags=-H=windowsgui -X main.pin="+hex.EncodeToString(public), "-o", exe, ".")
	build.Dir = work
	if out, err := build.CombinedOutput(); err != nil {
		t.Fatal(string(out), err)
	}
	local, menu := filepath.Join(work, "Local Test"), filepath.Join(work, "Menu Test")
	invoke := func(path, mode string, want int) {
		t.Helper()
		cmd := exec.Command(path, mode)
		cmd.Env = append(os.Environ(), "LOCALAPPDATA="+local, "APPDATA="+menu)
		err := cmd.Run()
		if cmd.ProcessState == nil || cmd.ProcessState.ExitCode() != want {
			t.Fatalf("%s wanted %d, got %v", mode, want, err)
		}
	}
	invoke(exe, "--verify", 4)
	invoke(exe, "--install", 0)
	invoke(exe, "--verify", 0)
	files, err := filepath.Glob(filepath.Join(menu, "Microsoft", "Windows", "Start Menu", "Programs", "VP3 Music", "*.exe"))
	if err != nil || len(files) != 1 {
		t.Fatal("isolated shortcut missing")
	}
	invoke(files[0], "--verify", 0)
	paths, err := filepath.Glob(filepath.Join(local, "VP3", "Readers", "*", "Reader.html"))
	if err != nil || len(paths) != 1 || same(paths[0], page) != nil {
		t.Fatal("wrong page")
	}
	if err := os.WriteFile(paths[0], []byte("damage"), 0600); err != nil {
		t.Fatal(err)
	}
	invoke(files[0], "--verify", 4)
	invoke(exe, "--install", 4)
}
