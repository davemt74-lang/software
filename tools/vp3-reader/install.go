// The reader is a signed, immutable resource. No server, updater, file
// associations, privileged writes or uninstall of an older reader.
package main

import (
	"bytes"
	"crypto/ed25519"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
)

var damaged = errors.New("reader verification failed")

type release struct {
	page    []byte
	version string
}

func verify(page, signature []byte, pin string) (release, error) {
	public, err := hex.DecodeString(pin)
	if err != nil || len(public) != ed25519.PublicKeySize || len(page) == 0 ||
		!ed25519.Verify(public, page, signature) {
		return release{}, damaged
	}
	digest := sha256.Sum256(page)
	return release{page, fmt.Sprintf("VP3 Reader 10 - %x", digest[:10])}, nil
}

// Never reuse, truncate or repair a different file or follow a final symlink.
// Write next to the destination and publish only a complete copy. A competing
// installer can win, provided its output is identical.
func same(name string, data []byte) error {
	stat, err := os.Lstat(name)
	if err != nil {
		return err
	}
	if !stat.Mode().IsRegular() || stat.Size() != int64(len(data)) {
		return damaged
	}
	f, err := os.Open(name)
	if err != nil {
		return err
	}
	defer f.Close()
	current, err := io.ReadAll(io.LimitReader(f, int64(len(data))+1))
	if err != nil || !bytes.Equal(data, current) {
		return damaged
	}
	return nil
}
func preserve(name string, data []byte, checkOnly bool) error {
	err := same(name, data)
	if checkOnly || !os.IsNotExist(err) {
		return err
	}
	dir := filepath.Dir(name)
	if err = os.MkdirAll(dir, 0700); err != nil {
		return err
	}
	tmp, err := os.CreateTemp(dir, ".vp3-")
	if err != nil {
		return err
	}
	defer os.Remove(tmp.Name())
	_, err = tmp.Write(data)
	if err == nil {
		err = tmp.Sync()
	}
	closed := tmp.Close()
	if err != nil {
		return err
	}
	if closed != nil {
		return closed
	}
	// NTFS CreateHardLink fails if the target exists.
	if err = os.Link(tmp.Name(), name); err != nil && !os.IsExist(err) {
		return err
	}
	return same(name, data)
}
func (r release) install(cache, menu string, exe []byte, checkOnly bool) (string, error) {
	if !filepath.IsAbs(cache) || !filepath.IsAbs(menu) || len(exe) == 0 {
		return "", damaged
	}
	page := filepath.Join(cache, "VP3", "Readers", r.version, "Reader.html")
	app := filepath.Join(menu, "Microsoft", "Windows", "Start Menu", "Programs", "VP3 Music", r.version+".exe")
	if err := preserve(page, r.page, checkOnly); err != nil {
		return "", err
	}
	if err := preserve(app, exe, checkOnly); err != nil {
		return "", err
	}
	return page, nil
}
