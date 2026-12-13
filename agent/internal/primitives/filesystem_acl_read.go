//go:build linux

package primitives

import (
	"context"
	"errors"
	"path/filepath"
	"strings"

	"golang.org/x/sys/unix"

	"github.com/muckiware/MuckiSafeAgentPlugin/agent/internal/api"
	"github.com/muckiware/MuckiSafeAgentPlugin/agent/internal/executor"
)

// aclRead grants the backup principal read access to a path alias, to its
// optional relative subpath and, for a recursive alias, to every directory
// and regular file below. Every object is opened descriptor-relatively
// beneath the alias root; symlinks and special files are never touched.
// Objects whose visible mode the grant would change are skipped (a skipped
// directory with its subtree) unless the step sets widenMode; dryRun
// decides the same but writes nothing. The step reports what it counted,
// also when it fails.
type aclRead struct{}

func (a *aclRead) Run(_ context.Context, step executor.StepContext) error {
	target, err := resolveACLTarget(step)
	if err != nil {
		return err
	}
	g := &aclGrant{principal: target.principal, prefix: target.relative, report: api.StepReport{Primitive: "filesystem.acl.read"}}
	g.widen, _ = step.Step["widenMode"].(bool)
	g.report.DryRun, _ = step.Step["dryRun"].(bool)
	if step.Report != nil {
		defer func() { step.Report(g.report) }()
	}
	return target.walk(g.grant)
}

// aclTarget is the resolved target of filesystem.acl.read or .revoke.
type aclTarget struct {
	path      pathEntry
	alias     string
	principal principalEntry
	// relative is the step's relativePath below the alias root, "." for
	// the root itself; reported paths are relative to the root.
	relative string
}

func resolveACLTarget(step executor.StepContext) (aclTarget, error) {
	path, alias, err := resolve[pathEntry](step, "pathAlias", sectionPaths)
	if err != nil {
		return aclTarget{}, err
	}
	principal, _, err := resolve[principalEntry](step, "principalAlias", sectionPrincipals)
	if err != nil {
		return aclTarget{}, err
	}
	relative, _ := step.Step["relativePath"].(string)
	if relative == "" {
		relative = "."
	}
	return aclTarget{path: path, alias: alias, principal: principal, relative: relative}, nil
}

// walk opens the target descriptor-relatively beneath the alias root and
// visits it and, for a recursive alias, every directory and regular file
// below. errSkipSubtree from visit keeps the walk out of a directory.
func (t aclTarget) walk(visit func(fd int, st *unix.Stat_t, relative string) error) error {
	what := "path " + t.alias + "/" + strings.TrimPrefix(t.relative, ".")
	rootfd, err := openRoot(t.path.Root)
	if err != nil {
		return pathFailure(codeVerification, what, err)
	}
	defer unix.Close(rootfd)
	fd, err := openBeneath(rootfd, t.relative, readFlags)
	if err != nil {
		return pathFailure(codeVerification, what, err)
	}
	defer unix.Close(fd)
	if err := t.tree(fd, visit); err != nil {
		return pathFailure(codeVerification, what, err)
	}
	return nil
}

func (t aclTarget) tree(fd int, visit func(fd int, st *unix.Stat_t, relative string) error) error {
	var st unix.Stat_t
	if err := unix.Fstat(fd, &st); err != nil {
		return err
	}
	if kind := st.Mode & unix.S_IFMT; kind != unix.S_IFDIR && kind != unix.S_IFREG {
		return errNotFileOrDirectory
	}
	err := visit(fd, &st, ".")
	if errors.Is(err, errSkipSubtree) {
		return nil
	}
	if err != nil || !t.path.Recursive || st.Mode&unix.S_IFMT != unix.S_IFDIR {
		return err
	}
	w := &walker{maxDepth: t.path.MaxDepth, maxEntries: t.path.MaxEntries, entries: 1,
		visit: func(fd int, st *unix.Stat_t, relative string) error {
			err := visit(fd, st, relative)
			if err != nil && !errors.Is(err, errSkipSubtree) {
				return &walkError{relative: relative, err: err}
			}
			return err
		}}
	return w.walk(fd, ".", 0)
}

// maxReportedPaths bounds the memory for reported paths; the executor
// sends at most as many.
const maxReportedPaths = 50

// addReportedPath adds the path of an object below the target prefix to
// the report, a directory with a trailing "/".
func addReportedPath(report *api.StepReport, prefix, relative string, st *unix.Stat_t) {
	if len(report.Paths) >= maxReportedPaths {
		return
	}
	path := filepath.Join(prefix, relative)
	if st.Mode&unix.S_IFMT == unix.S_IFDIR {
		path += "/"
	}
	report.Paths = append(report.Paths, path)
}

// aclGrant is one acl.read step: its options and its report.
type aclGrant struct {
	principal principalEntry
	widen     bool
	// prefix is the relative path of the step's target below the alias
	// root; reported paths are relative to the root.
	prefix string
	report api.StepReport
}

// grant grants one object and counts it; a skipped directory keeps the
// walk out of its subtree.
func (g *aclGrant) grant(fd int, st *unix.Stat_t, relative string) error {
	g.report.Visited++
	outcome, err := grantRead(fd, st, g.principal, g.widen, g.report.DryRun)
	if err != nil {
		return err
	}
	switch outcome {
	case grantWidened:
		g.report.ModeChanged++
		g.report.Changed++
	case grantChanged:
		g.report.Changed++
	case grantSkipped:
		g.report.Skipped++
		addReportedPath(&g.report, g.prefix, relative, st)
		return errSkipSubtree
	}
	return nil
}
