// Package policy loads the local alias policy: the only source of host
// paths, systemd units, container names, command argv and URLs.
//
// The policy consists of the central policy file plus every *.yaml/*.yml
// file of an optional policy directory (for example one file per project).
// Each file is read exclusively from a securefs-verified descriptor (root
// owned, no group/other write, symlink-free path) and decoded strictly. Every
// file is a complete envelope: `version: 1` plus alias sections; every
// section needs a registered decoder (primitives register theirs), so unknown
// sections, unknown entry keys and invalid alias names fail closed. The files
// are merged into one immutable snapshot: a section may appear in several
// files, but an alias may be defined only once across all of them.
// A reload repeats the whole procedure and replaces the snapshot only on
// success; running jobs keep the snapshot they started with.
package policy

import (
	"bytes"
	"errors"
	"fmt"
	"io"
	"regexp"
	"slices"
	"strings"
	"sync/atomic"

	"gopkg.in/yaml.v3"

	"github.com/muckiware/MuckiSafeAgentPlugin/agent/internal/securefs"
)

const (
	version       = 1
	maxPolicySize = 1 << 20
	// maxPolicyFiles bounds the files read from the policy directory.
	maxPolicyFiles = 256
	// maxPermissions: root may write, everybody may read; nothing more.
	maxPermissions = 0o644
)

// aliasPattern mirrors the action schema (implementation plan 2.7).
var aliasPattern = regexp.MustCompile(`^[a-z][a-z0-9]*(-[a-z0-9]+)*$`)

// SectionDecoder validates one alias entry of a section and returns its
// immutable value (a value type, never a pointer into shared state).
type SectionDecoder func(alias string, node *yaml.Node) (any, error)

// Decoders maps section names to their entry decoders.
type Decoders map[string]SectionDecoder

// Policy is an immutable snapshot. Callers must treat returned entries as
// read-only.
type Policy struct {
	sections map[string]map[string]any
}

// Entry resolves an alias of a section.
func (p *Policy) Entry(section, alias string) (any, bool) {
	entry, ok := p.sections[section][alias]
	return entry, ok
}

// Aliases lists the aliases of a section in sorted order.
func (p *Policy) Aliases(section string) []string {
	aliases := make([]string, 0, len(p.sections[section]))
	for alias := range p.sections[section] {
		aliases = append(aliases, alias)
	}
	slices.Sort(aliases)
	return aliases
}

// Sources names where the policy is read from. File is required; Directory
// is optional (empty disables it, a missing directory counts as empty).
type Sources struct {
	File      string
	Directory string
}

// Load reads and validates a single policy file.
func Load(path string, decoders Decoders) (*Policy, error) {
	return LoadSources(Sources{File: path}, decoders)
}

// LoadSources reads the policy file and every policy file of the directory
// and merges them; any invalid file or alias conflict rejects the whole set.
func LoadSources(sources Sources, decoders Decoders) (*Policy, error) {
	raw, err := securefs.ReadFile(sources.File, maxPermissions, maxPolicySize)
	if err != nil {
		return nil, fmt.Errorf("policy: %w", err)
	}
	files := []securefs.File{{Path: sources.File, Content: raw}}
	if sources.Directory != "" {
		more, err := readDirectory(sources.Directory)
		if err != nil {
			return nil, err
		}
		files = append(files, more...)
	}
	merged := newMerger()
	for _, file := range files {
		policy, err := parse(file.Content, decoders)
		if err != nil {
			return nil, fmt.Errorf("policy %s: %w", file.Path, err)
		}
		if err := merged.add(file.Path, policy); err != nil {
			return nil, err
		}
	}
	return merged.policy, nil
}

func readDirectory(path string) ([]securefs.File, error) {
	files, err := securefs.ReadDirectory(path, isPolicyFileName, securefs.DirectoryLimits{
		MaxFiles: maxPolicyFiles, MaxPerm: maxPermissions, MaxFileSize: maxPolicySize,
	})
	if errors.Is(err, securefs.ErrDirectoryNotFound) {
		return nil, nil
	}
	if err != nil {
		return nil, fmt.Errorf("policy directory: %w", err)
	}
	return files, nil
}

// isPolicyFileName selects *.yaml and *.yml; hidden files (editor swap
// files, package manager leftovers) are ignored.
func isPolicyFileName(name string) bool {
	if strings.HasPrefix(name, ".") {
		return false
	}
	return strings.HasSuffix(name, ".yaml") || strings.HasSuffix(name, ".yml")
}

// merger combines per-file policies and remembers which file defined an
// alias, so a conflict names both files.
type merger struct {
	policy  *Policy
	origins map[string]map[string]string
}

