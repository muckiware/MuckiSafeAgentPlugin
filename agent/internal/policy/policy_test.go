package policy

import (
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"

	"gopkg.in/yaml.v3"
)

type service struct {
	Unit string `yaml:"unit"`
}

// decoders registers one test section the way primitives will in Task 21.
var decoders = Decoders{
	"services": func(alias string, node *yaml.Node) (any, error) {
		var s service
		if err := DecodeStrict(node, &s); err != nil {
			return nil, err
		}
		if !strings.HasSuffix(s.Unit, ".service") {
			return nil, errors.New("unit must end in .service")
		}
		return s, nil
	},
}

func writePolicy(t *testing.T, body string, mode os.FileMode) string {
	t.Helper()
	dir, err := filepath.EvalSymlinks(t.TempDir())
	if err != nil {
		t.Fatal(err)
	}
	path := filepath.Join(dir, "policy.yaml")
	if err := os.WriteFile(path, []byte(body), mode); err != nil {
		t.Fatal(err)
	}
	if err := os.Chmod(path, mode); err != nil {
		t.Fatal(err)
	}
	return path
}

const valid = "version: 1\nservices:\n  jellyfin:\n    unit: jellyfin.service\n"

func TestValidPolicyResolvesAliases(t *testing.T) {
	p, err := Load(writePolicy(t, valid, 0o644), decoders)
	if err != nil {
		t.Fatal(err)
	}
	entry, ok := p.Entry("services", "jellyfin")
	if !ok || entry.(service).Unit != "jellyfin.service" {
		t.Fatalf("entry %+v %v", entry, ok)
	}
	if _, ok := p.Entry("services", "immich"); ok {
		t.Fatal("unknown alias must not resolve")
	}
	if _, ok := p.Entry("containers", "jellyfin"); ok {
		t.Fatal("unknown section must not resolve")
	}
}

func TestEmptySectionsAreAllowed(t *testing.T) {
	if _, err := Load(writePolicy(t, "version: 1\n", 0o600), decoders); err != nil {
		t.Fatal(err)
	}
}

func TestInvalidPoliciesFailClosed(t *testing.T) {
	cases := map[string]string{
		"missing version":    "services: {}\n",
		"wrong version":      "version: 2\n",
		"string version":     "version: \"1\"\n",
		"unknown section":    "version: 1\ncontainers:\n  db:\n    name: postgres\n",
		"invalid alias":      "version: 1\nservices:\n  Jellyfin:\n    unit: jellyfin.service\n",
		"traversal alias":    "version: 1\nservices:\n  ../etc:\n    unit: jellyfin.service\n",
		"long alias":         "version: 1\nservices:\n  " + strings.Repeat("a", 65) + ":\n    unit: jellyfin.service\n",
		"section not a map":  "version: 1\nservices: [jellyfin]\n",
		"duplicate alias":    "version: 1\nservices:\n  jellyfin:\n    unit: a.service\n  jellyfin:\n    unit: b.service\n",
		"unknown entry key":  "version: 1\nservices:\n  jellyfin:\n    unit: jellyfin.service\n    shell: /bin/sh\n",
		"decoder rejection":  "version: 1\nservices:\n  jellyfin:\n    unit: jellyfin\n",
		"second document":    valid + "---\nversion: 1\n",
		"not a mapping":      "- version: 1\n",
		"duplicate sections": valid + "services: {}\n",
	}
	for name, body := range cases {
		t.Run(name, func(t *testing.T) {
			if _, err := Load(writePolicy(t, body, 0o644), decoders); err == nil {
				t.Fatal("expected rejection")
			}
		})
	}
}

func TestPolicyFileMustBeRootProtected(t *testing.T) {
	if _, err := Load(writePolicy(t, valid, 0o664), decoders); err == nil {
		t.Error("group-writable policy must be rejected")
	}
	path := writePolicy(t, valid, 0o644)
	link := filepath.Join(filepath.Dir(path), "link.yaml")
	if err := os.Symlink(path, link); err != nil {
		t.Fatal(err)
	}
	if _, err := Load(link, decoders); err == nil {
		t.Error("symlinked policy must be rejected")
	}
}

