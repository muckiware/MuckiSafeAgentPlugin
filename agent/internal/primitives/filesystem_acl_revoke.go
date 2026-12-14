//go:build linux

package primitives

import (
	"context"

	"golang.org/x/sys/unix"

	"github.com/muckiware/MuckiSafeAgentPlugin/agent/internal/api"
	"github.com/muckiware/MuckiSafeAgentPlugin/agent/internal/executor"
)

// aclRevoke takes back the read grants of filesystem.acl.read: it removes
// the principal's named user entry from the path alias, its optional
// relative subpath and, for a recursive alias, every directory and regular
// file below, with the same descriptor-relative walker and limits, but
// without skipping a subtree. Symlinks, special files, hard-linked files
// and default ACLs are never touched. Without other named entries the
// access ACL is removed, so the visible mode falls back to the owning group
// bits; otherwise the mask is recomputed. dryRun decides the same but
// writes nothing. The step reports what it counted, also when it fails.
type aclRevoke struct{}

func (a *aclRevoke) Run(_ context.Context, step executor.StepContext) error {
	target, err := resolveACLTarget(step)
	if err != nil {
		return err
	}
	r := &aclRevocation{uid: uint32(target.principal.UID), prefix: target.relative, report: api.StepReport{Primitive: "filesystem.acl.revoke"}}
	r.report.DryRun, _ = step.Step["dryRun"].(bool)
	if step.Report != nil {
		defer func() { step.Report(r.report) }()
	}
	return target.walk(r.revoke)
}

// aclRevocation is one acl.revoke step: the principal's uid and the report.
type aclRevocation struct {
	uid uint32
	// prefix is the relative path of the step's target below the alias
	// root; reported paths are relative to the root.
	prefix string
	report api.StepReport
}

// revoke revokes one object and counts it; the reported paths are the
// first objects whose visible mode changed.
func (r *aclRevocation) revoke(fd int, st *unix.Stat_t, relative string) error {
	r.report.Visited++
	outcome, err := revokeRead(fd, st, r.uid, r.report.DryRun)
	if err != nil {
		return err
	}
	if outcome.skipped {
		r.report.Skipped++
	}
	if !outcome.changed {
		return nil
	}
	r.report.Changed++
	if outcome.foreignKept {
		r.report.ForeignKept++
	}
	if outcome.modeChanged {
		r.report.ModeChanged++
		addReportedPath(&r.report, r.prefix, relative, st)
	}
	return nil
}