func newMerger() *merger {
	return &merger{policy: &Policy{sections: map[string]map[string]any{}}, origins: map[string]map[string]string{}}
}

func (m *merger) add(path string, policy *Policy) error {
	for section, entries := range policy.sections {
		if m.policy.sections[section] == nil {
			m.policy.sections[section] = map[string]any{}
			m.origins[section] = map[string]string{}
		}
		for alias, entry := range entries {
			if first, duplicate := m.origins[section][alias]; duplicate {
				return fmt.Errorf("policy %s: section %q, alias %q is already defined in %s", path, section, alias, first)
			}
			m.policy.sections[section][alias] = entry
			m.origins[section][alias] = path
		}
	}
	return nil
}

func parse(raw []byte, decoders Decoders) (*Policy, error) {
	decoder := yaml.NewDecoder(bytes.NewReader(raw))
	var document yaml.Node
	if err := decoder.Decode(&document); err != nil {
		return nil, err
	}
	var extra yaml.Node
	if err := decoder.Decode(&extra); !errors.Is(err, io.EOF) {
		return nil, errors.New("exactly one YAML document is allowed")
	}
	if document.Kind != yaml.DocumentNode || len(document.Content) != 1 || document.Content[0].Kind != yaml.MappingNode {
		return nil, errors.New("policy must be a mapping")
	}
	root := document.Content[0]
	policy := &Policy{sections: map[string]map[string]any{}}
	seenVersion := false
	for i := 0; i < len(root.Content); i += 2 {
		key, value := root.Content[i], root.Content[i+1]
		if key.Kind != yaml.ScalarNode {
			return nil, errors.New("section names must be scalars")
		}
		if key.Value == "version" {
			if value.Kind != yaml.ScalarNode || value.Tag != "!!int" || value.Value != "1" {
				return nil, fmt.Errorf("version must be the integer %d", version)
			}
			seenVersion = true
			continue
		}
		if err := policy.addSection(key.Value, value, decoders); err != nil {
			return nil, err
		}
	}
	if !seenVersion {
		return nil, errors.New("version is required")
	}
	return policy, nil
}

func (p *Policy) addSection(name string, node *yaml.Node, decoders Decoders) error {
	decode, ok := decoders[name]
	if !ok {
		return fmt.Errorf("unknown section %q", name)
	}
	if _, duplicate := p.sections[name]; duplicate {
		return fmt.Errorf("section %q is defined twice", name)
	}
	if node.Kind != yaml.MappingNode {
		return fmt.Errorf("section %q must map aliases to entries", name)
	}
	entries := map[string]any{}
	for i := 0; i < len(node.Content); i += 2 {
		alias := node.Content[i].Value
		if node.Content[i].Kind != yaml.ScalarNode || len(alias) > 64 || !aliasPattern.MatchString(alias) {
			return fmt.Errorf("section %q: invalid alias %q", name, alias)
		}
		if _, duplicate := entries[alias]; duplicate {
			return fmt.Errorf("section %q: alias %q is defined twice", name, alias)
		}
		entry, err := decode(alias, node.Content[i+1])
		if err != nil {
			return fmt.Errorf("section %q, alias %q: %w", name, alias, err)
		}
		entries[alias] = entry
	}
	p.sections[name] = entries
	return nil
}

// DecodeStrict decodes an entry node into out and rejects unknown keys,
// which yaml.Node.Decode alone would silently ignore.
func DecodeStrict(node *yaml.Node, out any) error {
	raw, err := yaml.Marshal(node)
	if err != nil {
		return err
	}
	decoder := yaml.NewDecoder(bytes.NewReader(raw))
	decoder.KnownFields(true)
	return decoder.Decode(out)
}

// Store holds the current snapshot and reloads it atomically.
type Store struct {
	sources  Sources
	decoders Decoders
	current  atomic.Pointer[Policy]
}

// NewStore loads the initial policy; without a valid policy the agent must
// not start.
func NewStore(sources Sources, decoders Decoders) (*Store, error) {
	store := &Store{sources: sources, decoders: decoders}
	if err := store.Reload(); err != nil {
		return nil, err
	}
	return store, nil
}

// Reload replaces the snapshot only if the complete verified load succeeds.
func (s *Store) Reload() error {
	policy, err := LoadSources(s.sources, s.decoders)
	if err != nil {
		return err
	}
	s.current.Store(policy)
	return nil
}

// Current returns the snapshot a job should use for its whole execution.
func (s *Store) Current() *Policy { return s.current.Load() }
