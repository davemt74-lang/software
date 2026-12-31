//go:build windows

package main

import (
	"embed"
	"net/url"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"syscall"
	"unsafe"
)

//go:embed payload/*
var content embed.FS
var pin string // Compiled by build.py, independent of media and delivery.
var dialog = syscall.NewLazyDLL("user32.dll").NewProc("MessageBoxW")

func message(text string, flags uintptr) bool {
	title, _ := syscall.UTF16PtrFromString("VP3 Reader 10 • Development")
	body, _ := syscall.UTF16PtrFromString(text)
	answer, _, _ := dialog.Call(0, uintptr(unsafe.Pointer(body)), uintptr(unsafe.Pointer(title)), flags)
	return answer == 1
}
func launch(page string) bool {
	uri := (&url.URL{Scheme: "file", Path: "/" + filepath.ToSlash(page)}).String()
	for _, key := range []string{"ProgramFiles(x86)", "ProgramFiles"} {
		base := os.Getenv(key)
		if !filepath.IsAbs(base) || filepath.VolumeName(base) == "" || strings.HasPrefix(base, `\\`) {
			continue
		}
		edge := filepath.Join(base, "Microsoft", "Edge", "Application", "msedge.exe")
		if _, err := os.Stat(edge); err != nil {
			continue
		}
		// No credentials, album paths or listener data ever reach process arguments.
		cmd := exec.Command(edge, "--app="+uri, "--disable-background-networking", "--no-first-run")
		if cmd.Start() == nil {
			return true
		}
	}
	return false
}
func run(mode string) int {
	page, _ := content.ReadFile("payload/Reader.html")
	signature, _ := content.ReadFile("payload/Reader.sig")
	r, err := verify(page, signature, pin)
	if err != nil {
		return 2
	}
	self, err := os.Executable()
	if err != nil {
		return 3
	}
	binary, err := os.ReadFile(self)
	if err != nil {
		return 3
	}
	cache, err := os.UserCacheDir()
	if err != nil {
		return 3
	}
	menu, err := os.UserConfigDir()
	if err != nil {
		return 3
	}
	target, err := r.install(cache, menu, binary, true)
	if err != nil && mode != "--verify" {
		if mode == "" && !message("Install this development reader for your Windows user? It adds a Start menu entry and a local player. Keep earlier versions and all backups. Requires Edge and NTFS. No administrator access or sign-in.", 0x21) {
			return 0
		}
		target, err = r.install(cache, menu, binary, false)
	}
	if err != nil {
		return 4
	}
	if mode == "" && !launch(target) {
		message("This reader requires Microsoft Edge. Keep your original files. On a supported PC open the retained Reader.html from the verified kit.", 0x30)
		return 5
	}
	return 0
}
func main() {
	mode := ""
	if len(os.Args) > 1 {
		mode = os.Args[1]
		if len(os.Args) != 2 || (mode != "--verify" && mode != "--install") {
			os.Exit(1)
		}
	}
	rc := run(mode)
	if mode == "" && rc != 0 && rc != 5 {
		message("Could not verify or install this reader. Check disk space and try an intact copy on a local NTFS drive. Keep your earlier player and personal files.", 0x10)
	}
	os.Exit(rc)
}