func TestStoreKeepsTheLastGoodSnapshotOnAFailedReload(t *testing.T) {
	path := writePolicy(t, valid, 0o644)
	store, err := NewStore(Sources{File: path}, decoders)
	if err != nil {
		t.Fatal(err)
	}
	snapshot := store.Current()

	if err := os.WriteFile(path, []byte("version: 1\nservices:\n  jellyfin:\n    unit: other.service\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if err := store.Reload(); err != nil {
		t.Fatal(err)
	}
	if entry, _ := store.Current().Entry("services", "jellyfin"); entry.(service).Unit != "other.service" {
		t.Fatalf("reload not applied: %+v", entry)
	}
	if entry, _ := snapshot.Entry("services", "jellyfin"); entry.(service).Unit != "jellyfin.service" {
		t.Fatal("an earlier snapshot must stay unchanged for a running job")
	}

	if err := os.WriteFile(path, []byte("version: 1\nunknown: {}\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if err := store.Reload(); err == nil {
		t.Fatal("broken reload must report an error")
	}
	if entry, _ := store.Current().Entry("services", "jellyfin"); entry.(service).Unit != "other.service" {
		t.Fatal("a failed reload must keep the last good snapshot")
	}
}

func TestStoreRefusesToStartWithoutAValidPolicy(t *testing.T) {
	if _, err := NewStore(Sources{File: writePolicy(t, "version: 3\n", 0o644)}, decoders); err == nil {
		t.Fatal("expected start failure")
	}
}

func TestConcurrentReloadsAndReadsAreRaceFree(t *testing.T) {
	store, err := NewStore(Sources{File: writePolicy(t, valid, 0o644)}, decoders)
	if err != nil {
		t.Fatal(err)
	}
	var wg sync.WaitGroup
	for i := 0; i < 4; i++ {
		wg.Add(2)
		go func() {
			defer wg.Done()
			for j := 0; j < 20; j++ {
				_ = store.Reload()
			}
		}()
		go func() {
			defer wg.Done()
			for j := 0; j < 200; j++ {
				if _, ok := store.Current().Entry("services", "jellyfin"); !ok {
					t.Error("snapshot lost its alias")
					return
				}
			}
		}()
	}
	wg.Wait()
}

func TestAliasesListsASectionSorted(t *testing.T) {
	body := "version: 1\nservices:\n  zeta:\n    unit: zeta.service\n  alpha:\n    unit: alpha.service\n"
	p, err := Load(writePolicy(t, body, 0o644), decoders)
	if err != nil {
		t.Fatal(err)
	}
	if got := strings.Join(p.Aliases("services"), ","); got != "alpha,zeta" {
		t.Fatalf("aliases %q", got)
	}
	if got := p.Aliases("containers"); len(got) != 0 {
		t.Fatalf("absent section must list nothing, got %v", got)
	}
}

// policyDirectory creates a symlink-free central policy plus a policy
// directory beside it, filled with the given files.
func policyDirectory(t *testing.T, central string, files map[string]string) Sources {
	t.Helper()
	path := writePolicy(t, central, 0o644)
	directory := filepath.Join(filepath.Dir(path), "policies")
	if err := os.Mkdir(directory, 0o755); err != nil {
		t.Fatal(err)
	}
	for name, body := range files {
		if err := os.WriteFile(filepath.Join(directory, name), []byte(body), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	return Sources{File: path, Directory: directory}
}

func unit(t *testing.T, p *Policy, alias string) string {
	t.Helper()
	entry, ok := p.Entry("services", alias)
	if !ok {
		t.Fatalf("alias %q missing", alias)
	}
	return entry.(service).Unit
}

func TestPolicyDirectoryFilesAreMergedWithThePolicyFile(t *testing.T) {
	sources := policyDirectory(t, valid, map[string]string{
		"immich.yaml":   "version: 1\nservices:\n  immich:\n    unit: immich.service\n",
		"paperless.yml": "version: 1\nservices:\n  paperless:\n    unit: paperless.service\n",
	})
	p, err := LoadSources(sources, decoders)
	if err != nil {
		t.Fatal(err)
	}
	if got := strings.Join(p.Aliases("services"), ","); got != "immich,jellyfin,paperless" {
		t.Fatalf("aliases %q", got)
	}
	if unit(t, p, "immich") != "immich.service" || unit(t, p, "jellyfin") != "jellyfin.service" {
		t.Fatal("merged entries resolve wrongly")
	}
}

func TestPolicyDirectoryIsOptional(t *testing.T) {
	path := writePolicy(t, valid, 0o644)
	for name, directory := range map[string]string{
		"disabled":       "",
		"missing":        filepath.Join(filepath.Dir(path), "policies"),
		"missing parent": filepath.Join(filepath.Dir(path), "absent", "policies"),
	} {
		t.Run(name, func(t *testing.T) {
			p, err := LoadSources(Sources{File: path, Directory: directory}, decoders)
			if err != nil {
				t.Fatal(err)
			}
			if unit(t, p, "jellyfin") != "jellyfin.service" {
				t.Fatal("policy file not loaded")
			}
		})
	}
}

func TestPolicyDirectoryIgnoresOtherAndHiddenFiles(t *testing.T) {
	broken := "this is: [not a policy\n"
	sources := policyDirectory(t, valid, map[string]string{
		"README.md":        broken,
		"immich.yaml.bak":  broken,
		".immich.yaml.swp": broken,
		".hidden.yaml":     broken,
		"immich.yaml":      "version: 1\nservices:\n  immich:\n    unit: immich.service\n",
	})
	p, err := LoadSources(sources, decoders)
	if err != nil {
		t.Fatal(err)
	}
	if got := strings.Join(p.Aliases("services"), ","); got != "immich,jellyfin" {
		t.Fatalf("aliases %q", got)
	}
}

func TestPolicyDirectoryRejectsAliasConflicts(t *testing.T) {
	cases := map[string]map[string]string{
		"between two directory files": {
			"a.yaml": "version: 1\nservices:\n  immich:\n    unit: a.service\n",
			"b.yaml": "version: 1\nservices:\n  immich:\n    unit: b.service\n",
		},
		"between policy file and directory file": {
			"a.yaml": "version: 1\nservices:\n  jellyfin:\n    unit: other.service\n",
		},
	}
	for name, files := range cases {
		t.Run(name, func(t *testing.T) {
			_, err := LoadSources(policyDirectory(t, valid, files), decoders)
			if err == nil || !strings.Contains(err.Error(), "already defined in") {
				t.Fatalf("expected alias conflict, got %v", err)
			}
		})
	}
}

func TestInvalidPolicyDirectoryFilesFailClosed(t *testing.T) {
	cases := map[string]string{
		"missing version": "services:\n  immich:\n    unit: immich.service\n",
		"unknown section": "version: 1\ncontainers:\n  db:\n    name: postgres\n",
		"decoder error":   "version: 1\nservices:\n  immich:\n    unit: immich\n",
		"empty file":      "",
	}
	for name, body := range cases {
		t.Run(name, func(t *testing.T) {
			sources := policyDirectory(t, valid, map[string]string{"ok.yaml": "version: 1\n", "project.yaml": body})
			_, err := LoadSources(sources, decoders)
			if err == nil || !strings.Contains(err.Error(), "project.yaml") {
				t.Fatalf("expected rejection naming the file, got %v", err)
			}
		})
	}
}

func TestPolicyDirectoryMustBeRootProtected(t *testing.T) {
	t.Run("group-writable directory", func(t *testing.T) {
		sources := policyDirectory(t, valid, nil)
		if err := os.Chmod(sources.Directory, 0o775); err != nil {
			t.Fatal(err)
		}
		if _, err := LoadSources(sources, decoders); err == nil {
			t.Fatal("expected rejection")
		}
	})
	t.Run("group-writable file", func(t *testing.T) {
		sources := policyDirectory(t, valid, map[string]string{"a.yaml": "version: 1\n"})
		if err := os.Chmod(filepath.Join(sources.Directory, "a.yaml"), 0o664); err != nil {
			t.Fatal(err)
		}
		if _, err := LoadSources(sources, decoders); err == nil {
			t.Fatal("expected rejection")
		}
	})
	t.Run("symlinked file", func(t *testing.T) {
		sources := policyDirectory(t, valid, nil)
		target := filepath.Join(filepath.Dir(sources.File), "elsewhere.yaml")
		if err := os.WriteFile(target, []byte("version: 1\n"), 0o644); err != nil {
			t.Fatal(err)
		}
		if err := os.Symlink(target, filepath.Join(sources.Directory, "a.yaml")); err != nil {
			t.Fatal(err)
		}
		if _, err := LoadSources(sources, decoders); err == nil {
			t.Fatal("expected rejection")
		}
	})
	t.Run("subdirectory with policy name", func(t *testing.T) {
		sources := policyDirectory(t, valid, nil)
		if err := os.Mkdir(filepath.Join(sources.Directory, "a.yaml"), 0o755); err != nil {
			t.Fatal(err)
		}
		if _, err := LoadSources(sources, decoders); err == nil {
			t.Fatal("expected rejection")
		}
	})
	t.Run("symlinked directory", func(t *testing.T) {
		sources := policyDirectory(t, valid, nil)
		link := filepath.Join(filepath.Dir(sources.File), "linked")
		if err := os.Symlink(sources.Directory, link); err != nil {
			t.Fatal(err)
		}
		if _, err := LoadSources(Sources{File: sources.File, Directory: link}, decoders); err == nil {
			t.Fatal("expected rejection")
		}
	})
}

func TestPolicyDirectoryFileCountIsBounded(t *testing.T) {
	files := map[string]string{}
	for i := 0; i <= maxPolicyFiles; i++ {
		files[fmt.Sprintf("p%03d.yaml", i)] = "version: 1\n"
	}
	if _, err := LoadSources(policyDirectory(t, valid, files), decoders); err == nil {
		t.Fatal("expected rejection")
	}
}

func TestStoreReloadPicksUpPolicyDirectoryChanges(t *testing.T) {
	sources := policyDirectory(t, valid, nil)
	store, err := NewStore(sources, decoders)
	if err != nil {
		t.Fatal(err)
	}
	project := filepath.Join(sources.Directory, "immich.yaml")
	if err := os.WriteFile(project, []byte("version: 1\nservices:\n  immich:\n    unit: immich.service\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if err := store.Reload(); err != nil {
		t.Fatal(err)
	}
	if unit(t, store.Current(), "immich") != "immich.service" {
		t.Fatal("new directory file not applied")
	}
	if err := os.WriteFile(project, []byte("version: 1\nservices:\n  jellyfin:\n    unit: clash.service\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if err := store.Reload(); err == nil {
		t.Fatal("conflicting reload must report an error")
	}
	if unit(t, store.Current(), "immich") != "immich.service" {
		t.Fatal("a failed reload must keep the last good snapshot")
	}
}
