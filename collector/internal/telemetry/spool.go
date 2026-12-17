package telemetry

import (
	"bytes"
	"context"
	"errors"
	"io"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"sync"
	"syscall"
)

var ErrSpoolFull = errors.New("spool full; snapshot not persisted")
var ErrConflict = errors.New("same poll timestamp has different payload")

type Sink interface {
	Ingest(context.Context, Snapshot) error
}
type Spool struct {
	dir      string
	lock     *os.File
	maxBytes int64
	maxFiles int
	mu       sync.Mutex
}

func OpenSpool(dir string, maxBytes int64, maxFiles int) (*Spool, error) {
	if dir == "" || maxBytes < 1 || maxFiles < 1 {
		return nil, errors.New("invalid spool limits")
	}
	if err := os.Mkdir(dir, 0700); err != nil && !os.IsExist(err) {
		return nil, err
	}
	fi, err := os.Lstat(dir)
	if err != nil || !fi.IsDir() || fi.Mode().Perm() != 0700 {
		return nil, errors.New("spool must be private (0700), not a symlink")
	}
	f, err := os.OpenFile(filepath.Join(dir, ".lock"), os.O_CREATE|os.O_RDWR|syscall.O_NOFOLLOW, 0600)
	if err != nil {
		return nil, err
	}
	if err = syscall.Flock(int(f.Fd()), syscall.LOCK_EX|syscall.LOCK_NB); err != nil {
		f.Close()
		return nil, errors.New("spool already owned")
	}
	s := &Spool{dir: dir, lock: f, maxBytes: maxBytes, maxFiles: maxFiles}
	entries, err := os.ReadDir(dir)
	if err != nil {
		s.Close()
		return nil, err
	}
	for _, e := range entries {
		if strings.HasPrefix(e.Name(), ".pending-") && e.Type().IsRegular() {
			if err = os.Remove(filepath.Join(dir, e.Name())); err != nil {
				s.Close()
				return nil, err
			}
		}
	}
	if err = s.syncDir(); err != nil {
		s.Close()
		return nil, err
	}
	return s, nil
}
func (s *Spool) Close() error { return s.lock.Close() }
func (s *Spool) syncDir() error {
	d, e := os.Open(s.dir)
	if e != nil {
		return e
	}
	defer d.Close()
	return d.Sync()
}
func (s *Spool) entries() ([]string, int64, error) {
	entries, err := os.ReadDir(s.dir)
	if err != nil {
		return nil, 0, err
	}
	var names []string
	var used int64
	for _, e := range entries {
		if e.Name() == ".lock" {
			continue
		}
		if !strings.HasSuffix(e.Name(), ".json") || !e.Type().IsRegular() {
			return nil, 0, errors.New("unexpected spool entry; review required")
		}
		i, err := e.Info()
		if err != nil {
			return nil, 0, err
		}
		if i.Size() > MaxSnapshotBytes || i.Mode().Perm() != 0600 {
			return nil, 0, errors.New("invalid spool file")
		}
		names = append(names, e.Name())
		used += i.Size()
	}
	sort.Strings(names)
	return names, used, nil
}
func (s *Spool) Pending() (int, int64, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	n, b, e := s.entries()
	return len(n), b, e
}
func (s *Spool) Put(snapshot Snapshot) error {
	s.mu.Lock()
	defer s.mu.Unlock()
	p, data, hash, err := Canonical(snapshot)
	if err != nil {
		return err
	}
	name := Filename(p, hash)
	dest := filepath.Join(s.dir, name)
	names, used, err := s.entries()
	if err != nil {
		return err
	}
	for _, n := range names {
		if n == name {
			existing, e := os.ReadFile(dest)
			if e != nil || !bytes.Equal(existing, data) {
				return errors.New("spool content conflict")
			}
			return s.syncDir()
		}
	}
	if len(names) >= s.maxFiles || int64(len(data)) > s.maxBytes-used {
		return ErrSpoolFull
	}
	f, err := os.CreateTemp(s.dir, ".pending-")
	if err != nil {
		return err
	}
	defer os.Remove(f.Name())
	n, err := f.Write(data)
	if err == nil && n != len(data) {
		err = io.ErrShortWrite
	}
	if err == nil {
		err = f.Sync()
	}
	closeErr := f.Close()
	if err != nil {
		return err
	}
	if closeErr != nil {
		return closeErr
	}
	if err = os.Rename(f.Name(), dest); err != nil {
		return err
	}
	return s.syncDir()
}

// Commit before unlink. Crash between commit and unlink is an idempotent replay.
func (s *Spool) Drain(ctx context.Context, sink Sink, limit int) (int, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	if limit < 1 {
		return 0, errors.New("invalid drain limit")
	}
	names, _, err := s.entries()
	if err != nil {
		return 0, err
	}
	done := 0
	for _, name := range names {
		if done >= limit {
			break
		}
		if err := ctx.Err(); err != nil {
			return done, err
		}
		path := filepath.Join(s.dir, name)
		raw, err := os.ReadFile(path)
		if err != nil {
			return done, err
		}
		var p Snapshot
		if err = Decode(bytes.NewReader(raw), MaxSnapshotBytes, &p); err != nil {
			return done, err
		}
		p, canonical, hash, err := Canonical(p)
		if err != nil || !bytes.Equal(raw, canonical) || name != Filename(p, hash) {
			return done, errors.New("invalid spool record; review required")
		}
		if err = sink.Ingest(ctx, p); err != nil {
			return done, err
		}
		if err = os.Remove(path); err != nil {
			return done, err
		}
		if err = s.syncDir(); err != nil {
			return done, err
		}
		done++
	}
	return done, nil
}
