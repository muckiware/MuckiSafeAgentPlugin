package primitives

import (
	"os"
	"path/filepath"
	"sort"
	"strings"
	"testing"

	"github.com/muckiware/MuckiSafeAgentPlugin/agent/internal/action"
	"github.com/muckiware/MuckiSafeAgentPlugin/agent/internal/policy"
)

// setupAliasSections maps an alias field of an action step to the policy
// section that must define it.
var setupAliasSections = map[string]string{
	"serviceAlias":       sectionServices,
	"endpointAlias":      sectionEndpoints,
	"containerAlias":     sectionContainers,
	"commandAlias":       sectionCommands,
	"sourceCommandAlias": sectionCommands,
	"destinationAlias":   sectionDestinations,
	"manifestAlias":      sectionDestinations,
	"pathAlias":          sectionPaths,
	"principalAlias":     sectionPrincipals,
	"checkAlias":         sectionChecks,
}

// TestGeneratedSetupPolicies loads the policies and actions the setup wizard
// generates (frozen by the PHP SetupSnapshotTest) with the real agent code.
func TestGeneratedSetupPolicies(t *testing.T) {
	const source = "testdata/setup"
	policies, err := filepath.Glob(filepath.Join(source, "*.yaml"))
	if err != nil || len(policies) != 10 {
		t.Fatalf("want 10 generated policies, got %d (%v)", len(policies), err)
	}

	root, err := filepath.EvalSymlinks(t.TempDir())
	if err != nil {
		t.Fatal(err)
	}
	directory := filepath.Join(root, "policies.d")
	if err := os.Mkdir(directory, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.Chmod(directory, 0o755); err != nil {
		t.Fatal(err)
	}
	for _, file := range policies {
		writeGeneratedFile(t, filepath.Join(directory, filepath.Base(file)), file)
	}
	central := filepath.Join(root, "policy.yaml")
	if err := os.WriteFile(central, []byte("version: 1\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if err := os.Chmod(central, 0o644); err != nil {
		t.Fatal(err)
	}

	p, err := policy.LoadSources(policy.Sources{File: central, Directory: directory}, PolicyDecoders())
	if err != nil {
		t.Fatalf("generated policies rejected by the agent: %v", err)
	}

	actions, err := filepath.Glob(filepath.Join(source, "*-*.json"))
	if err != nil || len(actions) == 0 {
		t.Fatalf("no generated actions found (%v)", err)
	}
	sort.Strings(actions)
	for _, file := range actions {
		t.Run(filepath.Base(file), func(t *testing.T) { checkGeneratedAction(t, p, file) })
	}
}

func writeGeneratedFile(t *testing.T, target, source string) {
	t.Helper()
	raw, err := os.ReadFile(source)
	if err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(target, raw, 0o644); err != nil {
		t.Fatal(err)
	}
	if err := os.Chmod(target, 0o644); err != nil {
		t.Fatal(err)
	}
}

func checkGeneratedAction(t *testing.T, p *policy.Policy, file string) {
	t.Helper()
	raw, err := os.ReadFile(file)
	if err != nil {
		t.Fatal(err)
	}
	definition, err := action.Decode(raw)
	if err != nil {
		t.Fatalf("decode: %v", err)
	}
	if err := action.Validate(definition); err != nil {
		t.Fatalf("validate: %v", err)
	}
	steps, ok := definition["steps"].([]any)
	if !ok || len(steps) == 0 {
		t.Fatal("action has no steps")
	}
	for index, raw := range steps {
		step, ok := raw.(map[string]any)
		if !ok {
			t.Fatalf("step %d is not an object", index)
		}
		for field, section := range setupAliasSections {
			value, present := step[field]
			if !present {
				continue
			}
			alias, ok := value.(string)
			if !ok || strings.TrimSpace(alias) == "" {
				t.Fatalf("step %d %s is not an alias string", index, field)
			}
			if _, found := p.Entry(section, alias); !found {
				t.Errorf("step %d %s %q is not defined in policy section %s", index, field, alias, section)
			}
		}
	}
}
